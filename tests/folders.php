<?php

declare(strict_types=1);

// A part of http.php: bodies that go to files while they come in, with one worker. Once as users get it, and once with freed memory
// filled with junk and used again.

$source = <<<'PEP'
    struct Seen { fields: map<string, string>, files: list<string>, body: int, file: string }

    fn told(path: string): string {
        let text = file.read(path) catch { file.Problem { problem } -> return problem }
        "{text.len} {crypto.sha256(text)}"
    }

    fn shown(text: string): string { if text.isUtf8() { text } else { "hex:" + text.hex() } }

    fn handle(request: http.Request): http.Response {
        let query = request.query
        if request.path == "/hello" { return http.text("Hello") }
        if query == "late" { time.sleep(0.05) }
        if query == "mistake" { print("{1 / (request.query.len - 7)}") }
        if query == "none" { return http.text("{request.body.len}") }
        if query == "length" { return http.text(if request.file == "" { "memory {request.body.len}" } else { "file {file.size(request.file) catch { _ -> -1 }}" }) }
        if query == "keep" {
            for i, upload in http.uploads(request) {
                http.saveUpload(upload, "DIRECTORY/taken-{i}") catch { file.Problem { problem } -> return http.Response { status: 500, body: problem } }
            }
            if http.header(request, "Content-Type") == none {
                http.saveBody(request, "DIRECTORY/taken-body") catch { file.Problem { problem } -> return http.Response { status: 500, body: problem } }
            }
            return http.text("kept")
        }
        let mut fields: map<string, string> = []
        for name, value in http.fields(request) { fields[shown(name)] = shown(value) }
        // A copy is as good, and in a piece of work too.
        let copy = http.Request { ...request, method: "COPY" }
        let uploads = if query == "piece" { async.wait(async.start(fn() { http.uploads(copy) })) } else { http.uploads(copy) }
        // Another body with the same names has no files here.
        let others = http.uploads(http.Request { ...request, body: request.body.slice(3) })
        for other in others { if other.path != "" { return http.Response { status: 500, body: "of others" } } }
        for one in uploads {
            let start = http.part(one, 0, 12) catch { _ -> "none" }
            let end = http.part(one, (one.size - 5).max(0), int.max) catch { _ -> "none" }
            let behind = http.part(one, one.size, 5) catch { _ -> "none" }
            let all = if one.path == "" { one.body } else { file.read(one.path) catch { _ -> "none" } }
            if one.size != all.len || start != all.slice(0, 12) || end != all.slice((all.len - 5).max(0)) || behind != "" { return http.Response { status: 500, body: "a wrong size" } }
        }
        let files = uploads.map(fn(upload) { "{shown(upload.name)} {shown(upload.file)} {upload.type} {upload.body.len} " + if upload.path == "" { "none" } else { told(upload.path) } })
        let isForm = (http.header(request, "Content-Type") ?? "").startsWith("multipart")
        http.json(json.write(Seen { fields, files, body: if isForm { 0 } else { request.body.len }, file: if request.file == "" { "" } else { told(request.file) } }))
    }

    fn wrong(status: int, reason: string): http.Response {
        time.sleep(0.01)
        http.text("{status} {reason} {http.asked().path} {http.header(http.asked(), "Host") ?? "none"}")
    }

    http.serve("ADDRESS", handle, http.Settings { bodyLimit: 60000000, log: true, problem: wrong, stopLimit: 5, folder: http.Folder { path: "DIRECTORY/folder", fileLimit: 30000000, from: 1000 } })?
    PEP;
mkdir("{$directory}/folder", 0o700);
$random = random_bytes(1 << 20);
$some = static fn(int $size): string => substr(str_repeat($random, intdiv($size, 1 << 20) + 1), 0, $size);
$told = static fn(string $text): string => strlen($text) . ' ' . hash('sha256', $text);
$folder = static fn(): array => array_values(array_diff(scandir("{$directory}/folder") ?: [], ['.', '..']));
$multipart = 'multipart/form-data; boundary=B';
/** A body in chunks of these sizes, one after the other, without the last one. @param list<int> $sizes */
$cut = static function (string $body, array $sizes): string {
    $text = '';
    for ($at = 0, $i = 0; $at < strlen($body); $i++, $at += strlen($part)) {
        $part = substr($body, $at, $sizes[$i % count($sizes)]);
        $text .= dechex(strlen($part)) . ($i % 3 === 0 ? ';a=b' : '') . "\r\n{$part}\r\n";
    }

    return $text;
};
/** A form out of parts: name, file or null, type or null, value. */
$parts = static function (array $parts, string $mark = 'B'): string {
    $text = '';
    foreach ($parts as [$name, $file, $type, $value]) {
        $text .= "--{$mark}\r\nContent-Disposition: form-data; name=\"{$name}\"" . ($file === null ? '' : "; filename=\"{$file}\"") . ($type === null ? '' : "\r\nContent-Type: {$type}") . "\r\n\r\n{$value}\r\n";
    }

    return "{$text}--{$mark}--\r\n";
};

foreach (['as it is' => 0, 'with junk' => 2] as $how => $checking) {
    $port = free_port();
    $file = "{$directory}/taker-{$port}";
    $text = strtr($source, ['ADDRESS' => "127.0.0.1:{$port}", 'DIRECTORY' => $directory]);
    $program = (new Pep\Compiler($text, 'folders.pep'))->with($checking, false)->compile();
    if (is_array($program)) {
        same("{$how}: compiles", '', "{$program[0]->position->line}: {$program[0]->getMessage()}");
        break;
    }
    file_put_contents($file, $program);
    chmod($file, 0o700);
    // What a worker has left that was killed goes, and nothing else. One that is locked belongs to somebody.
    $left = str_repeat('0123456789abcdef', 2);
    file_put_contents("{$directory}/folder/.pep-{$left}", 'left');
    file_put_contents("{$directory}/folder/.pep-" . strrev($left), 'locked');
    file_put_contents("{$directory}/folder/other", 'other');
    flock($locked = fopen("{$directory}/folder/.pep-" . strrev($left), 'r'), LOCK_EX);
    $taker = proc_open(['taskset', '-c', processors(), $file], [1 => ['file', "{$file}.log", 'a'], 2 => ['file', "{$file}.log", 'a']], $pipes);
    // Also when this breaks off in the middle.
    register_shutdown_function(static fn(): bool => proc_get_status($taker)['running'] && proc_terminate($taker));
    for ($try = 0; $try < 100 && !@fsockopen('127.0.0.1', $port); $try++) {
        usleep(20_000);
    }
    usleep(50_000);
    same("{$how}: what was left by others", ['.pep-' . strrev($left), 'other'], $folder());
    unlink("{$directory}/folder/.pep-" . strrev($left));
    unlink("{$directory}/folder/other");
    fclose($locked);
    $worker = (int) file_get_contents('/proc/' . ($pid = proc_get_status($taker)['pid']) . "/task/{$pid}/children");
    $files = static fn(): int => count(scandir("/proc/{$worker}/fd") ?: []);
    $most = static fn(): int => preg_match('/VmHWM:\s+(\d+)/', (string) file_get_contents("/proc/{$worker}/status"), $found) === 1 ? (int) $found[1] : 0;
    $before = $files();
    // A handler may still be at work for a client that has left, and longer on a busy machine. What is really left stays for good.
    $isDone = static function () use ($folder, $files, $before): array {
        for ($try = 0; $try < 300 && [$folder(), $files()] !== [[], $before]; $try++) {
            usleep(10_000);
        }

        return [$folder(), $files()];
    };
    /** Sends this in pieces of random or of these sizes. */
    $send = static function ($socket, string $bytes, int $size = 0): void {
        for ($at = 0; $at < strlen($bytes); $at += $count) {
            // When all processors are busy, Linux may hold back a socket of the same machine for seconds, whoever reads there.
            $count = @fwrite($socket, substr($bytes, $at, $size === 0 ? mt_rand(1, 100_000) : $size));
            if ($count === false) {
                return;
            }
            $size < 100 && usleep(mt_rand(0, 200));
        }
    };
    $head = static fn(string $path, string $more, ?int $length): string => "POST {$path} HTTP/1.1\r\nHost: x\r\n{$more}" . ($length === null ? "Transfer-Encoding: chunked\r\n" : "Content-Length: {$length}\r\n") . "\r\n";

    if ($checking === 0) {
        // What pieces of a body have touched goes back to Linux, also when none was larger than 256 KB.
        $memory = static fn(): int => preg_match('/VmRSS:\s+(\d+)/', (string) file_get_contents("/proc/{$worker}/status"), $found) === 1 ? (int) $found[1] : 0;
        ask($head('/put?length', '', 2000) . $some(2000), $port);
        $atFirst = $memory();
        fwrite($socket = connect($port), $head('/put?length', '', 10 * 240_000));
        for ($i = 0; $i < 10; $i++) {
            usleep(5_000);
            fwrite($socket, substr($random, 0, 240_000));
        }
        same("{$how}: pieces of 240 KB", 'file 2400000', response($socket)[2]);
        $touched = $memory();
        usleep(5_500_000);
        same("{$how}: their memory", [true, true], [$touched - $atFirst > 100 ?: $touched - $atFirst, $memory() - $atFirst < 80 ?: $memory() - $atFirst]);
        $socket = null;
        usleep(20_000);
    }

    // A plain body, around the size from which it is a file, whole and in chunks.
    foreach ([0, 1, 999, 1000, 1001, 5000, 65_535, 1_000_000, 1_114_112, 3_000_000] as $size) {
        $body = $some($size);
        $expected = [200, $size <= 1000 ? $size : 0, $size <= 1000 ? '' : $told($body), '/hello'];
        foreach (['at once' => false, 'in chunks' => true] as $way => $isChunked) {
            fwrite($socket = connect($port, 60), $head('/put', '', $isChunked ? null : $size));
            $send($socket, ($isChunked ? $cut($body, [1, 7000, 200_000, 13]) . "0\r\n\r\n" : $body) . $get('/hello'));
            $r = response($socket);
            $seen = json_decode($r[2] ?? '');
            same("{$how}: a body of {$size} {$way}", $expected, [$r[0] ?? null, $seen?->body, $seen?->file, response($socket)[2] === 'Hello' ? '/hello' : '']);
        }
    }

    // Forms, whole, in chunks and byte by byte.
    $large = $some(2_500_000);
    $close = "\r\n--\r\n--Bx\r\n--B -\r\n-\r--B\r\n" . str_repeat("\r\n--B" . str_repeat(' ', 30) . 'x', 5) . "\r\n--";
    $all = [
        'nothing' => [[], [], []],
        'fields' => [[['a', null, null, '1'], ['b', null, null, ''], ['a', null, null, '2']], ['a' => '2', 'b' => ''], []],
        'one file' => [[['f', 'a.bin', 'image/png', 'abc']], [], ['f a.bin image/png 0 ' . $told('abc')]],
        'an empty file, one that nobody chose and a field behind' => [[['f', 'a.bin', null, ''], ['g', '', 'text/plain', ''], ['h', null, null, 'x']], ['h' => 'x'], ['f a.bin application/octet-stream 0 ' . $told('')]],
        'large ones' => [[['t', null, null, 'title'], ['f', 'C:\\x\\a b.bin', null, $large], ['g', '../../b', 'a/b', "{$large}\r\n"], ['u', null, null, $close]], ['t' => 'title', 'u' => $close], ['f a b.bin application/octet-stream 0 ' . $told($large), 'g b a/b 0 ' . $told("{$large}\r\n")]],
        'what looks like a mark' => [[['f', 'a', 'a/b', $close], ['g', 'b', 'a/b', str_repeat("\r\n--", 3000)]], [], ['f a a/b 0 ' . $told($close), 'g b a/b 0 ' . $told(str_repeat("\r\n--", 3000))]],
        'a hundred files' => [array_map(static fn(int $i): array => ["f{$i}", 'a', 'a/b', (string) $i], range(1, 100)), [], array_map(static fn(int $i): string => "f{$i} a a/b 0 " . $told((string) $i), range(1, 100))],
    ];
    foreach ($all as $name => [$form, $fields, $sent]) {
        $body = $parts($form);
        $expected = [200, $fields, $sent, ''];
        foreach (['whole', 'in random pieces', 'in chunks', 'with something around it', 'late', 'piece', 'byte by byte'] as $way) {
            if ($way === 'byte by byte' && strlen($body) > 20_000) {
                continue;
            }
            $bytes = $way === 'with something around it' ? "before\r\n--Bold\r\n{$body}after\r\n--B\r\n" : $body;
            $isChunked = $way === 'in chunks';
            fwrite($socket = connect($port, 60), $head(match ($way) { 'late' => '/form?late', 'piece' => '/form?piece', default => '/form' }, "Content-Type: {$multipart}\r\n", $isChunked ? null : strlen($bytes)));
            $send($socket, ($isChunked ? $cut($bytes, [1, 5, 70_000, 2, 300_000]) . "0\r\n\r\n" : $bytes) . $get('/hello'), $way === 'whole' ? 10_000_000 : ($way === 'byte by byte' ? 1 : 0));
            $r = response($socket);
            $seen = json_decode($r[2] ?? '', true);
            same("{$how}: {$name}, {$way}", [...$expected, 'Hello'], [$r[0] ?? null, $seen['fields'] ?? $r[2] ?? null, $seen['files'] ?? null, $seen['file'] ?? null, response($socket)[2] ?? null]);
        }
    }
    $socket = null;
    same("{$how}: nothing is left", [[], $before], $isDone());
    // What a client writes itself about our word is nothing.
    $forged = 'pep-' . str_repeat('0', 32) . "\r\n" . $parts([['f', 'a', 'a/b', 'x']]);
    same("{$how}: a word that somebody has guessed", ['f a a/b 0 ' . $told('x')], json_decode(ask($bytes = $head('/form', "Content-Type: {$multipart}\r\n", strlen($forged)) . $forged, $port)[2], true)['files']);

    // The same forms as a server without a folder reads them, with random bytes changed.
    $plain = free_port();
    file_put_contents("{$file}-plain", (new Pep\Compiler((string) preg_replace('/, folder: http\.Folder \{.*?\}/', '', str_replace((string) $port, (string) $plain, $text)), 'folders.pep'))->with($checking, false)->compile());
    chmod("{$file}-plain", 0o700);
    $process = proc_open(['taskset', '-c', processors(), "{$file}-plain"], [1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes);
    for ($try = 0; $try < 100 && !@fsockopen('127.0.0.1', $plain); $try++) {
        usleep(20_000);
    }
    for ($i = $same = 0; $i < 400; $i++) {
        $body = $parts([['a', null, null, '12'], ['f', 'x', 'a/b', "\r\n--A"], ['b', null, null, "\r\n"], ['g', 'y', null, 'abc']]);
        for ($j = mt_rand(1, 4); $j > 0; $j--) {
            $at = mt_rand(0, strlen($body) - 1);
            $body = [substr_replace($body, chr(mt_rand(0, 255)), $at, 1), substr_replace($body, '', $at, mt_rand(1, 5)), substr_replace($body, ["\r\n", "\r\n--B", '--', '-', ' ', "\r\n--B--", "\r\n\r\n", '"'][mt_rand(0, 7)], $at, 0)][mt_rand(0, 2)];
        }
        $bytes = $head('/form', "Content-Type: {$multipart}\r\n", strlen($body)) . $body;
        $first = json_decode(ask($bytes, $plain)[2] ?? '', true);
        fwrite($socket = connect($port), $head('/form', "Content-Type: {$multipart}\r\n", strlen($body)));
        $send($socket, $body, mt_rand(1, 40));
        $second = json_decode(response($socket)[2] ?? '', true);
        $of = array_map(static fn(string $one): string => (string) preg_replace('/ none$/', '', $one), $first['files'] ?? ['none']);
        $isSame = [$first['fields'] ?? 0, $of] === [$second['fields'] ?? 1, array_map(static fn(string $one): string => (string) preg_replace('/ 0 (\d+) \w+$/', ' $1', $one), $second['files'] ?? [])];
        $same += $isSame ? 1 : 0;
        if (!$isSame) {
            same("{$how}: a damaged form is read in the same way (" . json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE) . ')', $first, $second);
            break;
        }
    }
    same("{$how}: 400 damaged forms", 400, $same);
    proc_terminate($process);

    // Taking them.
    $r = ask($head('/form?keep', "Content-Type: {$multipart}\r\n", strlen($body = $parts([['f', 'a', null, $large], ['g', 'b', null, 'small']]))) . $body, $port);
    same("{$how}: files that are taken", ['kept', true, 'small', [], sprintf('%o', 0o100666 & ~umask())], [$r[2], file_get_contents("{$directory}/taken-0") === $large, file_get_contents("{$directory}/taken-1"), $folder(), sprintf('%o', fileperms("{$directory}/taken-0"))]);
    foreach ([10, 100_000] as $size) {
        same("{$how}: a body of {$size} that is taken", ['kept', true, []], [ask($head('/put?keep', '', $size) . $some($size), $port)[2], file_get_contents("{$directory}/taken-body") === $some($size), $folder()]);
    }
    $socket = null;
    same("{$how}: after a mistake", [500, [], $before], [ask($head('/put?mistake', '', 5000) . $some(5000), $port)[0], $folder(), usleep(20_000) ?? $files()]);

    // Too much. The answer comes before all is there, and tells what is known.
    $early = static function (string $bytes) use ($port): array {
        fwrite($socket = connect($port), $bytes);

        return array_slice([...response($socket) ?? [null, [], null]], 0, 3);
    };
    $line = "--B\r\nContent-Disposition: form-data; name=\"f\"; filename=\"a\"\r\n\r\n";
    $type = "Content-Type: {$multipart}\r\n";
    foreach ([
        'a length above the limit' => [413, $head('/big', '', 60_000_001)],
        'chunks above the limit' => [413, $head('/big', '', null) . "3938701\r\nabc"],
        'a file that is too large, of a known length' => [413, $head('/big', '', 40_000_000) . $some(30_000_001)],
        'a file of a form' => [413, $head('/big', $type, 50_000_000) . $line . $some(30_000_010)],
        'fields that are too large' => [413, $head('/big', $type, 50_000_000) . "--B\r\nContent-Disposition: form-data; name=\"f\"\r\n\r\n" . $some(1_048_577)],
        'the lines of a part, all there' => [431, $head('/big', $type, 50_000_000) . "--B\r\nContent-Disposition: form-data; name=\"" . str_repeat('a', 17_000) . "\"\r\n\r\n"],
        'the lines of a part' => [431, $head('/big', $type, 50_000_000) . "--B\r\nContent-Disposition: form-data; name=\"" . str_repeat('a', 17_000)],
        'too many files' => [413, $head('/big', $type, 50_000_000) . str_repeat("{$line}x\r\n", 101)],
        'a wrong chunk' => [400, $head('/big', '', null) . "5\r\nabcdefg\r\n"],
        'a mark that is too long' => [400, $head('/big', 'Content-Type: multipart/form-data; boundary=' . str_repeat('B', 400) . "\r\n", 5000)],
    ] as $name => [$status, $bytes]) {
        $r = $early($bytes);
        same("{$how}: {$name}", [$status, 'close', ' /big x'], [$r[0], $r[1]['connection'] ?? null, substr((string) $r[2], -7)]);
    }
    same("{$how}: a length and chunks", 400, $early("POST /big HTTP/1.1\r\nHost: x\r\nContent-Length: 5000\r\nTransfer-Encoding: chunked\r\n\r\n")[0]);
    usleep(50_000);
    same("{$how}: nothing is left of those", [[], true], [$folder(), $files() <= $before + 10]);

    // Marks with nothing in between, and never an empty line, for which each of them looked through all the rest.
    $body = str_repeat("--B\r\n", 150_000) . "--B--\r\n";
    $start = microtime(true);
    same("{$how}: a hundred thousand marks", [200, true], [ask($head('/form', $type, strlen($body)) . $body, $port)[0] ?? null, microtime(true) - $start < 2]);
    // The lines of a part that end in a mark which is not all here have to wait like all others, and there is only so much room. More of them
    // came to lie over the head of the request, and with it another one could be written there, behind the back of a proxy. That takes many
    // bytes in one piece: the connection has to know large ones, and the worker something else to do.
    $forged = "GET /big HTTP/1.1\r\nHost: forged\r\nX: ";
    foreach ([90_000, 300_000] as $size) {
        $socket = connect($port, 60);
        for ($i = 0; $i < 6; $i++) {
            fwrite($socket, $head('/put?length', '', 900_000) . $some(900_000));
            response($socket);
        }
        fwrite($socket, $head('/form?late', '', 3) . 'abc');
        usleep(10_000);
        fwrite($socket, $head('/form', "Content-Type: {$multipart}\r\n", 400_000) . str_pad("--B\r\n" . str_repeat('a', 98_302) . $forged, $size, 'b') . "\r\n--B");
        response($socket);
        usleep(20_000);
        @fwrite($socket, "--\r\n" . str_repeat('c', 400_000 - $size - 9));
        $r = response($socket);
        same("{$how}: {$size} bytes of lines in a part", [431, '431 Request Header Fields Too Large /form x', $worker], [$r[0] ?? null, $r[2] ?? null, (int) file_get_contents("/proc/{$pid}/task/{$pid}/children")]);
    }
    // Going on, for a client that asks first.
    fwrite($socket = connect($port), $get('/hello') . $head('/put', "Expect: 100-continue\r\n", 5000));
    same("{$how}: a go", ['Hello', "HTTP/1.1 100 Continue\r\n\r\n"], [response($socket)[2], fgets($socket) . fgets($socket)]);
    fwrite($socket, $some(5000));
    same("{$how}: and then the body", $told($some(5000)), json_decode(response($socket)[2])->file);
    same("{$how}: no go for too much", 413, $early($head('/put', "Expect: 100-continue\r\n", 60_000_001))[0]);

    // Many on one connection, all sent at once. Large answers in between hold up the next one.
    $small = $parts([['f', 'a', null, 'x']]);
    $one = $head('/form', $type, strlen($small)) . $small;
    fwrite($socket = connect($port), str_repeat($one . $get('/hello') . $head('/put', '', 2000) . $some(2000), 100));
    for ($i = $right = 0; $i < 100; $i++) {
        $right += (json_decode(response($socket)[2] ?? '')?->files ?? []) === ['f a application/octet-stream 0 ' . $told('x')] && response($socket)[2] === 'Hello' && json_decode(response($socket)[2] ?? '')?->file === $told($some(2000)) ? 1 : 0;
    }
    same("{$how}: three hundred on one connection", 100, $right);

    // Several at the same time, in small memory.
    $atFirst = $most();
    $sockets = [];
    for ($i = 0; $i < 10; $i++) {
        fwrite($sockets[] = connect($port), $head('/put?length', '', 5_000_000));
    }
    for ($j = 0; $j < 5; $j++) {
        foreach ($sockets as $socket) {
            fwrite($socket, substr($random, 0, 1_000_000));
        }
        $j === 3 && same("{$how}: ten on their way", 10, count($folder()));
    }
    same("{$how}: all have come", ['file 5000000'], array_values(array_unique(array_map(static fn($socket): ?string => response($socket)[2] ?? null, $sockets))));
    same("{$how}: in small memory", true, $most() - $atFirst < 3000 ?: $most() - $atFirst);

    // Clients that leave at every point.
    $sockets = [];
    $whole = $head('/form', $type, strlen($body = $parts([['a', null, null, 'b'], ['f', 'a', null, $some(300_000)], ['g', 'b', null, 'x']]))) . $body;
    for ($i = 0; $i < 150; $i++) {
        fwrite($socket = connect($port), substr($whole, 0, $i % 3 === 0 ? mt_rand(1, 400) : ($i % 3 === 1 ? mt_rand(1, strlen($whole)) : strlen($whole) - mt_rand(0, 200))));
        $i % 2 === 0 && usleep(mt_rand(0, 2000));
        fclose($socket);
    }
    same("{$how}: nothing is left of those that leave", [[], $before], $isDone());
    same("{$how}: the same worker all the time", $worker, (int) file_get_contents("/proc/{$pid}/task/{$pid}/children"));

    // One that is killed leaves its file, and the next one deletes that.
    fwrite($killed = connect($port), substr($whole, 0, 100_000));
    usleep(50_000);
    $was = count($folder());
    posix_kill($worker, SIGKILL);
    usleep(400_000);
    same("{$how}: after a worker was killed", [1, []], [$was, $folder()]);

    if ($isSlow) {
        fwrite($socket = connect($port, 40), substr($whole, 0, 100_000));
        sleep(20);
        fwrite($socket, substr($whole, 100_000, 10));
        sleep(20);
        same("{$how}: slow is fine", 1, count($folder()));
        sleep(13);
        same("{$how}: 30 seconds without anything are not", [], $folder());
    }

    // Stopping waits for the rest of a body.
    fwrite($socket = connect($port), substr($whole, 0, 100_000));
    usleep(50_000);
    proc_terminate($taker);
    usleep(1_000_000);
    fwrite($socket, substr($whole, 100_000));
    same("{$how}: stopping waits for it", 200, response($socket)[0] ?? null);
    for ($try = 0; $try < 300 && ($now = proc_get_status($taker))['running']; $try++) {
        usleep(10_000);
    }
    same("{$how}: and then it ends", [false, 0, [], false], [$now['running'], $now['exitcode'], $folder(), str_contains((string) file_get_contents("{$file}.log"), 'left owned memory')]);
    array_map(static fn(string $name): bool => @unlink("{$directory}/{$name}"), ['taken-0', 'taken-1', 'taken-body']);
}

// A disk that is too full for the setting.
$port = free_port();
file_put_contents("{$directory}/full", (new Pep\Compiler("fn h(r: http.Request): http.Response { http.text(\"{r.body.len}\") }\nhttp.serve(\"127.0.0.1:{$port}\", h, http.Settings { folder: http.Folder { path: \"{$directory}/folder\", from: 10, free: 1125899906842624 } })?", 'a.pep'))->compile());
chmod("{$directory}/full", 0o700);
$full = proc_open(["{$directory}/full"], [1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes);
for ($try = 0; $try < 100 && !@fsockopen('127.0.0.1', $port); $try++) {
    usleep(20_000);
}
same('no room on the disk', [507, "Insufficient Storage\n", '5', []], [($r = ask("POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 5000\r\n\r\nabc", $port))[0], $r[2], ask("POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 5\r\n\r\nabcde", $port)[2], $folder()]);
proc_terminate($full);
usleep(300_000);

// Settings that cannot be.
foreach ([
    '{ path: "DIRECTORY/nowhere" }' => 'There is no folder `DIRECTORY/nowhere` for the bodies of requests. Make it first, for example with `file.makeFolder`.',
    '{ path: "DIRECTORY/streams/file" }' => 'There is no folder `DIRECTORY/streams/file` for the bodies of requests. Make it first, for example with `file.makeFolder`.',
    '{ path: "DIRECTORY/folder", from: -1 }' => 'The `fileLimit` and `free` of an http.Folder cannot be below 0, `free` is at most a petabyte, and `from` can be 0 to 104857600 bytes, which is 100 MB.',
] as $folderOf => $message) {
    file_put_contents("{$directory}/wrong", (new Pep\Compiler(strtr("fn h(r: http.Request): http.Response { http.text(\"\") }\nhttp.serve(\"127.0.0.1:1\", h, http.Settings { folder: http.Folder {$folderOf} })?", ['DIRECTORY' => $directory]), 'a.pep'))->compile());
    chmod("{$directory}/wrong", 0o700);
    exec("{$directory}/wrong 2>&1", $wrongLines, $status);
    same('a folder that cannot be', [strtr("a.pep:2:1  {$message}", ['DIRECTORY' => $directory]), 1], [array_pop($wrongLines), $status]);
}

// Two workers that save to the same place at once, without a folder. What stands there is always all of one of them.
$port = free_port();
file_put_contents("{$directory}/both", (new Pep\Compiler("fn h(r: http.Request): http.Response {\n    http.saveBody(r, \"{$directory}\" + r.path) catch { file.Problem { path, problem } -> return http.text(path + \" \" + problem) }\n    http.text(\"saved\")\n}\nhttp.serve(\"127.0.0.1:{$port}\", h)?", 'a.pep'))->compile());
chmod("{$directory}/both", 0o700);
$both = proc_open(['taskset', '-c', processors(2), "{$directory}/both"], [1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes);
register_shutdown_function(static fn(): bool => proc_get_status($both)['running'] && proc_terminate($both));
for ($try = 0; $try < 100 && !@fsockopen('127.0.0.1', $port); $try++) {
    usleep(20_000);
}
$bodies = array_map(static fn(string $letter, int $size): string => str_repeat($letter, $size), ['a', 'b', 'c', 'd'], [900_000, 500_000, 700_000, 10]);
$sockets = array_map(static fn(): mixed => connect($port), $bodies);
$seen = [];
for ($i = 0; $i < 300; $i++) {
    foreach ($sockets as $j => $socket) {
        fwrite($socket, "POST /one HTTP/1.1\r\nHost: x\r\nContent-Length: " . strlen($bodies[$j]) . "\r\n\r\n{$bodies[$j]}");
    }
    $seen[] = (string) @file_get_contents("{$directory}/one");
    foreach ($sockets as $socket) {
        $seen[] = response($socket)[2] ?? null;
        $seen[] = (string) file_get_contents("{$directory}/one");
    }
    $seen = array_values(array_unique(array_map(static fn(?string $text): ?string => $text === null || strlen($text) < 100 ? $text : (in_array($text, $bodies, true) ? 'one of them' : 'a mix of ' . strlen($text)), $seen)));
}
same('two that save to the same place', [], array_diff($seen, ['', 'saved', 'one of them', $bodies[3]]));
same('and one for which there is no folder', "{$directory}/no/where there is no such file", ask($get('/no/where'), $port)[2]);
proc_terminate($both);
usleep(300_000);
same('nothing is left beside it', ['one'], array_values(array_filter(scandir($directory) ?: [], static fn(string $name): bool => str_starts_with($name, 'one'))));
