<?php

declare(strict_types=1);

// Only this test needs an external assembler. Use Zig's integrated assembler on a .s file.
use Pep\Arm64\Assembler;

require __DIR__ . '/../src/autoload.php';

$a = new Assembler();
$lines = [];
$ops = ['+' => 'add', '-' => 'sub', '*' => 'mul', '/' => 'sdiv', '&' => 'and', '|' => 'orr', '^' => 'eor',
    '<<' => 'lsl', '>>' => 'asr', 'f+' => 'fadd', 'f-' => 'fsub', 'f*' => 'fmul', 'f/' => 'fdiv'];
foreach (Assembler::BINARY as $kind => $_) {
    $name = $ops[$kind] ?? $kind;
    $r = str_starts_with($name, 'f') ? 'd' : 'x';
    foreach ([[0, 30, 1], [30, 0, 29]] as [$d, $n, $m]) {
        $a->op($kind, $d, $n, $m);
        $lines[] = "$name $r$d,$r$n,$r$m";
    }
}
foreach (Assembler::CONDITIONS as $cc) {
    $a->set(30, $cc);
    $lines[] = "cset x30,$cc";
    $a->label($cc);
    $a->b($cc, $cc);
    $lines[] = "b.$cc .";
}
foreach ([-4095, -1, 0, 1, 4095] as $n) {
    $a->add(31, 31, $n);
    $lines[] = ($n < 0 ? 'sub' : 'add') . ' sp,sp,#' . abs($n);
    $a->test(30, $n);
    $lines[] = ($n < 0 ? 'cmn' : 'cmp') . ' x30,#' . abs($n);
}
foreach (['ldr', 'str'] as $op) {
    foreach (['' => [8, 'x'], 'w' => [4, 'w'], 'b' => [1, 'w'], 'q' => [16, 'q']] as $suffix => [$size, $r]) {
        foreach ([-256, -1, 0, 255, $size * 4095] as $offset) {
            $a->memory($op . $suffix, 30, 31, $offset);
            $name = ($offset < 0 || $offset % $size !== 0 ? substr($op, 0, 2) . 'ur' : $op) . ($size === 1 ? 'b' : '');
            $lines[] = "$name {$r}30,[sp,#$offset]";
        }
    }
}
foreach ([0 => 'movz x0,#0,lsl #48', -1 => 'movn x0,#0,lsl #48', 65535 => 'movz x0,#65535',
    65536 => 'movz x0,#1,lsl #16', PHP_INT_MAX => "movz x0,#65535\nmovk x0,#65535,lsl #16\nmovk x0,#65535,lsl #32\nmovk x0,#32767,lsl #48",
    PHP_INT_MIN => "movn x0,#65535\nmovk x0,#0,lsl #16\nmovk x0,#0,lsl #32\nmovk x0,#32768,lsl #48"] as $n => $assembly) {
    $a->number(0, $n);
    array_push($lines, ...explode("\n", $assembly));
}
$a->add(31, 31, 4096);
$lines[] = 'movz x16,#4096';
$lines[] = 'add sp,sp,x16,uxtx';
$a->call('after');
$lines[] = 'bl .+8';
$a->b('le');
$lines[] = 'b .-' . ((count($lines) - 2 * count(Assembler::BINARY) - 27) * 4);
$a->label('after');
$a->ret();
$lines[] = 'ret';
foreach ([
    0x8b000f82 => 'add x2,x28,x0,lsl #3', 0x8b010c00 => 'add x0,x0,x1,lsl #3',
    0x92401c21 => 'and x1,x1,#255', 0x927df021 => 'and x1,x1,#-8',
    0x786878c7 => 'ldrh w7,[x6,x8,lsl #1]', 0x9b0480a6 => 'msub x6,x5,x4,x0',
    0x9b018040 => 'msub x0,x2,x1,x0', 0xba000000 => 'adcs x0,x0,x0',
    0xeb80fc5f => 'cmp x2,x0,asr #63', 0xfa4003e0 => 'ccmp xzr,x0,#0,eq',
    0xdac01000 => 'clz x0,x0', 0xd4000001 => 'svc #0', 0xd63f0040 => 'blr x2',
    0xd63f0200 => 'blr x16', 0xd61f0200 => 'br x16', 0xd50339bf => 'dmb ishld',
    0xd5033bbf => 'dmb ish', 0xd5033f5f => 'clrex', 0xc85ffc03 => 'ldaxr x3,[x0]',
    0xc804fc02 => 'stlxr w4,x2,[x0]', 0x9e620000 => 'scvtf d0,x0', 0x9e780000 => 'fcvtzs x0,d0',
    0x9e670000 => 'fmov d0,x0', 0x9e670021 => 'fmov d1,x1', 0x9e660000 => 'fmov x0,d0',
    0x1e612000 => 'fcmp d0,d1', 0x1e60c000 => 'fabs d0,d0', 0x1e614000 => 'fneg d0,d0',
    0x1e61c000 => 'fsqrt d0,d0', 0x1e664000 => 'frinta d0,d0', 0x1e654000 => 'frintm d0,d0',
    0x1e64c000 => 'frintp d0,d0',
    0x4e284880 => 'aese v0.16b, v4.16b',
    0x4e286800 => 'aesmc v0.16b,v0.16b',
    0x6e241c00 => 'eor v0.16b,v0.16b,v4.16b',
    0x0ee1e000 => 'pmull v0.1q,v0.1d,v1.1d',
    0xdac00000 => 'rbit x0,x0',
    0xdac00c84 => 'rev x4,x4',
    0x5e094020 => 'sha256h q0,q1,v9.4s',
    0x5e095101 => 'sha256h2 q1,q8,v9.4s',
    0x5e2828a4 => 'sha256su0 v4.4s,v5.4s',
    0x5e0760c4 => 'sha256su1 v4.4s,v6.4s,v7.4s',
    0x4ea01c02 => 'mov v2.16b,v0.16b',
    0x4ea11c23 => 'mov v3.16b,v1.16b',
    0x4ea01c08 => 'mov v8.16b,v0.16b',
    0x6e200884 => 'rev32 v4.16b,v4.16b',
    0x4eaa8489 => 'add v9.4s,v4.4s,v10.4s',
    0x4ea28400 => 'add v0.4s,v0.4s,v2.4s',
    0x4ea38421 => 'add v1.4s,v1.4s,v3.4s',
    0x4e010c21 => 'dup v1.16b,w1',
    0x6e218c02 => 'cmeq v2.16b,v0.16b,v1.16b',
    0x6e30a842 => 'umaxv b2,v2.16b',
    0x0e013c44 => 'umov w4,v2.b[0]',
    0x4f01e401 => 'movi v1.16b,#32',
    0x4f01e443 => 'movi v3.16b,#34',
    0x4f03e7e3 => 'movi v3.16b,#127',
    0x4f02e784 => 'movi v4.16b,#92',
    0x6e203422 => 'cmhi v2.16b,v1.16b,v0.16b',
    0x6e238c05 => 'cmeq v5.16b,v0.16b,v3.16b',
    0x6e248c06 => 'cmeq v6.16b,v0.16b,v4.16b',
    0x4ea51c42 => 'orr v2.16b,v2.16b,v5.16b',
    0x4ea61c42 => 'orr v2.16b,v2.16b,v6.16b',
    0x6e218c00 => 'cmeq v0.16b,v0.16b,v1.16b',
    0x6e31a800 => 'uminv b0,v0.16b',
    0x0e013c04 => 'umov w4,v0.b[0]',
] as $word => $instruction) {
    $a->word($word);
    $lines[] = $instruction;
}

$zig = $argv[1] ?? getenv('HOME') . '/.local/opt/zig/zig';
$dir = __DIR__ . '/.oracle-' . bin2hex(random_bytes(6));
mkdir($dir, 0o700);
try {
    file_put_contents("$dir/test.s", ".text\n.arch armv8-a+crypto\n" . implode("\n", $lines) . "\n");
    $process = proc_open([$zig, 'cc', '-target', 'aarch64-linux-gnu', '-c', "$dir/test.s", '-o', "$dir/test.o"], [], $pipes);
    if (proc_close($process) !== 0) {
        throw new RuntimeException('Cannot assemble reference instructions. Pass the path to Zig.');
    }
    $elf = file_get_contents("$dir/test.o");
    $sections = unpack('P', $elf, 40)[1];
    $count = unpack('v', $elf, 60)[1];
    for ($i = 1; $i < $count; $i++) {
        $section = unpack('Vname/Vtype/Pflags/Paddr/Poffset/Psize', $elf, $sections + 64 * $i);
        if ($section['flags'] & 4) {
            $expected = substr($elf, $section['offset'], $section['size']);
            break;
        }
    }
    [$actual] = $a->link(0, 0);
    if ($actual !== $expected) {
        foreach ($lines as $i => $line) {
            $x = bin2hex(substr($actual, $i * 4, 4));
            $y = bin2hex(substr($expected, $i * 4, 4));
            if ($x !== $y) {
                echo "$line gave $x, expected $y\n";
            }
        }
        throw new RuntimeException('Different machine code.');
    }
    echo count($lines), " instructions agree with Zig\n";
} finally {
    foreach (glob("$dir/*") as $file) {
        unlink($file);
    }
    rmdir($dir);
}
