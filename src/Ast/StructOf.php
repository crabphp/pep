<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

/** `User { name: "Dau" }` */
final readonly class StructOf extends Expression
{
    public function __construct(
        Position $position,
        public string $struct,
        /** @var list<array{Position, string, Expression}> */
        public array $fields,
    ) {
        parent::__construct($position);
    }
}
