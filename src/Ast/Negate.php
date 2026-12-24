<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

final readonly class Negate extends Expression
{
    public function __construct(
        Position $position,
        public Expression $operand,
    ) {
        parent::__construct($position);
    }
}
