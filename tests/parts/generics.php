<?php

declare(strict_types=1);

// Structs, enums, functions and names for types with a `T`. The messages are in messages.txt, and random programs
// with all of it in random-memory.php.

use Pep\Compiler;

require __DIR__ . '/../support.php';

modes('each use has types of its own', <<<'PEP'
    struct Link { url: string, tags: list<string> = [] }
    struct Page<T> { items: list<T>, total: int, page: int }
    enum Loaded<T> { Missing, Found { value: T } }
    fn first<T>(items: list<T>): T? { items.get(0) }
    fn body<T>(text: string): T fails json.Invalid { json.read(text)? }
    fn change<T, U>(items: list<T>, how: fn(T): U): list<U> { let mut out: list<U> = []
    for item in items { out.push(how(item)) }
    out }
    fn pageOf<T>(items: list<T>, page: int): Page<T> { Page { items, total: items.len, page } }
    fn find<T>(items: list<T>, wanted: T): Loaded<T> { for x in items { if x == wanted { return Loaded.Found { value: x } } }
    Loaded.Missing }
    fn swap<K, V>(m: map<K, V>, k: K): V? { m[k] }
    fn wrap<T>(x: T): fn(): T { fn() { x } }
    let page: Page<Link> = Page { items: [Link { url: "a" }], total: 1, page: 1 }
    print(json.write(page))
    let again: Page<Link> = body(json.write(page))?
    assert again == page
    print((first(page.items) ?? Link { url: "none" }).url)
    print(first([1, 2]) ?? 0)
    print(change([1, 2, 3], fn(x) { "<{x}>" }).join(","))
    print(change(["a", "bb"], fn(x) { x.len }).sum())
    match find(["a", "b"], "b") { Found { value } -> print(value), Missing -> print("missing") }
    match find([1], 5) { Found { value } -> print(value), Missing -> print("missing") }
    print(swap(["a": 5], "a") ?? 0)
    print(wrap("hi")())
    print(wrap(pageOf([1.5], 3))().items[0])
    let f: fn(list<string>): string? = first
    print(f(["zz"]) ?? "")
    let n: int? = body("null")?
    print(n == none)
    PEP, <<<'TEXT'
    {"items":[{"url":"a","tags":[]}],"total":1,"page":1}
    a
    1
    <1>,<2>,<3>
    3
    b
    missing
    5
    hi
    1.5
    zz
    true

    TEXT);

// On the left of a `??` it is what all of it has to be, or else what stands on the right.
modes('what may be missing', <<<'PEP'
    struct Link { url: string, n: int = 5 }
    fn first<T>(text: string): T? { json.read(text) catch { _ -> none } }
    fn given<T, E>(text: string, or: fn(): int fails E): T? fails E { if text == "" { or()? }
    first(text) }
    fn link(text: string): Link { first(text) ?? Link { url: "none" } }
    fn links(text: string): list<Link> { first(text) ?? [] }
    fn early(text: string): int {
        let found: int = first(text) ?? return -1
        found
    }
    let a: int = first("5") ?? 0
    let b = first("x") ?? 7
    let c = first("x") ?? first("8") ?? 0
    let d: float = first("x") ?? first("2") ?? 0.5
    let e: string? = first("x") ?? none
    let f: int = given("9", fn() { 1 }) ?? 0
    print("{a} {b} {c} {d} {e ?? "none"} {f} {first("1.5") ?? 0.5} {(first("3") ?? 0) + 1}")
    print("{link("x").url} {link('{"url":"/a"}').n} {links("x").len} {links('[{"url":"/a"}]').len} {early("6")} {early("x")}")
    let g: int = json.read("null")? ?? 4
    let h = json.read("4") catch { _ -> none } ?? 0
    print(g == h)
    PEP, "5 7 8 2.0 none 9 1.5 4\nnone 5 0 1 6 -1\ntrue\n");

// Each calls itself or others, and gets what it needs from what is expected or from the other values.
modes('what the types are', <<<'PEP'
    struct Tree<T> { value: T, below: list<Tree<T>> = [] }
    struct Handler<T> { name: string = "x", check: fn(T): bool = always, both: map<string, list<T>> = [] }
    fn always<T>(x: T): bool { true }
    fn sum(t: Tree<int>): int { t.value + t.below.map(sum).sum() }
    fn flat<T>(t: Tree<T>): list<T> { let mut all = [t.value]
    for b in t.below { all += flat(b) }
    all }
    fn even<T>(xs: list<T>): bool { if xs.len == 0 { true } else { odd(xs.slice(1)) } }
    fn odd<T>(xs: list<T>): bool { if xs.len == 0 { false } else { even(xs.slice(1)) } }
    fn first<T>(items: list<T>): T? { items.get(0) }
    fn fold<T, A>(items: list<T>, start: A, add: fn(A, T): A): A { let mut a = start
    for x in items { a = add(a, x) }
    a }
    fn pair<T>(a: T, b: T): list<T> { [a, b] }
    fn unless<T>(x: T?, other: T): T { x ?? other }
    fn risky<T>(x: T, work: fn(T): T fails json.Invalid): T fails json.Invalid { work(x)? }
    fn group<T, K>(items: list<T>, by: fn(T): K): map<K, list<T>> { let mut all: map<K, list<T>> = []
    for x in items { (all[by(x)] ?? []).push(x) }
    all }
    fn most<T>(items: list<T>, less: fn(T, T): bool): T? { items.sorted(less).last() }
    let t = Tree { value: 1, below: [Tree { value: 2 }, Tree { value: 3, below: [Tree { value: 4 }] }] }
    print(sum(t))
    print(flat(t).len)
    print(even(["a", "b"]))
    let h: Handler<string> = Handler {}
    print(h.check("a"))
    print(fold([1, 2, 3], "", fn(s, x) { s + "{x}" }))
    print(fold(["a"], 0, fn(n, x) { n + x.len }))
    let e: list<int> = fold([1, 2], [], fn(l, x) { l + [x] })
    print(e.len)
    let q: list<int?> = pair(none, 5)
    print(q[0] == none)
    let fl: list<float> = pair(1, 2)
    print(fl[0])
    print(pair(1, 2.5)[0])
    print(unless(none, 3))
    let maybes: list<int?> = [none, 4]
    print(first(maybes) == none)
    print(unless(first([7]), 3))
    print(risky("a", fn(x) { x + "b" })?)
    for k, v in group(["a", "bb", "c"], fn(x) { x.len }) { print("{k}: {v.join("")}") }
    print(most(["b", "z", "a"], fn(a, b) { a < b }) ?? "")
    print(["x"].map(first2).len)
    fn first2<T>(x: T): list<T> { [x] }
    let mut v = first(["owned"]) ?? ""
    v += "!"
    print(v)
    let mut l = first2(5)
    l.push(6)
    print(l.len)
    print(first([Tree { value: "s" }]) == Tree { value: "s" })
    let r = risky(1, fn(x) { fail json.Invalid { field: "f", problem: "p" } }) catch { _ -> 9 }
    print(r)
    fn n<T>(x: T): Tree<T> { Tree { value: x } }
    PEP, <<<'TEXT'
    10
    4
    true
    true
    123
    1
    2
    true
    1.0
    1.0
    3
    true
    7
    ab
    1: ac
    2: bb
    z
    1
    owned!
    2
    true
    9

    TEXT);

// With constants, JSON, names of variables that a function has too, and several types at once.
modes('next to the rest of the language', <<<'PEP'
    const limit = 2
    const label = "n"
    struct Box<T> { v: T, l: list<T> = [], n: int = limit, o: T? = none }
    enum Kind { A = "a", B }
    fn top<T>(items: list<T>): list<T> { items.slice(0, limit) }
    fn text<T>(x: T): string { "{label}={x}" }
    fn read<T>(t: string): T fails json.Invalid { json.read(t)? }
    let b: Box<Kind> = read("\{\"v\": \"a\"}")?
    print("{b.v} {b.l.len} {b.n}")
    let bs: list<Box<string>> = read("[\{\"v\": \"a\", \"l\": [\"q\"]}]")?
    print(bs[0].l[0])
    print(text(Kind.B) + text(1.5) + text(true))
    print(top([1, 2, 3]).len)
    fn use(): int { let top = 5
    top }
    print(use())
    fn run(read: fn(string): int): int { read("abc") }
    print(run(fn(t) { t.len }))
    let wrong: list<int> = read("[1, \"a\"]") catch { json.Invalid { field, problem } -> { print(problem)
    [] } }
    let none1: string? = read("null")?
    print(none1 ?? "none")
    fn pairs<K, V>(m: map<K, V>): list<Pair<K, V>> { let mut all: list<Pair<K, V>> = []
    for k, v in m { all.push(Pair { k, v }) }
    all }
    struct Pair<K, V> { k: K, v: V }
    for p in pairs(["a": 1, "b": 2]) { print("{p.k}{p.v}") }
    for p in pairs([1: "x"]) { print("{p.k}{p.v}") }
    fn chain<A, B, C>(f: fn(A): B, g: fn(B): C): fn(A): C { fn(x) { g(f(x)) } }
    print(chain(fn(x: int) { x + 1 }, fn(y) { "{y}!" })(4))
    print(chain(fn(x: int): int { x + 1 }, fn(y) { "{y}!" })(4))
    PEP, <<<'TEXT'
    a 0 2
    q
    n=Bn=1.5n=true
    2
    5
    3
    needs a whole number
    none
    a1
    b2
    1x
    5!
    5!

    TEXT);

// What a function without a name says of its types counts more than what is wanted, where both would do.
modes('what a function says, where a type may be missing', <<<'PEP'
    fn same<T>(f: fn(): T): T { f() }
    fn both<T>(x: T, f: fn(T): T): T { f(x) }
    fn listed<T>(f: fn(): T): list<T> { [f(), f()] }
    fn maybe<T>(f: fn(): T?): list<T> { [f() ?? f() ?? program.exit(1)] }
    let a: string? = same(fn(): string { "a" + "b" })
    let b: string? = same(fn(): string? { "b" })
    let c: string? = same(fn() { "c" })
    let d: string? = same(fn(): string? { none })
    let e: float? = both(1, fn(x: float): float { x / 2 })
    let f: string? = both("f", fn(x: string) { x + x })
    let g: string? = both(none, fn(x) { x ?? "g" })
    let h: list<string?> = listed(fn(): string? { "h" })
    let i: list<string?> = maybe(fn(): string? { "i" })
    let j: (fn(int): int)? = same(fn(): (fn(int): int) { fn(x) { x + 1 } })
    print((a ?? "-") + (b ?? "-") + (c ?? "-") + (d ?? "-") + (f ?? "-") + (g ?? "-") + (h[1] ?? "-") + (i[0] ?? "-"))
    print("{e ?? 0} {(j ?? fn(x: int): int { x })(4)}")
    PEP, "abbc-ffghi\n0.5 5\n");
// Also when it is given to a call that is given in turn.
modes('what a function says in a call in a call', <<<'PEP'
    error Bad
    struct Kept<T, E> { work: fn(): T fails E }
    fn keep<T, E>(work: fn(): T fails E): Kept<T, E> { Kept { work } }
    fn run<T, E>(kept: Kept<T, E>): T fails E {
        let work = kept.work
        work()?
    }
    fn or<T>(all: list<T>, other: T): T { all.first() ?? other }
    fn listed<T>(f: fn(): T): list<T> { [f()] }
    let a: string? = run(keep(fn(): string { "a" + "b" }))
    let b: string? = run(keep(fn() { "b" }))
    let c: string? = run(keep(fn(): string? { none }))
    let d: string? = run(keep(fn(): string fails Bad { if a != none { fail Bad }
        "d" })) catch { Bad -> "bad" }
    let e: string? = async.wait(async.start(fn(): string { "e" }))
    let f: string? = run(keep(fn(): string { run(keep(fn(): string { "f" })) }))
    let g: list<string>? = async.map(async.map([1, 2], fn(n): int { n * 2 }), fn(n): string { "g{n}" })
    print("{a ?? "-"} {b ?? "-"} {c ?? "-"} {d ?? "-"} {e ?? "-"} {f ?? "-"} {(g ?? []).join("")}")
    print(or(listed(fn(): string? { none }), none) ?? "none")
    PEP, "ab b - bad e f g2g4\nnone\n");

// Made from another one with `...`, and failing with a set of errors.
modes('with sets of errors and other fields', <<<'PEP'
    error A
    error B { n: int }
    type Bad = A | B
    struct Page<T> { items: list<T>, total: int = 0, next: T? = none }
    fn more<T>(p: Page<T>, x: T): Page<T> { Page { ...p, items: p.items + [x], next: x } }
    fn sure<T>(x: T, n: int): T fails Bad { if n == 0 { fail A }
    if n == 1 { fail B { n } }
    x }
    type Work<T> = fn(T): T fails Bad
    fn go<T>(w: Work<T>, x: T): T fails Bad { w(x)? }
    let p = more(Page { items: ["a"], total: 3 }, "b")
    print("{p.items.join("")}{p.total}{p.next ?? "-"}")
    let q: Page<string> = Page { ...p, next: none }
    print(q.next == none)
    print(sure("x", 2) catch { _ -> "bad" })
    print(sure("x", 1) catch { A -> "a", B { n } -> "b{n}" })
    print(go(fn(x) { if x > 3 { fail A }
    x }, 5) catch { _ -> 0 })
    let mut v = more(p, "c")
    v = Page { ...v, total: 9 }
    print(json.write(v))
    PEP, <<<'TEXT'
    ab3b
    true
    x
    b1
    0
    {"items":["a","b","c"],"total":9,"next":"c"}

    TEXT);

$files = [
    'db.pep' => <<<'PEP'
        use "links"
        pub struct Page<T> { items: list<T>, total: int = 0, next: Page<T>? = none }
        pub enum Loaded<T> { Missing, Found { value: T } }
        pub type Show<T> = fn(T): string
        struct Hidden { n: int }
        pub struct Index<K> { all: map<K, int> }
        pub fn paged<T>(items: list<T>, size: int): Page<T> {
            let h = Hidden { n: size }
            Page { items: items.slice(0, h.n), total: items.len }
        }
        pub fn tell<T>(page: Page<T>, show: Show<T>): string { page.items.map(show).join(",") + helper(page.total) }
        fn helper<T>(x: T): string { json.write([x]) }
        pub fn save<T>(x: T): string { json.write(x) }
        pub fn one(): Page<links.Link> { paged([links.Link { url: "z" }], 1) }
        PEP,
    'links.pep' => <<<'PEP'
        pub struct Link { url: string, tags: list<string> = [] }
        PEP,
    'main.pep' => <<<'PEP'
        use "db"
        use "links"
        struct Link { n: int }
        fn show(l: links.Link): string { l.url }
        let mine = db.paged([Link { n: 1 }, Link { n: 2 }], 1)
        let theirs: db.Page<links.Link> = db.paged([links.Link { url: "a" }], 5)
        print(db.tell(mine, fn(l) { "{l.n}" }))
        print(db.tell(theirs, show))
        print(json.write(theirs))
        let found: db.Loaded<Link> = db.Loaded.Found { value: Link { n: 5 } }
        match found { Found { value } -> print(value.n), Missing -> print("no") }
        let f: fn(list<Link>, int): db.Page<Link> = db.paged
        print(f([Link { n: 9 }], 1).items[0].n)
        print(db.one() == theirs)
        let p = db.Page { items: [1], next: db.Page { items: [2, 3] } }
        print(json.write(p))
        let back: db.Page<int> = json.read(json.write(p))?
        print(back == p)
        PEP,
];
modes('over several files', $files['main.pep'], <<<'TEXT'
    1[2]
    a[1]
    {"items":[{"url":"a","tags":[]}],"total":1,"next":null}
    5
    9
    false
    {"items":[1],"total":0,"next":{"items":[2,3],"total":0,"next":null}}
    true

    TEXT, file: files($files) . '/main.pep');

// From a file that is looked for upwards, with a set of errors in the type of a function, and JSON with several problems,
// which a struct with a `T` tells like any other.
$above = [
    'crab/db.pep' => <<<'PEP'
        pub struct Page<T> { items: list<T>, total: int = 0 }
        pub error Gone
        pub error Late { days: int }
        pub type Problems = Gone | Late
        pub type Finder<T> = fn(int): T fails Problems
        pub fn found<T>(find: Finder<T>, id: int): Page<T> fails Problems { Page { items: [find(id)?] } }
        PEP,
    'app/deep/main.pep' => <<<'PEP'
        use "/crab/db"
        struct Link { url: string, n: int }
        struct Plain { items: list<Link>, total: int = 0 }
        fn read<T>(text: string): T fails json.Invalid { json.read(text)? }
        fn one(id: int): Link fails db.Problems {
            if id == 0 { fail db.Gone }
            if id < 0 { fail db.Late { days: -id } }
            Link { url: "/{id}", n: id }
        }
        let page: db.Page<Link> = db.found(one, 5)?
        print(json.write(db.Page { ...page, total: 9 }))
        for id in [0, -3] {
            let none1 = db.found(one, id) catch { db.Gone -> db.Page { ...page, items: [] }, db.Late { days } -> db.Page { ...page, total: days } }
            print("{none1.items.len} {none1.total}")
        }
        let bad = "\{\"items\": [\{\"url\": 5, \"n\": \"x\"}, \{\"n\": 1}], \"total\": \"a\"}"
        let mut said: list<string> = []
        let a: db.Page<Link> = read(bad) catch { json.Invalid { field, problem, problems } -> {
            said.push("{field} {problem} {json.write(problems)}")
            page
        } }
        let b: Plain = json.read(bad) catch { json.Invalid { field, problem, problems } -> {
            said.push("{field} {problem} {json.write(problems)}")
            Plain { items: [] }
        } }
        print(said[0])
        print(said[0] == said[1])
        print(a == page && b.total == 0)
        PEP,
];
modes('from a file further up', $above['app/deep/main.pep'], <<<'TEXT'
    {"items":[{"url":"/5","n":5}],"total":9}
    0 0
    1 3
    items[0].url needs a text [{"field":"items[0].url","problem":"needs a text"},{"field":"items[0].n","problem":"needs a whole number"},{"field":"items[1].url","problem":"is missing"},{"field":"total","problem":"needs a whole number"}]
    true
    true

    TEXT, file: files($above) . '/app/deep/main.pep');

// A mistake names the line in the other file as well.
$bad = <<<'PEP'
    use "db"
    struct Link { f: fn(): int }
    fn use(i: db.Index<Link>) {}
    print(db.save([Link { f: fn() { 1 } }]))
    let x: db.Page = db.paged([1], 1)
    let y = db.Loaded.Missing
    PEP;
$folder = files(['bad.pep' => $bad] + $files);
same('mistakes over several files', [
    '3: `db.Index` does not work with `K` as `Link`. In line 6 of db.pep: A key is a `string` or an `int`, and not `Link`.',
    '4: `db.save` does not work with `T` as a `list<Link>`. In line 13 of db.pep: A `list<Link>` has a function in it, which is code and nothing to write down. Leave it out, in a struct of its own.',
    '5: `db.Page` takes 1 type in `< >`. Write: db.Page<...>',
    '6: Nothing here says what `T` of `db.Loaded` is. Write the type on the `let`. Write: let y: db.Loaded<...> = db.Loaded.Missing',
], array_map(
    static fn(Pep\Problem $p): string => str_replace("{$folder}/", '', "{$p->position->line}: {$p->getMessage()}" . ($p->write === null ? '' : " Write: {$p->write}")),
    (new Compiler($bad, "{$folder}/bad.pep"))->check(),
));

// What nothing reaches is not in the program, and a copy that is there already is not made again.
$size = static fn(string $source): int => strlen((string) (new Compiler($source, 'test.pep'))->compile());
$first = "fn first<T>(items: list<T>): T? { items.get(0) }\n";
$plain = $size('print("a")');
same('nothing uses it', $plain, $size("print(\"a\")\n{$first}struct Page<T> { items: list<T> }\nfn never(): int { first([1]) ?? 0 }\n"));
same('nothing remembers', $plain, $size("print(\"a\")\nfn later<T>(x: T): fn(): T { fn() { x } }\n"));
$once = $size("{$first}print(first([1]) ?? 0)\nprint(first([2]) ?? 0)\n");
same('the same types again', $once, $size("fn first(items: list<int>): int? { items.get(0) }\nprint(first([1]) ?? 0)\nprint(first([2]) ?? 0)\n"));

// A variable that is no function does not hide one, as without a `T`.
same('next to a variable', ["5 3\n", '', 0], program("fn id<T>(x: T): T { x }\nlet id = 5\nprint(\"{id} {id(3)}\")"));

// Deep, but with an end.
same('types in types', ["7\n", '', 0], program("struct Box<T> { x: T }\nfn box<T>(x: T): Box<T> { Box { x } }\nlet deep = box(box(box(box(box(box(7))))))\nlet again: Box<Box<Box<Box<Box<Box<int>>>>>> = deep\nprint(again.x.x.x.x.x.x)"));

// A function that says what it takes says it for all before it too, also in a list of calls.
$orders = "struct Link { id: int, title: string }\nstruct Order<T> { name: string, of: fn(T): string }\nfn up<T>(name: string, of: fn(T): string): Order<T> { Order { name, of } }\n"
    . "fn each<T>(orders: list<Order<T>>, first: fn(): T, work: fn(T)) { let one = first()\nfor order in orders { print(order.name + (order.of)(one)) }\nwork(one) }\n";
same('a later function says the type', ["id 5\ntitle a\na\n0.5\n", '', 0], program($orders . "each([up(\"id \", fn(link) { \"{link.id}\" }), up(\"title \", fn(link) { link.title })], fn() { Link { id: 5, title: \"a\" } }, fn(link: Link) { print(link.title) })\n"
    . "fn of<T>(x: T, work: fn(T): T): T { work(x) }\nprint(of(1, fn(x: float) { x / 2 }))"));

// A comparison is still one.
same('no types', ["true false\n", '', 0], program("fn both(x: bool, y: bool): string { \"{x} {y}\" }\nlet a = 1\nlet b = 2\nlet c = 3\nprint(both(a < b, c > (4)))"));

// Shown as it is written, and a mistake while running has the line in the copy.
[, $errors] = program("struct Page<T> { items: list<T> }\nfn page<T>(x: T): Page<T> { Page { items: [x] } }\nassert page(1) == page(2)");
same('shown', "test.pep:3:1  This is not so: Page { items: [1] } == Page { items: [2] }\n", $errors);
[, $errors] = program("fn at<T>(items: list<T>, i: int): T {\n    items[i]\n}\nprint(at([\"a\"], 4))");
same('a mistake in a copy', true, str_starts_with($errors, 'test.pep:2:'));

// What rounds of review found: a constant in a program with a `T` somewhere, also in the name of its type; a struct with a `T` whose
// parts are in each other but not in itself; a `T?` that is given a value which can be missing itself.
modes('constants beside what has a `T`, and a `T?` from a value that may be missing', <<<'PEP'
    type Id<T> = T
    const size: Id<int> = 3
    const name = "n"
    struct A<T> { x: B<T>, v: T }
    struct B<T> { y: list<A<T>>, z: A<int>? }
    struct S { name: string? }
    fn pick<T>(all: list<T>): T { all[size - 3] }
    fn keepIf<T>(value: T, ok: bool): T? {
        if ok { value } else { none }
    }
    fn maybeGet(x: int?, ok: bool): int? { keepIf(x, ok) }
    fn plain(x: int, ok: bool): int? { keepIf(x, ok) }
    fn wide(x: int, ok: bool): float? { keepIf(x.toFloat(), ok) }
    let s = S { name: keepIf("a", true) }
    let t: string? = keepIf(s.name, false)
    let l: list<int>? = keepIf([], true)
    let piece = async.start(fn() { size })
    print("{pick([A { x: B { y: [], z: none }, v: name }]).v} {async.wait(piece)}")
    print("{maybeGet(5, true) ?? -1} {maybeGet(none, true) ?? -1} {plain(1, true) ?? 0} {plain(1, false) ?? 0} {wide(2, true) ?? 0.0} {s.name ?? "-"} {t ?? "-"} {(l ?? [1]).len}")
    PEP, "n 3\n5 -1 1 0 2.0 a - 0\n");

// A `T?` inside of what comes back, and a function whose failures the expected type says; names of types in each other for a constant.
modes('a value that may be missing for the `T` of a `list<T?>`, and other names of types in a constant', <<<'PEP'
    error E
    struct Box<T> { v: T }
    fn keepIf<T>(v: T, ok: bool): T? { if ok { v } else { none } }
    fn wrap<T>(v: T): list<T?> { [v, none] }
    fn boxed<T>(v: T): Box<T?> { Box { v: v } }
    fn f(x: int?): list<int?> { wrap(x) }
    fn g(x: int?): Box<int?> { boxed(x) }
    fn maybeGet(x: int?, ok: bool): int? { keepIf(x, ok) }
    fn ok(): int { 1 }
    let h: fn(): int = ok
    let r: (fn(): int fails E)? = keepIf(h, true)
    let s: string? = keepIf("a", true)
    type MyInt = int
    type Id<T> = T
    const five: Id<MyInt> = 5
    const six: MyInt = 6
    print("{f(5).len} {g(none).v ?? 7} {maybeGet(5, true) ?? -1} {r != none} {s ?? "-"} {five + six}")
    PEP, "2 7 5 true a 11\n");

// A function that gives nothing is no `fn(): T`: no `T` is "nothing", which no `==` and no JSON knows.
same('a function without a result for a `fn(): T`', ['', 'refused: `f` needs a `fn(): T`, and this is a `fn()`.', -1], program("fn noop() {}\nstruct Box<T> { f: fn(): T, xs: list<T> = [] }\nlet a = Box { f: noop }\nprint(a == a)"));
same('and for a function with a `T`', ['', 'refused: `take` needs a `fn(): T`, and this is a `fn()`.', -1], program("fn noop() {}\nfn take<T>(f: fn(): T): T { f() }\nprint(take(noop))"));

// As a value, where more failures are allowed than the function it takes has.
modes('a function with an `E` as a value where more may fail', <<<'PEP'
    error E1
    error E2
    fn run<T, E>(f: fn(): T fails E): T fails E { f()? }
    fn one(): int fails E1 { fail E1 }
    fn two(): int { 2 }
    let g: fn(fn(): int fails E1): int fails E1, E2 = run
    let h: fn(fn(): int): int fails E1 = run
    let k: fn(fn(): int fails E1): int fails E1 = run
    print("{g(one) catch { E1 -> 1, E2 -> 2 }} {h(two) catch { E1 -> 1 }} {k(one) catch { E1 -> 5 }}")
    PEP, "1 2 5\n");

// A type that does not work is no circle when it is written twice.
same('a type with a `T` that does not work, twice', ['', 'refused: `Bad` does not work with `T` as a `list<int>`. In line 1: A key is a `string` or an `int`, and not a `list<int>`.', -1], program("type Bad<T> = map<T, int>\nlet a: Bad<list<int>> = []\nlet b: Bad<list<int>> = []"));

// An `E` that stands in what comes back as well: that says it, and the function itself may fail with more.
modes('an `E` in the result of a function taken as a value', <<<'PEP'
    error E1
    error E2
    fn f<T, E>(x: T): (fn(): T fails E) fails E { fn() { x } }
    let h: fn(int): (fn(): int fails E1) fails E1, E2 = f
    let inner = h(4) catch { E1 -> fn(): int fails E1 { 2 }, E2 -> fn(): int fails E1 { 3 } }
    print(inner() catch { E1 -> 1 })
    PEP, "4\n");
