<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

final readonly class TypeName extends Node
{
    public function __construct(
        Position $position,
        public string $name,
        public ?TypeName $item = null,
    ) {
        parent::__construct($position);
    }
}
