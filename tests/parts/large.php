<?php

declare(strict_types=1);

// Much more of everything than anyone writes by hand, as a program that writes programs may. Each works
// or is refused with a message, and none ends the compiler.

use Pep\Compiler;

require __DIR__ . '/../support.php';

$count = 700;
$last = $count - 1;
$each = static fn(\Closure $one, string $between = ', '): string => implode($between, array_map($one, range(0, $last)));
$sum = intdiv($count * $last, 2);

$fields = $each(static fn(int $i): string => "f{$i}: int = {$i}", "\n");
$texts = $each(static fn(int $i): string => "f{$i}: string", "\n");
$variants = $each(static fn(int $i): string => "V{$i}");
$withData = $each(static fn(int $i): string => "V{$i} { a: string, b: int }");
$given = $each(static fn(int $i): string => "f{$i}: \"{$i}\"");
foreach ([
    // An `else if` for each field was too deep for the parser from 195 fields on.
    'fields from JSON' => [
        "struct S {\n{$fields}\n}\nlet s: S = json.read(\"\\{\\\"f{$last}\\\":5,\\\"x\\\":[1],\\\"f0\\\":7\\}\")?\nprint(\"{s.f0} {s.f1} {s.f{$last}}\")\n"
            . 'print(json.write(s) == json.write(S { f0: 7, f' . $last . ": 5 }))\nlet w: S = json.read(\"\\{\\\"f{$last}\\\":true\\}\") catch { json.Invalid { field } -> S { f1: field.len } }\nprint(w.f1)",
        "7 1 5\ntrue\n" . strlen("f{$last}") . "\n",
    ],
    'fields written, copied and compared' => ["struct S {\n{$texts}\n}\nlet s = S { {$given} }\nlet mut all = [s]\nall.push(s)\nall[0].f3 = \"x\"\nprint(all[0].f3 + all[1].f3)\nprint(all[1] == s)\nassert all[1] == s\nprint(all[0] == s)", "x3\ntrue\nfalse\n"],
    'variants' => ["enum E { {$variants} }\nlet e: E = json.read(json.write(E.V{$last}))?\nprint(e)\nprint(match e { " . $each(static fn(int $i): string => "V{$i} -> {$i}") . ' })', "V{$last}\n{$last}\n"],
    'variants with data' => [
        "enum E { {$withData} }\nlet mut all = [E.V{$last} { a: \"x\", b: 3 }]\nall.push(all[0])\nassert all[0] == all[1]\nprint(match all[1] { " . $each(static fn(int $i): string => "V{$i} { a, b } -> \"{a}{b} {$i}\"") . ' })',
        "x3 {$last}\n",
    ],
    'errors' => [
        $each(static fn(int $i): string => "error E{$i} { a: string }", "\n") . "\nfn f(n: int): int fails " . $each(static fn(int $i): string => "E{$i}") . " {\nif n == 1 { fail E{$last} { a: \"x\" } }\nn }\n"
            . 'print(f(1) catch { ' . $each(static fn(int $i): string => "E{$i} { a } -> {$i}") . ' })',
        "{$last}\n",
    ],
    'arms' => ["fn f(n: int): int { match n { " . $each(static fn(int $i): string => "{$i} -> {$i} + 1") . ", _ -> 0 } }\nprint(f({$last}))\nprint(match \"t9\" { " . $each(static fn(int $i): string => "\"t{$i}\" -> {$i}") . ', _ -> 0 })', "{$count}\n9\n"],
    'patterns' => ["print(match 9 { " . $each(static fn(int $i): string => (string) $i, ' | ') . " -> 1, _ -> 0 })\nprint(match [1] { [" . $each(static fn(int $i): string => "a{$i}") . '] -> a0, _ -> 5 })', "1\n5\n"],
    'variables' => [$each(static fn(int $i): string => "let a{$i} = \"{$i}\".trim().len\nlet mut b{$i} = [a{$i}]", "\n") . "\nprint(" . $each(static fn(int $i): string => "a{$i}", ' + ') . ")\nprint(b{$last}.len)", 10 + 90 * 2 + ($count - 100) * 3 . "\n1\n"],
    'operators' => [
        "let x = 1\nlet t = \"a\"\nlet y = true\nprint(" . $each(static fn(): string => 'x', ' + ') . ")\nprint((" . $each(static fn(): string => 't', ' + ') . ").len)\nprint(" . $each(static fn(): string => 'y', ' && ') . ')',
        "{$count}\n{$count}\ntrue\n",
    ],
    'values in a text' => ["let x = 7\nprint(\"" . $each(static fn(): string => '{x} ', '') . '".len)', 2 * $count . "\n"],
    'calls one after the other' => ["print(\" a \"" . str_repeat('.trim()', $count) . ')', "a\n"],
    'functions' => [$each(static fn(int $i): string => "fn f{$i}(n: int): int { n + {$i} }", "\n") . "\nprint(" . $each(static fn(int $i): string => "f{$i}(0)", ' + ') . ')', "{$sum}\n"],
    'structs inside each other' => ["struct S0 { a: int = 1 }\n" . implode("\n", array_map(static fn(int $i): string => "struct S{$i} { a: S" . $i - 1 . ' = S' . $i - 1 . ' { } }', range(1, 200))) . "\nlet mut all = [S200 { }]\nall.push(all[0])\nprint(all.len)", "2\n"],
    'a long name' => ['struct ' . str_repeat('A', 100_000) . " { a: list<string> }\nlet mut all = [" . str_repeat('A', 100_000) . " { a: [\"x\"] }]\nprint(json.write(all))", "[{\"a\":[\"x\"]}]\n"],
    'types inside each other' => ['let a: ' . str_repeat('list<', 150) . 'int' . str_repeat('>', 150) . " = []\nlet mut b = a\nb.push([])\nprint(b.len)", "1\n"],
] as $name => [$source, $expected]) {
    same("many {$name}", [$expected, '', 0], program($source));
}

$many = implode(', ', range(1, 5000));
same('a long list and map', ["12502500\n5000 4321\n", '', 0], program("let l = [{$many}]\nprint(l.sum())\nlet m = [" . implode(', ', array_map(static fn(int $i): string => "\"k{$i}\": {$i}", range(1, 5000))) . "]\nprint(\"{m.len} {m[\"k4321\"] ?? 0}\")"));

// A function with more values than the reserve of the stack has to look whether they fit, also when it calls nothing.
$values = static fn(int $many): string => implode("\n", array_map(static fn(int $i): string => "let a{$i} = x + {$i}", range(1, $many)));
$all = static fn(int $many): string => implode(' + ', array_map(static fn(int $i): string => "a{$i}", range(1, $many)));
same('a large function far down', ['', "test.pep:1:4  Too many calls inside each other.\n", 1], program(
    "fn large(x: int): int {\n{$values(12000)}\n{$all(12000)} }\nfn go(x: int): int {\n{$values(1500)}\nlet r = large(x) + go(x + 1)\nr + {$all(1500)} }\nprint(go(1))",
));

// What is refused.
foreach ([
    'fields' => ["struct S {\n" . implode("\n", array_map(static fn(int $i): string => "f{$i}: int", range(0, 5000))) . "\n}", '1:8 `S` has more than 5000 fields. Put them into several structs, or use a map.'],
    'variants' => ["let a = 1\nenum E {\n" . implode("\n", array_map(static fn(int $i): string => "V{$i}", range(0, 5000))) . "\n}", '2:6 `E` has more than 5000 variants. Use a `string` or an `int`.'],
    'parameters' => ['fn f(' . $each(static fn(int $i): string => "a{$i}: int") . ') { }', '1:4 A function takes at most 100 parameters.'],
    'blocks inside each other' => [str_repeat("if true {\n", 300) . str_repeat("}\n", 300), '101:1 This is nested too deeply. Split it up.'],
    'types inside each other' => ['let a: ' . str_repeat('list<', 300) . 'int' . str_repeat('>', 300) . ' = []', '1:1013 This is nested too deeply. Split it up.'],
    'texts inside each other' => ['print(' . str_repeat('"{(', 300) . '1' . str_repeat(')}"', 300) . ')', '1:306 This is nested too deeply. Split it up.'],
    // In quotes a `?` is no place for a value, however long the text in them is.
    'a long text in a statement' => ["let a: int = mysql.one(\"select '" . str_repeat("''?x", 50_000) . "', ?, ?\", 1) catch { _ -> 1 }", '1:14 This statement has 2 `?`, and gets 1 value.'],
] as $name => [$source, $expected]) {
    $problem = (new Compiler($source, 'test.pep'))->check()[0] ?? null;
    same("too many {$name}", $expected, "{$problem?->position->line}:{$problem?->position->column} {$problem?->getMessage()}");
}
