<?php

declare(strict_types=1);

namespace Pep\Ir;

/** Writes a word to an address that is inside a variable. */
final readonly class Store extends Step
{
    public function __construct(
        public int $address,
        public int $value,
        public int $variable,
        public int $offset = 0,
        /** Whether the word is the address of something, or 0 for nothing, although the type of the value is int. */
        public bool $isAddress = false,
    ) {}

    public function reads(): array
    {
        return [$this->address, $this->value];
    }

    public function changes(): int
    {
        return $this->variable;
    }
}
