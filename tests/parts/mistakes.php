<?php

declare(strict_types=1);

// program.mistake: a mistake with words of one's own, and its cause. That of the database is in away.php.

require __DIR__ . '/../support.php';

foreach ([
    'ends a script' => ["print(\"before\")\nif program.args().len == 0 { program.mistake(\"No {1 + 1}\") }\nprint(\"never\")", ["before\n", "test.pep:2:30  No 2\n", 1]],
    'the cause changes nothing for a script' => ['program.mistake("Gone", async.Cause.Unavailable)', ['', "test.pep:1:1  Gone\n", 1]],
    'wherever a value is wanted' => ["fn f(n: int?): int { n ?? program.mistake(\"none\") }\nfn g(n: int): string { match n { 1 -> \"one\", _ -> program.mistake(\"{n} is too much\") } }\nprint(\"{f(3)} {g(1)}\")\nprint(g(2))", ["3 one\n", "test.pep:2:51  2 is too much\n", 1]],
    // What makes the message has called the library in another line.
    'its own line' => ["program.mistake(\"a\" +\n    crypto.sha256(\"\").slice(0, 2) + \"\\nb\")", ['', "test.pep:1:1  ae3\nb\n", 1]],
    'as a value' => ["let stop: fn(string, async.Cause): never = program.mistake\nstop(\"x\", async.Cause.Wrong)", ['', "test.pep:2:1  x\n", 1]],
    'TimeOver is refused, and nothing is lost' => ['program.mistake("The queue.", async.Cause.TimeOver)', ['', "test.pep:1:1  `program.mistake` cannot have the cause `TimeOver`, which says that the time of an `async.attempt` was over. Take `async.Cause.Unavailable` when trying again later makes sense. The mistake was: The queue.\n", 1]],
] as $name => [$source, $expected]) {
    same("a mistake: {$name}", $expected, program($source));
}

$told = <<<'PEP'
    fn told<T>(outcome: async.Outcome<T>): string {
        match outcome { Done -> "done", Mistake { message, file, line, column, cause } -> "{file}:{line}:{column} {cause} {message.slice(0, 30)} {message.len}" }
    }
    fn stop(cause: async.Cause): int { program.mistake("My words", cause) }

    PEP;
modes('a mistake in an attempt', $told . <<<'PEP'
    print(told(async.attempt(fn() { stop(async.Cause.Wrong) })))
    print(told(async.attempt(fn() { stop(async.Cause.Unavailable) })))
    // Of a piece, and the first one counts.
    print(told(async.attempt(fn() { async.map([1], fn(_) { stop(async.Cause.Unavailable) }) })))
    print(told(async.attempt(fn() {
        async.start(fn() {
            time.sleep(0.01)
            stop(async.Cause.Unavailable)
        })
        stop(async.Cause.Wrong)
    })))
    // Passed on it stays what it was, and one that was heard of is over.
    print(told(async.attempt(fn() {
        let first = async.attempt(fn() { stop(async.Cause.Unavailable) })
        match first { Done { value } -> value, Mistake -> async.passOn(first) }
    })))
    print(told(async.attempt(fn() {
        let _ = async.attempt(fn() { stop(async.Cause.Unavailable) })
        stop(async.Cause.Wrong)
    })))
    print(told(async.attempt(fn() { stop(async.Cause.TimeOver) })).slice(0, 20))
    // The first 4 KB, with the place in them.
    print(told(async.attempt(fn(): int { program.mistake("x".repeat(5000)) })))
    PEP, implode("\n", ['test.pep:4:36 Wrong My words 8', 'test.pep:4:36 Unavailable My words 8', 'test.pep:4:36 Unavailable My words 8', 'test.pep:4:36 Wrong My words 8', 'test.pep:4:36 Unavailable My words 8', 'test.pep:4:36 Wrong My words 8', 'test.pep:4:36 Wrong ', 'test.pep:27:38 Wrong ' . str_repeat('x', 30) . ' 4080', '']));

// In a server without a database: the status, what the client hears, and what `problem` gets.
$folder = files([
    'queue.pep' => "pub fn ask(cause: async.Cause): string {\n    program.mistake(\"The queue is not there.\", cause)\n}\n",
    'app.pep' => <<<'PEP'
        use "queue"
        fn handle(request: http.Request): http.Response {
            match request.path {
                "/away" -> http.text(queue.ask(async.Cause.Unavailable))
                "/wrong" -> http.text(queue.ask(async.Cause.Wrong))
                "/piece" -> {
                    async.start(fn() { queue.ask(async.Cause.Unavailable) })
                    http.text("never sent")
                }
                "/heard" -> {
                    let _ = async.attempt(fn() { queue.ask(async.Cause.Unavailable) })
                    http.text("{1 / request.body.len}")
                }
                "/stream" -> http.stream([], fn(send) { send(queue.ask(async.Cause.Unavailable)) })
                _ -> http.text("fine")
            }
        }
        fn problem(status: int, reason: string): http.Response {
            let mistake = http.mistake() ?? return http.text("none")
            http.text("{status} {mistake.message} {mistake.file.endsWith("queue.pep")} {mistake.line}")
        }
        fn asked(server: http.Server, path: string): string fails http.Failed {
            let answer = http.get(server.address + path)?
            "{answer.status} {http.headerOf(answer, "Retry-After") ?? "-"} {answer.body.trim()}"
        }
        test "the server answers" {
            let server = http.start(handle)
            assert asked(server, "/away")? == "503 5 Service Unavailable"
            assert asked(server, "/wrong")? == "500 - Something went wrong here."
            assert asked(server, "/piece")? == "503 5 Service Unavailable"
            assert asked(server, "/heard")? == "500 - Something went wrong here."
            assert asked(server, "/stream")? == "503 5 Service Unavailable"
            assert asked(server, "/")? == "200 - fine"
        }
        test "the program answers" {
            let server = http.start(handle, http.Settings { problem })
            assert asked(server, "/away")? == "503 5 503 The queue is not there. true 2"
            assert asked(server, "/wrong")? == "500 - 500 The queue is not there. true 2"
        }
        test "it ends a test" { program.mistake("My words") }
        PEP,
]);
[$output, $errors, $status] = execute([PHP_BINARY, '-n', __DIR__ . '/../../bin/pep', 'test', "{$folder}/app.pep"]);
same('a mistake in servers and tests', ["ok      the server answers\nok      the program answers\nFAILED  it ends a test\n2 of 3 tests passed\n", "{$folder}/app.pep:40:25  My words\n", 1], [$output, $errors, $status]);
