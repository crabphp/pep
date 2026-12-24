<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

abstract readonly class Node
{
    public function __construct(
        public Position $position,
    ) {}
}
