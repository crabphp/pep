<?php

declare(strict_types=1);

namespace Ceb\Ir;

final readonly class Copy extends Step
{
    public function __construct(
        public int $result,
        public int $value,
    ) {}
}
