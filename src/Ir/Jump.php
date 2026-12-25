<?php

declare(strict_types=1);

namespace Pep\Ir;

final readonly class Jump extends Ending
{
    public function __construct(
        public Block $target,
    ) {}

    public function reads(): array
    {
        return [];
    }

    public function targets(): array
    {
        return [$this->target];
    }
}
