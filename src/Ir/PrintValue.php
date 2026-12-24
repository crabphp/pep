<?php

declare(strict_types=1);

namespace Ceb\Ir;

use Ceb\Type;

/** Print and a new line. */
final readonly class PrintValue extends Step
{
    public function __construct(
        public int $value,
        public Type $type,
    ) {}

    public function reads(): array
    {
        return [$this->value];
    }
}
