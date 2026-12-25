<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

final readonly class Call extends Expression
{
    /** @param list<Expression> $arguments */
    public function __construct(
        Position $position,
        public string $function,
        public array $arguments,
        /** The name as it is written, which may be that of a variable with a function. */
        public ?string $name = null,
    ) {
        parent::__construct($position);
    }
}
