<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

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
