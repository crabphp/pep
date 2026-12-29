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
// Only what `pep run` makes: a program that runs on this machine may have joined shared numbers, whose file has another name.
$left = preg_grep('~^/dev/shm/pep-[0-9a-f]+$~', glob('/dev/shm/pep-*') ?: []) ?: [];
if ($left !== []) {
    sleep(2);
}
same('run leaves nothing behind', [], array_values(array_intersect($left, glob('/dev/shm/pep-*') ?: [])));
same('run a mistake', ['', "{$directory}/bad.pep:1:7  Pep has no `$` on variables.\nWrite: x\n", 1], execute([$pep, 'run', "{$directory}/bad.pep"]));
same('build', ['', '', 0], execute([$pep, 'build', "{$directory}/a.pep"]));
same('built program', ["7\n", '', 0], execute(["{$directory}/a"]));
same('build to a file without a name', ['', 2], [execute([$pep, 'build', "{$directory}/a.pep", '-o', ''])[0], execute([$pep, 'build', "{$directory}/a.pep", '-o', ''])[2]]);
same('build over the source', 1, execute([$pep, 'build', "{$directory}/a.pep", '-o', "{$directory}/a.pep"])[2]);
same('source is intact', 'print(1 + 2 * 3)', file_get_contents("{$directory}/a.pep"));
same('check --json', 'Pep has no `$` on variables.', json_decode(execute([$pep, 'check', '--json', "{$directory}/bad.pep"])[0], true)[0]['message'] ?? null);
same('missing file', ['', "Cannot read nothing.pep.\n", 1], execute([$pep, 'run', 'nothing.pep']));
// The same from `build`, which once looked at the name of the program first.
same('build a missing file', ['', "Cannot read {$directory}/nothing.\n", 1], execute([$pep, 'build', "{$directory}/nothing"]));
same('build a folder', ['', "Cannot read {$directory}.\n", 1], execute([$pep, 'build', $directory]));
// A folder that cannot be read may have tests that fail, so the others do not pass without it.
mkdir("{$directory}/unread/sub", 0o755, true);
file_put_contents("{$directory}/unread/good.pep", 'test "ok" { assert true }');
file_put_contents("{$directory}/unread/sub/fail.pep", 'test "fail" { assert false }');
chmod("{$directory}/unread/sub", 0);
same('tests in a folder that cannot be read', ['', "Cannot read {$directory}/unread/sub.\n", 1], execute([$pep, 'test', "{$directory}/unread"]));
chmod("{$directory}/unread/sub", 0o755);
// The mark that some editors put before the first byte is not seen, and no part of the program.
file_put_contents("{$directory}/marked.pep", "\xEF\xBB\xBFprint(1)\nprint(x)");
same('a file with a byte order mark', ['', "{$directory}/marked.pep:2:7  There is nothing called `x`.\n", 1], execute([$pep, 'run', "{$directory}/marked.pep"]));
same('full disk', 1, execute("{$directory}/a > /dev/full")[2]);


// A test that never ends is ended, and the others go on.
file_put_contents("{$directory}/never.pep", "test \"fine\" {\n    assert 1 == 1\n}\ntest \"never\" {\n    while true {}\n}\ntest \"after\" {\n    assert 2 == 2\n}\n");
putenv('PEP_TEST_SECONDS=1');
same('a test that never ends', ["ok      fine\nFAILED  never: it did not end within 1 seconds. PEP_TEST_SECONDS=600 gives it more\nok      after\n2 of 3 tests passed\n", 1], [execute([$pep, 'test', "{$directory}/never.pep"])[0], execute([$pep, 'test', "{$directory}/never.pep"])[2]]);
putenv('PEP_TEST_SECONDS=4294967297');
file_put_contents("{$directory}/slow.pep", "test \"slow\" {\n    time.sleep(2)\n}\n");
same('a limit that is more than Linux can count', ["ok      slow\n1 of 1 tests passed\n", 0], [execute([$pep, 'test', "{$directory}/slow.pep"])[0], execute([$pep, 'test', "{$directory}/slow.pep"])[2]]);
putenv('PEP_TEST_SECONDS');
