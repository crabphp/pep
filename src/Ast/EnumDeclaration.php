<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

final readonly class EnumDeclaration extends Statement
{
    public function __construct(
        Position $position,
        public string $name,
        /** @var list<array{Position, string, list<array{Position, string, TypeName, ?Expression}>, ?string}> The last is what it is as text. */
        public array $variants,
        /** @var list<array{Position, string}> The names in its `< >`, which stand for any type. */
        public array $types = [],
    ) {
        parent::__construct($position);
    }
}
