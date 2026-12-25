<?php

declare(strict_types=1);

namespace Pep\Ir;

/** Where the code of a function is. */
final readonly class FunctionAddress extends Step
{
    public function __construct(
        public int $result,
        public string $function,
        /** The address of a word of the program with that in it, as a function is where others remember something. */
        public bool $isWord = false,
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
