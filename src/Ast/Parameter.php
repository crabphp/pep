<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

final readonly class Parameter extends Node
{
    public function __construct(
        Position $position,
        public string $name,
        /** Only a function without a name may leave it out. */
        public ?TypeName $type,
        /** What it is when a call leaves it out, worked out by each such call. */
        public ?Expression $default = null,
    ) {
        parent::__construct($position);
    }
}
