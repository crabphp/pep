<?php

declare(strict_types=1);

// A database that is not there, or goes away, is something else than a wrong statement: a server answers with 503 by itself, and async.attempt says so
// in `cause`. No real database is asked. What needs one, or 30 seconds, is in tests/mysql.php and tests/fuzz-mysql.php.

use Pep\Compiler;

require __DIR__ . '/../support.php';

$source = <<<'PEP'
    fn ask(): int { mysql.one("select 1") catch { mysql.NoRow -> 0 } }

    fn cause(work: fn(): int): string {
        match async.attempt(work) { Done { value } -> "done {value}", Mistake { cause } -> "{cause}" }
    }

    fn only(work: fn(): int): int {
        let outcome = async.attempt(work)
        match outcome { Done { value } -> value, Mistake -> async.passOn(outcome) }
    }

    fn handle(request: http.Request): http.Response {
        match request.path {
            "/ask" -> http.text("{ask()}")
            "/number" -> http.text("{1 / request.body.len}")
            "/pieces" -> {
                let all = async.map([1, 2], fn(_) { ask() })
                http.text("{all.len}")
            }
            // The first mistake counts: here the one of the request itself, and that of the database only afterwards.
            "/both" -> {
                async.start(fn() {
                    time.sleep(0.05)
                    ask()
                })
                http.text("{1 / request.body.len}")
            }
            "/unheard" -> {
                async.start(fn() {
                    time.sleep(0.05)
                    ask()
                })
                http.text("never sent")
            }
            "/transaction" -> http.text("{mysql.transaction(fn() { ask() })}")
            "/attempt" -> http.text(cause(fn() { ask() }) + " " + cause(fn() { 1 / request.body.len }) + " " + cause(fn() { async.map([1], fn(_) { ask() }).len })
                + " " + cause(fn() { mysql.transaction(fn() { ask() }) }) + " " + cause(fn() { cause(fn() { ask() }).len }))
            // What an attempt has seen is over, so this one is the mistake of the handler.
            "/after" -> http.text(cause(fn() { ask() }) + "{1 / request.body.len}")
            // What was caught goes on as what it was, and with the status that it would have had.
            "/pass" -> http.text(cause(fn() { 1 / request.body.len }) + "{only(fn() { ask() })}")
            "/passWrong" -> http.text(cause(fn() { ask() }) + "{only(fn() { 1 / request.body.len })}")
            "/status" -> http.Response { status: 99 }
            "/stream" -> http.stream([], fn(send) { send("{ask()}") })
            "/late" -> http.stream([], fn(send) {
                send("first ")
                time.sleep(0.05)
                send("{ask()}")
            })
            _ -> http.Response { status: 404 }
        }
    }

    fn said(status: int, reason: string): http.Response {
        let mistake = http.mistake()
        let mut response = http.text("{status} {reason}: {if let one = mistake { one.message } else { "nothing" }}")
        if http.asked().path == "/pieces" { response.headers.push(http.Header { name: "retry-after", value: "60" }) }
        response
    }

    fn show(server: http.Server, path: string): string {
        let answer = http.get(server.address + path) catch { http.Failed { reason } -> return "{path} {reason}" }
        "{path} {answer.status} {http.headerOf(answer, "Retry-After") ?? "-"} {answer.body.trim()}"
    }

    mysql.use("mysql://a:b@{program.args()[0]}/c")
    let paths = program.args().slice(1)
    let plain = http.start(handle)
    for path in paths { print(show(plain, path)) }
    let own = http.start(handle, http.Settings { problem: said })
    for path in paths { print(show(own, path)) }
    print(cause(fn() { ask() }))
    PEP;
$run = static function (string $address, string ...$paths) use ($source, $directory): array {
    static $program = null;
    if ($program === null) {
        $program = (new Compiler($source, 'test.pep'))->with(1, false)->compile();
        is_string($program) || exit("{$program[0]->position->line}: {$program[0]->getMessage()}\n");
        file_put_contents("{$directory}/away", $program);
        chmod("{$directory}/away", 0o700);
    }

    return execute(['timeout', '60', "{$directory}/away", $address, ...$paths]);
};

// Nobody listens: the port was free a moment ago.
$listener = stream_socket_server('tcp://127.0.0.1:0');
$address = (string) stream_socket_get_name($listener, false);
fclose($listener);
$gone = 'The database cannot be reached. Does it run, and at this address?';
[$output, $errors, $status] = $run($address, '/ask', '/number', '/pieces', '/both', '/unheard', '/transaction', '/attempt', '/after', '/pass', '/passWrong', '/status', '/stream', '/late');
same('a database that is not there', <<<TEXT
    /ask 503 5 Service Unavailable
    /number 500 - Something went wrong here.
    /pieces 503 5 Service Unavailable
    /both 500 - Something went wrong here.
    /unheard 503 5 Service Unavailable
    /transaction 503 5 Service Unavailable
    /attempt 200 - Unavailable Wrong Unavailable Unavailable done 11
    /after 500 - Something went wrong here.
    /pass 503 5 Service Unavailable
    /passWrong 500 - Something went wrong here.
    /status 500 - Something went wrong here.
    /stream 503 5 Service Unavailable
    /late Answer
    /ask 503 5 503 Service Unavailable: {$gone}
    /number 500 - 500 Internal Server Error: Division by zero.
    /pieces 503 60 503 Service Unavailable: {$gone}
    /both 500 - 500 Internal Server Error: Division by zero.
    /unheard 503 5 503 Service Unavailable: {$gone}
    /transaction 503 5 503 Service Unavailable: {$gone}
    /attempt 200 - Unavailable Wrong Unavailable Unavailable done 11
    /after 500 - 500 Internal Server Error: Division by zero.
    /pass 503 5 503 Service Unavailable: {$gone}
    /passWrong 500 - 500 Internal Server Error: Division by zero.
    /status 500 - 500 Internal Server Error: The status 99 is not one of 200 to 599.
    /stream 503 5 503 Service Unavailable: {$gone}
    /late Answer
    Unavailable

    TEXT, preg_replace('/^The status 99 is not one of 200 to 599\.\n/m', '', $output));

// One that answers, and then something happens. It says the same to everybody.
$frame = static fn(array $packets): string => implode('', array_map(static fn(string $packet): string => substr(pack('V', strlen($packet)), 0, 3) . "\1{$packet}", $packets));
$text = static fn(string $text): string => chr(strlen($text)) . $text;
$refused = static fn(int $code, string $text, string $state = '#HY000'): string => "\xFF" . pack('v', $code) . $state . $text;
$hello = "\x0A8.4.9\0" . pack('V', 7) . 'saltsalt' . "\0\xFF\xF7\xFF\2\0\xFF\x81\x15" . str_repeat("\0", 10) . "saltsaltsalt\0mysql_native_password\0";
$ok = "\0\0\0\2\0\0\0";
$prepared = "\0" . pack('Vvv', 1, 0, 0) . "\0\0\0";
$column = "\3def" . str_repeat("\1a", 3) . $text('1') . "\0" . "\x0C" . pack('vVCvC', 255, 100, 8, 0, 0) . "\0\0";
foreach ([
    'closes at once' => [[], 503, 'Unavailable'],
    'closes when it hears the password' => [[[$hello]], 503, 'Unavailable'],
    'closes when it hears the statement' => [[[$hello], [$ok]], 503, 'Unavailable'],
    'closes in the middle of an answer' => [[[$hello], [$ok], [$prepared], ["\1", $column]], 503, 'Unavailable'],
    'has no room' => [[[$refused(1040, 'Too many connections', '')]], 503, 'Unavailable'],
    'has no room for this user' => [[[$hello], [$refused(1203, 'User a already has more than max_user_connections')]], 503, 'Unavailable'],
    'stops' => [[[$hello], [$ok], [$refused(1053, 'Server shutdown in progress')]], 503, 'Unavailable'],
    'has ended the connection' => [[[$hello], [$ok], [$prepared], [$refused(4031, 'The client was disconnected by the server because of inactivity.')]], 503, 'Unavailable'],
    // Those are mistakes of who has set it up, or has written the statement: trying again changes nothing.
    'knows another password' => [[[$hello], [$refused(1045, "Access denied for user 'a'@'localhost'", '#28000')]], 500, 'Wrong'],
    'has no such database' => [[[$hello], [$refused(1049, "Unknown database 'c'", '#42000')]], 500, 'Wrong'],
    'is none' => [[["HTTP/1.1 400 Bad Request\r\n"]], 500, 'Wrong'],
    'does not know the column' => [[[$hello], [$ok], [$refused(1054, "Unknown column 'a'", '#42S22')]], 500, 'Wrong'],
    'has a deadlock' => [[[$hello], [$ok], [$prepared], ...array_fill(0, 3, [$refused(1213, 'Deadlock found', '#40001')])], 500, 'Wrong'],
] as $name => [$answers, $expected, $cause]) {
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    $isRefusal = $answers !== [] && !in_array($answers[count($answers) - 1][0], [$hello, $ok, "\1"], true);
    $child = pcntl_fork();
    if ($child === 0) {
        // As many as come, one after another. The test ends it.
        while (true) {
            $socket = @stream_socket_accept($listener, 60);
            if ($socket === false) {
                posix_kill(posix_getpid(), SIGKILL);
            }
            foreach ($answers as $index => $packets) {
                if ($index > 0 && (string) fread($socket, 100_000) === '') {
                    break;
                }
                @fwrite($socket, $frame($packets));
            }
            // After a refusal it first gives the program time to read that, as closing takes back what was not read yet.
            stream_set_timeout($socket, 0, 200_000);
            $isRefusal && fread($socket, 100_000);
            fclose($socket);
        }
    }
    [$output] = $run((string) stream_socket_get_name($listener, false), '/ask');
    posix_kill($child, SIGKILL);
    pcntl_waitpid($child, $state);
    fclose($listener);
    $lines = explode("\n", $output);
    same("a database that {$name}", [$expected === 503 ? '/ask 503 5 Service Unavailable' : '/ask 500 - Something went wrong here.', "/ask {$expected} " . ($expected === 503 ? '5' : '-') . " {$expected}", $cause], [$lines[0], implode(' ', array_slice(explode(' ', $lines[1] ?? ''), 0, 4)), $lines[2] ?? '']);
}
