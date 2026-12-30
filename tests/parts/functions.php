<?php

declare(strict_types=1);

// Functions as values: stored, passed on, called, compared, and what lists do with them.

use Pep\Compiler;

require __DIR__ . '/../support.php';

$start = <<<'PEP'
    error Bad { n: int }
    error Other
    struct User { name: string, age: int, tags: list<string> = [] }
    fn double(x: int): int { x * 2 }
    fn risky(x: int): int fails Bad { if x > 2 { fail Bad { n: x } } else { x } }
    fn go() { print("go") }

    PEP;
$users = "let users = [User { name: \"Dau\", age: 30 }, User { name: \"Bang\", age: 20, tags: [\"x\"] }, User { name: \"Crab\", age: 25 }]\n";
$l = "let l = [3, 1, 2]\n";

foreach ([
    'in a variable' => ["let f = double\nprint(f(4))\nlet mut g = f\ng = fn(x: int): int { x + 1 }\nprint(g(4) + f(1))", "8\n7\n"],
    'without parameters or a result' => ["let f = go\nf()\nlet g: fn(int) = fn(x) { print(x) }\ng(3)", "go\n3\n"],
    'given back, and called at once' => ["fn make(): fn(int): int { double }\nfn half(): fn(int): int {\n return fn(x) { x / 2 }\n}\nprint(make()(5) + half()(9))\nprint((fn(x: int): int { x - 1 })(1))", "14\n0\n"],
    'given back by one that can fail' => ["fn make(n: int): (fn(int): int fails Bad) fails Other { if n == 0 { fail Other }\n risky }\nprint(make(1)?(2)?)\nprint(make(1)?(5) catch { Bad { n } -> -n })", "2\n-5\n"],
    'in a map' => ["fn home(p: string): string { \"home \" + p }\nfn lost(p: string): string { \"lost \" + p }\nlet mut routes: map<string, fn(string): string> = [\"/\": home]\nroutes[\"/a\"] = fn(p) { p.upper() }\nfor p in [\"/\", \"/a\", \"/b\"] { print((routes[p] ?? lost)(p)) }", "home /\n/A\nlost /b\n"],
    'in a list' => ["let all: list<fn(int): int> = [double, fn(x) { x * x }, double]\nlet mut n = 3\nfor f in all { n = f(n) }\nprint(n)\nprint(all[1](5))\nprint(all.indexOf(double) ?? -1)", "72\n25\n0\n"],
    'in a field' => ["struct Route { path: string, handle: fn(string): string }\nfn show(p: string): string { \"<{p}>\" }\nlet mut r = Route { path: \"/\", handle: show }\nprint(r.handle(r.path))\nr.handle = fn(p) { p + p }\nprint([r, r][1].handle(\"a\"))", "</>\naa\n"],
    'a field with the name of a method' => ["struct S { push: fn(int): int, map: fn(int): int, remove: fn(int) }\nlet mut s = S { push: double, map: double, remove: fn(x) { print(x) } }\ns.push(1)\nprint(s.push(2) + s.map(3))\ns.remove(7)", "10\n7\n"],
    'a default' => ["struct R { f: fn(int): int = double, g: (fn(int): int)? = none, h: fn(int): bool = fn(x) { double(x) > 4 } }\nenum E { A { f: fn(int): int = double } }\nlet r = R { }\nprint(r.f(2))\nprint(r.g == none)\nprint(r.h(3))\nmatch E.A { A { f } -> print(f(8)) }", "4\ntrue\ntrue\n16\n"],
    'that may be missing' => ["fn find(n: int): (fn(int): int)? { if n > 0 { double } else { none } }\nif let f = find(1) { print(f(2)) }\nprint((find(0) ?? fn(x) { x })(3))\nlet mut kept = find(1)\nkept = none\nprint(kept == none)\nkept = double\nprint(kept == find(1))", "4\n3\ntrue\ntrue\n"],
    'what an if and a match give' => ["let n = 2\nlet f = if n > 1 { double } else { fn(x: int): int { x } }\nlet g: fn(int): int = match n { 1 -> double, _ -> fn(x) { x + 100 } }\nprint(f(2) + g(2))", "106\n"],
    'compared' => ["let f = double\nlet g = fn(x: int): int { x * 2 }\nprint(f == double)\nprint(f != g)\nprint([f, g] == [double, g])\nprint([\"a\": f] == [\"a\": g])\nprint(risky == double)\nassert f == double\nassert [f] != [g]", "true\ntrue\ntrue\nfalse\nfalse\n"],
    'failures' => ["let f = risky\nprint(f(1)?)\nprint(f(3) catch { Bad { n } -> n * 10 })\nfn twice(f: fn(int): int fails Bad, x: int): int fails Bad { f(x)? + f(x)? }\nprint(twice(f, 2)?)\nprint(twice(f, 9) catch { _ -> 0 })\nstruct S { f: fn(int): int fails Bad }\nprint(S { f: risky }.f(7) catch { Bad { n } -> n })\nprint(S { f: risky }.f(2)?)", "1\n30\n4\n0\n7\n2\n"],
    // One that cannot fail has a failure of another call behind it, which is not its own.
    'one that fails with less' => ["fn safe(x: int): int { risky(x) catch { _ -> 5 } }\nfn call(f: fn(int): int fails Bad, Other): int { f(9) catch { Bad -> -1, Other -> -2 } }\nprint(call(safe))\nprint(call(risky))\nprint(call(double))\nprint(call(fn(x) { fail Other }))\nlet all: list<fn(int): int fails Bad> = [safe, risky]\nfor f in all { print(f(4) catch { _ -> 0 }) }", "5\n-1\n18\n-2\n5\n0\n"],
    'fails with data' => ["error Text { t: string, l: list<string> }\nfn f(t: string): list<string> fails Text { if t.len > 2 { fail Text { t: t + \"!\", l: [t, t] } }\n [t] }\nlet mut kept: list<string> = []\nlet g = f\nfor t in [\"a\", \"long\"] { kept += g(t + \"\") catch { Text { t: u, l } -> l + [u] } }\nprint(kept.join(\",\"))", "a,long,long,long!\n"],
    'of the standard library' => ["let f = time.iso\nprint(f(0))\nprint([0, 86400].map(time.text).join(\" \"))\nlet read = file.read\nprint(read(\"/nothing/here\") catch { file.Problem { problem } -> problem })", "1970-01-01T00:00:00Z\n1970-01-01 00:00:00 1970-01-02 00:00:00\nthere is no such file\n"],
    'a parameter has the name of a function' => ["fn call(double: fn(int): int): int { double(1) }\nprint(call(fn(x) { x - 1 }))\nlet go = go\ngo()", "0\ngo\n"],
    'more arguments than registers' => ["fn many(a: int, b: int, c: int, d: int, e: int, f: int, g: string, h: int, i: int): string { \"{a}{b}{c}{d}{e}{f}{g}{h}{i}\" }\nfn call(k: fn(int, int, int, int, int, int, string, int, int): string, x: int): string { k(x, 2, 3, 4, 5, 6, \"-\", 8, 9) + k(1, x, 3, x, 5, 6, \"+\", 8, x) }\nprint(call(many, 7))", "723456-89173756+87\n"],
    'takes and gives functions' => ["fn pick(f: fn(int): int, g: fn(int): int, n: int): fn(int): int { if n > 0 { f } else { g } }\nlet p: fn(fn(int): int, fn(int): int, int): fn(int): int = pick\nprint(p(double, fn(x) { x }, 0)(3))\nstruct F { f: fn(F, int): int }\nlet fac = F { f: fn(self, n) { if n < 2 { 1 } else { n * self.f(self, n - 1) } } }\nprint(fac.f(fac, 10))", "3\n3628800\n"],
    'the value is worked out before what it gets' => ["let mut f = double\nprint(f(if true { f = fn(x) { 0 - x }\n 5 } else { 1 }))\nprint(f(1))", "10\n-1\n"],
    'types over several lines' => ["struct R {\n one: fn(\n  int,\n  string,\n ): string\n  fails Bad, Other\n two: fn(int): int fails Bad, three: int\n}\nlet r = R { one: fn(n, t) { t.repeat(n) }, two: risky, three: 3 }\nprint(r.one(2, \"ab\")? + \"{r.two(1)?}{r.three}\")", "abab13\n"],
    'map' => ["{$l}{$users}print(json.write(l.map(double)))\nprint(l.map(fn(x) { \"<{x}>\" }).join(\"\"))\nprint(users.map(fn(u) { u.tags }).len)\nprint(json.write(l.map(fn(x) { User { name: \"n{x}\", age: x } })))\nlet no: list<int> = []\nprint(no.map(double).len)\nlet f: list<float> = l.map(fn(x) { 1 })\nlet m: list<string?> = l.map(fn(x) { if x == 1 { none } else { \"{x}\" } })\nprint(json.write(f) + json.write(m))", "[6,2,4]\n<3><1><2>\n3\n[{\"name\":\"n3\",\"age\":3,\"tags\":[]},{\"name\":\"n1\",\"age\":1,\"tags\":[]},{\"name\":\"n2\",\"age\":2,\"tags\":[]}]\n0\n[1.0,1.0,1.0][\"3\",null,\"2\"]\n"],
    'filter, find, any and all' => ["{$l}{$users}print(users.filter(fn(u) { u.age > 20 }).map(fn(u) { u.name }).join(\",\"))\nprint((users.find(fn(u) { u.tags.len > 0 }) ?? users[0]).name)\nprint(users.find(fn(u) { u.age > 99 }) == none)\nprint(l.find(fn(x) { x < 3 }) ?? 0)\nprint(l.any(fn(x) { x == 2 }))\nprint(l.any(fn(x) { x > 3 }))\nprint(l.all(fn(x) { x > 0 }))\nprint(l.all(fn(x) { x > 1 }))\nlet no: list<int> = []\nprint(\"{no.any(fn(x) { true })} {no.all(fn(x) { false })}\")", "Dau,Crab\nBang\ntrue\n1\ntrue\nfalse\ntrue\nfalse\nfalse true\n"],
    'sorted' => ["{$l}{$users}print(users.sorted(fn(a, b) { a.age < b.age }).map(fn(u) { u.name }).join(\" \"))\nfn down(a: int, b: int): bool { a > b }\nprint(json.write(l.sorted(down) + l.sorted()))\nprint(json.write(l))", "Bang Crab Dau\n[3,2,1,1,2,3]\n[3,1,2]\n"],
    'in a loop that changes the list' => ["let mut all = [\"a\" + \"1\", \"b\" + \"2\"]\nfor i in 0..5 {\n all = all.map(fn(t) { t + \"x\" }).filter(fn(t) { t.len < 5 })\n let same = all.map(fn(t) { t })\n all.push(\"n{i}\")\n if all.len > 3 { all[0] = same[1] }\n let first = all.find(fn(t) { t.len > 2 }) ?? \"none\"\n all.push(first)\n}\nprint(all.join(\" \"))", null],
    'what comes from a list stays when the list changes' => ["fn same(t: string): string { t }\nlet mut l = [\"a\" + \"1\", \"b\" + \"2\"]\nlet f = same\nlet some = l.filter(fn(t) { t.len > 1 })\nlet all = l.map(same)\nlet back = l.sorted(fn(a, b) { a > b })\nlet one = l.find(fn(t) { t == \"b2\" }) ?? \"none\"\nlet first = f(l[0])\nl[0] = \"new\" + \"er\"\nl.remove(1)\nl.push(\"other\" + \"s\")\nl.push(\"mo\" + \"re\")\nprint((some + all + back + [one, first] + l).join(\" \"))", "a1 b2 a1 b2 b2 a1 b2 a1 newer others more\n"],
    // A direct call for a `let mut` may use another form of the function than the value is.
    'direct and as a value it is the same function' => ["fn add(l: list<string>, t: string): list<string> { let mut all = l\n all.push(t + \"!\")\n all }\nfn tried(n: int): list<string> fails Bad { if n > 2 { fail Bad { n: n } }\n let mut all = [\"n{n}\"]\n all.push(\"x\")\n all }\nlet f = add\nlet g = tried\nlet h: fn(list<string>, string): list<string> fails Bad = add\nlet mut a = add([], \"a\")\nlet mut b = f([], \"a\")\nlet mut c = h([], \"a\") catch { _ -> [] }\nprint(\"{a == b} {b == c} {f == add} {h == add}\")\na = f(a, \"b\")\nb = add(b, \"b\")\nc.push(\"z\")\nlet mut all = [add(a, \"c\"), f(b, \"c\")]\nall.push(f(a, \"d\"))\nall.push(add(a, \"d\"))\nprint(\"{a == b} {all[0] == all[1]} {all[2] == all[3]} {all.len}\")\nfor n in [1, 3] { let mut d = tried(n) catch { Bad { n: m } -> [\"bad{m}\"] }\n let mut e = g(n) catch { Bad { n: m } -> [\"bad{m}\"] }\n d.push(\"y\")\n e.push(\"y\")\n print(\"{d == e} \" + e.join(\" \")) }\nlet mut k = h([], \"q\")?\nk += tried(1)? + g(2)?\nprint(k.join(\" \"))", "true true true true\ntrue true true 4\ntrue n1 x y\ntrue bad3 y\nq! n1 x n2 x\n"],
    'a call alone on its line' => ["fn count(): int { print(\"counted\")\n 1 }\nstruct S { sorted: fn(): int }\nlet f = count\nf()\nS { sorted: f }.sorted()\nlet s = S { sorted: f }\ns.sorted()\n[f][0]()", "counted\ncounted\ncounted\ncounted\n"],
    'a test sees functions' => ["test \"t\" { assert [1].map(double) == [2] }\nprint(1)", "1\n"],
] as $name => [$source, $expected]) {
    if ($expected === null) {
        // The same in PHP.
        $all = ['a1', 'b2'];
        for ($i = 0; $i < 5; $i++) {
            $all = $same = array_values(array_filter(array_map(static fn(string $t): string => "{$t}x", $all), static fn(string $t): bool => strlen($t) < 5));
            $all[] = "n{$i}";
            if (count($all) > 3) {
                $all[0] = $same[1];
            }
            $all[] = array_find($all, static fn(string $t): bool => strlen($t) > 2) ?? 'none';
        }
        $expected = implode(' ', $all) . "\n";
    }
    modes($name, $start . $source, $expected);
}

// Sorting by a function, for lists of every length around a run, with many that are the same. What has no
// order still gives every item once.
$source = "struct P { key: int, at: int }\nfn show(l: list<P>) { print(l.map(fn(p) { \"{p.key}.{p.at}\" }).join(\" \")) }\n";
$expected = '';
foreach ([0, 1, 2, 7, 8, 9, 16, 17, 40, 200] as $length) {
    $items = array_map(static fn(int $at): array => [mt_rand(0, 9), $at], $length === 0 ? [] : range(0, $length - 1));
    $source .= "let l{$length}: list<P> = [" . implode(', ', array_map(static fn(array $p): string => "P { key: {$p[0]}, at: {$p[1]} }", $items)) . "]\n"
        . "show(l{$length}.sorted(fn(a, b) { a.key < b.key }))\nlet odd{$length} = l{$length}.sorted(fn(a, b) { (a.at * 7 + b.key) % 3 == 1 })\nprint(odd{$length}.map(fn(p) { p.at }).sorted() == l{$length}.map(fn(p) { p.at }))\n";
    usort($items, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
    $expected .= implode(' ', array_map(static fn(array $p): string => "{$p[0]}.{$p[1]}", $items)) . "\ntrue\n";
}
modes('sorted by a function', $source, $expected);

// More than one file.
$files = [
    'main.pep' => "use \"users\"\nuse \"sub/routes\" as r\nlet f = users.find\nprint(f(1)?.name)\nprint(f(2) catch { users.Missing -> users.User { name: \"nobody\" } }.name)\nfor route in r.all() { print(route.path + route.handle(route.path)) }\nprint(r.all()[0].handle == users.show)\nlet handle: r.Route = r.Route { path: \"/x\", handle: show }\nfn show(p: string): string { \"main\" }\nprint(handle.handle(\"\"))\nprint([1, 2].map(users.named).map(fn(u) { u.name }).join(\"\"))",
    'users.pep' => "pub struct User { name: string }\npub error Missing\npub fn find(n: int): User fails Missing { if n > 1 { fail Missing }\n User { name: pick(own) } }\nfn pick(f: fn(): string): string { f() }\nfn own(): string { \"own\" }\npub fn show(p: string): string { \" users \" + own() }\npub fn named(n: int): User { User { name: \"u{n}\" } }",
    'sub/routes.pep' => "use \"../users\"\npub struct Route { path: string, handle: fn(string): string = show }\npub fn all(): list<Route> { [Route { path: \"/u\", handle: users.show }, Route { path: \"/r\" }, Route { path: \"/f\", handle: fn(p) { show(p) + p } }] }\nfn show(p: string): string { \" routes\" }",
];
modes('several files', $files['main.pep'], "own\nnobody\n/u users own\n/r routes\n/f routes/f\ntrue\nmain\nu1u2\n", file: files($files) . '/main.pep');

// What nobody calls and nobody has as a value is not in the program, and all else is.
$size = static fn(string $source): int => strlen((new Compiler($source, 'test.pep'))->compile());
$unused = 'fn unused(x: int): string { "this text is only here {x} and nowhere else" }' . "\n";
same('unused functions are left out', $size('print(1)'), $size("{$unused}fn other(): fn(int): string { unused }\nprint(1)"));
same('one that is a value is there', true, str_contains((new Compiler("{$unused}let f = unused\nprint(1)", 'test.pep'))->compile(), 'this text is only here'));

// Calls inside each other end in every way with a message.
foreach ([
    "fn f(x: int): int { [x].map(f).sum() }\nprint(f(1))" => 'test.pep:1:4',
    "fn f(x: int): bool { [x].any(f) }\nprint(f(1))" => 'test.pep:1:4',
    "fn f(x: int): bool { [x].filter(f).len > 0 }\nprint(f(1))" => 'test.pep:1:4',
    "fn f(x: int, y: int): bool { [x, y].sorted(f)[0] > 0 }\nprint(f(1, 2))" => 'test.pep:1:4',
    "struct F { f: fn(F): int }\nfn f(x: F): int { x.f(x) }\nprint(f(F { f: f }))" => 'test.pep:2:4',
] as $source => $place) {
    same($source, ['', "{$place}  Too many calls inside each other.\n", 1], program($source));
}
same('assert', ['', "test.pep:2:1  This is not so\n", 1], program("fn a(): int { 1 }\nassert a == fn(): int { 1 }"));
same('assert of whole values', ['', "test.pep:3:1  This is not so: S { f: a function } == S { f: a function }\n", 1], program("struct S { f: fn(): int }\nfn a(): int { 1 }\nassert S { f: a } == S { f: fn() { 1 } }"));
same('a mistake in one without a name', ['', "test.pep:1:25  Division by zero.\n", 1], program('print([1].map(fn(x) { 1 / (x - 1) }).len)'));

// A mistake inside of the library names the call, also when that goes through a value.
foreach ([
    "let f = crypto.random\nlet other = f(1, 6)\nprint(\n f(6, 1))" => 'test.pep:4:2',
    "let far = time.Date { year: 9223372036854775807 }\nlet all = [far].map(time.from)" => 'test.pep:2:17',
    "struct S { any: fn(int, int): int }\nlet s = S { any: crypto.random }\nlet other = s.any(6, 1)" => 'test.pep:3:15',
] as $source => $place) {
    [, $errors, $status] = program($source);
    same("the place of a mistake: {$source}", [$place, 1], [(string) strtok($errors, ' '), $status]);
}

// Memory does not grow.
file_put_contents("{$directory}/steady", (new Compiler("{$start}{$users}let mut kept = users\nlet mut total = 0\nlet change: fn(User): User = fn(u) { User { name: u.name + \"x\", age: u.age, tags: [u.name] } }\nfor i in 0..200000 {\n kept = kept.map(change).sorted(fn(a, b) { a.name < b.name }).filter(fn(u) { u.name.len < 30 })\n if kept.len < 3 { kept = users }\n total += kept.map(fn(u) { u.tags.join(\"\") }).join(\"\").len\n}\nprint(total)\nprint(file.read(\"/proc/self/status\")?.split(\"VmHWM:\")[1].trim().split(\" \")[0].toInt() ?? 0)", 'test.pep'))->compile());
chmod("{$directory}/steady", 0o700);
$guest = 0;
$output = explode("\n", execute(["{$directory}/steady"], guest: $guest)[0]);
same('memory stays flat', true, (int) $output[0] > 0 && (int) $output[1] > 0 && ($guest ?: (int) $output[1]) < 512);

// Each message says what to write.
$routes = "let r: map<string, fn(int): int> = [\"a\": double]\n";
foreach ([
    "let f = double\nf(1, 2)" => '2:1 `f` takes 1 value, and got 2.',
    "let f = double\nf(\"a\")" => '2:3 `f` needs an `int`, and this is a `string`.',
    'let f = double(1)(2)' => '1:18 This is an `int`, and only a function can be called.',
    "{$l}let a = l(1)" => '2:9 `l` is a `list<int>`, and only a function can be called.',
    "{$users}users[0].name(1)" => '2:10 `name` is a `string`, and only a function can be called.',
    "{$users}users[0].nme(1)" => '2:10 `User` has no `nme(...)`. What does something with it is a function that takes it, as in `nme(users[0])`.',
    "{$routes}r[\"a\"](1)" => '2:2 This may be missing: it is a `(fn(int): int)?`. Say with `??` what is called then. Write: (r["a"] ?? ...)(...)',
    'print(double)' => '1:7 This is a function, and `print` shows what it gives. Call it. Write: double(...)',
    'print("{go}")' => '1:9 This is a function, and a text shows what it gives. Call it. Write: go()',
    'double' => '1:1 `double` is a function. Call it with `double(...)`.',
    'fn(x: int) { print(x) }' => '1:1 This function has no name, so nothing can call it. Write: fn name(a: int) {',
    'let x: int = double' => '1:14 `x` is an `int`, but this is a `fn(int): int`. Write: double(...)',
    'let x = double + 1' => '1:9 `+` needs an `int`, and this is a `fn(int): int`. Write: double(...)',
    'let x = double < double' => '1:9 `<` needs an `int`, and this is a `fn(int): int`. Write: double(...)',
    'let x = double == go' => '1:16 `==` compares two of the same type, not `fn(int): int` and `fn()`.',
    'let f: fn(string): int = double' => '1:26 `f` is a `fn(string): int`, but this is a `fn(int): int`.',
    "fn call(f: fn(User, string): int fails Bad) { }\ncall(double)" => '2:6 `call` needs a `fn(User, string): int fails Bad`, and this is a `fn(int): int`. Write: fn double(user: User, b: string): int fails Bad {',
    "fn call(f: fn(User, string): int) { }\ncall(5)" => '2:6 `call` needs a `fn(User, string): int`, and this is an `int`. Write: fn(user, b) { ... }',
    'let f: fn(int): int = risky' => '1:23 This function can fail with `Bad`, and here it may not fail. Handle it in the function with `catch`. Write: Bad -> ...',
    'let f: fn(int): int fails Other = risky' => '1:35 This function can fail with `Bad`, and here it may only fail with `Other`. Handle it in the function with `catch`. Write: Bad -> ...',
    'let f = [double, risky]' => '1:18 This function can fail with `Bad`, and here it may not fail. Handle it in the function with `catch`. Write: Bad -> ...',
    "let f = risky\nf(1)" => '2:1 `f` can fail with `Bad`. Pass that on with `?`, or handle it with `catch`. Write: f(...)?',
    "let f = risky\nlet x = f(1) ?? 2" => '2:9 `f` can fail with `Bad`. Pass that on with `?`, or handle it with `catch`. Write: f(...)?',
    "let f = risky\nlet x = f(1) catch { Other -> 1 }" => '2:22 `f` does not fail with `Other`, but with `Bad`.',
    "let f = double\nf(1)?" => '2:5 `f` cannot fail. Remove the `?`.',
    "let f = double\nf(1) catch { _ -> 1 }" => '2:6 `f` cannot fail. Remove the `catch`.',
    "let f = double\nlet g = f?" => '2:10 `?` goes right after a call, and passes its failure on. For what may be missing there are `??` and `if let`. Write: f ?? ...',
    "{$l}let a = l.first()?" => '2:18 `first` gives an `int?`, which may be missing. That is no failure: say with `??` what counts then, or leave there. Write: l.first() ?? ...',
    "let f = go\nlet a = f()" => '2:9 `f` gives no value back.',
    'match double { _ -> 1 }' => '1:7 `match` looks at a value of an enum, a list, an `int`, a `string` or a `bool`, and this is a `fn(int): int`.',
    // Its types.
    'let f: fn(int)? = none' => '1:15 For a function that may be missing, its type stands in parentheses. Write: (fn(int): string)?',
    'let f: (int)? = none' => '1:8 Only the type of a function can stand in parentheses.',
    'let f: fn(a: int): int = double' => '1:11 The type of a function has only types in its `( )`, and no names. Write: fn(int): string',
    'let f: fn = double' => '1:8 The type of a function says in `( )` what it takes, and then what it gives. Write: fn(int): string',
    'let f: callable = double' => '1:8 The type of a function says what it takes and gives. Write: fn(int): string',
    'let f: fn(int) -> int = double' => '1:16 The result type of a function comes after `:`. Write: fn(int): string',
    'let f: fn(Usr): int = double' => '1:11 There is no type `Usr`.',
    'let f: fn(int): int fails User = double' => '1:27 `User` is a struct, not an error. Write: error User',
    'fn a(): fn(int): int fails Bad { risky }' => '1:9 This `fails` could be of either function. Put the type of the one that is given back in parentheses: with the `fails` if that one can fail, and without it if this function does. Write: fn a(): (fn(int): int fails Bad) {',
    // Without a name.
    'let f = fn(x) { x }' => '1:12 Nothing here says what `x` is, so it needs a type. Write: x: ...',
    'let f = fn(x: int) { x }' => '1:22 This value is not used. To give it back, the function needs a result type. Write: ): int {',
    'let f = fn(x: int): string { x }' => '1:30 This function gives back a `string`, not an `int`.',
    'let f = fn(x: int): int { print(x) }' => '1:27 This function must give back an `int`, but it can end here without one.',
    'let f = fn(x: int): int { risky(x)? }' => '1:35 This function has to say that it can fail with `Bad`. Write: fails Bad',
    'let f: fn(int): int = fn() { 1 }' => '1:23 This function takes 0 values, and here it gets 1. Write: fn(a) {',
    'let f = fn(x: int) print(x)' => '1:20 What a function does stands in `{ }`, and its result type after a `:`. Write: fn(x) { x + 1 }',
    "{$l}let a = l.map(fn(l) { l })" => '2:18 There is already a variable `l` around this function, which sees it. Choose another name.',
    // What is no value.
    'let f = "a".upper' => '1:13 `upper` is called with `( )`. As a value, write a function that calls it: `fn(x) { x.upper() }`. Write: upper()',
    'let f: fn(string): string = "a".upper' => '1:33 What a value can do is no function by itself. Write one that calls it. Write: fn(x) { x.upper() }',
    'let f = json.write' => '1:9 `json.write` is no value, as what it takes and gives is not always the same. Write a function that calls it. Write: fn(x: int): string { json.write(x) }',
    'let f = print' => '1:9 `print` is no value, as it takes more than one type. Write a function that calls it. Write: fn(x: int) { print(x) }',
    'let a = json.write(double)' => '1:20 This is a function, which is code and nothing to write down. Call it.',
    "struct R { f: fn(int): int }\nlet a = json.write([R { f: double }])" => '2:20 A `list<R>` has a function in it, which is code and nothing to write down. Leave it out, in a struct of its own.',
    "struct R { f: fn(int): int }\nlet a: R = json.read(\"\")?" => '2:12 `R` has a function in it, which is code and nothing to write down. Leave it out, in a struct of its own.',
    'mysql.run("update a set b = ?", double)?' => '1:33 This is a function, which is code and nothing to write down. Call it.',
    'let a: map<fn(int): int, int> = []' => '1:12 A key is a `string` or an `int`, and not a `fn(int): int`.',
    'let a = [double: 1]' => '1:10 A key is a `string` or an `int`, and not a `fn(int): int`.',
    'struct R { n: int = double(1) }' => '1:21 What a field is when it is left out cannot come from a call. Give it where the value is made.',
    // Lists.
    "{$l}let a = l.map(risky)" => '2:15 The function for `map` cannot fail, and this one can with `Bad`. Handle it in the function with `catch`, or write a `for`. Write: for item in l {',
    "{$l}let a = l.map(fn(x) { risky(x)? })" => '2:31 Where this function goes, nothing handles `Bad`. Handle it here with `catch`. Write: Bad -> ...',
    "{$l}let a = l.map(fn(x) { go() })" => '2:15 This function gives nothing, and has to give a value here. Its last line is what it gives: `true` is enough when it only does something.',
    "fn show(x: int) { print(x) }\n{$l}let a = l.map(show)" => '3:15 The function for `map` has to give a value. To only do something with each item, write a `for`. Write: for item in l {',
    "{$users}let a = users.map(double)" => '2:19 `map` gives its function `User`, and this is a `fn(int): int`. Write: map(fn(x) { x })',
    "{$l}let a = l.map(fn(x) { if x > 1 { return 2 }\n \"x\" })" => '2:41 This function gives back a `string`, not an `int`.',
    "{$l}let a = l.map(fn(x) { if x > 1 { return }\n 3 })" => '2:34 This function must give back an `int`.',
    "{$l}let a = l.map(fn(x) { if x > 1 { return }\n print(x) })" => '2:34 This function has to give a value, and here it ends without one. Write: return ...',
    "{$l}let a = l.map(fn(x) { if x > 1 { return 3 }\n print(x) })" => '3:2 This function must give back an `int`, but it can end here without one.',
    "{$l}let a = l.map(fn(x) { return [] })" => '2:30 An empty list or map does not tell what goes in it. Write the type. Write: let value: list<...> = []',
    "{$l}async.start(fn() { if l.len > 1 { return }\n print(1) })" => '2:35 A piece of work has to give something, as that is what is waited for. Give `true` when it only does something, here and at its end. Write: return true',
    "{$l}let a = l.filter(double)" => '2:18 The function for `filter` gives a `bool`, and this is a `fn(int): int`. Write: filter(fn(x) { x == ... })',
    "{$l}let a = l.filter(fn(x) { x })" => '2:26 This function gives back a `bool`, not an `int`.',
    "{$l}l.map(double)" => '2:3 `map` gives a new list, which is not used. To only do something with each item, write a `for`. Write: for item in l {',
    "{$l}l.filter(fn(x) { x > 1 })" => '2:3 `filter` changes nothing, and what it gives is not used. Write: let other = l.filter(fn(x) { ... })',
    "let mut k = [2, 1]\nk.filter(fn(x) { x > 1 })" => '2:3 `filter` changes nothing, and what it gives is not used. Write: k = k.filter(fn(x) { ... })',
    "let mut k = [2, 1]\nk.sorted(fn(a, b) { a > b })" => '2:3 `sorted` changes nothing, and what it gives is not used. Write: k = k.sorted(fn(a, b) { ... })',
    "{$l}let a = l.find(1)" => '2:16 `find` needs a function, and this is an `int`. Write: l.indexOf(1)',
    "{$l}let a = l.any()" => '2:11 `any` takes one function, and got 0 values. Write: any(fn(x) { x == ... })',
    "{$users}let a = users.sorted()" => '2:15 A `list<User>` has no `sorted(...)`. Write: users.sorted(fn(a, b) { a.name < b.name })',
    "{$users}let a = users.sorted(fn(a, b) { a.age - b.age })" => '2:39 The function for `sorted` says whether its first value comes before the second. Write: a.age < b.age',
    "{$users}let a = users.sorted(fn(a) { a.age })" => '2:22 This function takes 1 value, and here it gets 2. Write: fn(a, b) {',
    "{$l}let a = l.sorted(double)" => '2:18 `sorted` gives its function two values, each an `int`, and this is a `fn(int): int`. Write: sorted(fn(a, b) { a < b })',
    // Habits.
    "{$users}let a = users.sortBy(fn(u) { u.age })" => '2:15 A `list<User>` has no `sortBy(...)`. Write: users.sorted(fn(a, b) { a.name < b.name })',
    "{$users}let a = users.sort(double)" => '2:15 A list is not sorted where it is. `sorted` gives a new one. Write: users.sorted(fn(a, b) { a.name < b.name })',
    "{$l}let a = l.reduce(fn(a, b) { a + b }, 0)" => '2:11 A `list<int>` has no `reduce(...)`. Write: for item in l {',
    "{$l}l.forEach(fn(x) { print(x) })" => '2:3 A `list<int>` has no `forEach(...)`. Write: for item in l {',
    "{$l}let a = l.some(fn(x) { x > 1 })" => '2:11 A `list<int>` has no `some(...)`. Write: l.any(fn(x) { ... })',
    "{$l}let a = l.count(fn(x) { x > 1 })" => '2:11 A `list<int>` has no `count(...)`. Write: l.filter(fn(x) { ... }).len',
    "let m = [\"a\": 1]\nlet a = m.filter(fn(k, v) { true })" => '2:11 A `map<string, int>` has no `filter(...)`. Write: for key, value in m {',
    "{$l}let a = array_map(fn(x) { x }, l)" => '2:9 There is no function `array_map`. Write: l.map(fn(x) { ... })',
    "{$l}usort(l, double)" => '2:1 There is no function `usort`. Write: l = l.sorted(fn(a, b) { a < b })',
    "{$l}let a = l.map(x -> x * 2)" => '2:17 A function without a name is written with `fn` and `{ }`. Write: fn(x) { x + 1 }',
    "{$l}let a = l.map(function(x) { x * 2 })" => '2:15 A function without a name is written with `fn` and `{ }`. Write: fn(x) { x + 1 }',
    "{$l}let a = l.map(fn(x) => x * 2)" => '2:21 A function without a name is written with `fn` and `{ }`. Write: fn(x) { x + 1 }',
    "let a = if true { 1 } else { 2 }\nlet b = a ? (1) : (2)" => '2:11 Pep has no `? :`. An `if` has a value. Write: let x = if a { 1 } else { 2 }',
] as $source => $expected) {
    $lines = substr_count($start, "\n");
    $problems = array_map(
        static fn(Pep\Problem $problem): string => $problem->position->line - $lines . ":{$problem->position->column} {$problem->getMessage()}" . ($problem->write === null ? '' : " Write: {$problem->write}"),
        (new Compiler($start . $source, 'test.pep'))->check(),
    );
    same("refuse {$source}", [$expected], $problems);
}
same('a private type in the type of a function', ['The struct'], array_map(static fn(Pep\Problem $p): string => str_contains($p->getMessage(), '`Own` is private to this file, and `call` is `pub`.') ? 'The struct' : $p->getMessage(), (new Compiler("use \"a\"\nprint(1)", files(['main.pep' => '', 'a.pep' => "struct Own { n: int }\npub fn call(f: fn(int): Own) { }"]) . '/main.pep'))->check()));

modes('several _ parameters and discarded bindings', <<<'PEP'
    fn pick(_: int, middle: string, _: int): string { middle }
    fn apply(f: fn(int, string, int): string): string { f(1, "ok", 2) }
    let f = fn(_: int, _: int): int { 42 }
    let _ = f(1, 2)
    let _ = f(3, 4)
    let mut count = 0
    for _ in 0..2 {
        for _ in 0..3 { count += 1 }
    }
    print("{pick(1, "mid", 2)} {apply(fn(_, s, _) { s })} {f(5, 6)} {count}")
    PEP, "mid ok 42 6\n");
same('cannot read _ as a variable', 1, count((new Compiler("let f = fn(_: int, _: int): int { _ }\nprint(f(1, 2))", 'a.pep'))->check()));

// A `return none` in a value, not as a statement of its own: the other values say the type.
modes('`return none` behind a `??`, in a side of an `if` and in an arm of a `match`', <<<'PEP'
    let l = ["1", "x"].map(fn(x) {
        let n = x.toInt() ?? return none
        n + 1
    })
    let m = [3, 0].map(fn(x) { if x == 0 { return none } else { 10 / x } })
    let k = [1, 2].map(fn(x) {
        match x {
            1 -> "one"
            _ -> return none
        }
    })
    print("{json.write(l)} {json.write(m)} {json.write(k)}")
    PEP, "[2,null] [3,null] [\"one\",null]\n");

// Forty comparisons in each other: the checker once looked at the left side twice, so 24 never ended.
modes('comparisons deep in each other', "let r = " . array_reduce(range(1, 40), static fn(string $in): string => "[{$in} < 3].len", '1') . "\nprint(r)\nprint('a' < 'b')\nprint(1.5 >= 1.0)\nprint(2 > 3)\n", "1\ntrue\ntrue\nfalse\n");

