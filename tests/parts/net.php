<?php

declare(strict_types=1);

// The module `net`: a connection of TCP that a program speaks on itself, with TLS from its start or from the middle of it. The other side is a
// server in here, with a port for each way to behave.

require __DIR__ . '/../support.php';
require __DIR__ . '/../authority.php';

$authority = new Authority($directory);
$ca = ['basicConstraints=critical,CA:true', 'keyUsage=critical,keyCertSign'];
$root = $authority->make('/CN=Test Root', null, $ca);
$leaf = $authority->make('/CN=leaf', $root, ['basicConstraints=CA:false', 'keyUsage=digitalSignature', 'extendedKeyUsage=serverAuth', 'subjectAltName=DNS:localhost,DNS:127.0.0.1']);
$other = $authority->make('/CN=other', $root, ['basicConstraints=CA:false', 'keyUsage=digitalSignature', 'extendedKeyUsage=serverAuth', 'subjectAltName=DNS:mail.example.com']);
$log = "{$directory}/log";

$secure = static function ($socket, array $certificate): bool {
    stream_context_set_option($socket, 'ssl', 'local_cert', $certificate[0]);
    stream_context_set_option($socket, 'ssl', 'local_pk', $certificate[1]);

    return @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_3_SERVER) === true;
};
// A client of the last program may leave when this test has ended and its folder is gone.
$note = static function (string $line) use ($log): void { @file_put_contents($log, "{$line}\n", FILE_APPEND); };
/** Answers each line with `got LINE`, until the client has gone. */
$echo = static function ($socket) use ($note): void {
    while (($line = @fgets($socket)) !== false) {
        fwrite($socket, 'got ' . $line);
    }
    $note('gone');
};
$waitsForEnd = static function ($socket) use ($note): void {
    while (!feof($socket) && fread($socket, 8192) !== false) {
    }
    $note('gone');
};
$servers = [
    'lines' => static fn($socket) => fwrite($socket, "one\r\ntwo\nth\rree\r\n\r\nlast"),
    'echo' => $echo,
    'silent' => $waitsForEnd,
    // Takes nothing at all, for a second.
    'full' => static fn($socket) => usleep(1_500_000),
    'slow' => static function ($socket) use ($waitsForEnd): void {
        fwrite($socket, 'be');
        usleep(1_300_000);
        fwrite($socket, "gun\r\n");
        $waitsForEnd($socket);
    },
    'long' => static function ($socket) use ($waitsForEnd): void {
        fwrite($socket, str_repeat('x', 100) . "\r\n" . str_repeat('y', 101) . "\r\n" . str_repeat('z', 200_000) . "\r\n");
        $waitsForEnd($socket);
    },
    // Says why and closes, before the client has written anything.
    'refuses' => static fn($socket) => fwrite($socket, "421 come back later\r\n"),
    'redis' => static function ($socket): void {
        $kept = [];
        while (($count = fgets($socket)) !== false) {
            $words = [];
            for ($i = (int) substr($count, 1); $i > 0; $i--) {
                $words[] = substr((string) stream_get_contents($socket, (int) substr((string) fgets($socket), 1) + 2), 0, -2);
            }
            if ($words[0] === 'SET') {
                $kept[$words[1]] = $words[2];
            }
            fwrite($socket, match ($words[0]) {
                'PING' => "+PONG\r\n",
                'SET' => "+OK\r\n",
                'GET' => isset($kept[$words[1]]) ? '$' . strlen($kept[$words[1]]) . "\r\n{$kept[$words[1]]}\r\n" : "$-1\r\n",
                default => "-ERR unknown command\r\n",
            });
        }
    },
    'smtp' => static function ($socket) use ($secure, $leaf, $directory): void {
        $isSafe = $isKnown = false;
        fwrite($socket, "220 mail.test ESMTP\r\n");
        while (($line = fgets($socket)) !== false) {
            $line = rtrim($line, "\r\n");
            $answer = match (true) {
                str_starts_with($line, 'EHLO ') => "250-mail.test\r\n" . ($isSafe ? '250-AUTH PLAIN' : '250-STARTTLS') . "\r\n250 SIZE 1000000",
                $line === 'STARTTLS' && !$isSafe => '220 go ahead',
                !$isSafe => '530 STARTTLS first',
                $line === 'AUTH PLAIN ' . base64_encode("\0shop\0secret") => '235 welcome',
                str_starts_with($line, 'MAIL FROM:'), str_starts_with($line, 'RCPT TO:') => '250 ok',
                $line === 'DATA' => '354 end with a dot',
                $line === 'QUIT' => '221 bye',
                default => '500 what?',
            };
            fwrite($socket, "{$answer}\r\n");
            if ($line === 'QUIT') {
                return;
            }
            if ($line === 'STARTTLS' && !($isSafe = $secure($socket, $leaf))) {
                return;
            }
            if ($line === 'DATA') {
                $mail = '';
                while (($line = fgets($socket)) !== false && $line !== ".\r\n") {
                    $mail .= $line[0] === '.' ? substr($line, 1) : $line;
                }
                file_put_contents("{$directory}/mail", $mail);
                fwrite($socket, "250 queued as 7\r\n");
            }
        }
    },
    'tls' => static function ($socket) use ($secure, $leaf, $echo, $note): void {
        // Its hello, before OpenSSL takes that: nobody may say there that this is HTTP.
        $read = [$socket];
        $write = $except = null;
        stream_select($read, $write, $except, 2);
        $hello = (string) stream_socket_recvfrom($socket, 4096, STREAM_PEEK);
        $note(str_contains($hello, 'localhost') && !str_contains($hello, 'http/1.1') ? 'a right hello' : 'a wrong hello');
        $secure($socket, $leaf) ? $echo($socket) : $note('no handshake');
    },
    'tls large' => static function ($socket) use ($secure, $leaf): void {
        $secure($socket, $leaf);
        $size = (int) fgets($socket);
        fwrite($socket, md5((string) stream_get_contents($socket, $size)) . "\r\n" . str_repeat('0123456789', 50_000) . "\r\n");
        // Who closes it says the end as TLS does.
    },
    'tls cut' => static function ($socket) use ($secure, $leaf): void {
        $secure($socket, $leaf);
        fwrite($socket, "half\r\n");
        // Without a word of TLS about the end, as somebody on the way could do it.
        posix_kill(getmypid(), SIGKILL);
    },
    // One that ends at TLS 1.2.
    'old' => static function ($socket) use ($leaf): void {
        stream_context_set_option($socket, 'ssl', 'local_cert', $leaf[0]);
        stream_context_set_option($socket, 'ssl', 'local_pk', $leaf[1]);
        @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER);
    },
    'another host' => static fn($socket) => $secure($socket, $other) ? $echo($socket) : null,
    'injected' => static function ($socket) use ($waitsForEnd): void {
        fgets($socket);
        fwrite($socket, "220 go ahead\r\n250 injected\r\n");
        $waitsForEnd($socket);
    },
    'injected later' => static function ($socket) use ($waitsForEnd): void {
        fgets($socket);
        fwrite($socket, "220 go ahead\r\n");
        usleep(100_000);
        fwrite($socket, "250 injected\r\n");
        $waitsForEnd($socket);
    },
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
        $ready = $listeners;
        $write = $except = [];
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
            // Else the client would not see the end before the next one comes.
            $socket !== false && fclose($socket);
        }
    }
    $leave();
}
array_map(fclose(...), $listeners);
register_shutdown_function(static fn() => posix_kill($pid, SIGKILL));

$with = static function (string $source) use ($ports, $root): string {
    $source = str_replace('TRUST', $root[0], $source);

    return (string) preg_replace_callback('/PORT\(([a-z ]+)\)/', static fn(array $found): string => (string) $ports[$found[1]], $source);
};
/** How many clients have gone since the log was emptied, once there are so many, or after two seconds. */
$gone = static function (int $wanted) use ($log): int {
    for ($end = microtime(true) + 2; ($count = substr_count((string) @file_get_contents($log), "gone\n")) < $wanted && microtime(true) < $end;) {
        usleep(10_000);
    }

    return $count;
};
$helpers = <<<'PEP'
    fn told(work: fn() fails net.Failed): string {
        work() catch { net.Failed { reason, problem } -> return "{reason}: {problem}" }
        "fine"
    }
    fn open(): int { (file.list("/proc/self/fd") catch { _ -> [] }).len }

    PEP;

// Lines and pieces

modes('net: lines, pieces and the end', $with($helpers . <<<'PEP'
    let before = open()
    let server = net.connect("127.0.0.1", PORT(lines))?
    print(open() - before)
    for i in 0..4 { print("[{(net.readLine(server)? ?? "none").replace("\r", "+")}]") }
    print(told(fn() { net.readLine(server)? }))
    print("{net.read(server, 3)? ?? "none"} {net.read(server)? ?? "none"} {net.read(server)? ?? "none"} {net.readLine(server)? ?? "none"}")
    net.close(server)
    net.close(server)
    print(open() - before)
    // What was read stays, whatever comes after it.
    let echo = net.connect("LOCALHOST.", PORT(echo), 5)?
    let mut all: list<string> = []
    for i in 0..5 {
        net.write(echo, "line {i} {"x".repeat(i * 1000)}\n")?
        all.push(net.readLine(echo)? ?? "none")
    }
    net.write(echo, "")?
    print(all.map(fn(line) { "{line.slice(0, 10)} {line.len}" }).join(", "))
    PEP), "1\n[one]\n[two]\n[th+ree]\n[]\nConnection: The server closed the connection in the middle of a line.\nlas t none none\n0\ngot line 0 11, got line 1 1011, got line 2 2011, got line 3 3011, got line 4 4011\n");

[$output, $errors, $status] = program($with($helpers . <<<'PEP'
    let long = net.connect("127.0.0.1", PORT(long))?
    print((net.readLine(long, 100)? ?? "none").len)
    print(told(fn() { net.readLine(long, 100)? }))
    // It is still there.
    print(told(fn() { net.readLine(long, 100)? }))
    print((net.readLine(long, 101)? ?? "none").len)
    print(told(fn() { net.readLine(long)? }))
    print((net.readLine(long, 200000)? ?? "none").len)
    // Why it has closed the connection can be read after a write that has failed.
    let refuses = net.connect("127.0.0.1", PORT(refuses))?
    time.sleep(0.1)
    let mut count = 0
    while told(fn() { net.write(refuses, "x")? }) == "fine" && count < 50 {
        count += 1
        time.sleep(0.01)
    }
    print(told(fn() { net.write(refuses, "x")? }))
    PEP));
same('net: a line that is too long', ["100\nSize: The server sent a line of more than 100 bytes.\nSize: The server sent a line of more than 100 bytes.\n101\nSize: The server sent a line of more than 65536 bytes.\n200000\nConnection: The server closed the connection.\n", '', 0], [$output, $errors, $status]);

// What cannot be

$closed = stream_socket_server('tcp://127.0.0.1:0');
$nobody = (int) substr((string) strrchr((string) stream_socket_get_name($closed, false), ':'), 1);
fclose($closed);
same('net: nobody to talk to', [implode("\n", [
    "Connection: Nothing listens at 127.0.0.1 on port {$nobody}.", 'Call: `` cannot be the name of a host.', 'Call: `a%20b%0D%0A` cannot be the name of a host.', 'Call: A port is one of 1 to 65535, and this one is 0.', 'Call: A port is one of 1 to 65535, and this one is 65536.',
    'Host: There is no host `nowhere.localhost.` ', '0', '',
]), '', 0], [str_replace("Connection: Nothing listens at ::1 on port 1.\n", "Host: There is no host `nowhere.localhost.` \n", program($helpers . <<<PEP
    let before = open()
    print(told(fn() { net.connect("127.0.0.1", {$nobody})? }))
    print(told(fn() { net.connect("", 25)? }))
    print(told(fn() { net.connect("a b\\r\\n", 25)? }))
    print(told(fn() { net.connect("localhost", 0)? }))
    print(told(fn() { net.connect("localhost", 65536)? }))
    print(told(fn() { net.connect("[::1]", 1)? }))
    print(open() - before)
    PEP)[0]), '', 0]);
foreach ([
    ['net.close(server)' . "\n" . 'net.write(server, "x")?', 'This connection is closed, or somebody else has opened it: one of the script is not for the requests of its server, and one of a request not for the next.'],
    ['net.readLine(server, 0)?', 'The `limit` of `net.readLine` can be 1 to 1048576 bytes, which is 1 MB. This one is 0.'],
    ['net.read(server, 1048577)?', '`net.read` can take 1 to 1048576 bytes at once, which is 1 MB. This was 1048577.'],
    ['net.read(server, 1, 0)?', 'The `seconds` of `net.read` can be 1 to 86400, which is a day. This was 0.'],
    ["let other = async.start(fn() { net.readLine(server) catch { _ -> none } })\nnet.read(server)?", 'Another piece of work waits for this connection. One can read from it while another one writes, and only one at a time once it goes over TLS.'],
    ["net.finish(server)\nnet.write(server, \"x\")?", '`net.finish` has said for this connection that nothing more comes, so `net.write` cannot send anything.'],
    ["let other = async.start(fn() { net.readLine(server, 9, 1) catch { _ -> none } })\nnet.close(server)", 'Another piece of work waits for this connection. Wait for that before `net.close`.'],
] as [$line, $problem]) {
    $lines = 1 + substr_count($line, "\n");
    [$output, $errors, $status] = program($with("let server = net.connect(\"127.0.0.1\", PORT(silent), 1)?\n{$line}"));
    same("net: refused, {$line}", ['', 1, true], [$output, $status, str_starts_with($errors, 'test.pep:' . ($lines + 1) . ':') && str_contains($errors, "  {$problem}\n")]);
}

// Time

// The servers of the programs before this may still be about to note that those have gone.
usleep(300_000);
@unlink($log);
[$output, $errors, $status] = program($with($helpers . <<<'PEP'
    let before = open()
    let start = time.milliseconds()
    let silent = net.connect("127.0.0.1", PORT(silent), 1)?
    print(told(fn() { net.readLine(silent)? }))
    print(told(fn() { net.read(silent)? }))
    // Nothing is lost: the first half of the line came within the first second.
    let slow = net.connect("127.0.0.1", PORT(slow))?
    print(told(fn() { net.readLine(slow, 100, 1)? }))
    print(net.readLine(slow, 100, 2)? ?? "none")
    // What was only sent in part leaves nothing that could go on.
    let full = net.connect("127.0.0.1", PORT(full), 1)?
    print(told(fn() { net.write(full, "x".repeat(20000000))? }))
    print(told(fn() { net.read(full)? }))
    print(open() - before)
    let took = time.milliseconds() - start
    print(took >= 4000 && took < 7000)
    PEP));
$late = 'Time: The server did not take all of a text within 1 second.';
same('net: the time is over', ["Time: No whole line came from the server within 1 second.\nTime: Nothing came from the server within 1 second.\nTime: No whole line came from the server within 1 second.\nbegun\n{$late}\n{$late}\n2\ntrue\n", '', 0], [$output, $errors, $status]);
same('net: the end of the script closes them', 2, $gone(2));

// The servers of the programs before this may still be about to note that those have gone.
usleep(300_000);
@unlink($log);
[$output, $errors, $status] = program($with($helpers . <<<'PEP'
    fn outcome(o: async.Outcome<string>): string { match o { Done { value } -> value, Mistake { message, cause, line } -> "{cause} {line}: {message}" } }
    let before = open()
    let zero = [0][0]
    let own = net.connect("127.0.0.1", PORT(slow))?
    // Others go on while one waits.
    let mut order: list<string> = []
    let waits = async.start(fn(): string { net.readLine(net.connect("127.0.0.1", PORT(slow)) catch { _ -> return "-" }) catch { _ -> none } ?? "none" })
    print(async.wait(async.start(fn() { "first" })))
    print(outcome(async.attempt(fn(): string {
        let server = net.connect("127.0.0.1", PORT(silent)) catch { _ -> return "no server" }
        net.readLine(server) catch { net.Failed { problem } -> return problem }
        "a line"
    }, 0.2)))
    print(outcome(async.attempt(fn(): string {
        let server = net.connect("127.0.0.1", PORT(silent)) catch { _ -> return "no server" }
        "{1 / zero}"
    })))
    print(outcome(async.attempt(fn(): string { (net.readLine(own) catch { _ -> none }) ?? "none" }, 0.2)))
    // The two that were opened in there are closed. Left are the one from outside, which has lost nothing, that of the piece that waits, and the loop.
    print(open() - before)
    let kept = match async.attempt(fn() { net.connect("127.0.0.1", PORT(echo)) catch { _ -> own } }, 5) { Done { value } -> value, Mistake -> own }
    net.write(kept, "still here\n")?
    print(net.readLine(kept)? ?? "none")
    print(net.readLine(own)? ?? "none")
    print(async.wait(waits))
    let answers = async.map([1, 2, 3], fn(i): string fails net.Failed {
        let server = net.connect("127.0.0.1", PORT(echo))?
        defer { net.close(server) }
        net.write(server, "{i}\n")?
        net.readLine(server)? ?? "none"
    })?
    print(answers.join(" "))
    // A write that was cut off by the time of an attempt is for good.
    let full = net.connect("127.0.0.1", PORT(full))?
    print(outcome(async.attempt(fn(): string { told(fn() { net.write(full, "x".repeat(20000000))? }) }, 0.2)))
    print(told(fn() { net.read(full)? }))
    PEP));
$over = 'This still waited when the time of its `async.attempt` was over: 0.2 seconds.';
same('net: attempts and pieces of work', [[
    'first', "TimeOver: {$over}", 'Wrong: Division by zero.', "TimeOver: {$over}", '3', 'got still here', 'begun', 'begun', 'got 1 got 2 got 3', "TimeOver: {$over}",
    'Time: The time of an `async.attempt` was over in the middle of what was sent here, so this connection is closed.', '',
], '', 0], [explode("\n", (string) preg_replace('/^(\w+) \d+: /m', '$1: ', $output)), $errors, $status]);

// One piece reads while another one writes, also in a script, and the end of one side goes through before that of the other.
modes('net: one reads and one writes', $with(<<<'PEP'
    let echo = net.connect("127.0.0.1", PORT(echo), 5)?
    let hears = async.start(fn() {
        let mut size = 0
        while true { size += (net.readLine(echo, 1000000) catch { _ -> break } ?? break).len }
        size
    })
    time.sleep(0.01)
    for i in 0..20 { net.write(echo, "x".repeat(300000) + "\n")? }
    net.finish(echo)
    print(async.wait(hears))
    PEP), "6000080\n");
[$output, $errors, $status] = program($with(<<<'PEP'
    let server = net.connect("localhost", PORT(tls), 1)?
    net.secure(server, "localhost", true, "TRUST")?
    let hears = async.start(fn() { net.readLine(server) catch { _ -> none } })
    net.write(server, "x")?
    PEP));
same('net: only one at a time over TLS', [1, true], [$status, str_contains($errors, 'only one at a time once it goes over TLS')]);

// TLS

$secured = $with($helpers . <<<'PEP'
    let server = net.connect("localhost", PORT(tls))?
    net.secure(server, "Localhost", true, "TRUST")?
    net.write(server, "hello\r\n")?
    print(net.readLine(server)? ?? "none")
    net.write(server, "a\nb\n")?
    print("{net.readLine(server)? ?? "none"} {net.readLine(server)? ?? "none"}")
    net.close(server)
    PEP);
// The servers of the programs before this may still be about to note that those have gone.
usleep(300_000);
@unlink($log);
modes('net: TLS from the start', $secured, "got hello\ngot a got b\n");
same('net: goodbye, and a hello that is not about HTTP', [6, 6], [$gone(6), substr_count((string) file_get_contents($log), "a right hello\n")]);

$text = str_repeat("0123456789abcdef\n", 60_000);
same('net: much over TLS', [md5($text) . " 500000 none\n", '', 0], program($with(<<<'PEP'
    let server = net.connect("localhost", PORT(tls large), 10)?
    net.secure(server, "localhost", true, "TRUST")?
    let text = "0123456789abcdef\n".repeat(60000)
    net.write(server, "{text.len}\n{text}")?
    let sum = net.readLine(server)? ?? "none"
    let mut line = ""
    while line.len < 500002 { line += net.read(server, 7000)? ?? break }
    print("{sum} {line.trim().len} {net.read(server)? ?? "none"}")
    PEP)));

$untrusted = 'Certificate: The certificate of localhost is not trusted: ';
[$output, $errors, $status] = program($with($helpers . <<<'PEP'
    let before = open()
    let mut all: list<net.Connection> = []
    fn secured(port: int, host: string, trust: string, verify: bool = true): string {
        let server = net.connect("localhost", port) catch { _ -> return "no server" }
        let said = told(fn() { net.secure(server, host, verify, trust)? })
        // Nothing goes on without TLS after that.
        if said != "fine" { assert told(fn() { net.write(server, "password")? }) == said && told(fn() { net.readLine(server)? }) == said }
        said
    }
    print(secured(PORT(tls), "localhost", ""))
    print(secured(PORT(another host), "localhost", "TRUST"))
    print(secured(PORT(another host), "mail.example.com", "TRUST"))
    print(secured(PORT(another host), "localhost", "", false))
    print(secured(PORT(tls), "a b", "TRUST"))
    print(secured(PORT(tls), "localhost", "/nowhere"))
    print(secured(PORT(lines), "localhost", "TRUST"))
    // Only the two that went well are open.
    print(open() - before)
    let cut = net.connect("localhost", PORT(tls cut))?
    net.secure(cut, "localhost", true, "TRUST")?
    print(net.readLine(cut)? ?? "none")
    print(told(fn() { net.readLine(cut)? }))
    PEP));
$output = explode("\n", $output);
same('net: a certificate that is not right', [true, true, 'fine', 'fine', 'Call: `a%20b` cannot be the name of a host.', 'Call: There is no certificate in the file `/nowhere` that `trust` names.', 'Connection: What answers there does not speak TLS.', '2', 'half', 'Connection: The connection was cut off before the answer was complete.', '', '', 0],
    [str_starts_with($output[0], $untrusted), str_starts_with($output[1], $untrusted) && str_contains($output[1], 'mail.example.com'), ...array_slice($output, 2), $errors, $status]);
same('net: a server that ends at TLS 1.2', ["Connection: The server only speaks TLS 1.2 or older, which Pep does not: it needs TLS 1.3 (TLS alert 70).\n", '', 0], program($with($helpers . "let old = net.connect(\"localhost\", PORT(old))?\nprint(told(fn() { net.secure(old, \"localhost\", true, \"TRUST\")? }))")));
same('net: TLS twice', 1, program($with("let s = net.connect(\"localhost\", PORT(tls))?\nnet.secure(s, \"localhost\", false)?\nnet.secure(s, \"localhost\", false)?"))[2]);

// STARTTLS

// The servers of the programs before this may still be about to note that those have gone.
usleep(300_000);
@unlink($log);
[$output, $errors, $status] = program($with($helpers . <<<'PEP'
    for port in [PORT(injected), PORT(injected later)] {
        let server = net.connect("127.0.0.1", port, 5)?
        net.write(server, "STARTTLS\r\n")?
        print(net.readLine(server)? ?? "none")
        print(told(fn() { net.secure(server, "localhost", true, "TRUST")? }))
        print(told(fn() { net.readLine(server)? }).slice(0, 10))
    }
    PEP));
same('net: what was put behind the answer to STARTTLS', ["220 go ahead\nAnswer: There is something from before TLS that was not read yet. Anybody on the way could have sent it, so this connection is not safe.\nAnswer: Th\n220 go ahead\nConnection: What answers there does not speak TLS.\nConnection\n", '', 0], [$output, $errors, $status]);

$smtp = $with(<<<'PEP'
    error Refused { answer: string }
    // An answer can have several lines, all but the last with a `-` after its number.
    fn ask(server: net.Connection, line: string, wanted: string): string fails net.Failed, Refused {
        if line != "" { net.write(server, line + "\r\n")? }
        let mut all: list<string> = []
        while true {
            let answer = net.readLine(server, 2000)? ?? fail Refused { answer: "nothing" }
            all.push(answer)
            if answer.slice(3, 4) != "-" { break }
        }
        if !all[all.len - 1].startsWith(wanted) { fail Refused { answer: all[all.len - 1] } }
        all.join("|")
    }
    fn send(to: string, text: string): string fails net.Failed, Refused {
        let server = net.connect("localhost", PORT(smtp), 5)?
        defer { net.close(server) }
        ask(server, "", "220")?
        assert ask(server, "EHLO shop.test", "250")?.contains("STARTTLS")
        ask(server, "STARTTLS", "220")?
        net.secure(server, "localhost", true, "TRUST")?
        assert !ask(server, "EHLO shop.test", "250")?.contains("STARTTLS")
        ask(server, "AUTH PLAIN " + ([0].fromBytes() + "shop" + [0].fromBytes() + "secret").base64(), "235")?
        ask(server, "MAIL FROM:<shop@shop.test>", "250")?
        ask(server, "RCPT TO:<{to}>", "250")?
        ask(server, "DATA", "354")?
        let lines = text.lines().map(fn(line) { if line.startsWith(".") { "." + line } else { line } })
        let answer = ask(server, lines.join("\r\n") + "\r\n.", "250")?
        ask(server, "QUIT", "221")?
        answer
    }
    print(send("a@b.test", "Subject: Your order\n\nHello,\n.hidden\nbye")?)
    PEP);
same('net: a mail over SMTP', ["250 queued as 7\n", '', 0, "Subject: Your order\r\n\r\nHello,\r\n.hidden\r\nbye\r\n"], [...program($smtp), (string) @file_get_contents("{$directory}/mail")]);

// The example of the guide, with the server of this test in place of the one that it names.
preg_match('/^```pep mail\n(.*?)^```$/ms', (string) file_get_contents(__DIR__ . '/../../docs/guide.md'), $found);
$example = str_replace(['"smtp.example.com", 587', 'net.secure(server, "smtp.example.com")'], ['"localhost", PORT(smtp)', 'net.secure(server, "localhost", true, "TRUST")'], $found[1] ?? '', $count);
same('net: the mail of the guide', [2, "250 queued as 7\n", '', 0, "Subject: Your order\r\n\r\nIt is on its way.\r\n"], [$count, ...program($with($example)), (string) @file_get_contents("{$directory}/mail")]);

same('net: a server like Redis', ["PONG\nOK\ntwo\r\nlines\nnone\nERR unknown command\n", '', 0], program($with(<<<'PEP'
    error Wrong { answer: string }
    fn ask(server: net.Connection, words: list<string>): string? fails net.Failed, Wrong {
        net.write(server, "*{words.len}\r\n" + words.map(fn(word) { "${word.len}\r\n{word}\r\n" }).join(""))?
        let answer = net.readLine(server)? ?? fail Wrong { answer: "nothing" }
        if answer.startsWith("-") { fail Wrong { answer: answer.slice(1) } }
        if !answer.startsWith("$") { return answer.slice(1) }
        let size = answer.slice(1).toInt() ?? -1
        if size < 0 { return none }
        let mut text = ""
        while text.len < size + 2 { text += net.read(server, size + 2 - text.len)? ?? fail Wrong { answer: text } }
        text.slice(0, size)
    }
    let redis = net.connect("127.0.0.1", PORT(redis))?
    print(ask(redis, ["PING"])? ?? "none")
    print(ask(redis, ["SET", "a", "two\r\nlines"])? ?? "none")
    print(ask(redis, ["GET", "a"])? ?? "none")
    print(ask(redis, ["GET", "b"])? ?? "none")
    ask(redis, ["FLY"]) catch { Wrong { answer } -> print(answer), net.Failed -> print("failed") }
    PEP)));

// A server: others are answered while a request waits, and what a request has opened is gone with it, however that ended.
// The servers of the programs before this may still be about to note that those have gone.
usleep(300_000);
@unlink($log);
$folder = files(['app.pep' => $with($helpers . <<<'PEP'
    fn text(request: http.Request, script: net.Connection): string fails net.Failed {
        if request.path == "/open" { return "{open()}" }
        if request.path == "/of-the-script" { return net.readLine(script)? ?? "none" }
        let server = net.connect("localhost", if request.path == "/tls" { PORT(tls) } else if request.path == "/echo" { PORT(echo) } else if request.path == "/slow" { PORT(slow) } else { PORT(silent) }, 1)?
        if request.path == "/tls" { net.secure(server, "localhost", true, "TRUST")? }
        if request.path == "/mistake" { return "{1 / request.query.len}" }
        if request.path == "/pieces" {
            let more = async.map([1, 2], fn(_): string { net.connect("127.0.0.1", PORT(silent)) catch { _ -> return "no" }
                "yes" })
            return more.join(" ")
        }
        if request.path != "/silent" && request.path != "/slow" { net.write(server, "hello\n")? }
        net.readLine(server, 100, 2)? ?? "none"
    }
    let script = net.connect("127.0.0.1", PORT(echo)) catch { _ -> program.exit(3) }
    http.serve("127.0.0.1:PEP_PORT", fn(request) {
        http.text(text(request, script) catch { net.Failed { reason, problem } -> return http.Response { status: 502, body: "{reason}: {problem}" } })
    })?
    PEP)]);
require __DIR__ . '/../ports.php';
$port = free_port();
file_put_contents("{$folder}/app.pep", str_replace('PEP_PORT', (string) $port, (string) file_get_contents("{$folder}/app.pep")));
same('net: the server builds', ['', '', 0], execute([PHP_BINARY, '-n', __DIR__ . '/../../bin/pep', 'build', "{$folder}/app.pep"]));
// One processor is one worker.
$server = proc_open(['taskset', '-c', processors(), "{$folder}/app"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', "{$folder}/errors", 'w']], $pipes);
$start = static function (string $path) use ($port) {
    for ($i = 0; $i < 200 && ($socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $problem, 1)) === false; $i++) {
        usleep(10_000);
    }
    fwrite($socket, "GET {$path} HTTP/1.1\r\nHost: a\r\nConnection: close\r\n\r\n");

    return $socket;
};
$finish = static function ($socket): string {
    stream_set_timeout($socket, 10);
    $answer = (string) stream_get_contents($socket);

    return substr($answer, 9, 3) . ' ' . substr((string) strstr($answer, "\r\n\r\n"), 4);
};
$ask = static fn(string $path): string => $finish($start($path));
$before = $ask('/open');
same('net: in a server', ['200 got hello', '200 got hello', '200 yes yes', '500 Something went wrong here.' . "\n", '502 Time: No whole line came from the server within 2 seconds.', '500 Something went wrong here.' . "\n"],
    [$ask('/echo'), $ask('/tls'), $ask('/pieces'), $ask('/mistake'), $ask('/silent'), $ask('/of-the-script')]);
same('net: a mistake with the connection of the script says why', true, str_contains((string) file_get_contents("{$folder}/errors"), 'one of the script is not for the requests of its server'));
$slow = [$start('/slow'), $start('/slow'), $start('/silent')];
// One client does not wait for its answer.
fclose($start('/slow'));
$from = microtime(true);
$quick = $ask('/echo');
$took = microtime(true) - $from;
same('net: others go on', ['200 got hello', true, '200 begun', '200 begun', '502 Time: No whole line came from the server within 2 seconds.'], [$quick, $took < 0.6, ...array_map($finish, $slow)]);
// echo, tls, three of pieces, mistake, silent, two slow and one that nobody waited for, silent, echo.
same('net: all of them are closed', [12, $before], [$gone(12), $ask('/open')]);
proc_terminate($server);
proc_close($server);
