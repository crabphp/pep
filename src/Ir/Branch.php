<?php

declare(strict_types=1);

namespace Ceb\Ir;

final readonly class Branch extends Ending
{
    public function __construct(
        public int $condition,
        public Block $then,
        public Block $else,
    ) {}

    public function reads(): array
    {
        return [$this->condition];
    }

    public function targets(): array
    {
        return [$this->then, $this->else];
    }
}
