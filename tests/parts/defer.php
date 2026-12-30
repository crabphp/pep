<?php

declare(strict_types=1);

// `defer`: what runs when a block is left, in every way there is, also in a test that fails.

require __DIR__ . '/../support.php';

$errors = "error Bad { t: string, l: list<string> }\nerror Plain\nfn plain() fails Plain { fail Plain }\nfn bad(t: string): string fails Bad { fail Bad { t, l: [t] } }\n";

// Every way out, in every memory mode.
foreach ([
    'the end, in the opposite order' => ["fn f() { defer { print(1) }\ndefer { print(2) }\nprint(3) }\nf()", "3\n2\n1\n"],
    'return, and one that was not reached' => ["fn f(n: int): int { defer { print(1) }\nif n == 0 { return 7 }\ndefer { print(2) }\nn }\nprint(f(0))\nprint(f(5))", "1\n7\n2\n1\n5\n"],
    'a number that goes out does not change' => ["fn f(n: int): int { let mut a = n\ndefer { a = 9\nprint(a) }\nif n == 0 { return a }\na += 1\na }\nprint(f(0))\nprint(f(1))", "9\n0\n9\n2\n"],
    'nor does a text' => ["fn f(n: int): string { let mut a = \"a{n}\"\ndefer { a += \"!\"\nprint(a) }\nif n == 0 { return a }\na += \"b\"\na }\nprint(f(0))\nprint(f(1))\nlet mut s = f(1)\ns = f(0)\nprint(s)", "a0!\na0\na1b!\na1b\na1b!\na0!\na0\n"],
    'nor a list in a struct' => ["struct S { l: list<string> }\nfn f(): S { let mut l = [\"a\" + \"1\"]\ndefer { l.push(\"b\")\nl[0] = \"c\"\nprint(l.join(\"\")) }\nS { l } }\nlet mut s = f()\ns.l.push(\"d\")\nprint(s.l.join(\"\"))", "cb\na1d\n"],
    'fail, with what is in the error' => ["fn f(n: int): int fails Bad, Plain { let mut t = \"t{n}\"\ndefer { t = t + \"-\"\nprint(t) }\nif n == 0 { fail Bad { t, l: [t, t] } }\nif n == 1 { fail Plain }\nn }\nfor i in 0..3 { print(f(i) catch { Bad { t, l } -> t.len + l.len * 10, Plain -> -1 }) }", "t0-\n22\nt1-\n-1\nt2-\n2\n"],
    'a failure that is passed on' => ["fn f(n: int): string fails Bad, Plain { let mut t = \"t{n}\"\ndefer { t = \"gone\"\nprint(\"one\") }\nif n == 0 { plain()? }\nlet u = bad(t) catch { Bad { t: other } -> if n == 1 { other + t } else { bad(other)? } }\ndefer { print(u)\nplain() catch { _ -> {} } }\nu }\nfor i in 0..3 { print(f(i) catch { Bad { t } -> \"bad {t}\", Plain -> \"plain\" }) }", "one\nplain\nt1t1\none\nt1t1\none\nbad t2\n"],
    'break and continue' => ["for i in 0..5 { let mut w = \"w{i}\"\ndefer { print(w)\nw = \"\" }\nif i == 1 { continue }\nif i == 3 { break }\nw += \"+\" }\nlet mut n = 0\nwhile n < 2 { n += 1\ndefer { print(n) } }", "w0+\nw1\nw2+\nw3\n1\n2\n"],
    'out of several blocks at once' => ["fn f(): string { let l = [\"a\", \"b\"]\ndefer { print(\"f\") }\nfor x in l { defer { print(\"for {x}\") }\nif x == \"b\" { defer { print(\"if\") }\nlet mut y = x + \"y\"\nreturn y } }\n\"\" }\nprint(f())", "for a\nif\nfor b\nf\nby\n"],
    'a block that gives a value' => ["let mut t = \"t\" + \"1\"\nlet u = if t.len == 2 { let mut x = t\ndefer { x += \"-\"\nt = x }\nx } else { \"\" }\nprint(u + t)\nlet m = match t { \"t1-\" -> { defer { print(\"arm\") }\nt.len }, _ -> 0 }\nprint(m)\nlet o: string? = none\nprint(o ?? { defer { print(\"or\") }\nt })", "t1t1-\narm\n3\nor\nt1-\n"],
    'the script' => ["let mut l = [\"a\" + \"1\"]\ndefer { print(l.join(\",\")) }\nif l.len == 1 { defer { l.push(\"b\") }\nprint(\"if\") }\nprint(\"end\")", "if\nend\na1,b\n"],
    'a function without a name' => ["let mut t = \"t\" + \"1\"\nlet f = fn(x: string): string { defer { print(x + t) }\nif x == \"a\" { return x }\n\"no\" }\nprint(f(\"a\") + f(\"b\"))\ndefer { print([1, 2].map(fn(n) { if n == 1 { t } else { \"{n}\" } }).join(\"\")) }\nt = \"u\"", "at1\nbt1\nano\nu2\n"],
    'names that come again after it' => ["fn f(n: int): int { defer { let t = \"in\"\nprint(t) }\nlet t = n\nif n == 1 { return t }\nt + n }\nprint(f(1) + f(2))", "in\nin\n5\n"],
    'loops in it' => ["fn f(): int { for i in 0..3 { defer { for j in 0..5 { if j == 1 { continue }\nif j == 3 { break }\nprint(i * 10 + j) } }\nif i == 1 { return i } }\n9 }\nprint(f())", "0\n2\n10\n12\n1\n"],
    'any type' => ["fn f<T>(x: T, y: T): T { let mut z = x\ndefer { z = y }\nif x == y { return z }\nz }\nprint(f(1, 2))\nprint(f([\"a\"], [\"b\"])[0])", "1\na\n"],
    'a constant' => ["const last = \"bye\"\ndefer { print(last) }\nprint(1)", "1\nbye\n"],
    'a loop with a lot of memory' => ["let mut n = 0\nfor i in 0..20000 { let mut t = \"t{i}\"\ndefer { n += t.len }\nif i % 2 == 0 { continue }\nt += \"-\" }\nprint(n)", "118890\n"],
] as $name => [$source, $expected]) {
    modes("defer: {$name}", $errors . $source, $expected);
}

// The program is stopped.
$defer = "defer { print(\"never\") }\n";
foreach ([
    'a mistake' => ["fn f(n: int): int { {$defer}1 / n }\nprint(f(0))", ['', "test.pep:2:3  Division by zero.\n", 1]],
    'a place that is not there' => ["{$defer}print([1][1])", ['', "test.pep:2:10  There is no place 1 in this list, whose `len` is 1.\n", 1]],
    'program.exit' => ["fn f() { {$defer}program.exit(3) }\nf()", ['', '', 3]],
    'program.exit in one' => ["defer { print(1) }\ndefer { program.exit(4) }\nprint(2)", ["2\n", '', 4]],
    'a failure that nothing handles' => ["error E\nfn f() fails E { defer { print(\"f\") }\nfail E }\n{$defer}f()?", ["f\n", "test.pep:5:4  E\n", 1]],
] as $name => [$source, $expected]) {
    same("defer: stopped by {$name}", $expected, program($source));
}

// Tests.
$folder = files(['a.pep' => <<<'PEP'
    error Bad { n: int }
    fn bad(): int fails Bad { fail Bad { n: 5 } }
    fn good(): int fails Bad { if 1 == 2 { fail Bad { n: 1 } }
    7 }
    fn wrong() { defer { print("never") }
    assert 1 == 2 }
    test "passes" { defer { print("1") } }
    test "returns" { defer { print("2") }
    if 1 == 1 { return }
    print("never") }
    test "fails" {
        let mut l = ["a"]
        defer { print("outer {l.len}") }
        for i in 0..3 {
            let mut t = "t{i}"
            defer { l.push(t)
            t = "gone" }
            assert i < 2
        }
        defer { print("never") }
    }
    test "in one" {
        defer { print("first") }
        defer { assert 1 == 3
        print("never") }
        assert bad() fails
    }
    test "asserts that fail" { defer { print("3") }
    assert good() fails Bad }
    test "a failure" { defer { print("4") }
    print(bad()?) }
    test "a mistake in one" { defer { print("never") }
    defer { print([1][5]) }
    assert "a" == "b" }
    test "in a function" { defer { print("never") }
    wrong() }
    test "more than once" { defer { print("5") }
    for i in 0..2 { defer { print("i{i}") }
    assert [i] == [0] }
    assert 1 == 1 }
    PEP]);
[$output, $said, $status] = execute([(string) realpath(__DIR__ . '/../../bin/pep'), 'test', "{$folder}/a.pep"]);
same('defer: tests', [
    "1\nok      passes\n2\nok      returns\nouter 4\nFAILED  fails\nfirst\nFAILED  in one\n3\nFAILED  asserts that fail\n4\nFAILED  a failure\nFAILED  a mistake in one\nFAILED  in a function\ni0\ni1\n5\nFAILED  more than once\n2 of 9 tests passed\n",
    ['This is not so: 2 < 2', 'This is not so: 1 == 3', 'This did not fail, and gave 7', 'Bad { n: 5 }', 'This is not so: "a" == "b"', 'There is no place 5 in this list, whose `len` is 1.', 'This is not so: 1 == 2', 'This is not so: [1] == [0]'],
    1,
], [$output, preg_match_all('/^\S+a\.pep:\d+:\d+  (.*)$/m', $said, $found) > 0 ? $found[1] : $said, $status]);

// It costs nothing where it is not used.
same('defer: the size of the smallest program', Pep\Target::chosen() === Pep\Target::Arm64 ? 925 : 830, strlen((string) (new Pep\Compiler((string) file_get_contents(__DIR__ . '/../../examples/hello.pep'), 'examples/hello.pep'))->compile()));
