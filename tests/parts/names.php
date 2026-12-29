<?php

declare(strict_types=1);

// The compiler makes functions for each type of a program, with names of their own. No name in a program
// can be the same as one of those, however much it looks like one.

use Pep\Compiler;

require __DIR__ . '/../support.php';

same('a struct called like a list', ["a1\nq0\nq1\nq2\n5\n", '', 0], program(<<<'PEP'
    struct S { t: string }
    struct S_list { n: int }
    let mut a = [S { t: "a" + "1" }]
    let mut c = S_list { n: 1 }
    c.n = 5
    for i in 0..3 { a.push(S { t: "q{i}" }) }
    let b = a
    a.push(S { t: "z" })
    for s in b { print(s.t) }
    print(c.n)
    PEP));

// Every way to put a type into another, twice, next to a struct or an enum whose name is that way in words.
$ways = [
    'list' => [
        static fn(string $type): string => "list<{$type}>",
        static fn(string $value): string => "[{$value}, {$value}]",
        static fn(string $show): string => "let mut out = \"[\"\nfor x in v { out += {$show}(x) }\nout + \"]\"",
        static fn(string $shown): string => "[{$shown}{$shown}]",
    ],
    'maybe' => [
        static fn(string $type): string => "{$type}?",
        static fn(string $value): string => $value,
        static fn(string $show): string => "if let x = v { \"?\" + {$show}(x) } else { \"none\" }",
        static fn(string $shown): string => "?{$shown}",
    ],
    'map_int' => [
        static fn(string $type): string => "map<int, {$type}>",
        static fn(string $value): string => "[7: {$value}]",
        static fn(string $show): string => "let mut out = \"\"\nfor k, x in v { out += \"{k}:\" + {$show}(x) }\nout",
        static fn(string $shown): string => "7:{$shown}",
    ],
    'map_string' => [
        static fn(string $type): string => "map<string, {$type}>",
        static fn(string $value): string => "[\"k\" + \"{(1)}\": {$value}]",
        static fn(string $show): string => "let mut out = \"\"\nfor k, x in v { out += k + \":\" + {$show}(x) }\nout",
        static fn(string $shown): string => "k1:{$shown}",
    ],
];
// What is declared, a value of it, how to show one, what that shows, and whether it can be JSON.
$bases = [
    'struct' => [static fn(string $n): string => "struct {$n} { t: string, l: list<string> = [\"d\" + \"{$n}\"] }", static fn(string $n): string => "{$n} { t: \"{$n}\" + \"{(1)}\" }", 'v.t + v.l.join(",")', static fn(string $n): string => "{$n}1d{$n}", true],
    'enum' => [static fn(string $n): string => "enum {$n} { None, Some { n: int, t: string } }", static fn(string $n): string => "{$n}.Some { n: 3, t: \"{$n}\" + \"{(1)}\" }", 'match v { None -> "-", Some { n, t } -> t + "{n}" }', static fn(string $n): string => "{$n}13", false],
    'plain enum' => [static fn(string $n): string => "enum {$n} { None = \"@free_{$n}\", Some = \"@{$n} CHECKING // \\\" \" }", static fn(string $n): string => "{$n}.Some", '"{v}"', static fn(string $n): string => "@{$n} CHECKING // \" ", true],
];
foreach ($bases as $kind => [$declare, $value, $show, $shown, $isJson]) {
    foreach ($bases as $other => [$declareOther, $valueOther, $showOther, $shownOther, $isJsonToo]) {
        if ($kind === $other && $kind !== 'struct' || $kind === 'enum' && $other === 'struct' || $kind === 'plain enum' && $other === 'enum') {
            // Every kind is on both sides once without these.
            continue;
        }
        $source = $declare('S') . "\nfn show_S(v: S): string { {$show} }\n";
        $types = ['S' => ['S', $value('S'), $shown('S')]];
        $script = $expected = '';
        for ($round = 0; $round < 2; $round++) {
            foreach ($types as $name => [$type, $made, $text]) {
                foreach ($ways as $way => [$ofType, $ofValue, $ofShow, $ofText]) {
                    $new = "{$name}_{$way}";
                    if (isset($types[$new]) || ($way === 'maybe' && str_ends_with($name, 'maybe'))) {
                        continue;
                    }
                    $real = $ofType($type);
                    $types[$new] = [$real, $ofValue($made), $ofText($text)];
                    $source .= $declareOther($new) . "\nfn show_{$new}(v: {$real}): string { " . $ofShow("show_{$name}") . " }\nfn look_{$new}(v: {$new}): string { {$showOther} }\n"
                        // Each of them leaves a function, is stored, copied, freed and taken out of a list.
                        . "fn make_{$new}(): {$real} { let mut v: {$real} = {$types[$new][1]}\n v }\nfn like_{$new}(): {$new} { let mut v = {$valueOther($new)}\n v }\n"
                        . "struct Both_{$new} { a: {$real}, b: {$new} }\n"
                        . "fn try_{$new}() {\nlet mut a = make_{$new}()\nlet mut b = like_{$new}()\nlet c = a\nlet d = b\na = make_{$new}()\nb = like_{$new}()\n"
                        . "let mut all = [Both_{$new} { a: a, b: b }]\nall.push(Both_{$new} { a: c, b: d })\nlet mut maps = [\"x\": b]\n"
                        . "if let last = all.pop() { print(show_{$new}(last.a) + \" \" + look_{$new}(last.b)) }\nif let gone = maps.remove(\"x\") { print(look_{$new}(gone)) }\n"
                        . ($isJson && $isJsonToo ? "let r: Both_{$new} = json.read(json.write(all[0])) catch { _ -> return }\nprint(show_{$new}(r.a) + \" \" + look_{$new}(r.b))\n" : '')
                        . "}\n";
                    $script .= "try_{$new}()\n";
                    $line = "{$types[$new][2]} {$shownOther($new)}\n";
                    $expected .= "{$line}{$shownOther($new)}\n" . ($isJson && $isJsonToo ? $line : '');
                }
            }
        }
        modes("{$other}s called like types of a {$kind}", $source . $script, $expected);
    }
}

// The same in two files, which may both have such names.
$like = static fn(string $t): string => "pub struct S { t: string = \"{$t}\" + \"{(1)}\" }\npub struct S_list { n: int }\npub enum S_maybe { A, B { t: string } }\npub fn text(l: list<S>, one: S?, m: S_maybe): string { let mut out = \"{l.len}\"\n for s in l { out += s.t }\n out + (one ?? S { t: \"no\" }).t + match m { A -> \"A\", B { t } -> t } }\n";
$use = static fn(string $of): string => "let mut {$of}l = [{$of}.S { }]\nlet mut {$of}n = {$of}.S_list { n: 1 }\nlet mut {$of}m = {$of}.S_maybe.B { t: \"b\" + \"{(2)}\" }\nlet mut {$of}o: {$of}.S? = {$of}.S { t: \"o\" + \"{(3)}\" }\n"
    . "for i in 0..2 { {$of}l.push({$of}l[i])\n {$of}n.n += {$of}l.len }\nlet {$of}c = {$of}l\n{$of}l = []\nprint({$of}.text({$of}c, {$of}o, {$of}m) + {$of}.text({$of}l, none, {$of}.S_maybe.A) + \"{{$of}n.n}\")\n";
modes('names in several files', "use \"one\"\nuse \"two\"\n" . $use('one') . $use('two'), "3x1x1x1o3b20noA6\n3y1y1y1o3b20noA6\n", file: files(['one.pep' => $like('x'), 'two.pep' => $like('y')]) . '/main.pep');

// A default that JSON leaves out has a function too, named after the struct and the field.
modes('fields called like a struct and a field', <<<'PEP'
    struct S { a__b: string = "one" + "{(1)}", _x: string = "five", z: int }
    struct S__a { b: string = "two" + "{(2)}", z: int }
    struct S_ { x: string = "six", z: int }
    let s: S = json.read("\{\"z\":1}")?
    let r: S__a = json.read("\{\"z\":1}")?
    let q: S_ = json.read("\{\"z\":1}")?
    print(s.a__b + r.b + s._x + q.x)
    PEP, "one1two2fivesix\n");

// A variable called like a part of the library is what its name means from there on, and only as far as it can be seen.
modes('variables called like the library', <<<'PEP'
    struct Thing { read: int = 1, write: int = 2, pi: float = 2.5, e: int = 3, max: int = 4, min: int = 5, now: string = "now", args: list<int> = [6], token: int = 7 }
    error Wrong { crypto: Thing }
    fn both(time: Thing, http: list<int>): string { "{time.now} {http.len} {file.exists("/nothing/there")} {int.max > 9} {math.pi > 3.0}" }
    fn library(at: int): bool { time.now() > at && json.write(at) == "5" && program.args().len == 0 }
    fn wrong(): int fails Wrong { fail Wrong { crypto: Thing { } } }
    let early = time.now() > 0 && math.pi > 3.0 && int.max > 9
    let file = Thing { }
    print("{early} {file.read} {-file.read}")
    print(file.write
        .toString())
    let mut math = Thing { }
    math.pi = -math.pi
    math.pi += 1
    print("{math.pi} {math.e} {-math.e}")
    let int = Thing { }
    print([int.max, int.min, -int.max].sum())
    print(both(Thing { now: "then" }, [1]))
    print(library(5))
    for program in [Thing { }] { print(program.args[0]) }
    for mysql, crypto in [Thing { }] { print(mysql + crypto.token) }
    for time in 1..2 { print(time.toString()) }
    print(program.args().len)
    if let json = [Thing { }].first() { print(json.read) } else { print(json.write(1)) }
    print(json.write("x"))
    print(match [Thing { }] { [crypto] -> crypto.token, _ -> crypto.token().len })
    print(wrong() catch { Wrong { crypto } -> crypto.token })
    print(crypto.token().len)
    if early {
        let mut http = [Thing { }]
        http.push(http[0])
        print(http.len)
    }
    print(http.text("a").body)
    let time = time.milliseconds()
    print(time.min(0))
    let program = "a"
    print(program.upper())
    PEP, "true 1 -1\n2\n-1.5 3 -3\n5\nthen 1 false true true\ntrue\n6\n7\n1\n0\n1\n\"x\"\n7\n7\n43\n2\na\n0\nA\n");

// The same for functions: in a variable, in a field, as a parameter, and for what one without a name gets.
modes('functions called like the library', <<<'PEP'
    struct Tools { read: fn(string): string, now: fn(): int, e: int = 3 }
    fn use(time: fn(int): int, file: Tools): string { "{time(1)} {file.read("a")} {file.now()} {math.e > 2.0}" }
    let tools = Tools { read: fn(file) { file.upper() }, now: fn() { 7 } }
    print(use(fn(time) { time.max(5) }, tools))
    print([tools].map(fn(file) { file.read("b") + file.now().toString() }).join(""))
    print([tools].map(fn(math) { math.e }).sum())
    print(time.now() > 7 && math.pi > 3.0)
    let time = time.text
    print(time(0))
    PEP, "5 A 7 true\nB7\n3\ntrue\n1970-01-01 00:00:00\n");

// Whoever means the library below such a variable has to hear why it is not there.
foreach ([
    "let file = file.read(\"/x\") catch { _ -> \"\" }\nfile.write(\"/y\", file)?" => '2:1 `file` is your variable here, so `file.write` is not that of Pep. Give the variable another name. Write: let other = ...',
    "let file = \"a\"\nprint(file.read(\"/y\") catch { _ -> \"\" })" => '2:7 `file` is your variable here, so `file.read` is not that of Pep. Give the variable another name. Write: let other = ...',
    "let math = 1\nprint(math.pi)" => '2:7 `math` is your variable here, so `math.pi` is not that of Pep. Give the variable another name. Write: let other = ...',
    "let time: int? = none\nprint(time.now())" => '2:7 `time` is your variable here, so `time.now` is not that of Pep. Give the variable another name. Write: let other = ...',
    "fn f(http: int) { print(http.text(\"a\").status) }" => '1:25 `http` is your variable here, so `http.text` is not that of Pep. Give the variable another name. Write: let other = ...',
    "struct T { a: int }\nlet json = T { a: 1 }\nprint(json.write(json))" => '3:7 `json` is your variable here, so `json.write` is not that of Pep. Give the variable another name. Write: let other = ...',
    "struct T { a: int }\nlet json = T { a: 1 }\nprint(json.b)" => '3:12 `T` has no field `b`. It has `a`.',
    // One without a name sees the variables around it.
    "let file = \"a\"\nlet f = fn(p: string): string { file.read(p) catch { _ -> \"\" } }" => '2:33 `file` is your variable here, so `file.read` is not that of Pep. Give the variable another name. Write: let other = ...',
    "let file = 1\nfn f(): int { file.read }" => '2:15 `f` gives back an `int`, not a `fn(string): string fails file.Problem`.',
] as $source => $expected) {
    $problem = (new Compiler($source, 'test.pep'))->check()[0] ?? null;
    same("refuse {$source}", $expected, "{$problem?->position->line}:{$problem?->position->column} {$problem?->getMessage()}" . ($problem?->write === null ? '' : " Write: {$problem->write}"));
}
