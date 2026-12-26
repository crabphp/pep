<?php

declare(strict_types=1);

// A part of http.php: a server that passes requests on to another one and its answers back, piece by piece. The other one is this
// script, so it can break off, wait and say wrong things at any point. With one worker, once as users get it, and once with freed memory filled with
// junk and used again.

$source = <<<'PEP'
    fn gateway(request: http.Request, to: string): http.Response {
        let target = request.path + if request.query == "" { "" } else { "?" + request.query }
        let answer = http.open(http.Call { url: to + target, method: request.method, headers: http.passOn(http.headers(request)), body: request.body, file: request.file, seconds: 1 }) catch {
            http.Failed { reason, problem } -> {
                program.warn(problem)
                return http.Response { status: if reason == http.Reason.Time { 504 } else { 502 } }
            }
        }
        if request.path == "/other" { return http.text("{answer.status}") }
        if request.path == "/marked" { return http.Response { ...answer, status: 203, headers: answer.headers + [http.Header { name: "X-Marked", value: "yes" }] } }
        if request.path == "/read" {
            return http.stream([], fn(send) {
                while true { send((http.read(answer) catch { http.Failed { problem } -> { "<{problem}>" } } ?? break).upper()) }
                send("!")
            })
        }
        if request.path == "/twice" {
            let both = async.map([1, 2], fn(i) { (http.read(answer) catch { _ -> none }) ?? "" })
            return http.text(both.join(","))
        }
        answer
    }

    http.serve("ADDRESS", fn(request) { gateway(request, "OTHER") }, http.Settings { log: true, stopLimit: 5, bodyLimit: 50000000, folder: http.Folder { path: "DIRECTORY/folder", from: 100000 } })?
    PEP;
is_dir("{$directory}/folder") || mkdir("{$directory}/folder", 0o700);

foreach (['as it is' => 0, 'with junk' => 2] as $how => $checking) {
    $port = free_port();
    $file = "{$directory}/gateway-{$port}";
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    $other = (string) stream_socket_get_name($listener, false);
    $program = (new Pep\Compiler(strtr($source, ['ADDRESS' => "127.0.0.1:{$port}", 'OTHER' => "http://{$other}", 'DIRECTORY' => $directory]), 'gateway.pep'))->with($checking, false)->compile();
    if (is_array($program)) {
        same("{$how}: compiles", '', "{$program[0]->position->line}: {$program[0]->getMessage()}");
        break;
    }
    file_put_contents($file, $program);
    chmod($file, 0o700);
    $gateway = proc_open(['taskset', '-c', processors(), $file], [1 => ['file', "{$file}.log", 'a'], 2 => ['file', "{$file}.log", 'a']], $pipes);
    // Also when this breaks off in the middle.
    register_shutdown_function(static fn(): bool => proc_get_status($gateway)['running'] && proc_terminate($gateway));
    for ($try = 0; $try < 100 && !@fsockopen('127.0.0.1', $port); $try++) {
        usleep(20_000);
    }
    $worker = (int) file_get_contents('/proc/' . ($pid = proc_get_status($gateway)['pid']) . "/task/{$pid}/children");
    $files = static fn(): int => count(scandir("/proc/{$worker}/fd") ?: []);
    $most = static fn(): int => preg_match('/VmHWM:\s+(\d+)/', (string) file_get_contents("/proc/{$worker}/status"), $found) === 1 ? (int) $found[1] : 0;
    usleep(50_000);
    $before = $files();
    /** Takes the next connection of the gateway: it, the head of the request, and the body. @return array{resource, string, string} */
    $take = static function () use ($listener): array {
        $socket = stream_socket_accept($listener, 3) ?: throw new RuntimeException('nobody came');
        stream_set_timeout($socket, 3);
        for ($head = ''; !str_ends_with($head, "\r\n\r\n") && ($line = fgets($socket)) !== false; $head .= $line) {
        }
        $length = preg_match('/^Content-Length: (\d+)\r$/mi', $head, $found) === 1 ? (int) $found[1] : 0;

        return [$socket, $head, $length > 0 ? (string) stream_get_contents($socket, $length) : ''];
    };
    /** A request of a client, and the other side of it. @return array{resource, resource, string, string} */
    $through = static function (string $request) use ($port, $take): array {
        fwrite($client = connect($port), $request);

        return [$client, ...$take()];
    };
    /** All that comes until the end. */
    $all = static function ($socket): string {
        for ($text = ''; is_string($part = @fread($socket, 65536)) && $part !== ''; $text .= $part) {
        }

        return $text;
    };

    // What goes there.
    [$client, $socket, $head] = $through("GET /a%20b?x=1&x=2 HTTP/1.1\r\nHost: shop.example\r\nX-A: 1\r\nx-b: \t2 \tb \r\nX-A: 3\r\nConnection: keep-alive, X-Secret , te\r\nX-Secret: 1\r\nTE: trailers\r\nKeep-Alive: 5\r\nProxy-Authorization: x\r\nUpgrade: h2c\r\nUser-Agent: me\r\nCookie: a=b\r\n\r\n");
    same("{$how}: the request", "GET /a%20b?x=1&x=2 HTTP/1.1\r\nHost: {$other}\r\nConnection: close\r\nX-A: 1\r\nx-b: 2  b\r\nX-A: 3\r\nUser-Agent: me\r\nCookie: a=b\r\n\r\n", $head);
    fwrite($socket, "HTTP/1.1 418 I am\r\nContent-Type: text/other\r\nContent-Length: 5\r\nSet-Cookie: a=1\r\nSet-Cookie: b=2\r\nConnection: close, X-Hop\r\nX-Hop: 1\r\nKeep-Alive: 1\r\nX-Last: y\tz\r\n\r\nhello");
    fclose($socket);
    $answer = '';
    while (!str_ends_with($answer, 'hello') && ($part = fread($client, 1000)) !== '' && $part !== false) {
        $answer .= $part;
    }
    same("{$how}: the answer", "HTTP/1.1 418 \r\nContent-Type: text/other\r\nContent-Length: 5\r\nSet-Cookie: a=1\r\nSet-Cookie: b=2\r\nX-Last: y z\r\n\r\nhello", preg_replace('/\r\nDate: [^\r]*/', '', $answer));
    // The connection of the client stays for the next one.
    fwrite($client, "POST /x HTTP/1.1\r\nHost: x\r\nContent-Type: a/b\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabc\r\n0\r\n\r\n");
    [$socket, $head, $body] = $take();
    same("{$how}: a body", ["Content-Type: a/b\r\n", 'abc'], [preg_match('/Content-Type: .*\r\n/', $head, $found) ? $found[0] : '', $body]);
    fwrite($socket, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabc\r\n");
    $r = response($client, true);
    same("{$how}: the first piece is there before the second is made", ['chunked', "3\r\nabc\r\n"], [$r[1]['transfer-encoding'], fread($client, 8)]);
    fwrite($socket, "2;x=y\r\nde");
    same("{$how}: also before its line is whole", "2\r\nde\r\n", fread($client, 7));
    fwrite($socket, "\r\n0\r\nA: b\r\n\r\n");
    same("{$how}: and the end", "0\r\n\r\n", fread($client, 5));
    // A large one, which has a file here and goes on out of that.
    $large = str_repeat(random_bytes(1 << 16), 48);
    fwrite($client = connect($port), "PUT /large HTTP/1.1\r\nHost: x\r\nContent-Length: " . strlen($large) . "\r\n\r\n{$large}");
    [$socket, $head, $body] = $take();
    fwrite($socket, "HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n");
    same("{$how}: a large body", [true, 1, '0', true], [$body === $large, preg_match_all('/^Content-Length: /mi', $head), response($client)[1]['content-length'], str_contains($head, "Content-Type: application/octet-stream\r\n")]);

    // Ways to end, and what the client sees of them.
    foreach ([
        'a length' => ["HTTP/1.1 200 OK\r\nContent-Length: 6\r\n\r\nabc", 'def', 'abcdef', true],
        'until the end' => ["HTTP/1.1 200 OK\r\n\r\nabc", 'def', 'abcdef', true],
        'HTTP/1.0' => ["HTTP/1.0 200 OK\r\n\r\nabc", 'def', 'abcdef', true],
        'nothing' => ["HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n", '', '', true],
        'nothing in chunks' => ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n", "0\r\n\r\n", '', true],
        'more than it says' => ["HTTP/1.1 200 OK\r\nContent-Length: 3\r\n\r\nabcd", 'def', 'abc', true],
        'less than it says' => ["HTTP/1.1 200 OK\r\nContent-Length: 7\r\n\r\nabc", 'def', 'abcdef', false],
        'chunks without the last' => ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabc\r\n", "3\r\ndef\r\n", 'abcdef', false],
        'a chunk that ends in the middle' => ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabc\r\n", "9\r\ndef", 'abcdef', false],
        'a wrong chunk' => ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabc\r\n", 'x', 'abc', false],
    ] as $name => [$first, $second, $body, $isWhole]) {
        foreach (['HTTP/1.1', 'HTTP/1.0'] as $version) {
            [$client, $socket] = $through("GET /x {$version}\r\nHost: x\r\nConnection: close\r\n\r\n");
            fwrite($socket, $first);
            usleep(10_000);
            fwrite($socket, $second);
            fclose($socket);
            if ($version === 'HTTP/1.0') {
                // The streams of PHP may lose the error at the end.
                $raw = socket_import_stream($client);
                for ($text = ''; ($count = @socket_recv($raw, $part, 65536, 0)) > 0; $text .= $part) {
                }
                $isReset = $count === false;
                fwrite($copy = fopen('php://temp', 'r+'), $text);
                rewind($copy);
                $r = response($copy, true);
                $text = (string) stream_get_contents($copy);
            } else {
                $r = response($client, true);
                $text = $all($client);
            }
            $isEnded = isset($r[1]['content-length']) ? strlen($text) === (int) $r[1]['content-length'] : (isset($r[1]['transfer-encoding']) ? str_ends_with($text, "0\r\n\r\n") : !$isReset);
            $text = isset($r[1]['transfer-encoding']) ? (string) preg_replace('/[0-9A-F]+\r\n(.*?)\r\n/s', '$1', $text) : $text;
            // Without a length or chunks only an error says that it is not whole, and may take the last of it along.
            same("{$how}: {$name}, {$version}", [200, $isWhole, true], [$r[0], $isEnded, $text === $body || (!$isWhole && $version === 'HTTP/1.0' && str_starts_with($body, $text)) ?: $text]);
        }
    }
    foreach (["HEAD /x HTTP/1.1\r\nHost: x\r\n\r\n" => ["HTTP/1.1 200 OK\r\nContent-Length: 1234\r\n\r\n", 200, '1234'], "GET /y HTTP/1.1\r\nHost: x\r\n\r\n" => ["HTTP/1.1 304 Not Modified\r\nETag: \"a\"\r\n\r\n", 304, null], "DELETE /y HTTP/1.1\r\nHost: x\r\n\r\n" => ["HTTP/1.1 204 No Content\r\n\r\n", 204, null]] as $request => [$bytes, $status, $length]) {
        [$client, $socket] = $through($request);
        fwrite($socket, $bytes);
        $r = response($client, true);
        fwrite($client, "GET /next HTTP/1.1\r\nHost: x\r\n\r\n");
        [$socket] = $take();
        fwrite($socket, "HTTP/1.1 200 OK\r\nContent-Length: 4\r\n\r\nnext");
        same("{$how}: {$status} without a body", [$status, $length, 'next'], [$r[0], $r[1]['content-length'] ?? null, response($client)[2]]);
    }

    // Changed on the way, not used, and read in between.
    [$client, $socket] = $through($get('/marked'));
    fwrite($socket, "HTTP/1.1 200 OK\r\nContent-Length: 3\r\nX-One: 1\r\n\r\nabc");
    same("{$how}: changed on its way", [203, '1', 'yes', 'abc'], [($r = response($client))[0], $r[1]['x-one'], $r[1]['x-marked'], $r[2]]);
    [$client, $socket] = $through($get('/other'));
    fwrite($socket, "HTTP/1.1 404 No\r\nContent-Length: 300000\r\n\r\nabc");
    same("{$how}: one that is not used is closed", ['404', ''], [response($client)[2], fread($socket, 10)]);
    [$client, $socket] = $through($get('/read'));
    fwrite($socket, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabc\r\n");
    response($client, true);
    $first = fread($client, 8);
    fwrite($socket, "1\r\nd\r\n");
    $second = fread($client, 6);
    fclose($socket);
    same("{$how}: read by the program", ["3\r\nABC\r\n", "1\r\nD\r\n", true], [$first, $second, str_contains((string) fread($client, 200), 'THE CONNECTION ENDED BEFORE THE ANSWER WAS COMPLETE.')]);
    [$client, $socket] = $through($get('/twice'));
    fwrite($socket, "HTTP/1.1 200 OK\r\nContent-Length: 6\r\n\r\n");
    same("{$how}: only one at a time", 500, response($client)[0]);

    // 502 and 504.
    foreach (['nothing at all' => ['', 502], 'no HTTP' => ["hello\r\n\r\n", 502], 'half a head' => ["HTTP/1.1 200 OK\r\nA: b", 502], 'two lengths' => ["HTTP/1.1 200 OK\r\nContent-Length: 1\r\nContent-Length: 2\r\n\r\nab", 502]] as $name => [$bytes, $status]) {
        [$client, $socket] = $through($get('/x'));
        fwrite($socket, $bytes);
        fclose($socket);
        same("{$how}: {$name}", $status, response($client)[0]);
    }
    $start = microtime(true);
    [$client, $socket] = $through($get('/x'));
    same("{$how}: no answer in time", [504, true], [response($client)[0], microtime(true) - $start > 0.9 && microtime(true) - $start < 2.3]);
    [$client, $socket] = $through($get('/x'));
    fwrite($socket, "HTTP/1.1 200 OK\r\n\r\nabc");
    same("{$how}: nothing more in time", "3\r\nabc\r\n", (static function () use ($client, $all): string { response($client, true); return $all($client); })());

    // A client that leaves while nothing comes: the other side hears of it at once.
    [$client, $socket] = $through($get('/x'));
    fwrite($socket, "HTTP/1.1 200 OK\r\n\r\ndata: 1\n\n");
    response($client, true);
    fread($client, 20);
    $start = microtime(true);
    socket_set_option(@socket_import_stream($client), SOL_SOCKET, SO_LINGER, ['l_onoff' => 1, 'l_linger' => 0]);
    fclose($client);
    same("{$how}: who leaves is not waited for", ['', true], [(string) fread($socket, 1), microtime(true) - $start < 0.3 ?: microtime(true) - $start]);
    // The usual end of a connection, while nothing comes, and before the first piece.
    foreach (["HTTP/1.1 200 OK\r\n\r\ndata: 1\n\n", "HTTP/1.1 200 OK\r\n\r\n"] as $bytes) {
        [$client, $socket] = $through($get('/x'));
        fwrite($socket, $bytes);
        response($client, true);
        str_ends_with($bytes, "\n\n") && !str_ends_with($bytes, "\r\n") && fread($client, 20);
        usleep(20_000);
        $start = microtime(true);
        stream_socket_shutdown($client, STREAM_SHUT_RDWR);
        fclose($client);
        same("{$how}: nor who only says goodbye", ['', true], [(string) fread($socket, 1), microtime(true) - $start < 0.3 ?: microtime(true) - $start]);
    }

    // A slow client holds up the other side, and nothing piles up in between.
    $atFirst = $most();
    [$client, $socket] = $through($get('/x'));
    fwrite($socket, "HTTP/1.1 200 OK\r\nContent-Length: 100000000\r\n\r\n");
    stream_set_blocking($socket, false);
    $part = str_repeat('0123456789abcdef', 4096);
    $sent = 0;
    for ($i = 0; $i < 100; $i++) {
        while (($count = (int) @fwrite($socket, $part)) > 0) {
            $sent += $count;
        }
        usleep(1000);
    }
    same("{$how}: a slow client", true, $sent > 100_000 && $sent < 20_000_000 && $most() - $atFirst < 1500 ?: [$sent, $most() - $atFirst]);
    fclose($client);
    fclose($socket);

    // Many that end at any point, on either side.
    for ($i = 0; $i < 200; $i++) {
        [$client, $socket] = $through($get(['/x', '/read', '/other', '/marked'][$i % 4]));
        $bytes = ["HTTP/1.1 200 OK\r\nContent-Length: 300000\r\n\r\n" . substr($large, 0, 300_000), "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n30000\r\n" . substr($large, 0, 0x30000) . "\r\n0\r\n\r\n"][$i % 2];
        stream_set_blocking($socket, false);
        fwrite($socket, substr($bytes, 0, mt_rand(0, strlen($bytes))));
        $i % 3 === 0 ? fclose($client) : fclose($socket);
        usleep(mt_rand(0, 1000));
        $client = $socket = null;
    }
    usleep(2_500_000);
    same("{$how}: nothing stays open", [$before, $worker], [$files(), (int) file_get_contents("/proc/{$pid}/task/{$pid}/children")]);

    // Stopping lets one finish.
    [$client, $socket] = $through($get('/x'));
    fwrite($socket, "HTTP/1.1 200 OK\r\nContent-Length: 6\r\n\r\nabc");
    proc_terminate($gateway);
    usleep(600_000);
    fwrite($socket, 'def');
    same("{$how}: stopping lets it finish", 'abcdef', response($client)[2]);
    for ($try = 0; $try < 300 && ($now = proc_get_status($gateway))['running']; $try++) {
        usleep(10_000);
    }
    $log = (string) file_get_contents("{$file}.log");
    same("{$how}: and then it ends", [false, 0, false, true], [$now['running'], $now['exitcode'], str_contains($log, 'left owned memory'), str_contains($log, 'The answer that is passed on here broke off: The connection ended before the answer was complete.')]);
}
