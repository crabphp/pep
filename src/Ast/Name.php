<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

final readonly class Name extends Expression
{
    public function __construct(
        Position $position,
        public string $name,
    ) {
        parent::__construct($position);
    }
}
