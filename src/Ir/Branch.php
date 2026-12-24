<?php

declare(strict_types=1);

namespace Ceb\Ir;

final readonly class Branch extends Ending
{
    public function __construct(
        public int $condition,
        public Block $then,
        public Block $else,
    ) {}
}
