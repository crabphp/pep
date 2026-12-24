<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

final readonly class Parameter extends Node
{
    public function __construct(
        Position $position,
        public string $name,
        public TypeName $type,
    ) {
        parent::__construct($position);
    }
}
