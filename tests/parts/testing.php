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
    test "two, and one that is stopped" {
        let one = http.start(handle, http.Settings {})
        let two = http.start(fn(request) { http.text("two") }, http.Settings {})
        assert one.address != two.address
        assert http.post(one.address, "one")?.body == "one"
        assert http.get(two.address)?.body == "two"
        http.stop(one)
        http.stop(one)
        assert http.get(one.address) fails http.Failed
        assert http.get(two.address)?.body == "two"
    }
    test "many workers" {
        let server = http.startWith(handle, http.Settings {}, 3)
        assert server.processes.len == 3
        var seen: map<string, bool> = []
        for i in 0..60 { seen[http.headerOf(http.get(server.address)?, "X-Process") ?? ""] = true }
        assert seen.len > 1
    }
    PEP]);
same('a server in a test, whose words nobody needs', ["ok      what it answers itself\nok      two, and one that is stopped\nok      many workers\n3 of 3 tests passed\n", '', 0], execute([$pep, 'test', "{$folder}/a.pep"]));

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
    foreach (['a.pep' => 'a file'] as $path => $what) {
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
    'http.startWith(handle, http.Settings {}, 0)' => 'A server beside a program can have 1 to 64 workers. This one has 0.',
    'http.start(handle, http.Settings { bodyLimit: -1 })' => 'The bodyLimit of a server can be 0 to 104857600 bytes, which is 100 MB. This one is -1.',
] as $source => $message) {
    same($source, ['', "test.pep:10:1  {$message}\n", 1], program("{$handle}\n{$source}"));
}
