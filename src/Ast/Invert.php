<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

/** `~x`: every bit the other way around. */
final readonly class Invert extends Expression
{
    public function __construct(
        Position $position,
        public Expression $operand,
    ) {
        parent::__construct($position);
    }
}
