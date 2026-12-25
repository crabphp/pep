<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

abstract readonly class Node
{
    public function __construct(
        public Position $position,
    ) {}
}
