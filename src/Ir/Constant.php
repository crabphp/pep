<?php

declare(strict_types=1);

namespace Ceb\Ir;

final readonly class Constant extends Step
{
    public function __construct(
        public int $result,
        public int $value,
    ) {}
}
