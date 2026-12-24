<?php

declare(strict_types=1);

namespace Ceb;

use Ceb\Ir\Call;
use Ceb\Ir\Duplicate;
use Ceb\Ir\Release;
use Ceb\Ir\Routine;

/**
 * The runtime is written in Ceb, in runtime.ceb. The functions that copy and
 * free each type of a program are written here, also in Ceb.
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
        '@copy' => [3, false],
        '@fill' => [3, false],
        '@equal' => [3, true],
        '@find_byte' => [3, true],
        '@log2' => [1, true],
        '@double' => [2, true],
        '@get' => [1, true],
        '@set' => [2, false],
        '@syscall' => [7, true],
        '@no_memory' => [0, false],
    ];

    /** The word that says which error a function failed with, or 0. */
    public const int ERROR = 6;

    /** Those that may get one more argument, a fixed number to add to the address, and with how many they come. */
    public const array WITH_OFFSET = ['@load' => 1, '@store' => 2, '@load_byte' => 1, '@store_byte' => 2];

    /** @var array<string, true> */
    private array $written = [];

    private string $source = '';

    /** Copies into owned memory. */
    public static function keep(Type $type): string
    {
        return self::name('keep', $type);
    }

    public static function free(Type $type): string
    {
        return self::name('free', $type);
    }

    public static function isKeep(string $function): bool
    {
        return str_starts_with($function, '@keep_');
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

    private static function name(string $work, Type $type): string
    {
        if ($type === Type::string()) {
            return "@{$work}_text";
        }

        return $type->item !== null ? self::name($work, $type->item) . '_list' : "@{$work}_{$type->name}";
    }

    /**
     * The runtime functions that these routines need, and those that they need.
     *
     * @param list<Routine> $routines
     * @return list<Routine>
     */
    public static function routines(array $routines, int $checking): array
    {
        $runtime = new self();
        $calls = [];
        foreach ($routines as $routine) {
            foreach ($routine->types as $type) {
                $runtime->write($type);
            }
            $calls += self::calls($routine);
        }
        // Making something in scratch memory needs no function, but the memory itself.
        if ($calls === [] && !array_any($routines, self::usesMemory(...))) {
            return [];
        }
        $calls += ['@start' => true] + ($checking === 0 ? [] : ['@report' => true]);

        $source = $runtime->needed(array_keys($calls), $checking);
        $lexer = new Lexer($source, true);
        $parser = new Parser($lexer->tokens());
        $script = $parser->script();
        $checker = new Checker(array_map(static fn(array $raw): Signature => new Signature(
            array_fill(0, $raw[0], Type::int()),
            $raw[1] ? Type::int() : Type::nothing(),
        ), self::RAW));
        $checked = $checker->check($script);
        foreach ([...$lexer->problems, ...$parser->problems, ...$checker->problems] as $problem) {
            throw new \LogicException("runtime:{$problem->position->line}: {$problem->getMessage()}");
        }
        $needed = array_slice((new Lowering($checked))->lower(), 1);
        foreach ($needed as $routine) {
            Memory::manage($routine, false);
            self::foldOffsets($routine);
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
        $all = str_replace('CHECKING', (string) $checking, file_get_contents(__DIR__ . '/runtime.ceb') . $this->source);
        // Every function starts at the beginning of a line, and comments before it are not needed.
        preg_match_all('/^fn (@\w+).*?(?=^(?:fn|\/\/)|\z)/ms', $all, $found);
        $functions = array_combine($found[1], $found[0]);
        $source = [];
        while ($names !== []) {
            $name = array_pop($names);
            if (isset($source[$name]) || isset(self::RAW[$name])) {
                continue;
            }
            $source[$name] = $functions[$name] ?? throw new \LogicException("The runtime has no {$name}.");
            preg_match_all('/@\w+/', $source[$name], $called);
            array_push($names, ...$called[0]);
        }

        return implode($source);
    }

    /** @return array<string, true> */
    private static function calls(Routine $routine): array
    {
        $calls = [];
        foreach ($routine->blocks as $block) {
            foreach ($block->steps as $step) {
                if ($step instanceof Call && $step->function[0] === '@' && !isset(self::RAW[$step->function])) {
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
    private static function foldOffsets(Routine $routine): void
    {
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
                    $steps[] = new Ir\Constant($constant = $routine->add(Type::int()), $offset);
                    $step = new Call($step->result, $step->function, [$base, ...array_slice($step->arguments, 1), $constant]);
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
        if ($type === Type::string() || $type === Type::resultOrError() || !$type->isInMemory() || isset($this->written[$type->name])) {
            return;
        }
        $this->written[$type->name] = true;
        if ($type->item !== null) {
            $this->write($type->item);
            $this->list($type, $type->item);
            return;
        }
        foreach ($type->fields as $field) {
            $this->write($field['type']);
        }
        $this->struct($type);
    }

    private function list(Type $type, Type $item): void
    {
        foreach ([
            ['keep', '@own_growing(size)', self::keep(...), 'new'],
            ['copy', '@scratch(size)', self::copy(...), 'new'],
            ['save', '@scratch(size)', self::save(...), 'new - @get(5)'],
        ] as [$work, $memory, $each, $result]) {
            $items = $item->isInMemory()
                ? "for i in 0..length { @set_item(new, i, {$each($item)}(@item(list, i))) }\n@set(3, @get(3) + length * 8)"
                : '@copy_bytes(new + 16, list + 16, length * 8)';
            $this->source .= 'fn ' . self::name($work, $type) . "(list: int): int {\n"
                . ($work === 'save' ? "if @stays(list) { return list }\n" : '')
                . "let length = @load(list + 8)\nlet size = 16 + length * 8\nlet new = {$memory}\n"
                . ($work === 'keep' ? '' : "@store(new, 0)\n")
                . "@store(new + 8, length)\n{$items}\n{$result}\n}\n";
        }
        $this->source .= 'fn ' . self::free($type) . "(list: int) {\nif list == 0 { return }\n"
            . ($item->isInMemory() ? 'for i in 0..@load(list + 8) { ' . self::free($item) . "(@item(list, i)) }\n" : '')
            . "@disown(list, @load(list))\n}\n";
    }

    private function struct(Type $type): void
    {
        // A struct without fields still needs an address of its own.
        $size = max(1, count($type->fields)) * 8;
        foreach ([
            ['keep', "@own({$size})", self::keep(...), 'new'],
            ['copy', "@scratch({$size})", self::copy(...), 'new'],
            ['save', "@scratch({$size})", self::save(...), 'new - @get(5)'],
        ] as [$work, $memory, $each, $result]) {
            $this->source .= 'fn ' . self::name($work, $type) . "(old: int): int {\n"
                . ($work === 'save' ? "if @stays(old) { return old }\n" : '')
                . "let new = {$memory}\n@set(3, @get(3) + {$size})\n";
            foreach (array_values($type->fields) as $index => $field) {
                $offset = $index * 8;
                $value = "@load(old + {$offset})";
                $this->source .= "@store(new + {$offset}, " . ($field['type']->isInMemory() ? "{$each($field['type'])}({$value})" : $value) . ")\n";
            }
            $this->source .= "{$result}\n}\n";
        }
        $this->source .= 'fn ' . self::free($type) . "(old: int) {\nif old == 0 { return }\n";
        foreach (array_values($type->fields) as $index => $field) {
            if ($field['type']->isInMemory()) {
                $this->source .= self::free($field['type']) . '(@load(old + ' . $index * 8 . "))\n";
            }
        }
        $this->source .= "@disown(old, {$size})\n}\n";
    }
}
