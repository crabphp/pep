<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

/** `fail OutOfStock { left: 1 }`, or `fail notFound("link")`. It leaves the function, so it never has a value itself. */
final readonly class Fail extends Expression
{
    public function __construct(
        Position $position,
        public Expression $error,
    ) {
        parent::__construct($position);
    }
}
