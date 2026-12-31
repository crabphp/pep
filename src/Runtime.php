<?php

declare(strict_types=1);

namespace Pep;

use Pep\Ir\Call;
use Pep\Ir\Duplicate;
use Pep\Ir\Release;
use Pep\Ir\Routine;

/**
 * The runtime is written in Pep, in runtime.pep and numbers.pep. The functions that copy and
 * free each type of a program are written here, also in Pep.
 */
final class Runtime
{
    /** What the generator makes machine code for directly: parameters, and whether there is a result. */
    public const array RAW = [
        '@scratch' => [1, true],
        '@item' => [2, true],
        '@set_item' => [3, false],
        '@load' => [1, true],
        '@load_byte' => [1, true],
        '@store' => [2, false],
        '@store_byte' => [2, false],
        '@load_shared' => [1, true],
        '@load_byte_shared' => [1, true],
        '@store_shared' => [2, false],
        '@store_byte_shared' => [2, false],
        '@copy' => [3, false],
        '@fill' => [3, false],
        '@equal' => [3, true],
        '@find_byte' => [3, true],
        '@find_escape' => [2, true],
        '@find_control' => [2, true],
        '@and' => [2, true],
        '@or' => [2, true],
        '@shift_right' => [2, true],
        // Puts the third into the word at the first if the second is there, in one step for all processes. Gives what was there.
        '@swap_if' => [3, true],
        '@flush' => [0, false],
        '@guarded' => [2, true],
        // The same with a function that is a value.
        '@guarded_value' => [2, true],
        '@switch' => [1, false],
        '@xor' => [2, true],
        '@log2' => [1, true],
        // Both halves of a product, mixed: it hashes the keys of a map.
        '@fold' => [2, true],
        '@double' => [2, true],
        '@get' => [1, true],
        '@set' => [2, false],
        // The upper half of a product, both read without sign. The lower one is that of `*`.
        '@high' => [2, true],
        // (high, low) / by, all read without sign. The high word has to be less than that, or the processor stops the program.
        '@divide' => [3, true],
        '@float_of' => [1, true],
        '@float_negate' => [1, true],
        '@float_abs' => [1, true],
        '@float_sqrt' => [1, true],
        '@float_round' => [1, true],
        '@float_floor' => [1, true],
        '@float_ceil' => [1, true],
        '@syscall' => [7, true],
        '@no_memory' => [0, false],
        '@stop' => [2, false],
        // Ends what @guarded is around, or the program, as a mistake that was told already.
        '@leave' => [0, false],
        // Where a function that Linux has called for a signal goes back to.
        '@signal_end' => [0, true],
    ];

    /** The word that says which error a function failed with, or 0. */
    public const int ERROR = 6;

    /** Where the variables start in a function that remembers some: after the addresses of its code and of the function for its memory. */
    public const int REMEMBERED = 16;

    /** Those that call a function of the program, which may call them again. */
    public const array CALL_BACK = ['@mapped' => true, '@filtered' => true, '@first_that' => true, '@sorted_by' => true];

    /** Those that are no functions, but something for the lowering to do. */
    private const array NO_CALLS = ['@word', '@value', '@failure', '@told', '@kept', '@freed', '@code', '@invoke', '@invoke_both', '@invoke_code'];

    /** Those that may get one more argument, a fixed number to add to the address, and with how many they come. */
    public const array WITH_OFFSET = ['@load' => 1, '@store' => 2, '@load_byte' => 1, '@store_byte' => 2, '@load_shared' => 1, '@store_shared' => 2, '@load_byte_shared' => 1, '@store_byte_shared' => 2];

    /** @var ?array<string, Signature> */
    private static ?array $signaturesCache = null;

    /** @var array<string, array<string, string>> */
    private static array $runtimeFunctions = [];

    /** @var ?array<string, string> */
    private static ?array $numberFunctions = null;

    /** @var array<string, true> */
    private array $written = [];

    /** @var array<string, Type> Type for each direct-IR runtime routine name. */
    private array $directTypes = [];

    /** @var array<string, array<string, Type>> Remembered variables for each direct-IR `@care:*` routine. */
    private array $directCares = [];

    /** @var list<Routine> Routines built directly as IR. */
    private array $built = [];

    private string $source = '';

    private int $checking = 0;

    private Target $target;

    /** @var array<string, true> The routines that there are already. */
    private array $given = [];

    private bool $usesMysql = false;

    /** Whether it compares or shows whole values, for which most programs need no code. */
    private bool $compares = false;

    /** @var array<string, true> What the program calls. */
    private array $calls = [];

    /** @var array<int, true> The numbers of the files whose messages show whole values. */
    private array $showing = [];

    private ?Program $program = null;

    /** The number of the error `json.Invalid`. */
    private int $invalid = 0;

    /** Whether the program reads as much of some JSON as fits. */
    private bool $readsAll = false;

    /** Whether some JSON may have no other names than those of the structs: see json.Mode in std/fields.pep. */
    private bool $isStrict = false;

    /** Whether it reads a query or a form into a struct. */
    private bool $readsForms = false;

    /** Whether it reads options or a line of CSV into one. */
    private bool $readsTexts = false;

    /** Whether it reads rows of SQLite, for which std/sqliteBridge.pep has found the text of each field. */
    private bool $readsColumns = false;

    /**
     * What the standard library can call.
     *
     * @return array<string, Signature>
     */
    public static function signatures(): array
    {
        if (self::$signaturesCache !== null) {
            return self::$signaturesCache;
        }
        $signatures = self::rawSignatures();
        preg_match_all('/^fn (@\w+)\((.*?)\)(?:: (\w+))? \{/m', (string) file_get_contents(__DIR__ . '/runtime.pep'), $found, PREG_SET_ORDER);
        foreach ($found as $function) {
            $signatures[$function[1]] = new Signature(
                $function[2] === '' ? [] : array_fill(0, substr_count($function[2], ':'), Type::int()),
                match ($function[3] ?? '') {
                    'int' => Type::int(),
                    'bool' => Type::bool(),
                    default => Type::nothing(),
                },
            );
        }

        return self::$signaturesCache = $signatures;
    }

    /** @return array<string, Signature> */
    private static function rawSignatures(): array
    {
        $signatures = array_map(static fn(array $raw): Signature => new Signature(
            $raw[0] === 0 ? [] : array_fill(0, $raw[0], Type::int()),
            $raw[1] ? Type::int() : Type::nothing(),
        ), self::RAW);
        // Where a function of the runtime is.
        $signatures['@code'] = new Signature([Type::functionName()], Type::int());
        // The word that stands for a value, and back.
        $signatures['@word'] = new Signature([Type::anything()], Type::int());
        $signatures['@value'] = new Signature([Type::int()], Type::anything());
        // The number of what a function that was called just now has failed with, or 0. With that number and the word that it
        // gave: the word that stands for a copy in owned memory, and the end of such a one.
        $signatures['@failure'] = new Signature([Type::anything()], Type::int());
        // That failure as a text, for a message.
        $signatures['@told'] = new Signature([Type::anything(), Type::int(), Type::int()], Type::int());
        $signatures['@kept'] = new Signature([Type::anything(), Type::int(), Type::int()], Type::int());
        $signatures['@freed'] = new Signature([Type::anything(), Type::int(), Type::int()], Type::nothing());

        // Calls the function at an address with one value or two.
        $signatures['@invoke'] = new Signature([Type::int(), Type::int()], Type::int());
        $signatures['@invoke_both'] = new Signature([Type::int(), Type::int(), Type::int()], Type::int());
        // Calls the code at an address with three.
        $signatures['@invoke_code'] = new Signature(array_fill(0, 4, Type::int()), Type::int());

        return $signatures;
    }

    public static function writeJson(Type $type): string
    {
        return self::name('write_json', $type);
    }

    /** Reads a whole text as one value, and leaves behind whether that failed. */
    public static function readJson(Type $type): string
    {
        return self::name('parse_json', $type);
    }

    /** The same for as much as fits. */
    public static function readAllJson(Type $read): string
    {
        return self::name('parse_all_json', $read);
    }

    /** The same for a query or a form. */
    public static function readForm(Type $read): string
    {
        return self::name('parse_form', $read);
    }

    /** The same for a text, or a list of them, for each field: the options of a command or a line of CSV. */
    public static function readTexts(Type $read): string
    {
        return self::name('parse_texts', $read);
    }

    /**
     * What std/options.pep and std/csv.pep have to know of a struct: a line for each field, with its name, `i`, `f`, `b`, `t` or `e`
     * for what it is, `l` for a list, `n` for one that is needed, `o` for one that can be `none` and `y` for a `bool` that is true without it, and the texts of an enum.
     */
    public static function fieldsAsText(Type $struct): string
    {
        $lines = '';
        foreach ($struct->fields as $name => ['type' => $type, 'default' => $default]) {
            $one = $type->inner ?? $type;
            $item = $one->item ?? $one;
            $lines .= "{$name}\t" . ($item->isPlainEnum() ? 'e' : ($item === Type::string() ? 't' : $item->name[0])) . ($one->item === null ? '' : 'l')
                . ($default === null && $type->inner === null && $one->item === null ? 'n' : '') . ($type->inner === null ? '' : 'o') . ($default instanceof Ast\Boolean && $default->value ? 'y' : '')
                . "\t" . ($item->isPlainEnum() ? strtr(implode('|', $item->shownAs()), "\t\n", '  ') : '') . "\n";
        }

        return $lines;
    }

    public static function readColumns(Type $read): string
    {
        return self::name('parse_columns', $read);
    }

    /**
     * What std/sqliteBridge.pep has to know of a row: a line for each field with its name and `t` for one that takes the text of the
     * column as it is, which is a `string` or JSON, and `v` for one where an empty text is no value. A row that is one value has one without a name.
     */
    public static function columnsAsText(Type $row): string
    {
        $lines = '';
        foreach (self::columnsOf($row) as $name => ['type' => $type]) {
            $lines .= "{$name}\t" . (self::isSimple($type->inner ?? $type) && ($type->inner ?? $type) !== Type::string() ? 'v' : 't') . "\n";
        }

        return $lines;
    }

    /** @return array<string, array{type: Type, default: ?Ast\Expression}> */
    private static function columnsOf(Type $row): array
    {
        $struct = $row->inner?->isStruct === true ? $row->inner : $row;

        return $struct->isStruct ? $struct->fields : ['' => ['type' => $row, 'default' => null]];
    }

    /** What is in a column as it is, and not as JSON. */
    private static function isSimple(Type $type): bool
    {
        return $type->isPlainEnum() || in_array($type, [Type::int(), Type::float(), Type::string(), Type::bool()], true);
    }

    /** Gives what a field is when JSON leaves it out. The lowering makes it, from the source of the program. */
    public static function default(Type $struct, string $field): string
    {
        return self::name('default', $struct) . ":{$field}";
    }

    /** Copies into owned memory. */
    public static function keep(Type $type): string
    {
        return self::name('keep', $type);
    }

    public static function free(Type $type): string
    {
        return self::name('free', $type);
    }

    /** Takes the last item out of a list. */
    public static function pop(Type $list): string
    {
        return self::name('pop', $list);
    }

    /** Takes a key and its value out of a map, or an item out of a list. */
    public static function remove(Type $from): string
    {
        return self::name('remove', $from);
    }

    /** Whether two values are the same, however deep. */
    public static function same(Type $type): string
    {
        return self::name('same', $type);
    }

    /** The place of the first item of a list that is the same as this, or -1. */
    public static function find(Type $list): string
    {
        return self::name('find_item', $list);
    }

    /** Writes a value as it could stand in this file of the program, for messages. */
    public static function show(Type $type, int $file = 0): string
    {
        $name = self::name('show', $type);

        // `users.User` is only `User` in its own file.
        return $file === 0 || !str_contains($name, ':') ? $name : "{$name}:in:{$file}";
    }

    /** Whether a value is in a database as a text that stands for it: the name of an enum, or JSON. */
    public static function isTextInColumn(Type $type): bool
    {
        $type = $type->inner ?? $type;

        return $type->isInMemory() && $type !== Type::string();
    }

    public static function hasTextInColumn(Type $row): bool
    {
        return $row->isStruct ? array_any($row->fields, static fn(array $field): bool => self::isTextInColumn($field['type'])) : self::isTextInColumn($row);
    }

    /** Whether some values of this type cannot be JSON: a float may be no number, and a string no text. */
    public static function mayNotBeJson(Type $type): bool
    {
        $next = $seen = [$type];
        while ($next !== []) {
            $part = array_pop($next);
            foreach ([...array_column($part->fields, 'type'), ...array_filter([$part->item, $part->inner, $part->key, $part->value])] as $inside) {
                if (!in_array($inside, $seen, true)) {
                    $seen[] = $next[] = $inside;
                }
            }
        }

        return in_array(Type::float(), $seen, true) || in_array(Type::string(), $seen, true);
    }

    public static function toColumn(Type $type): string
    {
        return self::name('to_column', $type);
    }

    /** @param Type $type A row, or a list of them. */
    public static function fromColumns(Type $type): string
    {
        return self::name('rows', $type);
    }

    /** The name of the variant of an enum without data. */
    public static function nameOf(Type $enum): string
    {
        return self::name('name', $enum);
    }

    /** Whether a function of the runtime calls itself for values inside of others. */
    public static function goesDeep(string $function): bool
    {
        return $function === '@json_skip' || preg_match('/^@(?:keep|copy|save|free|write_json|read_json|read_all_json|same|show|care):/', $function) === 1;
    }

    public static function isKeep(string $function): bool
    {
        return $function === '@keep_text' || $function === '@keep_function' || str_starts_with($function, '@keep:');
    }

    /** Copies into scratch memory. */
    public static function copy(Type $type): string
    {
        return self::name('copy', $type);
    }

    /** Copies what a function gives back out of the memory it is about to lose. */
    public static function save(Type $type): string
    {
        return self::name('save', $type);
    }

    /** The function that copies, frees and compares what a function without a name remembers. */
    public static function careOf(string $function): string
    {
        return '@care:' . substr($function, strlen('fn '));
    }

    /**
     * The function that does this for this type. Those of a text and a number are in runtime.pep, and all
     * others are named after the whole type: two types never have the same name, so no two functions do.
     */
    private static function name(string $work, Type $type): string
    {
        return match (true) {
            $type === Type::string() => "@{$work}_text",
            $type->function !== null => "@{$work}_function",
            !$type->isInMemory() => "@{$work}_{$type->name}",
            // `fn(int): string fails A` in letters that a name can have, and still like no other type.
            default => "@{$work}:" . strtr($type->name, [' fails ' => ':fails:', ' | ' => '::', ' ' => '', '.' => ':', '(' => '<', ')' => '>']),
        };
    }

    /**
     * The runtime functions that these routines need, and those that they need.
     *
     * @param list<Routine> $routines
     * @return list<Routine>
     */
    public static function routines(array $routines, Checked $checked, int $checking, bool $foldOffsets = true, ?Target $target = null): array
    {
        $runtime = new self();
        $runtime->target = $target ?? Target::chosen();
        $runtime->checking = $checking;
        $runtime->invalid = $checked->errors['json.Invalid']->error ?? 0;
        $runtime->usesMysql = isset($checked->errors['mysql.NoRow']);
        $calls = [];
        foreach ($routines as $routine) {
            $calls += self::calls($routine);
        }
        $runtime->calls = $calls;
        $runtime->readsAll = array_any(array_keys($calls), static fn(string $name): bool => str_starts_with($name, '@parse_all_json:'));
        $runtime->isStrict = isset($calls['@json_mode']);
        $runtime->readsForms = array_any(array_keys($calls), static fn(string $name): bool => str_starts_with($name, '@parse_form:'));
        $runtime->readsTexts = array_any(array_keys($calls), static fn(string $name): bool => str_starts_with($name, '@parse_texts:'));
        $runtime->readsColumns = array_any(array_keys($calls), static fn(string $name): bool => str_starts_with($name, '@parse_columns:'));
        $runtime->compares = array_any(array_keys($calls), static fn(string $name): bool => preg_match('/^@(?:same_function$|(?:same|find_item|show):)/', $name) === 1);
        $runtime->program = $checked->program;
        foreach (preg_grep('/^@show:/', array_keys($calls)) ?: [] as $name) {
            $runtime->showing[preg_match('/:in:(\d+)$/D', $name, $found) === 1 ? (int) $found[1] : 0] = true;
        }
        foreach ($routines as $routine) {
            foreach ($routine->types as $type) {
                $runtime->write($type);
            }
        }
        foreach ($checked->remembering as $function => $remembered) {
            if (isset($calls[self::careOf($function)])) {
                $runtime->directCares[self::careOf($function)] = $remembered;
            }
        }
        // Making something in scratch memory needs no function, but the memory itself.
        if ($calls === [] && !array_any($routines, self::usesMemory(...))) {
            return [];
        }
        // The functions of the standard library may have such names too.
        $calls = array_diff_key($calls, $runtime->given = array_fill_keys(array_column($routines, 'name'), true));
        $calls += ['@start' => true] + ($checking === 0 ? [] : ['@report' => true]);

        $source = $runtime->needed(array_keys($calls), $checking);
        $needed = $runtime->built;
        if ($source !== '') {
            $lexer = new Lexer($source, true);
            $parser = new Parser($lexer->tokens());
            $script = $parser->script();
            $signatures = self::rawSignatures();
            foreach (array_keys($runtime->given) as $name) {
                if (str_starts_with($name, '@default:')) {
                    $signatures[$name] = new Signature([], Type::int());
                }
            }
            foreach ($runtime->built as $built) {
                $signatures[$built->name] = new Signature(
                    array_fill(0, $built->parameters, Type::int()),
                    str_starts_with($built->name, '@free:') ? Type::nothing() : Type::int(),
                );
            }
            $checker = new Checker($signatures);
            $checked = $checker->check($script);
            foreach ([...$lexer->problems, ...$parser->problems, ...$checker->problems] as $problem) {
                throw new \LogicException("runtime:{$problem->position->line}: {$problem->getMessage()}");
            }
            foreach ((new Lowering($checked))->lowerAll() as $routine) {
                if ($routine->owners !== [] || $routine->mark !== null || $routine->loops !== []) {
                    Memory::manage($routine, false);
                }
                if ($foldOffsets) {
                    self::foldOffsets($routine);
                }
                $needed[] = $routine;
            }
        }

        return $needed;
    }

    /**
     * The source of these functions and all they call. Compiling the rest of
     * the runtime too would cost every run several milliseconds.
     *
     * @param list<string> $names
     */
    private function needed(array $names, int $checking): string
    {
        $tasks = isset($this->given['@stream_send']) || isset($this->given['@socket_begin']) || isset($this->given['@talk_answer']) ? '32768' : '4096';
        $hasWrites = isset($this->given['@writes_over']);
        $hasLimits = isset($this->given['@limit_next']);
        $key = "{$this->target->value}:{$checking}:{$tasks}:" . (int) $hasWrites . (int) $hasLimits;
        $runtimeSource = (string) file_get_contents(__DIR__ . '/runtime.pep');
        $constants = $this->target->runtimeConstants();
        $runtimeSource = str_replace(
            ['PROGRAM_END', 'SCRATCH_END', 'PROGRAM', 'SCRATCH', 'ARENA_SIZE'],
            [(string) $constants['PROGRAM_END'], (string) $constants['SCRATCH_END'], (string) $constants['PROGRAM'], (string) $constants['SCRATCH'], (string) $constants['ARENA_SIZE']],
            $runtimeSource,
        );
        $runtimeSource = str_replace(
            ['CHECKING', 'TASKS', ...$hasWrites ? ['// WRITES: '] : [], ...$hasLimits ? ['// LIMITS: '] : []],
            [(string) $checking, $tasks, ...$hasWrites ? ["\n"] : [], ...$hasLimits ? ["\n"] : []],
            $runtimeSource,
        );
        $base = self::$runtimeFunctions[$key] ??= self::functionsIn($runtimeSource);
        $functions = null;
        $hasNumbers = false;
        $seen = [];
        $source = [];
        while ($names !== []) {
            $name = array_pop($names);
            if (isset($seen[$name]) || isset(self::RAW[$name]) || isset($this->given[$name]) || in_array($name, self::NO_CALLS, true)) {
                continue;
            }
            $seen[$name] = true;
            if (isset($this->directTypes[$name])) {
                $direct = RuntimeIr::build($name, $this->directTypes[$name], $checking, $this->target);
                if ($direct !== null) {
                    $this->built[] = $direct[0];
                    array_push($names, ...$direct[1]);
                    continue;
                }
            }
            if (isset($this->directCares[$name])) {
                $direct = RuntimeIr::buildCare($name, $this->directCares[$name], $checking, $this->compares, $this->target);
                $this->built[] = $direct[0];
                array_push($names, ...$direct[1]);
                continue;
            }
            if (!isset($base[$name])) {
                $functions ??= self::functionsIn($this->source);
                if (!isset($functions[$name]) && !$hasNumbers) {
                    // Most programs need none of these.
                    $functions += self::$numberFunctions ??= self::functionsIn((string) file_get_contents(__DIR__ . '/numbers.pep'));
                    $hasNumbers = true;
                }
            }
            $body = $base[$name] ?? $functions[$name] ?? throw new \LogicException("The runtime has no {$name}.");
            $source[$name] = $body;
            // An `@` in a text, such as that of an enum, or in a comment names nothing.
            preg_match_all('/(?:"(?:[^"\\\\]++|\\\\.)*+"|\/\/[^\n]*)(*SKIP)(*FAIL)|' . Lexer::RUNTIME_NAME . '/', $body, $called);
            array_push($names, ...$called[0]);
        }

        return implode($source);
    }

    /** @return array<string, string> The source of each function, by its name. */
    private static function functionsIn(string $source): array
    {
        // Every function starts at the beginning of a line, and comments before it are not needed. One can be as
        // long as a struct has fields, and a pattern for all of it gives up on a long one.
        $functions = [];
        foreach (preg_split('/^(?=fn |\/\/)/m', $source) ?: [] as $part) {
            if (preg_match('/^fn (' . Lexer::RUNTIME_NAME . ')/', $part, $found) === 1) {
                $functions[$found[1]] = $part;
            }
        }

        return $functions;
    }

    /** @return array<string, true> */
    private static function calls(Routine $routine): array
    {
        $calls = [];
        foreach ($routine->blocks as $block) {
            foreach ($block->steps as $step) {
                if ($step instanceof Call && $step->function[0] === '@' && !isset(self::RAW[$step->function])) {
                    $calls[$step->function] = true;
                } elseif ($step instanceof Ir\FunctionAddress && $step->function[0] === '@') {
                    $calls[$step->function] = true;
                } elseif ($step instanceof Duplicate) {
                    $calls[self::copy($step->type)] = true;
                } elseif ($step instanceof Release) {
                    $calls['@release'] = true;
                } elseif ($step instanceof Ir\BuildOwned) {
                    $calls[$step->isList ? '@own_growing' : '@own'] = true;
                }
            }
        }

        return $calls;
    }

    private static function usesMemory(Routine $routine): bool
    {
        return array_any($routine->blocks, static fn(Ir\Block $block): bool => array_any(
            $block->steps,
            static fn(Ir\Step $step): bool => $step instanceof Ir\Build,
        ));
    }

    /**
     * Turns `let at = text + 8` and `@load(at)` into one step: an instruction
     * can add a fixed number to an address by itself. Only for the runtime,
     * where adding cannot overflow.
     */
    public static function foldOffsets(Routine $routine): void
    {
        if (($routine->name[0] ?? '') !== '@') {
            return;
        }
        $written = $constants = $sums = $used = [];
        foreach ($routine->blocks as $block) {
            foreach ($block->steps as $step) {
                $result = $step->writes();
                if ($result !== null) {
                    $written[$result] = ($written[$result] ?? 0) + 1;
                }
                if ($step instanceof Ir\Constant) {
                    $constants[$step->result] = $step->value;
                }
            }
        }
        $isFixed = static fn(int $value): bool => ($written[$value] ?? 0) === ($value < $routine->parameters ? 0 : 1);
        foreach ($routine->blocks as $block) {
            $steps = [];
            foreach ($block->steps as $step) {
                if ($step instanceof Ir\Calculate && $step->operator === Operator::Add) {
                    $offset = $isFixed($step->right) ? $constants[$step->right] ?? null : null;
                    if ($offset !== null && $isFixed($step->result) && $isFixed($step->left)) {
                        [$base, $more] = $sums[$step->left] ?? [$step->left, 0];
                        $sums[$step->result] = [$base, $offset + $more];
                    }
                }
                if ($step instanceof Call && isset(self::WITH_OFFSET[$step->function], $sums[$step->arguments[0]])) {
                    [$base, $offset] = $sums[$step->arguments[0]];
                    $withOffset = self::WITH_OFFSET[$step->function];
                    $added = $step->arguments[$withOffset] ?? null;
                    $existing = $added === null ? 0 : ($isFixed($added) ? $constants[$added] ?? null : null);
                    if ($existing !== null && is_int($total = $offset + $existing) && $total >= -0x80000000 && $total <= 0x7FFFFFFF) {
                        $steps[] = new Ir\Constant($constant = $routine->add(Type::int()), $total);
                        $step = new Call($step->result, $step->function, [$base, ...array_slice($step->arguments, 1, $withOffset - 1), $constant]);
                    }
                }
                $steps[] = $step;
            }
            $block->steps = $steps;
        }
        // From the back: what only an unused sum needed is unused as well.
        foreach (array_reverse($routine->blocks) as $block) {
            $used += array_fill_keys($block->ending?->reads() ?? [], true);
            foreach (array_reverse($block->steps, true) as $index => $step) {
                if ($step instanceof Ir\Calculate && isset($sums[$step->result]) && !isset($used[$step->result])) {
                    unset($block->steps[$index]);
                    continue;
                }
                $used += array_fill_keys($step->reads(), true);
            }
            $block->steps = array_values($block->steps);
        }
    }

    private function write(Type $type): void
    {
        if ($type === Type::resultOrError() || $type->function !== null || $type === Type::functionName() || $type === Type::anything() || isset($this->written[$type->name])) {
            return;
        }
        $this->written[$type->name] = true;
        if ($this->invalid > 0) {
            $this->json($type);
        }
        if ($this->readsAll) {
            $this->allJson($type);
        }
        if ($this->readsForms || $this->readsTexts || $this->readsColumns) {
            $this->form($type);
        }
        if ($this->readsColumns && $type->generic === 'json.Read') {
            $this->rowOfTexts($type);
        }
        if ($this->usesMysql) {
            $this->columns($type);
        }
        if ($this->compares) {
            $this->whole($type);
        }
        if ($type === Type::string() || !$type->isInMemory()) {
            return;
        }
        if ($type->item !== null) {
            $this->write($type->item);
            $this->list($type, $type->item);
            return;
        }
        if ($type->value !== null) {
            $this->write($type->value);
            $this->map($type, $type->value);
            return;
        }
        if ($type->inner !== null) {
            $this->write($type->inner);
            $this->maybe($type, $type->inner);
            return;
        }
        if ($type->isEnum) {
            foreach (array_merge(...array_values(array_map(array_values(...), $type->variants))) as $field) {
                $this->write($field['type']);
            }
            $this->enum($type);
            return;
        }
        foreach ($type->fields as $field) {
            $this->write($field['type']);
        }
        $this->struct($type);
    }

    private function json(Type $type): void
    {
        $read = self::name('read_json', $type);
        $this->source .= 'fn ' . self::readJson($type) . "(text: int): int {\n@json_start(text)\n{$this->takeMode()}let value = {$read}()\n"
            . "if @json_next() != -1 { @json_fail(@word(\"has something after its end\")) }\n"
            . "if @get(52) == 0 {\n@set(" . self::ERROR . ", 0)\nreturn value\n}\n"
            . 'let error = @json_error()' . "\n@set(" . self::ERROR . ", {$this->invalid})\nerror\n}\n";
        if ($type->item !== null) {
            $write = self::writeJson($type->item);
            $readItem = self::name('read_json', $type->item);
            $this->source .= 'fn ' . self::writeJson($type) . "(at: int, list: int): int {\n@store_byte(at, 91)\nlet mut to = at + 1\n"
                // Only a text looks whether there is room for it. So much is always left behind the limit that one item without any fits.
                . "for i in 0..@load(list + 8) {\nif to > @get(48) { @no_memory() }\nif i != 0 {\n@store_byte(to, 44)\nto += 1\n}\nto = {$write}(to, @item(list, i))\n}\n@store_byte(to, 93)\nto + 1\n}\n"
                // How many there will be is not known, so the list doubles when it is full.
                . "fn {$read}(): int {\nif @json_open(91, @word(\"needs a list\")) == 0 { return 0 }\nlet mut room = 8\nlet mut list = @scratch(80)\nlet mut count = 0\nlet mut more = @json_first(93)\n"
                . "while more == 1 {\nlet value = {$readItem}()\nif @get(52) != 0 { @json_item(count) }\n"
                . "if count == room {\nroom *= 2\nlet larger = @scratch(16 + room * 8)\n@copy(larger + 16, list + 16, count * 8)\nlist = larger\n}\n"
                . "@set_item(list, count, value)\ncount += 1\nmore = @json_more(93)\n}\n@store(list, 0)\n@store(list + 8, count)\nlist\n}\n";
        }
        if ($type->inner !== null) {
            $isInMemory = $type->inner->isInMemory();
            $this->source .= 'fn ' . self::writeJson($type) . "(at: int, value: int): int {\nif value == 0 {\n@copy(at, @word(\"null\") + 16, 4)\nreturn at + 4\n}\n"
                . self::writeJson($type->inner) . '(at, ' . ($isInMemory ? 'value' : '@load(value)') . ")\n}\n"
                . "fn {$read}(): int {\nif @json_next() == 110 && @json_word(@word(\"null\"), 4) == 1 { return 0 }\nlet value = " . self::name('read_json', $type->inner) . "()\nif @get(52) != 0 { return 0 }\n"
                . ($isInMemory ? 'value' : "let place = @scratch(8)\n@store(place, value)\nplace") . "\n}\n";
        }
        if ($type->value !== null) {
            $isText = $type->key === Type::string();
            $kind = $isText ? 1 : 0;
            $this->source .= 'fn ' . self::writeJson($type) . "(at: int, map: int): int {\n@store_byte(at, 123)\nlet mut to = at + 1\n"
                . "for i in 0..@load(map + 16) {\nif to > @get(48) { @no_memory() }\nlet entry = map + 32 + i * 32\nif @load(entry) >= 0 {\nif to != at + 1 {\n@store_byte(to, 44)\nto += 1\n}\n"
                // The name of a field is always a text.
                . ($isText ? 'to = @write_json_text(to, @load(entry + 8))' : "@store_byte(to, 34)\nto = @write_json_int(to + 1, @load(entry + 8))\n@store_byte(to, 34)\nto += 1")
                . "\n@store_byte(to, 58)\nto = " . self::writeJson($type->value) . "(to + 1, @load(entry + 16))\n}\n}\n@store_byte(to, 125)\nto + 1\n}\n"
                . "fn {$read}(): int {\nif @json_open(123, @word(\"needs an object\")) == 0 { return 0 }\nlet mut map = @map_new(4)\nlet mut more = @json_first(125)\nwhile more == 1 {\n"
                . "let name = @json_name()\nif name == 0 {\nmore = @json_more(125)\ncontinue\n}\n"
                . ($isText ? "let key = name\n" : self::numberAsKey())
                . 'let value = ' . self::name('read_json', $type->value) . "()\n@json_inside_key(name)\nmap = @map_with(map, key, {$kind}, value)\nmore = @json_more(125)\n}\nmap\n}\n";
        }
        if ($type->generic === 'json.Field') {
            // Where it is no field, one that is missing can only be `null`.
            $inside = $type->arguments[0];
            $this->source .= 'fn ' . self::writeJson($type) . "(at: int, value: int): int {\nif @load(value) == 2 { return " . self::writeJson($inside) . "(at, @load(value + 8)) }\n@copy(at, @word(\"null\") + 16, 4)\nat + 4\n}\n"
                . self::readField($read, self::name('read_json', $inside), "if @get(52) != 0 { return 0 }\n");
        }
        if ($type->isPlainEnum()) {
            $this->source .= 'fn ' . self::writeJson($type) . "(at: int, value: int): int { @write_json_text(at, " . self::nameOf($type) . "(value)) }\n"
                . "fn {$read}(): int {\nlet name = @read_json_text()\nif name == 0 { return 0 }\n";
            foreach ($type->shownAs() as $number => $text) {
                $this->source .= 'if @same_text(name, @word(' . self::written($text) . ")) == 1 { return " . self::variant($number) . " }\n";
            }
            $this->source .= '@json_note(0, @word(' . self::written('is none of ' . implode(', ', $type->shownAs())) . "))\n0\n}\n";
        }
        if ($type->name === 'mysql.Value') {
            $this->jsonOfValue($type);
        } elseif ($type->name === 'json.Raw') {
            $this->source .= 'fn ' . self::writeJson($type) . "(at: int, value: int): int {\nlet text = @load(value)\nif at + @load(text + 8) > @get(48) { @no_memory() }\n@write_bytes(at, text)\n}\n"
                . "fn {$read}(): int {\n@json_next()\nlet from = @get(50)\n@json_skip()\nif @get(51) == 0 { return 0 }\nlet length = @get(50) - from\n"
                // The name of a field that nobody asked for was passed over without a look at its bytes.
                . "if !@is_utf8(from, length) { return @json_fail(@word(\"is not valid UTF-8\")) }\nlet raw = @scratch(8)\n@store(raw, @copied_text(from, length))\nraw\n}\n"
                . 'fn ' . self::name('empty_json', $type) . "(): int {\nlet raw = @scratch(8)\n@store(raw, @word(\"null\"))\nraw\n}\n";
        } elseif ($type->isStruct) {
            $this->jsonOfStruct($type, $read);
        }
    }

    /** At the start of a text: whether what was asked for is this one. */
    private function takeMode(): string
    {
        return $this->isStrict ? "@set(28, @get(28) % 2 * 2)\n" : '';
    }

    /** What is done with a name that no field has. */
    private function passOver(): string
    {
        return $this->isStrict ? "if @get(28) == 2 { @json_unknown(length) } else { @json_skip() }\n" : "@json_skip()\n";
    }

    /** A `mysql.Value` is the value in it, whose type says which one it is: see std/values.pep. */
    private function jsonOfValue(Type $type): void
    {
        $write = 'fn ' . self::writeJson($type) . "(at: int, value: int): int {\nif at > @get(48) { @no_memory() }\nlet number = @load(value)\n";
        foreach (array_values($type->variants) as $number => $fields) {
            foreach ($fields as $field) {
                $write .= "if number == {$number} { return " . self::writeJson($field['type']) . "(at, @load(value + 8)) }\n";
            }
        }
        $this->source .= "{$write}@write_bytes(at, @word(\"null\"))\n}\n" . self::readValue($type, self::name('read_json', $type), static fn(Type $inside): string => self::name('read_json', $inside));
    }

    /** @param \Closure(Type): string $reader What reads a value that is in it. */
    private static function readValue(Type $type, string $name, \Closure $reader): string
    {
        $reads = "fn {$name}(): int {\nlet number = @mysql_kind(@json_next())\nif number < 0 { return @json_wrong(@word(\"needs a number, a text, true, false, null or a list of one of these\")) }\n"
            . "if number == 0 { return if @json_word(@word(\"null\"), 4) == 1 { " . self::variant(0) . " } else { @json_skip() } }\nlet mut value = 0\n";
        foreach (array_values($type->variants) as $number => $fields) {
            foreach ($fields as $field) {
                $reads .= "if number == {$number} { value = {$reader($field['type'])}() }\n";
            }
        }

        return "{$reads}let new = @scratch(16)\n@store(new, number)\n@store(new + 8, value)\nnew\n}\n";
    }

    /**
     * What reads as much as fits. Where a value is not what is needed, the reader of a number, a text or an enum gives
     * 0, as always, and whoever asked for it puts something else there: a struct what its field is when it is left out.
     */
    private function allJson(Type $type): void
    {
        $read = self::name('read_all_json', $type);
        // What is there in place of an item or a value that does not fit.
        $orNothing = static fn(Type $inside): string => 'let mut value = ' . self::readsAll($inside) . "()\nif @json_is_other() { value = " . self::nothing($inside) . " }\n";
        if ($type->generic === 'json.Read') {
            $value = $type->fields['value']['type'];
            $this->source .= 'fn ' . self::readAllJson($type) . "(text: int): int {\n@json_start(text)\n{$this->takeMode()}let value = " . self::readsAll($value) . "()\n"
                . "if @json_next() != -1 { @json_fail(@word(\"has something after its end\")) }\nif @get(51) == 0 || @json_is_other() {\n"
                . "let error = @json_error()\n@set(" . self::ERROR . ", {$this->invalid})\nreturn error\n}\n@set(" . self::ERROR . ", 0)\n"
                . "let read = @scratch(16)\n@store(read, value)\n@store(read + 8, if @get(52) == 0 { @json_no_items() } else { @load(@json_error() + 16) })\nread\n}\n";
        }
        if ($type->item !== null) {
            $this->source .= "fn {$read}(): int {\nif @json_open(91, @word(\"needs a list\")) == 0 { return 0 }\nlet mut list = @json_no_items()\nlet mut room = 0\nlet mut more = @json_first(93)\n"
                . "while more == 1 {\n{$orNothing($type->item)}let count = @load(list + 8)\nif @get(52) != 0 { @json_item(count) }\n"
                . "if count == room {\nroom = room * 2 + 8\nlet larger = @scratch(16 + room * 8)\n@copy(larger, list, 16 + count * 8)\nlist = larger\n}\n"
                . "@set_item(list, count, value)\n@store(list + 8, count + 1)\nmore = @json_more(93)\n}\nlist\n}\n";
        }
        if ($type->inner !== null) {
            $this->source .= "fn {$read}(): int {\nif @json_next() == 110 && @json_word(@word(\"null\"), 4) == 1 { return 0 }\nlet value = " . self::readsAll($type->inner) . "()\n"
                . ($type->inner->isInMemory() ? 'value' : "let place = @scratch(8)\n@store(place, value)\nplace") . "\n}\n";
        }
        if ($type->value !== null) {
            $isText = $type->key === Type::string();
            $this->source .= "fn {$read}(): int {\nif @json_open(123, @word(\"needs an object\")) == 0 { return 0 }\nlet mut map = @map_new(4)\nlet mut more = @json_first(125)\nwhile more == 1 {\n"
                . "let name = @json_name()\nif name == 0 {\nmore = @json_more(125)\ncontinue\n}\n" . ($isText ? "let key = name\n" : self::numberAsKey())
                . $orNothing($type->value) . "@json_inside_key(name)\nmap = @map_with(map, key, " . (int) $isText . ", value)\nmore = @json_more(125)\n}\nmap\n}\n";
        }
        if ($type->generic === 'json.Field') {
            $this->source .= self::readField($read, self::readsAll($type->arguments[0]), '');
        }
        if ($type->name === 'mysql.Value') {
            $this->source .= self::readValue($type, $read, self::readsAll(...));
        }
        if ($type->isStruct && $type->name !== 'json.Raw') {
            $this->allOfStruct($type, $read);
        }
    }

    /** Reads a `json.Field`, with what reads its value. */
    private static function readField(string $name, string $value, string $check): string
    {
        return "fn {$name}(): int {\nif @json_next() == 110 && @json_word(@word(\"null\"), 4) == 1 { return " . self::variant(1) . " }\n"
            . "let value = {$value}()\n{$check}let field = @scratch(16)\n@store(field, 2)\n@store(field + 8, value)\nfield\n}\n";
    }

    /** Whether a field of this type can be left out in JSON when the program does not say what it is then. */
    private static function mayBeMissing(Type $type): bool
    {
        return $type->inner !== null || $type->generic === 'json.Field';
    }

    private function allOfStruct(Type $type, string $read): void
    {
        $variables = $keys = $missing = $fill = $empty = '';
        foreach (array_keys($type->fields) as $number => $name) {
            $field = $type->fields[$name];
            $without = $field['default'] === null ? self::nothing($field['type']) : self::default($type, $name) . '()';
            $variables .= "let mut f{$number} = 0\nlet mut has{$number} = 0\n";
            $keys .= 'if length == ' . strlen($name) . " && @equal(@get(55), @word(\"{$name}\") + 16, " . strlen($name) . ") == 1 {\n"
                . "f{$number} = " . self::readsAll($field['type']) . "()\nif @json_is_other() { f{$number} = {$without} }\nhas{$number} = 1\n@json_inside(@word(\"{$name}\"))\nmore = @json_more(125)\ncontinue\n}\n";
            $missing .= "if has{$number} == 0 {\nf{$number} = {$without}\n"
                . ($field['default'] !== null || self::mayBeMissing($field['type']) ? '' : "@json_note(@word(\"{$name}\"), @word(\"is missing\"))\n") . "}\n";
            $fill .= '@store(new + ' . 8 * $number . ", f{$number})\n";
            $empty .= '@store(new + ' . 8 * $number . ", {$without})\n";
        }
        $new = 'let new = @scratch(' . 8 * max(1, count($type->fields)) . ")\n";
        $this->source .= "fn {$read}(): int {\nif @json_open(123, @word(\"needs an object\")) == 0 { return 0 }\n{$variables}let mut more = @json_first(125)\nwhile more == 1 {\nlet length = @json_key()\n"
            . "{$keys}{$this->passOver()}more = @json_more(125)\n}\nif @get(51) == 0 { return 0 }\n{$missing}{$new}{$fill}new\n}\n"
            . 'fn ' . self::name('empty_json', $type) . "(): int {\n{$new}{$empty}new\n}\n";
    }

    /**
     * What reads a query or a form into a struct. First it goes through the text and keeps what each field gets: the last text
     * with its name, or for a list all of them. Then it makes the values, so that what is wrong comes in the order of the fields.
     */
    private function form(Type $type): void
    {
        if ($type->isPlainEnum()) {
            $this->source .= 'fn ' . self::name('form', $type) . "(text: int, field: int, index: int): int {\n";
            foreach ($type->shownAs() as $number => $text) {
                $this->source .= 'if @same_text(text, @word(' . self::written($text) . ")) == 1 { return " . self::variant($number) . " }\n";
            }
            $this->source .= '@form_wrong(text, field, index, @word(' . self::written('is none of ' . implode(', ', $type->shownAs())) . "))\n}\n";
        }
        $struct = $type->generic === 'json.Read' ? $type->fields['value']['type'] : null;
        if ($struct?->isStruct !== true || !($this->readsForms || $this->readsTexts)) {
            return;
        }
        $variables = $names = $values = $fill = $given = '';
        // How the code asks whether a `string?` is there, for a query, and for options, where an empty one is.
        $maybe = [];
        foreach (array_keys($struct->fields) as $number => $name) {
            $field = $struct->fields[$name];
            $one = $field['type']->inner ?? $field['type'];
            $item = $one->item ?? $one;
            $length = strlen($name);
            $isName = "(length == {$length} && @equal(name, @word(\"{$name}\") + 16, {$length}) == 1)";
            $variables .= "let mut f{$number} = 0\n";
            $given .= "let mut f{$number} = @load(texts + " . 8 * $number . ")\n";
            $names .= $one->item === null
                ? "if {$isName} {\nf{$number} = @form_value(mark, from, part, size)\ncontinue\n}\n"
                : "if {$isName} || (length == {$length} + 2 && @equal(name, @word(\"{$name}[]\") + 16, {$length} + 2) == 1) {\nf{$number} = @form_add(f{$number}, @form_value(mark, from, part, size))\ncontinue\n}\n";
            // An empty one is what a form sends for a field that nobody has filled in. Only a `string` can be that.
            $isThere = static fn(string $text): string => $item === Type::string() && ($one->item !== null || $field['type']->inner === null) ? "{$text} != 0" : "{$text} != 0 && @load({$text} + 8) != 0";
            if ($field['type']->inner === Type::string()) {
                $maybe["if {$isThere("f{$number}")} {"] = "if f{$number} != 0 {";
            }
            $read = self::name('form', $item);
            $without = $field['default'] === null ? self::nothing($field['type']) : self::default($struct, $name) . '()';
            $isNeeded = $field['default'] === null && $field['type']->inner === null && $one->item === null;
            $value = static fn(Type $of, string $place): string => $of->isInMemory() ? $place : "@load({$place})";
            $values .= $one->item === null
                ? "if {$isThere("f{$number}")} {\nlet place = {$read}(f{$number}, @word(\"{$name}\"), -1)\nf{$number} = if place == 0 { {$without} } else { {$value($field['type'], 'place')} }\n} else {\n"
                    . ($isNeeded ? "@form_note(@word(\"{$name}\"), @word(\"is missing\"))\n" : '') . "f{$number} = {$without}\n}\n"
                : "if f{$number} != 0 {\nlet mut count = 0\nfor i in 0..@load(f{$number} + 8) {\nlet one = @item(f{$number}, i)\nif {$isThere('one')} {\nlet place = {$read}(one, @word(\"{$name}\"), count)\n"
                    . "@set_item(f{$number}, count, if place == 0 { " . self::nothing($item) . " } else { {$value($item, 'place')} })\ncount += 1\n}\n}\n@store(f{$number} + 8, count)\nif count == 0 { f{$number} = 0 }\n}\n"
                    . "if f{$number} == 0 { f{$number} = {$without} }\n";
            $fill .= '@store(new + ' . 8 * $number . ", f{$number})\n";
        }
        $values .= 'let new = @scratch(' . 8 * count($struct->fields) . ")\n{$fill}"
            . "let read = @scratch(16)\n@store(read, new)\n@store(read + 8, if @get(52) == 0 { @json_no_items() } else { @load(@json_error() + 16) })\nread\n}\n";
        if ($this->readsTexts) {
            $this->source .= 'fn ' . self::readTexts($type) . "(texts: int): int {\n@json_start(@word(\"\"))\n{$given}" . strtr($values, $maybe);
        }
        $this->source .= !$this->readsForms ? '' : 'fn ' . self::readForm($type) . "(text: int): int {\n@json_start(text)\n{$variables}let mut at = text + 16\nlet end = at + @load(text + 8)\nwhile at < end {\n"
            . "let from = at\nlet size = @find_byte(at, 38, end - at)\nat += size + 1\nlet part = @find_byte(from, 61, size)\nlet mark = @get(0)\nlet decoded = @url_decoded(from, part, 1)\n"
            . "let name = decoded + 16\nlet length = @load(decoded + 8)\n{$names}@release(mark)\n}\n{$values}";
    }

    /**
     * What makes a row of SQLite out of the text of each column, 0 for a NULL. When something is wrong, `value` is not whole and
     * may not be touched.
     */
    private function rowOfTexts(Type $type): void
    {
        $row = $type->fields['value']['type'];
        $values = $fill = '';
        foreach (self::columnsOf($row) as $name => ['type' => $field, 'default' => $default]) {
            $number = substr_count($fill, "\n");
            $inner = $field->inner ?? $field;
            $values .= "let mut f{$number} = @load(texts + " . 8 * $number . ")\nif f{$number} != 0 {\n";
            if (!self::isSimple($inner)) {
                // Reading JSON begins with a list of problems of its own.
                $values .= "let noted = @get(52)\nlet value = " . self::readJson($inner) . "(f{$number})\nlet problem = if @get(" . self::ERROR . ") != 0 { @column_problem(value) } else { 0 }\n"
                    . '@set(' . self::ERROR . ", 0)\n@json_start(@word(\"\"))\n@set(52, noted)\n"
                    . "if problem != 0 { @form_note(@word(\"{$name}\"), @part(problem, 2, @load(problem + 8))) }\nf{$number} = value\n";
            } elseif ($inner !== Type::string()) {
                // A text can be any bytes, so it stays as it is.
                $values .= 'let place = ' . self::name('form', $inner) . "(f{$number}, @word(\"{$name}\"), -1)\nf{$number} = " . ($field->isInMemory() ? 'place' : 'if place == 0 { 0 } else { @load(place) }') . "\n";
            }
            $values .= '}' . match (true) {
                $default !== null => " else { f{$number} = " . self::default($row->inner ?? $row, $name) . '() }',
                $field->inner === null => " else { @form_note(@word(\"{$name}\"), @word(\"is null\")) }",
                default => '',
            } . "\n";
            $fill .= '@store(new + ' . 8 * $number . ", f{$number})\n";
        }
        $isStruct = ($row->inner ?? $row)->isStruct;
        $this->source .= 'fn ' . self::readColumns($type) . "(texts: int): int {\n@json_start(@word(\"\"))\n{$values}"
            . ($isStruct ? 'let new = @scratch(' . 8 * substr_count($fill, "\n") . ")\n{$fill}" : "let new = f0\n")
            . "let read = @scratch(16)\n@store(read, new)\n@store(read + 8, if @get(52) == 0 { @json_no_items() } else { @load(@json_error() + 16) })\nread\n}\n";
    }

    /** The function that reads as much of a value as fits. What has no parts either fits or not. */
    private static function readsAll(Type $type): string
    {
        return self::name($type->isPlainEnum() || !$type->isInMemory() || $type === Type::string() || $type->name === 'json.Raw' ? 'read_json' : 'read_all_json', $type);
    }

    /** What a value is where JSON has nothing for it, and the program does not say what then. */
    private static function nothing(Type $type): string
    {
        return match (true) {
            $type === Type::string() => '@word("")',
            $type->isEnum => self::variant(0),
            $type->item !== null => '@json_no_items()',
            $type->value !== null => '@map_new(4)',
            $type->isStruct => self::name('empty_json', $type) . '()',
            default => '0',
        };
    }

    /** The key of a map with numbers, out of the `name` of a field. */
    private static function numberAsKey(): string
    {
        return "let number = @to_int(name)\nif number == 0 {\n@json_wrong(@word(\"needs a whole number as its name\"))\n@json_inside_key(name)\nmore = @json_more(125)\ncontinue\n}\nlet key = @load(number)\n";
    }

    /**
     * The address of a variant without data. It has to be part of the program, where nothing copies
     * or frees it, and hold the number of the variant. The length of a fixed text is such a word.
     */
    private static function variant(int $number): string
    {
        return '@word("' . str_repeat('.', $number) . '") + 8';
    }

    /** A text as it stands in a program. */
    private static function written(string $text): string
    {
        return '"' . strtr($text, ['\\' => '\\\\', '"' => '\"', '{' => '\{', "\n" => '\n', "\t" => '\t', "\r" => '\r']) . '"';
    }

    /** What stands in a column for a value that is neither a number nor a text, and back. */
    private function columns(Type $type): void
    {
        if (self::isTextInColumn($type)) {
            $inner = $type->inner ?? $type;
            $this->source .= 'fn ' . self::toColumn($type) . "(value: int): int {\nif value == 0 { return 0 }\n"
                . ($inner->isPlainEnum() ? self::nameOf($inner) . '(value)' : '@end_json(' . self::writeJson($inner) . '(@begin_json(), value))') . "\n}\n";
            $this->source .= 'fn ' . self::name('column', $type) . "(text: int, name: int): int {\nif text == 0 { return 0 }\n";
            if ($inner->isPlainEnum()) {
                foreach ($inner->shownAs() as $number => $text) {
                    $this->source .= 'if @same_text(text, @word(' . self::written($text) . ")) == 1 { return " . self::variant($number) . " }\n";
                }
                $this->source .= '@column_stop(name, @join(@join(@word("` has `"), text), @word(' . self::written('`, which is none of ' . implode(', ', $inner->shownAs()) . '.') . ")))\n0\n}\n";
            } else {
                $this->source .= 'let value = ' . self::readJson($inner) . "(text)\nif @get(" . self::ERROR . ") != 0 { @column_stop(name, @column_problem(value)) }\nvalue\n}\n";
            }
        }
        $row = $type->item ?? $type;
        if (!self::hasTextInColumn($row)) {
            return;
        }
        if ($type->item !== null) {
            $this->source .= 'fn ' . self::fromColumns($type) . "(rows: int): int {\nfor i in 0..@load(rows + 8) { @set_item(rows, i, " . self::fromColumns($row) . "(@item(rows, i))) }\nrows\n}\n";
        } elseif (!$type->isStruct) {
            $this->source .= 'fn ' . self::fromColumns($type) . '(text: int): int { ' . self::name('column', $type) . "(text, @word(\"\")) }\n";
        } else {
            // 0 when there was no row, and then the number of that error has to stay.
            $this->source .= 'fn ' . self::fromColumns($type) . "(row: int): int {\nif row == 0 { return 0 }\n";
            foreach (array_keys($type->fields) as $index => $name) {
                $field = $type->fields[$name]['type'];
                if (self::isTextInColumn($field)) {
                    $this->source .= '@store(row + ' . 8 * $index . ', ' . self::name('column', $field) . '(@load(row + ' . 8 * $index . "), @word(\"{$name}\")))\n";
                }
            }
            $this->source .= "row\n}\n";
        }
    }

    /** Compares two values, going through all that is in them. */
    private function whole(Type $type): void
    {
        if (!$type->isInMemory() || $type === Type::string()) {
            // Those are in runtime.pep.
            return;
        }
        foreach (array_keys($this->showing) as $file) {
            $this->shownIn($file, $type);
        }
        $same = 'fn ' . self::same($type) . "(a: int, b: int): int {\n";
        if ($type->item !== null) {
            $isPlain = $type->item === Type::int() || $type->item === Type::bool() || ($type->item->function !== null && !$type->item->isInMemory());
            $same .= "let length = @load(a + 8)\nif length != @load(b + 8) { return 0 }\n" . ($isPlain
                ? "@equal(a + 16, b + 16, length * 8)\n"
                : 'for i in 0..length { if !(' . self::areSame($type->item, '@item(a, i)', '@item(b, i)') . ") { return 0 } }\n1\n");
            $this->source .= 'fn ' . self::find($type) . "(list: int, item: int): int {\n"
                . 'for i in 0..@load(list + 8) { if ' . self::areSame($type->item, '@item(list, i)', 'item') . " { return i } }\n-1\n}\n";
        } elseif ($type->value !== null) {
            $kind = $type->key === Type::string() ? 1 : 0;
            $same .= "if @load(a + 8) != @load(b + 8) { return 0 }\nfor i in 0..@load(a + 16) {\nlet entry = a + 32 + i * 32\nif @load(entry) < 0 { continue }\n"
                . "let other = @map_entry(b, @load(entry), @load(entry + 8), {$kind})\nif other == 0 { return 0 }\n"
                . 'if !(' . self::areSame($type->value, '@load(entry + 16)', '@load(other + 16)') . ") { return 0 }\n}\n1\n";
        } elseif ($type->inner !== null) {
            $isInMemory = $type->inner->isInMemory();
            $same .= "if a == 0 || b == 0 { return if a == b { 1 } else { 0 } }\nif " . ($isInMemory ? self::areSame($type->inner, 'a', 'b') : self::areSame($type->inner, '@load(a)', '@load(b)')) . " { 1 } else { 0 }\n";
        } elseif ($type->isEnum) {
            $same .= "let number = @load(a)\nif number != @load(b) { return 0 }\n";
            foreach (array_values($type->variants) as $number => $fields) {
                $same .= $fields === [] ? '' : "if number == {$number} {\n" . self::sameFields($fields, 8) . "}\n";
            }
            $same .= "1\n";
        } else {
            $same .= self::sameFields($type->fields, 0) . "1\n";
        }
        $this->source .= "{$same}}\n";
    }

    /** Writes a value for a message, as it could stand in this file: its structs and enums have another name in each. */
    private function shownIn(int $file, Type $type): void
    {
        $show = static fn(Type $of): string => self::show($of, $file);
        // What has no end of its own, a number or a name, fits behind the limit. All else looks whether it is still before it.
        $source = "fn {$show($type)}(at: int, value: int): int {\nlet mut to = at\nif to > @get(48) { @no_memory() }\n";
        if ($type->item !== null) {
            $source .= "for i in 0..@load(value + 8) {\nif to > @get(48) { @no_memory() }\nto = @write_bytes(to, @word(if i == 0 { \"[\" } else { \", \" }))\nto = {$show($type->item)}(to, @item(value, i))\n}\n"
                . "@write_bytes(to, @word(if to == at { \"[]\" } else { \"]\" }))\n";
        } elseif ($type->value !== null) {
            $source .= "for i in 0..@load(value + 16) {\nlet entry = value + 32 + i * 32\nif @load(entry) < 0 { continue }\nif to > @get(48) { @no_memory() }\nto = @write_bytes(to, @word(if to == at { \"[\" } else { \", \" }))\n"
                . "to = {$show($type->key ?? $type)}(to, @load(entry + 8))\nto = @write_bytes(to, @word(\": \"))\nto = {$show($type->value)}(to, @load(entry + 16))\n}\n"
                . "@write_bytes(to, @word(if to == at { \"[]\" } else { \"]\" }))\n";
        } elseif ($type->inner !== null) {
            $source .= "if value == 0 { return @write_bytes(to, @word(\"none\")) }\n{$show($type->inner)}(to, " . ($type->inner->isInMemory() ? 'value' : '@load(value)') . ")\n";
        } else {
            // `Page { ... }` for a `Page<Link>`, as it is written.
            $name = strstr($type->name, '<', true) ?: $type->name;
            $name = $this->program?->inWordsOfFile($file, $name) ?? $name;
            if ($type->isEnum) {
                $source .= "let number = @load(value)\n";
                foreach (array_keys($type->variants) as $number => $variant) {
                    $source .= "if number == {$number} {\n" . self::showFields("{$name}.{$variant}", $type->variants[$variant], 8, $file) . "return to\n}\n";
                }
            } else {
                $source .= self::showFields($name, $type->fields, 0, $file);
            }
            $source .= "to\n";
        }
        $this->source .= "{$source}}\n";
    }

    private static function areSame(Type $type, string $a, string $b): string
    {
        return $type === Type::int() || $type === Type::bool() || ($type->function !== null && !$type->isInMemory()) ? "{$a} == {$b}" : self::same($type) . "({$a}, {$b}) == 1";
    }

    /** @param array<string, array{type: Type, default: ?Ast\Expression}> $fields */
    private static function sameFields(array $fields, int $first): string
    {
        $source = '';
        foreach (array_values($fields) as $index => $field) {
            $at = $first + 8 * $index;
            $source .= 'if !(' . self::areSame($field['type'], "@load(a + {$at})", "@load(b + {$at})") . ") { return 0 }\n";
        }

        return $source;
    }

    /** @param array<string, array{type: Type, default: ?Ast\Expression}> $fields */
    private static function showFields(string $name, array $fields, int $first, int $file): string
    {
        $source = '';
        $before = $name . ' { ';
        $unchecked = 0;
        foreach (array_keys($fields) as $index => $field) {
            // Names and numbers look at no limit themselves: after 16,000 bytes of them this does.
            $unchecked += strlen($before . $field) + 42;
            if ($unchecked > 16000) {
                $source .= "if to > @get(48) { @no_memory() }\n";
                $unchecked = 0;
            }
            $source .= 'to = @write_bytes(to, @word(' . self::written("{$before}{$field}: ") . "))\nto = " . self::show($fields[$field]['type'], $file) . '(to, @load(value + ' . $first + 8 * $index . "))\n";
            $before = ', ';
        }

        return $source . 'to = @write_bytes(to, @word(' . self::written($fields === [] ? $name : ' }') . "))\n";
    }

    private function jsonOfStruct(Type $type, string $read): void
    {
        // A struct in a struct in a struct has no list or text between that would look at the limit, so each does at its start. Behind
        // the limit is room for 65,536 bytes: names and numbers of more than a quarter of that get a look of their own.
        $write = 'fn ' . self::writeJson($type) . "(at: int, value: int): int {\nlet mut to = at\nif to > @get(48) { @no_memory() }\n";
        $variables = $keys = $missing = $fill = '';
        $number = $unchecked = 0;
        // With a field that can be left out, only what is written already says whether a comma comes first.
        $hasGaps = array_any($type->fields, static fn(array $field): bool => $field['type']->generic === 'json.Field');
        $write .= $hasGaps ? "@store_byte(to, 123)\nto += 1\n" : '';
        foreach ($type->fields as $name => $field) {
            $key = ($hasGaps ? '' : ($number === 0 ? '{' : ',')) . "\"{$name}\":";
            $one = '@copy(to, @word("' . addcslashes($key, '"{') . '") + 16, ' . strlen($key) . ")\nto += " . strlen($key) . "\n"
                . 'to = ' . self::writeJson($field['type']) . '(to, @load(value + ' . 8 * $number . "))\n";
            $unchecked += strlen($key) + 40;
            if ($unchecked > 16000) {
                // Before the question whether the field is there: one that is left out would leave the look out too.
                $write .= "if to > @get(48) { @no_memory() }\n";
                $unchecked = 0;
            }
            $one = $hasGaps ? "if @load_byte(to - 1) != 123 {\n@store_byte(to, 44)\nto += 1\n}\n{$one}" : $one;
            $write .= $field['type']->generic === 'json.Field' ? 'if @load(@load(value + ' . 8 * $number . ")) != 0 {\n{$one}}\n" : $one;
            $variables .= "let mut f{$number} = 0\nlet mut has{$number} = 0\n";
            // One after the other, not inside each other as with `else if`: there may be hundreds.
            $keys .= 'if length == ' . strlen($name) . " && @equal(@get(55), @word(\"{$name}\") + 16, " . strlen($name) . ") == 1 {\n"
                . "f{$number} = " . self::name('read_json', $field['type']) . "()\nhas{$number} = 1\n@json_inside(@word(\"{$name}\"))\nmore = @json_more(125)\ncontinue\n}\n";
            $missing .= "if has{$number} == 0 { " . match (true) {
                $field['default'] !== null => "f{$number} = " . self::default($type, $name) . '()',
                // What may be missing in the struct may be missing in the text.
                self::mayBeMissing($field['type']) => "f{$number} = " . self::nothing($field['type']),
                default => "@json_note(@word(\"{$name}\"), @word(\"is missing\"))",
            } . " }\n";
            $fill .= '@store(new + ' . 8 * $number . ", f{$number})\n";
            $number++;
        }
        $write .= $number === 0 ? "@store_byte(to, 123)\nto += 1\n" : '';
        $this->source .= "{$write}@store_byte(to, 125)\nto + 1\n}\n"
            . "fn {$read}(): int {\nif @json_open(123, @word(\"needs an object\")) == 0 { return 0 }\n{$variables}let mut more = @json_first(125)\nwhile more == 1 {\nlet length = @json_key()\n"
            . "{$keys}{$this->passOver()}more = @json_more(125)\n}\nif @get(51) == 0 { return 0 }\n{$missing}"
            . 'let new = @scratch(' . 8 * max(1, $number) . ")\n{$fill}new\n}\n";
    }

    private function list(Type $type, Type $item): void
    {
        foreach (['keep', 'copy', 'save', 'free'] as $work) {
            $this->directTypes[self::name($work, $type)] = $type;
        }
        // The last item leaves owned memory, and what it had there is free.
        $last = '@item(list, length - 1)';
        $this->source .= 'fn ' . self::pop($type) . "(place: int): int {\nlet list = @load(place)\nlet length = @load(list + 8)\nif length == 0 { return 0 }\n@store(list + 8, length - 1)\n"
            . ($item->isInMemory()
                ? "let last = {$last}\nlet new = " . self::copy($item) . "(last)\n" . self::free($item) . "(last)\nnew\n}\n"
                : "let new = @scratch(8)\n@store(new, {$last})\nnew\n}\n");
        if (isset($this->calls[self::remove($type)])) {
            $this->source .= 'fn ' . self::remove($type) . "(place: int, at: int): int {\nlet list = @load(place)\nif at < 0 || at >= @load(list + 8) { return 0 }\nlet item = @item(list, at)\n"
                . ($item->isInMemory() ? 'let new = ' . self::copy($item) . "(item)\n" . self::free($item) . "(item)\n" : "let new = @maybe_number(item)\n")
                . "@close_gap(list, at)\nnew\n}\n";
        }
    }

    /** Copies are without the places of what was removed, and so may be smaller. */
    private function map(Type $type, Type $value): void
    {
        $isText = $type->key === Type::string();
        foreach ([
            ['keep', '@own_growing(size)', self::keep(...), 'new'],
            ['copy', '@scratch(size)', self::copy(...), 'new'],
            ['save', '@scratch(size)', self::save(...), 'new - @get(5)'],
        ] as [$work, $memory, $each, $result]) {
            $this->source .= 'fn ' . self::name($work, $type) . "(map: int): int {\n"
                . ($work === 'save' ? "if @stays(map) { return map }\n" : '')
                . "let room = @map_room(@load(map + 8))\nlet size = @map_size(room)\nlet new = {$memory}\n"
                . ($work === 'keep' ? '' : "@store(new, 0)\n")
                . "@map_clear(new, room)\n" . ($this->checking !== 0 ? "@set(3, @get(3) + size)\n" : '') . "for i in 0..@load(map + 16) {\nlet entry = map + 32 + i * 32\nlet hash = @load(entry)\n"
                . 'if hash >= 0 { @map_add(new, hash, ' . ($isText ? $each(Type::string()) . '(@load(entry + 8))' : '@load(entry + 8)') . ', '
                . ($value->isInMemory() ? "{$each($value)}(@load(entry + 16))" : '@load(entry + 16)') . ") }\n}\n{$result}\n}\n";
        }
        // The value leaves owned memory, as with `pop`.
        $freeKey = $isText ? "@free_text(@load(entry + 8))\n" : '';
        $take = $isText ? '@map_take_text' : '@map_take_int';
        $this->source .= 'fn ' . self::remove($type) . "(place: int, key: int): int {\nlet entry = {$take}(@load(place), key)\nif entry == 0 { return 0 }\n"
            . ($value->isInMemory()
                ? "let last = @load(entry + 16)\nlet new = " . self::copy($value) . "(last)\n" . self::free($value) . "(last)\n"
                : "let new = @scratch(8)\n@store(new, @load(entry + 16))\n")
            . "{$freeKey}new\n}\n";
        $this->source .= 'fn ' . self::free($type) . "(map: int) {\nif map == 0 { return }\n"
            . ($isText || $value->isInMemory()
                ? "for i in 0..@load(map + 16) {\nlet entry = map + 32 + i * 32\nif @load(entry) >= 0 {\n{$freeKey}" . ($value->isInMemory() ? self::free($value) . "(@load(entry + 16))\n" : '') . "}\n}\n"
                : '')
            . "@disown(map, @load(map))\n}\n";
    }

    /** One that is missing is 0, which every one of these has to leave alone. */
    private function maybe(Type $type, Type $inner): void
    {
        foreach (['keep', 'copy', 'save', 'free'] as $work) {
            $this->directTypes[self::name($work, $type)] = $type;
        }
    }

    /** The number of the variant, and then its fields. Without fields it is part of the program, and never copied or freed. */
    private function enum(Type $type): void
    {
        if ($type->isPlainEnum()) {
            $this->source .= 'fn ' . self::nameOf($type) . "(value: int): int {\nlet number = @load(value)\n";
            foreach ($type->shownAs() as $number => $text) {
                $this->source .= "if number == {$number} { return @word(" . self::written($text) . ") }\n";
            }
            $this->source .= "@word(\"\")\n}\n";
        }
        foreach (['keep', 'copy', 'save', 'free'] as $work) {
            $this->directTypes[self::name($work, $type)] = $type;
        }
    }

    private function struct(Type $type): void
    {
        foreach (['keep', 'copy', 'save', 'free'] as $work) {
            $this->directTypes[self::name($work, $type)] = $type;
        }
    }
}
