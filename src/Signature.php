<?php

declare(strict_types=1);

namespace Pep;

final readonly class Signature
{
    /**
     * @param list<Type> $parameters
     * @param array<string, Type> $fails The errors it can fail with, by name.
     */
    public function __construct(
        public array $parameters,
        public Type $result,
        public array $fails = [],
    ) {}
}
