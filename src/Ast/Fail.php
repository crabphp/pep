<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

/** `fail OutOfStock { left: 1 }`. It leaves the function, so it never has a value itself. */
final readonly class Fail extends Expression
{
    public function __construct(
        Position $position,
        public StructOf $error,
    ) {
        parent::__construct($position);
    }
}
