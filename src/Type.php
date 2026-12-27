<?php

declare(strict_types=1);

namespace Pep;

use Pep\Ast\Expression;

/** There is one object for each type, so types are compared with `===`. */
final class Type
{
    /** @var array<string, self> */
    private static array $simple = [];

    /**
     * Whether a function of the program that is compiled now remembers variables. Only then a function as a value is
     * something in memory, to copy and to free: see docs/memory.md. All types of functions are the same in this.
     */
    public static bool $canRemember = false;

    /** @var array<string, string> The names that the program has for types of functions, by what those are. Only for messages. */
    public static array $given = [];

    /** @var array<string, string> What a type of a function fails with as it is written, by its name, where a set of errors is named there. Only for messages. */
    public static array $failing = [];

    private ?self $list = null;
    private ?self $maybe = null;

    /** @var array<int|string, self> Of maps with this as their values, by the type of the key. */
    private array $maps = [];

    /** @var array<string, array<string, array{type: self, default: ?Expression}>> The fields of each variant of an enum, in order. */
    public array $variants = [];

    /** @var array<string, string> What a variant is as text, where that is not its name. */
    public array $texts = [];

    /** For an error its number in the program, from 1 on; 0 for all other types. */
    public int $error = 0;

    /** @var array<string, array{type: self, default: ?Expression}> In order; empty for all but structs. */
    public array $fields = [];

    /** Of a `Page<Link>` this is `Page`, as it is declared, and what stands in its `< >`. */
    public ?string $generic = null;

    /** @var list<self> */
    public array $arguments = [];

    /** @var array<string, self> Of functions that give this, by what they take and fail with. */
    private array $functions = [];

    /** @var array<string, self> Of an error: the sets of failures that it is the first of, by all that are in them. */
    private array $sets = [];

    private function __construct(
        public readonly string $name,
        /** What a list has in it. */
        public readonly ?self $item = null,
        public readonly bool $isStruct = false,
        /** Of `string?` this is `string`. */
        public readonly ?self $inner = null,
        public readonly bool $isEnum = false,
        /** Of a map: what its keys and its values are. */
        public readonly ?self $key = null,
        public readonly ?self $value = null,
        /** Of a function: what it takes, gives and fails with. */
        public readonly ?Signature $function = null,
        /** The `T` of something generic, while that is checked for any type. No program that runs has one. */
        public readonly bool $isParameter = false,
        /** @var ?array<string, self> Of what stands for an `E` after `fails`: the errors, by name. An `E` that is not known yet can be one of them. */
        public readonly ?array $failures = null,
    ) {}

    /** A new one each time: each `T` is only that of its own declaration. */
    public static function parameter(string $name, bool $isFailures = false): self
    {
        return new self($name, isParameter: true, failures: $isFailures ? [] : null);
    }

    /**
     * What a function fails with, as what stands for an `E`: one object for each set, also for the empty one.
     *
     * @param array<string, self> $errors
     */
    public static function failures(array $errors): self
    {
        if ($errors === []) {
            return self::$simple['no failure'] ??= new self('nothing', failures: []);
        }
        ksort($errors);
        $first = $errors[array_key_first($errors)];
        if (count($errors) === 1 && $first->isParameter) {
            return $first;
        }

        return $first->sets[implode(' ', array_map(spl_object_id(...), $errors))] ??= new self(implode(' | ', array_keys($errors)), failures: $errors);
    }

    /** What the place for a function takes that says itself what it fails with, while nobody knows that yet. */
    public static function anyFailure(): self
    {
        return self::$simple['any failure'] ??= new self('?', failures: []);
    }

    /** What a message writes for a type that only the author knows. */
    public static function unknown(): self
    {
        return self::$simple['...'] ??= new self('...', isParameter: true);
    }

    /** @return array<string, self> The errors that this stands for, or the `E` itself where that can be any. */
    public function errors(): array
    {
        return $this->isParameter || $this === self::anyFailure() ? [$this->name => $this] : $this->failures ?? [];
    }

    /** Whether a function of this type may fail with something that it says itself. */
    public function takesAnyFailure(): bool
    {
        return isset($this->function->fails['?']);
    }

    /** @return list<self> What it is made of, but for the fields of a struct. Of what it fails with only an `E`. */
    public function parts(): array
    {
        return [...array_values(array_filter([$this->item, $this->inner, $this->key, $this->value])), ...$this->arguments, ...$this->function === null ? [] : [...$this->function->parameters, $this->function->result],
            ...array_values(array_filter($this->function->fails ?? $this->failures ?? [], static fn(self $one): bool => $one->isParameter))];
    }

    /** Whether there is a `T` in it that stands for any type. */
    public function isOpen(): bool
    {
        return $this->isParameter || array_any($this->parts(), static fn(self $part): bool => $part->isOpen());
    }

    public static function int(): self
    {
        return self::$simple['int'] ??= new self('int');
    }

    public static function float(): self
    {
        return self::$simple['float'] ??= new self('float');
    }

    public static function bool(): self
    {
        return self::$simple['bool'] ??= new self('bool');
    }

    public static function string(): self
    {
        return self::$simple['string'] ??= new self('string');
    }

    /** A statement for MySQL or a part of one, which no `string` can become. Lowering never sees it: see plain(). */
    public static function sql(): self
    {
        return self::$simple['mysql.Sql'] ??= new self('mysql.Sql');
    }

    /** The same type with a `string` for every `mysql.Sql`, which is what that is in memory. The fields of a struct stay. */
    public function plain(): self
    {
        return match (true) {
            $this === self::sql() => self::string(),
            !str_contains($this->name, 'mysql.Sql') => $this,
            $this->item !== null => self::list($this->item->plain()),
            $this->inner !== null => self::maybe($this->inner->plain()),
            $this->key !== null && $this->value !== null => self::map($this->key->plain(), $this->value->plain()),
            $this->function !== null => self::function($this->function->plain()),
            default => $this,
        };
    }

    /** No value. */
    public static function nothing(): self
    {
        return self::$simple['nothing'] ??= new self('nothing');
    }

    /** The code after it does not run, as with `return`. As the result of a function: one that does not come back. */
    public static function never(): self
    {
        return self::$simple['never'] ??= new self('never');
    }

    /** What a function that can fail gives back, before it is known which of the two it is. */
    public static function resultOrError(): self
    {
        return self::$simple['result or error'] ??= new self('result or error');
    }

    /** The name of a function of the runtime, of which the standard library wants the address. */
    public static function functionName(): self
    {
        return self::$simple['function name'] ??= new self('function name');
    }

    /** Any type at all, for the few functions that the compiler writes for each type. */
    public static function anything(): self
    {
        return self::$simple['anything'] ??= new self('anything');
    }

    /** `fn(int): string`, whether such a function remembers something or not. */
    public static function function(Signature $signature): self
    {
        $fails = $signature->fails;
        ksort($fails);
        // They stay as long as this has them, so no other type gets their numbers.
        $key = implode(' ', array_map(spl_object_id(...), $signature->parameters)) . ' fails ' . implode(' ', array_map(spl_object_id(...), $fails));
        if (isset($signature->result->functions[$key])) {
            return $signature->result->functions[$key];
        }
        // In brackets where a `fails` could be of either of two functions.
        $inside = static fn(self $type, bool $isClear): string => $type->function === null || ($isClear && $type->function->fails === []) ? $type->name : "({$type->name})";
        $name = 'fn(' . implode(', ', array_map(static fn(self $type): string => $inside($type, true), $signature->parameters)) . ')'
            . ($signature->result === self::nothing() ? '' : ": {$inside($signature->result, $fails === [])}")
            . ($fails === [] ? '' : ' fails ' . implode(', ', array_keys($fails)));

        return $signature->result->functions[$key] = new self($name, function: new Signature($signature->parameters, $signature->result, $fails));
    }

    /** Whether a function of this type can be where the other one is wanted: it fails with nothing that is not listed there. */
    public function fitsIn(self $wanted): bool
    {
        return $this->function !== null && $wanted->function !== null
            && $this->function->parameters === $wanted->function->parameters
            && $this->function->result === $wanted->function->result
            && array_diff_key($this->function->fails, $wanted->function->fails) === [];
    }

    public static function list(self $item): self
    {
        return $item->list ??= new self("list<{$item->name}>", $item);
    }

    public static function map(self $key, self $value): self
    {
        return $value->maps[$key->isParameter ? spl_object_id($key) : $key->name] ??= new self("map<{$key->name}, {$value->name}>", key: $key, value: $value);
    }

    /** `string?`: a `string`, or `none`. */
    public static function maybe(self $inner): self
    {
        return $inner->maybe ??= new self($inner->function === null ? "{$inner->name}?" : "({$inner->name})?", inner: $inner);
    }

    public static function enum(string $name): self
    {
        return new self($name, isEnum: true);
    }

    /** Whether it is an enum of which no variant has data: only a name. */
    public function isPlainEnum(): bool
    {
        return $this->isEnum && !array_any($this->variants, static fn(array $fields): bool => $fields !== []);
    }

    /** @return list<string> What each variant is when it is shown, in JSON and in a database. */
    public function shownAs(): array
    {
        return array_map(fn(string $variant): string => $this->texts[$variant] ?? $variant, array_keys($this->variants));
    }

    /** A new type each time: two programs may both have a `User`. */
    public static function struct(string $name): self
    {
        return new self($name, null, true);
    }

    public function hasValue(): bool
    {
        return $this !== self::nothing() && $this !== self::never();
    }

    /** Whether it is something to calculate with. */
    public function isNumber(): bool
    {
        return $this === self::int() || $this === self::float();
    }

    /** Whether it lives in memory, instead of being a number itself. */
    public function isInMemory(): bool
    {
        return $this === self::string() || $this === self::sql() || $this === self::resultOrError() || $this->inner !== null || $this->isEnum || $this->item !== null || $this->isStruct || $this->key !== null || ($this->function !== null && self::$canRemember);
    }

    /** "an `int`", "a `bool`", and only "`User`" for a type of the program: it is "a user", but "an usher". */
    public function described(): string
    {
        if ($this->failures !== null) {
            return $this->failures === [] && !$this->isParameter ? 'nothing' : "`{$this->name}`";
        }
        $type = $this;
        while ($type->inner !== null) {
            $type = $type->inner;
        }
        if ($type->isStruct || $type->isEnum) {
            return "`{$this->name}`";
        }
        if (isset(self::$given[$this->name])) {
            return '`' . self::$given[$this->name] . "` (`{$this->name}`)";
        }
        if (self::$given !== []) {
            // `list<Handler>`, where that is all of a type and not only its start.
            $names = implode('|', array_map(static fn(string $name): string => preg_quote($name, '/'), array_keys(self::$given)));
            $name = (string) preg_replace_callback("/\\(({$names})\\)\\?|(?:{$names})(?=[,>)]|$)/", static fn(array $found): string => isset($found[1]) ? self::$given[$found[1]] . '?' : self::$given[$found[0]], $this->name);

            return (preg_match('/^[aeiou]/i', $name) === 1 ? 'an' : 'a') . " `{$name}`";
        }

        return (preg_match('/^[aeiou]/i', $this->name) === 1 ? 'an' : 'a') . " `{$this->name}`";
    }
}
