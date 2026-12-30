<?php

declare(strict_types=1);

// Programs that run beside this one: program.start and what belongs to it.

require __DIR__ . '/../support.php';

$pep = (string) realpath(__DIR__ . '/../../bin/pep');
$build = static function (string $source) use ($pep): string {
    $folder = files(['a.pep' => $source]);
    same('builds', ['', '', 0], execute([$pep, 'build', "{$folder}/a.pep"]));

    return "{$folder}/a";
};
/** The processes that have this word in their arguments, but for those that are over. */
$with = static fn(string $word): array => array_values(array_filter(glob('/proc/[0-9]*/cmdline') ?: [], static fn(string $file): bool => str_contains((string) @file_get_contents($file), $word)));
$isGone = static function (string $word, float $seconds) use ($with): bool {
    for ($end = microtime(true) + $seconds; $with($word) !== [] && microtime(true) < $end;) {
        usleep(10_000);
    }

    return $with($word) === [];
};
$word = static fn(): string => 'pep' . bin2hex(random_bytes(8));

modes('lines, pieces and results', <<<'PEP'
    fn sh(script: string, input: string = ""): program.Process fails program.Problem { program.start("sh", ["-c", script], [], input)? }

    // Lines of any kind, and what is behind the last end of one.
    let a = sh("printf 'one\\r\\n\\ntwo\\nthree'")?
    while true { print("[{program.lineOf(a)? ?? break}]") }
    print(program.lineOf(a)? == none)
    let over = program.wait(a)?
    print("{over.status} [{over.output}] [{over.errors}]")

    // What was read is not in the result, and what was not is, each time.
    let b = sh("echo first; echo second; echo wrong >&2; exit 5")?
    print(program.lineOf(b)? ?? "none")
    for i in 0..3 {
        let result = program.wait(b)?
        print("{result.status} [{result.output.trim()}] [{result.errors.trim()}]")
    }
    print("[{program.output(b)}] [{program.errors(b)}] {program.lineOf(b)? == none} {program.stop(b).status} {program.kill(b).output.trim()}")

    // Without waiting.
    let c = sh("printf half; echo to errors >&2; read x < /dev/zero")?
    let mut text = program.output(c)
    while text == "" { text = program.output(c) }
    print("{text} [{program.output(c)}]")
    let mut errors = program.errors(c)
    while errors == "" { errors = program.errors(c) }
    print(errors.trim())
    print("{program.kill(c).status} {program.wait(c, 0)?.status}")

    // The arguments, the environment and the input.
    let d = program.start("sh", ["-c", "cat; echo \"$1\" $NEW", "sh", "* '"], ["NEW": "new"], "in\n")?
    print("{d.command} {d.id > 1} {program.wait(d)?.output.lines().join("|")}")
    PEP, "[one]\n[]\n[two]\n[three]\ntrue\n0 [] []\nfirst\n5 [second] [wrong]\n5 [second] [wrong]\n5 [second] [wrong]\n[] [] true 5 second\nhalf []\nto errors\n137 137\nsh true in|* ' new\n");

// Half a line is none, and with a limit the program runs on.
same('half a line', ["it wrote no whole line within 1 second\nit wrote no whole line within 0 seconds\nit still runs after 0 seconds\nhalf and more\nnone\n0\n", '', 0], program(<<<'PEP'
    fn problem(error: program.Problem): string { error.problem }
    let one = program.start("sh", ["-c", "printf 'half '; sleep 1.7; echo and more"])?
    for seconds in [1, 0] { print((program.lineOf(one, seconds) catch { program.Problem { problem } -> problem }) ?? "none") }
    print((program.wait(one, 0) catch { program.Problem { problem } -> program.Result { status: 0, output: problem, errors: "" } }).output)
    print(program.lineOf(one, 20)? ?? "none")
    print(program.lineOf(one, 20)? ?? "none")
    print(program.wait(one, 20)?.status)
    PEP));

// Both at once, from a program that writes much to both, and lines longer than a pipe.
same('much of both', ["400000 100000 100000 true\n", '', 0], program(<<<'PEP'
    let one = program.start("sh", ["-c", "seq 100000 & seq 100001 200000 >&2; wait; head -c 200000 /dev/zero | tr '\\0' a; echo; head -c 200000 /dev/zero | tr '\\0' b >&2"])?
    let mut low = 0
    let mut high = 0
    let mut length = 0
    let mut isRight = true
    while true {
        let line = program.lineOf(one)? ?? break
        if line.len > 100 {
            length += line.len
            continue
        }
        let number = line.toInt() ?? 0
        if number <= 100000 {
            low += 1
            if number != low { isRight = false }
        } else {
            high += 1
            if number != 100000 + high { isRight = false }
        }
    }
    print("{length} {low} {high} {isRight}")
    PEP));

// One that nobody reads waits, and is ended all the same. Whoever waits for the end reads it, and keeps the end of it.
same('200 MB that nobody reads', ["true false\n143\n0 true true\n", '', 0], program(<<<'PEP'
    let one = program.start("sh", ["-c", "exec head -c 200000000 /dev/zero"])?
    time.sleep(0.5)
    let isOver = (program.wait(one, 0) catch { _ -> program.Result { status: -1, output: "", errors: "" } }).status != -1
    print("{file.exists("/proc/{one.id}/stat")} {isOver}")
    print(program.stop(one).status)
    let two = program.start("sh", ["-c", "head -c 200000000 /dev/zero; printf end"])?
    let result = program.wait(two)?
    print("{result.status} {result.output.len >= 50000000 && result.output.len < 64000000} {result.output.endsWith("end")}")
    PEP));

// TERM, for who listens, who cleans up and who does not; and one that has closed all and runs on.
same('stopping', ["143 true\n4 cleaned true\n137 true\n6 true\n137\n", '', 0], program(<<<'PEP'
    fn begin(script: string): program.Process fails program.Problem {
        let one = program.start("sh", ["-c", script])?
        program.lineOf(one)?
        one
    }
    let start = time.milliseconds()
    fn since(start: int): bool { time.milliseconds() - start < 900 }
    print("{program.stop(begin("echo a; exec sleep 50")?).status} {since(start)}")
    let two = program.stop(begin("trap 'echo cleaned; exit 4' TERM; echo a; while :; do sleep 0.05; done")?)
    print("{two.status} {two.output.trim()} {since(start)}")
    let from = time.milliseconds()
    let three = program.stop(begin("trap '' TERM; echo a; while :; do sleep 0.05; done")?, 1)
    print("{three.status} {time.milliseconds() - from >= 1000 && time.milliseconds() - from < 3000}")
    let four = program.start("sh", ["-c", "exec <&- >&- 2>&-; sleep 0.5; exit 6"])?
    let again = time.milliseconds()
    let isNone = program.lineOf(four)? == none
    print("{program.wait(four)?.status} {isNone && time.milliseconds() - again >= 300}")
    print(program.kill(begin("echo a; exec sleep 50")?).status)
    PEP));

// Every signal arrives as what it is called, and one after the end goes nowhere.
same('signals', ["HUP INT QUIT USR1 USR2 ALRM TERM\nstopped\ngoes on\n137\n", '', 0], program(<<<'PEP'
    let all = ["HUP", "INT", "QUIT", "USR1", "USR2", "ALRM", "TERM"]
    let one = program.start("bash", ["-c", all.map(fn(name) { "trap 'echo {name}' {name}; " }).join("") + "echo ready; while :; do sleep 0.02; done"])?
    program.lineOf(one)?
    let mut heard: list<string> = []
    for name in all {
        program.signal(one, name)
        heard.push(program.lineOf(one)? ?? "none")
    }
    print(heard.join(" "))
    fn state(id: int): string { ((file.read("/proc/{id}/stat") catch { _ -> "" }).split(") ").get(1) ?? "").slice(0, 1) }
    program.signal(one, "STOP")
    while state(one.id) != "T" { time.sleep(0.01) }
    print("stopped")
    program.signal(one, "CONT")
    while state(one.id) == "T" { time.sleep(0.01) }
    print("goes on")
    program.signal(one, "KILL")
    print(program.wait(one)?.status)
    program.signal(one, "TERM")
    PEP));

// It writes to where this one does, in the order in which both have written.
same('shown', ["before\nfrom the other\nnone [] []\nafter\n", "to errors\n", 0], program(<<<'PEP'
    print("before")
    let one = program.start("sh", ["-c", "echo from the other; echo to errors >&2; sleep 0.1"], [], "", true)?
    let line = program.lineOf(one)? ?? "none"
    let result = program.wait(one)?
    print("{line} [{result.output}] [{result.errors}]")
    print("after")
    PEP));

// What cannot be started, and leaves nothing open.
same('not started', ["nothing-of-this-name: there is no such program\n: there is no such program\n/: this program may not run it\nsh: there is a byte 0 in its name or an argument, where Linux would end it\nsh: a variable of `env` has a byte 0 in it, or a name that is empty or has a `=`\ntrue\n", '', 0], program(<<<'PEP'
    fn try(command: string, arguments: list<string> = [], env: map<string, string> = []) {
        program.start(command, arguments, env) catch { program.Problem { command: what, problem } -> {
            print("{what}: {problem}")
            return
        } }
    }
    let first = program.start("true")?
    program.wait(first)?
    let before = file.list("/proc/self/fd")?.len
    for name in ["nothing-of-this-name", "", "/"] { try(name) }
    try("sh", [[0].fromBytes()])
    try("sh", [], ["a=b": "c"])
    print(file.list("/proc/self/fd")?.len == before)
    PEP));

// Wrong use says what to write.
foreach ([
    'let a = program.start("true")?' . "\n" . 'program.signal(a, "SIGHUP")' => 'There is no signal `SIGHUP` here. It can be HUP, INT, QUIT, KILL, USR1, USR2, ALRM, TERM, CONT, STOP, TSTP or WINCH.',
    'let a = program.start("true")?' . "\n" . 'program.wait(a, -1)?' => 'The time of `program.wait` can be 0 to 31536000 seconds, which is a year. This one is -1.',
    'let a = program.start("true")?' . "\n" . 'program.stop(a, 31536001)' => 'The time of `program.stop` can be 0 to 31536000 seconds, which is a year. This one is 31536001.',
    'let a = program.start("true")?' . "\n" . 'program.lineOf(a, -5)?' => 'The time of `program.lineOf` can be 0 to 31536000 seconds, which is a year. This one is -5.',
    "let all = async.attempt(fn() { program.start(\"true\")? })?\nlet a = match all { Done { value } -> value, Mistake -> program.exit(3) }\nfor i in 0..2100 { program.wait(program.start(\"/bin/true\", [], [], \"\", true)?)? }\nprogram.wait(a)?" => '`true` is not known here any more. A program of `program.start` is ended with the script, the request or the `async.attempt` that started it, and only that can ask about it. Of those that are over the last 1000 are kept, and 100 MB of what they wrote.',
] as $source => $message) {
    [$output, $errors, $status] = program($source);
    same($message, ['', "  {$message}\n", 1], [$output, preg_replace('/^test\.pep:\d+:\d+/', '', $errors), $status]);
}

// Many: nothing stays open, no zombie is left and the memory does not grow. The guard is the one child that stays.
$counts = <<<'PEP'
    fn open(): int { (file.list("/proc/self/fd") catch { _ -> [] }).len }
    fn children(): int { (file.read("/proc/self/task/{program.processId()}/children") catch { _ -> "" }).split(" ").filter(fn(id) { id != "" }).len }
    fn used(): int { ((file.read("/proc/self/status") catch { _ -> "" }).lines().find(fn(line) { line.startsWith("VmRSS:") }) ?? "").replace("VmRSS:", "").replace("kB", "").trim().toInt() ?? 0 }
    fn one(number: int): bool fails program.Problem {
        let process = program.start("/bin/echo", ["{number}"])?
        if number % 3 == 0 { return true }
        if number % 3 == 1 { return program.lineOf(process)? == "{number}" }
        program.wait(process)?.output == "{number}\n"
    }

    PEP;
[$output, $errors, $status] = execute(['timeout', '60', $build($counts . <<<'PEP'
    for i in 0..20 { one(i)? }
    // Those that nobody has asked about are looked after by the next start.
    time.sleep(0.2)
    program.wait(program.start("true")?)?
    let before = [open(), used()]
    for i in 0..500 { if !one(i)? { print("wrong") } }
    time.sleep(0.2)
    program.wait(program.start("true")?)?
    print("{open() - before[0]} {children()} {used() - before[1] < 20000}")
    PEP)]);
same('500 in a script', ["0 1 true\n", '', 0], [$output, $errors, $status]);
$folder = files(['a.pep' => $counts . <<<'PEP'
    fn counts(server: http.Server): list<int> fails http.Failed { http.get(server.address + "/counts")?.body.split(" ").map(fn(text) { text.toInt() ?? 0 }) }
    test "500 in a worker" {
        let server = http.start(fn(request) {
            if request.path == "/counts" { return http.text("{open()} {children()} {used()}") }
            http.text("{one(request.query.toInt() ?? 0) catch { _ -> false }}")
        })
        for i in 0..20 { http.get("{server.address}/?{i}")? }
        let before = counts(server)?
        for i in 0..500 { assert http.get("{server.address}/?{i}")?.body == "true" }
        let after = counts(server)?
        assert after[0] == before[0]
        assert after[1] == 1
        assert after[2] - before[2] < 2000
    }
    PEP]);
same('500 in a server', ["ok      500 in a worker\n1 of 1 tests passed\n", '', 0], execute(['timeout', '100', $pep, 'test', "{$folder}/a.pep"]));

// Results of 30 MB: the last 100 MB of them stay.
same('large results', ["true 30000000\n", '', 0], program(<<<'PEP'
    fn used(): int { ((file.read("/proc/self/status") catch { _ -> "" }).lines().find(fn(line) { line.startsWith("VmRSS:") }) ?? "").replace("VmRSS:", "").replace("kB", "").trim().toInt() ?? 0 }
    let mut last = program.start("true")?
    for i in 0..12 {
        last = program.start("head", ["-c", "30000000", "/dev/zero"])?
        let length = program.wait(last)?.output.len
        if length != 30000000 { print("wrong {length}") }
    }
    print("{used() < 220000} {program.wait(last)?.output.len}")
    PEP));

// No child outlives this program, however that ends: three of them, of which one does not listen to TERM, and one has started another.
foreach (['its end' => ['', 0], 'program.exit' => ['program.exit(4)', 4], 'a mistake' => ['print(1 / (all.len - 3))', 1], 'TERM' => ['time.sleep(60.0)', SIGTERM], 'INT' => ['time.sleep(60.0)', SIGINT], 'KILL' => ['time.sleep(60.0)', SIGKILL], 'KILL with a loop' => ["let piece = async.start(fn() {\ntime.sleep(60.0)\ntrue\n})\nasync.wait(piece)", SIGKILL]] as $name => [$last, $how]) {
    $mark = $word();
    $isSignal = str_contains($last, '60.0');
    $program = $build(<<<'PEP'
        let mut all: list<program.Process> = []
        for script in ["echo a; exec sh -c 'while :; do sleep 0.05; done' $0", "echo a; while :; do sleep 0.05; done", "trap '' TERM; echo a; while :; do sleep 0.05; done"] {
            all.push(program.start("sh", ["-c", script, program.args()[0]])?)
        }
        for one in all { program.lineOf(one)? }
        file.write(program.args()[1], "")?

        PEP . $last);
    $process = proc_open([$program, $mark, "{$directory}/{$mark}"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    for ($tries = 0; $tries < 1000 && !file_exists("{$directory}/{$mark}"); $tries++) {
        usleep(10_000);
    }
    same("it has started, {$name}", true, file_exists("{$directory}/{$mark}"));
    if ($isSignal) {
        same("three run before {$name}", 5, count($with($mark)));
        proc_terminate($process, $how);
    }
    $status = proc_close($process);
    $isSignal || same("status after {$name}", $how, $status);
    // Two seconds for the one that does not listen.
    same("nothing is left after {$name}", true, $isGone($mark, 4));
}
// Those that listen are gone at once, also when their parent was killed.
$mark = $word();
$process = proc_open([$build("for i in 0..3 { program.start(\"sh\", [\"-c\", \"while :; do sleep 0.05; done\", program.args()[0]])? }\nfile.write(program.args()[1], \"\")?\ntime.sleep(60.0)"), $mark, "{$directory}/{$mark}"], [], $pipes);
for ($tries = 0; $tries < 1000 && !file_exists("{$directory}/{$mark}"); $tries++) {
    usleep(10_000);
}
proc_terminate($process, SIGKILL);
proc_close($process);
same('three are gone within a second', true, $isGone($mark, 1));

// Nobody who reads what this program writes waits for its guard.
$start = hrtime(true);
[$output] = execute([$build("program.start(\"sh\", [\"-c\", \"trap '' TERM; while :; do sleep 0.05; done\"])?\nprint(\"a\")\nprint(1 / program.args().len)")]);
same('the end of the output', ["a\n", true], [$output, hrtime(true) - $start < 1_500_000_000]);

// An async.attempt: ended after a mistake, and handed on without one.
same('an attempt', ["true Division by zero.\ntrue\n143\n", '', 0], program(<<<'PEP'
    fn isThere(id: int): bool { file.exists("/proc/{id}") }
    let zero = 0
    let first = async.attempt(fn() {
        let one = program.start("sleep", ["50"])?
        shared.put("id", "{one.id}", 60)
        1 / zero
    })?
    let said = match first { Done -> "done", Mistake { message } -> message }
    print("{!isThere((shared.text("id") ?? "").toInt() ?? 1)} {said}")
    let outer = async.attempt(fn() { async.attempt(fn() { program.start("sleep", ["50"])? })? })?
    let one = match outer {
        Done { value } -> match value { Done { value: process } -> process, Mistake -> program.exit(5) }
        Mistake -> program.exit(6)
    }
    print(isThere(one.id))
    print(program.stop(one).status)
    PEP));

// Two pieces at one program, and one that a piece has started.
same('pieces', ["lines 3, 143 143\nbeside true\n9\n", '', 0], program(<<<'PEP'
    let one = program.start("sh", ["-c", "echo a; echo b; echo c; exec sleep 50"])?
    let lines = async.start(fn() {
        let mut count = 0
        while true {
            let _ = program.lineOf(one)? ?? break
            count += 1
        }
        count
    })
    let end = async.start(fn() { program.wait(one)?.status })
    let start = time.milliseconds()
    time.sleep(0.5)
    let status = program.stop(one).status
    print("lines {async.wait(lines)?}, {status} {async.wait(end)?}")
    print("beside {time.milliseconds() - start < 2000}")
    let given = async.wait(async.start(fn() { program.start("sh", ["-c", "sleep 0.1; exit 9"])? }))?
    print(program.wait(given)?.status)
    PEP));

// In a server: others go on, and nothing outlives its request, however that ends.
$folder = files(['a.pep' => <<<'PEP'
    fn begin(script: string = "echo ready; exec sleep 50"): program.Process {
        let one = program.start("sh", ["-c", script]) catch { _ -> return begin(script) }
        shared.put("id", "{one.id}", 60)
        let _ = program.lineOf(one) catch { _ -> none }
        one
    }
    fn isThere(): bool { file.exists("/proc/{shared.text("id") ?? ""}") }
    fn handle(request: http.Request): http.Response {
        if request.path == "/quick" { return http.text("quick") }
        if request.path == "/line" {
            let one = begin("echo ready; sleep 1; echo late; sleep 0.3; exit 7")
            let line = program.lineOf(one) catch { _ -> none }
            let status = (program.wait(one) catch { _ -> return http.text("wrong") }).status
            return http.text("{line ?? "none"} {status}")
        }
        if request.path == "/stream" {
            return http.stream([], fn(send) {
                let one = program.start("sh", ["-c", "echo a; sleep 0.1; echo b; exec sleep 50"]) catch { _ -> return }
                shared.put("id", "{one.id}", 60)
                for i in 0..2 { send((program.lineOf(one) catch { _ -> none }) ?? "none") }
            })
        }
        let one = begin(if request.path == "/stubborn" { "trap '' TERM; echo ready; while :; do sleep 0.05; done" } else { "echo ready; exec sleep 50" })
        if request.path == "/started" {
            return http.stream([], fn(send) { send("{isThere()} {program.stop(one).status}") })
        }
        if request.path == "/mistake" { print(1 / request.query.len) }
        http.text("answer")
    }
    test "others go on" {
        let server = http.start(handle)
        let line = async.start(fn() { http.get(server.address + "/line")?.body })
        time.sleep(0.2)
        let start = time.milliseconds()
        for i in 0..5 { assert http.get(server.address + "/quick")?.body == "quick" }
        assert time.milliseconds() - start < 700
        assert async.wait(line)? == "late 7"
    }
    test "the end of a request" {
        let server = http.start(handle)
        for path in ["/", "/mistake", "/stubborn"] {
            let answer = http.get(server.address + path)?
            assert answer.status == if path == "/mistake" { 500 } else { 200 }
            assert !isThere()
        }
        assert http.get(server.address + "/stream")?.body == "ab"
        test.until(fn() { !isThere() })
        assert http.get(server.address + "/started")?.body == "true 143"
        assert !isThere()
    }
    test "a client that leaves" {
        let server = http.start(fn(_) {
            http.stream([], fn(send) {
                begin()
                while true {
                    send("more")
                    time.sleep(0.02)
                }
            })
        })
        let answer = http.open(http.Call { url: server.address })?
        http.read(answer)?
        assert isThere()
        http.close(answer)
        test.until(fn() { !isThere() })
    }
    test "a worker that is killed" {
        let server = http.start(fn(_) {
            begin("trap '' TERM; echo ready; while :; do sleep 0.05; done")
            time.sleep(50)
            http.text("")
        })
        let call = async.start(fn() { http.get(server.address) catch { _ -> http.text("") } })
        test.until(fn() { shared.text("id") != none })
        program.run("kill", ["-KILL", "{server.processes[0]}"])?
        // Linux keeps its number until the end of the test, which inherits it.
        test.until(fn() { (file.read("/proc/{shared.text("id") ?? ""}/cmdline") catch { _ -> "" }) == "" })
        async.wait(call)
    }
    PEP]);
same('in a server', ["ok      others go on\nok      the end of a request\nok      a client that leaves\nok      a worker that is killed\n4 of 4 tests passed\n", '', 0], execute(['timeout', '60', $pep, 'test', "{$folder}/a.pep"]));

// One of the script is nobody's in a worker of http.serve, and the process that watches over those still knows its status.
$folder = files(['a.pep' => <<<'PEP'
    let one = program.start("sh", ["-c", "sleep 0.2; exit 3"])?
    let server = async.start(fn() { true })
    async.wait(server)
    http.serve("127.0.0.1:" + program.args()[0], fn(request) {
        if request.path == "/wait" { return http.text("{(program.wait(one) catch { _ -> return http.text("failed") }).status}") }
        http.text("ok")
    })?
    print("then {program.wait(one)?.status}")
    PEP]);
$port = (static function (): int {
    $socket = stream_socket_server('tcp://127.0.0.1:0');

    return (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
})();
same('builds', 0, execute([$pep, 'build', "{$folder}/a.pep"])[2]);
$process = proc_open(["{$folder}/a", (string) $port], [1 => ['file', "{$folder}/out", 'w'], 2 => ['file', "{$folder}/errors", 'w']], $pipes);
for ($tries = 0; $tries < 500 && @file_get_contents("http://127.0.0.1:{$port}/") !== 'ok'; $tries++) {
    usleep(10_000);
}
@file_get_contents("http://127.0.0.1:{$port}/wait");
same('another process asks', true, str_contains((string) file_get_contents("{$folder}/errors"), '`sh` is not known here any more.'));
usleep(300_000);
proc_terminate($process, SIGTERM);
proc_close($process);
same('after the server', true, str_ends_with((string) file_get_contents("{$folder}/out"), "then 3\n"));

// In a test the program itself is the script of the file, and nothing is left when the test ends.
$mark = $word();
$folder = files(['a.pep' => <<<'PEP'
    print("the script {program.args().join(" ")}")
    test "itself" {
        assert program.wait(program.start("/proc/self/exe", ["once", "more"])?)?.output == "the script once more\n"
        assert program.run("/proc/self/exe", ["run"])?.output == "the script run\n"
    }
    test "left" { program.lineOf(program.start("sh", ["-c", "trap '' TERM; echo a; while :; do sleep 0.05; done", program.args()[0]])?)? }
    test "next" { assert !program.run("sh", ["-c", "cat /proc/[0-9]*/cmdline 2> /dev/null | tr '\\0' ' '"])?.output.contains("done " + program.args()[0]) }
    PEP]);
same('in a test', ["ok      itself\nok      left\nok      next\n3 of 3 tests passed\n", '', 0], execute(['timeout', '30', $pep, 'test', "{$folder}/a.pep", $mark]));
same('and none is left of it', true, $isGone($mark, 1));

// With almost no memory left a start fails as a mistake, and leaves neither a file nor a process.
same('no memory in the middle of it', ["0 1 true true\n", '', 0], program(<<<'PEP'
    fn open(): int { (file.list("/proc/self/fd") catch { _ -> [] }).len }
    // The first attempt makes the loop, which has a file too.
    let warm = async.attempt(fn() { program.wait(program.start("/bin/true")?)?.status })?
    match warm {
        Mistake -> print("warm")
        Done -> {}
    }
    let before = open()
    let mut mistakes = 0
    for left in 0..12 {
        let attempt = async.attempt(fn() {
            let pad = "a".repeat(268369920 - 100 - left * 3000)
            let one = program.start("/bin/sleep", ["50"]) catch { _ -> return 0 }
            pad.len + program.kill(one).status
        })
        match attempt {
            Mistake -> mistakes += 1
            Done -> {}
        }
    }
    let children = file.read("/proc/self/task/{program.processId()}/children")?.split(" ").filter(fn(id) { id != "" }).len
    print("{open() - before} {children} {mistakes > 0} {mistakes < 12}")
    PEP));

// The example of the guide with a worker: another one takes the place of one that ends, and TERM ends both.
preg_match('/^```pep server\n(fn begin\(\): program\.Process.*?)^```/ms', (string) file_get_contents(__DIR__ . '/../../docs/guide.md'), $found);
$program = $build($found[1] ?? '');
$workers = static fn(int $parent): array => array_values(array_filter(explode(' ', trim((string) @file_get_contents("/proc/{$parent}/task/{$parent}/children"))), static fn(string $id): bool => str_ends_with((string) @file_get_contents("/proc/{$id}/cmdline"), "\0work\0")));
$process = proc_open([$program], [1 => ['file', '/dev/null', 'w'], 2 => ['file', "{$directory}/said", 'w']], $pipes);
$id = proc_get_status($process)['pid'];
$next = static function (array $before) use ($workers, $id): array {
    for ($tries = 0; $tries < 1000 && (($now = $workers($id)) === [] || $now === $before); $tries++) {
        usleep(10_000);
    }

    return $now;
};
$first = $next([]);
same('the worker of the guide', 1, count($first));
posix_kill((int) $first[0], SIGKILL);
$second = $next($first);
same('another worker', [1, true, "the worker ended with 137, and another one starts\n"], [count($second), $second !== $first, file_get_contents("{$directory}/said")]);
proc_terminate($process, SIGTERM);
proc_close($process);
same('both are gone', false, file_exists("/proc/{$second[0]}"));
