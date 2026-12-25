<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

/** `["a": 1, "b": 2]` */
final readonly class MapOf extends Expression
{
    public function __construct(
        Position $position,
        /** @var list<array{Expression, Expression}> Keys and values. */
        public array $entries,
    ) {
        parent::__construct($position);
    }
}
