<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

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
    ) {
        parent::__construct($position);
    }
}
