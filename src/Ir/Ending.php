<?php

declare(strict_types=1);

namespace Pep\Ir;

/** Where to go after a block. */
abstract readonly class Ending
{
    /** @return list<int> The values it uses. */
    abstract public function reads(): array;

    /** @return list<Block> */
    abstract public function targets(): array;
}
