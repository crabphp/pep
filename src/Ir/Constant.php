<?php

declare(strict_types=1);

namespace Ceb\Ir;

/** A number. */
final readonly class Constant extends Step
{
    public function __construct(
        public int $result,
        public int $value,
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
