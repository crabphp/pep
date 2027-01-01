<?php

declare(strict_types=1);

// WebSockets of a server: http.socket. The client is in here, in plain PHP. All of it runs twice: with a program as users get it, and with one whose
// freed memory is filled with junk and used again.

use Pep\Compiler;
use Pep\Target;

require __DIR__ . '/../support.php';
require __DIR__ . '/../ports.php';

/** One connection. Every wait has an end, so a server that says nothing is a failure and no test that hangs. */
final class WebSocket
{
    public const string KEY = 'dGhlIHNhbXBsZSBub25jZQ==';

    /** @var resource */
    public $socket;
    public string $head = '';
    private string $got = '';

    /** @param array<string, ?string> $headers In place of the usual ones, or null to leave one out. */
    public function __construct(int $port, string $path, array $headers = [], string $behind = '', string $line = 'GET %s HTTP/1.1', int $room = 0)
    {
        $context = stream_context_create($room === 0 ? [] : ['socket' => ['so_rcvbuf' => $room]]);
        $this->socket = stream_socket_client("tcp://127.0.0.1:{$port}", $code, $problem, 5, STREAM_CLIENT_CONNECT, $context) ?: throw new RuntimeException($problem);
        $headers += ['Host' => 'localhost', 'Connection' => 'keep-alive, Upgrade', 'Upgrade' => 'WebSocket', 'Sec-WebSocket-Version' => '13', 'Sec-WebSocket-Key' => self::KEY];
        $lines = [sprintf($line, $path)];
        foreach ($headers as $name => $value) {
            $value === null || $lines[] = "{$name}: {$value}";
        }
        $this->send(implode("\r\n", $lines) . "\r\n\r\n" . $behind);
        while (!str_contains($this->head, "\r\n\r\n") && $this->more()) {
            $this->head .= $this->got;
            $this->got = '';
        }
        [$this->head, $this->got] = [...explode("\r\n\r\n", $this->head, 2), ''];
    }

    public function status(): int
    {
        return (int) substr($this->head, 9, 3);
    }

    public function header(string $name): ?string
    {
        return preg_match("/^{$name}: (.*)$/mi", str_replace("\r", '', $this->head), $found) === 1 ? $found[1] : null;
    }

    public static function frame(int $first, string $bytes = '', ?int $length = null, bool $isMasked = true): string
    {
        $length ??= strlen($bytes);
        $mask = random_bytes(4);
        $bit = $isMasked ? 128 : 0;
        $head = chr($first) . match (true) {
            $length < 126 => chr($bit | $length),
            $length < 65536 => chr($bit | 126) . pack('n', $length),
            default => chr($bit | 127) . pack('J', $length),
        };

        return $isMasked ? $head . $mask . ($bytes ^ str_repeat($mask, intdiv(strlen($bytes), 4) + 1)) : $head . $bytes;
    }

    public function send(string $bytes): void
    {
        for ($at = 0; $at < strlen($bytes); $at += $count) {
            $count = @fwrite($this->socket, substr($bytes, $at, 1 << 20));
            if ($count === false || $count === 0) {
                return;
            }
        }
    }

    public function text(string $text): void
    {
        $this->send(self::frame(0x81, $text));
    }

    private function more(float $seconds = 5): bool
    {
        [$read, $write, $except] = [[$this->socket], null, null];
        if (!stream_select($read, $write, $except, (int) $seconds, (int) (fmod($seconds, 1) * 1_000_000))) {
            return false;
        }
        $bytes = @fread($this->socket, 1 << 20);
        $this->got .= (string) $bytes;

        return $bytes !== '' && $bytes !== false;
    }

    /** The next frame as [first byte, bytes], `end` when the connection has ended, or `nothing`. */
    public function next(float $seconds = 5): array|string
    {
        while (true) {
            $there = strlen($this->got);
            $length = $there < 2 ? 0 : ord($this->got[1]);
            $wide = match ($length) { 126 => 2, 127 => 8, default => 0 };
            if ($there >= 2 + $wide) {
                $length = $wide === 0 ? $length : unpack($wide === 2 ? 'n' : 'J', $this->got, 2)[1];
                if ($there >= 2 + $wide + $length) {
                    $frame = [ord($this->got[0]), substr($this->got, 2 + $wide, $length)];
                    $this->got = substr($this->got, 2 + $wide + $length);

                    return $frame;
                }
            }
            if (!$this->more($seconds)) {
                return feof($this->socket) ? 'end' : 'nothing';
            }
        }
    }

    /** The code and the reason of a close, which has to be next, and whether the connection ends then. */
    public function closed(bool $answers = false): array
    {
        $frame = $this->next();
        if (!is_array($frame) || $frame[0] !== 0x88) {
            return [$frame];
        }
        if ($answers) {
            $this->send(self::frame(0x88, substr($frame[1], 0, 2)));
        }

        return [$frame[1] === '' ? 0 : unpack('n', $frame[1])[1], substr($frame[1], 2), $this->next()];
    }
}

$source = <<<'PEP'
    error Bad { at: int }

    fn note(text: string) { file.append("DIRECTORY/notes", text + "\n") catch { _ -> {} } }

    fn told(path: string, code: int, reason: string) { note("{path} {code} {reason}") }

    fn shown(message: http.Message): string {
        match message {
            Text { text } -> "text {text}"
            Bytes { bytes } -> "bytes {bytes.hex()}"
            Changed { count } -> "changed {count}"
            Nothing -> "nothing"
            Closed { code } -> "closed {code}"
        }
    }

    // Sends back all that comes.
    fn echo(request: http.Request, settings: http.SocketSettings): http.Response {
        http.socket(request, fn(socket) {
            while !program.stopping() {
                match http.receive(socket, 30) {
                    Text { text } -> http.sendText(socket, text)
                    Bytes { bytes } -> http.sendBytes(socket, bytes)
                    Changed -> {}
                    Nothing -> note("nothing {program.stopping()}")
                    Closed { code, reason } -> {
                        told(request.path, code, reason)
                        break
                    }
                }
            }
        }, settings)
    }

    // Everybody hears what one says, whichever worker has them.
    fn room(request: http.Request): http.Response {
        http.socket(request, fn(socket) {
            let mut seen = shared.count("room")
            http.sendText(socket, "{program.processId()}")
            while true {
                match http.receive(socket, 30, "room", seen) {
                    Text { text } -> {
                        shared.put("said", text, 60)
                        shared.add("room", 1, 60)
                    }
                    Bytes -> {}
                    Changed { count } -> {
                        seen = count
                        http.sendText(socket, shared.text("said") ?? "")
                    }
                    Nothing -> { if program.stopping() { break } }
                    Closed -> break
                }
            }
        })
    }

    // The same with every message, in order and once, and what was said before.
    fn posts(request: http.Request): http.Response {
        http.socket(request, fn(socket) {
            let mut seen = 0
            http.sendText(socket, "{program.processId()}")
            while !program.stopping() {
                match http.receive(socket, 30, "posts", seen) {
                    Text { text } -> shared.post("posts", text)
                    Changed { count } -> {
                        let new = shared.posts("posts", seen)
                        seen = count
                        for post in new {
                            http.sendText(socket, "{post.id} {post.text}")
                            seen = post.id
                        }
                    }
                    Closed -> break
                    _ -> {}
                }
            }
        })
    }

    fn handle(request: http.Request): http.Response {
        let path = request.path
        match path {
            "/hello" -> http.text("hello")
            "/files" -> http.text("{(file.list("/proc/self/fd") catch { _ -> [] }).len}")
            "/echo" -> echo(request, http.SocketSettings {})
            "/late" -> {
                time.sleep(0.05)
                echo(request, http.SocketSettings {})
            }
            "/small" -> echo(request, http.SocketSettings { most: 1000 })
            "/from" -> echo(request, http.SocketSettings { origins: ["https://shop.example", "http://localhost:3000"] })
            "/wrong-origin" -> echo(request, http.SocketSettings { origins: ["https://shop.example/"] })
            "/ping" -> echo(request, http.SocketSettings { ping: 1 })
            "/room" -> room(request)
            "/posts" -> posts(request)
            "/marked" -> {
                let mut response = echo(request, http.SocketSettings {})
                response.headers.push(http.Header { name: "X-Marked", value: "yes" })
                http.ended(response, fn(end, _) { note("ended {end}") })
            }
            "/status" -> http.Response { ...echo(request, http.SocketSettings {}), status: 200 }
            "/own" -> http.Response { status: 101 }
            "/return" -> http.socket(request, fn(socket) { http.sendText(socket, "one") })
            "/mistake" -> http.socket(request, fn(socket) { print(1 / (http.asked().path.len - 8)) })
            "/fail" -> http.socket(request, fn(_) { if path == "/fail" { fail Bad { at: 7 } } })
            "/close" -> http.socket(request, fn(socket) {
                http.closeSocket(socket, 4001, "bye")
                http.closeSocket(socket, 4002, "again")
                note("sent {http.sendText(socket, "never")}")
                while true { match http.receive(socket, 30) {
                    Closed { code } -> {
                        note("answer {code}")
                        break
                    }
                    _ -> {}
                } }
            })
            "/again" -> http.socket(request, fn(socket) { while true { http.receive(socket, 30) } })
            "/wait" -> http.socket(request, fn(socket) {
                let before = time.milliseconds()
                let first = http.receive(socket, 0)
                let second = http.receive(socket, 1)
                let took = time.milliseconds() - before
                http.sendText(socket, "{shown(first)} {shown(second)} {took >= 1000 && took < 2500}")
            })
            // Sends for as long as the client takes it.
            "/flood" -> http.socket(request, fn(socket) {
                let mut sent = 0
                let piece = "0123456789abcdef".repeat(65536)
                while sent < 64 && http.sendBytes(socket, piece) { sent += 1 }
                note("flood {sent}")
                match http.receive(socket, 5) {
                    Closed { code } -> note("flood closed {code}")
                    _ -> {}
                }
            })
            // Pieces of work that send, while this receives.
            "/pieces" -> http.socket(request, fn(socket) {
                let work = async.start(fn() { async.map(0..4, fn(i) {
                    for _ in 0..3 {
                        http.sendText(socket, "{i}".repeat(100000))
                        time.sleep(0.001)
                    }
                    0
                }).len })
                let message = http.receive(socket, 5)
                async.wait(work)
                http.sendText(socket, shown(message))
            })
            "/attempt" -> http.socket(request, fn(socket) {
                match async.attempt(fn() { shown(http.receive(socket, 30)) }, 0.1) {
                    Done { value } -> http.sendText(socket, value)
                    Mistake { cause } -> http.sendText(socket, "{cause}")
                }
                http.sendText(socket, shown(http.receive(socket, 5)))
            })
            // A send that waits, and what comes after it is right again.
            "/limited" -> http.socket(request, fn(socket) {
                let piece = "x".repeat(1048576)
                let outcome = async.attempt(fn() {
                    for _ in 0..64 { http.sendText(socket, piece) }
                    true
                }, 0.2)
                note(match outcome {
                    Done -> "done"
                    Mistake { cause } -> "{cause}"
                })
                http.sendText(socket, "the end")
            })
            // One receives, while the time of one who sends is over: then nobody else may receive either.
            "/one" -> http.socket(request, fn(socket) {
                let piece = "x".repeat(1048576)
                let first = async.start(fn() { shown(http.receive(socket, 30)) })
                match async.attempt(fn() {
                    for _ in 0..64 { http.sendText(socket, piece) }
                    true
                }, 0.2) {
                    Done -> note("sent")
                    Mistake -> {}
                }
                note(match async.attempt(fn() { shown(http.receive(socket, 1)) }) {
                    Done { value } -> value
                    Mistake { message } -> message
                })
                note(async.wait(first))
            })
            // Sends until it hears that the client has left, and only then asks what that has said.
            "/late-reader" -> http.socket(request, fn(socket) {
                time.sleep(0.1)
                for _ in 0..100 {
                    if !http.sendText(socket, "a") { break }
                    time.sleep(0.02)
                }
                let mut all: list<string> = []
                while true { match http.receive(socket, 5) {
                    Closed { code, reason } -> {
                        note("{all.join(", ")}, {code} {reason}")
                        break
                    }
                    Text { text } -> all.push("{text.slice(0, 5)} {text.len}")
                    _ -> all.push("other")
                } }
            })
            // Two messages are there at once, and the number changes between them.
            "/turns" -> http.socket(request, fn(socket) {
                let seen = shared.count("turns")
                let first = shown(http.receive(socket, 5, "turns", seen))
                let now = shared.add("turns", 1, 60)
                let second = shown(http.receive(socket, 5, "turns", seen))
                let third = shown(http.receive(socket, 5, "turns", now))
                http.sendText(socket, "{first}, {second == "changed {now}"}, {third}, {shown(http.receive(socket, 0, "turns", now))}")
            })
            // Never asks whether the server stops.
            "/deaf" -> http.socket(request, fn(socket) {
                let mut nothing = 0
                while true { match http.receive(socket, 30) {
                    Closed { code, reason } -> {
                        note("deaf {nothing} {code} {reason}")
                        break
                    }
                    Nothing -> { nothing += 1 }
                    _ -> {}
                } }
            })
            // Each piece of work hears anew that the server stops.
            "/attempts" -> http.socket(request, fn(socket) {
                let mut nothing = 0
                while true {
                    let said = match async.attempt(fn() { shown(http.receive(socket, 30)) }) {
                        Done { value } -> value
                        Mistake { message } -> message
                    }
                    if said == "nothing" { nothing += 1 }
                    if nothing > 100 || said.startsWith("closed") {
                        note("attempts {nothing} {said}")
                        break
                    }
                }
            })
            "/slow" -> http.socket(request, fn(socket) {
                http.sendText(socket, "0123456789".repeat(600000))
                note("slow {shown(http.receive(socket, 30))}")
            }, http.SocketSettings { ping: 1 })
            "/burst" -> http.socket(request, fn(socket) {
                while true { match http.receive(socket, 30) {
                    Closed { code, reason } -> {
                        note("burst {code} {reason}")
                        break
                    }
                    Text { text } -> {
                        http.sendText(socket, "0123456789".repeat(20000))
                        if text == "last" { http.closeSocket(socket) }
                    }
                    _ -> {}
                } }
            }, http.SocketSettings { ping: 1 })
            "/bad-text" -> http.socket(request, fn(socket) { http.sendText(socket, [255].fromBytes()) })
            _ -> http.Response { status: 404 }
        }
    }

    START
    PEP;

$start = static function (string $end, int $checking) use ($source, $directory): array {
    static $number = 0;
    $file = "{$directory}/server-" . ++$number;
    $program = (new Compiler(strtr($source, ['START' => $end, 'DIRECTORY' => $directory]), 'sockets.pep'))->with($checking, false)->compile();
    if (is_array($program)) {
        same('the server compiles', '', "{$program[0]->position->line}: {$program[0]->getMessage()}");
        exit(1);
    }
    file_put_contents($file, $program);
    chmod($file, 0o700);
    // It has an input that never ends, whatever this test has.
    // One processor is one worker, which some of these look at.
    $process = proc_open(['taskset', '-c', processors(), ...Target::command($file, [])], [0 => ['pipe', 'r'], 1 => ['file', "{$file}.log", 'a'], 2 => ['file', "{$file}.log", 'a']], $pipes);
    register_shutdown_function(static fn(): bool => proc_get_status($process)['running'] && proc_terminate($process, SIGKILL));

    return [$process, $file, $pipes];
};
$until = static function (callable $isSo, float $seconds = 5): bool {
    for ($end = microtime(true) + $seconds; !($is = $isSo()) && microtime(true) < $end;) {
        usleep(10_000);
    }

    return $is;
};
/** What the functions have written down so far, once there are so many lines. The answer to a close can take twice five seconds, when the client had not confirmed what came before it. */
$notes = static function (int $wanted = 1) use ($directory, $until): string {
    $read = static fn(): string => (string) @file_get_contents("{$directory}/notes");
    $until(static fn(): bool => substr_count($read(), "\n") >= $wanted, 12);
    $text = $read();
    @unlink("{$directory}/notes");

    return $text;
};
$frame = WebSocket::frame(...);
$close = static fn(int $code, string $reason = ''): string => WebSocket::frame(0x88, pack('n', $code) . $reason);

foreach (['as it is' => 0, 'with junk' => 2] as $how => $checking) {
    $port = free_port();
    [$process, $file, $input] = $start("http.serve(\"127.0.0.1:{$port}\", handle, http.Settings { log: true })?", $checking);
    $log = static fn(): string => (string) file_get_contents("{$file}.log");
    same("{$how}: the server starts", true, $until(static fn(): bool => str_contains($log(), 'http://')));
    $open = static fn(string $path, array $headers = [], string $behind = '', string $line = 'GET %s HTTP/1.1', int $room = 0): WebSocket => new WebSocket($port, $path, $headers, $behind, $line, $room);
    // All connections before have to be gone: they are counted in the worker itself.
    $files = static fn(): int => (int) (string) @file_get_contents("http://127.0.0.1:{$port}/files");
    // The first one that waits for a number makes the socket with which a worker is woken, and that stays.
    $first = $open('/room');
    $first->next();
    $first->send($close(1000));
    $first->closed();
    unset($first);
    $before = $files();

    // The handshake

    $socket = $open('/echo');
    same("{$how}: the handshake", [101, 's3pPLMBiTxaQ9kYGzzhZRbK+xOo=', 'websocket', 'Upgrade', null, null], [$socket->status(), $socket->header('Sec-WebSocket-Accept'), $socket->header('Upgrade'), $socket->header('Connection'), $socket->header('Content-Length'), $socket->header('Content-Type')]);
    foreach ([
        'no upgrade at all' => [426, ['Connection' => 'keep-alive', 'Upgrade' => null]],
        'another protocol' => [426, ['Upgrade' => 'h2c']],
        'several protocols' => [101, ['Upgrade' => 'h2c, WEBSOCKET']],
        'no word of it in Connection' => [400, ['Connection' => 'keep-alive']],
        'Connection in any case' => [101, ['Connection' => "close-not ,\tUPGRADE"]],
        'an old version' => [426, ['Sec-WebSocket-Version' => '8']],
        'no version' => [426, ['Sec-WebSocket-Version' => null]],
        'no key' => [400, ['Sec-WebSocket-Key' => null]],
        'a short key' => [400, ['Sec-WebSocket-Key' => base64_encode('short')]],
        'a key that is no base64' => [400, ['Sec-WebSocket-Key' => str_repeat('!', 24)]],
        'POST' => [400, ['Content-Length' => '0'], 'POST %s HTTP/1.1'],
        'HTTP/1.0' => [400, [], 'GET %s HTTP/1.0'],
    ] as $name => $case) {
        [$status, $headers, $line] = [...$case, 'GET %s HTTP/1.1'];
        $one = $open('/echo', $headers, line: $line);
        same("{$how}: {$name}", [$status, $status === 101 ? null : '13'], [$one->status(), $one->header('Sec-WebSocket-Version')]);
        $status === 101 && $one->send($close(1000));
    }
    foreach (['https://shop.example' => 101, 'HTTPS://SHOP.example' => 101, 'http://localhost:3000' => 101, 'https://shop.example.evil' => 403, 'null' => 403, '' => 403] as $origin => $status) {
        $one = $open('/from', ['Origin' => $origin === '' ? null : $origin]);
        same("{$how}: from {$origin}", $status, $one->status());
        $status === 101 && $one->send($close(1000));
    }
    same("{$how}: an answer that is none", [500, 500, 500, 101, 'yes'], [$open('/status')->status(), $open('/own')->status(), $open('/wrong-origin')->status(), ($one = $open('/marked'))->status(), $one->header('X-Marked')]);
    $one->send($close(1000));
    same("{$how}: which the log tells", [1, 1, 1], [substr_count($log(), 'The answer of `http.socket` was given the status 200.'), substr_count($log(), 'The status 101 is not one of 200 to 599.'), substr_count($log(), '`https://shop.example/` is no origin.')]);
    $one->next();
    usleep(50_000);
    $notes();

    // Messages

    foreach ([0, 1, 7, 8, 9, 125, 126, 127, 65535, 65536, 65537, 1048576] as $size) {
        $text = substr(str_repeat('0123456789abcdefghijklmnopqrstuvwxyz', intdiv($size, 36) + 1), 0, $size);
        $bytes = $size === 0 ? '' : random_bytes($size);
        $socket->send($frame(0x81, $text) . $frame(0x82, $bytes));
        same("{$how}: {$size} bytes", [true, true], [$socket->next() === [0x81, $text], $socket->next() === [0x82, $bytes]]);
    }
    $socket->send($frame(0x01, "caf\xC3") . $frame(0x89, 'still there?') . $frame(0x00, "\xA9 ") . $frame(0x8A, 'unasked') . $frame(0x00) . $frame(0x80, 'au lait') . $frame(0x81, 'next'));
    same("{$how}: parts with a ping between them", [[0x8A, 'still there?'], [0x81, 'café au lait'], [0x81, 'next']], [$socket->next(), $socket->next(), $socket->next()]);
    foreach (str_split($frame(0x01, 'slowly') . $frame(0x89, 'p') . $frame(0x80, str_repeat('.', 130))) as $byte) {
        $socket->send($byte);
        usleep(500);
    }
    same("{$how}: byte by byte", [[0x8A, 'p'], [0x81, 'slowly' . str_repeat('.', 130)]], [$socket->next(), $socket->next()]);
    $many = '';
    for ($i = 0; $i < 3000; $i++) {
        $many .= $frame(0x81, "message {$i}");
    }
    $socket->send($many);
    $isRight = true;
    for ($i = 0; $i < 3000 && $isRight; $i++) {
        $isRight = $socket->next() === [0x81, "message {$i}"];
    }
    same("{$how}: many at once", [true, 'hello'], [$isRight, file_get_contents("http://127.0.0.1:{$port}/hello")]);
    $socket->send($close(1000, 'done'));
    same("{$how}: the client closes", [[1000, '', 'end'], "/echo 1000 done\n"], [$socket->closed(), $notes()]);

    // What must not be

    foreach ([
        'no mask' => ['/echo', $frame(0x81, 'a', isMasked: false), 1002],
        'a reserved bit' => ['/echo', $frame(0xC1, 'a'), 1002],
        'another kind' => ['/echo', $frame(0x83, 'a'), 1002],
        'another kind for control' => ['/echo', $frame(0x8B, 'a'), 1002],
        'a ping in parts' => ['/echo', $frame(0x09, 'a'), 1002],
        'a long ping' => ['/echo', $frame(0x89, str_repeat('a', 126)), 1002],
        'the rest of nothing' => ['/echo', $frame(0x80, 'a'), 1002],
        'a message in another' => ['/echo', $frame(0x01, 'a') . $frame(0x81, 'b'), 1002],
        'a length that is too wide' => ['/echo', "\x81\xFE\x00\x05maskhello", 1002],
        'a negative length' => ['/echo', "\x82\xFF" . str_repeat("\xFF", 8) . 'mask', 1002],
        'no UTF-8' => ['/echo', $frame(0x81, "a\xFF"), 1007],
        'half a character' => ['/echo', $frame(0x01, "a\xC3") . $frame(0x80, ''), 1007],
        'too large' => ['/small', $frame(0x81, '', 1001), 1009],
        'too large in parts' => ['/small', $frame(0x01, str_repeat('a', 600)) . $frame(0x80, '', 401), 1009],
        'a huge one' => ['/small', $frame(0x82, '', PHP_INT_MAX), 1009],
        'a close with one byte' => ['/echo', $frame(0x88, 'a'), 1002],
        'a close with 1005' => ['/echo', $close(1005), 1002],
        'a close with 1006' => ['/echo', $close(1006), 1002],
        'a close with 999' => ['/echo', $close(999), 1002],
        'a close with 2999' => ['/echo', $close(2999), 1002],
        'a reason that is no UTF-8' => ['/echo', $close(1000, "\xFF"), 1007],
    ] as $name => [$path, $sent, $code]) {
        $one = $open($path);
        $one->send($sent);
        $closed = $one->closed();
        same("{$how}: {$name}", [$code, 'end', "{$path} {$code} "], [$closed[0], $closed[2] ?? null, preg_replace('/(?<=\d ).*\n/', '', $notes())]);
    }
    $one = $open('/small');
    $one->send($frame(0x81, str_repeat('a', 1000)) . $frame(0x01, str_repeat('b', 600)) . $frame(0x80, str_repeat('b', 400)));
    same("{$how}: as large as it may be", [1000, 1000], [strlen($one->next()[1]), strlen($one->next()[1])]);
    foreach ([[$close(3000, 'mine'), 3000, "/small 3000 mine\n"], [$frame(0x88), 0, "/small 1005 \n"]] as [$sent, $code, $noted]) {
        $one->send($sent);
        same("{$how}: the end with {$code}", [[$code, '', 'end'], $noted], [$one->closed(), $notes()]);
        $one = $open('/small');
    }

    // The end from here

    fclose($one->socket);
    same("{$how}: a client that disappears", "/small 1006 \n", $notes());
    $one = $open('/return');
    same("{$how}: the function is over", [[0x81, 'one'], [1000, '', 'end']], [$one->next(), $one->closed(true)]);
    $one = $open('/mistake');
    same("{$how}: a mistake", [[1011, '', 'end'], 1], [$one->closed(true), substr_count($log(), 'Division by zero.')]);
    $one = $open('/fail');
    same("{$how}: a failure", [[1011, '', 'end'], 1], [$one->closed(true), substr_count($log(), 'The function of this `http.socket` has failed: Bad { at: 7 }')]);
    $one = $open('/bad-text');
    same("{$how}: a text that is none", [[1011, '', 'end'], 1], [$one->closed(true), substr_count($log(), 'This text is not UTF-8')]);
    $one = $open('/close');
    same("{$how}: closed by the program", [[4001, 'bye', 'end'], "sent false\nanswer 4001\n"], [$one->closed(true), $notes(2)]);
    $one = $open('/again');
    $one->send($close(1000));
    same("{$how}: a loop that never ends", [[1000, '', 'end'], true], [$one->closed(), $until(static fn(): bool => str_contains($log(), '`http.receive` has given `Closed` for this socket already'))]);
    $one = $open('/return');
    $one->next();
    // Without an answer to the close it takes two seconds, and two more until this side is closed as well.
    $began = microtime(true);
    same("{$how}: no answer to a close", [1000, '', 'end'], $one->closed());
    same("{$how}: which is not waited for long", true, microtime(true) - $began < 5);
    $one = $open('/wait');
    same("{$how}: the time is over", [0x81, 'nothing nothing true'], $one->next());
    $one = $open('/attempt');
    same("{$how}: a time limit", [0x81, 'TimeOver'], $one->next());
    $one->text('later');
    same("{$how}: after which it goes on", [0x81, 'text later'], $one->next());

    // What came right behind the request is its first frames.

    foreach (['/echo', '/late'] as $path) {
        $one = $open($path, behind: $frame(0x81, 'early') . $frame(0x01, 'in ') . substr($rest = $frame(0x80, 'parts'), 0, 4));
        $one->send(substr($rest, 4));
        same("{$how}: early at {$path}", [[0x81, 'early'], [0x81, 'in parts']], [$one->next(), $one->next()]);
        $one->send($close(1000));
        $one->closed();
    }
    fwrite($both = stream_socket_client("tcp://127.0.0.1:{$port}"), "GET /hello HTTP/1.1\r\nHost: a\r\n\r\nGET /echo HTTP/1.1\r\nHost: a\r\nConnection: Upgrade\r\nUpgrade: websocket\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: " . WebSocket::KEY . "\r\n\r\n" . $frame(0x81, 'third') . $close(1000));
    stream_set_timeout($both, 5);
    same("{$how}: behind another request", 1, preg_match("~^HTTP/1.1 200 .*\r\n\r\nhelloHTTP/1.1 101 .*\r\n\r\n\x81\x05third\x88\x02\x03\xE8$~s", (string) stream_get_contents($both)));
    $notes(3);

    $one = $open('/turns');
    $one->send($frame(0x81, 'a') . $frame(0x82, 'b'));
    same("{$how}: messages and the number in turn", [0x81, 'text a, true, bytes 62, nothing'], $one->next());
    if ($checking === 0) {
        $one = $open('/close');
        $one->next();
        same("{$how}: a program that waits for the answer to its close", "sent false\nanswer 1006\n", $notes(2));
    }

    // One that asks and never reads: nobody can answer it, and that costs nothing.

    if (!measuringGuest()) {
        $one = $open('/echo', room: 16384);
        stream_set_blocking($one->socket, false);
        $sent = str_repeat($frame(0x81, str_repeat('a', 1_000_000)) . $frame(0x89, 'now?'), 12);
        for ($at = $still = 0; $at < strlen($sent) && $still < 30; $still = $count > 0 ? 0 : $still + 1) {
            $at += $count = (int) @fwrite($one->socket, substr($sent, $at, 1 << 20));
            usleep(10_000);
        }
        $pid = proc_get_status($process)['pid'];
        $worker = trim((string) file_get_contents("/proc/{$pid}/task/{$pid}/children"));
        // In hundredths of a second.
        $worked = static function () use ($worker): int {
            $stat = explode(' ', substr((string) strrchr((string) file_get_contents("/proc/{$worker}/stat"), ')'), 2));

            return (int) $stat[11] + (int) $stat[12];
        };
        $first = $worked();
        usleep(1_500_000);
        $took = $worked() - $first;
        same("{$how}: a ping that cannot be answered", [true, true], [$at < strlen($sent), $took < 20 ?: $took]);
        fclose($one->socket);
        $notes();
    }

    // The server asks whether somebody is there

    $one = $open('/ping');
    $asked = [$one->next()];
    $one->send($frame(0x8A));
    $asked[] = $one->next();
    same("{$how}: pings", [[0x89, ''], [0x89, '']], $asked);
    same("{$how}: a client that does not answer", ['end', "/ping 1006 The client did not answer a ping.\n"], [$one->next(), $notes()]);

    if ($checking === 0) {
        // One whose Linux has confirmed all, with the ping at its end, just before the second for the answer is over, and which comes to read that a little later. The
        // server counts from the whole second in which it has heard something last, on the same clock.
        $sleep = static function (float $until): void { usleep(max(0, (int) (($until - hrtime(true) / 1e9) * 1_000_000))); };
        $sleep($began = ceil(hrtime(true) / 1e9 + 0.1) + 0.05);
        $one = $open('/burst', room: 16384);
        $one->text('go');
        // The ping is there after one second, and the time for the answer over after two.
        $sleep($began + 1.5);
        $got = '';
        while (strlen($got) < 195_000 && ($piece = (string) fread($one->socket, 8192)) !== '') {
            $got .= $piece;
        }
        $sleep($began + 2.5);
        while (strlen($got) < 200_012 && ($piece = (string) fread($one->socket, 8192)) !== '') {
            $got .= $piece;
        }
        $one->send($frame(0x8A));
        same("{$how}: a client that comes late to the ping", ["\x89\0", [0x89, '']], [substr($got, 200_010), $one->next()]);
        // And one that says nothing after it has got all of it has only one second more, whatever its Linux confirms.
        $since = hrtime(true);
        same("{$how}: and is not there any more", ['end', "burst 1006 The client did not answer a ping.\n", true], [$one->next(), $notes(), hrtime(true) - $since < 1_700_000_000]);
        // The five seconds for the answer to a close are the same.
        $one = $open('/burst', room: 16384);
        $one->text('last');
        $sleep($began = hrtime(true) / 1e9 + 4.5);
        $got = '';
        while (strlen($got) < 195_000 && ($piece = (string) fread($one->socket, 8192)) !== '') {
            $got .= $piece;
        }
        $sleep($began + 1.5);
        $one->send($close(1000));
        same("{$how}: a client that comes late to the close", "burst 1000 \n", $notes());
        // One that reads all the time, but slowly, is there.
        $one = $open('/slow', room: 16384);
        $got = '';
        while (strlen($got) < 6_000_010 && ($piece = (string) fread($one->socket, 65536)) !== '') {
            $got .= $piece;
            // More than 1 MB in a second, and much less for the end, which only Linux still has to send.
            usleep((int) (strlen($piece) * (strlen($got) < 5_600_000 ? 0.6 : 12)));
        }
        $size = strlen($got);
        $one->send($close(1000));
        same("{$how}: a slow client gets all of a large message", [true, "slow closed 1000\n"], [$size >= 6_000_010 ?: $size, $notes()]);
    }

    // A client that does not read

    $one = $open('/flood', room: 16384);
    usleep(300_000);
    same("{$how}: a send waits for the client", ['', 'hello'], [(string) @file_get_contents("{$directory}/notes"), file_get_contents("http://127.0.0.1:{$port}/hello")]);
    // A ping is answered behind all that.
    $one->send($frame(0x89, 'now?'));
    $sizes = [];
    $isPong = false;
    for ($got = $one->next(); is_array($got) && $got[0] !== 0x88; $got = $one->next()) {
        $isPong = $isPong || $got === [0x8A, 'now?'];
        $got[0] === 0x82 && $sizes[] = strlen($got[1]);
        if (count($sizes) === 64 && $isPong) {
            $one->send($close(1000));
        }
    }
    same("{$how}: and all of it comes", [array_fill(0, 64, 1048576), true, "flood 64\nflood closed 1000\n"], [$sizes, $isPong, $notes(2)]);
    $one = $open('/flood', room: 16384);
    usleep(100_000);
    fclose($one->socket);
    same("{$how}: a client that leaves in the middle", [1, 1], [preg_match('/^flood \d\d?\nflood closed 1006\n$/', $noted = $notes(2)), (int) ($noted !== "flood 64\nflood closed 1006\n")]);
    $one = $open('/limited', room: 16384);
    same("{$how}: the time of a send is over", "TimeOver\n", $notes());
    $sizes = [];
    while (is_array($got = $one->next()) && $got !== [0x81, 'the end']) {
        $sizes[] = strlen($got[1]);
    }
    same("{$how}: which leaves no half message", [[0x81, 'the end'], true, [1048576]], [$got, count($sizes) < 64, array_values(array_unique($sizes))]);
    $one->closed(true);
    foreach ([[$close(4001, 'too late'), '4001 too late'], ['', '1006 ']] as [$last, $end]) {
        $one = $open('/late-reader');
        $one->send($frame(0x81, 'one') . $frame(0x81, str_repeat('two', 10000)) . $frame(0x01, 'thr') . $frame(0x80, 'ee') . $last);
        fclose($one->socket);
        same("{$how}: what a client said before it left, {$end}", "one 3, twotw 30000, three 5, {$end}\n", $notes());
    }
    $one = $open('/one', room: 16384);
    $noted = $notes();
    $one->send($frame(0x81, 'now'));
    while (is_array($got = $one->next()) && $got[0] !== 0x88) {
    }
    same("{$how}: only one receives", "Another piece of work waits in `http.receive` for this socket already. Only one can.\ntext now\n", $noted . $notes());
    $one = $open('/pieces');
    $got = [];
    for ($i = 0; $i < 12; $i++) {
        $got[] = $one->next()[1] ?? '';
        $i === 5 && $one->text('hey');
    }
    sort($got);
    $all = array_map(static fn(int $i): string => str_repeat((string) intdiv($i, 3), 100000), range(0, 11));
    same("{$how}: pieces of work", [true, [0x81, 'text hey']], [$got === $all, $one->next()]);
    $one->closed(true);

    // What a large message took does not stay with one that waits. With junk nothing goes back to Linux, so that it can be seen.

    if ($checking === 0 && !measuringGuest()) {
        $pid = proc_get_status($process)['pid'];
        $worker = trim((string) file_get_contents("/proc/{$pid}/task/{$pid}/children"));
        $resident = static fn(): int => (int) preg_replace('/.*VmRSS:\s+(\d+).*/s', '$1', (string) file_get_contents("/proc/{$worker}/status"));
        $sockets = [];
        for ($i = 0; $i < 7; $i++) {
            $sockets[] = $one = $open('/echo');
            $one->text(str_repeat('a', 1_000_000));
            $one->next();
            $i === 0 && $small = $resident();
        }
        same("{$how}: memory of large messages", true, $until(static fn(): bool => $resident() - $small < 2_000) ?: $resident() - $small);
        foreach ($sockets as $one) {
            $one->send($close(1000));
            $one->closed();
        }
        $notes(7);
    }

    // Nothing is left of them, whether they said goodbye or not.

    $sockets = [];
    for ($i = 0; $i < 50; $i++) {
        $sockets[] = $one = $open('/echo');
        $one->send($i % 3 === 0 ? $frame(0x01, 'half') : $frame(0x81, 'whole') . "\x81");
    }
    same("{$how}: fifty are open", true, $until(static fn(): bool => $files() >= $before + 50));
    unset($sockets, $one, $both, $socket);
    same("{$how}: no file is left", true, $until(static fn(): bool => $files() <= $before));
    $notes(50);

    // USR2: another version takes over, and the sockets of this one end with 1001.

    $one = $open('/echo');
    $busy = $open('/room');
    $busy->next();
    $pid = proc_get_status($process)['pid'];
    $child = static fn(): string => trim((string) @file_get_contents("/proc/{$pid}/task/{$pid}/children"));
    $old = $child();
    // Under an emulator there is no file to start again.
    if (!measuringGuest()) {
        posix_kill($pid, SIGUSR2);
        same("{$how}: another version", [[1001, '', 'end'], [1001, '', 'end'], "nothing true\n"], [$one->closed(true), $busy->closed(true), $notes()]);
        same("{$how}: the old one has gone", true, $until(static fn(): bool => !in_array($old, explode(' ', $child()), true)));
        $one = $open('/echo');
        $deaf = $open('/deaf');
        $attempts = $open('/attempts');
        $one->text('new');
        same("{$how}: which has sockets too", [0x81, 'new'], $one->next());
    }

    // TERM. This one says nothing any more.

    $began = microtime(true);
    posix_kill($pid, SIGTERM);
    same("{$how}: the server stops", 1001, $one->closed()[0]);
    measuringGuest() || same("{$how}: one that does not listen", [[1001, 'The server stops.', 'end'], [1001, 'The server stops.', 'end'], ['attempts 1 closed 1001', 'deaf 1 1001 The server stops.', 'nothing true']], [$deaf->closed(true), $attempts->closed(true), (static function (array $lines): array {
        sort($lines);

        return $lines;
    })(explode("\n", rtrim($notes(3))))]);
    same("{$how}: in time", [true, true], [$until(static fn(): bool => !proc_get_status($process)['running'], 10), microtime(true) - $began < 7]);
    same("{$how}: nothing went wrong otherwise", [0, 0], [substr_count($log(), 'The time to stop is over'), substr_count($log(), 'A worker ended by itself')]);
    same("{$how}: the log has a line for each", true, substr_count($log(), 'GET /echo 101 ') > 70);
    $notes();

    // Two workers: what one hears, the sockets of the other tell.

    [$process, $file, $input] = $start("let server = http.start(handle, http.Settings {}, 2)\nprint(server.address)\nprogram.line()", $checking);
    $log = static fn(): string => (string) file_get_contents("{$file}.log");
    $until(static fn(): bool => str_ends_with($log(), "\n"));
    $port = (int) substr((string) strrchr(rtrim($log()), ':'), 1);
    $sockets = [];
    for ($i = 0; $i < 60 && count($sockets) < 2; $i++) {
        $one = new WebSocket($port, '/room');
        $sockets[$one->next()[1]] ??= $one;
        usleep(2_000);
    }
    [$one, $other] = [...array_values($sockets), null, null];
    same("{$how}: two workers", 2, count($sockets));
    if ($other !== null) {
        $other->text('to all');
        same("{$how}: a message for all", [[0x81, 'to all'], [0x81, 'to all']], [$one->next(), $other->next()]);
        $one->text('and back');
        same("{$how}: and the other way", [[0x81, 'and back'], [0x81, 'and back']], [$one->next(), $other->next()]);
    }
    // Many messages at once from both, without a database.
    $sockets = [];
    for ($i = 0; $i < 60 && count($sockets) < 2; $i++) {
        $one = new WebSocket($port, '/posts');
        $sockets[$one->next()[1]] ??= $one;
        usleep(2_000);
    }
    same("{$how}: posts with two workers", 2, count($sockets));
    if (count($sockets) === 2) {
        [$one, $other] = array_values($sockets);
        for ($i = 0; $i < 40; $i++) {
            $one->text("one {$i}");
            $other->text("other {$i}");
        }
        $heard = [];
        foreach ([$one, $other, new WebSocket($port, '/posts')] as $n => $socket) {
            $n === 2 && $socket->next();
            for ($i = 0; $i < 80; $i++) {
                $heard[$n][] = $socket->next()[1] ?? '';
            }
        }
        same("{$how}: each post once and in order", range(1, 80), array_map(static fn(string $text): int => (int) $text, $heard[0]));
        same("{$how}: all hear the same, also one that comes later", [$heard[0], $heard[0]], [$heard[1], $heard[2]]);
        $from = static fn(string $who): array => array_values(array_filter(array_map(static fn(string $text): string => explode(' ', $text, 2)[1], $heard[0]), static fn(string $text): bool => str_starts_with($text, "{$who} ")));
        same("{$how}: nothing is lost", array_map(static fn(string $who): array => array_map(static fn(int $i): string => "{$who} {$i}", range(0, 39)), ['one', 'other']), [$from('one'), $from('other')]);
        same("{$how}: and no more comes", 'nothing', $one->next(0.2));
    }
    unset($sockets, $one, $other, $socket);
    proc_terminate($process, SIGKILL);
}

// Without a server nobody is there: a test of a handler sees the answer, and the function does not run.
modes('a socket without a server', <<<'PEP'
    fn chat(request: http.Request): http.Response { http.socket(request, fn(socket) { print(http.sendText(socket, "never")) }) }
    let asked = http.Request { head: "Connection: Upgrade\r\nUpgrade: websocket\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n" }
    let answer = chat(asked)
    print("{answer.status} {http.headerOf(answer, "Sec-WebSocket-Accept") ?? "none"} {answer.body.len}")
    print("{chat(http.Request {}).status} {chat(http.Request { ...asked, method: "POST" }).status}")
    PEP, "101 s3pPLMBiTxaQ9kYGzzhZRbK+xOo= 0\n426 400\n");
foreach ([
    'http.SocketSettings { most: 0 }' => 'The `most` of `http.SocketSettings` can be 1 to 104857600 bytes, which is 100 MB. This one is 0.',
    'http.SocketSettings { ping: 0 }' => 'The `ping` of `http.SocketSettings` can be 1 to 1800 seconds. This one is 0.',
    'http.SocketSettings { origins: ["shop.example"] }' => '`shop.example` is no origin. Write it as a browser does, like https://shop.example, without a `/` at its end.',
] as $settings => $problem) {
    same($settings, [1, "test.pep:1:14  {$problem}\n"], array_reverse(array_slice(program("let answer = http.socket(http.Request {}, fn(_) { }, {$settings})"), 1)));
}
