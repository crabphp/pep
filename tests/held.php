<?php

declare(strict_types=1);

// A part of http.php: files and locks that a request has not given back, whether it ends by a mistake or not. The worker goes on, and has to have
// none of them any more once the answer is done.

$source = <<<'PEP'
    error Wrong { }

    fn opened(): file.Reader { file.open("DIRECTORY/held") catch { _ -> file.Reader { id: 0 } } }

    fn locked() { file.lock("DIRECTORY/held") catch { _ -> {} } }

    fn mistake(request: http.Request): int { 1 / request.query.len }

    fn handle(request: http.Request): http.Response {
        match request.path {
            "/open" -> {
                let one = opened()
                let other = opened()
                file.close(one)
                print("{file.line(other) ?? ""}{mistake(request)}")
            }
            "/lock" -> {
                locked()
                time.sleep(0.01)
                print("{mistake(request)}")
            }
            "/piece" -> {
                let work = async.start(fn() {
                    locked()
                    let reader = opened()
                    time.sleep(0.01)
                    mistake(request)
                })
                print("{async.wait(work)}")
            }
            "/attempt" -> {
                let outcome = async.attempt(fn() {
                    locked()
                    opened()
                })
                let other = async.attempt(fn() {
                    opened()
                    mistake(request)
                })
                print("{mistake(request)}")
            }
            "/stream" -> {
                locked()
                let reader = opened()
                return http.stream([], fn(send) {
                    send(file.line(reader) ?? "")
                    let other = opened()
                    print("{mistake(request)}")
                })
            }
            "/header" -> {
                locked()
                return http.Response { type: "a\nb" }
            }
            "/wrong" -> { return http.Response { status: mistake(request) } }
            "/forget" -> {
                locked()
                let reader = opened()
                return http.text("{file.line(reader) ?? ""} {(file.read("/proc/self/stat") catch { _ -> "" }).split(" ")[0]}")
            }
            "/forget-piece" -> {
                async.wait(async.start(fn() {
                    locked()
                    time.sleep(0.01)
                    opened()
                }))
                let _ = async.attempt(fn() { opened() })
            }
            "/forget-stream" -> {
                locked()
                let reader = opened()
                let out = file.create("DIRECTORY/written") catch { _ -> file.Writer { id: 0 } }
                return http.stream([], fn(send) {
                    opened()
                    send(file.line(reader) ?? "")
                    time.sleep(0.3)
                    file.put(out, "all of it") catch { _ -> {} }
                    send("end")
                })
            }
            "/file" -> {
                locked()
                opened()
                let answer = http.file("DIRECTORY/" + request.query) catch { _ -> return http.Response { status: 404 } }
                if http.header(request, "X-Late") != none { time.sleep(0.05) }
                return answer
            }
            _ -> {}
        }
        http.text("fine")
    }

    fn problem(status: int, reason: string): http.Response {
        // What the request had is free by now.
        locked()
        let reader = opened()
        if http.asked().query == "" && http.asked().path == "/wrong" { print("{mistake(http.asked())}") }
        file.unlock("DIRECTORY/held")
        file.close(reader)
        http.text("{status}")
    }

    http.serve("ADDRESS", handle, http.Settings { problem })?
    PEP;
file_put_contents("{$directory}/held", "line\nline\n");
file_put_contents("{$directory}/giant", str_repeat('giant file', 2_000_000));
foreach (['as it is' => 0, 'with junk' => 2] as $how => $checking) {
    $port = free_port();
    $file = "{$directory}/holder-{$port}";
    $program = (new Pep\Compiler(strtr($source, ['ADDRESS' => "127.0.0.1:{$port}", 'DIRECTORY' => $directory]), 'held.pep'))->with($checking, false)->compile();
    if (is_array($program)) {
        same("{$how}: compiles", '', "{$program[0]->position->line}: {$program[0]->getMessage()}");
        break;
    }
    file_put_contents($file, $program);
    chmod($file, 0o700);
    $holder = proc_open(['taskset', '-c', processors(), $file], [1 => ['file', "{$file}.log", 'a'], 2 => ['file', "{$file}.log", 'a']], $pipes);
    // Also when this breaks off in the middle.
    register_shutdown_function(static fn(): bool => proc_get_status($holder)['running'] && proc_terminate($holder));
    for ($try = 0; $try < 100 && !@fsockopen('127.0.0.1', $port); $try++) {
        usleep(20_000);
    }
    $worker = (int) file_get_contents('/proc/' . ($pid = proc_get_status($holder)['pid']) . "/task/{$pid}/children");
    usleep(20_000);
    $sorted = static function (array $all): array { sort($all); return $all; };
    $names = static fn(): array => array_values(array_filter(array_map(static fn(string $name): string => basename((string) @readlink("/proc/{$worker}/fd/{$name}")), scandir("/proc/{$worker}/fd") ?: []), static fn(string $name): bool => str_starts_with($name, 'held') && !str_contains($name, 'log')));
    foreach (['/open', '/lock', '/piece', '/attempt', '/stream', '/header', '/wrong'] as $path) {
        for ($i = 0; $i < 3; $i++) {
            $r = ask("GET {$path} HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n", $port);
        }
        usleep(20_000);
        $isFree = flock($lock = fopen("{$directory}/held.lock", 'c'), LOCK_EX | LOCK_NB);
        same("{$how}: after a mistake in {$path}", [$path === '/stream' ? 200 : 500, [], true], [$r[0] ?? null, $names(), $isFree]);
        fclose($lock);
    }
    $isFree = static function () use ($directory): bool {
        $lock = fopen("{$directory}/held.lock", 'c');

        return flock($lock, LOCK_EX | LOCK_NB);
    };
    // One that comes to its end has forgotten them.
    foreach (['/forget', '/forget-piece', '/file?held', '/forget'] as $path) {
        same("{$how}: after {$path}", [200, [], true], [ask($get($path), $port)[0] ?? null, usleep(20_000) ?? $names(), $isFree()]);
    }
    // A stream has them until its function is over, also what it writes to.
    fwrite($socket = connect($port), $get('/forget-stream', "Connection: close\r\n"));
    fread($socket, 10);
    usleep(20_000);
    same("{$how}: in the middle of a stream", [['held', 'held', 'held.lock'], false], [$sorted($names()), $isFree()]);
    same("{$how}: after it", [true, [], true, 'all of it'], [str_ends_with((string) stream_get_contents($socket), "3\r\nend\r\n0\r\n\r\n"), $names(), $isFree(), file_get_contents("{$directory}/written")]);
    // And a large file until it is sent, or the client has left.
    foreach (['', "X-Late: 1\r\n"] as $more) {
        fwrite($socket = connect($port), $get('/file?giant', $more . "Connection: close\r\n"));
        fread($socket, 10);
        usleep(20_000);
        same("{$how}: while a file is sent", [['held', 'held.lock'], false], [$sorted($names()), $isFree()]);
        same("{$how}: once it is", [true, [], true], [strlen((string) stream_get_contents($socket)) > 20_000_000 - 100, usleep(20_000) ?? $names(), $isFree()]);
        fwrite($socket = connect($port), $get('/file?giant', $more));
        fread($socket, 10);
        fclose($socket);
        usleep(100_000);
        same("{$how}: whose client leaves", [[], true], [$names(), $isFree()]);
    }
    fwrite($socket = connect($port), $get('/file?giant', "X-Late: 1\r\n"));
    fclose($socket);
    usleep(150_000);
    same("{$how}: whose client left before it", [[], true], [$names(), $isFree()]);
    if ($checking === 0) {
        $before = count(scandir("/proc/{$worker}/fd") ?: []);
        fwrite($socket = connect($port), '');
        for ($i = $right = 0; $i < 1000; $i++) {
            fwrite($socket, str_repeat($get('/forget'), 100));
            for ($j = 0; $j < 100; $j++) {
                $right += (response($socket)[2] ?? null) === "line {$worker}" ? 1 : 0;
            }
        }
        same("{$how}: 100,000 that forget both", [100_000, $before + 1], [$right, count(scandir("/proc/{$worker}/fd") ?: [])]);
        $socket = null;
    }
    proc_terminate($holder);
    for ($try = 0; $try < 300 && proc_get_status($holder)['running']; $try++) {
        usleep(10_000);
    }
    same("{$how}: nothing is left", false, str_contains((string) file_get_contents("{$file}.log"), 'left owned memory'));
}

// Two workers. What one of them has forgotten is free for the other.
$port = free_port();
file_put_contents("{$directory}/holders", (new Pep\Compiler(strtr($source, ['ADDRESS' => "127.0.0.1:{$port}", 'DIRECTORY' => $directory]), 'held.pep'))->compile());
chmod("{$directory}/holders", 0o700);
$holder = proc_open(['taskset', '-c', processors(2), "{$directory}/holders"], [1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $pipes);
register_shutdown_function(static fn(): bool => proc_get_status($holder)['running'] && proc_terminate($holder));
for ($try = 0; $try < 100 && !@fsockopen('127.0.0.1', $port); $try++) {
    usleep(20_000);
}
$of = [];
for ($try = 0; $try < 200 && count($of) < 2; $try++) {
    fwrite($socket = connect($port), $get('/forget'));
    $of[response($socket)[2] ?? ''] ??= $socket;
}
$start = microtime(true);
$right = 0;
for ($i = 0; $i < 1000 && count($of) === 2; $i++) {
    foreach ($of as $name => $socket) {
        fwrite($socket, $get('/forget'));
        $right += (response($socket)[2] ?? null) === $name ? 1 : 0;
    }
}
same('two workers that forget the same lock in turns', [2, 2000, true], [count($of), $right, ($took = microtime(true) - $start) < 2 ?: $took]);
proc_terminate($holder);
