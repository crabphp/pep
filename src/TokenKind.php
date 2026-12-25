<?php

declare(strict_types=1);

namespace Pep;

enum TokenKind: string
{
    case Integer = 'a number';
    case Decimal = 'a float';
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
    case Spread = '...';
    case Colon = ':';
    case Open = '(';
    case Close = ')';
    case OpenBlock = '{';
    case CloseBlock = '}';
    case OpenList = '[';
    case CloseList = ']';
    case Comma = ',';
    case Dot = '.';
    case Arrow = '->';
    case Question = '?';
    case OrElse = '??';
    case Pipe = '|';
    case Ampersand = '&';
    case Caret = '^';
    case Tilde = '~';
    case ShiftLeft = '<<';
    case ShiftRight = '>>';
    case AndAssign = '&=';
    case OrAssign = '|=';
    case XorAssign = '^=';
    case ShiftLeftAssign = '<<=';
    case ShiftRightAssign = '>>=';

    /** At both ends of a text. In between are chunks, and values in braces. */
    case Quote = '"';
    case Chunk = 'text';
    case OpenValue = '{ in a text';
    case CloseValue = '} in a text';
    case Newline = 'the end of the line';
    case End = 'the end of the file';
}
