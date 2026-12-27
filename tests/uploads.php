<?php

declare(strict_types=1);

// The second half of http.php, which starts it: a server with settings. Large bodies, forms, files and the log.

use Pep\Compiler;

$start = static function (string $settings, string $log, array $before = [], int $checking = 0) use ($source, $directory): array {
    $port = free_port();
    $file = "{$directory}/server-{$port}";
    $text = strtr($source, ['http.serve("ADDRESS", handle)' => "http.serve(\"127.0.0.1:{$port}\", handle, http.Settings { {$settings} })", 'DIRECTORY' => $directory]);
    file_put_contents($file, (new Compiler($text, 'server.pep'))->with($checking, false)->compile());
    chmod($file, 0o700);
    $process = proc_open([...$before, $file], [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes);
    register_shutdown_function(static function () use ($process): void {
        if (is_resource($process) && proc_get_status($process)['running']) {
            proc_terminate($process);
            usleep(100_000);
        }
    });
    for ($try = 0; $try < 100 && !@fsockopen('127.0.0.1', $port); $try++) {
        usleep(20_000);
    }

    return [$port, $process];
};
/** @return int KB of the largest worker. */
$memoryOf = static function ($process): int {
    $parent = proc_get_status($process)['pid'];
    $most = 0;
    foreach (array_filter(explode(' ', trim((string) @file_get_contents("/proc/{$parent}/task/{$parent}/children")))) as $worker) {
        preg_match('/VmRSS:\s+(\d+)/', (string) @file_get_contents("/proc/{$worker}/status"), $found);
        $most = max($most, (int) ($found[1] ?? 0));
    }

    return $most;
};
// A body in chunks of these sizes, one after the other.
$inChunks = static function (string $body, array $sizes): string {
    $text = '';
    for ($at = 0, $i = 0; $at < strlen($body); $i++) {
        $part = substr($body, $at, $sizes[$i % count($sizes)]);
        $at += strlen($part);
        $text .= [dechex(strlen($part)), strtoupper(dechex(strlen($part))), '00' . dechex(strlen($part)), dechex(strlen($part)) . ';a="b"'][$i % 4] . "\r\n{$part}\r\n";
    }

    return $text;
};
$bytes = static fn(string $path, string $type, string $body): string => "POST {$path} HTTP/1.1\r\nHost: x\r\nContent-Type: {$type}\r\nContent-Length: " . strlen($body) . "\r\n\r\n{$body}";

// Chunks, with the usual limit.
$tail = "0\r\nX-After: \t1\tb\r\nX-More:\r\n\r\n";
for ($i = 0; $i < 60; $i++) {
    // The first ones are for moving a few bytes over themselves, in each length.
    $body = substr(str_repeat("0123456789abcdefghijklmnopqrstuvwxyz\r\n\u{e9}", 3000), 0, $i < 30 ? $i + 5 : mt_rand(1, 40) * 40);
    $sizes = $i < 30 ? [$i + 5, 3] : array_map(static fn(): int => mt_rand(1, [3, 20, 90, 700][mt_rand(0, 3)]), range(1, 7));
    $socket = connect();
    $sent = str_replace('/chunks', '/echo', $chunked) . $inChunks($body, $sizes) . [$tail, "0\r\n\r\n", "000;x\r\n\r\n"][$i % 3] . $get('/next');
    foreach ($i % 2 === 0 ? [$sent] : str_split($sent, mt_rand(1, 400)) as $piece) {
        fwrite($socket, $piece);
        if ($i % 2 === 1) {
            usleep(100);
        }
    }
    same("chunks {$i}", [$body, '/next'], [response($socket)[2] ?? null, json_decode(response($socket)[2] ?? '')?->path]);
}
same('the largest body, in chunks', $largest, ask(str_replace('/chunks', '/echo', $chunked) . "100000\r\n{$largest}\r\n0\r\n\r\n")[2]);
$socket = connect();
foreach (str_split(str_replace('/chunks', '/echo', $chunked) . $inChunks('slow body', [2]) . $tail . $get('/next')) as $byte) {
    fwrite($socket, $byte);
    usleep(200);
}
same('chunks, one byte at a time', ['slow body', '/next'], [response($socket)[2], json_decode(response($socket)[2])->path]);
$socket = connect();
fwrite($socket, "POST /echo HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\nExpect: 100-Continue\r\n\r\n");
same('a go for chunks', "HTTP/1.1 100 Continue\r\n\r\n", fgets($socket) . fgets($socket));
fwrite($socket, "3\r\nab");
usleep(20_000);
fwrite($socket, "c\r\n0\r\n\r\n");
same('and only one', 'abc', response($socket)[2]);
same('no go for a body that is refused', 413, status("POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 1048577\r\nExpect: 100-continue\r\n\r\n"));
$socket = connect();
fwrite($socket, "POST /echo HTTP/1.0\r\nContent-Length: 3\r\nExpect: 100-continue\r\n\r\n");
usleep(20_000);
fwrite($socket, 'abc');
same('no go for HTTP/1.0', 'abc', response($socket)[2]);

// Another limit.
[$small, $process] = $start('bodyLimit: 10', '/dev/null');
same('a lower limit', [200, 413, 200, 413], [ask($post('/', '0123456789'), $small)[0], ask($post('/', '0123456789a'), $small)[0], ask("{$chunked}a\r\n0123456789\r\n0\r\n\r\n", $small)[0], ask("{$chunked}5\r\n01234\r\n6\r\n567890\r\n0\r\n\r\n", $small)[0]]);
proc_terminate($process);
[$none, $process] = $start('bodyLimit: 0', '/dev/null');
same('no body at all', [200, 200, 413], [ask($get('/'), $none)[0], ask($post('/', ''), $none)[0], ask($post('/', 'a'), $none)[0]]);
proc_terminate($process);
file_put_contents("{$directory}/wrong", (new Compiler("fn h(r: http.Request): http.Response { http.text(\"\") }\nhttp.serve(\"127.0.0.1:1\", h, http.Settings { bodyLimit: 104857601 })?", 'a.pep'))->compile());
chmod("{$directory}/wrong", 0o700);
exec("{$directory}/wrong 2>&1", $lines, $status);
same('a limit that is too high', [['a.pep:2:1  The bodyLimit of a server can be 0 to 104857600 bytes, which is 100 MB. This one is 104857601.'], 1], [$lines, $status]);

// Large bodies, with one worker, so that nobody else can answer in its place.
[$port, $process] = $start('bodyLimit: 104857600, log: true', "{$directory}/requests", ['taskset', '-c', processors()]);
$large = random_bytes(1 << 20);
$large = str_repeat($large, 20);
$form = static fn(string $body): string => "--B\r\nContent-Disposition: form-data; name=\"f\"; filename=\"a.bin\"\r\n\r\n{$body}\r\n--B--\r\n";
$isKept = static function (string $query, string $body, int $number = 0) use ($directory): bool {
    $file = "{$directory}/kept-{$query}-{$number}";
    $is = @file_get_contents($file) === $body;
    @unlink($file);

    return $is;
};
$multipart = 'multipart/form-data; boundary=B';
same('20 MB of any bytes', [[['name' => 'f', 'file' => 'a.bin', 'type' => 'application/octet-stream', 'length' => 20 << 20]], true], [json_decode(ask($bytes('/form?20', $multipart, $form($large)), $port)[2], true)['files'], $isKept('20', $large)]);
$socket = connect($port);
fwrite($socket, "POST /form?c HTTP/1.1\r\nHost: x\r\nContent-Type: {$multipart}\r\nTransfer-Encoding: chunked\r\n\r\n" . $inChunks($form($large), [1, 70_000, 3, 1_500_000]) . "0\r\n\r\n" . $get('/next'));
same('in chunks, with a request after it', [20 << 20, true, '/next'], [json_decode(response($socket)[2], true)['files'][0]['length'], $isKept('c', $large), json_decode(response($socket)[2])->path]);
$atFirst = $memoryOf($process);
$socket = connect($port);
$request = $bytes('/form?m', $multipart, $form($large));
$right = 0;
for ($i = 0; $i < ($isSlow ? 1000 : 60); $i++) {
    fwrite($socket, $request);
    $right += response($socket)[0] === 200 ? 1 : 0;
}
$isKept('m', '');
$after = $memoryOf($process);
echo "memory of the worker: {$atFirst} KB before {$right} bodies of 20 MB, {$after} KB after\n";
same("{$i} bodies of 20 MB leave no memory behind", [$i, true], [$right, $after - $atFirst < 500 && $after < 16_000]);
// Many at the same time, and 3 MB, which is less than what a task may keep.
$middle = $bytes('/echo', $multipart, str_repeat('b', 3 << 20));
for ($round = 0; $round < 3; $round++) {
    $sockets = [];
    for ($i = 0; $i < 20; $i++) {
        $sockets[] = $socket = connect($port);
        fwrite($socket, substr($middle, 0, 1 << 20));
    }
    $right = 0;
    foreach ($sockets as $socket) {
        fwrite($socket, substr($middle, 1 << 20));
        $right += strlen(response($socket)[2] ?? '') === 3 << 20 ? 1 : 0;
    }
}
$sockets = [];
usleep(50_000);
$answered = ask($get('/'), $port)[0];
same('20 at once neither', [20, 200, true], [$right, $answered, $memoryOf($process) - $atFirst < 6_000]);

// Half of a large body, and then nothing: the others go on.
$stalled = [connect($port), connect($port)];
fwrite($stalled[0], substr($request, 0, 10 << 20));
fwrite($stalled[1], "POST /echo HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n1400000\r\n" . substr($large, 0, 10 << 20));
$from = microtime(true);
for ($i = 0; $i < 50; $i++) {
    $answered = ask($get('/'), $port)[0];
}
same('others are answered while two large bodies wait', [200, true], [$answered, microtime(true) - $from < 1]);
fwrite($stalled[0], substr($request, 10 << 20));
same('which still arrive', [200, true], [response($stalled[0])[0], $isKept('m', $large)]);
unset($stalled);
usleep(50_000);
// The largest that is possible, in files that are the worst for memory.
$third = str_repeat("0123456789\n", 3_100_000);
// Sent in pieces, as this test needs no 100 MB for it.
$pieces = [];
foreach (['a', 'b', 'c'] as $name) {
    array_push($pieces, "--B\r\nContent-Disposition: form-data; name=\"{$name}\"; filename=\"{$name}\"\r\n\r\n", $third, "\r\n");
}
$pieces[] = "--B--\r\n";
$socket = connect($port);
fwrite($socket, "POST /form?100 HTTP/1.1\r\nHost: x\r\nContent-Type: {$multipart}\r\nContent-Length: " . array_sum(array_map(strlen(...), $pieces)) . "\r\n\r\n");
foreach ($pieces as $piece) {
    fwrite($socket, $piece);
}
same('100 MB in three files', [3, true, true, true], [count(json_decode(response($socket)[2] ?? '', true)['files'] ?? []), $isKept('100', $third), $isKept('100', $third, 1), $isKept('100', $third, 2)]);
unset($pieces, $piece, $third, $socket);
same('and their memory is gone too', true, $memoryOf($process) - $atFirst < 6_000);

// Forms, against PHP. Its own server gets the same bytes.
file_put_contents("{$directory}/form.php", '<?php echo json_encode(["fields" => (object) $_POST, "files" => array_values(array_filter(array_map(
    static fn($n, $f) => $f["error"] === 4 ? null : ["name" => (string) $n, "file" => $f["name"], "type" => $f["type"] ?: "application/octet-stream", "length" => $f["size"], "md5" => md5_file($f["tmp_name"])], array_keys($_FILES), $_FILES)))]);');
$twinPort = free_port();
$twin = proc_open([PHP_BINARY, '-n', '-d', 'max_file_uploads=1000', '-d', 'post_max_size=64M', '-d', 'upload_max_filesize=64M', '-d', 'max_input_vars=100000', '-d', "upload_tmp_dir={$directory}", '-S', "127.0.0.1:{$twinPort}", "{$directory}/form.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
register_shutdown_function(static fn(): bool => proc_terminate($twin));
for ($try = 0; $try < 100 && !@fsockopen('127.0.0.1', $twinPort); $try++) {
    usleep(20_000);
}
$twinAnswer = static function (string $type, string $body) use ($twinPort): ?array {
    $context = stream_context_create(['http' => ['method' => 'POST', 'content' => $body, 'header' => "Content-Type: {$type}", 'timeout' => 5]]);

    return json_decode((string) file_get_contents("http://127.0.0.1:{$twinPort}/", false, $context), true);
};
$ours = static function (string $type, string $body, ?int $other = null) use ($port, $bytes, $directory): ?array {
    $answer = json_decode(ask($bytes('/form?t', $type, $body), $other ?? $port)[2] ?? '', true);
    foreach ($answer['files'] ?? [] as $i => $file) {
        $answer['files'][$i]['md5'] = md5_file("{$directory}/kept-t-{$i}");
        unlink("{$directory}/kept-t-{$i}");
    }

    return $answer;
};
// The same server with junk in all memory that was given back, and used again at once.
[$checked, $checkedProcess] = $start('log: true', "{$directory}/checked", [], 2);
$pick = static fn(array $all): string => $all[array_rand($all)];
for ($i = 0; $i < 300; $i++) {
    $boundary = $pick(['B', '----WebKitFormBoundaryAbC123', "a'()+_,-./:=?z", str_repeat('x', 70)]);
    $quoted = $pick(["\"{$boundary}\"", $boundary === "a'()+_,-./:=?z" ? "\"{$boundary}\"" : $boundary]);
    $body = $pick(['', '', "before\r\n", "\r\n"]);
    for ($j = 0, $count = mt_rand(0, 6); $j < $count; $j++) {
        $isFile = mt_rand(0, 1) === 1;
        $file = $pick(['a.txt', '', 'é \" b\\\\c.png', 'C:\\\\old\\\\x.doc', '/etc/passwd', '../../up', 'a;name=b.c', "it's", 'C:\\new\\y']);
        do {
            $value = '';
            for ($k = mt_rand(0, 8); $k > 0; $k--) {
                $value .= $isFile
                    ? $pick(["\0", "\xFF\xFE", "\r", "\n", "\r\n", "\r\n--", '--', "\r\n-", $boundary, random_bytes(mt_rand(1, 40)), "\r\n--" . substr($boundary, 0, -1) . '!'])
                    : $pick(['a', 'é', "\r\n", "\r\n--", '--', '&', '=', '"', "\n", "\0", str_repeat('long ', 50)]);
            }
            // No line of a value may start with `--` and the boundary, says RFC 2046, whoever sends it. PHP ends the value
            // there, also after a \n alone and whatever comes next, and Pep only where the whole line is the mark.
        } while (str_contains("\n{$value}", "\n--{$boundary}"));
        $lines = [$pick(['Content-Disposition', 'content-disposition']) . ": form-data; name=\"f{$j}\"" . ($isFile ? "; filename=\"{$file}\"" : '')];
        if ($isFile && mt_rand(0, 3) > 0) {
            $lines[] = $pick(['Content-Type: image/png', 'content-type:text/plain; charset=utf-8', 'CONTENT-TYPE: a/b']);
        }
        if (mt_rand(0, 3) === 0) {
            array_splice($lines, mt_rand(0, count($lines)), 0, 'X-Other: name="wrong"');
        }
        $body .= "--{$boundary}\r\n" . implode("\r\n", $lines) . "\r\n\r\n{$value}\r\n";
    }
    $body .= "--{$boundary}--" . $pick(['', "\r\n", "\r\nafter"]);
    $type = "multipart/form-data; {$pick(['', 'charset=utf-8; '])}boundary={$quoted}";
    $wanted = $twinAnswer($type, $body);
    $given = $ours($type, $body, $i % 3 === 0 ? $checked : null);
    if ($given !== $wanted) {
        echo 'the body, in base64: ', base64_encode($body), "\n";
        same("a form as PHP reads it: {$type}", $wanted, $given);
        break;
    }
}
same('forms as PHP reads them', 300, $i);
$context = 'application/x-www-form-urlencoded';
same('the other kind of form', $twinAnswer($context, 'a=1&b=%C3%A9+x&a=2&c'), $ours($context, 'a=1&b=%C3%A9+x&a=2&c'));

// Forms that are wrong. What is whole in them counts, and the rest is not there.
$part = static fn(string $name, string $value): string => "--B\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
$x = ['x' => '1'];
foreach ([
    'no boundary' => [[], 'multipart/form-data', $part('x', '1') . '--B--'],
    'an empty boundary' => [[], 'multipart/form-data; boundary=', $part('x', '1') . '--B--'],
    'a boundary in quotes that never end' => [[], 'multipart/form-data; boundary="B', $part('x', '1') . '--B--'],
    'another boundary' => [[], 'multipart/form-data; boundary=C', $part('x', '1') . '--B--'],
    'something that only starts like it' => [[], 'multipart/form-dataX; boundary=B', $part('x', '1') . '--B--'],
    'another kind' => [[], 'application/json', '{"x":1}'],
    'an empty body' => [[], $multipart, ''],
    'only the end' => [[], $multipart, '--B--'],
    'only a mark' => [[], $multipart, '--B'],
    'a mark and a new line' => [[], $multipart, "--B\r\n"],
    'no end' => [$x, $multipart, $part('x', '1') . "--B\r\nContent-Disposition: form-data; name=\"y\"\r\n\r\n2"],
    'an end that is cut off' => [[], $multipart, $part('x', '1') . '--B'],
    'a part with only a head' => [$x, $multipart, $part('x', '1') . "--B\r\nContent-Disposition: form-data; name=\"y\"\r\n--B--"],
    'a part without a name' => [$x, $multipart, "--B\r\nContent-Disposition: form-data\r\n\r\n2\r\n" . $part('x', '1') . '--B--'],
    'a part without a head' => [$x, $multipart, "--B\r\n\r\n2\r\n" . $part('x', '1') . '--B--'],
    'a name in quotes that never end' => [$x, $multipart, "--B\r\nContent-Disposition: form-data; name=\"y\r\n\r\n2\r\n" . $part('x', '1') . '--B--'],
    'a name that is not UTF-8' => [['hex:ff' => '2'] + $x, $multipart, $part("\xFF", '2') . $part('x', '1') . '--B--'],
    'a value that is not UTF-8' => [['y' => 'hex:ff'] + $x, $multipart, $part('y', "\xFF") . $part('x', '1') . '--B--'],
    'the same name twice' => [$x, $multipart, $part('x', '2') . $part('x', '1') . '--B--'],
    'something after the end' => [$x, $multipart, $part('x', '1') . "--B--\r\n" . $part('y', '1') . '--B--'],
    'a name without quotes' => [$x, $multipart, "--B\r\nContent-Disposition: form-data; name=x\r\n\r\n1\r\n--B--"],
    'a giant head' => [['y' => '2'], $multipart, "--B\r\nX: " . str_repeat('a', 2_000_000) . "\r\nContent-Disposition: form-data; name=\"y\"\r\n\r\n2\r\n--B--"],
    'a giant head without end' => [[], $multipart, "--B\r\nX: " . str_repeat("a\r\n", 700_000)],
    'a million quotes' => [[], $multipart, "--B\r\nContent-Disposition: form-data; a=\"" . str_repeat('\"', 1_000_000) . "\r\n\r\n2\r\n--B--"],
    'a million parameters' => [[], $multipart, "--B\r\nContent-Disposition: form-data" . str_repeat(';a=b', 1_000_000) . "\r\n\r\n2\r\n--B--"],
    'spaces and tabs after the boundary' => [['x' => '1', 'y' => '2', 'z' => '3'], $multipart, "--B \t\r\n" . substr($part('x', '1'), 5) . "--B  \r\n" . substr($part('y', '2'), 5) . "--B\t\r\n" . substr($part('z', '3'), 5) . "--B-- \t\r\n"],
    'spaces after the boundary, and then something' => [['y' => "1\r\n--B  x\r\n--B  --\r\n--B \r"], $multipart, $part('y', "1\r\n--B  x\r\n--B  --\r\n--B \r") . '--B--'],
    'spaces after the boundary, and no more' => [[], $multipart, $part('x', '1') . '--B  '],
    'a million spaces after the boundary' => [$x, $multipart, '--B' . str_repeat(' ', 1_000_000) . "\r\n" . substr($part('x', '1'), 5) . '--B--'],
    'a line that goes on after the boundary' => [['y' => "1\r\n--Bx\n--B\r\n--B-"], $multipart, $part('y', "1\r\n--Bx\n--B\r\n--B-") . '--B--'],
    'nearly the end, a million times' => [['y' => str_repeat("\r\n--A", 1_000_000)], $multipart, $part('y', str_repeat("\r\n--A", 1_000_000)) . '--B--'],
] as $name => [$fields, $type, $body]) {
    $from = microtime(true);
    $given = $ours($type, $body);
    same("a form with {$name}", [['fields' => $fields, 'files' => []], true], [$given, microtime(true) - $from < 1.5]);
}
// PHP does not know them, although RFC 2046 lets who sends the form put them there: it leaves the part out.
$body = $part('x', '1') . "--B  \r\n" . substr($part('y', '2'), 5) . '--B--';
same('spaces after the boundary, in PHP and here', [['x' => '1'], ['x' => '1', 'y' => '2']], [$twinAnswer($multipart, $body)['fields'] ?? null, $ours($multipart, $body)['fields'] ?? null]);
$body = '';
for ($i = 0; $i < 200_000; $i++) {
    $body .= $part("n{$i}", (string) $i);
}
$from = microtime(true);
$answer = $ours($multipart, $body . '--B--');
same('200,000 parts', [200_000, '199999', true], [count($answer['fields'] ?? []), $answer['fields']['n199999'] ?? null, microtime(true) - $from < 3]);
$body = str_repeat("--B\r\nContent-Disposition: form-data; name=\"f\"; filename=\"..\"\r\n\r\nx\r\n", 1000) . $form('last');
same('a file without a name of its own', [['name' => 'f', 'file' => 'a.bin', 'type' => 'application/octet-stream', 'length' => 4, 'md5' => md5('last')]], $ours($multipart, $body)['files'] ?? null);
$right = $part('x', '1') . "--B\r\nContent-Disposition: form-data; name=\"f\"; filename=\"b\"\r\nContent-Type: a/b\r\n\r\n\xFF\0\r\n--B--\r\n";
for ($i = 0; $i < 2_000; $i++) {
    $body = $right;
    for ($j = mt_rand(1, 4); $j > 0 && $body !== ''; $j--) {
        $at = mt_rand(0, strlen($body) - 1);
        $body = match (mt_rand(0, 3)) {
            0 => substr_replace($body, chr(mt_rand(0, 255)), $at, 1),
            1 => substr_replace($body, '', $at, mt_rand(1, 9)),
            2 => substr($body, 0, $at + 1),
            default => substr_replace($body, ["\r\n", "\r\n--B", '--B--', '"', "\0", ';', '\\', "\r"][mt_rand(0, 7)], $at, 0),
        };
    }
    $answer = $ours($multipart, $body);
    if (!is_array($answer)) {
        same('a damaged form', 'an answer', bin2hex($body));
        break;
    }
}

// The example, as its tests ask it and as a browser does.
mkdir("{$directory}/pictures");
putenv("FOLDER={$directory}/pictures");
putenv('ADDRESS=127.0.0.1:' . ($pictures = free_port()));
$example = __DIR__ . '/../examples/pictures.pep';
exec(__DIR__ . "/../bin/pep test {$example} 2>&1", $said, $status);
same('the tests of the example', [0, '2 of 2 tests passed'], [$status, end($said)]);
file_put_contents("{$directory}/example", (new Compiler((string) file_get_contents($example), 'pictures.pep'))->compile());
chmod("{$directory}/example", 0o700);
$running = proc_open(["{$directory}/example"], [1 => ['file', '/dev/null', 'w']], $pipes);
for ($try = 0; $try < 100 && !@fsockopen('127.0.0.1', $pictures); $try++) {
    usleep(20_000);
}
$picture = random_bytes(3 << 20);
$r = ask($bytes('/', $multipart, $part('title', 'a <b>') . str_replace("a.bin\"\r\n", "a.bin\"\r\nContent-Type: image/png\r\n", $form($picture))), $pictures);
$page = ask($get('/'), $pictures)[2];
preg_match('~src="(/[^"]+\.png)".*a &lt;b&gt;~', $page, $found);
same('the example', [303, '/', true], [$r[0], $r[1]['location'], ask($get($found[1] ?? '/none'), $pictures)[2] === $picture]);
proc_terminate($running);

// Files, and all the ways out of their folder.
mkdir("{$directory}/public/docs/deep", 0o755, true);
file_put_contents("{$directory}/secret.txt", 'secret');
mkdir("{$directory}/public2");
file_put_contents("{$directory}/public2/secret.txt", 'secret');
$public = "{$directory}/public";
foreach (['index.html' => '<h1>é</h1>', 'a b.TXT' => 'space', 'é.css' => 'p{}', 'all.bin' => implode('', array_map(chr(...), range(0, 255))), 'docs/index.html' => 'docs', 'docs/deep/x.js' => 'x', 'empty.svg' => '', '.env' => 'secret', 'none' => 'n', 'a.b/c' => null, '%2e%2e' => 'odd', 'big.png' => str_repeat("\0\xFF", 5 << 20), 'locked' => 'no', 'back\\slash' => 'no'] as $name => $text) {
    if ($text !== null) {
        file_put_contents("{$public}/{$name}", $text);
    }
}
chmod("{$public}/locked", 0);
mkdir("{$public}/.git");
file_put_contents("{$public}/.git/config", 'secret');
symlink('docs/index.html', "{$public}/inside.html");
symlink('../secret.txt', "{$public}/out.txt");
symlink("{$directory}/secret.txt", "{$public}/out2.txt");
symlink('..', "{$public}/up");
symlink('loop', "{$public}/loop");
symlink('/proc/self/root', "{$public}/magic");
posix_mkfifo("{$public}/pipe", 0o600);
$file = static fn(string $path, string $more = '', string $method = 'GET'): ?array => ask("{$method} {$path} HTTP/1.1\r\nHost: x\r\nX-Static: 1\r\n{$more}\r\n", $port);
foreach ([
    '/' => ['text/html; charset=utf-8', '<h1>é</h1>'],
    '/index.html?v=2' => ['text/html; charset=utf-8', '<h1>é</h1>'],
    '/a%20b.TXT' => ['text/plain; charset=utf-8', 'space'],
    '/%C3%A9.css' => ['text/css; charset=utf-8', 'p{}'],
    '/é.css' => ['text/css; charset=utf-8', 'p{}'],
    '/all.bin' => ['application/octet-stream', implode('', array_map(chr(...), range(0, 255)))],
    '/docs/' => ['text/html; charset=utf-8', 'docs'],
    '/docs/deep/x.js' => ['text/javascript; charset=utf-8', 'x'],
    '/%64ocs/deep/x%2ejs' => ['text/javascript; charset=utf-8', 'x'],
    '/empty.svg' => ['image/svg+xml', ''],
    '/none' => ['application/octet-stream', 'n'],
    '/inside.html' => ['text/html; charset=utf-8', 'docs'],
    '/%252e%252e' => ['application/octet-stream', 'odd'],
    '/big.png' => ['image/png', str_repeat("\0\xFF", 5 << 20)],
] as $path => [$type, $text]) {
    same("file {$path}", [200, $type, $text], [($r = $file($path))[0] ?? null, $r[1]['content-type'] ?? null, $r[2] ?? null]);
}
same('files, with junk in what was given back', [200, '<h1>é</h1>', 'docs', 404], [
    ($r = ask("GET / HTTP/1.1\r\nHost: x\r\nX-Static: 1\r\n\r\n", $checked))[0], $r[2],
    ask("GET /docs/ HTTP/1.1\r\nHost: x\r\nX-Static: 1\r\n\r\n", $checked)[2], ask("GET /up/secret.txt HTTP/1.1\r\nHost: x\r\nX-Static: 1\r\n\r\n", $checked)[0],
]);
proc_terminate($checkedProcess);
proc_close($checkedProcess);
same('nothing is left behind', false, str_contains((string) file_get_contents("{$directory}/checked"), 'left owned memory'));
foreach ([
    '/nothing', '/docs', '/docs/deep/', '/docs/deep', '/index.html/', '/index.html/x', '/../secret.txt', '/docs/../index.html', '/docs/../../secret.txt', '/./index.html', '/%2e%2e/secret.txt', '/%2E%2E/secret.txt', '/.%2e/secret.txt',
    '/%2e%2e%2fsecret.txt', '/..%2fsecret.txt', '/docs%2findex.html', '/..%5csecret.txt', '/..\\secret.txt', '/docs\\index.html', '/back\\slash', '/back%5Cslash', '/index.html%00', '/index.html%00.png', '/%00', '/index.html%0a', '/%', '/%2', '/%zz', '/index%2', '/index.htm%',
    '//index.html', '//etc/passwd', '/docs//index.html', '/' . $directory . '/secret.txt', '/../public2/secret.txt', '/.env', '/%2eenv', '/.git/config', '/out.txt', '/out2.txt', '/up/secret.txt', '/up/public/index.html', '/loop', '/magic/etc/passwd', '/pipe',
    '/..%c0%afsecret.txt', '/%c0%ae%c0%ae/secret.txt', '/a+b.TXT', '/' . str_repeat('a', 300), '/' . str_repeat('a/', 3000), ...(posix_getuid() === 0 ? [] : ['/locked']),
] as $path) {
    same('no file ' . substr($path, 0, 60), [404, 'not a file'], [($r = $file($path))[0] ?? null, $r[2] ?? null]);
}
same('only GET and HEAD', [404, 404, 404], [$file('/', '', 'POST')[0], $file('/', '', 'DELETE')[0], $file('/', '', 'get')[0]]);
$socket = connect($port);
fwrite($socket, "HEAD / HTTP/1.1\r\nHost: x\r\nX-Static: 1\r\n\r\n" . $get('/after'));
same('HEAD', [200, '11', '/after'], [($r = response($socket, true))[0], $r[1]['content-length'], json_decode(response($socket)[2])->path]);
foreach (['2026-02-28 23:59:59', '2024-02-29 00:00:00', '1970-01-01 00:00:00', '2000-12-31 12:00:00'] as $moment) {
    touch("{$public}/none", $time = (int) strtotime("{$moment} UTC"));
    $date = static fn(int $time): string => gmdate('D, d M Y H:i:s', $time) . ' GMT';
    same("changed at {$moment}", $date($time), $file('/none')[1]['last-modified'] ?? null);
    $since = static fn(string $text, string $more = ''): ?int => $file('/none', "If-Modified-Since: {$text}\r\n{$more}")[0] ?? null;
    same("asked since {$moment}", [304, 304, 304, $time < 1 ? 304 : 200, 200], [$since($date($time)), $since($date($time + 1)), $since($date($time + 86400 * 40)), $time < 1 ? 304 : $since($date($time - 1)), $since($date($time), "If-None-Match: \"a\"\r\n")]);
}
same('dates that are none', array_fill(0, 6, 200), array_map($since, ['', 'yesterday', 'Sat, 99 Feb 2099 00:00:00 GMT', 'Sat, 28 Fex 2099 00:00:00 GMT', 'Sat, 28 Feb 2099 00:00:00 ABC', 'Sat, 28 Feb 2099 25:00:00 GMT']));
$r = $file('/none', 'If-Modified-Since: ' . $date($time) . "\r\n");
same('304 has the date and no body', [true, false, ''], [isset($r[1]['last-modified']), isset($r[1]['content-length']), $r[2]]);
ftruncate($handle = fopen("{$public}/giant", 'w'), 104857601);
fclose($handle);
$r = $file('/giant');
same('a file of more than 100 MB', [200, 104857601, ''], [$r[0], strlen($r[2]), trim($r[2], "\0")]);
unset($r);
unlink("{$public}/giant");
same('a folder that is not there', 500, ask($get('/nowhere'), $port)[0]);
$watcher = proc_get_status($process)['pid'];
$worker = (int) file_get_contents("/proc/{$watcher}/task/{$watcher}/children");
$open = static fn(): int => count(scandir("/proc/{$worker}/fd") ?: []);
$before = $open();
for ($i = 0; $i < 300; $i++) {
    $file(['/', '/docs', '/out.txt', '/nothing'][$i % 4]);
}
usleep(20_000);
same('no file stays open', true, $open() <= $before + 1);

// The log.
$log = (string) file_get_contents("{$directory}/requests");
$lines = explode("\n", rtrim($log));
$isLine = static fn(string $line): bool => preg_match('~^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ (?:-|[A-Za-z]+) \S+ \d{3} \d+ \d+\.\d\d$~', $line) === 1;
$others = array_values(array_unique(array_filter($lines, static fn(string $line): bool => !$isLine($line))));
same('what is in the log beside its lines', [
    "Listening on http://127.0.0.1:{$port}",
    "server.pep:40:44  There is no folder `{$directory}/nothing` for http.static. A name without a / at its start counts from where the program was started.",
], $others);
same('a path is written so that a terminal takes it as text', true, str_contains($log, ' GET /%C3%A9.css 200 '));
same('a long path is cut', true, str_contains($log, ' GET /' . substr(str_repeat('a/', 600), 0, 999) . '... 404 '));

// The log of many workers at once, into a file and into a pipe.
$pipe = "{$directory}/log-pipe";
posix_mkfifo($pipe, 0o600);
$reader = proc_open(['cat', $pipe], [1 => ['file', "{$directory}/piped", 'w']], $pipes);
foreach (["{$directory}/written", $pipe] as $target) {
    [$logged, $process] = $start('log: true', $target);
    $sockets = [];
    for ($i = 0; $i < 24; $i++) {
        $sockets[] = connect($logged);
    }
    $wanted = $given = [];
    $wantedBytes = 0;
    for ($round = 0; $round < 100; $round++) {
        foreach ($sockets as $i => $socket) {
            $path = "/r{$round}-{$i}-" . str_repeat('x', $i * 9);
            fwrite($socket, $get("{$path}?secret=1") . $get("{$path}-second"));
            array_push($wanted, "{$path} 200", "{$path}-second 200");
        }
        foreach ($sockets as $socket) {
            foreach ([0, 1] as $_) {
                $r = response($socket);
                $wantedBytes += strlen($r[2]) + 19 + array_sum(array_map(static fn(string $n, string $v): int => strlen($n . $v) + 4, array_keys($r[1]), $r[1]));
            }
        }
    }
    ask("nonsense\r\n\r\n", $logged);
    ask("POST /large?secret=1 HTTP/1.1\r\nHost: x\r\nContent-Length: 1048577\r\n\r\n", $logged);
    ask($get('/mistake?-1'), $logged);
    ask($get('/print?5'), $logged);
    // One that leaves while its answer is not there yet.
    $socket = connect($logged);
    fwrite($socket, $get('/hash?gone'));
    usleep(100_000);
    // Without the usual end, as when a program is killed. One that only says it is done may still read.
    socket_set_option(socket_import_stream($socket), SOL_SOCKET, SO_LINGER, ['l_onoff' => 1, 'l_linger' => 0]);
    fclose($socket);
    usleep(900_000);
    $socket = connect($logged);
    fwrite($socket, $get('/hash?here'));
    response($socket);
    proc_terminate($process);
    proc_close($process);
    if ($target === $pipe) {
        proc_close($reader);
    }
    $lines = explode("\n", rtrim((string) file_get_contents($target === $pipe ? "{$directory}/piped" : $target)));
    $sent = 0;
    $rest = $times = [];
    foreach ($lines as $line) {
        if (preg_match('~^(\S+) GET (/r\S+ 200) (\d+) \d+\.\d\d$~', $line, $found) === 1) {
            $given[] = $found[2];
            $sent += (int) $found[3];
            $times[] = $found[1];
        } else {
            $rest[] = preg_replace(['/^\d{4}\S+Z /', '/ \d+\.\d\d$/'], '', $line);
        }
    }
    sort($wanted);
    sort($given);
    same('every request has one whole line', true, $wanted === $given);
    same('with all bytes that were sent', $wantedBytes, $sent);
    same('and the time', true, abs(strtotime($times[0]) - time()) < 30);
    $hashLines = preg_grep('~ GET /hash 200 ~', $lines);
    same('how long it took', true, count($hashLines) === 2 && min(array_map(static fn(string $l): float => (float) substr((string) strrchr($l, ' '), 1), $hashLines)) > 50);
    $rest = preg_replace(['/(?<= \d{3} )(?!0$)\d+$/', '/^server.pep:\d+:\d+/'], ['N', 'P'], $rest);
    sort($rest);
    $all = ['- - 400 N', 'GET /hash 200 0', 'GET /hash 200 N', 'GET /mistake 500 N', 'GET /print 200 N', "Listening on http://127.0.0.1:{$logged}", 'P  There is no place -1 in this list, whose `len` is 1000.', 'POST /large 413 N', 'printed 5', 'stopped'];
    sort($all);
    same('and the others', $all, $rest);
}
same('no log without the setting', false, str_contains((string) file_get_contents("{$directory}/log"), ' GET /'));
