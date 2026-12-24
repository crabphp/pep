<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

/** `OutOfStock { left } -> ...`, or `_ -> ...` for all others. */
final readonly class CatchArm extends Node
{
    public function __construct(
        Position $position,
        /** Null for `_`. */
        public ?string $error,
        /** @var list<array{Position, string, string}> The fields it uses, and the name each gets here. */
        public array $fields,
        public Block $body,
    ) {
        parent::__construct($position);
    }
}
