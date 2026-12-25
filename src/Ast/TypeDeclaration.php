<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

/** `type Handler = fn(Request): Response`: another name for the same type. Or `type Problems = NotFound | Closed`: a set of errors. */
final readonly class TypeDeclaration extends Statement
{
    public function __construct(
        Position $position,
        public string $name,
        public TypeName $type,
        /** @var list<array{Position, string}> What stands between the `|`, if there is one. Then the type is only the first of them. */
        public array $errors = [],
        /** @var list<array{Position, string}> The names in its `< >`, which stand for any type. */
        public array $types = [],
    ) {
        parent::__construct($position);
    }
}
