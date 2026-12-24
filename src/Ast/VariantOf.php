<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

/** `Shape.Square { side: 3 }` */
final readonly class VariantOf extends Expression
{
    public function __construct(
        Position $position,
        public string $enum,
        public string $variant,
        /** @var list<array{Position, string, Expression}> */
        public array $fields,
    ) {
        parent::__construct($position);
    }
}
