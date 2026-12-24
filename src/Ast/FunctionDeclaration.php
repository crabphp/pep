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
        public Block $body,
    ) {
        parent::__construct($position);
    }
}
