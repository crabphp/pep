<?php

declare(strict_types=1);

namespace Ceb\Ir;

/** Remembers how much scratch memory is in use. */
final readonly class Mark extends Step
{
    public function __construct(
        public int $result,
    ) {}

    public function reads(): array
    {
        return [];
    }

    public function writes(): int
    {
        return $this->result;
    }
}
