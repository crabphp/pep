<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

final readonly class Name extends Expression
{
    public function __construct(
        Position $position,
        public string $name,
        /** What it is when no variable has this name, and a function of the same file does. */
        public ?string $function = null,
    ) {
        parent::__construct($position);
    }
}
