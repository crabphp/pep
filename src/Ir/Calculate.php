<?php

declare(strict_types=1);

namespace Ceb\Ir;

use Ceb\Operator;
use Ceb\Position;

/** Stops the program when the result does not fit, or on a division by zero. */
final readonly class Calculate extends Step
{
    public function __construct(
        public int $result,
        public Operator $operator,
        public int $left,
        public int $right,
        public Position $position,
    ) {}

    public function reads(): array
    {
        return [$this->left, $this->right];
    }

    public function writes(): int
    {
        return $this->result;
    }
}
