<?php

declare(strict_types=1);

// Runs real programs and compares what they print. php tests/run.php [seed]

use Ceb\Compiler;

// PHP's usual 128 MB is meant for web requests, and too little to compile a large file.
ini_set('memory_limit', '1G');

require __DIR__ . '/../src/autoload.php';

$seed = (int) ($argv[1] ?? random_int(1, 1_000_000));
mt_srand($seed);
$checks = 0;
$failed = 0;
$directory = '/dev/shm/ceb-test-' . bin2hex(random_bytes(6));
mkdir($directory, 0o700);
register_shutdown_function(static function () use ($directory): void {
    array_map(unlink(...), glob("{$directory}/*") ?: []);
    rmdir($directory);
});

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
        $failed++;
        echo "FAILED {$name}\n  expected ", var_export($expected, true), "\n  got      ", var_export($actual, true), "\n";
    }
}

/** @return array{string, string, int} */
function program(string $source): array
{
    global $directory;
    $program = (new Compiler($source, 'test.ceb'))->compile();
    if (is_array($program)) {
        return ['', 'refused: ' . $program[0]->getMessage(), -1];
    }
    file_put_contents("{$directory}/program", $program);
    chmod("{$directory}/program", 0o700);

    return execute(["{$directory}/program"]);
}

// Programs that work.
foreach ([
    'print(1 + 2 * 3)' => "7\n",
    'print((1 + 2) * 3)' => "9\n",
    'print(10 - 3 - 2)' => "5\n",
    'print(100 / 10 / 2)' => "5\n",
    'print(7 / 2)' => "3\n",
    'print(-7 / 2)' => "-3\n",
    'print(-7 % 3)' => "-1\n",
    'print(7 % -3)' => "1\n",
    'print(--5)' => "5\n",
    'print(-(2 + 3))' => "-5\n",
    'print(-0)' => "0\n",
    'print(9223372036854775807)' => "9223372036854775807\n",
    'print(-9223372036854775808)' => "-9223372036854775808\n",
    'print(-9223372036854775808 % -1)' => "0\n",
    "print(1 +\n  2)" => "3\n",
    "print(\n  1\n  + 2\n)\n" => "3\n",
    "// note\n\nprint(1) // one\r\nprint(2)" => "1\n2\n",
    '' => '',
    'print(' . str_repeat('1 + ', 5000) . '1)' => "5001\n",
] as $source => $expected) {
    same(substr($source, 0, 60), [$expected, '', 0], program((string) $source));
}

// Mistakes only a running program can make. What came before is still printed.
foreach ([
    "print(1)\nprint(4 / 0)" => ["1\n", "test.ceb:2:9  Division by zero.\n", 1],
    'print(4 % (1 - 1))' => ['', "test.ceb:1:9  Division by zero.\n", 1],
    'print(9223372036854775807 + 1)' => ['', "test.ceb:1:27  This result does not fit in an int.\n", 1],
    'print(-9223372036854775808 - 1)' => ['', "test.ceb:1:28  This result does not fit in an int.\n", 1],
    'print(-9223372036854775808 / -1)' => ['', "test.ceb:1:28  This result does not fit in an int.\n", 1],
    'print(-(-9223372036854775808))' => ['', "test.ceb:1:7  This result does not fit in an int.\n", 1],
    'print(4294967296 * 4294967296)' => ['', "test.ceb:1:18  This result does not fit in an int.\n", 1],
] as $source => $expected) {
    same($source, $expected, program($source));
}

// Programs that are refused: line, column, message, what to write.
foreach ([
    'print($x)' => [[1, 7, 'Ceb has no `$` on variables.', 'x']],
    'print(1);' => [[1, 9, 'Ceb has no semicolons. A statement ends with its line.', null]],
    '<?php' => [[1, 1, 'A Ceb file has no opening tag. Remove it.', null]],
    'echo 1' => [[1, 1, 'Ceb has no `echo`.', 'print(1 + 2)']],
    '# hi' => [[1, 1, 'A comment starts with `//`.', '// a comment']],
    'print("hi")' => [[1, 7, 'Ceb has no text yet, only whole numbers.', null]],
    'print(1.5)' => [[1, 7, 'Ceb has only whole numbers for now.', null]],
    'print(007)' => [[1, 7, 'A number does not start with 0.', '7']],
    'print(0x1F)' => [[1, 7, '`0x1F` is not a number. Use only the digits 0 to 9.', null]],
    'print(9223372036854775808)' => [[1, 7, 'This number does not fit in an int. An int goes from -9223372036854775808 to 9223372036854775807.', null]],
    'let x = 1' => [[1, 1, 'This version of Ceb does not have `let` yet.', null]],
    '1 + 2' => [[1, 3, 'This value is not used.', 'print(...)']],
    'print(x)' => [[1, 7, 'There is nothing called `x`.', null]],
    'print()' => [[1, 1, '`print` takes one value, and got 0.', null]],
    'print(1, 2)' => [[1, 1, '`print` takes one value, and got 2.', null]],
    'print(print(1))' => [[1, 7, '`print` gives no value back.', null]],
    'hello(1)' => [[1, 1, 'There is no function `hello`. This version of Ceb has only `print`.', null]],
    'print(1' => [[1, 6, 'This `(` is never closed.', null]],
    'print(1 2)' => [[1, 9, 'Expected `)`, found `2`.', null]],
    'print(1) print(2)' => [[1, 10, 'Expected the end of the line, found `print`.', null]],
    'print(1 + )' => [[1, 11, 'Expected a value, found `)`.', null]],
    'print(é)' => [[1, 7, 'Ceb does not know `é`.', null]],
    "print(1 + *)\nprint(2)\nprint(3 3)" => [[1, 11, 'Expected a value, found `*`.', null], [3, 9, 'Expected `)`, found `3`.', null]],
    "print(\xFF)" => [[1, 1, 'This file is not valid UTF-8 text.', null]],
    'print(' . str_repeat('(', 300) . '1' . str_repeat(')', 300) . ')' => [[1, 206, 'This expression is nested too deeply. Split it up.', null]],
] as $source => $expected) {
    $problems = array_map(
        static fn(Ceb\Problem $p): array => [$p->position->line, $p->position->column, $p->getMessage(), $p->write],
        (new Compiler($source, 'test.ceb'))->check(),
    );
    same('refuse ' . substr($source, 0, 50), $expected, $problems);
}

// Random expressions against PHP. PHP gives a float when an int overflows, which is how we know.
function random_expression(int $depth): array
{
    if ($depth === 0 || mt_rand(0, 5) === 0) {
        $value = match (mt_rand(0, 5)) {
            0 => mt_rand(-3, 3),
            1 => [PHP_INT_MAX, PHP_INT_MIN, PHP_INT_MAX - 1, PHP_INT_MIN + 1][mt_rand(0, 3)],
            2 => mt_rand(-4_000_000_000, 4_000_000_000),
            default => mt_rand(-1000, 1000),
        };
        return [(string) $value, $value];
    }
    [$leftText, $left] = random_expression($depth - 1);
    [$rightText, $right] = random_expression($depth - 1);
    $operator = '+-*/%'[mt_rand(0, 4)];
    $value = match (true) {
        !is_int($left) => $left,
        !is_int($right) => $right,
        ($operator === '/' || $operator === '%') && $right === 0 => 'Division by zero.',
        $operator === '+' => $left + $right,
        $operator === '-' => $left - $right,
        $operator === '*' => $left * $right,
        $operator === '%' => $right === -1 ? 0 : $left % $right,
        $right === -1 => -$left,
        default => intdiv($left, $right),
    };

    return ["({$leftText} {$operator} {$rightText})", is_float($value) ? 'This result does not fit in an int.' : $value];
}

$source = $expected = '';
$stopping = 0;
for ($i = 0; $i < 20_000; $i++) {
    [$text, $value] = random_expression(4);
    if (is_int($value)) {
        $source .= "print({$text})\n";
        $expected .= "{$value}\n";
    } elseif ($stopping++ < 200) {
        [$output, $errors, $status] = program("print({$text})");
        same($text, ['', $value, 1], [$output, trim(explode('  ', $errors, 2)[1] ?? $errors), $status]);
    }
}
[$output, $errors, $status] = program($source);
same('random programs', [md5($expected), '', 0], [md5($output), $errors, $status]);

// The command itself.
$ceb = realpath(__DIR__ . '/../bin/ceb');
file_put_contents("{$directory}/a.ceb", 'print(1 + 2 * 3)');
file_put_contents("{$directory}/bad.ceb", 'print($x)');
$before = glob('/dev/shm/ceb-*');
same('run', ["7\n", '', 0], execute([$ceb, 'run', "{$directory}/a.ceb"]));
same('run leaves nothing behind', $before, glob('/dev/shm/ceb-*'));
same('run a mistake', ['', "{$directory}/bad.ceb:1:7  Ceb has no `$` on variables.\nWrite: x\n", 1], execute([$ceb, 'run', "{$directory}/bad.ceb"]));
same('build', ['', '', 0], execute([$ceb, 'build', "{$directory}/a.ceb"]));
same('built program', ["7\n", '', 0], execute(["{$directory}/a"]));
same('build over the source', 1, execute([$ceb, 'build', "{$directory}/a.ceb", '-o', "{$directory}/a.ceb"])[2]);
same('source is intact', 'print(1 + 2 * 3)', file_get_contents("{$directory}/a.ceb"));
same('check --json', 'Ceb has no `$` on variables.', json_decode(execute([$ceb, 'check', '--json', "{$directory}/bad.ceb"])[0], true)[0]['message'] ?? null);
same('missing file', ['', "Cannot read nothing.ceb.\n", 1], execute([$ceb, 'run', 'nothing.ceb']));
same('full disk', 1, execute("{$directory}/a > /dev/full")[2]);

echo $failed === 0 ? "{$checks} checks passed" : "{$failed} of {$checks} checks failed", " (seed {$seed})\n";
exit($failed === 0 ? 0 : 1);
