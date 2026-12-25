<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

final readonly class StructDeclaration extends Statement
{
    public function __construct(
        Position $position,
        public string $name,
        /** @var list<array{Position, string, TypeName, ?Expression}> */
        public array $fields,
        /** Whether it is an `error`, which a function can fail with. */
        public bool $isError = false,
        /** @var list<array{Position, string}> The names in its `< >`, which stand for any type. */
        public array $types = [],
    ) {
        parent::__construct($position);
    }
}
