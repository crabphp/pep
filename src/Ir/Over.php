<?php

declare(strict_types=1);

namespace Pep\Ir;

/** Nothing comes after the last step of the block, as that ends the program. */
final readonly class Over extends Ending
{
    public function reads(): array
    {
        return [];
    }

    public function targets(): array
    {
        return [];
    }
}
