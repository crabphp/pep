<?php

declare(strict_types=1);

namespace Ceb\Ir;

final readonly class PrintInteger extends Step
{
    public function __construct(
        public int $value,
    ) {}
}
