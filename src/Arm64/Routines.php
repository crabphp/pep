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
        $a->memory('ldr', 0, 28, Layout::BUFFERED - Layout::WORDS);
        $a->op('+', 3, 0, 2);
        $a->test(3, Layout::BUFFER_SIZE - 1);
        $a->b('room', 'ls');
        $a->mov(7, 30);
        $a->mov(5, 1);
        $a->mov(6, 2);
        $a->call('@flush');
        $a->mov(1, 5);
        $a->mov(2, 6);
        $a->test(2, Layout::BUFFER_SIZE - 1);
        $a->b('empty', 'ls');
        $a->number(0, 1);
        $a->call('write');
        $a->number(2, 0);
        $a->label('empty');
        $a->mov(30, 7);
        $a->number(0, 0);
        $a->mov(3, 2);
        $a->label('room');
        $a->number(4, Layout::BUFFER);
        $a->op('+', 0, 0, 4);
        $a->op('+', 4, 3, 4);
        $a->add(3, 3, 1);
        $a->memory('str', 3, 28, Layout::BUFFERED - Layout::WORDS);
        $a->number(3, 10);
        $a->memory('strb', 3, 4);
        $a->b('@copy');
        $used['@copy'] = true;
        $a->label('@flush');
        $a->number(0, 1);
        $a->number(1, Layout::BUFFER);
        $a->memory('ldr', 2, 28, Layout::BUFFERED - Layout::WORDS);
        $a->memory('str', 31, 28, Layout::BUFFERED - Layout::WORDS);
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
        $a->fixed('msub x6,x5,x4,x0');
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
        $a->ret();
        self::errors($a, $used, $names);
        self::bytes($a, $used, $names);
        self::tasks($a, $used);
        if (isset($used['@signal_end'])) {
            $a->label('signal.end');
            $a->syscall(139);
        }
        if (isset($used['@syscall'])) {
            Linux::write($a, $used['emulator'] ?? null, isset($used['messages']));
        }
        if (isset($used['@divide'])) {
            // Unsigned (x0:x1) / x2 with x0 < x2. Shift the dividend out
            // of x1 one bit at a time and shift the quotient into its place.
            $a->label('@divide');
            $a->cmp(0, 2);
            $a->b('divide.bad', 'hs');
            $a->number(3, 64);
            $a->label('divide');
            $a->op('adds', 1, 1, 1);
            $a->fixed('adcs x0,x0,x0');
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
            $a->label('divide.bad');
            $a->fixed('brk #0');
        }
    }

    /** The initial task record from @task_begin has a return address at task - 8
     * and a saved pointer at task - 56. Keep the unused first word off sp. */
    private static function tasks(Assembler $a, array $used): void
    {
        $saved = [...Registers::KEPT, 30];
        if (isset($used['@switch'])) {
            $a->label('@switch');
            $a->add(31, 31, -64);
            foreach ($saved as $i => $r) {
                $a->memory('str', $r, 31, 16 + $i * 8);
            }
            $a->memory('ldr', 1, 28, Layout::TASK - Layout::WORDS);
            $a->add(2, 31, 8);
            $a->memory('str', 2, 1);
            foreach (Layout::OF_TASK as $place => $word) {
                $a->memory('ldr', 2, 28, $word - Layout::WORDS);
                $a->memory('str', 2, 1, 8 * $place);
            }
            $a->memory('str', 0, 28, Layout::TASK - Layout::WORDS);
            foreach (Layout::OF_TASK as $place => $word) {
                $a->memory('ldr', 2, 0, 8 * $place);
                $a->memory('str', 2, 28, $word - Layout::WORDS);
            }
            $a->memory('ldr', 1, 0);
            foreach ($saved as $i => $r) {
                $a->memory('ldr', $r, 1, 8 + $i * 8);
            }
            $a->add(31, 1, 56);
            $a->ret();
        }
        if (!isset($used['@guarded']) && !isset($used['@guarded_value'])) {
            return;
        }
        $a->label('@guarded_value');
        $a->mov(8, 0);
        $a->memory('ldr', 0, 8);
        $a->label('@guarded');
        $a->add(31, 31, -64);
        foreach ($saved as $i => $r) {
            $a->memory('str', $r, 31, $i * 8);
        }
        $a->memory('ldr', 2, 28, Layout::GUARD - Layout::WORDS);
        $a->memory('str', 2, 31, 48);
        $a->add(2, 31, 0);
        $a->memory('str', 2, 28, Layout::GUARD - Layout::WORDS);
        $a->mov(2, 0);
        $a->mov(0, 1);
        $a->fixed('blr x2');
        $a->label('guard.end');
        $a->memory('ldr', 2, 31, 48);
        $a->memory('str', 2, 28, Layout::GUARD - Layout::WORDS);
        foreach ($saved as $i => $r) {
            $a->memory('ldr', $r, 31, $i * 8);
        }
        $a->add(31, 31, 64);
        $a->ret();
        $a->label('guard.stopped');
        $a->add(31, 0, 0);
        $a->memory('ldr', 1, 28, Layout::TASK - Layout::WORDS);
        $a->number(2, 1);
        $a->memory('str', 2, 1, 80);
        $a->add(1, 31, -128);
        $a->memory('ldr', 0, 28, Layout::STACK_END - Layout::WORDS);
        $a->op('-', 1, 1, 0);
        $a->number(2, 4);
        $a->call('linux.28');
        $a->number(0, 0);
        $a->b('guard.end');
    }

    /** No access after the last complete vector, even when the next byte is unmapped.
     * Searches fall back to the scalar loop on the vector containing the match. */
    private static function vector(Assembler $a, string $name): void
    {
        $find = str_starts_with($name, '@find');
        $tail = "$name.tail";
        $a->test(2, 16);
        $a->b($tail, 'lt');
        $a->number(4, 2); // HWCAP_ASIMD
        $a->op('&', 4, 27, 4);
        $a->cmp(4);
        $a->b($tail, 'eq');
        if ($name === '@fill' || $name === '@find_byte') {
            $a->fixed('dup v1.16b,w1');
        } elseif ($find) {
            $a->fixed('movi v1.16b,#32');
            $a->fixed($name === '@find_escape' ? 'movi v3.16b,#34' : 'movi v3.16b,#127'); // quote or DEL
            if ($name === '@find_escape') {
                $a->fixed('movi v4.16b,#92');
            }
        }
        $a->label("$name.vector");
        if ($find) {
            $a->memory('ldrq', 0, 3);
            if ($name === '@find_byte') {
                $a->fixed('cmeq v2.16b,v0.16b,v1.16b');
            } else {
                $a->fixed('cmhi v2.16b,v1.16b,v0.16b');
                $a->fixed('cmeq v5.16b,v0.16b,v3.16b');
                $a->fixed('orr v2.16b,v2.16b,v5.16b');
                if ($name === '@find_escape') {
                    $a->fixed('cmeq v6.16b,v0.16b,v4.16b');
                    $a->fixed('orr v2.16b,v2.16b,v6.16b');
                }
            }
            $a->fixed('umaxv b2,v2.16b');
            $a->fixed('umov w4,v2.b[0]');
            $a->cmp(4);
            $a->b($tail, 'ne');
            $a->add(3, 3, 16);
            $a->add(0, 0, 16);
            $a->op('-', 4, 2, 0);
            $a->test(4, 16);
        } else {
            if ($name !== '@fill') {
                $a->memory('ldrq', 1, 1);
                $a->add(1, 1, 16);
            }
            if ($name === '@equal') {
                $a->memory('ldrq', 0, 0);
                $a->fixed('cmeq v0.16b,v0.16b,v1.16b');
                $a->fixed('uminv b0,v0.16b');
                $a->fixed('umov w4,v0.b[0]');
                $a->cmp(4);
                $a->b('different', 'eq');
            } else {
                $a->memory('strq', 1, 0);
            }
            $a->add(0, 0, 16);
            $a->add(2, 2, -16);
            $a->test(2, 16);
        }
        $a->b("$name.vector", 'ge');
        $a->label($tail);
    }

    private static function bytes(Assembler $a, array $used, array $names): void
    {
        foreach (['@copy', '@equal', '@fill'] as $name) {
            if (!isset($used[$name])) {
                continue;
            }
            $a->label($name);
            if (in_array('@start', $names, true)) {
                self::vector($a, $name);
            }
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
                $a->fixed('and x1,x1,#255');
            }
            $a->mov(3, 0);
            $a->number(0, 0);
            self::vector($a, $name);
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
        $a->mov(6, 2);
        $a->call('@flush');
        $a->mov(2, 6);
        $a->number(0, 2);
        $a->add(1, 31, 0);
        $hides = in_array('@async_attempt', $names, true);
        if ($hides) {
            $a->memory('ldr', 3, 28, Layout::TASK - Layout::WORDS);
            $a->cmp(3);
            $a->b('visible', 'eq');
            $a->memory('ldr', 3, 3, 352);
            $a->cmp(3);
            $a->b('keep', 'ne');
            $a->label('visible');
        }
        $a->syscall(66);
        if ($hides || in_array('http.mistake', $names, true)) {
            $a->label('keep');
            $a->memory('ldr', 3, 28, Layout::MISTAKE - Layout::WORDS);
            $a->cmp(3);
            $a->b('fail', 'eq');
            $a->number(4, 0);
            $a->label('piece');
            $a->memory('ldr', 5, 1);
            $a->memory('ldr', 6, 1, 8);
            $a->add(1, 1, 16);
            $a->label('byte');
            $a->cmp(6);
            $a->b('piece.end', 'eq');
            $a->memory('ldrb', 7, 5);
            $a->memory('strb', 7, 3);
            $a->add(5, 5, 1);
            $a->add(3, 3, 1);
            $a->add(6, 6, -1);
            $a->add(4, 4, 1);
            $a->test(4, Layout::MISTAKE_SIZE);
            $a->b('byte', 'lo');
            $a->b('full');
            $a->label('piece.end');
            $a->add(2, 2, -1);
            $a->cmp(2);
            $a->b('piece', 'ne');
            $a->label('full');
            $a->memory('str', 4, 28, Layout::MISTAKE_LENGTH - Layout::WORDS);
        }
        $a->label('fail');
        if (isset($used['@guarded']) || isset($used['@guarded_value'])) {
            $a->memory('ldr', 0, 28, Layout::GUARD - Layout::WORDS);
            $a->cmp(0);
            $a->b('guard.stopped', 'ne');
        }
        $a->number(0, 1);
        $a->label('exit');
        $a->syscall(94);
    }
}
