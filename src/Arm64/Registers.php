<?php

declare(strict_types=1);

namespace Pep\Arm64;

final class Registers
{
    use \Pep\Allocation;

    // Separate from x0..x8 so setting up a call needs no register permutation.
    public const array PARAMETERS = [9, 10, 11, 12, 13, 14, 15, 24];
    public const array KEPT = [19, 20, 21, 22, 23];
    public const array FLOATS = [];
}
