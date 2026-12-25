<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

final readonly class Boolean extends Expression
{
    public function __construct(
        Position $position,
        public bool $value,
    ) {
        parent::__construct($position);
    }
}
