<?php

declare(strict_types=1);

// A part of mysql.php: how many connections a worker may open, how many it has, and what happens when none gets free in time.

$use = static fn(int $most): string => 'mysql.use("' . strtr($address, ['\\' => '\\\\', '"' => '\\"']) . "\", {$most})\n";
$source = <<<'PEP'
    fn now(): string {
        let all = mysql.connections()
        "{all.busy} of {all.open} of {all.most}"
    }
    fn sleep(seconds: float): string {
        let slept: int = mysql.one("select sleep(?)", seconds) catch { mysql.NoRow -> 9 }
        "{slept}"
    }

    PEP;
foreach ([0, 2] as $checking) {
    [$output, $errors, $status] = program($source . "print(now())\n" . $use(2) . <<<'PEP'
        print(now())
        let start = time.milliseconds()
        let during = async.map([1, 2, 3, 4, 5], fn(i) {
            if i < 5 { return sleep(0.2) }
            time.sleep(0.1)
            now()
        })
        print(during.join(", "))
        print(time.milliseconds() - start >= 400)
        print(now())
        // Each request starts as a copy of the script, but its connections are its own.
        let server = http.start(fn(_) {
            let before = now()
            sleep(0.0)
            http.text("{before}, {now()}")
        }, http.Settings {}, 1)
        print(http.get(server.address)?.body)
        print(http.get(server.address)?.body)
        print(now())
        PEP, $checking);
    same("how many connections there are ({$checking})", ["0 of 0 of 10\n0 of 0 of 2\n0, 0, 0, 0, 2 of 2 of 2\ntrue\n0 of 2 of 2\n0 of 0 of 2, 1 of 1 of 2\n0 of 1 of 2, 1 of 1 of 2\n0 of 2 of 2\n", 0], [$output, $status]);
}
foreach ([0, -1, 1001] as $most) {
    same("a worker with {$most}", ['', "test.pep:2:1  The connections of `mysql.use` are how many each worker opens at most, and can be 1 to 1000. This is {$most}.\n", 1], program($use($most)));
}
same('before a database is known', "0 of 0 of 0\n", (static function () use ($source): string {
    return (string) shell_exec(escapeshellarg(build("{$source}print(now())\nif false { mysql.use(\"\") }")));
})());

// The only one is busy for 13 seconds, and who wants it waits for 10, on a clock that counts whole seconds.
[$output, $errors, $status] = program($source . $use(1) . <<<'PEP'
    let server = http.start(fn(request) { http.text(sleep(if request.path == "/long" { 13.0 } else { 0.0 })) }, http.Settings {}, 1)
    let answers = async.map(["/long", "/short", "own long", "own short"], fn(which) {
        if which.startsWith("/") {
            if which == "/short" { time.sleep(0.5) }
            let answer = http.get(server.address + which) catch { http.Failed { problem } -> return problem }
            return "{answer.status} {http.headerOf(answer, "Retry-After") ?? "-"} {answer.body.trim()}"
        }
        if which == "own short" { time.sleep(0.5) }
        match async.attempt(fn() { sleep(if which == "own long" { 13.0 } else { 0.0 }) }) {
            Done { value } -> value
            Mistake { message, cause } -> "{cause}: {message}"
        }
    })
    for answer in answers { print(answer) }
    PEP);
same('nothing gets free in time', ["200 - 0\n503 5 Service Unavailable\n0\nUnavailable: No connection to the database was free for 10 seconds. The only one of this worker is busy.\n", 0], [$output, $status]);

// A connection that is gone in a transaction: before an `async.attempt` in it asks, while that works, and without one. The outer attempt hears which kind it was.
foreach ([0, 2] as $checking) {
    [$output, $errors, $status] = program(<<<'PEP'
        fn end(id: int) {
            async.wait(async.start(fn() { mysql.run(mysql.raw("kill {id}")) catch { mysql.Duplicate -> mysql.Done { changed: 0, id: 0 } } }))
            time.sleep(0.05)
        }
        fn set() { mysql.run("set @a = 1") }
        fn own(): int { mysql.one("select connection_id()") catch { mysql.NoRow -> 0 } }
        for way in ["before", "in it", "alone", "wrong"] {
            let outcome = async.attempt(fn() {
                mysql.transaction(fn() {
                    let id = own()
                    if way == "before" || way == "alone" { end(id) }
                    if way == "alone" { set() }
                    let inner = async.attempt(fn() {
                        set()
                        if way == "in it" { end(id) }
                        if way == "wrong" { mysql.run("set nothing = 1") }
                    })
                    if way == "wrong" { mysql.run("set nothing = 1") }
                    match inner { Done -> "done", Mistake { cause } -> "{cause}" }
                })
            })
            match outcome { Done { value } -> print(value), Mistake { cause, message } -> print("{way}: {cause} {message.slice(0, 26)}") }
        }
        PEP, $checking);
    same("a transaction that loses its connection ({$checking})", ["before: Unavailable MySQL has ended the transa\nin it: Unavailable At the end of a transactio\nalone: Unavailable The database closed the co\nwrong: Wrong MySQL: Unknown system vari\n", 0], [$output, $status]);
}
