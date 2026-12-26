<?php

declare(strict_types=1);

// Pieces of work in the requests of a real server: php tests/async.php
// It says at its end what a piece costs and how long calls to others take with and without them.

use Pep\Compiler;

require __DIR__ . '/../src/autoload.php';
require __DIR__ . '/ports.php';
ini_set('memory_limit', '1G');

$checks = $failed = 0;
$directory = '/dev/shm/peptest-async-' . bin2hex(random_bytes(6));
mkdir($directory, 0o700);
$running = [];
register_shutdown_function(static function () use (&$running, $directory): void {
    foreach ($running as $process) {
        if (proc_get_status($process)['running']) {
            proc_terminate($process);
            proc_close($process);
        }
    }
    array_map(unlink(...), glob("{$directory}/*") ?: []);
    rmdir($directory);
});

function same(string $name, mixed $expected, mixed $actual): void
{
    global $checks, $failed;
    $checks++;
    if ($expected !== $actual) {
        $failed++;
        echo "FAILED {$name}\n  expected ", substr(var_export($expected, true), 0, 600), "\n  got      ", substr(var_export($actual, true), 0, 600), "\n";
    }
}

/** @return array{resource, int, string, int} The process, its port, the file with what it prints and its number. */
function serve(string $source, int $checking = 0, int $workers = 1): array
{
    global $directory, $running;
    static $count = 0;
    $port = free_port();
    $program = (new Compiler(str_replace('ADDRESS', "127.0.0.1:{$port}", $source), 'async.pep', $checking))->compile();
    if (is_array($program)) {
        exit("async.pep:{$program[0]->position->line}: {$program[0]->getMessage()}\n");
    }
    $file = "{$directory}/server" . $count++;
    file_put_contents($file, $program);
    chmod($file, 0o700);
    // As many workers as processors that it may use. taskset becomes the program.
    $processors = '0' . ($workers > 1 ? '-' . $workers - 1 : '');
    $process = proc_open(['taskset', '-c', $processors, $file], [1 => ['file', "{$file}.log", 'a'], 2 => ['file', "{$file}.log", 'a']], $pipes);
    $running[] = $process;
    for ($try = 0; $try < 200 && !@fsockopen('127.0.0.1', $port); $try++) {
        usleep(10_000);
    }

    return [$process, $port, "{$file}.log", proc_get_status($process)['pid']];
}

/** @return resource */
function begin(int $port, string $path)
{
    $socket = stream_socket_client("tcp://127.0.0.1:{$port}", $code, $text, 5);
    stream_set_timeout($socket, 20);
    fwrite($socket, "GET {$path} HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");

    return $socket;
}

/** The status and the body. */
function finish($socket): string
{
    $all = (string) stream_get_contents($socket);
    [$head, $body] = [...explode("\r\n\r\n", $all, 2), ''];

    return substr($head, 9, 3) . ' ' . $body;
}

function ask(int $port, string $path): string
{
    return finish(begin($port, $path));
}

$worker = static fn(int $parent): int => (int) trim((string) file_get_contents("/proc/{$parent}/task/{$parent}/children"));
$memory = static fn(int $id): int => preg_match('/VmRSS:\s+(\d+)/', (string) file_get_contents("/proc/{$id}/status"), $found) === 1 ? (int) $found[1] : 0;
$files = static fn(int $id): int => count(scandir("/proc/{$id}/fd") ?: []);
/** Waits until the pieces of requests without a client are over. */
$until = static function (int $port, string $path, string $wanted): string {
    for ($try = 0; $try < 100 && ($got = ask($port, $path)) !== $wanted; $try++) {
        usleep(20_000);
    }

    return $got;
};

$source = <<<'PEP'
    struct Page { a: string, b: list<string>, c: string? }
    error Refused { path: string, tries: list<int> }
    error Tired

    fn risky(mark: string, n: int): list<string> fails Refused, Tired {
        time.sleep(if n % 2 == 0 { 0.005 } else { 0 })
        if n == 3 { fail Refused { path: mark + "{n}", tries: [n, n * 2] } }
        if n == 4 { fail Tired }
        [mark, "{n}"]
    }

    fn slow(text: string, seconds: float): string {
        time.sleep(seconds)
        text + "!"
    }

    fn get(url: string): string { (http.get(url) catch { _ -> return "gone" }).body }

    fn page(request: http.Request, early: async.Task<string>): string {
        let n = request.query.toInt() ?? 0
        let zero = [0][0]
        let mark = request.query + "#"
        match request.path {
            "/three" -> {
                let a = async.start(fn() { slow("a" + mark, 0.2) })
                let b = async.start(fn() { [slow("b" + mark, 0.2)] })
                let c = async.start(fn(): string? { slow("c", 0.2) })
                json.write(Page { a: async.wait(a), b: async.wait(b), c: async.wait(c) })
            }
            "/asked" -> async.wait(async.start(fn() {
                let inner = async.start(fn() { time.sleep(0.01)
                http.asked().query + http.client().address })
                async.wait(inner) + (http.header(http.asked(), "Host") ?? "none")
            }))
            "/early" -> async.wait(early)
            "/mistake" -> {
                // Others wait, and others start more and go on, for longer than this one takes.
                let others = [1, 2, 3].map(fn(i) { async.start(fn() {
                    var all: list<string> = []
                    for j in 0..20 {
                        time.sleep(0.002)
                        all.push(mark + "{i}{j}" + async.wait(async.start(fn() { "x".repeat(5000) })).slice(0, 2))
                    }
                    shared.add("finished", 1, 600)
                    all
                }) })
                let bad = async.start(fn() { time.sleep(0.01)
                1 / zero })
                if n == 1 { return "{async.wait(bad)}" }
                if n == 2 { return async.wait(others[0]).join("") }
                "never seen"
            }
            "/own" -> {
                async.start(fn() { time.sleep(0.02)
                shared.add("finished", 1, 600) })
                "{1 / zero}"
            }
            "/forgotten" -> {
                async.start(fn() { time.sleep(0.05)
                shared.add("forgotten", 1, 600) })
                "answer"
            }
            "/fails" -> {
                // Failures cross from piece to piece while other requests do the same.
                let one = async.start(fn() { risky(mark, n % 5)? })
                let two = async.start(fn() { async.wait(one)?.join("+") })
                let all = async.map([1, 2, n % 5, 5], fn(i) { risky(mark, i)?.join("-") }, 2) catch {
                    Refused { path, tries } -> [path, "{tries.sum()}"]
                    Tired -> ["tired"]
                }
                let first = async.wait(two) catch { Refused { path, tries } -> "{path}/{tries.len}", Tired -> "tired" }
                first + " " + all.join(" ")
            }
            // Who waits for the first hears of that. Who waits for none has made a mistake.
            "/unheard" -> {
                let one = async.start(fn() { risky(mark, n % 5)? })
                let two = async.start(fn() { risky(mark, 3)? })
                if n >= 10 { return "never seen" }
                let first = async.wait(one) catch { _ -> return "heard" }
                first.join("+") + (async.wait(two) catch { _ -> [" both"] }).join("+")
            }
            "/attempt" -> {
                // Each has a mistake or a value, at once and while other requests do the same.
                let all = async.map([1, 2, n % 3, 4], fn(i) {
                    let outcome = async.attempt(fn() {
                        time.sleep(if i == 2 { 0 } else { 0.003 })
                        let inner = async.start(fn() { risky(mark, i) catch { _ -> [mark] } })
                        async.wait(inner)[0] + "{10 / (i % 2)}"
                    })
                    match outcome { Done { value } -> value, Mistake { line } -> "wrong" }
                })
                all.join(" ")
            }
            "/count" -> "{shared.count("finished")} {shared.count("forgotten")}"
            "/many" -> {
                var numbers: list<int> = []
                for i in 0..n { numbers.push(i) }
                let lengths = async.map(numbers, fn(i) { if i % 2 == 0 { time.sleep(0) }
                "{i}".len + mark.len }, 20)
                "{lengths.sum()}"
            }
            "/crowd" -> {
                for i in 0..n { async.start(fn() { slow(mark, 0.3) }) }
                "crowd"
            }
            "/calls" -> async.map([1, 2, 3], fn(i) { get("http://ADDRESS/three?{i}") }).join(" ")
            _ -> "?"
        }
    }

    let early = async.start(fn() { slow("early", 0.01) })
    http.serve("ADDRESS", fn(request) { http.text(page(request, early)) }, http.Settings {
        stopLimit: 10
        problem: fn(status, name) { http.text(async.map([name, http.asked().path], fn(text) { slow(text, 0.01) }).join(" ")) }
    })?
    PEP;

foreach ([0 => 'normal', 2 => 'junk and reuse'] as $checking => $mode) {
    [$process, $port, $log, $id] = serve($source, $checking);
    $from = microtime(true);
    same("three pieces ({$mode})", '200 {"a":"a7#!","b":["b7#!"],"c":"c!"}', ask($port, '/three?7'));
    $took = microtime(true) - $from;
    same('they take as long as one', true, $took >= 0.2 && $took < 0.35);
    same("what a piece knows of its request ({$mode})", '200 q=1127.0.0.1x', ask($port, '/asked?q=1'));
    same("a piece of the script ({$mode})", ['200 early!', '200 early!'], [ask($port, '/early'), ask($port, '/early')]);
    same("calls to itself ({$mode})", '200 ' . implode(' ', array_map(static fn(int $n): string => "{\"a\":\"a{$n}#!\",\"b\":[\"b{$n}#!\"],\"c\":\"c!\"}", [1, 2, 3])), ask($port, '/calls'));

    // The others are finished first, and the answer comes after them.
    foreach (['1' => 3, '2' => 6, '3' => 9] as $n => $finished) {
        same("a mistake in a piece, and whoever waits for what ({$n}, {$mode})", ['500 Internal Server Error! /mistake!', "200 {$finished} 0"], [ask($port, "/mistake?{$n}"), ask($port, '/count')]);
    }
    same("the line of the piece is in the log ({$mode})", 3, substr_count((string) file_get_contents($log), "Division by zero."));
    same("a mistake of the request while its piece waits ({$mode})", ['500 Internal Server Error! /own!', '200 10 0'], [ask($port, '/own'), ask($port, '/count')]);
    same("one that nobody waits for is over before the answer ({$mode})", ['200 answer', '200 10 1'], [ask($port, '/forgotten'), ask($port, '/count')]);

    // Pieces that fail, in requests that take turns.
    $sockets = [];
    for ($i = 0; $i < 60; $i++) {
        $sockets[$i] = begin($port, "/fails?{$i}");
    }
    $wrong = [];
    foreach ($sockets as $i => $socket) {
        $n = $i % 5;
        $expected = '200 ' . match ($n) {
            3 => "{$i}#3/2 {$i}#3 9",
            4 => 'tired tired',
            default => "{$i}#+{$n} {$i}#-1 {$i}#-2 {$i}#-{$n} {$i}#-5",
        };
        if (($got = finish($socket)) !== $expected) {
            $wrong[] = [$i, $got];
        }
    }
    same("pieces that fail ({$mode})", [], $wrong);

    // And that make mistakes, of which each is only that of its attempt.
    $sockets = array_map(static fn(int $i): mixed => begin($port, "/attempt?{$i}"), range(0, 59));
    same("mistakes that are values ({$mode})", array_map(static fn(int $i): string => "200 {$i}#10 wrong " . ($i % 3 === 1 ? "{$i}#10" : 'wrong') . ' wrong', range(0, 59)), array_map(finish(...), $sockets));

    // Requests that take turns, each with its own.
    $sockets = [];
    for ($i = 0; $i < 60; $i++) {
        $sockets[$i] = [begin($port, $i % 3 === 0 ? "/three?{$i}" : ($i % 3 === 1 ? "/many?{$i}" : "/mistake?{$i}")), $i];
    }
    $wrong = [];
    foreach ($sockets as [$socket, $i]) {
        $sum = array_sum(array_map(static fn(int $n): int => strlen((string) $n) + strlen("{$i}#"), range(0, max(0, $i - 1))));
        $expected = ["200 {\"a\":\"a{$i}#!\",\"b\":[\"b{$i}#!\"],\"c\":\"c!\"}", "200 {$sum}", '500 Internal Server Error! /mistake!'][$i % 3];
        if (($got = finish($socket)) !== $expected) {
            $wrong[] = [$i, $got];
        }
    }
    same("60 requests at once ({$mode})", [], $wrong);

    // Failures of which the request never hears, and of which it does.
    $sockets = array_map(static fn(int $i): mixed => begin($port, "/unheard?{$i}"), [1, 3, 4, 11, 13, 5, 14]);
    same("failures that nobody waits for ({$mode})", ['200 1#+1 both', '200 heard', '200 heard', ...array_fill(0, 2, '500 Internal Server Error! /unheard!'), '200 5#+0 both', '500 Internal Server Error! /unheard!'], array_map(finish(...), $sockets));
    same("they are in the log ({$mode})", 3, substr_count((string) file_get_contents($log), 'This work has failed, and nobody has waited for it: '));

    // Clients that leave while pieces run: they are finished, and nothing is mixed up.
    for ($i = 0; $i < 20; $i++) {
        $socket = begin($port, $i % 2 === 0 ? '/forgotten' : '/mistake?1');
        usleep(3_000);
        fclose($socket);
    }
    same("clients that leave ({$mode})", '200 100 11', $until($port, '/count', '200 100 11'));

    // More than there may be.
    same("too many pieces in one request ({$mode})", ['500 Internal Server Error! /crowd!', '200 crowd'], [ask($port, '/crowd?1001'), ask($port, '/crowd?1000')]);
    $sockets = array_map(static fn(): mixed => begin($port, '/crowd?900'), range(1, 4));
    $given = array_map(finish(...), $sockets);
    sort($given);
    same("and in one worker, which goes on ({$mode})", [['200 crowd', '200 crowd', '200 crowd', '500 Internal Server Error! /crowd!'], '200 {"a":"a1#!","b":["b1#!"],"c":"c!"}'], [$given, ask($port, '/three?1')]);
    same("nothing was left in a task ({$mode})", false, str_contains((string) file_get_contents($log), 'left owned memory'));

    // Stopping: what has started is finished, with all its pieces.
    $sockets = [begin($port, '/three?9'), begin($port, '/forgotten'), begin($port, '/calls')];
    usleep(20_000);
    proc_terminate($process);
    // The server takes no calls of its own any more, so only the first two are whole.
    same("a server that stops ({$mode})", ['200 {"a":"a9#!","b":["b9#!"],"c":"c!"}', '200 answer'], [finish($sockets[0]), finish($sockets[1])]);
    finish($sockets[2]);
    same("and ends ({$mode})", 0, proc_close($process));
    array_pop($running);
}

// Nothing is left of many.
[$process, $port, $log, $id] = serve($source);
$own = $worker($id);
ask($port, '/many?1000');
ask($port, '/calls');
$before = [$memory($own), $files($own)];
for ($i = 0; $i < 160; $i++) {
    if ($i === 80) {
        // As many places for tasks as it ever needs at once, each with what the last one had.
        $before[0] = $memory($own);
    }
    $sockets = array_map(static fn(int $n): mixed => begin($port, ['/many?1000', '/mistake?1', '/fails?3', '/asked?1', '/mistake?3', '/fails?4', '/attempt?1'][$n % 7]), range(0, 7));
    array_map(finish(...), $sockets);
}
same('100,000 pieces leave no files', $before[1], $files($own));
same('and no memory', true, $memory($own) - $before[0] < 2_000);

// What it costs.
[, $measured] = serve(<<<'PEP'
    let half = http.start(fn(request) { time.sleep(0.05)
    http.text("done") })
    fn get(url: string): int { (http.get(url) catch { _ -> return 0 }).body.len }
    fn handle(request: http.Request): http.Response {
        let n = 100000
        let from = time.microseconds()
        if request.path == "/one" { for i in 0..n { async.wait(async.start(fn() { i })) } }
        if request.path == "/turn" { for i in 0..n { time.sleep(0) } }
        if request.path == "/map" { let numbers = "x".repeat(n).chars()
        async.map(numbers, fn(x) { x }) }
        if request.path == "/calls" { for i in 0..10 { get(request.query) } }
        if request.path == "/at-once" { async.map([1, 2, 3, 4, 5, 6, 7, 8, 9, 10], fn(i) { get(request.query) }) }
        http.text("{time.microseconds() - from} {request.path}")
    }
    print(half.address)
    http.serve("ADDRESS", handle)?
    PEP, workers: 2);
$other = strtok((string) file_get_contents("{$directory}/server3.log"), "\n");
$time = static fn(string $path): float => (float) substr(ask($measured, $path), 4);
$best = static fn(string $path): float => min($time($path), $time($path), $time($path));
$calls = $best("/calls?{$other}/");
$atOnce = $best("/at-once?{$other}/");
same('ten calls at once take as long as one', true, $atOnce < $calls / 4);
printf("starting and waiting for an empty piece: %.2f us, with async.map %.2f us, letting others go first %.2f us\n", $best('/one') / 100_000, $best('/map') / 100_000, $best('/turn') / 100_000);
printf("10 calls of 50 ms: %.0f ms one after another, %.0f ms with async.map\n", $calls / 1000, $atOnce / 1000);

echo $failed === 0 ? "{$checks} checks passed\n" : "{$failed} of {$checks} checks failed\n";
exit($failed === 0 ? 0 : 1);
