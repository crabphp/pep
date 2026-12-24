<?php

declare(strict_types=1);

namespace Ceb\Ir;

/** The address of a word that is part of the program: a variant without data needs nothing else. */
final readonly class StaticWord extends Step
{
    public function __construct(
        public int $result,
        public int $word,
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
