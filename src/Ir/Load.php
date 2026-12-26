<?php

declare(strict_types=1);

namespace Pep\Ir;

/** The word at an address and an offset in bytes. */
final readonly class Load extends Step
{
    public function __construct(
        public int $result,
        public int $address,
        public int $offset,
        /** Of an enum, the variant that it is known to be. */
        public ?string $variant = null,
    ) {}

    public function reads(): array
    {
        return [$this->address];
    }

    public function writes(): int
    {
        return $this->result;
    }

    public function origins(): array
    {
        return [$this->address];
    }
}
