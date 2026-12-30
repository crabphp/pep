<?php

declare(strict_types=1);

// Check that every literal Linux call in the runtime and standard library has
// an ARM64 translation. Dynamic calls are checked by the compiler when their
// number is known at the point of generation.
require dirname(__DIR__) . '/src/autoload.php';

$files = [dirname(__DIR__) . '/src/runtime.pep', ...glob(dirname(__DIR__) . '/src/std/*.pep') ?: []];
$missing = [];
foreach ($files as $file) {
    $lines = file($file, FILE_IGNORE_NEW_LINES) ?: [];
    foreach ($lines as $line => $text) {
        if (preg_match_all('/@(syscall|call|file_call|file_kind)\(\s*(-?\d+)/', $text, $calls, PREG_SET_ORDER) === 0) {
            continue;
        }
        foreach ($calls as $call) {
            $number = (int) $call[2];
            if (!Pep\Arm64\Linux::known($number)) {
                $missing[] = sprintf('%s:%d @%s(%d)', $file, $line + 1, $call[1], $number);
            }
        }
    }
}
if ($missing !== []) {
    fwrite(STDERR, "ARM64 Linux calls without a translation\n" . implode("\n", $missing) . "\n");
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
echo count($files) . " source files checked, all literal ARM64 Linux calls translated\n";
