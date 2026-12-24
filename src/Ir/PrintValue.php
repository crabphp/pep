<?php

declare(strict_types=1);

namespace Ceb\Ir;

use Ceb\Type;

final readonly class PrintValue extends Step
{
    public function __construct(
        public int $value,
        public Type $type,
    ) {}
}
