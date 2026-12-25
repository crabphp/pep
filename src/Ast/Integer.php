<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

final readonly class Integer extends Expression
{
    public function __construct(
        Position $position,
        public int $value,
    ) {
        parent::__construct($position);
    }
}
