<?php

declare(strict_types=1);

// Check that every literal Linux call in the runtime and standard library has
// an ARM64 translation. Dynamic calls are checked by the compiler when their
// number is known at the point of generation.
require dirname(__DIR__) . '/src/autoload.php';

$files = [dirname(__DIR__) . '/src/runtime.pep', ...glob(dirname(__DIR__) . '/src/std/*.pep') ?: []];
$missing = [];
$expected = [];
foreach ($files as $file) {
    $lines = file($file, FILE_IGNORE_NEW_LINES) ?: [];
    foreach ($lines as $line => $text) {
        if (preg_match_all('/@(syscall|call|file_call|file_kind)\(\s*(-?\d+)/', $text, $calls, PREG_SET_ORDER) === 0) {
            continue;
        }
        foreach ($calls as $call) {
            $number = (int) $call[2];
            if (in_array($number, Pep\Arm64\Linux::MISSING[basename($file)] ?? [], true)) {
                $expected[basename($file)][$number] = true;
            } elseif (!Pep\Arm64\Linux::known($number)) {
                $missing[] = sprintf('%s:%d @%s(%d)', $file, $line + 1, $call[1], $number);
            }
        }
    }
}
// An address of an arena written out as a number is right for x86-64 only: the name (PROGRAM, SCRATCH) is right for both.
// `http.stream` in a script stopped on every ARM machine for one such number (review of the ARM follow-up).
foreach ($files as $file) {
    foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line => $text) {
        if (preg_match('/\b(?:1759218604\d{4}|3518437208\d{4})\b/', $text, $found) === 1) {
            $missing[] = sprintf('%s:%d the address %s is written out; use PROGRAM or SCRATCH', $file, $line + 1, $found[0]);
        }
    }
}
if ($missing !== []) {
    fwrite(STDERR, "ARM64 Linux calls without a translation\n" . implode("\n", $missing) . "\n");
    exit(1);
}
for ($combination = 0; $combination < 16; $combination++) {
    $flags = (($combination & 1) ? 0x4000 : 0) | (($combination & 2) ? 0x8000 : 0)
        | (($combination & 4) ? 0x10000 : 0) | (($combination & 8) ? 0x20000 : 0);
    $wanted = $flags & ~0x3c000;
    if ($flags & 0x4000) $wanted |= 0x10000;
    if ($flags & 0x10000) $wanted |= 0x4000;
    if ($flags & 0x20000) $wanted |= 0x8000;
    if (Pep\Arm64\Linux::translateOpenFlags($flags) !== $wanted) {
        $missing[] = sprintf('open flags %#x', $flags);
    }
}
if ($missing !== []) {
    fwrite(STDERR, "ARM64 open flag translation failed\n" . implode("\n", $missing) . "\n");
    exit(1);
}
// The ARM crypto entry points are selected by these names. Keep a renamed or
// inlined routine from silently disabling the accelerated AES and SHA paths.
$cipher = file_get_contents(dirname(__DIR__) . '/src/std/cipher.pep') ?: '';
foreach (['@quick_sha256', '@aes_blocks', '@aes_slice', '@aes_keys', '@times_bits'] as $name) {
    if (!preg_match('/^fn ' . preg_quote($name, '/') . '\\b/m', $cipher)) {
        $missing[] = 'src/std/cipher.pep: missing ' . $name;
    }
}
if ($missing !== []) {
    fwrite(STDERR, "ARM64 fast-path names missing\n" . implode("\n", $missing) . "\n");
    exit(1);
}
foreach (Pep\Arm64\Linux::MISSING as $file => $numbers) {
    $seen = array_keys($expected[$file] ?? []);
    sort($seen);
    if ($seen !== $numbers || array_filter($numbers, Pep\Arm64\Linux::known(...)) !== []) {
        fwrite(STDERR, "Arm64\\Linux::MISSING is not what {$file} calls: " . implode(', ', $seen) . "\n");
        exit(1);
    }
    echo "{$file} is not for ARM yet, for want of the calls " . implode(', ', $numbers) . "\n";
}
echo count($files) . " source files checked, all other literal ARM64 Linux calls translated\n";
