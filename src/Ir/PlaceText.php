<?php

declare(strict_types=1);

namespace Pep\Ir;

use Pep\Position;

/** Where in the source something is, as a text for messages. */
final readonly class PlaceText extends Step
{
    public function __construct(
        public int $result,
        public Position $position,
    ) {}

    public function reads(): array
    {
        return [];
    }

    public function writes(): int
    {
        return $this->result;
    }
}
