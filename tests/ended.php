<?php

declare(strict_types=1);

// A part of http.php: what http.ended says of the end of each kind of answer, once for each, and how much of it Linux has taken. Once
// as users get it, and once with freed memory filled with junk and used again.

$source = <<<'PEP'
    error Bad { at: int }

    fn note(text: string) { file.append("DIRECTORY/ended/notes", text + "\n") catch { _ -> {} } }

    fn bytes(count: int): string { "0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ-\n".repeat(count / 64 + 1).slice(0, count) }

    // `sizes` of the pieces, up to the first that is below 0.
    fn made(sizes: list<int>): http.Response {
        http.stream([], fn(send) {
            for size in sizes {
                if size == -1 { print("{1 / (size + 1)}") }
                if size == -2 { fail Bad { at: size } }
                if size == -3 { time.sleep(0.01) } else { send(bytes(size)) }
            }
        })
    }

    fn told(name: string, answer: http.Response): http.Response {
        // It remembers what is in the memory of its request, and may wait and forget what it has.
        let id = "{name} {http.asked().path}"
        http.ended(answer, fn(end, sent) {
            if http.asked().query.endsWith("late") { time.sleep(0.01) }
            note("{id} {end} {sent}")
        })
    }

    fn sent(path: string): http.Response { http.file("DIRECTORY/ended/{path}") catch { _ -> http.Response { status: 404 } } }

    fn answer(request: http.Request): http.Response {
        let numbers = request.query.split(",").map(fn(part) { part.toInt() ?? 0 })
        if request.path.startsWith("/static/") {
            return told("a", http.static(http.Request { ...request, path: request.path.slice(7) }, "DIRECTORY/ended") ?? return http.Response { status: 404 })
        }
        match request.path {
            "/plain" -> http.text("plain")
            "/text" -> told("a", http.text(bytes(numbers[0])))
            "/made" -> told("a", made(numbers))
            "/large" | "/small" | "/short" -> told("a", sent(request.path.slice(1)))
            "/empty" -> told("a", http.Response { status: 204, body: "nobody gets this" })
            // As the server that is asked is this one, it goes on while this waits.
            "/pass" -> told("a", http.open(http.Call { url: "http://ADDRESS{request.query}" }) catch { _ -> http.text("") })
            "/twice" -> told("b", told("a", sent("large")))
            "/copy" -> http.Response { ...told("a", http.text("copy")), status: 201, body: "copied" }
            // Of these, only one is sent, or none.
            "/other" -> {
                let unused = told("a", sent("large"))
                told("b", http.text("the other"))
            }
            "/lost" -> {
                let first = told("a", http.text("lost"))
                if numbers[0] == 1 { print("{1 / (numbers[0] - 1)}") }
                if numbers[0] == 2 { return http.Response { ...first, status: 99 } }
                http.text("not {first.body}")
            }
            // What the request has is there for the function, and is given back after it.
            "/held" -> {
                file.lock("DIRECTORY/ended/lock") catch { _ -> return http.text("") }
                let reader = file.open("DIRECTORY/ended/lines") catch { _ -> return http.text("") }
                let all = http.ended(if numbers[0] == 0 { sent("large") } else { made(numbers) }, fn(_, sent) {
                    time.sleep(0.02)
                    let isLocked = program.run("flock", ["-n", "DIRECTORY/ended/lock.lock", "true"])?.status != 0
                    note("held {file.line(reader) ?? "none"} {isLocked}")
                })
                http.ended(all, fn(_, sent) { fail Bad { at: 5 } })
            }
            "/broken" -> http.ended(http.ended(http.text("a"), fn(_, sent) { print("{sent / (sent - 1)}") }), fn(end, sent) { note("before {end} {sent}") })
            "/pieces" -> async.wait(async.start(fn() { told("a", http.text("from a piece")) }))
            "/what" -> http.ended(made(numbers), fn(end, _) { note("{end} {if let one = http.mistake() { one.message } else { "-" }}") })
            _ -> http.Response { status: 404 }
        }
    }

    fn handle(request: http.Request): http.Response {
        let response = answer(request)
        if request.query.endsWith("waits") { time.sleep(0.05) }
        response
    }

    fn problem(status: int, reason: string): http.Response { http.ended(http.text("problem {status}"), fn(end, sent) { note("p {status} {end} {sent}") }) }

    http.serve("ADDRESS", handle, http.Settings { log: true, stopLimit: 5, problem, ended: fn(status, end) { note("setting {status} {end}") } })?
    PEP;
$bytes = static fn(int $count): string => substr(str_repeat("0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ-\n", intdiv($count, 64) + 1), 0, $count);
@mkdir("{$directory}/ended");
file_put_contents("{$directory}/ended/lines", "one\ntwo\n");
file_put_contents("{$directory}/ended/small", str_repeat('s', 5000));
file_put_contents("{$directory}/ended/large", $largeFile = str_repeat("0123456789abcde\n", 500_000));
$noted = static function (int $lines) use ($directory): array {
    $file = "{$directory}/ended/notes";
    for ($try = 0; $try < 300 && substr_count((string) @file_get_contents($file), "\n") < $lines; $try++) {
        usleep(10_000);
    }
    usleep(20_000);
    $text = (string) @file_get_contents($file);
    @unlink($file);

    return $text === '' ? [] : explode("\n", rtrim($text));
};
/** The body of an answer that may be in chunks and may break off. */
$bodyOf = static function (string $answer): string {
    [$head, $body] = explode("\r\n\r\n", $answer, 2) + ['', ''];
    if (!str_contains($head, 'chunked')) {
        return $body;
    }
    for ($text = ''; preg_match('/^([0-9A-F]+)\r\n/', $body, $found) === 1; $body = substr($body, strlen($found[0]) + hexdec($found[1]) + 2)) {
        $text .= substr($body, strlen($found[0]), (int) hexdec($found[1]));
    }

    return $text;
};

foreach (['as it is' => 0, 'with junk' => 2] as $how => $checking) {
    $port = free_port();
    $file = "{$directory}/ender-{$port}";
    $program = (new Pep\Compiler(strtr($source, ['ADDRESS' => "127.0.0.1:{$port}", 'DIRECTORY' => $directory]), 'ended.pep'))->with($checking, false)->compile();
    if (is_array($program)) {
        same("{$how}: compiles", '', "{$program[0]->position->line}: {$program[0]->getMessage()}");
        break;
    }
    file_put_contents($file, $program);
    chmod($file, 0o700);
    $ender = proc_open(['taskset', '-c', processors(), $file], [1 => ['file', "{$file}.log", 'a'], 2 => ['file', "{$file}.log", 'a']], $pipes);
    register_shutdown_function(static fn(): bool => proc_get_status($ender)['running'] && proc_terminate($ender));
    for ($try = 0; $try < 100 && !@fsockopen('127.0.0.1', $port); $try++) {
        usleep(20_000);
    }
    $worker = (int) file_get_contents('/proc/' . ($pid = proc_get_status($ender)['pid']) . "/task/{$pid}/children");
    $files = static fn(): int => count(scandir("/proc/{$worker}/fd") ?: []);
    $log = static fn(): string => (string) file_get_contents("{$file}.log");
    usleep(50_000);
    $before = $files();
    /** All that comes on a connection that ends after it. */
    $one = static function (string $target, string $more = '', string $method = 'GET', string $version = '1.1') use ($port): string {
        fwrite($socket = connect($port), "{$method} {$target} HTTP/{$version}\r\nHost: x\r\nConnection: close\r\n{$more}\r\n");

        return (string) stream_get_contents($socket);
    };

    // Each kind of answer that comes whole.
    foreach ([
        ['/text?5', '', 5], ['/text?3000000', '', 3_000_000], ['/text?0', '', 0], ['/text?70000,waits', '', 70_000], ['/text?5,late', '', 5],
        ['/small', '', 5000], ['/large', '', 8_000_000], ['/large?waits', '', 8_000_000], ['/large?late', '', 8_000_000],
        ['/large', "Range: bytes=100-299\r\n", 200], ['/large', "Range: bytes=1000000-\r\n", 7_000_000], ['/large', "Range: bytes=9000000-\r\n", 0],
        ['/static/large', '', 8_000_000], ['/static/small', "Range: bytes=-7\r\n", 7],
        ['/pass?/large', '', 8_000_000], ['/pass?/plain', '', 5],
        ['/made?5,-3,70000,1', '', 70_006], ['/made?', '', 0], ['/made?3000000,-3,1', '', 3_000_001], ['/empty', '', 0],
    ] as [$target, $more, $size]) {
        $answer = $one($target, $more);
        $path = strtok($target, '?');
        $isStream = str_starts_with($target, '/made') || $path === '/pass';
        same("{$how}: {$target} {$more}", [$size, ["a {$path} Whole {$size}", ...$isStream ? ['setting 200 Whole'] : [], ]], [strlen($bodyOf($answer)), array_values(array_filter($noted($isStream ? ($target === '/pass?/large' ? 3 : 2) : 1), static fn(string $line): bool => $line !== 'a /large Whole 8000000' || $path !== '/pass'))]);
    }
    same("{$how}: a file that the browser has", [true, ['a /static/large Whole 0']], [str_starts_with($one('/static/large', 'If-Modified-Since: ' . gmdate('D, d M Y H:i:s') . " GMT\r\n"), 'HTTP/1.1 304'), $noted(1)]);
    foreach (['/large', '/text?70000', '/made?5'] as $target) {
        same("{$how}: HEAD {$target}", ['', ['a ' . strtok($target, '?') . ' Whole 0']], [$bodyOf($one($target, '', 'HEAD')), $noted(1)]);
    }
    foreach (['/large' => 8_000_000, '/text?70000' => 70_000, '/made?5,-3,70000' => 70_005] as $target => $size) {
        same("{$how}: HTTP/1.0 {$target}", [$size, 'a ' . strtok($target, '?') . " Whole {$size}"], [strlen($bodyOf($one($target, '', 'GET', '1.0'))), $noted(1)[0]]);
    }

    // Changed, copied, and two for one answer. Each is called once, also those whose answer is never sent.
    same("{$how}: two of them", [8_000_000, ['b /twice Whole 8000000', 'a /twice Whole 8000000']], [strlen($bodyOf($one('/twice'))), $noted(2)]);
    same("{$how}: a copy with another body", ['copied', ['a /copy Whole 6']], [$bodyOf($one('/copy')), $noted(1)]);
    same("{$how}: from a piece of work", ['from a piece', ['a /pieces Whole 12']], [$bodyOf($one('/pieces')), $noted(1)]);
    same("{$how}: one of two", ['the other', ['b /other Whole 9', 'a /other Broken 0']], [$bodyOf($one('/other')), $noted(2)]);
    same("{$how}: another answer", ['not lost', ['a /lost Broken 0']], [$bodyOf($one('/lost?0')), $noted(1)]);
    foreach ([1, 2] as $kind) {
        same("{$how}: a 500 in its place {$kind}", ['problem 500', ['p 500 Whole 11', 'a /lost Broken 0']], [$bodyOf($one("/lost?{$kind}")), $noted(2)]);
    }
    same("{$how}: a request that is refused", ['problem 400', ['p 400 Whole 11']], [$bodyOf($one('nothing')), $noted(1)]);
    foreach (['-1' => ['problem 500', ['p 500 Whole 11', 'a /made Broken 0']], '5,-1' => [$bytes(5), ['a /made Broken 5', 'setting 200 Broken']], '3000000,-3,7,-2' => [$bytes(3_000_007), ['a /made Broken 3000007', 'setting 200 Broken']]] as $sizes => $expected) {
        same("{$how}: a stream that breaks off, {$sizes}", $expected, [$bodyOf($one("/made?{$sizes}")), $noted(2)]);
    }
    $one('/what?5,-1');
    same("{$how}: what was wrong", ['Broken Division by zero.', 'setting 200 Broken'], $noted(2));

    // A mistake or a failure in the function harms nothing else.
    fwrite($socket = connect($port), $get('/broken') . $get('/plain'));
    same("{$how}: a mistake in the function", ['a', 'plain', ['before Whole 1'], 1], [response($socket)[2], response($socket)[2], $noted(1), substr_count($log(), 'Division by zero') - substr_count($log(), '{ at') >= 1 ? 1 : 0]);
    foreach (['0' => 8_000_000, '5,-3,6' => 11] as $query => $size) {
        $asked = substr_count($log(), 'The function of this `http.ended` has failed: Bad { at: 5 }');
        same("{$how}: what the request has open, {$query}", [$size, 'held one true', 0, 1], [strlen($bodyOf($one("/held?{$query}"))), $noted($size === 11 ? 2 : 1)[0], (static function () use ($directory): int { exec('flock -w 2 ' . escapeshellarg("{$directory}/ended/lock.lock") . ' true', $_, $status); return $status; })(), substr_count($log(), 'The function of this `http.ended` has failed: Bad { at: 5 }') - $asked]);
    }

    // Several on one connection, which stays and keeps the order, also when the client reads late.
    $socket = connect($port);
    fwrite($socket, $get('/large') . $get('/text?70000,late') . $get('/made?5,-3,6') . $get('/plain') . $get('/small?late') . $get('/large?late') . $get('/text?3') . $get('/large') . $get('/plain'));
    usleep(100_000);
    $all = [];
    foreach (range(1, 9) as $i) {
        $all[] = $i === 3 ? strlen($streamed($socket)[2]) : strlen(response($socket)[2]);
    }
    same("{$how}: several at once", [8_000_000, 70_000, 11, 5, 5000, 8_000_000, 3, 8_000_000, 5], $all);
    same("{$how}: and all are told", ['a /large Whole 8000000', 'a /text Whole 70000', 'a /made Whole 11', 'setting 200 Whole', 'a /small Whole 5000', 'a /large Whole 8000000', 'a /text Whole 3', 'a /large Whole 8000000'], $noted(8));
    for ($i = $right = 0; $i < 200; $i++) {
        fwrite($socket, $get(['/text?5', '/large', '/small', '/made?70000'][$i % 4]));
        $right += strlen(($i % 4 === 3 ? $streamed($socket) : response($socket))[2]) === [5, 8_000_000, 5000, 70_000][$i % 4] ? 1 : 0;
    }
    same("{$how}: two hundred on one connection", [200, 200], [$right, count(array_filter($noted(250), static fn(string $line): bool => str_starts_with($line, 'a /') && str_contains($line, 'Whole')))]);

    // A client that leaves: exactly what Linux has taken by then. The worker is held for so long, so that it takes no more while the client reads all that is there.
    foreach (['/large', '/text?9000000', '/made?9000000', '/made?5,9000000', '/static/large', '/twice', '/pass?/large'] as $target) {
        $socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        socket_set_option($socket, SOL_SOCKET, SO_RCVBUF, 65536);
        socket_connect($socket, '127.0.0.1', $port);
        socket_write($socket, $get('/plain') . $get($target));
        $text = '';
        while (strlen($text) < 1_000_000) {
            $text .= socket_read($socket, 65536);
        }
        usleep(100_000);
        posix_kill($worker, SIGSTOP);
        usleep(50_000);
        for ($quiet = 0; $quiet < 5;) {
            $part = @socket_recv($socket, $given, 65536, MSG_DONTWAIT);
            $text .= $part > 0 ? $given : '';
            $quiet = $part > 0 ? 0 : $quiet + 1;
            $part > 0 || usleep(20_000);
        }
        // As an error for the server, or it could give Linux some more that nobody ever reads.
        socket_set_option($socket, SOL_SOCKET, SO_LINGER, ['l_onoff' => 1, 'l_linger' => 0]);
        socket_close($socket);
        posix_kill($worker, SIGCONT);
        $answer = substr($text, strpos($text, "\r\n\r\nplain") + 9);
        $path = strtok($target, '?');
        $lines = array_values(array_filter($noted(1), static fn(string $line): bool => $target !== '/pass?/large' || !str_starts_with($line, 'a /large')));
        same("{$how}: a client that leaves {$target}", [($path === '/twice' ? 'b' : 'a') . " {$path} Left " . strlen($bodyOf($answer)), true], [$lines[0] ?? null, strlen($text) < 7_900_000]);
    }
    // Before anything was sent, while the handler waits.
    foreach (['/large?waits', '/text?5,waits', '/made?5,waits'] as $target) {
        fwrite($socket = connect($port), $get($target));
        socket_set_option(socket_import_stream($socket), SOL_SOCKET, SO_LINGER, ['l_onoff' => 1, 'l_linger' => 0]);
        usleep(10_000);
        fclose($socket);
        same("{$how}: a client that leaves before {$target}", 'a ' . strtok($target, '?') . ' Left 0', $noted(1)[0] ?? null);
    }

    // A file that becomes shorter in the middle.
    file_put_contents("{$directory}/ended/short", $largeFile);
    fwrite($socket = connect($port), $get('/short'));
    usleep(100_000);
    file_put_contents("{$directory}/ended/short", '');
    $answer = (string) stream_get_contents($socket);
    same("{$how}: a file that becomes shorter", ['a /short Broken ' . strlen($bodyOf($answer)), true], [$noted(1)[0] ?? null, strlen($answer) < 8_000_000]);

    usleep(100_000);
    clearstatcache();
    same("{$how}: no file stays open", $before, $files());
    // Stopping waits for the function of an answer that has started.
    fwrite($socket = connect($port), $get('/large?late'));
    usleep(50_000);
    posix_kill($pid, SIGTERM);
    usleep(100_000);
    same("{$how}: while it stops", [8_000_000, ['a /large Whole 8000000']], [strlen($bodyOf((string) stream_get_contents($socket))), $noted(1)]);
    for ($try = 0; $try < 300 && ($now = proc_get_status($ender))['running']; $try++) {
        usleep(20_000);
    }
    same("{$how}: and it ends", [false, 0, false], [$now['running'], $now['exitcode'], str_contains($log(), 'owned memory')]);
    unset($socket);
}
