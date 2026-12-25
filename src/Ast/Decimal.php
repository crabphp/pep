<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

/** A float as it is written: `1.5` or `1e9`. */
final readonly class Decimal extends Expression
{
    public function __construct(
        Position $position,
        public float $value,
        /** Of a constant, whose value this is. */
        public ?string $name = null,
    ) {
        parent::__construct($position);
    }
}
