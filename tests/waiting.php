<?php

declare(strict_types=1);

// A part of http.php: listeners on all workers that wait for a change with shared.wait, while others change it and workers are killed.

$source = <<<'PEP'
    fn handle(request: http.Request): http.Response {
        let key = request.query
        match request.path {
            "/listen" -> http.stream([], fn(send) {
                let mut seen = 0
                send("0\n")
                while !program.stopping() {
                    let now = shared.wait(key, seen, 600)
                    if now != seen { send("{now}\n") }
                    seen = now
                }
                send("end\n")
            })
            "/add" -> http.text("{shared.add(key, 1, 3600)}")
            "/sleep" -> {
                time.sleep(0.2)
                http.text("slept")
            }
            _ -> http.text("{shared.count(key)}")
        }
    }
    http.serve("ADDRESS", handle, http.Settings { stopLimit: 5 })?
    PEP;
foreach (['as it is' => 0, 'with junk' => 2] as $how => $checking) {
    $port = free_port();
    $file = "{$directory}/waiter-{$port}";
    $program = (new Pep\Compiler(strtr($source, ['ADDRESS' => "127.0.0.1:{$port}"]), 'waiting.pep'))->with($checking, false)->compile();
    if (is_array($program)) {
        same("{$how}: compiles", '', "{$program[0]->position->line}: {$program[0]->getMessage()}");
        break;
    }
    file_put_contents($file, $program);
    chmod($file, 0o700);
    $waiter = proc_open(['taskset', '-c', processors(2), $file], [1 => ['file', "{$file}.log", 'a'], 2 => ['file', "{$file}.log", 'a']], $pipes);
    register_shutdown_function(static fn(): bool => proc_get_status($waiter)['running'] && proc_terminate($waiter));
    for ($try = 0; $try < 100 && !@fsockopen('127.0.0.1', $port); $try++) {
        usleep(20_000);
    }
    $pid = proc_get_status($waiter)['pid'];
    $workersNow = static fn(): array => array_values(array_filter(explode(' ', trim((string) file_get_contents("/proc/{$pid}/task/{$pid}/children")))));
    $changes = static fn(string $key): string => ask($get("/add?{$key}"), $port)[2] ?? '';
    $listen = static function (string $key) use ($port, $get) {
        fwrite($socket = connect($port), $get("/listen?{$key}"));

        return $socket;
    };
    /** What each of these has heard last, until all have heard what they should, or for so many seconds. */
    $heard = static function (array $sockets, array $wanted, float $seconds): array {
        static $texts = [];
        $last = [];
        for ($end = microtime(true) + $seconds; microtime(true) < $end && $last !== $wanted;) {
            foreach ($sockets as $i => $socket) {
                stream_set_blocking($socket, false);
                $texts[(int) $socket] = substr(($texts[(int) $socket] ?? '') . stream_get_contents($socket), -200);
                // The last line of a chunk, as two changes can come in one.
                preg_match_all('/(\d+|end)\n\r\n/', $texts[(int) $socket], $found);
                $last[$i] = end($found[1]);
            }
            usleep(500);
        }

        return $last;
    };

    // One number, whose changes all are told soon.
    $sockets = array_map(static fn(): mixed => $listen('one'), range(1, 40));
    same("{$how}: nothing has changed", array_fill(0, 40, '0'), $heard($sockets, array_fill(0, 40, '0'), 5));
    $slowest = 0;
    for ($i = 1; $i <= 50; $i++) {
        $from = microtime(true);
        $changes('one');
        $last = $heard($sockets, array_fill(0, 40, "{$i}"), 5);
        $slowest = max($slowest, microtime(true) - $from);
    }
    same("{$how}: 50 changes for 40 listeners", [array_fill(0, 40, '50'), true], [$last, $slowest < 0.5 ?: $slowest]);

    // Many numbers that change at the same time from all workers: whatever comes together, the last one is never missed, though they would wait for ten minutes.
    $keys = array_map(static fn(int $i): string => 'k' . $i % 23, range(0, 199));
    $many = array_map($listen, $keys);
    $heard($many, array_fill(0, 200, '0'), 5);
    for ($round = 0; $round < 5; $round++) {
        $askers = array_map(static fn(): mixed => connect($port), range(1, 20));
        foreach ($askers as $i => $socket) {
            fwrite($socket, implode('', array_map(static fn(): string => $get('/add?k' . mt_rand(0, 22)), range(1, 50))));
        }
        foreach ($askers as $socket) {
            for ($i = 0; $i < 50; $i++) {
                response($socket);
            }
        }
        $counts = array_map(static fn(string $key): string => ask($get("/?{$key}"), $port)[2], $keys);
        same("{$how}: a thousand changes of 23 numbers, {$round}", [], array_diff_assoc($counts, $heard($many, $counts, 5)));
    }

    // Workers that die take their listeners with them. The others and the new ones hear all that comes.
    if (count($workersNow()) > 1) {
        for ($i = 1; $i <= 6; $i++) {
            posix_kill((int) $workersNow()[$i % 2], SIGKILL);
            usleep(200_000);
            $sockets = array_map(static fn(): mixed => $listen("after{$i}"), range(1, 20));
            $heard($sockets, array_fill(0, 20, '0'), 5);
            $changes("after{$i}");
            same("{$how}: after worker {$i} was killed", array_fill(0, 20, '1'), $heard($sockets, array_fill(0, 20, '1'), 5));
        }
    }

    // Clients that leave, and other requests in the same worker.
    unset($many);
    $sockets = array_map(static fn(): mixed => $listen('left'), range(1, 100));
    $heard($sockets, array_fill(0, 100, '0'), 5);
    $sockets = array_slice($sockets, 0, 50);
    $changes('left');
    same("{$how}: half of them have left", array_fill(0, 50, '1'), $heard($sockets, array_fill(0, 50, '1'), 5));
    same("{$how}: others go on", 'slept', ask($get('/sleep'), $port)[2]);

    $from = microtime(true);
    posix_kill($pid, SIGTERM);
    same("{$how}: all end when the server stops", [array_fill(0, 50, 'end'), true], [$heard($sockets, array_fill(0, 50, 'end'), 3), microtime(true) - $from < 1]);
    for ($try = 0; $try < 300 && ($now = proc_get_status($waiter))['running']; $try++) {
        usleep(20_000);
    }
    same("{$how}: and it ends", [false, 0, false], [$now['running'], $now['exitcode'], str_contains((string) file_get_contents("{$file}.log"), 'owned memory')]);
}
