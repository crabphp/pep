<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

final readonly class FunctionDeclaration extends Statement
{
    public function __construct(
        Position $position,
        public string $name,
        /** @var list<Parameter> */
        public array $parameters,
        public ?TypeName $result,
        /** @var list<array{Position, string}> The errors it can fail with. */
        public array $fails,
        public Block $body,
        /** @var list<array{Position, string}> The names in its `< >`, which stand for any type. */
        public array $types = [],
    ) {
        parent::__construct($position);
    }
}
