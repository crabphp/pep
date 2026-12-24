<?php

declare(strict_types=1);

namespace Ceb\Ir;

use Ceb\Position;

/** A function, or the script itself. Its parameters are values 0, 1, 2 and so on. */
final class Routine
{
    /** @var list<Block> The first one is the start. */
    public array $blocks = [];

    /** How many values it needs room for. */
    public int $values = 0;

    public function __construct(
        public readonly string $name,
        public readonly Position $position,
    ) {}
}
