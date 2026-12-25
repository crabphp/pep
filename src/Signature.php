<?php

declare(strict_types=1);

namespace Pep;

final readonly class Signature
{
    /**
     * @param list<Type> $parameters
     * @param array<string, Type> $fails The errors it can fail with, by name.
     * @param array<int, Ast\Expression> $defaults What the last parameters are when a call leaves them out, by their number. The type of a function does not have them.
     */
    public function __construct(
        public array $parameters,
        public Type $result,
        public array $fails = [],
        public array $defaults = [],
    ) {}

    /** See Type::plain(). */
    public function plain(): self
    {
        $of = static fn(Type $type): Type => $type->plain();

        return new self(array_map($of, $this->parameters), $of($this->result), $this->fails, $this->defaults);
    }

    /** Whether a call can give this many values. */
    public function takes(int $count): bool
    {
        return $count <= count($this->parameters) && $count >= count($this->parameters) - count($this->defaults);
    }

    /** How many values a call gives: `2 values`, `1 or 2 values` or `1 to 3 values`. */
    public function count(): string
    {
        $most = count($this->parameters);

        return match (count($this->defaults)) { 0 => '', 1 => $most - 1 . ' or ', default => $most - count($this->defaults) . ' to ' } . $most . ($most === 1 ? ' value' : ' values');
    }
}
