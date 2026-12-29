<?php

declare(strict_types=1);

// A server that lies: it sends damaged answers to a client written in Pep, for as long as it is told:
//
//     php tests/fuzz-client.php [seconds] [seed]
//     php tests/fuzz-client.php <seed> <number> show     prints the bytes of that answer
//
// The client reads each of them with http.send and with http.open, in other pieces, and tells all that it got. Both have to say the same,
// nothing may be in there that was not sent, and the client may neither end nor hang. It never follows an answer to another address, and
// asks nobody but this server.

use Pep\Compiler;

require __DIR__ . '/../src/autoload.php';
require __DIR__ . '/ports.php';
ini_set('memory_limit', '256M');

/** The same seed and number always give the same bytes. */
function damaged(int $seed, int $number): string
{
    mt_srand($seed * 1_000_003 + $number);
    $pick = static fn(array $of): mixed => $of[mt_rand(0, count($of) - 1)];
    $words = ["\r\n", "\r\n\r\n", "\n", "\r", "\0", ' ', "\t", ':', ';', '0', '1', '-1', '+5', '5', '0x5', 'ffffffff', '7fffffffffffffff', 'fffffffffffffff', 'ffffffffffffffffffff', '9223372036854775807', '99999999999999999999', '999999999999999', "0\r\n\r\n", "5\r\nabcde\r\n",
        'Content-Length: 5', 'Content-Length: 0', 'Content-Length: -5', 'Content-Length: 5000000', 'Transfer-Encoding: chunked', 'Transfer-Encoding: gzip', 'Connection: X-A', 'Content-Type: a/b', 'Content-Type', 'HTTP/1.1 100 Continue', "HTTP/1.1 100 Continue\r\n\r\n", "HTTP/1.1 101 Upgrade\r\n\r\n", 'HTTP/1.0', 'HTTP/2', '200', '204', '304', '999', '099', "\xFF", "\u{e9}"];
    $body = str_repeat($pick(['a', "line\r\n", "\0", "5\r\n"]), $pick([0, 1, 5, mt_rand(0, 3000)]));
    $bytes = $pick(['', '', '', "HTTP/1.1 103 Early\r\nLink: a\r\n\r\n", str_repeat("HTTP/1.1 100 Continue\r\n\r\n", mt_rand(1, 3000))])
        . 'HTTP/1.' . $pick([1, 1, 1, 0]) . ' ' . $pick([200, 200, 200, 201, 204, 304, 404, 500, 503]) . $pick([' OK', ' ', '', " \u{e9}"]) . "\r\n"
        . $pick(['', "Content-Type: text/plain\r\n", "content-type:\ta/b\t; c\r\n", "X-A: 1\r\nConnection: X-A\r\nX-B: \t 2 \t\r\n", "Retry-After: Sun, 99 Dec 9999 99:99:99 GMT\r\n", 'X-Long: ' . str_repeat('x', $pick([10, 65_400, 70_000])) . "\r\n"]);
    if (mt_rand(0, 1) === 0) {
        $bytes .= "Transfer-Encoding: chunked\r\n\r\n";
        for ($at = 0; $at < strlen($body); $at += strlen($part)) {
            $part = substr($body, $at, mt_rand(1, $pick([3, 100, 5000])));
            $bytes .= dechex(strlen($part)) . $pick(['', ';a=b', '']) . "\r\n{$part}\r\n";
        }
        $bytes .= "0\r\n" . $pick(['', "A: b\r\n"]) . "\r\n";
    } else {
        $bytes .= $pick(['Content-Length: ' . strlen($body) . "\r\n", '']) . "\r\n{$body}";
    }
    for ($i = $pick([0, 1, 1, 1, 2, 3]); $i > 0; $i--) {
        $at = mt_rand(0, max(0, strlen($bytes) - 1));
        if (mt_rand(0, 1) === 0 && ($line = strpos($bytes, "\r\n", mt_rand(0, min(300, $at)))) !== false) {
            $at = $line + mt_rand(0, 3);
        }
        $bytes = match (mt_rand(0, 5)) {
            0 => substr_replace($bytes, '', $at, mt_rand(1, 5)),
            1 => substr_replace($bytes, chr(mt_rand(0, 255)), $at, 1),
            2 => substr_replace($bytes, $pick($words), $at, 0),
            3 => substr_replace($bytes, $pick($words), $at, mt_rand(1, 12)),
            4 => substr($bytes, 0, $at),
            5 => substr_replace($bytes, substr($bytes, mt_rand(0, $at), mt_rand(1, 60)), $at, 0),
        };
    }

    return $bytes;
}

if (($argv[3] ?? '') === 'show') {
    echo damaged((int) $argv[1], (int) $argv[2]);
    exit;
}
$seconds = (int) ($argv[1] ?? 30);
$seed = (int) ($argv[2] ?? random_int(1, 1_000_000));
ini_set("default_socket_timeout", "5");
$listener = stream_socket_server('tcp://127.0.0.1:0');
$address = (string) stream_socket_get_name($listener, false);
$source = <<<'PEP'
    fn headers(answer: http.Response): string { answer.headers.map(fn(one) { "{one.name}={one.value.hex()}" }).join(",") }

    fn sent(url: string): string {
        let answer = http.send(http.Call { url, seconds: 2, limit: 100000 }) catch { http.Failed { reason, problem } -> return "{reason} {problem}" }
        "{answer.status} {answer.type.hex()} {headers(answer)} {answer.body.hex()}"
    }

    fn opened(url: string): string {
        let answer = http.open(http.Call { url, seconds: 2 }) catch { http.Failed { reason, problem } -> return "{reason} {problem}" }
        let mut body = ""
        while true {
            let piece = http.read(answer) catch { http.Failed { reason, problem } -> return "{reason} {problem}" }
            body += piece ?? break
        }
        "{answer.status} {answer.type.hex()} {headers(answer)} {body.hex()}"
    }

    let mut number = 0
    while true {
        print(sent("http://ADDRESS/{number}"))
        // What was printed goes out when the program waits.
        time.sleep(0.0)
        print(opened("http://ADDRESS/{number}"))
        time.sleep(0.0)
        number += 1
    }
    PEP;
$program = (new Compiler(str_replace('ADDRESS', $address, $source), 'fuzz-client.pep'))->with($seed % 2 + 1, false)->compile();
if (is_array($program)) {
    exit("fuzz-client.pep:{$program[0]->position->line}: {$program[0]->getMessage()}\n");
}
$directory = '/dev/shm/peptest-fuzz-' . bin2hex(random_bytes(6));
mkdir($directory, 0o700);
file_put_contents("{$directory}/client", $program);
chmod("{$directory}/client", 0o700);
$client = proc_open(['taskset', '-c', processors(), "{$directory}/client"], [1 => ['pipe', 'w'], 2 => ['file', "{$directory}/errors", 'w']], $pipes);
register_shutdown_function(static function () use ($client, $directory): void {
    proc_get_status($client)['running'] && proc_terminate($client);
    proc_close($client);
    exec('rm -rf ' . escapeshellarg($directory));
});
stream_set_timeout($pipes[1], 10);
$wrong = $number = 0;
$kinds = [];
$report = static function (string $what, string $more = '') use (&$wrong, &$number, $seed): void {
    $wrong++;
    echo "answer {$number}: {$what}\n  ", substr($more, 0, 1500), "\n  php tests/fuzz-client.php {$seed} {$number} show\n";
};
for ($end = microtime(true) + $seconds; microtime(true) < $end && $wrong < 10; $number++) {
    $bytes = damaged($seed, $number);
    $said = [];
    foreach ([0, mt_rand(1, 3)] as $way) {
        $socket = @stream_socket_accept($listener, 10);
        if ($socket === false) {
            $report('the client does not ask any more', (string) file_get_contents("{$directory}/errors"));
            break 2;
        }
        while (($line = fgets($socket)) !== false && $line !== "\r\n") {
        }
        foreach ($way === 0 || $bytes === '' ? [$bytes] : str_split($bytes, max(1, [1 => 1, 2 => 13, 3 => 1000][$way], intdiv(strlen($bytes), 200))) as $piece) {
            if (@fwrite($socket, $piece) === false) {
                break;
            }
        }
        fclose($socket);
        $line = fgets($pipes[1]);
        if ($line === false) {
            $report('no answer of the client', (string) file_get_contents("{$directory}/errors"));
            break 2;
        }
        $said[] = rtrim($line, "\n");
    }
    $kind = explode(' ', $said[0])[0];
    $kinds[$kind] = ($kinds[$kind] ?? 0) + 1;
    // Only http.send has a limit, and for a head that is both wrong and too large it depends on the pieces which is seen first.
    if ($said[0] !== $said[1] && $kind !== 'Size' && !($kind === 'Answer' && str_starts_with($said[1], 'Size '))) {
        $report('http.send and http.open do not agree', json_encode($said, JSON_INVALID_UTF8_SUBSTITUTE));
    }
    foreach ($said as $one) {
        if (str_contains($one, 'aaaaaaaaaaaaaaaa') && !str_contains($bytes, "\xAA\xAA")) {
            $report('junk', $one);
        }
        if (preg_match('/^\d+ \S* \S* ([0-9a-f]*)$/', $one, $found) === 1 && !str_contains($bytes, 'chunked') && !str_contains($bytes, (string) hex2bin($found[1]))) {
            $report('a body that was not sent', $one);
        }
    }
}
ksort($kinds);
$errors = trim((string) preg_replace('/^0 \d+$/m', '', (string) file_get_contents("{$directory}/errors")));
$errors === '' || $report('the client says', $errors);
echo $wrong === 0 ? "nothing found in {$number} answers" : "{$wrong} found in {$number} answers", " (seed {$seed}); ", json_encode($kinds), "\n";
exit($wrong === 0 ? 0 : 1);
