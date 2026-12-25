<?php

declare(strict_types=1);

// Floats: the same bits and the same text as PHP. Random texts are compared 100,000 at a time, or as
// many as PEP_TEST_FLOATS says.

use Pep\Compiler;

require __DIR__ . '/../support.php';

/** The way Pep writes a float: as json_encode does, and always with a point. */
function shown(mixed $value): string
{
    return match (true) {
        is_bool($value) => $value ? 'true' : 'false',
        is_float($value) && is_finite($value) => json_encode($value, JSON_PRESERVE_ZERO_FRACTION),
        is_float($value) => strtolower((string) $value),
        default => (string) $value,
    };
}

function quoted(string $text): string
{
    return '"' . strtr($text, ['\\' => '\\\\', '"' => '\\"', '{' => '\\{', "\n" => '\\n']) . '"';
}

$point = "struct Point { x: float, y: float = 0, n: int = 3, maybe: float? = none }\n";
foreach ([
    'how they are written' => ["print(1.5)\nprint(0.25)\nprint(1e9)\nprint(1.5e-3)\nprint(1E+2)\nprint(-2.5)\nprint(-0.0)\nprint(100.0)\nprint(1e17)\nprint(1e16)\nprint(0.0001)\nprint(0.00001)\nprint(1e-999)", "1.5\n0.25\n1000000000.0\n0.0015\n100.0\n-2.5\n-0.0\n100.0\n1.0e+17\n10000000000000000.0\n0.0001\n1.0e-5\n0.0\n"],
    'in a text' => ["let x = 0.1\nprint(\"a{x}b{x + 0.2}c{-x}\")\nprint(\"{1.0}\" + \"{2e30}\")", "a0.1b0.30000000000000004c-0.1\n1.02.0e+30\n"],
    'calculating' => ["let a = 7.0\nlet b = 2.0\nprint(a + b)\nprint(a - b)\nprint(a * b)\nprint(a / b)\nprint(-a)\nprint(-(a - a))\nprint(1 - a / b * 2)", "9.0\n5.0\n14.0\n3.5\n-7.0\n-0.0\n-6.0\n"],
    'with an int' => ["let i = 7\nlet f = 2.0\nprint(i / f)\nprint(f / i * 7)\nprint(i + f)\nprint(1 / 2 * f)\nprint(i / 2)\nprint(i > f)\nprint(f == 2)\nprint(2 == f)\nprint(i != 7.0)\nprint(9007199254740993 == 9007199254740992.0)", "3.5\n2.0\n9.0\n0.0\n3\ntrue\ntrue\ntrue\nfalse\ntrue\n"],
    'changing' => ["var f = 1.5\nf += 1\nf -= 0.5\nf *= 4\nf /= 3\nprint(f)\nlet i = 3\nf += i\nprint(f)\nf = 2\nprint(f)\nvar l = [1.5]\nl[0] += i\nl[0] *= 2\nprint(l[0])\nvar m: map<string, float> = []\n(m[\"a\"] ?? 0) += 0.5\n(m[\"a\"] ?? 0) += i\nprint(m[\"a\"] ?? 0)", "2.6666666666666665\n5.666666666666666\n2.0\n9.0\n3.5\n"],
    'a whole number that is written is a float where one is wanted' => [$point . "let x: float = 1\nfn half(x: float): float { x / 2 }\nfn one(): float { 1 }\nfn two(b: bool): float { if b { return 2 }\n -2 }\nlet p = Point { x: 0 }\nlet l = [1, 2.5, -3]\nlet k: list<float> = [1, 2]\nlet m = [\"a\": 1, \"b\": 1.5]\nlet n: float? = 4\nlet o: list<float?> = [1, none, 2.5]\nlet q: float = if x > 0 { 1 } else { 2.5 }\nprint(\"{x} {half(1)} {one()} {two(true)} {two(false)} {p.x} {p.y} {l[0]} {l[2]} {k[1]} {m[\"a\"] ?? 0} {n ?? 0} {o[0] ?? 0} {q}\")", "1.0 0.5 1.0 2.0 -2.0 0.0 0.0 1.0 -3.0 2.0 1.0 4.0 1.0 1.0\n"],
    'methods' => ["let i = 3\nprint(i.toFloat())\nprint(1.toFloat())\nprint(2.7.toInt())\nprint((-2.7).toInt())\nprint(-0.5.toInt())\nprint(2.5.round())\nprint((-2.5).round())\nprint(0.49999999999999994.round())\nprint(-0.2.round())\nprint(4503599627370497.0.round())\nprint(2.7.floor())\nprint(-2.1.floor())\nprint(2.1.ceil())\nprint(-2.7.ceil())\nprint(-1.5.abs())\nprint(1.5.abs())\nprint(2.0.sqrt())\nprint(-9223372036854775808.0.toInt())\nprint(9223372036854774784.0.toInt())", "3.0\n1.0\n2\n-2\n0\n3.0\n-3.0\n0.0\n-0.0\n4503599627370497.0\n2.0\n-3.0\n3.0\n-2.0\n1.5\n1.5\n1.4142135623730951\n-9223372036854775808\n9223372036854774784\n"],
    'nan and inf' => ["let inf = 1e308 * 10\nlet nan = inf - inf\nprint(inf)\nprint(-inf)\nprint(nan)\nprint((-1.0).sqrt())\nprint(\"{nan == nan} {nan != nan} {nan < 1} {nan > 1} {nan <= nan} {nan >= 1} {inf > 1e308} {-inf < inf} {inf == inf}\")\nfor x in [nan, 1.0] {\nif x == x { print(\"same\") } else { print(\"other\") }\nif x != x { print(\"other\") } else { print(\"same\") }\nif !(x < 2) { print(\"not less\") } else { print(\"less\") }\nif !(x >= 1) { print(\"not\") } else { print(\"yes\") }\nif x > 0 || x <= 0 { print(\"a number\") } }\nprint([nan, 2, inf, -inf, 1].sorted()[4])", "inf\n-inf\nnan\nnan\nfalse true false false false false true true true\nother\nother\nnot less\nnot\nsame\nsame\nless\nyes\na number\nnan\n"],
    'a text as a float' => ["for s in [\"1.5\", \"-1.5\", \"0\", \"-0\", \"007.50\", \"1e3\", \"1E+3\", \"1.5e-3\", \"\", \"-\", \".5\", \"1.\", \"+1\", \" 1\", \"1 \", \"1e\", \"1e+\", \"1.e5\", \"--1\", \"nan\", \"inf\", \"1,5\", \"0x1\", \"1e308\", \"1e309\", \"-1e309\", \"1e-400\", \"9007199254740993\", \"1.5.5\", \"1e5.5\"] { if let n = s.toFloat() { print(n) } else { print(\"no\") } }", "1.5\n-1.5\n0.0\n-0.0\n7.5\n1000.0\n1000.0\n0.0015\n" . str_repeat("no\n", 15) . "1.0e+308\nno\nno\n0.0\n9007199254740992.0\nno\nno\n"],
    'in structs, enums and lists' => [$point . "enum Shape { Circle { r: float }, Box { w: float, h: float } }\nerror Bad { at: float }\nfn area(s: Shape): float { match s { Circle { r } -> r * r * 3, Box { w, h } -> w * h } }\nfn f(x: float): float fails Bad { if x < 0 { fail Bad { at: x } }\n x }\nvar p = Point { x: 1.5 }\nlet old = p\np.x += 1\np.maybe = p.x * 2\n(p.maybe ?? 0) += 1\nprint(\"{old.x} {p.x} {p.maybe ?? 0} {old.maybe == none}\")\nprint(area(Shape.Circle { r: 2 }) + area(Shape.Box { w: 0.5, h: 3 }))\nprint(f(-2.5) catch { Bad { at } -> at * 2 })\nvar l = [0.5]\nl.push(2)\nl.push(l[0] / 4)\nprint(\"{l.pop() ?? 0} {l.len} {l.get(1) ?? 0} {l.get(5) ?? -1}\")\nvar sum = 0.0\nfor i, x in l { sum += x * i }\nprint(sum)\nfor k, v in [1: 0.5, 2: 1.5] { print(k * v) }", "1.5 2.5 6.0 true\n13.5\n-5.0\n0.125 2 2.0 -1.0\n2.0\n0.5\n3.0\n"],
    'a float in a pattern of a list gets a name' => ["fn f(l: list<float>): string { match l { [a, b] -> \"{a + b}\", _ -> \"other\" } }\nprint(f([1, 2.5]) + f([]))", "3.5other\n"],
    'sorted' => ["for x in [3, -1.5, 0.0, -0.0, 1e300, -1e-300, 2.5].sorted() { print(x) }", "-1.5\n-1.0e-300\n0.0\n-0.0\n2.5\n3.0\n1.0e+300\n"],
    'a variable that changes in the middle' => ["var x = 1.5\nprint(x + if true { x = 10\n x } else { 0.0 })\nvar i = 1\nprint(i + if true { i = 5\n 0.5 } else { 0.0 })\nprint(i / if true { i = 8\n 2.0 } else { 1.0 })", "11.5\n1.5\n2.5\n"],
    'JSON' => [$point . "let p: Point = json.read(\"\\{\\\"x\\\":1,\\\"maybe\\\":-2.50e1\\}\")?\nprint(json.write(p))\nlet all: list<float?> = json.read(\"[0.1, 1e3, null, -0, 12345678901234567890, 5e-324]\")?\nprint(json.write(all))\nlet m: map<string, float> = json.read(\"\\{\\\"a\\\":0.5\\}\")?\nprint(json.write(m))\nfn bad(text: string) { let x: list<float> = json.read(text) catch { json.Invalid { field, problem } -> { print(field + \" \" + problem)\n return } }\n print(x.len) }\nfor text in [\"[01.5]\", \"[1.]\", \"[.5]\", \"[+1]\", \"[1, \\\"2\\\"]\", \"[nan]\", \"[1e999]\", \"[-]\", \"[1.5\", \"[1e]\", \"[null]\"] { bad(text) }\nlet i: int = json.read(\"1.5\") catch { json.Invalid { problem } -> { print(problem)\n 0 } }", "{\"x\":1.0,\"y\":0.0,\"n\":3,\"maybe\":-25.0}\n[0.1,1000.0,null,-0.0,1.2345678901234567e+19,5.0e-324]\n{\"a\":0.5}\n[0] has a wrong number in it\n[0] has a wrong number in it\n[0] needs a number\n[0] needs a number\n[1] needs a number\n[0] needs a number\n[0] is too large a number\n[0] has a wrong number in it\n ends too early\n[0] has a wrong number in it\n[0] needs a number\nneeds a whole number\n"],
] as $name => [$source, $expected]) {
    modes($name, $source, $expected);
}

// Mistakes while running.
foreach ([
    "let a = 1.5\nprint(a / 0)" => "2:9  Division by zero.\n",
    "let a = 1.5\nlet b = 0.0\nprint(a / -b)" => "3:9  Division by zero.\n",
    "var a = 1.5\na /= 0.0" => "2:1  Division by zero.\n",
    "var a = 1.5\na /= -0.0" => "2:1  Division by zero.\n",
    "print(9223372036854775808.0.toInt())" => "1:29  This float does not fit in an int.\n",
    "print(-1e19.toInt())" => "1:13  This float does not fit in an int.\n",
    "print((-1.0).sqrt().toInt())" => "1:21  This float does not fit in an int.\n",
    "let x = [1e308 * 10]\nprint(1)\nprint(json.write(x))" => "3:7  JSON has no `nan` and no `inf`. Use a `float?` that is `none` for them.\n",
    "struct S { l: map<string, float?> }\nlet x = 1e308 * 10\nprint(json.write(S { l: [\"a\": x - x] }))" => "3:7  JSON has no `nan` and no `inf`. Use a `float?` that is `none` for them.\n",
    "test \"a\" { }\nassert 0.1 + 0.2 == 0.3" => "2:1  This is not so: 0.30000000000000004 == 0.3\n",
    "let i = 1\nassert i > 1.5" => "2:1  This is not so: 1.0 > 1.5\n",
    "error A { x: float }\nfail A { x: 1.5 }" => "2:1  A { x: 1.5 }\n",
] as $source => $expected) {
    [, $errors, $status] = program($source);
    same($source, ["test.pep:{$expected}", 1], [$errors, $status]);
}

// What is refused, and what to write instead.
foreach ([
    'print(1.)' => [1, 7, 'A float has a digit after its point.', '1.0'],
    'print(.5)' => [1, 7, 'A float has a digit before its point.', '0.5'],
    'print(1 + .5e3)' => [1, 11, 'A float has a digit before its point.', '0.5e3'],
    'print(-.5)' => [1, 8, 'A float has a digit before its point.', '0.5'],
    'print(01.5)' => [1, 7, 'A number does not start with 0.', '1.5'],
    'print(00.5)' => [1, 7, 'A number does not start with 0.', '0.5'],
    'print(1_000.5)' => [1, 7, '`1_000.5` is not a number. Use only the digits 0 to 9.', null],
    'print(1.5f)' => [1, 7, '`1.5f` is not a number. Use only the digits 0 to 9.', null],
    'print(1e)' => [1, 7, '`1e` is not a number. Use only the digits 0 to 9.', null],
    'print(1e309)' => [1, 7, 'This number does not fit in a float. The largest one is 1.7976931348623157e308.', null],
    'let x: Float = 1' => [1, 8, 'There is no type `Float`.', 'float'],
    'let x: double = 1' => [1, 8, 'There is no type `double`.', 'float'],
    "let i = 1\nlet x: float = i" => [2, 16, '`x` is a `float`, but this is an `int`.', 'i.toFloat()'],
    "let x: float = 1 / 3" => [1, 18, '`x` is a `float`, but this is an `int`.', '1.0 / ...'],
    "let l = [1]\nlet x: float = l.len * 2" => [2, 22, '`x` is a `float`, but this is an `int`.', 'l.len.toFloat() * ...'],
    "let x: int = 1.5" => [1, 14, '`x` is an `int`, but this is a `float`.', '1.5.toInt()'],
    "let x: int = 2.0" => [1, 14, '`x` is an `int`, but this is a `float`.', '2'],
    "let f = 1.5\nlet x: int = f" => [2, 14, '`x` is an `int`, but this is a `float`.', 'f.toInt()'],
    "var i = 1\ni += 1.5" => [2, 6, '`i` is an `int`, but this is a `float`.', '1.5.toInt()'],
    "var i = 1\ni = 1.5 * i" => [2, 9, '`i` is an `int`, but this is a `float`.', '(...).toInt()'],
    "let i = 1\nvar f = 1.5\nf = i" => [3, 5, '`f` is a `float`, but this is an `int`.', 'i.toFloat()'],
    "fn f(x: float) { }\nlet i = 1\nf(i)" => [3, 3, '`f` needs a `float`, and this is an `int`.', 'i.toFloat()'],
    "fn f(x: int) { }\nf(1.5)" => [2, 3, '`f` needs an `int`, and this is a `float`.', '1.5.toInt()'],
    "fn f(i: int): float { i }" => [1, 23, '`f` gives back a `float`, not an `int`.', 'i.toFloat()'],
    "fn f(i: int): float { return i }" => [1, 30, 'This function gives back a `float`, not an `int`.', 'i.toFloat()'],
    "struct P { x: float }\nlet i = 1\nlet p = P { x: i }" => [3, 16, '`x` needs a `float`, and this is an `int`.', 'i.toFloat()'],
    "let i = 1\nlet l = [i, 2.5]" => [2, 10, 'This is an `int`, and further on is a `float`.', 'i.toFloat()'],
    "let i = 1\nlet l = [2.5, i]" => [2, 15, 'This list has a `float` in it, and this is an `int`.', 'i.toFloat()'],
    "let i = 1\nlet l = [\"a\": 2.5, \"b\": i]" => [2, 25, 'This map has a `float` for a key, and this is an `int`.', 'i.toFloat()'],
    'let l: list<int> = [1, 2.5]' => [1, 24, 'This list has an `int` in it, and this is a `float`.', '2.5.toInt()'],
    "let x: float? = none\nlet i = 1\nprint(x ?? i)" => [3, 12, 'On the left of `??` is a `float?`, and this is an `int`.', 'i.toFloat()'],
    "let x: float? = none\nprint(x * 2)" => [2, 7, '`*` needs a `float`, and this is a `float?`.', 'x ?? ...'],
    "var x: float? = none\nx += 1" => [2, 1, '`x` may be missing. Say what it starts from.', '(x ?? 0.0) += ...'],
    'let x = if true { 1 } else { 1.5 }' => [1, 9, 'One side of this `if` is `int` and the other `float`.', '1.0'],
    "let i = 1\nlet x = match i { 0 -> 1.5, _ -> i }" => [2, 29, 'This arm gives an `int`, and those before it a `float`.', 'let x: float = match ... {'],
    'print(1.5 % 2)' => [1, 7, '`%` works on `int`, and this is a `float`.', '1.5.toInt()'],
    "let x = 1.5\nprint(5 % x)" => [2, 11, '`%` works on `int`, and this is a `float`.', 'x.toInt()'],
    "var x = 1.5\nx %= 2" => [2, 1, '`%=` works on `int`, and `x` is a `float`.', null],
    "var x = true\nx -= 2" => [2, 1, '`-=` works on `int` and `float`, and `x` is a `bool`.', null],
    'print(1.5 + "a")' => [1, 7, '`+` joins two texts, and this is a `float`.', '"{...}"'],
    "let x = 1.5\nprint(\"a\" + x)" => [2, 13, '`+` joins two texts, and this is a `float`.', '"{x}"'],
    'print(1.5 + true)' => [1, 13, '`+` needs an `int`, and this is a `bool`.', null],
    'print(1.5 == "a")' => [1, 11, '`==` compares two of the same type, not `float` and `string`.', null],
    'if 1.5 { print(1) }' => [1, 4, 'The condition of an `if` needs a `bool`, and this is a `float`.', null],
    'for i in 0..2.5 { print(i) }' => [1, 13, 'The end of a range needs an `int`, and this is a `float`.', '2.5.toInt()'],
    "let l = [1]\nprint(l[1.0])" => [2, 9, 'The place in a list needs an `int`, and this is a `float`.', '1'],
    'let m: map<float, int> = []' => [1, 12, 'A key is a `string` or an `int`, and not a `float`.', 'map<string, int>'],
    "let x = 1.5\nlet m = [x: 1]" => [2, 10, 'A key is a `string` or an `int`, and not a `float`.', '"{x}"'],
    "let x = 1.5\nlet m = [\"a\": 1]\nprint(m[x] ?? 0)" => [3, 9, 'The key of this map needs a `string`, and this is a `float`.', '"{x}"'],
    "let x = 1.5\nmatch x { 1 -> print(1), _ -> print(2) }" => [2, 7, '`match` does not look at a `float`, as two that look the same can differ a little. Compare it with an `if`.', 'if x < 1.5 {'],
    "let x = 1\nmatch x { 1.5 -> print(1), _ -> print(2) }" => [2, 11, 'A float is no pattern, as two that look the same can differ a little. Compare it with an `if`.', 'if x < 1.5 {'],
    "let x = [1.5]\nmatch x { [1] -> print(1), _ -> print(2) }" => [2, 12, 'A `float` is not compared by a pattern. Give it a name here, and compare that with an `if`.', 'x'],
    "let x = [1.5]\nmatch x { [-1.5] -> print(1), _ -> print(2) }" => [2, 12, 'A float is no pattern, as two that look the same can differ a little. Compare it with an `if`.', 'if x < 1.5 {'],
    "let i = 2\nprint(i.sqrt())" => [2, 9, 'An `int` has no `sqrt(...)`.', 'i.toFloat().sqrt()'],
    "let x = 2.5\nprint(x.toString())" => [2, 9, 'A `float` has no `toString(...)`.', '"{x}"'],
    "let x = 2.5\nprint(x.round(2))" => [2, 9, '`round` takes 0 values, and got 1.', '(x * 100).round() / 100'],
    "let x = 2.5\nprint(x.pow(2))" => [2, 9, 'A `float` has no `pow(...)`.', null],
] as $source => $expected) {
    $problem = (new Compiler($source, 'test.pep'))->check()[0] ?? null;
    same("refuse {$source}", $expected, $problem === null ? null : [$problem->position->line, $problem->position->column, $problem->getMessage(), $problem->write]);
}

/** Any 64 bits but those of nan and inf. */
function any_float(): float
{
    do {
        $value = unpack('d', pack('VV', mt_rand(0, 0xFFFFFFFF), mt_rand(0, 0xFFFFFFFF)))[1];
    } while (!is_finite($value));

    return $value;
}

/** The number in the middle between two floats, or a little beside it: the hardest ones to read. */
function between_floats(): string
{
    $bits = unpack('q', pack('d', abs(any_float())))[1] & (mt_rand(0, 3) === 0 ? 0x001FFFFFFFFFFFFF : PHP_INT_MAX);
    $field = $bits >> 52;
    $two = max($field, 1) - 1076;
    $number = (($bits & 0xFFFFFFFFFFFFF) + ($field > 0 ? 1 << 52 : 0)) * 2 + 1;
    // Its digits, in pieces of nine.
    $pieces = [$number % 1_000_000_000, intdiv($number, 1_000_000_000)];
    for ($i = 0; $i < abs($two); $i++) {
        $over = 0;
        foreach ($pieces as $index => $piece) {
            $product = $piece * ($two < 0 ? 5 : 2) + $over;
            $over = intdiv($product, 1_000_000_000);
            $pieces[$index] = $product % 1_000_000_000;
        }
        if ($over > 0) {
            $pieces[] = $over;
        }
    }
    $digits = ltrim(implode('', array_map(static fn(int $piece): string => sprintf('%09d', $piece), array_reverse($pieces))), '0');
    $two = min($two, 0);

    return match (mt_rand(0, 4)) {
        0 => "{$digits}e{$two}",
        1 => "{$digits}0001e" . ($two - 4),
        // One less in the last place that is not 0.
        2 => preg_replace_callback('/([1-9])(0*)$/', static fn(array $m): string => $m[1] - 1 . strtr($m[2], '0', '9'), $digits) . "9e{$two}",
        3 => substr($digits, 0, 20) . 'e' . ($two + max(0, strlen($digits) - 20)),
        default => "00{$digits[0]}." . substr($digits, 1) . '0E' . sprintf('%+d', $two + strlen($digits) - 1),
    };
}

$make = [
    // The shortest text that is right, for floats of every size.
    'any float' => static fn(): string => shown(any_float()),
    'around the powers of two' => static fn(): string => shown(unpack('d', pack('q', (mt_rand(1, 2046) << 52) + mt_rand(-3, 3)))[1]),
    'around the powers of ten' => static fn(): string => shown((float) ('1e' . mt_rand(-323, 308)) * (1 + mt_rand(-2, 2) * PHP_FLOAT_EPSILON)),
    'the smallest' => static fn(): string => shown(unpack('d', pack('q', mt_rand(1, 1 << mt_rand(1, 52))))[1]),
    'whole numbers' => static fn(): string => shown((float) (mt_rand() * mt_rand(1, 4_000_000_000) >> mt_rand(0, 62))),
    'usual ones' => static fn(): string => shown(mt_rand(0, 1_000_000) / 10 ** mt_rand(0, 6)),
    // Any text at all.
    'too many digits' => static fn(): string => sprintf('%.' . mt_rand(0, 40) . 'e', any_float()),
    'any digits' => static function (): string {
        $digits = implode('', array_map(static fn(): string => (string) mt_rand(0, 9), range(1, mt_rand(1, 30))));
        return $digits . (mt_rand(0, 1) ? '.' . mt_rand() : '') . 'e' . mt_rand(-360, 300);
    },
    'in the middle of two floats' => between_floats(...),
];
$rounds = max(1, intdiv((int) (getenv('PEP_TEST_FLOATS') ?: 100_000), 10_000));
$echo = (new Compiler('for line in program.input().split("\n") { if let x = line.toFloat() { print(x) } else { print("too large") } }', 'test.pep'))->compile();
file_put_contents("{$directory}/echo", $echo);
chmod("{$directory}/echo", 0o700);
$special = ['5e-324', '2.4703282292062327e-324', '2.4703282292062328e-324', '1.7976931348623157e308', '1.7976931348623158e308', '1.7976931348623159e308', '2.2250738585072011e-308', '2.2250738585072014e-308',
    '9007199254740993', '9007199254740992.99999999999999999999', '9007199254740993.00000000000000000001', '0.30000000000000004', '1' . str_repeat('0', 400) . 'e-400', '0.' . str_repeat('0', 400) . '1e401',
    '0e999999999999999999999', '0.0e-99999999999999999999', '1e-99999999999999999999999', '1e99999999999999999999999', '-0', '100000000000000016777215', '100000000000000016777216', '8.41e21', '9.5367431640625e-7', '5.684341886080801e-14', '5.684341886080802e-14'];
for ($round = 0; $round < $rounds; $round++) {
    $texts = $round === 0 ? $special : [];
    foreach ($make as $name => $one) {
        for ($i = $name === 'in the middle of two floats' ? 200 : ($name === 'any float' ? 3000 : 970); $i > 0; $i--) {
            $texts[] = (mt_rand(0, 3) === 0 ? '-' : '') . ltrim($one(), '-');
        }
    }
    file_put_contents("{$directory}/texts", implode("\n", $texts));
    [$output, $errors, $status] = execute(['sh', '-c', "{$directory}/echo < {$directory}/texts"]);
    $output = explode("\n", rtrim($output, "\n"));
    $wrong = [];
    foreach ($texts as $index => $text) {
        $value = (float) $text;
        $right = is_infinite($value) ? 'too large' : shown($value);
        if (($output[$index] ?? null) !== $right) {
            $wrong[$text] = [$right, $output[$index] ?? null];
        }
    }
    same('read and written as PHP does', [[], '', 0, count($texts)], [array_slice($wrong, 0, 3), $errors, $status, count($output)]);
}

// Random calculations, with ints among the floats, against PHP: in the code itself, in registers and on the stack.
final class RandomFloats
{
    /** @var array<string, int|float> */
    public array $names = [];

    /** @return array{string, int|float|bool|null} Null when it stops the program. */
    public function number(int $depth): array
    {
        if ($depth === 0 || mt_rand(0, 6) === 0) {
            if (mt_rand(0, 1)) {
                $name = array_rand($this->names);
                return [$name, $this->names[$name]];
            }
            $value = mt_rand(0, 3) === 0 ? mt_rand(-9, 9) : self::float();
            return [is_int($value) ? (string) $value : '(' . shown($value) . ')', $value];
        }
        [$a, $x] = $this->number($depth - 1);
        if (mt_rand(0, 3) === 0) {
            $method = ['round', 'floor', 'ceil', 'abs', 'sqrt', '-', 'toInt'][mt_rand(0, 6)];
            // Asked in this order, as opcache makes `a >= b` of `!(a < b)`, which is another answer for a nan.
            if ($x === null || ($method === 'toInt' && (!is_float($x) || is_nan($x) || abs($x) >= 1e6))) {
                return [$a, $x];
            }
            if ($method === '-') {
                return ["(-{$a})", -$x];
            }
            if (is_int($x)) {
                return ["({$a}).toFloat()", (float) $x];
            }
            return ["({$a}).{$method}()", $method === 'toInt' ? (int) $x : $method($x)];
        }
        [$b, $y] = $this->number($depth - 1);
        $operator = '+-*/'[mt_rand(0, 3)];
        if ($x === null || $y === null || ($operator === '/' && $y == 0)) {
            return ["({$a} {$operator} {$b})", null];
        }
        $value = match ($operator) {
            '+' => $x + $y, '-' => $x - $y, '*' => $x * $y,
            default => is_int($x) && is_int($y) ? intdiv($x, $y) : $x / $y,
        };

        return is_int($x) && is_int($y) && !(is_int($value) && abs($value) < 1e9) ? [$a, $x] : ["({$a} {$operator} {$b})", $value];
    }

    /** @return array{string, bool|null} */
    public function truth(): array
    {
        [$a, $x] = $this->number(2);
        [$b, $y] = mt_rand(0, 4) === 0 ? [$a, $x] : $this->number(2);
        $sign = ['<', '<=', '>', '>=', '==', '!='][mt_rand(0, 5)];
        $value = $x === null || $y === null ? null : match ($sign) {
            '<' => $x < $y, '<=' => $x <= $y, '>' => $x > $y, '>=' => $x >= $y, '==' => $x == $y, '!=' => $x != $y,
        };

        return mt_rand(0, 1) ? ["{$a} {$sign} {$b}", $value] : ["!({$a} {$sign} {$b})", $value === null ? null : !$value];
    }

    public static function float(): float
    {
        return [0.0, -0.0, 0.1, 0.5, -1.5, 2.5, 1e300, -1e300, 1e-300, 3.0, mt_rand(-1000, 1000) / 8, mt_rand() / 1000, any_float()][mt_rand(0, 12)];
    }
}

for ($i = 0; $i < 30; $i++) {
    $random = new RandomFloats();
    $parameters = $arguments = [];
    for ($j = 0; $j < mt_rand(1, 14); $j++) {
        $isFloat = mt_rand(0, 3) > 0;
        $value = $random->names["v{$j}"] = $isFloat ? RandomFloats::float() : mt_rand(-20, 20);
        $parameters[] = "v{$j}: " . ($isFloat ? 'float' : 'int');
        $arguments[] = shown($value);
    }
    $body = $expected = '';
    for ($j = 0; $j < 60; $j++) {
        [$text, $value] = mt_rand(0, 2) === 0 ? $random->truth() : $random->number(4);
        if ($value === null) {
            continue;
        }
        if (is_bool($value) && mt_rand(0, 1)) {
            $body .= "if {$text} { print(\"yes\") } else { print(\"no\") }\n";
            $expected .= $value ? "yes\n" : "no\n";
        } elseif (is_bool($value) || mt_rand(0, 2) > 0 || count($random->names) > 40) {
            $body .= "print({$text})\n";
            $expected .= shown($value) . "\n";
        } else {
            $random->names["n{$j}"] = $value;
            $body .= "let n{$j} = {$text}\n";
        }
    }
    same("random calculations {$i}", [$expected, '', 0], program('fn f(' . implode(', ', $parameters) . ") {\n{$body}}\nf(" . implode(', ', $arguments) . ')'));
}

// Lists in order, and JSON of random floats.
$list = array_map(static fn(): float => mt_rand(0, 1) ? any_float() : RandomFloats::float(), range(1, 500));
$list = array_filter($list, static fn(float $value): bool => $value !== 0.0);
$list = array_values($list);
$sorted = $list;
sort($sorted);
$json = static fn(array $list): string => json_encode($list, JSON_PRESERVE_ZERO_FRACTION);
same('random floats in order, through JSON', [$json($list) . "\n" . $json($sorted) . "\n", '', 0], program('let l: list<float> = json.read(' . quoted($json($list)) . ")?\nprint(json.write(l))\nprint(json.write(l.sorted()))"));
// `pep` starts PHP without its extensions, so nothing may count on one.
file_put_contents("{$directory}/program.pep", "let x = 1.5e3\nprint(x / 7)\nprint(\"0.1\".toFloat() ?? 0)");
same('without the extensions of PHP', ["214.28571428571428\n0.1\n", '', 0], execute([PHP_BINARY, '-n', __DIR__ . '/../../bin/pep', 'run', "{$directory}/program.pep"]));
