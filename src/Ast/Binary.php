<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Operator;
use Ceb\Position;

/** Its position is that of the operator. */
final readonly class Binary extends Expression
{
    public function __construct(
        Position $position,
        public Operator $operator,
        public Expression $left,
        public Expression $right,
    ) {
        parent::__construct($position);
    }
}
