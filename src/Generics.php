<?php

declare(strict_types=1);

namespace Pep;

use Pep\Ast\Call;
use Pep\Ast\CatchFailures;
use Pep\Ast\EnumDeclaration;
use Pep\Ast\Expression;
use Pep\Ast\FunctionDeclaration;
use Pep\Ast\FunctionOf;
use Pep\Ast\IfElse;
use Pep\Ast\IfLet;
use Pep\Ast\Integer;
use Pep\Ast\ListOf;
use Pep\Ast\MapOf;
use Pep\Ast\MatchOn;
use Pep\Ast\Name;
use Pep\Ast\Negate;
use Pep\Ast\Nothing;
use Pep\Ast\OrElse;
use Pep\Ast\Propagate;
use Pep\Ast\StructDeclaration;
use Pep\Ast\StructOf;
use Pep\Ast\TypeDeclaration;
use Pep\Ast\TypeName;
use Pep\Ast\VariantOf;

/**
 * The structs, enums, functions and names for types with a `T`, for a program that has any.
 *
 * Each is looked at once with a `T` that is like no other type, so that what is wrong for every type is
 * told once, also when nothing uses it. Each use with types of its own then gets a copy of the tree, which the
 * checker looks at as if somebody had written it out, and which is called after its types: `first<list<int>>`.
 * No name in a program has a `<`, and no two types have the same name, so no two copies do.
 */
final class Generics
{
    /** How deep the types in `< >` can go, and how long their names can be. Nobody writes that, so more are without end. */
    private const int DEEPEST = 20;
    private const int LONGEST = 2000;

    /** @var array<string, StructDeclaration|EnumDeclaration|TypeDeclaration> By name. */
    private array $types = [];

    /** @var array<string, FunctionDeclaration> */
    private array $functions = [];

    /** @var array<string, array<string, Type>> The `T` of each of them that stands for any type. */
    private array $parameters = [];

    /** @var array<string, array<string, true>> Those of them that stand for what a function fails with, as they come after a `fails`. */
    private array $failures = [];

    /** @var array<string, Type> The types with those in them. */
    private array $open = [];

    /** @var array<string, true> Those that are being looked at, or were. */
    private array $seen = [];

    /** @var array<string, true> Those with a mistake that has been told. */
    private array $broken = [];

    /** @var array<string, Type> The types there are, by the numbers of what stands in their `< >`. */
    private array $made = [];

    /** @var array<string, true> The names for types that are being looked at. */
    private array $unfinished = [];

    /** @var array<string, array{string, Signature}> The functions there are, in the same way. */
    private array $signatures = [];

    /** @var list<array{FunctionDeclaration, array<string, Type>, Position, string}> Those to look at, with their types and where these were chosen. */
    private array $waiting = [];

    /** @var list<array{Type, StructDeclaration|EnumDeclaration, array<string, Type>, Position}> The types of which the defaults are to be looked at. */
    private array $withDefaults = [];

    /** @var array<string, string> The trees, to make copies of. */
    private array $trees = [];

    /** @var \SplObjectStorage<Problem, true> Those that name both places already. */
    private \SplObjectStorage $told;

    /** Where the types were chosen that are looked at now. Null in what has no `T`, or any. */
    private ?Position $origin = null;

    /** The function that is looked at for any type. */
    private ?string $current = null;

    /** @var array<string, list<array{string, list<Type>, Position}>> What each function calls for any type of its own. */
    private array $needs = [];

    /**
     * @param list<Ast\Node> $declarations
     * @param \Closure(Expression, ?Type): Type $value
     * @param \Closure(TypeName, ?array<string, Type>): Type $type What a name stands for, with these for each `T`, or those of this place.
     * @param \Closure(Expression, Type, Type, string): void $need Refuses a value that does not fit.
     * @param \Closure(StructDeclaration|EnumDeclaration, Type, array<string, Type>): void $fill Gives a type its fields or variants.
     * @param \Closure(FunctionDeclaration, array<string, Type>): Signature $signature
     * @param \Closure(string, Ast\Block): string $guessed What to write as the type of a parameter, from what is asked of it.
     */
    public function __construct(
        array $declarations,
        private readonly ?Program $program,
        private readonly \Closure $value,
        private readonly \Closure $type,
        private readonly \Closure $need,
        private readonly \Closure $fill,
        private readonly \Closure $signature,
        private readonly \Closure $guessed,
    ) {
        $this->told = new \SplObjectStorage();
        foreach ($declarations as $node) {
            if ($node instanceof FunctionDeclaration) {
                $this->functions[$node->name] ??= $node;
            } elseif ($node instanceof StructDeclaration || $node instanceof EnumDeclaration || $node instanceof TypeDeclaration) {
                $this->types[$node->name] ??= $node;
            }
        }
        $this->findFailures($declarations);
        foreach ($declarations as $node) {
            foreach ($node->types as [, $name]) {
                $this->parameters[$node->name][$name] = Type::parameter($name, isset($this->failures[$node->name][$name]));
            }
        }
    }

    /**
     * Which of the names in the `< >` are failures: those after a `fails`, and those in a place of another type that is for them.
     *
     * @param list<Ast\Node> $declarations
     */
    private function findFailures(array $declarations): void
    {
        $uses = [];
        foreach ($declarations as $node) {
            $names = array_column($node->types, 1, 1);
            foreach ($node->types as [, $name, $isFailures]) {
                $this->failures[$node->name] = ($this->failures[$node->name] ?? []) + ($isFailures ? [$name => true] : []);
            }
            $fails = $node instanceof FunctionDeclaration ? array_column($node->fails, 1) : [];
            foreach (self::allTypes($node) as $type) {
                array_push($fails, ...array_column($type->fails, 1), ...($type->name === '|' ? array_column($type->of, 'name') : []));
                foreach ($type->of as $index => $one) {
                    if (isset($names[$one->name]) && isset($this->types[$type->name]->types[$index])) {
                        $uses[] = [$node->name, $one->name, $type->name, $this->types[$type->name]->types[$index][1]];
                    }
                }
            }
            $this->failures[$node->name] += array_fill_keys(array_intersect($fails, $names), true);
        }
        do {
            $isMore = false;
            foreach ($uses as [$name, $own, $other, $its]) {
                if (isset($this->failures[$other][$its]) && !isset($this->failures[$name][$own])) {
                    $this->failures[$name][$own] = $isMore = true;
                }
            }
        } while ($isMore);
    }

    /** @return list<TypeName> Every type that stands in the first lines of it, and those in them. */
    private static function allTypes(StructDeclaration|EnumDeclaration|TypeDeclaration|FunctionDeclaration $node): array
    {
        $all = [];
        $next = match (true) {
            $node instanceof FunctionDeclaration => [...array_column($node->parameters, 'type'), ...array_filter([$node->result])],
            $node instanceof StructDeclaration => array_column($node->fields, 2),
            $node instanceof EnumDeclaration => array_column(array_merge(...array_column($node->variants, 2)), 2),
            $node instanceof TypeDeclaration => [$node->type],
        };
        while ($next !== []) {
            $all[] = $type = array_pop($next);
            array_push($next, ...$type->of, ...array_filter([$type->result]));
        }

        return $all;
    }

    /** Whether what stands here in the `< >` of a type is what something fails with. */
    public function isForFailures(string $name, int $index): bool
    {
        return isset($this->failures[$name][$this->types[$name]->types[$index][1] ?? '']);
    }

    /** Whether a function fails with what another one does. */
    public function passesOn(string $name): bool
    {
        return ($this->failures[$name] ?? []) !== [];
    }

    /** @return array<string, FunctionDeclaration> */
    public function functions(): array
    {
        return $this->functions;
    }

    /** @return array<string, StructDeclaration|EnumDeclaration|TypeDeclaration> */
    public function types(): array
    {
        return $this->types;
    }

    /** @return array<string, Type> */
    public function parametersOf(string $name): array
    {
        return $this->parameters[$name];
    }

    public function isFunction(Expression $node): bool
    {
        return $node instanceof Name && isset($this->functions[$node->function ?? $node->name]);
    }

    /** A mistake in the `< >` or in the first lines. What uses it is not wrong because of that. */
    public function break(string $name): void
    {
        $this->broken[$name] = true;
    }

    public function isBroken(string $name): bool
    {
        return isset($this->broken[$name]);
    }

    /** The names in the `< >`, which must mean nothing else, and be of use. */
    public function refuseNames(StructDeclaration|EnumDeclaration|TypeDeclaration|FunctionDeclaration $node, \Closure $isType): void
    {
        $used = [];
        foreach (self::allTypes($node) as $type) {
            $used += [$type->name => true] + array_fill_keys(array_column($type->fails, 1), true);
        }
        $isLast = false;
        foreach ($node->types as [$position, $name]) {
            // The library cannot know the names of a program, and its own count there.
            if (!$position->isLibrary && $isType($this->program?->own($name, $position) ?? $name)) {
                throw new Problem($position, "There is already a type `{$name}`, and here it is to stand for any type. Choose another name.", $name === 'T' ? 'U' : 'T');
            }
            $isFailures = isset($this->failures[$node->name][$name]);
            if ($isLast && !$isFailures && !$node instanceof FunctionDeclaration) {
                // As it may be left out where the type is written.
                $names = array_column($node->types, 1);
                $types = array_filter($names, fn(string $name): bool => !isset($this->failures[$node->name][$name]));
                throw new Problem($position, "What stands for failures comes last in the `< >`, as it can be left out where there are none. Put `{$name}` before it.", "{$node->name}<" . implode(', ', [...$types, ...array_diff($names, $types)]) . '>');
            }
            $isLast = $isFailures;
            // An `async.Task<T, E>` is a number, of which only the checker knows what it stands for.
            if (!isset($used[$name]) && !$position->isLibrary && $isFailures) {
                throw new Problem($position, "No parameter of `{$node->name}` is a function that fails with `{$name}`, so nothing could say what it is. Take one, or name the errors after `fails`.", "work: fn(): int fails {$name}");
            }
            if (!isset($used[$name]) && !$position->isLibrary) {
                throw new Problem($position, $node instanceof FunctionDeclaration
                    ? "No parameter of `{$node->name}` has `{$name}` in its type, and its result has not, so nothing could say what it is. Remove it."
                    : "Nothing in `{$node->name}` is of the type `{$name}`. Remove it.");
            }
        }
    }

    /**
     * `Page<Link>` for a `Page` and a `Link`.
     *
     * @param list<Type> $arguments
     */
    public function typeOf(string $name, array $arguments, Position $position): Type
    {
        $node = $this->types[$name];
        $most = count($node->types);
        $least = $most - count($this->failures[$name]);
        if (count($arguments) > $most || count($arguments) < $least) {
            throw new Problem($position, "`{$name}` takes {$least}" . ($least === 1 ? ' type' : ' types') . ' in `< >`' . ($least === $most ? '' : ', and then what it fails with if it can') . ($arguments === [] ? '.' : ', and got ' . count($arguments) . '.'), $least === 0 ? $name : "{$name}<" . implode(', ', array_slice([...array_column($arguments, 'name'), ...array_fill(0, $least, '...')], 0, $least)) . '>');
        }
        // Who says nothing about failures means that there are none.
        $arguments = array_pad($arguments, $most, Type::failures([]));
        $this->look($name);
        if (isset($this->broken[$name])) {
            throw new Problem($position, "`{$name}` has a mistake in its own lines.", isFollowUp: true);
        }
        $key = self::key($name, $arguments);
        if (isset($this->made[$key])) {
            return $this->made[$key];
        }
        $this->refuseEndless($name, $arguments, $position);
        $types = array_combine(array_keys($this->parameters[$name]), $arguments);
        if ($node instanceof TypeDeclaration) {
            if (isset($this->unfinished[$key])) {
                throw new Problem($node->position, "`{$name}` would have itself in it, without end. Only a `struct` or an `enum` can have that.");
            }
            $this->unfinished[$key] = true;
            try {
                $type = $this->chosen(fn(): Type => ($this->type)($node->type, $types), $name, $types, $position);
            } finally {
                // One that does not work is no circle when it is written a second time.
                unset($this->unfinished[$key]);
            }
            if ($type->function !== null) {
                Type::$given += [$type->name => self::nameWith($name, $arguments)];
            }

            return $this->made[$key] = $type;
        }
        $full = self::nameWith($name, $arguments);
        $type = $node instanceof StructDeclaration ? Type::struct($full) : Type::enum($full);
        [$type->generic, $type->arguments] = [$name, $arguments];
        // There from here on, as it may have itself in it.
        $this->made[$key] = $type;
        try {
            $node = $this->copyOf($node);
            $this->chosen(fn() => ($this->fill)($node, $type, $types), $name, $types, $position);
        } catch (Problem $problem) {
            unset($this->made[$key]);
            throw $problem;
        }
        if (!in_array(Type::anyFailure(), $arguments, true)) {
            $this->withDefaults[] = [$type, $node, $types, $this->origin ?? $position];
        }

        return $type;
    }

    /** Looks at a type for any `T`, before any other use of it. */
    public function look(string $name): void
    {
        if (isset($this->seen[$name])) {
            return;
        }
        $this->seen[$name] = true;
        [$origin, $this->origin] = [$this->origin, null];
        try {
            $this->open[$name] = $this->typeOf($name, array_values($this->parameters[$name]), $this->types[$name]->position);
        } catch (Problem $problem) {
            $this->broken[$name] = true;
            throw $problem;
        } finally {
            $this->origin = $origin;
        }
    }

    /** The type with a `T` that stands for any. Null when there is none with this name, or a mistake in it. */
    public function open(string $name): ?Type
    {
        return $this->open[$name] ?? null;
    }

    /** What the parts of a tree know is by the objects they are, so each use needs its own. */
    private function copyOf(StructDeclaration|EnumDeclaration|FunctionDeclaration $node): StructDeclaration|EnumDeclaration|FunctionDeclaration
    {
        return unserialize($this->trees[($node instanceof FunctionDeclaration ? 'fn ' : '') . $node->name] ??= serialize($node));
    }

    /** @param list<Type> $arguments */
    private static function key(string $name, array $arguments): string
    {
        return $name . ' ' . implode(' ', array_map(spl_object_id(...), $arguments));
    }

    /** @param list<Type> $arguments */
    private static function nameWith(string $name, array $arguments): string
    {
        // As it is written: without what it could fail with, when it cannot.
        while ($arguments !== [] && $arguments[count($arguments) - 1] === Type::failures([])) {
            array_pop($arguments);
        }

        return $arguments === [] ? $name : "{$name}<" . implode(', ', array_column($arguments, 'name')) . '>';
    }

    /** @param list<Type> $arguments */
    private function refuseEndless(string $name, array $arguments, Position $position): void
    {
        $depth = static function (Type $type) use (&$depth): int {
            return 1 + max(0, 0, ...array_map($depth, $type->parts()));
        };
        foreach ($arguments as $type) {
            if (strlen($type->name) > self::LONGEST || $depth($type) > self::DEEPEST) {
                $this->told[$problem = new Problem($this->origin ?? $position, "`{$name}` needs itself with a larger type each time, without end, and each would be a copy of its own. Let it need itself only with the types that it has.")] = true;
                throw $problem;
            }
        }
    }

    /**
     * Does something for a use with these types. A mistake there names both places: the line with the mistake, and
     * the one that chose the types, which is where it is told.
     *
     * @template R
     * @param \Closure(): R $work
     * @param array<string, Type> $types
     * @return R
     */
    private function chosen(\Closure $work, string $name, array $types, Position $position): mixed
    {
        $outside = $this->origin;
        $isOpen = $types === $this->parameters[$name];
        $this->origin ??= $isOpen ? null : $position;
        try {
            return $work();
        } catch (Problem $problem) {
            throw $isOpen ? $problem : $this->of($problem, $name, $types, $this->origin ?? $position);
        } finally {
            $this->origin = $outside;
        }
    }

    /**
     * The same mistake, told where the types were chosen.
     *
     * @param array<string, Type> $types
     */
    private function of(Problem $problem, string $name, array $types, Position $origin): Problem
    {
        if (isset($this->told[$problem]) || $problem->isFollowUp) {
            return $problem;
        }
        if ($name === 'sqliteRow') {
            // The package calls it, so nobody knows this name. What is wrong says by itself that it is about a row.
            $this->told[$alone = new Problem($origin, $problem->getMessage(), $problem->write)] = true;

            return $alone;
        }
        $chosen = implode(' and ', array_map(static fn(string $name, Type $type): string => "`{$name}` as {$type->described()}", array_keys($types), $types));
        $at = $problem->position;
        $file = $at->file === $origin->file ? '' : ' of ' . ($at->file ?? $this->program?->paths()[0]);
        $both = new Problem($origin, "`{$name}` does not work with {$chosen}. " . ($at->isLibrary ? '' : "In line {$at->line}{$file}: ") . $problem->getMessage(), $at->isLibrary ? $problem->write : null);
        $this->told[$both] = true;

        return $both;
    }

    /**
     * The function for these types, which is looked at later.
     *
     * @param list<Type> $arguments
     * @return array{string, Signature} Its name, and what it takes and gives.
     */
    public function function(string $name, array $arguments, Position $position): array
    {
        if ($this->current !== null) {
            $this->needs[$this->current][] = [$name, $arguments, $position];
        }
        $key = self::key($name, $arguments);
        if (isset($this->signatures[$key])) {
            return $this->signatures[$key];
        }
        $this->refuseEndless($name, $arguments, $position);
        $types = array_combine(array_keys($this->parameters[$name]), $arguments);
        $signature = $this->chosen(fn(): Signature => ($this->signature)($this->functions[$name], $types), $name, $types, $position);
        $isOpen = array_any($arguments, static fn(Type $type): bool => $type->isOpen());
        // One for any type is only there to be looked at, and could have the name of another one.
        $full = $isOpen ? $key : self::nameWith($name, $arguments);
        if (!$isOpen) {
            $this->waiting[] = [$this->functions[$name], $types, $this->origin ?? $position, $full];
        }

        return $this->signatures[$key] = [$full, $signature];
    }

    /**
     * Looks at a function for any type.
     *
     * @param \Closure(FunctionDeclaration, array<string, Type>): void $check
     */
    public function lookAt(string $name, \Closure $check): void
    {
        $this->current = $name;
        try {
            $check($this->functions[$name], $this->parameters[$name]);
        } finally {
            $this->current = null;
        }
    }

    /** Whether a function needs itself, or others that need it, with ever larger types. */
    public function refuseGrowing(string $name): void
    {
        $seen = [];
        $next = $this->needs[$name] ?? [];
        while ($next !== []) {
            [$of, $arguments, $position] = array_pop($next);
            $key = self::key($of, $arguments);
            if (isset($seen[$key])) {
                continue;
            }
            // Kept, so that no other type gets its number.
            $seen[$key] = $arguments;
            $this->refuseEndless($of, $arguments, $position);
            $types = array_combine(array_map(spl_object_id(...), $this->parameters[$of]), $arguments);
            foreach ($this->needs[$of] ?? [] as [$other, $given, $place]) {
                if (array_any($given, static fn(Type $type): bool => $type->isOpen())) {
                    $next[] = [$other, array_map(fn(Type $type): Type => $this->with($type, $types, $place), $given), $place];
                }
            }
        }
    }

    /**
     * Looks at every function and default that some use needs, and what those need in turn.
     *
     * @param \Closure(FunctionDeclaration, array<string, Type>, Signature, string): list<Problem> $check
     * @param \Closure(StructDeclaration|EnumDeclaration, Type, array<string, Type>): list<Problem> $defaults
     * @param list<Problem> $problems Gets what is wrong.
     * @return list<FunctionDeclaration> The functions, as if they had been written.
     */
    public function finish(\Closure $check, \Closure $defaults, array &$problems): array
    {
        $functions = [];
        while ($this->waiting !== [] || $this->withDefaults !== []) {
            if ($this->withDefaults !== []) {
                [$type, $node, $types, $this->origin] = array_shift($this->withDefaults);
                $name = $node->name;
                $isOpen = $types === $this->parameters[$name];
                $this->origin = $isOpen ? null : $this->origin;
                $found = !$isOpen && (isset($this->broken[$name]) || $type->isOpen()) ? [] : $defaults($node, $type, $types);
                if ($isOpen && $found !== []) {
                    $this->broken[$name] = true;
                    array_push($problems, ...$found);
                    continue;
                }
            } else {
                [$node, $types, $this->origin, $full] = array_shift($this->waiting);
                $name = $node->name;
                if (isset($this->broken[$name])) {
                    continue;
                }
                $copy = $this->copyOf($node);
                $functions[] = $copy = new FunctionDeclaration($copy->position, $full, $copy->parameters, $copy->result, $copy->fails, $copy->body);
                $found = $check($copy, $types, $this->signatures[self::key($name, array_values($types))][1], $name);
            }
            foreach ($found as $problem) {
                $problems[] = $this->of($problem, $name, $types, $this->origin ?? $problem->position);
            }
        }
        $this->origin = null;

        return $functions;
    }

    /**
     * The same type with others for each `T`.
     *
     * @param array<int, Type> $types By the number of the `T`. One that is not there stays.
     */
    public function with(Type $type, array $types, Position $position): Type
    {
        $of = fn(Type $part): Type => $this->with($part, $types, $position);

        return match (true) {
            $type->isParameter => $types[spl_object_id($type)] ?? $type,
            $type->failures !== null => Type::failures(self::failsWith($type->failures, $types)),
            $type->item !== null => Type::list($of($type->item)),
            // What may be missing twice is only missing: there is no `string??`.
            $type->inner !== null => $of($type->inner)->inner !== null ? $of($type->inner) : Type::maybe($of($type->inner)),
            $type->key !== null && $type->value !== null => Type::map($of($type->key), $of($type->value)),
            $type->function !== null => Type::function(new Signature(array_map($of, $type->function->parameters), $of($type->function->result), self::failsWith($type->function->fails, $types))),
            $type->generic !== null => $this->typeOf($type->generic, array_map($of, $type->arguments), $position),
            default => $type,
        };
    }

    /**
     * What a function fails with, with the errors for each `E`.
     *
     * @param array<string, Type> $fails
     * @param array<int, Type> $types
     * @return array<string, Type>
     */
    private static function failsWith(array $fails, array $types): array
    {
        $all = [];
        foreach ($fails as $name => $error) {
            $all += isset($types[spl_object_id($error)]) ? $types[spl_object_id($error)]->errors() : [$name => $error];
        }

        return $all;
    }

    /**
     * Notes what an `E` is: all that the other one fails with and that is not named next to it.
     *
     * Several functions may say it, and then it is what any of them fails with. That is noted under a number below 0,
     * as another function can still add to it, and what a type says counts more.
     *
     * @param array<string, Type> $wanted
     * @param array<string, Type> $actual
     * @param array<int, Type> $types
     */
    private static function matchFailures(array $wanted, array $actual, array &$types, bool $isType): void
    {
        if (isset($actual['?'])) {
            // Whatever that will be.
            return;
        }
        $left = array_diff_key($actual, array_filter($wanted, static fn(Type $one): bool => !$one->isParameter));
        $open = array_values(array_filter($wanted, static fn(Type $one): bool => $one->isParameter));
        foreach ($open as $index => $one) {
            $number = spl_object_id($one);
            // With two of them, what another function has said is that one's.
            $known = $types[$number] ?? $types[-$number] ?? null;
            if ($index < count($open) - 1) {
                $left = array_diff_key($left, $known?->errors() ?? []);
                continue;
            }
            if ($isType) {
                $types[$number] ??= Type::failures($left);
            } else {
                $types[-$number] = Type::failures((($types[-$number] ?? null)?->errors() ?? []) + $left);
            }
        }
    }

    /**
     * With what is known of each `E` now. One that nothing has said anything about is nothing: no function that could fail was given.
     *
     * @param array<string, Type> $parameters
     * @param array<int, Type> $types
     * @return array<int, Type>
     */
    private static function withFailures(array $parameters, array $types): array
    {
        foreach ($parameters as $type) {
            if ($type->failures !== null) {
                $types[spl_object_id($type)] ??= $types[-spl_object_id($type)] ?? Type::failures([]);
            }
        }

        return $types;
    }

    /**
     * Compares a type with a `T` in it with a real one, and notes what each `T` is. One that is known stays as it is.
     *
     * @param array<int, Type> $types
     * @return bool Whether the two can be the same, whatever each `T` is.
     */
    private static function match(Type $type, Type $actual, array &$types): bool
    {
        if ($actual === Type::anything()) {
            // Whatever that will be.
            return true;
        }
        if ($type->failures !== null) {
            self::matchFailures($type->errors(), $actual->errors(), $types, true);

            return true;
        }
        if ($type->isParameter && $actual === Type::never()) {
            return false;
        }
        if ($type->isParameter) {
            if (!$actual->hasValue()) {
                // A function that gives nothing is no `fn(): T`.
                return false;
            }
            $types[spl_object_id($type)] ??= $actual;

            return true;
        }
        if ($type->function !== null) {
            if ($actual->function === null || count($actual->function->parameters) !== count($type->function->parameters)) {
                return false;
            }
            foreach ($type->function->parameters as $index => $parameter) {
                if (!self::match($parameter, $actual->function->parameters[$index], $types)) {
                    return false;
                }
            }

            self::matchFailures($type->function->fails, $actual->function->fails, $types, false);

            return $type->function->result->isOpen() ? self::match($type->function->result, $actual->function->result, $types) : true;
        }

        return match (true) {
            // Whether what is there fits is seen once every `T` is known.
            !$type->isOpen() => true,
            $type->inner !== null => self::match($type->inner, $actual->inner ?? $actual, $types),
            $type->item !== null => $actual->item !== null && self::match($type->item, $actual->item, $types),
            $type->key !== null && $type->value !== null => $actual->key !== null && $actual->value !== null && self::match($type->key, $actual->key, $types) && self::match($type->value, $actual->value, $types),
            default => $actual->generic === $type->generic && array_all($type->arguments, static function (Type $argument, int $index) use ($actual, &$types): bool {
                return self::match($argument, $actual->arguments[$index], $types);
            }),
        };
    }

    /** Whether this `T` stands in it as `T?`, at any depth. */
    private static function hasMaybe(Type $type, int $parameter): bool
    {
        return ($type->inner?->isParameter === true && spl_object_id($type->inner) === $parameter) || array_any($type->parts(), static fn(Type $part): bool => self::hasMaybe($part, $parameter));
    }

    /**
     * Whether every `T` in it is known.
     *
     * @param array<int, Type> $types
     */
    private static function isKnown(Type $type, array $types): bool
    {
        return $type->isParameter ? isset($types[spl_object_id($type)]) : array_all($type->parts(), static fn(Type $part): bool => self::isKnown($part, $types));
    }

    /**
     * What each `T` is, from the values and from what is expected.
     *
     * Values that have a type of their own count first, those for a `list<T>` before those for a `T`, as a `T` also takes
     * what fits in it: between them comes what is expected. Then those that can be several things, such as `1` and
     * `[]`, and at last functions, which mostly need to know what they get. What such a function says itself is known before these.
     *
     * @param string $name Of what is used.
     * @param list<array{Expression, Type, string}> $given Each value, the type with a `T` that it is for, and who takes it.
     * @param Type $result What all of it gives.
     * @return list<Type> The types for the `< >`.
     */
    public function solve(string $name, array $given, Type $result, ?Type $expected, Position $position): array
    {
        $types = $actual = $guessed = [];
        $rounds = [[], [], [], [], []];
        foreach ($given as $index => [$node, $type]) {
            $isBare = $type->isParameter || $type->inner?->isParameter;
            $rounds[match (true) {
                !$type->isOpen() => 0,
                $node instanceof FunctionOf, $this->isFunction($node) => 3,
                $node instanceof Nothing, $node instanceof ListOf && $node->items === [] => 4,
                $this->canBeOther($node) => 2,
                default => $isBare ? 1 : 0,
            }][] = $index;
        }
        foreach ($rounds as $round => $indexes) {
            if ($round === 1 && $expected !== null && $expected->hasValue() && $expected !== Type::anything()) {
                $before = $types;
                $more = $types;
                $wanted = $result->isParameter || $result->inner !== null ? $expected : $expected->inner ?? $expected;
                if (self::match($result, $wanted, $more)) {
                    $written = $this->written($given);
                    $all = $more + $this->anyFailures($name);
                    if (array_any($written, fn(array $one): bool => self::isKnown($one[0], $all) && $this->with($one[0], $all, $position) !== $one[1])) {
                        // Where a `string?` is wanted a `string` will do, and one of the functions says that it is one.
                        $types += $this->typesOf($name, $written);
                        self::match($result, $wanted, $types);
                    } else {
                        $types = $more;
                    }
                }
                // Only a `T` that stands with a `?` in what comes back can be an `int?` as well.
                $guessed = array_filter(array_diff_key($types, $before), fn(int $id): bool => self::hasMaybe($result, $id), ARRAY_FILTER_USE_KEY);
            }
            if ($round === 2 && array_diff_key(array_flip(array_map(spl_object_id(...), $this->parameters[$name])), $types) !== []) {
                // `each([up(fn(link) { link.id })], fn(link: Link) { ... })`: the last one says it for the first.
                $types += $this->typesOf($name, $this->written($given));
            }
            foreach ($indexes as $index) {
                [$node, $type, $who] = $given[$index];
                $wanted = match (true) {
                    self::isKnown($type, $types) => $this->with($type, $types, $position),
                    $round === 3 => $this->functionFor($node, $type, $types, $position, isset($this->types()[$name])),
                    default => $this->withAnyFailure($name, $type, $types, $position),
                };
                $own = $round === 1 && $type->isParameter && isset($guessed[spl_object_id($type)]) ? ($this->value)($node, null) : null;
                if ($own !== null && $own->inner === $types[spl_object_id($type)]) {
                    // What is expected said `int` for the `T` of a `T?`, and the value is an `int?`: then that is the `T`, as
                    // nothing can be missing twice.
                    $types[spl_object_id($type)] = $wanted = $own;
                }
                $actual[$index] = $own !== null && $own === $wanted ? $own : ($this->value)($node, $wanted);
                if (!self::match($type, $actual[$index], $types)) {
                    ($this->need)($node, $actual[$index], $this->with($type, $types, $position), $who);
                }
            }
        }
        $types = self::withFailures($this->parameters[$name], $types);
        foreach ($this->parameters[$name] as $parameter => $type) {
            if (!isset($types[spl_object_id($type)])) {
                $example = $this->with($result, $types + $this->allUnknown($name), $position);
                $write = match (true) {
                    isset($this->functions[$name]) => "{$name}(...)" . ($this->functions[$name]->fails === [] ? '' : '?'),
                    $result->isEnum => "{$name}...",
                    default => "{$name} { ... }",
                };
                throw new Problem($position, "Nothing here says what `{$parameter}` of `{$name}` is. Write the type on the `let`.", "let value: {$example->name} = {$write}", type: $example->name);
            }
        }
        foreach ($given as $index => [$node, $type, $who]) {
            ($this->need)($node, $actual[$index], $this->with($type, $types, $position), $who);
        }

        return array_values(array_map(static fn(Type $type): Type => $types[spl_object_id($type)], $this->parameters[$name]));
    }

    /**
     * The types that functions without a name say themselves, each behind the one with a `T` that it is for. Also those that a
     * call has from such functions, when it stands in the place of a value: `async.wait(async.start(fn(): string { ... }))`.
     *
     * @param list<array{Expression, Type, string}> $given
     * @return list<array{Type, Type}>
     */
    private function written(array $given): array
    {
        $all = [];
        foreach ($given as [$node, $type]) {
            if ($node instanceof Call) {
                $gives = $this->writtenIn($node);
                $all = $gives === null ? $all : [...$all, [$type, $gives]];
                continue;
            }
            $wanted = ($type->inner ?? $type)->function;
            if (!$node instanceof FunctionOf || $wanted === null || count($wanted->parameters) !== count($node->parameters)) {
                continue;
            }
            foreach ($node->parameters as $index => $parameter) {
                if ($parameter->type !== null) {
                    $all[] = [$wanted->parameters[$index], ($this->type)($parameter->type, null)];
                }
            }
            if ($node->result !== null && $node->result->name !== 'never') {
                $all[] = [$wanted->result, ($this->type)($node->result, null)];
            }
        }

        return $all;
    }

    /** The type of a call of a function with a `T`, when the functions in it say what that is. */
    private function writtenIn(Call $node): ?Type
    {
        $name = $node->function;
        if (!isset($this->functions[$name]) || isset($this->broken[$name])) {
            return null;
        }
        $signature = ($this->signature)($this->functions[$name], $this->parameters[$name]);
        $given = [];
        foreach (array_slice($node->arguments, 0, count($signature->parameters)) as $index => $argument) {
            $given[] = [$argument, $signature->parameters[$index], ''];
        }
        $types = $this->typesOf($name, $this->written($given)) + $this->anyFailures($name);

        return $signature->result->isOpen() && self::isKnown($signature->result, $types) ? $this->with($signature->result, $types, $node->position) : null;
    }

    /**
     * What each `T` is by that, but not what an `E` is.
     *
     * @param list<array{Type, Type}> $written
     * @return array<int, Type>
     */
    private function typesOf(string $name, array $written): array
    {
        $types = [];
        foreach ($written as [$type, $one]) {
            self::match($type, $one, $types);
        }

        // A `T` that would be a whole task with a failure nobody knows yet stays open: the value says itself what it fails with.
        $types = array_filter($types, static fn(Type $one): bool => preg_match('/(?<![\\w>)\\]])\\?/', $one->name) !== 1);

        return array_diff_key($types, $this->anyFailures($name));
    }

    /** @return array<int, Type> Each `E`, of which nothing is known. */
    private function anyFailures(string $name): array
    {
        $all = [];
        foreach ($this->parameters[$name] as $type) {
            if ($type->failures !== null) {
                $all[spl_object_id($type)] = Type::anyFailure();
            }
        }

        return $all;
    }

    /**
     * An `async.Task<string?, E>` of which all but the `E` is known, for a value that is one: it says itself what it fails with.
     *
     * @param array<int, Type> $types
     */
    private function withAnyFailure(string $name, Type $type, array $types, Position $position): ?Type
    {
        if (($type->inner ?? $type)->generic === null) {
            return null;
        }
        $types += $this->anyFailures($name);

        return self::isKnown($type, $types) ? $this->with($type, $types, $position) : null;
    }

    /** @return array<int, Type> For what a message says to write: three dots for each `T`, as nobody but the author knows it. */
    private function allUnknown(string $name): array
    {
        $all = [];
        foreach ($this->parameters[$name] as $type) {
            $all[spl_object_id($type)] = $type->failures === null ? Type::unknown() : Type::failures([]);
        }

        return $all;
    }

    /** Whether only what is expected can say what one of the types is, as with `json.read`. */
    public function needsExpected(string $name): bool
    {
        $signature = ($this->signature)($this->functions[$name], $this->parameters[$name]);
        $has = static function (Type $type, Type $parameter) use (&$has): bool {
            return $type === $parameter || array_any($type->parts(), static fn(Type $part): bool => $has($part, $parameter));
        };

        return array_any($this->parameters[$name], static fn(Type $parameter): bool => $parameter->failures === null && !array_any($signature->parameters, static fn(Type $type): bool => $has($type, $parameter)));
    }

    /** Whether what it is depends on what is expected. */
    public function canBeOther(Expression $node): bool
    {
        return match (true) {
            $node instanceof Integer, $node instanceof Nothing, $node instanceof ListOf, $node instanceof MapOf, $node instanceof FunctionOf,
            $node instanceof IfElse, $node instanceof IfLet, $node instanceof MatchOn => true,
            $node instanceof Negate => $this->canBeOther($node->operand),
            $node instanceof StructOf => isset($this->types[$node->struct]),
            $node instanceof VariantOf => isset($this->types[$node->enum]),
            $node instanceof Call => isset($this->functions[$node->function]) || in_array($node->function, ['json.read', 'mysql.one', 'mysql.query'], true),
            $node instanceof Propagate, $node instanceof CatchFailures => $this->canBeOther($node->call),
            $node instanceof OrElse => $this->canBeOther($node->value),
            default => $this->isFunction($node),
        };
    }

    /**
     * What is known of a function that is wanted, for one that says the rest.
     *
     * @param array<int, Type> $types
     * @param bool $isPart Whether it is for a field, and not for a call.
     */
    private function functionFor(Expression $node, Type $type, array $types, Position $position, bool $isPart): ?Type
    {
        $wanted = ($type->inner ?? $type)->function;
        if ($wanted === null) {
            return null;
        }
        $parameters = [];
        foreach ($wanted->parameters as $index => $parameter) {
            $written = $node instanceof FunctionOf ? $node->parameters[$index] ?? null : null;
            $parameters[] = match (true) {
                self::isKnown($parameter, $types) => $this->with($parameter, $types, $position),
                $written === null => Type::anything(),
                $written->type !== null => ($this->type)($written->type, null),
                default => throw Habits::untyped($written, ($this->guessed)($written->name, $node->body), $isPart),
            };
        }

        // What an `E` is it says itself, unless a type has said it.
        $unknown = array_filter($wanted->fails, static fn(Type $one): bool => $one->isParameter && !isset($types[spl_object_id($one)]));
        $fails = self::failsWith(array_diff_key($wanted->fails, $unknown), $types);

        return Type::function(new Signature($parameters, self::isKnown($wanted->result, $types) ? $this->with($wanted->result, $types, $position) : Type::anything(), $fails + ($unknown === [] ? [] : ['?' => Type::anyFailure()])));
    }

    /**
     * As `match` for a function, but what it may fail with itself only says what an `E` is when the functions it takes
     * have not: one that fails with less fits where more is allowed.
     *
     * @param array<int, Type> $types
     */
    private static function matchValue(Type $type, Type $expected, array &$types): bool
    {
        $wanted = $type->function;
        $actual = $expected->function;
        if ($wanted === null || $actual === null || count($actual->parameters) !== count($wanted->parameters)) {
            return false;
        }
        foreach ($wanted->parameters as $index => $parameter) {
            if (!self::match($parameter, $actual->parameters[$index], $types)) {
                return false;
            }
        }
        // What comes back says an `E` before the failures of the function itself do.
        if ($wanted->result->isOpen() && !self::match($wanted->result, $actual->result, $types)) {
            return false;
        }
        $open = array_values(array_filter($wanted->fails, static fn(Type $one): bool => $one->isParameter));
        $last = $open === [] ? null : spl_object_id($open[count($open) - 1]);
        if ($last !== null && !isset($types[$last]) && !isset($types[-$last])) {
            self::matchFailures($wanted->fails, $actual->fails, $types, false);
        }

        return true;
    }

    /**
     * A function with a `T` as a value: which one it is follows from what is wanted.
     *
     * @return array{string, Signature}
     */
    public function asValue(Name $node, ?Type $expected): array
    {
        $name = $node->function ?? $node->name;
        $type = Type::function(($this->signature)($this->functions[$name], $this->parameters[$name]));
        $types = [];
        $isIt = $expected?->function !== null && self::matchValue($type, $expected, $types);
        $types = self::withFailures($this->parameters[$name], $types);
        if ($isIt && self::isKnown($type, $types)) {
            return $this->function($name, array_values(array_map(static fn(Type $type): Type => $types[spl_object_id($type)], $this->parameters[$name])), $node->position);
        }
        if ($expected?->function !== null && !$isIt) {
            throw new Problem($node->position, "Here has to be {$expected->described()}, and `{$name}` is {$type->described()}.");
        }
        $example = $this->with($type, $this->allUnknown($name), $node->position);
        throw new Problem($node->position, "`{$name}` is a function for any type, and nothing here says for which. Write the type on the `let`.", "let value: {$example->name} = {$name}", type: $example->name);
    }
}
