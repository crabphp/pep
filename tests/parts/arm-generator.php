<?php
declare(strict_types=1);
if (getenv('PEP_ARM_GENERATOR') !== '1') {
    echo "SKIPPED ARM generator checks (set PEP_ARM_GENERATOR=1)\n";
    exit(0);
}
$qemu = getenv('PEP_EMULATOR') ?: (getenv('HOME') . '/.local/opt/qemu/aarch64/usr/bin/qemu-aarch64-static');
if (!is_executable($qemu)) {
    echo "SKIPPED ARM generator checks (set PEP_EMULATOR)\n";
    exit(0);
}
$root = dirname(__DIR__);
$commands = [
    [PHP_BINARY, '-n', "$root/arm-linux.php"],
    [PHP_BINARY, '-n', "$root/arm-generator/addresses.php"],
    [PHP_BINARY, '-n', "$root/arm-generator/flags.php"],
    [PHP_BINARY, '-n', "$root/arm-generator/matrix.php"],
    [PHP_BINARY, '-n', "$root/arm-generator/far.php"],
    [PHP_BINARY, '-n', "$root/arm-generator/contract.php"],
    [PHP_BINARY, '-n', "$root/arm-generator/leaf.php"],
    [PHP_BINARY, '-n', "$root/arm-generator/irfuzz.php", '40', '40'],
];
$failed = 0;
foreach ($commands as $command) {
    $command = ['timeout', '180', 'taskset', '-c', '0-1', ...$command];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    $status = proc_close($process);
    echo $out;
    $failed += $status === 0 ? 0 : 1;
}
echo "$failed of " . count($commands) . "\n";
exit($failed === 0 ? 0 : 1);
