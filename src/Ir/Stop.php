<?php

declare(strict_types=1);

namespace Pep\Ir;

use Pep\Position;

/** Ends the program with a text and status 1. */
final readonly class Stop extends Ending
{
    public function __construct(
        public int $text,
        public Position $position,
    ) {}

    public function reads(): array
    {
        return [$this->text];
    }

    public function targets(): array
    {
        return [];
    }
}
