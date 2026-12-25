<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

final readonly class Not extends Expression
{
    public function __construct(
        Position $position,
        public Expression $operand,
    ) {
        parent::__construct($position);
    }
}
