<?php

declare(strict_types=1);

namespace Pep;

enum Operator: string
{
    case Add = '+';
    case Subtract = '-';
    case Multiply = '*';
    case Divide = '/';
    case Remainder = '%';
    case And = '&';
    case Or = '|';
    case Xor = '^';
    case ShiftLeft = '<<';
    case ShiftRight = '>>';

    /** Whether it works on the bits of an `int`. */
    public function isOfBits(): bool
    {
        return in_array($this, [self::And, self::Or, self::Xor, self::ShiftLeft, self::ShiftRight], true);
    }
}
