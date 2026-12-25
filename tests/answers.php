<?php

declare(strict_types=1);

// A part of http.php: who the client is, for a handler that asks. The server has one processor and so one worker, in
// which connections take the places of those that were closed.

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
foreach (['as it is' => 0, 'with junk in freed memory' => 2] as $kind => $checking) {
    $port = free_port();
    $program = (new Pep\Compiler(str_replace('ADDRESS', "127.0.0.1:{$port}", $source), 'answers.pep', $checking))->compile();
    if (is_array($program)) {
        same("answers: compiles, {$kind}", '', "{$program[0]->position->line}: {$program[0]->getMessage()}");
        break;
    }
    file_put_contents("{$directory}/answers", $program);
    chmod("{$directory}/answers", 0o700);
    $answers = proc_open(['taskset', '-c', '1', "{$directory}/answers"], [1 => ['file', "{$directory}/answers.log", 'w'], 2 => ['file', "{$directory}/answers.log", 'a']], $pipes);
    for ($try = 0; $try < 100 && !@fsockopen('127.0.0.1', $port); $try++) {
        usleep(20_000);
    }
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
    proc_terminate($answers);
    proc_close($answers);
}
file_put_contents("{$directory}/answers.pep", $source);
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../bin/pep') . ' test ' . escapeshellarg("{$directory}/answers.pep") . ' 2>&1', $lines, $status);
same('in a test', 0, $status);
