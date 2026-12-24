<?php

declare(strict_types=1);

namespace Ceb;

/** A place in the source, counted from 1. */
final readonly class Position
{
    public function __construct(
        public int $line,
        public int $column,
    ) {}
}
