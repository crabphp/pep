<?php

declare(strict_types=1);

namespace Ceb\Ir;

/** Where the code of a function is, to call it later. */
final readonly class FunctionAddress extends Step
{
    public function __construct(
        public int $result,
        public string $function,
    ) {}

    public function reads(): array
    {
        return [];
    }

    public function writes(): int
    {
        return $this->result;
    }
}
