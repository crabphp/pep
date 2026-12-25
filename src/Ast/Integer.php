<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

final readonly class Integer extends Expression
{
    public function __construct(
        Position $position,
        public int $value,
        /** Of a constant, whose value this is. */
        public ?string $name = null,
    ) {
        parent::__construct($position);
    }
}
