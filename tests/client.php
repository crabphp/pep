<?php

declare(strict_types=1);

// The HTTP client against servers that are right, wrong and out to do harm: php tests/client.php [seed] [open]
// All of them run here, with certificates made here. For the servers of others see online.php.

use Pep\Compiler;

require __DIR__ . '/../src/autoload.php';
require __DIR__ . '/ports.php';
require __DIR__ . '/authority.php';
require __DIR__ . '/tls-server.php';
ini_set('memory_limit', '1G');

$seed = (int) ($argv[1] ?? random_int(1, 1_000_000));
mt_srand($seed);
$checks = $failed = 0;
$directory = '/dev/shm/peptest-https-' . bin2hex(random_bytes(6));
mkdir($directory, 0o700);
$parent = getmypid();
$children = [];
register_shutdown_function(static function () use ($directory, $parent): void {
    global $children;
    if (getmypid() !== $parent) {
        return;
    }
    foreach ($children as $child) {
        posix_kill($child, SIGTERM);
        pcntl_waitpid($child, $status);
    }
    exec('rm -rf ' . escapeshellarg($directory));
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

/** Compiles a program into the folder of this run. */
function build(string $source, string $file): string
{
    global $directory;
    $program = (new Compiler($source, $file))->compile();
    if (is_array($program)) {
        exit("{$file}:{$program[0]->position->line}: {$program[0]->getMessage()}\n");
    }
    file_put_contents("{$directory}/{$file}.program", $program);
    chmod("{$directory}/{$file}.program", 0o700);

    return "{$directory}/{$file}.program";
}

/** @var array<string, array{resource, Closure}> $servers A listener and what it does with each connection. */
$servers = [];
/** @var array<string, int> $ports */
$ports = [];

/** @param Closure(resource): void $talk */
function serve(string $name, Closure $talk, string $address = '127.0.0.1'): int
{
    global $servers, $ports;
    // Many that are never taken must not be in each other's way.
    $listener = stream_socket_server("tcp://{$address}:0", $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN) ?: throw new RuntimeException($message);
    $servers[$name] = [$listener, $talk];

    return $ports[$name] = (int) substr((string) strrchr((string) stream_socket_get_name($listener, false), ':'), 1);
}

/** One process that waits for all of them, and one more for each connection. */
function start(): void
{
    global $servers, $children, $directory;
    $child = pcntl_fork();
    if ($child !== 0) {
        $children[] = $child;
        foreach ($servers as [$listener]) {
            fclose($listener);
        }
        $servers = [];

        return;
    }
    // A client that leaves is what these servers are for, and nothing to tell.
    error_reporting(0);
    pcntl_signal(SIGCHLD, SIG_IGN);
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static fn() => posix_kill(getmypid(), SIGKILL));
    while (true) {
        $read = array_map(static fn(array $one) => $one[0], $servers);
        $write = $except = null;
        if ((int) @stream_select($read, $write, $except, 10) < 1) {
            continue;
        }
        foreach ($read as $name => $listener) {
            $socket = @stream_socket_accept($listener, 0);
            if ($socket === false) {
                continue;
            }
            if (pcntl_fork() !== 0) {
                fclose($socket);
                continue;
            }
            // Nothing that is left over may stay for ever.
            pcntl_signal(SIGTERM, SIG_DFL);
            pcntl_alarm(20);
            stream_set_timeout($socket, 10);
            try {
                $servers[$name][1]($socket);
            } catch (Throwable $problem) {
                file_put_contents("{$directory}/problems", "{$name}: {$problem->getMessage()}\n", FILE_APPEND);
            }
            // Without the end that PHP would make by itself: what is open is closed by Linux.
            posix_kill(getmypid(), SIGKILL);
        }
    }
}

/** @param resource $socket */
function request($socket): string
{
    $text = '';
    while (!str_contains($text, "\r\n\r\n")) {
        $more = fread($socket, 65536);
        if ($more === '' || $more === false) {
            return $text;
        }
        $text .= $more;
    }
    $length = preg_match('/\r\nContent-Length: (\d+)/', $text, $found) === 1 ? (int) $found[1] : 0;
    while (strlen($text) < strpos($text, "\r\n\r\n") + 4 + $length) {
        $more = fread($socket, 65536);
        if ($more === '' || $more === false) {
            break;
        }
        $text .= $more;
    }

    return $text;
}

/** Sends pieces as they are, and numbers as milliseconds to wait. @param resource $socket @param list<string|int> $pieces */
function send($socket, array $pieces): void
{
    foreach ($pieces as $piece) {
        is_int($piece) ? usleep($piece * 1000) : @fwrite($socket, $piece);
    }
}

/** @param list<array<string, mixed>> $calls @return list<array<string, mixed>> */
function call(string $program, array $calls): array
{
    return told(ask($program, $calls));
}

/** Starts the program with these calls. @param list<array<string, mixed>> $calls @return array{int, resource, resource, resource} */
function ask(string $program, array $calls): array
{
    $input = tmpfile();
    fwrite($input, implode("\n", array_map(static fn(array $call): string => json_encode($call, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $calls)) . "\n");
    rewind($input);
    $output = tmpfile();
    $errors = tmpfile();

    return [count($calls), proc_open([$program], [0 => $input, 1 => $output, 2 => $errors], $pipes), $output, $errors];
}

/** Waits for its answers. @param array{int, resource, resource, resource} $asked @return list<array<string, mixed>> */
function told(array $asked): array
{
    [$count, $process, $output, $errors] = $asked;
    $status = proc_close($process);
    rewind($output);
    rewind($errors);
    $results = array_map(static function (string $line): array {
        $result = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        $result['body'] = (string) base64_decode($result['body']);

        return $result;
    }, array_filter(explode("\n", (string) stream_get_contents($output))));
    same('the program ends well', [$count, '', 0], [count($results), stream_get_contents($errors), $status]);

    return $results + array_fill(0, $count, ['reason' => 'nothing', 'problem' => '', 'status' => 0, 'type' => '', 'headers' => [], 'body' => '', 'milliseconds' => 0, 'tries' => -1]);
}

/** What came of a call in one line. */
function shown(array $result): string
{
    return $result['reason'] === '' ? "{$result['status']} " . $result['body'] : "{$result['reason']}: {$result['problem']}";
}

// With `open`, all of this through http.open and http.read, which have to give the same.
$isOpen = in_array('open', $argv, true);
$program = build(str_replace('http.send(call) catch', $isOpen ? 'opened(call) catch' : 'http.send(call) catch', (string) file_get_contents(__DIR__ . '/client.pep')) . ($isOpen ? <<<'PEP'

    // In pieces, with the limits that http.send has for all of it.
    fn opened(call: http.Call): http.Response fails http.Failed {
        let start = time.milliseconds()
        let answer = http.open(call)?
        defer { http.close(answer) }
        let mut body = ""
        while true {
            let piece = http.read(answer) catch {
                http.Failed { reason, problem, tries } -> {
                    if reason == http.Reason.Time && problem == "Nothing more of the answer came for {call.seconds} seconds." { fail http.Failed { reason, problem: "There was no complete answer within {call.seconds} seconds.", tries } }
                    fail http.Failed { reason, problem, tries }
                }
            }
            body += piece ?? break
            if body.len > call.limit { fail http.Failed { reason: http.Reason.Size, problem: "The answer has more than {call.limit} bytes. If that is right, give the call a larger `limit`.", tries: answer.tries } }
            if time.milliseconds() - start >= call.seconds * 1000 { fail http.Failed { reason: http.Reason.Time, problem: "There was no complete answer within {call.seconds} seconds.", tries: answer.tries } }
        }
        if http.read(answer)? != none { fail http.Failed { reason: http.Reason.Answer, problem: "more after the end" } }
        http.Response { ...answer, body }
    }
    PEP : ''), 'client.pep');

// Plain HTTP: what the request looks like, and answers of all forms.

/** @var array<string, array{list<string|int>, string}> $answers What the server sends, and what the client makes of it. */
$answers = [
    'length' => [["HTTP/1.1 200 OK\r\nContent-Length: 5\r\nContent-Type: text/plain\r\n\r\nhello and more"], '200 hello'],
    'in pieces' => [["HTTP/1.1 20", 20, "0 OK\r", 20, "\nContent-Le", 20, "ngth: 5\r\n\r", 20, "\nhe", 20, 'llo'], '200 hello'],
    'without a reason' => [["HTTP/1.1 404\r\nContent-Length: 0\r\n\r\n"], '404 '],
    'an empty reason' => [["HTTP/1.1 404 \r\nContent-Length: 0\r\n\r\n"], '404 '],
    'until the end' => [["HTTP/1.0 200 OK\r\n\r\nall ", 20, 'of it'], '200 all of it'],
    'nothing until the end' => [["HTTP/1.1 200 OK\r\n\r\n"], '200 '],
    'chunks' => [["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n5\r\nhello\r\n1;a=b\r\n \r\nA\r\n0123456789\r\n0\r\nA: b\r\n\r\n"], '200 hello 0123456789'],
    'chunks in pieces' => [["HTTP/1.1 200 OK\r\nTransfer-Encoding: CHUNKED\r\n\r\n", 20, '5', 20, "\r\nhel", 20, "lo\r", 20, "\n0\r\n", 20, "\r\n"], '200 hello'],
    'go on first' => [["HTTP/1.1 100 Continue\r\n\r\nHTTP/1.1 103 Early Hints\r\nLink: x\r\n\r\n", 20, "HTTP/1.1 201 Created\r\nContent-Length: 2\r\n\r\nok"], '201 ok'],
    'no body with 204' => [["HTTP/1.1 204 No Content\r\n\r\nwhat"], '204 '],
    'no body with 304' => [["HTTP/1.1 304 Not Modified\r\nContent-Length: 9\r\n\r\n"], '304 '],
    'the same length twice' => [["HTTP/1.1 200 OK\r\nContent-Length: 2\r\ncontent-length: 2\r\n\r\nok"], '200 ok'],
    'any bytes' => [["HTTP/1.1 200 OK\r\nContent-Length: 4\r\n\r\n\0\xff\r\n"], "200 \0\xff\r\n"],
    // What is wrong.
    'nothing' => [[], 'Connection: The server closed the connection without an answer.'],
    'half a head' => [["HTTP/1.1 200 OK\r\nA: b\r\n"], 'Answer: The connection ended before the answer was complete.'],
    'half a body' => [["HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nhell"], 'Answer: The connection ended before the answer was complete.'],
    'half of the chunks' => [["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n5\r\nhello\r\n"], 'Answer: The connection ended before the answer was complete.'],
    'no HTTP' => [["SSH-2.0-OpenSSH_9.9\r\n"], 'Answer: The answer of the server is not HTTP.'],
    'HTTP/2' => [["HTTP/2 200 OK\r\n\r\n"], 'Answer: The answer of the server is not HTTP.'],
    'a status that is none' => [["HTTP/1.1 20 OK\r\n\r\n"], 'Answer: The answer of the server is not HTTP.'],
    'a status of 999' => [["HTTP/1.1 999 OK\r\n\r\n"], 'Answer: The answer of the server is not HTTP.'],
    'a line that ends wrong' => [["HTTP/1.1 200 OK\nContent-Length: 0\n\n"], 'Answer: The answer of the server is not HTTP.'],
    'a zero in a header' => [["HTTP/1.1 200 OK\r\nA: b\0c\r\n\r\n"], 'Answer: The answer of the server is not HTTP.'],
    'a header without a name' => [["HTTP/1.1 200 OK\r\n: b\r\n\r\n"], 'Answer: The answer of the server is not HTTP.'],
    'a header over two lines' => [["HTTP/1.1 200 OK\r\nA: b\r\n c\r\n\r\n"], 'Answer: The answer of the server is not HTTP.'],
    'two lengths' => [["HTTP/1.1 200 OK\r\nContent-Length: 2\r\nContent-Length: 3\r\n\r\nabc"], 'Answer: The answer says in more than one way how long it is.'],
    'a length and chunks' => [["HTTP/1.1 200 OK\r\nContent-Length: 2\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n"], 'Answer: The answer says in more than one way how long it is.'],
    'a length below zero' => [["HTTP/1.1 200 OK\r\nContent-Length: -2\r\n\r\n"], 'Answer: The answer says in more than one way how long it is.'],
    'another encoding' => [["HTTP/1.1 200 OK\r\nTransfer-Encoding: gzip, chunked\r\n\r\n"], 'Answer: The answer says in more than one way how long it is.'],
    'chunks that are wrong' => [["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n5\r\nhello5\r\n"], 'Answer: The body of the answer is in chunks that are not right.'],
    'a chunk without a size' => [["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\nx\r\n"], 'Answer: The body of the answer is in chunks that are not right.'],
    'a chunk of a huge size' => [["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n7fffffffffffffff\r\n"], 'Answer: The body of the answer is in chunks that are not right.'],
    'another protocol' => [["HTTP/1.1 101 Switching Protocols\r\n\r\n"], 'Answer: The server wants to speak something else than HTTP.'],
    'headers without end' => [["HTTP/1.1 200 OK\r\n", ...array_fill(0, 200, 'A: ' . str_repeat('b', 1000) . "\r\n")], 'Size: The headers of the answer have more than 64 KB.'],
    'go on without end' => [array_fill(0, 4000, "HTTP/1.1 100 Continue\r\n\r\n"), 'Answer: The server sent more than 64 KB before its answer.'],
    // More than 1000 bytes, which is the limit of these calls.
    'a large length' => [["HTTP/1.1 200 OK\r\nContent-Length: 1001\r\n\r\n"], 'Size: The answer has more than 1000 bytes. If that is right, give the call a larger `limit`.'],
    'large chunks' => [["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n3e8\r\n" . str_repeat('x', 1000) . "\r\n1\r\nx\r\n0\r\n\r\n"], 'Size: The answer has more than 1000 bytes. If that is right, give the call a larger `limit`.'],
    'large until the end' => [["HTTP/1.1 200 OK\r\n\r\n" . str_repeat('x', 1001)], 'Size: The answer has more than 1000 bytes. If that is right, give the call a larger `limit`.'],
    'just not too large' => [["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n3e8\r\n" . str_repeat('x', 1000) . "\r\n0\r\n\r\n"], '200 ' . str_repeat('x', 1000)],
];
$names = array_keys($answers);
// Right answers at random, which PHP reads as well.
$random = [];
for ($i = 0; $i < 60; $i++) {
    $body = $i % 10 === 9 ? random_bytes(mt_rand(100_000, 3_000_000)) : substr(random_bytes(3000), 0, mt_rand(0, 3000));
    $status = [200, 201, 400, 404, 500][mt_rand(0, 4)];
    $head = "HTTP/1.1 {$status} " . ['OK', '', 'Some Thing'][mt_rand(0, 2)] . "\r\n";
    $headers = [];
    for ($j = mt_rand(0, 5); $j > 0; $j--) {
        $headers[] = 'X-' . bin2hex(random_bytes(3)) . ':' . str_repeat(' ', mt_rand(0, 2)) . trim(substr(base64_encode(random_bytes(30)), 0, mt_rand(1, 40))) . str_repeat(' ', mt_rand(0, 1));
    }
    $way = mt_rand(0, 2);
    if ($way === 0) {
        $headers[] = 'Content-Length: ' . strlen($body);
    } elseif ($way === 1) {
        $headers[] = 'Transfer-Encoding: chunked';
    }
    $headers[] = 'Connection: close';
    shuffle($headers);
    $sent = $body;
    if ($way === 1) {
        $sent = '';
        for ($at = 0; $at < strlen($body); $at += $size) {
            $size = min(strlen($body) - $at, mt_rand(1, $i % 10 === 9 ? 100_000 : 500));
            $sent .= dechex($size) . "\r\n" . substr($body, $at, $size) . "\r\n";
        }
        $sent .= "0\r\n\r\n";
    }
    $bytes = $head . implode("\r\n", $headers) . "\r\n\r\n" . $sent;
    $random[] = strlen($bytes) > 20_000 || mt_rand(0, 1) ? [$bytes] : array_merge(...array_map(static fn(string $piece): array => [$piece, 1], str_split($bytes, mt_rand(50, 4000))));
}
$plain = static function ($socket) use ($answers, $names, $random): void {
    $text = request($socket);
    [, $path] = explode(' ', $text);
    [, $kind, $number] = explode('/', $path . '//');
    if ($kind === 'to' && !str_contains($path, '?')) {
        $kind = 'echo';
    }
    $say = static fn(int $status, string $headers, string $body = ''): array => ["HTTP/1.1 {$status} x\r\nContent-Length: " . strlen($body) . "\r\n{$headers}\r\n{$body}"];
    send($socket, match ($kind) {
        'answer' => $answers[$names[(int) $number]][0],
        'random' => $random[(int) $number],
        'slow' => $say(200, '', 'x') + [1 => 0],
        'never' => [15_000],
        'drops' => ["HTTP/1.1 200 OK\r\nContent-Length: 100\r\n\r\n", ...array_merge(...array_fill(0, 100, ['x', 200]))],
        'status' => $say((int) $number, "Location: /echo\r\n"),
        'to' => $say((int) $number, 'Location: ' . rawurldecode(explode('?', $path)[1]) . "\r\n", 'moved'),
        'circle' => $say(302, "Location: /circle\r\n"),
        'large' => $say(200, '', str_repeat('0123456789', (int) $number)),
        default => $say(200, "X-A: 1\r\nx-a:\t2\t\r\nKeep-Alive: x\r\nContent-Type: text/plain;\tcharset=x\r\nDate: Fri, 25 Dec 2026 05:06:07 GMT\r\n", $text),
    });
    if ($kind === 'refuses') {
        return;
    }
    fclose($socket);
};
$port = serve('plain', $plain);
$other = serve('other', $plain);
// Answers before it has read the body, and closes.
$early = serve('early', static function ($socket): void {
    fread($socket, 1000);
    send($socket, ["HTTP/1.1 413 Too Large\r\nContent-Length: 2\r\n\r\nno", 300]);
});
$reset = serve('reset', static function ($socket): void {
    request($socket);
    socket_set_option(socket_import_stream($socket), SOL_SOCKET, SO_LINGER, ['l_onoff' => 1, 'l_linger' => 0]);
});
$six = @stream_socket_server('tcp://[::1]:0') !== false ? serve('six', $plain, '[::1]') : null;
/** Fails twice with a 503 and once without a word, and then works. */
$counter = "{$directory}/counter";
$again = serve('again', static function ($socket) use ($counter): void {
    request($socket);
    file_put_contents($counter, 'x', FILE_APPEND);
    $count = strlen((string) file_get_contents($counter));
    if ($count !== 2) {
        send($socket, [$count < 4 ? "HTTP/1.1 503 x\r\nContent-Length: 4\r\n\r\nbusy" : "HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nthere"]);
    }
});

// Certificates
$authority = new Authority($directory);
$ca = ['basicConstraints=critical,CA:true', 'keyUsage=critical,keyCertSign,cRLSign', 'subjectKeyIdentifier=hash'];
$forHost = ['subjectAltName=DNS:localhost,DNS:*.web.localhost,IP:127.0.0.1', 'keyUsage=critical,digitalSignature', 'extendedKeyUsage=serverAuth', 'basicConstraints=critical,CA:false'];
$root = $authority->make('/O=Pep Tests/CN=Test Root', null, $ca);
$rootRsa = $authority->make('/CN=RSA Root', null, $ca, 'rsa4096', ['-sha512']);
$root384 = $authority->make('/CN=P-384 Root', null, $ca, 'ec384', ['-sha384']);
$rootOld = $authority->old('/CN=Old Root');
$rootEnded = $authority->make('/CN=Ended Root', null, $ca, 'ec256', [], '20000101000000Z', '20200101000000Z');
$rootShort = $authority->make('/CN=Short Root', null, ['basicConstraints=critical,CA:true,pathlen:0', 'keyUsage=critical,keyCertSign']);
$rootUnknown = $authority->make('/CN=Unknown Root', null, $ca);
$trust = $authority->chain($root, $rootRsa, $root384, $rootOld, $rootEnded, $rootShort);
$middle = $authority->make('/CN=Middle', $root, $ca);
$middleRsa = $authority->make('/CN=RSA Middle', $rootRsa, $ca, 'rsa2048', ['-sha384']);
$middle384 = $authority->make('/CN=P-384 Middle', $root384, $ca, 'ec384', ['-sha384']);
$second = $authority->make('/CN=Second', $middle, $ca, 'rsa3072');
$leaf = $authority->make('/CN=leaf', $middle, $forHost);
$with = static fn(string $rule): array => [$rule, ...array_filter($forHost, static fn(string $other): bool => strstr($rule, '=', true) !== strstr($other, '=', true))];
$pss = static fn(string $hash, string|int $salt = 'digest'): array => ["-{$hash}", '-sigopt', 'rsa_padding_mode:pss', '-sigopt', "rsa_pss_saltlen:{$salt}"];
$names1 = 'nameConstraints=critical,';
$under = static function (string $rules, string $subject = '/CN=leaf', ?array $leafRules = null) use ($authority, $root, $ca, $forHost, $names1): array {
    $signer = $authority->make('/CN=Limited', $root, [...$ca, $names1 . $rules]);
    $own = $authority->make($subject, $signer, $leafRules ?? $forHost);

    return [$own, $signer];
};
$signedBy = static function (array $rules, string $kind = 'ec256', array $more = [], string $from = '20200101000000Z', string $until = '20990101000000Z') use ($authority, $root, $forHost): array {
    $signer = $authority->make('/CN=Signer', $root, $rules, $kind, $more, $from, $until);

    return [$authority->make('/CN=leaf', $signer, $forHost), $signer];
};
$notTrusted = static fn(string $why, string $host = 'localhost'): string => "Certificate: The certificate of {$host} is not trusted: {$why}";
$unknown = static fn(string $who): string => $notTrusted("it is signed by `{$who}`, which this machine does not know, or the server did not send all the certificates in between.");
$own = $authority->make('/CN=own', null, $forHost);
$file = "{$directory}/nothing.pem";
file_put_contents($file, "-----BEGIN CERTIFICATE-----\nnothing\n-----END CERTIFICATE-----\n");

/** @var array<string, array{0: list<array{string, string}>, 1: string, 2?: string, 3?: array<string, mixed>}> $chains What the server shows, what comes of it, the host and more about the call. */
$chains = [
    'one between' => [[$leaf, $middle], 'yes'],
    'none between' => [[$authority->make('/CN=leaf', $root, $forHost)], 'yes'],
    'two between' => [[$authority->make('/CN=leaf', $second, $forHost), $second, $middle], 'yes'],
    'RSA with SHA-256' => [[$authority->make('/CN=leaf', $middleRsa, $forHost, 'rsa2048', ['-sha256']), $middleRsa], 'yes'],
    'RSA with SHA-384' => [[$authority->make('/CN=leaf', $middleRsa, $forHost, 'rsa3072', ['-sha384']), $middleRsa], 'yes'],
    'RSA with SHA-512' => [[$authority->make('/CN=leaf', $middleRsa, $forHost, 'rsa4096', ['-sha512']), $middleRsa], 'yes'],
    'PSS with SHA-256' => [[$authority->make('/CN=leaf', $middleRsa, $forHost, 'ec256', $pss('sha256')), $middleRsa], 'yes'],
    'PSS with SHA-384' => [[$authority->make('/CN=leaf', $middleRsa, $forHost, 'rsa2048', $pss('sha384')), $middleRsa], 'yes'],
    'PSS with SHA-512' => [[$authority->make('/CN=leaf', $middleRsa, $forHost, 'ec384', $pss('sha512')), $middleRsa], 'yes'],
    'P-384' => [[$authority->make('/CN=leaf', $middle384, $forHost, 'ec384', ['-sha384']), $middle384], 'yes'],
    'P-384 with SHA-256' => [[$authority->make('/CN=leaf', $middle384, $forHost, 'ec256', ['-sha256']), $middle384], 'yes'],
    'P-256 with SHA-512' => [[$authority->make('/CN=leaf', $middle, $forHost, 'ec256', ['-sha512']), $middle], 'yes'],
    'an old root' => [[$authority->make('/CN=leaf', $rootOld, $forHost)], 'yes'],
    'the root as well' => [[$leaf, $middle, $root], 'yes'],
    'others in any order' => [[$authority->make('/CN=leaf', $second, $forHost), $middleRsa, $middle, $rootUnknown, $second], 'yes'],
    'a wildcard' => [[$leaf, $middle], 'yes', 'A.Web.localhost'],
    'an address' => [[$leaf, $middle], 'yes', '127.0.0.1'],
    'a dot at the end' => [[$leaf, $middle], 'yes', 'localhost.'],
    'only a name in it' => [[$authority->make('/CN=leaf', $root, ['subjectAltName=DNS:localhost'])], 'yes'],
    'no subject at all' => [[$authority->make('/', $root, ['subjectAltName=critical,DNS:localhost'])], 'yes'],
    'policies' => [[$authority->make('/CN=leaf', $root, [...$forHost, 'certificatePolicies=critical,2.23.140.1.2.1'])], 'yes'],
    'one of our own' => [[$own], 'yes', 'localhost', ['trust' => $own[0]]],
    'names that are allowed' => [$under('permitted;DNS:localhost,permitted;IP:127.0.0.0/255.0.0.0'), 'yes'],
    'other names that are not' => [$under('excluded;DNS:example.com,excluded;IP:10.0.0.0/255.0.0.0'), 'yes'],
    'a company that is allowed' => [$under('permitted;dirName:company', '/O=Pep/CN=leaf', null), 'yes'],

    'ended' => [[$authority->make('/CN=leaf', $root, $forHost, from: '20200101000000Z', until: '20210203040506Z')], $notTrusted('it ended on 2021-02-03.')],
    'not yet' => [[$authority->make('/CN=leaf', $root, $forHost, from: '20600203040506Z')], $notTrusted('it counts only from 2060-02-03 on. Is the clock of this machine right?')],
    'one between has ended' => [$signedBy($ca, until: '20210203040506Z'), $notTrusted('that of `Signer` ended on 2021-02-03.')],
    'one between is not there yet' => [$signedBy($ca, from: '20600203040506Z'), $notTrusted('that of `Signer` counts only from 2060-02-03 on. Is the clock of this machine right?')],
    'the root has ended' => [[$authority->make('/CN=leaf', $rootEnded, $forHost)], $notTrusted('that of `Ended Root` ended on 2020-01-01.')],
    'another host' => [[$leaf, $middle], $notTrusted('it is for `localhost`, `*.web.localhost`.', 'other.localhost'), 'other.localhost'],
    'another address' => [[$authority->make('/CN=leaf', $root, $with('subjectAltName=DNS:localhost,IP:127.0.0.2'))], $notTrusted('it is for `localhost`.', '127.0.0.1'), '127.0.0.1'],
    'an address as a name' => [[$authority->make('/CN=leaf', $root, $with('subjectAltName=DNS:127.0.0.1'))], $notTrusted('it is for `127.0.0.1`.', '127.0.0.1'), '127.0.0.1'],
    'only the name of the owner' => [[$authority->make('/CN=localhost', $root, array_slice($forHost, 1))], $notTrusted('it is not for this name.')],
    'a wildcard for nothing' => [[$leaf, $middle], $notTrusted('it is for `localhost`, `*.web.localhost`.', 'web.localhost'), 'web.localhost'],
    'a wildcard for two' => [[$leaf, $middle], $notTrusted('it is for `localhost`, `*.web.localhost`.', 'a.b.web.localhost'), 'a.b.web.localhost'],
    'a wildcard for all' => [[$authority->make('/CN=leaf', $root, $with('subjectAltName=DNS:*.localhost'))], $notTrusted('it is for `*.localhost`.', 'a.localhost'), 'a.localhost'],
    'a wildcard in a name' => [[$authority->make('/CN=leaf', $root, $with('subjectAltName=DNS:a*.web.localhost'))], $notTrusted('it is for `a*.web.localhost`.', 'ab.web.localhost'), 'ab.web.localhost'],
    'a wildcard further on' => [[$authority->make('/CN=leaf', $root, $with('subjectAltName=DNS:a.*.localhost'))], $notTrusted('it is for `a.*.localhost`.', 'a.web.localhost'), 'a.web.localhost'],
    'signed by itself' => [[$own], $notTrusted('it is signed by itself. If it is yours, name its file with `trust`.')],
    'an unknown root' => [[$authority->make('/CN=leaf', $rootUnknown, $forHost)], $unknown('Unknown Root')],
    'an unknown root that comes along' => [[$authority->make('/CN=leaf', $rootUnknown, $forHost), $rootUnknown], $unknown('Unknown Root')],
    'none that was between' => [[$leaf], $unknown('Middle')],
    'one of two is missing' => [[$authority->make('/CN=leaf', $second, $forHost), $second], $notTrusted('it is signed by `Middle`, which this machine does not know, or the server did not send all the certificates in between.')],
    'another root with the same name' => [[$authority->make('/CN=leaf', $authority->make('/O=Pep Tests/CN=Test Root', null, $ca), $forHost)], $notTrusted('the signature of `Test Root` is wrong.')],
    'a leaf that signs others' => [[$authority->make('/CN=bad', $leaf, $forHost), $leaf, $middle], $notTrusted('it is signed by `leaf`, which may not sign others.')],
    'one without a word about it' => [$signedBy([]), $notTrusted('it is signed by `Signer`, which may not sign others.')],
    'a key that is not for it' => [$signedBy(['basicConstraints=critical,CA:true', 'keyUsage=critical,digitalSignature']), $notTrusted('it is signed by `Signer`, whose key is not for signing others.')],
    'one that is not for servers' => [$signedBy([...$ca, 'extendedKeyUsage=emailProtection']), $notTrusted('that of `Signer` is not for servers.')],
    'too many between' => [[$authority->make('/CN=leaf', $short = $authority->make('/CN=Signer', $rootShort, $ca), $forHost), $short], $notTrusted('`Short Root` may not have so many others between it and the server.')],
    'a wrong signature' => [[$authority->damaged($authority->make('/CN=leaf', $root, $forHost))], $notTrusted('the signature of `Test Root` is wrong.')],
    'a wrong signature of RSA' => [[$authority->damaged($authority->make('/CN=leaf', $rootRsa, $forHost))], $notTrusted('the signature of `RSA Root` is wrong.')],
    'a wrong signature between' => [[$leaf, $authority->damaged($middle)], $notTrusted('the signature of `Test Root` is wrong.')],
    'a small key' => [[$authority->make('/CN=leaf', $root, $forHost, 'rsa1024')], $notTrusted('it has an RSA key of 1024 bits, and less than 2048 is not safe.')],
    // 256 bytes too, but the first one is below 128.
    'a key of 2047 bits' => [[$authority->make('/CN=leaf', $root, $forHost, 'rsa2047')], $notTrusted('it has an RSA key of less than 2048 bits, which is not safe.')],
    'a small key between' => [$signedBy($ca, 'rsa1024'), $notTrusted('that of `Signer` has an RSA key of 1024 bits, and less than 2048 is not safe.')],
    'SHA-1' => [[$authority->make('/CN=leaf', $rootRsa, $forHost, more: ['-sha1'])], $notTrusted('it is signed with SHA-1 or MD5, which is not safe.')],
    'SHA-224' => [[$authority->make('/CN=leaf', $rootRsa, $forHost, more: ['-sha224'])], $notTrusted('it is signed in a way that Pep does not know.')],
    'PSS with too little salt' => [[$authority->make('/CN=leaf', $rootRsa, $forHost, more: $pss('sha256', 20))], $notTrusted('it is signed in a way that Pep does not know.')],
    'a key of P-521 between' => [$signedBy($ca, 'ec521'), $notTrusted('that of `Signer` has a key of a kind that Pep does not know.')],
    'for clients only' => [[$authority->make('/CN=leaf', $root, $with('extendedKeyUsage=clientAuth'))], $notTrusted('it is not for servers.')],
    'a key that is not for signing' => [[$authority->make('/CN=leaf', $root, $with('keyUsage=critical,keyEncipherment'))], $notTrusted('its key is not for signing, as TLS does it.')],
    'a rule that nobody knows' => [[$authority->make('/CN=leaf', $root, [...$forHost, '1.2.3.4=critical,DER:0500'])], $notTrusted('it has a rule that Pep does not know, and that says it must not be ignored.')],
    'a rule that nobody needs' => [[$authority->make('/CN=leaf', $root, [...$forHost, '1.2.3.4=DER:0500'])], 'yes'],
    'such a rule between' => [$signedBy([...$ca, 'policyConstraints=critical,requireExplicitPolicy:0']), $notTrusted('that of `Signer` has a rule that Pep does not know, and that says it must not be ignored.')],
    'names that are not allowed' => [$under('permitted;DNS:example.com'), $notTrusted('`Limited` may not sign for this name, or has rules about names that Pep does not know.')],
    'names that are forbidden' => [$under('excluded;DNS:localhost'), $notTrusted('`Limited` may not sign for this name, or has rules about names that Pep does not know.')],
    'one of the names is forbidden' => [$under('excluded;DNS:web.localhost'), $notTrusted('`Limited` may not sign for this name, or has rules about names that Pep does not know.')],
    'an address that is forbidden' => [$under('excluded;IP:127.0.0.0/255.0.0.0'), $notTrusted('`Limited` may not sign for this name, or has rules about names that Pep does not know.')],
    'a company that is not allowed' => [$under('permitted;dirName:company', '/O=Other/CN=leaf'), $notTrusted('`Limited` may not sign for this name, or has rules about names that Pep does not know.')],
    'a company that is forbidden' => [$under('excluded;dirName:company', '/O=Other/CN=leaf'), $notTrusted('`Limited` may not sign for this name, or has rules about names that Pep does not know.')],
    'the others first' => [[$middle, $leaf], 'server'],
    'no root in the file' => [[$leaf, $middle], "Call: There is no certificate in the file `{$file}` that `trust` names.", 'localhost', ['trust' => $file]],
    'no such file' => [[$leaf, $middle], 'Call: There is no certificate in the file `/nowhere` that `trust` names.', 'localhost', ['trust' => '/nowhere']],
    'only what the machine trusts' => [[$leaf, $middle], $unknown('Test Root'), 'localhost', ['trust' => '']],
];
$tls = static fn(string $file, string $key, array $options = []): Closure => static function ($socket) use ($file, $key, $options, $plain): void {
    stream_context_set_option($socket, ['ssl' => ['local_cert' => $file, 'local_pk' => $key, 'verify_peer' => false, 'alpn_protocols' => 'http/1.1', 'ciphers' => 'DEFAULT@SECLEVEL=0', 'security_level' => 0, ...$options]]);
    if (@stream_socket_enable_crypto($socket, true, $options['crypto_method'] ?? STREAM_CRYPTO_METHOD_TLSv1_3_SERVER)) {
        $plain($socket);
    }
};
$index = 0;
foreach ($chains as $name => [$certificates]) {
    $file = "{$directory}/shown" . $index++;
    file_put_contents($file, implode('', array_map(static fn(array $one): string => (string) file_get_contents($one[0]), $certificates)));
    // The key of the first, or, when that is the wrong one, of the server itself.
    serve("chain {$name}", $tls($file, $name === 'the others first' ? $leaf[1] : $certificates[0][1]));
}
$right = $authority->chain($leaf, $middle);
serve('1.2', $tls($right, $leaf[1], ['crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_SERVER]));
serve('ed25519', $tls(...$authority->make('/CN=leaf', $root, $forHost, 'ed25519')));
serve('both', $tls($right, $leaf[1], ['crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER]));

// A server that breaks the rules of TLS in one way after the other.
$answer = "HTTP/1.1 200 OK\r\nContent-Length: 60\r\n\r\n" . str_repeat('0123456789', 6);
$untilEnd = "HTTP/1.1 200 OK\r\n\r\n" . str_repeat('0123456789', 6);
$broken = 'Connection: The server broke the rules of TLS.';
$damaged = 'Connection: The server sent something that was damaged on its way.';
$proof = 'Connection: The server could not prove that the certificate is its own.';
$ways = [
    'as it should be' => ['yes'], 'small records' => ['yes'], 'one record' => ['yes'], 'filling and nothing' => ['yes'], 'wants a certificate' => ['yes'],
    'new keys' => ['yes'], 'new keys for both' => ['yes'], 'again' => ['yes'], 'again with a cookie' => ['yes'],
    'no goodbye' => ['yes'], 'no goodbye, until the end' => ['Answer: The connection was cut off before the answer was complete.'], 'as it should be, until the end' => ['yes'],
    'again twice' => [$broken], 'again for the same key' => [$broken],
    'a key of zeros' => [$broken], 'another group' => [$broken], 'no key' => [$broken], 'another session' => [$broken], 'compression' => [$broken],
    'a cipher nobody asked for' => [$broken], 'an extension twice' => [$broken], 'an extension nobody asked for' => [$broken], 'TLS 1.4' => [$broken],
    'a hello that lies about its length' => [$broken],
    'TLS 1.2' => ['Connection: The server only speaks TLS 1.2 or older, which Pep does not: it needs TLS 1.3.'],
    'no version' => ['Connection: The server only speaks TLS 1.2 or older, which Pep does not: it needs TLS 1.3.'],
    'an alert' => ['Connection: The server ended the connection (TLS alert 80).'],
    'another protocol' => [$broken], 'more than was asked for' => [$broken],
    'no certificate' => [$broken], 'no certificate at all' => [$broken], 'no proof' => [$broken], 'a certificate that lies about its length' => [$broken], 'a certificate of nothing' => [$broken],
    'the proof of a client' => [$proof], 'the proof of another connection' => [$proof], 'the proof of another key' => [$proof],
    'a proof of a kind that is not allowed' => [$broken], 'a proof of another kind than the key' => [$broken],
    'a wrong end' => ['Connection: Somebody has changed what the server and Pep said to each other.'],
    'something after the end' => [$broken], 'something locked with the old key' => [$damaged], 'an empty record' => [$broken], 'a message without end' => ['Connection: The server sent a message that is too long.'],
    'many small messages' => [$broken],
    'an alert in the middle' => ['Connection: The server ended the connection (TLS alert 20).'],
    'a new kind of message' => [$broken], 'a new key and more' => [$broken], 'a new key that is wrong' => [$broken],
    'a mark after the end' => [$broken], 'something open' => [$damaged], 'an open alert' => ['Connection: The server closed the connection in the middle of the TLS handshake.'],
    'nothing but filling' => [$broken], 'an unknown kind' => [$broken], 'too much in a record' => ['Connection: The server sent a record that is too long.'],
    'data in the middle of a message' => [$broken], 'the same record twice' => [$damaged],
];
$bytes = [Authority::bytes($leaf[0]), Authority::bytes($middle[0])];
$key = (string) file_get_contents($leaf[1]);
foreach ($ways as $how => [$expected]) {
    $isUntilEnd = str_ends_with($how, ', until the end');
    serve("way {$how}", static function ($socket) use ($bytes, $key, $how, $isUntilEnd, $untilEnd, $answer, $expected): void {
        try {
            (new TlsServer($socket, $bytes, $key, str_replace(', until the end', '', $how)))->run($isUntilEnd ? $untilEnd : $answer);
        } catch (Throwable $problem) {
            // A client that has left is right when something was wrong.
            if ($expected === 'yes') {
                throw $problem;
            }
        }
    });
}

// Between the client and a right server: changes, cuts off or throws in some bytes of what the server says.
$rightPort = serve('right', $tls($right, $leaf[1]));
$between = static fn(Closure $change): Closure => static function ($socket) use ($change, $rightPort): void {
    $server = stream_socket_client("tcp://127.0.0.1:{$rightPort}");
    stream_set_blocking($socket, false);
    stream_set_blocking($server, false);
    $seen = 0;
    while (true) {
        $read = [$socket, $server];
        $write = $except = null;
        if (stream_select($read, $write, $except, 5) < 1) {
            return;
        }
        foreach ($read as $from) {
            $text = (string) fread($from, 65536);
            if ($text === '') {
                return;
            }
            if ($from === $server) {
                $length = strlen($text);
                $text = $change($text, $seen);
                $seen += $length;
                if ($text === null) {
                    return;
                }
            }
            fwrite($from === $server ? $socket : $server, $text);
        }
    }
};
$total = 2200;
$damages = [];
for ($i = 0; $i < 400; $i++) {
    $at = mt_rand(0, $total);
    $bit = 1 << mt_rand(0, 7);
    $junk = random_bytes(mt_rand(1, 400));
    $damages["damage {$i}: " . ($i % 4) . " at {$at}"] = $between(static function (string $text, int $seen) use ($i, $at, $bit, $junk): ?string {
        $place = $at - $seen;
        if ($place < 0 || $place >= strlen($text)) {
            return $text;
        }
        if ($i % 4 === 1) {
            return substr_replace($text, $junk, $place, strlen($junk));
        }
        if ($i % 4 === 2) {
            return substr($text, 0, $place) . $junk . substr($text, $place);
        }
        if ($i % 4 === 3) {
            return substr($text, 0, $place) . substr($text, $place + strlen($junk));
        }
        $text[$place] = chr(ord($text[$place]) ^ $bit);

        return $text;
    });
}
foreach ($damages as $name => $talk) {
    serve($name, $talk);
}
for ($i = 0; $i < 40; $i++) {
    $junk = random_bytes(mt_rand(1, 40_000));
    $kind = ["\x16\3\3", "\x15\3\3", "\x17\3\3", '', "\x16\3\3\0\x5a\2\0\0\x56\3\3"][$i % 5];
    $damages["junk {$i}"] = true;
    serve("junk {$i}", static function ($socket) use ($junk, $kind): void {
        fread($socket, 1000);
        fwrite($socket, $kind . $junk);
    });
}
serve('a long record', static function ($socket): void {
    fread($socket, 1000);
    fwrite($socket, "\x16\3\3\x40\1" . str_repeat('x', 16385));
});
serve('silent', static fn($socket) => sleep(15));
serve('a flood', static function ($socket): void {
    fread($socket, 1000);
    // Marks that mean nothing, without end.
    while (@fwrite($socket, str_repeat("\x14\3\3\0\1\1", 1000)) !== false) {
    }
});
// What comes after the handshake goes on in small parts, so each record is cut in the middle: see tests/client-limits.php.
foreach (['new keys', 'new keys for both', 'filling and nothing'] as $how) {
    // Up to the end of the connection the head is so short that the keys change in the middle of the body.
    $target = serve("for parts: {$how}", static fn($socket) => (new TlsServer($socket, $bytes, $key, $how))->run($untilEnd));
    serve("in parts: {$how}", static function ($socket) use ($target, $how): void {
        $server = stream_socket_client("tcp://127.0.0.1:{$target}");
        stream_set_blocking($server, false);
        stream_set_blocking($socket, false);
        $asked = 0;
        $waiting = '';
        while (true) {
            $read = [$socket, $server];
            $write = $except = null;
            stream_select($read, $write, $except, 0, 2000);
            foreach ($read as $from) {
                $text = (string) fread($from, 65536);
                if ($text === '') {
                    if ($from === $socket) {
                        return;
                    }
                    continue;
                }
                if ($from === $socket) {
                    $asked++;
                    fwrite($server, $text);
                } else {
                    $waiting .= $text;
                }
            }
            // The first is the hello, the second the end of the handshake, with the request behind it.
            $part = $asked < 2 ? $waiting : substr($waiting, 0, $how === 'filling and nothing' ? 1999 : 13);
            $waiting = substr($waiting, strlen($part));
            @fwrite($socket, $part);
            $asked < 2 || usleep(4000);
        }
    });
}
serve('tls slow', static function ($socket) use ($right, $leaf, $tls): void {
    usleep(300_000);
    $tls($right, $leaf[1])($socket);
});
start();

// Requests, as they come to the server.
$url = "http://localhost:{$port}";
$agent = "User-Agent: Pep\r\n";
$host = "Host: localhost:{$port}\r\nConnection: close\r\n";
$requests = [
    'the plainest' => [['url' => "{$url}/echo"], "GET /echo HTTP/1.1\r\n{$host}{$agent}\r\n"],
    'no path' => [['url' => $url], "GET / HTTP/1.1\r\n{$host}{$agent}\r\n"],
    'only a query' => [['url' => "{$url}?a=b/c"], "GET /?a=b/c HTTP/1.1\r\n{$host}{$agent}\r\n"],
    'what the server never sees' => [['url' => "HTTP://LocalHost:{$port}/a#b"], "GET /a HTTP/1.1\r\n{$host}{$agent}\r\n"],
    'signs that are not allowed' => [['url' => "{$url}/a b/é\n\x7f?q=\"x y\""], "GET /a%20b/%C3%A9%0A%7F?q=\"x%20y\" HTTP/1.1\r\n{$host}{$agent}\r\n"],
    'a query' => [['url' => "{$url}/a", 'query' => ['q' => 'a b&c', 'é' => '+']], "GET /a?q=a%20b%26c&%C3%A9=%2B HTTP/1.1\r\n{$host}{$agent}\r\n"],
    'more query' => [['url' => "{$url}/a?x=1#y", 'query' => ['q' => '2']], "GET /a?x=1&q=2 HTTP/1.1\r\n{$host}{$agent}\r\n"],
    'headers' => [['url' => "{$url}/a", 'headers' => [['name' => 'X-A', 'value' => 'b'], ['name' => 'user-agent', 'value' => 'Me'], ['name' => 'Accept', 'value' => 'text/html']]], "GET /a HTTP/1.1\r\n{$host}X-A: b\r\nuser-agent: Me\r\nAccept: text/html\r\n\r\n"],
    'a body' => [['url' => "{$url}/a", 'method' => 'POST', 'body' => '{"a":1}'], "POST /a HTTP/1.1\r\n{$host}{$agent}Content-Length: 7\r\nContent-Type: application/json\r\n\r\n{\"a\":1}"],
    'another type' => [['url' => "{$url}/a", 'method' => 'put', 'body' => 'a', 'type' => 'text/plain'], "PUT /a HTTP/1.1\r\n{$host}{$agent}Content-Length: 1\r\nContent-Type: text/plain\r\n\r\na"],
    'a type as a header' => [['url' => "{$url}/a", 'method' => 'POST', 'body' => 'a', 'headers' => [['name' => 'Content-Type', 'value' => 'text/x']]], "POST /a HTTP/1.1\r\n{$host}Content-Type: text/x\r\n{$agent}Content-Length: 1\r\n\r\na"],
    'an empty body' => [['url' => "{$url}/a", 'method' => 'POST'], "POST /a HTTP/1.1\r\n{$host}{$agent}Content-Length: 0\r\n\r\n"],
    'a form' => [['url' => "{$url}/a", 'method' => 'POST', 'form' => ['name' => 'Dau & é', 'x' => '1=2']], "POST /a HTTP/1.1\r\n{$host}{$agent}Content-Length: 32\r\nContent-Type: application/x-www-form-urlencoded\r\n\r\nname=Dau%20%26%20%C3%A9&x=1%3D2"],
    'a token' => [['url' => "{$url}/a", 'token' => 'abc'], "GET /a HTTP/1.1\r\n{$host}Authorization: Bearer abc\r\n{$agent}\r\n"],
    'a user' => [['url' => "{$url}/a", 'user' => 'me', 'password' => 'a:b'], "GET /a HTTP/1.1\r\n{$host}Authorization: Basic " . base64_encode('me:a:b') . "\r\n{$agent}\r\n"],
    'DELETE' => [['url' => "{$url}/a", 'method' => 'DELETE'], "DELETE /a HTTP/1.1\r\n{$host}{$agent}\r\n"],
];
$requests['a form'][1] = str_replace('Content-Length: 32', 'Content-Length: ' . strlen('name=Dau%20%26%20%C3%A9&x=1%3D2'), $requests['a form'][1]);
foreach (call($program, array_column($requests, 0)) as $i => $result) {
    same('request: ' . array_keys($requests)[$i], '200 ' . array_values($requests)[$i][1], shown($result));
}
same('what stays of the headers', [[['name' => 'X-A', 'value' => '1'], ['name' => 'x-a', 'value' => '2']], 'text/plain; charset=x'], [$result['headers'], $result['type']]);

// A form with files, as it is sent. What is in it, against PHP, is further down.
$upload = ['name' => 'f', 'file' => 'a.txt', 'body' => 'A'];
$sent = static fn(array $form): array => ['url' => "{$url}/a", 'method' => 'POST', ...$form];
$parts = call($program, [
    $sent(['form' => ['x' => '1', 'a"\\' => "\r\n"], 'uploads' => [$upload, ['name' => 'g"', 'file' => '', 'type' => '', 'body' => ''], ['name' => 'f', 'file' => 'é"\\.png', 'type' => 'image/png', 'body' => '--']]]),
    $sent(['uploads' => [$upload], 'token' => 't']), $sent(['uploads' => [$upload]]), $sent(['url' => "{$url}/to/307?" . rawurlencode('/echo'), 'uploads' => [$upload], 'follow' => true]),
    $sent(['url' => "{$url}/to/303?" . rawurlencode('/echo'), 'uploads' => [$upload], 'follow' => true]), $sent(['url' => "{$url}/to/307?" . rawurlencode("http://localhost:{$other}/echo"), 'uploads' => [$upload], 'follow' => true]),
]);
$boundaries = [];
$withoutChance = static function (array $result) use (&$boundaries): string {
    preg_match('/boundary=(Pep[0-9a-f]{32})\r/', $result['body'], $found);
    $boundaries[] = $found[1] ?? '';

    return str_replace($found[1] ?? '-', 'B', shown($result));
};
$one = "--B\r\nContent-Disposition: form-data; name=\"f\"; filename=\"a.txt\"\r\nContent-Type: application/octet-stream\r\n\r\nA\r\n";
$all = "--B\r\nContent-Disposition: form-data; name=\"x\"\r\n\r\n1\r\n--B\r\nContent-Disposition: form-data; name=\"a\\\"\\\\\"\r\n\r\n\r\n\r\n{$one}--B\r\nContent-Disposition: form-data; name=\"g\\\"\"; filename=\"\"\r\n\r\n\r\n"
    . "--B\r\nContent-Disposition: form-data; name=\"f\"; filename=\"é\\\"\\\\.png\"\r\nContent-Type: image/png\r\n\r\n--\r\n--B--\r\n";
$expected = static fn(string $body, string $path = '/a', string $more = ''): string => "200 POST {$path} HTTP/1.1\r\n{$host}{$more}{$agent}Content-Length: " . strlen($body) + 34 * substr_count($body, '--B') . "\r\nContent-Type: multipart/form-data; boundary=B\r\n\r\n{$body}";
same('a form with files', $expected($all), $withoutChance($parts[0]));
same('only a file', $expected("{$one}--B--\r\n", '/a', "Authorization: Bearer t\r\n"), $withoutChance($parts[1]));
same('the same again', $expected("{$one}--B--\r\n"), $withoutChance($parts[2]));
same('files to another place', $expected("{$one}--B--\r\n", '/echo'), $withoutChance($parts[3]));
same('each with a boundary of its own', 4, count(array_unique(array_filter($boundaries))));
same('files are gone after a 303', "200 GET /echo HTTP/1.1\r\n{$host}{$agent}\r\n", shown($parts[4]));
same('files are not for another host', 'Answer: The server sent the call with its body to another host. Ask that one yourself if you trust it.', shown($parts[5]));

// Calls that cannot be sent.
$wrong = [
    [['url' => ''], 'An address starts with https:// or http://, and this one is ``.'],
    [['url' => "ftp://a\e\n"], 'An address starts with https:// or http://, and this one is `ftp://a%1B%0A`.'],
    [['url' => 'http://'], 'There is no host in this address, or one that cannot be.'],
    [['url' => 'http://a..b/'], 'There is no host in this address, or one that cannot be.'],
    [['url' => 'http://a b/'], 'There is no host in this address, or one that cannot be.'],
    [['url' => "http://a\r\nHost: b/"], 'The port in this address is not one of 1 to 65535.'],
    [['url' => 'http://é.com/'], 'There is no host in this address, or one that cannot be.'],
    [['url' => 'http://[::1/'], 'There is no host in this address, or one that cannot be.'],
    [['url' => 'http://[1:2]/'], 'There is no host in this address, or one that cannot be.'],
    [['url' => 'http://::1/'], 'There is no host in this address, or one that cannot be.'],
    [['url' => 'http://a:0/'], 'The port in this address is not one of 1 to 65535.'],
    [['url' => 'http://a:65536/'], 'The port in this address is not one of 1 to 65535.'],
    [['url' => 'http://a:x/'], 'The port in this address is not one of 1 to 65535.'],
    [['url' => 'http://me:secret@localhost/'], 'An address with a name and a password in it is not safe. Use the `user` and the `password` of http.Call.'],
    [['url' => 'http://localhost@evil.com/'], 'An address with a name and a password in it is not safe. Use the `user` and the `password` of http.Call.'],
    [['url' => $url, 'method' => 'GET / HTTP/1.1'], '`GET / HTTP/1.1` cannot be the method of a call.'],
    [['url' => $url, 'method' => ''], '`` cannot be the method of a call.'],
    [['url' => $url, 'headers' => [['name' => 'A', 'value' => "b\r\nC: d"]]], 'The header `A` has a new line or another control character in it.'],
    [['url' => $url, 'headers' => [['name' => 'A b', 'value' => 'b']]], '`A b` cannot be the name of a header.'],
    [['url' => $url, 'headers' => [['name' => 'host', 'value' => 'b']]], 'Pep writes the header `host` itself.'],
    [['url' => $url, 'token' => "a\n"], 'The `type` or the `token` of a call has a new line or another control character in it.'],
    [['url' => $url, 'token' => 'a', 'user' => 'b'], 'A call has a `token` or a `user`, and not both.'],
    [['url' => $url, 'user' => 'a:b'], 'The `user` of a call cannot have a `:` in it.'],
    [['url' => $url, 'body' => 'a', 'form' => ['a' => 'b']], 'A call has a `body` or a `form`, and not both.'],
    [['url' => $url, 'method' => 'POST', 'body' => 'a', 'uploads' => [$upload]], 'A call has a `body` or `uploads`, and not both.'],
    [['url' => $url, 'uploads' => [$upload]], 'A call with `uploads` needs a `method` that sends a body, such as "POST".'],
    [['url' => $url, 'method' => 'head', 'uploads' => [$upload]], 'A call with `uploads` needs a `method` that sends a body, such as "POST".'],
    [['url' => $url, 'method' => 'POST', 'uploads' => [$upload], 'headers' => [['name' => 'content-type', 'value' => 'a/b']]], 'Pep writes the header `content-type` of a call with `uploads` itself.'],
    [['url' => $url, 'method' => 'POST', 'uploads' => [$upload], 'form' => ["a\r\nX: b" => '']], 'The name of a field in the `form` of a call has a new line or another control character in it.'],
    ...array_map(static fn(string $field): array => [['url' => $url, 'method' => 'POST', 'uploads' => [[$field => "a\nb"] + $upload]], 'The `name`, the `file` or the `type` of an upload has a new line or another control character in it.'], ['name', 'file', 'type']),
    [['url' => $url, 'token' => 'a', 'headers' => [['name' => 'authorization', 'value' => 'b']]], 'A call has a `token`, a `user` or the header `Authorization`, and only one of them.'],
];
foreach (call($program, array_column($wrong, 0)) as $i => $result) {
    same("cannot be sent {$i}", ["Call: {$wrong[$i][1]}", 0], [shown($result), $result['tries']]);
}

// Answers.
$calls = array_map(static fn(int $i): array => ['url' => "{$url}/answer/{$i}", 'limit' => 1000], array_keys($names));
foreach (call($program, $calls) as $i => $result) {
    // http.open leaves the size to who reads, and this one ends before it is too much.
    same("answer: {$names[$i]}", $isOpen && $names[$i] === 'a large length' ? 'Answer: The connection ended before the answer was complete.' : $answers[$names[$i]][1], shown($result));
}
foreach (call($program, array_map(static fn(int $i): array => ['url' => "{$url}/random/{$i}"], array_keys($random))) as $i => $result) {
    $body = file_get_contents("{$url}/random/{$i}", false, stream_context_create(['http' => ['ignore_errors' => true, 'protocol_version' => 1.1]]));
    $headers = [];
    foreach (array_slice($http_response_header, 1) as $header) {
        [$name, $value] = explode(':', $header, 2);
        if (!in_array($name, ['Content-Length', 'Transfer-Encoding', 'Connection'], true)) {
            $headers[] = ['name' => $name, 'value' => trim($value)];
        }
    }
    same("as PHP reads it {$i}", [(int) substr($http_response_header[0], 9, 3), $headers, md5($body)], [$result['status'], $result['headers'], md5($result['body'])]);
}

// Where nothing is, redirects, time and trying again.
$nothing = free_port();
$to = static fn(int $status, string $where): string => "{$url}/to/{$status}?" . rawurlencode($where);
$secret = ['headers' => [['name' => 'X-Key', 'value' => 'secret']], 'token' => 'secret', 'follow' => true];
$otherHost = "http://localhost:{$other}";
$cases = [
    'nothing listens' => [['url' => "http://127.0.0.1:{$nothing}/"], "Connection: Nothing listens at 127.0.0.1 on port {$nothing}."],
    'a reset' => [['url' => "http://127.0.0.1:{$reset}/"], 'Connection: The server broke off the connection.'],
    'HEAD' => [['url' => "{$url}/large/10", 'method' => 'HEAD', 'limit' => 0], '200 '],
    'not wanted' => [['url' => $to(302, '/echo')], '302 moved'],
    'to a path' => [['url' => $to(302, '/echo?a=b'), 'follow' => true], "GET /echo?a=b HTTP/1.1\r\n"],
    'to a name next to it' => [['url' => $to(301, 'echo/../x y/./z'), 'follow' => true], "GET /to/x%20y/z HTTP/1.1\r\n"],
    'to a query' => [['url' => $to(307, '?a=b'), 'follow' => true], "GET /to/a=b HTTP/1.1\r\n"],
    'to all of an address' => [['url' => $to(308, "HTTP://localhost:{$port}/echo")] + $secret, "GET /echo HTTP/1.1\r\n{$host}X-Key: secret\r\nAuthorization: Bearer secret\r\n"],
    'to another host' => [['url' => $to(302, "{$otherHost}/echo")] + $secret, "GET /echo HTTP/1.1\r\nHost: localhost:{$other}\r\nConnection: close\r\n{$agent}\r\n"],
    'to another host without a scheme' => [['url' => $to(302, "//localhost:{$other}/echo")] + $secret, "GET /echo HTTP/1.1\r\nHost: localhost:{$other}\r\nConnection: close\r\n{$agent}\r\n"],
    'POST becomes GET' => [['url' => $to(303, '/echo'), 'method' => 'POST', 'body' => 'abc', 'follow' => true], "GET /echo HTTP/1.1\r\n{$host}{$agent}\r\n"],
    'POST becomes GET with 302' => [['url' => $to(302, '/echo'), 'method' => 'POST', 'body' => 'abc', 'follow' => true], "GET /echo HTTP/1.1\r\n{$host}{$agent}\r\n"],
    'POST stays' => [['url' => $to(307, '/echo'), 'method' => 'POST', 'body' => 'abc', 'follow' => true], "POST /echo HTTP/1.1\r\n{$host}{$agent}Content-Length: 3\r\nContent-Type: application/json\r\n\r\nabc"],
    'POST to another host' => [['url' => $to(307, "{$otherHost}/echo"), 'method' => 'POST', 'body' => 'abc', 'follow' => true], 'Answer: The server sent the call with its body to another host. Ask that one yourself if you trust it.'],
    'to something else' => [['url' => $to(302, 'file:///etc/passwd'), 'follow' => true], "GET /to/file:///etc/passwd HTTP/1.1\r\n"],
    'to nowhere' => [['url' => $to(302, 'http://a b/'), 'follow' => true], 'Answer: The server sent the call to an address that is not right.'],
    'in circles' => [['url' => "{$url}/circle", 'follow' => true], 'Answer: The server sent the call to another address more than 5 times.'],
    'an answer before the body was read' => [['url' => "http://127.0.0.1:{$early}/", 'method' => 'POST', 'body' => str_repeat('x', 5_000_000)], '413 no|Connection: The server broke off the connection.'],
    'no answer in time' => [['url' => "{$url}/never", 'seconds' => 1], 'Time: There was no complete answer within 1 seconds.'],
    'drop by drop' => [['url' => "{$url}/drops", 'seconds' => 2], 'Time: There was no complete answer within 2 seconds.'],
    'no TLS in time' => [['url' => "https://localhost:{$ports['silent']}/", 'connectSeconds' => 1], 'Time: The server was not there within 1 seconds.'],
    'no TLS in all the time' => [['url' => "https://localhost:{$ports['silent']}/", 'seconds' => 1], 'Time: There was no complete answer within 1 seconds.'],
    'a flood of nothing' => [['url' => "https://localhost:{$ports['a flood']}/", 'seconds' => 1], 'Time: There was no complete answer within 1 seconds.'],
    // This network is only for examples, so nothing is there.
    'nobody answers' => [['url' => 'http://192.0.2.1/', 'connectSeconds' => 1], 'Time: The server was not there within 1 seconds.|Connection: There is no way to 192.0.2.1 from here.'],
    'no trying again' => [['url' => "http://127.0.0.1:{$again}/"], '503 busy'],
    'trying again' => [['url' => "http://127.0.0.1:{$again}/", 'retries' => 3, 'pause' => 0], '200 there'],
    'no use to try again' => [['url' => "http://127.0.0.1:{$nothing}/", 'retries' => 2, 'pause' => 1], "Connection: Nothing listens at 127.0.0.1 on port {$nothing}."],
    'speaks no TLS' => [['url' => "https://localhost:{$early}/"], 'Connection: What answers there does not speak TLS.'],
    'five megabytes' => [['url' => "{$url}/large/500000"], '200 ' . str_repeat('0123456789', 500_000)],
];
if ($six !== null) {
    $cases['IPv6'] = [['url' => "http://[::1]:{$six}/echo"], "GET /echo HTTP/1.1\r\nHost: [::1]:{$six}\r\n"];
}
$results = call($program, array_column($cases, 0));
foreach (array_values($cases) as $i => [$call, $expected]) {
    $name = array_keys($cases)[$i];
    $got = shown($results[$i]);
    if (str_contains($expected, ' HTTP/1.1')) {
        // Only the start of the request.
        $got = substr($got, 0, strlen($expected) + 4);
        $expected = "200 {$expected}";
    }
    same($name, true, in_array($got, explode('|', $expected), true) ?: $got);
    if (isset($call['seconds']) || isset($call['connectSeconds'])) {
        // The clock of the call ends it to the second.
        same("{$name}: how long", true, $results[$i]['milliseconds'] < 1000 * ($call['connectSeconds'] ?? $call['seconds']) + 700 ?: $results[$i]['milliseconds']);
    }
    // Redirects are a part of one try.
    same("{$name}: tries", ['trying again' => 3, 'no use to try again' => 3][$name] ?? 1, $results[$i]['tries']);
    if ($name === 'no use to try again') {
        same('pauses', true, $results[$i]['milliseconds'] >= 2000 && $results[$i]['milliseconds'] < 3000);
    }
}

// Certificates, and the same without looking at them.
$calls = $without = [];
foreach ($chains as $name => $one) {
    $calls[] = ['url' => 'https://' . ($one[2] ?? 'localhost') . ":{$ports["chain {$name}"]}/large/5", 'trust' => $trust, ...$one[3] ?? []];
    $without[] = ['verify' => false, 'trust' => ''] + end($calls);
}
$fifty = str_repeat('0123456789', 5);
$results = call($program, $calls);
$other = call($program, $without);
foreach (array_keys($chains) as $i => $name) {
    if ($name === 'the others first') {
        // PHP itself does not start with a key that is not that of the first certificate.
        same('the others first', true, in_array($results[$i]['reason'], ['Certificate', 'Connection'], true));
        continue;
    }
    same("certificate: {$name}", $chains[$name][1] === 'yes' ? "200 {$fifty}" : $chains[$name][1], shown($results[$i]));
    // Also without looking the server has to have the key.
    same("without looking: {$name}", $name === 'a small key' ? "200 {$fifty}" : "200 {$fifty}", shown($other[$i]));
}

// The handshake.
$secure = static fn(string $name, array $more = []): array => ['url' => "https://localhost:{$ports[$name]}/large/6", 'trust' => $trust, ...$more];
$results = call($program, array_map(static fn(string $how): array => $secure("way {$how}"), array_keys($ways)));
foreach (array_keys($ways) as $i => $how) {
    same("TLS: {$how}", $ways[$how][0] === 'yes' ? '200 ' . str_repeat('0123456789', 6) : $ways[$how][0], shown($results[$i]));
}
// Without looking at certificates all of this is still wrong.
$still = ['the proof of another key', 'the proof of another connection', 'a wrong end', 'the same record twice', 'TLS 1.2', 'a key of zeros', 'a certificate of nothing'];
foreach (call($program, array_map(static fn(string $how): array => $secure("way {$how}", ['verify' => false]), $still)) as $i => $result) {
    same("still looked at: {$still[$i]}", $ways[$still[$i]][0], shown($result));
}
$old = ['1.2', 'ed25519', 'both', 'a long record', 'tls slow'];
$results = array_combine($old, call($program, array_map(static fn(string $name): array => $secure($name), $old)));
same('only TLS 1.2', 'Connection: The server only speaks TLS 1.2 or older, which Pep does not: it needs TLS 1.3 (TLS alert 70).', shown($results['1.2']));
same('a key that Pep does not know', 'Connection: The server and Pep know no cipher, key or signature in common, or it does not speak TLS 1.3 (TLS alert 40).', shown($results['ed25519']));
same('TLS 1.2 and 1.3', '200 ' . str_repeat('0123456789', 6), shown($results['both']));
same('a slow server', '200 ' . str_repeat('0123456789', 6), shown($results['tls slow']));
same('a record that is too long', 'Connection: The server sent a record that is too long.', shown($results['a long record']));
same('from https to http', 'Answer: The server sent the call from https to http, where everybody can read it.', shown(call($program, [['url' => "https://localhost:{$ports['right']}/to/302?" . rawurlencode("{$url}/echo"), 'trust' => $trust, 'follow' => true]])[0]));
$large = call($program, [$secure('right', ['url' => "https://localhost:{$ports['right']}/large/800000", 'limit' => 8_000_000]), $secure('right', ['url' => "https://localhost:{$ports['right']}/echo", 'method' => 'POST', 'body' => str_repeat('abc', 400_000)])]);
same('eight megabytes', md5(str_repeat('0123456789', 800_000)), md5($large[0]['body']));
same('sends more than a megabyte', true, str_ends_with($large[1]['body'], "\r\n\r\n" . str_repeat('abc', 400_000)));

// Damage: never a wrong answer, a crash or a wait without end.
// Several at the same time, as some of them wait until the time is over.
$running = [];
$shares = array_chunk(array_keys($damages), (int) ceil(count($damages) / 20));
foreach ($shares as $share) {
    $running[] = ask($program, array_map(static fn(string $name): array => $secure($name, ['seconds' => 1]), $share));
}
$results = array_merge(...array_map(told(...), $running));
$whole = 0;
foreach (array_keys($damages) as $i => $name) {
    $isWhole = $results[$i]['status'] === 200 && $results[$i]['body'] === str_repeat('0123456789', 6);
    $whole += $isWhole ? 1 : 0;
    same($name, true, $isWhole || in_array($results[$i]['reason'], ['Connection', 'Certificate', 'Answer', 'Time'], true));
}
// What comes at the very end, such as the goodbye, may be damaged without anybody missing it.
same('most damage is noticed', true, $whole < count($damages) / 4 ?: $whole);

require __DIR__ . '/client-forms.php';
require __DIR__ . '/client-more.php';
require __DIR__ . '/client-limits.php';

same('what the servers have to say', '', (string) @file_get_contents("{$directory}/problems"));
echo $failed === 0 ? "{$checks} checks passed" : "{$failed} of {$checks} checks failed", " (seed {$seed})\n";
exit($failed === 0 ? 0 : 1);
