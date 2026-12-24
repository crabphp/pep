<?php

declare(strict_types=1);

namespace Ceb\Ir;

/** Copies the number or address, not what is in memory there. */
final readonly class Copy extends Step
{
    public function __construct(
        public int $result,
        public int $value,
        /** When the result is a variable, whose memory is about to be freed. */
        public bool $replaces = false,
    ) {}

    public function reads(): array
    {
        return [$this->value];
    }

    public function writes(): int
    {
        return $this->result;
    }

    public function origins(): array
    {
        return $this->replaces ? [] : [$this->value];
    }

    public function changes(): ?int
    {
        return $this->replaces ? $this->result : null;
    }
}
