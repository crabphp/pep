<?php

declare(strict_types=1);

namespace Ceb\Ir;

final readonly class Jump extends Ending
{
    public function __construct(
        public Block $target,
    ) {}
}
