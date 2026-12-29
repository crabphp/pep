<?php

declare(strict_types=1);

// One call of Linux after another fails under file.replace, file.read and file.lock: tests/faults.py says what must hold then.
// It needs python3 and the right to trace its own child, which a machine may not give.

require __DIR__ . '/../support.php';

$python = trim((string) shell_exec('command -v python3'));
if ($python === '') {
    echo "faults: no python3 here, nothing was tried\n";
} else {
    [$output, $errors, $status] = execute([$python, (string) realpath(__DIR__ . '/../faults.py')]);
    $isRefused = str_contains($errors, 'Operation not permitted');
    $isRefused ? print("faults: this machine lets no program trace another, nothing was tried\n")
        : same('every call that fails leaves the file, its mode and its link as they were', ['all positions passed', '', 0], [trim(substr($output, (int) strrpos(rtrim($output), "\n"))), $errors, $status]);
}
