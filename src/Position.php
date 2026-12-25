<?php

declare(strict_types=1);

namespace Pep;

/** A place in the source, counted from 1. */
final readonly class Position
{
    public function __construct(
        public int $line,
        public int $column,
        /** The file it is in, or null for the one that is started. */
        public ?string $file = null,
        /** Whether that is one of the standard library. */
        public bool $isLibrary = false,
    ) {}
}
