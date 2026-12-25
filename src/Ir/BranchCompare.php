<?php

declare(strict_types=1);

namespace Pep\Ir;

use Pep\Comparison;

/** A comparison that is only made to choose a block, so its result is kept nowhere. */
final readonly class BranchCompare extends Ending
{
    public function __construct(
        public Comparison $comparison,
        public int $left,
        public int $right,
        public Block $then,
        public Block $else,
    ) {}

    public function reads(): array
    {
        return [$this->left, $this->right];
    }

    public function targets(): array
    {
        return [$this->then, $this->else];
    }
}
