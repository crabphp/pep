<?php

declare(strict_types=1);

namespace Ceb;

final readonly class Signature
{
    /** @param list<Type> $parameters */
    public function __construct(
        public array $parameters,
        public Type $result,
    ) {}
}
