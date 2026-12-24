<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

final readonly class Block extends Node
{
    public function __construct(
        Position $position,
        /** @var list<Node> */
        public array $statements,
    ) {
        parent::__construct($position);
    }
}
