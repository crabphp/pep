<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Comparison;
use Ceb\Position;

/** Its position is that of the operator. */
final readonly class Compare extends Expression
{
    public function __construct(
        Position $position,
        public Comparison $comparison,
        public Expression $left,
        public Expression $right,
    ) {
        parent::__construct($position);
    }
}
