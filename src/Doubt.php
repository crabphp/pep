<?php

declare(strict_types=1);

namespace Pep;

/** Quotes in a value that start another text, or end the one around it because the value has no `}`. The lexer reads on to find out, and comes back here for the second. */
final readonly class Doubt
{
    /**
     * @param Problem $problem What is wrong if they are the end.
     * @param OpenText $text The text with the value.
     * @param int $offset Where the line with the quotes starts.
     * @param int $tokens How many there were before it.
     * @param list<OpenText> $texts Those that were open.
     */
    public function __construct(
        public Problem $problem,
        public OpenText $text,
        public int $offset,
        public int $line,
        public int $tokens,
        public array $texts,
    ) {}
}
