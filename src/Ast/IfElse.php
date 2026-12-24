<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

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
