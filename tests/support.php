<?php

declare(strict_types=1);

// What the parts of the tests share. See run.php.

use Pep\Compiler;

// PHP's usual 128 MB is meant for web requests, and too little to compile a large file.
ini_set('memory_limit', '1G');

require __DIR__ . '/../src/autoload.php';

[, $seed, $share, $shares] = [...$argv, 1, 0, 1];
$seed = (int) $seed;
// Every part and every share of one has numbers of its own, and the same again with the same seed.
mt_srand($seed + 1_000_003 * (int) $share);
$checks = 0;
$failed = 0;
$directory = '/dev/shm/peptest-' . bin2hex(random_bytes(6));
mkdir($directory, 0o700);
register_shutdown_function(static function () use ($directory): void {
    global $checks, $failed;
    removeAll($directory);
    // The last line is for run.php, which has to miss it when this part broke off.
    if (error_get_last() === null || !in_array(error_get_last()['type'], [E_ERROR, E_PARSE, E_COMPILE_ERROR], true)) {
        echo "{$failed} of {$checks}\n";
    }
});

function removeAll(string $directory): void
{
    foreach (array_diff(scandir($directory) ?: [], ['.', '..']) as $name) {
        is_dir("{$directory}/{$name}") && !is_link("{$directory}/{$name}") ? removeAll("{$directory}/{$name}") : unlink("{$directory}/{$name}");
    }
    rmdir($directory);
}

/**
 * Writes the files of a program into a folder of their own.
 *
 * @param array<string, string> $files
 * @return string The folder.
 */
function files(array $files): string
{
    global $directory;
    $folder = "{$directory}/" . bin2hex(random_bytes(4));
    foreach ($files as $path => $source) {
        @mkdir(dirname("{$folder}/{$path}"), 0o700, true);
        file_put_contents("{$folder}/{$path}", $source);
    }

    return $folder;
}

/** @param list<string>|string $command @return array{string, string, int} */
function execute(array|string $command): array
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);

    return [$output, $errors, proc_close($process)];
}

function same(string $name, mixed $expected, mixed $actual): void
{
    global $checks, $failed;
    $checks++;
    if ($expected !== $actual) {
        if (is_array($expected) && is_array($actual)) {
            // Only what differs, as the rest can be long.
            $isOther = static fn(mixed $value, int|string $key): bool => !array_key_exists($key, $expected) || $expected[$key] !== $value;
            [$expected, $actual] = [
                array_filter($expected, static fn(mixed $value, int|string $key): bool => !array_key_exists($key, $actual) || $actual[$key] !== $value, ARRAY_FILTER_USE_BOTH),
                array_filter($actual, $isOther, ARRAY_FILTER_USE_BOTH),
            ];
        }
        $failed++;
        echo "FAILED {$name}\n  expected ", substr(var_export($expected, true), 0, 600), "\n  got      ", substr(var_export($actual, true), 0, 600), "\n";
    }
}

/** @return array{string, string, int} */
function program(string $source, string $file = 'test.pep'): array
{
    global $directory;
    $program = (new Compiler($source, $file))->compile();
    if (is_array($program)) {
        return ['', 'refused: ' . $program[0]->getMessage(), -1];
    }
    file_put_contents("{$directory}/program", $program);
    chmod("{$directory}/program", 0o700);

    return execute(['timeout', '10', "{$directory}/program"]);
}

// Memory. Each program runs in every mode, and must print the same: as users get it, with every copy
// made, and with freed memory filled with junk, once never used again and once used again at once.
function modes(string $name, string $source, string $expected, int $copiedAtMost = PHP_INT_MAX, string $file = 'test.pep'): bool
{
    global $directory;
    $compiler = new Compiler($source, $file);
    foreach (['normal' => [0, false], 'copy all' => [0, true], 'junk' => [1, false], 'junk and reuse' => [2, false], 'junk, copy all' => [2, true]] as $mode => [$checking, $copyAll]) {
        if ($copyAll && str_starts_with($name, 'large')) {
            // Copies all of a large list for every item that is read, which takes hours.
            continue;
        }
        $program = $compiler->with($checking, $copyAll)->compile();
        if (is_array($program)) {
            same("{$name}: compiles", '', $program[0]->position->file . ':' . $program[0]->position->line . ': ' . $program[0]->getMessage());
            return false;
        }
        file_put_contents("{$directory}/program", $program);
        chmod("{$directory}/program", 0o700);
        [$output, $errors, $status] = execute(['timeout', '10', "{$directory}/program"]);
        if ($checking !== 0) {
            // Owned blocks that nobody freed, and bytes copied. A program without memory reports nothing.
            [$left, $copied] = explode(' ', trim($errors) . ' ');
            $errors = $left === '0' || $left === '' ? '' : "{$left} blocks not freed";
            if ($mode === 'junk and reuse' && (int) $copied > $copiedAtMost) {
                $errors = "{$copied} bytes copied";
            }
        }
        same("{$name} ({$mode})", [$expected, '', 0], [$output, $errors, $status]);
        if ([$output, $errors, $status] !== [$expected, '', 0]) {
            return false;
        }
    }

    return true;
}
