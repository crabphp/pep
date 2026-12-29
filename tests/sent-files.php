<?php

declare(strict_types=1);

// A part of http.php: answers that are files, large and small, to clients that are slow or leave, with one worker. Once as
// users get it, and once with freed memory filled with junk and used again.

$source = <<<'PEP'
    fn open(path: string, headers: map<string, string> = []): http.Response {
        http.file("DIRECTORY/sent/" + path, headers) catch { file.Problem { path: at, problem } -> http.Response { status: 404, body: "{at.slice(-5)}: {problem}" } }
    }

    // Middleware: it changes a response as any other.
    fn marked(next: fn(http.Request): http.Response): fn(http.Request): http.Response {
        fn(request) {
            let mut response = next(request)
            response.headers.push(http.Header { name: "X-Marked", value: "{response.body.len}" })
            if request.query == "copy" { response = http.Response { ...response, status: 203 } }
            if request.query == "other" { response = http.Response { ...response, body: "other" } }
            if request.query == "late" { time.sleep(0.05) }
            if request.query == "short" { file.write("DIRECTORY/sent/short", "a") catch { _ -> {} } }
            response
        }
    }

    fn handle(request: http.Request): http.Response {
        let path = request.path.slice(1)
        if path == "hello" { return http.text("Hello") }
        if path == "export" { return open("large", ["content-type": "text/csv", "Content-Disposition": "attachment; filename=\"orders.csv\""]) }
        if path.startsWith("static/") { return http.static(http.Request { ...request, path: path.slice(6) }, "DIRECTORY/sent") ?? http.Response { status: 404 } }
        if path == "tagged" { return open("large", ["ETag": request.query]) }
        if path == "whole" { return open("large", ["Accept-Ranges": "none"]) }
        if path == "many" {
            let mut all: list<http.Response> = []
            for i in 0..20 { all.push(open(if i % 2 == 0 { "large" } else { "small.html" })) }
            return all[request.query.toInt() ?? 0]
        }
        if path == "mistake" {
            open("large")
            return http.text("{1 / request.body.len}")
        }
        if path == "made" { return http.Response { file: request.query.toInt() ?? 0 } }
        if path == "own" { return open("large", ["Content-Length": "5"]) }
        if path == "nothing" { return http.Response { ...open("large"), status: 204 } }
        open(path)
    }

    fn wrong(status: int, reason: string): http.Response { open("small.html") }

    http.serve("ADDRESS", marked(handle), http.Settings { log: true, problem: wrong, stopLimit: 5 })?
    PEP;
mkdir("{$directory}/sent");
mkdir("{$directory}/sent/folder");
posix_mkfifo("{$directory}/sent/pipe", 0o600);
$random = random_bytes(1 << 20);
file_put_contents("{$directory}/sent/large", $large = str_repeat($random, 24) . 'the end');
file_put_contents("{$directory}/sent/small.html", '<b>small</b>');
file_put_contents("{$directory}/sent/empty", '');
file_put_contents("{$directory}/sent/65536", $edge = substr($random, 0, 65536));
file_put_contents("{$directory}/sent/65537", "{$edge}a");
file_put_contents("{$directory}/sent/locked", 'a');
chmod("{$directory}/sent/locked", 0);

foreach (['as it is' => 0, 'with junk' => 2] as $how => $checking) {
    $port = free_port();
    $file = "{$directory}/sender-{$port}";
    file_put_contents($file, (new Pep\Compiler(strtr($source, ['ADDRESS' => "127.0.0.1:{$port}", 'DIRECTORY' => $directory]), 'sent.pep'))->with($checking, false)->compile());
    chmod($file, 0o700);
    $sender = proc_open(['taskset', '-c', processors(), $file], [1 => ['file', "{$file}.log", 'a'], 2 => ['file', "{$file}.log", 'a']], $pipes);
    for ($try = 0; $try < 100 && !@fsockopen('127.0.0.1', $port); $try++) {
        usleep(20_000);
    }
    $worker = (int) file_get_contents('/proc/' . ($pid = proc_get_status($sender)['pid']) . "/task/{$pid}/children");
    $files = static fn(): int => count(scandir("/proc/{$worker}/fd") ?: []);
    $memory = static fn(): int => preg_match('/VmRSS:\s+(\d+)/', (string) file_get_contents("/proc/{$worker}/status"), $found) === 1 ? (int) $found[1] : 0;
    $one = static fn(string $target, string $more = ''): ?array => ask($get($target, $more), $port);
    usleep(50_000);
    $before = $files();

    foreach (['large' => [$large, 'application/octet-stream'], 'small.html' => ['<b>small</b>', 'text/html; charset=utf-8'], 'empty' => ['', 'application/octet-stream'], '65536' => [$edge, 'application/octet-stream'], '65537' => ["{$edge}a", 'application/octet-stream']] as $name => [$text, $type]) {
        $r = $one("/{$name}");
        same("{$how}: the file {$name}", [200, $type, (string) strlen($text), '0', true], [$r[0], $r[1]['content-type'], $r[1]['content-length'], $r[1]['x-marked'], $r[2] === $text]);
    }
    $r = $one('/export');
    same("{$how}: headers of its own", [200, 'text/csv', 'attachment; filename="orders.csv"', true], [$r[0], $r[1]['content-type'], $r[1]['content-disposition'], $r[2] === $large]);
    same("{$how}: a copy, and one after waiting", [203, true, 200, true], [($r = $one('/large?copy'))[0], $r[2] === $large, ($r = $one('/large?late'))[0], $r[2] === $large]);
    same("{$how}: a body in the place of the file", [200, 'other', '5'], [($r = $one('/large?other'))[0], $r[2], $r[1]['content-length']]);
    foreach (['none1' => 'there is no such file', 'folder' => 'it is a directory', 'pipe' => 'it is no file with an end, but a device or a pipe', ...posix_getuid() === 0 ? [] : ['locked' => 'this program may not do that']] as $name => $problem) {
        same("{$how}: no file {$name}", [404, substr("/{$name}", -5) . ": {$problem}"], [($r = $one("/{$name}"))[0], $r[2]]);
    }
    foreach (['/mistake', '/made?5', '/made?-5', '/made?65541', '/made?9223372036854775807', '/own'] as $target) {
        same("{$how}: {$target} is a mistake, whose answer can be a file", [500, '<b>small</b>'], [($r = $one($target))[0], $r[2]]);
    }
    same("{$how}: so can that to a request that is refused", [400, '<b>small</b>', 'close'], [($r = ask("GET / HTTP/1.1\r\n\r\n", $port))[0], $r[2], $r[1]['connection']]);
    same("{$how}: many files, and one of them", [true, '<b>small</b>'], [$one('/many?4')[2] === $large, $one('/many?5')[2]]);

    // Parts of a file, against the file itself.
    $part = static function (string $target, string $range, string $more = '') use ($one): array {
        $r = $one($target, "Range: {$range}\r\n{$more}");

        return [$r[0], $r[1]['content-range'] ?? null, $r[2], $r[1]['accept-ranges'] ?? null, $r[1]['content-length'] ?? null];
    };
    $of = static fn(string $text, int $from, int $to): array => [206, "bytes {$from}-{$to}/" . strlen($text), substr($text, $from, $to - $from + 1), 'bytes', (string) ($to - $from + 1)];
    $all = static fn(string $text): array => [200, null, $text, 'bytes', (string) strlen($text)];
    $none = static fn(string $text): array => [416, 'bytes */' . strlen($text), '', 'bytes', '0'];
    foreach (['/large' => $large, '/static/large' => $large, '/65536' => $edge, '/65537' => "{$edge}a", '/large?late' => $large, '/static/small.html' => '<b>small</b>'] as $target => $text) {
        $end = strlen($text) - 1;
        $wanted = [
            'bytes=0-0' => $of($text, 0, 0), 'bytes=0-' => $of($text, 0, $end), 'BYTES=3-7' => $of($text, 3, 7), "bytes={$end}-" => $of($text, $end, $end), "bytes=5-{$end}" => $of($text, 5, $end), 'bytes=005-99999999999999999999999' => $of($text, 5, $end),
            'bytes=-1' => $of($text, $end, $end), 'bytes=-7' => $of($text, $end - 6, $end), 'bytes=-99999999999999999999999' => $of($text, 0, $end),
            'bytes=' . ($end + 1) . '-' => $none($text), 'bytes=99999999999999999999999-' => $none($text), 'bytes=-0' => $none($text),
            'bytes=0-1,3-4' => $all($text), 'bytes=0-1,' => $all($text), 'bytes=7-3' => $all($text), 'bytes=-' => $all($text), 'bytes=' => $all($text), 'bytes' => $all($text), '0-1' => $all($text), 'bytes=a-3' => $all($text), 'bytes=1-b' => $all($text),
            'bytes=--1' => $all($text), 'bytes=+1-2' => $all($text), 'bytes= 1-2' => $all($text), 'lines=0-1' => $all($text), '' => $all($text),
        ];
        for ($i = 0; $i < 20; $i++) {
            $from = mt_rand(0, $end);
            $to = mt_rand($from, min($end, $from + [10, 65_535, 65_536, 65_537, 10_000_000][$i % 5]));
            $wanted["bytes={$from}-{$to}"] = $of($text, $from, $to);
        }
        foreach ($wanted as $range => $expected) {
            $given = $part($target, $range);
            same("{$how}: {$target} with {$range}", true, $given === $expected ?: array_replace($given, [2 => substr($given[2], 0, 50) . ' ' . strlen($given[2])]));
        }
    }
    same("{$how}: parts of an empty file", [$none(''), $none(''), $all('')], [$part('/empty', 'bytes=0-'), $part('/empty', 'bytes=-0'), $part('/empty', 'bytes=-5')]);
    same("{$how}: two ranges in two lines", $all('<b>small</b>'), $part('/small.html', 'bytes=0-1', "Range: bytes=3-4\r\n"));
    same("{$how}: no part of another answer", [[203, null, true, null], [200, null, 'other', null], [200, null, true, 'none']], [
        [($r = $part('/large?copy', 'bytes=0-1'))[0], $r[1], $r[2] === $large, $r[3]], array_slice($part('/large?other', 'bytes=0-1'), 0, 4), [($r = $part('/whole', 'bytes=0-1'))[0], $r[1], $r[2] === $large, $r[3]],
    ]);
    same("{$how}: only GET", [200, 200, 'bytes', (string) strlen($large)], [
        ask("POST /small.html HTTP/1.1\r\nHost: x\r\nRange: bytes=0-1\r\nContent-Length: 0\r\n\r\n", $port)[0],
        ($r = (static function () use ($port): ?array { fwrite($s = connect($port), "HEAD /large HTTP/1.1\r\nHost: x\r\nRange: bytes=0-1\r\n\r\n"); return response($s, true); })())[0], $r[1]['accept-ranges'] ?? null, $r[1]['content-length'],
    ]);
    // A download that goes on, unless the file is another one by now.
    file_put_contents("{$directory}/sent/changes", 'the first one');
    $tag = $one('/changes')[1]['etag'];
    $changed = $one('/static/changes')[1]['last-modified'];
    same("{$how}: only one of the two", [true, false, false], [preg_match('/^"[\d-]+"$/', $tag) === 1, isset($one('/changes')[1]['last-modified']), isset($one('/static/changes')[1]['etag'])]);
    same("{$how}: the same file", [[206, 'first'], [206, 'first'], [200, 'the first one'], [200, 'the first one'], [200, 'the first one']], array_map(static fn(array $r): array => [$r[0], $r[2]], [
        $part('/changes', 'bytes=4-8', "If-Range: {$tag}\r\n"), $part('/static/changes', 'bytes=4-8', "If-Range: {$changed}\r\n"), $part('/changes', 'bytes=4-8', "If-Range: W/{$tag}\r\n"),
        $part('/changes', 'bytes=4-8', "If-Range: {$changed}\r\n"), $part('/static/changes', 'bytes=4-8', "If-Range: Sat, 26 Dec 2020 00:00:00 GMT\r\n"),
    ]));
    usleep(20_000);
    file_put_contents("{$directory}/sent/changes", 'the other one');
    // Without a value it once was the same as the one of the two that the answer does not have.
    same("{$how}: an empty If-Range, and a time with other signs in it", [200, 200, 200], [$part('/changes', 'bytes=4-8', "If-Range:\r\n")[0], $part('/static/changes', 'bytes=4-8', "If-Range:\r\n")[0], $one("/static/changes", "If-Modified-Since: XXXXX14 Nov 2099X22X13X20 GMT\r\n")[0]]);
    same("{$how}: another one", $all('the other one'), $part('/changes', 'bytes=4-8', "If-Range: {$tag}\r\n"));
    same("{$how}: with a tag of its own", [['"a"', 206], ['"a"', 200], ['W/"a"', 200]], array_map(static fn(array $two): array => [($r = $one("/tagged?{$two[0]}", "Range: bytes=1-2\r\nIf-Range: {$two[1]}\r\n"))[1]['etag'], $r[0]], [['"a"', '"a"'], ['"a"', '"b"'], ['W/"a"', 'W/"a"']]));

    // In the order of the requests, also when the client reads only later.
    $socket = connect($port);
    fwrite($socket, $get('/hello') . $get('/large') . $get('/small.html') . "HEAD /large HTTP/1.1\r\nHost: x\r\n\r\n" . $get('/nothing') . $get('/large?late') . $get('/65537') . $get('/hello', "Connection: close\r\n"));
    usleep(100_000);
    $all = [response($socket)[2], response($socket)[2] === $large, response($socket)[2], ($r = response($socket, true))[1]['content-length'], ($r = response($socket))[0], $r[2], response($socket)[2] === $large, strlen(response($socket)[2]), response($socket)[2], response($socket)];
    same("{$how}: several at once", ['Hello', true, '<b>small</b>', (string) strlen($large), 204, '', true, 65537, 'Hello', null], $all);
    same("{$how}: HTTP/1.0 closes after it", true, (static function () use ($port, $large): bool { fwrite($s = connect($port), "GET /large HTTP/1.0\r\n\r\n"); return str_ends_with((string) stream_get_contents($s), "\r\n\r\n{$large}"); })());

    // Behind a large file one that waits, and then another file: that goes on when there is room for it, whatever the first one has left behind.
    $socket = connect($port);
    stream_set_timeout($socket, 3);
    fwrite($socket, $get('/large') . $get('/small.html?late') . $get('/large') . $get('/hello', "Connection: close\r\n"));
    same("{$how}: a file, one that waits, and a file", [true, '<b>small</b>', true, 'Hello'], [response($socket)[2] === $large, (response($socket) ?? [2 => null])[2], (response($socket) ?? [2 => null])[2] === $large, (response($socket) ?? [2 => null])[2]]);
    // Or answers for which there is no room, while the next request waits already. The client takes a little at a time and the
    // last piece of the file is half a megabyte, so the room is small when that is gone.
    $right = 0;
    for ($i = 0; $i < 10; $i++) {
        $socket = connect($port);
        stream_set_timeout($socket, 3);
        fwrite($socket, $get('/large', 'Range: bytes=0-' . (16 << 20) - 1 . "\r\n") . str_repeat($get('/65536'), 15) . $get('/small.html?late') . $get('/hello', "Connection: close\r\n"));
        for ($length = 0, $end = ''; ($more = (string) fread($socket, 65_536)) !== ''; $end = substr($end . $more, -20)) {
            $length += strlen($more);
            usleep($length > 8 << 20 ? 300 : 0);
        }
        $right += $length > (16 << 20) + 15 * 65_536 && str_ends_with($end, "\r\n\r\nHello") ? 1 : 0;
        fclose($socket);
    }
    same("{$how}: a file, small ones without room, and one that waits", 10, $right);

    // Clients that read slowly are in nobody's way, and those that leave take nothing with them.
    $slow = [];
    for ($i = 0; $i < 20; $i++) {
        fwrite($slow[] = connect($port), $get($i % 2 === 0 ? '/large' : '/large?late'));
    }
    usleep(100_000);
    $start = microtime(true);
    same("{$how}: others are served", 'Hello', $one('/hello')[2]);
    same("{$how}: and at once", true, microtime(true) - $start < 0.2);
    same("{$how}: with little memory", true, $memory() < 12_000 ?: $memory());
    for ($i = 0; $i < 10; $i++) {
        fread($slow[$i], 100_000);
        fclose($slow[$i]);
    }
    $right = 0;
    for ($i = 10; $i < 20; $i++) {
        $right += response($slow[$i])[2] === $large ? 1 : 0;
    }
    same("{$how}: each gets all of it", 10, $right);
    for ($i = 0; $i < 50; $i++) {
        fwrite($socket = connect($port), $get(['/large', '/large?late', '/many?2', '/mistake'][$i % 4]));
        usleep(mt_rand(0, 3000));
        fclose($socket);
    }
    $slow = [];
    usleep(200_000);
    same("{$how}: no file stays open", $before, $files());

    // A file that changes meanwhile. The head has said how long it is.
    file_put_contents("{$directory}/sent/shrinks", $large);
    fwrite($socket = connect($port), $get('/shrinks') . $get('/hello'));
    fread($socket, 1000);
    ftruncate($handle = fopen("{$directory}/sent/shrinks", 'r+'), 100);
    $rest = (string) stream_get_contents($socket);
    same("{$how}: one that shrinks ends the connection", [true, false], [strlen($rest) < strlen($large), str_contains($rest, 'Hello')]);
    file_put_contents("{$directory}/sent/goes", $large);
    fwrite($socket = connect($port), $get('/goes', "Connection: close\r\n"));
    $first = fread($socket, 1000);
    unlink("{$directory}/sent/goes");
    same("{$how}: one that is deleted is sent to its end", true, str_ends_with($first . stream_get_contents($socket), "\r\n\r\n{$large}"));
    file_put_contents("{$directory}/sent/short", 'longer');
    same("{$how}: a small one that became shorter", [500, "Something went wrong here.\n"], [($r = $one('/short?short'))[0], $r[2]]);

    if ($isSlow) {
        fwrite($socket = connect($port, 40), $get('/large'));
        sleep(33);
        same("{$how}: who reads nothing for 30 seconds is left", $before, $files());
        fclose($socket);
    }

    // Stopping finishes what is on its way.
    fwrite($socket = connect($port), $get('/large'));
    fread($socket, 1000);
    proc_terminate($sender);
    usleep(1_000_000);
    same("{$how}: stopping lets it finish", true, str_ends_with((string) stream_get_contents($socket), 'the end'));
    for ($try = 0; $try < 200 && ($now = proc_get_status($sender))['running']; $try++) {
        usleep(10_000);
    }
    same("{$how}: and then it ends", [false, 0], [$now['running'], $now['exitcode']]);
    $log = (string) file_get_contents("{$file}.log");
    same("{$how}: the log has its length", true, preg_match_all('~ GET /large 200 25166\d\d\d ~', $log) > 5);
    same("{$how}: and what went wrong", [true, 4, true, false], [
        str_contains($log, 'A file became shorter while it was sent, so its answer was broken off.'), substr_count($log, 'The file of this response is closed, as it was opened for another request. Call `http.file` or `http.static` for each answer.'),
        str_contains($log, 'The server writes the header `Content-Length` itself.'), str_contains($log, 'left owned memory'),
    ]);
}
chmod("{$directory}/sent/locked", 0o600);
