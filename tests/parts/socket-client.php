<?php

declare(strict_types=1);

// WebSockets that a program opens: http.openSocket. The other side is a server of Pep, or one in here with a port for each way to behave.

require __DIR__ . '/../support.php';
require __DIR__ . '/../authority.php';

$authority = new Authority($directory);
$root = $authority->make('/CN=Test Root', null, ['basicConstraints=critical,CA:true', 'keyUsage=critical,keyCertSign']);
$leaf = $authority->make('/CN=leaf', $root, ['basicConstraints=CA:false', 'keyUsage=digitalSignature', 'extendedKeyUsage=serverAuth', 'subjectAltName=DNS:localhost']);
$other = $authority->make('/CN=other', $root, ['basicConstraints=CA:false', 'keyUsage=digitalSignature', 'extendedKeyUsage=serverAuth', 'subjectAltName=DNS:else.example.com']);
$log = "{$directory}/log";
$note = static function (string $line) use ($log): void { file_put_contents($log, "{$line}\n", FILE_APPEND); };
/** What the servers have written down since the last time, once there are so many lines. */
$notes = static function (int $wanted = 1) use ($log): string {
    for ($end = microtime(true) + 5; substr_count((string) @file_get_contents($log), "\n") < $wanted && microtime(true) < $end;) {
        usleep(10_000);
    }
    $text = (string) @file_get_contents($log);
    file_put_contents($log, '');

    return $text;
};

/** A frame of a server, with its first byte as it is. */
$frame = static function (int $first, string $bytes = ''): string {
    $length = strlen($bytes);

    return chr($first) . match (true) { $length < 126 => chr($length), $length < 65536 => chr(126) . pack('n', $length), default => chr(127) . pack('J', $length) } . $bytes;
};
/** The head of the request. */
$head = static function ($socket): string {
    for ($head = ''; !str_ends_with($head, "\r\n\r\n") && ($line = fgets($socket)) !== false;) {
        $head .= $line;
    }

    return $head;
};
$header = static fn(string $head, string $name): ?string => preg_match("/^{$name}: (.*?)\r$/mi", $head, $found) === 1 ? $found[1] : null;
$accept = static fn(string $head): string => base64_encode(sha1($header($head, 'Sec-WebSocket-Key') . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
/** Reads the request and becomes a WebSocket. */
$greet = static function ($socket, string $more = '', string $behind = '') use ($head, $accept): string {
    $asked = $head($socket);
    fwrite($socket, "HTTP/1.1 101 Switching Protocols\r\nupgrade: WebSocket\r\nconnection: keep-alive, UPGRADE\r\nSec-WebSocket-Accept: {$accept($asked)}\r\n{$more}\r\n{$behind}");

    return $asked;
};
/** The next frame as [first byte, bytes, mask], or null at the end. */
$next = static function ($socket): ?array {
    $read = static fn(int $count): string => $count === 0 ? '' : (string) stream_get_contents($socket, $count);
    if (strlen($start = $read(2)) < 2) {
        return null;
    }
    $length = ord($start[1]);
    if ($length < 128) {
        return [ord($start[0]), 'without a mask', ''];
    }
    $length = match ($length) { 254 => unpack('n', $read(2))[1], 255 => unpack('J', $read(8))[1], default => $length - 128 };
    $mask = $read(4);
    $bytes = $read($length);

    return [ord($start[0]), $bytes ^ str_repeat($mask, intdiv(strlen($bytes), 4) + 1), $mask];
};
$told = static function ($socket) use ($next, $note): void {
    while (($got = $next($socket)) !== null && $got[0] !== 0x88) {
        $note(dechex($got[0]) . " {$got[1]}");
    }
    $note($got === null ? 'end' : 'close ' . (strlen($got[1]) < 2 ? '' : unpack('n', $got[1])[1] . substr($got[1], 2)));
};
$secure = static function ($socket, array $certificate): bool {
    stream_context_set_option($socket, 'ssl', 'local_cert', $certificate[0]);
    stream_context_set_option($socket, 'ssl', 'local_pk', $certificate[1]);

    return @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_3_SERVER) === true;
};
/** Sends back all that comes, up to the close. */
$echo = static function ($socket) use ($next, $frame, $note): void {
    while (($got = $next($socket)) !== null) {
        fwrite($socket, $frame($got[0] === 0x89 ? 0x8A : $got[0], $got[1]));
        if ($got[0] === 0x88) {
            break;
        }
    }
    $note($got === null ? 'gone' : 'closed');
};
$sends = static fn(string $bytes) => static function ($socket) use ($greet, $told, $bytes): void {
    $greet($socket);
    fwrite($socket, $bytes);
    $told($socket);
};
$servers = [
    'asked' => static function ($socket) use ($greet, $header, $note, $told): void {
        $asked = $greet($socket, "Sec-WebSocket-Protocol: b\r\n");
        $note(explode("\r\n", $asked)[0] . '|' . implode('|', array_map(static fn(string $name): string => $header($asked, $name) ?? '-', ['Host', 'Connection', 'Upgrade', 'Sec-WebSocket-Version', 'Sec-WebSocket-Protocol', 'Sec-WebSocket-Extensions', 'Authorization', 'X-Own', 'Content-Length'])) . '|' . strlen((string) base64_decode($header($asked, 'Sec-WebSocket-Key') ?? '', true)));
        $told($socket);
    },
    // What a server sends in parts, with a ping between them. All of it comes together with the head.
    'parts' => static function ($socket) use ($greet, $frame, $told): void {
        $greet($socket, '', $frame(0x81, 'early') . $frame(0x01, "caf\xC3") . $frame(0x89, 'you?') . $frame(0x00, "\xA9 ") . $frame(0x80, 'au lait') . $frame(0x02, 'ab') . substr($frame(0x80, 'cdef'), 0, 3));
        usleep(50_000);
        fwrite($socket, substr($frame(0x80, 'cdef'), 3) . $frame(0x88, pack('n', 3001) . 'done'));
        $told($socket);
    },
    'echo' => static function ($socket) use ($greet, $echo): void {
        $greet($socket);
        $echo($socket);
    },
    'masked' => $sends("\x81\x85maskhello"),
    'reserved' => $sends("\xC1\x01a"),
    'no text' => $sends("\x81\x02a\xFF"),
    'large' => $sends($frame(0x82, str_repeat('a', 1001))),
    'bad close' => $sends("\x88\x02" . pack('n', 1005)),
    'no code' => $sends("\x88\x00"),
    'wrong key' => static fn($socket) => $head($socket) && fwrite($socket, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: " . base64_encode(str_repeat('a', 20)) . "\r\n\r\n") && $note('gone'),
    'no upgrade' => static fn($socket) => fwrite($socket, 'HTTP/1.1 101 Switching Protocols' . "\r\nUpgrade: h2c\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: {$accept($head($socket))}\r\n\r\n") && $note('gone'),
    'extension' => static fn($socket) => $greet($socket, "Sec-WebSocket-Extensions: permessage-deflate\r\n") && $note('gone'),
    'other protocol' => static fn($socket) => $greet($socket, "Sec-WebSocket-Protocol: c\r\n") && $note('gone'),
    'refuses' => static fn($socket) => $head($socket) && fwrite($socket, "HTTP/1.1 401 Unauthorized\r\nContent-Length: 14\r\n\r\nWho are you?\r\n") && $note('gone'),
    'redirect' => static fn($socket) => $head($socket) && fwrite($socket, "HTTP/1.1 302 Found\r\nLocation: /else\r\nContent-Length: 0\r\n\r\n") && $note('gone'),
    'no http' => static fn($socket) => fwrite($socket, "220 mail.test\r\n") && $note('gone'),
    'closes' => static fn($socket) => $head($socket) && $note('gone'),
    'half' => static fn($socket) => $head($socket) && fwrite($socket, "HTTP/1.1 101 Switching") && $note('gone'),
    // Says nothing, not even an answer.
    'silent' => $told,
    // A WebSocket that answers nothing.
    'deaf' => static function ($socket) use ($greet, $next, $note): void {
        $greet($socket);
        for ($pings = 0; ($got = $next($socket)) !== null;) {
            $pings += $got === [0x89, '', $got[2]] ? 1 : 0;
        }
        $note("pings {$pings}");
    },
    // It asks and is asked.
    'pings' => static function ($socket) use ($greet, $next, $frame, $note): void {
        $greet($socket);
        $masks = [];
        for ($i = 0; $i < 3; $i++) {
            $got = $next($socket);
            $masks[] = $got[2];
            $got[0] === 0x89 && fwrite($socket, $frame(0x8A, $got[1]));
        }
        fwrite($socket, $frame(0x81, count(array_unique($masks)) . ' masks'));
        $note('ended ' . dechex($next($socket)[0]));
    },
    'disappears' => static function ($socket) use ($greet, $frame): void {
        $greet($socket, '', $frame(0x81, 'one') . "\x81\x05tw");
        usleep(50_000);
    },
    // Takes nothing for a while, and then all.
    'slow' => static function ($socket) use ($greet, $next, $frame, $note): void {
        $greet($socket);
        usleep(400_000);
        $sizes = [];
        while (($got = $next($socket)) !== null && $got[0] !== 0x88) {
            $sizes[] = strlen($got[1]) . ' ' . md5($got[1]);
        }
        fwrite($socket, $frame(0x88, $got[1] ?? ''));
        $note(implode(', ', $sizes));
    },
    // Says something and why it closes, and is gone.
    'leaves' => static function ($socket) use ($greet, $frame): void {
        $greet($socket);
        // Not together with the head, which is read already.
        usleep(50_000);
        fwrite($socket, $frame(0x81, 'one') . $frame(0x82, 'two') . $frame(0x88, pack('n', 4001) . 'too late'));
    },
    // Greets, and reads nothing for a while.
    'greets' => static function ($socket) use ($greet, $frame): void {
        $greet($socket);
        usleep(50_000);
        fwrite($socket, $frame(0x81, 'one'));
        usleep(1_500_000);
        while (!feof($socket) && fread($socket, 1 << 20) !== false) {
        }
    },
    // Reads nothing at all.
    'dead' => static function ($socket) use ($greet): void {
        $greet($socket);
        sleep(15);
    },
    'tls' => static function ($socket) use ($secure, $leaf, $greet, $echo, $note): void {
        if (!$secure($socket, $leaf)) {
            $note('no handshake');

            return;
        }
        $greet($socket);
        $echo($socket);
    },
    // Talks while it is talked to: 40 messages of 100,000 bytes each way.
    'tls busy' => static function ($socket) use ($secure, $leaf, $greet, $next, $frame, $note): void {
        $secure($socket, $leaf);
        $greet($socket);
        $sum = 0;
        for ($i = 0; $i < 20; $i++) {
            fwrite($socket, $frame(0x82, str_repeat(chr(65 + $i), 100_000)));
            $got = $next($socket);
            $sum += strlen(trim($got[1], chr(97 + $i)));
        }
        fwrite($socket, $frame(0x88, pack('n', 1000)));
        $note("wrong {$sum}");
    },
    'another host' => static fn($socket) => $note($secure($socket, $other) ? 'handshake' : 'no handshake'),
];
$listeners = $ports = [];
foreach ($servers as $name => $_) {
    $listeners[$name] = stream_socket_server('tcp://127.0.0.1:0', $code, $problem) ?: throw new RuntimeException($problem);
    $ports[$name] = (int) substr((string) strrchr((string) stream_socket_get_name($listeners[$name], false), ':'), 1);
}
$pid = pcntl_fork();
if ($pid === 0) {
    // Nothing of what the parent does at its end.
    $leave = static function (): never { posix_kill(getmypid(), SIGKILL); exit; };
    pcntl_signal(SIGCHLD, SIG_IGN);
    $parent = posix_getppid();
    while (posix_getppid() === $parent) {
        [$ready, $write, $except] = [$listeners, [], []];
        if (!@stream_select($ready, $write, $except, 1)) {
            continue;
        }
        foreach ($ready as $name => $listener) {
            $socket = @stream_socket_accept($listener, 0);
            if ($socket !== false && pcntl_fork() === 0) {
                array_map(fclose(...), $listeners);
                stream_set_timeout($socket, 20);
                $servers[$name]($socket);
                @fclose($socket);
                $leave();
            }
            $socket !== false && fclose($socket);
        }
    }
    $leave();
}
array_map(fclose(...), $listeners);
register_shutdown_function(static fn() => posix_kill($pid, SIGKILL));

$helpers = <<<'PEP'
    fn shown(message: http.Message): string {
        match message {
            Text { text } -> "text {if text.len > 60 { "{text.len}" } else { text }}"
            Bytes { bytes } -> "bytes {if bytes.len > 60 { "{bytes.len}" } else { bytes }}"
            Changed { count } -> "changed {count}"
            Nothing -> "nothing"
            Closed { code, reason } -> "closed {code} {reason}"
        }
    }
    fn open(url: string, ping: int = 20): http.Socket fails http.Failed { http.openSocket(http.Call { url, trust: "TRUST", limit: 1000, seconds: 1 }, ping)? }
    fn said(work: fn(): http.Socket fails http.Failed): string {
        let socket = work() catch { http.Failed { reason, problem, tries } -> return "{reason} {tries}: {problem}" }
        http.closeSocket(socket)
        "a socket"
    }
    fn files(): int { (file.list("/proc/self/fd") catch { _ -> [] }).len }
    fn echo(request: http.Request): http.Response {
        http.socket(request, fn(socket) {
            while true { match http.receive(socket, 30) {
                Text { text } -> {
                    if text == "bye" { http.closeSocket(socket, 4001, "as you like") } else { http.sendText(socket, text) }
                }
                Bytes { bytes } -> http.sendBytes(socket, bytes)
                Nothing -> { if program.stopping() { break } }
                Closed { code, reason } -> {
                    shared.put("closed", "{code} {reason}", 60)
                    break
                }
                _ -> {}
            } }
        }, http.SocketSettings { most: 2000000 })
    }

    PEP;
$with = static function (string $source) use ($ports, $root, $helpers): string {
    $source = str_replace('TRUST', $root[0], $helpers . $source);

    return (string) preg_replace_callback('/PORT\(([a-z ]+)\)/', static fn(array $found): string => (string) $ports[$found[1]], $source);
};

// With a server of Pep, in every mode: the script waits with poll here.

modes('a client and a server', $with(<<<'PEP'
    fn handle(request: http.Request): http.Response { if request.path == "/echo" { echo(request) } else { http.Response { status: 404, body: "There is nothing.\n" } } }
    let server = http.start(handle)
    let before = files()
    let socket = http.openSocket(http.Call { url: server.address.replace("http://", "ws://") + "/echo" })?
    let mut wrong = 0
    for size in [0, 1, 7, 8, 125, 126, 127, 65521, 65522, 65523, 65535, 65536, 65537, 1048576] {
        let text = "0123456789abcdefghijklmnopqrstuvwxyz".repeat(size / 36 + 1).slice(0, size)
        http.sendText(socket, text)
        match http.receive(socket, 5) {
            Text { text: got } -> { if got != text { wrong += 1 } }
            _ -> { wrong += 100 }
        }
        http.sendBytes(socket, text + [255].fromBytes())
        match http.receive(socket, 5) {
            Bytes { bytes } -> { if bytes != text + [255].fromBytes() { wrong += 1 } }
            _ -> { wrong += 100 }
        }
    }
    print("wrong {wrong}, {files() - before} file, {shown(http.receive(socket, 0))}")
    http.closeSocket(socket, 4000, "enough")
    print("{http.sendText(socket, "no")} {shown(http.receive(socket, 1))}, {files() - before} files")
    for _ in 0..300 { if shared.text("closed") == none { time.sleep(0.01) } }
    print(shared.text("closed") ?? "none")
    http.closeSocket(socket)
    let second = http.openSocket(http.Call { url: server.address + "/echo" })?
    http.sendText(second, "bye")
    print(shown(http.receive(second, 5)))
    print(said(fn() { http.openSocket(http.Call { url: server.address + "/other" })? }))
    print("{files() - before} files")
    match async.attempt(fn() { shown(http.receive(socket, 1)) }) {
        Done { value } -> print(value)
        Mistake { message } -> print(message)
    }
    PEP), "wrong 0, 1 file, nothing\nfalse closed 4000 , 0 files\n4000 enough\nclosed 4001 as you like\nAnswer 1: The server answered with the status 404, and not with a WebSocket. It says: There is nothing.\n0 files\n`http.receive` has given `Closed` for this socket already, and nothing comes after that. Leave the loop there, with `break`.\n");

// How it begins

$notes(0);
[$output, $errors] = program($with(<<<'PEP'
    let socket = http.openSocket(http.Call { url: "WS://localhost:PORT(asked)/a?b=c", query: ["d": "e f"], token: "secret", headers: [http.Header { name: "Sec-WebSocket-Protocol", value: "a, b" }, http.Header { name: "X-Own", value: "yes" }] })?
    print(socket.protocol)
    http.sendText(socket, "hello")
    http.closeSocket(socket, 1001)
    print(shown(http.receive(socket, 1)))
    PEP));
same('what it asks', ["b\nclosed 1006 \n", '', "GET /a?b=c&d=e%20f HTTP/1.1|localhost:{$ports['asked']}|Upgrade|websocket|13|a, b|-|Bearer secret|yes|-|16\n81 hello\nclose 1001\n"], [$output, $errors, $notes(3)]);
[$output, $errors] = program($with(<<<'PEP'
    let before = files()
    print(said(fn() { open("ws://127.0.0.1:PORT(wrong key)")? }))
    print(said(fn() { open("ws://127.0.0.1:PORT(no upgrade)")? }))
    print(said(fn() { open("ws://127.0.0.1:PORT(extension)")? }))
    print(said(fn() { open("ws://127.0.0.1:PORT(other protocol)")? }))
    print(said(fn() { open("ws://127.0.0.1:PORT(refuses)")? }))
    print(said(fn() { open("ws://127.0.0.1:PORT(redirect)")? }))
    print(said(fn() { open("ws://127.0.0.1:PORT(no http)")? }))
    print(said(fn() { open("ws://127.0.0.1:PORT(closes)")? }))
    print(said(fn() { open("ws://127.0.0.1:PORT(half)")? }))
    print(said(fn() { open("ws://127.0.0.1:PORT(silent)")? }))
    print(said(fn() { open("wss://localhost:PORT(another host)")? }))
    print(said(fn() { open("wss://127.0.0.1:PORT(no http)")? }))
    print(said(fn() { open("ws://127.0.0.1:1")? }))
    print(said(fn() { open("ftp://a")? }))
    print(said(fn() { open("ws://a b")? }))
    print(said(fn() { http.openSocket(http.Call { url: "ws://a", headers: [http.Header { name: "Sec-WebSocket-Key", value: "a" }] })? }))
    print(files() - before)
    PEP));
same('how it can fail', [<<<'TEXT'
    Answer 1: The `Sec-WebSocket-Accept` of the server is not right for this request.
    Answer 1: The server wants to speak something else than WebSocket.
    Answer 1: The server uses an extension that nobody has asked for.
    Answer 1: The server has chosen a protocol that nobody has asked for.
    Answer 1: The server answered with the status 401, and not with a WebSocket. It says: Who are you?
    Answer 1: The server answered with the status 302, and not with a WebSocket.
    Answer 1: The answer of the server is not HTTP.
    Connection 1: The server closed the connection without an answer.
    Answer 1: The connection ended before the answer was complete.
    Time 1: There was no complete answer within 1 seconds.
    Certificate 1: The certificate of localhost is not trusted: it is for `else.example.com`.
    Connection 1: What answers there does not speak TLS.
    Connection 1: Nothing listens at 127.0.0.1 on port 1.
    Call 0: The address of a WebSocket starts with wss:// or ws://, and this one is `ftp://a`.
    Call 0: There is no host in this address, or one that cannot be.
    Call 0: Pep writes the header `Sec-WebSocket-Key` itself.
    0

    TEXT, ''], [$output, $errors]);
foreach ([
    'http.openSocket(http.Call { url: "ws://a", method: "POST" })' => 'A call for `http.openSocket` has no `method`, no `body`, `form` or `uploads`, no `retries` and no `follow`.',
    'http.openSocket(http.Call { url: "ws://a", limit: 0 })' => 'The `limit` of a call for `http.openSocket` is how many bytes a message can have, 1 to 104857600. This one is 0.',
    'http.openSocket(http.Call { url: "ws://a" }, 0)' => 'The `ping` of `http.openSocket` can be 1 to 1800 seconds. This one is 0.',
] as $source => $problem) {
    same($source, [1, "test.pep:1:14  {$problem}\n"], array_reverse(array_slice(program("let socket = {$source}?"), 1)));
}

// What comes, and what must not

$notes(0);
[$output, $errors] = program($with(<<<'PEP'
    let before = files()
    let parts = open("ws://127.0.0.1:PORT(parts)")?
    for _ in 0..4 { print(shown(http.receive(parts, 3))) }
    for port in [PORT(masked), PORT(reserved), PORT(no text), PORT(large), PORT(bad close), PORT(no code)] {
        let socket = open("ws://127.0.0.1:{port}")?
        print(shown(http.receive(socket, 3)))
        time.sleep(0.05)
    }
    let gone = open("ws://127.0.0.1:PORT(disappears)")?
    print("{shown(http.receive(gone, 3))}, {shown(http.receive(gone, 3))}, {http.sendText(gone, "a")}")
    print(files() - before)
    PEP));
same('what a server sends', ["text early\ntext café au lait\nbytes abcdef\nclosed 3001 done\nclosed 1002 A frame of a server has no mask.\nclosed 1002 A reserved bit is set.\nclosed 1007 A text is not UTF-8.\nclosed 1009 A message is larger than what is taken here.\nclosed 1002 A close has a wrong code.\nclosed 1005 \ntext one, closed 1006 , false\n0\n", ''], [$output, $errors]);
same('what it hears', "8a you?\nclose 3001\nclose 1002A frame of a server has no mask.\nclose 1002A reserved bit is set.\nclose 1007A text is not UTF-8.\nclose 1009A message is larger than what is taken here.\nclose 1002A close has a wrong code.\nclose \n", $notes(8));

// The time, pings, and a server that takes nothing for a while. Once as a script, which waits with poll, and once as a piece of work, which has a loop.

foreach (['a script' => ['', ''], 'a piece of work' => ["let work = async.start(fn() {\n", "\ntrue\n})\nlet result = async.wait(work)?\n"]] as $how => [$start, $end]) {
    $notes(0);
    [$output, $errors] = program($with('let before = files()' . "\n" . $start . <<<'PEP'
        let pings = open("ws://127.0.0.1:PORT(pings)", 1)?
        let since = time.milliseconds()
        print("{shown(http.receive(pings, 1))} {time.milliseconds() - since < 2100}")
        http.sendText(pings, "a")
        http.sendText(pings, "b")
        print(shown(http.receive(pings, 5)))
        http.closeSocket(pings)
        let deaf = open("ws://127.0.0.1:PORT(deaf)", 1)?
        let from = time.milliseconds()
        print("{shown(http.receive(deaf, 10))} {time.milliseconds() - from < 3500}")
        let slow = open("ws://127.0.0.1:PORT(slow)")?
        for i in 0..3 { http.sendBytes(slow, "0123456789".repeat(300000 + i)) }
        http.closeSocket(slow)
        print(shown(http.receive(slow, 1)))
        PEP . $end . "\nprint(files() - before)"));
    // The loop has a file of its own.
    $output = preg_replace('/\n-?\d+\n$/', "\n", $output);
    same("{$how}: time", ["nothing true\ntext 3 masks\nclosed 1006 The server did not answer a ping. true\nclosed 1000 \n", ''], [$output, $errors]);
    $sizes = implode(', ', array_map(static fn(int $i): string => (3_000_000 + $i * 10) . ' ' . md5(str_repeat('0123456789', 300_000 + $i)), [0, 1, 2]));
    same("{$how}: what the servers saw", "ended 88\npings 1\n{$sizes}\n", $notes(3));
}

// A server that leaves, and one that does not read

[$output, $errors] = program($with(<<<'PEP'
    let socket = open("ws://127.0.0.1:PORT(leaves)")?
    time.sleep(0.2)
    let mut sent = 0
    while http.sendText(socket, "a") {
        sent += 1
        time.sleep(0.05)
    }
    print("{sent < 20} {shown(http.receive(socket, 5))}, {shown(http.receive(socket, 5))}, {shown(http.receive(socket, 5))}")
    PEP));
same('what a server said before it left', ["true text one, bytes two, closed 4001 too late\n", ''], [$output, $errors]);
$worked = static fn(): float => ($usage = getrusage(1))['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'] + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1e6;
$before = $worked();
[$output, $errors] = program($with(<<<'PEP'
    let socket = open("ws://127.0.0.1:PORT(greets)")?
    time.sleep(0.2)
    let since = time.milliseconds()
    http.sendBytes(socket, "x".repeat(12000000))
    http.sendText(socket, "b")
    print("{time.milliseconds() - since > 1000}")
    PEP));
same('waiting for room costs nothing', ["true\n", '', true], [$output, $errors, ($took = $worked() - $before) < 0.5 ?: $took]);
[$output, $errors] = program($with(<<<'PEP'
    let socket = open("ws://127.0.0.1:PORT(dead)")?
    let since = time.milliseconds()
    http.sendBytes(socket, "x".repeat(12000000))
    let first = async.start(fn() { shown(http.receive(socket, 60)) })
    time.sleep(0.1)
    match async.attempt(fn() { http.sendText(socket, "b") }, 0.2) {
        Done -> print("sent")
        Mistake { cause } -> print("{cause}")
    }
    match async.attempt(fn() { shown(http.receive(socket, 1)) }) {
        Done { value } -> print(value)
        Mistake { message } -> print(message)
    }
    let other = open("ws://127.0.0.1:PORT(dead)")?
    http.sendBytes(other, "x".repeat(12000000))
    let from = time.milliseconds()
    // Somebody else waits here, who hears it, and nobody there.
    http.closeSocket(socket)
    print(time.milliseconds() - from < 1000)
    http.closeSocket(other)
    print("{async.wait(first)} {shown(http.receive(other, 1))}")
    let took = time.milliseconds() - from
    print(if took > 4900 && took < 7000 { "in time" } else { "{took}" })
    PEP));
$end = 'closed 1006 The server did not take what was sent.';
same('one receives, and five seconds for a close', ["TimeOver\nAnother piece of work waits in `http.receive` for this socket already. Only one can.\ntrue\n{$end} {$end}\nin time\n", ''], [$output, $errors]);

// TLS

$notes(0);
modes('over TLS', $with(<<<'PEP'
    let socket = http.openSocket(http.Call { url: "wss://localhost:PORT(tls)/", trust: "TRUST" })?
    for size in [0, 5, 16384, 70000, 1000000] {
        let text = "x".repeat(size)
        http.sendText(socket, text)
        print(shown(http.receive(socket, 5)))
    }
    print(shown(http.receive(socket, 0)))
    http.closeSocket(socket, 3000, "bye")
    print(shown(http.receive(socket, 1)))
    PEP), "text \ntext xxxxx\ntext 16384\ntext 70000\ntext 1000000\nnothing\nclosed 3000 bye\n");
same('over TLS: all closed', str_repeat("closed\n", 6), $notes(6));
[$output, $errors] = program($with(<<<'PEP'
    let socket = http.openSocket(http.Call { url: "wss://localhost:PORT(tls busy)/", trust: "TRUST" })?
    let sent = async.start(fn() {
        let letters = "abcdefghijklmnopqrst"
        for i in 0..20 { http.sendText(socket, letters.slice(i, i + 1).repeat(100000)) }
        time.milliseconds()
    })
    let mut right = 0
    while true { match http.receive(socket, 5) {
        Bytes { bytes } -> { if bytes == "ABCDEFGHIJKLMNOPQRST".slice(right, right + 1).repeat(100000) { right += 1 } }
        Closed { code } -> {
            print("{right} {code}")
            break
        }
        _ -> print("other")
    } }
    async.wait(sent)
    PEP));
same('one sends while another receives, over TLS', ["20 1000\n", '', "wrong 0\n"], [$output, $errors, $notes()]);

// A server that sends messages of TLS: some between what it says are right, and without end they are not. PHP cannot send those, but openssl does for each line with a K.

$keys = static function (string $source, array $says) use ($leaf, $with, $directory): array {
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($listener, false), ':'), 1);
    fclose($listener);
    $server = proc_open(['openssl', 's_server', '-accept', "127.0.0.1:{$port}", '-cert', $leaf[0], '-key', $leaf[1], '-tls1_3', '-naccept', '1'], [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
    for ($said = ''; !str_contains($said, 'ACCEPT') && ($line = fgets($pipes[1])) !== false;) {
        $said .= $line;
    }
    file_put_contents("{$directory}/keys.pep", $with(str_replace('KEYS', (string) $port, $source)));
    $client = proc_open([PHP_BINARY, '-n', (string) realpath(__DIR__ . '/../../bin/pep'), 'run', "{$directory}/keys.pep"], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]], $out);
    stream_set_blocking($pipes[1], false);
    for ($end = microtime(true) + 10; !str_contains($said, 'GO') && !preg_match('/Sec-WebSocket-Key: .*\r\n\r\n/s', $said) && microtime(true) < $end; usleep(5_000)) {
        $said .= stream_get_contents($pipes[1]);
    }
    $key = preg_match('/Sec-WebSocket-Key: (\S+)/', $said, $found) === 1 ? $found[1] : '';
    foreach ([...$key === '' ? [] : ["HTTP/1.1 101 x\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: " . base64_encode(sha1("{$key}258EAFA5-E914-47DA-95CA-C5AB0DC85B11", true)) . "\r\n\r\n"], ...$says] as $one) {
        @fwrite($pipes[0], $one);
        // It looks for a command only at the start of what it reads.
        usleep(4_000);
        stream_get_contents($pipes[1]);
    }
    $output = (string) stream_get_contents($out[1]);
    proc_terminate($server);
    proc_close($client);

    return [$output];
};
$many = static fn(int $count): array => array_fill(0, $count, "K\n");
$source = <<<'PEP'
    let socket = http.openSocket(http.Call { url: "wss://localhost:KEYS/", trust: "TRUST" })?
    for _ in 0..3 {
        let message = shown(http.receive(socket, 3))
        print(message)
        if message.startsWith("closed") { break }
        http.sendText(socket, "got it")
    }
    PEP;
same('new keys now and then', ["text one\ntext two\nclosed 1000 \n"], $keys($source, [...$many(20), $frame(0x81, 'one'), ...$many(20), $frame(0x81, 'two'), "K\n", $frame(0x88, pack('n', 1000))]));
same('new keys without end', ["text one\nclosed 1006 The server sends messages of TLS without end, and no data.\n"], $keys($source, [$frame(0x81, 'one'), ...$many(50)]));
same('new keys without end, for net', ["one\nConnection: The server sends messages of TLS without end, and no data.\n"], $keys(<<<'PEP'
    let server = net.connect("127.0.0.1", KEYS)?
    net.secure(server, "localhost", true, "TRUST")?
    net.write(server, "GO\n")?
    print(net.readLine(server)? ?? "none")
    net.readLine(server, 1000, 3) catch { net.Failed { reason, problem } -> {
        print("{reason}: {problem}")
        program.exit(0)
    } }
    print("nothing")
    PEP, ["one\n", ...$many(50)]));

// Whose it is, and what is given back

$notes(0);
[$output, $errors] = program($with(<<<'PEP'
    fn handle(request: http.Request): http.Response {
        match request.path {
            "/files" -> http.text("{files()}")
            "/echo" -> echo(request)
            // Never closes it.
            "/open" -> {
                let socket = open("ws://127.0.0.1:PORT(echo)") catch { http.Failed { problem } -> return http.text(problem) }
                http.sendText(socket, "from a request")
                http.text(shown(http.receive(socket, 5)))
            }
            "/wait" -> {
                let socket = open("ws://127.0.0.1:PORT(echo)") catch { http.Failed { problem } -> return http.text(problem) }
                http.text(shown(http.receive(socket, 1)))
            }
            "/changed" -> {
                let socket = open("ws://127.0.0.1:PORT(echo)") catch { http.Failed { problem } -> return http.text(problem) }
                http.text(shown(http.receive(socket, 5, "number", 0)))
            }
            // What it has sent goes out also when it says nothing more.
            "/large" -> {
                let socket = open("ws://127.0.0.1:PORT(slow)") catch { http.Failed { problem } -> return http.text(problem) }
                http.sendBytes(socket, "0123456789".repeat(900000))
                http.text("sent")
            }
            // A mistake in the middle, and one that an attempt has opened.
            "/mistake" -> {
                let outcome = async.attempt(fn() {
                    let socket = open("ws://127.0.0.1:PORT(echo)")?
                    http.sendText(socket, "{1 / request.body.len}")
                }) catch { _ -> return http.text("failed") }
                match outcome {
                    Done -> http.text("done")
                    Mistake -> http.text("{files()}")
                }
            }
            "/limit" -> {
                let socket = open("ws://127.0.0.1:PORT(echo)") catch { http.Failed { problem } -> return http.text(problem) }
                let outcome = async.attempt(fn() { shown(http.receive(socket, 5)) }, 0.1)
                http.sendText(socket, "still")
                let how = match outcome {
                    Done { value } -> value
                    Mistake { cause } -> "{cause}"
                }
                http.text("{how} {shown(http.receive(socket, 5))}")
            }
            _ -> http.text("hello")
        }
    }
    let server = http.start(handle)
    let get = fn(path: string): string { (http.get(server.address + path) catch { http.Failed { problem } -> return problem }).body }
    // The first one that waits for a number makes a socket that stays.
    shared.add("number", 1, 60)
    print(get("/changed"))
    shared.forget("number")
    // Its socket says goodbye for a moment after the answer, as do all that come now.
    let mut before = get("/files")
    for _ in 0..20 {
        time.sleep(0.02)
        if get("/files").toInt() != before.toInt() { before = get("/files") }
    }
    print(get("/open"))
    let work = async.start(fn() { get("/wait") })
    time.sleep(0.1)
    let since = time.milliseconds()
    print("{get("/hello")} {time.milliseconds() - since < 500}")
    print(async.wait(work))
    let changed = async.start(fn() { get("/changed") })
    time.sleep(0.1)
    shared.add("number", 7, 60)
    print(async.wait(changed))
    time.sleep(0.2)
    print(get("/mistake") == before)
    print(get("/limit"))
    let from = time.milliseconds()
    print("{get("/large")} {time.milliseconds() - from < 350}")
    let mut now = get("/files")
    for _ in 0..200 {
        if now == before { break }
        time.sleep(0.02)
        now = get("/files")
    }
    print(now == before)
    PEP));
same('in the requests of a server', ["changed 1\ntext from a request\nhello true\nnothing\nchanged 7\ntrue\nTimeOver text still\nsent true\ntrue\n", ''], [$output, $errors]);
same('which say goodbye', str_repeat("closed\n", 6) . '9000000 ' . md5(str_repeat('0123456789', 900_000)) . "\n", $notes(7));

// In the function of a connection, whose work is a task as a request is.

$folder = files(['relay.pep' => $with(<<<'PEP'
    fn ask(text: string): string {
        let socket = open("ws://127.0.0.1:PORT(echo)") catch { http.Failed { problem } -> return problem }
        http.sendText(socket, text)
        shown(http.receive(socket, 5))
    }
    fn talk(connection: net.Connection) {
        net.write(connection, ask(net.readLine(connection) catch { _ -> return } ?? "") + "\n") catch { _ -> {} }
    }
    print("ready")
    net.serve(program.args()[0], talk)?
    PEP)]);
$listener = stream_socket_server('tcp://127.0.0.1:0');
$address = (string) stream_socket_get_name($listener, false);
fclose($listener);
$process = proc_open([PHP_BINARY, '-n', (string) realpath(__DIR__ . '/../../bin/pep'), 'run', "{$folder}/relay.pep", $address], [['pipe', 'r'], ['file', "{$folder}/out", 'w'], ['file', "{$folder}/out", 'a']], $pipes);
for ($end = microtime(true) + 10; ($socket = @stream_socket_client("tcp://{$address}")) === false && microtime(true) < $end;) {
    usleep(20_000);
}
if ($socket !== false) {
    stream_set_timeout($socket, 10);
    fwrite($socket, "hello\n");
}
same('in a connection of net.serve', "text hello\n", $socket === false ? file_get_contents("{$folder}/out") : fgets($socket));
proc_terminate($process);
same('which says goodbye too', "closed\n", $notes());

// In a test, which is what most need it for.

$folder = files(['chat.pep' => $with(<<<'PEP'
    test "the server answers" {
        let server = http.start(echo)
        let socket = http.openSocket(http.Call { url: server.address })?
        http.sendText(socket, "hello")
        assert shown(http.receive(socket, 5)) == "text hello"
        http.closeSocket(socket)
        assert shown(http.receive(socket, 5)) == "closed 1000 "
    }
    test "the server stops" {
        let server = http.start(echo)
        let socket = http.openSocket(http.Call { url: server.address })?
        http.sendText(socket, "hello")
        assert shown(http.receive(socket, 5)) == "text hello"
        let stopped = async.start(fn() { shown(http.receive(socket, 5)) })
        http.stop(server)
        assert async.wait(stopped) == "closed 1001 "
    }
    test "a socket that stays open" {
        let server = http.start(echo)
        let socket = http.openSocket(http.Call { url: server.address })?
        assert http.sendText(socket, "a")
    }
    PEP)]);
[$output] = execute([(string) realpath(__DIR__ . '/../../bin/pep'), 'test', "{$folder}/chat.pep"]);
same('pep test', true, str_contains($output, '3 of 3 tests passed') ?: $output);
