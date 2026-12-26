<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

/** `0..5` as a value: the list of these numbers. In a `for` it is a ForRange, which makes no list. */
final readonly class Range extends Expression
{
    public function __construct(
        Position $position,
        public Expression $from,
        public Expression $to,
    ) {
        parent::__construct($position);
    }
}
