<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

final readonly class Boolean extends Expression
{
    public function __construct(
        Position $position,
        public bool $value,
    ) {
        parent::__construct($position);
    }
}
