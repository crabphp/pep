<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

abstract readonly class Expression
{
    public function __construct(
        public Position $position,
    ) {}
}
