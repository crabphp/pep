<?php

declare(strict_types=1);

// A part of http.php: files and locks of a request that ends by a mistake. The worker goes on, and has to have none of them any more.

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
            "/right" -> {
                // It keeps the lock.
                file.unlock("DIRECTORY/held")
                locked()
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
    // One that comes to its end keeps them, also when the next one in its place makes a mistake.
    $right = ask($get('/right'), $port)[0] ?? null;
    ask($get('/open'), $port);
    usleep(20_000);
    same("{$how}: and without a mistake", [200, ['held.lock']], [$right, $names()]);
    proc_terminate($holder);
    for ($try = 0; $try < 300 && proc_get_status($holder)['running']; $try++) {
        usleep(10_000);
    }
    same("{$how}: nothing is left", false, str_contains((string) file_get_contents("{$file}.log"), 'left owned memory'));
}
