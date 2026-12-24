<?php

declare(strict_types=1);

namespace Ceb\Ir;

use Ceb\Comparison;

/** Gives 1 or 0. */
final readonly class Compare extends Step
{
    public function __construct(
        public int $result,
        public Comparison $comparison,
        public int $left,
        public int $right,
    ) {}
}
