<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

final readonly class StructDeclaration extends Statement
{
    public function __construct(
        Position $position,
        public string $name,
        /** @var list<array{Position, string, TypeName, ?Expression}> */
        public array $fields,
    ) {
        parent::__construct($position);
    }
}
