<?php

declare(strict_types=1);

// Random programs with values in memory, against PHP.

require __DIR__ . '/../support.php';

/**
 * Random programs that build, change and pass around text, lists and structs. PHP arrays behave like
 * copies too, so the same program in PHP says what is right.
 */
final class RandomMemory
{
    /** What the functions `fT`, `fU` and so on give: four types, in any order. Each can call those before it. */
    private string $given = '';

    private int $names = 0;

    /** How many of the functions `up0`, `up1` and so on can be used here: each only uses those before it, so none runs for ever. */
    private int $ups = 0;

    /** The same for `odd`, which can fail. */
    private bool $hasOdd = false;

    /** @var list<string> What the last parameters of `laid` are when a call leaves them out, in PHP. It is there once they are. */
    private array $defaults = [];

    /** Whether a `?` can stand here. */
    private bool $mayFail = false;

    /** What a `return` gives here, or null where there can be none. */
    private ?string $result = null;

    private bool $inLoop = false;

    /** Whether a `defer` can stand here: not in another one. */
    private bool $mayDefer = true;

    /** @var array<string, list<array{string, string}>> The constants by type, and their values in PHP. */
    private array $constants = ['T' => [], 'N' => [], 'R' => [], 'B' => []];

    /** The functions without a name, which have one in PHP. */
    private string $unnamed = '';

    /** What is in a `Box` or a `Way` of each kind. */
    private const array INSIDE = ['k' => 'T', 's' => 'S', 'u' => 'U', 'o' => 'O', 'l' => 'L', 'c' => 'C', 'w' => 'T', 'y' => 'S', 'z' => 'V'];

    /** What takes any type. All give back what they get, by way of all that can hold it. */
    private const string GENERIC = <<<'PEP'
        struct Box<T> { one: T, all: list<T> = [], more: map<string, T> = [], o: T? = none, how: fn(T): T = itself }
        enum Way<T> { Gone, Straight { x: T }, Round { b: Box<T>, t: string }, Many { of: list<Way<T>> } }
        type Told<T> = fn(T): string
        fn itself<T>(x: T): T { x }
        fn boxed<T>(x: T, y: T): Box<T> { Box { one: x, all: [y, x], more: ["a": y], o: y } }
        fn unboxed<T>(b: Box<T>, n: int): T { if n % 4 == 0 { b.one } else if n % 4 == 1 { b.all.get(0) ?? b.one } else if n % 4 == 2 { b.more["a"] ?? b.one } else { b.o ?? b.one } }
        fn through<T>(x: T): T {
        let mut b = boxed(x, x)
        let old = b
        b.all.push(b.one)
        b.all[0] = old.all[1]
        b.one = b.how(old.one)
        let f = fn(): T { b.one }
        let mut g = f
        b = Box { one: g() }
        let picked = if g() == x && b.all.len > 5 { [] } else { old.all }
        for y in picked { b.one = y }
        b.one
        }
        fn either<T>(x: T, y: T, t: string): T { if t.len % 2 == 0 { return x }
        y }
        fn laidOut<T>(x: T, l: list<T> = [], o: T? = none, f: fn(T): T = itself): T { f(o ?? l.get(0) ?? x) }
        fn isSame<T>(x: T, y: T): bool { [x, y].indexOf(y) == 0 && Way.Straight { x } == Way.Straight { x: y } }
        fn wayOf<T>(x: T, t: string): Way<T> { match t.len % 3 { 0 -> Way.Straight { x }, 1 -> Way.Round { b: boxed(x, x), t }, _ -> Way.Many { of: [Way.Gone, Way.Straight { x }] } } }
        fn wayOut<T>(w: Way<T>, other: T): T { match w { Gone -> other, Straight { x } -> x, Round { b } -> unboxed(b, 5), Many { of } -> {
        let mut last = other
        for w2 in of { last = wayOut(w2, last) }
        last
        } } }
        fn levels<T>(w: Way<T>): list<Way<T>> { match w { Many { of } -> of, _ -> [w, Way.Gone] } }
        fn rest<T>(t: string): T? { json.read(t) catch { _ -> none } }
        fn reread<T>(x: T): T {
            let once = rest(json.write(x)) ?? x
            let twice: T = rest("no") ?? rest(json.write(once)) ?? x
            if once != twice { program.exit(7) }
            json.read(json.write(twice)) catch { _ -> program.exit(7) }
        }
        struct Gaps<T> { a: json.Field<T>, b: json.Field<T>, c: json.Field<list<T>>, o: string? }
        fn gapped<T>(x: T, y: T, o: string?): T {
        let mut g = Gaps { a: json.Field.Value { value: x }, b: json.Field.Missing, c: json.Field.Value { value: [y, x] }, o }
        let old = g
        g.b = old.a
        g.a = json.Field.Null
        let mut back: Gaps<T> = json.read(json.write(g)) catch { _ -> program.exit(8) }
        let gone: Gaps<T> = json.read(json.write(Gaps { ...g, b: json.Field.Missing, c: json.Field.Null })) catch { _ -> program.exit(8) }
        g = old
        if json.isThere(gone.b) || !json.isThere(back.a) || back.o != o || json.isThere(g.b) { program.exit(9) }
        let items = json.changed(back.c, none) ?? [y]
        let kept = json.changed(gone.b, y) ?? y
        back = gone
        match g.a { Value { value } -> if [value] == [x] && [kept] != [] { items[1] } else { y }, _ -> kept }
        }
        struct Partly<T> { x: T, more: list<T>, t: string, n: int = 7, l: list<string> = ["d", "e"] }
        fn partly<T>(x: T, t: string): T {
        let mut text = json.write(x)
        text = '{"x":' + text + ',"n":"a","more":[' + text + ',' + text + '],"l":[' + json.write(t) + ',5]}'
        let mut read: json.Read<Partly<T>> = json.readAll(text) catch { _ -> program.exit(8) }
        text = "gone"
        let old = read
        read.value.l.push(t)
        read = json.Read { value: old.value }
        if old.value.l != [t, ""] || old.problems.len != 3 || old.value.n != 7 || old.value.more[1] != x || read.problems.len != 0 { program.exit(9) }
        if t.len % 2 == 0 { old.value.x } else { read.value.more[0] }
        }
        struct Sealed { x: json.Raw, more: list<json.Raw>, by: map<string, json.Raw> = [], o: json.Raw? = none, v: list<mysql.Value> }
        fn sealed<T>(x: T, t: string): T {
        let mut s = Sealed { x: json.rawOf(x), more: [json.rawOf(t)], by: ["k": json.rawOf([x, x])], v: [t, 5] }
        let old = s
        s.more.push(s.x)
        s.o = s.more[1]
        s.x = json.rawOf("gone")
        s.v.push([t, t])
        let back: Sealed = json.read(json.write(s), json.Mode.Strict) catch { _ -> program.exit(8) }
        s = old
        if back.more != [json.rawOf(t), old.x] || (back.o ?? old.x) != old.x || back.v != [t, 5, [t, t]] || s.v.len != 2 { program.exit(9) }
        let all: list<T> = json.read((back.by["k"] ?? s.x).text) catch { _ -> program.exit(8) }
        let one: T = json.read(if t.len % 2 == 0 { back.more[1].text } else { s.x.text }) catch { _ -> program.exit(8) }
        if t.len % 3 == 0 { all[1] } else { one }
        }
        fn filed(t: string, l: list<string>): string {
        let path = "FILED"
        let out = file.create(path) catch { _ -> program.exit(8) }
        defer { file.delete(path) catch { _ -> {} } }
        let mut piece = t
        for x in l {
        file.put(out, piece) catch { _ -> program.exit(8) }
        piece = x + piece.slice(0, 0)
        }
        file.put(out, piece) catch { _ -> program.exit(8) }
        piece = "gone"
        file.finish(out) catch { _ -> program.exit(8) }
        file.read(path) catch { _ -> program.exit(8) }
        }
        struct Held<T, Z> { work: fn(): T fails Z, seen: list<T> = [], t: string = "held" }
        fn passed<T, Z>(x: T, work: fn(T): T fails Z): T fails Z {
        let mut all = [x]
        all.push(work(all[0])?)
        all[1]
        }
        fn handed<A, B, C, D, T, Z>(a: A, b: B, c: C, d: D, work: fn(A, B, C, D): T fails Z): T fails Z {
        let mut mine = [a]
        let held = Held { work: fn() { work(mine[0], b, c, d)? } }
        mine = [a, a]
        defer { mine.push(a) }
        let mut kept = held
        let one = kept.work()?
        kept = Held { ...held, seen: [one], t: held.t + "!" }
        kept.seen[0]
        }
        fn handedOn<A, B, C, D, T, Z>(a: A, b: B, c: C, d: D, work: fn(A, B, C, D): T fails Z | Bad): T fails Z | Bad {
        let mut one = handed(a, b, c, d, work) catch { Bad { t, l, s } -> {
        let mut kept = l
        kept.push("on")
        fail Bad { t, l: kept.slice(0, l.len), s }
        } }?
        let held = Held { work: fn() { one } }
        one = held.work()
        one
        }
        fn changed<A, B>(l: list<A>, f: fn(A): B): list<B> {
        let mut all: list<B> = []
        for x in l { all.push(f(x)) }
        all
        }
        fn tellBox<T>(b: Box<T>, show: Told<T>): string {
        let mut out = show(b.one) + "/" + changed(b.all, show).join(",") + "/" + show(b.how(b.one))
        for k, x in b.more { out += k + show(x) }
        out + if let x = b.o { show(x) } else { "-" }
        }
        fn tellWay<T>(w: Way<T>, show: Told<T>): string { match w { Gone -> "gone", Straight { x } -> show(x), Round { b, t } -> t + tellBox(b, show), Many { of } -> "(" + of.map(fn(x) { tellWay(x, show) }).join(";") + ")" } }

        PEP;

    private const string GENERIC_PHP = <<<'PHP'
        function itself($x) { return $x; }
        function filed($t, $l) { return $t . implode('', $l); }
        function box($one, $all = [], $more = [], $o = null) { return ['one' => $one, 'all' => $all, 'more' => $more, 'o' => $o]; }
        function boxed($x, $y) { return box($x, [$y, $x], ['a' => $y], $y); }
        function unboxed($b, $n) { return [$b['one'], $b['all'][0] ?? $b['one'], $b['more']['a'] ?? $b['one'], $b['o'] ?? $b['one']][$n % 4]; }
        function either($x, $y, $t) { return strlen($t) % 2 === 0 ? $x : $y; }
        function laidOut($x, $l = [], $o = null) { return $o ?? $l[0] ?? $x; }
        function wayOf($x, $t) { return [[1, $x], [2, boxed($x, $x), $t], [3, [[0], [1, $x]]]][strlen($t) % 3]; }
        function wayOut($w, $other) { if ($w[0] === 3) { foreach ($w[1] as $one) $other = wayOut($one, $other); return $other; } return [$other, $w[1] ?? null, $w[0] === 2 ? unboxed($w[1], 5) : null][$w[0]]; }
        function levels($w) { return $w[0] === 3 ? $w[1] : [$w, [0]]; }
        function tellBox($b, $show) { $out = $show($b['one']) . '/' . implode(',', array_map($show, $b['all'])) . '/' . $show($b['one']); foreach ($b['more'] as $k => $x) $out .= $k . $show($x); return $out . ($b['o'] === null ? '-' : $show($b['o'])); }
        function tellWay($w, $show) { return match ($w[0]) { 0 => 'gone', 1 => $show($w[1]), 2 => $w[2] . tellBox($w[1], $show), 3 => '(' . implode(';', array_map(fn($x) => tellWay($x, $show), $w[1])) . ')' }; }

        PHP;

    /** Values and statements for MySQL, made of others that change afterwards. Only some programs have them, as they need all of that part of the library. */
    private const string VALUES = <<<'PEP'
        fn valueText(v: mysql.Value): string { match v { Null -> "null", Text { value } -> value, Int { value } -> "{value}", Ints { values } -> json.write(values), Texts { values } -> values.join("+"), _ -> "other" } }
        fn valuesOf(t: string, l: list<string>, o: string?): list<mysql.Value> {
        let mut m = l
        let mut u = t + "!"
        let mut all: list<mysql.Value> = [t, m, o, t.len, l.map(fn(x) { x.len }), none, P.P1, [P.P0, P.P1]]
        m.push("later")
        all.push(u)
        u = "gone"
        let mut v: mysql.Value = if t.len % 2 == 0 { m } else { o }
        all[0] = v
        all += [u, m]
        v = u
        m = []
        u = ""
        all.push(v)
        all
        }
        fn valued(t: string, l: list<string>, o: string?): string {
        let mut all = valuesOf(t, l, o)
        let old = all
        all = [old[1]] + all.slice(-3)
        old.map(valueText).join(",") + "{all.len}" + all.map(valueText).join(";")
        }
        struct Part { where: mysql.Sql, all: list<mysql.Sql> = ["x = ?"], o: mysql.Sql? = none, by: map<string, mysql.Sql> = [] }
        fn partOf(t: string, l: list<string>, o: string?): Part {
        let mut where = mysql.raw(t)
        let old = where
        where += " and {old}" + old
        let mut all: list<mysql.Sql> = l.map(fn(x) { mysql.raw(x) })
        all.push(where)
        let mut p = Part { where: old, all, o: if let x = o { mysql.raw(x) } else { none } }
        where = "gone"
        all[0] = where + all.join("|")
        p.by["k"] = all[0]
        let f = fn(): mysql.Sql { where + p.where }
        all = []
        p.where = itself(f())
        p
        }
        fn stated(t: string, l: list<string>, o: string?): string {
        let p = partOf(t, l, o)
        let q = Part { ...p, where: p.o ?? p.by["k"] ?? "none" }
        let all = "{p.all.join(",")}"
        let both = "{q.where}{either(q.where, p.where, t)}"
        let isNew = Part { where: "a" }.all == ["x = ?"]
        "{p.where};{all.len};{both.len}{q.where == p.where}{isNew}"
        }

        PEP;

    private const string VALUES_PHP = <<<'PHP'
        function valued($t, $l, $o) {
        $m = [...$l, 'later'];
        $x = fn($v) => $v === null ? 'null' : (is_array($v) ? implode('+', $v) : $v);
        return implode(',', array_map($x, [strlen($t) % 2 === 0 ? $m : $o, $l, $o, strlen($t), json_encode(array_map(strlen(...), $l)), null, 'one', ['P0', 'one'], $t . '!', 'gone', $m, 'gone']))
            . '4' . implode(';', array_map($x, [$l, 'gone', $m, 'gone']));
        }
        function stated($t, $l, $o) {
        $all = [...$l, "{$t} and {$t}{$t}"];
        $q = $o ?? 'gone' . implode('|', $all);
        return "gone{$t};" . strlen(implode(',', $all)) . ';' . strlen($q . (strlen($t) % 2 === 0 ? $q : "gone{$t}")) . ($q === "gone{$t}" ? 'true' : 'false') . 'true';
        }

        PHP;

    /** A struct as the text of a form and back, which changes nothing. Only some have it, as it needs the part of the library for servers. */
    private const string FORMS = <<<'PEP'
        fn sent(s: S): S {
        let mut text = "t=" + s.t.urlEncode() + "&n=x&n={s.n}&n[]=x&f=" + "{s.f}".urlEncode()
        for x in s.l { text += "&l[]=" + x.urlEncode() }
        if let o = s.o { text += "&o=" + o.urlEncode() }
        let mut read: json.Read<S> = http.readValues(text + "&x=%zz")
        let old = read
        text = "n=x&l=" + s.t.urlEncode() + "&l=%ff&t=%ff"
        read = http.readValues(text)
        text = "gone"
        if read.value != S { t: "", l: [s.t, ""] } || read.problems.map(fn(p) { p.field }) != ["t", "l[1]", "n"] { program.exit(9) }
        read.value.l.push(s.t)
        read = old
        read.value.l.push("gone")
        if old.problems.len != 0 || (s.o != "" && old.value.o != s.o) || read.value.l.len != s.l.len + 1 { program.exit(9) }
        S { ...old.value, o: s.o }
        }

        PEP;

    /** The same by way of the options of a command, of a line of CSV and of an address. */
    private const string TEXTS = <<<'PEP'
        fn placed(s: S): S {
        let mut text = "http://" + s.t.urlEncode() + "@h{s.l.len}.x:{s.t.len + 1}/" + s.t.urlEncode() + "?" + url.query([s.t: s.l.join("&")])
        let mut parts = url.parse(text) catch { _ -> program.exit(9) }
        let old = parts
        parts.path += s.t + "é"
        parts.host = "[::{s.t.len}]"
        text = url.text(parts)
        let why = url.parse(text + s.t + " ") catch { url.Invalid { problem } -> url.Parts { host: problem } }
        parts = url.parse(text) catch { _ -> program.exit(9) }
        if why.host.len < 9 || parts.user != s.t || !old.host.startsWith("h") || url.sameOrigin(text, url.text(old)) || (http.values(old.query)[s.t] ?? "") != s.l.join("&") { program.exit(9) }
        S { ...s, t: old.path.slice(1).urlDecode() ?? "wrong" }
        }
        struct Flat { t: string, o: string?, n: int, f: float }
        fn lined(s: S): S {
        let mut line = csv.line([s.t, "{s.n}", s.o ?? "", "x", "{s.f}"] + s.l)
        let mut header = ["t", "n", "o", "", "f"]
        for x in s.l { header.push(x + "?") }
        let mut cells: Flat = csv.read(line, header, s.n) catch { _ -> program.exit(9) }
        let old = cells
        header.push(s.t + "?")
        let wrong: Flat = csv.read(line, header, s.n) catch { csv.Invalid { problem, record } -> Flat { t: problem, n: record, f: 1, o: s.o } }
        // A quote in a field without quotes is wrong whatever the text is; the text and then a quote is right CSV when the text is a quote.
        line = "a\"" + s.t
        let all = csv.fields(line) catch { csv.Invalid { problem } -> [problem] }
        cells.t += "gone"
        cells = Flat { ...old, t: all[0] + s.t }
        if !cells.t.contains("field ") || !wrong.t.contains("and the header {header.len}") || wrong.n != s.n || (s.o != "" && old.o != s.o) { program.exit(9) }
        placed(S { t: old.t, n: old.n, f: old.f, l: s.l, o: s.o })
        }
        fn opted(s: S): S {
        let mut args = ["one", "-t=" + s.t + "!", "--n", "5", "-n={s.n}", "-f", "{s.f}"]
        for x in s.l { args += ["-l=" + x, "w" + s.t] }
        if let o = s.o { args.push("-o=" + o) }
        let mut read: program.Options<S> = program.readOptions(args + ["--", "-t"], "any")
        let old = read
        args = ["--tt", "w" + s.t, "-n", "x", "-t"]
        read = program.readOptions(args, s.t.upper())
        if read.problems.len != 3 || read.value != S { t: "" } || !read.usage.startsWith(s.t.upper()) { program.exit(9) }
        read.words.push("gone")
        read = old
        args = []
        read.words.push(s.t)
        if old.problems != ["There is no --n. Did you mean -n?"] || old.words != ["one", "5"] + s.l.map(fn(x) { "w" + s.t }) + ["-t"] || (s.o != "" && old.value.o != s.o) || old.value.l != s.l { program.exit(9) }
        lined(S { ...old.value, o: s.o, t: read.value.t.slice(0, -1) })
        }

        PEP;

    /**
     * Work that runs at once, in pieces that take turns, wait for each other and change what they were made from. All give back what
     * they get. Only some programs have it, as a script has another loop then.
     */
    private const string PIECES = <<<'PEP'
        struct Later<T> { one: async.Task<T>, more: list<async.Task<T>>, by: map<string, T> }
        fn turn<T>(x: T): T {
        time.sleep(0)
        x
        }
        fn aside<T>(x: T, y: T, t: string): T {
        let mut mine = x
        let mut all = [y, x]
        let first = async.start(fn() { turn(mine) })
        let mut later = Later { one: first, more: [first], by: ["a": x] }
        mine = all[0]
        let second = async.start(fn() { async.wait(first) })
        later.more.push(async.start(fn() {
        let mut inner = async.start(fn() { turn(all) })
        let old = inner
        inner = async.start(fn() { [mine] })
        async.wait(old)[1]
        }))
        all = []
        later.by["b"] = async.wait(later.more[1])
        later.one = second
        let old = later
        later = Later { ...later, more: [], by: [] }
        mine = async.wait(old.one)
        mine = async.wait(old.more[0])
        let forgotten = async.start(fn() { turn([mine, y]) })
        if t.len % 3 == 0 { old.by["b"] ?? x } else if t.len % 3 == 1 { mine } else { async.wait(later.one) }
        }
        fn sentOut<A, B, C, D, T, Z>(a: A, b: B, c: C, d: D, work: fn(A, B, C, D): T fails Z): T fails Z {
        let mut mine = [a, a]
        let task = async.start(fn() {
        turn(mine)
        work(mine[1], b, c, d)?
        })
        mine = [a]
        let next = async.start(fn() { async.wait(task)? })
        let after = async.start(fn() { turn(mine) })
        let one = async.wait(next) catch { _ -> return async.wait(task)? }
        if async.wait(after).len > 1 { async.wait(task)? } else { one }
        }
        fn sentAll<A, B, C, D, T, Z>(a: A, b: B, c: C, d: D, work: fn(A, B, C, D): T fails Z): T fails Z {
        let mut mine = [1, 2]
        let all = async.map(mine, fn(n): list<T> {
        if n == 1 { return [turn(work(a, b, c, d)?)] }
        turn([])
        }, 1)?
        mine = []
        all[0][0]
        }
        fn tried<A, B, C, D, T, Z>(a: A, b: B, c: C, d: D, work: fn(A, B, C, D): T fails Z): T fails Z {
        let mut mine = [a, a]
        let broken = async.attempt(fn() {
        let mut own = mine
        own.push(mine[1])
        let one = async.start(fn() { turn(own) })
        own = []
        async.wait(one)[mine.len + 1]
        })
        match broken {
        Done -> program.exit(9)
        Mistake { line } -> if line == 0 { program.exit(9) }
        }
        let done = async.attempt(fn() {
        turn(mine)
        work(mine[1], b, c, d)?
        })?
        mine = []
        match done { Done { value } -> value, Mistake -> program.exit(9) }
        }
        fn attempted<T>(x: T, y: T, t: string): T {
        let mut mine = [x, y]
        let all = async.attempt(fn() {
        let inner = async.attempt(fn() { turn(mine) })
        let bad = async.attempt(fn() {
        let mut own = mine
        own.push(x)
        own = own + own
        own[t.len + 6]
        })
        let last = match bad { Done { value } -> value, Mistake -> mine[1] }
        match inner { Done { value } -> value + [last], Mistake -> [] }
        })
        mine = []
        match all { Done { value } -> if t.len % 2 == 0 { value[0] } else { value[2] }, Mistake -> program.exit(9) }
        }
        fn asideAll<T>(l: list<T>, n: int): list<T> {
        let mut kept = l
        let both = async.map(l, fn(x) {
        let mut own = [turn(x)]
        own.push(turn(own[0]))
        own
        }, n)
        kept = []
        let mut out: list<T> = []
        for pair in both { out.push(pair[1]) }
        out + kept
        }

        PEP;

    private bool $hasValues = false;

    private bool $hasTexts = false;

    private bool $hasPieces = false;

    private bool $hasForms = false;

    /**
     * @param bool $hasMore Whether something comes after the script, so that a `defer` in it would not be the last.
     * @return array{string, string, string} What it declares, the script, and all of it in PHP.
     */
    public function make(bool $hasMore): array
    {
        // One gives a function or a struct with one, which may remember what was there.
        $this->given = str_shuffle(substr(str_shuffle('TLSM'), 0, 3) . 'UWC'[mt_rand(0, 2)]);
        $constants = $this->constants();
        $pep = "enum P { P0, P1 = \"one\", P2 }\nfn readP(n: int): P { json.read([\"\\\"P0\\\"\", \"\\\"one\\\"\", \"\\\"P2\\\"\"][n % 3]) catch { _ -> P.P0 } }\nstruct S { t: string, l: list<string> = [], n: int = 7, o: string? = none, f: float = 1 }\nenum E { Empty, Two { t: string, l: list<string> }, One { s: S }, More { of: list<E>, o: string? } }\nerror Plain\nerror Bad { t: string, l: list<string>, s: S }\n"
            // Errors as values, made elsewhere than where something fails with them.
            . "fn plain(): Plain { let all = [Plain, Plain { }]\nall[1] }\nfn badOf(t: string, l: list<string>, s: S): Bad {\nlet mut b = Bad { t, l, s }\nb.l.push(\"of\")\nb }\nfn failedWith(b: Bad, t: string): Bad fails Bad { if t.len % 2 == 0 { fail b }\nb }\n"
            // Through JSON and back, which changes nothing.
            . "fn again(s: S): S { json.read(json.write(s)) catch { _ -> S { t: \"wrong\" } } }\nfn againF(l: list<float>): list<float> { json.read(json.write(l)) catch { _ -> [] } }\nfn againH(m: map<string, float>): map<string, float> { json.read(json.write(m)) catch { _ -> [] } }\n";
        $pep .= "fn flat(e: E): list<E> { match e { More { of } -> of, _ -> [e, E.Empty] } }\n"
            . "fn showE(e: E): string { match e { Empty -> \"empty\", Two { t, l } -> t + \"|\" + l.join(\",\"), One { s } -> \"one {s.t}{s.l.len}{s.o ?? \"-\"}\", More { of, o } -> { let mut out = \"(\"\nfor x in of { out += showE(x) }\nout + (o ?? \"none\") + \")\" } } }\n";
        $pep .= "struct F { f: fn(string): string, t: string, g: (fn(S): S fails Plain, Bad)? = none }\nfn keepS(c: S): S { c }\nfn tail(t: string, l: list<string>): fn(string): string { fn(x) { x + t + \"{l.len}\" } }\nfn pick(f: fn(string): string, g: fn(string): string, t: string): fn(string): string { if t.len % 2 == 0 { f } else { g } }\n";
        $php = "function badOf(\$t, \$l, \$s) { \$l[] = 'of'; return ['t' => \$t, 'l' => \$l, 's' => \$s]; }\nfunction bad(\$b) { return new Bad(\$b['t'], \$b['s'], \$b['l']); }\nfunction keepS(\$c) { return \$c; }\nfunction tail(\$t, \$l) { return new Remembering('tailed', [\$t, \$l]); }\nfunction tailed(\$t, \$l, \$x) { return \$x . \$t . count(\$l); }\nfunction pick(\$f, \$g, \$t) { return strlen(\$t) % 2 === 0 ? \$f : \$g; }\n";
        $pep .= str_replace('FILED', "{$GLOBALS['directory']}/filed", self::GENERIC);
        $php .= self::GENERIC_PHP;
        $this->hasValues = mt_rand(0, 2) === 0;
        $pep .= $this->hasValues ? self::VALUES : '';
        $php .= $this->hasValues ? self::VALUES_PHP : '';
        $this->hasForms = mt_rand(0, 2) === 0;
        $pep .= $this->hasForms ? self::FORMS : '';
        $this->hasTexts = mt_rand(0, 2) === 0;
        $pep .= $this->hasTexts ? self::TEXTS : '';
        $this->hasPieces = mt_rand(0, 2) === 0;
        $pep .= $this->hasPieces ? self::PIECES : '';
        // Names for types, fields that are only named, and ways that end the program, which nothing takes.
        $pep .= "type TT = string\ntype TL = list<TT>\ntype TS = S\ntype TM = list<TS>\ntype TO = TT?\ntype TE = E\ntype TD = map<string, TT>\ntype TU = fn(TT): string\ntype TY = TU?\ntype TV = list<TU>\ntype TB = fn(TS): S fails XQ\ntype XP = Plain | Bad\ntype XQ = XP\n"
            . "fn makeS(t: TT, l: TL, n: int): S { TS { t, n, l } }\nfn makeE(t: string, l: list<string>): TE { if t.len % 2 == 0 { E.Two { t, l } } else { TE.Two { l\n t } } }\n"
            . "fn over(n: int): never {\nlet text = \"over {n}\"\nif text.len > 99 { program.exit(n) }\nwhile true { if text.len > 0 { program.exit(n) } }\n}\nfn sure(o: TO, t: string): string { o ?? if t.len < 0 { over(9) } else { t } }\nfn longer(l: TL): TL {\nlet mut m = l\nm.push(\"z\")\nif m.len > 0 { return m }\nprogram.exit(9)\n}\n"
            . "fn always(t: string, l: list<string>, s: S): S fails Plain, Bad {\nlet mut kept = l\nkept.push(t)\nif t.len % 2 == 0 { fail Plain }\nfail Bad { t, l: kept, s }\n}\ntype XB = Bad\nfn onlyBad(t: TT, l: TL, s: TS): string fails XB { fail Bad { t, s, l } }\n";
        $php .= "function makeS(\$t, \$l, \$n) { return ['t' => \$t, 'l' => \$l, 'n' => \$n, 'o' => null, 'f' => 1.0]; }\nfunction makeE(\$t, \$l) { return [1, \$t, \$l]; }\nfunction sure(\$o, \$t) { return \$o ?? \$t; }\nfunction longer(\$l) { \$l[] = 'z'; return \$l; }\nfunction nothing(...\$given) {}\n";
        $this->result = 'T';
        for ($i = 0; $i < 3; $i++) {
            [$x, $y, $close] = $i === 0 ? ['', '', ''] : $this->block([['a', 'T', false]], 0, 0, true);
            [$p, $q] = $this->value('T', [['a', 'T', false]], $i, 0);
            $pep .= "fn up{$i}(a: string): string {\nif a.len > 60 { return \"long\" }\n{$x}{$p}\n}\n";
            $php .= "function up{$i}(\$a) {\nif (strlen(\$a) > 60) return 'long';\n{$y}return {$q};\n{$close}}\n";
            $this->ups++;
        }
        $this->result = null;
        // What a call leaves out is worked out there each time. It has names of its own in it, and calls other functions.
        $given = '';
        $defaults = [];
        foreach (['L', 'S', 'U', 'O'] as $index => $type) {
            [$p, $defaults[]] = $this->value($type, [], 2, 0);
            $given .= ", p{$index}: {$this->type($type)} = {$p}";
        }
        $this->defaults = $defaults;
        $pep .= "fn laid(t: string{$given}): S {\nif isLong(p1) || t.len > 60 { return S { t: \"long\" } }\nlet mut kept = p0\nkept.push(p2(t))\nS { ...p1, t: t + (p3 ?? p1.t), l: kept }\n}\n";
        $php .= "function laid(\$t, \$l, \$s, \$u, \$o) {\nif (isLong(\$s) || strlen(\$t) > 60) return ['t' => 'long', 'l' => [], 'n' => 7, 'o' => null, 'f' => 1.0];\n\$l[] = \$u(\$t);\nreturn array_replace(\$s, ['t' => \$t . (\$o ?? \$s['t']), 'l' => \$l]);\n}\n";
        $this->mayFail = true;
        $this->result = 'S';
        [$x, $y, $close] = $this->block([['c', 'S', false]], 0, 0, true);
        [$p, $q] = $this->value('S', [['c', 'S', false]], 1, 0);
        [$badPep, $badPhp] = $this->bad([['c', 'S', false]], 0);
        $pep .= "fn isLong(s: S): bool { s.t.len + s.l.join(\"\").len + (s.o ?? \"\").len > 60 }\nfn odd(c: S): S fails XP, Plain {\nif isLong(c) { return S { t: \"long\" } }\n{$x}if c.n % 3 == 0 { fail {$this->plain()} }\nif c.t.len % 3 == 0 { fail {$badPep} }\n{$p}\n}\n";
        $php .= "function isLong(\$s) { return strlen(\$s['t'] . implode('', \$s['l']) . \$s['o']) > 60; }\nfunction odd(\$c) {\nif (isLong(\$c)) return ['t' => 'long', 'l' => [], 'n' => 7, 'o' => null, 'f' => 1.0];\n{$y}if (\$c['n'] % 3 === 0) throw new Plain();\nif (strlen(\$c['t']) % 3 === 0) throw {$badPhp};\nreturn {$q};\n{$close}}\n";
        $this->hasOdd = true;
        foreach (str_split($this->given) as $f => $type) {
            $scope = [['a', 'T', false], ['b', 'L', false], ['c', 'S', false], ['d', 'M', false]];
            $this->result = $type;
            [$x, $y, $close] = $this->block($scope, 2, $f, true);
            // What is only there for a round, and may be remembered by a function that leaves.
            [$early, $late] = $this->value($type, [...$scope, ['z', 'T', false], ['w', 'T', true]], 1, $f);
            [$p, $q] = $this->value($type, $scope, 2, $f);
            $written = $this->type($type);
            $written = $written[0] === 'f' ? "({$written})" : $written;
            // Out of the function in every way: a result or a failure, from inside a loop and at the end.
            [$badPep, $badPhp] = $this->bad($scope, $f);
            [$out, $gone] = mt_rand(0, 2) > 0 ? ["return {$early}", "return {$late}"] : ["fail {$badPep}", "throw {$badPhp}"];
            [$end, $last] = match (mt_rand(0, 5)) {
                0 => ["fail {$badPep}", "throw {$badPhp}"],
                1 => ["if a.len % 3 == 0 { fail {$this->plain()} }\nreturn {$p}", "if (strlen(\$a) % 3 == 0) throw new Plain();\nreturn {$q}"],
                2, 3 => ["return {$p}", "return {$q}"],
                4 => $this->arms($type, $scope, $f),
                default => [$p, "return {$q}"],
            };
            // Often with one or two functions around it, which hand on what they get and what comes back.
            [$name, $around, $aroundPhp] = $this->around("f{$type}", $written);
            $pep .= $around;
            $php .= $aroundPhp;
            $pep .= "fn {$name}(a: string, b: list<string>, c: S, d: list<S>): {$written} fails {$this->fails()} {\n{$x}for z in b { let mut w = z + \"w\"\nif w.len > 9 { {$out} } }\n{$end}\n}\n";
            $php .= "function {$name}(\$a, \$b, \$c, \$d) {\n{$y}foreach (\$b as \$z) { \$w = \$z . 'w'; if (strlen(\$w) > 9) {$gone}; }\n{$last};\n{$close}}\n";
        }
        $this->mayFail = false;
        $this->result = null;
        $count = strlen($this->given);
        [$x, $y, $close] = $this->block([], 3, $count, !$hasMore);
        $x = $hasMore ? "if 1 == 1 {\n{$x}}\n" : $x;
        // Each function several times more, so that most programs meet a failure.
        for ($i = 0; $i < 2 * $count; $i++) {
            $type = $this->given[$i % $count];
            $id = 'v' . $this->names++;
            [$c, $p] = $this->callOf($type, [], 2, $count);
            [$show, $same] = $this->show([$id, $type]);
            $x .= "let {$id}: {$this->type($type)} = {$c}\n{$show}";
            $y .= "\${$id} = {$p};\n{$same}";
        }

        // They count wherever they stand.
        return [mt_rand(0, 1) ? $constants . $pep : $pep . $constants, $x, $this->unnamed . $php . $y . ($hasMore ? '' : $close)];
    }

    /**
     * Functions that call each other, the outermost with this name.
     *
     * @return array{string, string, string} The name of the one that is left to write, and the others, also in PHP.
     */
    private function around(string $name, string $written): array
    {
        $pep = $php = '';
        for ($count = mt_rand(0, 2); $count > 0; $count--) {
            $inner = "{$name}in";
            [$body, $same] = [
                ["{$inner}(a, b, c, d)?", "return {$inner}(\$a, \$b, \$c, \$d);"],
                ["{$inner}(a, b, c, d) catch {\nPlain -> fail Plain\nBad { t, l, s } -> fail Bad { t, l, s }\n}", "return {$inner}(\$a, \$b, \$c, \$d);"],
                // What comes back may be a part of what was given, which changes.
                ["let mut e = S { ...c, t: a }\nlet mut more = b\nlet made = {$inner}(a, more, e, [c, e])?\ne = S { t: a + \"gone\" }\nmore.push(e.t)\nif more.len > 99 { fail Plain }\nmade", "\$e = \$c;\n\$e['t'] = \$a;\nreturn {$inner}(\$a, \$b, \$e, [\$c, \$e]);"],
                ["if a.len % 2 == 0 { return {$inner}(a, b, c, d)? }\n{$inner}(a, [a], S { ...c, l: b }, d)?", "if (strlen(\$a) % 2 === 0) return {$inner}(\$a, \$b, \$c, \$d);\n\$c['l'] = \$b;\nreturn {$inner}(\$a, [\$a], \$c, \$d);"],
            ][mt_rand(0, 3)];
            $pep .= "fn {$name}(a: string, b: list<string>, c: S, d: list<S>): {$written} fails {$this->fails()} {\n{$body}\n}\n";
            $php .= "function {$name}(\$a, \$b, \$c, \$d) {\n{$same}\n}\n";
            $name = $inner;
        }

        return [$name, $pep, $php];
    }

    /** Constants of every type, which can need each other. */
    private function constants(): string
    {
        $all = [];
        for ($i = 0; $i < 10; $i++) {
            $type = 'TTNRB'[$i % 5];
            $one = fn(string $type): array => $this->constants[$type][array_rand($this->constants[$type])];
            [$a, $b] = match (true) {
                $i < 5 && $type === 'N', $type === 'R' && $i < 5 => [$n = (string) mt_rand(1, 99) . ($type === 'R' ? '.5' : ''), $n],
                $type === 'N' => ["{$one('N')[0]} * 2 % 50 + ({$one('N')[0]} & 7)", null],
                $type === 'R' => ["{$one('R')[0]} / 4 + {$one('N')[0]}", null],
                $type === 'B' => $i < 5 ? ['true', 'true'] : ["{$one('N')[0]} > 20 && {$one('T')[0]} != \"t1\"", null],
                $i < 5 || mt_rand(0, 1) === 0 => $this->text(mt_rand(0, 9)),
                default => mt_rand(0, 1)
                    ? ["\"<{{$one('T')[0]}}{{$one('N')[0]}}{{$one('R')[0]}}\"", null]
                    : ["\"\"\"\n    {{$one('B')[0]}}\n      {{$one('T')[0]}}\n    \"\"\" + '{}'", null],
            };
            if ($b === null) {
                // The same in PHP, with the values of those that are there.
                $values = array_column(array_merge(...array_values($this->constants)), 1, 0);
                $shown = static function (string $value): string {
                    $value = eval("return {$value};");
                    return is_bool($value) ? ($value ? 'true' : 'false') : (is_float($value) ? json_encode($value, JSON_PRESERVE_ZERO_FRACTION) : (string) $value);
                };
                $b = match (true) {
                    str_starts_with($a, '"""') => var_export(preg_replace_callback('/\{(\w+)\}/', static fn(array $found): string => $shown($values[$found[1]]), substr(str_replace("\n    ", "\n", $a), 4, -strlen("\n\"\"\" + '{}'"))) . '{}', true),
                    $a[0] === '"' => var_export(preg_replace_callback('/\{(\w+)\}/', static fn(array $found): string => $shown($values[$found[1]]), substr($a, 1, -1)), true),
                    default => var_export(eval('return ' . preg_replace_callback('/\bfixed\d+\b/', static fn(array $found): string => $values[$found[0]], $a) . ';'), true),
                };
            }
            $this->constants[$type][] = ["fixed{$i}", $b];
            $written = mt_rand(0, 1) ? ': ' . ['T' => mt_rand(0, 1) ? 'string' : 'TT', 'N' => 'int', 'R' => 'float', 'B' => 'bool'][$type] : '';
            $all[] = "const fixed{$i}{$written} = {$a}\n";
        }
        shuffle($all);

        return implode($all);
    }

    /** One of them. */
    private function constant(string $type): array
    {
        return $this->constants[$type][array_rand($this->constants[$type])];
    }

    /**
     * The same program over several files, which use each other in circles.
     *
     * @return array{array<string, string>, string} The files, with the script in main.pep, and what more it prints.
     */
    public static function spread(string $declared, string $script): array
    {
        $paths = ['main', 'one', 'sub/one', 'sub/more/two'];
        $count = mt_rand(1, 3);
        $places = $bodies = [];
        preg_match_all('/^fn (f[A-Z])\(/m', $declared, $found);
        $last = end($found[1]);
        foreach (preg_split('/^(?=(?:fn|struct|enum|error|type|const) )/m', $declared, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            preg_match('/^\w+ (\w+)/', $part, $name);
            // Nobody can use the file with the script, and only the script calls the last one.
            $places[$name[1]] = mt_rand($name[1] === $last ? 0 : 1, $count);
            $bodies[$places[$name[1]]] = ($bodies[$places[$name[1]]] ?? '') . "pub {$part}";
        }
        $output = '';
        for ($file = 1; $file <= $count; $file++) {
            // A type with the same name and other fields in each file, which is private.
            $fields = implode(', ', array_map(static fn(int $i): string => "f{$i}: string", range(0, $file)));
            $values = implode(', ', array_map(static fn(int $i): string => "f{$i}: t + \"{$i}\"", range(0, $file)));
            $bodies[$file] = ($bodies[$file] ?? '') . "struct Own { {$fields}, l: list<string> = [] }\npub struct Seen{$file} { t: string }\n"
                . "pub fn own{$file}(t: string): string {\nlet mut o = Own { {$values} }\nlet old = o\no.f{$file} += \"+\"\no.l.push(old.f0)\nold.f{$file} + o.f{$file} + o.l.join(\"\")\n}\n";
            $places["own{$file}"] = $places["Seen{$file}"] = $file;
            $script .= "print(own{$file}(\"x\" + \"y\"))\n";
            $output .= "xy{$file}xy{$file}+xy0\n";
        }
        // A variable with the name of a used file, which has a function in a field with the name of one in that file.
        $hidden = [];
        for ($file = 0; $file <= $count; $file++) {
            $others = array_values(array_diff(range(1, $count), [$file]));
            if ($others === []) {
                continue;
            }
            $of = $hidden[$file] = $others[array_rand($others)];
            $bodies[$file] = ($bodies[$file] ?? '') . "struct Hiding { FIELD: fn(string): string, t: string }\npub fn hiding{$file}(t: string): string {\n"
                . "let mut out = own{$of}(t)\nif t.len > 0 {\nlet FILE = Hiding { FIELD: fn(x) { x + \"h\" }, t: t + \"v\" }\nout += FILE.FIELD(t) + FILE.t + FILE.t.upper()\n"
                // Types are still those of the file.
                . "let seen = Seen{$of} { t: FILE.t }\nout += seen.t\n}\nfor FILE in [t, \"z\"] { out += FILE + \"{FILE.len}\" }\nout + own{$of}(t)\n}\n";
            $places["hiding{$file}"] = $file;
            $script .= "print(hiding{$file}(\"x\" + \"y\"))\n";
            $own = "xy{$of}xy{$of}+xy0";
            $output .= "{$own}xyhxyvXYVxyvxy2z1{$own}\n";
        }
        $files = [];
        for ($file = 0; $file <= $count; $file++) {
            $uses = $names = [];
            $body = ($bodies[$file] ?? '') . ($file === 0 ? $script : '');
            $body = preg_replace_callback('/(?:(?<![\w.])|(?<=\.{3}))(?:' . implode('|', array_keys($places)) . ')\b/', static function (array $found) use ($places, $paths, $file, &$uses, &$names): string {
                $of = $places[$found[0]];
                if ($of === $file) {
                    return $found[0];
                }
                if (!isset($names[$of])) {
                    $path = str_repeat('../', substr_count($paths[$file], '/')) . $paths[$of];
                    $names[$of] = basename($path);
                    if (mt_rand(0, 1) && ($paths[$of] !== 'one' || $file < 2)) {
                        // From the root. Below `sub` that is another `one`.
                        $path = "/{$paths[$of]}";
                    }
                    if (mt_rand(0, 2) === 0 || count(array_keys($names, $names[$of], true)) > 1) {
                        $names[$of] = "file{$of}";
                    }
                    $uses[] = "use \"{$path}\"" . ($names[$of] === basename($path) ? '' : " as {$names[$of]}") . "\n";
                }

                return "{$names[$of]}.{$found[0]}";
            }, $body);
            $of = $hidden[$file] ?? 0;
            $files["{$paths[$file]}.pep"] = implode($uses) . strtr($body, ['FILE' => $names[$of] ?? '', 'FIELD' => "own{$of}"]);
        }

        return [$files, $output];
    }

    /** The end of a function in two arms, each with a variable of its own that is the result. */
    private function arms(string $type, array $scope, int $functions): array
    {
        $pep = $php = [];
        for ($i = 0; $i < 2; $i++) {
            $id = 'v' . $this->names++;
            [$x, $y] = $this->value($type, $scope, 1, $functions);
            [$a, $b, $close] = $this->block([...$scope, [$id, $type, true]], 1, $functions, true);
            $pep[] = "let mut {$id}: {$this->type($type)} = {$x}\n{$a}{$id}";
            $php[] = "\${$id} = {$y};\n{$b}return \${$id};\n{$close}";
        }

        return ["if a.len % 2 == 0 {\n{$pep[0]}\n} else {\n{$pep[1]}\n}", "if (strlen(\$a) % 2 == 0) {\n{$php[0]}\n}\n{$php[1]}"];
    }

    /** A call of the function for this type, with something for its failures. */
    private function callOf(string $type, array $scope, int $depth, int $functions): array
    {
        $pep = $php = [];
        foreach (['T', 'L', 'S', 'M'] as $parameter) {
            [$pep[], $php[]] = $this->value($parameter, $scope, $depth - 1, $functions);
        }
        $call = "f{$type}(" . implode(', ', $pep) . ')';
        $same = "f{$type}(" . implode(', ', $php) . ')';
        // The arguments come first and outside: a `?` in one of them is not for this `catch`.
        $called = "f{$type}(...), [" . implode(', ', $php) . ']';
        if (mt_rand(0, 2) === 0) {
            // Called by another one, which fails with what this one does.
            $ways = $this->hasPieces ? ['handed', 'handedOn', 'sentOut', 'sentAll', 'tried'] : ['handed', 'handedOn'];
            $call = $ways[array_rand($ways)] . '(' . implode(', ', $pep) . ", f{$type})";
        }

        return $this->handled($type, $call, $same, $called, $scope);
    }

    /** A call that can fail, with something for its failures. */
    private function handled(string $type, string $call, string $same, string $called, array $scope): array
    {
        // What leaves the script ends the program.
        if ($this->mayFail && mt_rand(0, 1)) {
            return ["{$call}?", $same];
        }
        $n = $this->names++;
        $inArm = [...$scope, ["t{$n}", 'T', false], ["l{$n}", 'L', false], ["s{$n}", 'S', false]];
        [$g, $h] = $this->value($type, $inArm, 0, 0);
        [$k, $m] = $this->value($type, $scope, 0, 0);
        $arms = mt_rand(0, 2) === 0
            ? "_ -> {$k}"
            : "Plain -> {$k}, Bad { t: t{$n}, l: l{$n}, s: s{$n} } -> {$g}";
        $handler = str_starts_with($arms, '_')
            ? "fn(\$e) => {$m}"
            : "function (\$e) use (&\$" . implode(', &$', [...array_unique(array_column($scope, 0)), 'none']) . ") { if (\$e instanceof Plain) return {$m}; \$t{$n} = \$e->t; \$l{$n} = \$e->l; \$s{$n} = \$e->s; return {$h}; }";
        if ($this->mayFail && $arms[0] !== '_' && mt_rand(0, 2) === 0) {
            return ["{$call} catch { Bad { t: t{$n}, l: l{$n}, s: s{$n} } -> {$g} }?", "c({$called}, function (\$e) use (&\$" . implode(', &$', [...array_unique(array_column($scope, 0)), 'none']) . ") { if (\$e instanceof Plain) throw \$e; \$t{$n} = \$e->t; \$l{$n} = \$e->l; \$s{$n} = \$e->s; return {$h}; })"];
        }
        return ["{$call} catch { {$arms} }", "c({$called}, {$handler})"];
    }

    /** The error without data, in each way to have it. */
    private function plain(): string
    {
        return ['Plain', 'Plain', 'plain()', 'Plain { }', '[plain()][0]'][mt_rand(0, 4)];
    }

    /** Both errors, one by one or by the name of a set. */
    private function fails(): string
    {
        return ['Plain, Bad', 'Bad, Plain', 'XP', 'XQ', 'XB, Plain', 'XB, XP'][mt_rand(0, 5)];
    }

    /** @return array{string, string} */
    private function bad(array $scope, int $functions): array
    {
        if (mt_rand(0, 1)) {
            [$a, $b] = $this->value('C', $scope, 2, $functions);

            return [$a, "bad({$b})"];
        }
        [$a, $b] = $this->value('T', $scope, 1, $functions);
        [$c, $d] = $this->value('L', $scope, 1, $functions);
        [$e, $f] = $this->value('S', $scope, 1, $functions);

        return ["Bad { t: {$a}, s: {$e}, l: {$c} }", "new Bad({$b}, {$f}, {$d})"];
    }

    private function type(string $type): string
    {
        if (mt_rand(0, 3) === 0 && str_contains('TLSMOEDUYVB', $type)) {
            return "T{$type}";
        }

        if (isset(self::INSIDE[$type])) {
            return (str_contains('wyz', $type) ? 'Way' : 'Box') . "<{$this->type(self::INSIDE[$type])}>";
        }

        return ['T' => 'string', 'L' => 'list<string>', 'S' => 'S', 'M' => 'list<S>', 'O' => 'string?', 'X' => 'S?', 'I' => 'int?', 'E' => 'E', 'C' => 'Bad', 'D' => 'map<string, string>', 'G' => 'map<int, list<string>>', 'P' => 'P', 'Q' => 'list<P>', 'R' => 'float', 'F' => 'list<float>', 'H' => 'map<string, float>', 'J' => 'float?', 'U' => 'fn(string): string', 'V' => 'list<fn(string): string>', 'W' => 'F', 'Y' => '(fn(string): string)?', 'Z' => 'map<string, fn(string): string>', 'B' => "fn(S): S fails {$this->fails()}", 'A' => 'map<int, list<fn(string): string>>'][$type];
    }

    /**
     * @param bool $goesOn Whether more of the same block comes after this.
     * @return array{string, string, string} In Pep, in PHP, and what closes it there after what comes: a `defer` is the `finally` of all that is behind it.
     */
    private function block(array $scope, int $depth, int $functions, bool $goesOn = false): array
    {
        $pep = $php = $close = '';
        for ($i = $this->mayDefer ? mt_rand(2, 6) : mt_rand(1, 2); $i > 0; $i--) {
            if ($this->mayDefer && mt_rand(0, 11) === 0) {
                $outside = [$this->mayFail, $this->result, $this->inLoop];
                [$this->mayFail, $this->result, $this->inLoop, $this->mayDefer] = [false, null, false, false];
                [$c, $p] = $this->block($scope, (int) (mt_rand(0, 3) === 0), $functions);
                [$this->mayFail, $this->result, $this->inLoop] = $outside;
                $this->mayDefer = true;
                $pep .= "defer {\n{$c}}\n";
                $php .= "try {\n";
                $close = "} finally { if (empty(\$GLOBALS['isOver'])) {\n{$p}} }\n{$close}";
                $ways = [...($this->mayFail ? ['fail', 'fail'] : []), ...($this->result !== null ? ['return', 'return'] : []), ...($this->inLoop ? ['break', 'continue'] : [])];
                if ($ways !== [] && mt_rand(0, 2) > 0) {
                    // Some of the time it leaves early, with what the `defer` may change.
                    [$t, $u] = $this->value('T', $scope, 0, $functions);
                    $way = $ways[array_rand($ways)];
                    [$c, $p] = match ($way) {
                        'fail' => $this->bad($scope, $functions),
                        'return' => $this->value($this->result ?? '', $scope, 1, $functions),
                        default => ['', ''],
                    };
                    $pep .= "if ({$t}).len % 3 == 0 { " . rtrim("{$way} {$c}") . " }\n";
                    $php .= "if (strlen({$u}) % 3 === 0) " . rtrim(($way === 'fail' ? 'throw' : $way) . " {$p}") . ";\n";
                }
            }
            if (mt_rand(0, 3) === 0) {
                // Numbers that change, for the `n` of a struct.
                $numbers = array_values(array_filter($scope, static fn(array $v): bool => $v[1] === 'N' && $v[0][0] === 'n' && !isset($v[3])));
                [$more, $same] = mt_rand(0, 2) === 0 ? $this->constant('N') : [$number = mt_rand(1, 9), $number];
                if ($numbers === [] || mt_rand(0, 2) === 0) {
                    $id = 'n' . $this->names++;
                    $pep .= "let mut {$id} = {$more}\n";
                    $php .= "\${$id} = {$same};\n";
                    $scope[] = [$id, 'N', false];
                } else {
                    $id = $numbers[array_rand($numbers)][0];
                    // Half of the time between making something with it and storing that.
                    $made = mt_rand(0, 1) ? 'v' . $this->names++ : null;
                    if ($made !== null) {
                        [$c, $p] = $this->value('T', $scope, 1, $functions);
                        $pep .= "let {$made} = S { t: {$c}, n: {$id} }\n";
                        $php .= "\${$made} = ['t' => {$p}, 'l' => [], 'n' => \${$id}, 'o' => null, 'f' => 1.0];\n";
                    }
                    $pep .= "{$id} += {$more}\n";
                    $php .= "\${$id} += {$same};\n";
                    if ($made !== null) {
                        $stored = 'v' . $this->names++;
                        $pep .= "let mut {$stored} = {$made}\n";
                        $php .= "\${$stored} = \${$made};\n";
                        $scope[] = [$stored, 'S', true];
                    }
                }
            }
            if (mt_rand(0, 9) === 0) {
                [$t, $u] = $this->value('T', $scope, 1, $functions);
                [$l, $m] = $this->value('L', $scope, 1, $functions);
                [$s, $o] = $this->value('S', $scope, 1, $functions);
                // One in a function in this one would see the other.
                $unused = $this->names++;
                $pep .= ["assert always({$t}, {$l}, {$s}) fails\n", "assert onlyBad({$t}, {$l}, {$s}) fails Bad\n", "if ({$t}).len < 0 {\nlet mut gone{$unused} = {$l}\ngone{$unused}.push(({$s}).t)\nprogram.exit(9)\n}\n"][$which = mt_rand(0, 2)];
                $php .= $which === 2 ? "nothing({$u});\n" : "nothing({$u}, {$m}, {$o});\n";
            }
            $type = 'TLSMOXIETLSMDGDGPQRRFFHJUUUVVWWYZBAAksuolwyzCCc'[mt_rand(0, 46)];
            $id = 'v' . $this->names++;
            [$x, $y] = $this->value($type, $scope, 2, $functions);
            $variables = array_values(array_filter($scope, static fn(array $v): bool => $v[2]));
            $kind = mt_rand(0, $depth > 0 ? 15 : 8);
            if ($kind <= 2 || $variables === []) {
                $changes = mt_rand(0, 2) > 0;
                $pep .= ($changes ? 'let mut' : 'let') . " {$id}: {$this->type($type)} = {$x}\n";
                $php .= "\${$id} = {$y};\n";
                $scope[] = [$id, $type, $changes];
            } elseif ($kind <= 6) {
                [$c, $p] = $this->change($variables[array_rand($variables)], $scope, $functions);
                $pep .= $c;
                $php .= $p;
            } elseif ($kind <= 8) {
                [$c, $p] = $this->show($scope[array_rand($scope)]);
                $pep .= $c;
                $php .= $p;
            } elseif ($kind === 15) {
                [$c, $p] = $this->compared($scope[array_rand($scope)], $scope, $functions);
                [$a, $b] = $this->block($scope, $depth - 1, $functions);
                $pep .= "if {$c} {\n{$a}} else { print(\"other\") }\n";
                $php .= "if ({$p}) {\n{$b}} else p('other');\n";
            } elseif ($kind === 9) {
                [$a, $b] = $this->block($scope, $depth - 1, $functions);
                [$c, $d] = $this->block($scope, $depth - 1, $functions);
                [$t, $u] = $this->value('T', $scope, 1, $functions);
                $pep .= "if ({$t}).len % 2 == 0 {\n{$a}} else {\n{$c}}\n";
                $php .= "if (strlen({$u}) % 2 == 0) {\n{$b}} else {\n{$d}}\n";
            } elseif ($kind === 12) {
                $of = ['O', 'X', 'I', 'J', 'Y'][mt_rand(0, 4)];
                [$o, $m] = $this->value($of, $scope, 2, $functions);
                [$a, $b] = $this->block([...$scope, [$id, ['O' => 'T', 'X' => 'S', 'I' => 'N', 'J' => 'R', 'Y' => 'U'][$of], false]], $depth - 1, $functions);
                $isOther = $of !== 'I' && mt_rand(0, 2) === 0;
                [$c, $d, $closeOther] = $this->block($scope, $depth - 1, $functions, $isOther);
                if ($isOther) {
                    // The same with a block after `??`, that makes the value and gives it away, or leaves.
                    $is = ['O' => 'T', 'X' => 'S', 'J' => 'R', 'Y' => 'U'][$of];
                    [$e, $f] = $this->value($is, $scope, 2, $functions);
                    [$t, $u] = $this->value('T', $scope, 0, $functions);
                    [$leave, $same] = $this->mayFail ? ["if ({$t}).len > 2 { fail Plain }\n", "if (strlen({$u}) > 2) throw new Plain();\n"] : ['', ''];
                    $made = 'v' . $this->names++;
                    $pep .= "let m{$id}: {$this->type($of)} = {$o}\nlet mut {$id} = m{$id} ?? {\n{$c}let mut {$made} = {$e}\n{$leave}{$made}\n}\n";
                    $php .= "if ((\${$id} = {$m}) === null) {\n{$d}\${$made} = {$f};\n{$same}\${$id} = \${$made};\n{$closeOther}}\n";
                    $scope[] = [$id, $is, true];
                    continue;
                }
                // On its own `none` does not say what is missing.
                $pep .= "let m{$id}: {$this->type($of)} = {$o}\nif let {$id} = m{$id} {\n{$a}} else {\n{$c}}\n";
                $php .= "if ((\${$id} = {$m}) !== null) {\n{$b}} else {\n{$d}}\n";
            } elseif ($kind === 13) {
                [$e, $m] = $this->value('E', $scope, 2, $functions);
                $arms = '';
                $php .= "\${$id} = {$m};\n";
                foreach ($this->variants($id) as $number => [$pattern, $names, $take]) {
                    [$a, $b] = $this->block([...$scope, ...$names], $depth - 1, $functions);
                    $arms .= "{$pattern} -> {\n{$a}}\n";
                    $php .= ($number === 0 ? '' : 'else') . "if (\${$id}[0] === {$number}) {\n{$take}{$b}}\n";
                }
                $pep .= "match {$e} {\n{$arms}}\n";
            } elseif ($kind === 14) {
                // By what is in a text or a list.
                [$t, $u] = $this->value('T', $scope, 1, $functions);
                [$l, $m] = $this->value('L', $scope, 1, $functions);
                [$a, $b] = $this->block($scope, $depth - 1, $functions);
                [$c, $d] = $this->block([...$scope, ["x{$id}", 'T', false], ["y{$id}", 'T', false]], $depth - 1, $functions);
                [$e, $f] = $this->value('T', [["x{$id}", 'T', false]], 1, 0);
                $pep .= "match {$t} {\n\"t1\" | \"cut\" -> {\n{$a}}\n_ -> print(match {$l} { [\"t2\", _] -> \"t2\", [x{$id}] -> {$e}, _ -> \"\" })\n}\nif let x{$id} = {$l}.get(0) { if let y{$id} = {$l}.get(1) {\n{$c}} }\n";
                if (preg_match('/^\w+$/', $l) !== 1) {
                    // Only of a variable, or it would be made several times.
                    $pep = substr($pep, 0, (int) strrpos($pep, "if let x{$id} ="));
                    $d = null;
                }
                $php .= "\$u = {$u};\nif (\$u === 't1' || \$u === 'cut') {\n{$b}} else { \$m{$id} = {$m}; p(count(\$m{$id}) === 2 && \$m{$id}[0] === 't2' ? 't2' : (count(\$m{$id}) === 1 && [\$x{$id} = \$m{$id}[0]] ? {$f} : '')); }\n"
                    . ($d === null ? '' : "if ((\$x{$id} = {$m}[0] ?? null) !== null && (\$y{$id} = {$m}[1] ?? null) !== null) {\n{$d}}\n");
            } else {
                // Over a variable when there is one, as its own loop may change it.
                $lists = array_values(array_filter($scope, static fn(array $v): bool => $v[1] === 'L' || $v[1] === 'M'));
                $list = $lists === [] ? null : $lists[array_rand($lists)];
                [$l, $m] = $list === null ? $this->value('M', $scope, 1, $functions) : [$list[0], "\${$list[0]}"];
                $inLoop = $this->inLoop;
                $this->inLoop = true;
                [$a, $b] = $this->block([...$scope, [$id, ($list[1] ?? 'M') === 'L' ? 'T' : 'S', false]], $depth - 1, $functions);
                $this->inLoop = $inLoop;
                $leave = mt_rand(0, 1) ? 'break' : 'continue';
                $count = 'k' . $this->names++;
                $pep .= "let mut {$count} = 0\nfor {$id} in {$l} {\n{$count} += 1\nif {$count} > 3 { {$leave} }\n{$a}}\n";
                $php .= "\${$count} = 0;\nforeach ({$m} as \${$id}) {\n\${$count}++;\nif (\${$count} > 3) {$leave};\n{$b}}\n";
            }
        }
        foreach ($scope as $variable) {
            if (mt_rand(0, 2) === 0) {
                [$c, $p] = $this->show($variable);
                $pep .= $c;
                $php .= $p;
            }
        }

        return [$pep, $goesOn ? $php : $php . $close, $close];
    }

    /** Whether a variable is the same as another value, or a list has that in it. */
    private function compared(array $variable, array $scope, int $functions): array
    {
        [$v, $type] = $variable;
        if ($type === 'N') {
            return ["{$v} == 3", "\${$v} === 3"];
        }
        if (mt_rand(0, 4) === 0) {
            [$x, $y] = mt_rand(0, 1) ? [$v, "\${$v}"] : $this->value($type, $scope, 0, $functions);

            return ["isSame({$v}, {$x})", "same(\${$v}, {$y})"];
        }
        if (($type === 'L' || $type === 'M') && mt_rand(0, 2) === 0) {
            [$x, $y] = $this->question($type === 'L' ? 'T' : 'S', 0, $scope);

            return mt_rand(0, 1) ? ["{$v}.any({$x})", "found(\${$v}, {$y}) !== null"] : ["{$v}.all({$x})", "all(\${$v}, {$y})"];
        }
        if ($type === 'T' && mt_rand(0, 2) === 0) {
            // Often with the same values, and then not.
            [$x, $y] = mt_rand(0, 1) ? [$v, "\${$v}"] : $this->value('T', $scope, 0, $functions);
            [$l, $m] = $this->value('L', $scope, 0, $functions);

            return ["tail({$v} + \"\", {$l}) == tail({$x}, {$l})", "same(tail(\${$v}, {$m}), tail({$y}, {$m}))"];
        }
        $item = ['L' => 'T', 'M' => 'S', 'F' => 'R', 'Q' => 'P', 'V' => 'U'][$type] ?? null;
        if ($item !== null && mt_rand(0, 1)) {
            [$x, $y] = $this->value($item, $scope, 1, $functions);

            return mt_rand(0, 1)
                ? ["{$v}.contains({$x})", "place(\${$v}, {$y}) !== null"]
                : ["({$v}.indexOf({$x}) ?? -1) > 0", "place(\${$v}, {$y}) > 0"];
        }
        // On its own an `if` does not know how much a function may fail with.
        [$x, $y] = $this->value($type, $scope, $type === 'U' || $type === 'B' ? 0 : 1, $functions);
        $isEqual = mt_rand(0, 2) > 0;

        return ["{$v} " . ($isEqual ? '==' : '!=') . " ({$x})", ($isEqual ? '' : '!') . "same(\${$v}, {$y})"];
    }

    /** What to write for each variant of E, the names it takes, and how PHP takes them. */
    private function variants(string $id): array
    {
        return [
            ['Empty', [], ''],
            ["Two { t: t{$id}, l: l{$id} }", [["t{$id}", 'T', false], ["l{$id}", 'L', false]], "[, \$t{$id}, \$l{$id}] = \${$id};\n"],
            ["One { s: s{$id} }", [["s{$id}", 'S', false]], "[, \$s{$id}] = \${$id};\n"],
            ["More { o: o{$id} }", [["o{$id}", 'O', false]], "[, , \$o{$id}] = \${$id};\n"],
        ];
    }

    private function show(array $variable): array
    {
        [$v, $type] = $variable;
        if (isset(self::INSIDE[$type])) {
            [$show, $same] = [
                'T' => ['fn(x) { x }', 'fn($x) => $x'],
                'S' => ['fn(x) { "{x.t}{x.l.len}" }', "fn(\$x) => \$x['t'] . count(\$x['l'])"],
                'U' => ['fn(x) { x("q") }', "fn(\$x) => \$x('q')"],
                'O' => ['fn(x) { x ?? "none" }', "fn(\$x) => \$x ?? 'none'"],
                'L' => ['fn(x) { x.join("+") }', "fn(\$x) => implode('+', \$x)"],
                'V' => ['fn(x) { "{x.len}" }', 'fn($x) => (string) count($x)'],
                'C' => ['fn(x) { "{x.t}{x.l.len}" }', "fn(\$x) => \$x['t'] . count(\$x['l'])"],
            ][self::INSIDE[$type]];
            $tell = str_contains('wyz', $type) ? 'tellWay' : 'tellBox';

            return ["print({$tell}({$v}, {$show}))\n", "p({$tell}(\${$v}, {$same}));\n"];
        }

        return match ($type) {
            'T', 'N' => ["print({$v})\n", "p(\${$v});\n"],
            'L' => ["for q in {$v} { print(q) }\n", "foreach (\${$v} as \$q) p(\$q);\n"],
            'S' => ["print(\"{{$v}.t}/{{$v}.l.len}/{{$v}.n}/{{$v}.o ?? \"-\"}/{{$v}.f}\")\nfor q in {$v}.l { print(q) }\n", "p(\${$v}['t'] . '/' . count(\${$v}['l']) . '/' . \${$v}['n'] . '/' . (\${$v}['o'] ?? '-') . '/' . f(\${$v}['f']));\nforeach (\${$v}['l'] as \$q) p(\$q);\n"],
            'C' => ["print(\"{{$v}.t} {{$v}.s.t} {{$v}.s.l.len}\")\nfor q in {$v}.l { print(q) }\n", "p(\${$v}['t'] . ' ' . \${$v}['s']['t'] . ' ' . count(\${$v}['s']['l']));\nforeach (\${$v}['l'] as \$q) p(\$q);\n"],
            'O' => ["print({$v} ?? \"none\")\n", "p(\${$v} ?? 'none');\n"],
            'I' => ["print({$v} ?? -5)\nprint({$v} == none)\n", "p(\${$v} ?? -5);\np(\${$v} === null);\n"],
            'X' => ["if let q = {$v} { print(\"{q.t} {q.n} {q.l.len} {q.o ?? \"-\"}\") } else { print(\"none\") }\n", "p(\${$v} === null ? 'none' : \${$v}['t'] . ' ' . \${$v}['n'] . ' ' . count(\${$v}['l']) . ' ' . (\${$v}['o'] ?? '-'));\n"],
            'P', 'R' => ["print({$v})\n", "p(\${$v});\n"],
            'U' => ["print({$v}(\"u\"))\n", "p(\${$v}('u'));\n"],
            'V' => ["for q in {$v} { print(q(\"v\")) }\n", "foreach (\${$v} as \$q) p(\$q('v'));\n"],
            'W' => ["print({$v}.f({$v}.t))\nif let q = {$v}.g { print((q(S { t: {$v}.t }) catch { _ -> S { t: \"failed\" } }).t) }\n", "p(\${$v}['f'](\${$v}['t']));\nif (\${$v}['g'] !== null) p(c(\${$v}['g'], [['t' => \${$v}['t'], 'l' => [], 'n' => 7, 'o' => null, 'f' => 1.0]], fn(\$e) => ['t' => 'failed'])['t']);\n"],
            'Y' => ["if let q = {$v} { print(q(\"y\")) } else { print(\"none\") }\n", "p(\${$v} === null ? 'none' : \${$v}('y'));\n"],
            'Z' => ["for q, r in {$v} { print(q + r(q)) }\n", "foreach (\${$v} as \$q => \$r) p(\$q . \$r((string) \$q));\n"],
            'B' => ["print(({$v}(S { t: \"four\" }) catch { _ -> S { t: \"failed\" } }).t)\n", "p(c(\${$v}, [['t' => 'four', 'l' => [], 'n' => 7, 'o' => null, 'f' => 1.0]], fn(\$e) => ['t' => 'failed'])['t']);\n"],
            'A' => ["for q, r in {$v} { for s in r { print(s(\"a{q}\")) } }\n", "foreach (\${$v} as \$q => \$r) foreach (\$r as \$s) p(\$s('a' . \$q));\n"],
            'F' => ["for q in {$v} { print(q) }\nfor q in {$v}.sorted() { print(\"<{q}>\") }\nprint(json.write({$v}))\n", "foreach (\${$v} as \$q) p(\$q);\nforeach (sorted(\${$v}) as \$q) p('<' . f(\$q) . '>');\np(f(\${$v}));\n"],
            'H' => ["for q, r in {$v} { print(\"{q} {r}\") }\n", "foreach (\${$v} as \$q => \$r) p(\$q . ' ' . f(\$r));\n"],
            'J' => ["print({$v} ?? -5)\nprint({$v} == none)\n", "p(\${$v} ?? -5.0);\np(\${$v} === null);\n"],
            'Q' => ["for q in {$v} { print(q) }\n", "foreach (\${$v} as \$q) p(\$q);\n"],
            'D' => ["print({$v}.len)\nfor q, r in {$v} { print(q + \"=\" + r) }\n", "p(count(\${$v}));\nforeach (\${$v} as \$q => \$r) p(\$q . '=' . \$r);\n"],
            'G' => ["for q, r in {$v} { print(\"{q} {r.len}\")\nfor s in r { print(s) } }\nprint({$v}.has(3))\n", "foreach (\${$v} as \$q => \$r) { p(\$q . ' ' . count(\$r)); foreach (\$r as \$s) p(\$s); }\np(isset(\${$v}[3]));\n"],
            'E' => ["print(showE({$v}))\n", "p(showE(\${$v}));\n"],
            'M' => ["for q in {$v} { print(\"{q.t} {q.l.len}\")\nfor r in q.l { print(r) } }\n", "foreach (\${$v} as \$q) { p(\$q['t'] . ' ' . count(\$q['l'])); foreach (\$q['l'] as \$r) p(\$r); }\n"],
        };
    }

    private function change(array $variable, array $scope, int $functions): array
    {
        [$v, $type] = $variable;
        [$t, $u] = $this->value('T', $scope, 2, $functions);
        [$x, $y] = $this->value($type, $scope, 2, $functions);
        [$l, $m] = $this->value('L', $scope, 2, $functions);
        [$s, $o] = $this->value('S', $scope, 2, $functions);
        [$x2, $y2] = $this->value('O', $scope, 2, $functions);
        [$pc, $pp] = $this->value('P', $scope, 1, $functions);
        [$t3, $u3] = $this->value('T', $scope, 1, $functions);
        [$r, $z] = $this->value('R', $scope, 1, $functions);
        [$uc, $up] = $this->value('U', $scope, 1, $functions);
        [$gc, $gp] = mt_rand(0, 2) === 0 ? ['none', 'null'] : $this->value('B', $scope, 1, $functions);
        if (($type === 'G' || $type === 'H') && preg_match('/^\w+$/', $t) !== 1) {
            $t = "({$t})";
        }
        $popped = 'v' . $this->names++;
        [$from, $to] = [mt_rand(-4, 4), mt_rand(-4, 6)];
        // What all lists can do, with an item out of the list itself as well.
        $more = match ($type) {
            'L' => [$t, $u, '"none"', "'none'"],
            'M' => [$s, $o, null, null],
            'F' => [$r, $z, '0.0', '0.0'],
            'V' => [$uc, $up, null, null],
            default => null,
        };
        $ofLists = $more === null ? [] : [
            ["{$v}.insert({$v}.len / 2, {$more[0]})\n", "\$u = {$more[1]}; array_splice(\${$v}, intdiv(count(\${$v}), 2), 0, [\$u]);\n"],
            ["if {$v}.len > 0 { {$v}.insert(0, {$v}[{$v}.len - 1]) }\n", "if (count(\${$v}) > 0) array_unshift(\${$v}, \${$v}[count(\${$v}) - 1]);\n"],
            ["let {$popped} = {$v}.remove({$from})\n{$v} += {$x}\nif let q = {$popped} { {$v}.push(q) }\n", "\${$popped} = \${$v}[{$from}] ?? null; if (\${$popped} !== null) array_splice(\${$v}, {$from}, 1);\n\$u = {$y}; array_push(\${$v}, ...\$u);\nif (\${$popped} !== null) \${$v}[] = \${$popped};\n"],
            ["{$v} += {$v}\n", "array_push(\${$v}, ...\${$v});\n"],
            ["{$v} = {$v} + {$x}\n", "\${$v} = array_merge(\${$v}, {$y});\n"],
            ["let {$popped} = {$v}.slice({$from}, {$to})\n{$v}.insert(0, {$more[0]})\n{$v} = {$popped} + {$v}.reversed()\n", "\${$popped} = slice(\${$v}, {$from}, {$to});\n\$u = {$more[1]}; array_unshift(\${$v}, \$u);\n\${$v} = array_merge(\${$popped}, array_reverse(\${$v}));\n"],
            ["for q in {$v}.slice(0, 2) { {$v}.push(q)\n{$v}.remove(0) }\n", "foreach (array_slice(\${$v}, 0, 2) as \$q) { \${$v}[] = \$q; array_shift(\${$v}); }\n"],
            ...($type === 'M' || $type === 'V' ? [] : [["{$v} = {$v}.unique()\n", "\${$v} = unique(\${$v});\n"], ["print({$v}.max() ?? {$more[2]})\n", "p(\${$v} === [] ? {$more[3]} : most(\${$v}));\n"]]),
            ...(mt_rand(0, 3) === 0 ? [["{$v}.clear()\n", "\${$v} = [];\n"]] : []),
        ];
        if ($type === 'L' || $type === 'M') {
            // What a function gave out of it stays what it was when the list changes.
            [$f, $g] = $this->question($type === 'L' ? 'T' : 'S', 0, $scope);
            [$k, $up] = $type === 'L' ? $this->unnamed(['T'], 'T', false, true, $scope) : ['keepS', "__NAMESPACE__ . '\\keepS'"];
            [$some, $of] = [
                ["{$v}.filter({$f})", "filtered(\${$v}, {$g})"],
                ["{$v}.map({$k})", "mapped(\${$v}, {$up})"],
                $type === 'L' ? ["{$v}.sorted(fn(x{$popped}, y{$popped}) { x{$popped} < y{$popped} })", "by(\${$v}, fn(\$x) => \$x, 1)"] : ["{$v}.sorted(fn(x{$popped}, y{$popped}) { x{$popped}.t > y{$popped}.t })", "by(\${$v}, fn(\$x) => \$x['t'], -1)"],
                ["[{$v}.find({$f}) ?? {$more[0]}]", "[found(\${$v}, {$g}) ?? {$more[1]}]"],
            ][mt_rand(0, 3)];
            [$show, $same] = $this->show([$popped, $type]);
            $change = ["{$v} = {$x}\n", "\${$v} = {$y};\n"];
            array_push($ofLists, ...array_fill(0, 4, ["let {$popped} = {$some}\n{$v}.remove(0)\n{$v}.push({$more[0]})\n{$change[0]}{$show}", "\${$popped} = {$of};\narray_shift(\${$v}); \${$v}[] = {$more[1]};\n{$change[1]}{$same}"]));
        }
        if ($type === 'T' || $type === 'S') {
            // A function gives back what it remembers, which has a part of the variable in it.
            [$list, $f] = [$type === 'T' ? 'L' : 'M', 'v' . $this->names++];
            [$show, $same] = $this->show([$popped, $list]);
            [$c, $p] = mt_rand(0, 1) ? ["{$f}()", "{$f}()"] : ["[1].map(fn(x{$popped}) { {$f}() })[0]", "{$f}()"];
            $ofLists = [["let l{$popped} = [{$v}]\nlet {$f} = fn(): {$this->type($list)} { l{$popped} }\nlet {$popped} = {$c}\n{$v} = {$x}\n{$show}", "\$l{$popped} = [\${$v}];\n\${$f} = function () use (\$l{$popped}) { return \$l{$popped}; };\n\${$popped} = \${$p};\n\${$v} = {$y};\n{$same}"]];
        }
        if ($type === 'D' || $type === 'G') {
            $ofLists = [["{$v} = {$v}.merged({$x})\n", "\${$v} = array_replace(\${$v}, {$y});\n"], ["let {$popped} = {$x}.merged({$v})\n{$v}.clear()\n{$v} = {$popped}\n", "\${$v} = array_replace({$y}, \${$v});\n"]];
            // Only of a value that says what it is.
            $ofLists = $x[0] === '[' && $x[1] === ']' || str_starts_with($x, 'if') || str_contains($x, '[]') ? [$ofLists[0]] : $ofLists;
        }
        if (isset(self::INSIDE[$type]) && !str_contains('wyz', $type)) {
            [$a, $b] = $this->value(self::INSIDE[$type], $scope, 1, $functions);
        }
        $choices = match ($type) {
            'O', 'X', 'I', 'E', 'P', 'U', 'Y', 'B', 'w', 'y', 'z' => [],
            'C' => [
                ["{$v}.t = {$t}\n{$v}.s = {$s}\n", "\$u = {$u}; \${$v}['t'] = \$u; \$u = {$o}; \${$v}['s'] = \$u;\n"],
                ["{$v}.l.push({$t})\nif {$v}.l.len > 12 { {$v}.l = [] }\n", "\$u = {$u}; \${$v}['l'][] = \$u; if (count(\${$v}['l']) > 12) \${$v}['l'] = [];\n"],
                ["let {$popped} = {$v}\n{$v} = Bad { ...{$v}, l: {$l} }\nprint({$popped}.t + {$popped}.l.join(\"\"))\n", "\${$popped} = \${$v};\n\$u = {$m}; \${$v}['l'] = \$u;\np(\${$popped}['t'] . implode('', \${$popped}['l']));\n"],
                // Failed with, and out of the arm into a variable again.
                ["let {$popped} = {$v}\n{$v} = failedWith({$popped}, {$t}) catch { Bad { t: t{$popped}, l: l{$popped}, s: s{$popped} } -> Bad { s: s{$popped}, l: l{$popped}, t: t{$popped} + \"!\" } }\nif {$v}.t.len > 200 { {$v} = {$popped} }\n", "\${$popped} = \${$v};\nif (strlen({$u}) % 2 === 0) \${$v}['t'] .= '!';\nif (strlen(\${$v}['t']) > 200) \${$v} = \${$popped};\n"],
            ],
            'k', 's', 'u', 'o', 'l', 'c' => [
                ["{$v}.one = {$a}\n", "\$u = {$b}; \${$v}['one'] = \$u;\n"],
                ["{$v} = Box { ...{$v}, all: [{$a}, {$v}.one] }\n", "\$u = {$b}; \${$v}['all'] = [\$u, \${$v}['one']];\n"],
                ["let {$popped} = Box { ...{$v}, one: {$a} }\n{$v}.all.push({$popped}.one)\n{$v} = Box { ...{$popped}, all: {$v}.all.slice(0, 3) }\n", "\$u = {$b}; \${$v}['one'] = \$u; \${$v}['all'][] = \$u; \${$v}['all'] = array_slice(\${$v}['all'], 0, 3);\n"],
                ["{$v}.o = {$a}\n", "\$u = {$b}; \${$v}['o'] = \$u;\n"],
                ["{$v}.all.push({$a})\nif {$v}.all.len > 9 { {$v}.all = [{$v}.one] }\n", "\$u = {$b}; \${$v}['all'][] = \$u; if (count(\${$v}['all']) > 9) \${$v}['all'] = [\${$v}['one']];\n"],
                ["{$v}.more[\"m\"] = {$a}\nlet {$popped} = {$v}\n{$v}.more.remove(\"a\")\n{$v}.one = unboxed({$popped}, 2)\n", "\$u = {$b}; \${$v}['more']['m'] = \$u; \$u = unboxed(\${$v}, 2); unset(\${$v}['more']['a']); \${$v}['one'] = \$u;\n"],
            ],
            'V' => [
                ["{$v}.push({$uc})\n", "\$u = {$up}; \${$v}[] = \$u;\n"],
                ["if {$v}.len > 0 { {$v}[0] = {$uc}\nprint({$v}[{$v}.len - 1]({$t})) }\n", "if (count(\${$v}) > 0) { \$u = {$up}; \${$v}[0] = \$u; p(\${$v}[count(\${$v}) - 1]({$u})); }\n"],
                ["if let {$popped} = {$v}.pop() { print({$popped}({$t})) }\n", "if ((\${$popped} = array_pop(\${$v})) !== null) p(\${$popped}({$u}));\n"],
            ],
            'W' => [
                ["{$v}.f = {$uc}\n", "\$u = {$up}; \${$v}['f'] = \$u;\n"],
                ["{$v}.g = {$gc}\n", "\$u = {$gp}; \${$v}['g'] = \$u;\n"],
                ["{$v}.t = {$v}.f({$t})\n", "\$u = \${$v}['f']({$u}); \${$v}['t'] = \$u;\n"],
            ],
            'A' => [
                ["({$v}[({$t}).len % 7] ?? []).push({$uc})\n", "\$k = strlen({$u}) % 7; \$u = {$up}; \${$v}[\$k][] = \$u;\n"],
                ["({$v}[({$t}).len % 5] ?? [{$uc}]).push({$uc})\n", "\$k = strlen({$u}) % 5; \$u = {$up}; if (!isset(\${$v}[\$k])) \${$v}[\$k] = [{$up}]; \${$v}[\$k][] = \$u;\n"],
                ["{$v}[4] = {$v}[2] ?? [{$uc}]\n", "\$u = \${$v}[2] ?? [{$up}]; \${$v}[4] = \$u;\n"],
                ["let {$popped} = {$v}.remove(3) ?? [{$uc}]\nprint(({$popped}.get(0) ?? up0)({$t3}))\n", "\${$popped} = \${$v}[3] ?? [{$up}]; unset(\${$v}[3]);\np((\${$popped}[0] ?? __NAMESPACE__ . '\\up0')({$u3}));\n"],
            ],
            'Z' => [
                ["{$v}[{$t}] = {$uc}\n", "\$k = {$u}; \$u = {$up}; \${$v}[\$k] = \$u;\n"],
                ["print(({$v}.remove({$t}) ?? up0)(\"z\"))\n", "\$k = {$u}; \$u = \${$v}[\$k] ?? __NAMESPACE__ . '\\up0'; unset(\${$v}[\$k]);\np(\$u('z'));\n"],
            ],
            // Not larger and larger, as JSON has no inf.
            'R' => [
                ["{$v} += {$r}\nif {$v}.abs() > 1e9 { {$v} = 0.5 }\n", "\$u = {$z}; \${$v} += \$u;\nif (abs(\${$v}) > 1e9) \${$v} = 0.5;\n"],
                ["{$v} -= ({$t}).len\n", "\$u = strlen({$u}); \${$v} -= \$u;\n"],
                ["{$v} = {$v} * 0.75 - 3 / (({$r}).abs() + 1)\n", "\${$v} = \${$v} * 0.75 - 3 / (abs({$z}) + 1);\n"],
            ],
            'J' => [["({$v} ?? {$r}) *= 0.5\n({$v} ?? 1) -= 1\n", "\${$v} ??= {$z}; \${$v} *= 0.5; \${$v} -= 1;\n"]],
            'F' => [
                ["{$v}.push({$r})\n", "\$u = {$z}; \${$v}[] = \$u;\n"],
                ["if {$v}.len > 0 { {$v}[{$v}.len - 1] = {$r} }\n", "if (count(\${$v}) > 0) { \$u = {$z}; \${$v}[count(\${$v}) - 1] = \$u; }\n"],
                ["let {$popped} = {$v}.pop()\nprint({$popped} ?? 0)\n", "\${$popped} = array_pop(\${$v});\np(\${$popped} ?? 0.0);\n"],
                ["for q, r in {$v} { {$v}[q] = r / 4 + q }\n", "foreach (\${$v} as \$q => \$r) \${$v}[\$q] = \$r / 4 + \$q;\n"],
                ["{$v} = {$v}.sorted()\n", "\${$v} = sorted(\${$v});\n"],
            ],
            'H' => [
                ["{$v}[{$t}] = {$r}\n", "\$k = {$u}; \$u = {$z}; \${$v}[\$k] = \$u;\n"],
                ["({$v}[\"t{$popped}\"] ?? {$r}) /= 8\n", "\$u = \${$v}['t{$popped}'] ?? {$z}; \${$v}['t{$popped}'] = \$u / 8;\n"],
                ["let {$popped} = {$v}.remove({$t})\nprint({$popped} ?? 0)\n", "\$k = {$u}; \${$popped} = \${$v}[\$k] ?? 0.0; unset(\${$v}[\$k]);\np(\${$popped});\n"],
            ],
            'Q' => [["{$v}.push({$pc})\n", "\$u = {$pp}; \${$v}[] = \$u;\n"], ["if {$v}.len > 0 { {$v}[0] = {$pc} }\n", "if (count(\${$v}) > 0) { \$u = {$pp}; \${$v}[0] = \$u; }\n"]],
            'D' => [
                ["{$v}[{$t}] = {$t3}\n", "\$k = {$u}; \$u = {$u3}; \${$v}[\$k] = \$u;\n"],
                ["{$v}[{$t}] = {$t3}\n", "\$k = {$u}; \$u = {$u3}; \${$v}[\$k] = \$u;\n"],
                ["({$v}[{$t}] ?? {$t3}) += \"+\"\n", "\$k = {$u}; if (!isset(\${$v}[\$k])) { \$u = {$u3}; \${$v}[\$k] = \$u; } \${$v}[\$k] .= '+';\n"],
                ["let {$popped} = {$v}.remove({$t})\nprint({$popped} ?? \"none\")\n", "\$k = {$u}; \${$popped} = \${$v}[\$k] ?? null; unset(\${$v}[\$k]);\np(\${$popped} ?? 'none');\n"],
                ["for q in {$v}.keys() { {$v}[q] = \"new\" + q }\n", "foreach (array_keys(\${$v}) as \$q) \${$v}[\$q] = 'new' . \$q;\n"],
                ["for q, r in {$v} { if r.len % 2 == 0 { {$v}.remove(q) } else { {$v}[r] = q } }\n", "foreach (\${$v} as \$q => \$r) { if (strlen(\$r) % 2 === 0) unset(\${$v}[\$q]); else \${$v}[\$r] = (string) \$q; }\n"],
            ],
            'G' => [
                ["({$v}[({$t}).len % 7] ?? []).push({$t3})\n", "\$k = strlen({$u}) % 7; \$u = {$u3}; \${$v}[\$k][] = \$u;\n"],
                ["({$v}[({$t}).len % 7] ?? {$l}).push({$t3})\n", "\$k = strlen({$u}) % 7; \$u = {$u3}; if (!isset(\${$v}[\$k])) { \$m = {$m}; \${$v}[\$k] = \$m; } \${$v}[\$k][] = \$u;\n"],
                ["{$v}[{$t}.len % 7] = {$l}\n", "\$k = strlen({$u}) % 7; \$u = {$m}; \${$v}[\$k] = \$u;\n"],
                ["let {$popped} = {$v}.remove(3) ?? []\nprint({$popped}.len)\n", "\${$popped} = \${$v}[3] ?? []; unset(\${$v}[3]);\np(count(\${$popped}));\n"],
                ["({$v}[({$t}).len % 5] ?? {$l}) += {$l}\n", "\$k = strlen({$u}) % 5; \$n = {$m}; if (!isset(\${$v}[\$k])) { \${$v}[\$k] = {$m}; } array_push(\${$v}[\$k], ...\$n);\n"],
                ["{$v}[4] = {$v}[2] ?? {$l}\n", "\$u = \${$v}[2] ?? {$m}; \${$v}[4] = \$u;\n"],
            ],
            // Text is cut now and then, or it would double its way out of memory.
            'T' => [["{$v} += {$t}\nif {$v}.len > 200 { {$v} = \"cut\" }\n", "\$u = {$u}; \${$v} .= \$u;\nif (strlen(\${$v}) > 200) \${$v} = 'cut';\n"], ["let {$popped} = ({$uc})({$v})\n{$v} = {$t}\nprint({$popped})\n", "\${$popped} = ({$up})(\${$v});\n\${$v} = {$u};\np(\${$popped});\n"]],
            'L' => [
                ["{$v}.push({$t})\n", "\$u = {$u}; \${$v}[] = \$u;\n"],
                ["if {$v}.len > 0 { {$v}[{$v}.len - 1] = {$t} }\n", "if (count(\${$v}) > 0) { \$u = {$u}; \${$v}[count(\${$v}) - 1] = \$u; }\n"],
                ["let {$popped} = {$v}.pop()\nprint({$popped} ?? \"none\")\n", "\${$popped} = array_pop(\${$v});\np(\${$popped} ?? 'none');\n"],
                ["if {$v}.len > 0 { {$v}[0] += \"+\" }\n", "if (count(\${$v}) > 0) \${$v}[0] .= '+';\n"],
            ],
            'S' => [
                ["{$v}.t = {$t}\n", "\$u = {$u}; \${$v}['t'] = \$u;\n"],
                ["{$v}.f = {$r}\n{$v}.f += {$v}.n\n", "\$u = {$z}; \${$v}['f'] = \$u; \${$v}['f'] += \${$v}['n'];\n"],
                ["{$v}.o = {$x2}\n", "\$u = {$y2}; \${$v}['o'] = \$u;\n"],
                ["{$v}.l = {$l}\n", "\$u = {$m}; \${$v}['l'] = \$u;\n"],
                ["let f{$popped} = keepS\nlet {$popped} = f{$popped}({$v})\n{$v}.t += \"+\"\n{$v}.l = {$l}\nprint({$popped}.t + {$popped}.l.join(\"\"))\n", "\${$popped} = \${$v};\n\${$v}['t'] .= '+'; \$u = {$m}; \${$v}['l'] = \$u;\np(\${$popped}['t'] . implode('', \${$popped}['l']));\n"],
                // Made from itself, and from one that gets another value then, or is not used again.
                ["{$v} = S { ...{$v}, t: {$t}, l: {$l} }\n", "\${$v} = array_replace(\${$v}, ['t' => {$u}, 'l' => {$m}]);\n"],
                ["{$v} = S { ...{$v}, t: {$v}.t + {$v}.l.join(\"\").slice(0, 9), o: {$x2} }\nif {$v}.t.len > 200 { {$v}.t = \"cut\" }\n", "\${$v} = array_replace(\${$v}, ['t' => \${$v}['t'] . substr(implode('', \${$v}['l']), 0, 9), 'o' => {$y2}]);\nif (strlen(\${$v}['t']) > 200) \${$v}['t'] = 'cut';\n"],
                ["let mut {$popped} = [S { ...{$v}, n: 3 }, S { ...{$v}, o: {$x2} }]\n{$v} = {$x}\n{$popped}[1].l.push({$t3})\n{$popped}[0].t += \"+\"\nprint({$popped}[0].t + {$popped}[1].t + {$popped}[1].l.join(\"\"))\n", "\${$popped} = [array_replace(\${$v}, ['n' => 3]), array_replace(\${$v}, ['o' => {$y2}])];\n\${$v} = {$y};\n\$u = {$u3}; \${$popped}[1]['l'][] = \$u;\n\${$popped}[0]['t'] .= '+';\np(\${$popped}[0]['t'] . \${$popped}[1]['t'] . implode('', \${$popped}[1]['l']));\n"],
                ["let mut {$popped} = S { ...{$v}, l: {$l} }\n{$v} = {$x}\n{$popped}.t += {$popped}.o ?? \"+\"\nprint({$popped}.t)\n", "\${$popped} = array_replace(\${$v}, ['l' => {$m}]);\n\${$v} = {$y};\n\${$popped}['t'] .= \${$popped}['o'] ?? '+';\np(\${$popped}['t']);\n"],
                ["{$v}.l.push({$t})\n{$v}.n += 1\n", "\$u = {$u}; \${$v}['l'][] = \$u; \${$v}['n']++;\n"],
            ],
            'M' => [
                ["let {$popped} = {$v}.pop()\nif let q = {$popped} { print(q.t) }\n", "\${$popped} = array_pop(\${$v});\nif (\${$popped} !== null) p(\${$popped}['t']);\n"],
                ["{$v}.push({$s})\n", "\$u = {$o}; \${$v}[] = \$u;\n"],
                ["if {$v}.len > 0 { {$v}[0] = {$s} }\n", "if (count(\${$v}) > 0) { \$u = {$o}; \${$v}[0] = \$u; }\n"],
                ["if {$v}.len > 0 { {$v}[0].l.push({$t}) }\n", "if (count(\${$v}) > 0) { \$u = {$u}; \${$v}[0]['l'][] = \$u; }\n"],
                ["if {$v}.len > 0 { {$v}[{$v}.len - 1].t = {$t} }\n", "if (count(\${$v}) > 0) { \$u = {$u}; \${$v}[count(\${$v}) - 1]['t'] = \$u; }\n"],
            ],
        };
        $choices[] = ["{$v} = {$x}\n", "\${$v} = {$y};\n"];
        if ($type === 'G' && $this->mayFail) {
            // The block after the `??` may leave the function while a value waits to be stored.
            [$t4, $u4] = $this->value('T', $scope, 0, $functions);
            $or = "if ({$t4}).len > 2 { fail Plain } else { {$l} }";
            $if = "if (!isset(\${$v}[\$k])) { if (strlen({$u4}) > 2) throw new Plain(); \$m = {$m}; \${$v}[\$k] = \$m; }";
            $choices[] = ["({$v}[({$t}).len % 7] ?? {$or}).push({$t3})\n", "\$k = strlen({$u}) % 7; \$u = {$u3}; {$if} \${$v}[\$k][] = \$u;\n"];
            // One that changes the map itself, so that all in it may lie elsewhere after it.
            $or = "{\nlet {$popped} = {$l}\n{$v}[8] = {$popped}\n{$v}[9] = {$popped}\nif ({$t4}).len > 2 { fail Plain }\n{$popped}\n}";
            $if = "if (!isset(\${$v}[\$k])) { \$m = {$m}; \${$v}[8] = \$m; \${$v}[9] = \$m; if (strlen({$u4}) > 2) throw new Plain(); \${$v}[\$k] = \$m; }";
            $choices[] = ["({$v}[({$t}).len % 7] ?? {$or}).push({$t3})\n", "\$k = strlen({$u}) % 7; \$u = {$u3}; {$if} \${$v}[\$k][] = \$u;\n"];
            $choices[] = ["({$v}[({$t}).len % 7] ?? {$or}) += [{$t3}, {$t}]\n", "\$k = strlen({$u}) % 7; \$u = [{$u3}, {$u}]; {$if} \${$v}[\$k] = [...\${$v}[\$k], ...\$u];\n"];
            $choices[] = ["({$v}[({$t}).len % 7] ?? {$or}).insert(0, {$t3})\n", "\$k = strlen({$u}) % 7; \$u = {$u3}; {$if} array_unshift(\${$v}[\$k], \$u);\n"];
        }
        if ($type === 'A' && $this->mayFail) {
            // A function that waits to be stored has to be freed as well.
            [$t4, $u4] = $this->value('T', $scope, 0, $functions);
            $or = "if ({$t4}).len > 2 { fail Plain } else { [{$uc}] }";
            $if = "if (!isset(\${$v}[\$k])) { if (strlen({$u4}) > 2) throw new Plain(); \${$v}[\$k] = [{$up}]; }";
            $choices[] = ["({$v}[({$t}).len % 7] ?? {$or}).push({$uc})\n", "\$k = strlen({$u}) % 7; \$u = {$up}; {$if} \${$v}[\$k][] = \$u;\n"];
            $choices[] = ["({$v}[({$t}).len % 7] ?? {$or}).insert(0, {$uc})\n", "\$k = strlen({$u}) % 7; \$u = {$up}; {$if} array_unshift(\${$v}[\$k], \$u);\n"];
        }
        $choices = $ofLists !== [] && mt_rand(0, $type === 'T' || $type === 'S' ? 3 : 1) === 0 ? $ofLists : $choices;
        [$c, $p] = $choices[array_rand($choices)];
        // Lists stay short, for the same reason.
        return in_array($type, ['L', 'M', 'D', 'G', 'Q', 'F', 'H', 'V', 'Z', 'A'], true)
            ? ["{$c}if {$v}.len > 12 { {$v} = [] }\n", "{$p}if (count(\${$v}) > 12) \${$v} = [];\n"]
            : [$c, $p];
    }

    private function value(string $type, array $scope, int $depth, int $functions): array
    {
        $same = array_values(array_filter($scope, static fn(array $v): bool => $v[1] === $type));
        if ($same !== [] && mt_rand(0, 2) > 0) {
            $v = $same[array_rand($same)][0];
            return [$v, "\${$v}"];
        }
        if (isset(self::INSIDE[$type])) {
            return $this->ofAny($type, $scope, max(0, $depth - 1), $functions);
        }
        if ($depth > 0 && mt_rand(0, 14) === 0) {
            return $this->throughAny($type, $scope, $depth - 1, $functions);
        }
        if ($depth > 0 && $this->hasPieces && mt_rand(0, 14) === 0) {
            return $this->throughPieces($type, $scope, $depth - 1, $functions);
        }
        if ($depth > 0 && $type === 'T' && mt_rand(0, 14) === 0) {
            [$a, $b] = $this->value('T', $scope, $depth - 1, $functions);
            [$c, $d] = $this->value('L', $scope, $depth - 1, $functions);
            return ["filed({$a}, {$c})", "filed({$b}, {$d})"];
        }
        if ($depth > 0 && $type === 'L' && mt_rand(0, 9) === 0) {
            // A range as a list, of no numbers when it ends before it starts, at once or in a variable that changes.
            [$a, $b] = $this->value('T', $scope, $depth - 1, $functions);
            [$from, $id] = [mt_rand(-2, 3), 'v' . $this->names++];
            $range = "{$from}..({$a}).len % 5";
            $same = "numbers({$from}, strlen({$b}) % 5)";
            return mt_rand(0, 1)
                ? ["({$range}).map(fn(n{$id}) { \"n{n{$id}}\" })", "mapped({$same}, fn(\$n) => \"n{\$n}\")"]
                : ["if 1 == 1 {\nlet mut {$id} = {$range}\nlet o{$id} = {$id}\n{$id}.push(7)\n{$id} += 0..2\n({$id} + o{$id}).map(fn(n{$id}) { \"n{n{$id}}\" })\n} else { [] }", "mapped((fn(\$n) => [...\$n, 7, 0, 1, ...\$n])({$same}), fn(\$n) => \"n{\$n}\")"];
        }
        if (isset($this->constants[$type]) && $type !== 'B' && mt_rand(0, 6) === 0) {
            return $this->constant($type);
        }
        if ($depth > 0 && mt_rand(0, 24) === 0) {
            [$c, $d] = $this->constant('B');
            [$a, $b] = $this->value($type, $scope, $depth - 1, $functions);
            [$e, $f] = $this->value($type, $scope, 0, $functions);
            return ["if {$c} { {$a} } else { {$e} }", "({$d} ? {$b} : {$f})"];
        }
        if ($depth > 0) {
            $kind = mt_rand(0, 9);
            if (($kind === 0 || $kind > 7) && $functions > 0) {
                $f = $this->given[mt_rand(0, $functions - 1)];
                if ($f === $type) {
                    return $this->callOf($type, $scope, $depth, $functions);
                }
            }
            if ($kind === 1) {
                // A block in the middle of an expression, which may change what the rest has read.
                [$t, $u] = $this->value('T', $scope, 0, $functions);
                [$a, $b] = $this->value($type, $scope, $depth - 1, $functions);
                [$c, $d] = $this->value($type, $scope, $depth - 1, $functions);
                return ["if ({$t}).len > 2 { {$a} } else { {$c} }", "(strlen({$u}) > 2 ? {$b} : {$d})"];
            }
            if ($kind === 4) {
                // A side with a variable of its own that is the value, and goes from there to whoever wants it.
                [$t, $u] = $this->value('T', $scope, 0, $functions);
                $id = 'v' . $this->names++;
                [$a, $b] = $this->value($type, $scope, $depth - 1, $functions);
                $inside = [...$scope, [$id, $type, true]];
                [$c, $d] = $this->value($type, $inside, $depth - 1, $functions);
                [$e, $f] = $this->value($type, $scope, 0, $functions);
                $use = implode(', &$', [...array_unique(array_column($scope, 0)), 'none']);

                return [
                    "if ({$t}).len > 3 { {$e} } else {\nlet mut {$id}: {$this->type($type)} = {$a}\n{$id} = {$c}\n{$id} }",
                    "(strlen({$u}) > 3 ? {$f} : (function () use (&\${$use}) { \${$id} = {$b}; \${$id} = {$d}; return \${$id}; })())",
                ];
            }
            if ($kind === 5 && mt_rand(0, 1)) {
                // The other side ends the program, so it gives nothing.
                [$t, $u] = $this->value('T', $scope, 0, $functions);
                [$a, $b] = $this->value($type, $scope, $depth - 1, $functions);
                $over = ['program.exit(9)', 'over(9)', '[over][0](9)'][mt_rand(0, 2)];
                return [[
                    "if ({$t}).len < 0 { {$over} } else { {$a} }",
                    "if ({$t}).len >= 0 { {$a} } else { print(\"never\")\n{$over} }",
                    "(match ({$t}).len { -1 -> {$over}, _ -> { {$a} } })",
                ][mt_rand(0, 2)], "(strlen({$u}) < 0 ? null : {$b})"];
            }
            $structs = array_values(array_filter($scope, static fn(array $v): bool => $v[1] === 'S'));
            if ($kind === 2 && $structs !== [] && ($type === 'T' || $type === 'L')) {
                $v = $structs[array_rand($structs)][0];
                $field = strtolower($type);
                return ["{$v}.{$field}", "\${$v}['{$field}']"];
            }
            $errors = array_values(array_filter($scope, static fn(array $v): bool => $v[1] === 'C'));
            if ($kind === 6 && $errors !== [] && in_array($type, ['T', 'L', 'S'], true)) {
                $v = $errors[array_rand($errors)][0];
                $field = strtolower($type);
                return ["{$v}.{$field}", "\${$v}['{$field}']"];
            }
            $lists = array_values(array_filter($scope, static fn(array $v): bool => $v[1] === ($type === 'T' ? 'L' : 'M')));
            if ($kind === 3 && $lists !== [] && ($type === 'T' || $type === 'S')) {
                $v = $lists[array_rand($lists)][0];
                [$a, $b] = $this->value($type, [], 0, $functions);
                return ["if {$v}.len > 0 { {$v}[{$v}.len / 2] } else { {$a} }", "(count(\${$v}) > 0 ? \${$v}[intdiv(count(\${$v}), 2)] : {$b})"];
            }
        }
        $n = mt_rand(0, 99);
        if ($depth > 0 && in_array($type, ['T', 'L', 'S', 'M', 'O', 'X', 'U'], true) && mt_rand(0, 4) === 0) {
            $called = $this->called($type, $scope, $depth, $functions);
            if ($called !== null) {
                return $called;
            }
        }
        if ($type === 'U' || $type === 'B') {
            return $this->function($type, $scope);
        }
        if ($type === 'C') {
            $depth = max(0, $depth - 1);
            if ($depth > 0 && mt_rand(0, 2) === 0) {
                [$a, $b] = $this->value('C', $scope, $depth, $functions);
                [$c, $d] = $this->value('L', $scope, $depth, $functions);

                return ["Bad { ...badOf(\"from\", {$c}, S { t: \"s\" }), s: ({$a}).s }", "['t' => 'from', 'l' => [...{$d}, 'of'], 's' => {$b}['s']]"];
            }
            [$a, $b] = $this->value('T', $scope, $depth, $functions);
            [$c, $d] = $this->value('L', $scope, $depth, $functions);
            [$e, $f] = $this->value('S', $scope, $depth, $functions);

            return mt_rand(0, 1) ? ["badOf({$a}, {$c}, {$e})", "badOf({$b}, {$d}, {$f})"] : ["Bad { t: {$a}, l: {$c}, s: {$e} }", "['t' => {$b}, 'l' => {$d}, 's' => {$f}]"];
        }
        if ($type === 'V' || $type === 'Z') {
            $pep = $php = [];
            for ($i = mt_rand(1, 3); $i > 0; $i--) {
                $key = 't' . mt_rand(0, 9);
                [$a, $b] = $this->value('U', $scope, max(0, $depth - 1), $functions);
                $pep[] = ($type === 'V' ? '' : "\"{$key}\": ") . $a;
                $php[] = ($type === 'V' ? '' : "'{$key}' => ") . $b;
            }
            return ['[' . implode(', ', $pep) . ']', '[' . implode(', ', $php) . ']'];
        }
        if ($type === 'A') {
            $pep = $php = [];
            for ($i = mt_rand(0, 2); $i > 0; $i--) {
                $key = mt_rand(0, 6);
                [$a, $b] = $this->value('V', $scope, max(0, $depth - 1), $functions);
                $pep[] = "{$key}: {$a}";
                $php[] = "{$key} => {$b}";
            }
            return ['[' . implode(', ', $pep) . ']', '[' . implode(', ', $php) . ']'];
        }
        if ($type === 'W') {
            [$a, $b] = $this->value('U', $scope, max(0, $depth - 1), $functions);
            [$c, $d] = $this->value('T', $scope, max(0, $depth - 1), $functions);
            [$e, $f] = $this->value('B', $scope, max(0, $depth - 1), $functions);
            return mt_rand(0, 1) ? ["F { t: {$c}, f: {$a} }", "['t' => {$d}, 'f' => {$b}, 'g' => null]"] : ["F { f: {$a}, g: {$e}, t: {$c} }", "['f' => {$b}, 'g' => {$f}, 't' => {$d}]"];
        }
        if ($depth > 0 && in_array($type, ['T', 'L', 'M', 'F'], true) && mt_rand(0, 4) === 0) {
            return $this->part($type, $scope, $depth, $functions);
        }
        if ($type === 'O' || $type === 'X' || $type === 'I' || $type === 'J' || $type === 'Y') {
            return $this->maybe($type, $scope, $depth, $functions);
        }
        if ($type === 'R') {
            return $this->float($scope, $depth, $functions);
        }
        if ($type === 'F' || $type === 'H') {
            $pep = $php = [];
            for ($i = mt_rand(1, 3); $i > 0; $i--) {
                $key = $type === 'F' ? '' : '"t' . mt_rand(0, 9) . '": ';
                [$a, $b] = $this->value('R', $scope, max(0, $depth - 1), $functions);
                $pep[] = $key . $a;
                $php[] = strtr($key, ['": ' => "' => ", '"' => "'"]) . $b;
            }
            $a = '[' . implode(', ', $pep) . ']';
            return [mt_rand(0, 2) === 0 ? "again{$type}({$a})" : $a, '[' . implode(', ', $php) . ']'];
        }
        if ($type === 'P') {
            if (mt_rand(0, 2) === 0) {
                return [['P.P0', "'P0'"], ['P.P1', "'one'"], ['P.P2', "'P2'"]][mt_rand(0, 2)];
            }
            // One that only the running program knows.
            [$a, $b] = $this->value('T', $scope, max(0, $depth - 1), $functions);
            return ["readP(({$a}).len)", "['P0', 'one', 'P2'][strlen({$b}) % 3]"];
        }
        if ($type === 'Q') {
            [$a, $b] = $this->value('P', $scope, max(0, $depth - 1), $functions);
            [$c, $d] = $this->value('P', $scope, max(0, $depth - 1), $functions);
            return ["[{$a}, {$c}]", "[{$b}, {$d}]"];
        }
        if ($type === 'D' || $type === 'G') {
            $pep = $php = [];
            for ($i = mt_rand(0, 3); $i > 0; $i--) {
                $key = mt_rand(0, 9);
                [$a, $b] = $this->value($type === 'D' ? 'T' : 'L', $scope, max(0, $depth - 1), $functions);
                $pep[] = ($type === 'D' ? "\"t{$key}\"" : (string) $key) . ": {$a}";
                $php[] = ($type === 'D' ? "'t{$key}'" : (string) $key) . " => {$b}";
            }
            return ['[' . implode(', ', $pep) . ']', '[' . implode(', ', $php) . ']'];
        }
        if ($type === 'E') {
            [$a, $b] = $this->value('T', $scope, max(0, $depth - 1), $functions);
            [$c, $d] = $this->value('L', $scope, max(0, $depth - 1), $functions);
            [$e, $f] = $this->value('S', $scope, max(0, $depth - 1), $functions);
            [$g, $h] = $this->value('O', $scope, max(0, $depth - 1), $functions);
            [$i, $j] = $depth > 0 ? $this->value('E', $scope, $depth - 1, $functions) : ['E.Empty', '[0]'];
            // Not deeper and deeper, as they are shown whole.
            return [
                ["makeE({$a}, {$c})", "makeE({$b}, {$d})"],
                ['E.Empty', '[0]'],
                ["E.Two { t: {$a}, l: {$c} }", "[1, {$b}, {$d}]"],
                ["E.One { s: {$e} }", "[2, {$f}]"],
                ["E.More { of: flat({$i}), o: {$g} }", "[3, flat({$j}), {$h}]"],
            ][mt_rand(0, 4)];
        }
        if ($type === 'T' && $depth > 0 && mt_rand(0, 3) === 0) {
            return $this->taken($scope, $depth, $functions);
        }
        if ($type === 'T') {
            if ($depth === 0) {
                return $this->text($n);
            }
            [$a, $b] = $this->value('T', $scope, $depth - 1, $functions);
            [$c, $d] = $this->value('T', $scope, $depth - 1, $functions);
            if (mt_rand(0, 7) === 0) {
                [$o, $p] = $this->value('O', $scope, $depth - 1, $functions);
                return ["sure({$o}, {$a})", "sure({$p}, {$b})"];
            }
            if ($this->hasValues && mt_rand(0, 7) === 0) {
                [$o, $p] = $this->value('O', $scope, $depth - 1, $functions);
                [$e, $f] = $this->value('L', $scope, $depth - 1, $functions);
                $name = ['valued', 'stated'][mt_rand(0, 1)];

                return ["{$name}({$a}, {$e}, {$o})", "{$name}({$b}, {$f}, {$p})"];
            }
            if (mt_rand(0, 5) === 0) {
                [$r, $s] = $this->value('R', $scope, $depth - 1, $functions);
                $digits = mt_rand(0, 3);
                return [
                    [str_contains($r, "\n") ? "({$r}).toString()" : "\"{({$r})}\"", "f({$s})"],
                    ["({$r}).toString()", "f({$s})"],
                    ["({$r}).format({$digits})", "number_format({$s}, {$digits}, '.', '')"],
                    ["({$a}).len.toString(2)", "decbin(strlen({$b}))"],
                    ["(({$a}).len > 4).toString()", "(strlen({$b}) > 4 ? 'true' : 'false')"],
                    ["(({$r}).toInt().toString(16).toInt(16) ?? 5).toString()", "(string) (int) ({$s})"],
                ][mt_rand(0, 5)];
            }
            if (mt_rand(0, 5) === 0) {
                // Values in a text over several lines can go over several lines as well.
                return ["\"\"\"\n  <{ ({$a}) }>\"{$n}\"\n    { ({$c})\n+ 'x' }{ ({$n}) }\n  \"\"\"", "('<' . {$b} . \">\\\"{$n}\\\"\\n  \" . {$d} . 'x{$n}')"];
            }
            // Cut, as in change().
            // No line ends inside a text.
            return !str_contains($a, "\n") && mt_rand(0, 1) ? ["\"{({$n})}{({$a})}.\"", "('{$n}' . {$b} . '.')"] : ["(\"\" + ({$a}) + ({$c}))", "({$b} . {$d})"];
        }
        if ($type === 'S' && $depth > 0 && $this->defaults !== [] && mt_rand(0, 3) === 0) {
            // With some of its values, and defaults for the rest.
            $pep = $php = [];
            foreach (array_slice(['T', 'L', 'S', 'U', 'O'], 0, mt_rand(1, 5)) as $of) {
                [$pep[], $php[]] = $this->value($of, $scope, $depth - 1, $functions);
            }

            return ['laid(' . implode(', ', $pep) . ')', 'laid(' . implode(', ', [...$php, ...array_slice($this->defaults, count($php) - 1)]) . ')'];
        }
        if ($type === 'S') {
            $numbers = array_values(array_filter($scope, static fn(array $v): bool => $v[1] === 'N'));
            $number = $numbers === [] ? "{$n}" : $numbers[array_rand($numbers)][0];
            $same = $numbers === [] ? "{$n}" : "\${$number}";
            if (mt_rand(0, 3) === 0) {
                [$number, $same] = $this->constant('N');
            }
            [$a, $b] = $this->value('T', $scope, max(0, $depth - 1), $functions);
            [$c, $d] = $this->value('L', $scope, max(0, $depth - 1), $functions);
            [$e, $f] = $this->value('O', $scope, max(0, $depth - 1), $functions);
            [$r, $s] = $this->value('R', $scope, max(0, $depth - 1), $functions);
            [$g, $h] = $depth > 0 ? $this->value('S', $scope, $depth - 1, $functions) : ['keepS(S { t: "from", n: 4 })', "['t' => 'from', 'l' => [], 'n' => 4, 'o' => null, 'f' => 1.0]"];
            return match (mt_rand(0, 8)) {
                // From another one, of which a field may change while the others are worked out.
                6 => ["S { ...{$g}, t: {$a} }", "array_replace({$h}, ['t' => {$b}])"],
                7 => ["S { ...{$g}\nl: {$c}, n: {$number} }", "array_replace({$h}, ['l' => {$d}, 'n' => {$same}])"],
                8 => ["S { ...{$g}, o: {$e}, t: {$a}, f: {$r} }", "array_replace({$h}, ['o' => {$f}, 't' => {$b}, 'f' => {$s}])"],
                5 => ["makeS({$a}, {$c}, {$number})", "makeS({$b}, {$d}, {$same})"],
                0 => ["S { t: {$a} }", "['t' => {$b}, 'l' => [], 'n' => 7, 'o' => null, 'f' => 1.0]"],
                3 => ["S { t: {$a}, f: {$r} }", "['t' => {$b}, 'l' => [], 'n' => 7, 'o' => null, 'f' => {$s}]"],
                4 => [($this->hasTexts ? 'opted' : ($this->hasForms ? 'sent' : 'again')) . "(S { f: {$r}, t: {$a}, o: {$e}, l: {$c} })", "['f' => {$s}, 't' => {$b}, 'o' => {$f}, 'l' => {$d}, 'n' => 7]"],
                1 => ["S { l: {$c}, t: {$a}, n: {$number} }", "['l' => {$d}, 't' => {$b}, 'n' => {$same}, 'o' => null, 'f' => 1.0]"],
                2 => ["S { o: {$e}, t: {$a}, n: {$number} }", "['o' => {$f}, 't' => {$b}, 'n' => {$same}, 'l' => [], 'f' => 1.0]"],
            };
        }
        if ($type === 'L' && $depth > 0 && mt_rand(0, 5) === 0) {
            [$a, $b] = $this->value('L', $scope, 0, $functions);
            return ["longer({$a})", "longer({$b})"];
        }
        $pep = $php = [];
        for ($i = mt_rand(1, 3); $i > 0; $i--) {
            [$pep[], $php[]] = $this->value($type === 'L' ? 'T' : 'S', $scope, max(0, $depth - 1), $functions);
        }

        return ['[' . implode(', ', $pep) . ']', '[' . implode(', ', $php) . ']'];
    }

    /** A struct or an enum with a `T`. */
    private function ofAny(string $type, array $scope, int $depth, int $functions): array
    {
        [$a, $b] = $this->value(self::INSIDE[$type], $scope, $depth, $functions);
        [$c, $d] = $this->value(self::INSIDE[$type], $scope, $depth, $functions);
        [$t, $u] = $this->value('T', $scope, 0, $functions);
        if (!str_contains('wyz', $type)) {
            return [
                ["boxed({$a}, {$c})", "boxed({$b}, {$d})"],
                ["Box { one: {$a} }", "box({$b})"],
                ["Box { all: [{$c}, {$a}], one: {$a}, how: itself }", "['all' => [{$d}, {$b}], 'one' => {$b}, 'more' => [], 'o' => null]"],
                ["through(boxed({$a}, {$c}))", "boxed({$b}, {$d})"],
                // With the other fields of one that is made for it.
                ["Box { ...boxed({$a}, {$c}), one: {$c} }", "[...boxed({$b}, {$d}), 'one' => {$d}]"],
            ][mt_rand(0, 4)];
        }
        // In PHP the values stand in the same order, as working one out may print something.
        [$w, $x] = $depth > 0 ? $this->value($type, $scope, $depth - 1, $functions) : ['Way.Gone', '[0]'];

        return [
            ['Way.Gone', '[0]'],
            ["Way.Straight { x: {$a} }", "[1, {$b}]"],
            ["Way.Round { t: {$t}, b: boxed({$a}, {$c}) }", "[0 => 2, 2 => {$u}, 1 => boxed({$b}, {$d})]"],
            ["wayOf({$a}, {$t})", "wayOf({$b}, {$u})"],
            // Not deeper and deeper.
            ["Way.Many { of: levels({$w}) }", "[3, levels({$x})]"],
        ][mt_rand(0, 4)];
    }

    /** A value of any type that has gone through something that takes all of them. */
    private function throughAny(string $type, array $scope, int $depth, int $functions): array
    {
        [$a, $b] = $this->value($type, $scope, $depth, $functions);
        [$c, $d] = $this->value($type, $scope, $depth, $functions);
        [$t, $u] = $this->value('T', $scope, 0, $functions);
        $n = mt_rand(0, 3);
        $ways = [
            ["through({$a})", $b],
            ["unboxed(boxed({$a}, {$c}), {$n})", "unboxed(boxed({$b}, {$d}), {$n})"],
            ["either({$a}, {$c}, {$t})", "either({$b}, {$d}, {$u})"],
            ["wayOut(wayOf({$a}, {$t}), {$c})", "wayOut(wayOf({$b}, {$u}), {$d})"],
            ["laidOut({$a})", $b],
            ["passed({$a}, itself)", $b],
            ["passed({$a}, fn(x) { [x][0] })", $b],
            ["laidOut({$a}, [{$c}])", "laidOut({$b}, [{$d}])"],
            ["laidOut({$a}, [], {$c})", "laidOut({$b}, [], {$d})"],
        ];
        if (str_contains('TLSMODGPQC', $type)) {
            $ways[] = ["reread({$a})", $b];
            [$c] = $this->value('T', $scope, 0, $functions);
            [$o, $p] = $this->value('O', $scope, 0, $functions);
            $ways[] = ["gapped({$a}, {$a}, {$o})", "either({$b}, {$b}, {$p} ?? '')"];
            // Once, as it may print something.
            $ways[] = ["partly({$a}, {$c})", "itself({$b})"];
            $ways[] = ["sealed({$a}, {$c})", "itself({$b})"];
        }
        if ($type === 'L') {
            [$f, $g] = $this->unnamed(['T'], 'T', false, true, $scope);
            $ways[] = ["changed({$a}, {$f})", "mapped({$b}, {$g})"];
        }

        return $ways[array_rand($ways)];
    }

    /** A value that comes out of a piece of work. What prints something in one runs alone, or the lines would take turns too. */
    private function throughPieces(string $type, array $scope, int $depth, int $functions): array
    {
        $kind = mt_rand(0, 3);
        if ($kind === 0 && $type === 'L') {
            [$a, $b] = $this->value('L', $scope, $depth, $functions);
            [$f, $g] = $this->value('U', $scope, 0, $functions);
            return ["async.map({$a}, {$f}, 1)", "mapped({$b}, {$g})"];
        }
        if ($kind === 0 && ($type === 'M' || $type === 'V')) {
            [$a, $b] = $this->value($type, $scope, $depth, $functions);
            return ["asideAll({$a}, " . mt_rand(1, 4) . ')', $b];
        }
        if ($kind < 3) {
            // It cannot fail or leave the function around it.
            $outside = [$this->mayFail, $this->result, $this->inLoop];
            [$this->mayFail, $this->result, $this->inLoop] = [false, null, false];
            [$a, $b] = $this->value($type, array_map(static fn(array $variable): array => [$variable[0], $variable[1], false, true], $scope), $depth, $functions);
            [$this->mayFail, $this->result, $this->inLoop] = $outside;
            [$c, $d] = $this->value($type, $scope, 0, $functions);
            $id = 'v' . $this->names++;
            // One that gives a function gets its type from the variable.
            $gives = str_contains('BUY', $type) || mt_rand(0, 1) ? '' : ": {$this->type($type)}";
            $a = mt_rand(0, 2) === 0 ? "if 1 == 1 { return {$a} }\n{$a}" : $a;
            return ["if 1 == 1 {\nlet {$id}: {$this->type($type)} = async.wait(async.start(fn(){$gives} { {$a} }))\n{$id}\n} else { {$c} }", "(1 === 1 ? {$b} : {$d})"];
        }
        [$a, $b] = $this->value($type, $scope, $depth, $functions);
        [$c, $d] = $this->value($type, $scope, $depth, $functions);
        [$t, $u] = $this->value('T', $scope, 0, $functions);
        if (mt_rand(0, 1)) {
            return ["attempted({$a}, {$c}, {$t})", "either({$b}, {$d}, {$u})"];
        }

        // Both are worked out before, as they may print something.
        return ["aside({$a}, {$c}, {$t})", "either({$b}, {$d}, '')"];
    }

    /** A text without values, in each way to write one. */
    private function text(int $n): array
    {
        $text = ["t{$n}", "t{$n}", '{t' . $n . '}', "\"{$n}\"", "it's", '\\d{2}\\', ''][mt_rand(0, 6)];
        if (mt_rand(0, 9) === 0) {
            // Over two lines, or with an empty one at the end.
            $isRaw = mt_rand(0, 1) === 1;
            $indent = ['', '  ', "\t"][mt_rand(0, 2)];
            $quote = $isRaw ? "'''" : '"""';
            $second = mt_rand(0, 1) ? '' : "  <{$n}>";

            return [
                "{$quote}\n{$indent}" . ($isRaw ? $text : strtr($text, ['\\' => '\\\\', '{' => '\\{'])) . "\n" . ($second === '' ? '' : $indent . $second) . "\n{$indent}{$quote}",
                var_export("{$text}\n{$second}", true),
            ];
        }

        return [
            mt_rand(0, 1) ? "'" . strtr($text, ['\\' => '\\\\', "'" => "\\'"]) . "'" : '"' . strtr($text, ['\\' => '\\\\', '"' => '\"', '{' => '\{']) . '"',
            var_export($text, true),
        ];
    }

    /**
     * A function: one with a name, or one without. In PHP it is the name of one, or a Remembering when it uses variables
     * around it, so that two are the same when they are in Pep.
     */
    private function function(string $type, array $scope): array
    {
        $named = static fn(string $name): array => [$name, "__NAMESPACE__ . '\\{$name}'"];
        if ($type === 'B' && mt_rand(0, 2) === 0) {
            // Also one that cannot fail.
            return $named(mt_rand(0, 2) === 0 || !$this->hasOdd ? 'keepS' : 'odd');
        }
        if ($type === 'U' && $this->ups > 0 && mt_rand(0, 4) === 0) {
            return $this->tail($scope);
        }
        if ($type === 'U' && $this->ups > 0 && mt_rand(0, 2) === 0) {
            return $named('up' . mt_rand(0, $this->ups - 1));
        }

        return $this->unnamed($type === 'U' ? ['T'] : ['S'], $type === 'U' ? 'T' : 'S', $type === 'B', false, $scope);
    }

    /** One of many with the same code, which are the same when they remember the same. */
    private function tail(array $scope): array
    {
        [$a, $b] = $this->value('T', $scope, 0, 0);
        [$c, $d] = $this->value('L', $scope, 0, 0);

        return ["tail({$a}, {$c})", "tail({$b}, {$d})"];
    }

    /**
     * A function without a name, and what it is in PHP.
     *
     * @param list<string> $takes
     * @param bool $isKnown Whether the place it is for says its types.
     * @param array $around The variables that it can use.
     */
    private function unnamed(array $takes, string $gives, bool $mayFail, bool $isKnown, array $around): array
    {
        $outside = [$this->mayFail, $this->result, $this->inLoop];
        [$this->mayFail, $this->result, $this->inLoop] = [$mayFail, null, false];
        $names = $own = [];
        foreach ($takes as $type) {
            $own[] = [$names[] = 'x' . $this->names++, $type, false];
        }
        // Its own come twice, as it is to use them too.
        $scope = [...$this->remembered($around), ...$own, ...$own];
        [$x, $y, $close] = mt_rand(0, 3) === 0 ? $this->block($scope, 0, 0, true) : ['', '', ''];
        [$p, $q] = $this->value($gives, $scope, 1, 0);
        // A text that goes through functions again and again must not double its way out of memory.
        [$c, $d] = $takes[0] === 'T' ? ["{$names[0]}.len > 60", "strlen(\${$names[0]}) > 60"] : ["isLong({$names[0]})", "isLong(\${$names[0]})"];
        [$e, $f] = $gives === 'T' ? ['"long"', "'long'"] : ['S { t: "long" }', "['t' => 'long', 'l' => [], 'n' => 7, 'o' => null, 'f' => 1.0]"];
        $q = "({$d} ? {$f} : {$q})";
        // It may leave early, also where nothing says what it gives.
        $p = mt_rand(0, 2) === 0 ? "if {$c} { return {$e} }\n{$p}" : "if {$c} { {$e} } else { {$p} }";
        [$this->mayFail, $this->result, $this->inLoop] = $outside;
        $isWritten = !$isKnown || mt_rand(0, 1);
        $given = implode(', ', array_map(fn(array $one): string => $one[0] . ($isWritten ? ": {$this->type($one[1])}" : ''), $own));

        return [
            "fn({$given})" . ($isWritten ? ": {$this->type($gives)}" . ($mayFail ? ' fails Plain, Bad' : '') : '') . ($x === '' ? " { {$p} }" : " {\n{$x}{$p}\n}"),
            $this->inPhp($names, "{$y}return {$q};\n{$close}", $around),
        ];
    }

    /** What a function without a name can use of the variables around it: all of them, or none, and it cannot change them. */
    private function remembered(array $around): array
    {
        return mt_rand(0, 3) === 0 ? [] : array_map(static fn(array $variable): array => [$variable[0], $variable[1], false, true], $around);
    }

    /**
     * Declares a function without a name in PHP, where it gets what it remembers before the rest.
     *
     * @param list<string> $names
     */
    private function inPhp(array $names, string $body, array $around): string
    {
        $name = 'unnamed' . $this->names++;
        // The closures in it name all that they could use.
        $used = (string) preg_replace('/use \([^)]*\)/', '', $body);
        $remembered = array_values(array_unique(array_filter(array_column($around, 0), static fn(string $variable): bool => preg_match("/\\\${$variable}\\b/", $used) === 1)));
        $this->unnamed .= "function {$name}(\$" . implode(', $', [...$remembered, ...$names]) . ") {\n{$body}\n}\n";

        return $remembered === [] ? "__NAMESPACE__ . '\\{$name}'" : "new Remembering('{$name}', [\$" . implode(', $', $remembered) . '])';
    }

    /** One that says yes or no about an item. */
    private function question(string $type, int $depth, array $around): array
    {
        $x = 'x' . $this->names++;
        [$t, $u] = $this->value('T', [...$this->remembered($around), [$x, $type, false], [$x, $type, false]], $depth, 0);
        [$c, $p] = $type === 'T' ? ["{$x}.len", "strlen(\${$x})"] : ["({$x}.t.len + {$x}.l.len)", "(strlen(\${$x}['t']) + count(\${$x}['l']))"];
        $by = mt_rand(2, 3);

        return ["fn({$x}) { (({$t}).len + {$c}) % {$by} != 0 }", $this->inPhp([$x], "return (strlen({$u}) + {$p}) % {$by} !== 0;", $around)];
    }

    /** What a function gives that is in a variable, a list, a map or a field, or that a list calls for its items. */
    private function called(string $type, array $scope, int $depth, int $functions): ?array
    {
        [$t, $u] = $this->value('T', $scope, $depth - 1, $functions);
        $all = static fn(string $of): array => array_values(array_filter($scope, static fn(array $v): bool => $v[1] === $of));
        if ($type === 'U') {
            [$a, $b] = $this->value('U', $scope, $depth - 1, $functions);
            [$c, $d] = $this->value('U', $scope, $depth - 1, $functions);
            return ["pick({$a}, {$c}, {$t})", "pick({$b}, {$d}, {$u})"];
        }
        if ($type === 'T') {
            if ($this->ups > 0 && mt_rand(0, 3) === 0) {
                // By its name, for which a program may have another form of it than the value.
                $up = 'up' . mt_rand(0, $this->ups - 1);
                return ["{$up}({$t})", "{$up}({$u})"];
            }
            $of = [...$all('U'), ...$all('V'), ...$all('W'), ...$all('Y'), ...$all('Z')];
            if ($of === [] || $this->ups === 0) {
                [$f, $g] = $this->function('U', $scope);
                return ["({$f})({$t})", "({$g})({$u})"];
            }
            [$v, $kind] = $of[array_rand($of)];
            $up = "__NAMESPACE__ . '\\up0'";
            return match ($kind) {
                'U' => ["{$v}({$t})", "\${$v}({$u})"],
                'V' => ["({$v}.get(1) ?? up0)({$t})", "(\${$v}[1] ?? {$up})({$u})"],
                'W' => ["{$v}.f({$t})", "\${$v}['f']({$u})"],
                'Y' => ["({$v} ?? up0)({$t})", "(\${$v} ?? {$up})({$u})"],
                'Z' => ["({$v}[\"t1\"] ?? up0)({$t})", "(\${$v}['t1'] ?? {$up})({$u})"],
            };
        }
        if ($type === 'S') {
            $of = $all('B');
            [$s, $o] = $this->value('S', $scope, $depth - 1, $functions);
            if ($this->hasOdd && mt_rand(0, 3) === 0) {
                return $this->handled('S', "odd({$s})", "odd({$o})", "odd(...), [{$o}]", $scope);
            }
            [$f, $g] = $of === [] ? [null, null] : [$of[array_rand($of)][0], null];
            return $f === null ? ["keepS({$s})", "keepS({$o})"] : $this->handled('S', "{$f}({$s})", "\${$f}({$o})", "\${$f}, [{$o}]", $scope);
        }
        [$l, $m] = $this->value('L', $scope, $depth - 1, $functions);
        [$k, $n] = $this->value('M', $scope, $depth - 1, $functions);
        if ($type === 'O' || $type === 'X') {
            [$f, $g] = $this->question($type === 'O' ? 'T' : 'S', 1, $scope);
            return $type === 'O' ? ["({$l}).find({$f})", "found({$m}, {$g})"] : ["({$k}).find({$f})", "found({$n}, {$g})"];
        }
        if (mt_rand(0, 2) === 0) {
            [$f, $g] = $this->question($type === 'L' ? 'T' : 'S', 1, $scope);
            return $type === 'L' ? ["({$l}).filter({$f})", "filtered({$m}, {$g})"] : ["({$k}).filter({$f})", "filtered({$n}, {$g})"];
        }
        if (mt_rand(0, 1)) {
            [$x, $y] = ['x' . $this->names++, 'x' . $this->names++];
            if ($type === 'L' && $all('T') !== [] && mt_rand(0, 1)) {
                $by = $all('T')[array_rand($all('T'))][0];
                return ["({$l}).sorted(fn({$x}, {$y}) { ({$x} + {$by}).reversed() < ({$y} + {$by}).reversed() })", "by({$m}, fn(\$x) => strrev(\$x . \${$by}), 1)"];
            }
            if ($type === 'L') {
                return ["({$l}).sorted(fn({$x}, {$y}) { {$x} + \"!\" > {$y} + \"!\" })", "by({$m}, fn(\$x) => \$x . '!', -1)"];
            }
            return [
                ["({$k}).sorted(fn({$x}, {$y}) { {$x}.n < {$y}.n })", "by({$n}, fn(\$x) => \$x['n'], 1)"],
                ["({$k}).sorted(fn({$x}: S, {$y}: S): bool { {$x}.t < {$y}.t })", "by({$n}, fn(\$x) => \$x['t'], 1)"],
                ["({$k}).sorted(fn({$x}, {$y}) { {$x}.l.join(\"\").len > {$y}.l.join(\"\").len })", "by({$n}, fn(\$x) => strlen(implode('', \$x['l'])), -1)"],
            ][mt_rand(0, 2)];
        }
        // Through one with a name or one of a variable, and from a list of the other type.
        if (mt_rand(0, 1)) {
            [$f, $g] = $type === 'L' ? $this->value('U', $scope, 0, $functions) : ['keepS', "__NAMESPACE__ . '\\keepS'"];
            return $type === 'L' ? ["({$l}).map({$f})", "mapped({$m}, {$g})"] : ["({$k}).map({$f})", "mapped({$n}, {$g})"];
        }
        $from = mt_rand(0, 1) ? 'T' : 'S';
        [$f, $g] = $this->unnamed([$from], $type === 'L' ? 'T' : 'S', false, true, $scope);
        [$l, $m] = $from === 'T' ? [$l, $m] : [$k, $n];

        return ["({$l}).map({$f})", "mapped({$m}, {$g})"];
    }

    /** A part of something, two together, or the same in another order. Never longer and longer. */
    private function part(string $type, array $scope, int $depth, int $functions): array
    {
        [$a, $b] = $this->value($type, $scope, $depth - 1, $functions);
        [$c, $d] = $this->value($type, $scope, $depth - 1, $functions);
        [$from, $to] = [mt_rand(-5, 5), mt_rand(-5, 9)];
        if ($type === 'T') {
            return [
                ["({$a}).slice({$from})", "cut({$b}, {$from}, PHP_INT_MAX)"],
                ["({$a}).slice({$from}, {$to})", "cut({$b}, {$from}, {$to})"],
                ["({$a}).reversed()", "strrev({$b})"],
                ["({$a}).chars().reversed().slice(0, 9).join(\"\")", "substr(strrev({$b}), 0, 9)"],
                ["({$a}).padLeft(6, \"ab\")", "str_pad({$b}, 6, 'ab', STR_PAD_LEFT)"],
                ["(({$a}).chars().first() ?? {$c})", "(({$b})[0] ?? {$d})"],
                ["({$a}).repeat(2).slice(0, 40)", "substr(str_repeat({$b}, 2), 0, 40)"],
                ["({$a}).xor(\"k\".repeat(({$a}).len)).hex().slice(0, 12)", "substr(bin2hex(({$b}) ^ str_repeat('k', strlen({$b}))), 0, 12)"],
                ["(({$a}).len * 257).bigEndian(4).hex()", "bin2hex(pack('N', strlen({$b}) * 257))"],
                ["\"{({$a}).padLeft(4, \"-\").bigEndianAt(1, 3)}\"", "(string) (unpack('N', \"\\0\" . substr(str_pad({$b}, 4, '-', STR_PAD_LEFT), 1, 3))[1])"],
            ][mt_rand(0, 9)];
        }
        // On its own an `if` of two lists cannot be on both sides of a `+`.
        $choices = [
            ["({$a}).slice({$from})", "slice({$b}, {$from}, PHP_INT_MAX)"],
            ["({$a}).slice({$from}, {$to})", "slice({$b}, {$from}, {$to})"],
            ["({$a}).reversed()", "array_reverse({$b})"],
            ["(({$a}) + ({$c})).slice(0, 9)", "array_slice(array_merge({$b}, {$d}), 0, 9)"],
            ["({$a}).unique()", "unique({$b})"],
        ];

        return $choices[mt_rand(0, $type === 'M' ? 3 : 4)];
    }

    /** One that may be missing: missing, there, or out of something else. */
    private function maybe(string $type, array $scope, int $depth, int $functions): array
    {
        $inner = ['O' => 'T', 'X' => 'S', 'I' => 'N', 'J' => 'R', 'Y' => 'U'][$type];
        $from = array_values(array_filter($scope, static fn(array $v): bool => $v[1] === ['O' => 'L', 'X' => 'M', 'I' => '-', 'J' => 'F', 'Y' => 'V'][$type]));
        $kind = mt_rand(0, 5);
        if ($kind === 0 && $from !== []) {
            $v = $from[array_rand($from)][0];
            $at = mt_rand(-1, 2);
            if (mt_rand(0, 2) === 0) {
                return [
                    ["{$v}.first()", "(\${$v}[0] ?? null)"],
                    ["{$v}.last()", "(\${$v}[count(\${$v}) - 1] ?? null)"],
                    ["{$v}.min()", "(\${$v} === [] ? null : least(\${$v}))"],
                    ["{$v}.max()", "(\${$v} === [] ? null : most(\${$v}))"],
                ][mt_rand(0, $type === 'X' || $type === 'Y' ? 1 : 3)];
            }
            return ["{$v}.get({$at})", "(\${$v}[{$at}] ?? null)"];
        }
        $maps = array_values(array_filter($scope, static fn(array $v): bool => $v[1] === (['O' => 'D', 'J' => 'H', 'Y' => 'Z'][$type] ?? '-')));
        if ($kind === 5 && $maps !== []) {
            $v = $maps[array_rand($maps)][0];
            [$t, $u] = $this->value('T', $scope, max(0, $depth - 1), $functions);
            return ["{$v}[{$t}]", "(\${$v}[{$u}] ?? null)"];
        }
        $structs = array_values(array_filter($scope, static fn(array $v): bool => $v[1] === 'S'));
        if ($kind === 1 && $structs !== [] && $type === 'O') {
            $v = $structs[array_rand($structs)][0];
            return ["{$v}.o", "\${$v}['o']"];
        }
        if ($kind === 2 && $depth > 0) {
            [$a, $b] = $this->value($type, $scope, $depth - 1, $functions);
            [$t, $u] = $this->value('T', $scope, 0, $functions);
            // The type comes from outside, which a `none` alone does not tell.
            return ["(if ({$t}).len > 2 { {$a} } else { none })", "(strlen({$u}) > 2 ? {$b} : null)"];
        }
        if ($type === 'I') {
            $n = mt_rand(-2, 2);
            [$t, $u] = $this->value('T', $scope, 0, $functions);
            return [["{$n}", "({$n})"], ['none', 'null'], ["({$t} + \"\").replace(\"t\", \"\").toInt()", "toInt(str_replace('t', '', {$u}))"]][mt_rand(0, 2)];
        }
        // As a whole it says what it is, so it can be anywhere.
        return $kind === 3 ? ['none', 'null'] : $this->value($inner, $scope, max(0, $depth - 1), $functions);
    }

    /** A float: written, out of something, or calculated, also with an int. */
    private function float(array $scope, int $depth, int $functions): array
    {
        $kind = mt_rand(0, 9);
        $of = array_values(array_filter($scope, static fn(array $v): bool => in_array($v[1], ['S', 'F', 'N', 'J'], true)));
        if ($kind < 4 && $of !== []) {
            [$v, $type] = $of[array_rand($of)];
            return match ($type) {
                'S' => ["{$v}.f", "\${$v}['f']"],
                'F' => ["(if {$v}.len > 0 { {$v}[0] } else { 0.5 })", "(\${$v}[0] ?? 0.5)"],
                'N' => mt_rand(0, 1) ? ["{$v}.toFloat()", "(float) \${$v}"] : ["({$v} / 8.0)", "(\${$v} / 8.0)"],
                'J' => ["({$v} ?? 2)", "(\${$v} ?? 2.0)"],
            };
        }
        if ($depth === 0 || $kind === 4) {
            $value = [0.1, 0.5, -1.5, 1e-7, 123456.789, 3.0, -0.0, mt_rand(-9999, 9999) / 100][mt_rand(0, 7)];
            return $value < 0 || $value === -0.0 ? ["({$this->written($value)})", "({$this->written($value)})"] : [$this->written($value), $this->written($value)];
        }
        [$a, $b] = $this->value('R', $scope, $depth - 1, $functions);
        [$c, $d] = $this->value('R', $scope, $depth - 1, $functions);
        [$t, $u] = $this->value('T', $scope, 0, $functions);

        return [
            ["({$a} + {$c})", "({$b} + {$d})"],
            ["({$a} - {$c} * 0.5)", "({$b} - {$d} * 0.5)"],
            ["({$a} * ({$t}).len)", "({$b} * strlen({$u}))"],
            ["(7 / (({$a}).abs() + 1))", "(7 / (abs({$b}) + 1))"],
            ["({$a}).abs().sqrt()", "sqrt(abs({$b}))"],
            ["(-{$a}).round()", "round(-{$b})"],
            ["(({$a}).toInt() + 0.25)", "((int) ({$b}) + 0.25)"],
            // The size of a number, its bits, and what is left of it.
            ["({$a}).max({$c}).min(1000.0)", "min(max({$b}, {$d}), 1000.0)"],
            ["(({$a}) % 7.5)", "fmod({$b}, 7.5)"],
            ["(({$a}).abs() + 1).log().format(6).len.toFloat()", "(float) strlen(number_format(log(abs({$b}) + 1), 6, '.', ''))"],
            ["(({$a}).toInt() & 0xff).toFloat()", "(float) ((int) ({$b}) & 0xff)"],
            ["((({$t}).len.min(9) ^ 5) << 2).toFloat()", "(float) ((min(strlen({$u}), 9) ^ 5) << 2)"],
            ["(({$a}).atan().pow(2).format(9).toFloat() ?? 0)", "(float) number_format(atan({$b}) ** 2, 9, '.', '')"],
        ][mt_rand(0, 12)];
    }

    private function written(float $value): string
    {
        return json_encode($value, JSON_PRESERVE_ZERO_FRACTION);
    }

    /** A text out of something that may be missing, or out of an enum. */
    private function taken(array $scope, int $depth, int $functions): array
    {
        $id = 'v' . $this->names++;
        [$c, $d] = $this->value('T', $scope, $depth - 1, $functions);
        $of = array_values(array_filter($scope, static fn(array $v): bool => $v[1] === 'O' || $v[1] === 'E'));
        if ($of === []) {
            return [$c, $d];
        }
        [$v, $type] = $of[array_rand($of)];
        if ($type === 'O') {
            [$a, $b] = $this->value('T', [...$scope, [$id, 'T', false]], $depth - 1, $functions);
            if (mt_rand(0, 2) === 0) {
                // The value is made in a block, and moved out of it.
                return ["({$v} ?? {\nlet mut {$id} = {$c}\n{$id} += \"+\"\n{$id}\n})", "(\${$v} ?? ({$d}) . '+')"];
            }

            return mt_rand(0, 1)
                ? ["({$v} ?? {$c})", "(\${$v} ?? {$d})"]
                : ["(if let {$id} = {$v} { {$a} } else { {$c} })", "((\${$id} = \${$v}) !== null ? {$b} : {$d})"];
        }
        [, $two, $one] = $this->variants($id);
        [$a, $b] = $this->value('T', [...$scope, ...$two[1]], $depth - 1, $functions);
        [$e, $f] = $this->value('T', [...$scope, ...$one[1]], $depth - 1, $functions);

        if (mt_rand(0, 1)) {
            // With conditions, which see what their arms name. What is not so goes on to an arm below.
            [$g, $h] = $this->value('T', [...$scope, ...$two[1]], 0, $functions);
            [$k, $m] = $this->value('T', $scope, 0, $functions);
            [$inOne, $same] = $this->value('T', [...$scope, ...$one[1]], 0, $functions);

            return [
                "(match {$v} { {$two[0]} if ({$g}).len % 2 == 0 && ({$k}).len < 9 -> {$a}, {$one[0]} if ({$inOne}).len % 3 == 1 -> {$e}, _ if ({$k}).len > 2 -> {$k}, Two { l: l{$id}x } if false || l{$id}x.len > 1 -> \"two\", _ -> {$c} })",
                "(\${$v}[0] === 1 && (([, \$t{$id}, \$l{$id}] = \${$v}) ? strlen({$h}) % 2 === 0 && strlen({$m}) < 9 : false) ? {$b} : (\${$v}[0] === 2 && (([, \$s{$id}] = \${$v}) ? strlen({$same}) % 3 === 1 : false) ? {$f} : (strlen({$m}) > 2 ? {$m} : (\${$v}[0] === 1 && count(\${$v}[2]) > 1 ? 'two' : {$d}))))",
            ];
        }

        return [
            "(match {$v} { {$two[0]} -> {$a}, {$one[0]} -> {$e}, _ -> {$c} })",
            "(\${$v}[0] === 1 ? (([, \$t{$id}, \$l{$id}] = \${$v}) ? {$b} : '') : (\${$v}[0] === 2 ? (([, \$s{$id}] = \${$v}) ? {$f} : '') : {$d}))",
        ];
    }
}

/** The whole program in PHP: what it does itself, after the functions that all of them use. */
function twin(string $php): string
{
    return "class Plain extends \\Exception {}\nclass Bad extends \\Exception { public function __construct(public \$t, public \$s, public \$l) {} }\n"
        . "function c(\$f, \$a, \$g) { try { return \$f(...\$a); } catch (Plain | Bad \$e) { return \$g(\$e); } }\n"
        . TO_INT
        . "function flat(\$e) { return \$e[0] === 3 ? \$e[1] : [\$e, [0]]; }\n"
        . "function showE(\$e) { return match (\$e[0]) { 0 => 'empty', 1 => \$e[1] . '|' . implode(',', \$e[2]), 2 => 'one ' . \$e[1]['t'] . count(\$e[1]['l']) . (\$e[1]['o'] ?? '-'), 3 => '(' . implode('', array_map(showE(...), \$e[1])) . (\$e[2] ?? 'none') . ')' }; }\n"
        . "function f(\$v) { return json_encode(\$v, JSON_PRESERVE_ZERO_FRACTION); }\nfunction sorted(\$l) { sort(\$l); return \$l; }\n"
        . "function at(\$i, \$n) { return max(0, min(\$n, \$i < 0 ? \$i + \$n : \$i)); }\n"
        . "function slice(\$l, \$a, \$b) { \$n = count(\$l); return array_slice(\$l, at(\$a, \$n), max(0, at(\$b, \$n) - at(\$a, \$n))); }\n"
        . "function cut(\$t, \$a, \$b) { \$n = strlen(\$t); return substr(\$t, at(\$a, \$n), max(0, at(\$b, \$n) - at(\$a, \$n))); }\n"
        . "function unique(\$l) { return array_values(array_unique(\$l, is_string(\$l[0] ?? '') ? SORT_STRING : SORT_REGULAR)); }\n"
        // As texts also where they look like numbers. Of equal ones, such as 0.0 and -0.0, the first.
        . "function least(\$l) { sort(\$l, is_string(\$l[0]) ? SORT_STRING : SORT_REGULAR); return \$l[0]; }\nfunction most(\$l) { \$m = \$l[0]; foreach (\$l as \$x) if ((is_string(\$x) ? strcmp(\$x, \$m) : \$x <=> \$m) > 0) \$m = \$x; return \$m; }\n"
        // A copy of each value, as PHP's closures have with `use`, and to compare.
        // It knows how much it holds, with all copies counted, as Pep really makes them.
        . "final class Remembering { private static int \$calls = 0; public readonly int \$size; public function __construct(public readonly string \$name, public readonly array \$values) { \$this->size = self::size(\$values);\n"
        . "if (\$this->size > 1_000_000) { \$GLOBALS['isOver'] = true; throw new \\OverflowException(); } }\n"
        . "private static function size(\$v) { return match (true) { \$v instanceof self => 32 + \$v->size, is_string(\$v) => 32 + strlen(\$v), is_array(\$v) => 32 + array_sum(array_map(self::size(...), \$v)), default => 8 }; }\n"
        . "public function __invoke(...\$given) { if (++self::\$calls > 20000) { \$GLOBALS['isOver'] = true; throw new \\OverflowException(); } \$result = (__NAMESPACE__ . '\\\\' . \$this->name)(...\$this->values, ...\$given);\n"
        . "if (is_string(\$result) && strlen(\$result) > 5000) { \$GLOBALS['isOver'] = true; throw new \\OverflowException(); } return \$result; } }\n"
        . "function same(\$a, \$b) { if (\$a instanceof Remembering && \$b instanceof Remembering) return \$a->name === \$b->name && same(\$a->values, \$b->values);\nif (!is_array(\$a) || !is_array(\$b)) return is_float(\$a) && is_float(\$b) ? \$a == \$b : \$a === \$b;\nif (count(\$a) !== count(\$b)) return false;\nforeach (\$a as \$k => \$v) if (!array_key_exists(\$k, \$b) || !same(\$v, \$b[\$k])) return false;\nreturn true; }\n"
        . "function place(\$l, \$x) { foreach (\$l as \$k => \$v) if (same(\$v, \$x)) return \$k; return null; }\n"
        . "function numbers(\$a, \$b) { return \$a < \$b ? range(\$a, \$b - 1) : []; }\nfunction mapped(\$l, \$f) { return array_map(\$f, \$l); }\nfunction filtered(\$l, \$f) { return array_values(array_filter(\$l, \$f)); }\nfunction found(\$l, \$f) { foreach (\$l as \$x) if (\$f(\$x)) return \$x; return null; }\n"
        . "function all(\$l, \$f) { foreach (\$l as \$x) if (!\$f(\$x)) return false; return true; }\nfunction by(\$l, \$k, \$way) { usort(\$l, fn(\$a, \$b) => \$way * (is_string(\$k(\$a)) ? strcmp(\$k(\$a), \$k(\$b)) : \$k(\$a) <=> \$k(\$b))); return \$l; }\n"
        . "function p(\$v) { static \$lines = 0; if (++\$lines > 50000) { \$GLOBALS['isOver'] = true; throw new \\OverflowException(); } echo is_bool(\$v) ? (\$v ? 'true' : 'false') : (is_float(\$v) ? f(\$v) : \$v), \"\\n\"; }\n{$php}";
}

// That a twin gives up on a value that grows in each round, and not on one of a usual size. With six rounds it is 0.4 MB, with nine 47.
if ($share === '0') {
    foreach ([6 => false, 9 => true] as $rounds => $isTooLarge) {
        $isOver = false;
        try {
            eval("namespace Grown{$rounds};\n" . twin("\$w = [];\nfor (\$i = 0; \$i < {$rounds}; \$i++) { \$f = new Remembering('itself', [\$w]); \$w = [\$f, \$f, \$f, \$f, \$f]; }"));
        } catch (OverflowException) {
        }
        same("a value that is five times as large in each of {$rounds} rounds", $isTooLarge, $isOver);
    }
}

for ($i = 0; $i < 10; $i++) {
    $isSpread = mt_rand(0, 1) === 0;
    [$declared, $script, $php] = (new RandomMemory())->make($isSpread);
    [$files, $more] = $isSpread ? RandomMemory::spread($declared, $script) : [['main.pep' => $declared . $script], ''];
    $twin = twin($php);
    // In a process of its own: what PHP has made of a twin is never given back, and ten of them in one process took more than 1 GB.
    file_put_contents("{$directory}/twin-source", "namespace Memory{$i};\n{$twin}");
    file_put_contents("{$directory}/twin.php", <<<'PHP'
        <?php
        ini_set('memory_limit', '1G');
        ob_start();
        $GLOBALS['isOver'] = false;
        try {
            eval(file_get_contents($argv[1]));
        } catch (OverflowException) {
            ob_end_clean();
            exit(3);
        }
        file_put_contents($argv[2], ob_get_clean());
        PHP);
    [$printed, $said, $status] = execute([PHP_BINARY, "{$directory}/twin.php", "{$directory}/twin-source", "{$directory}/twin-output"]);
    if ($status === 3) {
        // Functions that call others in loops inside of each other can go on for hours. And a function that remembers a value and
        // goes into it five times makes it five times as large in each round. PHP has one of each, but Pep copies: no memory is
        // enough for that, and a mode that copies more reaches the end sooner.
        continue;
    }
    if ($status !== 0) {
        // PHP itself had not enough for it, or it is wrong in a way that PHP only finds when it runs: said, and left out.
        echo "the twin of random memory {$i} ended with status {$status} and is left out: ", substr(trim($said . $printed), -300), "\n";
        continue;
    }
    $expected = (string) file_get_contents("{$directory}/twin-output");
    if (!modes("random memory {$i}", $files['main.pep'], $expected . $more, file: files($files) . '/main.pep')) {
        // With the same program in PHP beside it, to look into.
        $place = sys_get_temp_dir() . "/pep-failed-{$seed}-{$share}";
        @mkdir("{$place}/sub/more", 0o700, true);
        foreach ($files as $path => $source) {
            file_put_contents("{$place}/{$path}", $source);
        }
        file_put_contents("{$place}.php", "<?php\n{$twin}");
        echo "  the program is {$place}/main.pep, and {$place}.php does the same\n";
        break;
    }
}
