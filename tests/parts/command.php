<?php

declare(strict_types=1);

// The command itself.

require __DIR__ . '/../support.php';

$ceb = realpath(__DIR__ . '/../../bin/ceb');
file_put_contents("{$directory}/a.ceb", 'print(1 + 2 * 3)');
file_put_contents("{$directory}/bad.ceb", 'print($x)');
same('run', ["7\n", '', 0], execute([$ceb, 'run', "{$directory}/a.ceb"]));
file_put_contents("{$directory}/stop.ceb", "print(1)\nprint(1 / 0)");
same('run gives the exit status', ["1\n", "{$directory}/stop.ceb:2:9  Division by zero.\n", 1], execute([$ceb, 'run', "{$directory}/stop.ceb"]));
file_put_contents("{$directory}/forever.ceb", 'while true { print(1) }');
same('run ends with its reader', "1\n1\n", execute([ 'timeout', '10', 'sh', '-c', "{$ceb} run {$directory}/forever.ceb | head -2"])[0]);
same('run can be stopped', 124, execute("timeout 0.5 {$ceb} run {$directory}/forever.ceb > /dev/null")[2]);
// Stopped at any moment, also while it is starting.
foreach (range(4, 60, 4) as $milliseconds) {
    execute('timeout ' . $milliseconds / 1000 . " {$ceb} run {$directory}/forever.ceb > /dev/null");
}
// Another test run may have a program starting right now, but not the same one for two seconds.
$left = glob('/dev/shm/ceb-*') ?: [];
if ($left !== []) {
    sleep(2);
}
same('run leaves nothing behind', [], array_values(array_intersect($left, glob('/dev/shm/ceb-*') ?: [])));
same('run a mistake', ['', "{$directory}/bad.ceb:1:7  Ceb has no `$` on variables.\nWrite: x\n", 1], execute([$ceb, 'run', "{$directory}/bad.ceb"]));
same('build', ['', '', 0], execute([$ceb, 'build', "{$directory}/a.ceb"]));
same('built program', ["7\n", '', 0], execute(["{$directory}/a"]));
same('build over the source', 1, execute([$ceb, 'build', "{$directory}/a.ceb", '-o', "{$directory}/a.ceb"])[2]);
same('source is intact', 'print(1 + 2 * 3)', file_get_contents("{$directory}/a.ceb"));
same('check --json', 'Ceb has no `$` on variables.', json_decode(execute([$ceb, 'check', '--json', "{$directory}/bad.ceb"])[0], true)[0]['message'] ?? null);
same('missing file', ['', "Cannot read nothing.ceb.\n", 1], execute([$ceb, 'run', 'nothing.ceb']));
same('full disk', 1, execute("{$directory}/a > /dev/full")[2]);
