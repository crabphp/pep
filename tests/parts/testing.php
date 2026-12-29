<?php

declare(strict_types=1);

// What `pep test` does around the tests: servers beside them, many files at once, cheap hashes and other clients.

require __DIR__ . '/../support.php';

$pep = realpath(__DIR__ . '/../../bin/pep');

/** @return list<string> The processes that were started with this word, which is given on to all that a test starts. */
$with = static function (string $word): array {
    $found = [];
    foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
        if (str_contains((string) @file_get_contents($file), $word)) {
            $found[] = strtr((string) @file_get_contents($file), "\0", ' ');
        }
    }

    return $found;
};
/** Whether anything listens on one of the addresses in this text. */
$listens = static function (string $text): bool {
    preg_match_all('~http://(127\.0\.0\.1:\d+)~', $text, $found);

    return $found[1] === [] || array_any($found[1], static fn(string $address): bool => @stream_socket_client("tcp://{$address}", timeout: 1) !== false);
};

$handle = <<<'PEP'
    fn handle(request: http.Request): http.Response {
        print("asked {request.path}")
        if request.path == "/who" { return http.text("{http.client().address} {http.client().port > 0}") }
        if request.path == "/hang" { while true { } }
        if request.path == "/broken" { return http.text("{1 / request.body.len}") }
        http.Response { body: request.body, headers: [http.Header { name: "X-Process", value: (file.read("/proc/self/stat") catch { _ -> "" }).split(" ")[0] }] }
    }
    fn deep(n: int): int { deep(n + 1) + 1 }

    PEP;
$start = "let server = http.start(handle, http.Settings { bodyLimit: 100 })\nprogram.warn(server.address)\n";

// What only a server does.

$folder = files(['a.pep' => $handle . <<<'PEP'
    test "what it answers itself" {
        let server = http.start(handle, http.Settings { bodyLimit: 100 })
        assert http.post(server.address + "/notes", "x".repeat(100))?.status == 200
        assert http.post(server.address + "/notes", "x".repeat(500))?.status == 413
        assert http.get(server.address + "/broken")?.status == 500
        let long = http.Header { name: "X-Long", value: "x".repeat(70_000) }
        assert http.send(http.Call { url: server.address, headers: [long] })?.status == 431
        assert http.get(server.address)?.status == 200
    }
    test "cookies and the process" {
        let give = fn(cookies: list<http.Header>): http.Response { http.Response { headers: [http.Header { name: "X-A", value: "a=1" }] + cookies } }
        let first = http.cookiesOf(give([http.setCookie("a", "x y;", 60), http.setCookie("b", "2", 60), http.Header { name: "set-cookie", value: "c = d=e ; Path=/" }]))
        assert first == "a=x%20y%3B; b=2; c=d=e"
        assert http.cookie(http.Request { head: http.makeHead(["Cookie": first]) }, "a") == "x y;"
        assert http.cookiesOf(give([http.setCookie("b", "", 0), http.setCookie("a", "3", 60), http.Header { name: "Set-Cookie", value: "broken" }]), first) == "a=3; c=d=e"
        assert http.cookiesOf(give([])) == "" && http.cookiesOf(give([]), first) == first
        let server = http.start(fn(_) { http.text("{program.processId()}") }, http.Settings {}, 2)
        assert server.processes.contains(http.get(server.address)?.body.toInt() ?? 0)
        assert !server.processes.contains(program.processId())
    }
    test "a file" {
        file.write(program.args()[0], "0123456789".repeat(100_000))?
        let send = fn(request: http.Request): http.Response { http.file(program.args()[0]) catch { _ -> http.Response { status: 404 } } }
        assert send(http.Request {}).body.len == 1_000_000
        let server = http.start(send)
        let answer = http.get(server.address)?
        assert answer.body == send(http.Request {}).body
        file.delete(program.args()[0])?
        assert http.get(server.address)?.status == 404
    }
    test "two, and one that is stopped" {
        let one = http.start(handle)
        let two = http.start(fn(request) { http.text("two") }, http.Settings {})
        assert one.address != two.address
        assert http.post(one.address, "one")?.body == "one"
        assert http.get(two.address)?.body == "two"
        http.stop(one)
        http.stop(one)
        assert http.get(one.address) fails http.Failed
        assert http.get(two.address)?.body == "two"
    }
    test "what is shared" {
        let count = fn(request: http.Request): http.Response { http.text("{shared.add("asked", 1, 60)}") }
        let server = http.start(count, http.Settings {}, 3)
        for i in 1..11 { assert http.get(server.address)?.body == "{i}" }
        assert shared.count("asked") == 10
        assert shared.add("asked", 1, 60) == 11
        assert http.get(server.address)?.body == "12"
    }
    test "many workers" {
        let server = http.start(handle, http.Settings {}, 3)
        assert server.processes.len == 3
        let mut seen: map<string, bool> = []
        for i in 0..60 { seen[http.headerOf(http.get(server.address)?, "X-Process") ?? ""] = true }
        assert seen.len > 1
    }
    PEP]);
same('a server in a test, whose words nobody needs', ["ok      what it answers itself\nok      cookies and the process\nok      a file\nok      two, and one that is stopped\nok      what is shared\nok      many workers\n6 of 6 tests passed\n", '', 0], execute([$pep, 'test', "{$folder}/a.pep", "{$folder}/sent"]));

// Nothing is left, however the test ends.

foreach ([
    'passes' => ['', 0, 'ok      t'],
    'returns' => ['return', 0, 'ok      t'],
    'fails' => ['assert http.get(server.address + "/a")?.status == 201', 1, 'FAILED  t'],
    'makes a mistake' => ['print(1 / (server.address.len - server.address.len))', 1, 'FAILED  t'],
    'fails with an error' => ['http.get("nowhere")?', 1, 'FAILED  t'],
    'calls without end' => ['print(deep(1))', 1, 'FAILED  t'],
    'ends the program' => ['program.exit(3)', 1, 'FAILED  t'],
    'fails while a request hangs' => ['http.send(http.Call { url: server.address + "/hang", seconds: 1 })?', 1, 'FAILED  t'],
] as $name => [$last, $status, $said]) {
    $word = bin2hex(random_bytes(8));
    $folder = files(['a.pep' => "{$handle}test \"t\" {\n{$start}{$last}\n}\ntest \"next\" { }"]);
    [$output, $errors, $got] = execute([$pep, 'test', "{$folder}/a.pep", $word]);
    // At once: `pep test` is over only when its servers are.
    same("a test that {$name}", [true, true, $status, [], false], [str_contains($output, "{$said}\n"), str_contains($output, "ok      next\n"), $got, $with($word), $listens($errors)]);
}
$folder = files(['a.pep' => "{$handle}test \"t\" {\n{$start}assert http.get(server.address + \"/a\")?.status == 201\n}"]);
same('what the server printed comes with the failure', 1, preg_match('~^http://\S+\n\S+a\.pep:\d+:\d+  This is not so: 200 == 201\nThe server printed:\nasked /a\n$~D', execute([$pep, 'test', "{$folder}/a.pep"])[1]));

// Stopped from outside while a test runs that would not end: by the time limit that `timeout` is, whose signal all of them
// get, and with a KILL for only the first process, which can do nothing about it.
foreach (['hangs' => 'while true { }', 'hangs in a request' => 'http.get(server.address + "/hang")?'] as $name => $last) {
    $folder = files(['a.pep' => "{$handle}test \"t\" {\n{$start}{$last}\n}"]);
    foreach (['a.pep' => 'a file', '' => 'a folder'] as $path => $what) {
        foreach (['TERM' => ['timeout', '60'], 'KILL' => []] as $signal => $before) {
            $word = bin2hex(random_bytes(8));
            $process = proc_open([...$before, $pep, 'test', "{$folder}/{$path}", $word], [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);
            $address = (string) fgets($pipes[2]);
            same("{$what} with a test that {$name} has a server", true, $listens($address));
            proc_terminate($process, constant("SIG{$signal}"));
            proc_close($process);
            for ($tries = 0; $tries < 200 && $with($word) !== []; $tries++) {
                usleep(10_000);
            }
            same("{$what} with a test that {$name}, stopped with {$signal}", [[], false], [$with($word), $listens($address)]);
        }
    }
}

// In a script.

$word = bin2hex(random_bytes(8));
$folder = files(['a.pep' => $handle . $start . "print(http.post(server.address, \"hello\")?.body)\nhttp.stop(server)\nprint(http.get(server.address) catch { _ -> http.text(\"nobody\") }.body)", 'b.pep' => "{$handle}{$start}print(http.get(server.address)?.status)\nprint([1][program.args().len])"]);
[$output, $errors] = execute([$pep, 'run', "{$folder}/a.pep", $word]);
same('a script stops its server', ["asked /\nhello\nnobody\n", [], false], [$output, $with($word), $listens($errors)]);
[$output, $errors, $status] = execute([$pep, 'run', "{$folder}/b.pep", $word]);
usleep(200_000);
same('and with a mistake it is gone too', [1, [], false], [$status, $with($word), $listens($errors)]);

foreach ([
    'http.start(handle, http.Settings {}, 0)' => 'A server beside a program can have 1 to 64 workers. This one has 0.',
    'http.start(handle, http.Settings { bodyLimit: -1 })' => 'The bodyLimit of a server can be 0 to 104857600 bytes, which is 100 MB. This one is -1.',
    // With a folder the limit is another one, as for http.serve.
    "http.stop(http.start(handle, http.Settings { bodyLimit: 1099511627776, folder: http.Folder { path: \"{$directory}\" } }))\nhttp.start(handle, http.Settings { bodyLimit: 104857601 })" => 'The bodyLimit of a server can be 0 to 104857600 bytes, which is 100 MB. This one is 104857601.',
    "http.start(handle, http.Settings { bodyLimit: 1099511627777, folder: http.Folder { path: \"{$directory}\" } })" => 'With a folder the bodyLimit of a server can be 1 to 1099511627776 bytes, which is 1 TB. This one is 1099511627777.',
    'http.setClient(http.Client { address: "203.0.113.9" })' => '`http.setClient` works only in a test. Elsewhere `http.client` says who really asks.',
    'crypto.hashPassword("a", 9)' => 'The cost of a password hash can be 10 to 20, and this one is 9. Less is too easy to guess, and `pep test` uses the lowest cost by itself.',
] as $source => $message) {
    $line = 10 + substr_count($source, "\n");
    same($source, ['', "test.pep:{$line}:1  {$message}\n", 1], program("{$handle}\n{$source}"));
}
// It is killed two seconds after it was told to stop, so its own limit is shorter: the files of a request that is not finished are deleted before.
mkdir("{$directory}/left-beside");
same('a server beside a program leaves no file of a body behind', ["The time to stop is over, and not all requests were finished.\n2 0\n", '', 0], program(str_replace('FOLDER', "{$directory}/left-beside", <<<'PEP'
    let server = http.start(fn(request) {
        time.sleep(10)
        http.text("ok")
    }, http.Settings { bodyLimit: 10000000, folder: http.Folder { path: "FOLDER", fileLimit: 10000000 } }, 1)
    let task = async.start(fn() {
        http.send(http.Call { url: server.address + "/", method: "POST", seconds: 5, uploads: [http.Upload { name: "a", file: "a.txt", body: "x".repeat(5000) }, http.Upload { name: "b", file: "b.txt", body: "y".repeat(5000) }] }) catch { _ -> http.Response { status: 0 } }
    })
    time.sleep(0.3)
    let before = (file.list("FOLDER") catch { _ -> [] }).len
    http.stop(server)
    print("{before} {(file.list("FOLDER") catch { _ -> [] }).len}")
    async.wait(task)
    PEP)));

// Who asks.

$folder = files(['a.pep' => $handle . <<<'PEP'
    test "somebody else" {
        let server = http.start(handle, http.Settings {})
        let ask = http.Request { path: "/who" }
        assert handle(ask).body == "127.0.0.1 false"
        assert http.get(server.address + "/who")?.body == "127.0.0.1 true"
        http.setClient(http.Client { address: "203.0.113.9" })
        assert handle(ask).body == "203.0.113.9 false"
        assert http.get(server.address + "/who")?.body == "203.0.113.9 false"
        http.setClient(http.Client { address: "198.51.100.200", port: 5 })
        assert handle(ask).body == "198.51.100.200 true"
        assert http.get(http.start(handle, http.Settings {}).address + "/who")?.body == "198.51.100.200 true"
    }
    test "the next one is new" { assert handle(http.Request { path: "/who" }).body == "127.0.0.1 false" }
    test "wrong" { http.setClient(http.Client { address: "localhost" }) }
    PEP]);
[$output, $errors] = execute([$pep, 'test', "{$folder}/a.pep"]);
same('who asks', true, str_contains($output, "ok      somebody else\n") && str_contains($output, "ok      the next one is new\n") && str_contains($output, "FAILED  wrong\n2 of 3"));
same('nobody', true, str_contains($errors, '`localhost` with the port 0 is nobody who could ask. Write it like http.Client { address: "203.0.113.9" }.'));

// Hashes.

$source = <<<'PEP'
    fn costs(): list<string> { [crypto.hashPassword("a"), crypto.hashPassword("a", 10)].map(fn(hash) { "{hash.slice(0, 7)} {crypto.checkPassword("a", hash)}" }) }
    print(costs())
    test "cheap" { assert costs() == ["$2y$04$ true", "$2y$04$ true"] }
    PEP;
$source = str_replace('print(costs())', 'print(costs().join(", "))', $source);
$folder = files(['a.pep' => $source]);
same('a test has cheap hashes', ["ok      cheap\n1 of 1 tests passed\n", '', 0], execute([$pep, 'test', "{$folder}/a.pep"]));
same('run has not', ['$2y$12$ true, $2y$10$ true' . "\n", '', 0], execute([$pep, 'run', "{$folder}/a.pep"]));
execute([$pep, 'build', "{$folder}/a.pep"]);
same('nor has build', ['$2y$12$ true, $2y$10$ true' . "\n", '', 0], execute(["{$folder}/a"]));

// Many files. Each server has a port of its own, and what a file prints stays together.

$files = [];
foreach (range(0, 7) as $number) {
    // The first ones take longest.
    $wait = (8 - $number) * 40;
    $files["{$number}.pep"] = "use \"lib/echo\"\ntest \"a {$number}\" {\n let server = http.start(echo.handle, http.Settings {})\n for i in 0..10 { assert http.post(server.address, \"{$number}\")?.body == \"{$number}\" }\n let end = time.milliseconds() + {$wait}\n while time.milliseconds() < end { }\n print(\"said {$number}\")\n program.warn(\"warned {$number}\")\n}\ntest \"b {$number}\" { assert {$number} != 5 }";
}
$folder = files($files + ['lib/echo.pep' => 'pub fn handle(request: http.Request): http.Response { http.text(request.body) }', 'lib/wrong.pep' => 'pub fn f(): int { "a" }', '8.pep' => "use \"lib/wrong\"\ntest \"a\" { }", '9.pep' => "use \"lib/wrong\"\ntest \"b\" { }"]);
$expected = $together = '';
foreach (range(0, 7) as $number) {
    $second = $number === 5 ? 'FAILED ' : 'ok     ';
    $expected .= "{$folder}/{$number}.pep\nsaid {$number}\nok      a {$number}\n{$second} b {$number}\n";
    $together .= "{$folder}/{$number}.pep\nsaid {$number}\nwarned {$number}\nok      a {$number}\n" . ($number === 5 ? "{$folder}/5.pep:LINE  This is not so: 5 != 5\n" : '') . "{$second} b {$number}\n";
}
$wrong = "FAILED  has mistakes, or uses a file that has\n";
$rest = "{$folder}/8.pep\n{$wrong}{$folder}/9.pep\n{$wrong}{$folder}/lib/wrong.pep\n{$wrong}15 of 16 tests passed in 8 files, and 3 files did not compile\n";
[$output, $errors, $status] = execute([$pep, 'test', $folder]);
same('a folder', [$expected . $rest, 1], [$output, $status]);
same('a mistake in a file that others use is told once', 1, substr_count($errors, 'lib/wrong.pep:1:'));
$word = bin2hex(random_bytes(8));
foreach ([['--side-by-side', $folder], [$folder, '--side-by-side']] as $arguments) {
    [$output, , $status] = execute([$pep, 'test', ...$arguments, $word]);
    same('side by side', [$together . $rest, 1, []], [preg_replace('~(5\.pep:)\d+:\d+~', '$1LINE', $output), $status, $with($word)]);
}
$folder = files(['a.pep' => 'print(1)']);
same('no tests', ["There are no tests below {$folder}. Write one: test \"adds\" { assert 1 + 1 == 2 }\n", '', 1], execute([$pep, 'test', $folder]));

// With work that runs at once: a file that a piece of it opened belongs to the request, and so does what is known of a mistake.
$folder = files(['a.pep' => <<<'PEP'
    fn wrong(status: int, reason: string): http.Response {
        let piece = async.start(fn() {
            time.sleep(0.01)
            http.mistake() })
        let mistake = async.wait(piece) ?? return http.text("none")
        http.text("{mistake.line} {mistake.message}")
    }
    fn send(): http.Response { http.file(program.args()[0]) catch { _ -> http.Response { status: 404 } } }
    fn handle(request: http.Request): http.Response {
        if request.path == "/fds" { return http.text("{(file.list("/proc/self/fd") catch { _ -> [] }).len}") }
        if request.path == "/wrong" { let a = async.start(fn() {
            time.sleep(0.01)
            1 / request.body.len })
            return http.text("{async.wait(a)}") }
        let a = async.start(send)
        let b = async.start(fn() { 
            time.sleep(0.02) 
            send() })
        if request.path == "/drop" { return http.text("{async.wait(a).status} {async.wait(b).status}") }
        if request.path == "/a" { return async.wait(a) }
        async.wait(b)
    }
    test "pieces" {
        file.write(program.args()[0], "x".repeat(300_000))?
        let c = async.start(send)
        assert async.wait(c).body.len == 300_000
        assert send().body.len == 300_000
        let server = http.start(handle, http.Settings { problem: wrong })
        let before = http.get(server.address + "/fds")?.body
        for i in 0..20 {
            assert http.get(server.address + "/a")?.body.len == 300_000
            assert http.get(server.address + "/b")?.body.len == 300_000
            assert http.get(server.address + "/drop")?.body == "200 200"
            assert http.get(server.address + "/wrong")?.body == "13 Division by zero."
        }
        assert http.get(server.address + "/fds")?.body == before
    }
    PEP]);
same('files and mistakes of pieces', ["ok      pieces\n1 of 1 tests passed\n", '', 0], execute([$pep, 'test', "{$folder}/a.pep", "{$folder}/sent"]));
