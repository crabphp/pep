<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Operator;
use Ceb\Position;

/** `x += 1` has an operator, `x = 1` has none. */
final readonly class Assignment extends Statement
{
    public function __construct(
        Position $position,
        public Expression $target,
        public ?Operator $operator,
        public Expression $value,
    ) {
        parent::__construct($position);
    }
}
