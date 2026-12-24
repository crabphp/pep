<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

/** `list[index]`. Its position is that of the `[`. */
final readonly class Item extends Expression
{
    public function __construct(
        Position $position,
        public Expression $list,
        public Expression $index,
    ) {
        parent::__construct($position);
    }
}
