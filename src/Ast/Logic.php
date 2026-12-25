<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

/** `&&` when $and, else `||`. The right side runs only if the left does not decide. */
final readonly class Logic extends Expression
{
    public function __construct(
        Position $position,
        public bool $and,
        public Expression $left,
        public Expression $right,
    ) {
        parent::__construct($position);
    }
}
