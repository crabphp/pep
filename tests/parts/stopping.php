<?php

declare(strict_types=1);

// program.stopping: a script that hears a signal, finishes what it does and ends by itself.

use Pep\Compiler;

require __DIR__ . '/../support.php';

/**
 * Runs a program, sends it signals once it has printed "on", and says what it printed, its status and whether it was quick.
 *
 * @param list<int> $signals
 * @param list<string> $before What starts it.
 * @return array{string, int, bool}
 */
function told(string $source, array $signals, array $before = [], int $checking = 0, float $limit = 1.5): array
{
    global $directory;
    static $count = 0;
    $program = (new Compiler($source, 'test.pep', $checking))->compile();
    if (is_array($program)) {
        return [$program[0]->position->line . ': ' . $program[0]->getMessage(), -1, false];
    }
    $file = "{$directory}/told" . $count++;
    file_put_contents($file, $program);
    chmod($file, 0o700);
    $process = proc_open([...$before, $file], [1 => ['file', "{$file}.out", 'w'], 2 => ['file', "{$file}.err", 'w']], $pipes);
    for ($try = 0; $try < 500 && !str_contains((string) file_get_contents("{$file}.out"), "on\n"); $try++) {
        usleep(10_000);
    }
    usleep(30_000);
    $from = microtime(true);
    foreach ($signals as $signal) {
        proc_terminate($process, $signal);
        usleep(100_000);
    }
    for ($try = 0; $try < 800 && ($state = proc_get_status($process))['running']; $try++) {
        usleep(10_000);
    }
    $took = microtime(true) - $from;
    if ($state['running']) {
        proc_terminate($process, SIGKILL);
    }
    $status = $state['signaled'] ? 128 + $state['termsig'] : $state['exitcode'];
    proc_close($process);

    return [file_get_contents("{$file}.out"), $status, $took < $limit];
}

$loop = <<<'PEP'
    let mut done = 0
    print("on")
    while !program.stopping() {
        done += 1
        time.sleep(20)
    }
    print("over {done}")
    PEP;
foreach ([SIGTERM, SIGINT, SIGHUP] as $signal) {
    same("a loop that sleeps, and the signal {$signal}", ["on\nover 1\n", 0, true], told($loop, [$signal]));
}
same('a program that does not ask ends as always', ["on\n", 143, true], told("print(\"on\")\ntime.sleep(20)\nprint(\"never\")", [SIGTERM]));
same('one that nohup has started', ["on\nover 1\n", 0, true], told($loop, [SIGHUP, SIGTERM], ['nohup']));
foreach ([0, 2] as $checking) {
    // It is in the middle of a job that calculates, one that sleeps, another program and others in pieces.
    same("the job is finished first ({$checking})", ["on\nsum true\nslept true\nprogram done\nstopping true\n", 0, false], told(<<<'PEP'
        fn work(): int {
            let from = time.milliseconds()
            let mut sum = 0
            while time.milliseconds() - from < 300 { for i in 0..1000 { sum += "text {i}".len } }
            sum
        }
        print("on")
        while !program.stopping() {
            print("sum {work() > 0}")
            // One sleep comes back early, as it could be that of the loop, which has asked.
            time.sleep(20)
            let from = time.milliseconds()
            time.sleep(0.4)
            print("slept {time.milliseconds() - from >= 400}")
            print("program {(program.run("sh", ["-c", "sleep 0.9; echo done"]) catch { _ -> program.exit(1) }).output.trim()}")
        }
        print("stopping {program.stopping()}")
        PEP, [SIGTERM], checking: $checking, limit: 1.2));
    // The pause of a job is whole, and so is one of a piece that never asked. The lanes have asked.
    same("pieces hear it too, and their work does not ({$checking})", ["on\n5 lanes, 5 jobs, whole true, beside true, asked true, later true\n", 0, true], told(<<<'PEP'
        fn lane(i: int): int {
            let mut jobs = 0
            while !program.stopping() {
                let outcome = async.attempt(fn() {
                    let from = time.milliseconds()
                    time.sleep(if i % 2 == 0 { 0.7 } else { 0.02 })
                    time.milliseconds() - from >= if i % 2 == 0 { 700 } else { 20 } })
                match outcome { Done { value } -> { if value { jobs = 1 } }, Mistake -> {} }
                time.sleep(30)
            }
            jobs
        }
        let beside = async.start(fn() {
            let from = time.milliseconds()
            time.sleep(0.6)
            time.milliseconds() - from >= 600 })
        let asked = async.start(fn(): list<bool> {
            let from = time.milliseconds()
            if program.stopping() { return [] }
            time.sleep(30)
            let early = time.milliseconds() - from < 3000
            let next = time.milliseconds()
            time.sleep(0.2)
            [early, time.milliseconds() - next >= 200] })
        async.start(fn() { print("on")
            true })
        let all = async.map([1, 2, 3, 4, 5], lane)
        let seen = async.wait(asked)
        print("{all.len} lanes, {all.sum()} jobs, whole {all.all(fn(jobs) { jobs == 1 })}, beside {async.wait(beside)}, asked {seen[0]}, later {seen[1]}")
        PEP, [SIGTERM], checking: $checking));
}
same('a second one ends it at once', ["on\n", 130, true], told("print(\"on\")\nwhile !program.stopping() { time.sleep(0.01) }\nwhile true { }", [SIGTERM, SIGINT]));
same('also of the same kind, in the middle of a sleep', ["on\nstill here\n", 143, true], told("print(\"on\")\nwhile !program.stopping() { time.sleep(20) }\nprint(\"still here\")\ntime.sleep(20)", [SIGTERM, SIGTERM]));
same('a sleep that has just begun', ["on\nover\n", 0, true], told("print(\"on\")\nlet from = time.milliseconds()\nif !program.stopping() {\nwhile time.milliseconds() - from < 400 { }\ntime.sleep(20) }\nprint(\"over\")", [SIGTERM]));

// The loop of a worker, whose signal comes in the middle of a job that has pauses, and in the moment before it sleeps itself.
same('the pauses of an attempt are whole, and the loop ends at once', ["on\npaused true true\nover\n", 0, true], told(<<<'PEP'
    fn job(): bool {
        let from = time.milliseconds()
        time.sleep(0.3)
        time.sleep(0.3)
        time.milliseconds() - from >= 600
    }
    let first = async.attempt(fn() { true })
    print("on")
    while !program.stopping() {
        match async.attempt(job) { Done { value } -> print("paused {value} {program.args().len == 0}"), Mistake -> {} }
        time.sleep(20)
    }
    print("over")
    PEP, [SIGTERM]));
same('a script that names it and has not asked sleeps on', ["on\ntrue true\n", 0, true], told(<<<'PEP'
    let from = time.milliseconds()
    print("on")
    time.sleep(0.5)
    print("{time.milliseconds() - from >= 500} {program.stopping()}")
    PEP, [SIGTERM]));

// Signals in the middle of everything else change nothing: the frame of one goes to a stack of its own.
same('in the middle of deep calls', ["on\n1500000 true\n", 0, true], told(<<<'PEP'
    fn deep(n: int, a: int, b: int, c: int, d: int, e: int, f: int, g: int, h: int, i: int, j: int, k: int, l: int, m: int, o: int, p: int, q: int, r: int, s: int, t: int, u: int, v: int): int {
        if n == 0 { return a + b + c + d + e + f + g + h + i + j + k + l + m + o + p + q + r + s + t + u + v }
        deep(n - 1, b, c, d, e, f, g, h, i, j, k, l, m, o, p, q, r, s, t, u, v, a)
    }
    print("on")
    let mut sum = 0
    let mut isRight = true
    while !program.stopping() || sum < 1500000 {
        let one = deep(1000, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21)
        isRight = isRight && one == 231
        sum = (sum + 1500).min(1500000)
    }
    print("{sum} {isRight}")
    PEP, [SIGTERM]));

// A server that takes any port says which one it got, and to the program too, which can ask it from there.
[$output, $status] = told(<<<'PEP'
    let name = "it"
    http.serve("localhost:0", fn(request) { http.text("hello from {request.path}") }, http.Settings { ready: fn(address) {
        print("{name} is at {address}")
        async.start(fn() { true })
        print("on")
    } })?
    PEP, [SIGTERM], limit: 3);
same('the port that it got', [1, 0], [preg_match('~^Listening on (http://localhost:[1-9]\d+)\nit is at \1\non\n$~D', $output), $status ?: ($output === '' ? 1 : 0)]);
same('a mistake in what is called then', ["Listening on http://127.0.0.1:PORT\n", "test.pep:1:103  Division by zero.\n", 1], array_map(static fn(mixed $one): mixed => is_string($one) ? preg_replace('/:\d{4,5}\n/', ":PORT\n", $one) : $one, program('http.serve("127.0.0.1:0", fn(request) { http.text("") }, http.Settings { ready: fn(address) { print(1 / (address.len / 1000)) } })?')));

// In a handler it is about the server. In a test, a worker as a script beside it.
$folder = files(['worker.pep' => <<<'PEP'
    print("Waiting")
    while !program.stopping() { time.sleep(10) }
    print("Bye")
    PEP, 'a.pep' => <<<'PEP'
    fn get(url: string): string { (http.get(url) catch { _ -> return "gone" }).body }
    test "a handler that waits" {
        let server = http.start(fn(request) {
            let from = time.milliseconds()
            if request.path == "/sleep" {
                time.sleep(0.4)
                return http.text("{program.stopping()} {time.milliseconds() - from >= 400}")
            }
            while !program.stopping() && request.path != "/" { time.sleep(20) }
            http.text("{program.stopping()} {time.milliseconds() - from < 5000}")
        })
        assert http.get(server.address)?.body == "false true"
        let two = ["/wait", "/sleep"].map(fn(path) { async.start(fn() { get(server.address + path) }) })
        time.sleep(0.1)
        http.stop(server)
        assert two.map(fn(one) { async.wait(one) }) == ["true true", "true true"]
    }
    test "a worker" {
        let worker = test.start("worker")
        while !test.output(worker).contains("Waiting") { time.sleep(0.01) }
        let result = test.stop(worker, 2)
        assert result.output == "Waiting\nBye\n"
        assert result.status == 0
        assert !program.stopping()
    }
    PEP]);
[$output, $errors, $status] = execute([PHP_BINARY, __DIR__ . '/../../bin/pep', 'test', "{$folder}/a.pep"]);
same('in handlers and tests', ["ok      a handler that waits\nok      a worker\n2 of 2 tests passed\n", 0], [$output . ($status === 0 ? '' : $errors), $status]);
