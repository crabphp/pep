<?php

declare(strict_types=1);

// Each program in Pep, compiled before, and in PHP without its JIT: php bench/run.php [runs]
// CPU time, which other work on the machine disturbs less than the time on the clock.

$runs = (int) ($argv[1] ?? 5);
$build = '/dev/shm/pepbench-' . bin2hex(random_bytes(6));

/** @param list<string> $command @return array{float, string} CPU milliseconds and output */
function measure(array $command): array
{
    $before = getrusage(1);
    $process = proc_open($command, [1 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    proc_close($process);
    $after = getrusage(1);
    $milliseconds = 0.0;
    foreach (['ru_utime', 'ru_stime'] as $kind) {
        $milliseconds += ($after["{$kind}.tv_sec"] - $before["{$kind}.tv_sec"]) * 1000 + ($after["{$kind}.tv_usec"] - $before["{$kind}.tv_usec"]) / 1000;
    }

    return [$milliseconds, $output];
}

foreach (['fib', 'loop', 'sieve', 'requests', 'page', 'split', 'share', 'words', 'float', 'calls', 'remember'] as $name) {
    measure([PHP_BINARY, '-n', __DIR__ . '/../bin/pep', 'build', __DIR__ . "/{$name}.pep", '-o', $build]);
    $times = $outputs = [];
    for ($run = 0; $run < $runs; $run++) {
        foreach (['php' => [PHP_BINARY, '-d', 'opcache.jit=0', '-d', 'memory_limit=1G', __DIR__ . "/{$name}.php"], 'pep' => [$build]] as $language => $command) {
            [$times[$language][], $outputs[]] = measure($command);
        }
    }
    unlink($build);
    sort($times['php']);
    sort($times['pep']);
    [$php, $pep] = [$times['php'][intdiv($runs, 2)], $times['pep'][intdiv($runs, 2)]];
    printf("%-10s php %6.0f ms   pep %6.0f ms   %5.1f times as fast%s\n", $name, $php, $pep, $php / $pep, count(array_unique($outputs)) === 1 ? '' : '   DIFFERENT ANSWERS');
}
