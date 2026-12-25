<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

final readonly class IfElse extends Expression
{
    public function __construct(
        Position $position,
        public Expression $condition,
        public Block $then,
        public ?Block $else,
    ) {
        parent::__construct($position);
    }
}
