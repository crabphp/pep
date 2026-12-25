<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

final readonly class WhileLoop extends Statement
{
    public function __construct(
        Position $position,
        public Expression $condition,
        public Block $body,
    ) {
        parent::__construct($position);
    }
}
