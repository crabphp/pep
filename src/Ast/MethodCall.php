<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

final readonly class MethodCall extends Expression
{
    public function __construct(
        Position $position,
        public Expression $object,
        public string $method,
        /** @var list<Expression> */
        public array $arguments,
    ) {
        parent::__construct($position);
    }
}
