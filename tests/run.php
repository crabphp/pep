<?php

declare(strict_types=1);

// Runs real programs and compares what they print. php tests/run.php [seed] [random memory programs]

use Ceb\Compiler;

// PHP's usual 128 MB is meant for web requests, and too little to compile a large file.
ini_set('memory_limit', '1G');

require __DIR__ . '/../src/autoload.php';

$seed = (int) ($argv[1] ?? random_int(1, 1_000_000));
$memoryPrograms = (int) ($argv[2] ?? 50);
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

    return execute(['timeout', '10', "{$directory}/program"]);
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
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nf()" => [[4, 1, '`f` can fail with `A` and `B`. Pass that on with `?`, or handle it with `catch`.', 'f(...)?']],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nlet x = f() catch { A -> 1 }" => [[4, 13, '`f` can also fail with `B`. Handle it, or pass it on with `?` after the `}`.', 'B -> ...']],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nfn g(): int { f()? }" => [[4, 18, 'This function has to say that it can fail with `A` and `B`.', 'fails A, B']],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nfn g() fails A { fail B { n: 1 } }" => [[4, 18, 'This function has to say that it can fail with `B`.', 'fails A, B']],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nfn g() { }\ng()?" => [[5, 4, '`g` cannot fail. Remove the `?`.', null]],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nfn g() { }\ng() catch { A -> 1 }" => [[5, 5, '`g` cannot fail. Remove the `catch`.', null]],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nlet x = f() catch { _ -> 1, A -> 2 }" => [[4, 29, 'This is never reached: every failure is handled already.', null]],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nlet x = f() catch { A -> 1, A -> 2, B -> 3 }" => [[4, 29, '`A` is handled twice.', null]],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nlet x = f() catch { _ -> 1 }?" => [[4, 29, 'Every failure is handled, so there is nothing for `?` to pass on. Remove it.', null]],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nlet x = f() catch { A -> true, B -> 1 }" => [[4, 26, '`f` gives an `int`, and this is a `bool`.', null]],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nlet x = f() catch { A -> print(1), B -> 1 }" => [[4, 26, 'This must give an `int` in place of the result, or leave.', null]],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nlet n = 1\nlet x = f() catch { A -> 1, B { n } -> n }" => [[5, 33, 'There is already a variable `n` here. Give the field another name.', 'n: other']],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nlet x = f() catch { _ { n } -> 1 }" => [[4, 25, '`_` is for any failure, so it has no fields.', null]],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nfail B" => [[4, 6, '`B` needs its field `n`.', 'n: ...']],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nfail C" => [[4, 6, 'There is no error `C`.', 'error C']],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nlet x = A { }" => [[4, 9, '`A` is an error.', 'fail A']],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nfn g(a: A) { }" => [[4, 9, '`A` is an error, and those are only for `fail`, `fails` and `catch`.', null]],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nstruct S { }\nfn g() fails S { }" => [[5, 14, '`S` is a struct, not an error.', 'error S']],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nlet x = 1?" => [[4, 10, '`?` goes right after a call, and passes its failure on.', 'find(1)?']],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nlet x = f()? catch { A -> 1 }" => [[4, 14, '`catch` goes right after a call, without a `?` before it.', 'find(1) catch {']],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nthrow 1" => [[4, 1, 'Ceb has no exceptions.', 'fail NotFound']],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nfail A\nprint(1)" => [[5, 1, 'This is never reached.', null]],
    'let x = true ? 1 : 2' => [[1, 14, 'Ceb has no `? :`. An `if` has a value.', 'let x = if a { 1 } else { 2 }']],
    'print($x)' => [[1, 7, 'Ceb has no `$` on variables.', 'x']],
    'print(1);' => [[1, 9, 'Ceb has no semicolons. A statement ends with its line.', null]],
    '<?php' => [[1, 1, 'A Ceb file has no opening tag. Remove it.', null]],
    'echo 1' => [[1, 1, 'Ceb has no `echo`.', 'print(1 + 2)']],
    '# hi' => [[1, 1, 'A comment starts with `//`.', '// a comment']],
    "print('hi')" => [[1, 7, 'A text stands in `"`.', '"hello"']],
    'print("hi)' => [[1, 11, 'This text is never closed.', '"']],
    'print("a\q")' => [[1, 9, 'After a `\\` in a text comes n, t, r, `\\`, `"`, `{` or `}`.', '\\\\']],
    'print("a{}")' => [[1, 9, 'There is nothing between these braces. For a plain brace write `\{`.', '\{']],
    'print("a" . "b")' => [[1, 11, 'Ceb joins text with `+`, or puts values in it.', '"Hello {name}"']],
    "let n = 5\nprint(\"a\" + n)" => [[2, 13, '`+` joins two texts, and this is an `int`.', '"{n}"']],
    'let a = []' => [[1, 9, 'An empty list does not tell what goes in it. Write the type.', 'let names: list<string> = []']],
    'let a = [1, true]' => [[1, 13, 'This list has an `int` in it, and this is a `bool`.', null]],
    "let a = [1]\na.push(2)" => [[2, 1, '`a` cannot change. Only a `var` can.', 'var a = ...']],
    "let a = [1]\na[0] = 2" => [[2, 1, '`a` cannot change. Only a `var` can.', 'var a = ...']],
    'print([1])' => [[1, 7, '`print` can show `string`, `int` and `bool`, and this is a `list<int>`.', null]],
    'print("a".length)' => [[1, 11, 'A `string` has no `length`.', 'len']],
    'struct A { b: B }
struct B { a: A }' => [[1, 8, '`A` contains itself, without end. Put it in a list.', 'list<A>'], [2, 8, '`B` contains itself, without end. Put it in a list.', 'list<B>']],
    "struct A { n: int }\nlet a = A { }" => [[2, 9, '`A` needs its field `n`.', 'n: ...']],
    "struct A { n: int }\nlet a = A { n: 1, m: 2 }" => [[2, 19, '`A` has no field `m`. It has `n`.', null]],
    "struct A { n: int }\nlet a = A { n: true }" => [[2, 16, '`n` needs an `int`, and this is a `bool`.', null]],
    'struct user { }' => [[1, 8, 'The name of a struct starts with a capital.', 'struct User {']],
    'let Name = 1' => [[1, 5, 'Only the names of your types start with a capital.', 'name']],
    'let a: list = [1]' => [[1, 8, 'A list needs the type of its items.', 'list<int>']],
    "let x = 1\nx = 2" => [[2, 1, '`x` cannot change. Only a `var` can.', 'var x = ...']],
    "fn f(a: int) { a = 2 }" => [[1, 16, '`a` cannot change. Only a `var` can.', 'var a = ...']],
    "x = 2" => [[1, 1, 'There is no variable `x`.', 'var x = ...']],
    "var x = 1\nx = true" => [[2, 5, '`x` is an `int`, but this is a `bool`.', null]],
    "let x: bool = 1" => [[1, 15, '`x` is a `bool`, but this is an `int`.', null]],
    "let x: Int = 1" => [[1, 8, 'There is no type `Int`.', 'int']],
    "let x = 1\nlet x = 2" => [[2, 5, 'There is already a variable `x` here. Choose another name.', null]],
    "let x = y\nprint(x)" => [[1, 9, 'There is nothing called `y`.', null], [2, 7, '`x` has a mistake in its own line.', null]],
    "if 1 { print(1) }" => [[1, 4, 'The condition of an `if` needs a `bool`, and this is an `int`.', null]],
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
    "fn f(a: int) { }\nf(true)" => [[2, 3, '`f` needs an `int`, and this is a `bool`.', null]],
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

// Dividing by a fixed number is a multiplication, which has to be right at every edge.
$source = $expected = '';
foreach ([2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 13, 25, 60, 64, 100, 125, 625, 641, 1000, 1024, 3600, 65535, 65536, 65537, 86400, 1000003, 0x40000000, 0x40000001, 0x7FFFFFFE, 0x7FFFFFFF, 0x80000000, mt_rand(2, 0x7FFFFFFF), mt_rand(2, 0x7FFFFFFF)] as $by) {
    $near = intdiv(PHP_INT_MAX, $by) * $by;
    foreach ([0, 1, $by - 1, $by, $by + 1, 2 * $by - 1, PHP_INT_MAX, PHP_INT_MAX - 1, $near, $near - 1, mt_rand(), mt_rand() * mt_rand()] as $number) {
        foreach ([$number, -$number, ...($number === PHP_INT_MAX ? [PHP_INT_MIN] : [])] as $signed) {
            $source .= "print({$signed} / {$by})\nprint({$signed} % {$by})\n";
            $expected .= intdiv($signed, $by) . "\n" . $signed % $by . "\n";
        }
    }
}
same('division by a fixed number', [$expected, '', 0], program($source));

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

// More values at once than there are registers: across calls, in loops, and as parameters in every order.
$many = range(0, 29);
$names = array_map(static fn(int $i): string => "v{$i}", $many);
$source = "fn same(n: int): int { n }\nfn twice(n: int): int { same(n) + same(n) }\n";
foreach ($many as $i) {
    $source .= ($i % 2 === 0 ? 'let' : 'var') . " v{$i} = twice({$i} + 1)\n";
}
$source .= 'print(' . implode(' + ', $names) . ")\n"
    . 'print(' . implode(' - (', $names) . str_repeat(')', 29) . ")\n"
    . "for i in 0..3 { for j in 0..2 {\n" . implode("\n", array_map(static fn(int $i): string => 'v' . (2 * $i + 1) . " += twice(v{$i} + i * j) - v{$i}", range(0, 14)))
    . "\n} }\nprint(" . implode(' * 3 % 1000003 + ', $names) . ")\n";
$v = array_map(static fn(int $i): int => 2 * ($i + 1), $many);
$expected = array_sum($v) . "\n" . array_reduce(array_reverse($v), static fn(?int $sum, int $n): int => $sum === null ? $n : $n - $sum) . "\n";
for ($i = 0; $i < 3; $i++) {
    for ($j = 0; $j < 2; $j++) {
        for ($k = 0; $k < 15; $k++) {
            $v[2 * $k + 1] += 2 * ($v[$k] + $i * $j) - $v[$k];
        }
    }
}
$last = array_pop($v);
$expected .= array_sum(array_map(static fn(int $n): int => $n * 3 % 1000003, $v)) + $last . "\n";
same('more values than registers', [$expected, '', 0], program($source));

for ($count = 1; $count <= 10; $count++) {
    // The parameters are passed on in another order each time, so that registers have to change places.
    $parameters = array_map(static fn(int $i): string => "p{$i}", range(1, $count));
    $show = static fn(array $p): string => array_reduce($p, static fn(string $sum, string $n): string => $sum === '' ? $n : "({$sum}) * 11 + {$n}", '');
    $source = "fn show({$parameters[0]}: int" . implode('', array_map(static fn(string $p): string => ", {$p}: int", array_slice($parameters, 1))) . "): int { {$show($parameters)} }\n";
    $expected = '';
    $calls = '';
    for ($round = 0; $round < 8; $round++) {
        $order = $parameters;
        shuffle($order);
        $source .= "fn r{$round}(" . implode(', ', array_map(static fn(string $p): string => "{$p}: int", $parameters)) . '): int { show(' . implode(', ', $order) . ") }\n";
        $calls .= "print(r{$round}(" . implode(', ', range(1, $count)) . "))\n";
        $expected .= array_reduce($order, static fn(int $sum, string $p): int => $sum * 11 + (int) substr($p, 1), 0) . "\n";
    }
    same("{$count} parameters in any order", [$expected, '', 0], program($source . $calls));
}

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

function p(int|bool|string $value): void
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
    same('guide: ' . (string) strtok($example, "\n"), [implode(' ', $shown[1]), '', 0], [strtr(trim($output), "\n", ' '), $errors, $status]);
}

preg_match_all('/```ceb server\n(.*?)```/s', (string) file_get_contents(__DIR__ . '/../docs/guide.md'), $examples);
same('the servers in the guide', [[], [], []], [(new Compiler($examples[1][0], 'guide.ceb'))->check(), (new Compiler($examples[1][1], 'guide.ceb'))->check(), (new Compiler((string) file_get_contents(__DIR__ . '/../examples/server.ceb'), 'server.ceb'))->check()]);

/**
 * Random programs that build, change and pass around text, lists and structs. PHP arrays behave like
 * copies too, so the same program in PHP says what is right.
 */
final class RandomMemory
{
    private int $names = 0;

    /** @return array{string, string} */
    public function make(): array
    {
        $ceb = "struct S { t: string, l: list<string> = [], n: int = 7 }\nerror Plain\nerror Bad { t: string, l: list<string>, s: S }\n";
        $php = '';
        foreach (['T', 'L', 'S', 'M'] as $f => $type) {
            $scope = [['a', 'T', false], ['b', 'L', false], ['c', 'S', false], ['d', 'M', false]];
            [$x, $y] = $this->block($scope, 2, $f);
            [$early, $late] = $this->value($type, $scope, 1, $f);
            [$p, $q] = $this->value($type, $scope, 2, $f);
            $written = $this->type($type);
            // Out of the function in every way: a result or a failure, from inside a loop and at the end.
            [$badCeb, $badPhp] = $this->bad($scope, $f);
            [$out, $gone] = mt_rand(0, 2) > 0 ? ["return {$early}", "return {$late}"] : ["fail {$badCeb}", "throw {$badPhp}"];
            [$end, $last] = match (mt_rand(0, 5)) {
                0 => ["fail {$badCeb}", "throw {$badPhp}"],
                1 => ["if a.len % 3 == 0 { fail Plain }\nreturn {$p}", "if (strlen(\$a) % 3 == 0) throw new Plain();\nreturn {$q}"],
                2, 3 => ["return {$p}", "return {$q}"],
                default => [$p, "return {$q}"],
            };
            $ceb .= "fn f{$type}(a: string, b: list<string>, c: S, d: list<S>): {$written} fails Plain, Bad {\n{$x}for z in b { var w = z + \"w\"\nif w.len > 9 { {$out} } }\n{$end}\n}\n";
            $php .= "function f{$type}(\$a, \$b, \$c, \$d) {\n{$y}foreach (\$b as \$z) { \$w = \$z . 'w'; if (strlen(\$w) > 9) {$gone}; }\n{$last};\n}\n";
        }
        [$x, $y] = $this->block([], 3, 4);
        // Each function several times more, so that most programs meet a failure.
        for ($i = 0; $i < 8; $i++) {
            $type = 'TLSM'[$i % 4];
            $id = 'v' . $this->names++;
            [$c, $p] = $this->callOf($type, [], 2, 4);
            [$show, $same] = $this->show([$id, $type]);
            $x .= "let {$id}: {$this->type($type)} = {$c}\n{$show}";
            $y .= "\${$id} = {$p};\n{$same}";
        }

        return [$ceb . $x, $php . $y];
    }

    /** A call of the function for this type, with something for its failures. */
    private function callOf(string $type, array $scope, int $depth, int $functions): array
    {
        $ceb = $php = [];
        foreach (['T', 'L', 'S', 'M'] as $parameter) {
            [$ceb[], $php[]] = $this->value($parameter, $scope, $depth - 1, $functions);
        }
        $call = "f{$type}(" . implode(', ', $ceb) . ')';
        $same = "f{$type}(" . implode(', ', $php) . ')';
        // The arguments come first and outside: a `?` in one of them is not for this `catch`.
        $called = "f{$type}(...), [" . implode(', ', $php) . ']';
        // The script is the one place with four functions to call. What leaves it ends the program.
        if ($functions < 4 && mt_rand(0, 1)) {
            return ["{$call}?", $same];
        }
        $n = $this->names++;
        $inArm = [...$scope, ["t{$n}", 'T', false], ["l{$n}", 'L', false], ["s{$n}", 'S', false]];
        [$g, $h] = $this->value($type, $inArm, 0, 0);
        [$k, $m] = $this->value($type, $scope, 0, 0);
        $arms = mt_rand(0, 2) === 0
            ? "_ -> {$k}"
            : "Plain -> {$k}, Bad { t: t{$n}, l: l{$n}, s: s{$n} } -> {$g}";
        $handler = str_starts_with($arms, '_')
            ? "fn(\$e) => {$m}"
            : "function (\$e) use (&\$" . implode(', &$', [...array_column($scope, 0), 'none']) . ") { if (\$e instanceof Plain) return {$m}; \$t{$n} = \$e->t; \$l{$n} = \$e->l; \$s{$n} = \$e->s; return {$h}; }";
        if ($functions < 4 && $arms[0] !== '_' && mt_rand(0, 2) === 0) {
            return ["{$call} catch { Bad { t: t{$n}, l: l{$n}, s: s{$n} } -> {$g} }?", "c({$called}, function (\$e) use (&\$" . implode(', &$', [...array_column($scope, 0), 'none']) . ") { if (\$e instanceof Plain) throw \$e; \$t{$n} = \$e->t; \$l{$n} = \$e->l; \$s{$n} = \$e->s; return {$h}; })"];
        }
        return ["{$call} catch { {$arms} }", "c({$called}, {$handler})"];
    }

    /** @return array{string, string} */
    private function bad(array $scope, int $functions): array
    {
        [$a, $b] = $this->value('T', $scope, 1, $functions);
        [$c, $d] = $this->value('L', $scope, 1, $functions);
        [$e, $f] = $this->value('S', $scope, 1, $functions);

        return ["Bad { t: {$a}, s: {$e}, l: {$c} }", "new Bad({$b}, {$f}, {$d})"];
    }

    private function type(string $type): string
    {
        return ['T' => 'string', 'L' => 'list<string>', 'S' => 'S', 'M' => 'list<S>'][$type];
    }

    private function block(array $scope, int $depth, int $functions): array
    {
        $ceb = $php = '';
        for ($i = mt_rand(2, 6); $i > 0; $i--) {
            if (mt_rand(0, 3) === 0) {
                // Numbers that change, for the `n` of a struct.
                $numbers = array_values(array_filter($scope, static fn(array $v): bool => $v[1] === 'N'));
                $more = mt_rand(1, 9);
                if ($numbers === [] || mt_rand(0, 2) === 0) {
                    $id = 'n' . $this->names++;
                    $ceb .= "var {$id} = {$more}\n";
                    $php .= "\${$id} = {$more};\n";
                    $scope[] = [$id, 'N', false];
                } else {
                    $id = $numbers[array_rand($numbers)][0];
                    // Half of the time between making something with it and storing that.
                    $made = mt_rand(0, 1) ? 'v' . $this->names++ : null;
                    if ($made !== null) {
                        [$c, $p] = $this->value('T', $scope, 1, $functions);
                        $ceb .= "let {$made} = S { t: {$c}, n: {$id} }\n";
                        $php .= "\${$made} = ['t' => {$p}, 'l' => [], 'n' => \${$id}];\n";
                    }
                    $ceb .= "{$id} += {$more}\n";
                    $php .= "\${$id} += {$more};\n";
                    if ($made !== null) {
                        $stored = 'v' . $this->names++;
                        $ceb .= "var {$stored} = {$made}\n";
                        $php .= "\${$stored} = \${$made};\n";
                        $scope[] = [$stored, 'S', true];
                    }
                }
            }
            $type = 'TLSM'[mt_rand(0, 3)];
            $id = 'v' . $this->names++;
            [$x, $y] = $this->value($type, $scope, 2, $functions);
            $variables = array_values(array_filter($scope, static fn(array $v): bool => $v[2]));
            $kind = mt_rand(0, $depth > 0 ? 11 : 8);
            if ($kind <= 2 || $variables === []) {
                $changes = mt_rand(0, 2) > 0;
                $ceb .= ($changes ? 'var' : 'let') . " {$id}: {$this->type($type)} = {$x}\n";
                $php .= "\${$id} = {$y};\n";
                $scope[] = [$id, $type, $changes];
            } elseif ($kind <= 6) {
                [$c, $p] = $this->change($variables[array_rand($variables)], $scope, $functions);
                $ceb .= $c;
                $php .= $p;
            } elseif ($kind <= 8) {
                [$c, $p] = $this->show($scope[array_rand($scope)]);
                $ceb .= $c;
                $php .= $p;
            } elseif ($kind === 9) {
                [$a, $b] = $this->block($scope, $depth - 1, $functions);
                [$c, $d] = $this->block($scope, $depth - 1, $functions);
                [$t, $u] = $this->value('T', $scope, 1, $functions);
                $ceb .= "if ({$t}).len % 2 == 0 {\n{$a}} else {\n{$c}}\n";
                $php .= "if (strlen({$u}) % 2 == 0) {\n{$b}} else {\n{$d}}\n";
            } else {
                // Over a variable when there is one, as its own loop may change it.
                $lists = array_values(array_filter($scope, static fn(array $v): bool => $v[1] === 'L' || $v[1] === 'M'));
                $list = $lists === [] ? null : $lists[array_rand($lists)];
                [$l, $m] = $list === null ? $this->value('M', $scope, 1, $functions) : [$list[0], "\${$list[0]}"];
                [$a, $b] = $this->block([...$scope, [$id, ($list[1] ?? 'M') === 'L' ? 'T' : 'S', false]], $depth - 1, $functions);
                $leave = mt_rand(0, 1) ? 'break' : 'continue';
                $count = 'k' . $this->names++;
                $ceb .= "var {$count} = 0\nfor {$id} in {$l} {\n{$count} += 1\nif {$count} > 3 { {$leave} }\n{$a}}\n";
                $php .= "\${$count} = 0;\nforeach ({$m} as \${$id}) {\n\${$count}++;\nif (\${$count} > 3) {$leave};\n{$b}}\n";
            }
        }
        foreach ($scope as $variable) {
            if (mt_rand(0, 2) === 0) {
                [$c, $p] = $this->show($variable);
                $ceb .= $c;
                $php .= $p;
            }
        }

        return [$ceb, $php];
    }

    private function show(array $variable): array
    {
        [$v, $type] = $variable;

        return match ($type) {
            'T', 'N' => ["print({$v})\n", "p(\${$v});\n"],
            'L' => ["for q in {$v} { print(q) }\n", "foreach (\${$v} as \$q) p(\$q);\n"],
            'S' => ["print(\"{{$v}.t}/{{$v}.l.len}/{{$v}.n}\")\nfor q in {$v}.l { print(q) }\n", "p(\${$v}['t'] . '/' . count(\${$v}['l']) . '/' . \${$v}['n']);\nforeach (\${$v}['l'] as \$q) p(\$q);\n"],
            'M' => ["for q in {$v} { print(\"{q.t} {q.l.len}\")\nfor r in q.l { print(r) } }\n", "foreach (\${$v} as \$q) { p(\$q['t'] . ' ' . count(\$q['l'])); foreach (\$q['l'] as \$r) p(\$r); }\n"],
        };
    }

    private function change(array $variable, array $scope, int $functions): array
    {
        [$v, $type] = $variable;
        [$t, $u] = $this->value('T', $scope, 2, $functions);
        [$x, $y] = $this->value($type, $scope, 2, $functions);
        [$l, $m] = $this->value('L', $scope, 2, $functions);
        [$s, $o] = $this->value('S', $scope, 2, $functions);
        $choices = match ($type) {
            // Text is cut now and then, or it would double its way out of memory.
            'T' => [["{$v} += {$t}\nif {$v}.len > 200 { {$v} = \"cut\" }\n", "\$u = {$u}; \${$v} .= \$u;\nif (strlen(\${$v}) > 200) \${$v} = 'cut';\n"]],
            'L' => [
                ["{$v}.push({$t})\n", "\$u = {$u}; \${$v}[] = \$u;\n"],
                ["if {$v}.len > 0 { {$v}[{$v}.len - 1] = {$t} }\n", "if (count(\${$v}) > 0) { \$u = {$u}; \${$v}[count(\${$v}) - 1] = \$u; }\n"],
                ["if {$v}.len > 0 { {$v}[0] += \"+\" }\n", "if (count(\${$v}) > 0) \${$v}[0] .= '+';\n"],
            ],
            'S' => [
                ["{$v}.t = {$t}\n", "\$u = {$u}; \${$v}['t'] = \$u;\n"],
                ["{$v}.l = {$l}\n", "\$u = {$m}; \${$v}['l'] = \$u;\n"],
                ["{$v}.l.push({$t})\n{$v}.n += 1\n", "\$u = {$u}; \${$v}['l'][] = \$u; \${$v}['n']++;\n"],
            ],
            'M' => [
                ["{$v}.push({$s})\n", "\$u = {$o}; \${$v}[] = \$u;\n"],
                ["if {$v}.len > 0 { {$v}[0] = {$s} }\n", "if (count(\${$v}) > 0) { \$u = {$o}; \${$v}[0] = \$u; }\n"],
                ["if {$v}.len > 0 { {$v}[0].l.push({$t}) }\n", "if (count(\${$v}) > 0) { \$u = {$u}; \${$v}[0]['l'][] = \$u; }\n"],
                ["if {$v}.len > 0 { {$v}[{$v}.len - 1].t = {$t} }\n", "if (count(\${$v}) > 0) { \$u = {$u}; \${$v}[count(\${$v}) - 1]['t'] = \$u; }\n"],
            ],
        };
        $choices[] = ["{$v} = {$x}\n", "\${$v} = {$y};\n"];
        [$c, $p] = $choices[array_rand($choices)];
        // Lists stay short, for the same reason.
        return $type === 'L' || $type === 'M'
            ? ["{$c}if {$v}.len > 12 { {$v} = [] }\n", "{$p}if (count(\${$v}) > 12) \${$v} = [];\n"]
            : [$c, $p];
    }

    private function value(string $type, array $scope, int $depth, int $functions): array
    {
        $same = array_values(array_filter($scope, static fn(array $v): bool => $v[1] === $type));
        if ($same !== [] && mt_rand(0, 2) > 0) {
            $v = $same[array_rand($same)][0];
            return [$v, "\${$v}"];
        }
        if ($depth > 0) {
            $kind = mt_rand(0, 9);
            if (($kind === 0 || $kind > 7) && $functions > 0) {
                $f = 'TLSM'[mt_rand(0, $functions - 1)];
                if ($f === $type) {
                    return $this->callOf($type, $scope, $depth, $functions);
                }
            }
            if ($kind === 1) {
                // A block in the middle of an expression, which may change what the rest has read.
                [$t, $u] = $this->value('T', $scope, 0, $functions);
                [$a, $b] = $this->value($type, $scope, $depth - 1, $functions);
                [$c, $d] = $this->value($type, $scope, $depth - 1, $functions);
                return ["if ({$t}).len > 2 { {$a} } else { {$c} }", "(strlen({$u}) > 2 ? {$b} : {$d})"];
            }
            $structs = array_values(array_filter($scope, static fn(array $v): bool => $v[1] === 'S'));
            if ($kind === 2 && $structs !== [] && ($type === 'T' || $type === 'L')) {
                $v = $structs[array_rand($structs)][0];
                $field = strtolower($type);
                return ["{$v}.{$field}", "\${$v}['{$field}']"];
            }
            $lists = array_values(array_filter($scope, static fn(array $v): bool => $v[1] === ($type === 'T' ? 'L' : 'M')));
            if ($kind === 3 && $lists !== [] && ($type === 'T' || $type === 'S')) {
                $v = $lists[array_rand($lists)][0];
                [$a, $b] = $this->value($type, [], 0, $functions);
                return ["if {$v}.len > 0 { {$v}[{$v}.len / 2] } else { {$a} }", "(count(\${$v}) > 0 ? \${$v}[intdiv(count(\${$v}), 2)] : {$b})"];
            }
        }
        $n = mt_rand(0, 99);
        if ($type === 'T') {
            if ($depth === 0) {
                return ["\"t{$n}\"", "'t{$n}'"];
            }
            [$a, $b] = $this->value('T', $scope, $depth - 1, $functions);
            [$c, $d] = $this->value('T', $scope, $depth - 1, $functions);
            // Cut, as in change().
            return mt_rand(0, 1) ? ["\"{{$n}}{{$a}}.\"", "('{$n}' . {$b} . '.')"] : ["(\"\" + ({$a}) + ({$c}))", "({$b} . {$d})"];
        }
        if ($type === 'S') {
            $numbers = array_values(array_filter($scope, static fn(array $v): bool => $v[1] === 'N'));
            $number = $numbers === [] ? "{$n}" : $numbers[array_rand($numbers)][0];
            $same = $numbers === [] ? "{$n}" : "\${$number}";
            [$a, $b] = $this->value('T', $scope, max(0, $depth - 1), $functions);
            [$c, $d] = $this->value('L', $scope, max(0, $depth - 1), $functions);
            return mt_rand(0, 2) === 0
                ? ["S { t: {$a} }", "['t' => {$b}, 'l' => [], 'n' => 7]"]
                : ["S { l: {$c}, t: {$a}, n: {$number} }", "['l' => {$d}, 't' => {$b}, 'n' => {$same}]"];
        }
        $ceb = $php = [];
        for ($i = mt_rand(1, 3); $i > 0; $i--) {
            [$ceb[], $php[]] = $this->value($type === 'L' ? 'T' : 'S', $scope, max(0, $depth - 1), $functions);
        }

        return ['[' . implode(', ', $ceb) . ']', '[' . implode(', ', $php) . ']'];
    }
}

// Memory. Each program runs in every mode, and must print the same: as users get it, with every copy
// made, and with freed memory filled with junk, once never used again and once used again at once.
function modes(string $name, string $source, string $expected, int $copiedAtMost = PHP_INT_MAX): bool
{
    global $directory;
    foreach (['normal' => [0, false], 'copy all' => [0, true], 'junk' => [1, false], 'junk and reuse' => [2, false], 'junk, copy all' => [2, true]] as $mode => [$checking, $copyAll]) {
        if ($copyAll && str_starts_with($name, 'large')) {
            // Copies all of a large list for every item that is read, which takes hours.
            continue;
        }
        $program = (new Compiler($source, 'test.ceb', $checking, $copyAll))->compile();
        if (is_array($program)) {
            same("{$name}: compiles", '', $program[0]->position->line . ': ' . $program[0]->getMessage());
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

$user = "struct User { name: string, tags: list<string> = [] }\n";
$errors = "error A\nerror B { n: int, t: string, l: list<string> = [] }\nfn f(n: int): int fails A, B { if n == 0 { fail A }\n if n == 1 { fail B { n: 7, t: \"x{n}\" } }\n n * 10 }\n";
foreach ([
    'replace a variable that a let still reads' => ["var name = \"Dau\"\nlet old = name\nname = \"Bang\"\nprint(old + name)", "DauBang\n"],
    'a struct holds the old text' => [$user . "var name = \"Dau\"\nlet u = User { name: name }\nname = \"Bang\"\nprint(u.name)", "Dau\n"],
    'change the list in its own loop' => ["var xs = [[1], [2]]\nfor x in xs { xs = [x]\n print(x[0]) }\nprint(xs[0][0])", "1\n2\n2\n"],
    'push in its own loop' => [$user . "var us = [User { name: \"a\" }]\nfor u in us { for i in 0..20 { us.push(User { name: u.name + \"{i}\" }) }\n print(u.name) }\nprint(us.len)\nprint(us[20].name)", "a\n21\na19\n"],
    'push an item of itself' => ["var xs = [\"a\"]\nfor i in 0..40 { xs.push(xs[i] + xs[0])\n xs.push(xs[0]) }\nprint(xs.len)\nprint(xs[80])", "81\na\n"],
    'a list becomes a part of itself' => ["var xs = [\"a\", \"b\"]\nxs = [xs[1], xs[0]]\nprint(xs[0] + xs[1])", "ba\n"],
    'replace deep inside' => [$user . "var us = [User { name: \"a\", tags: [\"x\"] }]\nlet t = us[0].tags[0]\nfor i in 0..1000 { us[0].tags[0] = \"tag {i}\" }\nprint(t + us[0].tags[0])", "xtag 999\n"],
    'a function gives back its parameter' => ["fn pick(a: string, b: string): string { a }\nvar x = \"hello\"\nlet r = pick(x, \"hi\")\nx = \"bye\"\nprint(r + x)", "hellobye\n"],
    'a function gives back a part' => [$user . "fn first(us: list<User>): string { us[0].tags[0] }\nvar us = [User { name: \"a\", tags: [\"t{1}\"] }]\nlet old = first(us)\nus = []\nprint(old)", "t1\n"],
    'a function gives back a list that borrows' => ["fn same(l: list<string>): list<string> { l }\nvar s = \"old\"\nlet r = same([s])\ns = \"new\"\nprint(r[0] + s)", "oldnew\n"],
    'a text grows by itself and more' => ["var s = \"a\"\ns = s + s + \"b\" + s\nprint(s)\ns = s + if true { s = \"x\"\n s } else { \"\" }\nprint(s)", "aaba\naabax\n"],
    'return out of a loop' => ["fn first(ls: list<string>): string {\n for l in ls {\n var b = l + \"!\"\n let t = b + \"?\"\n if t.len > 3 { return t }\n if t.len > 2 { b += \"#\"\n return b } }\n \"\" }\nprint(first([\"a\"]))\nprint(first([\"abc\"]))\nprint(first([]))", "a!#\nabc!?\n\n"],
    'break and continue free' => ["var n = 0\nfor i in 0..100 { var s = \"{i}\"\n if i % 2 == 0 { continue }\n var t = [s]\n if i > 50 { break }\n n += t[0].len }\nprint(n)", "45\n"],
    'a value outlives its variable' => ["let x = if true { var s = \"a\"\n s += \"b\"\n s } else { \"c\" }\nvar other = \"zz\"\nprint(x + other)", "abzz\n"],
    'a variable grows by itself' => ["var s = \"ab\"\nfor i in 0..5 { s += s }\nprint(s.len)\ns = s + s\nprint(s.len)", "64\n128\n"],
    'an argument changes later in the same call' => ["fn f(a: string, b: string): string { a + b }\nvar s = \"old\"\nprint(f(s, if true { s = \"new\"\n s } else { \"\" }))", "oldnew\n"],
    'both sides of a join' => ["var s = \"old\"\nprint(s + if true { s = \"new\"\n s } else { \"\" } + s)", "oldnewnew\n"],
    'a function that ends in return' => ["fn f(n: int): string { var s = \"a{n}\"\n s += \"b\"\n return s }\nvar x = f(1)\nvar y = f(2)\nvar z = f(3)\nprint(x + y + z)\nfn g() { var s = \"c{1}\"\n return }\ng()\ng()\nprint(f(4) + f(5))", "a1ba2ba3b\na4ba5b\n"],
    'handle every failure' => [$errors . "for i in 0..3 { print(f(i) catch { A -> 100, B { n, t } -> n + t.len }) }\nprint(1 + f(0) catch { _ -> 5 })\nf(1) catch { A -> print(\"a\"), B { t: text } -> print(text) }", "100\n9\n20\n6\nx1\n"],
    'a failure keeps its data' => [$errors . "fn g(n: int): string fails B { var s = \"g{n}\"\n var l = [s, s + \"!\"]\n for i in 0..9 { var x = s + \"{i}\"\n if i == n { fail B { n: i, t: x, l: l } }\n l.push(x) }\n fail B { n: 0, t: \"end\", l: l } }\nvar out = \"\"\nfor i in 2..4 { out += g(i) catch { B { n, t, l } -> \"{n}{t}{l.len}{l[l.len - 1]} \" } }\nprint(out + g(20) catch { B { l } -> l[10] })", "2g224g21 3g335g32 g208\n"],
    'pass on through several functions' => [$errors . "fn g(n: int): list<string> fails A, B { var s = [\"s{n}\"]\n s.push(\"{f(n)?}\")\n s }\nfn h(n: int): string fails B { var t = \"h\"\n t += g(n) catch { A -> return t + \"-\" }?[1]\n t }\nfor i in 0..4 { print(h(i) catch { B { t } -> t }) }", "h-\nx1\nh20\nh30\n"],
    'a failure in an argument is not for the catch around it' => [$errors . "fn g(): int fails A, B { f(f(0)?) catch { _ -> 1 } }\nfn h(): int fails A, B { f(f(3)?) catch { _ -> 1 } }\nprint(g() catch { A -> 77, _ -> 0 })\nprint(h() catch { _ -> 0 })", "77\n300\n"],
    'leave a loop from an arm' => [$errors . "var s = \"\"\nfor i in 0..5 { var t = \"{i}\"\n let v = f(i) catch { A -> continue, B { t: u } -> { s += u\n break } }\n s += t }\nprint(s)\nfor i in 2..9 { s += \"{f(i % 4) catch { A -> break, _ -> 0 }}\" }\nprint(s)", "x1\nx12030\n"],
    'a failure gives back a borrowed list' => ["error Kept { l: list<string> }\nfn g(l: list<string>): int fails Kept { fail Kept { l: l } }\nvar s = \"old\"\nlet r = g([s]) catch { Kept { l } -> { s = \"new{1}\"\n l[0].len } }\nprint(r)\nvar k = [\"\"]\ng([s]) catch { Kept { l } -> { k = l\n s = \"later\" } }\nprint(k[0] + s)", "3\nnew1later\n"],
    'an error without data after one with' => ["error A\nerror B { t: string }\nfn g(n: int) fails A, B { if n == 1 { fail B { t: \"t{n}\" } }\n fail A }\nfor i in 0..3 { g(i) catch { B { t } -> print(t), A -> print(\"a\") } }", "a\nt1\na\n"],
    'a number changes before a list with it is stored' => ["struct P { x: int, l: list<int> }\nvar n = 1\nlet a = [n, n + 10]\nlet p = P { x: n, l: a }\nn = 2\nvar all = [p]\nprint(all[0].x + all[0].l[0] + all[0].l[1])\nfor i in 0..3 { let q = [i, n]\n n += i\n all.push(P { x: n, l: q }) }\nfor q in all { print(\"{q.x} {q.l[0]} {q.l[1]}\") }", "13\n1 1 11\n2 0 2\n3 1 2\n5 2 3\n"],
    'a variable gives its memory away' => [$user . "var all: list<User> = []\nfor i in 0..3 { var tags = [\"t{i}\"]\n tags.push(\"u\")\n var u = User { name: \"n{i}\", tags: tags }\n u.name += \"!\"\n all.push(u) }\nfor u in all { print(u.name + u.tags[0] + u.tags[1]) }", "n0!t0u\nn1!t1u\nn2!t2u\n"],
    'given away in one branch' => ["var out = \"\"\nfor i in 0..4 { var s = \"s{i}\"\n if i % 2 == 0 { out = s } else { s += \"x\"\n print(s) }\n if i == 2 { continue }\n print(out) }", "s0\ns1x\ns0\ns3x\ns2\n"],
    'given away in a loop, needed in the next round' => ["var s = \"a\"\nvar out = [\"\"]\nfor i in 0..3 { out.push(s) }\nprint(out[1] + out[2] + out[3])", "aaa\n"],
    'given away and set again' => ["var s = \"a\"\nvar out: list<string> = []\nfor i in 0..3 { out.push(s)\n s = \"b{i}\" }\nprint(out[0] + out[1] + out[2] + s)", "ab0b1b2\n"],
    'given twice at once' => ["var s = \"a{1}\"\nvar both = [s, s]\nboth[0] += \"x\"\nprint(both[0] + both[1])", "a1xa1\n"],
    'given while something reads a part' => [$user . "var u = User { name: \"n{1}\" }\nlet name = u.name\nvar all = [u]\nall[0].name = \"other\"\nprint(name + all[0].name)", "n1other\n"],
    'given to itself' => ["struct Node { name: string, inside: list<Node> = [] }\nvar n = Node { name: \"a\" }\nn.inside.push(n)\nn.inside.push(n)\nn = n\nprint(n.inside.len + n.inside[1].inside.len)", "3\n"],
    'copies are apart' => [$user . "var a = [User { name: \"a\" }]\nvar b = a\nb[0].name = \"b\"\nb[0].tags.push(\"t\")\nprint(a[0].name + b[0].name + \"{a[0].tags.len}{b[0].tags.len}\")", "ab01\n"],
    'a list of its own kind' => ["struct Node { name: string, inside: list<Node> = [] }\nvar root = Node { name: \"r\" }\nfor i in 0..3 { root = Node { name: \"n{i}\", inside: [root, root] } }\nfn count(n: Node): int { var c = 1\n for i in n.inside { c += count(i) }\n c }\nprint(count(root))", "15\n"],
    'a list built in a function' => ["fn make(n: int): list<string> { var l: list<string> = []\n for i in 0..n { l.push(\"i{i}\") }\n l }\nvar a = make(3)\na.push(make(2)[1])\nfor x in a { print(x) }", "i0\ni1\ni2\ni1\n"],
    'print keeps the order' => ["var s = \"x\"\nfor i in 0..13 { s += s }\nprint(1)\nprint(s)\nprint(2)", "1\n" . str_repeat('x', 8192) . "\n2\n"],
    // From 1 MiB on, a freed block goes back to Linux, whole pages at a time. What lies next to it must stay.
    'large texts' => ["var a = \"\"\nvar b = \"\"\nfor i in 0..200000 { a += \"{i},\"\n b += \"{i};\" }\nprint(\"{a.len} {b.len}\")\nlet x = a.split(\",\")\nlet y = b.split(\";\")\nvar ok = 0\nfor i in 0..200000 { if x[i] == \"{i}\" && y[i] == x[i] { ok += 1 } }\nprint(ok)\na = \"\"\nvar c = b\nc += \"end\"\nprint(c.split(\";\")[200000])\nprint(b == c)", "1288890 1288890\n200000\nend\nfalse\n"],
    'large lists side by side' => ["var a: list<int> = []\nvar b: list<string> = []\nfor i in 0..400000 { a.push(i)\n if i % 4 == 0 { b.push(\"{i}\") } }\nvar ok = 0\nfor i in 0..400000 { if a[i] == i { ok += 1 } }\nfor i in 0..100000 { if b[i] == \"{i * 4}\" { ok += 1 } }\nprint(ok)", "500000\n"],
    'large results of functions' => ["fn many(n: int): list<string> { var l: list<string> = []\n for i in 0..n { l.push(\"item {i}\") }\n l }\nvar ok = 0\nfor r in 0..4 { let l = many(100000 + r)\n let m = many(10)\n for i in 0..l.len { if l[i] == \"item {i}\" { ok += 1 } }\n if m[9] == \"item 9\" { ok += 1 } }\nprint(ok)", "400010\n"],
    'numbers of every length' => ["var n = 1\nfor i in 0..19 { print(\"{n} {-n} {n - 1}\")\n if i < 18 { n *= 10 } }\nprint(\"{9223372036854775807} {-9223372036854775808}\")", implode('', array_map(static fn(int $i): string => 10 ** min($i, 18) . ' ' . -(10 ** min($i, 18)) . ' ' . 10 ** min($i, 18) - 1 . "\n", range(0, 18))) . "9223372036854775807 -9223372036854775808\n"],
    'copy and compare every length' => ["var a = \"\"\nvar ok = 0\nfor i in 0..150 { let b = a + \"y\"\n let c = \"<{a}>\"\n if b != a && c == \"<\" + a + \">\" && c.len == i + 2 && c.split(\">\")[0] == \"<{a}\" { ok += 1 }\n a += \"{i % 10}\" }\nprint(ok)\nprint(a)", "150\n" . str_repeat('0123456789', 15) . "\n"],
    'split' => ["for p in \"aab<>c<<>d<\".split(\"<>\") { print(p) }", "aab\nc<\nd<\n"],
    'split more' => ["for p in \"a, b,, c\".split(\", \") { print(p) }\nprint(\"\".split(\",\").len)\nprint(\"ab\".split(\"\").len)", "a\nb,\nc\n1\n1\n"],
    'texts' => ["print(\"\\{\\\"a\\\\\\t{1 + 1}{true}{\"in {\"er\"}\"}\\}é\")\nprint(\"é\".len)\nprint(-9223372036854775808 + 0 == 0)\nprint(\"{-9223372036854775808}\")\nprint(\"a\" == \"b\")\nprint(\"ab\" != \"a\" + \"b\")", "{\"a\\\t2truein er}é\n2\nfalse\n-9223372036854775808\nfalse\nfalse\n"],
    'fields without a struct in memory' => ["struct P { x: int, y: int = 2 }\nvar p = P { x: 1 }\np.x += p.y * 10\np.y = p.x\nlet q = p\np.x = 0\nprint(q.x + q.y)\nstruct E { }\nvar es = [E { }]\nes.push(E { })\nprint(es.len)", "42\n2\n"],
] as $name => [$source, $expected]) {
    modes($name, $source, $expected);
}

for ($i = 0; $i < $memoryPrograms; $i++) {
    [$ceb, $php] = (new RandomMemory())->make();
    ob_start();
    $twin = "class Plain extends \\Exception {}\nclass Bad extends \\Exception { public function __construct(public \$t, public \$s, public \$l) {} }\n"
        . "function c(\$f, \$a, \$g) { try { return \$f(...\$a); } catch (Plain | Bad \$e) { return \$g(\$e); } }\n"
        . "function p(\$v) { echo is_bool(\$v) ? (\$v ? 'true' : 'false') : \$v, \"\\n\"; }\n{$php}";
    eval("namespace Memory{$i};\n{$twin}");
    if (!modes("random memory {$i}", $ceb, (string) ob_get_clean())) {
        // With the same program in PHP beside it, to look into.
        $place = sys_get_temp_dir() . "/ceb-failed-{$seed}";
        file_put_contents("{$place}.ceb", $ceb);
        file_put_contents("{$place}.php", "<?php\n{$twin}");
        echo "  the program is {$place}.ceb, and {$place}.php does the same\n";
        break;
    }
}

// Growing does not copy everything each time: 100,000 letters, and far less than their square.
modes('text grows in place', "var s = \"\"\nfor i in 0..100000 { s = s + \"x\" }\nvar t = \"\"\nfor i in 0..100000 { t += \"x\" }\nprint(s.len + t.len)", "200000\n", 2_000_000);
modes('a list that moves is not copied', "var all = [[1]]\nfor i in 0..10 { var l: list<int> = []\n for j in 0..10000 { l.push(j) }\n all.push(l) }\nprint(all[10].len)", "10000\n", 10 * 320_000);
modes('list grows in place', "var l: list<int> = []\nfor i in 0..100000 { l.push(i) }\nprint(l.len)", "100000\n", 4_000_000);

// Mistakes while running.
foreach ([
    $errors . "print(1)\nprint(f(1)?)" => ["1\n", "test.ceb:7:11  B { n: 7, t: x1, l: ... }\n", 1],
    $errors . "f(0)?" => ['', "test.ceb:6:5  A\n", 1],
    $errors . "let x = f(0) catch { B -> 1 }?" => ['', "test.ceb:6:30  A\n", 1],
    "error A\nif true { fail A }" => ['', "test.ceb:2:11  A\n", 1],
] as $source => $expected) {
    same($source, $expected, program($source));
}
foreach ([
    "let a = [1]\nprint(a[1])" => "test.ceb:2:8  There is no such place in this list.\n",
    "let a = [1]\nprint(a[-1])" => "test.ceb:2:8  There is no such place in this list.\n",
    "var a = [[1]]\na[0][3] = 2" => "test.ceb:2:5  There is no such place in this list.\n",
] as $source => $expected) {
    same($source, ['', $expected, 1], program($source));
}

// A long-running program does not grow: the most memory it ever had, seen from outside.
$program = (new Compiler(<<<'CEB'
    struct User { name: string, tags: list<string> = [] }
    fn greet(user: User): string { "hello {user.name} {user.tags.len}" }
    var total = 0
    var last = User { name: "none" }
    for i in 0..300000 {
        let parts = "GET /users/{i} HTTP".split(" ")
        var user = User { name: parts[1], tags: parts }
        user.tags.push("x{i}")
        let old = last
        last = user
        total += greet(user).len + old.name.len
    }
    print(total)
    CEB, 'test.ceb'))->compile();
file_put_contents("{$directory}/steady", $program);
chmod("{$directory}/steady", 0o700);
$process = proc_open(["{$directory}/steady"], [1 => ['pipe', 'w']], $pipes);
$status = '/proc/' . proc_get_status($process)['pid'] . '/status';
$most = 0;
while (preg_match('/^VmHWM:\s+(\d+)/m', $now = (string) @file_get_contents($status), $found) === 1) {
    // Until Linux has started the program, this is still a copy of PHP.
    if (str_contains($now, "Name:\tsteady\n")) {
        $most = (int) $found[1];
    }
    usleep(2_000);
}
stream_get_contents($pipes[1]);
proc_close($process);
same('memory stays flat', true, $most > 0 && $most < 256);

// JSON. What Ceb reads and writes again has to be what PHP makes of the same text.
final class RandomJson
{
    /** What PHP reads as this type, or null when Ceb has to refuse it. */
    public static function order(mixed $value): ?array
    {
        if (!$value instanceof stdClass || !is_int($value->id ?? null) || !is_array($value->items ?? null)) {
            return null;
        }
        $items = [];
        foreach ($value->items as $item) {
            if (!$item instanceof stdClass || !is_string($item->name ?? null)) {
                return null;
            }
            $on = property_exists($item, 'on') ? $item->on : true;
            $tags = property_exists($item, 'tags') ? $item->tags : ['new'];
            if (!is_bool($on) || !is_array($tags) || array_any($tags, static fn(mixed $tag): bool => !is_string($tag))) {
                return null;
            }
            $items[] = ['name' => $item->name, 'on' => $on, 'tags' => $tags];
        }

        return ['id' => $value->id, 'items' => $items];
    }

    public static function text(): string
    {
        $order = ['id' => [0, -1, mt_rand(), PHP_INT_MAX, PHP_INT_MIN][mt_rand(0, 4)], 'items' => []];
        for ($i = mt_rand(0, 3); $i > 0; $i--) {
            $item = ['name' => self::string()];
            if (mt_rand(0, 1)) {
                $item['tags'] = array_map(self::string(...), array_fill(0, mt_rand(0, 12), 0));
            }
            if (mt_rand(0, 1)) {
                $item['on'] = (bool) mt_rand(0, 1);
            }
            if (mt_rand(0, 3) === 0) {
                $item[self::string() . 'x'] = [null, 1.5, -2e30, [[]], new stdClass(), ['a' => [true, 'b']]][mt_rand(0, 5)];
            }
            $order['items'][] = $item;
        }
        $keys = array_keys($order);
        shuffle($keys);
        $flags = JSON_UNESCAPED_SLASHES * mt_rand(0, 1) | JSON_UNESCAPED_UNICODE * mt_rand(0, 1) | JSON_PRETTY_PRINT * mt_rand(0, 1);
        $text = json_encode(array_replace(array_flip($keys), $order), $flags | JSON_THROW_ON_ERROR);
        // Half of them with some damage.
        for ($i = mt_rand(0, 1) * mt_rand(1, 3); $i > 0; $i--) {
            $at = mt_rand(0, strlen($text));
            $piece = ['"', '\\', '{', '}', '[', ']', ',', ':', ' ', '0', '-', '.5', 'e1', 'null', 'true', '\\ud800', '\\u00e9', "\n", "\x01", "\xC3", "\xED\xA0\x80", "\u{1F600}"][mt_rand(0, 21)];
            $text = substr_replace($text, mt_rand(0, 2) ? $piece : '', $at, mt_rand(0, 2));
        }

        return $text;
    }

    private static function string(): string
    {
        $text = '';
        for ($i = [0, 3, 40][mt_rand(0, 2)]; $i > 0; $i--) {
            $text .= ['a', 'Z', ' ', '"', '\\', '/', "\n", "\t", "\x02", "\x7F", 'é', '€', "\u{1F980}", '{', '<'][mt_rand(0, 14)];
        }

        return $text;
    }
}

$source = "struct Item { name: string, on: bool = true, tags: list<string> = [\"new\"] }\nstruct Order { id: int, items: list<Item> }\n"
    . "fn again(text: string) {\nlet order: Order = json.read(text) catch { _ -> {\nprint(\"refused\")\nreturn\n} }\nprint(json.write(order))\n}\n";
$expected = [];
$texts = [];
while (count($texts) < 1_500) {
    $text = RandomJson::text();
    // A program is UTF-8 itself, so other bytes are for tests/http.php. And PHP reads `-0` as a float.
    if (preg_match('//u', $text) !== 1 || str_contains($text, '-0')) {
        continue;
    }
    $texts[] = $text;
    $source .= 'again("' . strtr($text, ['\\' => '\\\\', '"' => '\\"', '{' => '\\{', "\n" => '\\n', "\t" => '\\t', "\r" => '\\r']) . "\")\n";
    $order = RandomJson::order(json_decode($text, false, 100));
    $expected[] = $order === null ? 'refused' : json_encode($order, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
}
[$output, $errors, $status] = program($source);
$output = explode("\n", rtrim($output, "\n"));
foreach ($expected as $index => $line) {
    if (($output[$index] ?? null) !== $line) {
        same("JSON {$texts[$index]}", $line, $output[$index] ?? $errors);
        break;
    }
}
same('random JSON', [count($expected), 0], [count($output), $status]);
same('some JSON is right and some is not', true, count(array_keys($expected, 'refused')) > 200 && count(array_keys($expected, 'refused')) < 1_300);
foreach ([
    '' => ['', 'needs an object'],
    '[]' => ['', 'needs an object'],
    '{"id":1}' => ['items', 'is missing'],
    '{"id":1.0,"items":[]}' => ['id', 'needs a whole number'],
    '{"id":01,"items":[]}' => ['id', 'needs a whole number'],
    '{"id":9223372036854775808,"items":[]}' => ['id', 'is too large a number'],
    '{"id":-9223372036854775809,"items":[]}' => ['id', 'is too large a number'],
    '{"id":1,"items":[{"name":"a"},{"name":null}]}' => ['items[1].name', 'needs a text'],
    '{"id":1,"items":[{"name":"a","on":1}]}' => ['items[0].on', 'needs true or false'],
    '{"id":1,"items":[{"name":"a","tags":["b",2]}]}' => ['items[0].tags[1]', 'needs a text'],
    '{"id":1,"items":[]} x' => ['', 'has something after its end'],
    '{"id":1,"items":[],}' => ['', 'needs a name in quotes for each field'],
    '{"id":1,"items":[],"x":' . str_repeat('[', 200) . str_repeat(']', 200) . '}' => ['', 'is nested too deeply'],
] as $text => [$field, $problem]) {
    $program = "struct Item { name: string, on: bool = true, tags: list<string> = [] }\nstruct Order { id: int, items: list<Item> }\nlet order: Order = json.read(\"" . strtr((string) $text, ['"' => '\\"', '{' => '\\{']) . "\")?";
    same("JSON {$text}", ['', 'test.ceb:3:' . (strlen(explode("\n", $program)[2])) . "  json.Invalid { field: {$field}, problem: {$problem} }\n", 1], program($program));
}
modes('JSON and memory', "struct P { t: string, l: list<string> = [\"d\"] }\nvar all: list<P> = []\nfor i in 0..50 { let p: P = json.read(\"\\{\\\"t\\\":\\\"a{i}\\\\n\\\"\\}\") catch { _ -> P { t: \"\" } }\n all.push(p) }\nvar text = json.write(all)\nall = []\nlet again: list<P> = json.read(text)?\ntext = \"\"\nprint(json.write(again[49]) + again[7].t)", "{\"t\":\"a49\\n\",\"l\":[\"d\"]}a7\n\n");
same('names', ["1 ab\n", '', 0], program("let error = 1\nlet ok = error == 2\n    || error == 1\n    && true\nprint(\"{error} \" + if ok { \"ab\" } else { \"\" })"));
foreach ([
    'let x = json.read("1")?' => [[1, 9, '`json.read` has to know what to give. Write the type.', 'let value: User = json.read(...)?']],
    'let x: int = json.read("1")' => [[1, 14, '`json.read` can fail with `json.Invalid`. Pass that on with `?`, or handle it with `catch`.', 'json.read(...)?']],
    'let json = 1' => [[1, 5, '`json` is a part of the standard library. Choose another name.', null]],
    "fn h(r: http.Request): string { \"\" }\nhttp.serve(\"127.0.0.1:1\", h)?" => [[2, 27, '`h` has to take a request and give a response.', 'fn h(request: http.Request): http.Response {']],
    "error A\nfn h(r: http.Request): http.Response fails A { fail A }\nhttp.serve(\"127.0.0.1:1\", h)?" => [[3, 27, '`h` can fail with `A`, and nobody is there to handle that. Make a response of it with `catch`.', null]],
    'http.serve("127.0.0.1:1", 5)?' => [[1, 27, '`http.serve` takes the name of a function here.', 'handle']],
    'http.nothing()' => [[1, 1, 'There is no function `http.nothing`.', null]],
    'let x = @word("a")' => [[1, 9, 'Ceb does not know `@`.', null]],
] as $source => $expected) {
    same("refuse {$source}", $expected, array_map(
        static fn(Ceb\Problem $p): array => [$p->position->line, $p->position->column, $p->getMessage(), $p->write],
        (new Compiler($source, 'test.ceb'))->check(),
    ));
}
same('an address that is none', ['', "test.ceb:2:26  http.CannotListen { address: 1.2.3:80, problem: write it like 127.0.0.1:8080 }\n", 1], program("fn h(r: http.Request): http.Response { http.text(\"\") }\nhttp.serve(\"1.2.3:80\", h)?"));

// The first example of the README.
preg_match('/```\n(.*?)```/s', (string) file_get_contents(__DIR__ . '/../README.md'), $example);
same('README', ["Hello Dau\nHello Bang\n", '', 0], program($example[1]));

// The command itself.
$ceb = realpath(__DIR__ . '/../bin/ceb');
file_put_contents("{$directory}/a.ceb", 'print(1 + 2 * 3)');
file_put_contents("{$directory}/bad.ceb", 'print($x)');
same('run', ["7\n", '', 0], execute([$ceb, 'run', "{$directory}/a.ceb"]));
file_put_contents("{$directory}/stop.ceb", "print(1)\nprint(1 / 0)");
same('run gives the exit status', ["1\n", "{$directory}/stop.ceb:2:9  Division by zero.\n", 1], execute([$ceb, 'run', "{$directory}/stop.ceb"]));
file_put_contents("{$directory}/forever.ceb", 'while true { print(1) }');
same('run ends with its reader', "1\n1\n", execute([ 'timeout', '10', 'sh', '-c', "{$ceb} run {$directory}/forever.ceb | head -2"])[0]);
same('run can be stopped', 124, execute("timeout 0.5 {$ceb} run {$directory}/forever.ceb > /dev/null")[2]);
// Stopped at any moment, also while it is starting.
foreach (range(4, 60, 4) as $milliseconds) {
    execute('timeout ' . $milliseconds / 1000 . " {$ceb} run {$directory}/forever.ceb > /dev/null");
}
// Another test run may have a program starting right now, but not the same one for two seconds.
$left = glob('/dev/shm/ceb-*') ?: [];
if ($left !== []) {
    sleep(2);
}
same('run leaves nothing behind', [], array_values(array_intersect($left, glob('/dev/shm/ceb-*') ?: [])));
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
