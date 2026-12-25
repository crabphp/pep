<?php

declare(strict_types=1);

namespace Pep;

/** A text whose last quote the lexer has not come to yet. */
final class OpenText
{
    /** How many blocks are open in the value that is being read; null in the text itself. */
    public ?int $braces = null;

    /** Where that value starts. */
    public ?Position $value = null;

    /** @var list<array{int, string, bool, Position}> Of a text over several lines: the token that each starts with, what it is indented with, whether there is nothing else in it, and where that would be. */
    public array $lines = [];

    /** The offset of the last of these. */
    public int $line = -1;

    /**
     * @param string $quote What it starts and ends with: `"`, `"""` or `'''`.
     * @param int $start The offset of that.
     */
    public function __construct(
        public readonly string $quote,
        public readonly int $start,
        public readonly Position $position,
    ) {}

    /** Whether it goes over several lines. */
    public function isLong(): bool
    {
        return $this->quote !== '"';
    }
}
