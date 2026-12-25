<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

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
