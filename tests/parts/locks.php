<?php

declare(strict_types=1);

// file.lock and file.unlock.

require __DIR__ . '/../support.php';

$pep = (string) realpath(__DIR__ . '/../../bin/pep');
$folder = files(['count.pep' => <<<'PEP'
    // Reads, changes and writes a file again and again, as commands do that know nothing of each other.
    let args = program.args()
    for i in 0..args[1].toInt() ?? 0 {
        file.lock(args[0])?
        let mut count = 0
        if file.exists(args[0]) { count = file.read(args[0])?.toInt() ?? -1000000 }
        if i % 2 == 0 {
            file.write(args[0], "{count + 1}")?
        } else {
            file.write(args[0] + ".new", "{count + 1}")?
            file.rename(args[0] + ".new", args[0])?
        }
        // The last one is given back by the end of the program.
        if i + 1 != (args[1].toInt() ?? 0) { file.unlock(args[0]) }
    }
    if args.len > 2 { print(1 / (args.len - 3)) }
    PEP, 'hold.pep' => "file.lock(program.args()[0])?\nprogram.warn(\"has it\")\nwhile true { }"]);
foreach (['count', 'hold'] as $name) {
    same("builds {$name}", ['', '', 0], execute([$pep, 'build', "{$folder}/{$name}.pep"]));
}
$start = static fn(array $command): mixed => proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

$processes = [];
for ($i = 0; $i < 8; $i++) {
    $processes[] = $start(["{$folder}/count", "{$folder}/number", '100']);
}
array_map(proc_close(...), $processes);
same('nothing is lost in one run each', '800', file_get_contents("{$folder}/number"));
$processes = [];
for ($i = 0; $i < 60; $i++) {
    // Every second one ends with a mistake while it has the lock.
    $processes[] = $start(["{$folder}/count", "{$folder}/runs", '1', ...$i % 2 === 0 ? ['x'] : []]);
}
array_map(proc_close(...), $processes);
same('nor in many runs', '60', file_get_contents("{$folder}/runs"));

// It is held until its process is gone, and then the next one has it, however that ended.
$holder = proc_open(["{$folder}/hold", "{$folder}/killed"], [2 => ['pipe', 'w']], $pipes);
fgets($pipes[2]);
same('others wait', 124, execute(['timeout', '0.3', "{$folder}/count", "{$folder}/killed", '1'])[2]);
same('and not for another file', 0, execute(['timeout', '5', "{$folder}/count", "{$folder}/free", '1'])[2]);
proc_terminate($holder, SIGKILL);
same('until it is killed', 0, execute(['timeout', '5', "{$folder}/count", "{$folder}/killed", '1'])[2]);
proc_close($holder);

modes('one after the other', strtr(<<<'PEP'
    for i in 0..300 {
        file.lock("DIR/a")?
        file.lock("DIR/b")?
        file.unlock("DIR/a")
        file.unlock("DIR/b")
    }
    file.unlock("DIR/a")
    file.unlock("DIR/never")
    print("{file.exists("DIR/a")} {file.exists("DIR/a.lock")}")
    file.lock("DIR/no/a") catch { file.Problem { path, problem } -> print(path.slice(-10) + ": " + problem) }
    PEP, ['DIR' => $directory]), "false true\n/no/a.lock: there is no such file\n");
modes('a lock whose file somebody removed', strtr(<<<'PEP'
    let before = (file.list("/proc/self/fd")?).len
    for i in 0..300 {
        file.lock("DIR/gone")?
        file.delete("DIR/gone.lock")?
        file.unlock("DIR/gone")
    }
    file.lock("DIR/gone")?
    file.lock("DIR/other")?
    file.delete("DIR/gone.lock")?
    file.unlock("DIR/gone")
    file.unlock("DIR/other")
    file.lock("DIR/other")?
    print((file.list("/proc/self/fd")?).len - before)
    PEP, ['DIR' => $directory]), "1\n");
// The lock table knows a lock by its name too, and that is not the same number for every name before the first map.
same('giving back one that was never taken leaves the others', ['', "test.pep:3:1  This program has the lock on `{$directory}/early` already, and would wait for itself. Give it back with `file.unlock` first.\n", 1], program("file.lock(\"{$directory}/early\")?\nfile.unlock(\"{$directory}/never\")\nfile.lock(\"{$directory}/early\")?"));
modes('a lock from before the first map, whose file somebody removed', strtr(<<<'PEP'
    let before = (file.list("/proc/self/fd")?).len
    file.lock("DIR/first")?
    let mut seen: map<string, int> = []
    seen["a{before}"] = 1
    file.delete("DIR/first.lock")?
    file.unlock("DIR/first")
    print("{seen.len} {(file.list("/proc/self/fd")?).len - before}")
    PEP, ['DIR' => $directory]), "1 0\n");
same('twice', ['', "test.pep:2:1  This program has the lock on `{$directory}/./a` already, and would wait for itself. Give it back with `file.unlock` first.\n", 1], program("file.lock(\"{$directory}/a\")?\nfile.lock(\"{$directory}/./a\")?"));
