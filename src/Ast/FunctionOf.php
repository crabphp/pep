<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

/** `fn(a: int): int { a + 1 }`: a function without a name. */
final readonly class FunctionOf extends Expression
{
    public function __construct(
        Position $position,
        /** @var list<Parameter> */
        public array $parameters,
        /** Null when it is left out: the place it is for may say it. */
        public ?TypeName $result,
        /** @var list<array{Position, string}> */
        public array $fails,
        public Block $body,
    ) {
        parent::__construct($position);
    }
}
