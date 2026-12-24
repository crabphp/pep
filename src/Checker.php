<?php

declare(strict_types=1);

namespace Ceb;

use Ceb\Ast\Assignment;
use Ceb\Ast\Binary;
use Ceb\Ast\Block;
use Ceb\Ast\Boolean;
use Ceb\Ast\Call;
use Ceb\Ast\Compare;
use Ceb\Ast\Declaration;
use Ceb\Ast\Expression;
use Ceb\Ast\ForRange;
use Ceb\Ast\FunctionDeclaration;
use Ceb\Ast\IfElse;
use Ceb\Ast\Integer;
use Ceb\Ast\Leave;
use Ceb\Ast\Logic;
use Ceb\Ast\Name;
use Ceb\Ast\Negate;
use Ceb\Ast\Node;
use Ceb\Ast\Not;
use Ceb\Ast\ReturnResult;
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

    /** @var array<string, Signature> */
    private array $functions = [];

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

    /** @var list<bool> The loops around this place, innermost last: has it a `break`? */
    private array $loops = [];

    public function __construct()
    {
        $this->types = new \SplObjectStorage();
    }

    public function check(Block $script): Checked
    {
        $this->declarations = array_filter($script->statements, static fn(Node $node): bool => $node instanceof FunctionDeclaration);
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

        return new Checked($script, $this->types, $this->functions);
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
        $result = $declaration->result === null ? Type::Nothing : $this->type($declaration->result);
        $this->functions[$declaration->name] = new Signature($parameters, $result);
    }

    private function type(TypeName $name): Type
    {
        $type = Type::tryFrom($name->name);
        if ($type !== null && $type->hasValue()) {
            return $type;
        }
        $write = match (strtolower($name->name)) {
            'int', 'integer', 'i64' => 'int',
            'bool', 'boolean' => 'bool',
            default => null,
        };
        $message = match (strtolower($name->name)) {
            'string', 'float', 'list', 'map' => "This version of Ceb does not have `{$name->name}` yet.",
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
        $type = $this->block($declaration->body, $wants);
        if ($wants && $type !== null && $type !== Type::Never && $type !== $signature->result && $before === count($this->problems)) {
            $last = $declaration->body->statements[count($declaration->body->statements) - 1] ?? null;
            throw new Problem(
                $last->position ?? $declaration->position,
                $type === Type::Nothing
                    ? "`{$declaration->name}` must give back an `{$signature->result->value}`, but it can end here without one."
                    : "`{$declaration->name}` gives back an `{$signature->result->value}`, not a `{$type->value}`.",
            );
        }
    }

    /**
     * @param bool $wants Whether the last expression is the value of the block.
     * @return ?Type Null after a mistake in the last statement.
     */
    private function block(Block $block, bool $wants): ?Type
    {
        $outside = $this->variables;
        $type = Type::Nothing;
        $last = count($block->statements) - 1;
        foreach ($block->statements as $index => $statement) {
            if ($type === Type::Never) {
                $this->problems[] = new Problem($statement->position, 'This is never reached.');
                break;
            }
            try {
                $type = $this->statement($statement, $wants && $index === $last);
            } catch (Problem $problem) {
                $this->problems[] = $problem;
                $type = null;
            }
        }
        $this->variables = $outside;

        return $type;
    }

    private function statement(Node $node, bool $wants): Type
    {
        if ($node instanceof IfElse) {
            return $this->if($node, $wants);
        }
        if ($node instanceof Expression) {
            return $this->expressionStatement($node, $wants);
        }
        if ($node instanceof Declaration) {
            $this->declaration($node);
        } elseif ($node instanceof Assignment) {
            $this->assignment($node);
        } elseif ($node instanceof WhileLoop) {
            $this->expect($node->condition, Type::Boolean, 'The condition of a `while`');
            $broken = $this->loop($node->body);
            if ($node->condition instanceof Boolean && $node->condition->value && !$broken) {
                return Type::Never;
            }
        } elseif ($node instanceof ForRange) {
            $this->expect($node->from, Type::Integer, 'The start of a range');
            $this->expect($node->to, Type::Integer, 'The end of a range');
            $outside = $this->variables;
            $this->declare($node->name, $node->position, Type::Integer, false);
            $this->loop($node->body);
            $this->variables = $outside;
        } elseif ($node instanceof Leave) {
            if ($this->loops === []) {
                throw new Problem($node->position, '`' . ($node->loop ? 'break' : 'continue') . '` works only in a loop.');
            }
            if ($node->loop) {
                $this->loops[count($this->loops) - 1] = true;
            }
            return Type::Never;
        } elseif ($node instanceof ReturnResult) {
            $this->return($node);
            return Type::Never;
        } elseif ($node instanceof FunctionDeclaration) {
            if (!in_array($node, $this->declarations, true)) {
                throw new Problem($node->position, 'A function cannot be inside another block. Move it to the top level.');
            }
        } else {
            throw new \LogicException('Unchecked statement ' . $node::class);
        }

        return Type::Nothing;
    }

    private function expressionStatement(Expression $node, bool $wants): Type
    {
        // The result of a call may be ignored: it can be made for what it does.
        $type = $node instanceof Call ? $this->call($node) : $this->value($node);
        if ($wants) {
            return $type;
        }
        if (!$node instanceof Call) {
            throw $this->function !== null && $this->function->result === Type::Nothing
                ? new Problem($node->position, 'This value is not used. To give it back, the function needs a result type.', "): {$type->value} {")
                : new Problem($node->position, 'This value is not used.', 'print(...)');
        }

        return Type::Nothing;
    }

    private function declaration(Declaration $node): void
    {
        $type = null;
        try {
            $given = $node->type === null ? null : $this->type($node->type);
            $type = $this->value($node->value);
            if ($given !== null && $given !== $type) {
                throw new Problem($node->value->position, "`{$node->name}` is `{$given->value}`, but this is `{$type->value}`.");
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
        if (!isset($this->variables[$node->name])) {
            throw isset($this->scriptNames[$node->name]) && $this->function !== null
                ? $this->outside($node->name, $node->position)
                : new Problem($node->position, "There is no variable `{$node->name}`.", "var {$node->name} = ...");
        }
        $variable = $this->variables[$node->name];
        if (!$variable['changes']) {
            throw new Problem($node->position, "`{$node->name}` cannot change. Only a `var` can.", "var {$node->name} = ...");
        }
        $type = $this->value($node->value);
        if ($variable['type'] === null) {
            return;
        }
        if ($node->operator !== null && $variable['type'] !== Type::Integer) {
            throw new Problem($node->position, "`{$node->operator->value}=` works on `int`, and `{$node->name}` is `{$variable['type']->value}`.");
        }
        if ($type !== $variable['type']) {
            throw new Problem($node->value->position, "`{$node->name}` is `{$variable['type']->value}`, but this is `{$type->value}`.");
        }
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
            if ($result !== Type::Nothing) {
                throw new Problem($node->position, "This function must give back an `{$result->value}`.");
            }
            return;
        }
        $type = $this->value($node->value);
        if ($result === Type::Nothing) {
            throw new Problem($node->value->position, 'This function has no result type.', "): {$type->value} {");
        }
        if ($type !== $result) {
            throw new Problem($node->value->position, "This function gives back an `{$result->value}`, not a `{$type->value}`.");
        }
    }

    private function if(IfElse $node, bool $wants): Type
    {
        $this->expect($node->condition, Type::Boolean, 'The condition of an `if`');
        $before = count($this->problems);
        $then = $this->block($node->then, $wants);
        $else = $node->else === null ? Type::Nothing : $this->block($node->else, $wants);
        if ($before !== count($this->problems) || $then === null || $else === null) {
            // Already reported, inside.
            $type = Type::Nothing;
        } elseif ($then === Type::Never) {
            $type = $else;
        } elseif ($else === Type::Never || $then === $else) {
            $type = $then;
        } elseif ($then === Type::Nothing || $else === Type::Nothing) {
            $type = Type::Nothing;
        } else {
            throw new Problem($node->position, "One side of this `if` is `{$then->value}` and the other `{$else->value}`.");
        }
        $this->types[$node] = $type;

        return $type;
    }

    /** The type of an expression that must have a value. */
    private function value(Expression $node): Type
    {
        $before = count($this->problems);
        $type = match (true) {
            $node instanceof Integer => Type::Integer,
            $node instanceof Boolean => Type::Boolean,
            $node instanceof Name => $this->variable($node),
            $node instanceof Negate => $this->expect($node->operand, Type::Integer, '`-`'),
            $node instanceof Not => $this->expect($node->operand, Type::Boolean, '`!`'),
            $node instanceof Binary => $this->both($node->left, $node->right, Type::Integer, "`{$node->operator->value}`"),
            $node instanceof Logic => $this->both($node->left, $node->right, Type::Boolean, $node->and ? '`&&`' : '`||`'),
            $node instanceof Compare => $this->compare($node),
            $node instanceof Call => $this->call($node),
            $node instanceof IfElse => $this->if($node, true),
            default => throw new \LogicException('Unchecked expression ' . $node::class),
        };
        if (count($this->problems) > $before) {
            // Something inside is wrong and reported; its type means nothing.
            throw array_pop($this->problems);
        }
        if (!$type->hasValue()) {
            throw new Problem($node->position, match (true) {
                $node instanceof Call => "`{$node->function}` gives no value back.",
                $node instanceof IfElse && $node->else === null => 'An `if` used as a value needs an `else`.',
                default => 'This `if` gives no value on every side.',
            });
        }
        $this->types[$node] = $type;

        return $type;
    }

    private function expect(Expression $node, Type $type, string $who): Type
    {
        $actual = $this->value($node);
        if ($actual !== $type) {
            throw new Problem(
                $node->position,
                "{$who} needs `{$type->value}`, and this is `{$actual->value}`.",
                $type === Type::Boolean && $node instanceof Name ? "{$node->name} != 0" : null,
            );
        }

        return $type;
    }

    private function both(Expression $left, Expression $right, Type $type, string $who): Type
    {
        $this->expect($left, $type, $who);

        return $this->expect($right, $type, $who);
    }

    private function compare(Compare $node): Type
    {
        $sign = "`{$node->comparison->value}`";
        if ($node->comparison !== Comparison::Equal && $node->comparison !== Comparison::NotEqual) {
            $this->both($node->left, $node->right, Type::Integer, $sign);
            return Type::Boolean;
        }
        $left = $this->value($node->left);
        $right = $this->value($node->right);
        if ($left !== $right) {
            throw new Problem($node->position, "{$sign} compares two of the same type, not `{$left->value}` and `{$right->value}`.");
        }

        return Type::Boolean;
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

    private function call(Call $node): Type
    {
        $count = count($node->arguments);
        if ($node->function === 'print') {
            if ($count !== 1) {
                throw new Problem($node->position, "`print` takes one value, and got {$count}.");
            }
            $this->value($node->arguments[0]);
            return Type::Nothing;
        }
        $signature = $this->functions[$node->function] ?? null;
        if ($signature === null) {
            throw new Problem($node->position, "There is no function `{$node->function}`.");
        }
        $wanted = count($signature->parameters);
        if ($count !== $wanted) {
            throw new Problem($node->position, "`{$node->function}` takes {$wanted} " . ($wanted === 1 ? 'value' : 'values') . ", and got {$count}.");
        }
        foreach ($node->arguments as $index => $argument) {
            $this->expect($argument, $signature->parameters[$index], "`{$node->function}`");
        }

        return $signature->result;
    }
}
