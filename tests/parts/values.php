<?php

declare(strict_types=1);

// Values that may be missing, enums, `match`, and what texts and lists can do.

use Pep\Compiler;

require __DIR__ . '/../support.php';

$shape = "enum Shape {\n Box { w: int, h: int = 2 }\n Label { text: string, tags: list<string> = [] }\n Group { of: list<Shape> }\n Empty\n}\n";
$status = "enum Status { Open, Done, Late }\n";
$todo = $status . "struct Todo { title: string, note: string? = none, count: int? = none, status: Status = Status.Open }\n";
foreach ([
    // Missing values.
    'there or not' => ["fn f(n: int): string? { if n > 1 { return \"n{n}\" }\n none }\nfor i in 0..4 { print(f(i) ?? \"no\") }", "no\nno\nn2\nn3\n"],
    'a number that is 0 is there' => ["fn f(n: int): int? { if n < 0 { none } else { n } }\nprint(f(-1) ?? 7)\nprint(f(0) ?? 7)\nlet x: bool? = false\nprint(x ?? true)\nprint(x == none)", "7\n0\nfalse\nfalse\n"],
    'if let' => ["fn f(n: int): string? { if n > 1 { \"n{n}\" } else { none } }\nfor i in 1..3 { if let x = f(i) { print(x) } else { print(\"-\") } }\nlet y = if let x = f(5) { x.len } else { 0 }\nprint(y)", "-\nn2\n2\n"],
    'the other side only when needed' => ["fn say(n: int): int { print(n)\n n }\nlet a: int? = 1\nlet b: int? = none\nprint(a ?? say(5))\nprint(b ?? say(6))", "1\n6\n6\n"],
    'leave with ??' => ["fn f(x: int?): int { let n = x ?? return -1\n n * 2 }\nprint(f(4))\nprint(f(none))\nfor i in 0..4 { let s = [\"a\", \"b\"].get(i * 2 - 1) ?? continue\n print(s) }", "8\n-1\nb\n"],
    'fail with ??' => ["error Missing { id: int }\nfn f(x: string?): string fails Missing { x ?? fail Missing { id: 5 } }\nprint(f(\"a\") catch { _ -> \"none\" })\nprint(f(none) catch { Missing { id } -> \"{id}\" })", "a\n5\n"],
    'a block after ??' => ["error Gone { why: string }\nfn f(x: string?): string fails Gone {\n let y = x ?? {\n  let made = \"made {(1)}\"\n  if made.len < 3 { return made }\n  fail Gone { why: made }\n }\n y + \"!\"\n}\nprint(f(\"a\") catch { _ -> \"\" })\nprint(f(none) catch { Gone { why } -> why })\nlet a: string? = none\nprint([a ?? { \"b\" }, a ?? { let mut c = \"c\"\n c += \"{(2)}\"\n c }].join(\" \"))\nfor i in 0..3 { print(a ?? { if i == 1 { continue }\n \"{i}\" }) }\nlet d: string? = a ?? { print(\"none\")\n none }\nif d == none && (a ?? { \"\" }) == \"\" { print(5) }", "a!\nmade 1\nb c2\n0\n2\nnone\n5\n"],
    'a block after ?? that changes the map it is for' => ["let mut m: map<string, list<string>> = []\nlet mut k = \"a\"\nfor i in 0..2 { (m[k] ?? { for c in \"bcdefghij\".chars() { m[c] = [c] }\n k = \"z\"\n [\"first\"] }).push(\"{i}\") }\nlet mut l: list<string>? = none\n(l ?? { l = [\"x{(1)}\"]\n [\"y\"] }).push(\"z\")\nprint(\"{m.len} {(m[\"a\"] ?? []).join(\",\")} {(m[\"z\"] ?? []).join(\",\")} {(l ?? []).join(\",\")}\")\nlet mut n: list<list<string>?> = [none]\nlet mut o: int? = none\n(o ?? { o = 4\n 5 }) += 1\n(n[0] ?? { for i in 0..99 { n.push(none) }\n [\"q\"] }).push(\"r\")\nprint(\"{n.len} {(n[0] ?? []).join(\"\")} {o ?? 0}\")\nlet mut p: list<string>? = none\n(p ?? { p = [\"p{(1)}\"]\n p ?? [] }).push(\"q\")\nprint((p ?? []).join(\"\"))", "11 first,0 first,1 y,z\n100 qr 6\np1q\n"],
    'one after the other' => ["let a: string? = none\nlet b: string? = \"b{(1)}\"\nprint(a ?? b ?? \"c\")\nprint(a ?? a ?? \"c\")", "b1\nc\n"],
    'a variable that comes and goes' => ["let mut s: string? = none\nfor i in 0..5 { s = if i % 2 == 0 { \"s{i}\" } else { none }\n print(s ?? \"-\") }\ns = none\nprint(s == none)\nlet mut n: int? = 5\nn = (n ?? 0) + 1\nprint(n ?? 0)\nn = none\nprint(n != none)", "s0\n-\ns2\n-\ns4\ntrue\n6\nfalse\n"],
    'in a struct' => [$todo . "let mut t = Todo { title: \"a\" }\nlet old = t\nt.note = \"n{(1)}\"\nt.count = 3\nt.status = Status.Late\nprint(\"{old.note ?? \"-\"} {old.count ?? 0} {old.status} {t.note ?? \"-\"} {t.count ?? 0} {t.status}\")\nt.note = none\nprint(t.note ?? \"gone\")", "- 0 Open n1 3 Late\ngone\n"],
    'a chain of itself' => ["struct Node { n: int, next: Node? = none }\nlet mut root: Node? = none\nfor i in 0..5 { root = Node { n: i, next: root } }\nlet mut at = root\nlet mut sum = \"\"\nwhile true { let node = at ?? break\n sum += \"{node.n}\"\n at = node.next }\nprint(sum)", "43210\n"],
    'a list of those' => ["let mut l: list<string?> = [\"a\", none, \"c{(1)}\"]\nl.push(none)\nl[0] = none\nfor x in l { print(x ?? \"-\") }\nlet m: list<int?> = [1, none, 0]\nfor x in m { print(x ?? -1) }", "-\n-\nc1\n-\n1\n-1\n0\n"],
    'a list that may be missing' => ["fn f(n: int): list<string>? { if n == 0 { return none }\n [\"x{n}\"] }\nprint((f(1) ?? [\"\"])[0])\nprint((f(0) ?? []).len)", "x1\n0\n"],
    'a parameter' => ["fn f(a: string?, b: int?): string { (a ?? \"-\") + \"{b ?? 0}\" }\nprint(f(none, none) + f(\"x\", 5))", "-0x5\n"],
    'kept after what it came from' => ["let mut l = [\"a{(1)}\", \"b{(2)}\"]\nlet x = l.get(1)\nlet y = l.pop()\nl = []\nprint((x ?? \"-\") + (y ?? \"-\"))\nprint(l.pop() ?? \"empty\")", "b2b2\nempty\n"],
    'a failure and a missing value' => ["error A\nfn f(n: int): string? fails A { if n == 0 { fail A }\n if n == 1 { return none }\n \"x{n}\" }\nfor i in 0..3 { print(f(i) catch { A -> \"failed\" } ?? \"none\") }", "failed\nnone\nx2\n"],
    'put into one that may be missing' => ["error A\nfn f(n: int): int fails A { if n == 0 { fail A }\n n }\nfn g(n: int): int? fails A { let x: int? = f(n)?\n x }\nlet a: int? = f(1) catch { A -> none }\nlet b: int? = f(0) catch { A -> none }\nprint((a ?? 9) * 10 + (b ?? 9))\nprint((g(3) catch { _ -> 8 }) ?? 0)", "19\n3\n"],

    // Enums.
    'the names of an enum' => [$status . "for s in [Status.Open, Status.Done, Status.Late] { print(s)\n print(\"<{s}>\") }\nprint(Status.Open == Status.Open)\nlet a = Status.Done\nprint(a == Status.Open || a != Status.Done)", "Open\n<Open>\nDone\n<Done>\nLate\n<Late>\ntrue\nfalse\n"],
    'an enum with data' => [$shape . "fn say(s: Shape): string { match s { Box { w, h } -> \"{w}x{h}\", Label { text, tags } -> text + \"{tags.len}\", Group { of } -> { let mut out = \"(\"\n for x in of { out += say(x) + \" \" }\n out + \")\" }, Empty -> \"-\" } }\nlet mut all = [Shape.Box { w: 1 }, Shape.Label { text: \"l{(1)}\", tags: [\"a\", \"b\"] }, Shape.Empty]\nall.push(Shape.Group { of: all })\nlet g = Shape.Group { of: all }\nall[0] = Shape.Empty\nall = []\nprint(say(g))", "(1x2 l12 - (1x2 l12 - ) )\n"],
    'a variable of an enum' => [$shape . "let mut s = Shape.Empty\nfor i in 0..4 { s = match s { Empty -> Shape.Box { w: i }, Box { w } -> Shape.Label { text: \"w{w}\" }, Label { text } -> Shape.Group { of: [s, Shape.Label { text: text + \"!\" }] }, _ -> Shape.Empty } }\nprint(match s { Empty -> \"empty\", _ -> \"other\" })", "empty\n"],
    'a part of an enum outlives it' => [$shape . "let mut s = Shape.Label { text: \"a{(1)}\", tags: [\"t{(2)}\"] }\nlet t = match s { Label { text, tags } -> { s = Shape.Empty\n tags[0] + text }, _ -> \"\" }\nprint(t)\nprint(match s { Empty -> 1, _ -> 2 })", "t2a1\n1\n"],
    'match goes on what was' => [$status . "let mut s = Status.Open\nmatch s { Open -> { s = Status.Done\n print(s) }, Done -> print(\"wrong\"), Late -> {} }\nprint(s)", "Done\nDone\n"],

    'a variant and then a block' => [$status . "let s = Status.Open\nif s == Status.Open { print(1) }\nif s != Status.Open { }\nwhile s == Status.Late {\n print(2)\n}\nfn f(): int {\n if Status.Done == Status.Open { return 1 }\n 2\n}\nprint(f())", "1\n2\n"],
    'an enum and a struct in each other' => ["struct S { e: E, n: int }\nenum E { End, More { s: S } }\nlet s = S { e: E.More { s: S { e: E.End, n: 1 } }, n: 2 }\nprint(s.n + match s.e { End -> 0, More { s: inner } -> inner.n * 10 })", "12\n"],

    // One that is read while the program runs has to last as long as one that is written in it.
    'an enum out of JSON' => ["enum S { A, B, C }\nstruct R { s: S, m: S?, l: list<S> }\nfn f(i: int): R { let t = [\"A\", \"B\", \"C\"][i % 3]\n json.read(\"\\{\\\"s\\\":\\\"{t}\\\",\\\"m\\\":\\\"{t}\\\",\\\"l\\\":[\\\"{t}\\\",\\\"B\\\"]\\}\") catch { _ -> R { s: S.A, m: none, l: [] } } }\nlet mut all: list<R> = []\nlet mut last = S.A\nfor i in 0..4 { let r = f(i)\n all.push(r)\n last = r.s }\nlet mut other = \"\"\nfor i in 0..50 { other += \"x{i}\" }\nprint(json.write(all))\nprint(\"{last} {other.len}\")", '[' . implode(',', array_map(static fn(string $t): string => "{\"s\":\"{$t}\",\"m\":\"{$t}\",\"l\":[\"{$t}\",\"B\"]}", ['A', 'B', 'C', 'A'])) . "]\nA 140\n"],

    // Match.
    'match numbers' => ["for i in -1..5 { print(match i { 0 -> \"zero\", 1 | 2 -> \"few\", -1 -> \"less\", _ -> \"many\" }) }", "less\nzero\nfew\nfew\nmany\nmany\n"],
    'match texts' => ["for s in [\"a\", \"bc\", \"\", \"x\"] { match s { \"a\" | \"bc\" -> print(1), \"\" -> print(2), _ -> print(s) } }", "1\n1\n2\nx\n"],
    'match truth' => ["for i in 0..2 { print(match i == 1 { true -> \"yes\", false -> \"no\" }) }", "no\nyes\n"],
    'match lists' => ["for p in [\"/\", \"/todos\", \"/todos/5\", \"/todos/5/x\", \"/a/5\"] { print(match p.split(\"/\") { [\"\", \"\"] -> \"home\", [_, \"todos\"] -> \"all\", [\"\", \"todos\", id] -> \"one {id}\", [_, _, _, last] -> last, _ -> \"none\" }) }", "home\nall\none 5\nx\nnone\n"],
    'match leaves a loop' => ["let mut out = \"\"\nfor i in 0..9 { let t = \"{i}\"\n out += match i { 1 | 3 -> continue, 6 -> break, _ -> t } }\nprint(out)\nfn f(n: int): string { match n { 0 -> return \"zero\", _ -> {} }\n \"other\" }\nprint(f(0) + f(1))", "0245\nzeroother\n"],
    'match numbers in a list' => ["for l in [[1, 2], [1, 3], [2], []] { print(match l { [1, 2] -> 0, [1, n] -> n, [n] -> n * 10, _ -> -1 }) }", "0\n3\n20\n-1\n"],

    // Texts and lists.
    'parts of a text' => ["let s = \" Hello, World \"\nprint(\"<{s.trim()}>\")\nprint(s.contains(\"lo, W\"))\nprint(s.contains(\"\"))\nprint(\"\".contains(\"a\"))\nprint(s.trim().startsWith(\"Hell\") && !s.startsWith(\"Hell\"))\nprint(s.trim().endsWith(\"World\") && !s.endsWith(\"World\"))\nprint(s.lower() + s.upper())\nprint(\"a-b--c\".replace(\"-\", \"+++\"))\nprint(\"aaa\".replace(\"aa\", \"\"))\nprint(\"abc\".replace(\"\", \"x\"))", "<Hello, World>\ntrue\ntrue\nfalse\ntrue\ntrue\n hello, world  HELLO, WORLD \na+++b++++++c\na\nabc\n"],
    'a text as a number' => ["for s in [\"0\", \"-0\", \"007\", \"12\", \"-5\", \"\", \"-\", \"+1\", \" 1\", \"1 \", \"1.0\", \"1e3\", \"9223372036854775807\", \"9223372036854775808\", \"-9223372036854775808\", \"-9223372036854775809\", \"99999999999999999999\"] { if let n = s.toInt() { print(n) } else { print(\"no\") } }", "0\n0\n7\n12\n-5\nno\nno\nno\nno\nno\nno\nno\n9223372036854775807\nno\n-9223372036854775808\nno\nno\n"],
    'join' => ["print([\"a\", \"b\", \"c\"].join(\", \"))\nprint([\"a\"].join(\", \"))\nlet none1: list<string> = []\nprint(\"<{none1.join(\"x\")}>\")\nprint(\"a b c\".split(\" \").join(\"\"))", "a, b, c\na\n<>\nabc\n"],
    'get' => ["let l = [10, 0, 30]\nprint(l.get(1) ?? -1)\nprint(l.get(3) ?? -1)\nprint(l.get(-1) ?? -1)\nlet n = [[1], [2, 3]]\nprint((n.get(1) ?? []).len)", "0\n-1\n-1\n2\n"],
    'pop' => ["let mut l: list<int> = []\nfor i in 0..100 { l.push(i) }\nlet mut sum = 0\nwhile l.len > 0 { sum += l.pop() ?? 0\n if l.len % 10 == 5 { l.push(1000)\n sum -= l.pop() ?? 0 } }\nprint(sum)\nprint(l.pop() == none)\nstruct P { l: list<string> }\nlet mut p = P { l: [\"a{(1)}\", \"b{(1)}\"] }\nlet q = p\nlet x = p.l.pop()\nprint((x ?? \"\") + \"{p.l.len}{q.l.len}\")\nlet mut deep = [[\"a\"], [\"b\", \"c\"]]\nlet c = deep[1].pop() ?? \"\"\nprint(c + \"{deep[1].len}\")\nlet row = deep.pop() ?? []\nprint(row.len + deep.len)", null],
    'JSON' => [$todo . "let t: Todo = json.read(\"\\{\\\"title\\\":\\\"a\\\",\\\"count\\\":0,\\\"status\\\":\\\"Late\\\",\\\"note\\\":null\\}\")?\nprint(json.write(t))\nprint(t.note == none && t.count != none)\nlet all: list<int?> = json.read(\"[1,null,0]\")?\nprint(json.write(all))\nlet n: list<Todo?> = json.read(\"[null,\\{\\\"title\\\":\\\"n\\\"\\}]\")?\nprint(json.write(n))\nfn last() {\nlet s: Todo = json.read(\"\\{\\\"title\\\":\\\"\\\",\\\"status\\\":\\\"late\\\"\\}\") catch { json.Invalid { field, problem } -> { print(field + \" \" + problem)\n return } }\nprint(s.title)\n}\nlast()", "{\"title\":\"a\",\"note\":null,\"count\":0,\"status\":\"Late\"}\ntrue\n[1,null,0]\n[null,{\"title\":\"n\",\"note\":null,\"count\":null,\"status\":\"Open\"}]\nstatus is none of Open, Done, Late\n"],

    'fields on their own lines' => ["struct P { x: int, y: string, z: int = 3 }\nlet p = P {\n  x: 1 +\n    2\n  y: \"a\"\n\n  z: 5, }\nprint(\"{p.x}{p.y}{p.z}\")", "3a5\n"],

    // Maps.
    'a map' => ["let mut m = [\"b\": 1, \"a\": 2, \"b\": 3]\nprint(\"{m.len} {m[\"b\"] ?? 0} {m[\"c\"] ?? 9} {m.has(\"a\")} {m.has(\"c\")}\")\nm[\"c\"] = 4\nlet old = m\nm[\"a\"] = 5\nprint(m.remove(\"b\") ?? 0)\nprint(m.remove(\"b\") ?? 0)\nm[\"b\"] = 6\nfor k, v in m { print(\"{k}{v}\") }\nfor k, v in old { print(\"{k}{v}\") }\nprint(m.keys().join(\"\"))\nprint(m.values()[1])", "2 3 9 true false\n3\n0\na5\nc4\nb6\nb3\na2\nc4\nacb\n4\n"],
    'an empty map' => ["let mut m: map<string, int> = []\nprint(m.len)\nfor k, v in m { print(k) }\nprint(m.remove(\"a\") == none)\nlet mut n = m\nn[\"\"] = 1\nprint(\"{m.len}{n.len}{n[\"\"] ?? 0}\")\nn.remove(\"\")\nprint(n.keys().len)\nfn f(): map<int, string> { [] }\nprint(f().len)", "0\ntrue\n011\n0\n0\n"],
    'a map with numbers as keys' => ["let mut m: map<int, int> = []\nfor i in -500..500 { m[i * 7919] = i }\nm[-9223372036854775808] = 1\nm[9223372036854775807] = 2\nlet mut sum = 0\nfor i in -500..500 { sum += m[i * 7919] ?? 100000 }\nprint(\"{m.len} {sum} {m[-9223372036854775808] ?? 0} {m[9223372036854775807] ?? 0} {m[1] ?? 0}\")\nfor i in -500..490 { m.remove(i * 7919) }\nfor k, v in m { print(v) }", "1002 -500 1 2 0\n490\n491\n492\n493\n494\n495\n496\n497\n498\n499\n1\n2\n"],
    'keys of every length' => ["let mut m: map<string, int> = []\nlet mut key = \"\"\nfor i in 0..80 { m[key] = i\n key += \"k\" }\nkey = \"\"\nlet mut right = 0\nfor i in 0..80 { if (m[key] ?? -1) == i { right += 1 }\n key += \"k\" }\nprint(\"{m.len} {right}\")", "80 80\n"],
    'change in a map' => ["let mut counts: map<string, int> = []\nfor w in \"a b a c b a\".split(\" \") { (counts[w] ?? 0) += 1 }\nprint(json.write(counts))\nlet mut groups: map<int, list<string>> = []\nfor w in [\"x\", \"yy\", \"z\"] { (groups[w.len] ?? []).push(w) }\nprint(json.write(groups))\nstruct U { name: string, tags: map<string, bool> }\nlet mut users = [\"dau\": U { name: \"Dau\", tags: [] }]\nfn change(users: map<string, U>, id: string): string { let mut all = users\n (all[id] ?? return \"nobody\").name += \"!\"\n (all[id] ?? return \"never\").tags[\"new\"] = true\n json.write(all) }\nprint(change(users, \"dau\"))\nprint(change(users, \"bang\"))\nprint(json.write(users))", "{\"a\":3,\"b\":2,\"c\":1}\n{\"1\":[\"x\",\"z\"],\"2\":[\"yy\"]}\n{\"dau\":{\"name\":\"Dau!\",\"tags\":{\"new\":true}}}\nnobody\n{\"dau\":{\"name\":\"Dau\",\"tags\":{}}}\n"],
    'what comes there changes the map' => ["let mut m: map<string, list<string>> = [\"a\": [\"1\"]]\n(m[\"b\"] ?? if true { for i in 0..50 { m[\"k{i}\"] = [\"v{i}\"] }\n [\"d{(1)}\"] } else { [] }).push(\"e\")\nprint((m[\"b\"] ?? []).join(\",\"))\nprint(\"{m.len} {(m[\"k49\"] ?? [\"\"])[0]}\")", null],
    'maps in maps' => ["let mut m: map<string, map<string, int>> = []\n(m[\"a\"] ?? [])[\"x\"] = 1\n(m[\"a\"] ?? [])[\"y\"] = 2\n((m[\"b\"] ?? [])[\"z\"] ?? 40) += 2\nlet copy = m\n(m[\"a\"] ?? []).remove(\"x\")\nprint(json.write(m) + json.write(copy))\nprint((m[\"b\"] ?? [])[\"z\"] ?? 0)", "{\"a\":{\"y\":2},\"b\":{\"z\":42}}{\"a\":{\"x\":1,\"y\":2},\"b\":{\"z\":42}}\n42\n"],
    'change a map in its own loop' => ["let mut m = [\"a\": \"1\", \"b\": \"2\", \"c\": \"3\"]\nfor k, v in m { m.remove(k)\n m[v] = k + v\n for i in 0..9 { m[\"{v}{i}\"] = \"x\" }\n print(k + v) }\nprint(m.len)\nprint((m[\"1\"] ?? \"\") + (m[\"2\"] ?? \"\"))", "a1\nb2\nc3\n30\na1b2\n"],
    'a map that comes and goes' => ["let mut m: map<string, string> = []\nfor i in 0..5000 { m[\"k{i}\"] = \"v{i}\"\n if i >= 3 { m.remove(\"k{i - 3}\") } }\nprint(\"{m.len} \" + m.keys().join(\" \") + \" \" + m.values().join(\" \"))", "3 k4997 k4998 k4999 v4997 v4998 v4999\n"],
    'a map takes a key from itself' => ["let mut m = [\"a{(1)}\": \"b{(1)}\"]\nlet v = m[\"a1\"] ?? \"\"\nm[v] = v\nm[m[\"b1\"] ?? \"\"] = \"c\"\nfor i in 0..20 { m[m[\"b1\"] ?? \"\"] = m[\"a1\"] ?? \"\"\n m[\"x{i}\"] = v }\nprint(\"{m.len} {m[\"b1\"] ?? \"-\"} {v}\")", null],
    'may be missing in a map' => ["let mut m: map<string, string?> = [\"a\": none, \"b\": \"x\"]\nprint(\"{m[\"a\"] ?? \"-\"} {m[\"b\"] ?? \"-\"} {m[\"c\"] ?? \"-\"} {m.has(\"a\")} {m.has(\"c\")}\")\nm[\"b\"] = none\nprint(json.write(m))", "- x - true false\n{\"a\":null,\"b\":null}\n"],
    'change what may be missing' => ["struct T { note: string? = none, n: int? = none, tags: list<string>? = none }\nlet mut t = T { }\nlet old = t\n(t.note ?? \"a\") += \"b\"\n(t.note ?? \"a\") += \"c\"\n(t.n ?? 5) += 1\n(t.n ?? 5) += 1\n(t.tags ?? []).push(\"x{(1)}\")\n(t.tags ?? []).push(\"y\")\nprint(json.write(t) + json.write(old))\nlet mut n: int? = none\n(n ?? 1) *= 3\n(n ?? 1) *= 3\nprint(n ?? 0)\nlet mut l: list<string>? = none\n(l ?? [\"0\"]).push(\"z\")\nprint((l ?? []).join(\"\"))", "{\"note\":\"abc\",\"n\":7,\"tags\":[\"x1\",\"y\"]}{\"note\":null,\"n\":null,\"tags\":null}\n9\n0z\n"],
    'the place in a list' => ["for i, s in [\"a\", \"b\"] { print(\"{i}{s}\") }", "0a\n1b\n"],
    'a map out of a function' => ["fn index(words: list<string>): map<string, list<int>> { let mut m: map<string, list<int>> = []\n for i, w in words { (m[w] ?? []).push(i) }\n m }\nlet m = index(\"a b a c a\".split(\" \"))\nfor w, places in m { print(\"{w} {places.len} {places[places.len - 1]}\") }", "a 3 4\nb 1 1\nc 1 3\n"],
    'JSON of maps' => ["let m: map<int, string> = json.read(\"\\{\\\"5\\\":\\\"a\\\",\\\"-3\\\":\\\"b\\\"\\}\")?\nprint((m[-3] ?? \"\") + json.write(m))\nfn bad(text: string) { let x: map<int, list<int>> = json.read(text) catch { json.Invalid { field, problem } -> { print(field + \" \" + problem)\n return } }\n print(json.write(x)) }\nbad(\"\\{\\\"1\\\":[1],\\\"a\\\":[]\\}\")\nbad(\"\\{\\\"1\\\":[1,true]\\}\")\nbad(\"[]\")\nbad(\"\\{\\}\")\nbad(\"\\{\\\"1\\\":[1],\")\nlet k: map<string, int> = json.read(\"\\{\\\"a\\\\n\\\\u00e9\\\":1\\}\")?\nprint(json.write(k))", "b{\"5\":\"a\",\"-3\":\"b\"}\na needs a whole number as its name\n1[1] needs a whole number\n needs an object\n{}\n needs a name in quotes for each field\n{\"a\\né\":1}\n"],
] as $name => [$source, $expected]) {
    $expected ??= ['what comes there changes the map' => "d1,e\n52 v49\n", 'a map takes a key from itself' => "23 c b1\n"][$name] ?? null;
    if ($name === 'pop') {
        $l = range(0, 99);
        for ($sum = 0; $l !== [];) {
            $sum += array_pop($l);
            $sum -= count($l) % 10 === 5 ? 1000 : 0;
        }
        $expected = "{$sum}\ntrue\nb112\nc1\n2\n";
    }
    modes($name, $source, $expected);
}

// Values deep inside each other are moved and not copied, and what is too deep ends the program with a message.
$node = "struct Node { n: int, next: Node? = none }\n";
$list = "struct Many { inside: list<Many> = [] }\n";
foreach ([
    'a chain in a variable' => [$node . "let mut root = Node { n: 0 }\nfor i in 0..100000 { root = Node { n: i, next: root } }\nprint(root.n)", "99999\n"],
    'a chain in a function' => [$node . "fn make(n: int): Node? { let mut root: Node? = none\n for i in 0..n { let next = Node { n: i, next: root }\n root = next }\n root }\nprint(if make(50000) == none { 0 } else { 1 })", "1\n"],
    'lists in lists' => [$list . "let mut root = Many { }\nfor i in 0..100000 { let mut next: list<Many> = []\n next.push(root)\n root = Many { inside: next } }\nprint(root.inside.len)", "1\n"],
] as $name => [$source, $expected]) {
    same($name, [$expected, '', 0], program($source));
}
foreach ([
    'keep' => "let copy = root\nlet mut other = copy\nother = Node { n: 1 }",
    'write' => 'print(json.write(root).len)',
    'free' => '',
] as $name => $rest) {
    [, $errors, $code] = program($node . "let mut root = Node { n: 0 }\nfor i in 0..3000000 { root = Node { n: i, next: root } }\n{$rest}");
    same("too deep to {$name}", ["test.pep  A value is nested too deeply.\n", 1], [$errors, $code]);
}

// Random texts, against PHP.
$random = static function (): string {
    $text = '';
    for ($i = [0, 1, 3, 8, 30][mt_rand(0, 4)]; $i > 0; $i--) {
        $text .= ['a', 'b', 'ab', 'A', 'Z', ' ', "\t", "\n", '-', ',', 'é', 'É', '0', '7', '@', '[', '`', '{'][mt_rand(0, 17)];
    }

    return $text;
};
$source = $expected = '';
$write = static fn(string $text): string => '"' . strtr($text, ['{' => '\\{', "\n" => '\\n', "\t" => '\\t']) . '"';
for ($i = 0; $i < 400; $i++) {
    [$a, $b, $c] = [$random(), mt_rand(0, 1) ? ['a', 'b', 'ab', ' ', '-', ''][mt_rand(0, 5)] : $random(), $random()];
    if ($a !== '' && mt_rand(0, 2) === 0) {
        // One that is there.
        $b = mb_substr($a, mt_rand(0, mb_strlen($a) - 1), mt_rand(1, 3));
    }
    [$x, $y, $z] = [$write($a), $write($b), $write($c)];
    $source .= "print(\"<{({$x}).trim()}|{({$x}).lower()}|{({$x}).upper()}|{({$x}).replace({$y}, {$z})}|{({$x}).contains({$y})}|{({$x}).startsWith({$y})}|{({$x}).endsWith({$y})}|{({$x}.split({$y})).join({$z})}|{({$x}).toInt() ?? 5}>\")\n";
    $number = preg_match('/^-?[0-9]{1,18}$/D', $a) === 1 ? (int) $a : (preg_match('/^-?[0-9]+$/D', $a) === 1 ? null : 5);
    if ($number === null) {
        $source = substr($source, 0, (int) strrpos(rtrim($source), "\n") + 1);
        continue;
    }
    $show = static fn(bool $is): string => $is ? 'true' : 'false';
    $expected .= '<' . trim($a, " \t\n\v\f\r") . '|' . strtolower($a) . '|' . strtoupper($a) . '|' . str_replace($b, $c, $a) . "|{$show(str_contains($a, $b))}|{$show(str_starts_with($a, $b))}|{$show(str_ends_with($a, $b))}|" . ($b === '' ? $a : str_replace($b, $c, $a)) . "|{$number}>\n";
}
same('random texts', [$expected, '', 0], program($source));

// Texts of digits of any length, against what the twins of random programs do.
eval('namespace Twin; ' . TO_INT);
$source = $expected = '';
foreach (['', '-', '0', '00', '7', '007', '9223372036854775807', '9223372036854775808', '9223372036854775809'] as $end) {
    foreach (['', '-'] as $sign) {
        foreach (['0' => 400, '8' => 1, '89' => 10, '9' => 308, '1' => 309, '98' => 186] as $digits => $times) {
            foreach ([0, $times] as $count) {
                $text = $sign . str_repeat((string) $digits, $count) . $end;
                $source .= "print(\"{$text}\".toInt() ?? \"none\".len)\n";
                $expected .= (\Twin\toInt($text) ?? 4) . "\n";
            }
        }
    }
}
same('texts of many digits', [$expected, '', 0], program($source));

// What is refused.
foreach ([
    'let a = none' => '1:9 `none` alone does not tell what is missing. Write the type. Write: let a: ...? = none',
    "let a: string? = none\nprint(a)" => '2:7 This may be missing: it is a `string?`. Say what to show then. Write: a ?? ...',
    "let a: string? = none\nprint(a.len)" => '2:7 This may be missing: it is a `string?`. Use `if let`, or give another value with `??`. Write: if let value = a {',
    "let a: int? = 1\nprint(a + 1)" => '2:7 `+` needs an `int`, and this is an `int?`. Write: a ?? ...',
    "fn f(a: string) {}\nlet a: string? = none\nf(a)" => '3:3 `f` needs a `string`, and this is a `string?`. Write: a ?? ...',
    "let a = 1 ?? 2" => '1:11 This is an `int`, and always there. Remove the `??`.',
    "let a: int? = 1\nlet b = a ?? \"x\"" => '2:14 On the left of `??` is an `int?`, and this is a `string`.',
    "if let a = 5 { print(a) }" => '1:12 This is an `int`, and always there. `if let` is for what may be missing. Write: let a = ...',
    "let a: int?? = 1" => '1:11 One `?` is enough: a value is there or not. Write: ?',
    "let a: int? = 1\nlet b: string? = none\nprint(a == b)" => '3:9 `==` compares two of the same type, not `int?` and `string?`.',
    'print(1 == none)' => '1:9 This is an `int`, and always there.',
    'match 5 { 1 -> print(1) }' => '1:1 A `match` on an `int` needs an arm for all others. Write: _ -> ...',
    'match true { true -> print(1) }' => '1:1 This `match` does not handle `false`. Write: false -> ...',
    "{$status}match Status.Open { Open -> print(1), Late -> print(2) }" => '2:1 This `match` does not handle `Done`. Write: Done -> ...',
    "{$status}match Status.Open { Open -> print(1), Open -> print(3), _ -> print(2) }" => '2:39 This is handled already, above.',
    "{$status}match Status.Open { Closed -> print(1), _ -> print(2) }" => '2:21 `Status` has no variant `Closed`, but `Open`, `Done` and `Late`.',
    "{$status}print(Status.Closed)" => '2:7 `Status` has no variant `Closed`, but `Open`, `Done` and `Late`.',
    "{$status}let s = Status.Open { a: 1 }" => '2:23 `Status.Open` has no field `a`.',
    "{$shape}print(Shape.Empty)" => '7:7 `print` can show `string`, `int`, `float`, `bool` and an enum without data, and this is `Shape`.',
    "{$shape}let s = Shape.Box" => '7:9 `Shape.Box` needs its field `w`. Write: w: ...',
    "{$shape}let s = Shape.Box { h: 1 }" => '7:9 `Shape.Box` needs its field `w`. Write: w: ...',
    "{$shape}match Shape.Empty { Box { x } -> print(x), _ -> {} }" => '7:27 `Box` has no field `x`, but `w` and `h`.',
    "{$shape}match Shape.Empty { Box { w } | Empty -> print(1), _ -> {} }" => '7:21 An arm for several patterns cannot take names from one of them.',
    "{$shape}print(json.write(Shape.Empty))" => '7:18 `Shape` is an enum with data, which has no usual form in JSON. Put it into a struct of your own.',
    'match 1 { _ -> print(1), 2 -> print(2) }' => '1:26 This is never reached: everything is handled already.',
    'match "a" { 1 -> print(1), _ -> print(2) }' => '1:13 This looks for an `int`, and the value is a `string`.',
    'let a = match 1 { 1 -> "a", _ -> 2 }' => '1:29 This arm gives an `int`, and those before it a `string`.',
    "let l = [1]\nl.pop()" => '2:1 `l` cannot change. Only a `let mut` can. Write: let mut l = ...',
    'print([1].join(","))' => '1:11 A `list<int>` has no `join(...)`.',
    'print("a".nothing())' => '1:11 A `string` has no `nothing(...)`.',
    'print("a".trim(1))' => '1:11 `trim` takes 0 values, and got 1.',
    "enum S { open, done }\nstruct P { x: int }\nlet p = P {\n x 1\n}\nfn f() {\n match 1 {\n  1 -> print(\n  _ -> print(2)\n }\n}\nprint(zz +)" => "1:10 The name of a variant starts with a capital. Write: Open + 4:4 The field `x` needs a value. Write: x: ... + 9:5 Expected `)`, found `->`. + 12:11 Expected a value, found `)`.",
    'struct P { x: int, y: int }
let p = P { x: 1 y: 2 }' => '2:18 Expected `}`, found `y`.',
    'switch 1 { }' => '1:1 Pep has no `switch`. Write: match status {',
    'enum E { A, A }' => '1:13 `E` already has a variant `A`.',
    'enum E { }' => '1:6 An enum needs at least one variant.',
    'let x = null' => '1:9 Pep has no null. What may be missing has a type like `string?`, and is `none` then. Write: none',
    "let mut m = [\"a\": 1]\nprint(m[1] ?? 0)" => '2:9 The key of this map needs a `string`, and this is an `int`. Write: "1"',
    "let mut m = [\"a\": 1]\nprint(m[\"a\"])" => '2:8 This may be missing: it is an `int?`. Say what to show then. Write: m["a"] ?? ...',
    "let mut m = [\"a\": 1]\nm[\"a\"] += 1" => '2:2 `m["a"]` may be missing. Say what it starts from. Write: (m["a"] ?? 0) += ...',
    "let mut m = [\"a\": 1]\nm[\"a\"] = \"x\"" => '2:10 `m["a"]` is an `int`, but this is a `string`.',
    "let mut m = [\"a\": [1]]\nm[\"a\"].push(1)" => '2:2 This may be missing: it is a `list<int>?`. Say what comes there then. Write: (m["a"] ?? []).push(...)',
    "let mut m = [\"a\": 1]\n(m[\"a\"] ?? 0) = 1" => '2:9 A new value goes in without `??`. Write: m["a"] = ...',
    "let m = [\"a\": 1]\nm[\"a\"] = 1" => '2:1 `m` cannot change. Only a `let mut` can. Write: let mut m = ...',
    "let m = [\"a\": 1]\n(m[\"a\"] ?? 0) += 1" => '2:2 `m` cannot change. Only a `let mut` can. Write: let mut m = ...',
    "let m = [\"a\": 1]\nfor v in m { print(v) }" => '2:5 A map has a key and a value in each round. Write: for key, v in ...',
    "let m = [\"a\": 1, 2]" => '1:18 Each key of a map needs a value. Write: ... : ...',
    "let m = [\"a\", \"b\": 2]" => '1:10 Each value of a map needs a key. Write: ... : ...',
    "let m = [\"a\": 1, 2: 2]" => '1:18 The keys of this map are each a `string`, and this is an `int`.',
    "let m = [\"a\": 1, \"b\": \"c\"]" => '1:23 This map has an `int` for a key, and this is a `string`.',
    'let m = [true: 1]' => '1:10 A key is a `string` or an `int`, and not a `bool`.',
    'let m: map<bool, int> = []' => '1:12 A key is a `string` or an `int`, and not a `bool`.',
    'let m: map<int> = []' => '1:8 A map needs the types of its keys and of its values. Write: map<string, ...>',
    'let m = []' => '1:9 An empty list or map does not tell what goes in it. Write the type. Write: let m: list<...> = []',
    "let mut m = [\"a\": 1]\nm.set(\"a\", 1)" => '2:3 A `map<string, int>` has no `set(...)`. Write: m["a"] = 1',
    "let mut m = [\"a\": 1]\nprint(m.get(\"a\"))" => '2:9 A `map<string, int>` has no `get(...)`. Write: m["a"]',
    "let mut m = [\"a\": 1]\nprint(m)" => '2:7 `print` can show `string`, `int`, `float`, `bool` and an enum without data, and this is a `map<string, int>`.',
    "let mut m: map<string, int?> = []\n(m[\"a\"] ?? 0) += 1" => '2:3 What may be missing in a map cannot change where it is. Take it out, change it and put it back.',
    'for i, j in 0..3 { }' => '1:5 A range has one name for its numbers. Write: for i in 0..10 {',
    "struct T { name: string }\nlet mut m = [\"a\": T { name: \"\" }]\nm[\"a\"].name = \"b\"" => '3:2 This may be missing: it is `T?`. Say what comes there then, or leave. Write: (m["a"] ?? ...)',
    "let mut l = [1]\nl.pop() + 1" => '2:3 `+` needs an `int`, and this is an `int?`. Write: l.pop() ?? ...',
] as $source => $expected) {
    $problems = array_map(
        static fn(Pep\Problem $p): string => "{$p->position->line}:{$p->position->column} {$p->getMessage()}" . ($p->write === null ? '' : " Write: {$p->write}"),
        (new Compiler($source, 'test.pep'))->check(),
    );
    same("refuse {$source}", $expected, implode(' + ', $problems));
}

// A line that does nothing at all, as only what it gives counts, was meant to be more.
foreach ([
    "let mut l = [2, 1]\nl.sorted()" => '2:3 `sorted` changes nothing, and what it gives is not used. Write: l = l.sorted()',
    "let l = [2, 1]\nl.reversed()" => '2:3 `reversed` changes nothing, and what it gives is not used. Write: let other = l.reversed()',
    "let mut s = \" a \"\ns.replace(\"a\", \"b\").trim()" => '2:21 `trim` changes nothing, and what it gives is not used. Write: let other = s.replace("a", "b").trim()',
    "struct T { name: string }\nlet mut t = T { name: \"\" }\nif true { t.name.trim() }" => '3:18 `trim` changes nothing, and what it gives is not used. Write: t.name = t.name.trim()',
    "let mut s = \"a,b\"\nfor i in 0..2 { s.split(\",\") }" => '2:19 `split` changes nothing, and what it gives is not used. Write: let other = s.split(",")',
    "fn f(m: map<string, int>) { m.has(\"a\") }" => '1:31 `has` changes nothing, and what it gives is not used. Write: let other = m.has("a")',
    "let mut a = 1\na.min(2)" => '2:3 `min` changes nothing, and what it gives is not used. Write: a = a.min(2)',
    "match 1 { 1 -> \"a\".upper(), _ -> print(1) }" => '1:20 `upper` changes nothing, and what it gives is not used. Write: let other = "a".upper()',
    "fn h(r: http.Request): http.Response {\nif r.path == \"/\" { http.text(\"no\") }\nhttp.text(\"yes\") }" => '2:20 `http.text` changes nothing, and what it gives is not used. Write: return http.text("no")',
    'json.write(1)' => '1:1 `json.write` changes nothing, and what it gives is not used. Write: let other = json.write(1)',
    "let a = 1\nlet b = 2\na + b" => '3:3 This value is not used. Put it in a variable, show it with `print`, or remove it. Write: ',
    // These do something, or may.
    "let mut l = [2, 1]\nl.pop()\nl.remove(0)\nl.push(1)\nl.insert(0, 1)\nl.clear()\nlet mut m = [1: 2]\nm.remove(1)\nm.clear()" => ':',
    "fn f(): int { print(1)\n 1 }\nf()\ncrypto.hashPassword(\"a\")\ncrypto.checkPassword(\"a\", \"b\")\nfile.read(\"/dev/null\")?\nprogram.input()" => ':',
    // The last one is what the function gives.
    "fn f(l: list<int>): list<int> { if l.len > 1 { l.sorted() } else { l.reversed() } }\nf([1])" => ':',
] as $source => $expected) {
    $problem = (new Compiler($source, 'test.pep'))->check()[0] ?? null;
    same("a line that does nothing: {$source}", $expected, "{$problem?->position->line}:{$problem?->position->column}" . ($problem === null ? '' : " {$problem->getMessage()} Write: {$problem->write}"));
}
