<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

/** `if let note = todo.note { ... }`: only when there is one, and then with a name. */
final readonly class IfLet extends Expression
{
    public function __construct(
        Position $position,
        public string $name,
        public Expression $value,
        public Block $then,
        public ?Block $else,
    ) {
        parent::__construct($position);
    }
}
