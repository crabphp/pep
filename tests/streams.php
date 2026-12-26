<?php

declare(strict_types=1);

// A part of http.php: answers that are made piece by piece, to clients that are slow, leave or speak HTTP/1.0, with one worker. Once
// as users get it, and once with freed memory filled with junk and used again.

$source = <<<'PEP'
    error Broken { at: int }

    // Middleware: it changes a response as any other.
    fn marked(next: fn(http.Request): http.Response): fn(http.Request): http.Response {
        fn(request) {
            var response = next(request)
            response.headers.push(http.Header { name: "X-Marked", value: "{response.body.len}" })
            if request.query.endsWith("copy") { response = http.Response { ...response, status: 203 } }
            if request.query.endsWith("other") { response = http.Response { ...response, body: "other" } }
            if request.query.endsWith("which") { response.headers.push(http.Header { name: "X-Stream", value: "{http.isStream(response)}" }) }
            if request.query.endsWith("late") { time.sleep(0.05) }
            response
        }
    }

    fn bytes(count: int): string { "0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ-\n".repeat(count / 64 + 1).slice(0, count) }

    // `sizes` of the pieces, one after the other, up to the first that is below 0, which is a mistake or a failure.
    fn made(sizes: list<int>): http.Response {
        http.stream(["content-type": "text/made", "X-Own": "yes"], fn(send) {
            for size in sizes {
                if size == -1 { print("{1 / (size + 1)}") }
                if size == -2 { fail Broken { at: size } }
                if size == -3 { time.sleep(0.02) } else { send(bytes(size)) }
            }
        })
    }

    fn note(name: string, text: string) { file.append("DIRECTORY/streams/{name}", text) catch { _ -> {} } }

    fn handle(request: http.Request): http.Response {
        let numbers = request.query.split(",").map(fn(part) { part.toInt() ?? 0 })
        match request.path {
            "/hello" -> http.text("Hello")
            "/made" -> made(numbers)
            "/both" -> {
                made([5])
                let second = made([6])
                made([7])
                second
            }
            "/number" -> http.Response { stream: numbers[0] }
            "/nothing" -> http.Response { ...made([5]), status: 204 }
            "/own" -> http.stream(["Transfer-Encoding": "chunked"], fn(send) { send("a") })
            "/lines" -> http.stream([], fn(send) { for i in 0..numbers[0] { send("line {i}\n") } })
            // What each round makes is as large as what it sends, and in a var too.
            "/rounds" -> http.stream([], fn(send) {
                var last = ""
                for i in 0..numbers[0] {
                    last = bytes(100000) + "{i}"
                    let all = last.split("\n")
                    send(all.join("\n").slice(0, 100000))
                }
            })
            // Pieces of work that send at the same time. Each text is one piece, however long.
            "/together" -> http.stream([], fn(send) {
                async.map(0..8, fn(i) {
                    for j in 0..5 {
                        send("<" + "{i}".repeat(200000) + ">")
                        if j % 2 == 0 { time.sleep(0.001) }
                    }
                    true
                })
            })
            // For who leaves: what is given back, and that the function has ended.
            "/until" -> http.stream([], fn(send) {
                file.lock("DIRECTORY/streams/lock") catch { _ -> return }
                let reader = file.open("DIRECTORY/streams/file") catch { _ -> return }
                file.line(reader)
                defer { note("deferred", "x") }
                while true {
                    send(bytes(numbers[0]))
                    note("rounds", "x")
                    time.sleep(0.01)
                }
            })
            "/attempt" -> http.stream([], fn(send) {
                let outcome = async.attempt(fn() {
                    while numbers.len > 0 {
                        send(bytes(1000))
                        time.sleep(0.01)
                    }
                    true
                })
                match outcome {
                    Done -> {}
                    Mistake { message } -> note("attempted", message + "\n")
                }
                send("more")
                note("attempted", "never")
            })
            "/piece" -> http.stream([], fn(send) {
                let one = async.start(fn() {
                    while numbers.len > 0 {
                        send("a")
                        time.sleep(0.01)
                    }
                    true
                })
                async.wait(one)
                note("piece", "never")
            })
            "/broken-piece" -> http.stream([], fn(send) {
                send("first")
                async.start(fn() {
                    time.sleep(0.01)
                    1 / numbers[0]
                })
                send("second")
            })
            "/events" -> http.stream(["Content-Type": "text/event-stream"], fn(send) {
                var i = 0
                while !program.stopping() {
                    send("data: {i}\n\n")
                    i += 1
                    time.sleep(0.05)
                }
                send("data: end\n\n")
            })
            "/opens" -> http.stream([], fn(send) {
                for i in 0..2000 {
                    let reader = file.open("DIRECTORY/streams/file") catch { _ -> return }
                    file.close(reader)
                }
                send("opened")
            })
            "/head" -> http.stream([], fn(send) {
                send("")
                time.sleep(0.2)
                send("body")
            })
            // One piece, and then 8 MB in others, or as one text or a file.
            "/much" -> http.stream([], fn(send) {
                if numbers[0] > 0 { send("y".repeat(numbers[0])) }
                for i in 0..numbers[2] / numbers[1] { send("x".repeat(numbers[1])) }
            })
            "/text" -> http.text("x".repeat(numbers[0]))
            "/file" -> http.file("DIRECTORY/streams/large") catch { _ -> http.Response { status: 404 } }
            // What a middleware is told about an answer: one that is made while it is sent, and others.
            "/which" -> {
                let answers = [made([5]), http.text("a"), http.Response { ...made([5]), body: "other" }, http.Response { ...made([5]), status: 204 }]
                http.text(answers.map(fn(answer) { "{http.isStream(answer)}" }).join(" "))
            }
            "/calls" -> http.stream([], fn(send) { deep(send, 200) })
            _ -> http.Response { status: 404 }
        }
    }

    fn deep(send: fn(string), depth: int) {
        send("{depth} ")
        if depth > 0 { deep(send, depth - 1) }
    }

    fn ended(status: int, end: http.End) {
        // It may wait, and forget what it has.
        if http.asked().query.endsWith("-3") || http.asked().path == "/until" { time.sleep(0.001) }
        file.lock("DIRECTORY/streams/ended") catch { _ -> {} }
        let reader = file.open("DIRECTORY/streams/file") catch { _ -> return }
        let took = (time.microseconds() - http.askedAt()) / 100000
        let mistake = http.mistake()
        note("ended", "{status} {end} {http.asked().path} {took} {if let one = mistake { one.message } else { "-" }}\n")
        if http.asked().query == "-3,5,-3" { print("{1 / (took - took)}") }
    }

    fn wrong(status: int, reason: string): http.Response {
        let mistake = http.mistake() ?? return http.Response { type: "text/wrong", body: "none" }
        if mistake.message.contains("badly") { return http.stream([], fn(send) { send("a") }) }
        http.Response { type: "text/wrong", body: mistake.message }
    }

    http.serve("ADDRESS", marked(handle), http.Settings { log: true, problem: wrong, stopLimit: 5, ended })?
    PEP;
$bytes = static fn(int $count): string => substr(str_repeat("0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ-\n", intdiv($count, 64) + 1), 0, $count);
/**
 * One answer in chunks: status, headers, body, the chunks, and whether it is whole.
 *
 * @return ?array{int, array<string, string>, string, list<string>, bool}
 */
$streamed = static function ($socket, ?callable $seen = null): ?array {
    $head = response($socket, true);
    if ($head === null || ($head[1]['transfer-encoding'] ?? '') !== 'chunked') {
        return $head === null ? null : [$head[0], $head[1], (string) stream_get_contents($socket, (int) ($head[1]['content-length'] ?? 0)), [], isset($head[1]['content-length'])];
    }
    $chunks = [];
    while (($line = fgets($socket)) !== false && preg_match('/^([1-9A-F][0-9A-F]*|0)\r\n$/', $line, $found) === 1) {
        $size = (int) hexdec($found[1]);
        $chunk = $size === 0 ? '' : (string) stream_get_contents($socket, $size);
        $end = fgets($socket);
        if ($size === 0 || strlen($chunk) !== $size || $end !== "\r\n") {
            return [$head[0], $head[1], implode('', $chunks) . $chunk, $chunks, $size === 0 && $end === "\r\n"];
        }
        $chunks[] = $chunk;
        $seen === null || $seen($chunk);
    }

    return [$head[0], $head[1], implode('', $chunks), $chunks, false];
};
mkdir("{$directory}/streams");
file_put_contents("{$directory}/streams/file", "one\ntwo\n");
$noted = static function (string $name) use ($directory): string {
    $text = (string) @file_get_contents("{$directory}/streams/{$name}");
    @unlink("{$directory}/streams/{$name}");

    return $text;
};

foreach (['as it is' => 0, 'with junk' => 2] as $how => $checking) {
    $port = free_port();
    $file = "{$directory}/streamer-{$port}";
    $program = (new Pep\Compiler(strtr($source, ['ADDRESS' => "127.0.0.1:{$port}", 'DIRECTORY' => $directory]), 'streams.pep'))->with($checking, false)->compile();
    if (is_array($program)) {
        same("{$how}: compiles", '', "{$program[0]->position->line}: {$program[0]->getMessage()}");
        break;
    }
    file_put_contents($file, $program);
    chmod($file, 0o700);
    $streamer = proc_open(['taskset', '-c', processors(), $file], [1 => ['file', "{$file}.log", 'a'], 2 => ['file', "{$file}.log", 'a']], $pipes);
    // Also when this breaks off in the middle.
    register_shutdown_function(static fn(): bool => proc_get_status($streamer)['running'] && proc_terminate($streamer));
    for ($try = 0; $try < 100 && !@fsockopen('127.0.0.1', $port); $try++) {
        usleep(20_000);
    }
    $worker = (int) file_get_contents('/proc/' . ($pid = proc_get_status($streamer)['pid']) . "/task/{$pid}/children");
    $files = static fn(): int => count(scandir("/proc/{$worker}/fd") ?: []);
    $memory = static fn(): int => preg_match('/VmRSS:\s+(\d+)/', (string) file_get_contents("/proc/{$worker}/status"), $found) === 1 ? (int) $found[1] : 0;
    $most = static fn(): int => preg_match('/VmHWM:\s+(\d+)/', (string) file_get_contents("/proc/{$worker}/status"), $found) === 1 ? (int) $found[1] : 0;
    $one = static function (string $target, string $more = '') use ($port, $get, $streamed): ?array {
        fwrite($socket = connect($port), $get($target, $more));

        return $streamed($socket);
    };
    $log = static fn(): string => (string) file_get_contents("{$file}.log");
    usleep(50_000);
    $before = $files();

    // Sizes, around all that is collected and cut.
    foreach ([[0], [], [1], [0, 0, 1, 0], [15], [16], [17], [65535], [65536], [65537], [1, 65534], [1, 65535], [1, 65536], [1, 65537], [131072], [131073], [1, 131072, 1], [262144, 262145], [3_000_000, 5, 1_000_000], array_fill(0, 1500, 100)] as $sizes) {
        $r = $one('/made?' . implode(',', $sizes));
        same("{$how}: pieces of " . substr(implode(', ', $sizes), 0, 40), [200, 'text/made', 'yes', '0', true, true], [$r[0], $r[1]['content-type'], $r[1]['x-own'], $r[1]['x-marked'], $r[4], $r[2] === implode('', array_map($bytes, $sizes))]);
    }
    same("{$how}: what comes at once goes together", true, ($count = count($one('/made?' . implode(',', array_fill(0, 1500, 100)))[3])) < 6 ?: $count);
    same("{$how}: many lines", true, $one('/lines?100000')[2] === implode('', array_map(static fn(int $i): string => "line {$i}\n", range(0, 99_999))));
    same("{$how}: from calls in calls", implode(' ', range(200, 0)) . ' ', $one('/calls')[2]);
    same("{$how}: one of three, a copy, one after waiting, and a body in its place", [$bytes(6), 203, $bytes(5), $bytes(5), 'other', '5'], [$one('/both')[2], ($r = $one('/made?5,copy'))[0], $r[2], $one('/made?5,late')[2], ($r = $one('/made?5,other'))[2], $r[1]['content-length']]);
    $r = $one('/nothing');
    same("{$how}: 204 has no body", [204, false, false], [$r[0], isset($r[1]['transfer-encoding']), isset($r[1]['content-length'])]);

    same("{$how}: which is a stream", ['true false false false', 'true', 'false', 'false'], [$one('/which')[2], $one('/made?5,which')[1]['x-stream'], $one('/hello?which')[1]['x-stream'], (static function () use ($port): string { fwrite($s = connect($port), "HEAD /made?5,which HTTP/1.1\r\nHost: x\r\n\r\n"); return response($s, true)[1]['x-stream']; })()]);

    // Mistakes and failures, before the first piece and after it.
    foreach (['-1' => 'Division by zero.', '-2' => 'The function of this `http.stream` has failed: Broken { at: -2 }', '-3,-1' => 'Division by zero.'] as $sizes => $message) {
        same("{$how}: {$sizes} before the first piece", [500, 'text/wrong', $message, true], [($r = $one("/made?{$sizes}"))[0], $r[1]['content-type'], $r[2], $r[4]]);
    }
    foreach (['5,-1' => 5, '5,-2' => 5, '5,-3,-1' => 5, '65536,-1' => 65536, '65537,-1' => 65537, '5,3000000,-1' => 3_000_005, '3000000,-3,7,-2' => 3_000_007] as $sizes => $length) {
        fwrite($socket = connect($port), $get("/made?{$sizes}") . $get('/hello'));
        $r = $streamed($socket);
        same("{$how}: {$sizes} after it", [200, $length, false, ''], [$r[0], strlen($r[2]), $r[4], stream_get_contents($socket)]);
    }
    same("{$how}: a mistake in a piece of work", [200, 'firstsecond', false], [($r = $one('/broken-piece?0'))[0], $r[2], $r[4]]);
    same("{$how}: and none", [200, 'firstsecond', true], [($r = $one('/broken-piece?1'))[0], $r[2], $r[4]]);
    foreach (['0', '1', '-1', '65541', '9223372036854775807'] as $number) {
        same("{$how}: the stream {$number}, which is of nobody", $number === '0' ? [200, ''] : [500, 'The stream of this response was made for another request. Call `http.stream` for each answer.'], [($r = $one("/number?{$number}"))[0], $r[2]]);
    }
    same("{$how}: a header of the server", [500, 'The server writes the header `Transfer-Encoding` itself.'], [($r = $one('/own'))[0], $r[2]]);

    // In the order of the requests, also when the client reads only later.
    $socket = connect($port);
    fwrite($socket, $get('/hello') . $get('/made?3000000') . $get('/hello') . "HEAD /made?5 HTTP/1.1\r\nHost: x\r\n\r\n" . $get('/nothing') . $get('/made?-3,70000,-3,5') . $get('/made?') . $get('/made?1') . $get('/hello', "Connection: close\r\n"));
    usleep(100_000);
    $all = [response($socket)[2], $streamed($socket)[2] === $bytes(3_000_000), response($socket)[2], ($r = response($socket, true))[0], $r[1]['transfer-encoding'], response($socket, true)[0], $streamed($socket)[2] === $bytes(70_000) . $bytes(5), $streamed($socket)[4], $streamed($socket)[2], response($socket)[2], response($socket)];
    same("{$how}: several at once", ['Hello', true, 'Hello', 200, 'chunked', 204, true, true, '0', 'Hello', null], $all);
    $socket = connect($port);
    fwrite($socket, str_repeat($get('/made?70000') . $get('/hello'), 100));
    for ($i = $right = 0; $i < 100; $i++) {
        $right += $streamed($socket)[2] === $bytes(70_000) && response($socket)[2] === 'Hello' ? 1 : 0;
    }
    same("{$how}: a hundred on one connection", 100, $right);
    same("{$how}: Connection: close", ['close', true, false], (static function () use ($port, $get, $streamed): array { fwrite($s = connect($port), $get('/made?5', "Connection: close\r\n")); $r = $streamed($s); return [$r[1]['connection'], $r[4], fgets($s)]; })());

    // HTTP/1.0 knows no chunks. The end of the connection is the end of the answer, so a broken one ends with an error.
    $old = static function (string $target, string $more = '') use ($port): array {
        fwrite($socket = connect($port), "GET {$target} HTTP/1.0\r\n{$more}\r\n");
        $text = '';
        while (is_string($part = @fread($socket, 65536)) && $part !== '') {
            $text .= $part;
        }
        [$head, $body] = explode("\r\n\r\n", $text, 2) + ['', ''];

        return [str_contains($head, 'chunked') || str_contains($head, 'Length'), str_contains($head, "\r\nConnection: close"), $body, $part === false];
    };
    foreach (['', "Connection: keep-alive\r\n"] as $more) {
        same("{$how}: HTTP/1.0 {$more}", [[false, true, $bytes(70_000) . $bytes(5), false], [false, true, '', false]], [$old('/made?70000,-3,5', $more), $old('/made?', $more)]);
    }
    same("{$how}: HTTP/1.0, broken", [[false, true, true], [false, true, true]], array_map(static fn(array $r): array => [$r[0], $r[1], $r[3]], [$old('/made?5,-3,-1'), $old('/made?5,-2')]));
    same("{$how}: HTTP/1.0, wrong before the first piece", ['Division by zero.', false], [($r = $old('/made?-1'))[2], $r[3]]);

    // Pieces of work that send at the same time.
    $r = $one('/together');
    $counts = [];
    foreach (array_filter(explode('>', $r[2])) as $text) {
        $isOne = strlen($text) === 200_001 && $text === '<' . str_repeat($text[1], 200_000);
        $counts[$isOne ? (int) $text[1] : 'mixed'] = ($counts[$isOne ? (int) $text[1] : 'mixed'] ?? 0) + 1;
    }
    ksort($counts);
    same("{$how}: pieces of work take turns", [true, 8 * 5 * 200_002, array_fill(0, 8, 5)], [$r[4], strlen($r[2]), $counts]);

    // When each piece comes.
    $times = [];
    $start = microtime(true);
    fwrite($socket = connect($port), $get('/events'));
    $head = response($socket, true);
    same("{$how}: the head comes with the first piece", [200, 'text/event-stream', true], [$head[0], $head[1]['content-type'], microtime(true) - $start < 0.04]);
    for ($i = 0; $i < 5; $i++) {
        $text = fgets($socket) . fgets($socket) . fgets($socket) . fgets($socket);
        $times[] = [$text, (int) round((microtime(true) - $start) / 0.05)];
    }
    same("{$how}: and each when it is made", array_map(static fn(int $i): array => ["9\r\ndata: {$i}\n\n\r\n", $i], range(0, 4)), array_map(static fn(array $one): array => [$one[0], $one[1]], $times));
    fclose($socket);
    $start = microtime(true);
    fwrite($socket = connect($port), $get('/head'));
    same("{$how}: nothing sends only the head", [200, true, 'body'], [response($socket, true)[0], microtime(true) - $start < 0.1, (static function () use ($socket): string { fgets($socket); return (string) fread($socket, 4); })()]);

    // Clients that read slowly are in nobody's way, and a stream waits for its client.
    $slow = [];
    for ($i = 0; $i < 20; $i++) {
        fwrite($slow[] = connect($port), $get('/rounds?100'));
    }
    usleep(500_000);
    $start = microtime(true);
    same("{$how}: others are served", 'Hello', $one('/hello')[2]);
    same("{$how}: and at once", true, microtime(true) - $start < 0.2);
    $now = $memory();
    same("{$how}: with little memory", true, $now < 20 * 1000 + 8000 ?: $now);
    for ($i = 0; $i < 10; $i++) {
        fread($slow[$i], 100_000);
        fclose($slow[$i]);
    }
    for ($i = 10, $right = 0; $i < 20; $i++) {
        $r = $streamed($slow[$i]);
        $right += $r[4] && $r[2] === str_repeat($bytes(100_000), 100) ? 1 : 0;
    }
    same("{$how}: each gets all of it", 10, $right);
    $slow = [];

    // Two gigabytes, of which nobody ever has more than a piece.
    if ($checking === 0) {
        $length = 0;
        fwrite($socket = connect($port, 60), $get('/made?' . implode(',', array_fill(0, 200, 10_000_000))));
        $r = response($socket, true);
        $atFirst = $most();
        while (($size = (int) hexdec(rtrim((string) fgets($socket)))) > 0) {
            for ($left = $size + 2; $left > 0; $left -= strlen($part)) {
                if (($part = (string) fread($socket, min($left, 1 << 20))) === '') {
                    break 2;
                }
            }
            $length += $size;
        }
        same("{$how}: 2 GB", [2_000_000_000, "\r\n", true], [$length, fgets($socket), $most() - $atFirst < 13_000 ?: $most()]);
        // What a round makes is gone with it, whatever it was.
        $atFirst = $memory();
        fwrite($socket = connect($port, 60), $get('/rounds?3000'));
        response($socket, true);
        $peak = $length = 0;
        while (($size = (int) hexdec(rtrim((string) fgets($socket)))) > 0) {
            $length += strlen((string) stream_get_contents($socket, $size + 2)) - 2;
            $peak = max($peak, $length % 16 === 0 ? $memory() : 0);
        }
        same("{$how}: 3,000 rounds of 100 KB", [300_000_000, true], [$length, $peak - $atFirst < 3000 ?: $peak - $atFirst]);
    }

    // Whatever comes in which pieces, Linux never waits for a timer. That is 0.2 seconds each time, and 3 of them were usual for
    // 8 MB: see @in_segments in runtime.pep. Without it these take 10 ms, or 200 on a machine with much else to do. The better of two counts.
    file_put_contents("{$directory}/streams/large", str_repeat('x', 8_400_000));
    $took = static function (string $target, int $part, int $room, int $pause, bool $isFirst) use ($port, $get): float {
        $socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        $room === 0 || socket_set_option($socket, SOL_SOCKET, SO_RCVBUF, $room);
        socket_set_option($socket, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 3, 'usec' => 0]);
        socket_connect($socket, '127.0.0.1', $port);
        // Small answers before it on the same connection are as a small first piece.
        socket_write($socket, ($isFirst ? '' : str_repeat($get('/text?2300'), 2)) . $get($target, "Connection: close\r\n"));
        [$start, $length, $waited] = [microtime(true), 0, 0.0];
        while (($count = (int) @socket_recv($socket, $bytes, $part, 0)) > 0 && microtime(true) - $start < 3) {
            $length += $count;
            if ($pause > 0) {
                $before = microtime(true);
                usleep($pause);
                $waited += microtime(true) - $before;
            }
        }

        // Only what the client did not wait for itself.
        return $length > 1_000_000 ? microtime(true) - $start - $waited : 99.0;
    };
    $slow = [];
    $targets = ['/text?8400000', '/file'];
    foreach ([0, 1, 300, 2100, 5000, 20_000, 70_000] as $first) {
        foreach ([700, 2100, 20_000, 65_536, 100_000] as $size) {
            $targets[] = "/much?{$first},{$size},";
        }
    }
    // How much the client reads at once, the room that it asks Linux for, how long it pauses after each, and how much it gets.
    foreach ([[4096, 0, 0, 8_400_000], [65_536, 0, 0, 8_400_000], [1 << 20, 0, 0, 8_400_000], [65_536, 16_384, 0, 1_050_000], [65_536, 100_000, 0, 8_400_000], [65_536, 0, 1000, 4_200_000]] as [$part, $room, $pause, $all]) {
        foreach (count($slow) < 5 ? $targets : [] as $target) {
            $target .= str_ends_with($target, ',') ? $all : '';
            foreach ([true, false] as $isFirst) {
                for ($try = 0, $best = 99.0; $try < 3 && $best >= 0.25; $try++) {
                    $best = min($best, $took($target, $part, $room, $pause, $isFirst));
                }
                if ($best >= 0.25) {
                    $slow[] = "{$target} in parts of {$part} with room for {$room}, pauses of {$pause}, " . ($isFirst ? 'first' : 'later') . ': ' . round($best, 2);
                }
            }
        }
    }
    same("{$how}: no answer waits for a timer", [], $slow);
    // With so little room Linux may wait, and all of it has to come.
    $came = [];
    foreach (['700,700,350000', '2100,65536,524288'] as $sizes) {
        $small = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        socket_set_option($small, SOL_SOCKET, SO_RCVBUF, 4096);
        socket_connect($small, '127.0.0.1', $port);
        fwrite($socket = socket_export_stream($small), $get("/much?{$sizes}"));
        stream_set_timeout($socket, 20);
        unset($small);
        $r = $streamed($socket);
        [$first, , $all] = array_map(intval(...), explode(',', $sizes));
        $came[] = $r[4] && $r[2] === str_repeat('y', $first) . str_repeat('x', $all);
        fclose($socket);
    }
    same("{$how}: all of it comes to who has room for 4096", [true, true], $came);
    // The same for a text on a connection that stays, where the timer is that of the client, with 0.04 seconds.
    $times = [];
    $socket = connect($port);
    for ($i = 0; $i < 9; $i++) {
        $start = microtime(true);
        foreach ([2300, 200_000] as $size) {
            fwrite($socket, $get("/text?{$size}"));
            response($socket);
        }
        $times[] = microtime(true) - $start;
    }
    sort($times);
    same("{$how}: nor does a text after a small one", true, $times[4] < 0.03 ?: $times);

    // Those that leave, at every point. Files, locks and memory come back, and the function ends at its next `send`.
    for ($round = 0; $round < 2; $round++) {
        fwrite($socket = connect($port), $get('/until?' . [10, 100_000][$round]));
        fread($socket, 1000);
        usleep(50_000);
        $open = $files();
        fclose($socket);
        usleep(100_000);
        $noted('rounds');
        usleep(100_000);
        // Its connection, the lock and the file, and one more while it sleeps and does not wait for its client.
        same("{$how}: who leaves ends the function", ['', '', true, $before], [$noted('rounds'), $noted('deferred'), $open === $before + 4 || ($round === 1 && $open === $before + 3), $files()]);
    }
    $noted('attempted');
    fwrite($socket = connect($port), $get('/attempt'));
    fread($socket, 1000);
    fclose($socket);
    usleep(150_000);
    same("{$how}: an attempt hears of it, and nothing more is sent", "The client of this `http.stream` has left.\n", $noted('attempted'));
    fwrite($socket = connect($port), $get('/piece'));
    fread($socket, 300);
    fclose($socket);
    usleep(150_000);
    same("{$how}: so do pieces of work", ['', $before], [$noted('piece'), $files()]);
    $targets = ['/made?3000000,-3,5', '/made?-3,5,-3,5', '/lines?100000', '/until?70000', '/rounds?50', '/together', '/attempt', '/piece', '/made?5,-3,-1', '/events', '/made?5,late'];
    for ($i = 0; $i < 330; $i++) {
        fwrite($socket = connect($port), $get($targets[$i % 11]) . ($i % 3 === 0 ? $get('/hello') : ''));
        usleep(mt_rand(0, 4000));
        if ($i % 2 === 0) {
            fread($socket, mt_rand(1, 5000));
        }
        if ($i % 5 === 0) {
            // With what it has not read, closing is an error for the server.
            socket_set_option(@socket_import_stream($socket), SOL_SOCKET, SO_LINGER, ['l_onoff' => 1, 'l_linger' => 0]);
        }
        fclose($socket);
    }
    usleep(500_000);
    same("{$how}: no file stays open", $before, $files());
    $r = $one("/opens");
    usleep(50_000);
    same("{$how}: files that were opened and closed", ["opened", $before], [$r[2], $files()]);
    // Who has said all that it wanted to say may still be listening.
    fwrite($socket = connect($port), $get('/made?5,-3,70000,-3,5'));
    stream_socket_shutdown($socket, STREAM_SHUT_WR);
    same("{$how}: half closed", [true, 70_010], [($r = $streamed($socket))[4], strlen($r[2])]);
    same("{$how}: the same worker all the time", $worker, (int) file_get_contents("/proc/{$pid}/task/{$pid}/children"));

    if ($isSlow) {
        fwrite($socket = connect($port, 40), $get('/until?1000000'));
        usleep(200_000);
        same("{$how}: one that waits for its client", $before + 3, $files());
        sleep(33);
        same("{$how}: who reads nothing for 30 seconds is left", $before, $files());
        fclose($socket);
    }

    // The end of each is heard of, once, also when it is only made while the client takes it.
    usleep(100_000);
    $noted('ended');
    $endings = static function () use ($noted): string {
        usleep(100_000);

        return $noted('ended');
    };
    same("{$how}: an answer that is whole", [true, "200 Whole /made 0 -\n"], [$one('/made?5,-3')[4], $endings()]);
    same("{$how}: with another status, and how long it took", "203 Whole /made 0 -\n200 Whole /head 2 -\n", $one('/made?5,copy') === null || $one('/head') === null ? '' : $endings());
    same("{$how}: one that broke off", "200 Broken /made 0 Division by zero.\n200 Broken /made 0 The function of this `http.stream` has failed: Broken { at: -2 }\n200 Broken /broken-piece 0 Division by zero.\n", $one('/made?5,-1') === null || $one('/made?5,-2') === null || $one('/broken-piece?0') === null ? '' : $endings());
    same("{$how}: none that never began, and no other answer", [500, 204, 'Hello', 'other', ''], [$one('/made?-1')[0], $one('/nothing')[0], $one('/hello')[2], $one('/made?5,other')[2], $endings()]);
    fwrite($socket = connect($port), $get('/until?1000'));
    fread($socket, 1000);
    fclose($socket);
    same("{$how}: one whose client left", "200 Left /until 0 -\n", $endings());
    // Its function is over long before, and the last of it has not gone yet.
    fwrite($socket = connect($port), $get('/made?2600000,60000'));
    fread($socket, 1000);
    $early = $endings();
    fclose($socket);
    same("{$how}: or left with the last of it", ['', "200 Left /made 1 -\n"], [$early, $endings()]);
    fwrite($socket = connect($port), $get('/made?2600000,60000') . $get('/hello'));
    usleep(150_000);
    $r = $streamed($socket);
    same("{$how}: or took it late, and asked for more", [2_660_000, 'Hello', "200 Whole /made 1 -\n"], [strlen($r[2]), response($socket)[2], $endings()]);
    same("{$how}: a mistake in there is nobody's", [true, "200 Whole /made 0 -\n", 'Hello'], [$one('/made?-3,5,-3')[4], $endings(), $one('/hello')[2]]);

    // Stopping: a stream that asks ends by itself, and one that waits for its client goes on.
    fwrite($events = connect($port), $get('/events'));
    fwrite($socket = connect($port), $get('/made?5000000,-3,5'));
    fread($events, 10);
    fread($socket, 1000);
    proc_terminate($streamer);
    usleep(600_000);
    same("{$how}: events end when the server stops", "\r\n0\r\n\r\n", substr((string) stream_get_contents($events), -7));
    $rest = (string) stream_get_contents($socket);
    same("{$how}: stopping lets it finish", "5\r\n01234\r\n0\r\n\r\n", substr($rest, -15));
    for ($try = 0; $try < 300 && ($now = proc_get_status($streamer))['running']; $try++) {
        usleep(10_000);
    }
    same("{$how}: and then it ends", [false, 0], [$now['running'], $now['exitcode']]);
    same("{$how}: the log", [true, true, false, false], [
        preg_match('~ GET /made 200 300\d{4} ~', $log()) === 1, preg_match('/streams\.pep:\d+:\d+  Division by zero\./', $log()) === 1, str_contains($log(), 'left owned memory'), str_contains($log(), 'has left'),
    ]);
}
