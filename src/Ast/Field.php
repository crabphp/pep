<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

/** Its position is that of the name after the dot. */
final readonly class Field extends Expression
{
    public function __construct(
        Position $position,
        public Expression $object,
        public string $name,
    ) {
        parent::__construct($position);
    }
}
