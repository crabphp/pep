<?php

declare(strict_types=1);

// Programs that run beside this one: program.start and what belongs to it.

require __DIR__ . '/../support.php';

// All that is started from here on has this in its environment, for the last check: that nothing of it is left. No test has more than some 20 programs at once.
$ours = 'PEP_PROCESSES_TEST=' . bin2hex(random_bytes(8));
putenv($ours);

$pep = (string) realpath(__DIR__ . '/../../bin/pep');
$build = static function (string $source, ?string $with = null) use ($pep): string {
    $folder = files(['a.pep' => $source]);
    same('builds', ['', '', 0], execute([$with ?? $pep, 'build', "{$folder}/a.pep"]));

    return "{$folder}/a";
};
/** As `program`, for what moves so much that a busy machine needs longer for it. @return array{string, string, int} */
$heavy = static fn(string $source): array => execute(['timeout', '60', $build($source)]);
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
    while true { print("[{program.nextLine(a)? ?? break}]") }
    print(program.nextLine(a)? == none)
    let over = program.wait(a)?
    print("{over.status} [{over.output}] [{over.errors}]")

    // What was read is not in the result, and what was not is, each time.
    let b = sh("echo first; echo second; echo wrong >&2; exit 5")?
    print(program.nextLine(b)? ?? "none")
    for i in 0..3 {
        let result = program.wait(b)?
        print("{result.status} [{result.output.trim()}] [{result.errors.trim()}]")
    }
    print("[{program.output(b)}] [{program.errors(b)}] {program.nextLine(b)? == none} {program.stop(b).status} {program.kill(b).output.trim()}")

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
    for seconds in [1, 0] { print((program.nextLine(one, seconds) catch { program.Problem { problem } -> problem }) ?? "none") }
    print((program.wait(one, 0) catch { program.Problem { problem } -> program.Result { status: 0, output: problem, errors: "" } }).output)
    print(program.nextLine(one, 20)? ?? "none")
    print(program.nextLine(one, 20)? ?? "none")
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
        let line = program.nextLine(one)? ?? break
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

// One that nobody reads waits, and is ended all the same. What was read stays whole, whatever it is, and whoever would wait for ever hears so.
same('200 MB that nobody reads', ["true false\n143\nit has written more than 60 MB that nobody has read, and waits for that\ntrue\n0 200000003 true\n60000000 60000000\n", '', 0], $heavy(<<<'PEP'
    let one = program.start("sh", ["-c", "exec head -c 200000000 /dev/zero"])?
    time.sleep(0.5)
    let isOver = (program.wait(one, 0) catch { _ -> program.Result { status: -1, output: "", errors: "" } }).status != -1
    print("{file.exists("/proc/{one.id}/stat")} {isOver}")
    print(program.stop(one).status)
    let two = program.start("sh", ["-c", "head -c 200000000 /dev/zero; printf end"])?
    print((program.wait(two) catch { program.Problem { problem } -> program.Result { status: 0, output: problem, errors: "" } }).output)
    // With a limit it waits up to that, as another piece of work could read meanwhile.
    let start = time.milliseconds()
    program.wait(two, 1) catch { _ -> print(time.milliseconds() - start >= 900) }
    let mut length = 0
    let mut last = ""
    while !last.endsWith("end") {
        last = program.output(two)
        length += last.len
    }
    print("{program.wait(two)?.status} {length} {program.output(two) == ""}")
    let three = program.wait(program.start("sh", ["-c", "head -c 60000000 /dev/zero & head -c 60000000 /dev/zero >&2; wait"])?)?
    print("{three.output.len} {three.errors.len}")
    PEP));
same('a line of 80 MB', ["sh: it wrote a line of more than 60 MB\ntrue true 80000008\nnext\n", '', 0], $heavy(<<<'PEP'
    let one = program.start("sh", ["-c", "printf START; head -c 80000000 /dev/zero | tr '\\0' a; echo END; sleep 0.3; echo next"])?
    let line = program.nextLine(one) catch { program.Problem { command, problem } -> "{command}: {problem}" }
    print(line ?? "none")
    let first = program.output(one)
    let rest = program.nextLine(one)? ?? "none"
    print("{first.startsWith("STARTaaa")} {rest.endsWith("aaaEND")} {first.len + rest.len}")
    print(program.nextLine(one)? ?? "none")
    PEP));
// Whoever takes only one of the two loses nothing of the other.
same('80 MB of errors beside the output', ["first\n80000011 last\n143\n", '', 0], $heavy(<<<'PEP'
    let one = program.start("sh", ["-c", "echo first >&2; head -c 80000000 /dev/zero | tr '\\0' b >&2; echo last >&2; echo done; exec sleep 20"])?
    let mut errors = ""
    for i in 0..100 {
        program.output(one)
        time.sleep(0.01)
    }
    let mut output = ""
    while !output.contains("done") {
        output += program.output(one)
        errors += program.errors(one)
    }
    errors += program.errors(one)
    print(errors.slice(0, 5))
    print("{errors.len} {errors.slice(errors.len - 5).trim()}")
    print(program.stop(one).status)
    PEP));
// Whoever waits while there is no more room does so without work, and goes on when somebody has made some.
same('waiting without room', ["137 true\n65932000\n3 true\n", '', 0], $heavy(<<<'PEP'
    fn worked(): int { ((file.read("/proc/self/stat") catch { _ -> "" }).split(" ").slice(13, 15).map(fn(part) { part.toInt() ?? 0 })).sum() }
    fn begin(): program.Process fails program.Problem { program.start("sh", ["-c", "trap '' TERM; echo a; head -c 80000000 /dev/zero >&2; exit 3"])? }
    let one = begin()?
    program.nextLine(one)?
    let _ = program.wait(one) catch { _ -> program.Result { status: 0, output: "", errors: "" } }
    let before = worked()
    print("{program.stop(one, 2).status} {worked() - before < 60}")
    // One that ends while there is no more room: what the pipe still holds has some at the end.
    let three = program.start("sh", ["-c", "head -c 65929300 /dev/zero; sleep 0.5; head -c 2700 /dev/zero"])?
    print(program.wait(three, 20)?.output.len)
    let two = begin()?
    program.nextLine(two)?
    // It comes back when there is no more room.
    let _ = program.wait(two) catch { _ -> program.Result { status: 0, output: "", errors: "" } }
    let start = time.milliseconds()
    let end = async.start(fn() { program.stop(two, 40).status })
    time.sleep(0.5)
    let taken = program.errors(two).len
    let status = async.wait(end)
    print("{status} {taken > 60000000 && time.milliseconds() - start < 30000}")
    PEP));
// Many lines, of which there is always a half at the end of what was read: what awk writes at once ends 500 bytes behind the end of a line.
same('80 MB of lines', ["80000 true\n", '', 0], $heavy(<<<'PEP'
    let one = program.start("awk", ['BEGIN { printf "%499d\n", 0; s = sprintf("%1018d", 0); for (i = 10000; i < 90000; i++) print i s }'])?
    let mut count = 0
    let mut isRight = (program.nextLine(one)? ?? "").len == 499
    while true {
        let line = program.nextLine(one)? ?? break
        if line.len != 1023 || !line.startsWith("{count + 10000} ") { isRight = false }
        count += 1
    }
    print("{count} {isRight}")
    PEP));
// A program can make its pipe larger (F_SETPIPE_SZ is 1031), and be over before anybody has read of it. Linux refuses that, status 9, when this user has many pipes already.
$large = $heavy(<<<'PEP'
    let one = program.start("perl", ["-e", '$| = 1; fcntl(STDOUT, 1031, 1048576) && fcntl(STDERR, 1031, 1048576) || exit 9; print STDOUT "a" x 900000; print STDERR "b" x 900000;'])?
    // Until it is over, without a question that would read.
    while (file.read("/proc/{one.id}/stat") catch { _ -> ") Z" }).split(") ")[1].slice(0, 1) != "Z" { time.sleep(0.01) }
    let result = program.wait(one, 10)?
    print("{result.status} {result.output.len} {result.errors.len}")
    PEP);
same('a large pipe at the end', [$large[0] === "9 0 0\n" ? "9 0 0\n" : "0 900000 900000\n", '', 0], $large);
// One that writes without end hides nothing of the other.
same('errors beside much output', ["wrong\n", '', 0], program(<<<'PEP'
    let one = program.start("sh", ["-c", "yes & sleep 0.2; echo wrong >&2; wait"])?
    while true {
        let line = program.nextLine(one)? ?? break
        if line != "y" {
            print(line)
            break
        }
    }
    program.signal(one, "KILL")
    PEP));

// TERM, for who listens, who cleans up and who does not; and one that has closed all and runs on.
$slow = proc_open([$build("let one = program.start(\"sh\", [\"-c\", \"trap '' TERM; echo a; while :; do sleep 0.05; done\"])?\nprogram.nextLine(one)?\nlet start = time.milliseconds()\nlet status = program.stop(one).status\nlet took = time.milliseconds() - start\nprint(\"{status} {took >= 10000 && took < 15000}\")")], [1 => ['pipe', 'w']], $slowly);
same('stopping', ["143 true\n4 cleaned true\n137 true\n6 true\n137\n", '', 0], program(<<<'PEP'
    fn begin(script: string): program.Process fails program.Problem {
        let one = program.start("sh", ["-c", script])?
        program.nextLine(one)?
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
    let isNone = program.nextLine(four)? == none
    print("{program.wait(four)?.status} {isNone && time.milliseconds() - again >= 300}")
    print(program.kill(begin("echo a; exec sleep 50")?).status)
    PEP));

// Every signal arrives as what it is called, and one after the end goes nowhere.
same('signals', ["HUP INT QUIT USR1 USR2 ALRM TERM\nstopped\ngoes on\n137\n", '', 0], program(<<<'PEP'
    let all = ["HUP", "INT", "QUIT", "USR1", "USR2", "ALRM", "TERM"]
    let one = program.start("bash", ["-c", all.map(fn(name) { "trap 'echo {name}' {name}; " }).join("") + "echo ready; while :; do sleep 0.02; done"])?
    program.nextLine(one)?
    let mut heard: list<string> = []
    for name in all {
        program.signal(one, name)
        heard.push(program.nextLine(one)? ?? "none")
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
    let line = program.nextLine(one)? ?? "none"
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
    'let a = program.start("true")?' . "\n" . 'program.nextLine(a, -5)?' => 'The time of `program.nextLine` can be 0 to 31536000 seconds, which is a year. This one is -5.',
] as $source => $message) {
    [$output, $errors, $status] = program($source);
    same($message, ['', "  {$message}\n", 1], [$output, preg_replace('/^test\.pep:\d+:\d+/', '', $errors), $status]);
}

// Many: nothing stays open, no zombie is left and the memory does not grow. The guard is the one child that stays.
$counts = <<<'PEP'
    fn open(): int { (file.list("/proc/self/fd") catch { _ -> [] }).len }
    fn children(): int { (file.read("/proc/self/task/{program.processId()}/children") catch { _ -> "" }).split(" ").filter(fn(id) { id != "" }).len }
    fn used(): int { ((file.read("/proc/self/status") catch { _ -> "" }).lines().find(fn(line) { line.startsWith("VmRSS:") }) ?? "").replace("VmRSS:", "").replace("kB", "").trim().toInt() ?? 0 }
    fn guard(): int { ((file.read("/proc/{(file.read("/proc/self/task/{program.processId()}/children") catch { _ -> "" }).trim()}/status") catch { _ -> "" }).lines().find(fn(line) { line.startsWith("VmRSS:") }) ?? "").replace("VmRSS:", "").replace("kB", "").trim().toInt() ?? 1000000 }
    fn one(number: int): bool fails program.Problem {
        let process = program.start("/bin/echo", ["{number}"])?
        if number % 3 == 0 { return true }
        if number % 3 == 1 { return program.nextLine(process)? == "{number}" }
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
            if request.path == "/counts" { return http.text("{open()} {children()} {used()} {guard()}") }
            let large = "a".repeat(if request.query == "0" { 100000000 } else { 0 })
            http.text("{large.len >= 0 && (one(request.query.toInt() ?? 0) catch { _ -> false })}")
        })
        for i in 0..20 { http.get("{server.address}/?{i}")? }
        let before = counts(server)?
        for i in 0..500 { assert http.get("{server.address}/?{i}")?.body == "true" }
        let after = counts(server)?
        assert after[0] == before[0]
        assert after[1] == 1
        assert after[2] - before[2] < 2000
        // Nor has the guard anything of the first request, which had 100 MB.
        assert after[3] < 1000
    }
    PEP]);
same('500 in a server', ["ok      500 in a worker\n1 of 1 tests passed\n", '', 0], execute(['timeout', '100', $pep, 'test', "{$folder}/a.pep"]));

// Results of 40 MB: 100 MB of them stay, and the oldest go first. What nobody has asked for counts too, and goes last.
$used = <<<'PEP'
    fn used(): int { ((file.read("/proc/self/status") catch { _ -> "" }).lines().find(fn(line) { line.startsWith("VmRSS:") }) ?? "").replace("VmRSS:", "").replace("kB", "").trim().toInt() ?? 0 }

    PEP;
same('large results', ["40000000 40000000\n40000000\n40000000\ntrue\n", '  `head` is not known here any more.', 1], (static fn(array $all): array => [$all[0], substr((string) preg_replace('/^\S+a\.pep:\d+:\d+/', '', $all[1]), 0, 36), $all[2]])($heavy($used . <<<'PEP'
    fn large(): program.Process fails program.Problem { program.start("head", ["-c", "40000000", "/dev/zero"])? }
    // This one is over, and nobody asks.
    let silent = program.start("sh", ["-c", "head -c 40000000 /dev/zero >&2; echo a"])?
    while !program.output(silent).contains("a") { time.sleep(0.01) }
    time.sleep(0.1)
    let mut all: list<program.Process> = []
    for i in 0..4 {
        all.push(large()?)
        program.wait(all[i])?
    }
    program.wait(program.start("true")?)?
    print("{program.wait(all[3])?.output.len} {program.wait(silent)?.errors.len}")
    let next = large()?
    print(program.wait(next)?.output.len)
    program.wait(program.start("true")?)?
    print(program.wait(next)?.output.len)
    print(used() < 420000)
    program.wait(all[0])?
    PEP)));
same('what nobody asks for', ["true\n", '', 0], $heavy($used . <<<'PEP'
    let before = used()
    for i in 0..5 {
        let one = program.start("sh", ["-c", "head -c 50000000 /dev/zero; echo done >&2"])?
        while !program.errors(one).contains("done") { }
        time.sleep(0.02)
    }
    program.wait(program.start("true")?)?
    print(used() - before < 110000)
    PEP));
// The last one stays in any case, also when it alone has more.
same('more than all may have', ["60000000 60000000\n60000000 60000000\n", '', 0], $heavy(<<<'PEP'
    let one = program.start("sh", ["-c", "head -c 60000000 /dev/zero & head -c 60000000 /dev/zero >&2; wait"])?
    for i in 0..2 {
        let result = program.wait(one)?
        print("{result.output.len} {result.errors.len}")
        program.start("true")?
    }
    PEP));
// Of what was given already no memory stays behind a program.
same('memory of what is over', ["true\n", '', 0], $heavy($used . <<<'PEP'
    let before = used()
    for i in 0..100 {
        let one = program.start("sh", ["-c", "head -c 800000 /dev/zero; sleep 0.02"])?
        let mut length = 0
        while length < 800000 { length += program.output(one).len }
        program.wait(one)?
    }
    print(used() - before < 12000)
    PEP));
same('memory of what was taken from one that runs', ["50000000 true\n", '', 0], $heavy($used . <<<'PEP'
    let before = used()
    let one = program.start("sh", ["-c", "head -c 50000000 /dev/zero >&2; echo done; exec sleep 20"])?
    while !program.output(one).contains("done") { }
    fn taken(process: program.Process): int { program.errors(process).len }
    let length = taken(one)
    print("{length} {used() - before < 10000}")
    program.kill(one)
    PEP));
same('memory of lines that were given', ["true\n", '', 0], $heavy($used . <<<'PEP'
    let before = used()
    for i in 0..3 {
        let one = program.start("sh", ["-c", "for i in 0 1 2 3; do head -c 10000000 /dev/zero | tr '\\0' a; echo; done; echo last; sleep 1"])?
        // This reads all of them, as errors has nothing to give.
        let start = time.milliseconds()
        while time.milliseconds() - start < 800 { program.errors(one) }
        for j in 0..4 { program.nextLine(one)? }
        program.wait(one)?
    }
    print(used() - before < 30000)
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
        for one in all { program.nextLine(one)? }
        file.write(program.args()[1], "")?

        PEP . $last);
    $process = proc_open([$program, $mark, "{$directory}/{$mark}"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    for ($tries = 0; $tries < 1000 && !file_exists("{$directory}/{$mark}"); $tries++) {
        usleep(10_000);
    }
    same("it has started, {$name}", true, file_exists("{$directory}/{$mark}"));
    if ($isSignal) {
        // And at times one more, which is about to become a `sleep`.
        same("three run before {$name}", true, count($with($mark)) >= 4);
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
$program = $build("program.nextLine(program.start(\"sh\", [\"-c\", \"trap '' TERM; echo a; while :; do sleep 0.05; done\"])?)?\nprint(\"a\")\nprint(1 / program.args().len)");
$start = hrtime(true);
[$output] = execute([$program]);
same('the end of the output', ["a\n", true], [$output, hrtime(true) - $start < 1_500_000_000]);

// Nor does the guard keep the file of the program open, which can be built again at once.
$program = $build('program.start("true")?');
$busy = 0;
for ($i = 0; $i < 20; $i++) {
    execute([$program]);
    $file = @fopen($program, 'r+');
    $file === false ? $busy++ : fclose($file);
}
same('the file of a program that is over', 0, $busy);

// Whoever cleans up after TERM has two seconds for that, and this program waits for it, however its end is reached. When it is killed the guard gives the same time.
foreach (['its end' => '', 'program.exit' => 'program.exit(0)', 'program.exit with a loop' => "async.wait(async.start(fn() { true }))\nprogram.exit(0)", 'KILL' => 'program.signal(program.start("sh", ["-c", "kill -KILL $PPID"])?, "CONT")' . "\ntime.sleep(60.0)"] as $name => $last) {
    $mark = "{$directory}/" . $word();
    $program = $build(<<<'PEP'
        program.nextLine(program.start("sh", ["-c", "trap 'sleep 0.3; echo > $0; exit' TERM; echo a; while :; do sleep 0.05; done", program.args()[0]])?)?

        PEP . $last);
    execute([$program, $mark]);
    if ($name === 'KILL') {
        for ($tries = 0; $tries < 250 && !file_exists($mark); $tries++) {
            usleep(10_000);
        }
    }
    same("it has cleaned up, {$name}", true, file_exists($mark));
}

// The guard keeps nothing of what the program had when it started: 100 MB of texts, of a list that changes and of the stack, in the script and in a piece of work.
foreach (['the script' => 'print(deep(60000, "{text.len} {all.len}", 60000))', 'a piece' => "let piece = async.start(fn() {\nlet own = \"b\".repeat(100000000)\ntime.sleep(0.01)\nhole()?\ndeep(1000, \"{own.len}\", 0)\n})\nprint(async.wait(piece)?.slice(0, 0) + \"{text.len} {all.len}\")"] as $name => $last) {
    [$output, $errors, $status] = program(<<<'PEP'
        // Goes `down` deeper than where it starts one, and further back than that.
        fn deep(left: int, text: string, down: int): string {
            if left > 0 { return deep(left - 1, text, down) + "" }
            if down > 0 { deep(down, "", 0) }
            if text == "" { return "" }
            let one = program.start("true") catch { _ -> return "not started" }
            program.wait(one) catch { _ -> return "not over" }
            text
        }
        fn rss(id: string): int { ((file.read("/proc/{id}/status") catch { _ -> "" }).lines().find(fn(line) { line.startsWith("VmRSS:") }) ?? "").replace("VmRSS:", "").replace("kB", "").trim().toInt() ?? 1000000 }
        // The room of a piece begins at a round address, and what is made later may go into the hole above it. Readers of files fill that, so the table comes below.
        fn hole() fails file.Problem { for i in 0..64 { file.open("/proc/self/status")? } }
        let text = "a".repeat(100000000)
        let mut all: list<int> = []
        for i in 0..5000000 { all.push(i) }
        deep(60000, "", 0)

        PEP . $last . "\n" . <<<'PEP'
        let ids = file.read("/proc/self/task/{program.processId()}/children")?.split(" ").filter(fn(id) { id != "" })
        // It gives back as its first step, which may come after this one.
        let start = time.milliseconds()
        while rss(ids[0]) >= 1000 && time.milliseconds() - start < 5000 { time.sleep(0.01) }
        print("{ids.len} {rss(ids[0]) < 1000}")
        PEP);
    same("the guard of {$name} is small", ["100000000 5000000\n1 true\n", '', 0], [$output, $errors, $status]);
}

// When somebody has killed the guard, the next start makes another one, which knows all that run already.
$mark = $word();
$program = $build(<<<'PEP'
    fn children(): list<string> fails file.Problem { file.read("/proc/self/task/{program.processId()}/children")?.split(" ").filter(fn(id) { id != "" }) }
    let one = program.start("sh", ["-c", "trap '' TERM; echo a; while :; do sleep 0.05; done", program.args()[0]])?
    program.nextLine(one)?
    let guard = children()?.find(fn(id) { id != "{one.id}" }) ?? "none"
    program.run("kill", ["-KILL", guard])?
    time.sleep(0.1)
    program.wait(program.start("true")?)?
    let now = children()?
    print("{now.len} {now.contains(guard)}")
    print(1 / (now.len - 2))
    PEP);
same('another guard', "2 false\n", execute([$program, $mark])[0]);
same('and it knows what runs', true, $isGone($mark, 4));

// Started by one that ignores the end of its children, as `trap '' CHLD` in a shell does.
same('the end of children ignored', ["7 7 137\n", '', 0], execute(['sh', '-c', "trap '' CHLD; exec \"\$0\"", $build(<<<'PEP'
    let first = program.run("sh", ["-c", "exit 7"])?.status
    print("{first} {program.wait(program.start("sh", ["-c", "exit 7"])?)?.status} {program.kill(program.start("sleep", ["50"])?).status}")
    PEP)]));
same('and with program.start first', ["7\n", '', 0], execute(['sh', '-c', "trap '' CHLD; exec \"\$0\"", $build('print(program.wait(program.start("sh", ["-c", "exit 7"])?)?.status)')]));
// Linux gives the number of one that is over to a stranger, before the guard has looked: all in a world of its own, where one can say which number is the next.
$program = $build("let one = program.start(\"true\")?\nlet two = program.start(\"sh\", [\"-c\", \"trap '' TERM; echo a; while :; do sleep 0.05; done\"])?\nprogram.nextLine(two)?\nfile.write(program.args()[0], \"{one.id} {two.id} {program.processId()}\\n\")?\ntime.sleep(60.0)");
$script = <<<'SH'
    "$0" "$1" & program=$!
    while ! read one two self < "$1"; do sleep 0.02; done 2> /dev/null
    for guard in $(cat /proc/$self/task/$self/children); do [ $guard = $one ] || [ $guard = $two ] || break; done
    kill -STOP $guard
    kill -KILL $program; wait $program 2> /dev/null
    while [ -e /proc/$one ]; do sleep 0.02; done
    sleep 0.1 # Linux says when one was started in hundredths of a second.
    echo $((one - 1)) > /proc/sys/kernel/ns_last_pid
    sleep 5 & stranger=$!
    kill -CONT $guard
    for i in 1 2 3 4 5 6 7 8; do sleep 0.5; [ -e /proc/$two ] || break; done
    [ -e /proc/$two ] && echo "left"
    kill -0 $stranger && echo "same number $((stranger == one)), alive"
    SH;
if (execute(['unshare', '-Urpf', '--mount-proc', 'true'])[2] === 0) {
    [$output, $errors] = execute(['timeout', '-k', '1', '30', 'unshare', '-Urpf', '--mount-proc', '--kill-child', 'bash', '-c', $script, $program, "{$directory}/" . $word()]);
    same('a stranger with the number of one that is over', ["same number 1, alive\n", ''], [$output, $errors]);
} else {
    echo "A stranger with the number of one that is over was not tried: this machine gives no process namespace.\n";
}

// The limits, with 20 in the place of 100 programs that run, and 40 in the place of 2000 that are known, in a copy of the compiler: nobody else on this machine has to
// make room for 100 processes.
$small = "{$directory}/small";
foreach (['bin', 'src', 'src/Arm64', 'src/Ast', 'src/Ir', 'src/X86', 'src/std'] as $part) {
    @mkdir("{$small}/{$part}", 0o700, true);
    foreach (array_filter(glob(__DIR__ . "/../../{$part}/*") ?: [], is_file(...)) as $file) {
        copy($file, "{$small}/{$part}/" . basename($file));
    }
}
chmod("{$small}/bin/pep", 0o700);
$library = (string) file_get_contents("{$small}/src/std/processes.pep");
$library = str_replace(['if running >= 100 {', 'if count < 2000 {'], ['if running >= 20 {', 'if count < 40 {'], $library, $count);
same('the two limits', [2, 1], [$count, substr_count($library, '"100 programs of `program.start` run already"')]);
file_put_contents("{$small}/src/std/processes.pep", $library);
same('as many as can run, and one more', ["`true`: 100 programs of `program.start` run already\n0 true\n", '', 0], execute(['timeout', '20', $build(<<<'PEP'
    let mut all: list<program.Process> = []
    for i in 0..20 { all.push(program.start("sleep", ["15"], [], "", true)?) }
    program.start("true") catch { program.Problem { command, problem } -> print("`{command}`: {problem}") }
    program.kill(all[7])
    let one = program.start("true")?
    print("{program.wait(one, 10)?.status} {all.map(fn(each) { program.kill(each).status }).all(fn(status) { status == 137 })}")
    PEP, "{$small}/bin/pep")]));
same('the oldest that is over', ["0\n", "  `true` is not known here any more. A program of `program.start` is ended with the script, the request or the `async.attempt` that started it, and only that can ask about it. Of those that are over the last 1000 are kept, and 100 MB of what they wrote.\n", 1], (static fn(array $all): array => [$all[0], preg_replace('/^\S+a\.pep:\d+:\d+/', '', $all[1]), $all[2]])(execute(['timeout', '20', $build(<<<'PEP'
    let one = program.start("true")?
    program.wait(one, 10)?
    let mut last = one
    for i in 0..39 {
        last = program.start("true", [], [], "", true)?
        program.wait(last, 10)?
    }
    print(program.wait(one)?.status)
    program.wait(program.start("true")?, 10)?
    program.wait(last)?
    program.wait(one)?
    PEP, "{$small}/bin/pep")])));

// What was printed is there while this program waits for the other.
$process = proc_open([$build("let one = program.start(\"sleep\", [\"5\"])?\nprint(\"before\")\nprogram.wait(one)?")], [1 => ['pipe', 'w']], $pipes);
[$read, $none] = [[$pipes[1]], null];
same('printed before the wait', 1, stream_select($read, $none, $none, 3));
proc_terminate($process);
proc_close($process);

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
            let _ = program.nextLine(one)? ?? break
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
        let _ = program.nextLine(one) catch { _ -> none }
        one
    }
    fn isThere(): bool { file.exists("/proc/{shared.text("id") ?? ""}") }
    fn handle(request: http.Request): http.Response {
        if request.path == "/quick" { return http.text("quick") }
        if request.path == "/line" {
            let one = begin("echo ready; sleep 1; echo late; sleep 0.3; exit 7")
            let line = program.nextLine(one) catch { _ -> none }
            let status = (program.wait(one) catch { _ -> return http.text("wrong") }).status
            return http.text("{line ?? "none"} {status}")
        }
        if request.path == "/stream" {
            return http.stream([], fn(send) {
                let one = program.start("sh", ["-c", "echo a; sleep 0.1; echo b; exec sleep 50"]) catch { _ -> return }
                shared.put("id", "{one.id}", 60)
                for i in 0..2 { send((program.nextLine(one) catch { _ -> none }) ?? "none") }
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

// Every function that a server calls can start one, and each has an end. What it needs to clean up it gets, before the answer goes out where there is one to come.
$folder = files(['a.pep' => <<<'PEP'
    fn begin(key: string) {
        let one = program.start("sh", ["-c", "trap 'sleep 0.3; echo > $0; exit' TERM; echo a; while :; do sleep 0.05; done", program.args()[0] + key]) catch { _ -> return }
        let _ = program.nextLine(one) catch { _ -> none }
        shared.put(key, "{one.id}", 60)
    }
    // It ran, had its time to clean up, and is gone, while the worker goes on.
    fn isOver(key: string): bool {
        let id = shared.text(key) ?? return false
        !file.exists("/proc/{id}") && file.exists(program.args()[0] + key)
    }
    fn serve(): http.Server {
        http.start(fn(request) {
            if request.path == "/ended" { return http.ended(http.text("ended"), fn(_, _) { begin("ended") }) }
            if request.path == "/stream" { return http.stream([], fn(send) { send("stream") }) }
            if request.path == "/cleans" { begin("cleans") }
            http.text("{1 / (request.path.len - 8)}")
        }, http.Settings {
            problem: fn(status, _) {
                begin("problem{status}")
                http.text("problem")
            },
            ended: fn(_, _) { begin("stream") },
        })
    }
    test "a handler" {
        let server = serve()
        http.get(server.address + "/cleans")?
        assert isOver("cleans")
    }
    test "http.ended" {
        let server = serve()
        assert http.get(server.address + "/ended")?.body == "ended"
        test.until(fn() { isOver("ended") })
    }
    test "ended" {
        let server = serve()
        assert http.get(server.address + "/stream")?.body == "stream"
        test.until(fn() { isOver("stream") })
    }
    test "problem" {
        let server = serve()
        assert http.get(server.address + "/mistake")?.body == "problem"
        assert isOver("problem500")
    }
    test "problem of a request that is refused" {
        let server = serve()
        let result = program.run("bash", ["-c", "exec 3<>/dev/tcp/$1/$2; printf 'nothing\r\n\r\n' >&3; cat <&3", "bash", server.address.split(":")[1].slice(2), server.address.split(":")[2]])?
        assert result.output.endsWith("problem")
        assert isOver("problem400")
    }
    PEP]);
same('every end in a server', ["ok      a handler\nok      http.ended\nok      ended\nok      problem\nok      problem of a request that is refused\n5 of 5 tests passed\n", '', 0], execute(['timeout', '60', $pep, 'test', "{$folder}/a.pep", "{$directory}/" . $word()]));

// A new version of a server: what the script of the old one has started ends, and has its two seconds. The new script starts its own.
$port = (static function (): int {
    $socket = stream_socket_server('tcp://127.0.0.1:0');

    return (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
})();
$mark = $word();
$program = $build(<<<'PEP'
    let one = program.start("sh", ["-c", "trap 'sleep 0.3; echo > $0.$$; exit' TERM; echo a; while :; do sleep 0.05; done", program.args()[1]])?
    program.nextLine(one)?
    http.serve("127.0.0.1:" + program.args()[0], fn(_) { http.text("{one.id}") })?
    PEP);
$log = "{$directory}/{$mark}.log";
$process = proc_open([$program, (string) $port, "{$directory}/{$mark}"], [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes);
$version = static function (string $before) use ($port): string {
    for ($tries = 0; $tries < 500 && (($now = (string) @file_get_contents("http://127.0.0.1:{$port}/")) === '' || $now === $before); $tries++) {
        usleep(10_000);
    }

    return $now;
};
$ids = [$version('')];
foreach ([1, 2] as $turn) {
    proc_terminate($process, SIGUSR2);
    $ids[] = $version($ids[$turn - 1]);
    for ($tries = 0; $tries < 500 && !file_exists("{$directory}/{$mark}.{$ids[$turn - 1]}"); $tries++) {
        usleep(10_000);
    }
    usleep(100_000);
    same("version {$turn}: the old one is over, and cleaned up", [false, true, true], [file_exists("/proc/{$ids[$turn - 1]}"), file_exists("{$directory}/{$mark}.{$ids[$turn - 1]}"), file_exists("/proc/{$ids[$turn]}")]);
}
proc_terminate($process, SIGTERM);
proc_close($process);
same('nothing is left of all versions', true, $isGone($mark, 4));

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
    if program.args().first() == "shared" {
        shared.join("pep-processes-test")
        program.exit(if shared.text("key") == "value" && time.now() < 1001000 { 9 } else { 8 })
    }
    print("the script {program.args().join(" ")}")
    test "itself" {
        // Should it ever be the tests again, they must not start themselves without end.
        if program.env("PEP_AGAIN") != none { return }
        assert program.wait(program.start("/proc/self/exe", ["once", "more"], ["PEP_AGAIN": "1"])?)?.output == "the script once more\n"
        assert program.run("/proc/self/exe", ["run"], "", ["PEP_AGAIN": "1"])?.output == "the script run\n"
    }
    test "what a test gives" {
        if program.env("PEP_AGAIN") != none { return }
        test.setTime(1000000)
        let again = ["PEP_AGAIN": "1"]
        shared.join("pep-processes-test")
        shared.put("key", "value", 60)
        for status in [program.wait(program.start("/proc/self/exe", ["shared"], again)?)?.status, program.run("/proc/self/exe", ["shared"], "", again)?.status] { assert status == 9 }
    }
    test "left" { program.nextLine(program.start("sh", ["-c", "trap '' TERM; echo a; while :; do sleep 0.05; done", program.args()[0]])?)? }
    test "next" { assert !program.run("sh", ["-c", "cat /proc/[0-9]*/cmdline 2> /dev/null | tr '\\0' ' '"])?.output.contains("done " + program.args()[0]) }
    PEP]);
same('in a test', ["ok      itself\nok      what a test gives\nok      left\nok      next\n4 of 4 tests passed\n", '', 0], execute(['timeout', '30', $pep, 'test', "{$folder}/a.pep", $mark]));
same('and none is left of it', true, $isGone($mark, 1));

// With almost no memory left a start fails as a mistake, wherever that comes, and leaves neither a file nor a process nor a place in memory.
same('no memory in the middle of it', ["0 1 0 true true\n", '', 0], execute(['env', '-i', 'PATH=/bin', 'timeout', '60', $build(<<<'PEP'
    fn open(): int { (file.list("/proc/self/fd") catch { _ -> [] }).len }
    fn maps(): int { (file.read("/proc/self/maps") catch { _ -> "" }).lines().len }
    let all = async.start(fn() {
        let base = "a".repeat(268369920 - 300000)
        program.wait(program.start("/bin/true")?)?
        let before = [open(), maps()]
        let mut mistakes = 0
        for step in 0..400 {
            let attempt = async.attempt(fn() {
                let pad = "b".repeat(278000 + step * 60)
                let one = program.start("/bin/true") catch { _ -> return 0 }
                pad.len + one.id
            })
            match attempt {
                Mistake -> mistakes += 1
                Done -> {}
            }
        }
        time.sleep(0.1)
        program.wait(program.start("/bin/true")?)?
        let children = file.read("/proc/self/task/{program.processId()}/children")?.split(" ").filter(fn(id) { id != "" }).len
        print("{open() - before[0]} {children} {(maps() - before[1]) / 1000} {mistakes > 0} {mistakes < 400}")
        base.len
    })
    async.wait(all)?
    PEP)]));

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

// Without a number `program.stop` waits for 10 seconds.
same('ten seconds', "137 true\n", stream_get_contents($slowly[1]));
proc_close($slow);

// Nothing is left of all that this part has started, also of a check that failed. A guard has given its environment back, but is still the same program.
$left = static function () use ($ours, $directory): array {
    $all = [];
    foreach (glob('/proc/[0-9]*') ?: [] as $folder) {
        if (basename($folder) === (string) getmypid()) {
            continue;
        }
        if (str_contains((string) @file_get_contents("{$folder}/environ"), $ours) || str_starts_with((string) @readlink("{$folder}/exe"), $directory)) {
            $all[(int) basename($folder)] = strtr((string) @file_get_contents("{$folder}/cmdline"), "\0", ' ');
        }
    }

    return $all;
};
for ($end = microtime(true) + 5; ($still = $left()) !== [] && microtime(true) < $end;) {
    usleep(50_000);
}
same('no program is left', [], array_values($still));
foreach (array_keys($still) as $id) {
    posix_kill($id, SIGKILL);
}
