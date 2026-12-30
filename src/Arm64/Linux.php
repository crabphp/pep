<?php

declare(strict_types=1);

namespace Pep\Arm64;

/** The raw-call ABI used by runtime.pep, including calls whose number is a parameter. */
final class Linux
{
    private const array DIRECT = [
        0 => 63, 1 => 64, 3 => 57, 8 => 62, 11 => 215, 13 => 134, 14 => 135,
        17 => 67, 18 => 68, 25 => 216, 32 => 23, 35 => 101, 39 => 172, 40 => 71,
        41 => 198, 42 => 203, 44 => 206, 45 => 207, 48 => 210, 49 => 200,
        50 => 201, 51 => 204, 53 => 199, 54 => 208, 55 => 209, 59 => 221,
        61 => 260, 62 => 129, 72 => 25, 73 => 32, 74 => 82, 77 => 46,
        91 => 52, 93 => 55, 95 => 166, 107 => 175, 110 => 173, 131 => 132,
        137 => 43, 157 => 167, 202 => 98, 204 => 123, 217 => 61, 228 => 113,
        231 => 94, 247 => 95, 271 => 73, 273 => 99, 283 => 85, 286 => 86,
        288 => 242, 289 => 74, 290 => 19, 291 => 20, 293 => 59, 318 => 278,
        319 => 279, 434 => 434, 437 => 437,
    ];

    /** Keep the kernel page size in x26 and capabilities in x27 across all calls. */
    public static function start(Assembler $a): void
    {
        $a->memory('ldr', 1, 0);
        $a->word(0x8b010c00); // add x0,x0,x1,lsl #3
        $a->add(0, 0, 16);
        $a->label('env');
        $a->memory('ldr', 1, 0);
        $a->add(0, 0, 8);
        $a->cmp(1);
        $a->b('env', 'ne');
        $a->label('aux');
        $a->memory('ldr', 1, 0);
        foreach ([6 => 26, 16 => 27] as $tag => $r) {
            $a->test(1, $tag);
            $a->b($next = $a->unique(), 'ne');
            $a->memory('ldr', $r, 0, 8);
            $a->label($next);
        }
        $a->add(0, 0, 16);
        $a->cmp(1);
        $a->b('aux', 'ne');
    }

    public static function write(Assembler $a): void
    {
        $a->label('@syscall');
        $a->mov(8, 0);
        for ($i = 0; $i < 6; $i++) {
            $a->mov($i, $i + 1);
        }
        $table = array_fill(0, 438, 0);
        foreach (self::DIRECT as $from => $to) {
            $table[$from] = $to;
        }
        $a->test(8, count($table));
        $a->b('unsupported', 'hs');
        $a->text(6, pack('v*', ...$table));
        $a->word(0x786878c7); // ldrh w7,[x6,x8,lsl #1]
        $a->cmp(7);
        $a->b('adapt', 'eq');
        $a->mov(8, 7);
        $a->word(0xd4000001);
        $a->ret();

        $a->label('adapt');
        foreach ([2, 4, 5, 6, 7, 9, 21, 22, 28, 33, 37, 57, 82, 83, 84, 87, 89, 90] as $from) {
            $a->test(8, $from);
            $a->b("linux.$from", 'eq');
        }
        $a->label('unsupported');
        $a->number(0, -38);
        $a->ret();

        $a->label('linux.2');
        // openat. Swap the two pairs DIRECT/LARGEFILE and DIRECTORY/NOFOLLOW.
        $a->number(6, 0x3c000);
        $a->op('&', 7, 1, 6);
        $a->op('^', 1, 1, 7);
        foreach ([0xc000 => '<<', 0x30000 => 'lsr'] as $mask => $shift) {
            $a->number(6, $mask);
            $a->op('&', 6, 7, 6);
            $a->number(5, 2);
            $a->op($shift, 6, 6, 5);
            $a->op('|', 1, 1, 6);
        }
        $a->b('openat');
        foreach ([2 => 56, 21 => 48, 83 => 34, 84 => 35, 87 => 35, 89 => 78, 90 => 53] as $from => $to) {
            $a->label($from === 2 ? 'openat' : "linux.$from");
            $a->mov(3, 2);
            $a->mov(2, 1);
            $a->mov(1, 0);
            $a->number(0, -100);
            if ($to === 35) {
                $a->number(2, $from === 84 ? 512 : 0);
            }
            $a->syscall($to);
            $a->ret();
        }
        $a->label('linux.82');
        $a->mov(3, 1);
        $a->mov(1, 0);
        $a->number(0, -100);
        $a->mov(2, 0);
        $a->syscall(38); // renameat
        $a->ret();

        $a->label('linux.4');
        $a->number(3, 0);
        $a->b('statat');
        $a->label('linux.6');
        $a->number(3, 256);
        $a->label('statat');
        $a->mov(2, 1);
        $a->mov(1, 0);
        $a->number(0, -100);
        $a->mov(6, 2);
        $a->syscall(79);
        $a->b('stat');
        $a->label('linux.5');
        $a->mov(6, 1);
        $a->syscall(80);
        $a->label('stat');
        $a->cmp(0);
        $a->b('done', 'ne');
        // Repack the middle of struct stat in place. Timestamps start at 72 in both.
        $a->memory('ldr', 1, 6, 32);
        $a->memory('str', 1, 6, 40);
        $a->memory('ldr', 1, 6, 24);
        $a->memory('ldrw', 2, 6, 16);
        $a->memory('ldrw', 3, 6, 20);
        $a->memory('str', 3, 6, 16);
        $a->memory('strw', 2, 6, 24);
        $a->memory('str', 1, 6, 28);
        $a->ret();

        $a->label('linux.22');
        $a->number(1, 0);
        $a->syscall(59);
        $a->ret();
        $a->label('linux.33');
        $a->cmp(0, 1);
        $a->b('dup3', 'ne');
        $a->mov(6, 0);
        $a->number(1, 1); // F_GETFD
        $a->syscall(25);
        $a->cmp(0);
        $a->b('done', 'lt');
        $a->mov(0, 6);
        $a->ret();
        $a->label('dup3');
        $a->number(2, 0);
        $a->syscall(24);
        $a->ret();

        $a->label('linux.57');
        $a->number(0, 17); // clone(SIGCHLD, 0, ...)
        $a->syscall(220);
        $a->ret();
        $a->label('linux.37');
        $a->add(31, 31, -32);
        foreach ([0, 8, 24] as $offset) {
            $a->memory('str', 31, 31, $offset);
        }
        $a->memory('str', 0, 31, 16);
        $a->number(0, 0);
        $a->add(1, 31, 0);
        $a->syscall(103); // setitimer
        $a->add(31, 31, 32);
        $a->ret();

        $a->label('linux.7');
        $a->add(31, 31, -16);
        $a->cmp(2);
        $a->b('infinite', 'lt');
        $a->number(6, 1000);
        $a->op('udiv', 7, 2, 6);
        $a->memory('str', 7, 31);
        $a->op('*', 6, 6, 7);
        $a->op('-', 2, 2, 6);
        $a->number(6, 1000000);
        $a->op('*', 2, 2, 6);
        $a->memory('str', 2, 31, 8);
        $a->add(2, 31, 0);
        $a->b('ppoll');
        $a->label('infinite');
        $a->number(2, 0);
        $a->label('ppoll');
        $a->number(3, 0);
        $a->number(4, 8);
        $a->syscall(73);
        $a->add(31, 31, 16);
        $a->ret();

        $a->label('linux.9');
        // shared.join has a fixed 4 KiB file header. Map the header too on larger pages.
        $a->test(5, 4096);
        $a->b('map', 'ne');
        $a->test(26, 4096);
        $a->b('map', 'eq');
        $a->add(1, 1, 4096);
        $a->number(5, 0);
        $a->syscall(222);
        $a->cmp(0);
        $a->b('done', 'lt');
        $a->add(0, 0, 4096);
        $a->ret();
        $a->label('map');
        $a->syscall(222);
        $a->ret();

        $a->label('linux.28');
        // Round the start up and end down before MADV_DONTNEED.
        $a->op('+', 1, 0, 1);
        $a->op('-', 6, 31, 26);
        $a->op('+', 0, 0, 26);
        $a->add(0, 0, -1);
        $a->op('&', 0, 0, 6);
        $a->op('&', 1, 1, 6);
        $a->op('subs', 1, 1, 0);
        $a->b('discard', 'hi');
        $a->number(0, 0);
        $a->ret();
        $a->label('discard');
        $a->syscall(233);
        $a->ret();
    }
}
