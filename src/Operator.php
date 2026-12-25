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
}
