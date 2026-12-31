<?php

declare(strict_types=1);

namespace Pep;

use Pep\Ast\Assert;
use Pep\Ast\AssertFails;
use Pep\Ast\Assignment;
use Pep\Ast\Binary;
use Pep\Ast\Boolean;
use Pep\Ast\CallValue;
use Pep\Ast\CatchFailures;
use Pep\Ast\Compare;
use Pep\Ast\Decimal;
use Pep\Ast\Declaration;
use Pep\Ast\Defer;
use Pep\Ast\EnumDeclaration;
use Pep\Ast\Expression;
use Pep\Ast\Fail;
use Pep\Ast\Field;
use Pep\Ast\ForItem;
use Pep\Ast\ForRange;
use Pep\Ast\FunctionDeclaration;
use Pep\Ast\FunctionOf;
use Pep\Ast\IfElse;
use Pep\Ast\IfLet;
use Pep\Ast\Integer;
use Pep\Ast\Invert;
use Pep\Ast\Item;
use Pep\Ast\Leave;
use Pep\Ast\ListOf;
use Pep\Ast\MapOf;
use Pep\Ast\Logic;
use Pep\Ast\MatchOn;
use Pep\Ast\MethodCall;
use Pep\Ast\Name;
use Pep\Ast\Negate;
use Pep\Ast\Node;
use Pep\Ast\Not;
use Pep\Ast\Nothing;
use Pep\Ast\OrElse;
use Pep\Ast\Pattern;
use Pep\Ast\Propagate;
use Pep\Ast\Range;
use Pep\Ast\ReturnResult;
use Pep\Ast\StructDeclaration;
use Pep\Ast\StructOf;
use Pep\Ast\Test;
use Pep\Ast\Text;
use Pep\Ast\TypeDeclaration;
use Pep\Ast\VariantOf;
use Pep\Ast\WhileLoop;
use Pep\Ir\AddressOf;
use Pep\Ir\Block;
use Pep\Ir\Branch;
use Pep\Ir\BranchCompare;
use Pep\Ir\Build;
use Pep\Ir\Calculate;
use Pep\Ir\Constant;
use Pep\Ir\Copy;
use Pep\Ir\Ending;
use Pep\Ir\Jump;
use Pep\Ir\Load;
use Pep\Ir\LoadItem;
use Pep\Ir\Mark;
use Pep\Ir\Over;
use Pep\Ir\PrintValue;
use Pep\Ir\Release;
use Pep\Ir\ReturnValue;
use Pep\Ir\Routine;
use Pep\Ir\StaticText;
use Pep\Ir\StaticWord;
use Pep\Ir\Step;
use Pep\Ir\Stop;
use Pep\Ir\Store;

/** A checked tree to IR. */
final class Lowering
{
    /** The script's own name, which no function can have. */
    public const string SCRIPT = '';

    /** What the names of the tests start with, and then their number. */
    public const string TEST = 'test ';

    /** The script in a program that runs tests, for those that call `test.run`. It ends like a test. */
    private const string TESTED = self::TEST . 'script';

    /**
     * What comes after the name of a function that leaves its result in owned memory, for a `let mut` or something
     * in one. It is made next to the usual one, or in place of it, when a program calls it that way.
     */
    private const string OWNED = ':owned';

    /**
     * This function gives back no scratch memory, as those of the runtime: what it has made there is only its result, which
     * the pass that finds such functions cannot see, as that comes from another task.
     */
    private const string STAYS = 'async.attempt<';

    /** What has a name like a function of the library, and is written by the compiler for each type. */
    private const array WRITTEN = ['json.read', 'json.write', 'mysql.query', 'mysql.one', 'mysql.run', 'mysql.each'];

    /** The functions of the runtime for what a string can do. All of them make something new. */
    private const array OF_TEXT = [
        'startsWith' => '@starts_with', 'endsWith' => '@ends_with', 'toInt' => '@to_int', 'toFloat' => '@to_float', 'isUtf8' => '@is_text',
        'indexOf' => '@index_of', 'lastIndexOf' => '@last_index_of', 'reversed' => '@reversed_text', 'trimLeft' => '@trim_left', 'trimRight' => '@trim_right',
        'fromBase64' => '@from_base64', 'fromHex' => '@from_hex', 'urlEncode' => '@url_encode', 'urlDecode' => '@url_decode', 'escapeHtml' => '@escape_html',
        'padLeft' => '@padded', 'padRight' => '@padded', 'byteAt' => '@byte_at', 'bigEndianAt' => '@big_endian_at', 'xor' => '@xor_texts',
    ];

    /** Those that can be used wrongly, and have to say where. */
    private const array NEED_PLACE = ['byteAt', 'bigEndianAt', 'xor', 'repeat', 'padLeft', 'padRight', 'fromBytes'];

    private Routine $routine;

    /** @var array<string, true> The functions that are called and not looked at yet. */
    private array $called = [];

    /** @var list<Type> The types that are read from JSON, and what those are made of. */
    private array $read = [];
    private Block $block;

    /** How many blocks there are, over all routines. */
    private int $blocks = 0;

    /** @var array<string, int> The checker made sure that names do not hide each other. */
    private array $variables = [];

    /** @var list<int|Deferred|null> The variables with owned memory that exist here and the `defer`s that were reached, in order. One that runs is null. */
    private array $owned = [];

    /** @var list<Deferred> Those that a test that fails still has to run, and that have no code for that yet. */
    private array $failing = [];

    /** Where a test that failed ends. */
    private ?Block $failed = null;

    /** Where the result of the function goes. A block that gets it as its place is the last thing the function does. */
    private ?int $result = null;

    /** Whether the function can fail, or may be called where another one could. Then it always says which it was. */
    private bool $fails = false;

    /** @var list<array{Block, Block, int}> For each loop, where `continue` and `break` go, and how many of $owned are outside it. */
    private array $loops = [];

    public function __construct(
        private readonly Checked $program,
    ) {}

    /** @return list<Routine> The script first, and then the functions that it can reach. */
    public function lower(bool $tests = false): array
    {
        $functions = [];
        foreach ($this->program->script->statements as $statement) {
            if ($statement instanceof FunctionDeclaration) {
                $functions[$statement->name] = $statement;
            }
        }
        foreach ($this->program->unnamed as $function) {
            $functions[$function->name] = $function;
        }
        $routines = $tests ? $this->tests() : [self::SCRIPT => $this->routine(self::SCRIPT, $this->program->script, [])];
        $defaults = [];
        do {
            while ($this->called !== []) {
                $name = array_key_first($this->called);
                unset($this->called[$name]);
                // One that is not here is in the runtime.
                $isOwned = str_ends_with($name, self::OWNED);
                $function = $functions[$isOwned ? substr($name, 0, -strlen(self::OWNED)) : $name] ?? null;
                if (!isset($routines[$name]) && $function !== null) {
                    $routines[$name] = $this->declared($function, $isOwned);
                }
            }
            // What a field is when JSON leaves it out can be a function, which may read JSON in turn.
            $defaults += $this->defaults();
        } while ($this->called !== []);

        return [...array_values($routines), ...array_values($defaults)];
    }

    /**
     * The tests, and in place of the script what runs them: see std/test.pep.
     *
     * @return array<string, Routine>
     */
    private function tests(): array
    {
        $tests = array_values(array_filter($this->program->script->statements, static fn(Node $node): bool => $node instanceof Test && $node->position->file === null));
        $routines = [self::SCRIPT => $script = new Routine(self::SCRIPT, $this->program->script->position)];
        foreach ($tests as $index => $test) {
            $routines[self::TEST . $index] = $this->routine(self::TEST . $index, $test->body, []);
        }
        $runs = isset($this->program->functions['test.run']);
        if ($runs) {
            $routines[self::TESTED] = $this->routine(self::TESTED, $this->program->script, []);
        }
        $this->routine = $script;
        $this->start($this->newBlock());
        if ($runs) {
            $code = $this->allocate(Type::int());
            $this->add(new Ir\FunctionAddress($code, self::TESTED));
            $this->add(new Ir\Call(null, '@test_script', [$code]));
            $this->called['@test_script'] = true;
        }
        foreach ($tests as $index => $test) {
            $code = $this->allocate(Type::int());
            $this->add(new Ir\FunctionAddress($code, self::TEST . $index));
            $this->add(new Ir\Call(null, '@test_run', [$code, $this->staticText($test->name)]));
        }
        $this->add(new Ir\Call(null, '@test_end', []));
        $this->end(new ReturnValue(null));
        $this->called += ['@test_run' => true, '@test_end' => true, '@test_passed' => true];

        return $routines;
    }

    /** @return array<string, Routine> A function for each field that JSON may leave out. */
    private function defaults(): array
    {
        $routines = $seen = [];
        while ($this->read !== []) {
            $type = array_pop($this->read);
            array_push($this->read, ...array_filter([$type->item, $type->inner, $type->value]));
            if (!$type->isStruct || in_array($type, $seen, true)) {
                continue;
            }
            $seen[] = $type;
            foreach ($type->fields as $name => $field) {
                $this->read[] = $field['type'];
                if ($field['default'] !== null) {
                    $block = new Ast\Block($field['default']->position, [$field['default']]);
                    $routines[Runtime::default($type, $name)] = $this->routine(Runtime::default($type, $name), $block, [], null, $field['type']);
                }
            }
        }

        return $routines;
    }

    /** @return list<Routine> Every function there is. */
    public function lowerAll(): array
    {
        $declarations = array_filter($this->program->script->statements, static fn(Node $node): bool => $node instanceof FunctionDeclaration);

        return array_values(array_map(fn(FunctionDeclaration $function): Routine => $this->declared($function), $declarations));
    }

    private function declared(FunctionDeclaration $function, bool $isOwned = false): Routine
    {
        $names = array_map(static fn(Ast\Parameter $parameter): string => $parameter->name, $function->parameters);

        return $this->routine($function->name, $function->body, $names, $function->position, isOwned: $isOwned);
    }

    /**
     * @param list<string> $parameters
     * @param bool $isOwned Whether its result goes into owned memory: see OWNED.
     */
    private function routine(string $name, Ast\Block $body, array $parameters, ?Position $position = null, ?Type $gives = null, bool $isOwned = false): Routine
    {
        $this->routine = new Routine($isOwned ? $name . self::OWNED : $name, $position ?? $body->position);
        $this->loops = $this->owned = $this->variables = $this->failing = [];
        $this->failed = null;
        $this->start($this->newBlock());

        $signature = $this->program->functions[$name] ?? null;
        $this->fails = $signature !== null && ($signature->fails !== [] || ($this->program->loose !== [] && isset($this->program->loose[Type::function($signature)->name])));
        $this->routine->parameters = count($parameters);
        foreach ($parameters as $index => $parameter) {
            $slot = $this->allocate($signature?->parameters[$index] ?? throw new \LogicException());
            if ($parameter !== '_') {
                $this->variables[$parameter] = $slot;
            }
        }
        if (isset($this->program->remembering[$name])) {
            $this->routine->itself = $this->allocate(Type::int());
            foreach (array_keys($this->program->remembering[$name]) as $index => $variable) {
                $this->variables[$variable] = $this->allocate($this->program->remembering[$name][$variable]);
                $this->add(new Load($this->variables[$variable], $this->routine->itself, Runtime::REMEMBERED + 8 * $index));
            }
        }
        if ($name !== self::SCRIPT && $name[0] !== '@' && ($isOwned || !str_starts_with($name, self::STAYS))) {
            $this->routine->mark = $this->mark();
        }
        // Before there are workers, so that all see the same memory; and each test has its own. Signals can come from the start.
        foreach ($name === self::SCRIPT || str_starts_with($name, self::TEST) ? ['@shared_start', '@stopping_start'] : [] as $start) {
            if (isset($this->program->functions[$start])) {
                $this->called[$start] = true;
                $this->add(new Ir\Call(null, $start, []));
            }
        }
        $gives ??= $signature?->result;
        $result = $this->result = $gives !== null && $gives->hasValue() ? $this->allocate($gives) : null;
        if ($isOwned && $result !== null) {
            $this->routine->owners[$result] = true;
        }
        $this->block($body, $result);
        if (str_starts_with($name, self::TEST)) {
            $this->add(new Ir\Call(null, '@test_passed', []));
        } elseif (($name === self::SCRIPT || $name === self::TESTED) && isset($this->program->functions['@async_end'])) {
            // No piece of work outlives what started it.
            $this->called['@async_end'] = true;
            $this->add(new Ir\Call(null, '@async_end', []));
        }
        if (($name === self::SCRIPT || $name === self::TESTED) && isset($this->program->functions['@writes_end'])) {
            $this->called['@writes_end'] = true;
            $this->add(new Ir\Call(null, '@writes_end', []));
        }
        if (($name === self::SCRIPT || $name === self::TESTED) && isset($this->program->functions['@processes_end'])) {
            $this->called['@processes_end'] = true;
            $this->add(new Ir\Call(null, '@processes_end', []));
        }
        if (($name === self::SCRIPT || $name === self::TESTED) && isset($this->program->functions['@shared_part_with'])) {
            $this->called['@shared_part_with'] = true;
            $this->add(new Ir\Call(null, '@shared_part_with', []));
        }
        $this->leave($result);
        $this->failingTest();

        return $this->routine;
    }

    /** @param ?int $result Where the value of the block goes, if it is wanted. */
    private function block(Ast\Block $block, ?int $result): void
    {
        $last = count($block->statements) - 1;
        $outside = count($this->owned);
        foreach ($block->statements as $index => $statement) {
            $this->statement($statement, $index === $last ? $result : null);
            if ($this->block->ending !== null) {
                // What stands after a `program.exit` never runs.
                break;
            }
        }
        if ($result !== null && $result === $this->result && count($this->owned) > $outside && $this->routine->types[$result]->isInMemory()) {
            // As with `return`: freed first, a variable that is the result would need a copy to outlive that.
            $this->leave($result);
        }
        $this->free($outside);
        array_splice($this->owned, $outside);
    }

    /**
     * Runs what was deferred after the first $outside, the newest first, while all variables are still there. Each way
     * out has code of its own for it, as a value may be on its way out, and the memory pass sees what that needs.
     */
    private function runDeferred(int $outside): void
    {
        $before = [$this->owned, $this->variables];
        for ($index = count($this->owned) - 1; $index >= $outside; $index--) {
            $deferred = $this->owned[$index];
            if (!$deferred instanceof Deferred) {
                continue;
            }
            if ($this->block->ending !== null) {
                // Nothing comes after a `return`, or after a `program.exit` in the last one.
                break;
            }
            // When a test fails in it, it does not run again.
            $this->owned[$index] = null;
            $this->variables = $deferred->variables;
            $this->block($deferred->body, null);
        }
        [$this->owned, $this->variables] = $before;
    }

    private function hasDeferred(): bool
    {
        return array_any($this->owned, static fn(int|Deferred|null $one): bool => $one instanceof Deferred);
    }

    /** Runs what was deferred, and frees the variables after the first $outside, the newest first. They still exist for the code after this. */
    private function free(int $outside): void
    {
        $this->runDeferred($outside);
        for ($index = count($this->owned) - 1; $index >= $outside; $index--) {
            $variable = $this->owned[$index];
            if (is_int($variable)) {
                $this->add(new Ir\Call(null, Runtime::free($this->routine->types[$variable]), [$variable], $variable));
            }
        }
    }

    /**
     * Every way out of a function: the result is saved first, and only then is its memory given back.
     *
     * @param ?int $result The result, or what is known about the failure.
     * @param int $error The number of the error, or 0.
     */
    private function leave(?int $result, int $error = 0): void
    {
        $owned = $this->owned;
        if ($this->hasDeferred()) {
            if ($result !== null && !$this->routine->types[$result]->isInMemory()) {
                // A number may be the variable itself, which can still change. What is in memory is the memory pass's work.
                $this->add(new Copy($value = $this->allocate($this->routine->types[$result]), $result));
                $result = $value;
            }
            $this->runDeferred(0);
            $this->owned = array_values(array_filter($owned, is_int(...)));
        }
        $mark = $this->routine->mark;
        if ($mark === null) {
            $this->free(0);
        } elseif ($result !== null && $this->routine->types[$result]->isInMemory() && !isset($this->routine->owners[$result])) {
            $start = $this->allocate(Type::int());
            $this->add(new Ir\Call($start, '@begin_result', [$mark]));
            $saved = $this->allocate($this->routine->types[$result]);
            $this->add(new Ir\Call($saved, Runtime::save($this->routine->types[$result]), [$result]));
            $this->free(0);
            $this->add(new Ir\Call(null, '@end_result', [$mark, $start]));
            $result = $saved;
        } else {
            $this->free(0);
            $this->add(new Release($mark));
        }
        if ($this->fails) {
            $this->add(new Ir\Call(null, '@set', [$this->constant(Runtime::ERROR), $this->constant($error)]));
        }
        $this->end(new ReturnValue($result));
        $this->owned = $owned;
    }

    private function mark(): int
    {
        $mark = $this->allocate(Type::int());
        $this->add(new Mark($mark));

        return $mark;
    }

    private function statement(Node $node, ?int $result): void
    {
        if ($node instanceof Declaration) {
            $type = $this->type($node->value);
            if ($node->changes && $type->isInMemory()) {
                $this->owned[] = $variable = $this->keep($node->value);
            } else {
                $variable = $this->allocate($type);
                $this->into($variable, $node->value);
            }
            if ($node->name !== '_') {
                $this->variables[$node->name] = $variable;
            }
            return;
        }

        if ($node instanceof IfElse) {
            $this->if($node, $result);
        } elseif ($node instanceof IfLet) {
            $this->ifLet($node, $result);
        } elseif ($node instanceof MatchOn) {
            $this->match($node, $result);
        } elseif ($node instanceof CatchFailures) {
            $this->catch($node, $result);
        } elseif ($node instanceof Fail) {
            $this->fail($node);
        } elseif ($node instanceof Propagate && !isset($this->program->wrapped[$node])) {
            $this->propagate($node, $result);
        } elseif (isset($this->program->callees[$node])) {
            if ($result !== null && $this->type($node)->hasValue()) {
                $this->into($result, $node);
            } elseif ($this->type($node)->hasValue() && $this->type($node)->isInMemory()) {
                // Nobody takes it, but it is somewhere: with a name, the memory passes see where, and give that back.
                $this->value($node);
            } else {
                $this->callValue($node, null);
            }
        } elseif ($node instanceof MethodCall && $node->method === 'push') {
            $this->push($node);
        } elseif ($node instanceof MethodCall && $node->method === 'insert') {
            $this->insert($node);
        } elseif ($node instanceof MethodCall && $node->method === 'clear') {
            // The same as `= []`.
            $type = $this->type($node->object);
            [$variable, $path] = $this->path($node->object, []);
            $this->replace($variable, $path, $this->keepValue($this->nothingIn($type), $type), $type);
        } elseif ($node instanceof Expression) {
            if ($result !== null && $this->type($node)->hasValue()) {
                $this->into($result, $node);
            } elseif ($node instanceof MethodCall || ($this->type($node)->hasValue() && $this->type($node)->isInMemory())) {
                // Also a call whose value nobody takes, when that is in memory: see above.
                $this->value($node);
            } else {
                $this->call($node instanceof Ast\Call ? $node : throw new \LogicException('An unused value got through.'), null);
            }
        } elseif ($node instanceof Assignment) {
            $this->assignment($node);
        } elseif ($node instanceof WhileLoop) {
            $this->while($node);
        } elseif ($node instanceof ForRange) {
            $this->for($node);
        } elseif ($node instanceof ForItem) {
            $this->forItem($node);
        } elseif ($node instanceof Leave) {
            [$continue, $break, $outside] = $this->loops[count($this->loops) - 1];
            $this->free($outside);
            $this->end(new Jump($node->loop ? $break : $continue));
        } elseif ($node instanceof Defer) {
            $this->owned[] = new Deferred($node->body, $this->variables, $this->owned);
        } elseif ($node instanceof Assert) {
            $this->assert($node);
        } elseif ($node instanceof AssertFails) {
            $this->assertFails($node);
        } elseif ($node instanceof ReturnResult) {
            if (str_starts_with($this->routine->name, self::TEST)) {
                $hasDeferred = $this->hasDeferred();
                $this->runDeferred(0);
                $this->add(new Ir\Call(null, '@test_passed', []));
                $hasDeferred && $this->end(new Over());
            }
            $this->return($node->value);
        } elseif (!$node instanceof FunctionDeclaration && !$node instanceof StructDeclaration && !$node instanceof EnumDeclaration && !$node instanceof TypeDeclaration && !$node instanceof Test) {
            throw new \LogicException('No IR for ' . $node::class);
        }
    }

    private function return(?Expression $value): void
    {
        $hasSides = $value instanceof IfElse || $value instanceof IfLet || $value instanceof MatchOn || $value instanceof CatchFailures;
        if ($value !== null && $this->result !== null && (isset($this->routine->owners[$this->result]) || ($hasSides && $this->routine->types[$this->result]->isInMemory() && $this->isAsItIs($value)))) {
            // As at the end of the function: a variable of one side goes from there to the caller.
            isset($this->routine->owners[$this->result]) ? $this->into($this->result, $value) : $this->statement($value, $this->result);
            $this->leave($this->result);
            return;
        }
        if ($value === null && $this->result !== null) {
            // Of work that only does something, which gives `true`: see functionOf() in Checker.php.
            $this->add(new Constant($done = $this->allocate(Type::bool()), 1));
            $this->leave($done);
            return;
        }
        $this->leave($value === null ? null : $this->value($value));
    }

    /** With both sides of a comparison in the message, as those are the first thing to ask about. */
    private function assert(Assert $node): void
    {
        $right = $this->newBlock();
        $wrong = $this->newBlock();
        $value = $node->value;
        $texts = [$this->staticText('This is not so')];
        if ($value instanceof Compare && !$value->right instanceof Nothing && self::isWhole($type = $this->type($value->left)) && $type->function === null) {
            $sides = $this->operands([$value->left, $value->right]);
            $this->end(new Branch($this->areSame($type, $sides, $value->comparison), $right, $wrong));
            $this->start($wrong);
            $texts = [$this->staticText('This is not so: '), $this->whole($sides[0], $type, $node->position), $this->staticText(" {$value->comparison->value} "), $this->whole($sides[1], $type, $node->position)];
        } elseif ($value instanceof Compare && !$value->right instanceof Nothing && $type->function === null) {
            $type = $this->comparedAs($value);
            $sides = $this->sides($value, $type);
            $this->compareTo($value->comparison, $sides, $type, $right, $wrong);
            $this->start($wrong);
            $quote = $type === Type::string() ? '"' : '';
            $texts = [
                $this->staticText("This is not so: {$quote}"), $this->shown($sides[0], $type),
                $this->staticText("{$quote} {$value->comparison->value} {$quote}"), $this->shown($sides[1], $type), $this->staticText($quote),
            ];
        } else {
            $this->condition($value, $right, $wrong);
            $this->start($wrong);
        }
        $this->stop($texts, $node->position);
        $this->start($right);
    }

    /** `assert find(9) fails NotFound`: what happened instead is in the message. */
    private function assertFails(AssertFails $node): void
    {
        $worked = $this->newBlock();
        $failed = $this->newBlock();
        $right = $this->newBlock();
        [$given, $error] = $this->callThatFails($node->call, null, $worked, $failed);
        $type = $this->type($node->call);
        $texts = [$this->staticText('This did not fail')];
        if ($type->hasValue() && ($type->inner ?? $type)->function === null) {
            $value = $this->allocate($type);
            $this->add(new Copy($value, $given));
            $quote = $type === Type::string() ? '"' : '';
            $texts = [$this->staticText("This did not fail, and gave {$quote}"), self::isWhole($type) ? $this->whole($value, $type, $node->position) : $this->shown($value, $type), $this->staticText($quote)];
        }
        $this->stop($texts, $node->position);
        $this->start($failed);
        $wanted = $node->error?->name;
        $errors = $wanted === null ? [] : array_diff_key($this->failsOf($node->call), [$wanted => true]);
        foreach ($errors as $other) {
            $isIt = $this->newBlock();
            $next = $this->newBlock();
            $this->end(new BranchCompare(Comparison::Equal, $error, $this->constant($other->error), $isIt, $next));
            $this->start($isIt);
            $data = $this->allocate($other->fields === [] ? Type::int() : $other);
            $this->add($other->fields === [] ? new Constant($data, 0) : new Copy($data, $given));
            $texts = [$this->staticText('This failed with '), ...$this->failureTexts($other, $data, $node->position), $this->staticText(' and not with ' . $this->nameOf($wanted ?? '', $node->position))];
            $this->stop($texts, $node->position);
            $this->start($next);
        }
        $this->end(new Jump($right));
        $this->start($right);
    }

    /** @param array{int, int} $sides */
    private function compareTo(Comparison $comparison, array $sides, Type $type, Block $then, Block $else): void
    {
        if ($type === Type::string()) {
            // Below 0, 0 or above 0, as if the first were less the second.
            $order = $this->allocate(Type::int());
            $this->add(new Ir\Call($order, '@text_order', $sides));
            $sides = [$order, $this->constant(0)];
        } elseif ($type->isEnum) {
            $sides = [$this->variantIn($sides[0]), $this->variantIn($sides[1])];
        }
        $this->end(new BranchCompare($comparison, $sides[0], $sides[1], $then, $else));
    }

    private function assignment(Assignment $node): void
    {
        $type = $this->type($node->target);
        if ($node->target instanceof Name && !$type->isInMemory()) {
            $variable = $this->variables[$node->target->name];
            if ($node->operator === null) {
                $this->into($variable, $node->value);
                return;
            }
            $before = $this->read($variable, [$node->value]);
            $this->calculate($variable, $node->operator, $before, $this->numberAs($type, $node->value), $node->position);
            return;
        }

        [$variable, $path] = $this->path($node->target, [$node->value]);
        $last = $path[count($path) - 1] ?? null;
        if ($last instanceof Inside && $last->or === null) {
            $this->put($variable, array_slice($path, 0, -1), $last, $node->value, $node->target);
            return;
        }
        $added = $node->operator === null && $type === Type::string() ? $this->addedTo($node) : null;
        if ($added !== null) {
            $value = $this->allocate($type);
            $this->join($value, $added);
            $this->add(new Ir\Call(null, '@append', [$this->address($variable, $path), $value], $variable));
            return;
        }
        $more = $type->item === null ? null : ($node->operator !== null ? $node->value : $this->addedItems($node));
        if ($more !== null) {
            $this->addItems($variable, $path, $more, $type);
            return;
        }
        if ($type->isInMemory() && $node->operator === null) {
            $this->replace($variable, $path, $this->keep($node->value), $type);
            return;
        }
        $value = $node->operator !== null ? $this->numberAs($type, $node->value) : $this->value($node->value);
        if ($node->value instanceof Name && !$this->routine->types[$value]->isInMemory()) {
            // As it is now: a block in the target runs after this.
            $value = $this->read($value, [$node->target]);
        }
        if (!$type->isInMemory()) {
            $address = $this->address($variable, $path);
            if ($node->operator !== null) {
                $before = $this->allocate($type);
                $this->add(new Load($before, $address, 0));
                $after = $this->allocate($type);
                $this->calculate($after, $node->operator, $before, $value, $node->position);
                $value = $after;
            }
            $this->add(new Store($address, $value, $variable));
        } else {
            $this->add(new Ir\Call(null, '@append', [$this->address($variable, $path), $value], $variable));
        }
    }

    /**
     * In `s = s + a + b`, what comes after the first `s`, so that s can grow in place.
     *
     * @return ?list<string|Expression>
     */
    private function addedTo(Assignment $node): ?array
    {
        if (!$node->target instanceof Name || !$node->value instanceof Binary) {
            return null;
        }
        $parts = $this->texts($node->value);
        $first = array_shift($parts);

        // A block among the rest could change s, and what counts is s as it was before.
        return $first instanceof Name && $first->name === $node->target->name && !self::hasBlock($node->value) ? $parts : null;
    }

    /** The same for a list: in `all = all + more` what comes after the `+`. */
    private function addedItems(Assignment $node): ?Expression
    {
        $value = $node->value;
        $isIt = $node->target instanceof Name && $value instanceof Binary && $value->left instanceof Name && $value->left->name === $node->target->name;

        return $isIt && !self::hasBlock($value->right) ? $value->right : null;
    }

    /**
     * Adds the items of a list to one that grows where it is. Those in memory are owned first, all of
     * them, so a list can also be added to itself, and one that is not used again gives its own.
     *
     * @param list<int|array{int, Position}|Inside> $path
     */
    private function addItems(int $variable, array $path, Expression $added, Type $type): void
    {
        $function = '@add_items';
        if ($type->item?->isInMemory()) {
            [$more, $function] = [$this->keep($added), '@take_items'];
            $address = $this->addressFor($more, $variable, $path);
        } else {
            $more = $this->value($added);
            $address = $this->address($variable, $path);
        }
        $this->add(new Ir\Call(null, $function, [$address, $more], $variable));
    }

    /** An empty list or map. */
    private function nothingIn(Type $type): int
    {
        $empty = $this->allocate($type);
        $this->add($type->key === null
            ? new Build($empty, true, [])
            : new Build($empty, false, array_fill(0, 4, $this->constant(0)), array_fill(0, 4, Type::int())));

        return $empty;
    }

    /**
     * The new value is complete before the old one is freed.
     *
     * @param list<int|array{int, Position}> $path
     * @param int $kept The new value, in owned memory.
     */
    private function replace(int $variable, array $path, int $kept, Type $type): void
    {
        $old = $this->allocate(Type::int());
        if ($path === []) {
            // Taking the address of all of a variable, to free it, is no use of it: see Memory.
            $this->add(new Copy($old, $variable));
            $this->add(new Copy($variable, $kept, true));
        } else {
            $address = $this->addressFor($kept, $variable, $path);
            $this->add(new Load($old, $address, 0));
            $this->add(new Store($address, $kept, $variable, isAddress: true));
        }
        $this->add(new Ir\Call(null, Runtime::free($type), [$old], $variable));
    }

    /**
     * Puts a value in a map, in place of what this key had.
     *
     * @param list<int|array{int, Position}|Inside> $path The way to the map.
     */
    private function put(int $variable, array $path, Inside $at, Expression $node, Expression $target): void
    {
        $type = $at->type->value ?? throw new \LogicException();
        $set = $at->type->key === Type::string() ? '@map_set_text' : '@map_set_int';
        if (!$type->isInMemory()) {
            // As it is now: a block on the way to the map runs after this.
            $value = $this->operand($node, [$target]);
            $this->add(new Ir\Call($this->allocate(Type::int()), $set, [$this->address($variable, $path), $at->key ?? 0, $value], $variable));
            return;
        }
        $kept = $this->keep($node);
        $old = $this->allocate(Type::int());
        $this->add(new Ir\Call($old, $set, [$this->addressFor($kept, $variable, $path), $at->key ?? 0, $kept], $variable));
        $this->add(new Ir\Call(null, Runtime::free($type), [$old], $variable));
    }

    /** What the runtime has to know about the keys of a map: 1 for texts, 0 for numbers. */
    private function kindOf(Type $map): int
    {
        return $this->constant($map->key === Type::string() ? 1 : 0);
    }

    private function push(MethodCall $node): void
    {
        $type = $this->type($node->arguments[0]);
        [$variable, $path] = $this->path($node->object, $node->arguments);
        if ($type->isInMemory()) {
            $value = $this->keep($node->arguments[0]);
            $address = $this->addressFor($value, $variable, $path);
        } else {
            // As it is now: a block in what it is pushed to runs after this.
            $value = $this->operand($node->arguments[0], [$node->object]);
            $address = $this->address($variable, $path);
        }
        $this->add(new Ir\Call(null, '@push', [$address, $value], $variable));
    }

    /** The value in owned memory, on its way into a variable. What is new anyway is made there to begin with. */
    private function keep(Expression $node): int
    {
        $kept = $this->allocate($this->type($node));
        $this->routine->owners[$kept] = true;
        $this->into($kept, $node);

        return $kept;
    }

    /**
     * Straight into owned memory. Each side of an `if` puts its own value there, so that a variable
     * which ends with that side gives its memory away.
     */
    private function intoOwned(int $kept, Expression $node): void
    {
        if ($node instanceof CatchFailures) {
            $this->catch($node, $kept);
            return;
        }
        if ($this->isAsItIs($node)) {
            if ($node instanceof IfElse || $node instanceof IfLet || $node instanceof MatchOn) {
                $this->statement($node, $kept);
                return;
            }
            if ($node instanceof Propagate) {
                $this->propagate($node, $kept);
                return;
            }
            if ($node instanceof OrElse) {
                $this->orElse($kept, $node);
                return;
            }
            if ($this->canGiveOwned($node)) {
                $this->callTo($node, $this->program->called($node) . self::OWNED, $kept);
                return;
            }
        }
        $this->add(new Ir\Call($kept, Runtime::keep($this->routine->types[$kept]), [$this->value($node)]));
    }

    /** Whether the function is written in Pep, and so can be there with a result in owned memory as well. One that is a value has only the usual form. */
    private function canGiveOwned(Expression $node): bool
    {
        return $node instanceof Ast\Call && !isset($this->program->callees[$node]) && $node->function[0] !== '@' && !in_array($node->function, self::WRITTEN, true);
    }

    /** The same for a value that is there already. */
    private function keepValue(int $value, Type $type): int
    {
        $kept = $this->allocate($type);
        $this->add(new Ir\Call($kept, Runtime::keep($type), [$value]));
        $this->routine->owners[$kept] = true;

        return $kept;
    }

    /**
     * Where a kept value goes. A block after a `??` on the way there may leave the function or a round
     * of a loop. Until the value is stored it belongs to the scope, so that this frees it too.
     *
     * @param list<int|array{int, Position}|Inside> $path
     */
    private function addressFor(int $kept, int $variable, array $path): int
    {
        $this->owned[] = $kept;
        $address = $this->address($variable, $path);
        array_pop($this->owned);

        return $address;
    }

    private function insert(MethodCall $node): void
    {
        $type = $this->type($node->arguments[1]);
        [$variable, $path] = $this->path($node->object, $node->arguments);
        $at = $this->operand($node->arguments[0], [$node->arguments[1], $node->object]);
        if ($type->isInMemory()) {
            $value = $this->keep($node->arguments[1]);
            $address = $this->addressFor($value, $variable, $path);
        } else {
            $value = $this->operand($node->arguments[1], [$node->object]);
            $address = $this->address($variable, $path);
        }
        $this->add(new Ir\Call(null, '@insert', [$address, $at, $value, $this->placeText($node->position)], $variable));
    }

    /**
     * The variable that something is in, and the way there.
     *
     * @param list<Expression> $later What is worked out after the indexes.
     * @return array{int, list<int|array{int, Position}|Inside>}
     */
    private function path(Expression $node, array $later): array
    {
        if ($node instanceof Name) {
            return [$this->variables[$node->name], []];
        }
        if ($node instanceof Field) {
            [$variable, $path] = $this->path($node->object, $later);
            $path[] = $this->fieldNumber($node);
            return [$variable, $path];
        }
        if ($node instanceof OrElse) {
            // Its block runs later than the index or key is worked out, and may change what that was made of.
            [$variable, $path] = $this->path($node->value, [$node, ...$later]);
            $last = array_key_last($path);
            $isKey = $last !== null && $path[$last] instanceof Inside && $path[$last]->or === null;
            $path[$isKey ? $last : count($path)] = new Inside(
                $isKey ? $path[$last]->type : $this->type($node->value),
                $isKey ? $path[$last]->key : null,
                $node,
            );
            return [$variable, $path];
        }
        if (!$node instanceof Item) {
            throw new \LogicException('This cannot change: ' . $node::class);
        }
        [$variable, $path] = $this->path($node->list, [$node->index, ...$later]);
        if ($this->type($node->list)->key !== null) {
            $path[] = new Inside($this->type($node->list), $this->operand($node->index, [$node->list, ...$later]));
            return [$variable, $path];
        }
        $path[] = [$this->operand($node->index, [$node->list, ...$later]), $node->position];

        return [$variable, $path];
    }

    /** @param list<int|array{int, Position}|Inside> $path */
    private function address(int $variable, array $path): int
    {
        for ($last = count($path) - 1; $last >= 0 && !$path[$last] instanceof Inside; $last--);
        $rest = array_slice($path, $last + 1);
        if ($last >= 0) {
            $address = $this->inside($variable, array_slice($path, 0, $last), $path[$last]);
            if ($rest === []) {
                return $address;
            }
            $variable = $this->allocate(Type::int());
            $this->add(new Load($variable, $address, 0));
        }
        $address = $this->allocate(Type::int());
        $this->add(new AddressOf($address, $variable, $rest));

        return $address;
    }

    /**
     * The address of something that may be missing. If it is, what comes after the `??` is put there first.
     *
     * @param list<int|array{int, Position}|Inside> $path
     */
    private function inside(int $variable, array $path, Inside $part): int
    {
        $or = $part->or ?? throw new \LogicException();
        $type = $part->type->value ?? $part->type->inner ?? throw new \LogicException();
        $place = $this->address($variable, $path);
        $found = $this->allocate(Type::int());
        $word = $this->allocate(Type::int());
        $this->add(new Load($word, $place, 0));
        $isTextKey = $part->key !== null && $part->type->key === Type::string();
        $find = $isTextKey ? '@map_find_text' : '@map_find_int';
        $this->add($part->key === null
            ? new Copy($found, $word)
            : new Ir\Call($found, $find, [$word, $part->key]));
        $missing = $this->newBlock();
        $there = $this->newBlock();
        $this->end(new BranchCompare(Comparison::Equal, $found, $this->constant(0), $missing, $there));
        $this->start($missing);
        $value = $this->allocate($type);
        $this->block($or->other, $value);
        $mayChange = count($or->other->statements) !== 1 || !$or->other->statements[0] instanceof Expression || self::hasBlock($or->other->statements[0]);
        if ($mayChange) {
            // It may have changed the variable, and moved what is in it.
            $this->add(new Copy($place, $this->address($variable, $path)));
        }
        $kept = $value;
        if ($type->isInMemory()) {
            $kept = $this->allocate(Type::int());
            $this->add(new Ir\Call($kept, Runtime::keep($type), [$value]));
        }
        if ($mayChange && $part->key === null) {
            // By now there may be something after all.
            $this->add(new Load($word, $place, 0));
            $this->add(new Ir\Call(null, Runtime::free($part->type), [$word], $variable));
        }
        if ($part->key !== null) {
            $set = $isTextKey ? '@map_set_text' : '@map_set_int';
            $old = $this->allocate(Type::int());
            $this->add(new Ir\Call($old, $set, [$place, $part->key, $kept], $variable));
            if ($mayChange && $type->isInMemory()) {
                // The block has put something there itself: that goes.
                $this->add(new Ir\Call(null, Runtime::free($type), [$old], $variable));
            }
            $this->add(new Load($word, $place, 0));
            $this->add(new Ir\Call($found, $find, [$word, $part->key]));
        } elseif ($type->isInMemory()) {
            $this->add(new Store($place, $kept, $variable, isAddress: true));
        } else {
            // A number needs a place of its own, as in Runtime::maybe().
            $this->add(new Ir\Call($found, '@own', [$this->constant(8)]));
            $this->add(new Store($found, $kept, $variable));
            $this->add(new Store($place, $found, $variable, isAddress: true));
        }
        $this->end(new Jump($there));
        $this->start($there);

        return $part->key === null && $type->isInMemory() ? $place : $found;
    }

    private function fieldNumber(Field $node): int
    {
        return (int) array_search($node->name, array_keys($this->type($node->object)->fields), true);
    }

    private function while(WhileLoop $node): void
    {
        $test = $this->newBlock();
        $body = $this->newBlock();
        $after = $this->newBlock();
        $mark = $this->beginLoop($test);
        $this->condition($node->condition, $body, $after);
        $this->loop($body, $node->body, $test, $after);
        $this->end(new Jump($test));
        $this->endLoop($mark, $after);
    }

    private function for(ForRange $node): void
    {
        $counter = $this->allocate(Type::int());
        $this->into($counter, $node->from);
        $to = $this->allocate(Type::int());
        $this->into($to, $node->to);
        if ($node->name !== '_') {
            $this->variables[$node->name] = $counter;
        }
        $this->count($counter, $to, $node->body, $node->position);
    }

    private function forItem(ForItem $node): void
    {
        $type = $this->type($node->list);
        if ($type->key !== null) {
            $this->forEntry($node, $type);
            return;
        }
        $list = $this->allocate($type);
        $this->into($list, $node->list);
        $counter = $this->constant(0);
        $length = $this->allocate(Type::int());
        $this->add(new Load($length, $list, 8));
        $item = $this->allocate($type->item ?? throw new \LogicException());
        if ($node->name !== '_') {
            $this->variables[$node->name] = $item;
        }
        if ($node->key !== null && $node->key !== '_') {
            $this->variables[$node->key] = $counter;
        }
        $this->count($counter, $length, $node->body, $node->position, fn() => $this->add(new LoadItem($item, $list, $counter, null)));
    }

    /** Over the entries of a map, which are four words each: see runtime.pep. */
    private function forEntry(ForItem $node, Type $type): void
    {
        $map = $this->allocate($type);
        $this->into($map, $node->list);
        $counter = $this->constant(0);
        $used = $this->allocate(Type::int());
        $this->add(new Load($used, $map, 16));
        $key = $this->allocate($type->key ?? throw new \LogicException());
        $value = $this->allocate($type->value ?? throw new \LogicException());
        if ($node->key !== null && $node->key !== '_') {
            $this->variables[$node->key] = $key;
        }
        if ($node->name !== '_') {
            $this->variables[$node->name] = $value;
        }
        $this->count($counter, $used, $node->body, $node->position, function () use ($node, $map, $counter, $key, $value): void {
            // From the start of the items of a list, two words before the first entry.
            $place = $this->allocate(Type::int());
            $this->add(new Calculate($place, Operator::Multiply, $counter, $this->constant(4), $node->position));
            $word = function (int $result, int $number) use ($node, $map, $place): void {
                $at = $this->allocate(Type::int());
                $this->add(new Calculate($at, Operator::Add, $place, $this->constant(2 + $number), $node->position));
                $this->add(new LoadItem($result, $map, $at, null));
            };
            $hash = $this->allocate(Type::int());
            $word($hash, 0);
            $there = $this->newBlock();
            // One that was removed leaves its place empty.
            $this->end(new BranchCompare(Comparison::Less, $hash, $this->constant(0), $this->loops[count($this->loops) - 1][0], $there));
            $this->start($there);
            $word($key, 1);
            $word($value, 2);
        });
    }

    /**
     * A loop from $counter up to $to.
     *
     * @param ?\Closure(): void $first What each round starts with.
     */
    private function count(int $counter, int $to, Ast\Block $body, Position $position, ?\Closure $first = null): void
    {
        $test = $this->newBlock();
        $start = $this->newBlock();
        $step = $this->newBlock();
        $after = $this->newBlock();
        $mark = $this->beginLoop($test);
        $this->end(new BranchCompare(Comparison::Less, $counter, $to, $start, $after));
        $this->loop($start, $body, $step, $after, $first);
        $this->end(new Jump($step));
        $this->start($step);
        // Cannot overflow: the counter is below the end of the range.
        $this->add(new Calculate($counter, Operator::Add, $counter, $this->constant(1), $position));
        $this->end(new Jump($test));
        $this->endLoop($mark, $after);
    }

    /** What a round makes in scratch memory is given back before the next test. */
    private function beginLoop(Block $test): int
    {
        $mark = $this->mark();
        $this->end(new Jump($test));
        $this->routine->loops[] = [$mark, count($this->routine->blocks), PHP_INT_MAX];
        $this->start($test);
        $this->add(new Release($mark));

        return $mark;
    }

    private function endLoop(int $mark, Block $after): void
    {
        foreach ($this->routine->loops as $index => [$other]) {
            if ($other === $mark) {
                $this->routine->loops[$index][2] = count($this->routine->blocks);
            }
        }
        $this->start($after);
        $this->add(new Release($mark));
    }

    private function loop(Block $start, Ast\Block $body, Block $continue, Block $break, ?\Closure $first = null): void
    {
        $this->start($start);
        $this->loops[] = [$continue, $break, count($this->owned)];
        if ($first !== null) {
            $first();
        }
        $this->block($body, null);
        array_pop($this->loops);
    }

    private function if(IfElse $node, ?int $result): void
    {
        $then = $this->newBlock();
        $else = $node->else === null ? null : $this->newBlock();
        $after = $this->newBlock();
        $this->condition($node->condition, $then, $else ?? $after);
        $this->start($then);
        $this->block($node->then, $result);
        $this->end(new Jump($after));
        if ($else !== null) {
            $this->start($else);
            $this->block($node->else ?? throw new \LogicException(), $result);
            $this->end(new Jump($after));
        }
        $this->start($after);
    }

    private function condition(Expression $node, Block $then, Block $else): void
    {
        if ($node instanceof Not) {
            $this->condition($node->operand, $else, $then);
            return;
        }
        if ($node instanceof Logic) {
            $right = $this->newBlock();
            $this->condition($node->left, $node->and ? $right : $then, $node->and ? $else : $right);
            $this->start($right);
            $this->condition($node->right, $then, $else);
            return;
        }
        if ($node instanceof Compare && !$node->right instanceof Nothing && self::isWhole($type = $this->type($node->left))) {
            $this->end(new Branch($this->areSame($type, $this->operands([$node->left, $node->right]), $node->comparison), $then, $else));
            return;
        }
        if ($node instanceof Compare && ($node->right instanceof Nothing || $this->type($node->left)->isEnum)) {
            [$left, $right] = $this->comparable($node);
            $this->end(new BranchCompare($node->comparison, $left, $right, $then, $else));
            return;
        }
        if ($node instanceof Compare && $this->type($node->left) !== Type::string()) {
            [$left, $right] = $this->sides($node, $this->comparedAs($node));
            $this->end(new BranchCompare($node->comparison, $left, $right, $then, $else));
            return;
        }
        $this->end(new Branch($this->value($node), $then, $else));
    }

    /** Where the value is. For a variable that is the variable itself. */
    private function value(Expression $node): int
    {
        if ($node instanceof Name && $this->isAsItIs($node) && !$this->isFunction($node) && !isset($this->routine->owners[$this->variables[$node->name]])) {
            return $this->variables[$node->name];
        }
        $result = $this->allocate($this->type($node));
        $this->into($result, $node);

        return $result;
    }

    private function into(int $result, Expression $node): void
    {
        if (isset($this->routine->owners[$result])) {
            $this->intoOwned($result, $node);
            return;
        }
        if (!$this->isAsItIs($node) && !$node instanceof CatchFailures) {
            $value = $this->allocate($this->program->types[$node]);
            $this->make($value, $node);
            $this->wrap($result, $value);
            return;
        }
        $this->make($result, $node);
    }

    /** Whether it is a function itself, and not a variable that has one. */
    private function isFunction(Expression $node): bool
    {
        return isset($this->program->names[$node]) || $this->program->types[$node] === Type::functionName();
    }

    /** Whether nothing has to be done to have it where it may be missing: in memory it is the same. */
    private function isAsItIs(Expression $node): bool
    {
        return !isset($this->program->wrapped[$node]) || ($this->program->types[$node]->isInMemory() && !self::becomesSqlValue($this->program->types[$node], $this->program->wrapped[$node]));
    }

    private static function becomesSqlValue(Type $from, Type $to): bool
    {
        return ($to->inner ?? $to)->name === 'mysql.Value' && ($from->inner ?? $from)->name !== 'mysql.Value';
    }

    /** A `mysql.Value` of anything that can be one: see std/values.pep. */
    private function sqlValue(int $result, int $value, Type $type): void
    {
        $simple = $type->inner ?? $type->item ?? $type;
        if ($simple->isPlainEnum()) {
            // Its text, which is part of the program.
            $text = $this->allocate($type->item === null ? Type::string() : Type::list(Type::string()));
            if ($type->item === null) {
                $this->add(new Ir\Call($text, $type->inner === null ? Runtime::nameOf($simple) : Runtime::toColumn($type), [$value]));
            } else {
                $this->called['@mysql_names'] = true;
                $this->add(new Ir\FunctionAddress($name = $this->allocate(Type::int()), Runtime::nameOf($simple)));
                $this->add(new Ir\Call($text, '@mysql_names', [$value, $name]));
            }
            $value = $text;
            $simple = Type::string();
        }
        // In the order of its variants.
        $number = 1 + (int) array_search($simple, [Type::int(), Type::float(), Type::bool(), Type::string()], true) + ($type->item === null ? 0 : 4);
        if ($type->inner !== null) {
            $this->called['@mysql_maybe'] = true;
            $this->add(new Ir\Call($result, '@mysql_maybe', [$value, $this->constant($number), $this->constant((int) $simple->isInMemory())], partOf: $value));
            return;
        }
        $this->add(new Build($result, false, [$this->constant($number), $value], [Type::int(), $type->item === null ? $simple : Type::list($simple)]));
    }

    /** A value where one that may be missing is wanted. A number needs a place, as 0 means that there is none. */
    private function wrap(int $result, int $value): void
    {
        if (self::becomesSqlValue($this->routine->types[$value], $this->routine->types[$result])) {
            $this->sqlValue($result, $value, $this->routine->types[$value]);
        } elseif ($this->routine->types[$value]->isInMemory()) {
            $this->add(new Copy($result, $value));
        } else {
            $this->add(new Build($result, false, [$value], [$this->routine->types[$value]]));
        }
    }

    /** What is in one that is there. */
    private function unwrap(int $result, int $maybe): void
    {
        $this->add($this->routine->types[$result]->isInMemory() ? new Copy($result, $maybe) : new Load($result, $maybe, 0));
    }

    private function make(int $result, Expression $node): void
    {
        if ($node instanceof Decimal || ($node instanceof Integer && $this->program->types[$node] === Type::float())) {
            $this->add(new Constant($result, self::bits((float) $node->value)));
        } elseif ($node instanceof Integer) {
            $this->add(new Constant($result, $node->value));
        } elseif ($node instanceof Boolean) {
            $this->add(new Constant($result, (int) $node->value));
        } elseif ($this->isFunction($node)) {
            $this->function($result, $this->program->names[$node] ?? $node->name, $this->program->types[$node] !== Type::functionName());
        } elseif (isset($this->program->callees[$node])) {
            $this->callValue($node, $result);
        } elseif ($node instanceof Name) {
            $this->add(new Copy($result, $this->variables[$node->name]));
        } elseif ($node instanceof Negate) {
            $operand = $this->value($node->operand);
            // 0.0 - 0.0 would not be -0.0.
            $this->add($this->program->types[$node] === Type::float() ? new Ir\Call($result, '@float_negate', [$operand]) : new Calculate($result, Operator::Subtract, $this->constant(0), $operand, $node->position));
        } elseif ($node instanceof Invert) {
            $this->add(new Calculate($result, Operator::Xor, $this->value($node->operand), $this->constant(-1), $node->position));
        } elseif ($node instanceof Text || ($node instanceof Binary && $this->program->types[$node] === Type::string())) {
            $this->join($result, $this->texts($node));
        } elseif ($node instanceof ListOf && $this->program->types[$node]->key !== null) {
            // An empty map: no block of its own size, and no entries, used places or room.
            $this->add(new Build($result, false, array_fill(0, 4, $this->constant(0)), array_fill(0, 4, Type::int())));
        } elseif ($node instanceof Binary && $this->program->types[$node]->item !== null) {
            $type = $this->program->types[$node];
            $lists = $this->operands([$node->left, $node->right]);
            $this->add(new Ir\Call($result, '@join_lists', $lists, partOf: $type->item?->isInMemory() ? $lists : null));
        } elseif ($node instanceof Range) {
            $this->add(new Ir\Call($result, '@range', $this->operands([$node->from, $node->to])));
        } elseif ($node instanceof MapOf) {
            $type = $this->program->types[$node];
            // The keys and values only pass by here, so it needs no type of its own.
            $entries = $this->allocate(Type::resultOrError());
            $this->add(new Build($entries, false, $this->operands(array_merge(...$node->entries))));
            $this->add(new Ir\Call($result, '@map_of', [$entries, $this->constant(count($node->entries)), $this->kindOf($type)], partOf: $entries));
            // Known only for keys that are written out: a text without values in it, or a number.
            $keys = array_map(static fn(array $entry): ?string => match (true) {
                $entry[0] instanceof Integer => (string) $entry[0]->value,
                $entry[0] instanceof Text && array_all($entry[0]->parts, static fn(mixed $part): bool => is_string($part)) => implode('', $entry[0]->parts),
                default => null,
            }, $node->entries);
            if (count($keys) === 1 || (!in_array(null, $keys, true) && count(array_unique($keys)) === count($keys))) {
                $this->routine->distinctMaps[$result] = true;
            }
        } elseif ($node instanceof ListOf) {
            $this->add(new Build($result, true, $this->operands($node->items)));
        } elseif ($node instanceof StructOf) {
            $this->structOf($result, $node);
        } elseif ($node instanceof Field && $node->name === 'charLen' && $this->type($node->object) === Type::string()) {
            $this->add(new Ir\Call($result, '@char_count', [$this->value($node->object)]));
        } elseif ($node instanceof Field) {
            $offset = $this->type($node->object)->isStruct ? 8 * $this->fieldNumber($node) : 8;
            $this->add(new Load($result, $this->value($node->object), $offset));
        } elseif ($node instanceof Item && $this->type($node->list)->key !== null) {
            $map = $this->type($node->list);
            [$object, $key] = $this->operands([$node->list, $node->index]);
            $suffix = $map->key === Type::string() ? '_text' : '_int';
            $function = ($map->value?->isInMemory() ? '@map_get' : '@map_find') . $suffix;
            $this->add(new Ir\Call($result, $function, [$object, $key], partOf: $object));
        } elseif ($node instanceof Item) {
            $list = $this->value($node->list);
            $this->add(new LoadItem($result, $list, $this->value($node->index), $node->position));
        } elseif ($node instanceof MethodCall) {
            $this->method($result, $node);
        } elseif ($node instanceof Nothing) {
            $this->add(new Constant($result, 0));
        } elseif ($node instanceof VariantOf) {
            $this->variantOf($result, $node);
        } elseif ($node instanceof OrElse) {
            $value = $this->allocate($this->program->types[$node]);
            $this->orElse($value, $node);
            $this->add(new Copy($result, $value));
        } elseif ($node instanceof Compare && !$node->right instanceof Nothing && self::isWhole($type = $this->type($node->left))) {
            $this->add(new Copy($result, $this->areSame($type, $this->operands([$node->left, $node->right]), $node->comparison)));
        } elseif ($node instanceof Compare && ($node->right instanceof Nothing || $this->type($node->left)->isEnum)) {
            [$left, $right] = $this->comparable($node);
            $this->add(new Ir\Compare($result, $node->comparison, $left, $right));
        } elseif ($node instanceof Compare && $this->type($node->left) === Type::string() && $node->comparison !== Comparison::Equal && $node->comparison !== Comparison::NotEqual) {
            $order = $this->allocate(Type::int());
            $this->add(new Ir\Call($order, '@text_order', [$this->value($node->left), $this->value($node->right)]));
            $this->add(new Ir\Compare($result, $node->comparison, $order, $this->constant(0)));
        } elseif ($node instanceof Compare && $this->type($node->left) === Type::string()) {
            $left = $this->value($node->left);
            $same = $this->allocate(Type::int());
            $this->add(new Ir\Call($same, '@same_text', [$left, $this->value($node->right)]));
            $wanted = $this->constant($node->comparison === Comparison::Equal ? 1 : 0);
            $this->add(new Ir\Compare($result, Comparison::Equal, $same, $wanted));
        } elseif ($node instanceof Binary) {
            [$left, $right] = $this->sides($node, $this->program->types[$node]);
            $this->calculate($result, $node->operator, $left, $right, $node->position);
        } elseif ($node instanceof Compare) {
            [$left, $right] = $this->sides($node, $this->comparedAs($node));
            $this->add(new Ir\Compare($result, $node->comparison, $left, $right));
        } elseif ($node instanceof Not || $node instanceof Logic) {
            $this->truth($result, $node);
        } elseif ($node instanceof Ast\Call) {
            $this->call($node, $result);
        } elseif ($node instanceof Propagate) {
            $this->propagate($node, $result);
        } elseif ($node instanceof CatchFailures) {
            $value = $this->allocate($this->type($node));
            $this->catch($node, $value);
            $this->add(new Copy($result, $value));
        } elseif ($node instanceof IfElse || $node instanceof IfLet || $node instanceof MatchOn) {
            // Not straight into a variable, which the condition or a branch may still read.
            $value = $this->allocate($this->program->types[$node]);
            match (true) {
                $node instanceof IfElse => $this->if($node, $value),
                $node instanceof IfLet => $this->ifLet($node, $value),
                default => $this->match($node, $value),
            };
            $this->add(new Copy($result, $value));
        } else {
            throw new \LogicException('No IR for ' . $node::class);
        }
    }

    /**
     * A function as a value. One that remembers something is made like a struct: with the address of its code, that of
     * the function that copies and frees it, and the variables as they are now.
     *
     * @param bool $isValue Whether the program can call it, and not only the library.
     */
    private function function(int $result, string $function, bool $isValue): void
    {
        $this->called[$function] = true;
        $remembered = $this->program->remembering[$function] ?? [];
        if ($remembered === []) {
            $this->add(new Ir\FunctionAddress($result, $function, $isValue && Type::$canRemember));
            return;
        }
        $values = [];
        foreach ([$function, Runtime::careOf($function)] as $code) {
            $this->add(new Ir\FunctionAddress($values[] = $this->allocate(Type::int()), $code));
        }
        foreach (array_keys($remembered) as $name) {
            $value = $variable = $this->variables[$name];
            if (isset($this->routine->owners[$variable])) {
                // On its own, so that a variable which is not used again gives its memory away.
                $this->add(new Copy($value = $this->allocate($remembered[$name]), $variable));
            }
            $values[] = $value;
        }
        $this->add(new Build($result, false, $values, [Type::int(), Type::int(), ...array_values($remembered)]));
    }

    /**
     * Two numbers to compare instead: whether there is a value, or which variants.
     *
     * @return array{int, int}
     */
    private function comparable(Compare $node): array
    {
        $left = $this->value($node->left);
        if ($node->right instanceof Nothing) {
            return [$left, $this->constant(0)];
        }
        $right = $this->value($node->right);

        return [$this->variantIn($left), $this->variantIn($right)];
    }

    /** Whether comparing means going through all that is in it. */
    private static function isWhole(Type $type): bool
    {
        return $type->isInMemory() && $type !== Type::string() && !$type->isPlainEnum();
    }

    /** @param list<int> $sides */
    private function areSame(Type $type, array $sides, Comparison $comparison): int
    {
        $same = $this->allocate(Type::int());
        $this->add(new Ir\Call($same, Runtime::same($type), $sides));
        $result = $this->allocate(Type::bool());
        $this->add(new Ir\Compare($result, Comparison::Equal, $same, $this->constant($comparison === Comparison::Equal ? 1 : 0)));

        return $result;
    }

    /** A list, struct and so on as text, for the message of an `assert` at this place. */
    private function whole(int $value, Type $type, Position $position): int
    {
        $at = $this->allocate(Type::int());
        $this->add(new Ir\Call($at, '@begin_json', []));
        $end = $this->allocate(Type::int());
        $this->add(new Ir\Call($end, Runtime::show($type, $this->program->program?->numberAt($position) ?? 0), [$at, $value]));
        $text = $this->allocate(Type::string());
        $this->add(new Ir\Call($text, '@end_json', [$end]));

        return $text;
    }

    /** The type that both sides of a comparison have, or get. */
    private function comparedAs(Compare $node): Type
    {
        $left = $this->program->types[$node->left];

        return $left->isNumber() && $this->program->types[$node->right] === Type::float() ? Type::float() : $left;
    }

    /** @return array{int, int} */
    private function sides(Binary|Compare $node, Type $type): array
    {
        return [$this->numberAs($type, $node->left, [$node->right]), $this->numberAs($type, $node->right)];
    }

    /**
     * An operand, where an int next to a float becomes one.
     *
     * @param list<Expression> $later What is worked out before this value is used.
     */
    private function numberAs(Type $type, Expression $node, array $later = []): int
    {
        if ($type !== Type::float() || $this->type($node) === $type) {
            return $this->operand($node, $later);
        }
        $result = $this->allocate($type);
        $this->add($node instanceof Integer
            ? new Constant($result, self::bits((float) $node->value))
            : new Ir\Call($result, '@float_of', [$this->value($node)]));

        return $result;
    }

    /** The 64 bits of a float, read as an int. */
    private static function bits(float $value): int
    {
        return unpack('q', pack('d', $value))[1];
    }

    /** The number of its variant is the first word of an enum. */
    private function variantIn(int $value): int
    {
        $variant = $this->allocate(Type::int());
        $this->add(new Load($variant, $value, 0));

        return $variant;
    }

    private function variantOf(int $result, VariantOf $node): void
    {
        $type = $this->program->types[$node];
        $number = (int) array_search($node->variant, array_keys($type->variants), true);
        $fields = $type->variants[$node->variant];
        if ($fields === []) {
            $this->add(new StaticWord($result, $number));
            return;
        }
        $values = [$this->constant($number), ...$this->fieldValues($node->fields, $fields)];
        $this->add(new Build($result, false, $values, [Type::int(), ...array_column($fields, 'type')]));
    }

    private function orElse(int $result, OrElse $node): void
    {
        $there = $this->newBlock();
        $missing = $this->newBlock();
        $after = $this->newBlock();
        $value = $this->value($node->value);
        $this->end(new BranchCompare(Comparison::NotEqual, $value, $this->constant(0), $there, $missing));
        $this->start($there);
        $found = $this->before($result);
        // With another side that may be missing too, the whole may be.
        $this->routine->types[$found]->inner !== null ? $this->add(new Copy($found, $value)) : $this->unwrap($found, $value);
        $this->after($found, $result);
        $this->end(new Jump($after));
        $this->start($missing);
        $this->block($node->other, $result);
        $this->end(new Jump($after));
        $this->start($after);
    }

    /** Where to put a value that is still somewhere else and belongs in $result: into owned memory it goes with after(). */
    private function before(int $result): int
    {
        return isset($this->routine->owners[$result]) ? $this->allocate($this->routine->types[$result]) : $result;
    }

    private function after(int $value, int $result): void
    {
        if ($value !== $result) {
            $this->add(new Ir\Call($result, Runtime::keep($this->routine->types[$result]), [$value]));
        }
    }

    private function ifLet(IfLet $node, ?int $result): void
    {
        $then = $this->newBlock();
        $else = $node->else === null ? null : $this->newBlock();
        $after = $this->newBlock();
        $value = $this->value($node->value);
        $this->end(new BranchCompare(Comparison::NotEqual, $value, $this->constant(0), $then, $else ?? $after));
        $this->start($then);
        $given = $this->allocate($this->type($node->value)->inner ?? throw new \LogicException());
        $this->unwrap($given, $value);
        if ($node->name !== '_') {
            $this->variables[$node->name] = $given;
        }
        $this->block($node->then, $result);
        $this->end(new Jump($after));
        if ($else !== null) {
            $this->start($else);
            $this->block($node->else ?? throw new \LogicException(), $result);
            $this->end(new Jump($after));
        }
        $this->start($after);
    }

    private function match(MatchOn $node, ?int $result): void
    {
        $type = $this->type($node->subject);
        // A variable may change in an arm, and what counts is what it was.
        $subject = $this->allocate($type);
        $this->into($subject, $node->subject);
        $variant = $type->isEnum ? $this->variantIn($subject) : null;
        $after = $this->newBlock();
        foreach ($node->arms as $arm) {
            $body = $this->newBlock();
            $next = $this->newBlock();
            foreach ($arm->patterns as $index => $pattern) {
                $other = $index === count($arm->patterns) - 1 ? $next : $this->newBlock();
                $this->matches($pattern, $subject, $variant, $body, $other);
                if ($other !== $next) {
                    $this->start($other);
                }
            }
            $this->start($body);
            // Several patterns take no names, so it is only ever about the first.
            $this->take($arm->patterns[0], $subject, $type);
            if ($arm->condition !== null) {
                $body = $this->newBlock();
                $this->condition($arm->condition, $body, $next);
                $this->start($body);
            }
            $this->block($arm->body, $result);
            $this->end(new Jump($after));
            $this->start($next);
        }
        // The checker made sure that nothing gets here.
        $this->end(new Jump($after));
        $this->start($after);
    }

    private function matches(Pattern $pattern, int $subject, ?int $variant, Block $yes, Block $no): void
    {
        if ($pattern->variant !== null) {
            $type = $this->routine->types[$subject];
            $number = $this->constant((int) array_search($pattern->variant, array_keys($type->variants), true));
            $this->end(new BranchCompare(Comparison::Equal, $variant ?? throw new \LogicException(), $number, $yes, $no));
        } elseif ($pattern->value !== null) {
            $value = $this->value($pattern->value);
            if ($this->routine->types[$subject] === Type::string()) {
                $same = $this->allocate(Type::int());
                $this->add(new Ir\Call($same, '@same_text', [$subject, $value]));
                $this->end(new Branch($same, $yes, $no));
            } else {
                $this->end(new BranchCompare(Comparison::Equal, $subject, $value, $yes, $no));
            }
        } elseif ($pattern->items !== null) {
            $length = $this->allocate(Type::int());
            $this->add(new Load($length, $subject, 8));
            $wanted = array_filter($pattern->items, static fn(Pattern $item): bool => $item->value !== null);
            $first = $wanted === [] ? $yes : $this->newBlock();
            $this->end(new BranchCompare(Comparison::Equal, $length, $this->constant(count($pattern->items)), $first, $no));
            foreach ($wanted as $index => $item) {
                $this->start($first);
                $first = $index === array_key_last($wanted) ? $yes : $this->newBlock();
                $value = $this->allocate($this->routine->types[$subject]->item ?? throw new \LogicException());
                $this->add(new LoadItem($value, $subject, $this->constant($index), null));
                $this->matches($item, $value, null, $first, $no);
            }
        } else {
            $this->end(new Jump($yes));
        }
    }

    /** Gives the names in a pattern their values. */
    private function take(Pattern $pattern, int $subject, Type $type): void
    {
        foreach ($pattern->fields as [, $field, $name]) {
            if ($name === '_') {
                continue;
            }
            $fields = $type->variants[$pattern->variant ?? ''];
            $this->variables[$name] = $this->allocate($fields[$field]['type']);
            // After the word with the number of the variant.
            $this->add(new Load($this->variables[$name], $subject, 8 + 8 * (int) array_search($field, array_keys($fields), true), $pattern->variant));
        }
        foreach ($pattern->items ?? [] as $index => $item) {
            if ($item->name !== null && $item->name !== '_') {
                $this->variables[$item->name] = $this->allocate($type->item ?? throw new \LogicException());
                $this->add(new LoadItem($this->variables[$item->name], $subject, $this->constant($index), null));
            }
        }
    }

    private function method(int $result, MethodCall $node): void
    {
        $type = $this->type($node->object);
        if ($node->method === 'pop' || $node->method === 'remove') {
            [$variable, $path] = $this->path($node->object, $node->arguments);
            $values = array_map(fn(Expression $argument): int => $this->operand($argument, [$node->object]), $node->arguments);
            $function = $node->method === 'pop' ? Runtime::pop($type) : Runtime::remove($type);
            $this->add(new Ir\Call($result, $function, [$this->address($variable, $path), ...$values], $variable));
            return;
        }
        $values = $this->operands([$node->object, ...$node->arguments]);
        if ($type->item !== null && $node->arguments !== [] && in_array($node->method, ['map', 'filter', 'find', 'any', 'all', 'sorted'], true)) {
            $this->sayCallerOf($this->type($node->arguments[0]), $node->position);
            $this->withFunction($result, $node->method, $type->item, $values);
            return;
        }
        if ($type->isNumber() || $type === Type::bool()) {
            $this->ofNumber($result, $node, $values, $type);
            return;
        }
        if ($node->method === 'toInt' && count($values) === 2) {
            $this->add(new Ir\Call($result, '@to_int_in_base', [...$values, $this->placeText($node->position)]));
            return;
        }
        if ($type->key !== null && $node->method === 'merged') {
            $this->add(new Ir\Call($result, '@merged', [...$values, $this->kindOf($type)], partOf: $values));
            return;
        }
        if ($type->key !== null) {
            // Keys and values are still those in the map.
            $this->add($node->method === 'has'
                ? new Ir\Call($result, '@map_has', [...$values, $this->kindOf($type)])
                : new Ir\Call($result, '@map_list', [...$values, $this->constant($node->method === 'keys' ? 8 : 16)], partOf: $values[0]));
            return;
        }
        if ($node->method === 'sorted') {
            // The same items in another list.
            $this->add(new Ir\Call($result, '@sorted', [...$values, $this->constant(match ($type->item) { Type::string() => 1, Type::float() => 2, default => 0 })], partOf: $values[0]));
            return;
        }
        if (in_array($node->method, self::NEED_PLACE, true)) {
            if ($node->method === 'padLeft' || $node->method === 'padRight') {
                $values[] = $this->constant($node->method === 'padLeft' ? 1 : 0);
            }
            $values[] = $this->placeText($node->position);
        }
        if ($node->method === 'slice' && count($values) === 2) {
            $values[] = $this->constant(PHP_INT_MAX);
        }
        if ($type->item !== null && $this->ofList($result, $node, $type, $values)) {
            return;
        }
        $isGet = $node->method === 'get' && $type->item !== null;
        // What `get` gives is still in the list. Everything else is new.
        $function = $isGet ? ($type->item->isInMemory() ? '@get_item' : '@get_place') : ($node->method === 'join' ? '@join_list' : self::OF_TEXT[$node->method] ?? "@{$node->method}");
        $this->add(new Ir\Call($result, $function, $values, partOf: $isGet ? $values[0] : null));
    }

    /**
     * A method of an int, a float or a bool.
     *
     * @param list<int> $values The number, and what the method gets.
     */
    private function ofNumber(int $result, MethodCall $node, array $values, Type $type): void
    {
        switch ($type === Type::int() ? "int {$node->method}" : $node->method) {
            case 'toInt':
                $this->add(new Ir\ToInt($result, $values[0], $node->position));
                break;
            case 'int toFloat':
                $this->add(new Ir\Call($result, '@float_of', $values));
                break;
            case 'toString':
            case 'int toString':
                $this->add(count($values) === 2
                    ? new Ir\Call($result, '@int_in_base', [...$values, $this->placeText($node->position)])
                    : new Copy($result, $this->shown($values[0], $type)));
                break;
            case 'min':
            case 'max':
            case 'int min':
            case 'int max':
                // As PHP has it, also when one is a nan.
                $this->choose($node->method === 'min' ? Comparison::Less : Comparison::GreaterOrEqual, $values[0], $values[1], $result, fn() => $values[0], fn() => $values[1]);
                break;
            case 'int abs':
                $this->choose(Comparison::Less, $values[0], $this->constant(0), $result, function () use ($values, $node): int {
                    // The smallest int has no counterpart above 0, and stops the program here.
                    $this->add(new Calculate($other = $this->allocate(Type::int()), Operator::Subtract, $this->constant(0), $values[0], $node->position));

                    return $other;
                }, fn() => $values[0]);
                break;
            case 'int pow':
                $this->add(new Ir\Call($result, '@int_pow', [...$values, $this->placeText($node->position)]));
                break;
            case 'int bigEndian':
                $this->add(new Ir\Call($result, '@big_endian', [...$values, $this->placeText($node->position)]));
                break;
            case 'isNan':
                $this->add(new Ir\Compare($result, Comparison::NotEqual, $values[0], $values[0]));
                break;
            case 'isFinite':
                // Neither inf nor nan is at most the largest float.
                $size = $this->allocate($type);
                $this->add(new Ir\Call($size, '@float_abs', $values));
                $largest = $this->allocate($type);
                $this->add(new Constant($largest, self::bits(PHP_FLOAT_MAX)));
                $this->add(new Ir\Compare($result, Comparison::LessOrEqual, $size, $largest));
                break;
            case 'format':
                $this->add(new Ir\Call($result, '@float_format', [...$values, $this->placeText($node->position)]));
                break;
            default:
                $this->add(new Ir\Call($result, "@float_{$node->method}", $values));
        }
    }

    /**
     * One of two values, of which only that one is made.
     *
     * @param \Closure(): int $then
     * @param \Closure(): int $else
     */
    private function choose(Comparison $comparison, int $left, int $right, int $result, \Closure $then, \Closure $else): void
    {
        $yes = $this->newBlock();
        $no = $this->newBlock();
        $after = $this->newBlock();
        // Into a place of its own, as the result may be one of the two.
        $chosen = $this->allocate($this->routine->types[$result]);
        $this->end(new BranchCompare($comparison, $left, $right, $yes, $no));
        foreach ([[$yes, $then], [$no, $else]] as [$block, $make]) {
            $this->start($block);
            $this->add(new Copy($chosen, $make()));
            $this->end(new Jump($after));
        }
        $this->start($after);
        $this->add(new Copy($result, $chosen));
    }

    private function calculate(int $result, Operator $operator, int $left, int $right, Position $position): void
    {
        $this->add($operator === Operator::Remainder && $this->routine->types[$result] === Type::float()
            ? new Ir\Call($result, '@float_remainder', [$left, $right, $this->placeText($position)])
            : new Calculate($result, $operator, $left, $right, $position));
    }

    /**
     * What a list can do besides `get`, `join` and `sorted`. Gives false for those.
     *
     * @param list<int> $values The list, and what stands in the brackets.
     */
    private function ofList(int $result, MethodCall $node, Type $type, array $values): bool
    {
        $isInMemory = $type->item?->isInMemory() ?? false;
        $kind = $this->constant(match ($type->item) { Type::string() => 1, Type::float() => 2, default => 0 });
        // The same items in another list are still those of the first one.
        $partOf = $isInMemory ? $values[0] : null;
        switch ($node->method) {
            case 'slice':
                $this->add(new Ir\Call($result, '@slice_list', $values, partOf: $partOf));
                return true;
            case 'reversed':
                $this->add(new Ir\Call($result, '@reversed_list', $values, partOf: $partOf));
                return true;
            case 'unique':
                $this->add(new Ir\Call($result, '@unique', [...$values, $kind], partOf: $partOf));
                return true;
            case 'fromBytes':
                $this->add(new Ir\Call($result, '@from_bytes', $values));
                return true;
            case 'contains':
            case 'indexOf':
                $at = $this->allocate(Type::int());
                $this->add(new Ir\Call($at, Runtime::find($type), $values));
                $this->add($node->method === 'indexOf'
                    ? new Ir\Call($result, '@maybe_place', [$at])
                    : new Ir\Compare($result, Comparison::GreaterOrEqual, $at, $this->constant(0)));
                return true;
            case 'first':
            case 'last':
            case 'min':
            case 'max':
                $at = $this->constant(0);
                if ($node->method === 'last') {
                    $length = $this->allocate(Type::int());
                    $this->add(new Load($length, $values[0], 8));
                    $this->add(new Calculate($at = $this->allocate(Type::int()), Operator::Subtract, $length, $this->constant(1), $node->position));
                } elseif ($node->method !== 'first') {
                    $this->add(new Ir\Call($at = $this->allocate(Type::int()), '@first_in_order', [$values[0], $kind, $this->constant($node->method === 'max' ? 1 : 0)]));
                }
                $this->add(new Ir\Call($result, $isInMemory ? '@get_item' : '@get_place', [$values[0], $at], partOf: $values[0]));
                return true;
            case 'sum':
                $this->sum($result, $values[0], $type->item ?? throw new \LogicException(), $node->position);
                return true;
            default:
                return false;
        }
    }

    /**
     * What a list does with a function. The runtime goes over the items, as each is one word whatever its type.
     *
     * @param array{int, int} $values The list and the function.
     */
    private function withFunction(int $result, string $method, Type $item, array $values): void
    {
        if ($method === 'any' || $method === 'all' || $method === 'find') {
            // `all` looks for the first one that is not.
            $at = $this->allocate(Type::int());
            $this->add(new Ir\Call($at, '@first_that', [...$values, $this->constant($method === 'all' ? 0 : 1)]));
            $this->add($method === 'find'
                ? new Ir\Call($result, $item->isInMemory() ? '@get_item' : '@get_place', [$values[0], $at], partOf: $values[0])
                : new Ir\Compare($result, $method === 'all' ? Comparison::Less : Comparison::GreaterOrEqual, $at, $this->constant(0)));
            return;
        }
        // The items are still those of the list, or what a function that got them gave back.
        $isPart = $this->routine->types[$result]->item?->isInMemory() ?? false;
        $this->add(new Ir\Call($result, ['map' => '@mapped', 'filter' => '@filtered', 'sorted' => '@sorted_by'][$method], $values, partOf: $isPart ? $values : null));
    }

    /** As a loop in the program itself, where what does not fit in an int is noticed. */
    private function sum(int $result, int $list, Type $item, Position $position): void
    {
        $sum = $this->allocate($item);
        $this->add(new Constant($sum, 0));
        $length = $this->allocate(Type::int());
        $this->add(new Load($length, $list, 8));
        $counter = $this->constant(0);
        $value = $this->allocate($item);
        $this->count($counter, $length, new Ast\Block($position, []), $position, function () use ($sum, $list, $counter, $value, $position): void {
            $this->add(new LoadItem($value, $list, $counter, null));
            $this->add(new Calculate($sum, Operator::Add, $sum, $value, $position));
        });
        $this->add(new Copy($result, $sum));
    }

    /**
     * The pieces of a text, with `a + b + c` as three.
     *
     * @return list<string|Expression>
     */
    private function texts(Expression $node): array
    {
        if (($this->program->scripts[$node] ?? null) !== null) {
            return [$this->program->scripts[$node]];
        }
        if ($node instanceof Text) {
            $parts = [];
            foreach ($node->parts as $part) {
                array_push($parts, ...(is_string($part) ? [$part] : $this->texts($part)));
            }
            return $parts;
        }
        if ($node instanceof Binary && $this->program->types[$node] === Type::string()) {
            return [...$this->texts($node->left), ...$this->texts($node->right)];
        }

        return [$node];
    }

    /** @param list<string|Expression> $parts */
    private function join(int $result, array $parts): void
    {
        // Drop empty static segments when joining multiple parts.
        $nonEmpty = array_values(array_filter($parts, static fn(string|Expression $p): bool => $p !== ''));
        if (count($nonEmpty) < 2) {
            if ($nonEmpty === []) {
                $this->add(new StaticText($result, ''));
            } elseif (is_string($nonEmpty[0])) {
                $this->add(new StaticText($result, $nonEmpty[0]));
            } else {
                $this->add(new Copy($result, $this->shown($this->value($nonEmpty[0]), $this->type($nonEmpty[0]))));
            }
            return;
        }
        // Evaluate all parts BEFORE opening the single scratch output buffer, so any
        // calls or allocations in sub-expressions run before @begin_json().
        $items = [];
        $expressions = array_values(array_filter($nonEmpty, static fn(string|Expression $p): bool => $p instanceof Expression));
        $exprIndex = 0;
        foreach ($nonEmpty as $part) {
            if (is_string($part)) {
                $items[] = [Type::string(), $this->staticText($part)];
                continue;
            }
            $type = $this->type($part);
            $val = $this->operand($part, array_slice($expressions, ++$exprIndex));
            if ($type->isEnum) {
                $name = $this->allocate(Type::string());
                $this->add(new Ir\Call($name, Runtime::nameOf($type), [$val]));
                $items[] = [Type::string(), $name];
            } else {
                $items[] = [$type, $val];
            }
        }
        $to = $this->allocate(Type::int());
        $this->add(new Ir\Call($to, '@begin_json', []));
        $unchecked = 0;
        foreach ($items as [$type, $val]) {
            // A text looks whether there is room for it. Numbers and bools do not, and 400 of them are 16,000 bytes at most.
            $unchecked = $type === Type::string() ? 0 : $unchecked + 1;
            if ($unchecked === 400) {
                $this->add(new Ir\Call($checked = $this->allocate(Type::int()), '@within', [$to]));
                [$to, $unchecked] = [$checked, 0];
            }
            $next = $this->allocate(Type::int());
            $fn = match (true) {
                $type === Type::string() => '@write_str',
                $type === Type::int() => '@write_json_int',
                $type === Type::float() => '@write_float',
                default => '@write_json_bool',
            };
            $this->add(new Ir\Call($next, $fn, [$to, $val]));
            $to = $next;
        }
        $this->add(new Ir\Call($result, '@end_json', [$to]));
    }

    /** A value as text. */
    private function shown(int $value, Type $type): int
    {
        if ($type === Type::string()) {
            return $value;
        }
        $text = $this->allocate(Type::string());
        if ($type->isEnum) {
            $this->add(new Ir\Call($text, Runtime::nameOf($type), [$value]));

            return $text;
        }
        $type->isNumber() ? $this->add(new Ir\Call($text, $type === Type::int() ? '@int_text' : '@float_text', [$value])) : $this->boolText($text, $value);

        return $text;
    }

    /** @param list<int> $texts */
    private function joinTexts(int $result, array $texts): void
    {
        if (count($texts) < 2) {
            $this->add($texts === [] ? new StaticText($result, '') : new Copy($result, $texts[0]));
            return;
        }
        $joined = $this->allocate(Type::string());
        $this->add(new Ir\Call($joined, '@join', [$texts[0], $texts[1]]));
        foreach (array_slice($texts, 2) as $text) {
            // The joined text is the last thing in scratch memory, so it grows in place.
            $this->add(new Ir\Call(null, '@extend', [$joined, $text]));
        }
        $this->add(new Copy($result, $joined));
    }

    private function boolText(int $result, int $value): void
    {
        $blocks = ['true' => $this->newBlock(), 'false' => $this->newBlock()];
        $after = $this->newBlock();
        $this->end(new Branch($value, $blocks['true'], $blocks['false']));
        foreach ($blocks as $text => $block) {
            $this->start($block);
            $this->add(new StaticText($result, $text));
            $this->end(new Jump($after));
        }
        $this->start($after);
    }

    private function structOf(int $result, StructOf $node): void
    {
        $fields = $this->program->types[$node]->fields;
        if ($node->from === null) {
            $this->add(new Build($result, false, $this->fieldValues($node->fields, $fields)));
            return;
        }
        // Only the fields that stay are read, and before the others are worked out, which may change where they come from.
        $from = $this->value($node->from);
        $values = [];
        foreach (array_diff_key(array_flip(array_keys($fields)), array_flip(array_column($node->fields, 1))) as $name => $number) {
            $values[$name] = $this->allocate($fields[$name]['type']);
            $this->add(new Load($values[$name], $from, 8 * $number));
        }
        $values += array_combine(array_column($node->fields, 1), $this->operands(array_column($node->fields, 2)));
        $this->add(new Build($result, false, array_values(array_replace($fields, $values)), from: $from));
    }

    /**
     * @param list<array{Position, string, Expression}> $written
     * @param array<string, array{type: Type, default: ?Expression}> $fields
     * @return list<int>
     */
    private function fieldValues(array $written, array $fields): array
    {
        // In the order they are written, then the defaults.
        $given = $this->operands(array_column($written, 2));
        $values = array_combine(array_column($written, 1), $given);
        $ordered = [];
        foreach ($fields as $name => $field) {
            $ordered[] = $values[$name] ?? $this->defaultValue($field['default'] ?? throw new \LogicException());
        }

        return $ordered;
    }

    private function truth(int $result, Expression $node): void
    {
        $yes = $this->newBlock();
        $no = $this->newBlock();
        $after = $this->newBlock();
        $this->condition($node, $yes, $no);
        foreach ([[$yes, 1], [$no, 0]] as [$block, $value]) {
            $this->start($block);
            $this->add(new Constant($result, $value));
            $this->end(new Jump($after));
        }
        $this->start($after);
    }

    private function call(Ast\Call $node, ?int $result): void
    {
        $this->routine->isRaw = $this->routine->isRaw || $node->function[0] === '@';
        if ($node->function === 'print') {
            $type = $this->type($node->arguments[0]);
            $value = $this->value($node->arguments[0]);
            $this->add($type->isEnum || $type === Type::float() ? new PrintValue($this->shown($value, $type), Type::string()) : new PrintValue($value, $type));
            return;
        }
        if (in_array($node->function, ['@word', '@value', '@code'], true)) {
            // The same word under another type. Only the standard library can say that.
            $value = $this->value($node->arguments[0]);
            if ($result !== null) {
                $this->add(new Copy($result, $value));
            }
            return;
        }
        if ($node->function === '@failure') {
            // The number of what the function that this is has just failed with, or 0.
            $fails = $this->type($node->arguments[0])->function->fails ?? [];
            $this->add($fails === [] ? new Constant($result ?? $this->allocate(Type::int()), 0) : new Ir\Call($result ?? $this->allocate(Type::int()), '@get', [$this->constant(Runtime::ERROR)]));
            return;
        }
        if ($node->function === '@told') {
            $this->told($node, $result ?? $this->allocate(Type::int()));
            return;
        }
        if ($node->function === '@kept' || $node->function === '@freed') {
            $this->outcome($node, $result);
            return;
        }
        if ($node->function === '@invoke') {
            // The runtime calls a function of the program.
            [$function, $given] = $this->operands($node->arguments);
            $this->add(new Ir\CallValue($result, $function, [$given], Type::$canRemember));
            return;
        }
        if ($node->function === '@invoke_both') {
            [$function, $first, $second] = $this->operands($node->arguments);
            $this->add(new Ir\CallValue($result, $function, [$first, $second], Type::$canRemember));
            return;
        }
        if ($node->function === '@invoke_code') {
            // At an address, and not a value of the program.
            [$code, $first, $second, $third] = $this->operands($node->arguments);
            $this->add(new Ir\CallValue($result, $code, [$first, $second, $third]));
            return;
        }
        if ($node->function === '@guarded_value') {
            $this->add(new Ir\Call($result, Type::$canRemember ? '@guarded_value' : '@guarded', $this->operands($node->arguments)));
            return;
        }
        if ($node->function === 'json.write') {
            $this->writeJson($node, $result);
            return;
        }
        if (in_array($node->function, ['@http_read_values', '@read_texts', '@read_columns'], true)) {
            $type = $this->type($node);
            $function = match ($node->function) {
                '@read_texts' => Runtime::readTexts($type),
                '@read_columns' => Runtime::readColumns($type),
                default => Runtime::readForm($type),
            };
            $this->read[] = $type;
            $this->called[$function] = true;
            $this->add(new Ir\Call($result ?? $this->allocate($type), $function, $this->operands($node->arguments)));
            return;
        }
        if ($node->function === '@fields_of' || $node->function === '@columns_of') {
            // Only its type counts.
            $type = $this->program->types[$node->arguments[0]];
            $type = $type->inner ?? $type;
            $this->add(new StaticText($result ?? $this->allocate(Type::string()), $node->function === '@fields_of' ? Runtime::fieldsAsText($type) : Runtime::columnsAsText($type)));
            return;
        }
        if ($node->function === 'file.embedded' && $this->program->program !== null && $node->arguments[0] instanceof Text) {
            // The checker has read it already.
            $this->add(new StaticText($result ?? $this->allocate(Type::string()), $this->program->program->embedded($node->position, $node->arguments[0]->parts[0] ?? '')));
            return;
        }
        if ($node->function === 'mysql.run') {
            // The compiler has seen that it cannot fail, or this would be in callThatFails().
            [, $arguments] = $this->statementCall($node);
            $this->called['@mysql_sure'] = true;
            $this->add(new Ir\Call($result ?? $this->allocate($this->type($node)), '@mysql_sure', $arguments));
            return;
        }
        if ($node->function === 'mysql.each') {
            // The function that gets the rows cannot fail.
            [$function, $arguments] = $this->statementCall($node);
            $this->called[$function] = true;
            $this->add(new Ir\Call($result ?? $this->allocate(Type::int()), $function, $arguments));
            return;
        }
        if ($node->function === 'mysql.query') {
            [$function, $arguments] = $this->statementCall($node);
            $this->called[$function] = true;
            $rows = $result ?? $this->allocate($this->type($node));
            $this->add(new Ir\Call($rows, $function, $arguments));
            $this->fromColumns($node, $rows);
            return;
        }
        $this->callTo($node, $this->program->called($node), $result);
    }

    /**
     * `@kept(work, problem, value)`: what `work` gave or failed with, copied into owned memory. `@freed` frees that.
     * For std/async.pep, which takes it from one task to another, and cannot name the types of a failure.
     */
    private function outcome(Ast\Call $node, ?int $result): void
    {
        $signature = $this->type($node->arguments[0])->function ?? throw new \LogicException();
        $isKept = $node->function === '@kept';
        $result ??= $this->allocate(Type::int());
        [$problem, $value] = $this->operands(array_slice($node->arguments, 1));
        $isKept && $this->add(new Copy($result, $value));
        $after = $this->newBlock();
        $types = [0 => $signature->result];
        foreach ($signature->fails as $error) {
            $types[$error->error] = $error;
        }
        foreach ($types as $number => $type) {
            // Of an error without fields there is only its number.
            if (!$type->isInMemory() || ($number > 0 && $type->fields === [])) {
                continue;
            }
            $next = $signature->fails === [] ? null : $this->newBlock();
            if ($next !== null) {
                $one = $this->newBlock();
                $this->end(new BranchCompare(Comparison::Equal, $problem, $this->constant($number), $one, $next));
                $this->start($one);
            }
            $this->add(new Copy($typed = $this->allocate($type), $value));
            if ($isKept) {
                $this->add(new Ir\Call($kept = $this->allocate(Type::int()), Runtime::keep($type), [$typed]));
                $this->add(new Copy($result, $kept));
            } else {
                $this->add(new Ir\Call(null, Runtime::free($type), [$typed]));
            }
            if ($next !== null) {
                $this->end(new Jump($after));
                $this->start($next);
            }
        }
        $this->end(new Jump($after));
        $this->start($after);
    }

    /** `@told(work, problem, value)`: the same failure as a text, `Gone { name: a }`, or 0 when there is none. */
    private function told(Ast\Call $node, int $result): void
    {
        [$problem, $value] = $this->operands(array_slice($node->arguments, 1));
        $this->add(new Constant($result, 0));
        $after = $this->newBlock();
        foreach ($this->type($node->arguments[0])->function->fails ?? [] as $error) {
            [$one, $next] = [$this->newBlock(), $this->newBlock()];
            $this->end(new BranchCompare(Comparison::Equal, $problem, $this->constant($error->error), $one, $next));
            $this->start($one);
            $data = $value;
            if ($error->fields !== []) {
                $this->add(new Copy($data = $this->allocate($error), $value));
            }
            $this->add(new Copy($result, $this->joined($this->failureTexts($error, $data, $node->position))));
            $this->end(new Jump($after));
            $this->start($next);
        }
        $this->end(new Jump($after));
        $this->start($after);
    }

    private function callTo(Ast\Call $node, string $function, ?int $result): void
    {
        $this->called[$function] = true;
        $this->routine->isRaw = $this->routine->isRaw || $function[0] === '@';
        $arguments = $this->arguments($node);
        $this->sayCaller($node);
        $this->add(new Ir\Call($result, $function, $arguments));
        if (($this->program->functions[$function] ?? null)?->result === Type::never()) {
            $this->end(new Over());
        }
    }

    /**
     * What a call gives, and the defaults of the parameters that it leaves out.
     *
     * @return list<int>
     */
    private function arguments(Ast\Call $node): array
    {
        $arguments = $this->operands($node->arguments);
        $defaults = $this->program->functions[$this->program->called($node)]->defaults ?? [];
        if ($defaults === []) {
            return $arguments;
        }
        foreach ($defaults as $index => $default) {
            if ($index >= count($node->arguments)) {
                $arguments[] = $this->defaultValue($default);
            }
        }

        return $arguments;
    }

    /** A default sees nothing of this place, which may have variables with the names that it gives to something. */
    private function defaultValue(Expression $default): int
    {
        [$outside, $this->variables] = [$this->variables, []];
        $value = $this->value($default);
        $this->variables = $outside;

        return $value;
    }

    /** A mistake in a function of the library is mostly in what it was given, so it names the line of the program that called it. */
    private function sayCaller(Ast\Call $node): void
    {
        if (!$node->position->isLibrary && in_array(strstr($node->function, '.', true), Lexer::MODULES, true)) {
            $this->sayPlace($node->position);
        }
    }

    /** The same for a function that is a value, if one of the library may be behind it. */
    private function sayCallerOf(Type $type, Position $position): void
    {
        $signature = $type->function;
        if ($signature !== null && $this->program->ofLibrary !== [] && !$position->isLibrary && isset($this->program->ofLibrary[Type::function(new Signature($signature->parameters, $signature->result))->name])) {
            $this->sayPlace($position);
        }
    }

    /** The function comes first, as it is worked out before what it gets. */
    private function callValue(Expression $node, ?int $result): void
    {
        $callee = $this->program->callees[$node];
        $given = $this->operands([$callee, ...$node->arguments]);
        $this->sayCallerOf($this->program->types[$callee], $node->position);
        $this->add(new Ir\CallValue($result, $given[0], array_slice($given, 1), Type::$canRemember));
        if ($this->program->types[$callee]->function?->result === Type::never()) {
            $this->end(new Over());
        }
    }

    /** @return array<string, Type> What a call can fail with. */
    private function failsOf(Expression $call): array
    {
        return isset($this->program->callees[$call])
            ? $this->program->types[$this->program->callees[$call]]->function->fails ?? []
            : ($call instanceof Ast\Call && $call->function === 'mysql.each' ? $this->program->types[$call->arguments[count($call->arguments) - 1]]->function->fails ?? [] : null)
            ?? $this->program->functions[$call instanceof Ast\Call ? $this->program->called($call) : '']->fails ?? [];
    }

    /** For a mistake that only the standard library notices: which line asked for it. */
    private function sayPlace(Position $position): void
    {
        $this->add(new Ir\Call(null, '@set', [$this->constant(60), $this->placeText($position)]));
    }

    /** For a mistake that the runtime notices: a text that says where this is in the source. */
    private function placeText(Position $position): int
    {
        $place = $this->allocate(Type::int());
        $this->add(new Ir\PlaceText($place, $position));
        if ($position->isLibrary && $position->file !== null) {
            $this->add(new Ir\Call($caller = $this->allocate(Type::int()), '@place', [$place]));

            return $caller;
        }

        return $place;
    }

    /**
     * The function in mysql.pep for a statement, and what it gets: the statement,
     * a letter for the type of each value, the values, the fields of a row, and
     * the number of the error that it can fail with.
     *
     * @return array{string, list<int>}
     */
    private function statementCall(Ast\Call $node): array
    {
        // Large when it may be missing. What is no number and no text is one on its way.
        $letter = static function (Type $type) use (&$letter): string {
            return match (true) {
                $type->inner !== null => strtoupper($letter($type->inner)),
                $type === Type::int() => 'i',
                $type === Type::float() => 'f',
                $type === Type::bool() => 'b',
                default => 't',
            };
        };
        $given = $this->operands($node->arguments);
        $row = $work = $signature = null;
        if ($node->function === 'mysql.each') {
            // The rest is a statement like any other.
            $work = array_pop($given);
            $signature = $this->type($node->arguments[count($node->arguments) - 1])->function ?? throw new \LogicException();
            $row = $signature->parameters[0];
            $node = new Ast\Call($node->position, $node->function, array_slice($node->arguments, 0, -1));
        }
        $more = function () use ($node, $letter, $row, $work, $signature): array {
            if ($row === null || $work === null || $signature === null) {
                return $this->fieldsAndError($node, $letter);
            }
            $code = $this->constant(0);
            if (Runtime::hasTextInColumn($row)) {
                $this->read[] = $row;
                $this->called[Runtime::fromColumns($row)] = true;
                $this->add(new Ir\FunctionAddress($code = $this->allocate(Type::int()), Runtime::fromColumns($row)));
            }

            return [$this->fieldsOfRow($row, $letter), $code, $work, $this->constant((int) ($signature->fails !== []))];
        };
        if (array_any(array_slice($node->arguments, 1), fn(Expression $value): bool => ($this->type($value)->item ?? $this->type($value))->name === 'mysql.Value')) {
            return ['@' . strtr($node->function, '.', '_'), [...$this->sqlValues($node, $given), ...$more()]];
        }
        $kinds = implode('', array_map(fn(Expression $value): string => $letter($this->type($value)), array_slice($node->arguments, 1)));
        $this->sayPlace($node->position);
        $hasList = $hasRows = false;
        $rows = $this->placeOfRows($node);
        foreach (array_slice($node->arguments, 1) as $index => $value) {
            $type = $this->type($value);
            if ($index === $rows || ($rows === -1 && Rows::canBe($type))) {
                $this->called['@mysql_rows'] = $this->called['@mysql_spread'] = $hasList = $hasRows = true;
                $about = $this->aboutRows($type, $letter, $rows === -1 ? null : Rows::columns((string) Rows::whole($node->arguments[0])));
                $this->add(new Ir\Call($text = $this->allocate(Type::int()), '@mysql_rows', [$given[0], $this->constant($index), $given[$index + 1], $about]));
                $given[$index + 1] = $text;
                continue;
            }
            $item = ($type->inner ?? $type)->item;
            if ($item !== null) {
                // In `in (?)` it is its items. Only mysql.pep knows whether it is there, as the statement may be made while running.
                $kind = match (true) {
                    in_array($item, [Type::int(), Type::float(), Type::bool(), Type::string()], true) => $letter($item),
                    $item->isPlainEnum() => 't',
                    default => "\0",
                };
                $this->add(new Ir\FunctionAddress($json = $this->allocate(Type::int()), Runtime::toColumn($type)));
                $name = $this->constant(0);
                if ($item->isPlainEnum()) {
                    $this->add(new Ir\FunctionAddress($name = $this->allocate(Type::int()), Runtime::nameOf($item)));
                }
                $this->called['@mysql_list'] = $this->called['@mysql_spread'] = $hasList = true;
                $this->add(new Ir\Call($text = $this->allocate(Type::int()), '@mysql_list', [$given[0], $this->constant($index), $given[$index + 1], $this->constant(ord($kind)), $json, $name]));
                $given[$index + 1] = $text;
            } elseif (Runtime::isTextInColumn($type)) {
                $this->add(new Ir\Call($text = $this->allocate(Type::int()), Runtime::toColumn($type), [$given[$index + 1]]));
                $given[$index + 1] = $text;
            }
        }
        $values = $this->allocate(Type::int());
        $this->add(new Build($values, true, array_slice($given, 1)));
        $arguments = [$given[0], $this->staticText($kinds), $values];
        if ($hasList) {
            $this->add(new Ir\Call($all = $this->allocate(Type::int()), '@mysql_spread', $arguments));
            foreach (array_keys($arguments) as $place) {
                $this->add(new Ir\Call($arguments[$place] = $this->allocate(Type::int()), '@item', [$all, $this->constant($place)]));
            }
        }

        return [$hasRows ? '@mysql_run_rows' : '@' . strtr($node->function, '.', '_'), [...$arguments, ...$more()]];
    }

    /** Which value of a statement is the rows of `values ?`, null when none is, and -1 when only the running program knows. */
    private function placeOfRows(Ast\Call $node): ?int
    {
        if ($node->function !== 'mysql.run' || !isset($this->program->functions['@mysql_rows'])) {
            return null;
        }
        $text = Rows::whole($node->arguments[0]);

        return $text === null ? -1 : Rows::place($text);
    }

    /**
     * What std/rows.pep has to know of a list: what is in a row, the code for each value in it that is a text in a column, and the same three
     * things that a list has elsewhere.
     *
     * @param \Closure(Type): string $letter
     * @param ?list<string> $columns Those that are filled, when the compiler knows them.
     */
    private function aboutRows(Type $type, \Closure $letter, ?array $columns): int
    {
        $list = $type->inner ?? $type;
        $item = $list->item ?? throw new \LogicException();
        $parts = $item->isStruct ? array_column($item->fields, 'type') : [$item->item ?? $item];
        $letters = array_map(static fn(Type $part): string => ($part->inner ?? $part)->name === 'mysql.Value' ? 'v' : $letter($part), $parts);
        $text = $item->isStruct
            ? implode('', array_map(static fn(string $name, string $one): string => "{$one}{$name}\n", array_keys($item->fields), $letters))
            : ($item->item === null ? '-' : '=') . $letters[0];
        $address = function (string $function): int {
            $this->add(new Ir\FunctionAddress($code = $this->allocate(Type::int()), $function));

            return $code;
        };
        $isUsed = $item->isStruct && $columns !== null ? array_map(static fn(string $name): bool => in_array($name, $columns, true), array_keys($item->fields)) : array_fill(0, count($parts), true);
        $codes = array_map(fn(Type $part, bool $isUsed, string $one): int => $isUsed && $one !== 'v' && Runtime::isTextInColumn($part) ? $address(Runtime::toColumn($part)) : $this->constant(0), $parts, $isUsed, $letters);
        $this->add(new Build($all = $this->allocate(Type::int()), true, $codes));
        $isPlain = in_array($item, [Type::int(), Type::float(), Type::bool(), Type::string()], true);
        $this->add(new Build($about = $this->allocate(Type::int()), true, [
            $this->staticText($text), $all, $this->constant($isPlain ? ord($letter($item)) : ($item->isPlainEnum() ? ord('t') : 0)),
            $address(Runtime::toColumn($type)), $item->isPlainEnum() ? $address(Runtime::nameOf($item)) : $this->constant(0),
        ]));

        return $about;
    }

    /**
     * The same when the values are of the type `mysql.Value`, some of them in lists: all of them in one list, which
     * std/values.pep takes apart while running.
     *
     * @param list<int> $given
     * @return list<int>
     */
    private function sqlValues(Ast\Call $node, array $given): array
    {
        $all = null;
        $singles = [];
        $join = function (?int $all, int $more): int {
            if ($all === null) {
                return $more;
            }
            $this->add(new Ir\Call($both = $this->allocate($this->routine->types[$more]), '@join_lists', [$all, $more], partOf: [$all, $more]));

            return $both;
        };
        foreach (array_slice($node->arguments, 1) as $index => $value) {
            $type = $this->type($value);
            if ($type->item === null) {
                $singles[] = $given[$index + 1];
                $list = Type::list($type);
            }
            if ($singles !== [] && ($type->item !== null || $index === count($node->arguments) - 2)) {
                $this->add(new Build($some = $this->allocate($list ?? $type), true, $singles));
                $all = $join($all, $some);
                $singles = [];
            }
            $all = $type->item === null ? $all : $join($all, $given[$index + 1]);
        }
        $this->sayPlace($node->position);
        $this->called['@mysql_given'] = true;
        $this->add(new Ir\Call($apart = $this->allocate(Type::int()), '@mysql_given', [$given[0], $all ?? throw new \LogicException()]));
        $arguments = [];
        for ($place = 0; $place < 3; $place++) {
            $this->add(new Ir\Call($arguments[] = $this->allocate(Type::int()), '@item', [$apart, $this->constant($place)]));
        }

        return $arguments;
    }

    /**
     * What else a statement needs: the fields of a row, and the number of its error.
     *
     * @param \Closure(Type): string $letter
     * @return list<int>
     */
    private function fieldsAndError(Ast\Call $node, \Closure $letter): array
    {
        $arguments = [];
        if ($node->function !== 'mysql.run') {
            $row = $this->program->types[$node];
            $arguments[] = $this->fieldsOfRow($node->function === 'mysql.query' ? $row->item ?? throw new \LogicException() : $row, $letter);
        }
        $error = ['mysql.one' => 'mysql.NoRow', 'mysql.run' => 'mysql.Duplicate'][$node->function] ?? null;
        if ($error !== null) {
            $arguments[] = $this->constant($this->program->errors[$error]->error);
        }

        return $arguments;
    }

    /** @param \Closure(Type): string $letter */
    private function fieldsOfRow(Type $row, \Closure $letter): int
    {
        $fields = '';
        foreach ($row->fields as $name => $field) {
            $fields .= $letter($field['type']) . "{$name}\n";
        }

        return $this->staticText($row->isStruct ? $fields : '=' . $letter($row));
    }

    /** Makes enums, lists and so on of the texts that a statement gave for them, where they are. */
    private function fromColumns(Ast\Call $node, int $rows): void
    {
        $type = $this->program->types[$node];
        if (Runtime::hasTextInColumn($type->item ?? $type)) {
            $this->add(new Ir\Call($rows, Runtime::fromColumns($type), [$rows]));
            $this->read[] = $type;
        }
    }

    /** Written straight to the end of scratch memory, where nothing else can come between. */
    private function writeJson(Ast\Call $node, ?int $result): void
    {
        $value = $this->value($node->arguments[0]);
        if (Runtime::mayNotBeJson($this->type($node->arguments[0]))) {
            // Not every float and string can be written.
            $this->sayPlace($node->position);
        }
        $at = $this->allocate(Type::int());
        $this->add(new Ir\Call($at, '@begin_json', []));
        $end = $this->allocate(Type::int());
        $this->add(new Ir\Call($end, Runtime::writeJson($this->type($node->arguments[0])), [$at, $value]));
        $text = $result ?? $this->allocate(Type::string());
        $this->add(new Ir\Call($text, '@end_json', [$end]));
    }

    /**
     * A function that can fail leaves the number of the error behind, or 0, and gives back
     * either its result or what is known about the failure.
     *
     * @param Block $worked Where to go when it did not fail. That block gets the result.
     * @return array{int, int} What it gave back, and the number.
     */
    private function callThatFails(Ast\Call|CallValue|MethodCall $node, ?int $result, Block $worked, Block $failed): array
    {
        $given = $this->allocate(Type::resultOrError());
        $function = $node instanceof Ast\Call ? $this->program->called($node) : '';
        $this->routine->isRaw = $this->routine->isRaw || ($node instanceof Ast\Call && $node->function[0] === '@');
        $isOwned = $result !== null && isset($this->routine->owners[$result]) && $this->program->types[$node]->isInMemory() && $this->isAsItIs($node) && $this->canGiveOwned($node);
        $arguments = null;
        if (isset($this->program->callees[$node])) {
            $this->callValue($node, $given);
        } elseif (in_array($function, ['mysql.query', 'mysql.one', 'mysql.run', 'mysql.each'], true)) {
            [$function, $arguments] = $this->statementCall($node);
        } elseif ($function === 'json.read' || $function === '@json_read_all') {
            $arguments = $this->operands($node->arguments);
            if (count($arguments) === 2) {
                $this->called['@json_mode'] = true;
                $this->add(new Ir\Call(null, '@json_mode', [array_pop($arguments)]));
            }
            $function = $function === 'json.read' ? Runtime::readJson($this->program->types[$node]) : Runtime::readAllJson($this->program->types[$node]);
            $this->read[] = $this->program->types[$node];
        } elseif ($isOwned) {
            $function .= self::OWNED;
        }
        if (!isset($this->program->callees[$node])) {
            $this->called[$function] = true;
            $arguments ??= $node instanceof Ast\Call ? $this->arguments($node) : $this->operands($node->arguments);
            $this->sayCaller($node);
            $this->add(new Ir\Call($given, $function, $arguments));
        }
        if ($node instanceof Ast\Call && $node->function === 'mysql.one') {
            $this->fromColumns($node, $given);
        }
        $error = $this->allocate(Type::int());
        $this->add(new Ir\Call($error, '@get', [$this->constant(Runtime::ERROR)]));
        $this->end(new BranchCompare(Comparison::Equal, $error, $this->constant(0), $worked, $failed));
        $this->start($worked);
        if ($result !== null && !$isOwned) {
            $place = $this->before($result);
            if (isset($this->program->wrapped[$node])) {
                $value = $this->allocate($this->program->types[$node]);
                $this->add(new Copy($value, $given));
                $this->wrap($place, $value);
            } else {
                $this->add(new Copy($place, $given));
            }
            $this->after($place, $result);
        } elseif ($result !== null) {
            // It is there already.
            $this->add(new Copy($result, $given));
        }

        return [$given, $error];
    }

    /** In a function that fails with what it is given, for a use where that is nothing: the call, and nothing that looks at a failure. */
    private function callThatWorks(Ast\Call|CallValue|MethodCall $node, ?int $result): void
    {
        $result !== null && $this->type($node)->hasValue() ? $this->into($result, $node) : $this->statement($node, null);
    }

    private function propagate(Propagate $node, ?int $result): void
    {
        if ($this->failsOf($node->call) === []) {
            $this->callThatWorks($node->call, $result);
            return;
        }
        $worked = $this->newBlock();
        $failed = $this->newBlock();
        $after = $this->newBlock();
        [$given, $error] = $this->callThatFails($node->call, $result, $worked, $failed);
        $this->end(new Jump($after));
        $this->start($failed);
        $this->passOn($this->failsOf($node->call), $given, $error, $node->position);
        $this->start($after);
    }

    private function catch(CatchFailures $node, ?int $result): void
    {
        if ($this->failsOf($node->call) === []) {
            $this->callThatWorks($node->call, $result);
            return;
        }
        $after = $this->newBlock();
        $next = $this->newBlock();
        [$given, $error] = $this->callThatFails($node->call, $result, $this->newBlock(), $next);
        $this->end(new Jump($after));
        $left = $this->failsOf($node->call);
        foreach ($node->arms as $arm) {
            if ($left === []) {
                // Only where an `E` is nothing that has no arm already.
                break;
            }
            $this->start($next);
            $type = $arm->error === null ? null : $left[$arm->error];
            if ($type === null) {
                $left = [];
            } else {
                unset($left[$arm->error]);
            }
            // The last one left needs no question.
            if ($type !== null && $left !== []) {
                $body = $this->newBlock();
                $next = $this->newBlock();
                $this->end(new BranchCompare(Comparison::Equal, $error, $this->constant($type->error), $body, $next));
                $this->start($body);
            }
            if ($type !== null && $arm->fields !== []) {
                $data = $this->allocate($type);
                $this->add(new Copy($data, $given));
                foreach ($arm->fields as [, $field, $name]) {
                    if ($name === '_') {
                        continue;
                    }
                    $this->variables[$name] = $this->allocate($type->fields[$field]['type']);
                    $offset = 8 * (int) array_search($field, array_keys($type->fields), true);
                    $this->add(new Load($this->variables[$name], $data, $offset));
                }
            }
            $this->block($arm->body, $result);
            $this->end(new Jump($after));
        }
        if ($node->passesOn !== null && $left !== []) {
            $this->start($next);
            $this->passOn($left, $given, $error, $node->passesOn);
        }
        $this->start($after);
    }

    private function fail(Fail $node): void
    {
        $type = $this->type($node->error);
        if (!$node->error instanceof StructOf) {
            // One that is there already, or that is made elsewhere. Without fields only its number counts.
            $value = $this->value($node->error);
            $this->leaveWith($type, $type->fields === [] ? $this->constant(0) : $value, $node->position);
            return;
        }
        $data = $this->allocate($type->fields === [] ? Type::int() : $type);
        $type->fields === [] ? $this->add(new Constant($data, 0)) : $this->structOf($data, $node->error);
        $this->leaveWith($type, $data, $node->position);
    }

    /**
     * Leaves with one of these errors, whichever it is.
     *
     * @param array<string, Type> $errors
     */
    private function passOn(array $errors, int $given, int $error, Position $position): void
    {
        foreach ($errors as $name => $type) {
            unset($errors[$name]);
            $next = null;
            if ($errors !== []) {
                $leaving = $this->newBlock();
                $next = $this->newBlock();
                $this->end(new BranchCompare(Comparison::Equal, $error, $this->constant($type->error), $leaving, $next));
                $this->start($leaving);
            }
            $data = $this->allocate($type->fields === [] ? Type::int() : $type);
            $this->add($type->fields === [] ? new Constant($data, 0) : new Copy($data, $given));
            $this->leaveWith($type, $data, $position);
            if ($next !== null) {
                $this->start($next);
            }
        }
    }

    /** Out of the function or, in the script itself, out of the program with a message. */
    private function leaveWith(Type $error, int $data, Position $position): void
    {
        if ($this->routine->name !== self::SCRIPT && !str_starts_with($this->routine->name, self::TEST)) {
            $this->leave($data, $error->error);
            return;
        }
        $this->stop($this->failureTexts($error, $data, $position), $position);
    }

    /**
     * Ends the program with a message. A test first runs what was deferred.
     *
     * @param list<int> $texts
     */
    private function stop(array $texts, Position $position): void
    {
        $text = $this->joined($texts);
        if (!str_starts_with($this->routine->name, self::TEST) || $this->routine->name === self::TESTED || !$this->hasDeferred()) {
            $this->end(new Stop($text, $position));
            return;
        }
        // At once, as there may be a mistake in what comes now.
        $this->called += ['@test_says' => true, '@test_failed' => true];
        $this->add(new Ir\Call(null, '@test_says', [$this->placeText($position), $text]));
        $this->end(new Jump($this->failing()));
    }

    /** Where a test that failed goes on: with what was deferred last and has not run, or with its end. */
    private function failing(): Block
    {
        $next = array_find(array_reverse($this->owned), static fn(int|Deferred|null $one): bool => $one instanceof Deferred);
        if ($next === null) {
            return $this->failed ??= $this->newBlock();
        }
        if ($next->failing === null) {
            $next->failing = $this->newBlock();
            $this->failing[] = $next;
        }

        return $next->failing;
    }

    /** The code for that, which all places where the test can fail share. Each part only goes on to one further down: see Registers. */
    private function failingTest(): void
    {
        while ($this->failing !== []) {
            usort($this->failing, static fn(Deferred $a, Deferred $b): int => count($a->outside) <=> count($b->outside));
            $deferred = array_pop($this->failing);
            $this->start($deferred->failing ?? throw new \LogicException());
            [$this->owned, $this->variables, $this->loops] = [$deferred->outside, $deferred->variables, []];
            $this->block($deferred->body, null);
            $this->end(new Jump($this->failing()));
        }
        if ($this->failed !== null) {
            $this->start($this->failed);
            $this->add(new Ir\Call(null, '@test_failed', []));
            $this->end(new Over());
        }
    }

    /**
     * A failure as text: `TooFew { left: 3 }`.
     *
     * @return list<int>
     */
    private function failureTexts(Type $error, int $data, Position $position): array
    {
        $texts = [$this->staticText($this->nameOf($error->name, $position))];
        foreach (array_values($error->fields) as $index => $field) {
            $texts[] = $this->staticText(($index === 0 ? ' { ' : ', ') . array_keys($error->fields)[$index] . ': ');
            if ($field['type']->isInMemory() && $field['type'] !== Type::string() && !$field['type']->isPlainEnum()) {
                $texts[] = $this->staticText('...');
                continue;
            }
            $value = $this->allocate($field['type']);
            $this->add(new Load($value, $data, 8 * $index));
            $texts[] = $this->shown($value, $field['type']);
        }
        if ($error->fields !== []) {
            $texts[] = $this->staticText(' }');
        }

        return $texts;
    }

    /** An error as it is called in the file of this place. */
    private function nameOf(string $error, Position $position): string
    {
        // In the library there are no names of the program, so it is one for whoever starts that.
        return ($position->isLibrary ? $this->program->program?->inWordsOfFile(0, $error) : $this->program->program?->inWordsOf($position, $error)) ?? $error;
    }

    /** @param list<int> $texts */
    private function joined(array $texts): int
    {
        $text = $this->allocate(Type::string());
        $this->joinTexts($text, $texts);

        return $text;
    }

    private function staticText(string $text): int
    {
        $result = $this->allocate(Type::string());
        $this->add(new StaticText($result, $text));

        return $result;
    }

    private function type(Expression $node): Type
    {
        return $this->program->wrapped[$node] ?? $this->program->types[$node];
    }

    /**
     * @param list<Expression> $nodes
     * @return list<int>
     */
    private function operands(array $nodes): array
    {
        $values = [];
        foreach ($nodes as $index => $node) {
            $values[] = $this->operand($node, array_slice($nodes, $index + 1));
        }

        return $values;
    }

    /** @param list<Expression> $later What is worked out before this value is used. */
    private function operand(Expression $node, array $later): int
    {
        $value = $this->value($node);

        // What is in memory is the memory pass's work.
        return $node instanceof Name && !$this->routine->types[$value]->isInMemory() ? $this->read($value, $later) : $value;
    }

    /**
     * In `x + if a { x = 1 ... }` the left side is x as it was before.
     *
     * @param list<Expression> $later
     */
    private function read(int $variable, array $later): int
    {
        if (!array_any($later, self::hasBlock(...))) {
            return $variable;
        }
        $copy = $this->allocate($this->routine->types[$variable]);
        $this->add(new Copy($copy, $variable));

        return $copy;
    }

    /** Only a block can change a variable in the middle of an expression. */
    private static function hasBlock(Expression $node): bool
    {
        return match (true) {
            $node instanceof IfElse, $node instanceof IfLet, $node instanceof MatchOn, $node instanceof OrElse, $node instanceof CatchFailures => true,
            // This changes a variable by itself.
            $node instanceof MethodCall && ($node->method === 'pop' || $node->method === 'remove') => true,
            $node instanceof Propagate => self::hasBlock($node->call),
            $node instanceof Negate, $node instanceof Not, $node instanceof Invert => self::hasBlock($node->operand),
            $node instanceof Range => self::hasBlock($node->from) || self::hasBlock($node->to),
            $node instanceof Binary, $node instanceof Compare, $node instanceof Logic
                => self::hasBlock($node->left) || self::hasBlock($node->right),
            $node instanceof Ast\Call => array_any($node->arguments, self::hasBlock(...)),
            $node instanceof CallValue => self::hasBlock($node->function) || array_any($node->arguments, self::hasBlock(...)),
            $node instanceof MethodCall => self::hasBlock($node->object) || array_any($node->arguments, self::hasBlock(...)),
            $node instanceof Field => self::hasBlock($node->object),
            $node instanceof Item => self::hasBlock($node->list) || self::hasBlock($node->index),
            $node instanceof ListOf => array_any($node->items, self::hasBlock(...)),
            $node instanceof MapOf => array_any(array_merge(...$node->entries), self::hasBlock(...)),
            $node instanceof StructOf => ($node->from !== null && self::hasBlock($node->from)) || array_any(array_column($node->fields, 2), self::hasBlock(...)),
            $node instanceof VariantOf => array_any(array_column($node->fields, 2), self::hasBlock(...)),
            $node instanceof Text => array_any($node->parts, static fn(string|Expression $part): bool => !is_string($part) && self::hasBlock($part)),
            default => false,
        };
    }

    private function constant(int $value): int
    {
        $result = $this->allocate(Type::int());
        $this->add(new Constant($result, $value));

        return $result;
    }

    private function allocate(Type $type): int
    {
        return $this->routine->add($type);
    }

    private function newBlock(): Block
    {
        return new Block($this->blocks++);
    }

    private function start(Block $block): void
    {
        $this->routine->blocks[] = $block;
        $this->block = $block;
    }

    /** Nothing runs in a block that has ended, as after a `return`. */
    private function add(Step $step): void
    {
        if ($this->block->ending === null) {
            $this->block->steps[] = $step;
        }
    }

    /** The first ending counts, for the same reason. */
    private function end(Ending $ending): void
    {
        $this->block->ending ??= $ending;
    }
}
