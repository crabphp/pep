<?php

declare(strict_types=1);

namespace Pep\Ir;

use Pep\Position;

/** Cuts a float to a whole number. Stops the program when that does not fit in an int. */
final readonly class ToInt extends Step
{
    public function __construct(
        public int $result,
        public int $value,
        public Position $position,
    ) {}

    public function reads(): array
    {
        return [$this->value];
    }

    public function writes(): int
    {
        return $this->result;
    }
}
