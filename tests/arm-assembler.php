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
$forms = [
    'aese' => 'aese v%d.16b,v4.16b',
    'aesmc' => 'aesmc v%d.16b,v%d.16b',
    'eor' => 'eor v%d.16b,v%d.16b,v4.16b',
    'rev32' => 'rev32 v%d.16b,v%d.16b',
    'add4s' => 'add v9.4s,v%d.4s,v10.4s',
    'sha256su0' => 'sha256su0 v%d.4s,v%d.4s',
    'sha256su1' => 'sha256su1 v%d.4s,v%d.4s,v%d.4s',
    'left' => 'fmov d0,x%d',
    'right' => 'fmov d1,x%d',
    'result' => 'fmov x%d,d0',
    'ccmp' => 'ccmp xzr,x%d,#0,eq',
    'msub' => 'msub x%d,x2,x%d,x%d',
    'sign' => 'cmp x2,x%d,asr #63',
];
foreach (Assembler::SPECIAL as $name => $fields) {
    foreach ([[0, 30, 15], [30, 1, 0]] as $registers) {
        $arguments = array_slice($registers, 0, count($fields) - 1);
        $a->special($name, ...$arguments);
        $lines[] = sprintf($forms[$name], ...$arguments);
    }
}
foreach (Assembler::FIXED as $instruction => $_) {
    $a->fixed($instruction);
    $lines[] = $instruction;
}
foreach ([-4095, 0, 4095] as $n) {
    $a->add(29, 30, $n, true);
    $lines[] = ($n < 0 ? 'subs' : 'adds') . ' x29,x30,#' . abs($n);
}
$a->memory('ldr', 24, 31, 32768);
$lines[] = 'movz x16,#32768';
$lines[] = 'add x17,sp,x16,uxtx';
$lines[] = 'ldr x24,[x17]';
$a->memory('strb', 30, 31, -257);
$lines[] = 'sub x17,sp,#257';
$lines[] = 'strb w30,[x17]';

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
