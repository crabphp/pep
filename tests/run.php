<?php

declare(strict_types=1);

// Runs real programs and compares what they print, in parts at the same time.
// php tests/run.php [seed] [part]

$seed = (int) ($argv[1] ?? random_int(1, 1_000_000));
$only = $argv[2] ?? null;
// The slow part goes in many shares, each with programs of its own.
$parts = ['random-memory' => 12];
foreach (glob(__DIR__ . '/parts/*.php') ?: [] as $file) {
    $parts[basename($file, '.php')] ??= 1;
}
$cores = max(1, (int) shell_exec('nproc'));
$running = [];
$isDone = static fn(array $one): bool => !proc_get_status($one[2])['running'];
foreach ($parts as $part => $shares) {
    for ($share = 0; $share < ($only === null || $only === $part ? $shares : 0); $share++) {
        // One process for each core: more would only be in each other's way.
        while (count($running) - count(array_filter($running, $isDone)) >= $cores) {
            usleep(10_000);
        }
        $output = tmpfile();
        $command = [PHP_BINARY, __DIR__ . "/parts/{$part}.php", (string) $seed, (string) $share, (string) $shares];
        $process = proc_open($command, [1 => $output, 2 => $output], $pipes);
        $running[] = [$part, $output, $process];
    }
}

$checks = $failed = 0;
foreach ($running as [$part, $output, $process]) {
    proc_close($process);
    rewind($output);
    $text = rtrim((string) stream_get_contents($output));
    if (str_starts_with($text, 'SKIPPED ')) {
        echo "{$text}\n";
        continue;
    }
    if (preg_match('/(?:^|\n)(\d+) of (\d+)$/', $text, $found) !== 1) {
        // It broke off, so nobody knows what it did not get to.
        echo "{$part} did not get to its end:\n{$text}\n";
        $failed++;
        $checks++;
        continue;
    }
    $failed += (int) $found[1];
    $checks += (int) $found[2];
    echo substr($text, 0, -strlen($found[0])) . ($found[1] === '0' ? '' : "\n");
}
echo $failed === 0 && $checks > 0 ? "{$checks} checks passed" : "{$failed} of {$checks} checks failed", " (seed {$seed})\n";
exit($failed === 0 && $checks > 0 ? 0 : 1);
