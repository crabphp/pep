<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

/** `make()(1)`: calls what an expression gives. Its position is that of the `(`. */
final readonly class CallValue extends Expression
{
    public function __construct(
        Position $position,
        public Expression $function,
        /** @var list<Expression> */
        public array $arguments,
    ) {
        parent::__construct($position);
    }
}
