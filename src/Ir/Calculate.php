<?php

declare(strict_types=1);

namespace Pep\Ir;

use Pep\Operator;
use Pep\Position;

/** Stops the program when the result does not fit, or on a division by zero. */
final readonly class Calculate extends Step
{
    public function __construct(
        public int $result,
        public Operator $operator,
        public int $left,
        public int $right,
        public Position $position,
        /** Runtime math on addresses, lengths and hashes does not check for overflow. */
        public bool $unchecked = false,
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
