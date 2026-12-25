<?php

declare(strict_types=1);

namespace Pep\Ir;

/** A new struct or list in owned memory. What it is made of is owned already. Only the memory pass adds it. */
final readonly class BuildOwned extends Step
{
    public function __construct(
        public int $result,
        public bool $isList,
        /** @var list<int> */
        public array $values,
    ) {}

    public function reads(): array
    {
        return $this->values;
    }

    public function writes(): int
    {
        return $this->result;
    }
}
