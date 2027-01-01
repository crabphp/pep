<?php

declare(strict_types=1);

// Datagrams of UDP: a socket of one's own, a server whose function gets each datagram, sockets that a worker opens while it runs, and STUN. The clients are in here, in plain PHP. The server
// runs twice: with a program as users get it, and with one whose freed memory is filled with junk and used again.

use Pep\Compiler;
use Pep\Target;

require __DIR__ . '/../support.php';
require __DIR__ . '/../ports.php';

/** Builds a server and starts it. */
$start = static function (string $source, int $checking = 0, string $processors = '', int $files = 0) use ($directory): array {
    static $number = 0;
    $file = "{$directory}/server-" . ++$number;
    $program = (new Compiler($source, 'datagrams.pep'))->with($checking, false)->compile();
    if (is_array($program)) {
        same('the server compiles', '', "{$program[0]->position->line}: {$program[0]->getMessage()}");
        exit(1);
    }
    file_put_contents($file, $program);
    chmod($file, 0o700);
    // Only ever fewer files than this test may have.
    $command = [...$files === 0 ? [] : ['sh', '-c', "ulimit -n {$files}; exec \"\$@\"", 'sh'], ...$processors === '' ? [] : ['taskset', '-c', $processors], ...Target::command($file, [])];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', "{$file}.log", 'a'], 2 => ['file', "{$file}.log", 'a']], $pipes);
    register_shutdown_function(static fn(): bool => is_resource($process) && proc_get_status($process)['running'] && proc_terminate($process, SIGKILL));

    return [$process, $file, proc_get_status($process)['pid'], static fn(): string => (string) file_get_contents("{$file}.log")];
};
$until = static function (callable $isSo, float $seconds = 5): bool {
    for ($end = microtime(true) + $seconds; !($is = $isSo()) && microtime(true) < $end;) {
        usleep(10_000);
    }

    return $is;
};
/** A port that no datagrams come to, and no connections either. */
$freePort = static function (): int {
    do {
        $port = free_port();
        $socket = @stream_socket_server("udp://127.0.0.1:{$port}", $code, $problem, STREAM_SERVER_BIND);
    } while ($socket === false);

    return $port;
};
/** @return resource */
$client = static fn(int $port, string $host = '127.0.0.1') => stream_socket_client("udp://{$host}:{$port}") ?: throw new RuntimeException('no socket');
/** The next datagram, or null when none comes in time. */
$next = static function ($socket, float $seconds = 5): ?string {
    [$read, $write, $except] = [[$socket], null, null];

    return stream_select($read, $write, $except, (int) $seconds, (int) (fmod($seconds, 1) * 1_000_000)) ? (string) stream_socket_recvfrom($socket, 65536) : null;
};
$ask = static function ($socket, string $bytes) use ($next): ?string {
    stream_socket_sendto($socket, $bytes);

    return $next($socket);
};
$portOf = static fn($socket): int => (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
$children = static fn(int $pid): array => array_values(array_filter(explode(' ', trim((string) @file_get_contents("/proc/{$pid}/task/{$pid}/children")))));

// A socket of one's own, in a script. Both ends are here, so what comes and from whom is known.

$helpers = <<<'PEP'
    fn told(work: fn() fails net.Failed): string {
        work() catch { net.Failed { reason, problem } -> return "{reason}: {problem}" }
        "fine"
    }
    fn files(): int { (file.list("/proc/self/fd") catch { _ -> [] }).len }
    fn shown(datagram: net.Datagram?, port: int): string { if let d = datagram { "{d.address} {d.port == port} {d.bytes.len} {d.bytes.slice(0, 10)}" } else { "none" } }

    PEP;
modes('two sockets of a script', $helpers . <<<'PEP'
    let before = files()
    let one = net.bind("127.0.0.1:0")?
    let two = net.bind("127.0.0.1:0")?
    let from = net.local(one)
    let to = net.local(two)
    print("{from.address} {from.port > 0} {files() - before}")
    for bytes in ["hello", "", "x".repeat(65507), [0, 255, 10].fromBytes()] {
        net.sendTo(one, to.address, to.port, bytes)?
        print(shown(net.receive(two, 5)?, from.port))
    }
    print(told(fn() { net.sendTo(one, to.address, to.port, "x".repeat(65508))? }))
    let start = time.milliseconds()
    print("{shown(net.receive(two, 0)?, 0)} {shown(net.receive(two, 1)?, 0)} {time.milliseconds() - start >= 1000}")
    // Both kinds of address through one socket.
    let both = net.bind("[::]:0")?
    let port = net.local(both).port
    print(net.local(both).address)
    net.sendTo(one, "127.0.0.1", port, "four")?
    print(shown(net.receive(both, 5)?, from.port))
    net.sendTo(both, "127.0.0.1", from.port, "back")?
    print(shown(net.receive(one, 5)?, port))
    let long = net.bind("[::1]:0")?
    net.sendTo(both, "::1", net.local(long).port, "long")?
    print(shown(net.receive(long, 5)?, port))
    print(told(fn() { net.sendTo(one, "::1", 9, "")? }))
    for address in ["localhost", "", "1.2.3", "1.2.3.4.5", "1.2.3.400", "[::1]", "::g"] { print(told(fn() { net.sendTo(both, address, 9, "")? })) }
    print(told(fn() { net.sendTo(one, "127.0.0.1", 0, "")? }))
    print(told(fn() { net.bind("127.0.0.1:{from.port}")? }) == "Connection: Something else uses 127.0.0.1:{from.port}.")
    print(told(fn() { net.bind("203.0.113.9:0")? }))
    print(told(fn() { net.bind("somewhere:80")? }))
    // Nobody is there: that comes back as a message of the network, and the socket goes on.
    net.closeSocket(two)
    net.closeSocket(two)
    for _ in 0..3 { net.sendTo(one, "127.0.0.1", to.port, "nobody")? }
    print(shown(net.receive(one, 0)?, 0))
    net.sendTo(both, "127.0.0.1", from.port, "still")?
    print(shown(net.receive(one, 5)?, port))
    print(told(fn() { net.sendTo(two, "127.0.0.1", 9, "")? }))
    print(told(fn() { net.receive(two)? }))
    print(files() - before)
    PEP, <<<'TEXT'
    127.0.0.1 true 2
    127.0.0.1 true 5 hello
    127.0.0.1 true 0 
    127.0.0.1 true 65507 xxxxxxxxxx

    TEXT . "127.0.0.1 true 3 \0\xFF\n\n" . <<<'TEXT'
    Size: A datagram can have 65507 bytes, and this one has 65508.
    none none true
    ::
    127.0.0.1 true 4 four
    127.0.0.1 true 4 back
    ::1 true 4 long
    Call: This socket has an address with four numbers, and `::1` can only be reached from one like [::]:0.
    Call: `localhost` is no address to send to. Write it like 203.0.113.9 or 2001:db8::1, and never the name of a host.
    Call: `` is no address to send to. Write it like 203.0.113.9 or 2001:db8::1, and never the name of a host.
    Call: `1.2.3` is no address to send to. Write it like 203.0.113.9 or 2001:db8::1, and never the name of a host.
    Call: `1.2.3.4.5` is no address to send to. Write it like 203.0.113.9 or 2001:db8::1, and never the name of a host.
    Call: `1.2.3.400` is no address to send to. Write it like 203.0.113.9 or 2001:db8::1, and never the name of a host.
    Call: `[::1]` is no address to send to. Write it like 203.0.113.9 or 2001:db8::1, and never the name of a host.
    Call: `::g` is no address to send to. Write it like 203.0.113.9 or 2001:db8::1, and never the name of a host.
    Call: A port is one of 1 to 65535, and this one is 0.
    true
    Connection: This machine has no such address as 203.0.113.9:0.
    Call: `somewhere:80` is no address to bind to. Write it like 127.0.0.1:3478 or [::1]:3478, or with the port 0 for a free one.
    none
    127.0.0.1 true 5 still
    Connection: This socket is closed.
    Connection: This socket is closed.
    3

    TEXT);
modes('pieces of work and time limits', $helpers . <<<'PEP'
    let one = net.bind("127.0.0.1:0")?
    let port = net.local(one).port
    let before = files()
    let waits = async.start(fn() { shown(net.receive(one, 5) catch { _ -> none }, port) })
    let other = net.bind("127.0.0.1:0")?
    print(match async.attempt(fn() { net.receive(other, 60) catch { _ -> none } }, 0.05) { Done -> "done", Mistake { cause } -> "{cause}" })
    // What an attempt has opened is closed after its mistake, and stays when it comes to its end.
    let open = files()
    let zero = 0
    print(match async.attempt(fn() {
        let mine = net.bind("127.0.0.1:0") catch { _ -> return 0 }
        1 / zero + net.local(mine).port
    }) { Done -> "done", Mistake { message } -> message })
    let kept = match async.attempt(fn() { net.bind("127.0.0.1:0") catch { _ -> one } }) { Done { value } -> value, Mistake -> one }
    print("{files() - open} {net.local(kept).port > 0}")
    net.sendTo(one, "127.0.0.1", port, "to myself")?
    print(async.wait(waits))
    // Closed under the one who waits.
    let ends = async.start(fn() { told(fn() { net.receive(other, 60)? }) })
    net.closeSocket(other)
    print(async.wait(ends))
    // Many at once, and none is lost on the way through one machine.
    let sends = async.start(fn() {
        for i in 0..2000 {
            net.sendTo(kept, "127.0.0.1", port, "{i}") catch { _ -> return false }
            if i % 100 == 99 { time.sleep(0.001) }
        }
        true
    })
    let mut sum = 0
    for i in 0..2000 { sum += ((net.receive(one, 5)? ?? break).bytes.toInt() ?? 0) }
    print("{sum} {async.wait(sends)}")
    PEP, "TimeOver\nDivision by zero.\n1 true\n127.0.0.1 true 9 to myself\nConnection: This socket is closed.\n1999000 true\n");
modes('addresses as bytes', <<<'PEP'
    for text in ["1.2.3.4", "2001:db8::1", "::", "::ffff:1.2.3.4", "x", ""] {
        let bytes = net.addressBytes(text)
        print("{(bytes ?? "none").hex()} {net.addressText(bytes ?? "none!") ?? "none"}")
    }
    PEP, "01020304 1.2.3.4\n20010db8000000000000000000000001 2001:db8::1\n" . str_repeat('0', 32) . " ::\n00000000000000000000ffff01020304 1.2.3.4\n6e6f6e65 none\n6e6f6e65 none\n");
foreach ([
    'print(shown(net.receive(one, -1)?, 0))' => 'net.receive takes 0 to 86400 seconds, which is a day. This was -1.',
    'let other = async.start(fn() { net.receive(one, 1) catch { _ -> none } })' . "\n" . 'print(shown(net.receive(one, 1)?, 0))' => 'Another piece of work waits in `net.receive` for this socket already. Only one can.',
    'net.closeSocket(one)' . "\n" . 'print(net.local(one).port)' => 'This socket is closed, so it has no address.',
    'net.startDatagrams("127.0.0.1:0", fn(_, _) { })?' => '`net.startDatagrams` works in a server, where the worker takes the datagrams. A script opens a socket with `net.bind`, and gets them with `net.receive`.',
    'print([net.datagramListener("127.0.0.1:0", fn(_, _) { }, net.DatagramSettings { atOnce: 0 })].len)' => 'The `atOnce` of `net.DatagramSettings` can be 1 to 3000 for each worker. This was 0.',
    'print([net.datagramListener("127.0.0.1:0", fn(_, _) { }, net.DatagramSettings { stopLimit: 5 })].len)' => 'The `stopLimit` is about the whole program here. Leave it out of the `net.DatagramSettings`, and write `program.serve([...], program.Serving { stopLimit: 5 })`.',
    'net.serveDatagrams("127.0.0.1:0", fn(_, _) { }, net.DatagramSettings { stopLimit: 0 })?' => 'The stopLimit of `net.DatagramSettings` can be 1 to 3600 seconds. This one is 0.',
] as $line => $problem) {
    [$output, $errors, $status] = program("{$helpers}let one = net.bind(\"127.0.0.1:0\")?\n{$line}");
    same($line, ['', 1, true], [$output, $status, str_contains($errors, "  {$problem}\n") ?: $errors]);
}

// A server

$source = $helpers . <<<'PEP'
    fn answer(socket: net.Socket, datagram: net.Datagram): string fails net.Failed {
        let me = "{datagram.address} {datagram.port}"
        let words = datagram.bytes.split(" ")
        match words[0] {
            "who" -> me
            "worker" -> "{program.processId()}"
            "files" -> "{files()}"
            "wait" -> {
                time.sleep(0.4)
                "waited"
            }
            "mistake" -> "{1 / (words.len - 1)}"
            "client" -> http.client().address
            "asked" -> "[{http.asked().path}]"
            "large" -> told(fn() { net.sendTo(socket, datagram.address, datagram.port, "x".repeat(65508))? })
            "largest" -> "y".repeat(65507)
            "listener" -> {
                net.closeSocket(socket)
                "never"
            }
            "own" -> {
                // Closed when this function is over.
                let own = net.bind("127.0.0.1:0")?
                net.sendTo(own, "127.0.0.1", net.local(own).port, "round")?
                shown(net.receive(own, 5)?, net.local(own).port)
            }
            "open" -> {
                if let there = net.named(me) { return "there already {net.local(there).port}" }
                // A socket that outlives this function. What comes to it goes to the client that has asked for it.
                let relay = net.startDatagrams("127.0.0.1:0", fn(relay, peer) {
                    if peer.bytes == "shut" { net.closeSocket(relay) }
                    if peer.bytes == "slow" { time.sleep(0.3) }
                    net.sendTo(socket, datagram.address, datagram.port, "{peer.port} {peer.bytes}") catch { _ -> {} }
                }, me, words[1].toInt() ?? 0)?
                "{net.local(relay).port}"
            }
            "to" -> {
                let relay = net.named(me) ?? return "no relay"
                net.sendTo(relay, "127.0.0.1", words[1].toInt() ?? 0, words[2])?
                ""
            }
            "keep" -> if let relay = net.named(me) { "{net.keepFor(relay, words[1].toInt() ?? 0)}" } else { "no relay" }
            "close" -> {
                let relay = net.named(me) ?? return "no relay"
                net.closeSocket(relay)
                "{net.keepFor(relay, 5)} {told(fn() { net.sendTo(relay, "127.0.0.1", 9, "")? })}"
            }
            "twice" -> {
                net.startDatagrams("127.0.0.1:0", fn(_, _) { }, "same")?
                net.startDatagrams("127.0.0.1:0", fn(_, _) { }, "same")?
                "never"
            }
            "post" -> "{shared.post("news", words[1])}"
            _ -> datagram.bytes
        }
    }

    fn talk(socket: net.Socket, datagram: net.Datagram) {
        let said = answer(socket, datagram) catch { net.Failed { reason, problem } -> "{reason}: {problem}" }
        net.sendTo(socket, datagram.address, datagram.port, said) catch { _ -> {} }
    }

    fn page(request: http.Request): http.Response {
        if request.path == "/news" {
            return http.socket(request, fn(socket) {
                let mut seen = 0
                while !program.stopping() {
                    match http.receive(socket, 30, "news", seen) {
                        Changed { count } -> {
                            for post in shared.posts("news", seen) { http.sendText(socket, post.text) }
                            seen = count
                        }
                        Closed -> break
                        _ -> {}
                    }
                }
            })
        }
        let own = net.bind("127.0.0.1:0") catch { _ -> return http.text("no") }
        net.sendTo(own, "127.0.0.1", PORT, "from a request") catch { _ -> {} }
        let said = net.receive(own, 5) catch { _ -> none }
        http.text((said ?? net.Datagram { address: "", port: 0, bytes: "nothing" }).bytes)
    }

    fn lines(connection: net.Connection) { net.write(connection, "tcp") catch { _ -> {} } }

    PEP;

foreach (['as it is' => 0, 'with junk' => 2] as $how => $checking) {
    [$port, $six, $web] = [$freePort(), $freePort(), free_port()];
    [$process, $file, $pid, $log] = $start(str_replace('PORT', (string) $port, $source) . <<<PEP
        program.serve([
            net.datagramListener("127.0.0.1:{$port}", talk, net.DatagramSettings { atOnce: 60 }),
            net.listener("127.0.0.1:{$port}", lines),
            http.listener("127.0.0.1:{$web}", page),
            net.datagramListener("[::1]:{$six}", talk),
        ], program.Serving { stopLimit: 5 })?
        print("behind it")
        PEP, $checking, processors());
    same("{$how}: the server starts", true, $until(static fn(): bool => substr_count($log(), 'Listening on ') === 4));
    $one = $client($port);
    $long = $client($six, '[::1]');
    same("{$how}: echo", ['hello', '', "\0\xFF\n"], [$ask($one, 'hello'), $ask($one, ''), $ask($one, "\0\xFF\n")]);
    same("{$how}: who it is", ['127.0.0.1 ' . $portOf($one), '::1 ' . $portOf($long)], [$ask($one, 'who'), $ask($long, 'who')]);
    $bytes = random_bytes(65507);
    same("{$how}: the largest there can be", [true, 65507], [$ask($one, $bytes) === $bytes, strlen((string) $ask($one, 'largest'))]);
    same("{$how}: one that is too large", 'Size: A datagram can have 65507 bytes, and this one has 65508.', $ask($one, 'large'));
    $tcp = stream_socket_client("tcp://127.0.0.1:{$port}");
    same("{$how}: a connection at the same address", 'tcp', stream_get_contents($tcp));
    $before = (int) $ask($one, 'files');
    same("{$how}: a socket of its own", ['127.0.0.1 true 5 round', $before], [$ask($one, 'own'), (int) $ask($one, 'files')]);
    same("{$how}: one of a request", 'from a request', file_get_contents("http://127.0.0.1:{$web}/"));

    // One worker: others go on while one waits, and not more than 60 at once

    $began = microtime(true);
    for ($i = 0; $i < 100; $i++) {
        fwrite($one, 'wait');
    }
    same("{$how}: others go on", ['now', true], [$ask($long, 'now'), microtime(true) - $began < 0.3]);
    $came = [];
    for ($i = 0; $i < 100; $i++) {
        $came[] = $next($one);
        $i === 59 && $first = microtime(true) - $began;
    }
    $took = microtime(true) - $began;
    same("{$how}: 60 at the same time, and then the others", [array_fill(0, 100, 'waited'), true, true], [$came, $first < 0.75, $took >= 0.8 && $took < 1.6]);

    // Mistakes end only their own datagram.

    foreach (['mistake' => 'Division by zero.', 'client' => 'its `address` and `port` say who has sent it.', 'listener' => 'This socket is that of a listener', 'twice' => 'There is a socket with the name `same` in this worker already.'] as $say => $problem) {
        fwrite($one, $say);
        same("{$how}: {$say}", [true, 'still'], [$until(static fn(): bool => str_contains($log(), $problem)), $ask($one, 'still')]);
    }
    same("{$how}: there is no request here", '[]', $ask($one, 'asked'));
    // That of `twice` stays open.
    $before = (int) $ask($one, 'files');

    // A socket that outlives the function that has opened it

    $relay = (int) $ask($one, 'open 0');
    $peer = $client($relay);
    same("{$how}: there is only one of a name", "there already {$relay}", $ask($one, 'open 0'));
    fwrite($peer, 'hey');
    same("{$how}: what comes there goes to the client", $portOf($peer) . ' hey', $next($one));
    same("{$how}: and back", '', $ask($one, 'to ' . $portOf($peer) . ' you'));
    same("{$how}: from the socket itself", 'you', $next($peer));
    // Nobody listens there any more, which must not close it.
    $gone = $client($relay);
    $nobody = $portOf($gone);
    fclose($gone);
    $ask($one, "to {$nobody} x");
    $ask($one, "to {$nobody} x");
    fwrite($peer, 'after it');
    same("{$how}: a peer that is not there", $portOf($peer) . ' after it', $next($one));
    // Closed while one of its functions still waits.
    fwrite($peer, 'slow');
    usleep(50_000);
    same("{$how}: closed", 'false Connection: This socket is closed.', $ask($one, 'close'));
    same("{$how}: its function comes to its end", $portOf($peer) . ' slow', $next($one));
    same("{$how}: and there is none", ['no relay', $before], [$ask($one, 'keep 5'), (int) $ask($one, 'files')]);
    // Again, closed by its own function.
    $peer = $client((int) $ask($one, 'open 0'));
    fwrite($peer, 'shut');
    same("{$how}: closed by itself", [$portOf($peer) . ' shut', 'no relay'], [$next($one), $ask($one, 'to 9 x')]);
    // One with a time, and one that gets more of it.
    $ask($one, 'open 1');
    $ask($long, 'open 1');
    same("{$how}: it gets more time", 'true', $ask($long, 'keep 60'));
    same("{$how}: the time is over", true, $until(static fn(): bool => (int) $ask($one, 'files') === $before + 1));
    same("{$how}: only for one", ['no relay', 'true'], [$ask($one, 'keep 5'), $ask($long, 'keep 60')]);

    // Signalling and media in one program: a WebSocket hears what a datagram says.

    $socket = stream_socket_client("tcp://127.0.0.1:{$web}");
    stream_set_timeout($socket, 5);
    fwrite($socket, "GET /news HTTP/1.1\r\nHost: a\r\nConnection: Upgrade\r\nUpgrade: websocket\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n\r\n");
    $head = '';
    while (!str_ends_with($head, "\r\n\r\n") && ($line = fgets($socket)) !== false) {
        $head .= $line;
    }
    same("{$how}: a WebSocket hears a datagram", ['HTTP/1.1 101', '1', "\x81\x02hi"], [substr($head, 0, 12), $ask($one, 'post hi'), fread($socket, 4)]);

    // Ten thousand and more, and the memory stays as it is

    if (!measuringGuest()) {
        [$worker] = $children($pid);
        $resident = static fn(): int => (int) preg_replace('/.*VmRSS:\s+(\d+).*/s', '$1', (string) file_get_contents("/proc/{$worker}/status"));
        $right = 0;
        for ($i = 0; $i < 30_000; $i++) {
            // Of every size, and some with a mistake.
            fwrite($one, $i % 1000 === 999 ? 'mistake' : "{$i}" . str_repeat('.', $i % 900));
            $i % 1000 === 999 || $right += (int) $next($one) === $i ? 1 : 0;
            $i === 5_000 && $small = $resident();
        }
        same("{$how}: 30,000 datagrams, and no more memory", [29_970, true], [$right, $resident() - $small < 100 ?: $resident() - $small]);
    }

    // The same for sockets that are opened and closed again, with what their functions remember.

    if (!measuringGuest()) {
        $right = 0;
        $open = $ask($one, 'files');
        for ($i = 0; $i < 3_000; $i++) {
            $right += (int) $ask($one, 'open 60') > 0 && str_starts_with((string) $ask($one, 'close'), 'false') ? 1 : 0;
            $i === 500 && $small = $resident();
        }
        same("{$how}: 3,000 sockets, and no more memory", [3_000, true, $open], [$right, $resident() - $small < 100 ?: $resident() - $small, $ask($one, 'files')]);
    }

    // USR2: another version takes all sockets, and those that the worker has opened are closed.

    if (!measuringGuest()) {
        [$old] = $children($pid);
        $peer = $client((int) $ask($one, 'open 0'));
        fwrite($one, 'wait');
        usleep(50_000);
        posix_kill($pid, SIGUSR2);
        // Some come while both are there. Each is answered once.
        $sent = $got = [];
        for ($i = 0; $i < 300; $i++) {
            fwrite($one, $sent[] = "during {$i}");
            // Read meanwhile, as Linux keeps only some two hundred answers for a client.
            while (($answer = $next($one, 0.003)) !== null) {
                $got[] = $answer;
            }
        }
        while (($answer = $next($one, 0.7)) !== null) {
            $got[] = $answer;
        }
        $waited = array_keys($got, 'waited', true);
        $got = array_values(array_diff($got, ['waited']));
        same("{$how}: another version, and each is answered once", [1, [], [], count($sent)], [count($waited), array_values(array_diff($sent, $got)), array_values(array_diff_assoc($got, array_unique($got))), count($got)]);

        same("{$how}: the old one has gone", true, $until(static fn(): bool => !in_array($old, $children($pid), true)));
        same("{$how}: the new one answers", [true, 'six', 'from a request'], [$ask($one, 'worker') !== $old, $ask($long, 'six'), file_get_contents("http://127.0.0.1:{$web}/")]);
        same("{$how}: what the old one has opened is closed", 'no relay', $ask($one, 'to 9 x'));
        // And a third one, from the process that was the first.
        $old = $ask($one, 'worker');
        posix_kill($pid, SIGUSR2);
        same("{$how}: a third version", true, $until(static fn(): bool => !in_array($ask($one, 'worker'), [$old, null], true)));
    }

    // TERM, while one still works

    $relay = (int) $ask($one, 'open 0');
    fwrite($one, 'wait');
    usleep(50_000);
    $began = microtime(true);
    posix_kill($pid, SIGTERM);
    same("{$how}: one that works still answers", 'waited', $next($one));
    same("{$how}: the server stops", [true, true, 1], [$until(static fn(): bool => !proc_get_status($process)['running'], 8), microtime(true) - $began < 3, substr_count($log(), 'behind it')]);
    foreach ([$port, $relay] as $closed) {
        same("{$how}: port {$closed} is free again", true, is_resource(@stream_socket_server("udp://127.0.0.1:{$closed}", $code, $problem, STREAM_SERVER_BIND)));
    }
    same("{$how}: nothing went wrong otherwise", [0, 0], [substr_count($log(), 'The time to stop is over'), substr_count($log(), 'A worker ended by itself')]);
}

// Two workers: Linux chooses by who sends, always the same one for the same client, and each datagram is answered once.

$port = $freePort();
$workers = substr_count(processors(2), ',') + 1;
[$process, $file, $pid, $log] = $start("net.serveDatagrams(\"127.0.0.1:{$port}\", fn(socket, datagram) { net.sendTo(socket, datagram.address, datagram.port, \"{program.processId()}\") catch { _ -> {} } }, net.DatagramSettings { ready: fn(address) { print(\"ready {address}\") } })?", 0, processors(2));
same('alone', true, $until(static fn(): bool => count($children($pid)) === $workers && str_contains($log(), "ready 127.0.0.1:{$port}\n")));
$seen = $many = [];
for ($i = 0; $i < 40; $i++) {
    $many[] = $one = $client($port);
    $answers = [$ask($one, 'a'), $ask($one, 'b'), $ask($one, 'c')];
    $seen[(string) $answers[0]] = true;
    count(array_unique($answers)) === 1 || same('two workers: one client has one worker', '', implode(' ', $answers));
}
same('two workers', $workers, count($seen));
$more = 0;
foreach ($many as $one) {
    $more += $next($one, 0.001) === null ? 0 : 1;
}
same('two workers: nobody hears twice', 0, $more);
// One is killed: its socket stays, and the one that comes in its place has it.
posix_kill((int) array_key_first($seen), SIGKILL);
$right = 0;
foreach ($many as $one) {
    $right += in_array($ask($one, 'after'), $children($pid), true) ? 1 : 0;
}
same('two workers: one was killed', 40, $right);
// A new version with only one worker takes the sockets of both, as Linux goes on dealing datagrams to each.
if (!measuringGuest() && $workers === 2) {
    // Both of the old ones have to be gone, or one of them is taken for the new version.
    $old = $children($pid);
    exec('taskset -pc ' . processors() . " {$pid}");
    posix_kill($pid, SIGUSR2);
    $until(static fn(): bool => array_intersect($old, $children($pid)) === [] && $children($pid) !== [], 8);
    [$new] = $children($pid);
    $said = [];
    foreach ($many as $one) {
        while ($next($one, 0.001) !== null) {
        }
        $said[(string) $ask($one, 'one for all')] = true;
    }
    same('one worker with two sockets', $children((int) $new), array_map(strval(...), array_keys($said)));
}
// Nobody else can have the same address, although these sockets share it.
same('two workers: the address is taken', "127.0.0.1:{$port}: something else uses this port\n", program("net.serveDatagrams(\"127.0.0.1:{$port}\", fn(_, _) { }) catch { http.CannotListen { address, problem } -> print(\"{address}: {problem}\") }")[0]);
proc_terminate($process, SIGTERM);
proc_close($process);

// In a server that only has http.serve, and a program that another one started beside its test.

$port = free_port();
[$process, , $pid, $log] = $start(<<<PEP
    fn page(request: http.Request): http.Response {
        if let there = net.named("one") { return http.text("{net.local(there).port}") }
        let socket = net.startDatagrams("127.0.0.1:0", fn(socket, datagram) { net.sendTo(socket, datagram.address, datagram.port, "from the page") catch { _ -> {} } }, "one", 60) catch { net.Failed { problem } -> return http.text(problem) }
        http.text("{net.local(socket).port}")
    }
    http.serve("127.0.0.1:{$port}", page)?
    PEP, 0, processors());
$until(static fn(): bool => str_contains($log(), 'Listening'));
$opened = file_get_contents("http://127.0.0.1:{$port}/");
same('http.serve: a request opens one', ['from the page', $opened], [$ask($client((int) $opened), 'x'), file_get_contents("http://127.0.0.1:{$port}/")]);
proc_terminate($process, SIGTERM);
same('http.serve: it stops', true, $until(static fn(): bool => !proc_get_status($process)['running']));

// The server stops in the same round of the loop in which a datagram comes for one who waits: that one goes on once, and all others too.

$port = $freePort();
[$process, , $pid, $log] = $start(<<<PEP
    net.serveDatagrams("127.0.0.1:{$port}", fn(socket, datagram) {
        let say = fn(text: string) { net.sendTo(socket, datagram.address, datagram.port, text) catch { _ -> {} } }
        if datagram.bytes == "busy" {
            // Holds up the loop, so that all which comes meanwhile is in its next round.
            let end = time.milliseconds() + 400
            while time.milliseconds() < end { }
            return
        }
        if datagram.bytes == "other" {
            time.sleep(0.2)
            time.sleep(0.2)
            say("other is done")
            return
        }
        let own = net.bind("127.0.0.1:0") catch { _ -> return }
        say("{net.local(own).port} {program.processId()}")
        let _ = net.receive(own, 20) catch { _ -> none }
        // Lets the others go first, which put it into the list of those that are ready once more.
        let _ = net.receive(own, 0) catch { _ -> none }
        let _ = net.receive(own, 2) catch { _ -> none }
        let _ = net.receive(own, 2) catch { _ -> none }
        print("stopping {program.stopping()}")
    })?
    PEP, 0, processors());
$until(static fn(): bool => str_contains($log(), 'Listening'));
[$one, $two] = [$client($port), $client($port)];
[$own, $worker] = explode(' ', (string) $ask($one, 'go'));
fwrite($two, 'other');
usleep(20_000);
$three = $client((int) $own);
fwrite($two, 'busy');
usleep(100_000);
fwrite($three, 'x');
usleep(20_000);
posix_kill($pid, SIGTERM);
$used = static fn(): int => array_sum(array_slice(explode(' ', (string) strrchr((string) @file_get_contents("/proc/{$worker}/stat"), ')')), 12, 2));
$before = $used();
$began = microtime(true);
same('stop in the same round: another one is done', ['other is done', true], [$next($two), microtime(true) - $began < 2]);
usleep(500_000);
$before = $used() - $before;
same('stop in the same round: the worker rests', true, $before < 70 ?: $before);
same('stop in the same round: it ends', [true, 1], [$until(static fn(): bool => !proc_get_status($process)['running'], 12), substr_count($log(), 'stopping true')]);

// Whoever sends datagrams cannot take all files of the worker, nor more sockets than the program wants.

// A program that PHP starts has all sockets that this test has open.
unset($many, $one, $two, $three, $peer, $long, $socket, $tcp);
[$port, $web] = [$freePort(), free_port()];
[$process, , $pid, $log] = $start(<<<PEP
    program.serve([
        net.datagramListener("127.0.0.1:{$port}", fn(socket, datagram) {
            let few = datagram.bytes.startsWith("few")
            let opened = fn(): string fails net.Failed { "port {net.local(net.startDatagrams("127.0.0.1:0", fn(_, _) { }, datagram.bytes, 60, if few { 5 } else { 30000 })?).port}" }
            net.sendTo(socket, datagram.address, datagram.port, if datagram.bytes == "close" {
                for i in 0..5 { if let one = net.named("few {i}") { net.closeSocket(one) } }
                "closed"
            } else { opened() catch { net.Failed { reason, problem } -> "{reason}: {problem}" } }) catch { _ -> {} }
        }),
        http.listener("127.0.0.1:{$web}", fn(_) { http.text("web") }),
    ])?
    PEP, 0, processors(), 60);
$until(static fn(): bool => substr_count($log(), 'Listening') === 2);
$one = $client($port);
$answers = [];
for ($i = 0; $i < 7; $i++) {
    $answers[] = strtok((string) $ask($one, "few {$i}"), '0123456789');
}
same('sockets: not more than the program wants', [...array_fill(0, 5, 'port '), ...array_fill(0, 2, 'Connection: This worker has ')], $answers);
same('sockets: closed ones do not count', ['closed', 'port '], [$ask($one, 'close'), strtok((string) $ask($one, 'few again'), '0123456789')]);
$opened = 0;
for ($i = 0; $i < 100 && str_starts_with($answer = (string) $ask($one, "n{$i}"), 'port'); $i++) {
    $opened++;
}
[$worker] = $children($pid);
same('sockets: a quarter of the files is left', ['Connection: Three quarters of the files of this worker are open, and the rest is not for sockets like this one.', 45, true], [$answer, count(scandir("/proc/{$worker}/fd")) - 2, $opened > 20]);
same('sockets: a request is still answered', 'web', @file_get_contents("http://127.0.0.1:{$web}/"));
proc_terminate($process, SIGTERM);

// A socket in the place of one that was closed while somebody waited for it.

$source = <<<'PEP'
    let sender = net.bind("127.0.0.1:0")?
    let old = net.bind("127.0.0.1:0")?
    let piece = async.start(fn() { net.receive(old, 20) catch { _ -> none } })
    time.sleep(0.05)
    net.closeSocket(old)
    let new = net.bind("127.0.0.1:0")?
    let port = net.local(new).port
    let send = async.start(fn() {
        time.sleep(0.3)
        net.sendTo(sender, "127.0.0.1", port, "hello") catch { _ -> {} }
        true
    })
    let start = time.milliseconds()
    let got = net.receive(new, 4)?
    print("{got != none} {time.milliseconds() - start < 1500}")
    PEP;
same('one that waits for a socket in the place of another', ["true true\n", '', 0], program($source));

// Several addresses: an answer leaves from the one that was asked. A connected socket hears nothing from any other.

[$port, $six] = [$freePort(), $freePort()];
[$process, , , $log] = $start($helpers . <<<PEP
    fn answer(socket: net.Socket, datagram: net.Datagram) {
        let said = if datagram.bytes == "wrong" {
            told(fn() { net.sendTo(socket, datagram.address, datagram.port, "x", "203.0.113.9")? }) + " " + told(fn() { net.sendTo(socket, datagram.address, datagram.port, "x", "here")? })
        } else { "{datagram.address} to {datagram.to}" }
        if datagram.bytes == "piece" {
            // Also from a piece of its work, and after a wait.
            async.wait(async.start(fn() {
                time.sleep(0.02)
                net.sendTo(socket, datagram.address, datagram.port, said) catch { _ -> {} }
                true
            }))
            return
        }
        if datagram.bytes == "from" {
            net.sendTo(socket, datagram.address, datagram.port, "other", if datagram.to == "127.0.0.2" { "127.0.0.3" } else { "127.0.0.2" }) catch { _ -> {} }
            return
        }
        net.sendTo(socket, datagram.address, datagram.port, said) catch { _ -> {} }
    }
    program.serve([net.datagramListener("0.0.0.0:{$port}", answer), net.datagramListener("[::]:{$six}", answer)])?
    PEP, 0, processors());
$until(static fn(): bool => substr_count($log(), 'Listening') === 2);
foreach ([$port, $six] as $at) {
    foreach (['127.0.0.2', '127.0.0.1', '127.0.0.3'] as $host) {
        $one = $client($at, $host);
        $own = (string) strtok((string) stream_socket_get_name($one, false), ':');
        same("the answer of {$host}", ["{$own} to {$host}", "{$own} to {$host}"], [$ask($one, 'x'), $ask($one, 'piece')]);
    }
}
same('the answer of ::1', '::1 to ::1', $ask($client($six, '[::1]'), 'x'));
foreach ([$port, $six] as $at) {
    // One that is not connected hears all, and from whom.
    $open = stream_socket_server('udp://0.0.0.0:0', $code, $problem, STREAM_SERVER_BIND);
    $heard = [];
    foreach (['127.0.0.2', '127.0.0.1'] as $host) {
        stream_socket_sendto($open, 'from', 0, "{$host}:{$at}");
        [$read, $write, $except] = [[$open], null, null];
        stream_select($read, $write, $except, 5);
        $heard[] = stream_socket_recvfrom($open, 100, 0, $from) . strtok((string) $from, ':');
    }
    same('from an address that the program chooses', ['other127.0.0.3', 'other127.0.0.2'], $heard);
}
same('from an address that there is not', 'Connection: There is no way to 127.0.0.1 from 203.0.113.9, which has to be an address of this machine. Call: `here` is no address to send from through this socket.', $ask($client($port), 'wrong'));
proc_terminate($process, SIGTERM);
modes('a socket of a script at every address', <<<'PEP'
    let all = net.bind("0.0.0.0:0")?
    let both = net.bind("[::]:0")?
    let one = net.bind("127.0.0.1:0")?
    for socket in [all, both] {
        for host in ["127.0.0.2", "127.0.0.1"] {
            net.sendTo(one, host, net.local(socket).port, "x")?
            let datagram = net.receive(socket, 5)? ?? break
            net.sendTo(socket, datagram.address, datagram.port, "back")?
            print("{datagram.to} {(net.receive(one, 5)? ?? break).address}")
        }
    }
    PEP, str_repeat("127.0.0.2 127.0.0.2\n127.0.0.1 127.0.0.1\n", 2));

// The end of a socket that a worker has opened, whatever the reason.

$notes = static function (int $wanted) use ($directory, $until): array {
    $read = static fn(): string => (string) @file_get_contents("{$directory}/ends");
    $until(static fn(): bool => substr_count($read(), "\n") >= $wanted, 8);
    $lines = explode("\n", rtrim($read(), "\n"));
    @unlink("{$directory}/ends");
    sort($lines);

    return $lines === [''] ? [] : $lines;
};
$source = <<<'PEP'
    fn answer(socket: net.Socket, datagram: net.Datagram): string fails net.Failed {
        let words = datagram.bytes.split(" ")
        match words[0] {
            "open" -> {
                let to = "{datagram.address} {datagram.port}"
                let kept = "kept by the function of {words[1]}"
                let opened = net.startDatagrams("127.0.0.1:0", fn(_, peer) { time.sleep(peer.bytes.toFloat() ?? 0.0) }, words[1], words[2].toInt() ?? 0, 1000, fn(name, end) {
                    if name == "mistake" { print(1 / (name.len - 7)) }
                    if name == "waits" && end == net.End.Stop { time.sleep(0.3) }
                    if name == "forever" { time.sleep(60) }
                    let isGone = net.named(name) == none
                    file.append("DIRECTORY/ends", "{name} {end} {isGone} {shared.add("ends", 1, 60) > 0} {kept.slice(24)} {to.len > 9}\n") catch { _ -> {} }
                    // It may open another one.
                    if name == "again" && end == net.End.Time { net.startDatagrams("127.0.0.1:0", fn(_, _) { }, "another", 60) catch { _ -> return } }
                })?
                "{net.local(opened).port}"
            }
            "close" -> {
                if let one = net.named(words[1]) { net.closeSocket(one) }
                "closed"
            }
            "names" -> "[{net.names().sorted().join(",")}]"
            "many" -> {
                for i in 0..250 { net.startDatagrams("127.0.0.1:0", fn(_, _) { }, "many {i}", 0, 1000, fn(name, end) { file.append("DIRECTORY/ends", "{name} {end}\n") catch { _ -> {} } })? }
                "{net.names().len}"
            }
            "without" -> "{net.local(net.startDatagrams("127.0.0.1:0", fn(_, _) { })?).port > 0}"
            _ -> "{program.processId()}"
        }
    }
    net.serveDatagrams("127.0.0.1:PORT", fn(socket, datagram) {
        let said = answer(socket, datagram) catch { net.Failed { problem } -> problem }
        net.sendTo(socket, datagram.address, datagram.port, said) catch { _ -> {} }
    }, net.DatagramSettings { stopLimit: 2 })?
    PEP;
foreach (['as it is' => 0, 'with junk' => 2] as $how => $checking) {
    $port = $freePort();
    [$process, , $pid, $log] = $start(strtr($source, ['PORT' => (string) $port, 'DIRECTORY' => $directory]), $checking, processors());
    $until(static fn(): bool => str_contains($log(), 'Listening'));
    $one = $client($port);
    $said = static fn(string $name, string $end): string => "{$name} {$end} true true {$name} true";
    same("{$how}: no names", '[]', $ask($one, 'names'));
    $busy = $client((int) $ask($one, 'open closed 60'));
    foreach (['open time 1', 'open again 1', 'open other 60', 'without'] as $line) {
        $ask($one, $line);
    }
    same("{$how}: the names", '[again,closed,other,time]', $ask($one, 'names'));
    // Told at once, although one of its functions still runs.
    fwrite($busy, '0.5');
    usleep(20_000);
    $ask($one, 'close closed');
    same("{$how}: closed", [$said('closed', 'Closed')], $notes(1));
    same("{$how}: the time was over", [$said('again', 'Time'), $said('time', 'Time')], $notes(2));
    same("{$how}: what is left, and one that was opened at the end of another", '[another,other]', $ask($one, 'names'));
    $ask($one, 'open mistake 60');
    $ask($one, 'close mistake');
    same("{$how}: a mistake at the end", [true, '[another,other]'], [$until(static fn(): bool => str_contains($log(), 'Division by zero.')), $ask($one, 'names')]);
    if (!measuringGuest()) {
        // Another version: all of them end, also more than can be told at once, and one that takes its time.
        $ask($one, 'open waits 60');
        $ask($one, 'close another');
        same("{$how}: many", '252', $ask($one, 'many'));
        $expected = [$said('other', 'Stop'), $said('waits', 'Stop'), ...array_map(static fn(int $i): string => "many {$i} Stop", range(0, 249))];
        sort($expected);
        $notes(0);
        posix_kill($pid, SIGUSR2);
        same("{$how}: another version", $expected, $notes(252));
        same("{$how}: which has none of them", true, $until(static fn(): bool => $ask($one, 'names') === '[]'));
    }
    // The server stops, and one of them does not come to its end.
    $ask($one, 'open last 60');
    $ask($one, 'open forever 60');
    $notes(0);
    $began = microtime(true);
    posix_kill($pid, SIGTERM);
    same("{$how}: the server stops", [$said('last', 'Stop')], $notes(1));
    same("{$how}: in its time", [true, true, 1], [$until(static fn(): bool => !proc_get_status($process)['running'], 8), microtime(true) - $began < 4.5, substr_count($log(), 'The time to stop is over')]);
}

// What did not arrive

$port = $freePort();
[$process, , $pid, $log] = $start(<<<PEP
    net.serveDatagrams("127.0.0.1:{$port}", fn(socket, datagram) {
        let say = fn(text: string) { net.sendTo(socket, datagram.address, datagram.port, text) catch { _ -> {} } }
        let words = datagram.bytes.split(" ")
        if words[0] == "open" {
            let own = net.startDatagrams(words[2], fn(_, peer) { say("got {peer.bytes}") }, words[1], 60) catch { _ -> return }
            if words[1] != "deaf" { net.hearUndelivered(own, fn(one) { say("{one.address} {one.port} {one.type} {one.code} {one.mtu} {one.problem}") }) }
            say("{net.local(own).port}")
        } else if words[0] == "twice" {
            if let own = net.named("four") { net.hearUndelivered(own, fn(_) { }) }
        } else if words[0] == "own" {
            net.hearUndelivered(socket, fn(_) { })
        } else {
            let own = net.named(words[0]) ?? return
            net.sendTo(own, words[1], words[2].toInt() ?? 0, words[3]) catch { net.Failed { problem } -> say(problem) }
        }
    })?
    PEP, 0, processors());
$until(static fn(): bool => str_contains($log(), 'Listening'));
$one = $client($port);
$closed = $freePort();
$peer = stream_socket_server('udp://127.0.0.1:0', $code, $problem, STREAM_SERVER_BIND);
foreach (['four' => ['127.0.0.1:0', '127.0.0.1', '3 3'], 'mapped' => ['[::]:0', '127.0.0.1', '3 3'], 'six' => ['[::1]:0', '::1', '1 4']] as $name => [$at, $host, $numbers]) {
    $own = (int) $ask($one, "open {$name} {$at}");
    for ($i = 0; $i < 3; $i++) {
        same("did not arrive: {$name} {$i}", "{$host} {$closed} {$numbers} 0 Nothing listens there on this port.", $ask($one, "{$name} {$host} {$closed} x"));
    }
    if ($name !== 'six') {
        // The next one to somebody else goes out, and what comes is heard.
        for ($i = 0; $i < 20; $i++) {
            fwrite($one, "{$name} 127.0.0.1 {$closed} x");
            fwrite($one, "{$name} 127.0.0.1 " . $portOf($peer) . " to-{$i}");
        }
        $got = [];
        for ($i = 0; $i < 20; $i++) {
            $got[] = $next($peer);
        }
        same("did not arrive: {$name}, all others do", array_map(static fn(int $i): string => "to-{$i}", range(0, 19)), $got);
        while (($answer = $next($one, 0.1)) !== null) {
            same("did not arrive: {$name}, one of many", true, str_ends_with($answer, 'Nothing listens there on this port.'));
        }
    }
    fwrite($client($own, $name === 'six' ? '[::1]' : '127.0.0.1'), 'hello');
    same("did not arrive: {$name} goes on", 'got hello', $next($one));
}
$ask($one, 'open deaf 127.0.0.1:0');
same('did not arrive: nobody asked', null, (static function () use ($one, $closed, $next): ?string {
    fwrite($one, "deaf 127.0.0.1 {$closed} x");

    return $next($one, 0.2);
})());
foreach (['twice' => 'This socket has a function for what did not arrive already.', 'own' => '`net.hearUndelivered` is for a socket from `net.startDatagrams`.'] as $say => $problem) {
    fwrite($one, $say);
    same("did not arrive: {$say}", true, $until(static fn(): bool => str_contains($log(), $problem)));
}
proc_terminate($process, SIGTERM);

// In one piece, or not at all. On one machine all but the largest of IPv6 fit, and with a network of its own, if this user may have one, the limit is that of a usual one.

$source = $helpers . <<<'PEP'
    let one = net.bind("ADDRESS:0")?
    let two = net.bind("ADDRESS:0")?
    let to = net.local(two)
    for size in [FITS, LARGE] {
        let bytes = "x".repeat(size)
        for whole in [false, true, false] {
            let said = told(fn() { net.sendTo(one, to.address, to.port, bytes, "", whole)? })
            print("{size} {whole} {said} {(net.receive(two, if said == "fine" { 5 } else { 0 })? ?? net.Datagram { address: "", port: 0, bytes: "" }).bytes.len}")
        }
    }
    print(told(fn() { net.sendTo(one, to.address, to.port, "x".repeat(65508), "", true)? }))
    PEP;
$expected = static fn(int $fits, int $large, string $host): string => "{$fits} false fine {$fits}\n{$fits} true fine {$fits}\n{$fits} false fine {$fits}\n{$large} false fine {$large}\n"
    . "{$large} true Size: This datagram of {$large} bytes is too large for the way to {$host} in one piece. 0\n{$large} false fine {$large}\nSize: A datagram can have 65507 bytes, and this one has 65508.\n";
modes('in one piece', strtr($source, ['ADDRESS' => '[::1]', 'FITS' => '65000', 'LARGE' => '65507']), $expected(65000, 65507, '::1'));
if (execute(['unshare', '-rn', 'ip', 'link', 'set', 'lo', 'up', 'mtu', '1500'])[2] === 0) {
    foreach (['127.0.0.1' => ['127.0.0.1', 1472], '[::1]' => ['::1', 1452]] as $at => [$host, $fits]) {
        file_put_contents("{$directory}/one-piece", (new Compiler(strtr($source, ['ADDRESS' => $at, 'FITS' => (string) $fits, 'LARGE' => (string) ($fits + 1)]), 'test.pep'))->compile());
        chmod("{$directory}/one-piece", 0o700);
        same("in one piece with an MTU of 1500, {$host}", [$expected($fits, $fits + 1, $host), '', 0], execute(['unshare', '-rn', 'sh', '-c', "ip link set lo up mtu 1500 && timeout 10 {$directory}/one-piece"]));
    }
    // IPv4 through a socket of IPv6
    $mapped = strtr($source, ['"ADDRESS:0"' => '"[::]:0"', 'to.address' => '"127.0.0.1"', 'FITS' => '1472', 'LARGE' => '1473']);
    file_put_contents("{$directory}/one-piece", (new Compiler($mapped, 'test.pep'))->compile());
    same('in one piece, IPv4 through IPv6', [$expected(1472, 1473, '127.0.0.1'), '', 0], execute(['unshare', '-rn', 'sh', '-c', "ip link set lo up mtu 1500 && timeout 10 {$directory}/one-piece"]));
} else {
    echo "no network of its own for this user, so the usual MTU was not tried\n";
}

// What is about requests, in the function of a datagram and in a script.

[$port, $web] = [$freePort(), free_port()];
[$process, , , $log] = $start(<<<PEP
    program.serve([
        net.datagramListener("127.0.0.1:{$port}", fn(socket, datagram) {
            time.sleep(0.01)
            let ago = time.microseconds() - http.askedAt()
            net.sendTo(socket, datagram.address, datagram.port, "{ago >= 10000 && ago < 400000}") catch { _ -> {} }
        }),
        http.listener("127.0.0.1:{$web}", fn(_) { http.text("web") }),
    ])?
    PEP, 0, processors());
$until(static fn(): bool => substr_count($log(), 'Listening') === 2);
file_get_contents("http://127.0.0.1:{$web}/");
usleep(500_000);
same('http.askedAt is when the datagram came', 'true', $ask($client($port), 'x'));
proc_terminate($process, SIGTERM);
same('http.client in a piece of a script', ["127.0.0.1\n", '', 0], program(<<<'PEP'
    fn relay() fails net.Failed { net.startDatagrams("127.0.0.1:0", fn(_, _) { })? }
    let one = net.bind("127.0.0.1:0")?
    print(async.wait(async.start(fn() { http.client().address })))
    if net.local(one).port == 0 { relay()? }
    PEP));

// The STUN server of the guide, byte by byte.

preg_match('/^```pep stun\n(.*?)^```$/ms', (string) file_get_contents(__DIR__ . '/../../docs/guide.md'), $found);
$port = $freePort();
[$process, , $pid, $log] = $start(str_replace('0.0.0.0:3478', "[::]:{$port}", $found[1] ?? '', $count), 0, processors());
$until(static fn(): bool => str_contains($log(), 'Listening'));
same('STUN: the example', 1, $count);
$four = $client($port);
$six = $client($port, '[::1]');
for ($i = 0; $i < 20; $i++) {
    $id = random_bytes(12);
    // With attributes that say nothing here, as browsers send them.
    $attributes = $i % 2 === 0 ? '' : pack('nn', 0x8022, 4) . 'test';
    $request = pack('nnN', 1, strlen($attributes), 0x2112A442) . $id . $attributes;
    $answer = pack('nnN', 0x0101, 12, 0x2112A442) . $id . pack('nnCCn', 0x0020, 8, 0, 1, $portOf($four) ^ 0x2112) . pack('N', ip2long('127.0.0.1') ^ 0x2112A442);
    same("STUN: IPv4 {$i}", bin2hex($answer), bin2hex((string) $ask($four, $request)));
    $answer = pack('nnN', 0x0101, 24, 0x2112A442) . $id . pack('nnCCn', 0x0020, 20, 0, 2, $portOf($six) ^ 0x2112) . ((string) inet_pton('::1') ^ (pack('N', 0x2112A442) . $id));
    same("STUN: IPv6 {$i}", bin2hex($answer), bin2hex((string) $ask($six, $request)));
}
// What is no binding request gets nothing, and hurts nobody.
foreach (['', 'x', str_repeat("\0", 20), pack('nnN', 1, 4, 0x2112A442) . $id, pack('nnN', 1, 0, 1) . $id, pack('nnN', 0x0101, 0, 0x2112A442) . $id, random_bytes(1200)] as $wrong) {
    stream_socket_sendto($four, $wrong);
}
same('STUN: no answer to anything else', [null, 32, '', 0], [$next($four, 0.2), strlen((string) $ask($four, pack('nnN', 1, 0, 0x2112A442) . $id)), substr($log(), strlen("Listening on [::]:{$port}\n")), substr_count($log(), 'pep:')]);
proc_terminate($process, SIGTERM);
