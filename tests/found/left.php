<?php

declare(strict_types=1);

// Says how many blocks of owned memory a program leaves behind: php tests/found/left.php <file.pep>

use Pep\Compiler;

require __DIR__ . '/../../src/autoload.php';

$program = (new Compiler((string) file_get_contents($argv[1]), basename($argv[1]), 1))->compile();
if (is_array($program)) {
    exit("{$program[0]->position->line}: {$program[0]->getMessage()}\n");
}
$file = '/dev/shm/peptest-stability-left-' . bin2hex(random_bytes(6));
file_put_contents($file, $program);
chmod($file, 0o700);
exec(escapeshellarg($file) . ' 2>&1 >/dev/null', $said);
unlink($file);
echo (int) strtok((string) end($said), ' '), " blocks left behind\n";
exit((int) end($said) === 0 ? 0 : 1);
