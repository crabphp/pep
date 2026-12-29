<?php

declare(strict_types=1);

// Attacks a server written in Pep over real sockets: php tests/http.php [slow] [streams]
// With the name of a part, such as `streams`, it runs only that.
// With `slow` it also waits for the time limits and sends a thousand bodies of 20 MB, which takes some minutes.

use Pep\Compiler;

require __DIR__ . '/../src/autoload.php';
ini_set('memory_limit', '1G');

require __DIR__ . '/ports.php';
define('PORT', free_port());
$isSlow = in_array('slow', $argv, true);
$checks = $failed = 0;

function same(string $name, mixed $expected, mixed $actual): void
{
    global $checks, $failed;
    $checks++;
    if ($expected !== $actual) {
        $failed++;
        echo "FAILED {$name}\n  expected ", substr(var_export($expected, true), 0, 500), "\n  got      ", substr(var_export($actual, true), 0, 500), "\n";
    }
}

/**
 * @param int $patience For how many seconds it waits for an answer. A password hash takes long on a machine that has much else to do.
 * @return resource
 */
function connect(int $port = PORT, int $patience = 5)
{
    $socket = stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 3) ?: throw new RuntimeException($message);
    stream_set_timeout($socket, $patience);

    return $socket;
}

/** One response: status, headers in small letters, body. Null when the server closed instead. */
function response($socket, bool $isHead = false): ?array
{
    $line = fgets($socket);
    if ($line === false) {
        return null;
    }
    $headers = [];
    while (($header = fgets($socket)) !== false && $header !== "\r\n") {
        [$name, $value] = explode(': ', rtrim($header, "\r\n"), 2);
        $headers[strtolower($name)] = $value;
    }
    $length = $isHead ? 0 : (int) ($headers['content-length'] ?? 0);
    $body = $length > 0 ? (string) stream_get_contents($socket, $length) : '';

    return [(int) substr($line, 9, 3), $headers, $body];
}

function ask(string $bytes, int $port = PORT): ?array
{
    $socket = connect($port);
    @fwrite($socket, $bytes);

    return response($socket);
}

function status(string $bytes): ?int
{
    return ask($bytes)[0] ?? null;
}

$directory = '/dev/shm/peptest-http-' . bin2hex(random_bytes(6));
mkdir($directory, 0o700);
$source = (string) file_get_contents(__DIR__ . '/server.pep');
$program = (new Compiler(strtr($source, ['ADDRESS' => '127.0.0.1:' . PORT, 'DIRECTORY' => $directory]), 'server.pep'))->compile();
if (is_array($program)) {
    exit("server.pep:{$program[0]->position->line}: {$program[0]->getMessage()}\n");
}
file_put_contents("{$directory}/server", $program);
chmod("{$directory}/server", 0o700);
$server = proc_open(["{$directory}/server"], [1 => ['file', "{$directory}/log", 'a'], 2 => ['file', "{$directory}/log", 'a']], $pipes);
$parent = proc_get_status($server)['pid'];
register_shutdown_function(static function () use ($server, $directory): void {
    if (proc_get_status($server)['running']) {
        proc_terminate($server);
        usleep(200_000);
    }
    exec('rm -rf ' . escapeshellarg($directory));
});
for ($try = 0; $try < 100 && !@fsockopen('127.0.0.1', PORT); $try++) {
    usleep(20_000);
}
/** @return list<int> */
$workers = static fn(): array => array_map(intval(...), array_filter(explode(' ', trim((string) @file_get_contents("/proc/{$parent}/task/{$parent}/children")))));
$get = static fn(string $target, string $more = ''): string => "GET {$target} HTTP/1.1\r\nHost: x\r\n{$more}\r\n";
$post = static fn(string $target, string $body): string => "POST {$target} HTTP/1.1\r\nHost: x\r\nContent-Length: " . strlen($body) . "\r\n\r\n{$body}";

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

foreach (array_diff(array_slice($argv, 1), ['slow']) as $part) {
    require __DIR__ . "/{$part}.php";
    echo $failed === 0 ? "{$checks} checks passed\n" : "{$failed} of {$checks} checks failed\n";
    exit($failed === 0 ? 0 : 1);
}

// Requests that are right.
[$status, $headers, $body] = ask("PUT /a%20b?x=1&y=2?3 HTTP/1.1\r\nHost: x\r\nuser-AGENT: \t me \r\nX-Tab: a\tb\r\nContent-Length: 5\r\n\r\nh\"\n\xC3\xA9");
same('status', 200, $status);
same('what the handler sees', ['method' => 'PUT', 'path' => '/a%20b', 'query' => 'x=1&y=2?3', 'agent' => 'me', 'missing' => null, 'length' => 5, 'body' => "h\"\n\u{e9}"], json_decode($body, true));
same('type', 'application/json', $headers['content-type']);
same('date', true, abs(strtotime($headers['date']) - time()) <= 2 && gmdate('D, d M Y H:i:s', strtotime($headers['date'])) . ' GMT' === $headers['date']);
same('stays open', false, isset($headers['connection']));
// Under a steady load, whenever the second of the date begins, and not only when that of another clock does.
$socket = connect();
[$asked, $behind, $ahead] = [0, 0, 0];
for ($end = microtime(true) + 2.5; microtime(true) < $end; $asked++) {
    $before = (int) microtime(true);
    fwrite($socket, $get('/'));
    $sent = strtotime(response($socket)[1]['date'] ?? '');
    $behind += $sent < $before ? 1 : 0;
    $ahead += $sent > (int) microtime(true) ? 1 : 0;
}
same('the date is never that of another second', [true, 0, 0], [$asked > 100, $behind, $ahead]);

$socket = connect();
fwrite($socket, $get('/1') . $post('/2', 'two') . "HEAD /3 HTTP/1.1\r\nHost: x\r\n\r\n" . $get('/4', "Connection: foo , Close\r\n") . $get('/5'));
same('several at once', ['/1', '/2'], [json_decode(response($socket)[2])->path, json_decode(response($socket)[2])->path]);
$head = response($socket, true);
same('HEAD has the length but no body', [200, true], [$head[0], (int) $head[1]['content-length'] > 50]);
$last = response($socket);
same('Connection: close', ['/4', 'close', null], [json_decode($last[2])->path, $last[1]['connection'], response($socket)]);

$socket = connect();
foreach (str_split($post('/slowly', 'body') . $get('/next')) as $byte) {
    fwrite($socket, $byte);
    usleep(200);
}
same('one byte at a time', ['/slowly', 'body', '/next'], [($r = json_decode(response($socket)[2]))->path, $r->body, json_decode(response($socket)[2])->path]);

same('HTTP/1.0 closes', ['close', null], [ask("GET / HTTP/1.0\r\n\r\n")[1]['connection'], (static function () { $s = connect(); fwrite($s, "GET / HTTP/1.0\r\n\r\n"); response($s); return response($s); })()]);
same('HTTP/1.0 can stay', 'keep-alive', ask("GET / HTTP/1.0\r\nConnection: Keep-Alive\r\n\r\n")[1]['connection']);
// Several lines are one list, and `close` in it counts wherever it stands: a proxy that read the first line would take the next request for its own.
same('close and then keep-alive', ['close', 'close', null], [ask("GET / HTTP/1.0\r\nConnection: close\r\nConnection: Keep-Alive\r\n\r\n")[1]['connection'], ask("GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\nConnection: keep-alive\r\n\r\n")[1]['connection'], (static function () { $s = connect(); fwrite($s, "GET /1 HTTP/1.1\r\nHost: x\r\nConnection: close\r\nConnection: keep-alive\r\n\r\nGET /2 HTTP/1.1\r\nHost: x\r\n\r\n"); response($s); return response($s); })()]);
$largest = str_repeat('x', 1048576);
same('the largest body', 1048576, json_decode(ask($post('/', $largest))[2])->length);
$socket = connect();
fwrite($socket, "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 3\r\nExpect: 100-continue\r\n\r\n");
same('a client that waits for a go', "HTTP/1.1 100 Continue\r\n\r\n", fgets($socket) . fgets($socket));
fwrite($socket, 'abc');
same('and then sends', 'abc', json_decode(response($socket)[2])->body);
same('two lengths that agree', 200, status("POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 1\r\nContent-Length: 1\r\n\r\na"));

$chunked = "POST /chunks HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: Chunked\r\n\r\n";

// A body can be anything, whatever its type says, and a head only text.
$bytes = implode('', array_map(chr(...), range(0, 255))) . random_bytes(100_000);
foreach (['', "Content-Type: image/png\r\n", "Content-Type: application/json\r\n", "Content-Type: text/plain; charset=utf-8\r\n"] as $type) {
    same("any bytes, {$type}", [200, true], [($r = ask("PUT /echo HTTP/1.1\r\nHost: x\r\n{$type}Content-Length: " . strlen($bytes) . "\r\n\r\n{$bytes}"))[0], $r[2] === $bytes]);
}
same('any bytes in chunks', [200, "\xC3("], [($r = ask("POST /echo HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n1\r\n\xC3\r\n1\r\n(\r\n0\r\n\r\n"))[0], $r[2]]);
same('bytes that are no text in JSON end the request', 500, status("POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 2\r\n\r\n\xC3("));

// Requests that are wrong, or that two programs could read differently.
foreach ([
    'a line that ends in \n only' => [400, "GET / HTTP/1.1\nHost: x\n\n"],
    'a header that does' => [400, "GET / HTTP/1.1\r\nHost: x\nA: b\r\n\r\n"],
    'a lone \r' => [400, "GET / HTTP/1.1\r\nHost: x\r\nA: b\rc\r\n\r\n"],
    'a zero byte' => [400, "GET / HTTP/1.1\r\nHost: x\r\nA: b\0c\r\n\r\n"],
    'a space before the colon' => [400, "GET / HTTP/1.1\r\nHost: x\r\nContent-Length : 5\r\n\r\n"],
    'a header over two lines' => [400, "GET / HTTP/1.1\r\nHost: x\r\nA: b\r\n c\r\n\r\n"],
    'a header without a colon' => [400, "GET / HTTP/1.1\r\nHost: x\r\nnonsense\r\n\r\n"],
    'a header without a name' => [400, "GET / HTTP/1.1\r\nHost: x\r\n: a\r\n\r\n"],
    'no host' => [400, "GET / HTTP/1.1\r\n\r\n"],
    'two hosts' => [400, "GET / HTTP/1.1\r\nHost: a\r\nHost: b\r\n\r\n"],
    // Where a proxy before this server may have read another one.
    'two hosts with HTTP/1.0' => [400, "GET / HTTP/1.0\r\nHost: a\r\nHost: b\r\n\r\n"],
    'a host with a user' => [400, "GET / HTTP/1.1\r\nHost: user@evil.example\r\n\r\n"],
    'a host with a space and a path' => [400, "GET / HTTP/1.1\r\nHost: a b/c\r\n\r\n"],
    'two lengths' => [400, "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 1\r\nContent-Length: 2\r\n\r\nab"],
    'a list of lengths' => [400, "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 1, 1\r\n\r\na"],
    'a length with a sign' => [400, "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: +1\r\n\r\na"],
    'a length below 0' => [400, "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: -1\r\n\r\na"],
    'a length in hexadecimal' => [400, "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 0x1\r\n\r\na"],
    'an empty length' => [400, "POST / HTTP/1.1\r\nHost: x\r\nContent-Length:\r\n\r\na"],
    'a length that is too large for a number' => [400, "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 99999999999999999999\r\n\r\na"],
    'a body that is too large' => [413, "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 1048577\r\n\r\n"],
    'chunks and a length' => [400, "POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 5\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n"],
    'chunks, in disguise' => [501, "POST / HTTP/1.1\r\nHost: x\r\nTRANSFER-ENCODING: xchunked\r\n\r\n"],
    'chunks of something packed' => [501, "POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: gzip, chunked\r\n\r\n0\r\n\r\n"],
    'chunks, said twice' => [400, "POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n"],
    'a length and chunks' => [400, "POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\nContent-Length: 5\r\n\r\n0\r\n\r\n"],
    'chunks in HTTP/1.0' => [400, "POST / HTTP/1.0\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n"],
    'a chunk without a size' => [400, $chunked . "\r\n\r\n"],
    'a chunk with a wrong size' => [400, $chunked . "g\r\n\r\n"],
    'a chunk with 0x' => [400, $chunked . "0x1\r\na\r\n0\r\n\r\n"],
    'a chunk with a sign' => [400, $chunked . "+1\r\na\r\n0\r\n\r\n"],
    'a chunk with a space' => [400, $chunked . "1 \r\na\r\n0\r\n\r\n"],
    'a chunk whose size fits in no number' => [400, $chunked . "ffffffffffffffff1\r\na\r\n0\r\n\r\n"],
    'a chunk whose size ends in \n' => [400, $chunked . "1\na\r\n0\r\n\r\n"],
    'a chunk with a new line in what comes after its size' => [400, $chunked . "1;a\nb\r\na\r\n0\r\n\r\n"],
    'a chunk with much after its size' => [400, $chunked . '1;' . str_repeat('a', 2000)],
    'a chunk that is longer than it says' => [400, $chunked . "1\r\nab\r\n0\r\n\r\n"],
    'a chunk that ends in \n' => [400, $chunked . "1\r\na\n0\r\n\r\n"],
    'chunks that are too much' => [413, $chunked . "100000\r\n" . str_repeat('a', 1048576) . "\r\n1\r\n"],
    'a chunk that is too large' => [413, $chunked . "100001\r\n"],
    'a wrong line after the last chunk' => [400, $chunked . "0\r\nnonsense\r\n\r\n"],
    'much after the last chunk' => [431, $chunked . "0\r\n" . str_repeat('A: ' . str_repeat('b', 1000) . "\r\n", 70) . "\r\n"],
    'another version' => [505, "GET / HTTP/2.0\r\nHost: x\r\n\r\n"],
    'a version that is not there' => [400, "GET /\r\nHost: x\r\n\r\n"],
    'a version with more' => [400, "GET / HTTP/1.10\r\nHost: x\r\n\r\n"],
    'two spaces' => [400, "GET  / HTTP/1.1\r\nHost: x\r\n\r\n"],
    'a space in the target' => [400, "GET /a b HTTP/1.1\r\nHost: x\r\n\r\n"],
    'a target without a slash' => [400, "GET a HTTP/1.1\r\nHost: x\r\n\r\n"],
    'a method that is no name' => [400, "G(T / HTTP/1.1\r\nHost: x\r\n\r\n"],
    'an empty line first' => [400, "\r\nGET / HTTP/1.1\r\nHost: x\r\n\r\n"],
    'TLS' => [400, "\x16\x03\x01\x02\x00\x01\x00\x01\xfc\x03\x03"],
    'a long target' => [414, 'GET /' . str_repeat('a', 9000) . " HTTP/1.1\r\nHost: x\r\n\r\n"],
    'many headers' => [431, "GET / HTTP/1.1\r\nHost: x\r\n" . str_repeat('A: ' . str_repeat('b', 100) . "\r\n", 700) . "\r\n"],
    'a header without end' => [431, "GET / HTTP/1.1\r\nHost: x\r\nA: " . str_repeat('b', 70000)],
    'a head that is not UTF-8' => [400, "GET /\xFF HTTP/1.1\r\nHost: x\r\n\r\n"],
    'something else to expect' => [417, "GET / HTTP/1.1\r\nHost: x\r\nExpect: gold\r\n\r\n"],
] as $name => [$expected, $bytes]) {
    same($name, $expected, status($bytes));
    // The same in two parts, as the network may cut anywhere.
    $socket = connect();
    fwrite($socket, substr($bytes, 0, intdiv(strlen($bytes), 2)));
    usleep(3_000);
    @fwrite($socket, substr($bytes, intdiv(strlen($bytes), 2)));
    same("{$name}, in two parts", $expected, response($socket)[0] ?? null);
}
$socket = connect();
fwrite($socket, "POST / HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: gzip\r\n\r\n0\r\n\r\n" . $get('/hidden'));
same('nothing is read after a refusal', [501, 'close', null], [($r = response($socket))[0], $r[1]['connection'], response($socket)]);

// Responses that cannot be sent as they are.
same('a header of the response', ['a b', '2'], [($r = ask($post('/header', 'a b')))[1]['x-given'], $r[1]['x-two']]);
same('a new line in a header', 500, status($post('/header', "a\r\nSet-Cookie: b=c")));
same('a name that is none', 500, status($post('/name', 'a b')));
foreach (["a\nSet-Cookie: b=c", "a\rSet-Cookie: b=c", "a\r\n\r\nb", "a\0b", "a\r\n"] as $value) {
    foreach (['/header', '/name', '/type'] as $place) {
        $socket = connect();
        fwrite($socket, "POST {$place} HTTP/1.1\r\nHost: x\r\nConnection: close\r\nContent-Length: " . strlen($value) . "\r\n\r\n{$value}");
        $all = (string) stream_get_contents($socket);
        same("no second line at {$place}: " . json_encode($value), [true, false, 1], [str_starts_with($all, 'HTTP/1.1 500 '), str_contains($all, 'Set-Cookie'), substr_count($all, "\r\n\r\n")]);
    }
}
// A cookie comes back as it was given, whatever is in it, and adds nothing to its header.
$round = static function (string $value) use ($post): array {
    $given = ask($post('/cookie', $value))[1]['set-cookie'] ?? '';
    $sent = strtok($given, ';');
    return [preg_match('~^session=[!#-+\x2D-:<-[\]-\~]*; Max-Age=60; Path=/; HttpOnly; Secure; SameSite=Lax$~D', $given), ask("GET /cookie HTTP/1.1\r\nHost: x\r\nCookie: a=b; {$sent}; c=d\r\n\r\n")[2] ?? null];
};
foreach (['plain' => 'abc-_~!./+=', 'empty' => '', 'an attribute' => 'a; Domain=evil.example; Max-Age=1', 'a new line' => "a\r\nSet-Cookie: b=c", 'a comma, a space and quotes' => ' "a, b\\" ', 'a percent sign' => '100% %41 %', 'any bytes' => implode('', array_map(chr(...), range(0, 255)))] as $name => $value) {
    same("a cookie with {$name}", [1, $value], $round($value));
}
same('a cookie that needs nothing is sent as it is', 'session=abc-_~!./+=; Max-Age=60; Path=/; HttpOnly; Secure; SameSite=Lax', ask($post('/cookie', 'abc-_~!./+='))[1]['set-cookie'] ?? null);
same('a cookie of others', ['100%', 'a+b'], array_map(static fn(string $c): ?string => ask($get('/cookie', "Cookie: session={$c}\r\n"))[2] ?? null, ['100%', 'a+b']));
foreach (['a;b', 'a b', 'a=b', "a\r\nb", ''] as $name) {
    same('a cookie cannot have the name ' . json_encode($name), 500, status($get('/cookie?name=' . rawurlencode($name))));
}
same('a second length', 500, status($post('/name', 'Content-LENGTH')));
same('a status that is none', [500, 500], [status($get('/status?99')), status($get('/status?600'))]);
$socket = connect();
fwrite($socket, $get('/status?204') . $get('/after'));
same('204 has no body', [204, false, '/after'], [($r = response($socket))[0], isset($r[1]['content-length']), json_decode(response($socket)[2])->path]);

// Mistakes end one request, and nothing of it stays.
$memory = static function () use ($workers): int {
    $most = 0;
    foreach ($workers() as $worker) {
        preg_match('/VmRSS:\s+(\d+)/', (string) @file_get_contents("/proc/{$worker}/status"), $found);
        $most = max($most, (int) ($found[1] ?? 0));
    }
    return $most;
};
$before = $workers();
$atFirst = $memory();
$socket = connect();
fwrite($socket, $get('/mistake?-1') . $get('/deep') . $get('/mistake?7'));
same('a mistake, one without end, and then a right one', [500, 500, 'kept 7'], [response($socket)[0], response($socket)[0], response($socket)[2]]);
for ($i = 0; $i < 100; $i++) {
    fwrite($socket, str_repeat($get('/mistake?-1') . $get('/mistake?1'), 20));
    for ($j = 0; $j < 40; $j++) {
        $status = response($socket)[0] ?? null;
        if ($status !== [500, 200][$j % 2]) {
            same('many mistakes', [500, 200][$j % 2], $status);
            break 2;
        }
    }
}
same('4,000 requests with 2,000 mistakes leave no memory behind', true, $memory() - $atFirst < 300);
same('the workers are the same', $before, $workers());
same('the mistake is in the log', true, str_contains((string) file_get_contents("{$directory}/log"), 'server.pep:11:9  There is no place '));
// Ending the program is such a mistake too, also after waiting. Others in the same worker get their answers.
$sockets = array_map(static fn(): mixed => connect(patience: 60), range(1, 60));
foreach ($sockets as $index => $socket) {
    fwrite($socket, $get(['/exit?0', '/turns', '/late-exit', '/hash?a'][$index % 4]) . $get('/after'));
}
$given = [];
foreach ($sockets as $index => $socket) {
    $given[$index % 4][] = [response($socket)[0] ?? null, response($socket)[0] ?? null];
}
same('program.exit ends one request', [[[500, 200]], [[200, 200]], [[500, 200]], [[200, 200]]], array_map(static fn(array $all): array => array_values(array_unique($all, SORT_REGULAR)), $given));
same('and no worker', $before, $workers());
$line = static fn(string $text): int => substr_count(strstr((string) file_get_contents(__DIR__ . '/server.pep'), $text, true) ?: '', "\n") + 1;
foreach (['program.exit(number', 'program.exit(3)'] as $text) {
    same("the log names the line of {$text}", 15, preg_match_all("/server\.pep:{$line($text)}:\d+  `program\.exit` inside a request would end those of others too\..* A server is stopped from outside, with Ctrl\+C or a TERM signal\.$/m", (string) file_get_contents("{$directory}/log")));
}
// Two that wait for each other in the same worker, and both make a mistake with the library after that.
$sockets = array_map(static fn(): mixed => connect(patience: 60), range(1, 8));
foreach ($sockets as $index => $socket) {
    fwrite($socket, $get($index % 2 === 0 ? '/wait?5' : '/hash?a'));
}
same('mistakes with the library after waiting', [500, 200, 500, 200, 500, 200, 500, 200], array_map(static fn(mixed $socket): ?int => response($socket)[0] ?? null, $sockets));
$line = substr_count(strstr((string) file_get_contents(__DIR__ . '/server.pep'), '/wait', true) ?: '', "\n") + 1;
same('they name the line that called it', 4, preg_match_all("/server\.pep:{$line}:\d+  crypto\.random needs the smaller number first\.$/m", (string) file_get_contents("{$directory}/log")));

// Clients that are slow, that leave, and many of them.
$line = "0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ-\n";
$socket = connect();
fwrite($socket, $get('/big?300000') . $get('/after'));
usleep(300_000);
$other = microtime(true);
same('others are served while one reads slowly', 200, status($get('/')));
same('and at once', true, microtime(true) - $other < 0.2);
$large = response($socket);
same('19 MB arrive whole', [true, '/after'], [$large[2] === str_repeat($line, 300_000), json_decode(response($socket)[2])->path]);
for ($i = 0; $i < 50; $i++) {
    $socket = connect();
    fwrite($socket, $get('/big?50000'));
    fread($socket, 1000);
    fclose($socket);
    $socket = connect();
    fwrite($socket, substr($post('/', 'abcdef'), 0, 70));
    fclose($socket);
}
usleep(100_000);
same('clients that leave', 200, status($get('/')));
// What a worker may hold on to is a few MB, from the largest thing it has seen.
$atFirst = $memory();
$sockets = [];
for ($i = 0; $i < 900; $i++) {
    $sockets[] = $socket = connect();
    fwrite($socket, $i % 3 === 0 ? 'GET / HT' : $get("/{$i}"));
}
$right = 0;
foreach ($sockets as $i => $socket) {
    if ($i % 3 === 0) {
        fwrite($socket, "TP/1.1\r\nHost: x\r\n\r\n");
    }
    $right += (response($socket)[0] ?? 0) === 200 ? 1 : 0;
}
same('900 connections at once', 900, $right);
$sockets = [];
usleep(100_000);
same('and their memory is gone', true, $memory() - $atFirst < 1500 && $memory() < 16_000);

// Random damage to requests that are right: an answer or a closed connection, and the server goes on.
mt_srand((int) ($seed = random_int(1, 1_000_000)));
for ($i = 0; $i < 3_000; $i++) {
    $bytes = ($i % 3 === 0 ? str_replace('/chunks', '/form', $chunked) . "1e\r\n" . str_repeat('b', 30) . "\r\n3;x\r\nabc\r\n0\r\nA: b\r\n\r\n" : $post('/x?' . mt_rand(), str_repeat('b', mt_rand(0, 30)))) . $get('/y');
    for ($j = mt_rand(1, 4); $j > 0; $j--) {
        $at = mt_rand(0, strlen($bytes) - 1);
        $bytes = match (mt_rand(0, 2)) {
            0 => substr_replace($bytes, chr(mt_rand(0, 255)), $at, 1),
            1 => substr_replace($bytes, '', $at, mt_rand(1, 5)),
            default => substr_replace($bytes, ["\r\n", "\n", ':', ' ', "\0", 'Content-Length: 3'][mt_rand(0, 5)], $at, 0),
        };
    }
    $socket = connect();
    @fwrite($socket, $bytes);
    stream_socket_shutdown($socket, STREAM_SHUT_WR);
    $answer = stream_get_contents($socket);
    if ($answer !== '' && preg_match('~^HTTP/1\.1 [245]\d\d ~', $answer) !== 1) {
        same("damaged request (seed {$seed})", 'an answer', $answer);
        break;
    }
}
same('still the same workers', $before, $workers());

// A worker that is killed is replaced, and stopping lets a request finish.
posix_kill($before[0], SIGKILL);
usleep(400_000);
same('a killed worker is replaced', [count($before), false], [count($workers()), in_array($before[0], $workers(), true)]);
same('and serves', 200, status($get('/')));
// Hashing a password takes 0.4 seconds, in turns with everyone else. On one processor there is
// one worker, so nobody else can answer in its place.
$place = '127.0.0.1:' . free_port();
$pinned = "{$directory}/pinned";
file_put_contents($pinned, (new Pep\Compiler(strtr($source, ['ADDRESS' => $place, 'DIRECTORY' => $directory]), 'server.pep'))->compile());
chmod($pinned, 0o700);
$single = proc_open(['taskset', '-c', processors(), $pinned], [1 => ['file', '/dev/null', 'w']], $pipes);
for ($try = 0; $try < 100 && !($other = @stream_socket_client("tcp://{$place}")); $try++) {
    usleep(20_000);
}
$hashing = [];
for ($i = 0; $i < 3; $i++) {
    $hashing[] = $socket = stream_socket_client("tcp://{$place}");
    fwrite($socket, $get("/hash?{$i}"));
}
usleep(30_000);
$times = [];
for ($i = 0; $i < 25; $i++) {
    $start = microtime(true);
    fwrite($other, $get('/x'));
    response($other);
    $times[] = microtime(true) - $start;
}
sort($times);
same('others are answered while passwords are hashed', true, $times[12] < 0.1);
$right = 0;
foreach ($hashing as $i => $socket) {
    $right += password_verify((string) $i, response($socket)[2] ?? '') ? 1 : 0;
}
same('and each gets its own hash', 3, $right);

// Those that sleep are in nobody's way, also not in that of each other.
$worker = (int) trim((string) file_get_contents('/proc/' . ($pid = proc_get_status($single)['pid']) . "/task/{$pid}/children"));
$files = static fn(): int => count(scandir("/proc/{$worker}/fd"));
/** Sends all of these at once: what they answer, and how long all of it took. @param list<string> $queries @return array{list<string>, float} */
$sleep = static function (array $queries) use ($place, $get): array {
    $start = microtime(true);
    $sockets = array_map(static function (string $query) use ($place, $get) {
        fwrite($socket = stream_socket_client("tcp://{$place}"), $get("/sleep?{$query}", "Connection: close\r\n"));

        return $socket;
    }, $queries);

    return [array_map(static fn($socket): string => response($socket)[2] ?? 'nothing', $sockets), microtime(true) - $start];
};
$sleep(['0.01']);
usleep(50_000);
$before = $files();
[$answers, $took] = $sleep(array_fill(0, 100, '0.2'));
same('a hundred sleep at the same time', [100, true], [count(array_filter($answers, is_numeric(...))), $took >= 0.2 && $took < 1.5 ?: $took]);
$queries = array_map(static fn(): string => (string) (mt_rand(0, 300) / 1000), range(1, 200));
[$answers, $took] = $sleep([...$queries, '0', '0.0000000001', '0.000001']);
same('each as long as it wants', [203, true], [count(array_filter($answers, is_numeric(...))), $took < 1.5 ?: $took]);
// A client that leaves meanwhile.
for ($i = 0; $i < 20; $i++) {
    fwrite($left = stream_socket_client("tcp://{$place}"), $get('/sleep?0.1'));
    fclose($left);
}
$sleep(['0.2']);
usleep(50_000);
same('no timer stays open', $before, $files());
same('a sleep that cannot be', 500, (static function () use ($place, $get): ?int { fwrite($socket = stream_socket_client("tcp://{$place}"), $get('/sleep?-1')); return response($socket)[0] ?? null; })());
// Without files for timers it sleeps too, only not as exactly.
// There is one for the connection: the two dots of the folder are counted as well.
exec("prlimit --pid {$worker} --nofile=" . $before - 1 . ':' . $before - 1);
[$answers, $took] = $sleep(['0.2']);
same('no files left', [true, true], [is_numeric($answers[0]), $took > 0.9 && $took < 3 ?: $took]);
proc_terminate($single);
proc_close($single);

require __DIR__ . '/uploads.php';
require __DIR__ . '/connections.php';
require __DIR__ . '/routes.php';
require __DIR__ . '/answers.php';
require __DIR__ . '/sent-files.php';
require __DIR__ . '/streams.php';
require __DIR__ . '/ended.php';
require __DIR__ . '/folders.php';
require __DIR__ . '/gateway.php';
require __DIR__ . '/held.php';
require __DIR__ . '/endings.php';
require __DIR__ . '/shared.php';
require __DIR__ . '/waiting.php';

if ($isSlow) {
    [$idle, $part] = [connect(), connect()];
    fwrite($idle, $get('/'));
    response($idle);
    fwrite($part, 'GET / HTTP/1.1');
    $start = microtime(true);
    stream_set_timeout($part, 40);
    stream_set_timeout($idle, 70);
    same('a request that never ends is closed after 30 seconds', [false, true], [fgets($part), abs(microtime(true) - $start - 31) < 2]);
    same('an idle connection after 60', [false, true], [fgets($idle), abs(microtime(true) - $start - 61) < 2]);
}
$half = connect();
fwrite($half, "POST /last HTTP/1.1\r\nHost: x\r\nContent-Length: 4\r\n\r\nab");
$idle = connect();
usleep(50_000);
posix_kill($parent, SIGTERM);
usleep(100_000);
same('stopping closes what is idle', false, fgets($idle));
fwrite($half, 'cd');
$last = response($half);
same('and answers what has started', ['/last', 'close'], [json_decode($last[2])->path, $last[1]['connection']]);
for ($try = 0; $try < 100 && ($now = proc_get_status($server))['running']; $try++) {
    usleep(20_000);
}
same('then it ends', [false, 0], [$now['running'], $now['exitcode']]);
$log = (string) file_get_contents("{$directory}/log");
same('and the program goes on after http.serve', ['Listening on http://127.0.0.1:' . PORT, 'stopped'], [strtok($log, "\n"), substr(rtrim($log), -7)]);

// A log that nobody reads any more: the signal for that once ended the worker, and then the server with its next line.
$place = '127.0.0.1:' . free_port();
$logged = "{$directory}/logged";
file_put_contents($logged, (new Pep\Compiler(strtr(<<<'PEP'
    http.serve("ADDRESS", fn(request) {
        print("asked")
        http.text("ok")
    }, http.Settings { log: true })?
    PEP, ['ADDRESS' => $place]), 'server.pep'))->compile());
chmod($logged, 0o700);
// PHP ignores that signal and would hand that on, unlike a shell or systemd.
$deaf = proc_open(['env', '--default-signal=PIPE', 'taskset', '-c', processors(), $logged], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
fgets($pipes[1]);
fclose($pipes[1]);
$answers = [];
for ($i = 0; $i < 5; $i++) {
    $answers[] = ask("GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n", (int) substr($place, 10))[2] ?? null;
    usleep(100_000);
}
same('a server whose log reader has ended answers on', [['ok', 'ok', 'ok', 'ok', 'ok'], true], [$answers, proc_get_status($deaf)['running']]);
proc_terminate($deaf);
for ($try = 0; $try < 100 && proc_get_status($deaf)['running']; $try++) {
    usleep(20_000);
}

echo $failed === 0 ? "{$checks} checks passed\n" : "{$failed} of {$checks} checks failed\n";
exit($failed === 0 ? 0 : 1);
