<?php

declare(strict_types=1);

// program.run, against PHP's proc_open.

require __DIR__ . '/../support.php';

$pep = (string) realpath(__DIR__ . '/../../bin/pep');
$build = static function (string $source) use ($pep): string {
    $folder = files(['a.pep' => $source]);
    same('builds', ['', '', 0], execute([$pep, 'build', "{$folder}/a.pep"]));

    return "{$folder}/a";
};
/** The processes that have this word in their arguments, but for those that are over. */
$with = static fn(string $word): array => array_values(array_filter(glob('/proc/[0-9]*/cmdline') ?: [], static fn(string $file): bool => str_contains((string) @file_get_contents($file), $word)));
$isGone = static function (string $word) use ($with): bool {
    for ($tries = 0; $tries < 300 && $with($word) !== []; $tries++) {
        usleep(10_000);
    }

    return $with($word) === [];
};

// Any arguments and any bytes, in both directions.
$program = $build(<<<'PEP'
    let args = program.args()
    let result = program.run(args[0], args.slice(1), program.input()) catch {
        program.Problem { command, problem } -> {
            print("{command}: {problem}")
            program.exit(99)
        }
    }
    program.warn("{result.output.len} {crypto.sha256(result.output)} {result.errors.len} {crypto.sha256(result.errors)}")
    program.exit(result.status)
    PEP);
$bytes = implode(array_map(static fn(): string => chr(mt_rand(0, 255)), range(1, 5000)));
$large = str_repeat($bytes, 1000);
$show = 'for a in "$@"; do printf "<%s>" "$a"; done; echo "$#" >&2';
foreach ([
    'odd arguments' => [['sh', '-c', $show, 'sh', '', ' ', 'a b', '*', '$HOME', '`id`', '"', "'", "a\nb", '\\', '-n', "\xFF\xFE", 'é', '; exit 5', str_repeat('x', 100_000)], ''],
    'random arguments' => [['sh', '-c', $show, 'sh', ...array_map(static fn(): string => str_replace("\0", '', substr($bytes, mt_rand(0, 4000), mt_rand(0, 60))), range(1, 50))], ''],
    'large in both directions' => [['cat'], $large],
    'much before it reads' => [['sh', '-c', 'head -c 3000000 /dev/zero; head -c 2000000 /dev/zero >&2; cat; cat >&2; exit 4'], $large],
    'that reads nothing' => [['true'], $large],
    'that reads a little' => [['head', '-c', '7'], $large],
    'that closes everything first' => [['sh', '-c', 'exec <&- >&- 2>&-; sleep 0.1; exit 6'], $large],
    'ended by a signal' => [['sh', '-c', 'echo a; kill -TERM $$'], ''],
    'with a folder in its name' => [['/bin/sh', '-c', 'exit 200'], ''],
] as $name => [$command, $input]) {
    // Files, as PHP would have to do itself what is tested here.
    file_put_contents("{$directory}/in", $input);
    $process = proc_open($command, [['file', "{$directory}/in", 'r'], ['file', "{$directory}/out", 'w'], ['file', "{$directory}/err", 'w']], $pipes);
    while (($about = proc_get_status($process))['running']) {
        usleep(1000);
    }
    $status = $about['signaled'] ? 128 + $about['termsig'] : $about['exitcode'];
    [$out, $err] = [(string) file_get_contents("{$directory}/out"), (string) file_get_contents("{$directory}/err")];
    $expected = strlen($out) . ' ' . hash('sha256', $out) . ' ' . strlen($err) . ' ' . hash('sha256', $err) . "\n";
    same("a program {$name}", ['', $expected, $status], execute(['timeout', '20', $program, ...$command], $input));
}

// What cannot be started.
$folder = files(['plain' => 'no program', 'script' => "echo hello\n", 'one/tool' => "#!/bin/sh\necho one", 'two/tool' => "#!/bin/sh\necho two"]);
chmod("{$folder}/script", 0o700);
chmod("{$folder}/two/tool", 0o700);
foreach ([
    'nothing-of-this-name' => 'there is no such program',
    '' => 'there is no such program',
    "{$folder}/none" => 'there is no such program',
    "{$folder}/plain" => 'this program may not run it',
    $folder => 'this program may not run it',
    "{$folder}/script" => 'it is nothing that Linux can run. A script needs a first line such as `#!/bin/sh`',
] as $command => $problem) {
    same("run {$command}", ["{$command}: {$problem}\n", '', 99], execute([$program, $command], ""));
}
$tool = $build('print(program.run("tool")?.output + (program.env("PATH") ?? "no PATH"))');
same('the first in PATH that can run', ["two\n{$folder}/one:{$folder}/two", 0], [rtrim(execute(['env', "PATH={$folder}/one:{$folder}/two", $tool])[0]), 0]);
// Never the folder where it runs, which an empty one in PATH means elsewhere.
same('not from here', 1, execute(['sh', '-c', 'cd "$0" && PATH=:/nowhere: exec "$1"', "{$folder}/two", $tool])[2]);
same('without a PATH', 0, execute(['env', '-u', 'PATH', $build('print(program.run("true")?.status)')])[2]);

// The environment, the limit, and what cannot be asked for.
putenv('PEP_RUN=outside');
putenv('PEP_OTHER=other');
same('environment', ["outside other -\ninside other new=1\n", '', 0], program(<<<'PEP'
    let show = ["-c", 'echo $PEP_RUN $PEP_OTHER ${PEP_NEW--}']
    print(program.run("sh", show)?.output.trim())
    print(program.run("sh", show, "", ["PEP_RUN": "inside", "PEP_NEW": "new=1"])?.output.trim())
    PEP));
// The same for all that opens a file, a socket or a place in memory and takes scratch memory before its task knows of it: who has too little left hears so before.
mkdir("{$directory}/held");
file_put_contents("{$directory}/held/a.txt", 'hello');
symlink('a.txt', "{$directory}/held/link");
same('no memory while something is open', ["file.open: files 0, maps 0, mistakes true true\nfile.lock: files 0, maps 0, mistakes true true\nfile.create: files 0, maps 0, mistakes true true\nfile.replace: files 0, maps 0, mistakes true false\nhttp.file: files 0, maps 0, mistakes true false\nhttp.open: files 0, maps 0, mistakes true false\nhttp.file with a long header: files 0, maps 0, mistakes true true\na.txt a.txt.lock link made.txt\nservers: maps true\n", '', 0], program(str_replace('FOLDER', "{$directory}/held", <<<'PEP'
    fn open(): int { (file.list("/proc/self/fd") catch { _ -> [] }).len }
    fn maps(): int { (file.read("/proc/self/maps") catch { _ -> "" }).lines().len }
    fn sweep(name: string, work: fn(): int, scale: int = 150, room: int = 300000) {
        let before = [open(), maps()]
        let mut mistakes = 0
        for step in 0..120 {
            let attempt = async.attempt(fn() {
                let pad = "b".repeat(room - step * scale)
                work() + pad.len
            })
            match attempt {
                Mistake -> mistakes += 1
                Done -> {}
            }
        }
        print("{name}: files {open() - before[0]}, maps {maps() - before[1]}, mistakes {mistakes > 0} {mistakes < 120}")
    }
    let warm = async.attempt(fn() { 1 })
    match warm {
        Mistake -> print("warm")
        Done -> {}
    }
    let all = async.start(fn() {
        let base = "a".repeat(268369920 - 300000)
        sweep("file.open", fn() {
            let reader = file.open("FOLDER/a.txt") catch { _ -> return 0 }
            file.close(reader)
            1
        })
        sweep("file.lock", fn() {
            file.lock("FOLDER/a.txt") catch { _ -> return 0 }
            file.unlock("FOLDER/a.txt")
            1
        })
        sweep("file.create", fn() {
            let writer = file.create("FOLDER/made.txt") catch { _ -> return 0 }
            file.finish(writer) catch { _ -> return 0 }
            1
        })
        sweep("file.replace", fn() {
            file.replace("FOLDER/link", "hello") catch { _ -> return 0 }
            1
        })
        sweep("http.file", fn() { (http.file("FOLDER/a.txt") catch { _ -> http.text("") }).status })
        sweep("http.open", fn() { (http.open(http.Call { url: "http://127.0.0.1:1/", seconds: 1 }) catch { _ -> http.text("") }).status })
        base.len
    })
    async.wait(all)
    // A header of 20,000 bytes, which takes more than the little that is asked for before a file is opened.
    let more = async.start(fn() {
        let base = "a".repeat(268369920 - 3000000)
        sweep("http.file with a long header", fn() { (http.file("FOLDER/a.txt", ["X-" + "a".repeat(20000): "1"]) catch { _ -> http.text("") }).status }, 25000, 3000000)
        base.len
    })
    async.wait(more)
    print((file.list("FOLDER") catch { _ -> [] }).sorted().join(" "))
    let m = maps()
    for i in 0..20 { http.stop(http.start(fn(r) { http.text("ok") })) }
    print("servers: maps {maps() - m < 3}")
    PEP)));
// With memory for almost nothing left: no step between the first pipe and the end may be the one that runs out, as the pipes, the two places for what is
// printed and the new process itself would stay. That process once went on as a second copy of this program.
same('no memory in the middle of it', ["0 0 true true\n", '', 0], program(<<<'PEP'
    fn large(): int {
        let text = file.read("/proc/self/maps") catch { _ -> "" }
        let mut all = 0
        for line in text.lines() {
            let dash = line.indexOf("-") ?? -1
            let space = line.indexOf(" ") ?? -1
            if dash > 0 && space > dash {
                let a = line.slice(0, dash).toInt(16) ?? 0
                let b = line.slice(dash + 1, space).toInt(16) ?? 0
                if b - a >= 100000000 && !line.contains("/") { all += (b - a) / 1048576 }
            }
        }
        all
    }
    fn open(): int { (file.list("/proc/self/fd") catch { _ -> [] }).len }
    let warm = async.attempt(fn() { (program.run("/bin/true", [], "", [], 104857600, 0) catch { _ -> program.Result { status: 0, output: "", errors: "" } }).status })
    match warm {
        Mistake -> print("warm")
        Done -> {}
    }
    let before = [large(), open()]
    let mut mistakes = 0
    for left in 0..12 {
        let attempt = async.attempt(fn() {
            let pad = "a".repeat(268369920 - 100 - left * 2000)
            let r = program.run("/bin/true", [], "", [], 104857600, 0) catch { _ -> program.Result { status: 0, output: "", errors: "" } }
            pad.len + r.status
        })
        match attempt {
            Mistake -> mistakes += 1
            Done -> {}
        }
    }
    print("{large() - before[0]} {open() - before[1]} {mistakes > 0} {mistakes < 12}")
    PEP));
// What is thrown away is not copied first, into memory that may not have the room.
same('too much, with little memory left', ["it printed more than 10000000 bytes, and was stopped 260000000\n", '', 0], program(<<<'PEP'
    let pad = "a".repeat(260000000)
    let said = (program.run("head", ["-c", "20000000", "/dev/zero"], "", [], 10000000) catch { program.Problem { problem } -> program.Result { status: -1, output: problem, errors: "" } }).output
    print("{said} {pad.len}")
    PEP));
same('limit', ["1000\nit printed more than 999 bytes, and was stopped\nit printed more than 5 bytes, and was stopped\n0\n", '', 0], program(<<<'PEP'
    fn run(limit: int, command: string): string {
        "{(program.run("sh", ["-c", command], "", [], limit) catch { program.Problem { problem } -> return problem }).output.len}"
    }
    print(run(1000, "head -c 1000 /dev/zero"))
    print(run(999, "head -c 1000 /dev/zero"))
    print(run(5, "exec yes >&2"))
    print(run(0, "true"))
    PEP));
foreach ([
    'program.run("true", [], "", [], -1)?' => 'The limit of `program.run` can be 0 to 1073741824 bytes, which is 1 GB. This one is -1.',
    'program.run("true", ["a" + [0].fromBytes()])?' => 'program.Problem { command: true, problem: there is a byte 0 in its name or an argument, where Linux would end it }',
    'program.run("true", [], "", ["a=b": "c"])?' => 'program.Problem { command: true, problem: a variable of `env` has a byte 0 in it, or a name that is empty or has a `=` }',
] as $source => $message) {
    [$output, $errors, $status] = program($source);
    same($source, ['', "  {$message}\n", 1], [$output, preg_replace('/^test\.pep:1:\d+/', '', $errors), $status]);
}

// Started without 0, 1 and 2, whose numbers its pipes get then.
same('without standard streams', 7, execute(['sh', '-c', 'exec "$@" <&- >&- 2>&-', 'sh', $build('program.exit(program.run("sh", ["-c", "read a; echo $a; echo e >&2; exit 7"], "in\n")?.status + (program.run("cat", [], "abc")?.output.len - 3))')])[2]);

// Many times: nothing stays open and memory does not grow.
modes('many', "let before = file.list(\"/proc/self/fd\")?.len\nlet mut kept = \"\"\nfor i in 0..200 { kept = program.run(\"echo\", [\"{i}\"])?.output }\nlet gone = program.run(\"nothing-of-this-name\") catch { _ -> program.Result { status: 0, output: \"\", errors: \"\" } }\nprint(\"{kept.trim()} {file.list(\"/proc/self/fd\")?.len == before}\")", "199 true\n");

// What was printed is there while the program waits, and not only at its end.
foreach (['time.sleep(5.0)', 'program.run("sleep", ["5"])?'] as $wait) {
    $process = proc_open([$build("print(\"before\")\n{$wait}")], [1 => ['pipe', 'w']], $pipes);
    [$read, $none] = [[$pipes[1]], null];
    same("printed before {$wait}", 1, stream_select($read, $none, $none, 3));
    same("all of it before {$wait}", "before\n", fgets($pipes[1]));
    proc_terminate($process);
    proc_close($process);
}

// It ends with the program that started it.
foreach (['TERM', 'KILL', 'INT'] as $signal) {
    $word = 'pep' . bin2hex(random_bytes(8));
    $process = proc_open([$build('program.run("sh", ["-c", "echo > $1; while :; do sleep 0.05; done", program.args()[0], program.args()[1]])?'), $word, "{$directory}/{$word}"], [], $pipes);
    for ($tries = 0; $tries < 500 && !file_exists("{$directory}/{$word}"); $tries++) {
        usleep(10_000);
    }
    same("runs before {$signal}", 2, count($with($word)));
    proc_terminate($process, constant("SIG{$signal}"));
    proc_close($process);
    same("nothing is left after {$signal}", true, $isGone($word));
}

// In a server others go on meanwhile: one worker, which would need 10 times as long for one after the other.
$folder = files(['a.pep' => <<<'PEP'
    fn handle(request: http.Request): http.Response {
        if request.path == "/quick" { return http.text("quick") }
        if request.path == "/silent" {
            let result = program.run("sh", ["-c", "exec <&- >&- 2>&-; sleep 1; exit 5"]) catch { program.Problem { problem } -> return http.text(problem) }
            return http.text("{result.status}")
        }
        let result = program.run("sh", ["-c", "sleep 0.5; tr a b"], request.body) catch { program.Problem { problem } -> return http.text(problem) }
        http.text("{result.status} {result.output == "b".repeat(request.body.len)}")
    }
    test "others go on" {
        let server = http.start(handle, http.Settings { bodyLimit: 5000000 })
        let start = time.milliseconds()
        let all = program.run(program.env("PHP") ?? "php", ["-n", program.args()[0], server.address])?
        assert all.errors == ""
        assert all.output == "quick" + "0 true".repeat(10)
        assert time.milliseconds() - start < 4000
        assert http.get(server.address + "/quick")?.body == "quick"
    }
    // One that has closed its streams and goes on.
    test "others go on after the last output" {
        let server = http.start(handle)
        let all = program.run(program.env("PHP") ?? "php", ["-n", program.args()[1], server.address])?
        assert all.errors == ""
        assert all.output == "quick at once, 5"
    }
    // More than a request has room for. What was read is not kept.
    test "too much for a request" {
        let server = http.start(fn(request) { http.text("{(program.run("head", ["-c", "300000000", "/dev/zero"], "", [], 400000000) catch { _ -> program.Result { status: 1, output: "", errors: "" } }).status}") })
        for i in 0..2 { assert http.get(server.address)?.status == 500 }
        let used = file.read("/proc/{server.processes[0]}/status")?.lines().find(fn(line) { line.startsWith("VmRSS:") }) ?? ""
        assert (used.replace("VmRSS:", "").replace("kB", "").trim().toInt() ?? 1000000) < 100000
    }
    PEP, 'silent.php' => <<<'PHP'
    <?php
    $stream = stream_socket_client('tcp://' . substr($argv[1], 7));
    fwrite($stream, "GET /silent HTTP/1.1\r\nHost: a\r\nConnection: close\r\n\r\n");
    usleep(300_000);
    $start = hrtime(true);
    echo file_get_contents("{$argv[1]}/quick"), hrtime(true) - $start < 300_000_000 ? ' at once, ' : ' late, ';
    echo explode("\r\n\r\n", stream_get_contents($stream))[1];
    PHP, 'ask.php' => <<<'PHP'
    <?php
    $body = str_repeat('a', 1_000_000);
    $streams = [];
    for ($i = 0; $i < 10; $i++) {
        $streams[$i] = stream_socket_client('tcp://' . substr($argv[1], 7));
        fwrite($streams[$i], "POST /slow HTTP/1.1\r\nHost: a\r\nConnection: close\r\nContent-Length: 1000000\r\n\r\n{$body}");
    }
    echo file_get_contents("{$argv[1]}/quick");
    foreach ($streams as $stream) {
        echo explode("\r\n\r\n", stream_get_contents($stream))[1];
    }
    PHP]);
putenv('PHP=' . PHP_BINARY);
same('in a server', ["ok      others go on\nok      others go on after the last output\nok      too much for a request\n3 of 3 tests passed\n", '', 0], execute(['timeout', '30', $pep, 'test', "{$folder}/a.pep", "{$folder}/ask.php", "{$folder}/silent.php"]));

// A server that is told to stop still answers what has started, also when that opens files from then on: those of a timer, of a
// program, of a database. The listener is closed by then, and Linux gives its number to the next one.
$folder = files(['a.pep' => <<<'PEP'
    fn handle(request: http.Request): http.Response {
        file.write(program.args()[0], "") catch { _ -> {} }
        for i in 0..5 { time.sleep(0.1) }
        let result = program.run("sh", ["-c", "exec <&- >&- 2>&-; sleep 0.1; exit 5"]) catch { program.Problem { problem } -> return http.text(problem) }
        http.text("{result.status}")
    }
    let server = http.start(handle)
    program.run("sh", ["-c", "\"$0\" -n \"$1\" \"$2\" \"$3\" > /dev/null 2>&1 &", program.env("PHP") ?? "php", program.args()[1], server.address, program.args()[2]])?
    while !file.exists(program.args()[0]) { time.sleep(0.01) }
    http.stop(server)
    while !file.exists(program.args()[2]) { time.sleep(0.01) }
    print(file.read(program.args()[2])?)
    PEP, 'ask.php' => '<?php $answer = (string) @file_get_contents($argv[1]); file_put_contents("{$argv[2]}.new", $answer); rename("{$argv[2]}.new", $argv[2]);']);
same('what has started when a server stops', ["5\n", '', 0], execute(['timeout', '20', $pep, 'run', "{$folder}/a.pep", "{$folder}/started", "{$folder}/ask.php", "{$folder}/answer"]));

// A time limit: TERM, and KILL for who does not listen. In a script and in a request, where others go on.
$marker = 'pep-late-' . bin2hex(random_bytes(6));
$source = <<<'PEP'
    fn run(script: string, seconds: int): string {
        let start = time.milliseconds()
        let result = program.run("sh", ["-c", script, "MARKER"], "", [], 1000000, seconds) catch {
            program.Problem { command, problem } -> return "{command}: {problem} {(time.milliseconds() - start) / 1000}"
        }
        "{result.status} {result.output.trim()} {(time.milliseconds() - start) / 1000}"
    }
    let cases = ["echo in time", "echo a; exec sleep 30", "exec sleep 30 >&- 2>&-", "trap '' TERM; while true; do sleep 0.1; done", "trap 'exit 5' TERM; while true; do sleep 0.1; done", "exec yes >&2 | cat"]

    PEP;
$source = str_replace('MARKER', $marker, $source);
$late = 'sh: it still ran after 1 second, and was stopped';
[$output, $errors, $status] = execute([$build($source . "for one in cases.slice(0, 5) { print(run(one, 1)) }\nprint(run(\"exit 7\", 0))")]);
same('a time limit', [["0 in time 0", "{$late} 1", "{$late} 1", "{$late} 3", "{$late} 1", '7  0'], '', 0], [explode("\n", trim($output)), $errors, $status]);
same('and none is left', true, $isGone($marker));
[$output, $errors, $status] = execute([$build($source . "let start = time.milliseconds()\nfor line in async.map(cases.slice(0, 5), fn(one) { run(one, 1).slice(0, 10) }) { print(line) }\nprint(time.milliseconds() - start < 5500)")]);
same('a time limit beside other work', [['0 in time ', 'sh: it sti', 'sh: it sti', 'sh: it sti', 'sh: it sti', 'true'], '', 0], [explode("\n", rtrim($output, "\n")), $errors, $status]);
same('and none is left of those', true, $isGone($marker));
same('a time that is none', 1, execute([$build('program.run("true", [], "", [], 5, -1)?')])[2]);
