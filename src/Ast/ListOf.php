<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

final readonly class ListOf extends Expression
{
    public function __construct(
        Position $position,
        /** @var list<Expression> */
        public array $items,
    ) {
        parent::__construct($position);
    }
}
