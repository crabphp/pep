<?php

declare(strict_types=1);

namespace Ceb;

use Ceb\Ast\Assignment;
use Ceb\Ast\Binary;
use Ceb\Ast\Block;
use Ceb\Ast\Boolean;
use Ceb\Ast\Call;
use Ceb\Ast\CatchFailures;
use Ceb\Ast\Compare;
use Ceb\Ast\Declaration;
use Ceb\Ast\Expression;
use Ceb\Ast\Fail;
use Ceb\Ast\Field;
use Ceb\Ast\ForItem;
use Ceb\Ast\ForRange;
use Ceb\Ast\FunctionDeclaration;
use Ceb\Ast\IfElse;
use Ceb\Ast\Integer;
use Ceb\Ast\Item;
use Ceb\Ast\Leave;
use Ceb\Ast\ListOf;
use Ceb\Ast\Logic;
use Ceb\Ast\MethodCall;
use Ceb\Ast\Name;
use Ceb\Ast\Negate;
use Ceb\Ast\Node;
use Ceb\Ast\Not;
use Ceb\Ast\Propagate;
use Ceb\Ast\ReturnResult;
use Ceb\Ast\StructDeclaration;
use Ceb\Ast\StructOf;
use Ceb\Ast\Text;
use Ceb\Ast\TypeName;
use Ceb\Ast\WhileLoop;

/** Gives every expression a type, and refuses programs that mean nothing. */
final class Checker
{
    private const int MAX_PARAMETERS = 100;

    /** @var list<Problem> */
    public array $problems = [];

    /** @var \SplObjectStorage<Expression, Type> */
    private \SplObjectStorage $types;

    /** @var array<FunctionDeclaration> Those at the top level, the only place for them. */
    private array $declarations = [];

    /** @var array<string, Type> The structs and the errors. */
    private array $structs = [];

    /**
     * What can be seen now, by name. The type is null after a mistake in the
     * variable's own line, so that its uses are not reported as well.
     *
     * @var array<string, array{type: ?Type, changes: bool}>
     */
    private array $variables = [];

    /** @var array<string, true> Names in the script, for a better message inside functions. */
    private array $scriptNames = [];

    /** Null in the script itself. */
    private ?Signature $function = null;

    /** How many blocks this place is in; 1 in the script itself. */
    private int $depth = 0;

    /** @var list<bool> The loops around this place, innermost last: has it a `break`? */
    private array $loops = [];

    /** @param array<string, Signature> $functions Those that exist from the start. */
    public function __construct(
        private array $functions = [],
    ) {
        $this->types = new \SplObjectStorage();
    }

    public function check(Block $script): Checked
    {
        $this->declarations = array_filter($script->statements, static fn(Node $node): bool => $node instanceof FunctionDeclaration);
        $this->structs($script);
        if (isset($this->structs['json.Invalid'])) {
            $this->functions['json.write'] = new Signature([Type::anything()], Type::string());
            $this->functions['json.read'] = new Signature([Type::string()], Type::anything(), ['json.Invalid' => $this->structs['json.Invalid']]);
        }
        if (isset($this->structs['mysql.Done'])) {
            // With as many values as the statement has question marks: see mysql().
            $this->functions['mysql.query'] = new Signature([Type::string()], Type::anything());
            $this->functions['mysql.one'] = new Signature([Type::string()], Type::anything(), ['mysql.NoRow' => $this->structs['mysql.NoRow']]);
            $this->functions['mysql.run'] = new Signature([Type::string()], $this->structs['mysql.Done'], ['mysql.Duplicate' => $this->structs['mysql.Duplicate']]);
        }
        foreach ($this->declarations as $declaration) {
            $this->attempt(fn() => $this->signature($declaration));
        }
        $this->block($script, false);
        foreach ($script->statements as $statement) {
            if ($statement instanceof Declaration) {
                $this->scriptNames[$statement->name] = true;
            }
        }
        foreach ($this->declarations as $declaration) {
            $this->attempt(fn() => $this->function($declaration));
        }
        usort($this->problems, static fn(Problem $a, Problem $b): int =>
            [$a->position->line, $a->position->column] <=> [$b->position->line, $b->position->column]);

        return new Checked($script, $this->types, $this->functions, array_filter($this->structs, static fn(Type $type): bool => $type->error > 0));
    }

    private function structs(Block $script): void
    {
        $structs = array_filter($script->statements, static fn(Node $node): bool => $node instanceof StructDeclaration);
        foreach ($structs as $struct) {
            if (isset($this->structs[$struct->name])) {
                $kind = $this->structs[$struct->name]->error > 0 ? 'an error' : 'a struct';
                $this->problems[] = new Problem($struct->position, "There is already {$kind} `{$struct->name}`.");
                continue;
            }
            $this->structs[$struct->name] = Type::struct($struct->name);
            if ($struct->isError) {
                $this->structs[$struct->name]->error = count($this->structs);
            }
        }
        // Only now, since a field may have the type of a struct further down.
        foreach ($structs as $struct) {
            $type = $this->structs[$struct->name];
            foreach ($struct->fields as [$position, $name, $typeName, $default]) {
                $this->attempt(function () use ($type, $position, $name, $typeName, $default): void {
                    if (isset($type->fields[$name])) {
                        throw new Problem($position, "`{$type->name}` already has a field `{$name}`.");
                    }
                    // Known from here on, so that a mistake in its default is reported once.
                    $type->fields[$name] = ['type' => $this->type($typeName), 'default' => $default];
                });
            }
        }
        foreach ($structs as $struct) {
            $this->attempt(fn() => $this->refuseEndless($struct));
        }
        foreach ($structs as $struct) {
            foreach ($struct->fields as [, $name, , $default]) {
                if ($default !== null && isset($this->structs[$struct->name]->fields[$name])) {
                    $this->attempt(fn() => $this->expect($default, $this->structs[$struct->name]->fields[$name]['type'], "`{$name}`"));
                }
            }
        }
    }

    /** A struct inside itself would have no end. In a list it can, as a list may be empty. */
    private function refuseEndless(StructDeclaration $struct): void
    {
        $type = $this->structs[$struct->name];
        $seen = [];
        $next = [$type];
        while ($next !== []) {
            foreach (array_pop($next)->fields as $field) {
                if ($field['type'] === $type) {
                    throw new Problem($struct->position, "`{$struct->name}` contains itself, without end. Put it in a list.", "list<{$struct->name}>");
                }
                if ($field['type']->isStruct && !in_array($field['type'], $seen, true)) {
                    $seen[] = $next[] = $field['type'];
                }
            }
        }
    }

    private function attempt(\Closure $check): void
    {
        try {
            $check();
        } catch (Problem $problem) {
            $this->problems[] = $problem;
        }
    }

    private function signature(FunctionDeclaration $declaration): void
    {
        if ($declaration->name === 'print' || isset($this->functions[$declaration->name])) {
            throw new Problem($declaration->position, "There is already a function `{$declaration->name}`.");
        }
        if (count($declaration->parameters) > self::MAX_PARAMETERS) {
            throw new Problem($declaration->position, 'A function takes at most ' . self::MAX_PARAMETERS . ' parameters.');
        }
        $parameters = [];
        foreach ($declaration->parameters as $parameter) {
            $parameters[] = $this->type($parameter->type);
        }
        $result = $declaration->result === null ? Type::nothing() : $this->type($declaration->result);
        $fails = [];
        foreach ($declaration->fails as [$position, $name]) {
            if (isset($fails[$name])) {
                throw new Problem($position, "`{$name}` is listed twice.");
            }
            $fails[$name] = $this->error($name, $position);
        }
        $this->functions[$declaration->name] = new Signature($parameters, $result, $fails);
    }

    private function error(string $name, Position $position): Type
    {
        $type = $this->structs[$name] ?? null;
        if ($type === null || $type->error === 0) {
            throw new Problem($position, $type === null ? "There is no error `{$name}`." : "`{$name}` is a struct, not an error.", "error {$name}");
        }

        return $type;
    }

    private function type(TypeName $name): Type
    {
        if ($name->name === 'http.Handler' && $name->position->file !== null) {
            return Type::handler();
        }
        if ($name->item !== null) {
            if ($name->name !== 'list') {
                throw new Problem($name->position, "`{$name->name}` takes no type in `< >`.");
            }
            return Type::list($this->type($name->item));
        }
        $type = match ($name->name) {
            'int' => Type::int(),
            'bool' => Type::bool(),
            'string' => Type::string(),
            default => $this->structs[$name->name] ?? null,
        };
        if ($type !== null) {
            if ($type->error > 0) {
                throw new Problem($name->position, "`{$name->name}` is an error, and those are only for `fail`, `fails` and `catch`.");
            }
            return $type;
        }
        $write = match (strtolower($name->name)) {
            'int', 'integer', 'i64' => 'int',
            'bool', 'boolean' => 'bool',
            'string', 'str' => 'string',
            'list', 'array', 'vec' => 'list<int>',
            default => null,
        };
        $message = match (strtolower($name->name)) {
            'float', 'map' => "This version of Ceb does not have `{$name->name}` yet.",
            'list' => 'A list needs the type of its items.',
            'void' => 'A function that gives nothing back has no result type.',
            default => "There is no type `{$name->name}`.",
        };
        throw new Problem($name->position, $message, $write);
    }

    private function function(FunctionDeclaration $declaration): void
    {
        $signature = $this->functions[$declaration->name] ?? null;
        if ($signature === null || count($signature->parameters) !== count($declaration->parameters)) {
            return;
        }
        $this->variables = [];
        $this->loops = [];
        $this->function = $signature;
        foreach ($declaration->parameters as $index => $parameter) {
            $this->declare($parameter->name, $parameter->position, $signature->parameters[$index], false);
        }

        $before = count($this->problems);
        $wants = $signature->result->hasValue();
        $type = $this->block($declaration->body, $wants, $signature->result);
        if ($wants && $type !== null && $type !== Type::never() && $type !== $signature->result && $before === count($this->problems)) {
            $last = $declaration->body->statements[count($declaration->body->statements) - 1] ?? null;
            throw new Problem(
                $last->position ?? $declaration->position,
                $type === Type::nothing()
                    ? "`{$declaration->name}` must give back {$signature->result->described()}, but it can end here without one."
                    : "`{$declaration->name}` gives back {$signature->result->described()}, not {$type->described()}.",
            );
        }
    }

    /**
     * @param bool $wants Whether the last expression is the value of the block.
     * @param ?Type $expected Its type, if known: `[]` alone does not tell.
     * @return ?Type Null after a mistake in the last statement.
     */
    private function block(Block $block, bool $wants, ?Type $expected = null): ?Type
    {
        $outside = $this->variables;
        $this->depth++;
        $type = Type::nothing();
        $last = count($block->statements) - 1;
        foreach ($block->statements as $index => $statement) {
            if ($type === Type::never()) {
                $this->problems[] = new Problem($statement->position, 'This is never reached.');
                break;
            }
            try {
                $type = $this->statement($statement, $wants && $index === $last, $expected);
            } catch (Problem $problem) {
                $this->problems[] = $problem;
                $type = null;
            }
        }
        $this->variables = $outside;
        $this->depth--;

        return $type;
    }

    private function statement(Node $node, bool $wants, ?Type $expected): Type
    {
        if ($node instanceof IfElse) {
            return $this->if($node, $wants, $expected);
        }
        if ($node instanceof CatchFailures) {
            return $this->catch($node, $wants, $wants ? $expected : null);
        }
        if ($node instanceof Fail) {
            return $this->fail($node);
        }
        if ($node instanceof Expression) {
            return $this->expressionStatement($node, $wants, $expected);
        }
        if ($node instanceof Declaration) {
            $this->declaration($node);
        } elseif ($node instanceof Assignment) {
            $this->assignment($node);
        } elseif ($node instanceof WhileLoop) {
            $this->expect($node->condition, Type::bool(), 'The condition of a `while`');
            $broken = $this->loop($node->body);
            if ($node->condition instanceof Boolean && $node->condition->value && !$broken) {
                return Type::never();
            }
        } elseif ($node instanceof ForRange) {
            $this->expect($node->from, Type::int(), 'The start of a range');
            $this->expect($node->to, Type::int(), 'The end of a range');
            $outside = $this->variables;
            $this->declare($node->name, $node->position, Type::int(), false);
            $this->loop($node->body);
            $this->variables = $outside;
        } elseif ($node instanceof ForItem) {
            $list = $this->value($node->list);
            if ($list->item === null) {
                throw new Problem($node->list->position, "A `for` goes over a list or a range, and this is {$list->described()}.", $list === Type::int() ? "for {$node->name} in 0..10 {" : null);
            }
            $outside = $this->variables;
            $this->declare($node->name, $node->position, $list->item, false);
            $this->loop($node->body);
            $this->variables = $outside;
        } elseif ($node instanceof Leave) {
            if ($this->loops === []) {
                throw new Problem($node->position, '`' . ($node->loop ? 'break' : 'continue') . '` works only in a loop.');
            }
            if ($node->loop) {
                $this->loops[count($this->loops) - 1] = true;
            }
            return Type::never();
        } elseif ($node instanceof ReturnResult) {
            $this->return($node);
            return Type::never();
        } elseif ($node instanceof StructDeclaration) {
            if (($this->structs[$node->name] ?? null) === null || $this->depth > 1) {
                throw new Problem($node->position, ($node->isError ? 'An error' : 'A struct') . ' cannot be inside another block. Move it to the top level.');
            }
        } elseif ($node instanceof FunctionDeclaration) {
            if (!in_array($node, $this->declarations, true)) {
                throw new Problem($node->position, 'A function cannot be inside another block. Move it to the top level.');
            }
        } else {
            throw new \LogicException('Unchecked statement ' . $node::class);
        }

        return Type::nothing();
    }

    private function expressionStatement(Expression $node, bool $wants, ?Type $expected): Type
    {
        // The result of a call may be ignored: it can be made for what it does.
        $isCall = $node instanceof Call || $node instanceof MethodCall || $node instanceof Propagate;
        $type = match (true) {
            $node instanceof Call => $this->call($node, false, $wants ? $expected : null),
            $node instanceof MethodCall => $this->method($node),
            $node instanceof Propagate => $this->propagate($node, $wants ? $expected : null),
            default => $this->value($node, $wants ? $expected : null),
        };
        $this->types[$node] = $type;
        if ($wants) {
            return $type;
        }
        if (!$isCall) {
            throw $this->function !== null && $this->function->result === Type::nothing()
                ? new Problem($node->position, 'This value is not used. To give it back, the function needs a result type.', "): {$type->name} {")
                : new Problem($node->position, 'This value is not used.', 'print(...)');
        }

        return Type::nothing();
    }

    private function declaration(Declaration $node): void
    {
        $type = null;
        try {
            $given = $node->type === null ? null : $this->type($node->type);
            $type = $given;
            $type = $this->value($node->value, $given);
            if ($given !== null && $given !== $type) {
                throw new Problem($node->value->position, "`{$node->name}` is {$given->described()}, but this is {$type->described()}.");
            }
        } finally {
            $this->declare($node->name, $node->position, $type, $node->changes);
        }
    }

    private function declare(string $name, Position $position, ?Type $type, bool $changes): void
    {
        if (isset($this->variables[$name])) {
            throw new Problem($position, "There is already a variable `{$name}` here. Choose another name.");
        }
        $this->variables[$name] = ['type' => $type, 'changes' => $changes];
    }

    private function assignment(Assignment $node): void
    {
        $this->refuseFixed($node->target);
        $wanted = $this->value($node->target);
        $name = self::text($node->target);
        if ($node->operator !== null && $wanted !== Type::int() && !($wanted === Type::string() && $node->operator === Operator::Add)) {
            throw new Problem($node->position, "`{$node->operator->value}=` works on `int`, and `{$name}` is {$wanted->described()}.");
        }
        $type = $this->value($node->value, $wanted);
        if ($type !== $wanted) {
            throw new Problem($node->value->position, "`{$name}` is {$wanted->described()}, but this is {$type->described()}.", self::insert($wanted, $type, $node->value));
        }
    }

    /** What is changed must be a `var`, or inside one. */
    private function refuseFixed(Expression $target): void
    {
        $root = $target;
        while ($root instanceof Field || $root instanceof Item) {
            $root = $root instanceof Field ? $root->object : $root->list;
        }
        if (!$root instanceof Name) {
            throw new Problem($target->position, 'Only a variable, or something in one, can change.');
        }
        if (!isset($this->variables[$root->name])) {
            throw isset($this->scriptNames[$root->name]) && $this->function !== null
                ? $this->outside($root->name, $root->position)
                : new Problem($root->position, "There is no variable `{$root->name}`.", "var {$root->name} = ...");
        }
        if (!$this->variables[$root->name]['changes']) {
            throw new Problem($root->position, "`{$root->name}` cannot change. Only a `var` can.", "var {$root->name} = ...");
        }
    }

    /** `user.names[...]`, for messages. */
    private static function text(Expression $node): string
    {
        return match (true) {
            $node instanceof Name => $node->name,
            $node instanceof Field => self::text($node->object) . ".{$node->name}",
            $node instanceof Item => self::text($node->list) . '[...]',
            default => '...',
        };
    }

    /** How to turn a number into text, for who tries to add the two. */
    private static function insert(Type $wanted, Type $actual, Expression $node): ?string
    {
        return $wanted === Type::string() && $actual === Type::int() ? '"{' . self::text($node) . '}"' : null;
    }

    private function loop(Block $body): bool
    {
        $this->loops[] = false;
        $this->block($body, false);

        return array_pop($this->loops);
    }

    private function return(ReturnResult $node): void
    {
        if ($this->function === null) {
            throw new Problem($node->position, '`return` works only in a function.');
        }
        $result = $this->function->result;
        if ($node->value === null) {
            if ($result !== Type::nothing()) {
                throw new Problem($node->position, "This function must give back {$result->described()}.");
            }
            return;
        }
        $type = $this->value($node->value, $result);
        if ($result === Type::nothing()) {
            throw new Problem($node->value->position, 'This function has no result type.', "): {$type->name} {");
        }
        if ($type !== $result) {
            throw new Problem($node->value->position, "This function gives back {$result->described()}, not {$type->described()}.");
        }
    }

    private function fail(Fail $node): Type
    {
        $error = $this->error($node->error->struct, $node->error->position);
        $this->fields($node->error, $error);
        $this->types[$node->error] = $error;
        $this->needListed([$error->name => $error], $node->position);

        return Type::never();
    }

    /**
     * A function says in its first line what it can fail with. The script itself has none.
     *
     * @param array<string, Type> $errors
     */
    private function needListed(array $errors, Position $position): void
    {
        $missing = $this->function === null ? [] : array_diff_key($errors, $this->function->fails);
        if ($missing !== []) {
            $all = [...array_keys($this->function->fails), ...array_keys($missing)];
            throw new Problem($position, 'This function has to say that it can fail with ' . self::names($missing) . '.', 'fails ' . implode(', ', $all));
        }
    }

    /** @param array<string, mixed> $names */
    private static function names(array $names): string
    {
        $quoted = array_map(static fn(string $name): string => "`{$name}`", array_keys($names));
        $last = array_pop($quoted);

        return $quoted === [] ? $last : implode(', ', $quoted) . " and {$last}";
    }

    private function propagate(Propagate $node, ?Type $expected): Type
    {
        $type = $this->call($node->call, true, $expected);
        $fails = $this->functions[$node->call->function]->fails ?? [];
        if ($fails === []) {
            throw new Problem($node->position, "`{$node->call->function}` cannot fail. Remove the `?`.");
        }
        $this->needListed($fails, $node->position);

        return $type;
    }

    private function catch(CatchFailures $node, bool $wants, ?Type $expected): Type
    {
        $name = $node->call->function;
        $type = $this->call($node->call, true, $expected);
        $left = $fails = $this->functions[$name]->fails ?? [];
        if ($fails === []) {
            throw new Problem($node->position, "`{$name}` cannot fail. Remove the `catch`.");
        }
        $wants = $wants && $type->hasValue();
        $before = count($this->problems);
        foreach ($node->arms as $arm) {
            if ($left === []) {
                throw new Problem($arm->position, 'This is never reached: every failure is handled already.');
            }
            $error = null;
            if ($arm->error === null) {
                $left = [];
            } elseif (!isset($fails[$arm->error])) {
                throw new Problem($arm->position, "`{$name}` does not fail with `{$arm->error}`, but with " . self::names($fails) . '.');
            } elseif (!isset($left[$arm->error])) {
                throw new Problem($arm->position, "`{$arm->error}` is handled twice.");
            } else {
                $error = $fails[$arm->error];
                unset($left[$arm->error]);
            }
            $outside = $this->variables;
            foreach ($arm->fields as [$position, $field, $given]) {
                $fieldType = $error === null
                    ? throw new Problem($position, '`_` is for any failure, so it has no fields.')
                    : $error->fields[$field]['type'] ?? throw $this->noField($error, $field, $position);
                if (isset($this->variables[$given])) {
                    throw new Problem($position, "There is already a variable `{$given}` here. Give the field another name.", "{$field}: other");
                }
                $this->declare($given, $position, $fieldType, false);
            }
            $given = $this->block($arm->body, $wants, $type);
            $this->variables = $outside;
            if ($wants && $given !== null && $given !== Type::never() && $given !== $type && $before === count($this->problems)) {
                throw new Problem($arm->body->statements[count($arm->body->statements) - 1]->position ?? $arm->position, $given === Type::nothing()
                    ? "This must give {$type->described()} in place of the result, or leave."
                    : "`{$name}` gives {$type->described()}, and this is {$given->described()}.");
            }
        }
        if ($node->passesOn !== null) {
            if ($left === []) {
                throw new Problem($node->passesOn, 'Every failure is handled, so there is nothing for `?` to pass on. Remove it.');
            }
            $this->needListed($left, $node->passesOn);
        } elseif ($left !== []) {
            throw new Problem($node->position, "`{$name}` can also fail with " . self::names($left) . '. Handle it, or pass it on with `?` after the `}`.', array_key_first($left) . ' -> ...');
        }
        if ($before !== count($this->problems)) {
            // Already reported, inside.
            $type = Type::nothing();
        }
        $this->types[$node] = $wants ? $type : Type::nothing();

        return $this->types[$node];
    }

    private function if(IfElse $node, bool $wants, ?Type $expected = null): Type
    {
        $this->expect($node->condition, Type::bool(), 'The condition of an `if`');
        $before = count($this->problems);
        $then = $this->block($node->then, $wants, $expected);
        $else = $node->else === null ? Type::nothing() : $this->block($node->else, $wants, $expected);
        if ($before !== count($this->problems) || $then === null || $else === null) {
            // Already reported, inside.
            $type = Type::nothing();
        } elseif ($then === Type::never()) {
            $type = $else;
        } elseif ($else === Type::never() || $then === $else) {
            $type = $then;
        } elseif ($then === Type::nothing() || $else === Type::nothing()) {
            $type = Type::nothing();
        } else {
            throw new Problem($node->position, "One side of this `if` is `{$then->name}` and the other `{$else->name}`.");
        }
        $this->types[$node] = $type;

        return $type;
    }

    /** The type of an expression that must have a value. */
    private function value(Expression $node, ?Type $expected = null): Type
    {
        $before = count($this->problems);
        $type = match (true) {
            $node instanceof Integer => Type::int(),
            $node instanceof Boolean => Type::bool(),
            $node instanceof Name => $this->variable($node),
            $node instanceof Negate => $this->expect($node->operand, Type::int(), '`-`'),
            $node instanceof Not => $this->expect($node->operand, Type::bool(), '`!`'),
            $node instanceof Binary => $this->binary($node),
            $node instanceof Logic => $this->both($node->left, $node->right, Type::bool(), $node->and ? '`&&`' : '`||`'),
            $node instanceof Compare => $this->compare($node),
            $node instanceof Call => $this->call($node, false, $expected),
            $node instanceof MethodCall => $this->method($node),
            $node instanceof IfElse => $this->if($node, true, $expected),
            $node instanceof Propagate => $this->propagate($node, $expected),
            $node instanceof CatchFailures => $this->catch($node, true, $expected),
            $node instanceof Fail => $this->fail($node),
            $node instanceof Text => $this->textOf($node),
            $node instanceof ListOf => $this->listOf($node, $expected),
            $node instanceof StructOf => $this->structOf($node),
            $node instanceof Field => $this->field($node),
            $node instanceof Item => $this->item($node),
            default => throw new \LogicException('Unchecked expression ' . $node::class),
        };
        if (count($this->problems) > $before) {
            // Something inside is wrong and reported; its type means nothing.
            throw array_pop($this->problems);
        }
        if (!$type->hasValue()) {
            throw new Problem($node->position, match (true) {
                $node instanceof Call => "`{$node->function}` gives no value back.",
                $node instanceof MethodCall => "`{$node->method}` gives no value back.",
                $node instanceof Propagate, $node instanceof CatchFailures => "`{$node->call->function}` gives no value back.",
                $node instanceof Fail => 'A `fail` leaves here, so this never gets a value.',
                $node instanceof IfElse && $node->else === null => 'An `if` used as a value needs an `else`.',
                default => 'This `if` gives no value on every side.',
            });
        }
        $this->types[$node] = $type;

        return $type;
    }

    private function expect(Expression $node, Type $type, string $who): Type
    {
        $this->need($node, $this->value($node, $type), $type, $who);

        return $type;
    }

    private function need(Expression $node, Type $actual, Type $type, string $who): void
    {
        if ($actual !== $type) {
            throw new Problem(
                $node->position,
                "{$who} needs {$type->described()}, and this is {$actual->described()}.",
                $type === Type::bool() && $actual === Type::int() && $node instanceof Name ? "{$node->name} != 0" : self::insert($type, $actual, $node),
            );
        }
    }

    private function both(Expression $left, Expression $right, Type $type, string $who): Type
    {
        $this->expect($left, $type, $who);

        return $this->expect($right, $type, $who);
    }

    private function binary(Binary $node): Type
    {
        $sign = "`{$node->operator->value}`";
        if ($node->operator !== Operator::Add) {
            return $this->both($node->left, $node->right, Type::int(), $sign);
        }
        $left = $this->value($node->left);
        $right = $this->value($node->right);
        if ($left === Type::string() || $right === Type::string()) {
            // Two texts are joined.
            $number = $left === Type::string() ? $node->right : $node->left;
            if ($left !== $right) {
                $other = $left === Type::string() ? $right : $left;
                throw new Problem($number->position, "`+` joins two texts, and this is {$other->described()}.", self::insert(Type::string(), $other, $number));
            }
            return $left;
        }
        $this->need($node->left, $left, Type::int(), $sign);
        $this->need($node->right, $right, Type::int(), $sign);

        return Type::int();
    }

    private function textOf(Text $node): Type
    {
        foreach ($node->parts as $part) {
            if (!is_string($part)) {
                $this->shown($part, 'A text');
            }
        }

        return Type::string();
    }

    private function shown(Expression $node, string $who): void
    {
        $type = $this->value($node);
        if ($type->item !== null || $type->isStruct) {
            throw new Problem($node->position, "{$who} can show `string`, `int` and `bool`, and this is {$type->described()}.");
        }
    }

    private function listOf(ListOf $node, ?Type $expected): Type
    {
        $item = $expected?->item;
        foreach ($node->items as $value) {
            $type = $this->value($value, $item);
            $item ??= $type;
            if ($type !== $item) {
                throw new Problem($value->position, "This list has {$item->described()} in it, and this is {$type->described()}.");
            }
        }
        if ($item === null) {
            throw new Problem($node->position, 'An empty list does not tell what goes in it. Write the type.', 'let names: list<string> = []');
        }

        return Type::list($item);
    }

    private function structOf(StructOf $node): Type
    {
        $type = $this->structs[$node->struct] ?? throw new Problem($node->position, "There is no struct `{$node->struct}`.");
        if ($type->error > 0) {
            throw new Problem($node->position, "`{$node->struct}` is an error.", "fail {$node->struct}");
        }
        $this->fields($node, $type);

        return $type;
    }

    private function fields(StructOf $node, Type $type): void
    {
        $given = [];
        foreach ($node->fields as [$position, $name, $value]) {
            if (isset($given[$name])) {
                throw new Problem($position, "`{$name}` is given twice.");
            }
            $given[$name] = true;
            $field = $type->fields[$name] ?? throw $this->noField($type, $name, $position);
            $this->expect($value, $field['type'], "`{$name}`");
        }
        foreach ($type->fields as $name => $field) {
            if (!isset($given[$name]) && $field['default'] === null) {
                throw new Problem($node->position, "`{$type->name}` needs its field `{$name}`.", "{$name}: ...");
            }
        }
    }

    private function noField(Type $type, string $name, Position $position): Problem
    {
        $fields = implode(', ', array_map(static fn(string $field): string => "`{$field}`", array_keys($type->fields)));

        return new Problem($position, "`{$type->name}` has no field `{$name}`" . ($fields === '' ? '.' : ". It has {$fields}."));
    }

    private function field(Field $node): Type
    {
        $type = $this->value($node->object);
        if ($type->isStruct) {
            return $type->fields[$node->name]['type'] ?? throw $this->noField($type, $node->name, $node->position);
        }
        if ($type->isInMemory() && $node->name === 'len') {
            return Type::int();
        }
        throw new Problem(
            $node->position,
            ucfirst($type->described()) . " has no `{$node->name}`.",
            $type->isInMemory() && in_array($node->name, ['length', 'size', 'count'], true) ? 'len' : null,
        );
    }

    private function item(Item $node): Type
    {
        $list = $this->value($node->list);
        $item = $list->item ?? throw new Problem($node->position, "Only a list has items, and this is {$list->described()}.");
        $this->expect($node->index, Type::int(), 'The place in a list');

        return $item;
    }

    private function method(MethodCall $node): Type
    {
        $object = $this->value($node->object);
        [$wanted, $result] = match (true) {
            $node->method === 'push' && $object->item !== null => [$object->item, Type::nothing()],
            $node->method === 'split' && $object === Type::string() => [Type::string(), Type::list(Type::string())],
            $node->method === 'len' && $object->isInMemory() && !$object->isStruct => throw new Problem($node->position, '`len` is not called.', 'len'),
            default => throw new Problem($node->position, ucfirst($object->described()) . " has no `{$node->method}(...)`."),
        };
        if (count($node->arguments) !== 1) {
            throw new Problem($node->position, "`{$node->method}` takes 1 value, and got " . count($node->arguments) . '.');
        }
        $this->expect($node->arguments[0], $wanted, "`{$node->method}`");
        if ($node->method === 'push') {
            $this->refuseFixed($node->object);
        }

        return $result;
    }

    private function compare(Compare $node): Type
    {
        $sign = "`{$node->comparison->value}`";
        if ($node->comparison !== Comparison::Equal && $node->comparison !== Comparison::NotEqual) {
            $this->both($node->left, $node->right, Type::int(), $sign);
            return Type::bool();
        }
        $left = $this->value($node->left);
        $right = $this->value($node->right);
        if ($left !== $right) {
            throw new Problem($node->position, "{$sign} compares two of the same type, not `{$left->name}` and `{$right->name}`.");
        }
        if ($left->item !== null || $left->isStruct) {
            throw new Problem($node->position, "{$sign} does not compare lists and structs yet.");
        }

        return Type::bool();
    }

    private function variable(Name $node): Type
    {
        if (isset($this->variables[$node->name])) {
            // Its own line has a mistake. Any type will do, as nothing gets compiled.
            return $this->variables[$node->name]['type'] ?? throw new Problem($node->position, "`{$node->name}` has a mistake in its own line.");
        }
        if ($this->function !== null && isset($this->scriptNames[$node->name])) {
            throw $this->outside($node->name, $node->position);
        }
        $write = match (strtolower($node->name)) {
            'true' => 'true',
            'false' => 'false',
            default => null,
        };
        throw new Problem($node->position, match (true) {
            isset($this->functions[$node->name]) => "`{$node->name}` is a function. Call it with `{$node->name}(...)`.",
            in_array(strtolower($node->name), ['null', 'nil', 'undefined'], true) => 'Ceb has no null.',
            default => "There is nothing called `{$node->name}`.",
        }, $write);
    }

    private function outside(string $name, Position $position): Problem
    {
        return new Problem($position, "A function does not see `{$name}`, which is outside it. Pass it as a parameter.");
    }

    /** `mysql.query("... where id = ?", id)`: the statement, and then a value for each `?` in it. */
    private function statementWith(Call $node, Signature $signature): Signature
    {
        $sql = $node->arguments[0] ?? throw new Problem($node->position, "`{$node->function}` needs a statement.", "{$node->function}(\"select ...\")");
        if ($sql instanceof Text && array_any($sql->parts, static fn(string|Expression $part): bool => !is_string($part))) {
            // The one mistake that lets strangers write statements of their own.
            throw new Problem($sql->position, 'Values do not go into the text of a statement. Write `?` for each, and give them after it.', "{$node->function}(\"... where id = ?\", id)");
        }
        $count = count($node->arguments) - 1;
        if ($sql instanceof Text) {
            // Not those in quotes or comments.
            $outside = (string) preg_replace('/\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.|"")*"|`[^`]*`|--\s.*|#.*|\/\*.*?\*\//s', '', implode('', $sql->parts));
            $marks = substr_count($outside, '?');
            if ($marks !== $count) {
                throw new Problem($node->position, "This statement has {$marks} `?`, and gets {$count} " . ($count === 1 ? 'value.' : 'values.'));
            }
        }
        $parameters = [Type::string()];
        foreach (array_slice($node->arguments, 1) as $value) {
            $type = $this->value($value);
            if (!in_array($type, [Type::int(), Type::string(), Type::bool()], true)) {
                throw new Problem($value->position, "A statement takes `int`, `string` and `bool`, and this is {$type->described()}.");
            }
            $parameters[] = $type;
        }

        return new Signature($parameters, $signature->result, $signature->fails);
    }

    /** What a row can be: a struct with a simple value for each column, or one such value. */
    private function needRow(Call $node, Type $result): void
    {
        $row = $node->function === 'mysql.query' ? $result->item : $result;
        if ($row === null) {
            throw new Problem($node->position, "`mysql.query` gives a list, and this is to be {$result->described()}.", "list<{$result->name}>");
        }
        $simple = [Type::int(), Type::string(), Type::bool()];
        if ($row->isStruct && $row->fields !== []) {
            foreach ($row->fields as $name => $field) {
                if (!in_array($field['type'], $simple, true)) {
                    throw new Problem($node->position, "A column gives an `int`, a `string` or a `bool`, and `{$name}` is {$field['type']->described()}.");
                }
            }
        } elseif (!in_array($row, $simple, true)) {
            throw new Problem($node->position, "A row cannot become {$row->described()}. It can be a struct with a field for each column.");
        }
    }

    /** The name of a function, given to another that will call it. */
    private function handler(Expression $node, string $for): void
    {
        $name = $node instanceof Name && !isset($this->variables[$node->name]) ? $node->name : '';
        $signature = $this->functions[$name]
            ?? throw new Problem($node->position, "`{$for}` takes the name of a function here.", 'handle');
        $wanted = [$this->structs['http.Request']];
        if ($signature->parameters !== $wanted || $signature->result !== $this->structs['http.Response']) {
            throw new Problem($node->position, "`{$name}` has to take a request and give a response.", "fn {$name}(request: http.Request): http.Response {");
        }
        if ($signature->fails !== []) {
            throw new Problem($node->position, "`{$name}` can fail with " . self::names($signature->fails) . ', and nobody is there to handle that. Make a response of it with `catch`.');
        }
        $this->types[$node] = Type::functionName();
    }

    private function needJson(Type $type, Position $position): void
    {
        if ($type === Type::handler() || $type->error > 0 || !$type->hasValue()) {
            throw new Problem($position, "{$type->described()} cannot be JSON.");
        }
    }

    /**
     * @param bool $isHandled Whether a `?` or a `catch` is there for its failures.
     * @param ?Type $expected What it is to give, which only `json.read` asks about.
     */
    private function call(Call $node, bool $isHandled = false, ?Type $expected = null): Type
    {
        $count = count($node->arguments);
        if ($node->function === 'print') {
            if ($count !== 1) {
                throw new Problem($node->position, "`print` takes one value, and got {$count}.");
            }
            $this->shown($node->arguments[0], '`print`');
            return Type::nothing();
        }
        $signature = $this->functions[$node->function] ?? null;
        if ($signature === null) {
            throw new Problem($node->position, "There is no function `{$node->function}`.");
        }
        $isStatement = in_array($node->function, ['mysql.query', 'mysql.one', 'mysql.run'], true);
        if ($isStatement) {
            $signature = $this->statementWith($node, $signature);
        }
        $wanted = count($signature->parameters);
        if ($count !== $wanted) {
            throw new Problem($node->position, "`{$node->function}` takes {$wanted} " . ($wanted === 1 ? 'value' : 'values') . ", and got {$count}.");
        }
        $result = $signature->result;
        foreach ($node->arguments as $index => $argument) {
            $parameter = $signature->parameters[$index];
            if ($parameter === Type::anything()) {
                $given = $this->value($argument);
                if ($node->function === 'json.write') {
                    $this->needJson($given, $argument->position);
                }
            } elseif ($parameter === Type::functionName()) {
                $this->types[$argument] = $parameter;
            } elseif ($parameter === Type::handler()) {
                $this->handler($argument, $node->function);
            } else {
                $this->expect($argument, $parameter, "`{$node->function}`");
            }
        }
        if ($result === Type::anything()) {
            $result = $expected ?? throw new Problem($node->position, "`{$node->function}` has to know what to give. Write the type.", "let value: User = {$node->function}(...)" . ($signature->fails === [] ? '' : '?'));
            if ($node->function === 'json.read') {
                $this->needJson($result, $node->position);
            }
            if ($isStatement) {
                $this->needRow($node, $result);
            }
        }
        $this->types[$node] = $result;

        if ($signature->fails !== [] && !$isHandled) {
            throw new Problem(
                $node->position,
                "`{$node->function}` can fail with " . self::names($signature->fails) . '. Pass that on with `?`, or handle it with `catch`.',
                "{$node->function}(...)?",
            );
        }

        return $result;
    }
}
