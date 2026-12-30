<?php

declare(strict_types=1);

// Functions without a name that remember the variables around them, as copies.

use Pep\Compiler;

require __DIR__ . '/../support.php';

$start = <<<'PEP'
    error Bad { n: int }
    struct User { name: string, age: int, tags: list<string> = [] }
    struct Route { path: string, handle: fn(string): string }
    enum Shape { Empty, Named { name: string, sides: list<int> } }
    enum Size { Small, Large }
    fn double(x: int): int { x * 2 }
    fn times(by: int): fn(int): int { fn(x) { x * by } }
    fn joined(first: fn(string): string, second: fn(string): string): fn(string): string { fn(t) { second(first(t)) } }
    fn ends(end: string): fn(string): string { fn(t) { t + end } }

    PEP;
$l = "let l = [3, 1, 2]\n";

foreach ([
    'a number and a text' => ["let limit = 2\nlet mark = \"<\" + \"{limit}\"\n{$l}print(l.filter(fn(x) { x < limit }).len)\nprint(l.map(fn(x) { mark + \"{x + limit}\" }).join(\" \"))\nlet f = fn(x: int): int { x + limit }\nprint(f(1) + (fn(x: int): int { x - limit })(1))", "1\n<25 <23 <24\n2\n"],
    'as it was when the function was made' => ["let mut n = 1\nlet mut t = \"a\" + \"b\"\nlet mut all = [\"x\" + \"y\"]\nlet f = fn(): string { \"{n} {t} {all.join(\"-\")} {all.len}\" }\nn = 5\nt += \"c\"\nall.push(\"z\")\nall[0] = \"new\"\nprint(f())\nt = \"\"\nall = []\nprint(f())\nprint(\"{n}{t}{all.len}\")", "1 ab xy 1\n1 ab xy 1\n50\n"],
    'of every type' => ["let i = 1\nlet x = 2.5\nlet b = true\nlet t = \"t\" + \"!\"\nlet list = [\"a\" + \"b\"]\nlet m = [\"k\" + \"1\": [1, 2]]\nlet u = User { name: \"Dau\" + \"!\", age: 3, tags: [\"q\" + \"r\"] }\nlet e = Shape.Named { name: \"sq\" + \"uare\", sides: [4, 4] }\nlet s = Size.Large\nlet none1: string? = none\nlet some: string? = \"so\" + \"me\"\nlet n: int? = 7\nlet g = double\nlet h = times(10)\n"
        . "fn make(f: fn(): string): fn(): string { f }\nlet mut kept = make(fn() { \"{i} {x} {b} {t} {list[0]} {(m[\"k1\"] ?? []).len} {u.name}{u.tags[0]} {match e { Named { name, sides } -> name + \"{sides.len}\", _ -> \"\" }} {s} {none1 ?? \"-\"} {some ?? \"-\"} {n ?? 0} {g(4)} {h(4)}\" })\nprint(kept())\nlet other = kept\nkept = fn() { \"gone\" }\nprint(other() + kept())",
        "1 2.5 true t! ab 2 Dau!qr square2 Large - some 7 8 40\n1 2.5 true t! ab 2 Dau!qr square2 Large - some 7 8 40gone\n"],
    'given back, after what it remembers is gone' => ["fn counter(name: string): fn(int): string {\n let mut all: list<string> = []\n for i in 0..3 { all.push(name + \"{i}\") }\n let f = fn(at: int): string { all[at] }\n all.push(\"late\")\n f\n}\nlet a = counter(\"a\" + \"a\")\nlet b = counter(\"b\" + \"b\")\nprint(a(0) + b(2) + a(1))", "aa0bb2aa1\n"],
    'given back from every way out' => ["fn pick(n: int): (fn(int): string) fails Bad {\n let mut t = \"n{n}\"\n if n == 0 { return fn(x) { t + \"early{x}\" } }\n for i in 0..5 { if i == n { return fn(x) { t + \"{i}{x}\" } } }\n if n > 8 { fail Bad { n: n } }\n t += \"!\"\n fn(x) { t + \"{x}\" }\n}\nfor n in [0, 2, 7] { print(pick(n)?(5)) }\nprint(pick(9) catch { Bad { n } -> fn(x) { \"bad{n}{x}\" } }(1))", "n0early5\nn225\nn7!5\nbad91\n"],
    'each round of a loop' => ["let mut all: list<fn(): string> = []\nfor i in 0..3 { let t = \"t{i}\"\n all.push(fn() { t + \"{i}\" }) }\nfor k, v in [\"a\": 1, \"b\": 2] { all.push(fn() { \"{k}{v}\" }) }\nfor at, item in [\"x\" + \"x\", \"y\"] { all.push(fn() { \"{at}{item}\" }) }\nlet mut n = 0\nwhile n < 2 { n += 1\n all.push(fn() { \"w{n}\" }) }\nprint(all.map(fn(f) { f() }).join(\" \"))", "t00 t11 t22 a1 b2 0xx 1y w1 w2\n"],
    'a function in a function' => ["let a = \"a\" + \"1\"\nlet outer = fn(b: string): fn(string): fn(): string { fn(c) { fn() { a + b + c } } }\nlet middle = outer(\"b\" + \"2\")\nlet one = middle(\"c\" + \"3\")\nlet two = middle(\"c\" + \"4\")\nprint(one() + two())\nlet deep = fn(): int { let l = [1, 2, 3]\n let by = 2\n l.map(fn(x) { l.map(fn(y) { x * y * by }).sum() }).sum() }\nprint(deep())", "a1b2c3a1b2c4\n72\n"],
    'functions that remember functions' => ["let mut f = joined(ends(\"1\"), ends(\"2\"))\nf = joined(f, ends(\"3\"))\nf = joined(f, f)\nprint(f(\"x\"))\nlet mut g = fn(x: int): int { x }\nfor i in 1..5 { g = fn(x) { g(x) * 10 + i } }\nprint(g(0))", "x123123\n1234\n"],
    'in a map, a list and a field' => ["let by = 3\nlet mut m: map<string, fn(int): int> = [\"double\": double, \"by\": fn(x) { x * by }]\nm[\"add\"] = fn(x) { x + by }\nfor k, f in m { print(k + \"{f(5)}\") }\nlet gone = m.remove(\"by\") ?? double\nprint(gone(7))\nm.clear()\nprint(gone(8))\nlet mut routes: list<Route> = []\nfor name in [\"a\", \"b\"] { routes.push(Route { path: \"/\" + name, handle: fn(p) { p + \" is \" + name } }) }\nroutes += [Route { path: \"/c\", handle: ends(\"?\") }]\nroutes[0].handle = joined(routes[0].handle, routes[2].handle)\nfor r in routes { print(r.handle(r.path)) }\nlet last = routes.pop()\nif let r = last { print(r.handle(\"last\")) }", "double10\nby15\nadd8\n21\n24\n/a is a?\n/b is b\n/c?\nlast?\n"],
    'dropped without a call' => ["for i in 0..100 { let t = [\"t{i}\"]\n let mut f = fn(): int { t.len }\n if i % 2 == 0 { f = fn() { t.len + i } }\n let mut all = [f, f]\n all[0] = fn() { all.len } }\nprint(\"done\")", "done\n"],
    'a parameter that is a function' => ["fn auth(next: fn(string): string, token: string): fn(string): string { fn(t) { if t == \"\" { \"no \" + token } else { next(t) } } }\nlet h = auth(auth(ends(\".\"), \"in\"), \"out\" + \"!\")\nprint(h(\"\") + h(\"x\"))", "no out!x.\n"],
    'with failures' => ["let most = 3\nlet risky = fn(x: int): int fails Bad { if x > most { fail Bad { n: x - most } }\n x }\nprint(risky(2)?)\nprint(risky(9) catch { Bad { n } -> n * 100 })\nfn tried(f: fn(int): int fails Bad): fn(int): int { fn(x) { f(x) catch { Bad { n } -> 0 - n } } }\nprint(tried(risky)(5))\nprint(tried(double)(5))\nprint(tried(times(3))(5))", "2\n600\n-2\n10\n15\n"],
    'made on the way into something that a failure leaves' => ["fn put(m: map<int, list<fn(): string>>, t: string, isBad: bool): int fails Bad {\n let mut all = m\n let mark = t + \"!\"\n (all[1] ?? if isBad { fail Bad { n: 4 } } else { [] }).push(fn() { mark + t })\n (all[2] ?? if isBad { fail Bad { n: 5 } } else { [fn() { mark }] }).push(fn() { t })\n all.len\n}\nprint(put([], \"a\" + \"b\", false)?)\nprint(put([], \"a\" + \"b\", true) catch { Bad { n } -> n })\nprint(put([1: []], \"a\" + \"b\", true) catch { Bad { n } -> n })", "2\n4\n5\n"],
    'map, filter, find, any, all and sorted' => ["let users = [User { name: \"Dau\", age: 30 }, User { name: \"Bang\", age: 20 }, User { name: \"Crab\", age: 25 }]\nlet limit = 22\nlet best = \"Cr\" + \"ab\"\nlet order = [\"Bang\": 0, \"Dau\": 1, \"Crab\": 2]\nprint(users.filter(fn(u) { u.age > limit }).map(fn(u) { \"{u.name}{u.age - limit}\" }).join(\" \"))\nif let u = users.find(fn(u) { u.name == best }) { print(u.age) }\nprint(\"{users.any(fn(u) { u.age == limit + 3 })} {users.all(fn(u) { u.age > limit })}\")\nprint(users.sorted(fn(a, b) { (order[a.name] ?? 9) < (order[b.name] ?? 9) }).map(fn(u) { u.name }).join(\" \"))", "Dau8 Crab3\n25\ntrue false\nBang Dau Crab\n"],
    'lists of functions' => ["let by = 4\nlet all: list<fn(int): int> = [double, fn(x) { x * by }, times(5)]\nprint(all.map(fn(f) { f(by) }).sum())\nprint(all.filter(fn(f) { f(1) > by }).len)\nprint((all.find(fn(f) { f(1) == by }) ?? double)(10))\nprint(all.sorted(fn(a, b) { a(by) > b(by) })[0](1))\nlet made = [1, 2, 3].map(fn(n) { fn(x: int): int { x * n + by } })\nprint(made[2](10) + made[0](1))\nprint((all + made).reversed()[0](1))\nprint(all.contains(double))\nprint(all.indexOf(times(5)) ?? -1)\nprint(all.contains(times(6)))", "44\n1\n40\n5\n39\n7\ntrue\n2\nfalse\n"],
    'what it gives may be what it remembers' => ["let mut t = [\"a\" + \"b\", \"c\"]\nlet mut f = fn(): list<string> { t }\nlet got = f()\nlet mut own = f()\nown.push(\"d\")\nt = []\nf = fn() { [\"other\"] }\nprint(got.join(\"\") + own.join(\"\") + f().join(\"\"))\nlet names = [\"x\" + \"y\"]\nlet all = [1, 2].map(fn(n) { names[0] })\nprint(all.join(\" \"))", "abcabcdother\nxy xy\n"],
    // The list is not in a `let mut`, but its item is still that of one.
    'what it gives may borrow from a variable' => ["let mut t = \"a\" + \"b\"\nlet all = [t]\nlet f = fn(): list<string> { all }\nlet got = f()\nlet more = [1].map(fn(n) { all })\nt = \"new\" + \"er\"\nprint(got[0] + more[0][0] + t)", "ababnewer\n"],
    'changed while it is called' => ["let mut t = \"a\" + \"b\"\nlet mut f = fn(x: string): string { t + x }\nprint(f(if true { f = fn(x) { \"new\" + x }\n t = \"zz\"\n \"1\" } else { \"2\" }))\nprint(f(t))\nlet mut all = [f]\nprint(all[0](if all.len > 0 { all = []\n \"3\" } else { \"4\" }))", "ab1\nnewzz\nnew3\n"],
    'compared' => ["let a = times(2)\nlet b = times(2)\nlet c = times(3)\nprint(\"{a == b} {a == c} {a != c} {a == double} {double == double}\")\nlet x = ends(\"e\" + \"nd\")\nprint(\"{x == ends(\"end\")} {x == ends(\"en\")} {joined(x, x) == joined(ends(\"end\"), x)}\")\nlet r = Route { path: \"/\", handle: x }\nprint(\"{r == Route { path: \"/\", handle: ends(\"end\") }} {r == Route { path: \"/\", handle: ends(\"\") }}\")\nlet m: (fn(int): int)? = a\nprint(\"{m == b} {m == none} {[a, c] == [b, c]} {[1: a] == [1: c]}\")\nassert a == b\nassert [x] != [ends(\"\")]", "true false true false true\ntrue false true\ntrue false\ntrue false true false\n"],
    'one that may be missing' => ["fn find(n: int): (fn(int): int)? { if n > 0 { fn(x) { x * n } } else { none } }\nif let f = find(4) { print(f(2)) }\nprint((find(0) ?? times(9))(3))\nlet mut kept = find(1)\nkept = none\nprint(kept == none)\nkept = find(6)\nlet other = kept\nkept = find(7)\nprint((other ?? double)(1) + (kept ?? double)(1))", "8\n27\ntrue\n13\n"],
    'more arguments than registers' => ["let a = 1\nlet z = \"z\" + \"z\"\nlet f = fn(b: int, c: int, d: int, e: int, f: int, g: int, h: string, i: int): string { \"{a}{b}{c}{d}{e}{f}{g}{h}{i}{z}\" }\nprint(f(2, 3, 4, 5, 6, 7, \"h\", 9))", "1234567h9zz\n"],
    'many variables' => [implode("\n", array_map(static fn(int $i): string => "let v{$i} = " . ($i % 2 === 0 ? $i : "\"{$i}\" + \"t\""), range(0, 39))) . "\nlet mut f = fn(x: int): string { \"{x}" . implode('', array_map(static fn(int $i): string => "{v{$i}}", range(0, 39))) . "\" }\nlet g = f\nf = fn(x) { \"\" }\nprint(g(5))", '5' . implode('', array_map(static fn(int $i): string => $i % 2 === 0 ? (string) $i : "{$i}t", range(0, 39))) . "\n"],
    'variables with names of the library' => ["let time = \"now\" + \"!\"\nlet math = [1, 2]\nlet f = fn(): string { time + \"{math.len}{time.len}\" }\nprint(f())", "now!24\n"],
    'called in place' => ["let n = 5\nlet t = \"a\" + \"b\"\nprint((fn(x: int): string { t + \"{x + n}\" })(1))\nprint([fn(): int { n }][0]())", "ab6\n5\n"],
    'a test' => ["test \"t\" { let by = 2\n assert [1].map(fn(x) { x * by }) == [2] }\nprint(1)", "1\n"],
    'a default' => ["struct D { f: fn(int): fn(int): int = fn(x) { fn(y) { x * y } } }\nprint(D { }.f(3)(4))", "12\n"],
    'the variable changes in the same line' => ["let mut n = 1\nlet mut t = \"a\" + \"b\"\nlet all = [fn(): string { t + \"{n}\" }, if true { n = 2\n t = \"c\"\n fn() { t + \"{n}\" } } else { fn() { \"\" } }]\nprint(all[0]() + all[1]())", "ab1c2\n"],
    'a new value that uses the old one' => ["let mut f = fn(t: string): string { t }\nlet end = \"e\" + \"!\"\nfor i in 0..3 { f = fn(t) { f(t) + end + \"{i}\" } }\nprint(f(\"x\"))\nlet mut r = Route { path: \"p\" + \"q\", handle: f }\nr.handle = fn(t) { r.handle(t) + r.path }\nr.path = \"other\"\nprint(r.handle(\"y\"))", "xe!0e!1e!2\nye!0e!1e!2pq\n"],
] as $name => [$source, $expected]) {
    modes($name, $start . $source, $expected);
}

// More than one file: a function made in one remembers what is of another, and private things of its own.
$files = [
    'main.pep' => "use \"sub/routes\" as r\nuse \"users\"\nlet greeting = \"Hi\" + \"!\"\nlet routes = r.all(fn(name) { greeting + \" \" + name })\nfor route in routes { print(route.path + route.handle(users.User { name: \"Dau\", age: 5 })) }\nprint(users.older(4)(users.User { name: \"\", age: 5 }))",
    'users.pep' => "pub struct User { name: string, age: int }\npub fn older(than: int): fn(User): bool { fn(user) { user.age > than + more() } }\nfn more(): int { 1 }",
    'sub/routes.pep' => "use \"../users\"\nstruct Own { t: string }\npub struct Route { path: string, handle: fn(users.User): string }\npub fn all(greet: fn(string): string): list<Route> {\n let own = Own { t: \"?\" }\n let isOld = users.older(3)\n [Route { path: \"/a \", handle: fn(user) { greet(user.name) + own.t } }, Route { path: \"/b \", handle: fn(user) { \"{isOld(user)}\" } }]\n}",
];
modes('several files', $files['main.pep'], "/a Hi! Dau?\n/b true\nfalse\n", file: files($files) . '/main.pep');

// One function in a program that remembers something changes how all of them are called, also in the library and the tests.
modes('of the library, beside one that remembers', "{$start}let by = 60\nlet at = fn(m: int): string { time.iso(m * by) }\nlet all = [time.iso, time.text]\nprint(at(1) + all[1](0) + all[0](0))\nprint([0, 60].map(time.text).join(\" \"))", "1970-01-01T00:01:00Z1970-01-01 00:00:001970-01-01T00:00:00Z\n1970-01-01 00:00:00 1970-01-01 00:01:00\n");
[$output, $errors, $status] = (static function () use ($directory): array {
    file_put_contents("{$directory}/tests", (new Compiler("fn double(x: int): int { x * 2 }\ntest \"one\" { let by = \"a\" + \"b\"\n let f = fn(): string { by }\n assert f() == \"ab\" }\ntest \"two\" { let f = double\n assert f(2) == 4 }", 'test.pep', tests: true))->compile());
    chmod("{$directory}/tests", 0o700);

    return execute(["{$directory}/tests"]);
})();
same('pep test', ["ok      one\nok      two\n2 of 2 tests passed\n", '', 0], [$output, $errors, $status]);

// What is not needed again is moved and not copied, a function that remembers nothing is never copied, and one that
// is only made to be called or given to a list borrows what it remembers.
$long = 'let mut all = "' . str_repeat('x', 500) . "\".chars()\nlet mut t = all.join(\"\")\n";
foreach ([
    'moved into the function' => ["let mut f = fn(): int { all.len }\nprint(f())", 500],
    'moved with the function' => ["let mut f = fn(): int { all.len }\nlet mut g = f\nlet mut m = [g]\nprint(m[0]())", 500],
    'moved again and again' => ["let mut f = fn(): int { all.len }\nfor i in 0..200 { f = fn() { f() + i } }\nprint(f())", 20400],
    'borrowed' => ["let mut n = 0\nfor i in 0..200 { n += [1].map(fn(x) { x + all.len + i }).sum()\n let f = fn(): int { all.len }\n n += f() }\nprint(n)", 220100],
    'remembers nothing' => ["let by = 1\nlet g = fn(): int { by }\nlet mut f = fn(x: int): int { x * 2 }\nlet mut kept = [f]\nfor i in 0..200 { kept[0] = f\n f = kept[0]\n if i < 100 { kept.push(f) } }\nprint(kept.len + f(1) + g())", 104],
] as $name => [$source, $result]) {
    // Making the list alone copies 9008 bytes.
    modes($name, $long . $source, "{$result}\n", copiedAtMost: 10_000);
}
modes('copied when it has to be', "{$long}let mut f = fn(): int { all.len }\nall.push(\"y\")\nprint(f() + all.len)", "1001\n");

// Memory does not grow, whether the functions are called or not, and handlers around handlers can be many.
file_put_contents("{$directory}/steady", (new Compiler("{$start}let users = [\"a\" + \"a\", \"b\" + \"b\"]\nlet mut kept: list<fn(string): string> = []\nlet mut m: map<int, fn(string): string> = []\nlet mut f = ends(\"\")\nlet mut total = 0\nfor i in 0..300000 {\n let mark = \"m{i}\"\n f = joined(ends(mark), fn(t) { if t.len > i { t } else { users[i % 2] + t } })\n if kept.len > 5 { kept = kept.slice(3) }\n kept.push(f)\n kept.push(fn(t) { mark + users[0] })\n m[i % 10] = kept[kept.len / 2]\n total += users.map(fn(u) { u + mark }).join(\"\").len + f(\"x\").len + kept[0](\"\").len\n}\nprint(total)\nprint(file.read(\"/proc/self/status\")?.split(\"VmHWM:\")[1].trim().split(\" \")[0].toInt() ?? 0)", 'test.pep'))->compile());
chmod("{$directory}/steady", 0o700);
$guest = 0;
$output = explode("\n", execute(['timeout', '20', "{$directory}/steady"], guest: $guest)[0]);
same('memory stays flat', true, (int) $output[0] > 0 && (int) $output[1] > 0 && ($guest ?: (int) $output[1]) < 512);
$around = "let mut f = fn(x: int): int { x }\nfor i in 0..COUNT { f = fn(x) { f(x) + 1 } }\nprint(\"made\")\n";
modes('a thousand around each other', str_replace('COUNT', '1000', $around) . "let g = f\nf = fn(x) { 0 }\nprint(g(1))", "made\n1001\n");
// A compact ARM frame fits a million nested copies on the script stack.
$depth = Pep\Target::chosen() === Pep\Target::Arm64 ? '2100000' : '1000000';
same('too deep to copy the captured functions', ["made\n", "test.pep  A value is nested too deeply.\n", 1], program(str_replace('COUNT', $depth, $around) . "let all = [f, f]\nlet mut other = all"));
same('and called', ["made\n1000001\n", '', 0], program(str_replace('COUNT', '1000000', $around) . 'print(f(1))'));

// Messages.
same('assert', ['', "test.pep:3:1  This is not so\n", 1], program("let n = 1\nlet f = fn(): int { n }\nassert f == fn(): int { n }"));
same('assert of whole values', ['', "test.pep:4:1  This is not so: S { f: a function } == S { f: a function }\n", 1], program("struct S { f: fn(): int }\nlet n = 1\nlet f = fn(): int { n }\nassert S { f: f } == S { f: fn() { n } }"));
same('a mistake in one that remembers', ['', "test.pep:2:25  Division by zero.\n", 1], program("let by = 0\nprint([1].map(fn(x) { x / by }).len)"));
$copy = static fn(string $name): string => "This function has a copy of `{$name}`, so a change would not be seen outside it. Give the new value back, or pass `{$name}` as a parameter.";
foreach ([
    "let mut count = 1\nlet f = fn() { count += 1 }" => "2:16 {$copy('count')}",
    "let count = 1\nlet f = fn() { count = 2 }" => "2:16 {$copy('count')}",
    "let mut l = [1]\nlet f = fn() { l.push(1) }" => "2:16 {$copy('l')}",
    "let mut l = [1]\nlet f = fn(): int { l.pop() ?? 1 }" => "2:21 {$copy('l')}",
    "let mut l = [1]\nlet f = fn() { l[0] = 1 }" => "2:16 {$copy('l')}",
    "let mut u = User { name: \"\", age: 1 }\nlet f = fn() { u.age += 1 }" => "2:16 {$copy('u')}",
    "let mut m = [\"a\": 1]\nlet f = fn() { (m[\"b\"] ?? 0) += 1 }" => "2:17 {$copy('m')}",
    "let mut n = 1\nlet f = fn() { let g = fn() { n += 1 } }" => "2:31 {$copy('n')}",
    "{$l}let a = l.map(fn(x) { let l = 1\n l })" => '2:27 There is already a variable `l` around this function, which sees it. Choose another name.',
    "let x = 1\nlet f = fn(y: int): fn(int): int { fn(x) { y } }" => '2:39 There is already a variable `x` around this function, which sees it. Choose another name.',
    "{$l}let f = fn() { for l in 0..2 { } }" => '2:20 There is already a variable `l` around this function, which sees it. Choose another name.',
    "{$l}let e = Shape.Empty\nlet f = fn(): int { match e { Named { name: l } -> 1, _ -> 2 } }" => '3:45 There is already a variable `l` around this function, which sees it. Choose another name.',
    'let f = fn(n: int): int { if n < 2 { 1 } else { n * f(n - 1) } }' => '1:53 There is no `f` yet while its first value is made. A function that calls itself needs a name, at the top level. Write: fn f(...) {',
    'let all: list<fn(): int> = [fn() { all.len }]' => '1:36 There is no `all` yet while its first value is made. A function that calls itself needs a name, at the top level. Write: fn all(...) {',
    "let f = fn(): int { late }\nlet late = 1" => '1:21 There is nothing called `late`.',
    // A function with a name still sees nothing of the script, also one without in it.
    "let limit = 1\nfn f(): int { limit }" => '2:15 A function does not see `limit`, which is outside it. Pass it as a parameter, or make it a `const`, which every function sees. Write: const limit = 1',
    "let limit = 1\nfn f(): fn(): int { fn() { limit } }" => '2:28 A function does not see `limit`, which is outside it. Pass it as a parameter, or make it a `const`, which every function sees. Write: const limit = 1',
    "let limit = 1\ntest \"t\" { let f = fn(): int { limit } }" => '2:32 A function does not see `limit`, which is outside it. Pass it as a parameter, or make it a `const`, which every function sees. Write: const limit = 1',
    "let text = \"a\"\nlet f = fn() { text(1) }" => '2:16 `text` is a `string`, and only a function can be called.',
    "let n = 1\nlet f = fn(x: int): int use (n) { x + n }" => '2:25 A function without a name sees the variables around it by itself. Remove the `use (...)`. Write: fn(x) { x + limit }',
    "let n = 1\nlet f = fn(): int { n }\nprint(f)" => '3:7 This is a function, and `print` shows what it gives. Call it. Write: f()',
    "let n = 1\nlet a = json.write(fn(): int { n })" => '2:20 This is a function, which is code and nothing to write down. Call it.',
    "let n = 1\nmysql.run(\"update a set b = ?\", fn(): int { n })?" => '2:33 This is a function, which is code and nothing to write down. Call it.',
    "let n = 1\nlet f = fn(): int { n }\nlet a = [f: 1]" => '3:10 A key is a `string` or an `int`, and not a `fn(): int`.',
    "let n = 1\n{$l}let a = l.map(fn(x) { if x > n { fail Bad { n: x } }\n x })" => '3:34 Where this function goes, nothing handles `Bad`. Handle it here with `catch`. Write: Bad -> ...',
    "let n = 1\nlet f = fn(x: int): bool fails Bad { x > n }\n{$l}let a = l.filter(f)" => '4:18 This function can fail with `Bad`, and here it may not fail. Handle it in the function with `catch`. Write: Bad -> ...',
] as $source => $expected) {
    $lines = substr_count($start, "\n");
    $problems = array_map(
        static fn(Pep\Problem $problem): string => $problem->position->line - $lines . ":{$problem->position->column} {$problem->getMessage()}" . ($problem->write === null ? '' : " Write: {$problem->write}"),
        (new Compiler($start . $source, 'test.pep'))->check(),
    );
    same("refuse {$source}", [$expected], $problems);
}
