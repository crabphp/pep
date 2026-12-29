<?php

declare(strict_types=1);

// Sends damaged requests to a server written in Pep, for as long as it is told, and looks for what must never happen:
//
//     php tests/fuzz.php [seconds] [seed]
//     php tests/fuzz.php <seed> <number> show     prints the bytes of that case
//
// The server fills freed memory with junk, and its handler tells all that it was given. For each case it looks for a worker that ended,
// an answer that does not come, an answer with bytes that the client did not send (junk, or a word that only others have sent), a request
// that is not the one which stands in the bytes, and another answer when the same bytes come in other pieces. Forms go to a server
// that keeps them in memory and to one that puts them into files, and both have to read the same.

use Pep\Compiler;

require __DIR__ . '/../src/autoload.php';
require __DIR__ . '/ports.php';
ini_set('memory_limit', '256M');

const SECRET = 'KEPT-BY-OTHERS';

/** Makes the cases. The same seed and number always give the same bytes. */
final class Damage
{
    private const array WORDS = [
        "\r\n", "\r\n\r\n", "\n", "\r", "\0", ' ', "\t", ':', ';', ',', '=', '"', '\\', '\\"', '%', '%4', '%41', '%00', '%2e%2e', '+', '&', '?', '#', '/', '..', '--', '-', "\r\n--B", "\r\n--B--", '--B', "--B\r\n", "\xFF", "\xC3", "\u{e9}",
        '0', '1', 'a', 'f', '-1', '+1', '0x1', '00000000', 'ffffffff', '7fffffffffffffff', 'fffffffffffffff', 'ffffffffffffffffffff', '9223372036854775807', '99999999999999999999', "0\r\n\r\n", "5\r\nabcde\r\n", ';a=b',
        'Content-Length: 5', 'Content-Length: 0', 'Content-Length: 70000', 'Transfer-Encoding: chunked', 'Transfer-Encoding: gzip', 'Expect: 100-continue', 'Connection: close', 'Connection: keep-alive', 'Host: x', 'HTTP/1.0', 'HTTP/1.1', 'HTTP/2.0',
        'Content-Type: multipart/form-data; boundary=B', 'Content-Type: multipart/form-data; boundary=', 'Content-Type: multipart/form-data; boundary="B"', 'Content-Type: application/x-www-form-urlencoded', 'Content-Type', 'Content-Disposition', 'content-disposition: form-data; name="n"', 'filename="', 'filename=a', 'name="', 'name=',
        'Cookie: a=%41; b=%; =; a', 'If-Modified-Since: Sun, 06 Nov 2094 08:49:37 GMT', 'Range: bytes=1-3', 'GET', 'POST', 'HEAD', "GET /next HTTP/1.1\r\nHost: x\r\n\r\n", '[', ']', '{', '}', '\\u', '\\ud83d', '1e999', '[[[[[[[[', '://', '@', '[::1]',
    ];

    public function __construct(private readonly int $seed) {}

    private function pick(array $of): mixed
    {
        return $of[mt_rand(0, count($of) - 1)];
    }

    private function text(int $most): string
    {
        $text = '';
        for ($i = mt_rand(0, $most); $i > 0; $i--) {
            $text .= mt_rand(0, 9) === 0 ? $this->pick(self::WORDS) : $this->pick(['a', 'b', 'C', '7', '-', '.', '~', ' ']);
        }

        return $text;
    }

    private function form(string $mark): string
    {
        $text = mt_rand(0, 7) === 0 ? $this->text(5) . "\r\n" : '';
        for ($i = mt_rand(0, 4); $i > 0; $i--) {
            $file = $this->pick(['', '; filename="' . $this->text(4) . '"', '; filename=""', '; filename="C:\\x\\b.txt"', '; filename=../../c']);
            $type = $this->pick(['', "\r\nContent-Type", "\r\ncontent-disposition", "\r\nContent-Type:", "\r\nContent-Type: image/png", "\r\nContent-Type: a/b; c=d", "\r\nX-Other: " . $this->text(4)]);
            $value = mt_rand(0, 15) === 0 ? str_repeat($this->pick(["\r\n--{$mark}x", "\r", "\r\n", 'x', "\r\n--"]), mt_rand(1, 2500)) : $this->text(12);
            $text .= "--{$mark}\r\nContent-Disposition: form-data; name=\"" . $this->text(3) . "\"{$file}{$type}\r\n\r\n{$value}\r\n";
        }

        return "{$text}--{$mark}--\r\n";
    }

    private function one(): string
    {
        $path = $this->pick(['/', '/a', '/%41/b', '/static/a.txt', '/static/%2e%2e/secret', '/static/', '/a?' . $this->text(8), '/?a=1&b=%41+c&a=2&n=5&f=1.5&on=on&all=1&all=2']);
        $more = $this->pick(['', '', "Connection: close\r\n", "Expect: 100-continue\r\n", "Cookie: a=1; b=%3B%41; {$this->text(4)}\r\n", "X-Text: \t" . str_repeat('t', mt_rand(0, 200)) . "\t \r\n", "If-Modified-Since: Sun, 06 Nov 2094 08:49:37 GMT\r\n", "Range: bytes=" . $this->pick(['', mt_rand(0, 9)]) . '-' . $this->pick(['', mt_rand(0, 9), '99999999999999999999']) . "\r\n", "Range: bytes={$this->text(3)}\r\n"]);
        $version = $this->pick(['1.1', '1.1', '1.1', '1.0']);
        if (mt_rand(0, 3) === 0) {
            return $this->pick(['GET', 'HEAD', 'DELETE']) . " {$path} HTTP/{$version}\r\nHost: x\r\n{$more}\r\n";
        }
        $mark = $this->pick(['B', 'B', 'B', '-', str_repeat('m', mt_rand(1, 310)), '--B--']);
        [$type, $body] = match (mt_rand(0, 6)) {
            0 => ['application/x-www-form-urlencoded', 'a=1&b=' . $this->text(20)],
            1 => ['application/json', $this->pick(['{"a":1,"b":[1,2,{"c":"\\u00e9"}],"n":5}', '[1.5e3,"\\ud83d\\ude00",null,true]', str_repeat('[', mt_rand(1, 200)), '"' . $this->text(9) . '"'])],
            2 => ['text/csv', "a,\"b\"\"c\",{$this->text(9)}"],
            default => ["multipart/form-data; boundary=" . $this->pick([$mark, "\"{$mark}\""]), $this->form($mark)],
        };
        if (mt_rand(0, 19) === 0) {
            $body .= str_repeat($this->pick(["\r\n--{$mark}\r\n", 'x', "A: b\r\n", ' ', "\r\n--{$mark} "]), mt_rand(1, 2000));
        }
        if ($version === '1.1' && mt_rand(0, 2) === 0) {
            $chunks = '';
            for ($at = 0; $at < strlen($body); $at += $size) {
                $size = mt_rand(1, $this->pick([2, 30, 3000]));
                $part = substr($body, $at, $size);
                $chunks .= dechex(strlen($part)) . $this->pick(['', '', ';a=b']) . "\r\n{$part}\r\n";
            }

            return "POST {$path} HTTP/{$version}\r\nHost: x\r\n{$more}Content-Type: {$type}\r\nTransfer-Encoding: chunked\r\n\r\n{$chunks}0\r\n" . $this->pick(['', '', "A: b\r\n"]) . "\r\n";
        }

        return "POST {$path} HTTP/{$version}\r\nHost: x\r\n{$more}Content-Type: {$type}\r\nContent-Length: " . strlen($body) . "\r\n\r\n{$body}";
    }

    private function damaged(string $bytes): string
    {
        $at = mt_rand(0, max(0, strlen($bytes) - 1));
        // Often where a line begins or ends, as that is what is read.
        if (mt_rand(0, 1) === 0 && ($line = strpos($bytes, $this->pick(["\r\n", ':', '; ', '=', '"', "\r\n\r\n"]), $at)) !== false) {
            $at = $line + mt_rand(0, 2);
        }

        return match (mt_rand(0, 7)) {
            0 => substr_replace($bytes, '', $at, mt_rand(1, 5)),
            1 => substr_replace($bytes, chr(mt_rand(0, 255)), $at, 1),
            2, 3 => substr_replace($bytes, $this->pick(self::WORDS), $at, 0),
            4 => substr_replace($bytes, $this->pick(self::WORDS), $at, mt_rand(1, 12)),
            5 => substr_replace($bytes, substr($bytes, $from = mt_rand(0, strlen($bytes)), mt_rand(1, 80)), $at, 0),
            6 => substr($bytes, 0, $at),
            7 => (string) preg_replace_callback('/\d+/', fn(array $found): string => mt_rand(0, 3) === 0 ? (string) $this->pick([0, 1, (int) $found[0] + 1, max(0, (int) $found[0] - 1), '9223372036854775808', -1]) : $found[0], $bytes),
        };
    }

    public function make(int $number): string
    {
        mt_srand($this->seed * 1_000_003 + $number);
        $bytes = '';
        for ($i = $this->pick([1, 1, 1, 2, 5]); $i > 0; $i--) {
            $bytes .= $this->one();
        }
        for ($i = $this->pick([0, 1, 1, 1, 2, 4]); $i > 0; $i--) {
            $bytes = $this->damaged($bytes);
        }

        return $bytes;
    }
}

/**
 * The first requests in these bytes, as anybody else would read them who takes the standard by its word: method, target, head, body.
 *
 * @return list<array{string, string, string, string}>
 */
function requests(string $bytes): array
{
    $all = [];
    while (preg_match('/^([^ \r\n]+) ([^ \r\n]+) HTTP\/1\.([01])\r\n((?:[^:\r\n]+:[^\r\n]*\r\n)*)\r\n/', $bytes, $found) === 1) {
        $rest = substr($bytes, strlen($found[0]));
        if (preg_match('/^transfer-encoding:/mi', $found[4]) === 1) {
            $body = '';
            while (preg_match('/^([0-9a-f]{1,15})(?:;[^\r\n]*)?\r\n/i', $rest, $size) === 1 && hexdec($size[1]) > 0) {
                $body .= substr($rest, strlen($size[0]), (int) hexdec($size[1]));
                $rest = substr($rest, strlen($size[0]) + (int) hexdec($size[1]) + 2);
            }
            if (preg_match('/^0+(?:;[^\r\n]*)?\r\n(?:[^:\r\n]+:[^\r\n]*\r\n)*\r\n/', $rest, $end) !== 1) {
                break;
            }
            $rest = substr($rest, strlen($end[0]));
        } else {
            $length = preg_match('/^content-length:[ \t]*(\d+)/mi', $found[4], $given) === 1 ? (int) $given[1] : 0;
            if ($length > strlen($rest)) {
                break;
            }
            $body = substr($rest, 0, $length);
            $rest = substr($rest, $length);
        }
        $all[] = [$found[1], $found[2], $found[4], $body];
        $bytes = $rest;
    }

    return $all;
}

/** The same answers with a length in place of chunks, as those are cut in another way each time. One that is broken stays as it is. */
function whole(string $answers): string
{
    $mark = "\r\nTransfer-Encoding: chunked";
    for ($from = 0; ($at = strpos($answers, $mark, $from)) !== false; $from = $at + 1) {
        $start = strpos($answers, "\r\n\r\n", $at) + 4;
        $body = '';
        for ($next = $start; preg_match('/\G([0-9A-F]+)\r\n/', $answers, $size, 0, $next) === 1 && $size[1] !== '0'; $next += strlen($size[0]) + strlen($part) + 2) {
            $part = substr($answers, $next + strlen($size[0]), (int) hexdec($size[1]));
            $body .= $part;
        }
        if (substr($answers, $next, 5) === "0\r\n\r\n") {
            $answers = substr($answers, 0, $at) . "\r\nContent-Length: " . strlen($body) . substr($answers, $at + strlen($mark), $start - $at - strlen($mark)) . $body . substr($answers, $next + 5);
        }
    }

    return $answers;
}

if (($argv[3] ?? '') === 'show') {
    echo (new Damage((int) $argv[1]))->make((int) $argv[2]);
    exit;
}
$seconds = (int) ($argv[1] ?? 30);
$seed = (int) ($argv[2] ?? random_int(1, 1_000_000));
$directory = '/dev/shm/peptest-fuzz-' . bin2hex(random_bytes(6));
mkdir("{$directory}/folder", 0o700, true);
mkdir("{$directory}/public", 0o700);
file_put_contents("{$directory}/public/a.txt", 'a file');
file_put_contents("{$directory}/public/index.html", 'an index');
file_put_contents("{$directory}/secret", SECRET);
$source = <<<'PEP'
    struct Shop { a: string?, b: string = "", n: int?, f: float?, on: bool = false, all: list<string> = [] }

    struct Part { c: json.Raw?, b: json.Raw?, n: int = 0 }

    fn told(name: string, value: string): string { "{name} {value.hex()}\n" }

    // Everything of the library that reads what a stranger wrote.
    fn handle(request: http.Request): http.Response {
        if request.path == "/hello" { return http.text("Hello") }
        // Some wait, so that what comes behind them has to wait too.
        if request.path.contains("b") { time.sleep(0.0) }
        if request.path.startsWith("/static") {
            if let file = http.static(http.Request { ...request, path: request.path.slice(7) }, "DIRECTORY/public") { return file }
        }
        // As the body went into a file, for the server with a folder.
        let body = BODY
        let mut all = "method {request.method.hex()}\n" + told("path", request.path) + told("query", request.query) + told("head", request.head)
        let isForm = (http.header(request, "Content-Type") ?? "").lower().startsWith("multipart/form-data")
        all += told("type", http.header(request, "Content-Type") ?? "")
        for one in http.headers(request) { all += told("header", one.name + "=" + one.value) }
        for name in ["a", "b", ""] { if let cookie = http.cookie(request, name) { all += told("cookie", cookie) } }
        for text in [request.query, if isForm { "" } else { body }] {
            for name, value in http.values(text) { all += told("value", name + "=" + value) }
            for value in http.allValues(text, "a") { all += told("one", value) }
            let read: json.Read<Shop> = http.readValues(text)
            all += "read {read.problems.len} {read.value.all.len}\n"
            for problem in read.problems { all += told("problem", problem.field) }
            all += "json {json.valid(text)}\n"
            let shop: json.Read<Shop> = json.readAll(text) catch { _ -> json.Read { value: Shop { a: none, n: none, f: none } } }
            all += told("shop", shop.value.b)
            let part: json.Read<Part> = json.readAll(text, json.Mode.Strict) catch { _ -> json.Read { value: Part { c: none, b: none } } }
            all += told("raw", json.write(part.value))
            for problem in part.problems { all += told("problem", problem.field) }
            for field in csv.fields(text) catch { _ -> [] } { all += told("field", field) }
            all += told("url", url.text(url.parse("http://x/?" + text) catch { _ -> url.Parts { host: "none" } }))
            all += told("parsed", url.text(url.parse(text) catch { _ -> url.Parts { host: "none" } }))
            all += told("time", "{time.read(text) ?? 0}")
        }
        if !isForm { all += told("body", body) }
        for name, value in http.fields(if isForm { request } else { http.Request { } }) { all += told("form", name + "=" + value) }
        for upload in http.uploads(request) {
            let sent = SENT
            all += "upload {upload.name.hex()} {upload.file.hex()} {upload.type.hex()} {sent.hex()}\n"
        }
        if request.path != "/" || request.method == "HEAD" { return http.text(all) }
        http.stream([], fn(send) {
            send(all.slice(0, 100))
            time.sleep(0.0)
            send(all.slice(100))
        })
    }

    http.serve("127.0.0.1:0", handle, http.Settings { FOLDERbodyLimit: 60000 })?
    PEP;
// Two programs, as one that never names a folder has less in it.
$both = [
    'in memory' => ['BODY' => 'request.body', 'SENT' => 'upload.body', 'FOLDER' => ''],
    'in files' => ['BODY' => 'if request.file == "" { request.body } else { file.read(request.file) catch { _ -> "gone" } }', 'SENT' => 'if upload.path == "" { upload.body } else { file.read(upload.path) catch { _ -> "gone" } }', 'FOLDER' => 'folder: http.Folder { path: "DIRECTORY/folder", from: 100 }, '],
];
$running = $ports = $workers = [];
foreach ($both as $name => $words) {
    $program = (new Compiler(str_replace('DIRECTORY', $directory, strtr($source, $words)), 'fuzz.pep'))->with($seed % 2 + 1, false)->compile();
    if (is_array($program)) {
        exec('rm -rf ' . escapeshellarg($directory));
        exit("fuzz.pep:{$program[0]->position->line}: {$program[0]->getMessage()}\n");
    }
    file_put_contents("{$directory}/{$name}", $program);
    chmod("{$directory}/{$name}", 0o700);
    $running[$name] = proc_open(['taskset', '-c', processors(), "{$directory}/{$name}"], [1 => ['file', "{$directory}/{$name}.log", 'a'], 2 => ['file', "{$directory}/{$name}.log", 'a']], $pipes);
}
register_shutdown_function(static function () use (&$running, $directory): void {
    foreach ($running as $process) {
        proc_get_status($process)['running'] && proc_terminate($process);
    }
    foreach ($running as $process) {
        proc_close($process);
    }
    exec('rm -rf ' . escapeshellarg($directory));
});
/** @return list<int> */
$children = static fn(string $name): array => array_map(intval(...), array_filter(explode(' ', trim((string) @file_get_contents('/proc/' . ($id = proc_get_status($running[$name])['pid']) . "/task/{$id}/children")))));
foreach ($running as $name => $process) {
    // The port is what this very server says, and nothing else.
    for ($try = 0; $try < 200 && preg_match('/:(\d+)\n/', (string) file_get_contents("{$directory}/{$name}.log"), $found) !== 1; $try++) {
        usleep(20_000);
    }
    $ports[$name] = (int) ($found[1] ?? exit("The server did not start.\n"));
    usleep(50_000);
    $workers[$name] = $children($name);
}

/** Sends the bytes in these pieces, says that no more come, and gives all that comes back; null when nothing does for 10 seconds. */
$ask = static function (string $name, string $bytes, int $size) use ($ports): ?string {
    $socket = @stream_socket_client("tcp://127.0.0.1:{$ports[$name]}", $code, $message, 5);
    if ($socket === false) {
        return null;
    }
    stream_set_timeout($socket, 10);
    foreach ($size === 0 ? [$bytes] : str_split($bytes, $size) as $i => $piece) {
        if (@fwrite($socket, $piece) === false) {
            break;
        }
        $size > 0 && $i % 3 === 0 && usleep(1);
    }
    @stream_socket_shutdown($socket, STREAM_SHUT_WR);
    $all = '';
    while (!feof($socket)) {
        $all .= $part = (string) @fread($socket, 65536);
        if ($part === '' && stream_get_meta_data($socket)['timed_out']) {
            return null;
        }
    }

    return whole(str_replace("HTTP/1.1 100 Continue\r\n\r\n", '', (string) preg_replace('/^Date: .*\r\n/m', '', $all)));
};
/** @return list<array{int, string}> The status and the body of each answer. */
$answers = static function (string $all): array {
    $found = [];
    while (preg_match('/^HTTP\/1\.1 (\d+) [^\r]*\r\n(.*?)\r\n\r\n/s', $all, $head) === 1) {
        // A stream for HTTP/1.0 ends with the connection.
        $length = preg_match('/^Content-Length: (\d+)/m', $head[2], $size) === 1 ? (int) $size[1] : ($head[1] === '200' ? strlen($all) : 0);
        $body = substr($all, strlen($head[0]), $length);
        // An answer to HEAD has none.
        $isHead = str_starts_with($body, 'HTTP/1.1 ') || $body === '';
        $found[] = [(int) $head[1], $isHead ? '' : $body];
        $all = substr($all, strlen($head[0]) + ($isHead ? 0 : $length));
    }

    return $found;
};
$damage = new Damage($seed);
$wrong = 0;
$statuses = [];
$report = static function (int $number, string $what, string $more = '') use (&$wrong, $seed): void {
    $wrong++;
    echo "case {$number}: {$what}", $more === '' ? '' : "\n  " . substr($more, 0, 1500), "\n  php tests/fuzz.php {$seed} {$number} show\n";
};
$end = microtime(true) + $seconds;
for ($number = 0; microtime(true) < $end && $wrong < 10; $number++) {
    $bytes = $damage->make($number);
    $way = mt_rand(0, 9);
    if ($number % 50 === 0) {
        // What others have sent lies around in memory, and nobody may ever get it.
        $others = str_repeat(SECRET, 60);
        foreach (array_keys($ports) as $name) {
            $ask($name, "POST /hello HTTP/1.1\r\nHost: x\r\nX: {$others}\r\nContent-Length: 50000\r\n\r\n" . substr(str_repeat($others, 70), 0, 50000), 0);
        }
    }
    $all = [];
    foreach (array_keys($ports) as $name) {
        $first = $ask($name, $bytes, 0);
        $second = $ask($name, $bytes, max([1, 2, 3, 7, 30, 100, 999, 1000, 4000, 20_000][$way], intdiv(strlen($bytes), 300)));
        if ($first === null || $second === null) {
            $report($number, "{$name}: no answer");
        } elseif ($children($name) !== $workers[$name]) {
            $report($number, "{$name}: a worker has ended", implode(' ', $workers[$name]));
            $workers[$name] = $children($name);
        } elseif ($first !== $second && !(str_starts_with($first, $second) && preg_match('/^HTTP\/1\.1 [45]\d\d [^\r]*\r\n[^{]*\r\nConnection: close\r\n\r\n[A-Z][\w ]+\n$/', substr($first, strlen($second))) === 1)) {
            // A head that is wrong is refused at once when it comes in one piece, and else when its end is there, which may never come.
            $report($number, "{$name}: another answer in other pieces", json_encode([$first, $second], JSON_INVALID_UTF8_SUBSTITUTE));
        } elseif (str_contains($first, SECRET) || str_contains($first, bin2hex(SECRET)) || (str_contains($first, 'aaaaaaaa') && !str_contains($bytes, "\xAA\xAA\xAA"))) {
            $report($number, "{$name}: bytes of others", json_encode($first, JSON_INVALID_UTF8_SUBSTITUTE));
        }
        $all[$name] = $answers((string) $first);
    }
    foreach ($all['in memory'] as $i => [$status, $body]) {
        $statuses[$status] = ($statuses[$status] ?? 0) + 1;
        if ($status !== 200 || $body === '' || !str_starts_with($body, 'method ')) {
            continue;
        }
        $lines = array_map(static fn(string $line): array => explode(' ', $line, 2) + ['', ''], explode("\n", $body));
        $given = array_column($lines, 1, 0);
        $request = requests($bytes)[$i] ?? ['', '', '', ''];
        $target = hex2bin($given['path']) . ($given['query'] === '' ? '' : '?' . hex2bin($given['query']));
        if ([$request[0], rtrim($request[1], '?'), $request[2]] !== [hex2bin($given['method']), rtrim($target, '?'), hex2bin($given['head'])] || (isset($given['body']) && hex2bin($given['body']) !== $request[3])) {
            $report($number, "request {$i} is another one than in the bytes", json_encode([$request, $body], JSON_INVALID_UTF8_SUBSTITUTE));
        }
        foreach ($lines as [$what, $value]) {
            if ($what === 'upload') {
                foreach (array_map(hex2bin(...), explode(' ', $value)) as $j => $part) {
                    // As it was sent, but for the `\` in names and a type of our own.
                    if (!str_contains(str_replace('\\', '', $request[3]), str_replace('\\', '', $part)) && !($j === 2 && $part === 'application/octet-stream')) {
                        $report($number, 'an upload with something that was not sent', json_encode([$part, $request[3]], JSON_INVALID_UTF8_SUBSTITUTE));
                    }
                }
            }
        }
    }
    // Both servers, up to where the one with the folder refuses what has no place in one.
    foreach ($all['in files'] as $i => $answer) {
        if (!in_array($answer[0], [413, 431, 400], true) && $answer !== ($all['in memory'][$i] ?? null)) {
            $report($number, 'files and memory do not agree', json_encode([$all['in memory'][$i] ?? null, $answer], JSON_INVALID_UTF8_SUBSTITUTE));
            break;
        }
    }
    if ($number % 100 === 99 && ($left = array_diff(scandir("{$directory}/folder") ?: [], ['.', '..'])) !== []) {
        $report($number, 'files are left', implode(' ', $left));
    }
}
foreach (array_keys($ports) as $name) {
    if (preg_match('/left owned memory|broken/', $log = (string) file_get_contents("{$directory}/{$name}.log")) === 1) {
        $report($number, "{$name}: the log", substr($log, -500));
    }
}
ksort($statuses);
echo $wrong === 0 ? "nothing found in {$number} cases" : "{$wrong} found in {$number} cases", " (seed {$seed}); answers in memory: ", json_encode($statuses), "\n";
exit($wrong === 0 ? 0 : 1);
