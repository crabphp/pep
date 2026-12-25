<?php

declare(strict_types=1);

namespace Pep\Ir;

/** Gives back the scratch memory used since a mark. */
final readonly class Release extends Step
{
    public function __construct(
        public int $mark,
    ) {}

    public function reads(): array
    {
        return [$this->mark];
    }
}
