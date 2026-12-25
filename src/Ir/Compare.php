<?php

declare(strict_types=1);

namespace Pep\Ir;

use Pep\Comparison;

/** Gives 1 or 0. */
final readonly class Compare extends Step
{
    public function __construct(
        public int $result,
        public Comparison $comparison,
        public int $left,
        public int $right,
    ) {}

    public function reads(): array
    {
        return [$this->left, $this->right];
    }

    public function writes(): int
    {
        return $this->result;
    }
}
