<?php

declare(strict_types=1);

// The command itself.

require __DIR__ . '/../support.php';

$pep = realpath(__DIR__ . '/../../bin/pep');
file_put_contents("{$directory}/a.pep", 'print(1 + 2 * 3)');
file_put_contents("{$directory}/bad.pep", 'print($x)');
same('run', ["7\n", '', 0], execute([$pep, 'run', "{$directory}/a.pep"]));
file_put_contents("{$directory}/stop.pep", "print(1)\nprint(1 / 0)");
same('run gives the exit status', ["1\n", "{$directory}/stop.pep:2:9  Division by zero.\n", 1], execute([$pep, 'run', "{$directory}/stop.pep"]));
file_put_contents("{$directory}/forever.pep", 'while true { print(1) }');
same('run ends with its reader', "1\n1\n", execute([ 'timeout', '10', 'sh', '-c', "{$pep} run {$directory}/forever.pep | head -2"])[0]);
same('run can be stopped', 124, execute("timeout 0.5 {$pep} run {$directory}/forever.pep > /dev/null")[2]);
// Stopped at any moment, also while it is starting.
foreach (range(4, 60, 4) as $milliseconds) {
    execute('timeout ' . $milliseconds / 1000 . " {$pep} run {$directory}/forever.pep > /dev/null");
}
// Another test run may have a program starting right now, but not the same one for two seconds.
$left = glob('/dev/shm/pep-*') ?: [];
if ($left !== []) {
    sleep(2);
}
same('run leaves nothing behind', [], array_values(array_intersect($left, glob('/dev/shm/pep-*') ?: [])));
same('run a mistake', ['', "{$directory}/bad.pep:1:7  Pep has no `$` on variables.\nWrite: x\n", 1], execute([$pep, 'run', "{$directory}/bad.pep"]));
same('build', ['', '', 0], execute([$pep, 'build', "{$directory}/a.pep"]));
same('built program', ["7\n", '', 0], execute(["{$directory}/a"]));
same('build over the source', 1, execute([$pep, 'build', "{$directory}/a.pep", '-o', "{$directory}/a.pep"])[2]);
same('source is intact', 'print(1 + 2 * 3)', file_get_contents("{$directory}/a.pep"));
same('check --json', 'Pep has no `$` on variables.', json_decode(execute([$pep, 'check', '--json', "{$directory}/bad.pep"])[0], true)[0]['message'] ?? null);
same('missing file', ['', "Cannot read nothing.pep.\n", 1], execute([$pep, 'run', 'nothing.pep']));
same('full disk', 1, execute("{$directory}/a > /dev/full")[2]);
