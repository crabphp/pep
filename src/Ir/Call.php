<?php

declare(strict_types=1);

namespace Ceb\Ir;

final readonly class Call extends Step
{
    public function __construct(
        public ?int $result,
        public string $function,
        /** @var list<int> */
        public array $arguments,
    ) {}
}
