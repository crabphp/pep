<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

final readonly class Integer extends Expression
{
    public function __construct(
        Position $position,
        public int $value,
    ) {
        parent::__construct($position);
    }
}
