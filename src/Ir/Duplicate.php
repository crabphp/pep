<?php

declare(strict_types=1);

namespace Pep\Ir;

use Pep\Type;

/** Replaces a value by a copy of its own in scratch memory. Only the memory pass adds it. */
final readonly class Duplicate extends Step
{
    public function __construct(
        public int $value,
        public Type $type,
    ) {}

    public function reads(): array
    {
        return [$this->value];
    }

    public function writes(): int
    {
        return $this->value;
    }
}
