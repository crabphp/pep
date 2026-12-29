<?php

declare(strict_types=1);

// Parameters with a default, which a call may leave out from the end, and fields with one.

use Pep\Compiler;

require __DIR__ . '/../support.php';

modes('defaults of parameters', <<<'PEP'
    struct Field { name: string, problem: string }
    struct Options { limit: int = 10, tags: list<string> = ["a"] }
    enum E { A { x: int }, B }
    error Bad { n: int }
    const base = 7
    fn next(n: int): int { n + 1 }
    fn may(n: int): int fails Bad {
        if n > 5 { fail Bad { n } }
        n
    }
    fn problem(status: int, message: string = "", fields: list<Field> = []): string { "{status} {message} {fields.len}" }
    // The names in the defaults are also those of variables where it is called.
    fn many(a: int, b: float = 1, c: int = next(base) * 2, d: Options = Options { limit: 3 }, e: string? = none,
        f: fn(int): int = fn(x) { x + 100 },
        g: int = match E.A { x: 5 } { A { x } -> x, B -> 0 },
        h: int = may(9) catch { Bad { n } -> n }): string {
        "{a} {b} {c} {d.limit} {d.tags.len} {e ?? "-"} {f(1)} {g} {h}"
    }
    fn deep(n: int, a: string = many(next(1), 2)): string { if n == 0 { a } else { deep(n - 1) } }
    let x = 1
    let n = 2
    print(problem(404))
    print(problem(422, "wrong"))
    print(problem(422, "wrong", [Field { name: "a", problem: "b" }]))
    print(many(1))
    print(many(x, 2.5, n))
    print("{x} {n}")
    print(deep(3))
    PEP, "404  0\n422 wrong 0\n422 wrong 1\n1 1.0 16 3 1 - 101 5 9\n1 2.5 2 3 1 - 101 5 9\n1 2\n2 2.0 16 3 1 - 101 5 9\n");

modes('a fresh value for each call', <<<'PEP'
    error Full { l: list<string> }
    fn grow(l: list<string> = ["a" + "{(1)}"], t: string = "x" + "{(2)}"): list<string> fails Full {
        let mut m = l
        m.push(t)
        if m.len > 3 { fail Full { l: m } }
        m
    }
    fn same(l: list<string> = ["a"]): list<string> { l }
    let mut l = grow()?
    l.push("y")
    let mut other = grow()?
    other.push("z")
    print(l.join(",") + " " + other.join(","))
    print((grow(l) catch { Full { l: all } -> all }).join(","))
    let mut out = same()
    for i in 0..3 {
        out = same(out + same())
        out.push("{i}")
    }
    print(out.join(""))
    PEP, "a1,x2,y a1,x2,z\na1,x2,y,x2\naa0a1a2\n");

modes('defaults of a function for any type', <<<'PEP'
    struct Box<T> { one: T, all: list<T> = [] }
    fn itself<T>(x: T): T { x }
    fn first<T>(l: list<T>, more: list<T> = [], or: T? = none, change: fn(T): T = itself): T? {
        if let x = (l + more).get(0) ?? or { change(x) } else { none }
    }
    fn count<T>(l: list<T>, more: Box<int> = Box { one: 2, all: [first([5]) ?? 0] }, show: fn(T): string = fn(x) { json.write(x) }): string {
        l.map(show).join(",") + "/{more.one + more.all.len}"
    }
    print(first([1, 2]) ?? 0)
    print(first([], ["a" + "b"]) ?? "nothing")
    print(first([], [], "c" + "d") ?? "nothing")
    print(first(["e"], [], none, fn(x) { x + "!" }) ?? "nothing")
    let missing: float? = first([])
    print(missing == none)
    print(count([1, 2]))
    print(count(["a"], Box { one: 100 }))
    PEP, "1\nab\ncd\ne!\ntrue\n1,2/3\n\"a\"/100\n");

modes('defaults of another file', "use \"app\"\nfn mark(): string { \"mine\" }\nprint(app.problem(404))\nprint(app.problem(422, \"wrong\"))\nprint(app.problem(422, \"wrong\", [app.Field { }]))\nprint([5].map(fn(x) { app.problem(x) })[0] + mark())\n", "404 [here] 1\n422 wrong 1\n422 wrong 1\n5 [here] 1mine\n", file: files(['app.pep' => <<<'PEP'
    pub struct Field { name: string = "none" }
    const word = "here"
    fn mark(): string { "[{word}]" }
    fn all(): list<Field> { [Field { name: mark() }] }
    pub fn problem(status: int, message: string = mark(), fields: list<Field> = all()): string { "{status} {message} {fields.len}" }
    PEP]) . '/main.pep');

// The names in a default are its own, wherever a field is left out.
modes('defaults of fields see nothing of the place', <<<'PEP'
    enum E { A { x: int }, B }
    struct S { n: int = match E.A { x: 5 } { A { x } -> x, B -> 0 }, t: string = if let n = ["a" + "b"].get(0) { n } else { "" } }
    struct Box<T> { one: T, n: int = match E.A { x: 6 } { A { x } -> x, B -> 0 }, s: S = S { } }
    enum Way { Out { n: int = match E.A { x: 7 } { A { x } -> x, B -> 0 } }, In }
    error Bad { n: int = match E.A { x: 8 } { A { x } -> x, B -> 0 } }
    fn bad(x: int): int fails Bad { if x == 1 { fail Bad }
        if x == 2 { fail Bad { } }
        x }
    let x = 1
    let n = 2
    let s = S { }
    print("{x} {n} {s.n} {s.t}")
    let b = Box { one: "a" + "{x}" }
    print("{x} {n} {b.one} {b.n} {b.s.n} {b.s.t}")
    let way = Way.Out
    match way { Out { n: m } -> print("{x} {n} {m}"), In -> {} }
    for i in 1..4 { print("{bad(i) catch { Bad { n: m } -> m }} {x} {n}") }
    let read: S = json.read("\{}")?
    let all: json.Read<Box<int>> = json.readAll('{"one": 3, "n": "a"}')?
    print("{read.n} {read.t} {all.value.n} {all.value.s.n} {x} {n}")
    PEP, "1 2 5 ab\n1 2 a1 6 5 ab\n1 2 7\n8 1 2\n8 1 2\n3 1 2\n5 ab 6 5 1 2\n");

// A mistake that only shows while running is told where the default stands.
same('a mistake in a default', ['', "test.pep:2:17  Division by zero.\n", 1], program("fn zero(): int { 0 }\nfn f(a: int = 5 / zero()): int { a }\nprint(f(1) - f())"));

// Not compiled as anything else than the same call with the values written out.
$written = static fn(string $call, string $first): string|array => (new Compiler("fn f(a: int, b: string{$first}): string { \"{a}{b}\" }\nprint(f(5{$call}))\n", 'test.pep'))->compile();
same('a default costs what the value costs', $written(', "x"', ''), $written('', ' = "x"'));

// The library's own functions have them too. One that is left out is what it would be written out. Only the column of the `?` is
// another one, which stands in the program.
$server = static fn(string $settings): string|array => (new Compiler("fn h(r: http.Request): http.Response { http.text(\"\") }\nhttp.serve(\"127.0.0.1:1\", h{$settings})?\n", 'test.pep'))->compile();
same('http.serve without settings', true, is_string($server('')) && strlen($server('')) === strlen($server(', http.Settings {}')));
$hash = static fn(string $cost): string|array => (new Compiler("print(crypto.hashPassword(\"a\"{$cost}))\n", 'test.pep'))->compile();
same('crypto.hashPassword without a cost', true, is_string($hash('')) && $hash('') === $hash(', 12'));
