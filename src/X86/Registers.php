<?php

declare(strict_types=1);

namespace Pep\X86;

final class Registers
{
    use \Pep\Allocation;

    public const int RAX = 0;
    public const int RCX = 1;
    public const int RDX = 2;
    public const int RBX = 3;
    public const int RSP = 4;
    public const int RBP = 5;
    public const int RSI = 6;
    public const int RDI = 7;

    /** The first parameters of a function. A call may change these registers. */
    public const array PARAMETERS = [self::RDI, self::RSI, 8, 9, 10, 11];

    /** Every function gives these back as it found them. */
    public const array KEPT = [self::RBX, 12, 13, 14, 15];

    /** Dedicated XMM registers for float values not live across calls. xmm0 and xmm1 stay scratch. */
    public const array FLOATS = [2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15];
}
