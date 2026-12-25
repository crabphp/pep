<?php

declare(strict_types=1);

namespace Pep;

/** A text whose last quote the lexer has not come to yet. */
final class OpenText
{
    /** How many blocks are open in the value that is being read; null in the text itself. */
    public ?int $braces = null;

    /** @param int $start The offset of its first quote. */
    public function __construct(
        public readonly int $start,
    ) {}
}
