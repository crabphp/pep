<?php

declare(strict_types=1);

// A part of http.php: who the client is, for a handler that asks, and what the program says where the server answers by
// itself. The servers have one processor and so one worker, in which connections take the places of those that were closed.

$source = <<<'PEP'
    fn who(): string {
        let client = http.client()
        "{client.address}:{client.port}"
    }

    fn handle(request: http.Request): http.Response {
        if request.path == "/slow" {
            let before = who()
            let hash = crypto.hashPassword("a")
            print("{request.query} {before} {who()} {hash.len}")
        }
        http.text(who())
    }

    test "nobody sent it" {
        assert who() == "127.0.0.1:0"
        assert handle(http.Request {}).body == "127.0.0.1:0"
    }

    print("before {who()}")
    http.serve("ADDRESS", handle)?
    PEP;
/** @return array{resource, string} A connection from this address, and its name as Linux has it. */
$from = static function (string $address, int $port): array {
    $context = stream_context_create(['socket' => ['bindto' => "{$address}:0"]]);
    $socket = stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 3, STREAM_CLIENT_CONNECT, $context) ?: throw new RuntimeException($message);
    stream_set_timeout($socket, 5);

    return [$socket, (string) stream_socket_get_name($socket, false)];
};
/** @param list<string> $before What stands before the program when it is started. @return array{resource, int} The server and its port. */
$start = static function (string $source, int $checking, array $before = []) use ($directory): array {
    $port = free_port();
    $program = (new Pep\Compiler(str_replace('ADDRESS', "127.0.0.1:{$port}", $source), 'answers.pep', $checking))->compile();
    if (is_array($program)) {
        throw new RuntimeException("answers.pep:{$program[0]->position->line}: {$program[0]->getMessage()}");
    }
    file_put_contents("{$directory}/answers", $program);
    chmod("{$directory}/answers", 0o700);
    $answers = proc_open(['taskset', '-c', processors(), ...$before, "{$directory}/answers"], [1 => ['file', "{$directory}/answers.log", 'w'], 2 => ['file', "{$directory}/answers.log", 'a']], $pipes);
    for ($try = 0; $try < 100 && !@fsockopen('127.0.0.1', $port); $try++) {
        usleep(20_000);
    }

    return [$answers, $port];
};
$stop = static function ($answers) use ($directory): string {
    proc_terminate($answers);
    for ($try = 0; $try < 250 && proc_get_status($answers)['running']; $try++) {
        usleep(20_000);
    }
    unlink("{$directory}/answers");

    return (string) file_get_contents("{$directory}/answers.log");
};
foreach (['as it is' => 0, 'with junk in freed memory' => 2] as $kind => $checking) {
    [$answers, $port] = $start($source, $checking);
    $right = 0;
    $all = [];
    for ($i = 0; $i < 200; $i++) {
        $all[] = [$socket, $name] = $from('127.0.' . intdiv($i, 100) . '.' . ($i % 100 + 1), $port);
        fwrite($socket, $get('/'));
    }
    foreach ($all as [$socket, $name]) {
        $right += (response($socket)[2] ?? null) === $name ? 1 : 0;
    }
    same("each request knows its client, {$kind}", 200, $right);
    fwrite($all[7][0], $get('/') . $get('/'));
    same("also a later one on the same connection, {$kind}", [$all[7][1], $all[7][1]], [response($all[7][0])[2], response($all[7][0])[2]]);
    // One leaves while its request waits, and the next gets its place. As it leaves an answer that it did not read, Linux
    // says at once that nobody is there any more.
    [$gone, $first] = $from('127.0.0.77', $port);
    fwrite($gone, $get('/') . $get('/slow?gone'));
    usleep(50_000);
    fclose($gone);
    usleep(50_000);
    [$next, $second] = $from('127.0.0.78', $port);
    fwrite($next, $get('/slow?next'));
    same("the one after a client that left, {$kind}", $second, response($next)[2] ?? null);
    $all = [];
    usleep(300_000);
    $log = (string) file_get_contents("{$directory}/answers.log");
    same("who left is still who it was, {$kind}", ["gone {$first} {$first} 60", "next {$second} {$second} 60"], [strtok((string) strstr($log, 'gone '), "\n"), strtok((string) strstr($log, 'next '), "\n")]);
    same("outside of a server, {$kind}", 1, preg_match('/^before 127\.0\.0\.1:0$/m', $log));
    $stop($answers);
}
file_put_contents("{$directory}/answers.pep", $source);
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../bin/pep') . ' test ' . escapeshellarg("{$directory}/answers.pep") . ' 2>&1', $lines, $status);
same('in a test', 0, $status);

// The program gives the answers where the server has to make one itself.
$source = <<<'PEP'
    struct Wrong { status: int, reason: string, client: string }

    // Lets others go first, without working for long.
    fn turned(): string { if crypto.checkPassword("", "$2y$06$abcdefghijklmnopqrstuu5s2v8.iXieOjg/.AySBTTZIIVFJeBui") { "" } else { "turned" } }

    fn wrong(status: int, reason: string): http.Response {
        let mut response = http.json(json.write(Wrong { status, reason, client: http.client().address }))
        response.headers.push(http.Header { name: "Access-Control-Allow-Origin", value: "https://shop.example" })
        if status == 413 || status == 500 { response.body += turned() }
        if status == 414 { response.headers = [response.headers[status]] }
        if status == 417 { response.body = turned() + response.body.slice(0, crypto.random(2, 1)) }
        if status == 431 { response.headers.push(http.Header { name: "a b", value: "c" }) }
        if status == 501 { program.exit(1) }
        response
    }

    fn handle(request: http.Request): http.Response {
        let all = [turned()]
        if request.path == "/mistake" { return http.text(all[request.query.len + 1]) }
        if request.path == "/header" { return http.Response { headers: [http.Header { name: "a", value: "b\nc" }] } }
        if request.path == "/slow" { return http.text(crypto.hashPassword("a")) }
        http.text("right {request.query}")
    }

    http.serve("ADDRESS", handle, http.Settings { bodyLimit: 1000, log: true, problem: wrong })?
    PEP;
$given = static fn(int $status, string $reason, string $more = '', string $client = '127.0.0.1'): array => [$status, 'application/json', 'https://shop.example', json_encode(['status' => $status, 'reason' => $reason, 'client' => $client]) . $more];
$plain = static fn(int $status, string $text): array => [$status, 'text/plain; charset=utf-8', null, "{$text}\n"];
$seen = static fn(?array $response): ?array => $response === null ? null : [$response[0], $response[1]['content-type'] ?? null, $response[1]['access-control-allow-origin'] ?? null, $response[2]];
$cases = [
    '400' => ["GET / HTTP/1.1\r\n\r\n", $given(400, 'Bad Request')],
    '400 without a first line' => ["nonsense\r\n\r\n", $given(400, 'Bad Request')],
    '413, which waits' => [$post('/large', str_repeat('a', 1001)), $given(413, 'Content Too Large', 'turned')],
    '505' => ["GET / HTTP/2.0\r\n\r\n", $given(505, 'HTTP Version Not Supported')],
    'a mistake in it' => ['GET /' . str_repeat('a', 9000) . " HTTP/1.1\r\n\r\n", $plain(414, 'URI Too Long')],
    'a mistake in it after waiting' => [$get('/', "Expect: gold\r\n"), $plain(417, 'Expectation Failed')],
    'a header that cannot be' => [$get('/', str_repeat('A: ' . str_repeat('b', 100) . "\r\n", 700)), $plain(431, 'Request Header Fields Too Large')],
    'program.exit in it' => [$get('/', "Transfer-Encoding: gzip\r\n"), $plain(501, 'Not Implemented')],
    'a mistake of the handler' => [$get('/mistake'), $given(500, 'Internal Server Error', 'turned')],
    'a header of the handler that cannot be' => [$get('/header'), $given(500, 'Internal Server Error', 'turned')],
    'what is right' => [$get('/?a'), [200, 'text/plain; charset=utf-8', null, 'right a']],
];
foreach (['as it is' => 0, 'with junk in freed memory' => 2] as $kind => $checking) {
    [$answers, $port] = $start($source, $checking);
    foreach ($cases as $name => [$bytes, $expected]) {
        same("the answer of the program: {$name}, {$kind}", $expected, $seen(ask($bytes, $port)));
    }
    $head = connect($port);
    fwrite($head, "HEAD /mistake HTTP/1.1\r\nHost: x\r\n\r\n" . $get('/?next'));
    same("for HEAD without its body, {$kind}", [500, 'https://shop.example', 'right next'], [($r = response($head, true))[0], $r[1]['access-control-allow-origin'] ?? null, response($head)[2] ?? null]);
    // Many at once, each after a right one and a mistake, so that they wait for each other in one worker.
    $wrong = [];
    for ($round = 0; $round < 3; $round++) {
        $all = [];
        for ($i = 0; $i < 220; $i++) {
            $all[] = [$socket, , $name] = [...$from('127.0.1.' . ($i + 1), $port), array_keys($cases)[$i % count($cases)]];
            @fwrite($socket, $get("/?{$i}") . $get('/mistake') . $cases[$name][0]);
        }
        foreach ($all as $i => [$socket, , $name]) {
            $client = '127.0.1.' . ($i + 1);
            $expected = [[200, 'text/plain; charset=utf-8', null, "right {$i}"], $given(500, 'Internal Server Error', 'turned', $client), array_replace($cases[$name][1], [3 => str_replace('127.0.0.1', $client, $cases[$name][1][3])])];
            $got = [$seen(response($socket)), $seen(response($socket)), $seen(response($socket))];
            if ($got !== $expected) {
                $wrong[] = [$name, $expected, $got];
            }
        }
        // Some leave at once.
        for ($i = 0; $i < 50; $i++) {
            $socket = connect($port);
            fwrite($socket, $get('/') . array_values($cases)[$i % count($cases)][0]);
        }
    }
    same("many at once, {$kind}", [], array_slice($wrong, 0, 1));
    $log = $stop($answers);
    same("they are in the log, {$kind}", [true, true, true], [str_contains($log, 'Z POST /large 413 '), str_contains($log, 'Z GET /mistake 500 '), str_contains($log, 'Z - - 400 ')]);
    same("the worker goes on, and nothing is left behind, {$kind}", [false, false], [str_contains($log, 'A worker ended'), str_contains($log, 'left owned memory')]);
}
// No room for more tasks than a few. One is kept for the answer that says so. While that waits as well, the plain one has to do.
$limit = 2 * 2 ** 36 + 2 ** 32 + 2 ** 27 + 3 * 2 ** 29 + 2 ** 28;
[$answers, $port] = $start(str_replace('if status == 413', "if status == 503 && http.header(http.asked(), \"Host\") != \"x\" { program.exit(1) }\n        if status == 503 || status == 413", $source), 0, ['prlimit', "--as={$limit}"]);
for ($round = 0; $round < 3; $round++) {
    $all = [];
    for ($i = 0; $i < 6; $i++) {
        $all[] = $socket = connect($port);
        fwrite($socket, $get($i < 2 ? '/slow' : '/'));
        usleep(10_000 * ($i < 2 ? 1 : 0));
    }
    $all = array_map(static fn(mixed $socket): ?array => $seen(response($socket)), $all);
    $statuses = array_column($all, 0);
    sort($statuses);
    same("two find a task, round {$round}", [200, 200, 503, 503, 503, 503], $statuses);
    same("the others hear it from the program, or at least in short, round {$round}", [true, true], [in_array($given(503, 'Service Unavailable', 'turned'), $all, true), in_array($plain(503, 'Service Unavailable'), $all, true)]);
}
$stop($answers);

// What the program can know of the request then.
$source = <<<'PEP'
    fn wrong(status: int, reason: string): http.Response {
        // First others go on, and then it asks: the place where requests are read has others by then.
        let turn = crypto.checkPassword("", "$2y$06$abcdefghijklmnopqrstuu5s2v8.iXieOjg/.AySBTTZIIVFJeBui")
        let asked = http.asked()
        http.json(json.write([asked.method, asked.path, asked.query, asked.head, "{asked.body.len}", http.header(asked, "Origin") ?? "none"]))
    }
    fn handle(request: http.Request): http.Response {
        if request.path == "/mistake" { return http.text([""][request.body.len]) }
        http.text("{http.asked() == request}")
    }
    print("before {http.asked() == http.Request { method: "", path: "" }}")
    http.serve("ADDRESS", handle, http.Settings { bodyLimit: 1000, problem: wrong })?
    PEP;
$origin = "Origin: https://a.example\r\n";
$head = "Host: x\r\nX: a\tb\r\n";
$known = static fn(int $status, string ...$all): array => [$status, [...$all, ...array_slice(['', '', '', '', '0', 'none'], count($all))]];
$cases = [
    'a length that is too large, before the rest' => ["POST /a?b=1 HTTP/1.1\r\nContent-Length: 1001\r\n{$head}{$origin}\r\n", $known(413, 'POST', '/a', 'b=1', "Content-Length: 1001\r\n{$head}{$origin}", '0', 'https://a.example')],
    'chunks that are too large' => ["POST /a HTTP/1.1\r\n{$head}Transfer-Encoding: chunked\r\n{$origin}\r\n3E9\r\n" . str_repeat('a', 1001) . "\r\n0\r\n\r\n", $known(413, 'POST', '/a', '', "{$head}Transfer-Encoding: chunked\r\n{$origin}", '0', 'https://a.example')],
    'an expectation after chunks' => ["POST /a HTTP/1.1\r\n{$head}Transfer-Encoding: chunked\r\nExpect: gold\r\n{$origin}\r\n", $known(417, 'POST', '/a', '', "{$head}Transfer-Encoding: chunked\r\nExpect: gold\r\n{$origin}", '0', 'https://a.example')],
    'another encoding' => ["PUT /? HTTP/1.1\r\nTransfer-Encoding: gzip\r\n{$head}\r\n", $known(501, 'PUT', '/', '', "Transfer-Encoding: gzip\r\n{$head}")],
    // The lines that are right, up to the first that is not.
    'a head without its end' => ["POST /a HTTP/1.1\r\nContent-Length: 1001\r\n{$origin}", $known(413, 'POST', '/a', '', "Content-Length: 1001\r\n{$origin}", '0', 'https://a.example')],
    'a head that ends in a line' => ["POST /a HTTP/1.1\r\nContent-Length: 1001\r\nOrigin: https", $known(413, 'POST', '/a', '', "Content-Length: 1001\r\n")],
    'a head that ends in the end of a line' => ["POST /a HTTP/1.1\r\nContent-Length: 1001\r\nOrigin: https\r", $known(413, 'POST', '/a', '', "Content-Length: 1001\r\n")],
    'something wrong after the length' => ["POST /a HTTP/1.1\r\nContent-Length: 1001\r\n{$origin}a b: c\r\nX: a\r\n\r\n", $known(413, 'POST', '/a', '', "Content-Length: 1001\r\n{$origin}", '0', 'https://a.example')],
    'two lengths' => ["POST /a HTTP/1.1\r\nContent-Length: 5\r\n{$origin}Content-Length: 6\r\nX: a\r\n\r\n", $known(400, 'POST', '/a', '', "Content-Length: 5\r\n{$origin}", '0', 'https://a.example')],
    'a head that is no text' => ["POST /a HTTP/1.1\r\nContent-Length: 1001\r\n{$origin}X: \xFF\r\n\r\n", $known(413, 'POST', '/a', '', "Content-Length: 1001\r\n{$origin}", '0', 'https://a.example')],
    'a line that is no text' => ["GET /a HTTP/1.1\r\n{$head}{$origin}X: \xFF\r\nY: a\r\n\r\n", $known(400, 'GET', '/a', '', "{$head}{$origin}", '0', 'https://a.example')],
    'two hosts' => ["GET /a HTTP/1.1\r\n{$head}{$origin}Host: y\r\nX: a\r\n\r\n", $known(400, 'GET', '/a', '', "{$head}{$origin}", '0', 'https://a.example')],
    'a length and chunks' => ["POST /a HTTP/1.1\r\n{$head}{$origin}Content-Length: 5\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n", $known(400, 'POST', '/a', '', "{$head}{$origin}Content-Length: 5\r\n", '0', 'https://a.example')],
    'chunks in an old version' => ["POST /a HTTP/1.0\r\n{$origin}Transfer-Encoding: chunked\r\n\r\n0\r\n\r\n", $known(400, 'POST', '/a', '', $origin, '0', 'https://a.example')],
    'chunks that are wrong' => ["POST /a HTTP/1.1\r\n{$head}{$origin}Transfer-Encoding: chunked\r\n\r\nxyz\r\n", $known(400, 'POST', '/a', '', "{$head}{$origin}Transfer-Encoding: chunked\r\n", '0', 'https://a.example')],
    'a new line without a return' => ["GET /a HTTP/1.1\r\n{$origin}X: a\nY: b\r\n\r\n", $known(400, 'GET', '/a', '', $origin, '0', 'https://a.example')],
    // None of it is done: no go for the body, no other request, and the connection closes.
    'wishes of its own' => ["POST /a HTTP/1.1\r\n{$head}{$origin}Connection: keep-alive\r\nExpect: 100-continue\r\nContent-Length: 40\r\na b: c\r\n\r\nGET /b HTTP/1.1\r\nHost: x\r\n\r\n", $known(400, 'POST', '/a', '', "{$head}{$origin}Connection: keep-alive\r\nExpect: 100-continue\r\nContent-Length: 40\r\n", '0', 'https://a.example')],
    'a path that is no text' => ["POST /\xFF HTTP/1.1\r\nContent-Length: 1001\r\n{$origin}\r\n", $known(413)],
    'a wrong line' => ["GET /a?b HTTP/1.1\r\n{$origin}a b: c\r\n\r\n", $known(400, 'GET', '/a', 'b', $origin, '0', 'https://a.example')],
    'a first line of the head that is wrong' => ["GET /a?b HTTP/1.1\r\na b: c\r\n{$origin}\r\n", $known(400, 'GET', '/a', 'b')],
    'no host' => ["GET /a HTTP/1.1\r\n{$origin}\r\n", $known(400, 'GET', '/a', '', $origin, '0', 'https://a.example')],
    // 65536 bytes with the first line of 17: after the origin 623 lines of 105.
    'a head that is too large' => ["GET /a HTTP/1.1\r\n{$origin}" . str_repeat('A: ' . str_repeat('b', 100) . "\r\n", 700) . "\r\n", $known(431, 'GET', '/a', '', $origin . str_repeat('A: ' . str_repeat('b', 100) . "\r\n", intdiv(65536 - 17 - strlen($origin), 105)), '0', 'https://a.example')],
    'a cookie that is too large' => ["GET /a HTTP/1.1\r\n{$origin}Cookie: " . str_repeat('b', 70_000) . "\r\nX: a\r\n\r\n", $known(431, 'GET', '/a', '', $origin, '0', 'https://a.example')],
    'a wrong first line' => ["nonsense\r\n{$origin}\r\n", $known(400)],
    'another version' => ["GET /a HTTP/2.0\r\n{$origin}\r\n", $known(505)],
    'a mistake of the handler' => ["POST /mistake?q HTTP/1.1\r\n{$head}{$origin}Content-Length: 3\r\n\r\nabc", $known(500, 'POST', '/mistake', 'q', "{$head}{$origin}Content-Length: 3\r\n", '3', 'https://a.example')],
];
foreach (['as it is' => 0, 'with junk in freed memory' => 2] as $kind => $checking) {
    [$answers, $port] = $start($source, $checking);
    foreach ($cases as $name => [$bytes, $expected]) {
        $response = ask($bytes, $port);
        same("what is known of a request with {$name}, {$kind}", $expected, [$response[0] ?? null, json_decode($response[2] ?? '', true)]);
    }
    $socket = connect($port);
    fwrite($socket, $cases['wishes of its own'][0]);
    same("nothing that a refused head says is done, {$kind}", [400, 'close', null], [($answer = response($socket))[0], $answer[1]['connection'] ?? null, response($socket)]);
    // All at once, each after a right one on its connection and one of another kind on the next.
    $wrong = [];
    for ($round = 0; $round < 5; $round++) {
        $all = [];
        foreach ($cases as $name => [$bytes, $expected]) {
            $all[] = [$socket = connect($port), $name, $expected];
            fwrite($socket, "POST /b?c HTTP/1.1\r\nHost: x\r\nContent-Length: 2\r\n\r\nok" . $bytes);
        }
        foreach ($all as [$socket, $name, $expected]) {
            $first = response($socket);
            $second = response($socket);
            if (($first[2] ?? null) !== 'true' || [$second[0] ?? null, json_decode($second[2] ?? '', true)] !== $expected) {
                $wrong[] = [$name, $first, $second];
            }
        }
    }
    same("what is known of many at once, {$kind}", [], array_slice($wrong, 0, 1));
    same("nothing is known outside of a request, {$kind}", true, str_starts_with($stop($answers), "before true\n"));
}

// When a request came in: for a handler, after a mistake in one, and for what the server refuses. Others may come while it waits.
[$answers, $port] = $start(<<<'PEP'
    fn took(): string { "{(time.microseconds() - http.askedAt()) / 1000}" }
    fn handle(request: http.Request): http.Response {
        if request.path == "/now" { return http.text(took()) }
        time.sleep(0.3)
        if request.path == "/mistake" { return http.text([""][request.path.len]) }
        http.text(took())
    }
    print("outside {(time.microseconds() - http.askedAt()).abs() < 1000000}")
    http.serve("ADDRESS", handle, http.Settings { problem: fn(status, reason) { http.text(took()) } })?
    PEP, 0);
$sockets = [];
foreach (['/slow', '/now', '/mistake', '/slow', '/now'] as $path) {
    $sockets[] = $socket = connect($port);
    fwrite($socket, $get($path) . "nonsense\r\n\r\n");
    usleep(50_000);
}
$between = static fn(mixed $took, int $least): bool => is_numeric($took) && $took >= $least && $took < $least + 2000;
$answered = array_map(static fn(mixed $socket): array => [response($socket), response($socket)], $sockets);
same('when a request came in', [[200, true], [200, true], [500, true], [200, true], [200, true]], array_map(static fn(int $i): array => [$answered[$i][0][0], $between($answered[$i][0][2], $i === 1 || $i === 4 ? 0 : 300)], range(0, 4)));
same('when one came in that is refused', array_fill(0, 5, [400, true]), array_map(static fn(array $both): array => [$both[1][0], $between($both[1][2], 0)], $answered));
same('outside of a request it is now', true, str_starts_with($stop($answers), "outside true\n"));

// What a mistake was. The function that is told waits first, while others make mistakes of their own.
$source = <<<'PEP'
    struct Wrong { status: int, reason: string, file: string, line: int, column: int, message: string }
    fn wrong(status: int, reason: string): http.Response {
        time.sleep(0.03)
        let mistake = http.mistake() ?? http.Mistake { file: "none", line: -1, message: "" }
        http.json(json.write(Wrong { status, reason, file: mistake.file, line: mistake.line, column: mistake.column, message: mistake.message }))
    }
    fn deep(n: int): int { deep(n + 1) + 1 }
    fn handle(request: http.Request): http.Response {
        if http.mistake() != none { return http.text("too early") }
        let n = request.query.toInt() ?? 0
        if request.path == "/late" { time.sleep(0.01) }
        match request.path {
            "/zero" -> http.text("{1 / n}")
            "/place" | "/late" -> http.text("{[1, 2][n]}")
            "/library" -> http.text("{crypto.random(6, 1)}")
            "/deep" -> http.text("{deep(1)}")
            "/status" -> http.Response { status: n }
            "/long" -> http.Response { headers: [http.setCookie("a" + "é".repeat(n), "", 1)] }
            _ -> http.text("fine")
        }
    }
    print(http.mistake() == none)
    http.serve("ADDRESS", handle, http.Settings { problem: wrong })?
    PEP;
$line = static fn(string $path): int => substr_count((string) strstr($source, "\"{$path}\" ->", true), "\n") + 1;
foreach (['as it is' => 0, 'with junk in freed memory' => 2] as $kind => $checking) {
    [$answers, $port] = $start($source, $checking);
    $cases = [
        '/zero' => ['answers.pep', $line('/zero'), 34, 'Division by zero.'],
        '/place?-3' => ['answers.pep', $line('/zero') + 1, 49, 'There is no place -3 in this list, whose `len` is 2.'],
        '/library' => ['answers.pep', $line('/library'), 35, 'crypto.random needs the smaller number first.'],
        '/deep' => ['answers.pep', 7, 4, 'Too many calls inside each other.'],
        '/status?99' => ['', 0, 0, 'The status 99 is not one of 200 to 599.'],
        '/long?3' => ['answers.pep', $line('/long'), 46, '`aééé` cannot be the name of a cookie. Use letters, digits, - and _.'],
    ];
    foreach ($cases as $target => $expected) {
        same("the mistake of {$target}, {$kind}", [500, ['status' => 500, 'reason' => 'Internal Server Error', 'file' => $expected[0], 'line' => $expected[1], 'column' => $expected[2], 'message' => $expected[3]]], [($r = ask($get($target), $port))[0], json_decode($r[2], true)]);
    }
    $long = json_decode(ask($get('/long?5000'), $port)[2], true)['message'];
    same("a long one is cut, {$kind}", [true, true], [strlen($long) > 4000 && strlen($long) < 4096, str_starts_with($long, '`a??')]);
    same("none in a request that is refused, {$kind}", [400, 'none', -1], [($r = ask("nonsense\r\n\r\n", $port))[0], json_decode($r[2])->file, json_decode($r[2])->line]);
    $sockets = [];
    for ($i = 5; $i < 105; $i++) {
        fwrite($sockets[$i] = connect($port), $get(($i % 2 === 0 ? '/late?' : '/place?') . $i));
    }
    $right = 0;
    foreach ($sockets as $i => $socket) {
        $right += json_decode(response($socket)[2])->message === "There is no place {$i} in this list, whose `len` is 2." ? 1 : 0;
    }
    same("each is told its own, {$kind}", 100, $right);
    same("and outside of a server there is none, {$kind}", true, str_starts_with($stop($answers), "true\n"));
}
