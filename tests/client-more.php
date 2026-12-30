<?php

declare(strict_types=1);

// The second half of client.php: calls inside of a server, the memory of a call, the guide and the example.

use Pep\Compiler;

/** Starts a server written in Pep with one worker, and gives its process. @param array<string, string> $env @return array{resource, int} */
function run_server(string $program, int $port, array $env = []): array
{
    global $directory;
    $process = proc_open(['taskset', '-c', processors(), $program], [1 => ['file', "{$directory}/log", 'a'], 2 => ['file', "{$directory}/log", 'a']], $pipes, null, $env + getenv());
    for ($try = 0; $try < 100 && !($socket = @fsockopen('127.0.0.1', $port)); $try++) {
        usleep(20_000);
    }
    fclose($socket);

    return [$process, proc_get_status($process)['pid']];
}

/** Asks for all of these at the same time. @param list<string> $urls @return list<array{int, string, float}> The status, the body and the milliseconds. */
function together(array $urls): array
{
    $sockets = $results = $texts = [];
    $start = hrtime(true);
    foreach ($urls as $i => $url) {
        ['host' => $host, 'port' => $port, 'path' => $path] = parse_url($url);
        $query = parse_url($url, PHP_URL_QUERY);
        $sockets[$i] = stream_socket_client("tcp://{$host}:{$port}");
        fwrite($sockets[$i], "GET {$path}" . ($query === null ? '' : "?{$query}") . " HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        $texts[$i] = '';
    }
    while ($sockets !== []) {
        $read = $sockets;
        $write = $except = null;
        if (stream_select($read, $write, $except, 20) < 1) {
            break;
        }
        foreach ($read as $i => $socket) {
            $more = fread($socket, 1 << 20);
            $texts[$i] .= $more;
            if ($more === '' && feof($socket)) {
                [$head, $body] = explode("\r\n\r\n", $texts[$i], 2) + ['', ''];
                $results[$i] = [(int) substr($head, 9, 3), $body, (hrtime(true) - $start) / 1e6];
                unset($sockets[$i]);
            }
        }
    }
    ksort($results);

    return $results;
}

$address = '127.0.0.1:' . ($mine = free_port());
$source = strtr(<<<'PEP'
    fn handle(request: http.Request): http.Response {
        if request.path == "/quick" { return http.text("quick") }
        if request.path == "/mistake" {
            let answer = http.send(http.Call { url: "PLAIN/echo" }) catch { _ -> return http.text("failed") }
            let empty: list<int> = []
            return http.text("{empty[answer.status]}")
        }
        let values = http.values(request.query)
        http.send(http.Call { url: values["url"] ?? "", trust: "TRUST", seconds: (values["seconds"] ?? "5").toInt() ?? 5, connectSeconds: 3, retries: (values["retries"] ?? "0").toInt() ?? 0 }) catch {
            http.Failed { reason, problem } -> http.Response { status: 502, body: "{reason}: {problem}" }
        }
    }
    http.serve("ADDRESS", handle)?
    PEP, ['ADDRESS' => $address, 'PLAIN' => $url, 'TRUST' => $trust]);
[$process, $pid] = run_server(build($source, 'relay.pep'), $mine);
$worker = (int) explode(' ', (string) file_get_contents("/proc/{$pid}/task/{$pid}/children"))[0];
$through = static fn(string $to, string $more = ''): string => "http://{$address}/?url=" . rawurlencode($to) . $more;
$slow = "https://localhost:{$ports['tls slow']}/large/6";
$sixty = str_repeat('0123456789', 6);
$files = static fn(): int => count(scandir("/proc/{$worker}/fd"));
$before = $files();
// The other side needs 300 ms each time. One worker, and everybody waits at the same time.
$results = together([...array_fill(0, 30, $through($slow)), "http://{$address}/quick"]);
same('thirty at the same time', array_fill(0, 30, [200, $sixty]), array_map(static fn(array $one): array => array_slice($one, 0, 2), array_slice($results, 0, 30)));
same('they wait together', true, max(array_column($results, 2)) < 3000 ?: max(array_column($results, 2)));
// Against the quickest of the thirty, and not against a number of milliseconds, which a busy machine does not keep.
$quickest = min(array_column(array_slice($results, 0, 30), 2));
same('somebody else need not wait', [true, 'quick'], [$results[30][2] < $quickest ?: [$results[30][2], $quickest], $results[30][1]]);
$results = together([
    $through("{$url}/echo"), $through("http://127.0.0.1:{$nothing}/"), $through("{$url}/never", '&seconds=1'), $through("https://localhost:{$ports['silent']}/", '&seconds=1'),
    $through("https://localhost:{$ports['chain ended']}/"), $through("{$url}/answer/" . array_search('half a body', $names, true)), $through("{$url}/large/300000"), "http://{$address}/mistake",
    $through("http://127.0.0.1:{$nothing}/", '&retries=1'), "http://{$address}/quick",
]);
same('all kinds of ends', [200, 502, 502, 502, 502, 502, 200, 500, 502, 200], array_column($results, 0));
same('what they say', [
    "Connection: Nothing listens at 127.0.0.1 on port {$nothing}.", 'Time: There was no complete answer within 1 seconds.', 'Time: There was no complete answer within 1 seconds.', $chains['ended'][1],
    'Answer: The connection ended before the answer was complete.',
], array_column(array_slice($results, 1, 5), 1));
same('time in a server', true, $results[2][2] < 3500 ?: $results[2][2]);
same('a pause in a server', true, $results[8][2] >= 900 && $results[8][2] < 4000 ?: $results[8][2]);
same('three megabytes through a server', md5(str_repeat('0123456789', 300_000)), md5($results[6][1]));
for ($i = 0; $i < 10; $i++) {
    together([...array_fill(0, 20, $through("https://localhost:{$ports['chain one between']}/large/5")), ...array_fill(0, 5, $through("https://localhost:{$ports['chain ended']}/")), ...array_fill(0, 5, $through("https://localhost:{$ports['way a wrong end']}/")), ...array_fill(0, 5, "http://{$address}/mistake")]);
}
same('no file stays open', $before, $files());
same('the worker is the same', $worker, (int) explode(' ', (string) file_get_contents("/proc/{$pid}/task/{$pid}/children"))[0]);
// It ends while a call is on its way, and not before that has its answer.
$socket = stream_socket_client("tcp://{$address}");
fwrite($socket, "GET /?url=" . rawurlencode($slow) . " HTTP/1.1\r\nHost: x\r\n\r\n");
usleep(100_000);
proc_terminate($process);
same('a call before the end', true, str_ends_with((string) stream_get_contents($socket), $sixty));
proc_close($process);

// The same calls with every copy made, and with freed memory full of junk.
$few = [];
foreach (['the plainest', 'a query', 'headers', 'a form', 'a user'] as $name) {
    $few[] = [$requests[$name][0], '200 ' . $requests[$name][1]];
}
$few[] = [$sent(['form' => ['a' => 'b'], 'uploads' => [$upload, $upload]]), "200 POST /a HTTP/1.1\r\n{$host}{$agent}Content-Length: "];
foreach ($cases as $name => $case) {
    if (str_starts_with($name, 'to ') || str_starts_with($name, 'POST') || $name === 'in circles' || $name === 'nothing listens') {
        $few[] = $case;
    }
}
foreach (['chunks', 'go on first', 'two lengths', 'large chunks'] as $name) {
    $few[] = [['url' => "{$url}/answer/" . array_search($name, $names, true), 'limit' => 1000], $answers[$name][1]];
}
foreach (['two between', 'others in any order', 'RSA with SHA-512', 'ended', 'another host', 'too many between', 'names that are not allowed', 'signed by itself'] as $name) {
    $few[] = [$calls = ['url' => 'https://' . ($chains[$name][2] ?? 'localhost') . ":{$ports["chain {$name}"]}/large/6", 'trust' => $trust], $chains[$name][1] === 'yes' ? "200 {$sixty}" : $chains[$name][1]];
}
foreach (['again', 'again with a cookie', 'new keys for both', 'small records', 'wants a certificate', 'a wrong end'] as $how) {
    $few[] = [$secure("way {$how}"), $ways[$how][0] === 'yes' ? "200 {$sixty}" : $ways[$how][0]];
}
$compiler = new Compiler((string) file_get_contents(__DIR__ . '/client.pep'), 'client.pep');
foreach (['copy all' => [0, true], 'junk' => [1, false], 'junk and reuse' => [2, false], 'junk, copy all' => [2, true]] as $mode => [$checking, $copyAll]) {
    $file = "{$directory}/checking";
    file_put_contents($file, $compiler->with($checking, $copyAll)->compile());
    chmod($file, 0o700);
    $input = tmpfile();
    fwrite($input, implode("\n", array_map(static fn(array $one): string => json_encode($one[0], JSON_UNESCAPED_SLASHES), $few)) . "\n");
    rewind($input);
    $process = proc_open([$file], [$input, ['pipe', 'w'], ['file', "{$directory}/left", 'w']], $pipes);
    $lines = explode("\n", trim((string) stream_get_contents($pipes[1])));
    proc_close($process);
    foreach ($few as $i => [, $expected]) {
        $result = json_decode($lines[$i] ?? '{"reason":"nothing","problem":""}', true);
        $result['body'] = base64_decode($result['body'] ?? '');
        $got = shown($result);
        if (str_contains($expected, ' HTTP/1.1')) {
            $expected = str_starts_with($expected, '200 ') ? $expected : "200 {$expected}";
            $got = substr($got, 0, strlen($expected));
        }
        same("{$mode}: {$i}", $expected, $got);
    }
    // Owned memory that nobody gave back.
    $left = explode(' ', (string) file_get_contents("{$directory}/left"))[0];
    same("{$mode}: nothing is left", '0', $checking === 0 ? '0' : $left);
}

// The guide, against a server that knows its examples.
preg_match_all('/```pep client\n(.*?)```/s', (string) file_get_contents(__DIR__ . '/../docs/guide.md'), $examples);
same('the guide has examples', 2, count($examples[1]));
$service = stream_socket_server('tcp://127.0.0.1:0');
$servicePort = (int) substr((string) strrchr((string) stream_socket_get_name($service, false), ':'), 1);
$servers['service'] = [$service, static function ($socket): void {
    $text = request($socket);
    $line = strstr($text, "\r\n", true);
    [$status, $headers, $body] = match ($line) {
        'GET /users/5 HTTP/1.1' => ['200 OK', '', '{"id":5,"name":"Dau"}'],
        'GET /users/7 HTTP/1.1' => ['404 Not Found', '', 'no such user'],
        'POST /users HTTP/1.1' => str_ends_with($text, "\r\n\r\n{\"id\":6,\"name\":\"Bang\"}") && str_contains($text, 'application/json') ? ['201 Created', "Location: /users/6\r\n", ''] : ['400 Bad', '', $text],
        'GET /search?text=red%20crab&page=2 HTTP/1.1' => str_contains($text, "\r\nAuthorization: Bearer secret\r\n") && str_contains($text, "\r\nAccept: application/json\r\n") ? ['200 OK', '', '[2]'] : ['400 Bad', '', $text],
        'GET /rates?base=USD HTTP/1.1' => ['200 OK', "Content-Type: application/json\r\nX-Rates: 1\r\n", '{"base":"USD","rates":{"EUR":0.9,"VND":25000}}'],
        'GET /rates?base=XXX HTTP/1.1' => ['422 No', "Content-Type: text/plain\r\n", 'no such currency'],
        default => ['500 Oh', '', $line],
    };
    fwrite($socket, "HTTP/1.1 {$status}\r\n{$headers}Content-Length: " . strlen($body) . "\r\n\r\n{$body}");
}];
$plainService = $servers['service'][1];
$securePort = serve('secure service', static function ($socket) use ($right, $leaf, $plainService): void {
    stream_context_set_option($socket, ['ssl' => ['local_cert' => $right, 'local_pk' => $leaf[1]]]);
    if (@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_3_SERVER)) {
        $plainService($socket);
        fclose($socket);
    }
});
start();
foreach ($examples[1] as $i => $example) {
    preg_match_all('/\/\/ -> (.*)/', $example, $expected);
    // Over HTTPS as it is written, with a certificate for this one.
    $file = build(str_replace('https://api.example.com', "http://127.0.0.1:{$servicePort}", $example), "guide{$i}.pep");
    same("the guide {$i}", implode("\n", array_map(trim(...), $expected[1])) . "\n", (string) shell_exec("{$file} 2>&1"));
}

// The example, over HTTPS.
$port = free_port();
$example = build((string) file_get_contents(__DIR__ . '/../examples/prices.pep'), 'prices.pep');
[$process] = run_server($example, $port, ['ADDRESS' => "127.0.0.1:{$port}", 'SERVICE' => "https://localhost:{$securePort}", 'TRUST' => $trust, 'TOKEN' => 'x']);
$ask = static fn(string $path): array => array_slice(together(["http://127.0.0.1:{$port}{$path}"])[0], 0, 2);
same('example: prices', [200, '[{"name":"crab","price":18.0},{"name":"squid","price":6.75}]'], $ask('/prices?currency=EUR'));
same('example: no such currency', [404, 'there is no rate for ABC'], $ask('/prices?currency=ABC'));
same('example: passed on', [200, '{"base":"USD","rates":{"EUR":0.9,"VND":25000}}'], $ask('/rates?base=USD'));
same('example: passed on with its status', [422, 'no such currency'], $ask('/rates?base=XXX'));
proc_terminate($process);
proc_close($process);
[$process] = run_server($example, $port, ['ADDRESS' => "127.0.0.1:{$port}", 'SERVICE' => "https://localhost:{$securePort}"]);
same('example: a service that nobody trusts', [502, 'the rates are not there, try again later'], $ask('/prices?currency=EUR'));
proc_terminate($process);
proc_close($process);
