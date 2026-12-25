<?php

declare(strict_types=1);

namespace Pep\Ir;

use Pep\Position;

/** An item of a list. Without a position the index is known to be right. */
final readonly class LoadItem extends Step
{
    public function __construct(
        public int $result,
        public int $list,
        public int $index,
        public ?Position $position,
    ) {}

    public function reads(): array
    {
        return [$this->list, $this->index];
    }

    public function writes(): int
    {
        return $this->result;
    }

    public function origins(): array
    {
        return [$this->list];
    }
}
