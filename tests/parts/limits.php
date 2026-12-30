<?php

declare(strict_types=1);

// Time limits for work: async.wait and async.attempt with seconds. Each kind of wait that can be ended, what is given back then, and what is not
// ended. The database is one that this file plays, so none is needed.

use Pep\Compiler;

require __DIR__ . '/../support.php';
require __DIR__ . '/../ports.php';

$start = <<<'PEP'
    error Gone { name: string }
    let zero = [0][0]
    fn told<T>(outcome: async.Outcome<T>): string {
        match outcome {
            Done -> "done"
            Mistake { message, line, cause } -> match cause { TimeOver -> "over {line}", Wrong -> "wrong {line} {message}", Unavailable -> "away {line} {message}" }
        }
    }
    fn within(since: int, most: int): string { if time.milliseconds() - since < most { "soon" } else { "after {time.milliseconds() - since} ms" } }

    PEP;
// The first line of what comes after it.
$first = substr_count($start, "\n") + 1;

foreach ([
    'waiting with a limit' => [<<<'PEP'
        fn find(name: string): string fails Gone { time.sleep(0.05)
            if name == "" { fail Gone { name: "nobody" } }
            name + "!" }
        let one = async.start(fn() { time.sleep(0.05)
            ["a" + "b", "c"] })
        print((async.wait(one, 0.001) ?? []).len)
        print((async.wait(one, 0) ?? ["none"])[0])
        print((async.wait(one, 5) ?? []).join("+"))
        print((async.wait(one, 0) ?? []).join("+") + async.wait(one).join("-"))
        let two = async.start(fn() { find("")? })
        let three = async.start(fn() { find("Dau")? })
        print(async.wait(two, 0.001) catch { Gone { name } -> name } ?? "not yet")
        print(async.wait(two, 5) catch { Gone { name } -> name } ?? "not yet")
        print(async.wait(three, 5)? ?? "not yet")
        // Nothing can be missing twice.
        let four = async.start(fn(): int? { none })
        print(async.wait(four, 5) ?? -1)
        let five = async.start(fn(): int? { 5 })
        print(async.wait(five, 5) ?? -1)
        // Several wait for the same one, and only some of them as long as it takes.
        let slow = async.start(fn() { time.sleep(0.05)
            7 })
        print(async.map([0.0, 0.001, 5.0, 0.002, 5.0], fn(seconds) { async.wait(slow, seconds) ?? 0 }).sum())
        // It lets the others go on, so one that asks again and again hears of it.
        let mut rounds = 0
        let last = async.start(fn() { for i in 0..5 { time.sleep(0) }
            true })
        while async.wait(last, 0) == none { rounds += 1 }
        print(rounds > 0 && rounds < 20)
        PEP, "0\nnone\nab+c\nab+cab-c\nnot yet\nnobody\nDau!\n-1\n5\n14\ntrue\n"],
    'an attempt with a limit' => [<<<'PEP'
        let since = time.milliseconds()
        print(told(async.attempt(fn() { time.sleep(5) }, 0.02)))
        print(told(async.attempt(fn() { time.sleep(0.001) }, 5)))
        print(told(async.attempt(fn() { time.sleep(5) }, 0)))
        print(told(async.attempt(fn() { 1 / zero }, 5)))
        print(match async.attempt(fn() { "a" + "b" }, 0) { Done { value } -> value, Mistake -> "never" })
        let limit: float? = none
        print(told(async.attempt(fn() { time.sleep(0.03) }, limit)))
        fn failing(): int fails Gone { fail Gone { name: "x" + "y" } }
        print(match async.attempt(fn() { failing()? }, 5) catch { Gone { name } -> { print(name)
            async.Outcome.Done { value: 0 } } } { Done -> "failed", Mistake -> "never" })
        // Work that only calculates comes to its end, and other work goes on until it waits.
        let end = time.milliseconds() + 15
        print(match async.attempt(fn() { let mut n = 0
            while time.milliseconds() < end { n += 1 }
            n > 0 }, 0.001) { Done { value } -> "{value}", Mistake -> "never" })
        print(told(async.attempt(fn() { let from = time.milliseconds()
            while time.milliseconds() < from + 15 { }
            time.sleep(0)
            print("never") }, 0.001)))
        print(within(since, 2000))
        PEP, 'over ' . $first + 1 . "\ndone\nover " . $first + 3 . "\nwrong " . $first + 4 . " Division by zero.\nab\ndone\nxy\nfailed\ntrue\nover " . $first + 18 . "\nsoon\n"],
    'attempts in each other' => [<<<'PEP'
        fn slow(): int { time.sleep(5)
            1 }
        fn one(): string {
            let inner = async.attempt(fn() { slow() }, 0.01)
            time.sleep(0.001)
            "went on after {told(inner)}"
        }
        fn say(outcome: async.Outcome<string>): string { match outcome { Done { value } -> value, Mistake { message, cause } -> "{message} {cause == async.Cause.TimeOver}" } }
        print(say(async.attempt(fn() { one() }, 5)))
        // The time of the outer one is over first: nobody comes back from the inner one, whatever that was given.
        print(say(async.attempt(fn() { let inner = async.attempt(fn() { slow() }, 5)
            print("never")
            told(inner) }, 0.02)))
        print(say(async.attempt(fn() { let inner = async.attempt(fn() { slow() })
            print("never")
            told(inner) }, 1.0 / 64)))
        print(say(async.attempt(fn() { let mut tries = 0
            while tries < 1000 { let inner = async.attempt(fn() { slow() }, 0.01)
                tries += 1 }
            "all of them" }, 0.035)))
        // Passed on, it is the same.
        print(say(async.attempt(fn() { let inner = async.attempt(fn() { slow() }, 0.01)
            async.passOn(inner) }, 5)))
        print(say(async.attempt(fn() { let inner = async.attempt(fn() { slow() }, 0.01)
            async.passOn(inner) })))
        PEP, 'went on after over ' . $first . "\n" . implode('', array_map(static fn(string $seconds): string => "This still waited when the time of its `async.attempt` was over: {$seconds} seconds. true\n", ['0.02', '0.015625', '0.035', '0.01', '0.01']))],
    'pieces of the work, and of others' => [<<<'PEP'
        let since = time.milliseconds()
        let own = async.start(fn() { time.sleep(0.5)
            "of the script" })
        print(told(async.attempt(fn() { async.map([1, 2, 3], fn(n) { time.sleep(5)
            n }).sum() }, 0.01)))
        print(told(async.attempt(fn() { async.map([1, 2, 3, 4, 5, 6], fn(n) { time.sleep(if n > 4 { 5.0 } else { 0.001 })
            n }, 2).sum() }, 0.03)))
        print(told(async.attempt(fn() { let deep = async.start(fn() { async.wait(async.start(fn() { time.sleep(5)
            1 })) })
            async.wait(deep) }, 0.01)))
        // Nobody asks for it, but it is waited for.
        print(told(async.attempt(fn() { async.start(fn() { time.sleep(5)
            1 })
            2 }, 0.01)))
        // One of somebody else only is not waited for any more.
        print(told(async.attempt(fn() { async.wait(own) }, 0.01)))
        print(told(async.attempt(fn() { async.wait(own, 5) }, 0.01)))
        print(match async.attempt(fn() { async.wait(own, 0.001) ?? "not yet" }, 5) { Done { value } -> value, Mistake -> "never" })
        // Whoever has caught something in a piece hears of it all the same.
        print(told(async.attempt(fn() { async.map([1, 2], fn(n) { told(async.attempt(fn() { time.sleep(5) })) }) }, 0.01)))
        print(async.wait(own))
        print(told(async.attempt(fn() { shared.wait("number", 0, 60) }, 0.01)))
        shared.add("number", 1, 60)
        print(shared.wait("number", 0, 60))
        print(within(since, 2000))
        PEP, implode("\n", ['over ' . $first + 3, 'over ' . $first + 5, 'over ' . $first + 7, 'over ' . $first + 11, 'over ' . $first + 15, 'over ' . $first + 16, 'not yet', 'over ' . $first + 19, 'of the script', 'over ' . $first + 21, '1', 'soon']) . "\n"],
    'at the same moment' => [<<<'PEP'
        // Whichever is first, it is one of the two, and the value is whole.
        let all = async.map(0..600, fn(n) {
            let seconds = (n % 30).toFloat() / 10000
            match async.attempt(fn() { time.sleep(0.0015)
                ["{n}", "x".repeat(n)] }, seconds) { Done { value } -> value[0] == "{n}" && value[1].len == n, Mistake { cause } -> cause == async.Cause.TimeOver }
        }, 40)
        print(all.all(fn(isRight) { isRight }))
        let waited = async.map(0..600, fn(n) {
            let piece = async.start(fn() { time.sleep(0.0015)
                "{n}" })
            async.wait(piece, (n % 30).toFloat() / 10000) ?? async.wait(piece) == "{n}"
        }, 40)
        print(waited.all(fn(isRight) { isRight }))
        PEP, "true\ntrue\n"],
] as $name => [$source, $expected]) {
    $source = str_replace('async.wait(piece, (n % 30).toFloat() / 10000) ?? async.wait(piece) == "{n}"', '(async.wait(piece, (n % 30).toFloat() / 10000) ?? async.wait(piece)) == "{n}"', $source);
    modes($name, $start . $source, $expected);
}

// What is wrong.
$range = static fn(string $who, string $seconds): string => "The seconds of `{$who}` can be 0 to 86400, which is a day. This was {$seconds}.";
foreach ([
    'less than no time' => ["let a = async.start(fn() { 1 })\nprint(async.wait(a, -1) ?? 0)", ['', "test.pep:2:7  {$range('async.wait', '-1.0')}\n", 1]],
    'more than a day' => ["let o = async.attempt(fn() { 1 }, 86401)", ['', "test.pep:1:9  {$range('async.attempt', '86401.0')}\n", 1]],
    'a failure after the wait' => ["error Bad\nlet a = async.start(fn() { time.sleep(0.01)\nif 1 == 1 { fail Bad }\n\"a\" })\nprint(async.wait(a, 0)? ?? \"not yet\")", ["not yet\n", "test.pep:2:9  This work has failed, and nobody has waited for it: Bad. Take its result with `async.wait`, and a `?` or a `catch`.\n", 1]],
    'a mistake in another piece' => ["let zero = [0][0]\nlet a = async.start(fn() { time.sleep(1)\n1 })\nasync.start(fn() { time.sleep(0.01)\n1 / zero })\nwhile async.wait(a, 0.002) == none { }\nprint(\"never\")", ['', "test.pep:5:3  Division by zero.\n", 1]],
    'three values' => ['let a = async.start(fn() { 1 })' . "\nasync.wait(a, 1, 2)", ['', 'refused: `async.wait` takes 1 or 2 values, and got 3.', -1]],
    'a text' => ['let a = async.start(fn() { 1 })' . "\nprint(async.wait(a, \"1\") ?? 0)", ['', 'refused: `async.wait` needs a `float`, and this is a `string`.', -1]],
    'what may be missing' => ['let a = async.start(fn() { 1 })' . "\nlet b: int = async.wait(a, 1)", null],
    'a failure that nobody handles' => ["error Bad\nlet a = async.start(fn() { if 1 == 2 { fail Bad }\n1 })\nprint(async.wait(a, 1) ?? 0)", null],
] as $name => [$source, $expected]) {
    $got = program($source);
    if ($expected === null) {
        same("{$name}: a word about it", true, $got[2] !== 0 && preg_match('/' . ['what may be missing' => 'this is an `int\?`', 'a failure that nobody handles' => 'Bad'][$name] . '/', $got[1]) === 1);
    } else {
        same($name, $expected, $got);
    }
}

// The time of a test is moved, and a limit takes the real one.
$folder = files(['a.pep' => <<<'PEP'
    test "the time of a test" {
        let since = time.milliseconds()
        let outcome = async.attempt(fn() { test.forward(3600)
            time.sleep(0.02)
            "all" }, 5)
        assert outcome == async.Outcome.Done { value: "all" }
        let piece = async.start(fn() { time.sleep(0.05)
            1 })
        test.forward(3600)
        assert async.wait(piece, 0.001) == none
        assert async.wait(piece, 5) == 1
        test.setTime(0)
        match async.attempt(fn() { time.sleep(5) }, 0.01) { Done -> { assert false }, Mistake { cause } -> { assert cause == async.Cause.TimeOver } }
        assert time.milliseconds() - since < 2000
    }
    PEP]);
[$output, $errors, $status] = execute([PHP_BINARY, __DIR__ . '/../../bin/pep', 'test', "{$folder}/a.pep"]);
same('in a test', ["ok      the time of a test\n1 of 1 tests passed\n", 0], [$output . ($status === 0 ? '' : $errors), $status]);

/** Compiles this, and gives the place of the program. */
$built = static function (string $source, int $checking = 0) use ($directory): string {
    static $count = 0;
    $program = (new Compiler($source, 'test.pep', $checking))->compile();
    is_string($program) || exit("{$program[0]->position->line}: {$program[0]->getMessage()}\n");
    $place = "{$directory}/limits" . $count++;
    file_put_contents($place, $program);
    chmod($place, 0o700);

    return $place;
};

// What work can hold when its time is over, each many times, with the files and the children of the process counted. The server takes calls and says nothing, or
// only the head of an answer.
$silent = stream_socket_server('tcp://127.0.0.1:0', $code, $why, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['socket' => ['backlog' => 4000]]));
$folder = files(['lines' => "one\ntwo\n"]);
$port = free_port();
$place = $built($start . str_replace(['FOLDER', 'SILENT', 'SERVER'], [$folder, 'http://' . stream_socket_get_name($silent, false), "http://127.0.0.1:{$port}"], <<<'PEP'
    fn files(): int { (file.list("/proc/self/fd") catch { _ -> program.exit(1) }).len }
    fn text(of: string): string { file.read(of) catch { _ -> "" } }
    fn body(url: string): string { (http.get(url) catch { http.Failed { problem } -> return problem }).body }
    let since = time.milliseconds()
    let wait = async.attempt(fn() { shared.wait("none", 0, 0) })
    fn held(name: string, times: int, work: fn()) {
        let before = files()
        let mut wrong = ""
        for i in 0..times {
            let outcome = async.attempt(fn() { work() }, 0.004)
            if !told(outcome).startsWith("over") { wrong = told(outcome) }
        }
        print("{name} {files() - before} {wrong}")
    }
    held("sleep", 20, fn() { time.sleep(5) })
    held("call", 20, fn() { print(body("SILENT/")) })
    held("head", 20, fn() { print(body("SERVER/head")) })
    held("pause", 20, fn() { let a = http.send(http.Call { url: "http://127.0.0.1:1/", retries: 5, pause: 5 }) catch { _ -> return }
        print(a.status) })
    held("open", 20, fn() { let a = http.open(http.Call { url: "SILENT/" }) catch { _ -> return }
        print(a.status) })
    held("read", 20, fn() { let a = http.open(http.Call { url: "SERVER/head" }) catch { _ -> return }
        while (http.read(a) catch { _ -> "wrong" }) != none { }
        print("never") })
    held("download", 20, fn() { let a = http.download(http.Call { url: "SERVER/head" }, "FOLDER/loaded") catch { _ -> return }
        print(a.status) })
    held("lock", 20, fn() { file.lock("FOLDER/a") catch { _ -> {} }
        let reader = file.open("FOLDER/lines") catch { _ -> return }
        async.wait(async.start(fn() { file.lock("FOLDER/b") catch { _ -> {} }
            time.sleep(5)
            1 })) })
    held("writer", 20, fn() { let writer = file.create("FOLDER/made") catch { _ -> return }
        file.put(writer, "half") catch { _ -> return }
        time.sleep(5)
        file.finish(writer) catch { _ -> return } })
    held("run", 5, fn() { let done = program.run("sleep", ["7.25"]) catch { program.Problem { problem } -> { print(problem)
        return } }
        print(done.status) })
    held("closed", 5, fn() { let done = program.run("sh", ["-c", "exec sleep 7.25 >/dev/null 2>&1"]) catch { _ -> return }
        print(done.status) })
    held("input", 5, fn() { let done = program.run("sleep", ["7.25"], "x".repeat(300000)) catch { _ -> return }
        print(done.status) })
    held("before", 5, fn() { let from = time.milliseconds()
        while time.milliseconds() < from + 8 { }
        let done = program.run("touch", ["FOLDER/touched"]) catch { _ -> return } })
    print((file.list("FOLDER") catch { _ -> [] }).sorted().join(" "))
    print(text("/proc/self/task/{program.processId()}/children").trim() == "")
    // What it gives back is there for others at once.
    file.lock("FOLDER/a")?
    file.lock("FOLDER/b")?
    file.unlock("FOLDER/a")
    // One that hears TERM can finish, and only then it goes on.
    print(told(async.attempt(fn() { program.run("sh", ["-c", "trap 'echo finished > FOLDER/said; exit 0' TERM; while true; do sleep 0.01; done"]) catch { _ -> program.Result { status: 1, output: "", errors: "" } } }, 0.1)))
    print(text("FOLDER/said").trim())
    // Its own limits stay failures.
    print(match async.attempt(fn() { program.run("sleep", ["5"], "", [], 100, 1) catch { program.Problem { problem } -> return problem }
        "never" }, 60) { Done { value } -> value, Mistake -> "mistake" })
    print(match async.attempt(fn() { let a = http.send(http.Call { url: "SILENT/", seconds: 1 }) catch { http.Failed { problem } -> return problem }
        "never" }, 60) { Done { value } -> value, Mistake -> "mistake" })
    // Only after what comes at the same time as the end.
    print(body("SERVER/fast"))
    // A `defer` does not run.
    let _ = async.attempt(fn() { defer { print("never") }
        time.sleep(5) }, 0.001)
    print(within(since, 9000))
    PEP), 0);
$other = $built(str_replace('PORT', (string) $port, <<<'PEP'
    http.serve("127.0.0.1:PORT", fn(request) {
        if request.path == "/fast" { return http.text("fast") }
        http.stream([], fn(send) { send("some")
            time.sleep(1)
            send("more") })
    })?
    PEP));
$server = proc_open([$other], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
register_shutdown_function(static function () use ($server): void {
    proc_terminate($server, 9);
});
for ($i = 0; $i < 200 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(10_000);
}
$at = static fn(int $line): int => $first + $line;
$expected = array_map(static fn(string $name): string => "{$name} 0 ", ['sleep', 'call', 'head', 'pause', 'open', 'read', 'download', 'lock', 'writer', 'run', 'closed', 'input', 'before']);
array_push($expected, 'a.lock b.lock lines made', 'true', 'over ' . $at(52), 'finished', 'it still ran after 1 second, and was stopped', 'There was no complete answer within 1 seconds.', 'fast', 'soon');
same('what is held is given back', [implode("\n", $expected) . "\n", '', 0], execute(['timeout', '60', $place]));

// A database that answers as the statement says: `slow` after 0.3 seconds, `never` not at all, `rows` without an end. It writes down what each connection asked.
$listener = stream_socket_server('tcp://127.0.0.1:0');
$played = static function (string $source, float $hello = 0) use ($listener, $built, $start, $directory): array {
    $source = str_replace('DATABASE', 'mysql://a:b@' . stream_socket_get_name($listener, false) . '/c', $source);
    $process = proc_open(['timeout', '30', $built($start . $source)], [1 => ['file', "{$directory}/played", 'w'], 2 => ['file', "{$directory}/wrong", 'w']], $pipes);
    $connections = [];
    $log = $done = [];
    $frame = static fn(int $number, string $packet): string => substr(pack('V', strlen($packet)), 0, 3) . chr($number) . $packet;
    $answer = static function (int $id, string $asked) use (&$connections, &$log, $frame): void {
        $c = &$connections[$id];
        $sql = substr($asked, 1);
        if ($asked[0] === "\x16") {
            $c['sql'] = $sql;
            $c['later'][] = [0, $frame(1, "\0" . pack('Vvv', 1, 0, 0) . "\0\0\0")];
            return;
        }
        $sql = $asked[0] === "\x17" ? $c['sql'] : $sql;
        $asked[0] === "\x17" || $asked[0] === "\3" ? $log[$id][] = $sql : null;
        if ($sql === 'rows') {
            $c['later'][] = [0, $frame(1, "\1") . $c['column'](2)];
            $c['endless'] = true;
            return;
        }
        if ($sql === 'many rows') {
            $c['later'][] = [0, $frame(1, "\1") . $c['column'](2) . str_repeat($frame(4, "\0\0" . pack('P', 5)), 30_000) . $frame(5, "\xFE\0\0" . chr(2 + $c['open']) . "\0\0\0")];
            return;
        }
        $c['open'] = match (true) { $sql === 'start transaction' => 1, $sql === 'commit', $sql === 'rollback' => 0, default => $c['open'] };
        if (!str_contains($sql, 'never')) {
            $c['later'][] = [str_contains($sql, 'slow') || ($sql === 'commit' && ($log[$id][1] ?? '') === 'update late') ? 0.3 : 0, $frame(1, "\0\1\0" . chr(2 + $c['open']) . "\0\0\0")];
        }
    };
    while (proc_get_status($process)['running']) {
        $read = [$listener, ...array_column($connections, 'socket')];
        $write = $except = null;
        $isBusy = array_any($connections, static fn(array $c): bool => $c['endless']);
        @stream_select($read, $write, $except, 0, $isBusy ? 0 : 5000);
        foreach ($read as $socket) {
            if ($socket === $listener) {
                $new = stream_socket_accept($listener);
                stream_set_blocking($new, false);
                $column = static fn(int $number): string => $frame($number, "\3def" . str_repeat("\1a", 3) . "\2id\0\x0C" . pack('vVCvC', 255, 100, 8, 0, 0) . "\0\0");
                $connections[(int) $new] = ['socket' => $new, 'in' => '', 'sql' => '', 'open' => 0, 'isIn' => false, 'endless' => false, 'out' => '', 'column' => $column, 'later' => [
                    [$hello, $frame(0, "\x0A8.4.9\0" . pack('V', 7) . "saltsalt\0\xFF\xF7\xFF\2\0\xFF\x81\x15" . str_repeat("\0", 10) . "saltsaltsalt\0mysql_native_password\0")],
                ]];
                $log[(int) $new] = [];
                continue;
            }
            $id = (int) $socket;
            $bytes = fread($socket, 100_000);
            if ($bytes === '' || $bytes === false) {
                fclose($socket);
                $done[] = implode(', ', [...$log[$id], 'closed']);
                unset($connections[$id], $log[$id]);
                continue;
            }
            $connections[$id]['in'] .= $bytes;
            while (strlen($in = $connections[$id]['in']) >= 4 && strlen($in) >= 4 + $size = unpack('V', substr($in, 0, 3) . "\0")[1]) {
                $connections[$id]['in'] = substr($in, 4 + $size);
                if ($connections[$id]['isIn']) {
                    $answer($id, substr($in, 4, $size));
                } else {
                    $connections[$id]['isIn'] = true;
                    $connections[$id]['later'][] = [0, $frame(2, "\0\0\0\2\0\0\0")];
                }
            }
        }
        foreach ($connections as $id => &$c) {
            foreach ($c['later'] as $index => &$later) {
                // Its time begins when the loop first sees it.
                $later[2] ??= microtime(true) + $later[0];
                if (microtime(true) >= $later[2]) {
                    $c['out'] .= $later[1];
                    unset($c['later'][$index]);
                }
            }
            unset($later);
            if ($c['endless'] && $c['later'] === [] && $c['out'] === '') {
                $c['out'] = str_repeat($frame(4, "\0\0" . pack('P', 5)), 2000);
            }
            $c['out'] = substr($c['out'], (int) @fwrite($c['socket'], $c['out']));
        }
        unset($c);
    }
    proc_close($process);

    return [file_get_contents("{$directory}/played") . preg_replace('/^test.pep:/', '', (string) file_get_contents("{$directory}/wrong")), [...$done, ...array_values(array_map(static fn(array $all): string => implode(', ', [...$all, 'closed']), $log))]];
};
$run = <<<'PEP'
    fn ask(sql: mysql.Sql): int { (mysql.run(sql) catch { mysql.Duplicate -> return -1 }).changed }
    mysql.use("DATABASE", 1)

    PEP;
$at = static fn(int $line): int => $first + 2 + $line;
foreach ([
    'an answer that does not come' => [<<<'PEP'
        print(told(async.attempt(fn() { ask("update one never") }, 0.05)))
        print(ask("update two"))
        PEP, "over {$first}\n1\n", ['update one never, closed', 'update two, closed']],
    'the first word of the database' => ['print(told(async.attempt(fn() { ask("update one") }, 0.05)))', "over {$first}\n", ['closed'], 0.3],
    // The only connection is with another one, and is there for the next when that has done its work.
    'a connection that is not free' => [<<<'PEP'
        let slow = async.start(fn() { ask("update slow one") })
        print(told(async.attempt(fn() { ask("update two") }, 0.05)))
        print(told(async.attempt(fn() { async.map([1, 2, 3], fn(_) { ask("update three") }) }, 0.05)))
        print(async.wait(slow) + async.wait(async.start(fn() { ask("update four") })))
        print(mysql.connections().busy)
        PEP, "over {$first}\nover {$first}\n2\n0\n", ['update slow one, update four, closed']],
    'a transaction that waits for something else' => [<<<'PEP'
        print(told(async.attempt(fn() { mysql.transaction(fn() { ask("update one")
            time.sleep(5) }) }, 0.05)))
        print(ask("update two"))
        PEP, "over {$at(1)}\n1\n", ['start transaction, update one, rollback, closed', 'update two, closed']],
    'a transaction that waits for an answer' => [<<<'PEP'
        print(told(async.attempt(fn() { mysql.transaction(fn() { ask("update one never") }) }, 0.05)))
        print(ask("update two"))
        PEP, "over {$first}\n1\n", ['start transaction, update one never, closed', 'update two, closed']],
    // Nobody would know whether it was done.
    'a commit comes to its end' => [<<<'PEP'
        print(told(async.attempt(fn() { mysql.transaction(fn() { ask("update late") }) }, 0.1)))
        PEP, "done\n", ['start transaction, update late, commit, closed']],
    'and is not begun when it is too late' => [<<<'PEP'
        print(told(async.attempt(fn() { mysql.transaction(fn() { let end = time.milliseconds() + 30
            let done = ask("update one")
            while time.milliseconds() < end { }
            done }) }, 0.02)))
        PEP, "over 0\n", ['start transaction, update one, rollback, closed']],
    // The transaction goes on without what the attempt did, and so the answer is waited for.
    'an attempt in a transaction' => [<<<'PEP'
        print(mysql.transaction(fn() {
            let first = ask("update one")
            let outcome = async.attempt(fn() { ask("update slow two") + ask("update never three") }, 0.05)
            let other = async.attempt(fn() { ask("update four")
                time.sleep(5) }, 0.05)
            "{first} {told(outcome)} {told(other)} {ask("update five")}"
        }))
        PEP, "1 over {$first} over {$at(4)} 1\n", ['start transaction, update one, savepoint pep_1, update slow two, rollback to savepoint pep_1, savepoint pep_1, update four, rollback to savepoint pep_1, update five, commit, closed']],
    // All of it is in the one whose time is over.
    'a transaction with attempts, in an attempt' => [<<<'PEP'
        print(told(async.attempt(fn() { mysql.transaction(fn() {
            let inner = async.attempt(fn() { ask("update one never") })
            print("never")
        }) }, 0.05)))
        print(ask("update two"))
        PEP, "over {$at(1)}\n1\n", ['start transaction, savepoint pep_1, update one never, closed', 'update two, closed']],
    // They are read to their end, as the transaction needs the connection.
    'many rows in an attempt in a transaction' => [<<<'PEP'
        struct Row { id: int }
        print(mysql.transaction(fn() {
            let outcome = async.attempt(fn() { mysql.each("many rows", fn(row: Row) { let end = time.microseconds() + 200
                while time.microseconds() < end { } }) }, 0.05)
            "{told(outcome)} {ask("update one")}"
        }))
        PEP, "over {$at(3)} 1\n", ['start transaction, savepoint pep_1, many rows, rollback to savepoint pep_1, update one, commit, closed']],
    'rows without an end' => [<<<'PEP'
        struct Row { id: int }
        print(told(async.attempt(fn() { mysql.each("rows", fn(row: Row) { if row.id != 5 { print("wrong") } }) }, 0.05)))
        print(ask("update two"))
        PEP, "over {$at(1)}\n1\n", ['rows, closed', 'update two, closed']],
] as $name => $case) {
    [$output, $log] = $played($run . $case[0], $case[3] ?? 0);
    same("{$name}: what the program says", $case[1], $output);
    same("{$name}: what the database hears", $case[2], $log);
}

// A server. Its clients read nothing for a while, and what they get at last is whole.
$port = free_port();
$place = $built($start . str_replace('PORT', (string) $port, <<<'PEP'
    fn files(): int { (file.list("/proc/self/fd") catch { _ -> [] }).len }
    http.serve("127.0.0.1:PORT", fn(request) {
        match request.path {
            "/stream" -> http.stream([], fn(send) {
                let mut rounds = 0
                while rounds < 3 {
                    let outcome = async.attempt(fn() { while true { send("[" + "x".repeat(20000) + "]") } }, 0.05)
                    if told(outcome).startsWith("over") { rounds += 1 } else { break }
                }
                shared.add("rounds", rounds, 60)
                send("end")
            })
            "/rounds" -> http.text("{shared.count("rounds")}")
            "/late" -> {
                let outcome = async.attempt(fn() { time.sleep(5)
                    "never" }, 0.02)
                match outcome { Done { value } -> http.text(value), Mistake -> async.passOn(outcome) }
            }
            "/wait" -> {
                let piece = async.start(fn() { time.sleep(0.05)
                    "at last" })
                http.text((async.wait(piece, 0.005) ?? "not yet") + " " + async.wait(piece))
            }
            // Longer than all that fits into the connection.
            "/long" -> http.stream([], fn(send) {
                let _ = async.attempt(fn() { send("[" + "x".repeat(20000000) + "]") }, 0.05)
                shared.add("rounds", 1, 60)
                send("end")
            })
            "/files" -> http.text("{files()}")
            _ -> http.text(told(async.attempt(fn() { time.sleep(5) }, 0.005)))
        }
    })?
    PEP));
// One worker.
$process = proc_open(['taskset', '-c', processors(), $place], [1 => ['file', "{$directory}/log", 'w'], 2 => ['file', "{$directory}/log", 'w']], $pipes);
register_shutdown_function(static function () use ($process): void {
    proc_terminate($process, 9);
});
for ($i = 0; $i < 200 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(10_000);
}
$get = static function (string $path) use ($port): string {
    $socket = fsockopen('127.0.0.1', $port);
    fwrite($socket, "GET {$path} HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
    return (string) stream_get_contents($socket);
};
$bodyOf = static fn(string $answer): string => substr($answer, (int) strpos($answer, "\r\n\r\n") + 4);
$since = microtime(true);
same('in a handler', ['over ' . $first + 30, 'not yet at last'], [$bodyOf($get('/')), $bodyOf($get('/wait'))]);
same('passed on in a handler', ['HTTP/1.1 500', true], [substr($get('/late'), 0, 12), str_contains((string) file_get_contents("{$directory}/log"), 'was over: 0.02 seconds.')]);
$before = $bodyOf($get('/files'));
$socket = fsockopen('127.0.0.1', $port);
fwrite($socket, "GET /stream HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
usleep(500_000);
same('nobody reads, and the stream goes on', '3', $bodyOf($get('/rounds')));
$left = $bodyOf((string) stream_get_contents($socket, 50_000_000));
$body = '';
while (preg_match('/^([0-9a-f]+)\r\n/i', $left, $found) === 1) {
    $size = (int) hexdec($found[1]);
    $body .= substr($left, strlen($found[0]), $size);
    $left = substr($left, strlen($found[0]) + $size + 2);
}
same('what the client gets is whole', ['', 1, true], [$left, preg_match('/^(?:\[x{20000}\])+end$/D', $body), strlen($body) > 100_000]);
$socket = fsockopen('127.0.0.1', $port);
fwrite($socket, "GET /long HTTP/1.0\r\n\r\n");
usleep(500_000);
same('nobody reads a long text', '4', $bodyOf($get('/rounds')));
$long = $bodyOf((string) stream_get_contents($socket, 50_000_000));
same('and it is whole', [20_000_005, '[x', 'x]end'], [strlen($long), substr($long, 0, 2), substr($long, -5)]);
same('nothing is left open', $before, $bodyOf($get('/files')));
same('and none of it took long', true, microtime(true) - $since < 5);
