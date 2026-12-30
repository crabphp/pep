<?php

declare(strict_types=1);

// All that an int, a float and a bool can do besides + - * /: written forms, bits, powers, angles, and texts of
// numbers. Compared with PHP: 10,000 random numbers for each function, or as many as PEP_TEST_NUMBERS says.

use Pep\Compiler;

require __DIR__ . '/../support.php';


function integerBase(int $value, int $base): string {
    $negative = $value < 0;
    $digits = $negative ? ($value === PHP_INT_MIN ? '9223372036854775808' : (string) -$value) : (string) $value;
    if ($digits === '0') return '0';
    $alphabet = '0123456789abcdefghijklmnopqrstuvwxyz'; $out = '';
    while ($digits !== '0') {
        $carry = 0; $next = '';
        for ($i = 0; $i < strlen($digits); $i++) { $number = $carry * 10 + (int) $digits[$i]; $quotient = intdiv($number, $base); $carry = $number % $base; if ($next !== '' || $quotient !== 0) $next .= (string) $quotient; }
        $out = $alphabet[$carry] . $out; $digits = $next === '' ? '0' : $next;
    }
    return ($negative ? '-' : '') . $out;
}

/** The way Pep writes a value. */
function shown(mixed $value): string
{
    return match (true) {
        is_bool($value) => $value ? 'true' : 'false',
        is_float($value) && is_finite($value) => json_encode($value, JSON_PRESERVE_ZERO_FRACTION),
        is_float($value) => strtolower((string) $value),
        default => (string) $value,
    };
}

// What each line gives.
foreach ([
    'written numbers' => ['0xff' => '255', '0xDEAD_beef' => '3735928559', '0x0' => '0', '0x000000000000000000001' => '1', '0x7fffffffffffffff' => '9223372036854775807', '-0x8000000000000000' => '-9223372036854775808', '-0xff' => '-255', '0b1010' => '10', '0b1111_0000' => '240', '0b0' => '0', '1_000_000' => '1000000', '1_000.5' => '1000.5', '1.000_5' => '1.0005', '1e1_0' => '10000000000.0', '0xff.toString()' => '255'],
    'values with a name' => ['int.max' => '9223372036854775807', 'int.min' => '-9223372036854775808', 'math.pi' => '3.141592653589793', 'math.e' => '2.718281828459045', '-math.pi' => '-3.141592653589793', 'int.max.toString(16)' => '7fffffffffffffff', '-1 - int.max == int.min' => 'true', 'math.pi.cos()' => '-1.0', 'match int.min { int.max -> 1, 0x10 | int.min -> 2, _ -> 3 }' => '2'],
    'int' => ['(-5).abs()' => '5', '5.abs()' => '5', '0.abs()' => '0', '(int.min + 1).abs()' => '9223372036854775807', '3.min(4)' => '3', '4.min(3)' => '3', '3.max(4)' => '4', '(-3).max(-4)' => '-3', '2.pow(10)' => '1024', '2.pow(0)' => '1', '0.pow(0)' => '1', '0.pow(5)' => '0', '(-2).pow(3)' => '-8', '(-2).pow(63)' => '-9223372036854775808', '2.pow(62)' => '4611686018427387904', '(-1).pow(int.max)' => '-1', '1.pow(int.max)' => '1', '0.pow(int.max)' => '0', '3037000499.pow(2)' => '9223372030926249001', 'int.max.pow(1)' => '9223372036854775807', 'int.min.pow(1)' => '-9223372036854775808'],
    'int to text' => ['42.toString() + "!"' => '42!', '255.toString(16)' => 'ff', '(-255).toString(16)' => '-ff', '5.toString(2)' => '101', '0.toString(2)' => '0', '35.toString(36)' => 'z', 'int.min.toString(2)' => '-1' . str_repeat('0', 63), 'int.min.toString(36)' => '-1y2p0ij32e8e8', 'int.min.toString(10)' => '-9223372036854775808'],
    'text to int' => ['"ff".toInt(16) ?? -1' => '255', '"FF".toInt(16) ?? -1' => '255', '"-Zz".toInt(36) ?? -1' => '-1295', '"0xff".toInt(16) ?? -1' => '-1', '"".toInt(16) ?? -1' => '-1', '"-".toInt(16) ?? -1' => '-1', '"12".toInt(2) ?? -1' => '-1', '" 1".toInt(2) ?? -1' => '-1', '"1é".toInt(36) ?? -1' => '-1', '"@".toInt(36) ?? -1' => '-1', '"`".toInt(36) ?? -1' => '-1', '"/".toInt(36) ?? -1' => '-1', '":".toInt(36) ?? -1' => '-1', '"[".toInt(36) ?? -1' => '-1', '"7fffffffffffffff".toInt(16) ?? -1' => '9223372036854775807', '"8000000000000000".toInt(16) ?? -1' => '-1', '"-8000000000000000".toInt(16) ?? -1' => '-9223372036854775808', '"-8000000000000001".toInt(16) ?? -1' => '-1', '"1y2p0ij32e8e7".toInt(36) ?? -1' => '9223372036854775807', '"1y2p0ij32e8e8".toInt(36) ?? -1' => '-1', '"9223372036854775808".toInt(10) ?? -1' => '-1'],
    'bits' => ['6 & 3' => '2', '6 | 3' => '7', '6 ^ 3' => '5', '~5' => '-6', '~~5' => '5', '1 << 10' => '1024', '1 << 63' => '-9223372036854775808', '3 << 63' => '-9223372036854775808', '-1 >> 63' => '-1', '1024 >> 3' => '128', '-9 >> 1' => '-5', '5 << 0' => '5', '1 | 2 | 4' => '7', '1 << 2 << 3' => '32', '(6 & 3) == 2' => 'true', '(1 << 3) + 1' => '9', '1 << (3 + 1)' => '16', '~1 & 0xff' => '254', '-1 & 0xff' => '255', '7 & ~2' => '5', '0x7fffffffffffffff & 0x5555555555555555' => '6148914691236517205', '"{6 & 3}{1 | 4}"' => '25', '6.min(3) & 1' => '1'],
    'bool' => ['true.toString()' => 'true', '(1 > 2).toString() + "!"' => 'false!', '!true' => 'false', 'true != false' => 'true', 'true && !false || false' => 'true'],
    'float' => ['1.5.min(2)' => '1.5', '1.5.max(2)' => '2.0', '2.0.pow(10.0)' => '1024.0', '2.0.pow(10)' => '1024.0', '2.0.pow(-1)' => '0.5', '10.0.pow(2)' => '100.0', '10.0.pow(22)' => '1.0e+22', '9.0.pow(0.5)' => '3.0', '1.1.pow(2)' => '1.2100000000000002', '3.0.pow(33)' => '5559060566555523.0', '0.0.exp()' => '1.0', '1.0.exp()' => '2.718281828459045', 'math.e.log()' => '1.0', '1.0.log()' => '0.0', '0.0.log()' => '-inf', '(-1.0).log()' => 'nan', '1000.0.log10()' => '3.0', '1024.0.log2()' => '10.0', '0.125.log2()' => '-3.0', '5e-324.log2()' => '-1074.0', '0.0.sin()' => '0.0', '(-0.0).sin()' => '-0.0', '0.0.cos()' => '1.0', '0.0.tan()' => '0.0', '1.0.atan() * 4 == math.pi' => 'true', '1.0.atan2(1)' => '0.7853981633974483', '0.0.atan2(-1)' => '3.141592653589793', '(-1.0).atan2(0)' => '-1.5707963267948966', '1e22.sin()' => '-0.8522008497671888', '7.5 % 2' => '1.5', '-7.5 % 2' => '-1.5', '7.5 % -2' => '1.5', '7 % 2.5' => '2.0', '0.3 % 0.1' => '0.09999999999999998', '-4.0 % 2' => '-0.0', '1e308 % 3' => '2.0', '1.5.isNan()' => 'false', '(-1.0).sqrt().isNan()' => 'true', '1.5.isFinite()' => 'true', '(1e308 * 10).isFinite()' => 'false', '(-1.0).sqrt().isFinite()' => 'false', '1.7976931348623157e308.isFinite()' => 'true', '1.5.toString()' => '1.5', '1.0.toString() + "!"' => '1.0!', '(1e308 * 10).toString()' => 'inf'],
    'format and exact cases' => ['50000000000000.0.format(2)' => '50000000000000.00', '500000000000000.0.format(1)' => '500000000000000.0', '45035996273704.96.format(2)' => '45035996273704.96', '(0.0 / 1).format(2)' => '0.00', '1e308.format(0).len' => '309', '(-1e308 * 10).format(2)' => '-inf', '(1e308 * 10).format(2)' => 'inf', '(-1.0).sqrt().format(2)' => 'nan', '(-0.001).format(2)' => '0.00', '19.9.format(2)' => '19.90', '1.005.format(2)' => '1.01', '(-2.5).format(0)' => '-3', '0.5.format(0)' => '1', '0.1.format(20)' => '0.10000000000000000555', '1234567.891.format(1)' => '1234567.9', '9.999.format(2)' => '10.00', '6381956970095103.0.pow(1)' => '6381956970095103.0',
        // The float that is the closest of all to a multiple of pi / 2. PHP has 8 in the last place wrong here: with all digits it is -4.68716592425462761e-19.
        '(6381956970095103.0 * 2.0.pow(797)).cos()' => '-4.687165924254628e-19'],
] as $name => $lines) {
    $source = implode("\n", array_map(static fn(string $line): string => "print({$line})", array_map(strval(...), array_keys($lines))));
    [$output, $errors, $status] = program($source);
    same($name, [array_values($lines), '', 0], [explode("\n", rtrim($output, "\n")), $errors, $status]);
}

// The same with values that the compiler does not know, in every mode of the memory.
modes('texts of numbers', "fn all(i: int, f: float, b: bool): list<string> { [i.toString(), i.toString(16), f.toString(), f.format(2), b.toString()] }\nlet mut kept: list<string> = []\nfor i in -2..3 { for t in all(i * 1000, i / 8.0, i > 0) { kept.push(t) } }\nprint(kept.join(\" \"))\nlet mut last = \"\"\nfor t in kept { last = (t.toInt(16) ?? 0).toString() + last }\nprint(last.len)", (static function (): string {
    $all = [];
    for ($i = -2; $i < 3; $i++) {
        array_push($all, (string) ($i * 1000), ($i < 0 ? '-' : '') . dechex(abs($i * 1000)), shown((float) $i / 8), number_format($i / 8, 2, '.', ''), $i > 0 ? 'true' : 'false');
    }
    $numbers = array_map(static fn(string $text): int => preg_match('/^-?[0-9a-f]+$/', $text) === 1 ? ($text[0] === '-' ? -hexdec(substr($text, 1)) : hexdec($text)) : 0, $all);

    return implode(' ', $all) . "\n" . strlen(implode('', $numbers)) . "\n";
})());
same('changing', ["58\n-59\n1.5\n0.5\n1\n4\n", '', 0], program("let mut x = 3\nx &= 1 | 2\nx <<= 3\nx |= 0x20\nx ^= 2\nprint(x)\nx = ~x\nprint(x)\nlet mut f = 7.5\nf %= 2\nprint(f)\nlet mut l = [6.5]\nl[0] %= 2\nprint(l[0])\nlet mut m = [\"a\": 9]\n(m[\"a\"] ?? 0) >>= 3\nprint(m[\"a\"] ?? 0)\nstruct S { n: int }\nlet mut s = S { n: 6 }\ns.n &= ~2\nprint(s.n)"));
same('types that end in >>', ["2 1 5\n", '', 0], program("let a: list<list<int>> = [[1, 2], [5 >> 1]]\nlet b: map<string, list<list<int>>> = [\"a\": a]\nfn f(x: list<list<int>>?): int { (x ?? []).len }\nprint(\"{a.len} {b.len} {f(a) + 3}\")"));
same('a variable that changes in the middle', ["3 10 1 9 4\n", '', 0], program("let mut x = 3\nlet a = x.min(if true { x = 10\n x } else { 0 })\nlet b = x\nx = 1\nlet c = x & if true { x = 9\n 3 } else { 0 }\nlet d = x\nx = 2\nx = x.pow(x)\nprint(\"{a} {b} {c} {d} {x}\")"));
same('names of your own', ["3 5 6 7\n", '', 0], program("fn abs(x: int): int { x + 1 }\nfn min(a: int, b: int): int { a + b }\nstruct P { pi: int, e: int }\nlet math = P { pi: 6, e: 7 }\nlet shape = math\nlet pi = 3\nprint(\"{abs(2)} {min(2, pi)} {shape.pi} {shape.e}\")"));

same('next to lists, maps and texts', ["4 7 11 7 4 2 true true false 255 255 [ff,1f]\n", '', 0], program("let mut l = [4, 7]\nprint(\"{l.min() ?? 0} {l.max() ?? 0} {l.sum()} {(l.max() ?? int.min).min(int.max)} {(l.first() ?? 0) & 6} {(l + [1 << 3]).indexOf(8) ?? -1} {l + [6 & 3] == [4, 7, 2]} {[1.5.max(2)] == [2.0]} {[\"a\": 1 | 2] == [\"a\": 1]} {(\"xff\").slice(1).toInt(16) ?? 0} {[\"f\", \"f\"].join(\"\").toInt(16) ?? 0} [{[255.toString(16), 31.toString(16)].join(\",\")}]\")"));
same('what a list gets of numbers', ["9 27 10 3 1.50,2.00\n", '', 0], program("let mut l = [1]\nl += [2, 3 << 1]\nl.push(9.min(20))\nlet mut sizes: list<string> = []\nfor x in [1.5, 2] { sizes.push(x.format(2)) }\nprint(\"{l.max() ?? 0} {l.sum() + (l.last() ?? 0)} {l.sum() ^ 24} {l.sorted().slice(1, 4).len} {sizes.join(\",\")}\")"));

// Mistakes while running.
$overflow = 'This result does not fit in an int.';
$shift = 'A shift goes from 0 to 63 places.';
foreach ([
    'print(int.min.abs())' => "1:15  {$overflow}",
    'print(2.pow(63))' => "1:9  {$overflow}",
    'print((-2).pow(64))' => "1:12  {$overflow}",
    'print((-2).pow(65))' => "1:12  {$overflow}",
    'print(10.pow(19))' => "1:10  {$overflow}",
    'print(3037000500.pow(2))' => "1:18  {$overflow}",
    'print(4294967296.pow(2))' => "1:18  {$overflow}",
    'print(3.pow(int.max))' => "1:9  {$overflow}",
    "let n = -1\nprint(2.pow(n))" => '2:9  The power of an `int` is not below 0. A fraction needs a `float`: write `x.toFloat().pow(y)`.',
    'print(1 << 64)' => "1:9  {$shift}",
    'print(1 >> -1)' => "1:9  {$shift}",
    "let mut n = 64\nprint(5 >> n)" => "2:9  {$shift}",
    "let mut n = 5\nn <<= -n" => "2:1  {$shift}",
    'print(5.toString(1))' => '1:9  A base goes from 2 to 36.',
    'print(5.toString(37))' => '1:9  A base goes from 2 to 36.',
    'print("5".toInt(0) ?? 0)' => '1:11  A base goes from 2 to 36.',
    'print(5.5 % 0)' => '1:11  Division by zero.',
    "let mut x = 5.5\nx %= -0.0" => '2:1  Division by zero.',
    'print(5.5.format(-1))' => '1:11  A float is shown with 0 to 100 digits after its point.',
    'print(5.5.format(101))' => '1:11  A float is shown with 0 to 100 digits after its point.',
] as $source => $expected) {
    [$output, $errors, $status] = program($source);
    same($source, ['', "test.pep:{$expected}\n", 1], [$output, $errors, $status]);
}

// What is refused, and what to write instead.
$both = static fn(string $a, string $b): string => "`{$a}` and `{$b}` together need parentheses, as languages differ in which goes first.";
$method = static fn(string $name): string => "Pep has no function `{$name}`. It is a method of the value.";
$between = 'A `_` in a number stands between two digits.';
foreach ([
    'print(0x)' => [1, 7, '`0x` is not a number. After `0x` come the digits 0 to 9 and a to f.', null],
    'print(0xfg)' => [1, 7, '`0xfg` is not a number. After `0x` come the digits 0 to 9 and a to f.', null],
    'print(0b12)' => [1, 7, '`0b12` is not a number. After `0b` come the digits 0 and 1.', null],
    'print(0XFF)' => [1, 7, 'This starts with a small `x`.', '0xFF'],
    'print(0o17)' => [1, 7, 'Pep has no octal numbers.', '15'],
    'print(0xff.5)' => [1, 7, 'A number that starts with `0x` is an `int`, and has no point.', null],
    'print(1__0)' => [1, 7, $between, '10'],
    'print(1_)' => [1, 7, $between, '1'],
    'print(1.5_)' => [1, 7, $between, '1.5'],
    'print(0x_ff)' => [1, 7, $between, '0xff'],
    'print(1_000f)' => [1, 7, '`1_000f` is not a number. Use only the digits 0 to 9.', null],
    'print(0xffffffffffffffff)' => [1, 7, 'This number does not fit in an int, as its highest bit is the sign. The int with these bits is below 0.', '-1'],
    'print(0x10000000000000000)' => [1, 7, 'This number does not fit in an int, as its highest bit is the sign.', null],
    'print(0x8000000000000000)' => [1, 7, 'This number does not fit in an int. An int goes from -9223372036854775808 to 9223372036854775807.', null],
    'print(1 & 2 == 0)' => [1, 13, $both('&', '=='), '(a & b) == c'],
    'print(1 == 2 & 1)' => [1, 14, $both('==', '&'), 'a == (b & c)'],
    'print(5 >> 1 < 3)' => [1, 14, $both('>>', '<'), '(a >> b) < c'],
    'print(1 & 2 | 3)' => [1, 13, $both('&', '|'), '(a & b) | c'],
    'print(1 << 2 >> 3)' => [1, 14, $both('<<', '>>'), '(a << b) >> c'],
    'print(1 + 2 & 3)' => [1, 13, $both('+', '&'), '(a + b) & c'],
    'print(1 ^ 2 * 3)' => [1, 13, $both('^', '*'), 'a ^ (b * c)'],
    "let a: int? = none\nprint(a ?? 1 | 2)" => [2, 14, $both('??', '|'), 'a ?? (b | c)'],
    'if 5 & 1 { print(1) }' => [1, 6, 'The condition of an `if` needs a `bool`, and this is an `int`.', '(5 & 1) != 0'],
    'print(true & false)' => [1, 12, '`&` works on the bits of an `int`. For a `bool` there is `&&`.', '&&'],
    'print(1 > 2 || true | false)' => [1, 21, '`|` works on the bits of an `int`. For a `bool` there is `||`.', '||'],
    'print(1.5 & 1)' => [1, 7, '`&` needs an `int`, and this is a `float`.', '1.5.toInt()'],
    'print(1 << 1.0)' => [1, 12, '`<<` needs an `int`, and this is a `float`.', '1'],
    'print(~1.5)' => [1, 8, '`~` needs an `int`, and this is a `float`.', '1.5.toInt()'],
    "let mut x = 1.5\nx &= 1" => [2, 1, '`&=` works on `int`, and `x` is a `float`.', null],
    "let mut x = \"a\"\nx %= 1" => [2, 1, '`%=` works on `int` and `float`, and `x` is a `string`.', null],
    "let a = -5\nprint(abs(a))" => [2, 7, $method('abs'), 'a.abs()'],
    "let a = 1\nprint(min(a, 2))" => [2, 7, $method('min'), 'a.min(2)'],
    "let a = 1\nprint(max(a, 2, 3))" => [2, 7, $method('max'), 'a.max(2).max(3)'],
    "let a = 1\nprint(Math.max(a, 2))" => [2, 7, $method('Math.max'), 'a.max(2)'],
    "let a = 1.5\nprint(math.floor(a))" => [2, 7, $method('math.floor'), 'a.floor()'],
    "let a = 1.5\nprint(floor(a - 1))" => [2, 7, $method('floor'), '(a - 1).floor()'],
    "let s = \"5\"\nprint(intval(s))" => [2, 7, substr($method('intval'), 0, -1) . ', and gives nothing for a text that is no number.', 's.toInt() ?? 0'],
    'print(intval("ff", 16))' => [1, 7, $method('intval'), '"ff".toInt(16)'],
    "let s = \"5\"\nprint(int(s))" => [2, 7, substr($method('int'), 0, -1) . ', and gives nothing for a text that is no number.', 's.toInt() ?? 0'],
    'print(parseFloat("1.5"))' => [1, 7, substr($method('parseFloat'), 0, -1) . ', and gives nothing for a text that is no number.', '"1.5".toFloat() ?? 0.0'],
    'print(String(5))' => [1, 7, $method('String'), '5.toString()'],
    'print(pow(2, 3))' => [1, 7, $method('pow'), '2.pow(3)'],
    'print(is_nan(1.5))' => [1, 7, $method('is_nan'), '1.5.isNan()'],
    'print(is_infinite(1.5))' => [1, 7, 'Pep has no function `is_infinite`.', '!1.5.isFinite()'],
    'print(number_format(1.5, 2))' => [1, 7, $method('number_format'), '1.5.format(2)'],
    'print(round(1.555, 2))' => [1, 7, 'Pep has no function `round`. `format` gives a text with so many digits.', '1.555.format(2)'],
    "let l = [1]\nprint(max(l))" => [2, 7, 'There is no function `max`.', 'l.max()'],
    "let l = [1]\nprint(Math.min(l))" => [2, 7, 'There is no function `Math.min`.', 'l.min()'],
    "let l = [1]\nprint(l | [2])" => [2, 7, '`|` needs an `int`, and this is a `list<int>`.', null],
    "let l = [1]\nprint((l + [2] & 1).len)" => [2, 16, $both('+', '&'), '(a + b) & c'],
    "let l = [1]\nprint(l.max() ?? 0 | 1)" => [2, 20, $both('??', '|'), 'a ?? (b | c)'],
    "let mut l = [1]\nl |= [2]" => [2, 1, '`|=` works on `int`, and `l` is a `list<int>`.', null],
    'print(strval(5))' => [1, 7, $method('strval'), '5.toString()'],
    'print(floatval("1.5"))' => [1, 7, substr($method('floatval'), 0, -1) . ', and gives nothing for a text that is no number.', '"1.5".toFloat() ?? 0.0'],
    'print(strlen("ab"))' => [1, 7, 'There is no function `strlen`.', '"ab".len'],
    'print(intdiv(7, 2))' => [1, 7, 'Pep has no function `intdiv`. `/` of two `int`s gives an `int`.', '7 / 2'],
    'print(fmod(7.5, 2))' => [1, 7, 'Pep has no function `fmod`, but `%`.', '7.5 % 2'],
    'print(dechex(255))' => [1, 7, $method('dechex'), '255.toString(16)'],
    'print(bindec("101"))' => [1, 7, $method('bindec'), '"101".toInt(2)'],
    'print(boolval(1))' => [1, 7, 'Pep has no function `boolval`. A comparison gives a `bool`.', '1 != 0'],
    'print(log(8.0, 2))' => [1, 7, 'Pep has no function `log`. For another base divide two logarithms.', '8.0.log() / 2.log()'],
    'print(rand(1, 6))' => [1, 7, 'Pep has no function `rand`.', 'crypto.random(1, 6)'],
    'print(sin())' => [1, 7, $method('sin'), 'x.sin()'],
    'print(foo(1))' => [1, 7, 'There is no function `foo`.', null],
    "let x = 2\nprint(x ** 3)" => [2, 9, 'Pep has no `**` operator.', 'x.pow(y)'],
    "let x = 2.5\nprint((int) x)" => [2, 7, 'Pep has no `(int)` before a value.', 'x.toInt()'],
    'print((float) (1 + 2))' => [1, 7, 'Pep has no `(float)` before a value.', '(...).toFloat()'],
    'print((string) "a")' => [1, 7, 'Pep has no `(string)` before a value.', '"...".toString()'],
    "let x = 5\nprint((bool) x)" => [2, 7, 'Pep has no `(bool)` before a value.', 'x != 0'],
    "let x = 2.5\nprint(x as int)" => [2, 9, 'Pep has no `as` for values.', 'x.toInt()'],
    "let x = 2\nlet y = x as f64" => [2, 11, 'Pep has no `as` for values.', 'x.toFloat()'],
    'let a = true xor false' => [1, 14, 'Pep has no `xor`.', 'a != b'],
    'print(PHP_INT_MAX)' => [1, 7, 'There is nothing called `PHP_INT_MAX`.', 'int.max'],
    'print(PHP_INT_MIN)' => [1, 7, 'There is nothing called `PHP_INT_MIN`.', 'int.min'],
    'print(int.MAX)' => [1, 7, 'The largest `int` is `int.max`, and the smallest `int.min`.', 'int.max'],
    'print(M_PI)' => [1, 7, 'There is nothing called `M_PI`.', 'math.pi'],
    'print(Math.PI)' => [1, 7, 'There is no enum `Math`.', 'math.pi'],
    'print(math.tau)' => [1, 7, 'There is no such thing in `math`. It has `pi` and `e`.', null],
    'print(NAN)' => [1, 7, 'There is nothing called `NAN`. What may be missing is `none`, and `isNan()` and `isFinite()` ask about a `float`.', 'let best: float? = none'],
    'print(PHP_FLOAT_EPSILON)' => [1, 7, 'There is nothing called `PHP_FLOAT_EPSILON`. Say how close is close enough.', '(a - b).abs() < 0.000001'],
    "let i = 3\nlet x = 1.5\nprint(i.max(x))" => [3, 13, '`max` of an `int` needs an `int`, and this is a `float`.', 'i.toFloat().max(x)'],
    'print(5.pow(0.5))' => [1, 13, '`pow` of an `int` needs an `int`, and this is a `float`.', '5.0.pow(0.5)'],
    "let i = 3\nprint(1.5.max(i))" => [2, 15, '`max` needs a `float`, and this is an `int`.', 'i.toFloat()'],
    "let i = 3\nprint(i.format(2))" => [2, 9, 'An `int` has no `format(...)`.', 'i.toFloat().format(2)'],
    "let i = 3\nprint(i.sin())" => [2, 9, 'An `int` has no `sin(...)`.', 'i.toFloat().sin()'],
    "let x = 3.5\nprint(x.toFixed(1))" => [2, 9, 'A `float` has no `toFixed(...)`.', 'format(1)'],
    "let x = 3.5\nprint(x.isNaN())" => [2, 9, 'A `float` has no `isNaN(...)`.', 'isNan()'],
    "let b = true\nprint(b.toInt())" => [2, 9, 'A `bool` has no `toInt(...)`.', 'if b { 1 } else { 0 }'],
    'print(5.toString(2, 3))' => [1, 9, '`toString` takes 1 value, and got 2.', null],
    'print(1.5.toString(2))' => [1, 11, '`toString` takes 0 values, and got 1.', null],
    'print(5.min())' => [1, 9, '`min` takes 1 value, and got 0.', null],
    'print("ff".toInt("16") ?? 0)' => [1, 18, '`toInt` needs an `int`, and this is a `string`.', null],
] as $source => $expected) {
    $problem = (new Compiler($source, 'test.pep'))->check()[0] ?? null;
    same("refuse {$source}", $expected, $problem === null ? null : [$problem->position->line, $problem->position->column, $problem->getMessage(), $problem->write]);
}
// As a program of its own, which shows warnings of PHP as well.
foreach (['math.pi("x")' => "Pi is a value.\nWrite: math.pi", 'math.e(1)' => "`math.e` is a value.\nWrite: math.e", 'int.max(1)' => "There is nothing called `int`.\nWrite: int.max", 'math.tau(1)' => 'There is no such thing in `math`. It has `pi` and `e`.'] as $source => $said) {
    $folder = files(['main.pep' => "print({$source})"]);
    same("only the message for {$source}", ["main.pep:1:7  {$said}\n", ''], array_slice(execute("cd {$folder} && " . realpath(__DIR__ . '/../../bin/pep') . ' check main.pep 2>&1'), 0, 2));
}
$folder = files(['main.pep' => "use \"math\"\nprint(math.pi)", 'math.pep' => 'pub fn pi(): int { 3 }']);
same('a file with the name `math`', ['`math` is a part of Pep. Give the file another name with `as`.', 'use "math" as otherMath'], array_map(static fn(Pep\Problem $problem): array => [$problem->getMessage(), $problem->write], (new Compiler((string) file_get_contents("{$folder}/main.pep"), "{$folder}/main.pep"))->check())[0]);

// Of two functions with one name in the runtime only the last would count, for all that call either.
preg_match_all('/^fn (@\w+)/m', file_get_contents(__DIR__ . '/../../src/runtime.pep') . file_get_contents(__DIR__ . '/../../src/numbers.pep'), $names);
same('each function of the runtime is there once', [], array_keys(array_filter(array_count_values($names[1]), static fn(int $count): bool => $count > 1)));

// Random calculations with the bits of ints, in the code itself, in registers and on the stack.
final class RandomBits
{
    /** @var array<string, int> */
    public array $names = [];

    /** @return array{string, int} */
    public function number(int $depth): array
    {
        if ($depth === 0 || mt_rand(0, 7) === 0) {
            if (mt_rand(0, 1)) {
                $name = array_rand($this->names);
                return [$name, $this->names[$name]];
            }
            $value = self::int();
            return [$value < 0 ? "({$value})" : (mt_rand(0, 2) === 0 ? '0x' . dechex($value) : (string) $value), $value];
        }
        [$a, $x] = $this->number($depth - 1);
        [$b, $y] = $this->number($depth - 1);
        $places = mt_rand(0, 63);
        $way = mt_rand(0, 11);
        if ($way === 8 && $x === PHP_INT_MIN) {
            return [$a, $x];
        }
        if ($way === 9) {
            $power = mt_rand(0, 6);
            return is_int($x ** $power) ? ["{$a}.pow({$power})", $x ** $power] : ["({$a} >> {$places})", $x >> $places];
        }
        if ($way === 11) {
            $sum = $x + $y;
            return is_int($sum) ? ["({$a} + {$b})", $sum] : ["({$a} ^ {$b})", $x ^ $y];
        }

        return match ($way) {
            0 => ["({$a} & {$b})", $x & $y],
            1 => ["({$a} | {$b})", $x | $y],
            2 => ["({$a} ^ {$b})", $x ^ $y],
            3 => ["({$a} << {$places})", $x << $places],
            4 => ["({$a} >> {$places})", $x >> $places],
            5 => ["({$a} >> ({$b} & 63))", $x >> ($y & 63)],
            6 => ["({$a} << ({$b} & 63))", $x << ($y & 63)],
            7 => ["(~{$a})", ~$x],
            8 => ["{$a}.abs()", abs($x)],
            10 => mt_rand(0, 1) ? ["{$a}.min({$b})", min($x, $y)] : ["{$a}.max({$b})", max($x, $y)],
        };
    }

    public static function int(): int
    {
        return match (mt_rand(0, 4)) {
            0 => mt_rand(-9, 9),
            1 => mt_rand(-1_000_000, 1_000_000),
            2 => [PHP_INT_MAX, PHP_INT_MIN, -1, 0x7FFFFFFF, 0x80000000, -0x80000000, -0x80000001, 0xFFFFFFFF][mt_rand(0, 7)],
            default => (mt_rand(0, 0xFFFFFFFF) << 32 | mt_rand(0, 0xFFFFFFFF)) >> mt_rand(0, 63),
        };
    }
}

for ($i = 0; $i < 30; $i++) {
    $random = new RandomBits();
    $parameters = $arguments = [];
    for ($j = 0; $j < mt_rand(1, 14); $j++) {
        $arguments[] = $random->names["v{$j}"] = RandomBits::int();
        $parameters[] = "v{$j}: int";
    }
    $body = $expected = '';
    for ($j = 0; $j < 50; $j++) {
        [$text, $value] = $random->number(4);
        $base = mt_rand(2, 36);
        if (mt_rand(0, 3) === 0) {
            $random->names["n{$j}"] = $value;
            $body .= "let n{$j} = {$text}\n";
        } elseif (mt_rand(0, 2) === 0) {
            $body .= "let t{$j} = {$text}.toString({$base})\nprint(t{$j})\nprint(t{$j}.upper().toInt({$base}) ?? 5)\n";
            $digits = integerBase($value, $base);
            // base_convert calculates with floats from 2^53 on.
            $expected .= $digits . "\n{$value}\n";
        } else {
            $body .= "print({$text})\n";
            $expected .= "{$value}\n";
        }
    }
    same("random bits {$i}", [$expected, '', 0], program('fn f(' . implode(', ', $parameters) . ") {\n{$body}}\nf(" . implode(', ', $arguments) . ')'));
}

// Every function of floats against PHP, over numbers of every size and kind.
$rounds = max(1, intdiv((int) (getenv('PEP_TEST_NUMBERS') ?: 10_000), 10_000));

/** In order of size, the same distance apart: the next float is one more. */
function place(float $value): int
{
    $bits = unpack('q', pack('d', $value))[1];

    return $bits < 0 ? -($bits & PHP_INT_MAX) : $bits;
}

function from_bits(int $bits): float
{
    return unpack('d', pack('q', $bits))[1];
}

/** One of the floats around this one. */
function near(float $value, int $most): float
{
    return is_finite($value) && abs($value) > 1e-300 ? from_bits(unpack('q', pack('d', $value))[1] + mt_rand(-$most, $most)) : $value;
}

function fraction(): float
{
    return (mt_rand() + mt_rand() / 2147483648) / 2147483648;
}

function some_float(): float
{
    $special = [0.0, -0.0, 1.0, -1.0, 2.0, 0.5, INF, -INF, NAN, 5e-324, -5e-324, PHP_FLOAT_MIN, PHP_FLOAT_MIN - 5e-324, PHP_FLOAT_MAX, -PHP_FLOAT_MAX, 10.0, 1000.0, M_PI, M_PI_2, M_PI_4, -M_PI, M_E, 709.782712893384, 709.7827128933841, -745.1332191019411, -745.1332191019412, -708.4, 1e22, M_SQRT2, M_SQRT1_2];

    return (float) match (mt_rand(0, 10)) {
        0, 1 => from_bits(mt_rand(0, 0xFFFFFFFF) << 32 | mt_rand(0, 0xFFFFFFFF)),
        2 => (fraction() - 0.5) * 20,
        3 => (fraction() - 0.5) * 1500,
        4 => near(1.0, 1000),
        5 => 1 + (fraction() - 0.5) * 2 ** -mt_rand(0, 50),
        // Close to where sines, cosines and tangents are 0 or without end.
        6 => near(mt_rand(1, 1 << mt_rand(1, 30)) * M_PI_2 * (mt_rand(0, 1) ? 1 : -1), 2),
        7 => near(M_PI_2 * mt_rand() * mt_rand(), 1),
        8 => $special[array_rand($special)],
        9 => mt_rand(-2000, 2000),
        10 => 2.0 ** (fraction() * 200 - 100),
    };
}

/** @return array{float, float} Two that belong together, so that the result is mostly a number. */
function two_floats(string $function): array
{
    if ($function !== 'pow') {
        $x = some_float();
        $two = match (mt_rand(0, 3)) {
            0 => [$x, some_float()],
            1 => [(fraction() - 0.5) * 100, (fraction() - 0.5) * 100],
            2 => [$x, near($x, 5) * [1, -1, 2, 0.5, 0.25, 0.75][mt_rand(0, 5)]],
            3 => [(float) mt_rand(-9, 9), (float) mt_rand(-9, 9)],
        };

        return $function === '%' && $two[1] == 0 ? [$two[0], 1.5] : $two;
    }
    $x = match (mt_rand(0, 5)) {
        0, 1 => abs(some_float()),
        2 => near(1.0, 1 << mt_rand(1, 30)),
        3 => 0.5 + fraction() * 2,
        4 => mt_rand(1, 100000) / 100,
        5 => (float) mt_rand(-20, 20),
    };
    $log = log($x, 2);

    // Up to the largest and the smallest results there are.
    return [$x, (float) (mt_rand(0, 2) > 0 || !is_finite($log) || $log == 0 ? (mt_rand(0, 1) ? mt_rand(-30, 30) : some_float()) : (fraction() * 2150 - 1075) / $log)];
}

$functions = [
    'exp' => exp(...), 'log' => log(...), 'log2' => static fn(float $x): float => log($x, 2), 'log10' => log10(...), 'sin' => sin(...), 'cos' => cos(...), 'tan' => tan(...), 'atan' => atan(...),
    'pow' => pow(...), 'atan2' => atan2(...), '%' => fmod(...), 'min' => static fn(float $a, float $b): float => $a < $b ? $a : $b, 'max' => static fn(float $a, float $b): float => $a >= $b ? $a : $b,
];
$read = "fn read(text: string): float {\nlet inf = 1e308 * 10\nmatch text { \"inf\" -> inf, \"-inf\" -> -inf, \"nan\" -> inf - inf, _ -> text.toFloat() ?? 0 }\n}\n";
foreach ($functions as $name => $function) {
    $isTwo = in_array($name, ['pow', 'atan2', '%', 'min', 'max'], true);
    $call = $name === '%' ? 'x % read(p[1])' : "x.{$name}(" . ($isTwo ? 'read(p[1])' : '') . ')';
    file_put_contents("{$directory}/one", (new Compiler("{$read}for line in program.input().split(\"\\n\") {\nlet p = line.split(\" \")\nlet x = read(p[0])\nprint({$call})\n}", 'test.pep'))->compile());
    chmod("{$directory}/one", 0o700);
    // Those that round nothing are exactly the same. log10 of PHP is up to 1.6 away from the exact one, and Pep's half of one.
    $most = ['%' => 0, 'min' => 0, 'max' => 0, 'log10' => 2][$name] ?? 1;
    for ($round = 0; $round < $rounds; $round++) {
        $given = [];
        for ($i = 0; $i < 10_000; $i++) {
            $given[] = $isTwo ? two_floats($name) : [some_float()];
        }
        file_put_contents("{$directory}/given", implode("\n", array_map(static fn(array $one): string => implode(' ', array_map(shown(...), $one)), $given)));
        [$output, $errors, $status] = execute(['sh', '-c', "timeout 60 {$directory}/one < {$directory}/given"]);
        $output = explode("\n", rtrim($output, "\n"));
        $wrong = [];
        foreach ($given as $index => $one) {
            // Pep reads `nan` as the quiet one. PHP's pow says nan for 1 to the power of a signalling one, and 1 for the quiet one.
            $right = $function(...array_map(static fn(float $value): float => is_nan($value) ? NAN : $value, $one));
            $text = $output[$index] ?? '';
            $isSame = $text === shown($right);
            if (!$isSame && ($most === 0 || !is_numeric($text) || is_nan($right) || abs(place((float) $text) - place($right)) > $most || ((float) $text < 0) !== ($right < 0))) {
                // From the largest float to inf is one step as well.
                if (!(is_infinite($right) && $most > 0 && abs((float) $text) === PHP_FLOAT_MAX) && !($most > 0 && ltrim($text, '-') === 'inf' && abs($right) === PHP_FLOAT_MAX)) {
                    $wrong[implode(' ', array_map(shown(...), $one))] = [shown($right), $text];
                }
            }
        }
        same("{$name} as PHP has it", [[], '', 0, count($given)], [array_slice($wrong, 0, 3), $errors, $status, count($output)]);
    }
}

// Whole powers that a float can hold are exact.
$source = $expected = '';
for ($i = 0; $i < 200; $i++) {
    do {
        [$x, $y] = [mt_rand(-200, 200) / 2 ** mt_rand(0, 3), mt_rand(-9, 60)];
        $exact = $y >= 0 ? $x ** $y : 0;
        // Less than 2^53 with all places after the point.
        $places = 3 * abs($y);
    } while ($y < 0 ? !in_array(abs($x), [1, 2, 4, 8, 0.5, 0.25], true) : abs($x * 8) ** $y >= 2 ** 53);
    $source .= 'print((' . shown((float) $x) . ").pow({$y}))\n";
    $expected .= shown((float) $x ** (float) $y) . "\n";
}
same('exact powers', [$expected, '', 0], program($source));

// Texts with a number of digits. From 8.4.28 on PHP rounds some numbers with more than 15 digits in another way.
file_put_contents("{$directory}/format", (new Compiler("for line in program.input().split(\"\\n\") {\nlet p = line.split(\" \")\nprint((p[0].toFloat() ?? 0).format(p[1].toInt() ?? 0))\n}", 'test.pep'))->compile());
chmod("{$directory}/format", 0o700);
for ($round = 0; $round < $rounds * 2; $round++) {
    $given = [];
    while (count($given) < 10_000) {
        $digits = mt_rand(0, 4) ? mt_rand(0, 6) : mt_rand(0, 100);
        $middle = (mt_rand(0, 100_000) * 2 + 1) / 2 / 10 ** min($digits, 22);
        $value = (float) match (mt_rand(0, 6)) {
            0 => some_float(),
            1 => mt_rand(-1_000_000, 1_000_000) / 1000,
            // What people take for the middle between two, and the floats beside it.
            2 => -$middle,
            3 => near($middle, 2),
            4 => mt_rand(0, 1 << 30) * mt_rand(0, 1 << 25) / 2 ** mt_rand(0, 20),
            5 => mt_rand(-99999, 99999) / 10 ** mt_rand(0, 30),
            6 => fraction(),
        };
        // Before that PHP added one to the last digit of numbers that have no half any more: from 2^52 on, where Pep does not.
        if (is_finite($value) && abs($value) * 10.0 ** $digits < (PHP_VERSION_ID < 80428 ? 2 ** 52 : 1e15)) {
            $given[] = [$value, $digits];
        }
    }
    file_put_contents("{$directory}/given", implode("\n", array_map(static fn(array $one): string => shown($one[0]) . " {$one[1]}", $given)));
    [$output, $errors, $status] = execute(['sh', '-c', "timeout 60 {$directory}/format < {$directory}/given"]);
    $output = explode("\n", rtrim($output, "\n"));
    $wrong = [];
    foreach ($given as $index => [$value, $digits]) {
        $right = number_format($value, $digits, '.', '');
        if (($output[$index] ?? null) !== $right) {
            $wrong[shown($value) . " {$digits}"] = [$right, $output[$index] ?? null];
        }
    }
    same('format as number_format', [[], '', 0], [array_slice($wrong, 0, 3), $errors, $status]);
}
