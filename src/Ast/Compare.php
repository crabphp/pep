<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Comparison;
use Pep\Position;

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
