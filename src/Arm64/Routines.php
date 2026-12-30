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
        self::errors($a, $used, $names);
        self::bytes($a, $used);
        if (isset($used['@syscall'])) {
            $a->label('@syscall');
            $a->mov(8, 0);
            for ($i = 0; $i < 6; $i++) {
                $a->mov($i, $i + 1);
            }
            foreach ([1 => 64, 9 => 222, 28 => 233, 318 => 278] as $from => $to) {
                $a->test(8, $from);
                $a->b($next = $a->unique(), 'ne');
                $a->syscall($to);
                $a->ret();
                $a->label($next);
            }
            $a->number(0, -38);
            $a->ret();
        }
        if (isset($used['@divide'])) {
            // Unsigned (x0:x1) / x2 with x0 < x2. Shift the dividend out
            // of x1 one bit at a time and shift the quotient into its place.
            $a->label('@divide');
            $a->number(3, 64);
            $a->label('divide');
            $a->op('adds', 1, 1, 1);
            $a->word(0xba000000); // adcs x0,x0,x0
            $a->b('subtract', 'hs');
            $a->cmp(0, 2);
            $a->b('next', 'lo');
            $a->label('subtract');
            $a->op('-', 0, 0, 2);
            $a->add(1, 1, 1);
            $a->label('next');
            $a->add(3, 3, -1);
            $a->cmp(3);
            $a->b('divide', 'ne');
            $a->mov(0, 1);
            $a->ret();
        }
    }

    private static function bytes(Assembler $a, array $used): void
    {
        foreach (['@copy', '@equal', '@fill'] as $name) {
            if (!isset($used[$name])) {
                continue;
            }
            $a->label($name);
            $a->cmp(2);
            $a->b("$name.end", 'le');
            $a->label("$name.loop");
            if ($name !== '@fill') {
                $a->memory('ldrb', 3, 1);
                $a->add(1, 1, 1);
            }
            if ($name === '@equal') {
                $a->memory('ldrb', 4, 0);
                $a->cmp(3, 4);
                $a->b('different', 'ne');
            } else {
                $a->memory('strb', $name === '@fill' ? 1 : 3, 0);
            }
            $a->add(0, 0, 1);
            $a->add(2, 2, -1);
            $a->cmp(2);
            $a->b("$name.loop", 'ne');
            $a->label("$name.end");
            if ($name === '@equal') {
                $a->number(0, 1);
                $a->ret();
                $a->label('different');
                $a->number(0, 0);
            }
            $a->ret();
        }
        foreach (['@find_byte' => [], '@find_escape' => [34, 92], '@find_control' => [127]] as $name => $bytes) {
            if (!isset($used[$name])) {
                continue;
            }
            $a->label($name);
            if ($bytes) {
                $a->mov(2, 1);
            } else {
                $a->word(0x92401c21); // and x1,x1,#255
            }
            $a->mov(3, 0);
            $a->number(0, 0);
            $a->label("$name.loop");
            $a->cmp(0, 2);
            $a->b('done', 'ge');
            $a->memory('ldrb', 4, 3);
            if (!$bytes) {
                $a->cmp(4, 1);
                $a->b('done', 'eq');
            } else {
                $a->test(4, 32);
                $a->b('done', 'lo');
                foreach ($bytes as $byte) {
                    $a->test(4, $byte);
                    $a->b('done', 'eq');
                }
            }
            $a->add(0, 0, 1);
            $a->add(3, 3, 1);
            $a->b("$name.loop");
        }
    }

    /** Build one writev record for the whole message, even when several workers share stderr. */
    private static function errors(Assembler $a, array $used, array $names): void
    {
        $pair = static function (int $i) use ($a): void {
            $a->memory('str', 1, 31, $i * 16);
            $a->memory('str', 2, 31, $i * 16 + 8);
        };
        $text = static function (int $i, string $text) use ($a, $pair): void {
            $a->text(1, $text);
            $a->number(2, strlen($text));
            $pair($i);
        };
        $string = static function (int $i, int $r) use ($a, $pair): void {
            $a->memory('ldr', 2, $r, 8);
            $a->add(1, $r, 16);
            $pair($i);
        };

        if (isset($used['bounds'])) {
            $a->label('bounds');
            $a->add(31, 31, -160);
            $a->mov(19, 1);
            $a->mov(20, 2);
            $string(0, 0);
            $text(1, 'There is no place ');
            $a->mov(0, 19);
            $a->add(1, 31, 128);
            $a->call('digits');
            $pair(2);
            $text(3, ' in this list, whose `len` is ');
            $a->mov(0, 20);
            $a->add(1, 31, 160);
            $a->call('digits');
            $pair(4);
            $text(5, ".\n");
            $a->number(2, 6);
            $a->b('tell');
        }
        $a->label('@stop');
        $a->add(31, 31, -48);
        $string(1, 1);
        $string(0, 0);
        $text(2, "\n");
        $a->number(2, 3);
        $a->b('tell');
        $a->label('stop');
        $a->add(31, 31, -16);
        $pair(0);
        $a->number(2, 1);
        $a->label('tell');
        $a->number(0, 2);
        $a->add(1, 31, 0);
        $a->syscall(66);
        $a->label('fail');
        $a->number(0, 1);
        $a->label('exit');
        $a->syscall(94);
    }
}
