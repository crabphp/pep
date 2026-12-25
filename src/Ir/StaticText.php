<?php

declare(strict_types=1);

namespace Pep\Ir;

/** A text from the source. It is part of the program and never freed. */
final readonly class StaticText extends Step
{
    public function __construct(
        public int $result,
        public string $text,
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
