<?php

declare(strict_types=1);

// Makes a program that random-more.php found smaller, as long as Pep and PHP still disagree about it:
//
//     php tests/shrink.php <place without .pep> [normal|copy|junk|reuse|reuse-copy]
//
// It leaves out statements and functions that are marked in both programs, and writes <place>-small.pep and .php.
//
//     php tests/shrink.php <place without .pep> left
//
// is for a program of any kind that leaves owned memory behind, and needs no PHP: it leaves out lines and parts of them.

use Pep\Compiler;

require __DIR__ . '/../src/autoload.php';
ini_set('memory_limit', '1G');

$place = $argv[1] ?? exit("Say which program.\n");
if (($argv[2] ?? '') === 'left') {
    $isWrong = static function (string $source) use ($place): bool {
        try {
            $program = (new Compiler($source, 'test.pep', 1))->compile();
        } catch (LogicException) {
            return false;
        }
        if (!is_string($program)) {
            return false;
        }
        @unlink("{$place}-small");
        file_put_contents("{$place}-small", $program);
        chmod("{$place}-small", 0o700);
        exec('timeout 5 ' . escapeshellarg("{$place}-small") . ' 2>&1 >/dev/null', $errors, $status);

        return $status === 0 && preg_match('/^[1-9]\d* \d+$/', end($errors) ?: '') === 1;
    };
    $source = (string) file_get_contents("{$place}.pep");
    if (!$isWrong($source)) {
        exit("It leaves nothing behind, or does not work.\n");
    }
    // Lines first, then words, in pieces that get smaller.
    do {
        $before = strlen($source);
        foreach (['/\n/' => "\n", '/(?<=[\s(){}\[\],+.])|(?=[\s(){}\[\],+.])/' => ''] as $by => $between) {
            $parts = preg_split($by, $source);
            for ($size = intdiv(count($parts), 2); $size > 0; $size = intdiv($size, 2)) {
                for ($at = 0; $at < count($parts); $at += $size) {
                    $less = $parts;
                    array_splice($less, $at, $size);
                    if ($isWrong(implode($between, $less))) {
                        $parts = $less;
                        $at -= $size;
                    }
                }
            }
            $source = implode($between, $parts);
        }
    } while (strlen($source) < $before);
    unlink("{$place}-small");
    file_put_contents("{$place}-small.pep", $source);
    exit($source . "\n");
}
[$checking, $copyAll] = ['normal' => [0, false], 'copy' => [0, true], 'junk' => [1, false], 'reuse' => [2, false], 'reuse-copy' => [2, true]][$argv[2] ?? 'normal'];
$both = [(string) file_get_contents("{$place}.pep"), (string) file_get_contents("{$place}.php")];

/** What a program prints, with what it left behind when it is checked. Null when it does not end well. */
$run = static function (array $command, bool $isPep): ?string {
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = (string) stream_get_contents($pipes[1]);
    $errors = (string) stream_get_contents($pipes[2]);
    $status = proc_close($process);
    if (!$isPep) {
        return in_array($status, [0, 255], true) && $errors === '' && !preg_match('/^(?:PHP )?(?:Warning|Fatal|Deprecated)/m', $output) ? $output : null;
    }

    return $output . ($status === 0 ? '' : "\nstatus {$status}") . (preg_match('/^(?:0 \d+\s|\S+:\d+:\d+  .*\n)?$/', $errors) === 1 ? '' : "\n{$errors}");
};
$isWrong = static function (array $both) use ($run, $place, $checking, $copyAll): bool {
    $program = (new Compiler($both[0], 'test.pep', $checking, $copyAll))->compile();
    if (!is_string($program)) {
        return false;
    }
    file_put_contents("{$place}-small", $program);
    chmod("{$place}-small", 0o700);
    file_put_contents("{$place}-small.php", $both[1]);
    $right = $run([PHP_BINARY, '-d', 'display_errors=stderr', "{$place}-small.php"], false);

    return $right !== null && $right !== $run(['timeout', '10', "{$place}-small"], true);
};
if (!$isWrong($both)) {
    exit("They agree, or do not work.\n");
}
do {
    $before = strlen($both[0]);
    preg_match_all('~^//< (\w+)$~m', $both[0], $found);
    foreach ($found[1] as $mark) {
        $less = preg_replace("~^//< {$mark}\\n.*?^//> {$mark}\\n~ms", '', $both);
        if ($less !== $both && !in_array(null, $less, true) && $isWrong($less)) {
            $both = $less;
        }
    }
    // The types and the functions that nobody uses any more.
    foreach (["~^(?:fn|function) (\\w+)\\(.*?^}\\n~ms", "~^(?:struct|enum|error) (\\w+).*\\n~m"] as $pattern) {
        preg_match_all($pattern, $both[0], $found);
        foreach ($found[1] as $name) {
            $less = [preg_replace("~^(?:fn {$name}\\(.*?^}|(?:struct|enum|error) {$name}\\b[^\\n]*)\\n~ms", '', $both[0]), $both[1]];
            if ($less !== $both && $isWrong($less)) {
                $both = $less;
            }
        }
    }
} while (strlen($both[0]) < $before);
file_put_contents("{$place}-small.pep", $both[0]);
file_put_contents("{$place}-small.php", $both[1]);
unlink("{$place}-small");
echo "{$place}-small.pep has ", strlen($both[0]), " bytes\n";
