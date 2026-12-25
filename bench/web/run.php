<?php

declare(strict_types=1);

// The same small API in five languages: php bench/web/run.php <folder with the built servers> [rounds] [seconds] [processors]
// README.md says how to build them and the database. Each server has one processor, or as many as asked. wrk has 1 and 2, or
// 2 when there are two, and the database is to have 3 to 5.

[$folder, $rounds, $seconds, $count] = [$argv[1], (int) ($argv[2] ?? 3), (int) ($argv[3] ?? 4), (int) ($argv[4] ?? 1)];
$processors = implode(',', range(0, $count - 1));
$load = $count === 1 ? '1,2' : '2';
$here = __DIR__;
$bun = ['docker', 'run', '--rm', '--network', 'host', '--name', 'pep-bench-bun', '-v', "{$here}/server.ts:/server.ts:ro", '--entrypoint', 'sh', 'oven/bun:1-slim',
    '-c', "taskset -pc {$processors} \$\$ > /dev/null; " . str_repeat('bun /server.ts & ', $count) . 'wait'];
$servers = [
    'pep' => [18401, ["{$folder}/pep-server"], null],
    'go' => [18402, ["{$folder}/go-server"], null],
    'bun' => [18403, $bun, null],
    'rust' => [18404, ["{$folder}/rust/release/products"], null],
    'php' => [18405, ['env', 'DB_DRIVER=mysql', 'DB_HOST=127.0.0.1', 'DB_PORT=13306', 'DB_DATABASE=bench', 'DB_USERNAME=bench', 'DB_PASSWORD=bench', 'php', '-d', 'opcache.jit=0', '-d', 'opcache.validate_timestamps=0', 'cua', 'start', '--address=tcp://127.0.0.1:18405', "--workers={$count}"], "{$folder}/php"],
];
$cases = ['hello' => ['GET', '/hello'], 'list' => ['GET', '/products'], 'create' => ['POST', '/products'], 'one' => ['GET', '/products/1'], 'page' => ['GET', '/categories/1']];

function processes(int $parent): array
{
    $all = [$parent];
    foreach (glob("/proc/{$parent}/task/*/children") ?: [] as $file) {
        foreach (array_filter(explode(' ', trim((string) @file_get_contents($file)))) as $child) {
            array_push($all, ...processes((int) $child));
        }
    }

    return $all;
}

/** @return array{int, int} CPU time in hundredths of a second, memory in KiB (shared parts counted once). */
function usage(array $processes): array
{
    $time = $memory = 0;
    foreach ($processes as $process) {
        $fields = explode(' ', substr(strrchr((string) @file_get_contents("/proc/{$process}/stat"), ')') ?: '', 2));
        $time += (int) ($fields[11] ?? 0) + (int) ($fields[12] ?? 0);
        preg_match('/^Pss:\s+(\d+)/m', (string) @file_get_contents("/proc/{$process}/smaps_rollup"), $found);
        $memory += (int) ($found[1] ?? 0);
    }

    return [$time, $memory];
}

function ask(int $port, string $method, string $path, string $body = ''): string
{
    $context = stream_context_create(['http' => ['method' => $method, 'content' => $body, 'header' => "Content-Type: application/json\r\nAccept: application/json", 'ignore_errors' => true, 'timeout' => 3]]);
    $answer = (string) @file_get_contents("http://127.0.0.1:{$port}{$path}", false, $context);

    return substr($http_response_header[0] ?? '', 9, 3) . ' ' . json_encode(json_decode($answer));
}

$results = [];
for ($round = 0; $round < $rounds; $round++) {
    // Another order each time.
    $names = array_keys($servers);
    $names = [...array_slice($names, $round % 5), ...array_slice($names, 0, $round % 5)];
    foreach ($names as $name) {
        [$port, $command, $directory] = $servers[$name];
        $log = fopen("{$folder}/{$name}.log", 'w');
        $process = proc_open($name === 'bun' ? $command : ['taskset', '-c', $processors, ...$command], [1 => $log, 2 => $log], $pipes, $directory, ['APP_DEBUG' => 'false', 'LOG_LEVEL' => 'error'] + getenv());
        for ($try = 0; $try < 200 && !@fsockopen('127.0.0.1', $port); $try++) {
            usleep(50_000);
        }
        usleep(300_000);
        $answers = [ask($port, 'GET', '/hello'), ask($port, 'GET', '/products'), ask($port, 'POST', '/products', '{"name":"n","price":5,"tags":["t"]}'), ask($port, 'POST', '/products', '{"name":"n","price":5}'), substr(ask($port, 'POST', '/products', '{"name":"n","price":0}'), 0, 3),
            ask($port, 'GET', '/products/77'), substr(ask($port, 'GET', '/products/77777'), 0, 3), ask($port, 'GET', '/categories/7')];
        $expected ??= $answers;
        if ($answers !== $expected) {
            echo "{$name} answers differently:\n", print_r($answers, true), print_r($expected, true);
            exit(1);
        }
        $parent = $name === 'bun' ? (int) exec('docker inspect -f "{{.State.Pid}}" pep-bench-bun') : proc_get_status($process)['pid'];
        foreach ($cases as $case => [$method, $path]) {
            foreach ([1, $seconds] as $index => $duration) {
                $before = usage(processes($parent));
                $output = (string) shell_exec("docker run --rm --network host -v {$here}/headers.lua:/headers.lua:ro --entrypoint taskset " . getenv('WRK_IMAGE')
                    . " -c {$load} wrk -t2 -c64 -d{$duration}s -s /headers.lua http://127.0.0.1:{$port}{$path} -- {$case} 2>&1");
                $after = usage(processes($parent));
                if (preg_match('/RESULT (\d+) (\d+) (\d+) (\d+) (\d+)/', $output, $found) !== 1 || (int) $found[5] > 0) {
                    exit("{$name} {$case}: {$output}\n");
                }
                if ($index === 1) {
                    $results[$case][$name][] = [$found[1] / $found[2] * 1e6, (int) $found[3], (int) $found[4], ($after[0] - $before[0]) * 1e4 / $found[1], $after[1], ($after[0] - $before[0]) / ($found[2] / 1e4)];
                }
            }
        }
        $name === 'bun' ? exec('docker stop -t 1 pep-bench-bun 2>&1') : proc_terminate($process);
        proc_close($process);
    }
}

$median = static function (array $runs, int $column): float {
    $values = array_column($runs, $column);
    sort($values);

    return $values[intdiv(count($values), 2)];
};
foreach ($results as $case => $byName) {
    uasort($byName, static fn(array $a, array $b): int => $median($b, 0) <=> $median($a, 0));
    printf("%-8s%14s%22s%12s%12s%14s%12s%8s\n", $case, 'requests/s', 'lowest to highest', 'middle', '99 of 100', 'CPU each', 'memory', 'busy');
    foreach ($byName as $name => $runs) {
        $speeds = array_column($runs, 0);
        printf("  %-6s%14s%22s%9.2f ms%9.2f ms%11.1f us%9.1f MB%7.0f%%\n", $name, number_format($median($runs, 0)), number_format(min($speeds)) . ' - ' . number_format(max($speeds)), $median($runs, 1) / 1000, $median($runs, 2) / 1000, $median($runs, 3), $median($runs, 4) / 1024, $median($runs, 5) * 100 / $count);
    }
}
