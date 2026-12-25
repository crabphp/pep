<?php

declare(strict_types=1);

// A part of http.php: what all workers of a server count and keep together, also while some of them are killed.

$sharing = <<<'PEP'
    fn handle(request: http.Request): http.Response {
        if request.path == "/visit" { return http.text("{shared.add("visits", 1, 3600)}") }
        if request.path == "/visits" { return http.text("{shared.count("visits")}") }
        if request.path == "/put" { return http.text("{shared.put("page", request.body, 3600)}") }
        if request.path == "/page" { return http.text(shared.text("page") ?? "none") }
        if request.path == "/limit" {
            if shared.add("login:" + http.client().address, 1, 60) > 5 {
                return http.Response { status: 429, headers: [http.Header { name: "Retry-After", value: "{shared.left("login:" + http.client().address)}" }] }
            }
            return http.text("in")
        }
        if request.path == "/late" { shared.reserve(2097152) }
        // As a mistake inside of so many calls as there may be.
        if request.path == "/deep" { return http.text("{deep(1)}") }
        http.text("")
    }
    fn deep(n: int): int { deep(n + shared.add("deep", 1, 60)) + 1 }

    shared.reserve(4194304)
    shared.put("page", "from the start", 3600)
    http.serve("ADDRESS", handle)?
    // The script sees what the workers did.
    print("visits at the end: {shared.count("visits")}")
    PEP;
$sharedPort = free_port();
file_put_contents("{$directory}/sharing", (new Pep\Compiler(str_replace('ADDRESS', "127.0.0.1:{$sharedPort}", $sharing), 'sharing.pep'))->compile());
chmod("{$directory}/sharing", 0o700);
$process = proc_open(["{$directory}/sharing"], [1 => ['file', "{$directory}/sharing.log", 'a'], 2 => ['file', "{$directory}/sharing.log", 'a']], $pipes);
for ($try = 0; $try < 100 && !@fsockopen('127.0.0.1', $sharedPort); $try++) {
    usleep(20_000);
}
usleep(100_000);
$parentOf = proc_get_status($process)['pid'];
$workersNow = static fn(): array => array_values(array_filter(explode(' ', trim((string) @file_get_contents("/proc/{$parentOf}/task/{$parentOf}/children")))));

same('what the script put is there for the workers', 'from the start', ask($get('/page'), $sharedPort)[2] ?? null);
/** Asks on so many connections at once, and gives all answers that came. */
$visits = static function (int $connections, int $each, ?callable $between = null) use ($get, $sharedPort): array {
    $sockets = [];
    for ($i = 0; $i < $connections; $i++) {
        $sockets[] = connect($sharedPort);
    }
    $given = [];
    for ($round = 0; $round < $each / 10; $round++) {
        foreach ($sockets as $socket) {
            @fwrite($socket, str_repeat($get('/visit'), 10));
        }
        $between === null || $between($round);
        foreach ($sockets as $i => $socket) {
            for ($j = 0; $j < 10 && ($answer = @response($socket)) !== null; $j++) {
                $given[] = (int) $answer[2];
            }
            if ($j < 10) {
                $sockets[$i] = connect($sharedPort);
            }
        }
    }

    return $given;
};
$given = $visits(60, 100);
sort($given);
same('6000 visits on 60 connections are counted once each', true, $given === range(1, 6000));
same('and all workers know the sum', array_fill(0, 30, '6000'), array_map(static fn(): string => ask($get('/visits'), $sharedPort)[2], range(1, 30)));

$bytes = random_bytes(200_000);
same('any bytes for all workers', ['true', true], [ask($post('/put', $bytes), $sharedPort)[2], array_unique(array_map(static fn(): bool => ask($get('/page'), $sharedPort)[2] === $bytes, range(1, 30))) === [true]]);
same('a text that is too large is refused, and the old one is gone', ['false', 'none'], [ask($post('/put', str_repeat('x', 1_000_000)), $sharedPort)[2], ask($get('/page'), $sharedPort)[2]]);
same('a limit for all workers', [200, 200, 200, 200, 200, 429, 429], array_map(static fn(): int => ask($get('/limit'), $sharedPort)[0], range(1, 7)));
same('and how long it lasts', true, in_array(ask($get('/limit'), $sharedPort)[1]['retry-after'] ?? null, ['58', '59', '60'], true));
same('shared.reserve is too late in a request', 500, ask($get('/late'), $sharedPort)[0]);
// Calls that go too deep end wherever they are, and leave nothing locked.
same('a mistake while counting', array_fill(0, 12, 500), array_map(static fn(): int => ask($get('/deep'), $sharedPort)[0], range(1, 12)));
$began = microtime(true);
same('and others go on at once', [true, true], [ask($get('/visits'), $sharedPort)[2] === '6000', microtime(true) - $began < 0.09]);

// The watcher waits a tenth of a second before each new worker, so not too many.
$killed = 0;
$given = $visits(60, 200, static function (int $round) use ($workersNow, &$killed): void {
    $now = $workersNow();
    if ($now !== []) {
        usleep(mt_rand(0, 1500));
        posix_kill((int) $now[array_rand($now)], SIGKILL);
        $killed++;
    }
});
$sum = (int) ask($get('/visits'), $sharedPort)[2];
echo "{$killed} workers killed: ", count($given), ' of 12000 answers came, ', $sum - 6000, " visits counted\n";
same('no number is given twice while workers are killed', count($given), count(array_unique($given)));
same('and no visit that was answered is lost', [true, true], [$sum - 6000 >= count($given), $sum <= 18000 && $sum >= max($given)]);
proc_terminate($process);
for ($try = 0; $try < 250 && ($now = proc_get_status($process))['running']; $try++) {
    usleep(20_000);
}
same('the server ends', [false, 0], [$now['running'], $now['exitcode']]);
same('the script goes on with the same numbers', "visits at the end: {$sum}", substr(rtrim((string) file_get_contents("{$directory}/sharing.log")), -strlen("visits at the end: {$sum}")));
proc_close($process);
