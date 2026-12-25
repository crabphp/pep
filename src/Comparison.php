<?php

declare(strict_types=1);

namespace Pep;

enum Comparison: string
{
    case Equal = '==';
    case NotEqual = '!=';
    case Less = '<';
    case LessOrEqual = '<=';
    case Greater = '>';
    case GreaterOrEqual = '>=';
}
