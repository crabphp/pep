<?php

declare(strict_types=1);

namespace Pep\Arm64;

use Pep\Layout;

/** The raw-call ABI used by runtime.pep, including calls whose number is a parameter. */
final class Linux
{
    private const array DIRECT = [
        0 => 63, 1 => 64, 3 => 57, 8 => 62, 11 => 215, 13 => 134, 14 => 135,
        17 => 67, 18 => 68, 24 => 124, 25 => 216, 32 => 23, 35 => 101, 39 => 172, 40 => 71,
        41 => 198, 42 => 203, 44 => 206, 45 => 207, 48 => 210, 49 => 200,
        50 => 201, 51 => 204, 53 => 199, 54 => 208, 55 => 209, 59 => 221,
        61 => 260, 62 => 129, 72 => 25, 73 => 32, 74 => 82, 77 => 46,
        91 => 52, 93 => 55, 95 => 166, 107 => 175, 110 => 173, 128 => 137, 131 => 132,
        137 => 43, 157 => 167, 202 => 98, 204 => 123, 217 => 61, 228 => 113,
        231 => 94, 247 => 95, 267 => 78, 271 => 73, 273 => 99, 283 => 85, 286 => 86,
        288 => 242, 289 => 74, 290 => 19, 291 => 20, 293 => 59, 318 => 278,
        319 => 279, 424 => 424, 434 => 434, 436 => 436, 437 => 437,
    ];

    /** Only in the table of a program that names them, so that all others stay as they are: sendmsg and recvmsg. */
    private const array MESSAGES = [46 => 211, 47 => 212];

    private const array ADAPTED = [2, 4, 5, 6, 7, 9, 21, 22, 28, 33, 37, 57, 82, 83, 84, 87, 89, 90, 232, 233, 257];

    public static function known(int $number): bool
    {
        return isset(self::DIRECT[$number]) || self::isMessage($number) || in_array($number, self::ADAPTED, true);
    }

    public static function isMessage(int $number): bool
    {
        return isset(self::MESSAGES[$number]);
    }

    /** Translate x86 open flags to their AArch64 values. */
    public static function translateOpenFlags(int $flags): int
    {
        $result = $flags & ~0x3c000;
        foreach (self::OPEN_FLAGS as [$from, $to]) {
            if (($flags & $from) !== 0) $result |= $to;
        }
        return $result;
    }

    /** @var list<array{int, int}> Source and AArch64 values, including x86 O_LARGEFILE -> 0. */
    private const array OPEN_FLAGS = [[0x4000, 0x10000], [0x8000, 0], [0x10000, 0x4000], [0x20000, 0x8000]];

    /** Keep the kernel page size in x26 and capabilities in x27 across all calls. */
    public static function start(Assembler $a): void
    {
        $a->memory('ldr', 1, 0);
        $a->fixed('add x0,x0,x1,lsl #3');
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

    /**
     * qemu-user does not handle the next execve. Only in a temporary cross-test
     * runner, start the emulator again for test.run and test.start. The named
     * script is a close-on-exec memfd. Use the parent's descriptor while it
     * waits for exec, or inherit a duplicate so the parent can close it.
     */
    private static function testExec(Assembler $a, string $emulator): void
    {
        $a->test(8, 59);
        $a->b('ordinary', 'ne');
        foreach (str_split('/proc/self/') as $i => $char) {
            $a->memory('ldrb', 6, 0, $i);
            $a->test(6, ord($char));
            $a->b('ordinary', 'ne');
        }
        $a->mov(9, 30);
        $a->mov(10, 1);
        $a->mov(11, 2);
        $a->memory('ldrb', 6, 0, 11);
        $a->test(6, ord('e'));
        $a->b('self', 'eq');
        $a->test(6, ord('f'));
        $a->b('ordinary', 'ne');
        foreach (['d', '/'] as $i => $char) {
            $a->memory('ldrb', 6, 0, 12 + $i);
            $a->test(6, ord($char));
            $a->b('ordinary', 'ne');
        }
        $a->mov(1, 0);
        $a->number(0, -100);
        $a->number(2, 0);
        $a->syscall(56);
        $a->b('opened');
        $a->label('self');
        foreach (['x', 'e', "\0"] as $i => $char) {
            $a->memory('ldrb', 6, 0, 12 + $i);
            $a->test(6, ord($char));
            $a->b('ordinary', 'ne');
        }
        $a->mov(0, 25);
        $a->number(1, 0); // F_DUPFD without CLOEXEC
        $a->number(2, 3);
        $a->syscall(25);
        $a->label('opened');
        $a->cmp(0);
        $a->b('done', 'lt');
        $a->mov(12, 0);
        $a->add(31, 31, -48);
        $a->memory('str', 31, 31, 40);
        $a->add(1, 31, 40);
        $a->call('digits');
        $a->add(1, 1, -14);
        foreach (str_split('/proc/self/fd/') as $i => $char) {
            $a->number(2, ord($char));
            $a->memory('strb', 2, 1, $i);
        }
        // The child is about to exec. Use free scratch for the new argv.
        $a->memory('ldr', 3, 28);
        $a->memory('ldr', 5, 28, Layout::SCRATCH_LIMIT - Layout::WORDS);
        $a->add(5, 5, -24);
        $a->cmp(3, 5);
        $a->b('too.many', 'hs');
        $a->text(0, $emulator . "\0");
        $a->memory('str', 0, 3);
        $a->text(2, "-0\0");
        $a->memory('str', 2, 3, 8);
        $a->memory('ldr', 2, 10);
        $a->memory('str', 2, 3, 16);
        $a->memory('str', 1, 3, 24);
        $a->mov(1, 3);
        $a->mov(2, 11);
        $a->label('arg');
        $a->add(3, 3, 8);
        $a->add(10, 10, 8);
        $a->cmp(3, 5);
        $a->b('too.many', 'hs');
        $a->memory('ldr', 4, 10);
        $a->memory('str', 4, 3, 24);
        $a->cmp(4);
        $a->b('arg', 'ne');
        $a->syscall(221);
        $a->b('refused');
        $a->label('too.many');
        $a->number(0, -7);
        $a->label('refused');
        $a->mov(1, 0);
        $a->mov(0, 12);
        $a->syscall(57);
        $a->mov(0, 1);
        $a->add(31, 31, 48);
        $a->mov(30, 9);
        $a->ret();
        $a->label('ordinary');
    }

    public static function write(Assembler $a, ?string $emulator, bool $hasMessages): void
    {
        $a->label('@syscall');
        $a->mov(8, 0);
        for ($i = 0; $i < 6; $i++) {
            $a->mov($i, $i + 1);
        }
        if ($emulator !== null) {
            self::testExec($a, $emulator);
        }
        $table = array_fill(0, 438, 0);
        foreach (self::DIRECT + ($hasMessages ? self::MESSAGES : []) as $from => $to) {
            $table[$from] = $to;
        }
        $a->test(8, count($table));
        $a->b('unsupported', 'hs');
        $a->text(6, pack('v*', ...$table));
        $a->fixed('ldrh w7,[x6,x8,lsl #1]');
        $a->cmp(7);
        $a->b('adapt', 'eq');
        $a->mov(8, 7);
        $a->fixed('svc #0');
        $a->ret();

        $a->label('adapt');
        foreach (self::ADAPTED as $from) {
            $a->test(8, $from);
            $a->b("linux.$from", 'eq');
        }
        $a->label('unsupported');
        $a->number(0, -38);
        $a->ret();

        $a->label('linux.2');
        $a->mov(3, 2);
        $a->mov(2, 1);
        $a->mov(1, 0);
        $a->number(0, -100);
        $a->label('linux.257');
        // Translate x86 open flags. ARM has a different DIRECT bit, no
        // LARGEFILE bit, and lower DIRECTORY and NOFOLLOW bits.
        // Clear every source bit first. O_DIRECT and O_DIRECTORY swap bits,
        // so translating in one pass would erase a bit mapped by an earlier
        // step when both flags are present.
        $a->mov(7, 2);
        foreach ([0x4000, 0x8000, 0x10000, 0x20000] as $from) {
            $a->number(6, $from);
            $a->op('&', 4, 2, 6);
            $a->op('^', 7, 7, 4);
        }
        foreach (self::OPEN_FLAGS as [$from, $to]) {
            if ($to === 0) continue;
            $a->number(6, $from);
            $a->op('&', 4, 2, 6);
            $places = (int) round(log($to / $from, 2));
            $a->number(5, abs($places));
            $a->op($places > 0 ? '<<' : 'lsr', 4, 4, 5);
            $a->number(6, $to);
            $a->op('&', 4, 4, 6);
            $a->op('|', 7, 7, 4);
        }
        $a->mov(2, 7);
        $a->syscall(56);
        $a->ret();
        foreach ([21 => 48, 83 => 34, 84 => 35, 87 => 35, 89 => 78, 90 => 53] as $from => $to) {
            $a->label("linux.$from");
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

        // The library passes packed 12-byte events. Linux wants 16 bytes
        // with the data at +8. Never expose the padding to a caller.
        $a->label('linux.233');
        $a->cmp(3);
        $a->b('no.event', 'eq');
        $a->add(31, 31, -16);
        $a->memory('ldrw', 4, 3);
        $a->memory('ldr', 5, 3, 4);
        $a->memory('str', 4, 31);
        $a->memory('str', 5, 31, 8);
        $a->add(3, 31, 0);
        $a->syscall(21);
        $a->add(31, 31, 16);
        $a->ret();
        $a->label('no.event');
        $a->syscall(21);
        $a->ret();

        $a->label('linux.232');
        $a->test(2, 256);
        $a->b('wait', 'ls');
        $a->number(2, 256);
        $a->label('wait');
        $a->add(31, 31, -4096);
        $a->mov(6, 1);
        $a->add(1, 31, 0);
        $a->number(4, 0);
        $a->number(5, 8);
        $a->syscall(22);
        $a->mov(2, 0);
        $a->label('events');
        $a->cmp(2);
        $a->b('wait.end', 'le');
        $a->memory('ldrw', 3, 1);
        $a->memory('ldr', 4, 1, 8);
        $a->memory('strw', 3, 6);
        $a->memory('str', 4, 6, 4);
        $a->add(1, 1, 16);
        $a->add(6, 6, 12);
        $a->add(2, 2, -1);
        $a->b('events');
        $a->label('wait.end');
        $a->add(31, 31, 4096);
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
