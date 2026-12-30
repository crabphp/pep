<?php

declare(strict_types=1);

// Several programs with one memory: shared.join. Each name here is one by chance, as they are the same for all programs of this user.

use Pep\Compiler;

require __DIR__ . '/../support.php';
require __DIR__ . '/../ports.php';

$name = 'peptest-' . bin2hex(random_bytes(6));
$path = '/dev/shm/pep-shared-' . posix_geteuid() . "-{$name}";
$folder = files(['hello.txt' => '']);

function build(string $name, string $source): string
{
    global $folder;
    $program = (new Compiler($source, "joined.pep"))->compile();
    if (is_array($program)) {
        same("shared.join: {$name} compiles", '', $program[0]->position->line . ': ' . $program[0]->getMessage());
        exit;
    }
    // One that runs cannot be written, only replaced.
    file_put_contents("{$folder}/{$name}.new", $program);
    chmod("{$folder}/{$name}.new", 0o700);
    rename("{$folder}/{$name}.new", "{$folder}/{$name}");

    return "{$folder}/{$name}";
}

/** @return array{resource, string} The process, and the file with what it prints. */
function begin(string $program, string ...$arguments): array
{
    global $folder;
    $output = "{$folder}/" . bin2hex(random_bytes(6));

    return [proc_open(['timeout', '20', $program, ...$arguments], [1 => ['file', $output, 'w'], 2 => ['file', $output, 'a']], $pipes), $output];
}

/** @param array{resource, string} $process */
function finished(array $process): string
{
    proc_close($process[0]);

    return (string) file_get_contents($process[1]);
}

function untilThere(string $path): void
{
    for ($i = 0; $i < 1000 && !file_exists($path); $i++) {
        usleep(5_000);
    }
}

// One waits, and the other one, which has no `shared.wait`, wakes it.
$waits = build('waits', <<<PEP
    shared.join("{$name}")
    let start = time.milliseconds()
    print("{shared.wait("a", 0, 15)} {shared.text("t") ?? "none"} {time.milliseconds() - start < 5000}")
    PEP);
$adds = build('adds', "shared.join(\"{$name}\")\nshared.put(\"t\", \"a text\", 60)\nprint(shared.add(\"a\", 1, 60))\n");
$one = begin($waits);
untilThere($path);
same('shared.join: nobody else can open it', '0600', sprintf('%04o', fileperms($path) & 0o7777));
usleep(200_000);
same('shared.join: a change from another program', ["1\n", '', 0], execute([$adds]));
same('shared.join: wakes who waits', "1 a text true\n", finished($one));
same('shared.join: the last one takes it away', false, file_exists($path));
same('shared.join: and the next one starts with nothing', "1\n", execute([$adds])[0]);

// What a program that was killed has left is nothing either, however it looks.
$sleeps = build('sleeps', "shared.reserve(2 * 1048576)\nshared.join(\"{$name}\")\nshared.add(\"a\", 7, 60)\ntime.sleep(60)\n");
[$killed] = begin($sleeps);
untilThere($path);
usleep(200_000);
same('shared.join: a size of its own', 2 * 1048576 + 4096, filesize($path));
same('shared.join: one that comes later takes the size that is there', "8\n", execute([$adds])[0]);
same('shared.join: that end leaves it to the other one', true, file_exists($path));
// `timeout` hands on a TERM, which ends the program where it is.
proc_terminate($killed);
proc_close($killed);
same('shared.join: after a kill the file is there', true, file_exists($path));
same('shared.join: but nothing in it', "1\n", execute([$adds])[0]);
file_put_contents($path, 'something else');
same('shared.join: nor from anybody else', "1\n", execute([$adds])[0]);
clearstatcache();
same('shared.join: and it is gone', false, file_exists($path));

// Many that begin and end at the same moment: all who are there at once have the same memory. Each ends only when it has seen all.
$meets = build('meets', <<<PEP
    shared.join("{$name}")
    let round = program.args()[0]
    let mut seen = shared.add(round, 1, 60)
    let start = time.milliseconds()
    while seen < 12 && time.milliseconds() - start < 10000 { seen = shared.wait(round, seen, 1) }
    print(seen)
    PEP);
$wrong = 0;
for ($round = 0; $round < 40; $round++) {
    $all = [];
    for ($i = 0; $i < 12; $i++) {
        $all[] = begin($meets, "{$round}");
    }
    $wrong += array_map(finished(...), $all) === array_fill(0, 12, "12\n") ? 0 : 1;
}
same('shared.join: 12 programs at once, 40 times', 0, $wrong);
clearstatcache();
same('shared.join: nothing is left of them', false, file_exists($path));

// Programs that come and go all the time, some killed, beside one that stays: it never loses what is there.
$comes = build('comes', "shared.join(\"{$name}\")\nif program.args()[0] == \"dies\" { while true { shared.add(\"dead\", 1, 600) } }\nshared.add(\"all\", 1, 600)\n");
$stays = build('stays', "shared.join(\"{$name}\")\nshared.add(\"all\", 100, 600)\nwhile shared.count(\"end\") == 0 { shared.wait(\"end\", 0, 15) }\nprint(shared.count(\"all\"))\n");
$one = begin($stays);
untilThere($path);
usleep(200_000);
for ($i = 0; $i < 40; $i++) {
    $dies = begin($comes, 'dies');
    $lives = [begin($comes, 'lives'), begin($comes, 'lives')];
    usleep(3_000 + $i * 300);
    proc_terminate($dies[0]);
    array_map(finished(...), [$dies, ...$lives]);
}
execute([build('ends', "shared.join(\"{$name}\")\nshared.add(\"end\", 1, 60)\n")]);
same('shared.join: programs that come and go', "180\n", finished($one));

// A server and its new version have the same memory, and a script beside them wakes a request.
$port = free_port();
$server = static fn(string $version): string => <<<PEP
    shared.join("{$name}")
    fn handle(request: http.Request): http.Response {
        if request.path == "/wait" { return http.text("{$version} {shared.wait("a", request.query.toInt() ?? 0, 15)}") }
        http.text("{$version} {shared.add("asked", 1, 600)}")
    }
    http.serve("127.0.0.1:{$port}", handle)?
    print("over")
    PEP;
$ask = static fn(string $path): string => (string) @file_get_contents("http://127.0.0.1:{$port}{$path}");
$output = "{$folder}/server.output";
$process = proc_open([build('server', $server('one'))], [1 => ['file', $output, 'w'], 2 => ['file', $output, 'a']], $pipes);
for ($i = 0; $i < 500 && $ask('/') === ''; $i++) {
    usleep(10_000);
}
$first = $ask('/');
build('server', $server('two'));
posix_kill(proc_get_status($process)['pid'], SIGUSR2);
for ($i = 0; $i < 500 && !str_starts_with($next = $ask('/'), 'two'); $i++) {
    usleep(10_000);
}
same('shared.join: a new version goes on with what is there', true, str_starts_with($first, 'one ') && (int) substr($next, 4) > (int) substr($first, 4));
$client = stream_socket_client("tcp://127.0.0.1:{$port}");
fwrite($client, "GET /wait?0 HTTP/1.1\r\nHost: a\r\nConnection: close\r\n\r\n");
usleep(200_000);
$start = microtime(true);
execute([$adds]);
$answer = (string) stream_get_contents($client);
same('shared.join: a script wakes a request', [true, true], [str_ends_with($answer, 'two 1'), microtime(true) - $start < 5]);
proc_terminate($process);
for ($i = 0; $i < 1000 && proc_get_status($process)['running']; $i++) {
    usleep(10_000);
}
proc_close($process);
clearstatcache();
same('shared.join: nothing is left of the server', [true, false], [str_contains((string) file_get_contents($output), "over\n"), file_exists($path)]);

// Another version of Pep, and a link that somebody has put there.
$one = begin($sleeps);
untilThere($path);
usleep(200_000);
$file = fopen($path, 'r+');
fwrite($file, 'another1');
fclose($file);
same('shared.join: a layout that it does not know', "1:1  The programs that have joined `{$name}` were built with another version of Pep. Build all of them with the same one, and stop those first.\n", preg_replace('/^.*?:(?=1:1)/', '', execute([$adds])[1]));
proc_terminate($one[0]);
proc_close($one[0]);
unlink($path);
// Whoever made the file was killed after giving it its size and before writing into it: it is nobody's, and is made anew.
file_put_contents($path, str_repeat("\0", 4096 + 65536));
chmod($path, 0o600);
// Another one waits at it meanwhile, as the second of two that start together does: so it is not alone at first.
// (A program of its own holds it: what this test opens, the program it starts would have too.)
$other = proc_open(['flock', '-s', $path, 'sleep', '0.4'], [], $pipes);
usleep(150_000);
$late = begin($adds);
proc_close($other);
same('shared.join: a file that was never filled', "1\n", finished($late));
@unlink($path);
file_put_contents("{$folder}/mine", 'mine');
symlink("{$folder}/mine", $path);
same('shared.join: a link', "1:1  `{$path}` belongs to another user of this machine, so shared.join does not use it. Give another name.\n", preg_replace('/^.*?:(?=1:1)/', '', execute([$adds])[1]));
same('shared.join: and what is behind it', 'mine', file_get_contents("{$folder}/mine"));
unlink($path);

foreach ([
    'shared.join("")' => 'The name for shared.join has 1 to 100 letters, digits, `-` and `_`, such as `shop`.',
    'shared.join("../a")' => 'The name for shared.join has 1 to 100 letters, digits, `-` and `_`, such as `shop`.',
    "shared.add(\"a\", 1, 9)\nshared.join(\"{$name}\")" => 'shared.join comes before anything else of `shared`, as what is in there would be gone. Only `shared.reserve` can stand before it.',
    "shared.join(\"{$name}\")\nshared.join(\"{$name}\")" => 'This program has joined a name already, and can have only one.',
    "shared.join(\"{$name}\")\nshared.reserve(1048576)" => 'shared.reserve comes before anything else of `shared`, as it starts with nothing in it.',
] as $source => $message) {
    $line = substr_count($source, "\n") + 1;
    same("shared: {$source}", ['', "test.pep:{$line}:1  {$message}\n", 1], program($source));
}
@unlink($path);

// A test has a memory of its own under every name, with the scripts that it starts, and never meets a program that runs.
$one = begin($sleeps);
untilThere($path);
$project = files([
    'adds.pep' => "shared.join(\"{$name}\")\nprint(shared.add(\"a\", 1, 60))\n",
    'test.pep' => <<<PEP
        test "with scripts" {
            shared.join("{$name}")
            assert shared.add("a", 1, 60) == 1
            let other = test.start("adds.pep")
            assert shared.wait("a", 1, 10) == 2
            assert test.wait(other).output == "2\\n"
            test.forward(61)
            assert test.run([], "", [], "adds.pep").output == "1\\n"
        }
        test "with a server" {
            shared.join("{$name}")
            let server = http.start(fn(_) { http.text("{shared.wait("b", 0, 10)}") })
            async.start(fn() {
                time.sleep(0.1)
                shared.add("b", 1, 60)
            })
            assert http.get(server.address)?.body == "1"
        }
        test "another name" {
            shared.join("other")
            shared.add("a", 1, 60)
            assert test.run([], "", [], "adds.pep").output == "1\\n"
            assert shared.count("a") == 1
        }
        PEP,
]);
same('shared.join: in tests', ["ok      with scripts\nok      with a server\nok      another name\n3 of 3 tests passed\n", 0], (static fn(array $all): array => [$all[0], $all[2]])(execute([(string) realpath(__DIR__ . '/../../bin/pep'), 'test', "{$project}/test.pep"])));
proc_terminate($one[0]);
proc_close($one[0]);
@unlink($path);
