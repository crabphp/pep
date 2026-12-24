<?php

declare(strict_types=1);

namespace Ceb\Ir;

final readonly class ReturnValue extends Ending
{
    public function __construct(
        public ?int $value,
    ) {}

    public function reads(): array
    {
        return $this->value === null ? [] : [$this->value];
    }

    public function targets(): array
    {
        return [];
    }
}
