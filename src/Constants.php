<?php

declare(strict_types=1);

namespace Pep;

use Pep\Ast\Binary;
use Pep\Ast\Block;
use Pep\Ast\Boolean;
use Pep\Ast\Call;
use Pep\Ast\CallValue;
use Pep\Ast\CatchArm;
use Pep\Ast\CatchFailures;
use Pep\Ast\Compare;
use Pep\Ast\ConstantDeclaration;
use Pep\Ast\Decimal;
use Pep\Ast\Declaration;
use Pep\Ast\EnumDeclaration;
use Pep\Ast\Expression;
use Pep\Ast\ForItem;
use Pep\Ast\ForRange;
use Pep\Ast\FunctionDeclaration;
use Pep\Ast\FunctionOf;
use Pep\Ast\IfLet;
use Pep\Ast\Integer;
use Pep\Ast\Invert;
use Pep\Ast\ListOf;
use Pep\Ast\Logic;
use Pep\Ast\MapOf;
use Pep\Ast\MethodCall;
use Pep\Ast\Name;
use Pep\Ast\Negate;
use Pep\Ast\Node;
use Pep\Ast\Not;
use Pep\Ast\Parameter;
use Pep\Ast\Pattern;
use Pep\Ast\Propagate;
use Pep\Ast\Range;
use Pep\Ast\StructDeclaration;
use Pep\Ast\StructOf;
use Pep\Ast\Text;
use Pep\Ast\TypeDeclaration;
use Pep\Ast\TypeName;
use Pep\Ast\VariantOf;

/**
 * Works out what each `const` is, and puts the value in where its name stands. All that comes after this
 * sees only a number, a text or a bool that is written there, so a constant costs nothing while running.
 */
final class Constants
{
    /** In bytes. One text can have others in it, which have others in them. */
    private const int LONGEST_TEXT = 1_000_000;

    private const string WHAT = 'A constant is an `int`, a `float`, a `bool` or a `string`.';

    /** @var list<Problem> */
    public array $problems = [];

    /** @var array<string, ConstantDeclaration> */
    private array $declared = [];

    /** @var array<string, int|float|bool|string|null> Null after a mistake. */
    private array $values = [];

    /** @var array<string, true> Those whose value is being worked out, in this order. */
    private array $unfinished = [];

    /** @var array<string, true> The functions and the variables of the script, which no constant can have in it. */
    private array $functions = [];

    /** @var array<string, true> */
    private array $variables = [];

    /** @var array<string, TypeName> What `type` gives a name to. */
    private array $types = [];

    /** @var array<string, true> The structs, enums and errors, and all other types that are made of some. */
    private array $larger = ['list' => true, 'map' => true, 'fn' => true];

    /**
     * @param \Closure(Expression, ?Type): Type $check The type of an expression, or a Problem.
     * @param \Closure(TypeName): Type $type The same for the name of one.
     */
    public function __construct(
        private readonly Block $script,
        private readonly ?Program $program,
        private readonly \Closure $check,
        private readonly \Closure $type,
    ) {
        foreach ($script->statements as $node) {
            if ($node instanceof ConstantDeclaration) {
                if (isset($this->declared[$node->name])) {
                    $this->problems[] = new Problem($node->position, "There is already a constant `{$node->name}`.");
                    continue;
                }
                $this->declared[$node->name] = $node;
            }
        }
    }

    /** The script with a value for each name of a constant, and without what declares them. */
    public function putIn(): Block
    {
        if ($this->declared === []) {
            return $this->script;
        }
        foreach ($this->script->statements as $node) {
            match (true) {
                $node instanceof FunctionDeclaration => $this->functions[$node->name] = true,
                $node instanceof Declaration => $this->variables[$node->name] = true,
                // One with a `T` is no other name for one type: the checker says what it is with its `< >`.
                $node instanceof TypeDeclaration => $node->types === [] ? $this->types[$node->name] = $node->type : null,
                $node instanceof StructDeclaration, $node instanceof EnumDeclaration => $this->larger[$node->name] = true,
                default => null,
            };
        }
        foreach ($this->declared as $name => $node) {
            try {
                $this->refuseName($node);
            } catch (Problem $problem) {
                $this->problems[] = $problem;
                $this->values[$name] = null;
            }
        }
        // The checker says what is wrong with those, where the variable is.
        $this->leaveOutVariables($this->script->statements);
        foreach (array_keys($this->declared) as $name) {
            $this->valueOf($name);
        }
        $statements = array_filter($this->script->statements, static fn(Node $node): bool => !$node instanceof ConstantDeclaration);

        // The library comes along with the script, and has names of its own.
        return new Block($this->script->position, array_map(fn(Node $node): Node => $node->position->isLibrary ? $node : $this->replaced($node), array_values($statements)));
    }

    /** Whether this file has a constant with this name. */
    public function has(string $name, Position $position): bool
    {
        return $this->declared !== [] && !$position->isLibrary && isset($this->declared[$this->program?->own($name, $position) ?? $name]);
    }

    /** Whether that is what a name stands for that was left as it is, because of a mistake. */
    public function isBroken(Name $node): bool
    {
        return !$node->position->isLibrary && isset($this->declared[$node->function ?? $node->name]);
    }

    /** Whether something with this name in the whole program is one. */
    public function isOne(string $name): bool
    {
        return isset($this->declared[$name]);
    }

    /** The name of the constant that this is the value of. */
    public static function nameOf(Node $node): ?string
    {
        return $node instanceof Integer || $node instanceof Decimal || $node instanceof Boolean || $node instanceof Text ? $node->name : null;
    }

    /** Whether a `const` can have this value, as far as can be seen. */
    public static function canBe(Expression $node): bool
    {
        return match (true) {
            $node instanceof Integer, $node instanceof Decimal, $node instanceof Boolean => true,
            $node instanceof Text => array_all($node->parts, static fn(string|Expression $part): bool => is_string($part) || self::canBe($part)),
            $node instanceof Negate, $node instanceof Not, $node instanceof Invert => self::canBe($node->operand),
            $node instanceof Binary, $node instanceof Compare, $node instanceof Logic => self::canBe($node->left) && self::canBe($node->right),
            default => false,
        };
    }

    /** The `const` that a variable could be, if its value is a simple one. */
    public static function written(Declaration $node): ?string
    {
        if ($node->changes || !self::canBe($node->value)) {
            return null;
        }
        $value = Habits::calculated($node->value);
        $value = $node->value instanceof Binary ? substr($value, 1, -1) : $value;

        return "const {$node->name}" . ($node->type === null ? '' : ": {$node->type->written()}") . ' = ' . (str_contains($value, '(...)') ? '...' : $value);
    }

    private function refuseName(ConstantDeclaration $node): void
    {
        $name = $this->program?->inWordsOf($node->position, $node->name) ?? $node->name;
        if (isset($this->functions[$node->name]) || $name === 'print') {
            throw new Problem($node->position, "There is already a function `{$node->name}`.");
        }
        if ($name === 'int' || in_array($name, Lexer::MODULES, true)) {
            throw new Problem($node->position, "`{$name}` is a part of Pep. Choose another name.");
        }
        $file = $this->program?->fileCalled($name, $node->position);
        if ($file !== null) {
            throw new Problem($node->position, "`{$name}` is the file `{$file}` here. Choose another name for the constant, or for the file with `as`.");
        }
    }

    /** No variable can have the name of a constant. If one has, it is not clear what the name means. */
    private function leaveOutVariables(mixed $node): void
    {
        if (is_array($node)) {
            array_walk($node, $this->leaveOutVariables(...));

            return;
        }
        if (!$node instanceof Node || $node instanceof TypeName || $node->position->isLibrary) {
            return;
        }
        $names = match (true) {
            $node instanceof Declaration, $node instanceof Parameter, $node instanceof ForRange, $node instanceof IfLet => [$node->name],
            $node instanceof ForItem => [$node->name, $node->key],
            $node instanceof Pattern => [$node->name, ...array_column($node->fields, 2)],
            $node instanceof CatchArm => array_column($node->fields, 2),
            default => [],
        };
        foreach (array_filter($names) as $name) {
            if ($this->has($name, $node->position)) {
                $this->values[$this->program?->own($name, $node->position) ?? $name] = null;
            }
        }
        foreach (get_object_vars($node) as $part) {
            if (is_array($part) || $part instanceof Node) {
                $this->leaveOutVariables($part);
            }
        }
    }

    private function valueOf(string $name): int|float|bool|string|null
    {
        if (array_key_exists($name, $this->values)) {
            return $this->values[$name];
        }
        $node = $this->declared[$name];
        if (isset($this->unfinished[$name])) {
            $circle = array_keys($this->unfinished);
            $circle = array_slice($circle, (int) array_search($name, $circle, true));
            $others = implode(' and ', array_map(static fn(string $one): string => "`{$one}`", array_slice($circle, 1)));
            $this->problems[] = new Problem($node->position, "`{$name}` has itself in its value" . ($others === '' ? '' : ", by way of {$others}") . '. One of them has to be a value of its own.');
            $this->values += array_fill_keys($circle, null);

            return null;
        }
        $this->unfinished[$name] = true;
        $value = null;
        try {
            $value = $this->workedOut($node);
        } catch (Problem $problem) {
            // In a circle all of them are wrong, and that is told already.
            if (!array_key_exists($name, $this->values)) {
                $this->problems[] = $problem;
            }
        }
        unset($this->unfinished[$name]);

        return $this->values[$name] = array_key_exists($name, $this->values) ? null : $value;
    }

    /** @return int|float|bool|string|null Null when the mistake is in another constant. */
    private function workedOut(ConstantDeclaration $node): int|float|bool|string|null
    {
        if ($node->type?->isMaybe) {
            throw new Problem($node->type->position, 'A constant is always there. Remove the `?`.', substr($node->type->written(), 0, -1));
        }
        $this->refuseOther($node, $node->value);
        $wanted = $node->type === null ? null : $this->wanted($node->type);
        if (!$this->areKnown($node->value)) {
            return null;
        }
        $written = $this->replaced($node->value);
        $type = ($this->check)($written, $wanted);
        if (!in_array($type, [Type::int(), Type::float(), Type::bool(), Type::string()], true)) {
            throw new Problem($node->value->position, self::WHAT . " This is {$type->described()}.");
        }
        if ($wanted !== null && $type !== $wanted) {
            $write = Checker::convert($wanted, $type, $written);
            // Nothing is called in a constant.
            $write = $write !== null && str_contains($write, '(') ? null : $write;
            throw new Problem($node->value->position, "`{$node->name}` is {$wanted->described()}, but this is {$type->described()}.", $write);
        }
        $value = $this->calculated($written);

        return $wanted === Type::float() ? (float) $value : $value;
    }

    /** The type that is written, which can have a name of its own. */
    private function wanted(TypeName $written): Type
    {
        $name = $written;
        for ($i = 0; isset($this->types[$name->name]) && !$name->isMaybe && $i < 100; $i++) {
            $name = $this->types[$name->name];
        }
        $basic = ['int' => Type::int(), 'float' => Type::float(), 'bool' => Type::bool(), 'string' => Type::string(), 'mysql.Sql' => Type::string()][$name->name] ?? null;
        if ($basic !== null && !$name->isMaybe && $name->of === []) {
            return $basic;
        }

        if (!isset($this->larger[$name->name])) {
            // It says what is wrong with this one, or knows a name with a `T` in it for one of the four.
            $asked = $this->withoutNames($name);
            try {
                $type = ($this->type)($asked);
            } catch (Problem $problem) {
                // What is wrong in another declaration, which a name with a `T` leads to, is said there, and may only be that the checker does not know its names yet.
                if (self::isIn($problem->position, $asked)) {
                    throw $problem;
                }
                $type = null;
            }
            if (in_array($type, [Type::int(), Type::float(), Type::bool(), Type::string()], true)) {
                return $type;
            }
        }
        throw new Problem($written->position, self::WHAT . ' Let a function give any other value.');
    }

    /** The same with what each other name of a type stands for, also in its `< >`: the checker does not know these names yet. */
    private function withoutNames(TypeName $name): TypeName
    {
        $isMaybe = $name->isMaybe;
        for ($i = 0; isset($this->types[$name->name]) && $name->of === [] && $i < 100; $i++) {
            $name = $this->types[$name->name];
            $isMaybe = $isMaybe || $name->isMaybe;
        }

        return new TypeName($name->position, $name->name, array_map($this->withoutNames(...), $name->of), $isMaybe, $name->result === null ? null : $this->withoutNames($name->result), []);
    }

    /** Whether a place is that of a part of this type as it is written. */
    private static function isIn(Position $position, TypeName $name): bool
    {
        if ($position == $name->position) {
            return true;
        }

        return array_any([...$name->of, ...($name->result === null ? [] : [$name->result])], static fn(TypeName $part): bool => self::isIn($position, $part));
    }

    /** What cannot be worked out before the program runs, or would not be free where it is used. */
    private function refuseOther(ConstantDeclaration $of, Expression $node): void
    {
        $name = $of->name;
        $type = $of->type?->written() ?? '...';
        if ($node instanceof Name) {
            if (isset($this->declared[$node->function ?? $node->name])) {
                return;
            }
            if (isset($this->variables[$node->name])) {
                throw new Problem($node->position, "`{$node->name}` is a variable of the script, and a constant is worked out before that runs. Make `{$node->name}` a `const` as well.", "const {$node->name} = ...");
            }
            if (isset($this->functions[$node->function ?? $node->name])) {
                throw new Problem($node->position, self::WHAT . " A function has a name already, and every other one sees it.");
            }

            return;
        }
        if ($node instanceof Integer || $node instanceof Decimal || $node instanceof Boolean || ($node instanceof StructOf && $node->isBare && !isset($this->larger[$node->struct]))) {
            return;
        }
        $parts = match (true) {
            $node instanceof Text => array_filter($node->parts, static fn(string|Expression $part): bool => !is_string($part)),
            $node instanceof Negate, $node instanceof Not, $node instanceof Invert => [$node->operand],
            $node instanceof Binary, $node instanceof Compare, $node instanceof Logic => [$node->left, $node->right],
            $node instanceof Call, $node instanceof CallValue, $node instanceof MethodCall, $node instanceof Propagate, $node instanceof CatchFailures => throw new Problem(
                $node->position,
                'A constant is worked out before the program runs, so nothing can be called in it. Let a function give the value, or use a `let` where only the script needs it.',
                "fn {$name}(): {$type} { ... }",
            ),
            $node instanceof ListOf, $node instanceof Range, $node instanceof MapOf, $node instanceof StructOf, $node instanceof VariantOf => throw new Problem(
                $node->position,
                self::WHAT . ' Any other value would be made anew wherever it is used, so let a function give it.',
                "fn {$name}(): " . ($type === '...' ? self::typeOf($node) : $type) . ' { ' . self::short($node) . ' }',
            ),
            $node instanceof FunctionOf => throw new Problem($node->position, self::WHAT . ' A function that all others see gets its name from its declaration.', "fn {$name}(...) {"),
            default => throw new Problem($node->position, 'A constant is worked out before the program runs. It can have numbers, texts, `true`, `false`, other constants and operators in it. Let a function give any other value.', "fn {$name}(): {$type} { ... }"),
        };
        foreach ($parts as $part) {
            $this->refuseOther($of, $part);
        }
    }

    /** The type of a list, map or struct as far as it can be seen, for a message. */
    private static function typeOf(Expression $node): string
    {
        return match (true) {
            $node instanceof Integer => 'int',
            $node instanceof Decimal => 'float',
            $node instanceof Boolean => 'bool',
            $node instanceof Text => 'string',
            $node instanceof StructOf => $node->struct,
            $node instanceof VariantOf => $node->enum,
            $node instanceof ListOf && $node->items !== [] => 'list<' . self::typeOf($node->items[0]) . '>',
            $node instanceof Range => 'list<int>',
            $node instanceof MapOf => 'map<' . self::typeOf($node->entries[0][0]) . ', ' . self::typeOf($node->entries[0][1]) . '>',
            default => '...',
        };
    }

    /** A list as it was written, if it is a short one. */
    private static function short(Expression $node): string
    {
        $text = $node instanceof ListOf ? '[' . implode(', ', array_map(self::short(...), $node->items)) . ']' : Habits::text($node);

        return strlen($text) > 60 ? '...' : $text;
    }

    /** Whether no constant in here has a mistake of its own. */
    private function areKnown(Expression $node): bool
    {
        return match (true) {
            $node instanceof Name => !isset($this->declared[$node->function ?? $node->name]) || $this->valueOf($node->function ?? $node->name) !== null,
            $node instanceof Text => array_all($node->parts, fn(string|Expression $part): bool => is_string($part) || $this->areKnown($part)),
            $node instanceof Negate, $node instanceof Not, $node instanceof Invert => $this->areKnown($node->operand),
            $node instanceof Binary, $node instanceof Compare, $node instanceof Logic => $this->areKnown($node->left) && $this->areKnown($node->right),
            default => true,
        };
    }

    /**
     * The same with values for the names of constants. What has none in it stays the same object.
     *
     * @template T
     * @param T $node
     * @return T
     */
    private function replaced(mixed $node): mixed
    {
        if (is_array($node)) {
            foreach ($node as $key => $part) {
                if (is_array($part) || $part instanceof Node) {
                    $node[$key] = $this->replaced($part);
                }
            }

            return $node;
        }
        if ($node instanceof Name) {
            $value = $this->values[$node->function ?? $node->name] ?? null;

            return match (true) {
                $value === null => $node,
                is_int($value) => new Integer($node->position, $value, $node->name),
                is_float($value) => new Decimal($node->position, $value, $node->name),
                is_bool($value) => new Boolean($node->position, $value, $node->name),
                default => new Text($node->position, $value === '' ? [] : [$value], $node->name),
            };
        }
        if ($node instanceof TypeName) {
            return $node;
        }
        $parts = get_object_vars($node);
        $isOther = false;
        foreach ($parts as $name => $part) {
            if (is_array($part) || $part instanceof Node) {
                $parts[$name] = $this->replaced($part);
                $isOther = $isOther || $parts[$name] !== $part;
            }
        }
        if (!$isOther) {
            return $node;
        }

        return $node instanceof Text ? new Text($node->position, self::joined($parts['parts']), quote: $node->quote) : new ($node::class)(...$parts);
    }

    /**
     * The values of constants become a part of the text around them.
     *
     * @param list<string|Expression> $parts
     * @return list<string|Expression>
     */
    private static function joined(array $parts): array
    {
        $joined = [];
        foreach ($parts as $part) {
            if (!is_string($part) && self::nameOf($part) !== null) {
                $part = $part instanceof Text ? implode('', $part->parts) : self::asText($part->value);
            }
            $last = count($joined) - 1;
            if (is_string($part) && is_string($joined[$last] ?? null)) {
                $joined[$last] .= $part;
            } elseif ($part !== '') {
                $joined[] = $part;
            }
        }

        return $joined;
    }

    /** As the running program would write it. */
    private static function asText(int|float|bool|string $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_float($value) => (string) json_encode($value, JSON_PRESERVE_ZERO_FRACTION),
            default => (string) $value,
        };
    }

    /** What the running program would get, which the checker found to have the right types. */
    private function calculated(Expression $node): int|float|bool|string
    {
        if ($node instanceof Integer || $node instanceof Decimal || $node instanceof Boolean) {
            return $node->value;
        }
        if ($node instanceof Text) {
            return self::notTooLong(implode('', array_map(fn(string|Expression $part): string => is_string($part) ? $part : self::asText($this->calculated($part)), $node->parts)), $node);
        }
        if ($node instanceof Not) {
            return !$this->calculated($node->operand);
        }
        if ($node instanceof Invert) {
            return ~$this->calculated($node->operand);
        }
        if ($node instanceof Negate) {
            $value = $this->calculated($node->operand);

            return is_float($value) ? -$value : self::fitting(-$value, $node);
        }
        if ($node instanceof Logic) {
            // The right side counts only if the left one does not decide.
            return $this->calculated($node->left) === $node->and ? $this->calculated($node->right) : !$node->and;
        }
        [$left, $right] = [$this->calculated($node->left), $this->calculated($node->right)];
        if (is_float($left) || is_float($right)) {
            [$left, $right] = [(float) $left, (float) $right];
        }
        if ($node instanceof Compare) {
            $order = is_string($left) ? strcmp($left, $right) : $left <=> $right;

            return match ($node->comparison) {
                Comparison::Equal => $left === $right || (is_float($left) && $left == $right),
                Comparison::NotEqual => $left !== $right && !(is_float($left) && $left == $right),
                Comparison::Less => $order < 0,
                Comparison::LessOrEqual => $order <= 0,
                Comparison::Greater => $order > 0,
                Comparison::GreaterOrEqual => $order >= 0,
            };
        }
        if (is_string($left)) {
            return self::notTooLong($left . $right, $node);
        }

        return $this->ofNumbers($node, $left, $right);
    }

    private function ofNumbers(Binary $node, int|float $left, int|float $right): int|float
    {
        $sign = $node->operator;
        if (($sign === Operator::Divide || $sign === Operator::Remainder) && $right == 0) {
            throw new Problem($node->position, 'Division by zero.');
        }
        if (($sign === Operator::ShiftLeft || $sign === Operator::ShiftRight) && ($right < 0 || $right > 63)) {
            throw new Problem($node->position, 'A shift goes from 0 to 63 places.');
        }

        return self::fitting(match ($sign) {
            Operator::Add => $left + $right,
            Operator::Subtract => $left - $right,
            Operator::Multiply => $left * $right,
            Operator::Divide => is_float($left) ? $left / $right : ($right === -1 ? -$left : intdiv($left, $right)),
            Operator::Remainder => is_float($left) ? fmod($left, $right) : ($right === -1 ? 0 : $left % $right),
            Operator::And => $left & $right,
            Operator::Or => $left | $right,
            Operator::Xor => $left ^ $right,
            Operator::ShiftLeft => $left << $right,
            Operator::ShiftRight => $left >> $right,
        }, $node, is_float($left));
    }

    private static function fitting(int|float $value, Expression $node, bool $isFloat = false): int|float
    {
        return match (true) {
            // PHP turns an int that does not fit into a float.
            is_float($value) && !$isFloat => throw new Problem($node->position, 'This result does not fit in an int.'),
            is_float($value) && !is_finite($value) => throw new Problem($node->position, 'This result does not fit in a float. The largest one is 1.7976931348623157e308.'),
            default => $value,
        };
    }

    private static function notTooLong(string $text, Expression $node): string
    {
        return strlen($text) <= self::LONGEST_TEXT ? $text : throw new Problem($node->position, 'The text of a constant has at most ' . self::LONGEST_TEXT . ' bytes. Let a function give this one, or read it from a file.');
    }
}
