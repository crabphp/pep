<?php

declare(strict_types=1);

namespace Ceb\Ir;

/** The whole script. Blocks and functions join it with the first `if` and `fn`. */
final readonly class Program
{
    /** @param list<Step> $steps */
    public function __construct(
        public array $steps,
        public int $values,
    ) {}
}
