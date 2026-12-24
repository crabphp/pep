<?php

declare(strict_types=1);

namespace Ceb;

enum TokenKind: string
{
    case Integer = 'a number';
    case Name = 'a name';
    case Keyword = 'a keyword';
    case Plus = '+';
    case Minus = '-';
    case Star = '*';
    case Slash = '/';
    case Percent = '%';
    case Equal = '==';
    case NotEqual = '!=';
    case Less = '<';
    case LessOrEqual = '<=';
    case Greater = '>';
    case GreaterOrEqual = '>=';
    case And = '&&';
    case Or = '||';
    case Not = '!';
    case Assign = '=';
    case AddAssign = '+=';
    case SubtractAssign = '-=';
    case MultiplyAssign = '*=';
    case DivideAssign = '/=';
    case RemainderAssign = '%=';
    case Range = '..';
    case Colon = ':';
    case Open = '(';
    case Close = ')';
    case OpenBlock = '{';
    case CloseBlock = '}';
    case Comma = ',';
    case Newline = 'the end of the line';
    case End = 'the end of the file';
}
