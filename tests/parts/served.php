<?php

declare(strict_types=1);

// Connections that a program takes and speaks on itself, net.serve, and several listeners in one program, program.serve. The clients are in here, in plain PHP. Most of it runs
// twice: with a program as users get it, and with one whose freed memory is filled with junk and used again.

use Pep\Compiler;
use Pep\Target;

require __DIR__ . '/../support.php';
require __DIR__ . '/../ports.php';

/** Builds a server and starts it. Its program has PORT and the like already filled in. */
$start = static function (string $source, int $checking = 0, string $processors = '', int $files = 0) use ($directory): array {
    static $number = 0;
    $file = "{$directory}/server-" . ++$number;
    $program = (new Compiler(str_replace('DIRECTORY', $directory, $source), 'served.pep'))->with($checking, false)->compile();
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
/** @return resource Every read of it has an end, so a server that says nothing is a failure and no test that hangs. */
$connect = static function (int $port, string $host = '127.0.0.1', int $room = 0) {
    $context = stream_context_create($room === 0 ? [] : ['socket' => ['so_rcvbuf' => $room]]);
    $socket = stream_socket_client("tcp://{$host}:{$port}", $code, $problem, 5, STREAM_CLIENT_CONNECT, $context) ?: throw new RuntimeException($problem);
    stream_set_timeout($socket, 5);

    return $socket;
};
/** Sends a line and gives the next one, or what came in place of it. */
$ask = static function ($socket, string $line): string {
    @fwrite($socket, "{$line}\r\n");
    $answer = fgets($socket);

    return $answer === false ? (feof($socket) ? 'end' : 'nothing') : rtrim($answer, "\r\n");
};
$ended = static fn($socket): bool => fgets($socket) === false && feof($socket);
/** What the functions have written down so far, once there are so many lines. */
$notes = static function (int $wanted = 1) use ($directory, $until): string {
    $read = static fn(): string => (string) @file_get_contents("{$directory}/notes");
    $until(static fn(): bool => substr_count($read(), "\n") >= $wanted, 8);
    $text = $read();
    @unlink("{$directory}/notes");

    return $text;
};
$children = static fn(int $pid): array => array_values(array_filter(explode(' ', trim((string) @file_get_contents("/proc/{$pid}/task/{$pid}/children")))));

$helpers = <<<'PEP'
    fn note(text: string) { file.append("DIRECTORY/notes", text + "\n") catch { _ -> {} } }

    fn told(work: fn() fails net.Failed): string {
        work() catch { net.Failed { reason, problem } -> return "{reason}: {problem}" }
        "fine"
    }

    fn files(): int { (file.list("/proc/self/fd") catch { _ -> [] }).len }

    PEP;
$source = $helpers . <<<'PEP'
    fn answer(connection: net.Connection, line: string): string fails net.Failed {
        let words = line.split(" ")
        match words[0] {
            "peer" -> {
                let peer = net.peer(connection)
                "{peer.address} {peer.port}"
            }
            "files" -> "{files()}"
            "worker" -> "{program.processId()}"
            "sleep" -> {
                time.sleep(0.4)
                "slept"
            }
            "mistake" -> "{1 / (words.len - 1)}"
            "client" -> http.client().address
            "asked" -> "[{http.asked().path}]"
            "secure" -> {
                net.secure(connection, "localhost")?
                "never"
            }
            "take" -> {
                // So many bytes, whatever is in them.
                let wanted = words[1].toInt() ?? 0
                let mut text = ""
                while text.len < wanted { text += net.read(connection, (wanted - text.len).min(100000))? ?? break }
                crypto.sha256(text)
            }
            "skip" -> {
                let mut left = words[1].toInt() ?? 0
                while left > 0 { left -= (net.read(connection, left.min(1000000))? ?? break).len }
                "skipped"
            }
            "give" -> {
                net.write(connection, "0123456789abcdef".repeat((words[1].toInt() ?? 0) / 16))?
                ""
            }
            "wait" -> {
                let first = told(fn() { net.readLine(connection, 100, 1)? })
                "{first} {net.readLine(connection)? ?? "none"}"
            }
            "attempt" -> match async.attempt(fn() { net.readLine(connection) catch { _ -> none } }, 0.2) {
                Done -> "done"
                Mistake { cause } -> "{cause} {net.readLine(connection)? ?? "none"}"
            }
            "readers" -> {
                let other = async.start(fn() { net.readLine(connection) catch { _ -> none } })
                net.readLine(connection)?
                async.wait(other) ?? "none"
            }
            "both" -> {
                let hears = async.start(fn() { told(fn() { net.readLine(connection, 1000, 60)? }) })
                let said = told(fn() { net.write(connection, "0123456789abcdef".repeat(2000000))? })
                note("wrote {said}")
                note("heard {async.wait(hears)}")
                "never"
            }
            "rest" -> {
                // Says that this is all, and still hears what the client has.
                net.write(connection, "all\r\n")?
                net.finish(connection)
                net.finish(connection)
                let mut text = ""
                while true { text += net.read(connection)? ?? break }
                note("rest {text.len}")
                "never"
            }
            _ -> "got {line}"
        }
    }

    fn talk(connection: net.Connection) {
        while !program.stopping() {
            let line = net.readLine(connection, 1000) catch {
                net.Failed { reason, problem } -> {
                    note("{reason}: {problem}")
                    break
                }
            } ?? break
            if line == "leave" { return }
            if line == "close" {
                net.write(connection, "bye\r\n") catch { _ -> {} }
                net.close(connection)
                net.close(connection)
                note("closed")
                continue
            }
            let said = answer(connection, line) catch {
                net.Failed { reason, problem } -> {
                    note("{reason}: {problem}")
                    break
                }
            }
            net.write(connection, said + "\r\n") catch {
                net.Failed { reason, problem } -> {
                    note("{reason}: {problem}")
                    break
                }
            }
        }
    }

    // One piece hears what the client says, and the other one tells it what is new, at the same moment.
    fn news(connection: net.Connection) {
        let hears = async.start(fn() {
            while true {
                let line = net.readLine(connection, 1000, 60) catch { _ -> break } ?? break
                net.write(connection, "you {line}\r\n") catch { _ -> break }
                shared.add("news of {program.processId()}", 1, 60)
            }
            shared.post("news", "")
            true
        })
        let mut seen = shared.posted("news")
        net.write(connection, "ready {program.processId()}\r\n") catch { _ -> return }
        while !program.stopping() && async.wait(hears, 0) == none {
            if shared.wait("news", seen, 30) == seen { continue }
            for post in shared.posts("news", seen) {
                seen = post.id
                if post.text != "" { net.write(connection, "news {post.text}\r\n") catch { _ -> return } }
            }
        }
    }

    // Both ways at once, until each side has said that this is all.
    fn pass(from: net.Connection, to: net.Connection): bool {
        while true {
            let some = net.read(from, 65536, 60) catch { _ -> break } ?? break
            net.write(to, some) catch { _ -> break }
        }
        net.finish(to)
        true
    }

    fn proxy(client: net.Connection) {
        let server = net.connect("127.0.0.1", TALK) catch { _ -> return }
        let back = async.start(fn() { pass(server, client) })
        pass(client, server)
        async.wait(back)
    }

    fn handle(request: http.Request): http.Response {
        if request.path == "/post" { return http.text("{shared.post("news", request.query)}") }
        if request.path == "/sleep" { time.sleep(1) }
        http.text("{request.path} {http.client().address} {program.processId()} {files()}")
    }

    fn other(request: http.Request): http.Response { http.text("other {1 / request.query.len}") }

    PEP;
$ports = array_map(static fn(): int => free_port(), array_flip(['talk', 'six', 'news', 'proxy', 'http', 'other']));
$source = str_replace('TALK', (string) $ports['talk'], $source);
$serve = <<<PEP
    program.serve([
        net.listener("127.0.0.1:{$ports['talk']}", talk, net.Settings { seconds: 3 }),
        http.listener("127.0.0.1:{$ports['http']}", handle, http.Settings { log: true }),
        net.listener("[::1]:{$ports['six']}", talk),
        net.listener("127.0.0.1:{$ports['news']}", news),
        net.listener("127.0.0.1:{$ports['proxy']}", proxy),
        http.listener("127.0.0.1:{$ports['other']}", other, http.Settings { bodyLimit: 10, problem: fn(status, _) { http.Response { status, body: "no {status}" } } }),
    ], program.Serving { stopLimit: 5 })?
    print("behind it")
    PEP;
$get = static function (string $path, string $who = 'http', string $body = '') use ($connect, $ports): string {
    $socket = $connect($ports[$who]);
    fwrite($socket, "POST {$path} HTTP/1.1\r\nHost: a\r\nConnection: close\r\nContent-Length: " . strlen($body) . "\r\n\r\n{$body}");
    $answer = (string) stream_get_contents($socket);

    return substr($answer, 9, 3) . ' ' . substr((string) strstr($answer, "\r\n\r\n"), 4);
};

foreach (['as it is' => 0, 'with junk' => 2] as $how => $checking) {
    [$process, $file, $pid, $log] = $start($source . $serve, $checking, processors());
    same("{$how}: the server starts", true, $until(static fn(): bool => substr_count($log(), 'Listening on ') === 6));
    same("{$how}: it says where", ["Listening on 127.0.0.1:{$ports['talk']}", "Listening on http://127.0.0.1:{$ports['http']}", "Listening on [::1]:{$ports['six']}"], array_slice(explode("\n", $log()), 0, 3));
    // Makes the files that stay: that for `shared`.
    $first = $connect($ports['news']);
    fgets($first);
    fclose($first);
    usleep(50_000);
    $one = $connect($ports['talk']);
    $before = (int) $ask($one, 'files');

    // Lines, pieces and both kinds of address

    same("{$how}: lines", ['got one', 'got two', 'got '], [$ask($one, "one\r\ntwo"), rtrim((string) fgets($one)), $ask($one, '')]);
    same("{$how}: who it is", str_replace(':', ' ', (string) stream_socket_get_name($one, false)), $ask($one, 'peer'));
    $six = $connect($ports['six'], '[::1]');
    same("{$how}: who it is, with a long address", '::1 ' . substr((string) strrchr((string) stream_socket_get_name($six, false), ':'), 1), $ask($six, 'peer'));
    $bytes = random_bytes(1_500_000);
    fwrite($one, "take 1500000\n");
    fwrite($one, $bytes);
    same("{$how}: many bytes", [hash('sha256', $bytes), 'got more'], [rtrim((string) fgets($one)), $ask($one, 'more')]);
    fwrite($one, "give 3200000\n");
    same("{$how}: and back", [str_repeat('0123456789abcdef', 200_000), "\r\n"], [(string) stream_get_contents($one, 3_200_000), fgets($one)]);
    same("{$how}: there is no request here", '[]', $ask($one, 'asked'));

    // One worker: others go on while one waits

    $many = [];
    for ($i = 0; $i < 50; $i++) {
        $many[] = $connect($ports['talk']);
    }
    $began = microtime(true);
    foreach ($many as $socket) {
        fwrite($socket, "sleep\n");
    }
    same("{$how}: another one meanwhile", ['got now', true], [$ask($one, 'now'), microtime(true) - $began < 0.3]);
    same("{$how}: all wait at once", [array_fill(0, 50, "slept\r\n"), true], [array_map(fgets(...), $many), microtime(true) - $began < 2]);
    same("{$how}: they are open", $before + 51, (int) $ask($one, 'files'));
    foreach ($many as $i => $socket) {
        // Some leave in the middle of a line, and some with something that they have not read.
        $i % 3 === 0 && fwrite($socket, $i % 2 === 0 ? 'half' : "give 1600000\n");
        fclose($socket);
    }
    unset($many, $socket);
    fclose($six);
    same("{$how}: nothing is left of those who have gone", true, $until(static fn(): bool => (int) $ask($one, 'files') <= $before));
    $notes(17);

    // What a function does wrong, and how one ends

    foreach (['mistake' => 'Division by zero.', 'client' => '`net.peer(connection)` says who that is.', 'secure' => '`net.secure` is for a connection from `net.connect`.'] as $line => $problem) {
        same("{$how}: {$line}", ['end', 1], [$ask($two = $connect($ports['talk']), $line), substr_count($log(), $problem)]);
    }
    same("{$how}: the worker lives", 'got still', $ask($one, 'still'));
    $two = $connect($ports['talk']);
    // Linux would take the last line from a client that has sent more when the connection just closed.
    fwrite($two, "close\nand\nmore");
    usleep(100_000);
    same("{$how}: closed by its function", ["bye\r\n", true, "closed\n"], [fgets($two), $ended($two), $notes()]);
    same("{$how}: closed for the function too", true, $until(static fn(): bool => str_contains($log(), 'This connection is closed, or somebody else has opened it')));
    same("{$how}: the function comes to its end", 'end', $ask($connect($ports['talk']), 'leave'));
    $two = $connect($ports['talk']);
    fwrite($two, "rest\n");
    same("{$how}: this side has said all", ["all\r\n", true], [fgets($two), $ended($two)]);
    fwrite($two, str_repeat('x', 100_000));
    fclose($two);
    same("{$how}: and hears the rest", "rest 100000\n", explode("Call", $notes())[0]);
    same("{$how}: writes nothing after that", true, $until(static fn(): bool => str_contains($log(), '`net.finish` has said for this connection that nothing more comes')));

    // Limits

    $two = $connect($ports['talk']);
    same("{$how}: a line that is too long", ['end', "Size: The client sent a line of more than 1000 bytes.\n"], [$ask($two, str_repeat('x', 1001)), $notes()]);
    unset($one, $two);
    $began = microtime(true);
    $silent = $connect($ports['talk']);
    $deaf = $connect($ports['talk'], room: 16384);
    fwrite($deaf, "give 32000000\n");
    $late = $connect($ports['talk']);
    fwrite($late, "wait\n");
    usleep(1_600_000);
    fwrite($late, "at last\n");
    same("{$how}: the time of one call", 'Time: No whole line came from the client within 1 second. at last', rtrim((string) fgets($late)));
    same("{$how}: one that says nothing", true, $ended($silent));
    $lines = explode("\n", rtrim($notes(2)));
    sort($lines);
    same("{$how}: which the function hears", ['Time: No whole line came from the client within 3 seconds.', 'Time: The client did not take all of a text within 3 seconds.'], $lines);
    same("{$how}: in time", true, microtime(true) - $began < 5.5);
    unset($deaf, $silent, $late);
    $one = $connect($ports['talk']);
    fwrite($one, "attempt\n");
    usleep(500_000);
    same("{$how}: the time of an attempt", 'TimeOver after it', $ask($one, 'after it'));
    $began = microtime(true);
    same("{$how}: two that read, and the mistake ends both", ['end', true, 1], [$ask($connect($ports['talk']), 'readers'), microtime(true) - $began < 1, substr_count($log(), 'One can read from it while another one writes')]);

    // One that reads and one that writes, and the client takes nothing any more or is gone
    unset($one);
    $notes(0);
    $deaf = $connect($ports['talk'], room: 16384);
    fwrite($deaf, "both\n");
    $late = 'Time: The client did not take all of a text within 3 seconds.';
    same("{$how}: both hear that it is broken", "wrote {$late}\nheard {$late}\n{$late}\n", $notes(3));
    $deaf = $connect($ports['talk'], room: 16384);
    fwrite($deaf, "both\n");
    usleep(300_000);
    $began = microtime(true);
    fclose($deaf);
    same("{$how}: both hear that it is gone", [1, true], [preg_match('/^wrote Connection: The client .*\nheard (?:fine|Connection: The client .*)\nConnection: /', $heard = $notes(3)) ?: $heard, microtime(true) - $began < 1]);
    $one = $connect($ports['talk']);

    // What a request says reaches a connection, which hears its own client all the while

    $news = $connect($ports['news']);
    same("{$how}: ready", 1, preg_match('/^ready \d+\r\n$/', (string) fgets($news)));
    $number = (int) substr($get('/post?hello'), 4);
    same("{$how}: news from a request", ["news hello\r\n", 'you there?'], [fgets($news), $ask($news, 'there?')]);
    same("{$how}: and once more", ['200 ' . ($number + 1), "news again\r\n"], [$get('/post?again'), fgets($news)]);
    fclose($news);

    // Both ways at once through a proxy

    $through = $connect($ports['proxy']);
    same("{$how}: through a proxy", ['got one', 'got two'], [$ask($through, 'one'), $ask($through, 'two')]);
    fwrite($through, "take 1500000\n{$bytes}");
    same("{$how}: many bytes through it", hash('sha256', $bytes), rtrim((string) fgets($through)));
    fwrite($through, "give 3200000\n");
    same("{$how}: and back through it", md5(str_repeat('0123456789abcdef', 200_000)), md5((string) stream_get_contents($through, 3_200_000)));
    fgets($through);
    fwrite($through, "last\n");
    stream_socket_shutdown($through, STREAM_SHUT_WR);
    same("{$how}: the end goes through too", ["got last\r\n", true], [fgets($through), $ended($through)]);

    // HTTP beside it, each with its own settings

    same("{$how}: requests", [1, '413 no 413', '500 no 500'], [preg_match('~^200 /here 127\.0\.0\.1 \d+ \d+$~D', $get('/here')), $get('/', 'other', str_repeat('x', 11)), $get('/', 'other')]);
    same("{$how}: the log is that of one of them", [1, 0], [substr_count($log(), 'POST /here 200 '), substr_count($log(), 'POST / ')]);
    unset($news, $through, $two, $first);
    same("{$how}: nothing is left", true, $until(static fn(): bool => (int) $ask($one, 'files') <= $before) ?: $ask($one, 'files') . " and not {$before}");
    $notes(0);

    // What a connection costs. With junk nothing goes back to Linux.

    if ($checking === 0 && !measuringGuest()) {
        [$worker] = $children($pid);
        $resident = static fn(): int => (int) preg_replace('/.*VmRSS:\s+(\d+).*/s', '$1', (string) file_get_contents("/proc/{$worker}/status"));
        $many = [];
        $small = $resident();
        for ($i = 0; $i < 50; $i++) {
            $many[] = $socket = $connect($ports['six'], '[::1]');
            $ask($socket, 'hello');
        }
        same("{$how}: 50 that wait have at most 32 KB each", true, ($each = intdiv($resident() - $small, 50)) <= 32 ?: $each);
        getenv('PEP_SHOW') && print("{$each} KB for each connection\n");
        for ($i = 0; $i < 7; $i++) {
            fwrite($many[$i], "skip 1500000\n{$bytes}");
            fgets($many[$i]);
        }
        same("{$how}: what a lot of bytes took goes back", true, $until(static fn(): bool => $resident() - $small < 50 * 32 + 1_500) ?: $resident() - $small);
        unset($many, $socket);
    }

    // USR2: another version takes over at all of them. One that waits comes back, and one that works comes to its end.

    if (!measuringGuest()) {
        unset($one);
        [$old] = $children($pid);
        $idle = $connect($ports['six'], '[::1]');
        $busy = $connect($ports['talk']);
        $news = $connect($ports['news']);
        same("{$how}: open before", ['got a', "ready {$old}\r\n"], [$ask($idle, 'a'), fgets($news)]);
        usleep(600_000);
        $notes(0);
        fwrite($busy, "sleep\n");
        posix_kill($pid, SIGUSR2);
        same("{$how}: one that works comes to its end", ["slept\r\n", true], [fgets($busy), $ended($busy)]);
        same("{$how}: one that waits hears it", [true, "Time: The server stops.\n", true], [$ended($idle), $notes(), $ended($news)]);
        same("{$how}: the old one has gone", true, $until(static fn(): bool => !in_array($old, $children($pid), true)));
        $one = $connect($ports['talk']);
        $answers = [$ask($one, 'new'), $ask($connect($ports['six'], '[::1]'), 'new'), substr($get('/new'), 0, 8)];
        same("{$how}: all listen in the new one", ['got new', 'got new', '200 /new', true], [...$answers, $ask($one, 'worker') !== $old]);
        // And once more, from the process that was the first.
        posix_kill($pid, SIGUSR2);
        same("{$how}: a third version", true, $ended($one));
        $one = $connect($ports['talk']);
        same("{$how}: which answers too", 'got third', $ask($one, 'third'));
    }

    // A version that wants another port cannot take over, and this one goes on.

    if (!measuringGuest()) {
        copy($file, "{$file}.right");
        $wrong = (new Compiler("fn talk(connection: net.Connection) { }\nnet.serve(\"127.0.0.1:{$ports['talk']}\", talk)?", 'wrong.pep'))->compile();
        file_put_contents("{$file}.new", $wrong);
        chmod("{$file}.new", 0o700);
        rename("{$file}.new", $file);
        posix_kill($pid, SIGUSR2);
        same("{$how}: a version with other addresses", true, $until(static fn(): bool => str_contains($log(), 'The new version ended before it served anything')));
        same("{$how}: which says so", [1, 'got on'], [substr_count($log(), "http.CannotListen { address: 127.0.0.1:{$ports['talk']}, problem: a new version has to serve on all addresses of the old one, and on no others."), $ask($one, 'on')]);
    }

    // TERM, with a request and connections that are open

    $idle = $connect($ports['talk']);
    $ask($idle, 'a');
    $request = $connect($ports['http']);
    fwrite($request, "GET /sleep HTTP/1.1\r\nHost: a\r\n\r\n");
    usleep(600_000);
    $began = microtime(true);
    posix_kill($pid, SIGTERM);
    same("{$how}: the server stops", [true, true], [$ended($idle), microtime(true) - $began < 1]);
    same("{$how}: a request is finished", ["HTTP/1.1 200 OK\r\n", true], [fgets($request), str_contains((string) stream_get_contents($request), "\r\nConnection: close\r\n")]);
    same("{$how}: all of it, in time", [true, true], [$until(static fn(): bool => !proc_get_status($process)['running'], 10), microtime(true) - $began < 4.5]);
    same("{$how}: nothing went wrong otherwise", [0, 0], [substr_count($log(), 'The time to stop is over'), substr_count($log(), 'A worker ended by itself')]);
    same("{$how}: nobody listens any more", false, @stream_socket_client("tcp://127.0.0.1:{$ports['news']}", $code, $problem, 1));
    $notes(0);
    unset($one, $idle, $request, $busy, $news);
}

// Alone, with a limit and one that does not listen to the end

$ports['alone'] = free_port();
$alone = $helpers . <<<'PEP'
    fn talk(connection: net.Connection) {
        while true {
            let line = net.readLine(connection) catch {
                net.Failed { reason } -> {
                    // Asks again, whatever is said.
                    note("{reason}")
                    if reason == net.Reason.Time { continue }
                    break
                }
            } ?? break
            net.write(connection, "{program.processId()} {line}\n") catch { _ -> break }
        }
    }

    PEP;
[$process, $file, $pid, $log] = $start("{$alone}net.serve(\"0.0.0.0:{$ports['alone']}\", talk, net.Settings { connections: 2, stopLimit: 1, ready: fn(address) { print(\"ready {address}\") } })?\nprint(\"behind it\")", 0, processors());
$until(static fn(): bool => str_contains($log(), 'ready'));
same('alone: it says where', "ready 0.0.0.0:{$ports['alone']}\n", $log());
[$one, $two, $three] = [$connect($ports['alone']), $connect($ports['alone']), $connect($ports['alone'])];
[$worker] = $children($pid);
same('alone: two are taken', ["{$worker} one", "{$worker} two"], [$ask($one, 'one'), $ask($two, 'two')]);
fwrite($three, "three\n");
stream_set_timeout($three, 1, 300_000);
same('alone: the third one waits', [false, false], [fgets($three), feof($three)]);
fclose($one);
stream_set_timeout($three, 5);
$began = microtime(true);
same('alone: until there is room', ["{$worker} three\n", true], [fgets($three), microtime(true) - $began < 0.5]);
// A worker that somebody has killed
posix_kill((int) $worker, SIGKILL);
same('alone: a worker is killed', [true, true], [$ended($two), $until(static fn(): bool => ($now = $children($pid)) !== [] && $now !== [$worker])]);
[$next] = $children($pid);
$one = $connect($ports['alone']);
same('alone: another one is there', "{$next} next", $ask($one, 'next'));
usleep(600_000);
$began = microtime(true);
posix_kill($pid, SIGTERM);
same('alone: one that never comes to its end is broken off', [true, true, true], [$ended($one), $until(static fn(): bool => !proc_get_status($process)['running'], 6), microtime(true) - $began < 3]);
same('alone: which the log says', [1, 1, "Time\n"], [substr_count($log(), 'The time to stop is over, and not all requests and connections were finished.'), substr_count($log(), 'behind it'), $notes()]);

// Another version of http.serve may have several listeners later, and first the same one with program.serve. [::] is every address, also those with four numbers.

if (!measuringGuest()) {
    $page = "fn page(request: http.Request): http.Response { http.text(\"VERSION {program.processId()}\") }\n";
    $ports['page'] = free_port();
    [$process, $file, $pid, $log] = $start(str_replace('VERSION', 'one', $page) . "http.serve(\"127.0.0.1:{$ports['page']}\", page)?", 0, processors());
    $answer = static fn(): string => (string) @file_get_contents("http://127.0.0.1:{$ports['page']}/");
    $until(static fn(): bool => $answer() !== '');
    file_put_contents("{$file}.new", (new Compiler(str_replace('VERSION', 'two', $page) . "program.serve([http.listener(\"127.0.0.1:{$ports['page']}\", page)])?", 'two.pep'))->compile());
    chmod("{$file}.new", 0o700);
    rename("{$file}.new", $file);
    same('from http.serve', 'one', strtok($answer(), ' '));
    posix_kill($pid, SIGUSR2);
    same('to program.serve', true, $until(static fn(): bool => str_starts_with($answer(), 'two')));
    posix_kill($pid, SIGTERM);
    same('which stops', true, $until(static fn(): bool => !proc_get_status($process)['running']));
}
$ports['any'] = free_port();
[$process, , $pid, $log] = $start("net.serve(\"[::]:{$ports['any']}\", fn(connection) { net.write(connection, net.peer(connection).address) catch { _ -> {} } })?", 0, processors());
$until(static fn(): bool => str_contains($log(), 'Listening'));
same('every address', ['127.0.0.1', '::1'], [stream_get_contents($connect($ports['any'])), stream_get_contents($connect($ports['any'], '[::1]'))]);
proc_terminate($process, SIGTERM);

// The server of the guide, with the client of the same guide and words that are typed.

preg_match('/^```pep store\n(.*?)^```$/ms', (string) file_get_contents(__DIR__ . '/../../docs/guide.md'), $found);
$ports['store'] = free_port();
[$process, , $pid, $log] = $start(str_replace('127.0.0.1:7000', "127.0.0.1:{$ports['store']}", $found[1] ?? '', $count));
$until(static fn(): bool => str_contains($log(), 'Listening'));
$one = $connect($ports['store']);
fwrite($one, "*1\r\n$4\r\nPING\r\n*3\r\n$3\r\nSET\r\n$1\r\na\r\n$9\r\ntwo\r\nline\r\n*2\r\n$3\r\nget\r\n$1\r\na\r\n*2\r\n$3\r\nGET\r\n$1\r\nb\r\n");
$expected = "+PONG\r\n+OK\r\n$9\r\ntwo\r\nline\r\n$-1\r\n";
same('the store of the guide', [1, $expected, '-ERR unknown command'], [$count, stream_get_contents($one, strlen($expected)), $ask($one, 'FLY')]);
proc_terminate($process, SIGTERM);
unset($one);

// Loops that go on whatever a call says. They hold up nobody, need little of the processor, and end when the server stops.

$ports['loop'] = free_port();
$ports['web'] = free_port();
$closed = free_port();
[$process, , $pid, $log] = $start(<<<PEP
    fn talk(connection: net.Connection) {
        let mut kind = ""
        while !program.stopping() {
            if kind == "connect" { net.close(net.connect("127.0.0.1", {$closed}) catch { _ -> continue }) }
            if kind == "write" { net.write(connection, "x") catch { _ -> continue } }
            if kind == "end" { let _ = net.read(connection) catch { _ -> continue } ?? continue }
            if kind == "attempt" {
                let outcome = async.attempt(fn() { while true { let _ = net.read(connection) catch { _ -> continue } ?? continue } }, 0.3)
                match outcome { Done -> {}, Mistake { cause } -> print("ended {cause}") }
                kind = "end"
            }
            kind = net.readLine(connection, 100) catch { _ -> continue } ?? continue
        }
    }
    fn page(request: http.Request): http.Response {
        // The same with a connection of a request.
        if request.path == "/loop" {
            let server = net.connect("127.0.0.1", {$ports['web']}) catch { _ -> return http.text("no") }
            net.write(server, "no HTTP\\r\\n") catch { _ -> {} }
            while !program.stopping() { let _ = net.readLine(server) catch { _ -> continue } ?? continue }
        }
        http.text("web")
    }
    program.serve([http.listener("127.0.0.1:{$ports['web']}", page), net.listener("127.0.0.1:{$ports['loop']}", talk)], program.Serving { stopLimit: 3 })?
    PEP, 0, processors());
$until(static fn(): bool => substr_count($log(), 'Listening') === 2);
foreach ([str_repeat('x', 300), "write\n", "end\n", "attempt\n", 'half'] as $said) {
    $one = $connect($ports['loop']);
    fwrite($one, $said);
    usleep(20_000);
    fclose($one);
}
$loop = $connect($ports['web']);
fwrite($loop, "GET /loop HTTP/1.1\r\nHost: a\r\n\r\n");
$web = static function () use ($connect, &$ports): string {
    $socket = $connect($ports['web']);
    fwrite($socket, "GET / HTTP/1.1\r\nHost: a\r\nConnection: close\r\n\r\n");

    return substr((string) stream_get_contents($socket), -3);
};
same('loops: requests are answered', 'web', $web());
$until(static fn(): bool => str_contains($log(), 'ended TimeOver'));
same('loops: a time limit ends one', 1, substr_count($log(), 'ended TimeOver'));
[$worker] = $children($pid);
$used = static fn(): int => array_sum(array_slice(explode(' ', (string) strrchr((string) file_get_contents("/proc/{$worker}/stat"), ')')), 12, 2));
usleep(300_000);
$before = $used();
usleep(1_500_000);
same('loops: they hardly work', true, ($more = $used() - $before) < 20 ?: "{$more} of 150 hundredths of a second");
$one = $connect($ports['loop']);
fwrite($one, "connect\n");
usleep(100_000);
same('loops: also while one connects again and again', ['web', 'web'], [$web(), $web()]);
$began = microtime(true);
posix_kill($pid, SIGTERM);
same('loops: all end when the server stops', [true, true, 0], [$until(static fn(): bool => !proc_get_status($process)['running'], 8), microtime(true) - $began < 2.5, substr_count($log(), 'The time to stop is over')]);
unset($one, $loop);

// A flood takes not all files, whatever `connections` says: a request is still answered.

$ports['many'] = free_port();
$ports['web'] = free_port();
[$process, , $pid, $log] = $start("fn talk(connection: net.Connection) { let _ = net.readLine(connection) catch { _ -> none } }\nprogram.serve([http.listener(\"127.0.0.1:{$ports['web']}\", fn(_) { http.text(\"web\") }), net.listener(\"127.0.0.1:{$ports['many']}\", talk)])?", 0, processors(), 40);
$until(static fn(): bool => substr_count($log(), 'Listening') === 2);
$many = [];
for ($i = 0; $i < 50; $i++) {
    $many[] = $connect($ports['many']);
}
usleep(100_000);
[$worker] = $children($pid);
same('a flood: a quarter of the files is left', [30, 'web'], [count(scandir("/proc/{$worker}/fd")) - 2, $web()]);
unset($many);
same('a flood: and then there is room', true, $until(static fn(): bool => count(scandir("/proc/{$worker}/fd")) - 2 < 15));
proc_terminate($process, SIGTERM);

// From several listeners to http.serve is refused, also at another address.

if (!measuringGuest()) {
    [$ports['web'], $ports['many'], $other] = [free_port(), free_port(), free_port()];
    [$process, $file, $pid, $log] = $start("program.serve([http.listener(\"127.0.0.1:{$ports['web']}\", fn(_) { http.text(\"web\") }), net.listener(\"127.0.0.1:{$ports['many']}\", fn(_) { })])?", 0, processors());
    $until(static fn(): bool => substr_count($log(), 'Listening') === 2);
    file_put_contents("{$file}.new", (new Compiler("http.serve(\"127.0.0.1:{$other}\", fn(_) { http.text(\"new\") })?", 'new.pep'))->compile());
    chmod("{$file}.new", 0o700);
    rename("{$file}.new", $file);
    posix_kill($pid, SIGUSR2);
    same('from several listeners to one', [true, 1, 1, 'web'], [$until(static fn(): bool => str_contains($log(), 'The new version ended before it served anything')), substr_count($log(), 'a new version has to serve on the address of the old one'), count($children($pid)), $web()]);
    proc_terminate($process, SIGTERM);
}

// Two workers: both take some

$ports['two'] = free_port();
[$process, $file, $pid, $log] = $start("{$alone}net.serve(\"127.0.0.1:{$ports['two']}\", talk)?", 0, processors(2));
$until(static fn(): bool => count($children($pid)) === substr_count(processors(2), ',') + 1);
$workers = $sockets = [];
for ($i = 0; $i < 40; $i++) {
    $sockets[] = $one = $connect($ports['two']);
    $workers[strtok($ask($one, 'x'), ' ')] = true;
}
same('two workers', substr_count(processors(2), ',') + 1, count($workers));
$began = microtime(true);
unset($sockets, $one);

// Whoever has a function for the address says it alone, each listener for itself.

foreach ([
    'http.serve("127.0.0.1:0", fn(_) { http.text("") }, http.Settings { ready: say })?' => 1,
    'let settings = http.Settings { bodyLimit: 5, ready: say }' . "\n" . 'program.serve([http.listener("127.0.0.1:0", fn(_) { http.text("") }, settings), net.listener("127.0.0.1:0", fn(_) { }, net.Settings { ready: say })])?' => 2,
    'http.serve("127.0.0.1:0", fn(_) { http.text("") }, http.Settings { bodyLimit: 5 })?' . "\n" . 'if false { say("") }' => 0,
] as $source => $count) {
    [$process, , $pid, $log] = $start("fn say(address: string) { print(json.write([\"at\": address])) }\n{$source}", 0, processors());
    $until(static fn(): bool => substr_count($log(), "\n") >= max(1, $count));
    usleep(50_000);
    same("lines of {$source}", [$count, $count === 0 ? 1 : 0], [preg_match_all('~^\{"at":"[^"]+:\d+"\}$~m', $log()), substr_count($log(), 'Listening')]);
    proc_terminate($process, SIGTERM);
}

// A port that is taken. All are given back when one of them is not there.

$free = free_port();
$taken = $helpers . "let before = files()\n" . <<<PEP
    fn talk(connection: net.Connection) { net.close(connection) }
    fn page(request: http.Request): http.Response { http.text("") }
    fn told(work: fn() fails http.CannotListen): string {
        work() catch { http.CannotListen { address, problem } -> return "{address}: {problem}" }
        "fine"
    }
    print(told(fn() { net.serve("127.0.0.1:{$ports['two']}", talk)? }))
    print(told(fn() { program.serve([net.listener("127.0.0.1:{$free}", talk), http.listener("127.0.0.1:{$ports['two']}", page)])? }))
    print(told(fn() { program.serve([net.listener("127.0.0.1:{$free}", talk), net.listener("127.0.0.1:{$free}", talk)])? }))
    print(told(fn() { http.serve("127.0.0.1:{$ports['two']}", page)? }))
    print(told(fn() { net.serve("203.0.113.9:{$free}", talk)? }))
    for address in ["", "7000", "[::1]", "[::1]:", "[::1]:70000", "::1:7000", "[1.2.3.4]:80", "[::x]:80", "localhost"] { print(told(fn() { net.serve(address, talk)? })) }
    print(told(fn() { program.serve([http.listener("[::1]:8080", page)])? }))
    print(files() - before)
    PEP;
$taken = str_replace(["fn told(work: fn() fails net.Failed): string {\n    work() catch { net.Failed { reason, problem } -> return \"{reason}: {problem}\" }\n    \"fine\"\n}\n"], '', $taken);
$how = 'write it like 127.0.0.1:7000 or [::1]:7000';
same('addresses that cannot be', [implode("\n", [
    "127.0.0.1:{$ports['two']}: something else uses this port", "127.0.0.1:{$ports['two']}: something else uses this port", "127.0.0.1:{$free}: something else uses this port", "127.0.0.1:{$ports['two']}: something else uses this port",
    "203.0.113.9:{$free}: this machine has no such address", ": {$how}", "7000: {$how}", "[::1]: {$how}", "[::1]:: {$how}", "[::1]:70000: {$how}", "::1:7000: {$how}", "[1.2.3.4]:80: {$how}", "[::x]:80: {$how}", "localhost: {$how}",
    '[::1]:8080: write it like 127.0.0.1:8080', '0', '',
]), '', 0], program($taken));
proc_terminate($process, SIGTERM);
proc_close($process);

// What nobody can mean

$before = "fn talk(connection: net.Connection) { }\nfn page(request: http.Request): http.Response { http.text(\"\") }\n";
foreach ([
    'program.serve([])?' => '`program.serve` takes 1 to 64 listeners, and these are 0. `http.listener`, `net.listener` and `net.datagramListener` make them.',
    'program.serve([net.listener("127.0.0.1:0", talk)], program.Serving { stopLimit: 0 })?' => 'The stopLimit of `program.Serving` can be 1 to 3600 seconds. This one is 0.',
    'print([net.listener("127.0.0.1:0", talk, net.Settings { connections: 0 })].len)' => 'The `connections` of `net.Settings` can be 1 to 30000 for each worker. This was 0.',
    'print([net.listener("127.0.0.1:0", talk, net.Settings { seconds: 0 })].len)' => 'The `seconds` of `net.Settings` can be 1 to 86400, which is a day. This was 0.',
    'net.serve("127.0.0.1:0", talk, net.Settings { stopLimit: 3601 })?' => 'The stopLimit of `net.Settings` can be 1 to 3600 seconds. This one is 3601.',
    'print([net.listener("127.0.0.1:0", talk, net.Settings { stopLimit: 60 })].len)' => 'The `stopLimit` is about the whole program here. Leave it out of the `net.Settings`, and write `program.serve([...], program.Serving { stopLimit: 60 })`.',
    'print([http.listener("127.0.0.1:0", page, http.Settings { stopLimit: 60 })].len)' => 'The `stopLimit` is about the whole program here. Leave it out of the `http.Settings`, and write `program.serve([...], program.Serving { stopLimit: 60 })`.',
] as $line => $problem) {
    [$output, $errors, $status] = program($before . $line);
    same($line, ['', 1, true], [$output, $status, str_starts_with($errors, 'test.pep:3:') && str_ends_with($errors, "  {$problem}\n") ?: $errors]);
}

// Who is at the other end of a connection that the program has opened, and how long addresses are written.
$listener = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr((string) strrchr((string) stream_socket_get_name($listener, false), ':'), 1);
modes('net.peer', "let server = net.connect(\"localhost\", {$port})?\nlet peer = net.peer(server)\nprint(\"{peer.address} {peer.port}\")", "127.0.0.1 {$port}\n");
