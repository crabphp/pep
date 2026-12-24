<?php

declare(strict_types=1);

namespace Ceb;

enum TokenKind: string
{
    case Integer = 'a number';
    case Name = 'a name';
    case Plus = '+';
    case Minus = '-';
    case Star = '*';
    case Slash = '/';
    case Percent = '%';
    case Open = '(';
    case Close = ')';
    case Comma = ',';
    case Newline = 'the end of the line';
    case End = 'the end of the file';
}
