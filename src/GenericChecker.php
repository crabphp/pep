<?php

declare(strict_types=1);

namespace Pep;

use Pep\Ast\AssertFails;
use Pep\Ast\Block;
use Pep\Ast\Call;
use Pep\Ast\CallValue;
use Pep\Ast\Decimal;
use Pep\Ast\EnumDeclaration;
use Pep\Ast\Expression;
use Pep\Ast\FunctionDeclaration;
use Pep\Ast\FunctionOf;
use Pep\Ast\Integer;
use Pep\Ast\MethodCall;
use Pep\Ast\Name;
use Pep\Ast\Node;
use Pep\Ast\StructDeclaration;
use Pep\Ast\StructOf;
use Pep\Ast\TypeName;
use Pep\Ast\VariantOf;

/**
 * The checker for a program that has something with a `T`. Generics knows what that is and what each use of it
 * means. This is a class of its own so that a program without any does not even load it.
 */
final class GenericChecker extends Checker
{
    private Generics $generics;

    /** @var array<string, Type> What each `T` stands for here. */
    private array $parameters = [];

    public function check(Block $script): Checked
    {
        $this->chosen = new \SplObjectStorage();

        return parent::check($script);
    }

    protected function withoutGeneric(Block $script): Block
    {
        $generic = array_filter($script->statements, static fn(Node $node): bool => ($node->types ?? []) !== []);
        $names = [];
        foreach ($generic as $node) {
            if (isset($names[$node->name])) {
                $this->problems[] = new Problem($node->position, 'There is already a ' . ($node instanceof FunctionDeclaration ? 'function' : 'type') . " `{$node->name}`.");
            }
            $names[$node->name] = true;
        }
        $this->generics = new Generics(
            $generic,
            $this->program,
            $this->value(...),
            fn(TypeName $name, ?array $types): Type => $this->with($types ?? $this->parameters, fn(): Type => $this->type($name)),
            function (Expression $node, Type $actual, Type $type, string $who): void {
                $this->need($node, $actual === $type ? $type : $this->fit($node, $actual, $type), $type, $who);
            },
            fn(StructDeclaration|EnumDeclaration $node, Type $type, array $types) => $this->with($types, fn() => $node instanceof EnumDeclaration ? $this->variants($node, $type) : $this->fieldsOf($node, $type)),
            fn(FunctionDeclaration $node, array $types): Signature => $this->with($types, fn(): Signature => $this->signatureOf($node)),
            $this->guessed(...),
        );

        return new Block($script->position, array_values(array_diff_key($script->statements, $generic)));
    }

    /**
     * Does something where each `T` stands for one of these.
     *
     * @template R
     * @param array<string, Type> $types
     * @param \Closure(): R $work
     * @return R
     */
    private function with(array $types, \Closure $work): mixed
    {
        [$outside, $this->parameters] = [$this->parameters, $types];
        try {
            return $work();
        } finally {
            $this->parameters = $outside;
        }
    }

    /** Whether something of the program has this name already, as a type. */
    private function isType(string $name): bool
    {
        return isset($this->structs[$name]) || isset($this->given[$name]) || isset($this->generics->types()[$name]);
    }

    protected function genericTypes(): void
    {
        foreach ($this->generics->types() as $name => $node) {
            if (isset($this->structs[$name]) || isset($this->given[$name])) {
                $this->problems[] = new Problem($node->position, "There is already a type `{$name}`.");
                continue;
            }
            $this->attempt(function () use ($name, $node): void {
                try {
                    $this->generics->refuseNames($node, $this->isType(...));
                } catch (Problem $problem) {
                    $this->generics->break($name);
                    throw $problem;
                }
                $this->generics->look($name);
            }, $name);
        }
    }

    /** The fields of a struct with a `T`, up to the first mistake. */
    private function fieldsOf(StructDeclaration $struct, Type $type): void
    {
        $this->refuseLarge($struct);
        foreach ($struct->fields as [$position, $name, $typeName, $default]) {
            if (isset($type->fields[$name])) {
                throw new Problem($position, "`{$struct->name}` already has a field `{$name}`.");
            }
            $type->fields[$name] = ['type' => $this->type($typeName), 'default' => $default];
        }
    }

    protected function signatures(): void
    {
        // Only now, as all structs have their fields.
        foreach ($this->generics->types() as $name => $node) {
            $type = $node instanceof StructDeclaration ? $this->generics->open($name) : null;
            if ($type !== null) {
                $this->attempt(fn() => $this->refuseEndless($node, $type), $name);
            }
        }
        parent::signatures();
        foreach ($this->generics->functions() as $name => $declaration) {
            if ($name === 'print' || isset($this->functions[$name])) {
                $this->problems[] = new Problem($declaration->position, "There is already a function `{$name}`.");
                continue;
            }
            $this->attempt(function () use ($name, $declaration): void {
                $this->generics->refuseNames($declaration, $this->isType(...));
                $this->with($this->generics->parametersOf($name), fn() => $this->signatureOf($declaration));
            }, $name);
        }
    }

    /** Looks at each function for any type, and then at a copy of it for the types of each use. */
    protected function withCopies(Block $script): Block
    {
        // What is only looked at is no part of the program.
        $before = [$this->functions, $this->unnamed, $this->remembering, $this->loose, $this->ofLibrary];
        foreach ($this->generics->functions() as $name => $declaration) {
            if (isset($this->broken[$name])) {
                continue;
            }
            $count = count($this->problems);
            $this->generics->lookAt($name, fn(FunctionDeclaration $node, array $types) => $this->attempt(fn() => $this->with($types, fn() => $this->bodyOf($node, $this->signatureOf($node), $name))));
            $this->broken += $count === count($this->problems) ? [] : [$name => true];
        }
        [$this->functions, $this->unnamed, $this->remembering, $this->loose, $this->ofLibrary] = $before;
        foreach (array_keys($this->broken) as $name) {
            $this->generics->break($name);
        }
        foreach (array_keys($this->generics->functions()) as $name) {
            try {
                $this->generics->refuseGrowing($name);
            } catch (Problem $problem) {
                $this->problems[] = $problem;

                // Those that use it would have no end either.
                return $script;
            }
        }
        $found = function (\Closure $check): array {
            $count = count($this->problems);
            $this->attempt($check);

            return array_splice($this->problems, $count);
        };
        $copies = $this->generics->finish(
            fn(FunctionDeclaration $node, array $types, Signature $signature, string $name): array => $found(function () use ($node, $types, $signature, $name): void {
                // With the defaults of this copy, whose types are its own.
                $this->functions[$node->name] = $signature->defaults === [] ? $signature : new Signature($signature->parameters, $signature->result, $signature->fails, self::defaultsOf($node));
                $this->isCopy = $this->generics->passesOn($name);
                try {
                    $this->with($types, fn() => $this->bodyOf($node, $signature, $name));
                } finally {
                    $this->isCopy = false;
                }
            }),
            fn(StructDeclaration|EnumDeclaration $node, Type $type, array $types): array => $found(function () use ($node, $type, $types): void {
                foreach ($node instanceof StructDeclaration ? [$type->fields] : $type->variants as $fields) {
                    foreach ($fields as $name => $field) {
                        if ($field['default'] !== null) {
                            $this->attempt(fn() => $this->with($types, fn() => $this->defaultOfField($field['default'], $field['type'], $name)));
                        }
                    }
                }
            }),
            $this->problems,
        );

        return new Block($script->position, [...$script->statements, ...$copies]);
    }

    protected function given(string $name, Position $position): Type
    {
        // Nothing around it says what a `T` in it is.
        return $this->with([], fn(): Type => parent::given($name, $position));
    }

    protected function type(TypeName $name): Type
    {
        $type = $this->parameters[$name->name] ?? null;
        if ($type?->failures !== null) {
            throw new Problem($name->position, "`{$name->name}` stands after a `fails`, so it is what a function fails with, and no type of a value. For that take another name, such as `T`.", "fails {$name->name}");
        }
        if ($type !== null && $name->of === []) {
            // There is no `string??`, so `T?` is the `T` when that may be missing by itself.
            return $name->isMaybe && $type->inner === null ? Type::maybe($type) : $type;
        }
        if (!$name->isMaybe && isset($this->generics->types()[$name->name])) {
            $arguments = [];
            foreach ($name->of as $index => $one) {
                $arguments[] = $this->generics->isForFailures($name->name, $index) ? $this->failuresIn($name->name, $one) : $this->type($one);
            }

            return $this->generics->typeOf($name->name, $arguments, $name->position);
        }

        return parent::type($name);
    }

    /** `NotFound | Closed` where a type takes what it fails with. */
    private function failuresIn(string $of, TypeName $name): Type
    {
        foreach ($name->name === '|' ? $name->of : [$name] as $one) {
            if ($one->of !== [] || $one->isMaybe || $one->name === 'fn' || in_array($one->name, ['int', 'float', 'bool', 'string'], true)) {
                throw new Problem($one->position, "Here `{$of}` takes what it fails with, which is the name of an error, or several with a `|` between them, and not a type. Leave it out when it cannot fail.");
            }
        }

        return Type::failures($this->errors(array_map(static fn(TypeName $one): array => [$one->position, $one->name], $name->name === '|' ? $name->of : [$name])));
    }

    protected function failuresOf(string $name): ?Type
    {
        $type = $this->parameters[$name] ?? null;

        return $type?->failures === null ? null : $type;
    }

    protected function cannotFail(Call|CallValue|MethodCall $call): string
    {
        return $call instanceof Call && isset($this->chosen[$call]) && $this->generics->passesOn($call->function)
            ? self::nameOf($call) . ' fails only with what it is given, and nothing here can fail.'
            : parent::cannotFail($call);
    }

    protected function assertFails(AssertFails $node): void
    {
        $call = $node->call;
        if ($call instanceof Call && $this->isGeneric($call) && $this->generics->needsExpected($call->function)) {
            throw new Problem($call->position, self::nameOf($call) . ' has to know what to give, and an `assert` does not say it. Call it in a function that does.');
        }
        parent::assertFails($node);
    }

    protected function wantedOf(Call|CallValue|MethodCall $call, ?Type $wanted): ?Type
    {
        // Its `T` can be a `string?` as well.
        return $call instanceof Call && $this->isGeneric($call) ? $wanted : parent::wantedOf($call, $wanted);
    }

    protected function failsOf(Expression $call): array
    {
        return isset($this->chosen[$call]) && !isset($this->callees[$call]) ? $this->functions[$this->chosen[$call]]->fails : parent::failsOf($call);
    }

    protected function isToldByResult(Expression $node): bool
    {
        return parent::isToldByResult($node) || ($node instanceof Call && $this->isGeneric($node) && $this->generics->needsExpected($node->function));
    }

    protected function isWritten(Expression $node): bool
    {
        return parent::isWritten($node) || (($node instanceof VariantOf || $node instanceof StructOf) && $this->generics->canBeOther($node));
    }

    protected function isFunction(string $name): bool
    {
        return parent::isFunction($name) || isset($this->generics->functions()[$name]);
    }

    protected function takesTypes(Expression $node): bool
    {
        return parent::takesTypes($node) || ($node instanceof Name && $this->generics->isFunction($node) && $this->seen($node->name) === null);
    }

    protected function structOf(StructOf $node, ?Type $expected): Type
    {
        if ($node->isBare || !isset($this->generics->types()[$node->struct])) {
            return parent::structOf($node, $expected);
        }
        if ($node->struct === 'async.Task' && !$node->position->isLibrary) {
            throw new Problem($node->position, 'Only `async.start` makes an `async.Task`.', 'async.start(fn() { ... })');
        }
        $open = $this->openType($node->struct, $node->position);
        if (!$open->isStruct) {
            throw new Problem($node->position, "`{$node->struct}` is {$open->described()}, and no struct.");
        }
        $this->refuseMade($open, $node);

        return $this->filled($node->struct, $open, $node->fields, $open->fields, $node->struct, $expected, $node->position, $node->from);
    }

    protected function variantOf(VariantOf $node, ?Type $expected): Type
    {
        $open = isset($this->generics->types()[$node->enum]) ? $this->openType($node->enum, $node->position) : null;
        if ($open === null || !$open->isEnum) {
            return parent::variantOf($node, $expected);
        }
        $fields = $open->variants[$node->variant] ?? throw new Problem($node->position, "`{$node->enum}` has no variant `{$node->variant}`, but " . self::names($open->variants) . '.');

        return $this->filled($node->enum, $open, $node->fields, $fields, "{$node->enum}.{$node->variant}", $expected, $node->position);
    }

    /** A type with a `T` that stands for any. */
    private function openType(string $name, Position $position): Type
    {
        $open = $this->generics->isBroken($name) ? null : $this->generics->open($name);

        return $open ?? throw new Problem($position, "`{$name}` has a mistake in its own lines.", isFollowUp: true);
    }

    /**
     * A struct or a variant of a type with a `T`. What that is follows from the fields and from what is expected.
     *
     * @param list<array{Position, string, Expression}> $written
     * @param array<string, array{type: Type, default: ?Expression}> $fields
     * @param ?Expression $from What the other fields come from, which has to be of the same type.
     */
    private function filled(string $name, Type $open, array $written, array $fields, string $owner, ?Type $expected, Position $position, ?Expression $from = null): Type
    {
        $given = $from === null ? [] : [[$from, $open, self::BEHIND]];
        $this->fields($written, $fields, $owner, $position, $from !== null, $given);

        return $this->generics->typeOf($name, $this->generics->solve($name, $given, $open, $expected, $position), $position);
    }

    protected function variable(Name $node, ?Type $expected): Type
    {
        if (!$this->generics->isFunction($node) || $this->seen($node->name) !== null) {
            return parent::variable($node, $expected);
        }
        $this->refuseBroken($node->function ?? $node->name, $node->position);
        [$name, $signature] = $this->generics->asValue($node, $expected);
        $this->names[$node] = $name;
        $this->functions[$name] ??= $signature;

        return Type::function($signature);
    }

    /** Whether it calls a function with a `T` by its name. */
    private function isGeneric(Call $node): bool
    {
        if (!isset($this->generics->functions()[$node->function])) {
            return false;
        }
        // A variable of another type does not hide it.
        $type = $this->seen($node->name ?? $node->function)['type'] ?? null;

        return ($type?->inner ?? $type)?->function === null;
    }

    private function refuseBroken(string $name, Position $position): void
    {
        if (isset($this->broken[$name])) {
            throw new Problem($position, "`{$name}` has a mistake in its own lines.", isFollowUp: true);
        }
    }

    protected function call(Call $node, bool $isHandled = false, ?Type $expected = null): Type
    {
        if ($this->isDefault || !$this->isGeneric($node)) {
            return parent::call($node, $isHandled, $expected);
        }
        $name = $node->function;
        $count = count($node->arguments);
        if ($name === 'async.wait' && $count !== 1) {
            // With seconds it gives a `T?`, so that is a function of its own.
            if ($count !== 2) {
                throw new Problem($node->position, "`async.wait` takes 1 or 2 values, and got {$count}.", 'async.wait(task) or async.wait(task, 5) ?? ...');
            }
            $name = '@async_wait_within';
        }
        if ($name === 'async.attempt' && $count === 2 && ($node->arguments[1] instanceof FunctionOf || $node->arguments[0] instanceof Integer || $node->arguments[0] instanceof Decimal)) {
            throw new Problem($node->position, 'The work of `async.attempt` comes first, and then the seconds that it can take.', 'async.attempt(fn() { ... }, ' . Habits::text($node->arguments[0]) . ')');
        }
        $this->refuseBroken($name, $node->position);
        $open = $this->with($this->generics->parametersOf($name), fn(): Signature => $this->signatureOf($this->generics->functions()[$name]));
        $this->needCount($open, $node);
        $given = array_map(static fn(Expression $argument, Type $type): array => [$argument, $type, "`{$node->function}`"], $node->arguments, array_slice($open->parameters, 0, count($node->arguments)));
        if (in_array($name, ['async.start', 'async.map', 'async.attempt', 'mysql.transaction'], true)) {
            $this->pieces[] = $node->arguments[$name === 'async.map' ? 1 : 0];
        }
        if ($name === 'async.attempt' || $name === 'mysql.transaction') {
            $this->mayGiveNothing[] = $node->arguments[0];
        }
        [$copy, $signature] = $this->generics->function($name, $this->generics->solve($name, $given, $open->result, $expected, $node->position), $node->position);
        $this->chosen[$node] = $copy;
        // One that was looked at has defaults of its own already.
        $this->functions[$copy] ??= $signature;
        $this->types[$node] = $signature->result;
        if ($signature->fails !== [] && !$isHandled) {
            throw $this->unhandled($node, $signature->fails);
        }

        return $signature->result;
    }
}
