<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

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
