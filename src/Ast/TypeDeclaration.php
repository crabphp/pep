<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

/** `type Handler = fn(Request): Response`: another name for the same type. */
final readonly class TypeDeclaration extends Statement
{
    public function __construct(
        Position $position,
        public string $name,
        public TypeName $type,
        /** @var list<array{Position, string}> The names in its `< >`, which stand for any type. */
        public array $types = [],
    ) {
        parent::__construct($position);
    }
}
