<?php

declare(strict_types=1);

// What the parts of the tests share. See run.php.

use Pep\Checker;
use Pep\Compiler;
use Pep\Lexer;
use Pep\Lowering;
use Pep\Memory;
use Pep\Optimize;
use Pep\Parser;
use Pep\Runtime;
use Pep\Target;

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

// `toInt` of a text in PHP, for the twins of random programs. PHP's own `(int)` gives the largest for a number that is too large,
// and 0 for one of more than 308 digits, as that is infinite as a float: only what comes out as the same text did fit.
const TO_INT = <<<'PHP'
    function toInt($t) {
        if (preg_match('/^(-?)0*([0-9]+)$/D', $t, $m) !== 1) return null;
        $n = $m[2] === '0' ? '0' : $m[1] . $m[2];
        return (string) (int) $n === $n ? (int) $n : null;
    }

    PHP;

register_shutdown_function(static function () use ($directory): void {
    global $checks, $failed;
    removeAll($directory);
    @unlink("{$directory}.errors");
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

function measuringGuest(): bool
{
    return Target::chosen() === Target::Arm64 && Target::host() !== Target::Arm64;
}

/** Linux charges the emulator's code, heap and translation cache to VmHWM.
 * Sample the actual mappings of the guest executable, stack and two arenas
 * instead. Use this only for the single-task tests with a small RSS budget. */
function guestResident(int $pid): int
{
    $rss = 0;
    $guest = false;
    $started = false;
    foreach (@file("/proc/$pid/smaps") ?: [] as $line) {
        if (preg_match('/^([0-9a-f]+)-/', $line, $m)) {
            $address = hexdec($m[1]);
            $guest = ($address >= 0x400000 && $address < Pep\Layout::STACK_TOP)
                || ($address >= 1 << 44 && $address < (1 << 44) + (1 << 36))
                || ($address >= 1 << 45 && $address < (1 << 45) + (1 << 36));
            $started = $started || $address === 1 << 45;
        } elseif ($guest && str_starts_with($line, 'Rss:')) {
            $rss += (int) substr($line, 4);
        }
    }
    return $started ? $rss : 0;
}

/** @param list<string>|string $command @return array{string, string, int} */
function execute(array|string $command, ?string $input = null, ?int &$guest = null): array
{
    global $directory;
    if ($input !== null) {
        file_put_contents("{$directory}/input", $input);
    }
    // Standard error goes to a file: a program that writes more there than a pipe holds would wait for a reader, who waits for the end of
    // its standard output. A pipe holds 64 KB, but only 4 KB while this user has many of them, as in a full run.
    $process = proc_open($command, ($input === null ? [] : [['file', "{$directory}/input", 'r']]) + [1 => ['pipe', 'w'], 2 => ['file', "{$directory}.errors", 'w']], $pipes);
    if ($guest !== null && measuringGuest()) {
        // These programs write only a few lines. Sample until the process exits.
        $pid = proc_get_status($process)['pid'];
        while (proc_get_status($process)['running']) {
            $child = $command[0] === 'timeout' ? (int) @file_get_contents("/proc/$pid/task/$pid/children") : $pid;
            if ($child > 0) {
                $guest = max($guest, guestResident($child));
            }
            usleep(500);
        }
        if ($guest === 0) {
            throw new RuntimeException('Could not sample the guest mappings in /proc. Run this check on ARM.');
        }
    }
    $output = stream_get_contents($pipes[1]);
    $status = proc_close($process);
    $errors = (string) file_get_contents("{$directory}.errors");

    return [$output, $errors, $status];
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
        [$expected, $actual] = fromDifference($expected, $actual);
        echo "FAILED {$name}\n  expected ", substr(var_export($expected, true), 0, 600), "\n  got      ", substr(var_export($actual, true), 0, 600), "\n";
    }
}

/**
 * Two values to show beside each other. Long texts start shortly before they differ, and are short enough to leave room for what
 * comes after them: the beginning is the same in both, and says nothing about what went wrong.
 *
 * @return array{mixed, mixed}
 */
function fromDifference(mixed $a, mixed $b): array
{
    if (is_array($a) && is_array($b)) {
        foreach (array_intersect_key($a, $b) as $key => $_) {
            [$a[$key], $b[$key]] = fromDifference($a[$key], $b[$key]);
        }
    }
    if (!is_string($a) || !is_string($b) || max(strlen($a), strlen($b)) <= 300) {
        return [$a, $b];
    }
    $from = max(0, strspn($a ^ $b, "\0") - 60);
    $part = static fn(string $text): string => ($from > 0 ? "(from byte {$from} of " . strlen($text) . ') ' : '') . substr($text, $from, 300);

    return [$part($a), $part($b)];
}

/** @return array{string, string, int} */
function program(string $source, string $file = 'test.pep', ?int &$guest = null): array
{
    global $directory;
    $program = (new Compiler($source, $file))->compile();
    if (is_array($program)) {
        return ['', 'refused: ' . $program[0]->getMessage(), -1];
    }
    file_put_contents("{$directory}/program", $program);
    chmod("{$directory}/program", 0o700);

    return execute(['timeout', '10', "{$directory}/program"], guest: $guest);
}

// Memory. Each program runs in every mode, and must print the same: as users get it, with every copy
// made, and with freed memory filled with junk, once never used again and once used again at once.
function modes(string $name, string $source, string $expected, int $copiedAtMost = PHP_INT_MAX, string $file = 'test.pep'): bool
{
    global $directory;
    $compiler = new Compiler($source, $file);
    foreach (['normal' => [0, false, true], 'no optimize' => [0, false, false], 'copy all' => [0, true, true], 'junk' => [1, false, true], 'junk and reuse' => [2, false, true], 'junk, copy all' => [2, true, true]] as $mode => [$checking, $copyAll, $optimize]) {
        if ($copyAll && str_starts_with($name, 'large')) {
            // Copies all of a large list for every item that is read, which takes hours.
            continue;
        }
        $program = $compiler->with($checking, $copyAll, $optimize)->compile();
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

/**
 * Runs a program that may use the raw operations, and the files of the standard library that it names.
 *
 * @param list<string> $parts Such as `hash`.
 * @return array{string, string, int}
 */
function raw(string $source, array $parts = [], ?string $input = null): array
{
    global $directory;
    foreach ($parts as $part) {
        $source .= "\n" . file_get_contents(__DIR__ . "/../src/std/{$part}.pep");
    }
    // As the library does it for its files: where the memory of this machine is.
    $places = Target::chosen()->runtimeConstants();
    $source = str_replace(['PAGE_SIZE', 'PROGRAM_END', 'SCRATCH_END', 'PROGRAM', 'SCRATCH', 'ARENA_SIZE'], [Target::chosen()->pageSize(), (string) $places['PROGRAM_END'], (string) $places['SCRATCH_END'], (string) $places['PROGRAM'], (string) $places['SCRATCH'], (string) $places['ARENA_SIZE']], $source);
    $lexer = new Lexer($source, true);
    $parser = new Parser($lexer->tokens());
    $script = $parser->script();
    $checker = new Checker(Runtime::signatures());
    $checked = $checker->check($script);
    foreach ([...$lexer->problems, ...$parser->problems, ...$checker->problems] as $problem) {
        return ['', "{$problem->position->line}: {$problem->getMessage()}", -1];
    }
    $routines = (new Lowering($checked))->lower();
    foreach ($routines as $routine) {
        Memory::manage($routine, false);
    }
    $optimize = !in_array(getenv('PEP_NO_OPTIMIZE'), ['1', 'true'], true);
    array_push($routines, ...Runtime::routines($routines, $checked, 0, !$optimize));
    if ($optimize) {
        Optimize::all($routines);
    }
    file_put_contents("{$directory}/program", Target::chosen()->image($routines, 'raw.pep'));
    chmod("{$directory}/program", 0o700);

    return execute(['timeout', '60', "{$directory}/program"], $input);
}
