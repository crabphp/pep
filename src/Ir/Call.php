<?php

declare(strict_types=1);

namespace Pep\Ir;

/** Of a function in the program or, with `@`, in the runtime. */
final readonly class Call extends Step
{
    public function __construct(
        public ?int $result,
        public string $function,
        /** @var list<int> */
        public array $arguments,
        /** The variable it changes, for the runtime only: other functions cannot. */
        public ?int $changes = null,
        /** @var int|list<int>|null What its result is a part of, or has parts of, for the runtime only. */
        public int|array|null $partOf = null,
    ) {}

    public function reads(): array
    {
        return $this->arguments;
    }

    public function writes(): ?int
    {
        return $this->result;
    }

    /**
     * A function may give back what it was given, or a part of it. The runtime's
     * own functions always make something new.
     */
    public function origins(): array
    {
        if ($this->partOf !== null) {
            return (array) $this->partOf;
        }

        return $this->function[0] === '@' ? [] : $this->arguments;
    }

    public function changes(): ?int
    {
        return $this->changes;
    }
}
