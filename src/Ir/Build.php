<?php

declare(strict_types=1);

namespace Pep\Ir;

use Pep\Type;

/** A new struct or list in scratch memory, from its values. */
final readonly class Build extends Step
{
    public function __construct(
        public int $result,
        public bool $isList,
        /** @var list<int> */
        public array $values,
        /** @var ?list<Type> What the values are, when the type of the result does not say it. */
        public ?array $types = null,
        /** The struct that the other fields were loaded from, as in `User { ...user, name }`. */
        public ?int $from = null,
    ) {}

    public function reads(): array
    {
        return $this->values;
    }

    public function writes(): int
    {
        return $this->result;
    }

    public function origins(): array
    {
        return $this->values;
    }
}
