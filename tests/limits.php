<?php

declare(strict_types=1);

// Many attempts with a time limit that runs out at a random moment: php tests/limits.php 100000, or php tests/limits.php 2000 'junk and reuse' for one mode
// They sleep, open files, take locks, start pieces that start others, use `shared` and call a server that is slow, in a script and in the worker of a server, and
// some have attempts in them. The memory, the open files and the locks of the process are counted before and after.

use Pep\Compiler;

require __DIR__ . '/../src/autoload.php';
require __DIR__ . '/ports.php';
ini_set('memory_limit', '1G');

$count = (int) ($argv[1] ?? 100_000);
$directory = '/dev/shm/peptest-limit-' . bin2hex(random_bytes(6));
mkdir($directory, 0o700);
file_put_contents("{$directory}/lines", "one\ntwo\n");
$running = [];
register_shutdown_function(static function () use (&$running, $directory): void {
    foreach ($running as $process) {
        proc_terminate($process, 9);
        proc_close($process);
    }
    array_map(unlink(...), glob("{$directory}/*") ?: []);
    rmdir($directory);
});
$start = static function (string $source, array $options = [0, false, true]) use ($directory, &$running): int {
    static $number = 0;
    $port = free_port();
    $program = (new Compiler(strtr($source, ['PORT' => (string) $port, 'FOLDER' => $directory]), 'limits.pep'))->with(...$options)->compile();
    is_string($program) || exit("limits.pep:{$program[0]->position->line}: {$program[0]->getMessage()}\n");
    $file = "{$directory}/program" . $number++;
    file_put_contents($file, $program);
    chmod($file, 0o700);
    // One worker.
    $running[$port] = proc_open(['taskset', '-c', processors(), $file], [1 => ['file', "{$file}.log", 'w'], 2 => ['file', "{$file}.log", 'a']], $pipes);

    return $port;
};
$slow = $start(<<<'PEP'
    http.serve("127.0.0.1:PORT", fn(request) {
        time.sleep(crypto.random(0, 4000).toFloat() / 1000000)
        http.text("x".repeat(crypto.random(0, 3000)))
    })?
    PEP);
$work = str_replace('SLOW', (string) $slow, <<<'PEP'
    fn pause() { time.sleep(crypto.random(0, 1500).toFloat() / 1000000) }
    fn limit(): float { crypto.random(0, 6000).toFloat() / 1000000 }
    fn call(): int { (http.get("http://127.0.0.1:SLOW/") catch { _ -> return -1 }).body.len }
    fn part(kind: int, n: int, depth: int): string {
        let mut own = ["{n}", "x".repeat(n % 300)]
        match kind {
            0 -> pause()
            1 -> {
                let reader = file.open("FOLDER/lines") catch { _ -> return "no file" }
                pause()
                own.push(file.line(reader) ?? "none")
                pause()
                file.close(reader)
            }
            2 -> {
                file.lock("FOLDER/lock{n}") catch { _ -> return "no lock" }
                pause()
                file.unlock("FOLDER/lock{n}")
            }
            3 -> own += async.map([1, 2, 3], fn(i) { pause()
                part(crypto.random(0, 2), n * 4 + i + 100000, depth + 1) }, 2)
            4 -> {
                let one = async.start(fn() { pause()
                    async.wait(async.start(fn() { pause()
                        "deep {n}" })) })
                own.push(async.wait(one, limit()) ?? "later")
                own.push(async.wait(one))
            }
            5 -> {
                shared.add("number", 1, 60)
                shared.put("text {n % 50}", own[1], 60)
                shared.wait("number", shared.count("number"), 1)
            }
            6 -> own.push("{call()}")
            7 -> {
                let answer = http.open(http.Call { url: "http://127.0.0.1:SLOW/" }) catch { _ -> return "no answer" }
                pause()
                while true { let piece = (http.read(answer) catch { _ -> none }) ?? break
                    own.push(piece) }
            }
            8 -> {
                let writer = file.create("FOLDER/made{n}") catch { _ -> return "no file" }
                file.put(writer, own[1]) catch { _ -> return "not written" }
                pause()
                file.finish(writer) catch { _ -> return "not finished" }
                file.delete("FOLDER/made{n}") catch { _ -> return "not deleted" }
            }
            _ -> if depth < 3 { match async.attempt(fn() { part(crypto.random(0, 9), n * 4 + 100003, depth + 1) }, limit()) {
                Done { value } -> own.push(value)
                Mistake { cause, message } -> { if cause != async.Cause.TimeOver { program.warn(message) }
                    own.push("over") }
            } }
        }
        own.join(" ")
    }
    // How many were done, were over, and were something else.
    fn attempts(from: int, count: int): list<int> {
        let all = async.map(from..from + count, fn(n) {
            match async.attempt(fn() { part(n % 10, n, 0) }, limit()) {
                Done { value } -> if value.startsWith("{n} ") { 0 } else { 2 }
                Mistake { message, cause } -> { if cause != async.Cause.TimeOver { program.warn(message) }
                    if cause == async.Cause.TimeOver { 1 } else { 2 } }
            }
        }, 50)
        [0, 1, 2].map(fn(kind) { all.filter(fn(one) { one == kind }).len })
    }
    fn state(): string {
        let locks = file.read("/proc/locks") catch { _ -> "" }
        let status = file.read("/proc/self/statm") catch { _ -> "" }
        let id = "{program.processId()}"
        let mine = locks.lines().filter(fn(line) { line.contains(" {id} ") }).len
        "{(file.list("/proc/self/fd") catch { _ -> [] }).len} files, {mine} locks, {(status.split(" ")[1].toInt() ?? 0) - (status.split(" ")[2].toInt() ?? 0)} pages"
    }

    PEP);
$failed = 0;
// How many pages are in use at one moment differs a little. They are counted without those that are shared, as the texts of `shared` fill their place only slowly. A program that is checked keeps some of what is freed, so there only the files and the locks count, and what
// it says itself.
$isSame = static fn(string $before, string $after, int $checking): bool => preg_match('/^(\d+ files, 0 locks), (\d+) pages$/', $before, $a) === 1 && preg_match('/^(\d+ files, 0 locks), (\d+) pages$/', $after, $b) === 1
    && $a[1] === $b[1] && ($checking !== 0 || abs((int) $b[2] - (int) $a[2]) < 200);
$at = 0;
foreach (['normal' => [0, false, true], 'no optimize' => [0, false, false], 'copy all' => [0, true, true], 'junk' => [1, false, true], 'junk and reuse' => [2, false, true], 'junk, copy all' => [2, true, true]] as $mode => $options) {
    if (($argv[2] ?? $mode) !== $mode) {
        continue;
    }
    $checking = $options[0];
    // One that checks needs a gigabyte for 3000 of these, with a limit or without.
    $many = $checking === 0 ? $count : min($count, 2000);
    $rounds = intdiv($many, 1000) + 1;
    $since = microtime(true);
    $port = $start($work . <<<PEP
        let mut sum = [0, 0, 0]
        let mut before = ""
        for round in 0..{$rounds} {
            let one = attempts(round * 1000, 1000)
            sum = [sum[0] + one[0], sum[1] + one[1], sum[2] + one[2]]
            if round == {$rounds} / 5 {
                time.sleep(4.5)
                before = state()
            }
        }
        time.sleep(4.5)
        print(json.write(sum) + ";" + before + ";" + state())
        PEP, $options);
    $status = proc_close($running[$port]);
    unset($running[$port]);
    $log = (string) file_get_contents("{$directory}/program" . ++$at . '.log');
    $lines = explode("\n", $log);
    $told = explode(';', array_find($lines, static fn(string $line): bool => str_contains($line, ';')) ?? '');
    $isRight = $status === 0 && count($told) === 3 && json_decode($told[0])[2] === 0 && $isSame($told[1], $told[2], $checking) && ($checking === 0 ? count($lines) === 2 : str_starts_with($lines[1] ?? '', '0 '));
    $failed += $isRight ? 0 : 1;
    printf("%s  a script, %s: %s attempts [done, over, wrong] in %d s\n    %s\n    %s\n%s", $isRight ? 'ok    ' : 'FAILED', $mode, $told[0], microtime(true) - $since, $told[1] ?? '', $told[2] ?? '', $isRight ? '' : substr($log, 0, 2000) . "status {$status}\n");

    $since = microtime(true);
    $port = $start($work . <<<'PEP'
        http.serve("127.0.0.1:PORT", fn(request) {
            if request.path == "/state" { return http.text(state()) }
            let some = attempts(request.query.toInt() ?? 0, 100)
            http.text(json.write(some))
        })?
        PEP, $options);
    for ($i = 0; $i < 500 && !@fsockopen('127.0.0.1', $port); $i++) {
        usleep(10_000);
    }
    $get = static fn(string $path): string => (string) @file_get_contents("http://127.0.0.1:{$port}{$path}", false, stream_context_create(['http' => ['timeout' => 60, 'protocol_version' => 1.0]]));
    $sum = [0, 0, 0];
    $before = '';
    for ($round = 0; $round * 400 < $many; $round++) {
        $sockets = [];
        for ($i = 0; $i < 4; $i++) {
            $socket = fsockopen('127.0.0.1', $port);
            fwrite($socket, 'GET /?' . ($round * 4 + $i) * 100 . " HTTP/1.0\r\n\r\n");
            $sockets[] = $socket;
        }
        foreach ($sockets as $socket) {
            stream_set_timeout($socket, 60);
            $one = json_decode((string) substr((string) strrchr((string) stream_get_contents($socket), "\n"), 1));
            $sum = is_array($one) ? array_map(static fn(int $a, int $b): int => $a + $b, $sum, $one) : [$sum[0], $sum[1], $sum[2] + 100];
        }
        if ($round === intdiv($many, 2000)) {
            usleep(5_500_000);
            $before = $get('/state');
        }
    }
    usleep(5_500_000);
    $after = $get('/state');
    $log = (string) file_get_contents("{$directory}/program" . ++$at . '.log');
    $isRight = $sum[2] === 0 && $isSame($before, $after, $checking) && !str_contains($log, 'left owned') && substr_count($log, "\n") === 1;
    $failed += $isRight ? 0 : 1;
    printf("%s  a server, %s: %s attempts [done, over, wrong] in %d s\n    %s\n    %s\n%s", $isRight ? 'ok    ' : 'FAILED', $mode, json_encode($sum), microtime(true) - $since, $before, $after, substr($log, 0, 2000));
}
exit($failed === 0 ? 0 : 1);
