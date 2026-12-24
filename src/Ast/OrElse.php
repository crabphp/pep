<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

/** `value ?? other`. The other side only runs when there is no value, and it may leave, as with `return`. */
final readonly class OrElse extends Expression
{
    public function __construct(
        Position $position,
        public Expression $value,
        public Block $other,
    ) {
        parent::__construct($position);
    }
}
