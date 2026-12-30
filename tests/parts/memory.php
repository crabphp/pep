<?php

declare(strict_types=1);

// Text, lists, structs and errors, in every mode of memory.

use Pep\Compiler;

require __DIR__ . '/../support.php';

$user = "struct User { name: string, tags: list<string> = [] }\n";
$errors = "error A\nerror B { n: int, t: string, l: list<string> = [] }\nfn f(n: int): int fails A, B { if n == 0 { fail A }\n if n == 1 { fail B { n: 7, t: \"x{n}\" } }\n n * 10 }\n";
foreach ([
    'replace a variable that a let still reads' => ["let mut name = \"Dau\"\nlet old = name\nname = \"Bang\"\nprint(old + name)", "DauBang\n"],
    'a struct holds the old text' => [$user . "let mut name = \"Dau\"\nlet u = User { name: name }\nname = \"Bang\"\nprint(u.name)", "Dau\n"],
    'change the list in its own loop' => ["let mut xs = [[1], [2]]\nfor x in xs { xs = [x]\n print(x[0]) }\nprint(xs[0][0])", "1\n2\n2\n"],
    'push in its own loop' => [$user . "let mut us = [User { name: \"a\" }]\nfor u in us { for i in 0..20 { us.push(User { name: u.name + \"{i}\" }) }\n print(u.name) }\nprint(us.len)\nprint(us[20].name)", "a\n21\na19\n"],
    'push an item of itself' => ["let mut xs = [\"a\"]\nfor i in 0..40 { xs.push(xs[i] + xs[0])\n xs.push(xs[0]) }\nprint(xs.len)\nprint(xs[80])", "81\na\n"],
    'a list becomes a part of itself' => ["let mut xs = [\"a\", \"b\"]\nxs = [xs[1], xs[0]]\nprint(xs[0] + xs[1])", "ba\n"],
    'replace deep inside' => [$user . "let mut us = [User { name: \"a\", tags: [\"x\"] }]\nlet t = us[0].tags[0]\nfor i in 0..1000 { us[0].tags[0] = \"tag {i}\" }\nprint(t + us[0].tags[0])", "xtag 999\n"],
    'a function gives back its parameter' => ["fn pick(a: string, b: string): string { a }\nlet mut x = \"hello\"\nlet r = pick(x, \"hi\")\nx = \"bye\"\nprint(r + x)", "hellobye\n"],
    'a function gives back a part' => [$user . "fn first(us: list<User>): string { us[0].tags[0] }\nlet mut us = [User { name: \"a\", tags: [\"t{(1)}\"] }]\nlet old = first(us)\nus = []\nprint(old)", "t1\n"],
    'a function gives back a list that borrows' => ["fn same(l: list<string>): list<string> { l }\nlet mut s = \"old\"\nlet r = same([s])\ns = \"new\"\nprint(r[0] + s)", "oldnew\n"],
    'a text grows by itself and more' => ["let mut s = \"a\"\ns = s + s + \"b\" + s\nprint(s)\ns = s + if true { s = \"x\"\n s } else { \"\" }\nprint(s)", "aaba\naabax\n"],
    'return out of a loop' => ["fn first(ls: list<string>): string {\n for l in ls {\n let mut b = l + \"!\"\n let t = b + \"?\"\n if t.len > 3 { return t }\n if t.len > 2 { b += \"#\"\n return b } }\n \"\" }\nprint(first([\"a\"]))\nprint(first([\"abc\"]))\nprint(first([]))", "a!#\nabc!?\n\n"],
    'break and continue free' => ["let mut n = 0\nfor i in 0..100 { let mut s = \"{i}\"\n if i % 2 == 0 { continue }\n let mut t = [s]\n if i > 50 { break }\n n += t[0].len }\nprint(n)", "45\n"],
    'a value outlives its variable' => ["let x = if true { let mut s = \"a\"\n s += \"b\"\n s } else { \"c\" }\nlet mut other = \"zz\"\nprint(x + other)", "abzz\n"],
    'a variable grows by itself' => ["let mut s = \"ab\"\nfor i in 0..5 { s += s }\nprint(s.len)\ns = s + s\nprint(s.len)", "64\n128\n"],
    'an argument changes later in the same call' => ["fn f(a: string, b: string): string { a + b }\nlet mut s = \"old\"\nprint(f(s, if true { s = \"new\"\n s } else { \"\" }))", "oldnew\n"],
    'both sides of a join' => ["let mut s = \"old\"\nprint(s + if true { s = \"new\"\n s } else { \"\" } + s)", "oldnewnew\n"],
    'a function that ends in return' => ["fn f(n: int): string { let mut s = \"a{n}\"\n s += \"b\"\n return s }\nlet mut x = f(1)\nlet mut y = f(2)\nlet mut z = f(3)\nprint(x + y + z)\nfn g() { let mut s = \"c{(1)}\"\n return }\ng()\ng()\nprint(f(4) + f(5))", "a1ba2ba3b\na4ba5b\n"],
    'handle every failure' => [$errors . "for i in 0..3 { print(f(i) catch { A -> 100, B { n, t } -> n + t.len }) }\nprint(1 + f(0) catch { _ -> 5 })\nf(1) catch { A -> print(\"a\"), B { t: text } -> print(text) }", "100\n9\n20\n6\nx1\n"],
    'a failure keeps its data' => [$errors . "fn g(n: int): string fails B { let mut s = \"g{n}\"\n let mut l = [s, s + \"!\"]\n for i in 0..9 { let mut x = s + \"{i}\"\n if i == n { fail B { n: i, t: x, l: l } }\n l.push(x) }\n fail B { n: 0, t: \"end\", l: l } }\nlet mut out = \"\"\nfor i in 2..4 { out += g(i) catch { B { n, t, l } -> \"{n}{t}{l.len}{l[l.len - 1]} \" } }\nprint(out + g(20) catch { B { l } -> l[10] })", "2g224g21 3g335g32 g208\n"],
    'pass on through several functions' => [$errors . "fn g(n: int): list<string> fails A, B { let mut s = [\"s{n}\"]\n s.push(\"{f(n)?}\")\n s }\nfn h(n: int): string fails B { let mut t = \"h\"\n t += g(n) catch { A -> return t + \"-\" }?[1]\n t }\nfor i in 0..4 { print(h(i) catch { B { t } -> t }) }", "h-\nx1\nh20\nh30\n"],
    'a failure in an argument is not for the catch around it' => [$errors . "fn g(): int fails A, B { f(f(0)?) catch { _ -> 1 } }\nfn h(): int fails A, B { f(f(3)?) catch { _ -> 1 } }\nprint(g() catch { A -> 77, _ -> 0 })\nprint(h() catch { _ -> 0 })", "77\n300\n"],
    'leave a loop from an arm' => [$errors . "let mut s = \"\"\nfor i in 0..5 { let mut t = \"{i}\"\n let v = f(i) catch { A -> continue, B { t: u } -> { s += u\n break } }\n s += t }\nprint(s)\nfor i in 2..9 { s += \"{f(i % 4) catch { A -> break, _ -> 0 }}\" }\nprint(s)", "x1\nx12030\n"],
    'a failure gives back a borrowed list' => ["error Kept { l: list<string> }\nfn g(l: list<string>): int fails Kept { fail Kept { l: l } }\nlet mut s = \"old\"\nlet r = g([s]) catch { Kept { l } -> { s = \"new{(1)}\"\n l[0].len } }\nprint(r)\nlet mut k = [\"\"]\ng([s]) catch { Kept { l } -> { k = l\n s = \"later\" } }\nprint(k[0] + s)", "3\nnew1later\n"],
    'a failure after the ?? while a value waits to be stored' => ["error Plain\nfn f(n: int): list<string> fails Plain { if n > 0 { fail Plain }\n [\"f\"] }\nfn g(n: int): int fails Plain { let mut held = \"held{n}\"\n let mut m: map<int, list<string>> = []\n (m[1] ?? f(n)?).push(held)\n (m[1] ?? []).len }\nfor n in 0..2 { print(g(n) catch { _ -> -1 }) }", "2\n-1\n"],
    'leaving after the ?? while a value waits to be stored' => ["struct T { s: string, l: list<string>? = none }\nfn h(n: int): string { let mut m: map<int, T> = []\n (m[1] ?? if n > 0 { return \"left {n}\" } else { T { s: \"{n}\" } }).l = [\"a{n}\", \"b\"]\n let mut deep: map<int, map<int, string>> = []\n (deep[2] ?? if n < 0 { return \"below {n}\" } else { [7: \"x\"] })[3] = \"c{n}\"\n \"{m.len} {deep.len}\" }\nfor n in -1..2 { print(h(n)) }\nfor i in 0..5 { let mut m: map<int, T> = []\n (m[1] ?? if i == 1 { continue } else if i == 3 { break } else { T { s: \"{i}\" } }).s = \"a{i}\"\n print(i) }", "below -1\n1 1\nleft 1\n0\n2\n"],
    'an error without data after one with' => ["error A\nerror B { t: string }\nfn g(n: int) fails A, B { if n == 1 { fail B { t: \"t{n}\" } }\n fail A }\nfor i in 0..3 { g(i) catch { B { t } -> print(t), A -> print(\"a\") } }", "a\nt1\na\n"],
    'a number changes before a list with it is stored' => ["struct P { x: int, l: list<int> }\nlet mut n = 1\nlet a = [n, n + 10]\nlet p = P { x: n, l: a }\nn = 2\nlet mut all = [p]\nprint(all[0].x + all[0].l[0] + all[0].l[1])\nfor i in 0..3 { let q = [i, n]\n n += i\n all.push(P { x: n, l: q }) }\nfor q in all { print(\"{q.x} {q.l[0]} {q.l[1]}\") }", "13\n1 1 11\n2 0 2\n3 1 2\n5 2 3\n"],
    'a variable gives its memory away' => [$user . "let mut all: list<User> = []\nfor i in 0..3 { let mut tags = [\"t{i}\"]\n tags.push(\"u\")\n let mut u = User { name: \"n{i}\", tags: tags }\n u.name += \"!\"\n all.push(u) }\nfor u in all { print(u.name + u.tags[0] + u.tags[1]) }", "n0!t0u\nn1!t1u\nn2!t2u\n"],
    'given away in one branch' => ["let mut out = \"\"\nfor i in 0..4 { let mut s = \"s{i}\"\n if i % 2 == 0 { out = s } else { s += \"x\"\n print(s) }\n if i == 2 { continue }\n print(out) }", "s0\ns1x\ns0\ns3x\ns2\n"],
    'given away in a loop, needed in the next round' => ["let mut s = \"a\"\nlet mut out = [\"\"]\nfor i in 0..3 { out.push(s) }\nprint(out[1] + out[2] + out[3])", "aaa\n"],
    'given away and set again' => ["let mut s = \"a\"\nlet mut out: list<string> = []\nfor i in 0..3 { out.push(s)\n s = \"b{i}\" }\nprint(out[0] + out[1] + out[2] + s)", "ab0b1b2\n"],
    'given twice at once' => ["let mut s = \"a{(1)}\"\nlet mut both = [s, s]\nboth[0] += \"x\"\nprint(both[0] + both[1])", "a1xa1\n"],
    'given while something reads a part' => [$user . "let mut u = User { name: \"n{(1)}\" }\nlet name = u.name\nlet mut all = [u]\nall[0].name = \"other\"\nprint(name + all[0].name)", "n1other\n"],
    'given to itself' => ["struct Node { name: string, inside: list<Node> = [] }\nlet mut n = Node { name: \"a\" }\nn.inside.push(n)\nn.inside.push(n)\nn = n\nprint(n.inside.len + n.inside[1].inside.len)", "3\n"],
    'given to itself and never used again' => ["struct Node { name: string, inside: list<Node> = [] }\nfn f(k: int): int { let mut n = Node { name: \"a{k}\" }\n n.inside.push(n)\n k }\nprint(f(1))", "1\n"],
    'copies are apart' => [$user . "let mut a = [User { name: \"a\" }]\nlet mut b = a\nb[0].name = \"b\"\nb[0].tags.push(\"t\")\nprint(a[0].name + b[0].name + \"{a[0].tags.len}{b[0].tags.len}\")", "ab01\n"],
    'a list of its own kind' => ["struct Node { name: string, inside: list<Node> = [] }\nlet mut root = Node { name: \"r\" }\nfor i in 0..3 { root = Node { name: \"n{i}\", inside: [root, root] } }\nfn count(n: Node): int { let mut c = 1\n for i in n.inside { c += count(i) }\n c }\nprint(count(root))", "15\n"],
    'a list built in a function' => ["fn make(n: int): list<string> { let mut l: list<string> = []\n for i in 0..n { l.push(\"i{i}\") }\n l }\nlet mut a = make(3)\na.push(make(2)[1])\nfor x in a { print(x) }", "i0\ni1\ni2\ni1\n"],
    'print keeps the order' => ["let mut s = \"x\"\nfor i in 0..13 { s += s }\nprint(1)\nprint(s)\nprint(2)", "1\n" . str_repeat('x', 8192) . "\n2\n"],
    // From 1 MiB on, a freed block goes back to Linux, whole pages at a time. What lies next to it must stay.
    'large texts' => ["let mut a = \"\"\nlet mut b = \"\"\nfor i in 0..200000 { a += \"{i},\"\n b += \"{i};\" }\nprint(\"{a.len} {b.len}\")\nlet x = a.split(\",\")\nlet y = b.split(\";\")\nlet mut ok = 0\nfor i in 0..200000 { if x[i] == \"{i}\" && y[i] == x[i] { ok += 1 } }\nprint(ok)\na = \"\"\nlet mut c = b\nc += \"end\"\nprint(c.split(\";\")[200000])\nprint(b == c)", "1288890 1288890\n200000\nend\nfalse\n"],
    'large lists side by side' => ["let mut a: list<int> = []\nlet mut b: list<string> = []\nfor i in 0..400000 { a.push(i)\n if i % 4 == 0 { b.push(\"{i}\") } }\nlet mut ok = 0\nfor i in 0..400000 { if a[i] == i { ok += 1 } }\nfor i in 0..100000 { if b[i] == \"{i * 4}\" { ok += 1 } }\nprint(ok)", "500000\n"],
    'large results of functions' => ["fn many(n: int): list<string> { let mut l: list<string> = []\n for i in 0..n { l.push(\"item {i}\") }\n l }\nlet mut ok = 0\nfor r in 0..4 { let l = many(100000 + r)\n let m = many(10)\n for i in 0..l.len { if l[i] == \"item {i}\" { ok += 1 } }\n if m[9] == \"item 9\" { ok += 1 } }\nprint(ok)", "400010\n"],
    'numbers of every length' => ["let mut n = 1\nfor i in 0..19 { print(\"{n} {-n} {n - 1}\")\n if i < 18 { n *= 10 } }\nprint(\"{(9223372036854775807)} {(-9223372036854775808)}\")", implode('', array_map(static fn(int $i): string => 10 ** min($i, 18) . ' ' . -(10 ** min($i, 18)) . ' ' . 10 ** min($i, 18) - 1 . "\n", range(0, 18))) . "9223372036854775807 -9223372036854775808\n"],
    'copy and compare every length' => ["let mut a = \"\"\nlet mut ok = 0\nfor i in 0..150 { let b = a + \"y\"\n let c = \"<{a}>\"\n if b != a && c == \"<\" + a + \">\" && c.len == i + 2 && c.split(\">\")[0] == \"<{a}\" { ok += 1 }\n a += \"{i % 10}\" }\nprint(ok)\nprint(a)", "150\n" . str_repeat('0123456789', 15) . "\n"],
    'split' => ["for p in \"aab<>c<<>d<\".split(\"<>\") { print(p) }", "aab\nc<\nd<\n"],
    'split more' => ["for p in \"a, b,, c\".split(\", \") { print(p) }\nprint(\"\".split(\",\").len)\nprint(\"ab\".split(\"\").len)", "a\nb,\nc\n1\n1\n"],
    'texts' => ["print(\"\\{\\\"a\\\\\\t{1 + 1}{(true)}{(\"in {(\"er\")}\")}\\}é\")\nprint(\"é\".len)\nprint(-9223372036854775808 + 0 == 0)\nprint(\"{(-9223372036854775808)}\")\nprint(\"a\" == \"b\")\nprint(\"ab\" != \"a\" + \"b\")", "{\"a\\\t2truein er}é\n2\nfalse\n-9223372036854775808\nfalse\nfalse\n"],
    'fields without a struct in memory' => ["struct P { x: int, y: int = 2 }\nlet mut p = P { x: 1 }\np.x += p.y * 10\np.y = p.x\nlet q = p\np.x = 0\nprint(q.x + q.y)\nstruct E { }\nlet mut es = [E { }]\nes.push(E { })\nprint(es.len)", "42\n2\n"],
] as $name => [$source, $expected]) {
    modes($name, $source, $expected);
}

// Growing does not copy everything each time: 100,000 letters, and far less than their square.
modes('text grows in place', "let mut s = \"\"\nfor i in 0..100000 { s = s + \"x\" }\nlet mut t = \"\"\nfor i in 0..100000 { t += \"x\" }\nprint(s.len + t.len)", "200000\n", 2_000_000);
modes('a list that moves is not copied', "let mut all = [[1]]\nfor i in 0..10 { let mut l: list<int> = []\n for j in 0..10000 { l.push(j) }\n all.push(l) }\nprint(all[10].len)", "10000\n", 10 * 320_000);

// A struct made from another one: a text of 1,000,000 bytes is copied only when both go on in a `let mut`.
$request = "struct User { name: string }\nstruct Request { path: string, body: string, tags: list<string> = [], n: int = 0, user: User? = none }\n"
    . "fn size(r: Request): int { r.body.len + r.path.len + r.tags.len + (r.user ?? User { name: \"\" }).name.len }\nlet user = User { name: \"Dau\" }\n"
    . "let mut body = \"\"\nfor i in 0..1000 { body += \"x\" }\nlet mut large = \"\"\nfor i in 0..1000 { large += body }\nlet mut old = Request { path: \"/a\", body: large, tags: [\"t\"] }\n";
// Making it takes 2,000,000 and some, as the text grows.
$before = 2_100_000;
foreach ([
    'in a let' => ["let new = Request { ...old, user }\nprint(size(new))\nprint(size(old))", "1000006\n1000003\n", 0],
    'for a call' => ["fn next(r: Request, user: User): int { size(Request { ...r, user }) }\nprint(next(old, user))\nprint(size(old))", "1000006\n1000003\n", 0],
    'in a `let mut`, and the old one is not used again' => ["let mut new = Request { ...old, user }\nnew.n += 1\nprint(size(new))", "1000006\n", 0],
    'in a `let mut`, and the old one is used again' => ["let mut new = Request { ...old, user }\nnew.path += \"b\"\nprint(size(new))\nprint(size(old))", "1000007\n1000003\n", 1],
    'in the same variable' => ["old = Request { ...old, user }\nprint(size(old))", "1000006\n", 0],
    'in the same variable, again and again' => ["for i in 0..100 { old = Request { ...old, n: old.n + i, path: old.path + \"b\" } }\nprint(size(old) + old.n)", "1005053\n", 0],
    'only some fields' => ["let mut new = Request { ...old, body: \"\" }\nnew.n += 1\nprint(size(new))\nprint(size(old))", "3\n1000003\n", 0],
    'next to all of it' => ["struct Both { a: Request, b: Request, c: list<Request> }\nlet mut both = Both { a: old, b: Request { ...old, n: 1 }, c: [Request { ...old, user }] }\nboth.b.n += 1\nprint(size(both.a) + size(both.b) + size(both.c[0]))", "3000012\n", 2],
    'twice, and all of it last' => ["struct Both { a: Request, b: Request, c: list<Request> }\nlet mut both = Both { a: Request { ...old, n: 1 }, b: Request { ...old, user }, c: [old] }\nboth.b.n += 1\nprint(size(both.a) + size(both.b) + size(both.c[0]))", "3000012\n", 2],
    'and a field of it in another one' => ["let mut new = Request { ...old, path: old.body }\nnew.n += 1\nprint(size(new))", "2000001\n", 1],
    'from one that changes on the way' => ["let mut new = Request { ...old, n: if old.n == 0 { old.path = \"/changed\"\n old = Request { path: \"/z\", body: \"\" }\n 5 } else { 6 } }\nnew.n += 1\nprint(\"{new.path} {old.path} {new.n} {size(new)}\")", "/a /z 6 1000003\n", 2],
    'from what a call gives' => ["fn make(): Request { Request { path: \"/m\", body: \"m\" + \"n\" } }\nlet new = Request { ...make(), user }\nprint(size(new))", "7\n", 0],
] as $name => [$source, $expected, $copies]) {
    modes("a struct from another one, {$name}", $request . $source, $expected, $before + $copies * 1_000_000);
}
modes('what is missing, functions, enums and maps go along', <<<'PEP'
    enum Kind { Empty, Named { name: string } }
    struct All { a: string? = none, b: int? = none, f: fn(string): string, k: Kind = Kind.Empty, m: map<string, list<string>> = [], x: float = 1, s: string }
    let tail = "t" + "{(1)}"
    let mut all = All { a: "a" + "b", b: 5, f: fn(x) { x + tail }, k: Kind.Named { name: "k" + "n" }, m: ["m": ["l" + "i"]], s: "s" + "t" }
    fn show(all: All): string { "{all.a ?? "none"} {all.b ?? -1} {(all.f)("f")} {match all.k { Empty -> "empty", Named { name } -> name }} {(all.m["m"] ?? []).join(",")} {all.x} {all.s}" }
    let mut more = All { ...all
        s: "new" }
    more.a = none
    print(show(more))
    all = All { ...more, x: 2.5, k: Kind.Empty }
    print(show(all))
    all = All { ...all }
    let mut last: list<All?> = [none, All { ...all, b: none, f: fn(x) { x } }]
    if let one = last[1] { print(show(one)) }
    print(show(All { ...if all.x > 2 { all } else { fail Never }, a: "z" }))
    error Never
    PEP, "none 5 ft1 kn li 1.0 new\nnone 5 ft1 empty li 2.5 new\nnone -1 f empty li 2.5 new\nz 5 ft1 empty li 2.5 new\n");
modes('list grows in place', "let mut l: list<int> = []\nfor i in 0..100000 { l.push(i) }\nprint(l.len)", "100000\n", 4_000_000);

// What a function ends in leaves it with one copy, as with `return`: 3.0 MB to make the list, and 2.2 MB for that copy.
foreach ([
    'return' => ['', 'return all'],
    'its name' => ['', 'all'],
    'if' => ['', 'if n > 5 { all } else { [] }'],
    'match' => ['', 'match n { 1 -> [], _ -> all }'],
    'if let' => ['', 'if let x = all.get(n) { [x] } else { all }'],
    'catch' => ['', 'never(n) catch { _ -> all }'],
    'a variable of an if' => ['if n < 5 { [] } else {', 'all }'],
    'a variable of an arm' => ['match n { 1 -> [], _ -> {', 'all } }'],
] as $name => [$before, $end]) {
    modes("a list leaves a function: {$name}", "error Never\nfn never(n: int): list<string> fails Never { if n > 0 { fail Never }\n [] }\n"
        . "fn make(n: int): list<string> { let mut other = [\"o{n}\"]\n{$before} let mut all: list<string> = []\n for i in 0..n { all.push(\"x{i}\") }\n other.push(all[n - 1])\n{$end} }\n"
        . "let l = make(100000)\nprint(\"{l.len} {l[99999]}\")", "100000 x99999\n", 5_400_000);
}

// On its way into a variable nothing is copied: 3.0 MB to make the list, as it is made in owned memory and changes hands.
$make = "let mut all: list<string> = []\nfor i in 0..n { all.push(\"x{i}\") }\nall";
foreach ([
    'a call' => 'let mut l = make(n)',
    'a call that may fail' => 'let mut l = sure(n)?',
    'a call with catch' => 'let mut l = sure(n) catch { _ -> [""] }',
    'an arm of a catch' => "let mut l = sure(-1) catch { _ -> { {$make} } }",
    'a side of an if' => "let mut l = if n > 5 { {$make} } else { [\"\"] }",
    'a side of an if let' => "let mut l = if let given = nobody { given } else { {$make} }",
    'an arm of a match' => "let mut l = match n { 1 -> [\"\"], _ -> { {$make} } }",
    'the other side of a ??' => 'let mut l = nobody ?? make(n)',
    'a function that returns an if' => 'let mut l = sides(n)',
    'a function that gives what another gives' => 'let mut l = again(n)',
    'a new value' => "let mut l = [\"\"]\nl = make(n)",
    'a new value of an if' => "let mut l = [\"\"]\nl = if n > 5 { {$make} } else { [\"\"] }",
    'a field' => "let mut s = S { l: [] }\ns.l = make(n)\nlet l = s.l",
    'push' => "let mut more = [[\"\"]]\nmore.push(make(n))\nlet l = more[1]",
    'insert' => "let mut more = [[\"\"]]\nmore.insert(0, make(n))\nlet l = more[0]",
    'a key' => "let mut more: map<string, list<string>> = []\nmore[\"a\"] = make(n)\nlet l = more[\"a\"] ?? []",
    'what may be missing' => "let mut some: list<string>? = make(n)\nlet l = some ?? []",
    'what may be missing or fail' => "let mut some: list<string>? = sure(n)?\nlet l = some ?? []",
] as $name => $source) {
    modes("moves into a variable: {$name}", "error Never\nstruct S { l: list<string> }\nfn sure(n: int): list<string> fails Never { if n < 0 { fail Never }\n make(n) }\n"
        . "fn make(n: int): list<string> { {$make} }\nfn again(n: int): list<string> { let other = 1\nmake(n) }\n"
        . "fn sides(n: int): list<string> { return if n > 5 { {$make} } else { [] } }\n"
        . "let n = 100000\nlet nobody: list<string>? = none\n{$source}\nprint(\"{l.len} {l[99999]}\")", "100000 x99999\n", 3_100_000);
}
modes('a function that returns an if copies once', "fn sides(n: int): list<string> { return if n > 5 { {$make} } else { [] } }\nlet l = sides(100000)\nprint(l.len)", "100000\n", 5_400_000);

// What is not new is still copied, and a variable that is used again keeps what it has.
modes('what somebody else holds is copied', <<<'PEP'
    struct S { l: list<string>, t: string = "t" }
    error Gone { l: list<string> }
    fn same(l: list<string>): list<string> { l }
    fn inside(s: S): list<string> { if s.t == "t" { s.l } else { [] } }
    fn both(n: int): list<S> { let mut a = S { l: ["a{n}"] }
        let mut out = [a]
        out.push(a)
        a.l.push("b")
        out.push(a)
        out }
    fn late(l: list<string>, n: int): list<string> fails Gone { let mut own = l
        own.push("own{n}")
        if n == 1 { fail Gone { l: own } }
        if n == 2 { return own }
        for i in 0..3 { let mut each = own
            each.push("e{i}")
            if i == n - 2 { return each } }
        own }
    fn deep(n: int): list<string> { if n == 0 { [] } else { let mut l = deep(n - 1)
        l.push("d{n}")
        l } }
    let mut a = ["x" + "1"]
    let mut b = same(a)
    b.push("y")
    let mut s = S { l: a }
    let mut c = inside(s)
    c[0] = "c"
    s.l = same(s.l)
    s.l.push("s")
    a = same(a) + same(a)
    let mut d = if a.len > 1 { a } else { b }
    d.push("d")
    print(json.write([a, b, c, d, s.l]))
    print(json.write(both(1)))
    for n in 0..5 {
        let mut got = late(a, n) catch { Gone { l } -> l }
        got.push("+")
        a = if n == 3 { got } else { a }
        print(got.join(" "))
    }
    print(a.join(" "))
    let mut e = deep(5)
    e = deep(3) + e
    a.push(e[0])
    a += deep(2)
    print(a.join(" ") + e.join(" "))
    let mut t = if a.len > 0 { a[0] } else { "" }
    t += "!"
    print(t + a[0])
    PEP, <<<'TEXT'
    [["x1","x1"],["x1","y"],["c"],["x1","x1","d"],["x1","s"]]
    [{"l":["a1"],"t":"t"},{"l":["a1"],"t":"t"},{"l":["a1","b"],"t":"t"}]
    x1 x1 own0 +
    x1 x1 own1 +
    x1 x1 own2 +
    x1 x1 own3 e1 +
    x1 x1 own3 e1 + own4 e2 +
    x1 x1 own3 e1 +
    x1 x1 own3 e1 + d1 d1 d2d1 d2 d3 d1 d2 d3 d4 d5
    x1!x1

    TEXT);

// Results that stay where they were made, and parts of what a function was given.
modes('a result through several functions', <<<'PEP'
    struct R { name: string, tags: list<string> = [], of: map<string, string> = [], n: int = 0 }
    error No { why: string, r: R }
    fn one(r: R): R fails No { if r.n > 2 { fail No { why: "too many {r.n}", r } }
        R { ...r, n: r.n + 1 } }
    fn two(r: R): R fails No { one(r)? }
    fn three(r: R): R { two(R { ...r, of: ["k{r.n}": r.name] }) catch { No { why, r: was } -> R { name: why, tags: was.tags } } }
    fn tags(r: R): list<string> { r.tags }
    fn pushed(r: R, tag: string): R { let mut tags = r.tags
        tags.push(tag)
        R { ...r, tags } }
    fn arms(r: R, n: int): R { match n { 0 -> r, 1 -> three(r), 2 -> { let mut x = r
        x.name += "x"
        x }, 3 -> pushed(r, "p{n}"), _ -> { let big = "{n}".repeat(1000)
        R { name: big.slice(0, 3) } } } }
    fn at(all: list<R>, name: string): R? { for r in all { if r.name == name { return r } }
        none }
    fn late(r: R): string { let mut name = r.name
        defer { name = "changed{(1)}" }
        let was = name
        was }
    let mut r = R { name: "a{(1)}", tags: ["t{(1)}"] }
    let first = tags(r)
    let same = arms(r, 0)
    r.tags[0] = "new{(1)}"
    r.name = "b{(1)}"
    print(first[0] + same.name + same.tags[0] + r.name)
    for i in 0..5 {
        let was = r
        r = arms(r, i)
        r = three(r)
        print("{r.name} {r.tags.join(",")} {r.n} {json.write(r.of)} {was.n}")
    }
    let found = at([same, r], r.name)
    r = R { name: "gone" }
    print((found ?? r).name + late(same))
    let mut seen: list<string> = []
    for i in 0..3 { let t = tags(R { name: "n", tags: ["{i}", late(same)] })
        seen.push(t[0] + t[1]) }
    print(seen.join(" "))
    PEP, <<<'TEXT'
    t1a1t1b1
    b1 new1 1 {"k0":"b1"} 0
    b1 new1 3 {"k2":"b1"} 1
    too many 3 new1 0 {} 3
    too many 3 new1,p3 1 {"k0":"too many 3"} 0
    444  1 {"k0":"444"} 1
    444a1
    0a1 1a1 2a1

    TEXT);
// One function more around a result copies nothing: 32,000 bytes go into the text, and once into the variable.
modes('a result is not copied on its way', <<<'PEP'
    struct R { body: string, n: int = 0 }
    error No { n: int }
    fn one(n: int): R fails No { if n == 0 { fail No { n } }
        R { body: "x{n}".repeat(16000) } }
    fn two(n: int): R fails No { one(n)? }
    fn three(n: int): R { two(n) catch { No { n: was } -> R { body: "", n: was } } }
    fn four(n: int): R { R { ...three(n), n } }
    fn five(n: int): R { let made = four(n)
        if made.n > 5 { return made }
        R { ...made, n: made.n + 1 } }
    let r = five(3)
    print("{r.body.len} {r.n} {five(0).n}")
    PEP, "32000 4 1\n", 33_000);

// Mistakes while running.
foreach ([
    $errors . "print(1)\nprint(f(1)?)" => ["1\n", "test.pep:7:11  B { n: 7, t: x1, l: ... }\n", 1],
    $errors . "f(0)?" => ['', "test.pep:6:5  A\n", 1],
    $errors . "let x = f(0) catch { B -> 1 }?" => ['', "test.pep:6:30  A\n", 1],
    "error A\nif true { fail A }" => ['', "test.pep:2:11  A\n", 1],
] as $source => $expected) {
    same($source, $expected, program($source));
}
foreach ([
    "let a = [1]\nprint(a[1])" => "test.pep:2:8  There is no place 1 in this list, whose `len` is 1.\n",
    "let a = [1]\nprint(a[-1])" => "test.pep:2:8  There is no place -1 in this list, whose `len` is 1.\n",
    "let mut a = [[1]]\na[0][3] = 2" => "test.pep:2:5  There is no place 3 in this list, whose `len` is 1.\n",
] as $source => $expected) {
    same($source, ['', $expected, 1], program($source));
}

// A long-running program does not grow: the most memory it ever had, seen from outside.
$program = (new Compiler(<<<'PEP'
    struct User { name: string, tags: list<string> = [] }
    fn greet(user: User): string { "hello {user.name} {user.tags.len}" }
    let mut total = 0
    let mut last = User { name: "none" }
    for i in 0..300000 {
        let parts = "GET /users/{i} HTTP".split(" ")
        let mut user = User { name: parts[1], tags: parts }
        user.tags.push("x{i}")
        let old = last
        last = user
        total += greet(user).len + old.name.len
    }
    print(total)
    PEP, 'test.pep'))->compile();
// The same for lists and maps that change all the time, and strings out of other strings.
$lists = (new Compiler(<<<'PEP'
    let mut names: list<string> = []
    let mut of: map<int, list<string>> = []
    let mut total = 0
    for i in 0..300000 {
        names.insert(0, "a name that is long enough {i}")
        names += names.slice(0, 3)
        if names.len > 50 { names = names.unique().slice(-9).reversed() }
        names.remove(i % 5)
        let parts = "{i}:{names.len}".chars()
        (of[i % 7] ?? []) += parts + ["x{i}"]
        if (of[i % 7] ?? []) == parts || i % 90 == 0 { of = of.merged([i % 7: parts]) }
        if i % 400 == 0 { of.clear() }
        total += (names.first() ?? "").base64().len + "{i}".padLeft(9, "0").hex().len
    }
    print(total)
    PEP, 'test.pep'))->compile();
// And for functions that give back little of what they made, called for each item of a list.
$little = (new Compiler(<<<'PEP'
    struct Page { title: string, body: string }
    error No { page: Page }
    enum Found { Here { page: Page }, Two { first: string, second: string } }
    fn page(n: int): Page { Page { title: "t{n}", body: "body".repeat(5000) } }
    fn title(n: int): string { page(n).title }
    fn found(n: int): Found { let one = page(n)
        if n % 2 == 0 { Found.Here { page: one } } else { Found.Two { first: one.title, second: one.body } } }
    fn first(n: int): string { match found(n) { Here { page: one } -> one.title, Two { first } -> first } }
    fn failing(n: int): string fails No { if n % 3 > 0 { fail No { page: page(n) } }
        title(n) }
    fn told(n: int): string { failing(n) catch { No { page: one } -> one.title } }
    fn deep(n: int): string { if n == 0 { "end" } else { deep(n - 1) + "" } }
    let mut total = 0
    for i in 0..20 {
        let all = (0..500).map(fn(n) { title(n) + first(n) + told(n) })
        for one in all { total += one.len }
        total += deep(5000).len
    }
    print(total)
    PEP, 'test.pep'))->compile();
foreach (['' => $program, ' with lists' => $lists, ' with little of much' => $little] as $which => $program) {
    file_put_contents("{$directory}/steady", $program);
    chmod("{$directory}/steady", 0o700);
    $process = proc_open(["{$directory}/steady"], [1 => ['pipe', 'w']], $pipes);
    $pid = proc_get_status($process)['pid'];
    $status = "/proc/$pid/status";
    $guest = measuringGuest();
    $most = 0;
    while (preg_match('/^VmHWM:\s+(\d+)/m', $now = (string) @file_get_contents($status), $found) === 1) {
        // Until Linux has started the program, this is still a copy of PHP.
        if ($guest) {
            $most = max($most, guestResident($pid));
        } elseif (str_contains($now, "Name:\tsteady\n")) {
            $most = (int) $found[1];
        }
        usleep(2_000);
    }
    stream_get_contents($pipes[1]);
    proc_close($process);
    same('memory stays flat' . $which, true, $most > 0 && $most < ['' => 256, ' with lists' => 512, ' with little of much' => 1536][$which]);
}

// A failure in the middle of every kind of expression, after other parts of it are made.
modes('a failure in the middle', <<<'PEP'
    error Bad { t: string, l: list<string> }
    struct S { t: string, l: list<string> = [], o: string? = none }
    enum E { None, Two { a: string, b: list<string> } }
    fn t(n: int): string fails Bad { if n == 0 { fail Bad { t: "bad{n}", l: ["x{n}"] } }
        "t{n}" }
    fn l(n: int): list<string> fails Bad { ["l{n}", t(n)?] }
    fn join(a: list<string>, b: string, c: S): string { a.join(b) + c.t }
    fn try(k: int, a: string): string fails Bad {
        let mut s = S { t: a + "s", l: [a, "{k}"] }
        let mut all = [s]
        let mut m: map<string, list<string>> = ["a": [a]]
        let mut deep: map<int, map<string, S>> = []
        let mut v = [a, a + "v"]
        let mut o: list<string>? = none
        let mut e = E.Two { a: a, b: v }
        match k {
            0 -> { v.push(a + t(0)?) }
            1 -> { s = S { t: a + "1", l: [a + "2", t(0)?] } }
            2 -> { v = [a + "1", a + "2", t(0)?] }
            3 -> { print(join([a + "1"], a + "2", S { t: t(0)? })) }
            4 -> { m = [a + "1": [a + "2"], a + "3": l(0)?] }
            5 -> { m[a + "new"] = [a, t(0)?] }
            6 -> { m[t(0)?] = [a + "x"] }
            7 -> { (m[a + "k"] ?? l(0)?).push(a + "p") }
            8 -> { (m[t(0)?] ?? [a]).push(a + "p") }
            9 -> { (deep[1] ?? [a: S { t: t(0)? }])["q"] = S { t: a + "q", l: v } }
            10 -> { ((deep[1] ?? [])[a + "z"] ?? S { t: a, l: l(0)? }).l.push(a + "deep") }
            11 -> { ((deep[1] ?? [])[a + "z"] ?? S { t: a, l: l(0)? }).l = [a + "deep", a] }
            12 -> { (o ?? l(0)?).push(a + "o") }
            13 -> { all[0].l[l(0)?.len] = a + "i" }
            14 -> { all.push(S { t: a + "p", l: v, o: t(0)? }) }
            15 -> { e = E.Two { a: a + "e", b: l(0)? } }
            16 -> { print((a + "x,y").split(t(0)?).len) }
            17 -> { print("{a}{a + "1"}{t(0)?}") }
            18 -> { s.t += a + t(0)? }
            19 -> { ((deep[1] ?? [])[a + "z"] ?? S { t: a, l: l(0)? }).t += a + "more" }
            20 -> { v[0] = if a.len > 0 { a + t(0)? } else { a } }
            21 -> { return join(l(1)?, a + "r", S { t: t(0)?, l: v }) }
            22 -> { v = l(0) catch { Bad { l } -> [l[0], t(0)?] } }
            23 -> { for x in [a + "f", t(0)?] { print(x) } }
            24 -> { fail Bad { t: a + "1", l: [a, t(0)?] } }
            25 -> { (m["g"] ?? [t(0)?]).push(s.t) }
            26 -> { (m["g"] ?? [t(0)?]).push(v[0]) }
            _ -> { v.push("fine") }
        }
        match e { Two { a: x } -> x + v[0] + s.t, _ -> "" }
    }
    for k in 0..28 { print("{k} " + try(k, "a{k}") catch { Bad { t, l } -> t + l[0] }) }
    PEP, implode('', array_map(static fn(int $i): string => "{$i} bad0x0\n", range(0, 26))) . "27 a27a27a27s\n");

// The same for every way to put something in a list after a `??`.
modes('a failure while something waits to go in a list', <<<'PEP'
    error Bad
    fn f(n: int): list<string> fails Bad { if n == 0 { fail Bad }
        ["f"] }
    fn g(k: int, n: int, a: string): int fails Bad {
        let mut m: map<int, list<string>> = []
        let mut more = [a + "1", a + "2"]
        if k == 0 { (m[1] ?? f(n)?).insert(0, a + "!") }
        if k == 1 { (m[1] ?? f(n)?) += [a + "!", a] }
        if k == 2 { (m[1] ?? f(n)?) += more }
        if k == 3 { (m[1] ?? f(n)?).push(a + "!") }
        if k == 4 { (m[1] ?? f(n)?).clear() }
        (m[1] ?? []).len
    }
    for k in 0..5 { print("{g(k, 0, "a{k}") catch { _ -> -1 }} {g(k, 1, "a{k}") catch { _ -> -1 }}") }
    PEP, "-1 2\n-1 3\n-1 3\n-1 2\n-1 0\n");

// A value that holds the one before several times holds copies, so each round makes it larger by that much. What fits is the same in
// every mode. What does not is a mistake that says so, never another value.
$grown = static fn(int $rounds): string => <<<PEP
    struct Held { all: list<fn(): string> }
    fn grown(rounds: int): string {
        let mut held = Held { all: [] }
        for i in 0..rounds {
            let f = fn(): string { "{i}" + if held.all.len > 0 { held.all[i % 5]() } else { "" } }
            held = Held { all: [f, f, f, f, f] }
        }
        held.all[4]()
    }
    match async.attempt(fn() { grown({$rounds}) }) { Done { value } -> print(value), Mistake { message } -> print(message) }
    print("goes on")
    PEP;
modes('a value that holds itself five times', $grown(6), "543210\ngoes on\n");
same('a value that holds itself five times, too often', ["There is not enough memory.\ngoes on\n", '', 0], program($grown(12)));

// A function with more values than the reserve of the stack has room for, called at every depth near its end: each time it either
// runs or says that there are too many calls, and never takes its values first and then finds no stack to say so.
$values = implode('', array_map(static fn(int $i): string => "    let v{$i} = leaf(n + {$i})\n", range(0, 9499)));
$sum = implode('', array_map(static fn(int $i): string => "    s += v{$i}\n", range(0, 9499)));
same('a very large function at the end of the stack', ["ok\n", '', 0], program(<<<PEP
    fn leaf(x: int): int { x + 1 }
    fn big(n: int): int {
    {$values}    let mut s = leaf(n)
    {$sum}    s
    }
    fn rec(d: int): int {
        if d == 0 { return big(1) }
        rec(d - 1) + 1
    }
    // The last depth that still runs, and then each of the 600 after it: there the values of `big` no longer fit.
    let mut low = 1
    let mut high = 4000000
    while high - low > 1 {
        let depth = (low + high) / 2
        match async.attempt(fn() { rec(depth) }) {
            Done { value } -> { low = depth }
            Mistake { message } -> { high = depth }
        }
    }
    let mut other = 0
    for depth in low + 1..low + 600 {
        match async.attempt(fn() { rec(depth) }) {
            Done { value } -> { other += 1 }
            Mistake { message } -> { if message != "Too many calls inside each other." { other += 1 } }
        }
    }
    print(if low > 1000 && other == 0 { "ok" } else { "{low} {other}" })
    PEP));

// A struct in a struct in a struct, written as JSON at the very end of the memory of a piece: it stops there, and writes nothing into
// what belongs to the piece beside it.
$fields = implode('', array_map(static fn(int $i): string => "    field_long_name_{$i}: int = 1234567890\n", range(0, 39)));
[$output, $errors, $status] = program(<<<PEP
    struct Node {
    {$fields}    next: Node? = none
    }
    let t1 = async.start(fn() {
        time.sleep(0.05)
        "ok"
    })
    let t2 = async.start(fn() {
        let mut x = Node {}
        for _ in 0..1500 { x = Node { next: x } }
        let pad = "a".repeat(268000000)
        let j = json.write(x)
        j.len + pad.len
    })
    print(async.wait(t1))
    PEP);
same('JSON of structs in each other at the end of the memory', [true, 1], [str_contains($errors, 'There is not enough memory.'), $status]);

// The same with 9,000 numbers in one text: they do not look at the limit themselves, so the text does between them.
$numbers = str_repeat('{n}', 9000);
same('a text of many numbers at the end of the memory', ["r1=80030 r2=There is not enough memory.\n", '', 0], program(<<<PEP
    fn hold(d: int, a: int, b: int): int {
        if d == 0 {
            time.sleep(0.05)
            return a + b
        }
        hold(d - 1, a + 1, b + 2) + 1
    }
    let t1 = async.start(fn() { hold(20000, 10, 20) })
    let t2 = async.start(fn() {
        let n = 1234567890123456789
        let pad = "a".repeat(268368000)
        let out = async.attempt(fn() {
            let s = "{$numbers}"
            s.len
        })
        match out {
            Done { value } -> "{value} {pad.len}"
            Mistake { message } -> message
        }
    })
    let r2 = async.wait(t2)
    let r1 = async.wait(t1)
    print("r1={r1} r2={r2}")
    PEP));

