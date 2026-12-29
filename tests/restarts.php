<?php

declare(strict_types=1);

// Stops, starts and replaces a server while clients ask it the whole time: php tests/restarts.php [times] [seed]
// Each request has a number of its own, and the server writes down which it got. So this knows of each that it had one whole
// answer, or that it was never begun. 25 times each way take about a minute, and `300` a quarter of an hour.

use Pep\Compiler;

require __DIR__ . '/../src/autoload.php';
require __DIR__ . '/ports.php';
ini_set('memory_limit', '1G');

if (($argv[1] ?? '') === 'client') {
    clients((int) $argv[2], (int) $argv[3], $argv[4], (int) $argv[5]);
    exit;
}

/**
 * What a request came to: `right`, `refused` (no connection), `closed` (a connection that had answers before ended without
 * a byte of this one), or something that must not be.
 */
function clients(int $port, int $client, string $directory, int $seed): void
{
    mt_srand($seed);
    $kinds = ['kept', 'kept', 'kept', 'idle', 'new', 'new', 'new', 'late', 'sleep', 'kept sleep', 'parts', 'big', 'stream', 'kept stream', 'big stream'];
    $all = $did = [];
    foreach ($kinds as $i => $kind) {
        $all[$i] = ['kind' => $kind, 'socket' => null, 'state' => 'rest', 'until' => 0.0, 'asked' => 0, 'id' => '', 'got' => '', 'began' => 0.0];
    }
    $number = 0;
    $ids = [];
    $slowest = 0.0;
    while (true) {
        $now = microtime(true);
        $isOver = file_exists("{$directory}/over");
        $read = $write = [];
        foreach ($all as $i => &$one) {
            if ($one['state'] === 'rest' && $one['until'] <= $now) {
                if ($isOver) {
                    continue;
                }
                $one['id'] = "{$client}-" . ++$number;
                $one['got'] = '';
                $one['began'] = $now;
                // A connection that has ended meanwhile is nothing to ask on, and any client looks.
                if ($one['socket'] !== null && @socket_recv($one['socket'], $nothing, 1, MSG_PEEK | MSG_DONTWAIT) === 0) {
                    socket_close($one['socket']);
                    $one['socket'] = null;
                }
                if ($one['socket'] === null) {
                    $one['asked'] = 0;
                    $one['socket'] = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
                    socket_set_nonblock($one['socket']);
                    @socket_connect($one['socket'], '127.0.0.1', $port);
                    $one['state'] = 'connect';
                } else {
                    $one['state'] = 'send';
                }
            }
            if (($one['state'] === 'send' || $one['state'] === 'more') && $one['until'] <= $now) {
                send($one);
            }
            if ($one['state'] === 'connect') {
                $write[$i] = $one['socket'];
            } elseif ($one['state'] === 'wait' && (!str_starts_with($one['kind'], 'big') || mt_rand(0, 2) === 0)) {
                $read[$i] = $one['socket'];
            }
            // An answer that never comes. Linux may take three seconds to connect when it dropped the first packet twice.
            if ($one['state'] !== 'rest' && $now - $one['began'] > 20) {
                finish($one, "nothing for 20 seconds in {$one['state']}", $did, $ids);
            }
        }
        unset($one);
        if ($isOver && array_filter($all, static fn(array $one): bool => $one['state'] !== 'rest') === []) {
            break;
        }
        if ($read === [] && $write === []) {
            usleep(1_000);
            continue;
        }
        $none = null;
        if ((int) @socket_select($read, $write, $none, 0, 2_000) === 0) {
            continue;
        }
        foreach ($write as $i => $socket) {
            $error = socket_get_option($socket, SOL_SOCKET, SO_ERROR);
            if ($error !== 0) {
                finish($all[$i], $error === SOCKET_ECONNREFUSED ? 'refused' : 'connecting: ' . socket_strerror($error), $did, $ids);
                continue;
            }
            $slowest = max($slowest, microtime(true) - $all[$i]['began']);
            $all[$i]['state'] = 'send';
            // Some connect and take their time.
            $all[$i]['until'] = $all[$i]['kind'] === 'late' ? microtime(true) + mt_rand(0, 300) / 1000 : 0.0;
        }
        foreach ($read as $i => $socket) {
            $one = &$all[$i];
            $more = @socket_read($socket, str_starts_with($one['kind'], 'big') ? 65_536 : 1_000_000);
            if ($more === false && in_array(socket_last_error($socket), [SOCKET_EAGAIN, SOCKET_EINTR], true)) {
                continue;
            }
            if ($more === false || $more === '') {
                $how = $more === '' ? 'closed' : 'error ' . socket_strerror(socket_last_error($socket));
                $isClean = $more === '' && $one['got'] === '' && $one['asked'] > 0;
                finish($one, $isClean ? 'closed' : "{$how} after " . strlen($one['got']) . " bytes of answer {$one['asked']}", $did, $ids);
                continue;
            }
            $one['got'] .= $more;
            $end = strpos($one['got'], "\r\n\r\n");
            if ($end === false) {
                continue;
            }
            if (str_contains($one['kind'], 'stream')) {
                // Looking at all of the chunks takes time.
                $body = str_ends_with($one['got'], "0\r\n\r\n") ? whole(substr($one['got'], $end + 4)) : null;
                if ($body === null) {
                    continue;
                }
            } elseif (preg_match('/^Content-Length: (\d+)\r$/m', $one['got'], $found) !== 1 || strlen($one['got']) < $end + 4 + (int) $found[1]) {
                continue;
            } else {
                $body = substr($one['got'], $end + 4);
            }
            $right = "~^(one|two) {$one['id']} " . ($one['kind'] === 'parts' ? 'abcdef' : '') . (str_starts_with($one['kind'], 'big') ? '(0123456789){200000}' : '') . '$~D';
            $isRight = str_starts_with($one['got'], 'HTTP/1.1 200 OK') && (str_starts_with($one['kind'], 'big')
                ? substr($body, 4) === "{$one['id']} " . str_repeat('0123456789', 200_000)
                : preg_match($right, $body) === 1);
            $isLast = str_contains(substr($one['got'], 0, $end + 2), "\r\nConnection: close\r\n");
            finish($one, $isRight ? 'right' : 'a wrong answer: ' . substr($one['got'], 0, 300), $did, $ids, !$isLast);
        }
        unset($one);
    }
    file_put_contents("{$directory}/client-{$client}", json_encode([$did, $ids, $slowest]));
}

/** The body that these chunks make, or null when they are not all of it. */
function whole(string $chunks): ?string
{
    $body = '';
    for ($at = 0; preg_match('/\G([0-9A-F]+)\r\n/', $chunks, $found, 0, $at) === 1; $at += strlen($found[0]) + $size + 2) {
        $size = (int) hexdec($found[1]);
        if ($size === 0) {
            return substr($chunks, $at) === "0\r\n\r\n" ? $body : null;
        }
        $body .= substr($chunks, $at + strlen($found[0]), $size);
    }

    return null;
}

function send(array &$one): void
{
    $isKept = str_starts_with($one['kind'], 'kept') || $one['kind'] === 'idle';
    $rest = "Host: x\r\n" . ($isKept ? '' : "Connection: close\r\n");
    $path = match ($one['kind']) {
        'sleep', 'kept sleep' => '/sleep',
        'big' => '/big',
        'stream', 'kept stream' => '/stream',
        'big stream' => '/big-stream',
        default => '/',
    };
    [$bytes, $next] = match (true) {
        $one['state'] === 'more' => ['def', 'wait'],
        $one['kind'] === 'parts' => ["POST /?{$one['id']} HTTP/1.1\r\n{$rest}Content-Length: 6\r\n\r\nabc", 'more'],
        default => ["GET {$path}?{$one['id']} HTTP/1.1\r\n{$rest}\r\n", 'wait'],
    };
    // Whether that worked is seen when reading.
    @socket_send($one['socket'], $bytes, strlen($bytes), MSG_NOSIGNAL);
    $one['state'] = $next;
    $one['until'] = $next === 'more' ? microtime(true) + mt_rand(0, 300) / 1000 : 0.0;
}

function finish(array &$one, string $what, array &$did, array &$ids, bool $stays = false): void
{
    $did["{$one['kind']}: {$what}"] = ($did["{$one['kind']}: {$what}"] ?? 0) + 1;
    $ids[$one['id']] = $what;
    if ($stays && $one['kind'] !== 'new') {
        $one['asked']++;
    } else {
        socket_close($one['socket']);
        $one['socket'] = null;
    }
    $one['state'] = 'rest';
    $one['until'] = microtime(true) + ($one['kind'] === 'idle' ? mt_rand(0, 900) : mt_rand(1, 15)) / 1000 + ($what === 'refused' ? 0.02 : 0);
}

$times = (int) ($argv[1] ?? 25);
$seed = (int) ($argv[2] ?? random_int(1, 1_000_000));
mt_srand($seed);
$checks = $failed = 0;

function same(string $name, mixed $expected, mixed $actual): void
{
    global $checks, $failed;
    $checks++;
    if ($expected !== $actual) {
        $failed++;
        echo "FAILED {$name}\n  expected ", substr(var_export($expected, true), 0, 900), "\n  got      ", substr(var_export($actual, true), 0, 900), "\n";
    }
}

$directory = '/dev/shm/peptest-restarts-' . bin2hex(random_bytes(6));
mkdir($directory, 0o700);
$running = [];
register_shutdown_function(static function () use ($directory, &$running): void {
    foreach ($running as $process) {
        if (proc_get_status($process)['running']) {
            // Twice: at once.
            proc_terminate($process);
            usleep(50_000);
            proc_terminate($process);
        }
    }
    exec('rm -rf ' . escapeshellarg($directory));
});

$source = <<<'PEP'
    fn handle(request: http.Request): http.Response {
        print("did {request.query}")
        if request.path == "/sleep" { time.sleep(0.25) }
        if request.path == "/long" {
            time.sleep(request.query.toFloat() ?? 0.0)
            print("slept {request.query}")
        }
        if request.path == "/busy" { while true { } }
        if request.path == "/stream" {
            return http.stream([], fn(send) {
                for part in ["VERSION", " ", request.query, " "] {
                    time.sleep(0.05)
                    send(part)
                }
            })
        }
        if request.path == "/begun-stream" {
            return http.stream([], fn(send) {
                send("VERSION begins ")
                time.sleep(0.8)
                send("and ends")
            })
        }
        if request.path == "/big-stream" {
            return http.stream([], fn(send) {
                send("VERSION {request.query} ")
                for i in 0..20 { send("0123456789".repeat(10000)) }
            })
        }
        if request.path == "/endless" {
            return http.stream([], fn(send) {
                while true {
                    send("x")
                    time.sleep(0.01)
                }
            })
        }
        let rest = if request.path == "/big" { "0123456789".repeat(200000) } else { request.body }
        http.text("VERSION {request.query} {rest}")
    }

    print("args {json.write(program.args())} {program.env("PEP_TEST") ?? "none"}")
    http.serve("127.0.0.1:PORT", handle, http.Settings { stopLimit: LIMIT })?
    print("after VERSION")
    PEP;

/** Puts a program there as one should: a new file in the place of the old one. */
function put(string $source, string $file): void
{
    $program = (new Compiler($source, 'restarts.pep'))->compile();
    if (is_array($program)) {
        exit("restarts.pep:{$program[0]->position->line}: {$program[0]->getMessage()}\n");
    }
    file_put_contents("{$file}.new", $program);
    chmod("{$file}.new", 0o700);
    rename("{$file}.new", $file);
}

$port = free_port();
/** @return resource */
$start = static function (string $file, string $log) use (&$running, &$port) {
    $process = proc_open([$file, 'a', 'b c'], [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, null, ['PEP_TEST' => 'set'] + getenv());
    $running[] = $process;
    for ($try = 0; $try < 500 && !($socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 3)); $try++) {
        usleep(10_000);
    }

    return $process;
};
/** Milliseconds until it ended, or null after so many seconds. */
$ends = static function ($process, float $seconds = 10): ?int {
    for ($start = microtime(true); microtime(true) - $start < $seconds; usleep(1_000)) {
        if (!($now = proc_get_status($process))['running']) {
            return (int) round((microtime(true) - $start) * 1000);
        }
    }

    return null;
};
/** Those of a process and of what it started. @return list<int> */
$family = static function (int $id) use (&$family): array {
    $all = [$id];
    foreach (array_filter(explode(' ', trim((string) @file_get_contents("/proc/{$id}/task/{$id}/children")))) as $child) {
        array_push($all, ...$family((int) $child));
    }

    return $all;
};
$children = static fn($process): array => array_slice($family(proc_get_status($process)['pid']), 1);
/** One request on a connection of its own, for which nobody waits yet. */
$ask = static function (string $path, bool $isLast = false) use (&$port) {
    $socket = stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 5);
    fwrite($socket, "GET {$path} HTTP/1.1\r\nHost: x\r\n" . ($isLast ? "Connection: close\r\n" : '') . "\r\n");
    stream_set_timeout($socket, 15);

    return $socket;
};
/** The status and the body, or what came of it. */
$answer = static function ($socket): string {
    $head = '';
    while (!str_ends_with($head, "\r\n\r\n") && ($line = fgets($socket)) !== false) {
        $head .= $line;
    }
    if (preg_match('/^HTTP.1.1 (\d+) .*^Content-Length: (\d+)\r\n/ms', $head, $found) !== 1) {
        return "broken off: {$head}";
    }

    return "{$found[1]} " . stream_get_contents($socket, (int) $found[2]);
};
$lines = static fn(string $log, string $line): int => count(array_keys(explode("\n", (string) file_get_contents($log)), $line, true));

// Under load, both ways.
foreach (['replaced by a new version' => 'replace', 'stopped and started' => 'stop'] as $name => $way) {
    $port = free_port();
    $file = "{$directory}/{$way}";
    $log = "{$directory}/{$way}.log";
    foreach (['one', 'two'] as $version) {
        // One of them waits in pieces of work, one of which only the end of the request waits for.
        $waits = $version === 'one' ? $source : str_replace('{ time.sleep(0.25) }', '{ async.map([0.1, 0.2, async.wait(async.start(fn() { async.start(fn() { time.sleep(0.25)
            1 })
            0.15 }))], fn(seconds) { time.sleep(seconds)
            1 }) }', $source);
        put(strtr($waits, ['PORT' => (string) $port, 'LIMIT' => '30', 'VERSION' => $version]), "{$file}-{$version}");
    }
    copy("{$file}-one", $file);
    chmod($file, 0o700);
    $server = $start($file, $log);
    @unlink("{$directory}/over");
    $clients = [];
    foreach ([1, 2] as $client) {
        $clients[] = proc_open([PHP_BINARY, __FILE__, 'client', (string) $port, (string) $client, $directory, (string) ($seed + $client)], [], $pipes);
    }
    $began = microtime(true);
    $longest = 0;
    for ($i = 1; $i <= $times; $i++) {
        usleep(mt_rand(0, 600_000));
        $version = $i % 2 === 0 ? 'one' : 'two';
        copy("{$file}-{$version}", "{$file}.new");
        chmod("{$file}.new", 0o700);
        rename("{$file}.new", $file);
        if ($way === 'replace') {
            proc_terminate($server, SIGUSR2);
            // Mostly the next one comes when this one is there, and sometimes at any moment.
            for ($try = 0; mt_rand(0, 5) > 0 && $try < 500 && !str_starts_with(substr((string) @file_get_contents("http://127.0.0.1:{$port}/?-"), 0, 3), $version); $try++) {
                usleep(5_000);
            }
        } else {
            proc_terminate($server, $i % 3 === 0 ? SIGINT : SIGTERM);
            $took = $ends($server, 20);
            $longest = max($longest, $took ?? 99_999);
            if ($took === null || proc_get_status($server)['exitcode'] > 0) {
                same("{$name}: it ends", true, false);
            }
            array_pop($running);
            $server = $start($file, $log);
        }
    }
    $took = microtime(true) - $began;
    usleep(300_000);
    touch("{$directory}/over");
    array_map(proc_close(...), $clients);
    $last = $answer($ask('/?last'));
    same("{$name}: the last version is there", '200 ' . ($times % 2 === 0 ? 'one' : 'two') . ' last ', $last);
    proc_terminate($server);
    same("{$name}: it ends well", [true, 0], [$ends($server) !== null, proc_get_status($server)['exitcode']]);
    $did = $ids = [];
    $slowest = 0;
    foreach ([1, 2] as $client) {
        [$its, $its2, $slow] = json_decode((string) file_get_contents("{$directory}/client-{$client}"), true);
        foreach ($its as $what => $count) {
            $did[$what] = ($did[$what] ?? 0) + $count;
        }
        $ids += $its2;
        $slowest = max($slowest, $slow);
    }
    $sums = [];
    foreach ($did as $what => $count) {
        $sums[explode(': ', $what, 2)[1]] = ($sums[explode(': ', $what, 2)[1]] ?? 0) + $count;
    }
    // What the server says that it began.
    preg_match_all('/^did (\d+-\d+)$/m', (string) file_get_contents($log), $found);
    $begun = array_count_values($found[1]);
    $wrong = [];
    foreach ($ids as $id => $what) {
        if (($begun[$id] ?? 0) !== ($what === 'right' ? 1 : 0)) {
            $wrong[] = "{$id} is {$what}, and the server began it " . ($begun[$id] ?? 0) . ' times';
        }
    }
    printf("%d times %s in %d seconds: %d requests, %s; connecting took up to %d ms%s\n", $times, $name, $took, count($ids),
        implode(', ', array_map(static fn(string $what, int $count): string => "{$count} {$what}", array_keys($sums), $sums)), $slowest * 1000, $way === 'stop' ? ", stopping up to {$longest} ms" : '');
    same("{$name}: each request has one whole answer, or was never begun", [], $wrong);
    $allowed = $way === 'replace' ? ['right', 'closed'] : ['right', 'closed', 'refused'];
    same("{$name}: nothing broke off", [], array_values(array_filter(array_keys($did), static fn(string $what): bool => !in_array(explode(': ', $what, 2)[1], $allowed, true))));
    same("{$name}: the script goes on once for each time that the server stops", $way === 'stop' ? $times + 1 : 1, $lines($log, 'after one') + $lines($log, 'after two'));
    same("{$name}: nothing else in the log", [], array_values(array_unique(preg_grep('/^(did .*|args \["a","b c"\] set|Listening on .*|after (one|two)|The new version ended before.*|)$/', explode("\n", (string) file_get_contents($log)), PREG_GREP_INVERT))));
}

// One thing after the other.
$port = free_port();
$file = "{$directory}/single";
$log = "{$directory}/single.log";
$of = static fn(string $version, int $limit = 30): string => strtr($source, ['PORT' => (string) $port, 'LIMIT' => (string) $limit, 'VERSION' => $version]);

// What has started is finished: who waits in time.sleep, also when its client has left, and who has sent half a request.
put($of('one'), $file);
$server = $start($file, $log);
$sleeping = $ask('/long?1');
$gone = $ask('/long?1.2');
$half = stream_socket_client("tcp://127.0.0.1:{$port}");
fwrite($half, "POST /?half HTTP/1.1\r\nHost: x\r\nContent-Length: 4\r\n\r\nab");
$idle = $ask('/?idle');
same('an answer before the stop', '200 one idle ', $answer($idle));
usleep(50_000);
fclose($gone);
proc_terminate($server);
usleep(50_000);
$new = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 5);
same('a new connection is refused', [false, SOCKET_ECONNREFUSED], [$new, $code]);
fwrite($half, 'cd');
same('what has started gets its answer', ['200 one 1 ', '200 one half abcd', ''], [$answer($sleeping), $answer($half), fgets($idle) ?: '']);
same('it ends then', [true, 0], [$ends($server) !== null, proc_get_status($server)['exitcode']]);
same('also what nobody waits for any more, and the script goes on', [1, 1], [$lines($log, 'slept 1.2'), $lines($log, 'after one')]);

// A stream that has begun has told its client that the connection stays. So what came behind it in the same go gets its answer too, and that is the last one.
foreach (['a right request' => ["GET /?behind HTTP/1.1\r\nHost: x\r\n\r\n", '200', 'one behind '], 'nonsense' => ["nonsense\r\n\r\n", '400', "Bad Request\n"], 'nothing' => ['', '', '']] as $name => [$behind, $status, $body]) {
    $server = $start($file, $log);
    $socket = stream_socket_client("tcp://127.0.0.1:{$port}");
    stream_set_timeout($socket, 15);
    fwrite($socket, "GET /begun-stream HTTP/1.1\r\nHost: x\r\n\r\n{$behind}");
    for ($head = ''; !str_ends_with($head, "\r\n\r\n") && ($line = fgets($socket)) !== false; $head .= $line) {
    }
    proc_terminate($server);
    $all = (string) stream_get_contents($socket);
    $end = strpos($all, "\r\n0\r\n\r\n");
    $rest = $end === false ? 'no end' : substr($all, $end + 7);
    same("a stream that has begun before the stop, and {$name} behind it", [false, 'one begins and ends', $status, $status !== '', $body, false], [
        str_contains($head, 'Connection: close'), whole(substr($all, 0, $end + 7)), substr($rest, 9, 3), str_contains($rest, "\r\nConnection: close\r\n"), explode("\r\n\r\n", $rest, 2)[1] ?? '', stream_get_meta_data($socket)['timed_out'],
    ]);
    fclose($socket);
    same("and it ends ({$name})", [true, 0], [$ends($server) !== null, proc_get_status($server)['exitcode']]);
}

// Clients that stay connected and say nothing, before the first request or after it, do not hold it up.
$server = $start($file, $log);
$silent = [stream_socket_client("tcp://127.0.0.1:{$port}"), $ask('/?x')];
same('an answer', '200 one x ', $answer($silent[1]));
proc_terminate($server);
$took = $ends($server);
same('silent clients do not hold it up', [true, $took], [$took !== null && $took >= 200 && $took < 1_000, $took]);
same('and see that it is over', ['', true, '', true], [fread($silent[0], 10), feof($silent[0]), fread($silent[1], 10), feof($silent[1])]);

// The limit.
put($of('one', 1), $file);
foreach (['/long?8', '/busy'] as $path) {
    $server = $start($file, $log);
    $socket = $ask($path);
    usleep(50_000);
    proc_terminate($server);
    $took = $ends($server);
    // A worker that never gets to look at the time is killed three seconds later.
    same("the limit is over for {$path}", [true, $took], [$path === '/busy' ? $took >= 3_000 && $took < 7_000 : $took >= 900 && $took < 1_600, $took]);
    same('and the client gets nothing', 'broken off: ', $answer($socket));
}
foreach (['1.1', '1.0'] as $version) {
    $server = $start($file, $log);
    fwrite($socket = stream_socket_client("tcp://127.0.0.1:{$port}"), "GET /endless HTTP/{$version}\r\nHost: x\r\n\r\n");
    usleep(50_000);
    proc_terminate($server);
    $took = $ends($server);
    for ($text = ''; is_string($part = @fread($socket, 65536)) && $part !== ''; $text .= $part) {
    }
    // The end of a connection of HTTP/1.0 would look like the end of the answer.
    same("a stream without end, HTTP/{$version}", [true, true, false, $version === '1.0'], [$took >= 900 && $took < 1_600, str_ends_with($text, $version === '1.0' ? 'xxx' : "1\r\nx\r\n"), str_ends_with($text, "0\r\n\r\n"), $part === false]);
}
same('it says so', 3, $lines($log, 'The time to stop is over, and not all requests were finished.'));

// Bodies that went into files: one that was still on its way, and one of a request that was not finished. Nobody else would delete them.
mkdir("{$directory}/left");
put(strtr(<<<'PEP'
    http.serve("127.0.0.1:PORT", fn(request) {
        time.sleep(5)
        http.text("ok")
    }, http.Settings { bodyLimit: 10000000, stopLimit: 1, folder: http.Folder { path: "FOLDER", fileLimit: 10000000, from: 1000 } })?
    PEP, ['PORT' => (string) $port, 'FOLDER' => "{$directory}/left"]), $file);
$server = $start($file, $log);
fwrite($coming = stream_socket_client("tcp://127.0.0.1:{$port}"), "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 2000000\r\n\r\n" . str_repeat('x', 100_000));
fwrite($waiting = stream_socket_client("tcp://127.0.0.1:{$port}"), "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 50000\r\n\r\n" . str_repeat('y', 50_000));
usleep(200_000);
$there = count(glob("{$directory}/left/.pep-*") ?: []);
proc_terminate($server);
$ends($server);
same('the limit leaves no file of a body behind', [2, []], [$there, array_values(array_diff(scandir("{$directory}/left") ?: [], ['.', '..']))]);

// The second signal, on its own workers and on those of a new version.
put($of('one'), $file);
foreach (['itself' => false, 'a new version' => true] as $name => $isNew) {
    foreach ([SIGTERM, SIGINT] as $signal) {
        $server = $start($file, $log);
        if ($isNew) {
            $before = $children($server);
            proc_terminate($server, SIGUSR2);
            for ($try = 0; $try < 300 && ($children($server) === [] || array_intersect($before, $children($server)) !== []); $try++) {
                usleep(10_000);
            }
        }
        $sockets = [$ask('/long?8'), $ask('/busy')];
        usleep(50_000);
        $its = $children($server);
        // To all of them, as Ctrl+C and systemd do. This counts once.
        array_map(static fn(int $id): bool => posix_kill($id, $signal), $family(proc_get_status($server)['pid']));
        same("the first signal waits ({$name})", null, $ends($server, 1));
        proc_terminate($server, $signal);
        $took = $ends($server);
        same("the second one does not ({$name})", [true, $took], [$took !== null && $took < 300, $took]);
        usleep(50_000);
        same("and nothing is left ({$name})", [], array_values(array_filter($its, static fn(int $id): bool => is_dir("/proc/{$id}"))));
    }
}

// A signal for a worker alone is nothing: the others would go on without new connections.
$server = $start($file, $log);
foreach ([SIGTERM, SIGUSR1, SIGUSR2, SIGINT] as $signal) {
    array_map(static fn(int $id): bool => posix_kill($id, $signal), $children($server));
}
proc_terminate($server, SIGUSR1);
usleep(300_000);
same('a worker listens only to the one that watches', '200 one x ', $answer($ask('/?x')));

// A new version that is broken, and one with another address: the old one goes on.
$before = $children($server);
foreach (['print(1 / (program.args().len - 2))' => 'a mistake', str_replace("{$port}", (string) free_port(), $of('two')) => 'another address', 'time.sleep(0.2)' => 'no server'] as $other => $name) {
    $said = $lines($log, 'The new version ended before it served anything, so the old one goes on.');
    put($other, $file);
    proc_terminate($server, SIGUSR2);
    usleep(500_000);
    same("a new version with {$name}", ['200 one x ', $said + 1, $before], [$answer($ask('/?x')), $lines($log, 'The new version ended before it served anything, so the old one goes on.'), $children($server)]);
}
unlink($file);
proc_terminate($server, SIGUSR2);
usleep(300_000);
same('no new version', ['200 one x ', 1], [$answer($ask('/?x')), $lines($log, "Linux does not start {$file}, with error 2.")]);

// Long requests go on in the old version while the new one serves, and a worker of that is replaced when it dies.
$sleeping = $ask('/long?2');
usleep(50_000);
put($of('two'), $file);
proc_terminate($server, SIGUSR2);
usleep(500_000);
same('the new version', '200 two x ', $answer($ask('/?x')));
$its = $children($server);
$program = array_values(array_filter($its, static fn(int $id): bool => count($family($id)) > 1));
posix_kill($family($program[0])[1], SIGKILL);
usleep(400_000);
same('a worker of the new version is replaced', count($family($program[0])), count(array_intersect($its, $family($program[0]))) + 1);
same('the old version finishes', '200 one 2 ', $answer($sleeping));
usleep(400_000);
same('and is gone', $program, array_values(array_intersect($children($server), array_diff($its, array_slice($family($program[0]), 1)))));
// When all of the new version is gone, nobody serves, and the first one says so with its status.
posix_kill($program[0], SIGKILL);
same('without the new version it ends', [true, 137], [$ends($server) !== null, proc_get_status($server)['exitcode']]);
// Its workers have lost the one above them, and end by themselves.
usleep(1_000_000);
same('and all are gone', [], array_values(array_filter($its, static fn(int $id): bool => is_dir("/proc/{$id}"))));

// The same when the one that watches is killed.
$server = $start($file, $log);
$its = $children($server);
$sleeping = $ask('/long?0.5');
usleep(50_000);
proc_terminate($server, SIGKILL);
same('what has started is finished without it too', '200 two 0.5 ', $answer($sleeping));
usleep(1_000_000);
same('and then all are gone', [], array_values(array_filter($its, static fn(int $id): bool => is_dir("/proc/{$id}"))));

// On any port: the new version goes on with the one that the first got.
put('http.serve("127.0.0.1:0", fn(request) { http.text("one") }, http.Settings { ready: fn(address) { print("at {address}") } })?', $file);
@unlink($log);
$running[] = $server = proc_open([$file], [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes);
for ($try = 0; $try < 500 && preg_match('~^at http://127.0.0.1:(\d+)$~m', (string) @file_get_contents($log), $found) !== 1; $try++) {
    usleep(10_000);
}
$port = (int) $found[1];
$first = $answer($ask('/'));
put('http.serve("127.0.0.1:0", fn(request) { http.text("two") }, http.Settings { ready: fn(address) { print("at {address}") } })?', $file);
proc_terminate($server, SIGUSR2);
usleep(700_000);
same('a server on any port, and its new version', ['200 one', '200 two', 2, 2], [$first, $answer($ask('/')), $lines($log, "at http://127.0.0.1:{$port}"), $lines($log, "Listening on http://127.0.0.1:{$port}")]);
proc_terminate($server);
same('and it ends', [true, 0], [$ends($server) !== null, proc_get_status($server)['exitcode']]);

// A program that asks whether it should stop: true in its requests, and after `http.serve`. The sleep of one that has asked comes back early, and
// one that has not sleeps to its end.
$source = <<<'PEP'
    fn handle(request: http.Request): http.Response {
        while request.path == "/until" && !program.stopping() { time.sleep(20) }
        // A change that never comes. It hears that also when it has not asked before.
        while request.path == "/change" {
            shared.wait("never", 0, 20)
            if program.stopping() { break }
        }
        if request.path == "/long" { time.sleep(request.query.toFloat() ?? 0.0) }
        http.text("VERSION {program.stopping()}")
    }
    http.serve("127.0.0.1:PORT", handle)?
    print("after {program.stopping()}")
    PEP;
foreach ([SIGTERM, SIGINT, SIGUSR2] as $signal) {
    $port = free_port();
    $of = static fn(string $version): string => strtr($source, ['PORT' => (string) $port, 'VERSION' => $version]);
    @unlink($log);
    put($of('one'), $file);
    $server = $start($file, $log);
    same("nobody has told it to stop ({$signal})", '200 one false', $answer($ask('/')));
    $asked = microtime(true);
    $waiting = [$ask('/until'), $ask('/long?2'), $ask('/until'), $ask('/change')];
    usleep(100_000);
    put($of('two'), $file);
    $from = microtime(true);
    proc_terminate($server, $signal);
    same("requests hear it ({$signal})", ['200 one true', '200 one true', true, '200 one true', '200 one true', true, true], [
        $answer($waiting[0]), $answer($waiting[3]), microtime(true) - $from < 0.5, $answer($waiting[1]), $answer($waiting[2]), microtime(true) - $asked >= 2, microtime(true) - $from < 3,
    ]);
    if ($signal === SIGUSR2) {
        same('and not the new version', '200 two false', $answer($ask('/')));
        proc_terminate($server);
    }
    same("and the script behind it ({$signal})", [true, 0, 1], [$ends($server) !== null, proc_get_status($server)['exitcode'], $lines($log, 'after true')]);
}

echo $failed === 0 ? "{$checks} checks passed" : "{$failed} of {$checks} checks failed", " (seed {$seed})\n";
exit($failed === 0 ? 0 : 1);
