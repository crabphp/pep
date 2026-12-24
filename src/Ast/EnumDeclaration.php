<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

final readonly class EnumDeclaration extends Statement
{
    public function __construct(
        Position $position,
        public string $name,
        /** @var list<array{Position, string, list<array{Position, string, TypeName, ?Expression}>}> */
        public array $variants,
    ) {
        parent::__construct($position);
    }
}
