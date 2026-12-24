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
$directory = '/dev/shm/cebtest-' . bin2hex(random_bytes(6));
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
        echo "FAILED {$name}\n  expected ", substr(var_export($expected, true), 0, 600), "\n  got      ", substr(var_export($actual, true), 0, 600), "\n";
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
    "let a = 2\nvar b: int = a\nb += 3\nb -= 1\nb *= 5\nb /= 3\nb %= 4\nprint(b)" => "2\n",
    "print(true)\nprint(!true)\nprint(1 < 2 && 2 <= 2)\nprint(1 > 2 || 2 >= 3)\nprint(true == false)\nprint(true != false)" => "true\nfalse\ntrue\nfalse\nfalse\ntrue\n",
    "fn t(n: int): bool {\n print(n)\n true }\nprint(false && t(1))\nprint(true || t(2))\nprint(t(3) && !t(4))" => "false\ntrue\n3\n4\nfalse\n",
    "var x = 1\nprint(x + if true { x = 10\n x } else { 0 })\nprint(x)" => "11\n10\n",
    "fn add(a: int, b: int): int { a * 100 + b }\nvar x = 1\nprint(add(x, if x == 1 { x = 7\n x } else { 0 }))" => "107\n",
    "var x = 1\nx += if true { x = 50\n 2 } else { 0 }\nprint(x)" => "3\n",
    "var x = 5\nx = if x == 5 { x + 1 } else { x }\nprint(x)" => "6\n",
    "for i in 0..3 { for j in i..3 { if j == 1 { continue }\n print(i * 10 + j) } }" => "0\n2\n12\n22\n",
    "let a = 1 == 2\nif a { print(1) }\nprint(a)" => "false\n",
    "for i in 5..2 { print(i) }\nfor i in 9223372036854775806..9223372036854775807 { print(i) }" => "9223372036854775806\n",
    "var n = 3\nfor i in 0..n { n = 10\n print(i) }" => "0\n1\n2\n",
    "fn f(): int { while true { return 4 } }\nprint(f())" => "4\n",
    "fn even(n: int): bool { if n == 0 { true } else { odd(n - 1) } }\nfn odd(n: int): bool { if n == 0 { false } else { even(n - 1) } }\nprint(even(10001))" => "false\n",
    "fn f(a: int, b: int, c: int, d: int, e: int, f: int, g: int, h: int): int { a - b * c + d - e * f + g - h }\nprint(f(1, 2, 3, 4, 5, 6, 7, 8))" => "-32\n",
    "fn f(\n  a: int,\n  b: int,\n): int {\n  a -\n    b\n}\nprint(f(\n 5,\n 3,\n))" => "2\n",
    "fn f(n: int) { if n == 0 { return }\n print(n)\n f(n - 1) }\nf(2)" => "2\n1\n",
    "fn f(n: int): int { print(n)\n n }\nf(3)" => "3\n",
    "for i in 0..2 { let a = i\n print(a) }\nfor i in 0..1 { let a = true\n print(a) }" => "0\n1\ntrue\n",
    "for i in 0..2000 { print(true)\n print(12345678) }" => str_repeat("true\n12345678\n", 2000),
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
    "fn f(n: int): int { f(n + 1) + 1 }\nprint(1)\nprint(f(0))" => ["1\n", "test.ceb:1:4  Too many calls inside each other.\n", 1],
    "var x = 9223372036854775807\nx += 1" => ['', "test.ceb:2:1  This result does not fit in an int.\n", 1],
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
    "let x = 1\nx = 2" => [[2, 1, '`x` cannot change. Only a `var` can.', 'var x = ...']],
    "fn f(a: int) { a = 2 }" => [[1, 16, '`a` cannot change. Only a `var` can.', 'var a = ...']],
    "x = 2" => [[1, 1, 'There is no variable `x`.', 'var x = ...']],
    "var x = 1\nx = true" => [[2, 5, '`x` is `int`, but this is `bool`.', null]],
    "let x: bool = 1" => [[1, 15, '`x` is `bool`, but this is `int`.', null]],
    "let x: Int = 1" => [[1, 8, 'There is no type `Int`.', 'int']],
    "let x = 1\nlet x = 2" => [[2, 5, 'There is already a variable `x` here. Choose another name.', null]],
    "let x = y\nprint(x)" => [[1, 9, 'There is nothing called `y`.', null], [2, 7, '`x` has a mistake in its own line.', null]],
    "if 1 { print(1) }" => [[1, 4, 'The condition of an `if` needs `bool`, and this is `int`.', null]],
    "var x = 1\nif x = 1 { print(1) }" => [[2, 6, 'To compare, use `==`.', '==']],
    "if true { print(1) }\nelse { print(2) }" => [[2, 1, 'An `else` goes on the line of the `}` before it.', '} else {']],
    "print(1 === 1)" => [[1, 9, 'Ceb compares with `==`. It never converts types.', '==']],
    "print(1 == true)" => [[1, 9, '`==` compares two of the same type, not `int` and `bool`.', null]],
    "print(1 < 2 < 3)" => [[1, 13, 'Comparisons cannot be chained.', 'a < b && b < c']],
    "var i = 0\ni++" => [[2, 2, 'Ceb has no `++`.', 'i += 1']],
    "var i = 0\nif true { i-- }" => [[2, 12, 'Ceb has no `--` after a variable.', 'i -= 1']],
    "let x = if true { 1 }" => [[1, 9, 'An `if` used as a value needs an `else`.', null]],
    "let x = if true { 1 } else { false }" => [[1, 9, 'One side of this `if` is `int` and the other `bool`.', null]],
    "break" => [[1, 1, '`break` works only in a loop.', null]],
    "return 1" => [[1, 1, '`return` works only in a function.', null]],
    "while true { break\n print(1) }" => [[2, 2, 'This is never reached.', null]],
    "fn f(): int { print(1) }" => [[1, 15, '`f` must give back an `int`, but it can end here without one.', null]],
    "fn f(n: int): int { if n > 1 { 2 } }" => [[1, 21, '`f` must give back an `int`, but it can end here without one.', null]],
    "fn f(): int { true }" => [[1, 15, '`f` gives back an `int`, not a `bool`.', null]],
    "fn f() { 1 }" => [[1, 10, 'This value is not used. To give it back, the function needs a result type.', '): int {']],
    "fn f(): void { }" => [[1, 9, 'A function that gives nothing back has no result type.', null]],
    "fn f(a) { }" => [[1, 6, 'The parameter `a` needs a type.', 'a: int']],
    "fn f() { }\nfn f() { }" => [[2, 4, 'There is already a function `f`.', null]],
    "fn f(a: int) { }\nf()" => [[2, 1, '`f` takes 1 value, and got 0.', null]],
    "fn f(a: int) { }\nf(true)" => [[2, 3, '`f` needs `int`, and this is `bool`.', null]],
    "let x = 1\nfn f(): int { x }" => [[2, 15, 'A function does not see `x`, which is outside it. Pass it as a parameter.', null]],
    "if true { fn f() { } }" => [[1, 14, 'A function cannot be inside another block. Move it to the top level.', null]],
    "fn f(a: int) -> int { a }" => [[1, 14, 'The result type of a function comes after `:`.', 'fn add(a: int, b: int): int {']],
    "function f() { }\nprint(1)" => [[1, 1, 'A function starts with `fn`.', 'fn add(a: int, b: int): int {']],
    "if null == 1 { }" => [[1, 4, 'Ceb has no null.', null]],
    "print(1)\n}" => [[2, 1, 'This `}` closes nothing.', null]],
    "while true {\nprint(1)" => [[1, 12, 'This `{` is never closed.', null]],
    "if true {\n print(a)\n print(1 +)\n}\nprint(2 +)" => [[3, 11, 'Expected a value, found `)`.', null], [5, 10, 'Expected a value, found `)`.', null]],
    "if true { print(a) }\nprint(1)\nprint(b)" => [[1, 17, 'There is nothing called `a`.', null], [3, 7, 'There is nothing called `b`.', null]],
    "let while = 1" => [[1, 5, '`while` is a word of the language. Choose another name.', null]],
    'print(1.5)' => [[1, 7, 'Ceb has only whole numbers for now.', null]],
    'print(007)' => [[1, 7, 'A number does not start with 0.', '7']],
    'print(0x1F)' => [[1, 7, '`0x1F` is not a number. Use only the digits 0 to 9.', null]],
    'print(9223372036854775808)' => [[1, 7, 'This number does not fit in an int. An int goes from -9223372036854775808 to 9223372036854775807.', null]],
    '1 + 2' => [[1, 3, 'This value is not used.', 'print(...)']],
    'print(x)' => [[1, 7, 'There is nothing called `x`.', null]],
    'print()' => [[1, 1, '`print` takes one value, and got 0.', null]],
    'print(1, 2)' => [[1, 1, '`print` takes one value, and got 2.', null]],
    'print(print(1))' => [[1, 7, '`print` gives no value back.', null]],
    'hello(1)' => [[1, 1, 'There is no function `hello`.', null]],
    'print(1' => [[1, 6, 'This `(` is never closed.', null]],
    'print(1 2)' => [[1, 9, 'Expected `)`, found `2`.', null]],
    'print(1) print(2)' => [[1, 10, 'Expected the end of the line, found `print`.', null]],
    'print(1 + )' => [[1, 11, 'Expected a value, found `)`.', null]],
    'print(é)' => [[1, 7, 'Ceb does not know `é`.', null]],
    "print(1 + *)\nprint(2)\nprint(3 3)" => [[1, 11, 'Expected a value, found `*`.', null], [3, 9, 'Expected `)`, found `3`.', null]],
    "print(\xFF)" => [[1, 1, 'This file is not valid UTF-8 text.', null]],
    'print(' . str_repeat('(', 300) . '1' . str_repeat(')', 300) . ')' => [[1, 206, 'This is nested too deeply. Split it up.', null]],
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

// Random programs, written in Ceb and in PHP at once. Every number stays small enough not to overflow.
final class RandomProgram
{
    private int $names = 0;

    /** @return array{string, string} */
    public function make(): array
    {
        $functions = ['', ''];
        foreach ([0, 1, 2] as $f) {
            $scope = ['int' => ['a', 'b'], 'bool' => ['c'], 'var' => []];
            [$ceb, $php] = $this->block($scope, 2, $f);
            [$x, $y] = $this->number($scope, 2, $f);
            $functions[0] .= "fn f{$f}(a: int, b: int, c: bool): int {\n{$ceb}if a > b { return b }\n{$x}\n}\n";
            $functions[1] .= "function f{$f}(\$a, \$b, \$c) {\n{$php}if (\$a > \$b) return \$b;\nreturn {$y};\n}\n";
        }
        [$ceb, $php] = $this->block(['int' => [], 'bool' => [], 'var' => []], 4, 3);

        return [$ceb . $functions[0], $functions[1] . $php];
    }

    private function block(array $scope, int $depth, int $functions): array
    {
        $ceb = $php = '';
        for ($i = mt_rand(1, 5); $i > 0; $i--) {
            $kind = mt_rand(0, $depth > 0 ? 9 : 5);
            [$n, $m] = $this->number($scope, 2, $functions);
            [$t, $u] = $this->truth($scope, 2, $functions);
            $id = 'v' . $this->names++;
            if ($kind <= 1) {
                $ceb .= "var {$id} = {$n}\n";
                $php .= "\${$id} = {$m};\n";
                $scope['int'][] = $scope['var'][] = $id;
            } elseif ($kind === 2) {
                $ceb .= "let {$id} = {$t}\n";
                $php .= "\${$id} = {$u};\n";
                $scope['bool'][] = $id;
            } elseif ($kind === 3 || ($kind <= 5 && $scope['var'] === [])) {
                $ceb .= "print({$n})\nprint({$t})\n";
                $php .= "p({$m});\np({$u});\n";
            } elseif ($kind <= 5) {
                $v = $scope['var'][array_rand($scope['var'])];
                $ceb .= $kind === 4 ? "{$v} = {$n}\n" : "{$v} += {$n}\n{$v} %= 1009\n";
                $php .= $kind === 4 ? "\${$v} = {$m};\n" : "\${$v} = (\${$v} + {$m}) % 1009;\n";
            } elseif ($kind <= 7) {
                [$a, $b] = $this->block($scope, $depth - 1, $functions);
                [$c, $d] = $this->block($scope, $depth - 1, $functions);
                $ceb .= "if {$t} {\n{$a}} else {\n{$c}}\n";
                $php .= "if ({$u}) {\n{$b}} else {\n{$d}}\n";
            } else {
                $to = mt_rand(0, 4);
                $inner = $scope;
                $inner['int'][] = $id;
                [$a, $b] = $this->block($inner, $depth - 1, $functions);
                $leave = mt_rand(0, 1) ? 'break' : 'continue';
                [$c, $d] = $this->truth($inner, 1, $functions);
                if ($kind === 8) {
                    $ceb .= "for {$id} in 0..{$to} {\nif {$c} { {$leave} }\n{$a}}\n";
                    $php .= "for (\${$id} = 0; \${$id} < {$to}; \${$id}++) {\nif ({$d}) {$leave};\n{$b}}\n";
                } else {
                    $ceb .= "var {$id} = {$to}\nwhile {$id} > 0 {\n{$id} -= 1\nif {$c} { {$leave} }\n{$a}}\n";
                    $php .= "\${$id} = {$to};\nwhile (\${$id} > 0) {\n\${$id}--;\nif ({$d}) {$leave};\n{$b}}\n";
                    $scope['int'][] = $id;
                }
            }
        }

        return [$ceb, $php];
    }

    /** Between -1009 and 1009. */
    private function number(array $scope, int $depth, int $functions): array
    {
        if ($depth === 0 || mt_rand(0, 3) === 0) {
            if ($scope['int'] !== [] && mt_rand(0, 2) > 0) {
                $name = $scope['int'][array_rand($scope['int'])];
                return [$name, "\${$name}"];
            }
            $value = mt_rand(-20, 20);
            return ["{$value}", "({$value})"];
        }
        [$a, $b] = $this->number($scope, $depth - 1, $functions);
        [$c, $d] = $this->number($scope, $depth - 1, $functions);
        [$t, $u] = $this->truth($scope, $depth - 1, $functions);
        $by = mt_rand(2, 9);
        switch (mt_rand(0, $functions > 0 ? 6 : 5)) {
            case 0: return ["(({$a} + {$c}) % 1009)", "(({$b} + {$d}) % 1009)"];
            case 1: return ["(({$a} - {$c}) % 1009)", "(({$b} - {$d}) % 1009)"];
            case 2: return ["(({$a} * {$c}) % 1009)", "(({$b} * {$d}) % 1009)"];
            case 3: return ["({$a} / {$by})", "intdiv({$b}, {$by})"];
            case 4: return ["-{$this->wrap($a)}", "-({$b})"];
            case 5: return ["(if {$t} { {$a} } else { {$c} })", "(({$u}) ? ({$b}) : ({$d}))"];
        }
        $f = mt_rand(0, $functions - 1);

        return ["f{$f}({$a}, {$c}, {$t})", "f{$f}({$b}, {$d}, {$u})"];
    }

    private function wrap(string $text): string
    {
        return "({$text})";
    }

    private function truth(array $scope, int $depth, int $functions): array
    {
        if ($depth === 0) {
            if ($scope['bool'] !== [] && mt_rand(0, 1)) {
                $name = $scope['bool'][array_rand($scope['bool'])];
                return [$name, "\${$name}"];
            }
            return mt_rand(0, 1) ? ['true', 'true'] : ['false', 'false'];
        }
        if (mt_rand(0, 2) > 0) {
            [$a, $b] = $this->number($scope, $depth - 1, $functions);
            [$c, $d] = $this->number($scope, $depth - 1, $functions);
            $sign = ['==', '!=', '<', '<=', '>', '>='][mt_rand(0, 5)];
            return ["({$a} {$sign} {$c})", "({$b} {$sign} {$d})"];
        }
        [$a, $b] = $this->truth($scope, $depth - 1, $functions);
        [$c, $d] = $this->truth($scope, $depth - 1, $functions);
        $sign = ['&&', '||', '==', '!='][mt_rand(0, 3)];

        return mt_rand(0, 4) === 0 ? ["!{$a}", "!{$b}"] : ["({$a} {$sign} {$c})", "({$b} {$sign} {$d})"];
    }
}

function p(int|bool $value): void
{
    echo is_bool($value) ? ($value ? 'true' : 'false') : $value, "\n";
}

for ($i = 0; $i < 300; $i++) {
    [$ceb, $php] = (new RandomProgram())->make();
    // Functions of the same name in every program, so each gets a namespace of its own.
    ob_start();
    eval("namespace Random{$i};\nfunction p(\$v) { \\p(\$v); }\n{$php}");
    $expected = ob_get_clean();
    $actual = program($ceb);
    same("random program {$i}", [$expected, '', 0], $actual);
    if ($actual !== [$expected, '', 0]) {
        echo $ceb, "\n";
        break;
    }
}

// The guide shows what its examples print.
preg_match_all('/```ceb\n(.*?)```/s', (string) file_get_contents(__DIR__ . '/../docs/guide.md'), $examples);
foreach ($examples[1] as $example) {
    preg_match_all('~// -> (.*)~', $example, $shown);
    [$output, $errors, $status] = program($example);
    same('guide: ' . strtok($example, "\n"), [implode(' ', $shown[1]), '', 0], [strtr(trim($output), "\n", ' '), $errors, $status]);
}

// The command itself.
$ceb = realpath(__DIR__ . '/../bin/ceb');
file_put_contents("{$directory}/a.ceb", 'print(1 + 2 * 3)');
file_put_contents("{$directory}/bad.ceb", 'print($x)');
$before = glob('/dev/shm/ceb-*') ?: [];
same('run', ["7\n", '', 0], execute([$ceb, 'run', "{$directory}/a.ceb"]));
// Another test run may have a program going at this moment, so give those time to end.
for ($wait = 0; $wait < 100 && array_diff(glob('/dev/shm/ceb-*') ?: [], $before) !== []; $wait++) {
    usleep(20_000);
}
same('run leaves nothing behind', [], array_values(array_diff(glob('/dev/shm/ceb-*') ?: [], $before)));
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
