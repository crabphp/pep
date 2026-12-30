<?php

declare(strict_types=1);

namespace Pep\Arm64;

use Pep\Layout;

final class Routines
{
    public static function write(Assembler $a, array $used, array $names): void
    {
        if (isset($used['print.int'])) {
            $a->label('print.int');
            $a->number(1, Layout::DIGITS_END);
            $a->mov(7, 30);
            $a->call('digits');
            $a->mov(30, 7);
            $a->b('line');
        }
        if (isset($used['print.bool'])) {
            $a->label('print.bool');
            $a->cmp(0);
            $a->text(1, 'true');
            $a->number(2, 4);
            $a->b('line', 'ne');
            $a->text(1, 'false');
            $a->number(2, 5);
            $a->b('line');
        }
        $a->label('print.string');
        $a->memory('ldr', 2, 0, 8);
        $a->add(1, 0, 16);
        $a->label('line');
        $a->mov(7, 30);
        $a->number(0, 1);
        $a->call('write');
        $a->mov(30, 7);
        $a->text(1, "\n");
        $a->number(2, 1);
        $a->number(0, 1);
        $a->b('write');

        // Signed x0 into the bytes ending at x1. Return address and count in x1,x2.
        $a->label('digits');
        $a->mov(2, 1);
        $a->mov(3, 0);
        $a->number(4, 10);
        $a->cmp(0);
        $a->b('digit', 'ge');
        $a->op('-', 0, 31, 0);
        $a->label('digit');
        $a->op('udiv', 5, 0, 4);
        $a->word(0x9b0480a6); // msub x6,x5,x4,x0
        $a->add(6, 6, 48);
        $a->add(1, 1, -1);
        $a->memory('strb', 6, 1);
        $a->mov(0, 5);
        $a->cmp(0);
        $a->b('digit', 'ne');
        $a->cmp(3);
        $a->b('positive', 'ge');
        $a->add(1, 1, -1);
        $a->number(6, 45);
        $a->memory('strb', 6, 1);
        $a->label('positive');
        $a->op('-', 2, 2, 1);
        $a->ret();

        $a->label('write');
        $a->mov(3, 0);
        $a->label('more');
        $a->cmp(2);
        $a->b('done', 'eq');
        $a->mov(0, 3);
        $a->syscall(64);
        $a->test(0, -4);
        $a->b('more', 'eq');
        if (in_array('@http_work', $names, true)) {
            $a->test(0, -32);
            $a->b('done', 'eq');
        }
        $a->cmp(0);
        $a->b('fail', 'le');
        $a->op('+', 1, 1, 0);
        $a->op('-', 2, 2, 0);
        $a->b('more');
        $a->label('done');
        $a->label('@flush');
        $a->ret();
        $a->label('stop');
        $a->number(0, 2);
        $a->call('write');
        $a->label('fail');
        $a->number(0, 1);
        $a->label('exit');
        $a->syscall(94);
    }
}
