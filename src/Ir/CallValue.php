<?php

declare(strict_types=1);

namespace Pep\Ir;

/** Calls the function that a value is: see FunctionAddress. */
final readonly class CallValue extends Step
{
    public function __construct(
        public ?int $result,
        public int $function,
        /** @var list<int> */
        public array $arguments,
        /** Whether the value is the address of a word with that of the code in it, which the code gets as well. */
        public bool $isWord = false,
    ) {}

    public function reads(): array
    {
        return [$this->function, ...$this->arguments];
    }

    public function writes(): ?int
    {
        return $this->result;
    }

    /** As with any function, its result may be a part of what it was given. */
    public function origins(): array
    {
        return $this->reads();
    }
}
