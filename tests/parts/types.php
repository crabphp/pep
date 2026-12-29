<?php

declare(strict_types=1);

// Names for types, fields that are only named, the ways out of a program and a test, and failures in an `assert`.

use Pep\Compiler;

require __DIR__ . '/../support.php';

$pep = realpath(__DIR__ . '/../../bin/pep');

$types = <<<'PEP'
    type Handler = fn(Request): Response
    type Middleware = fn(Handler): Handler
    type Tags = list<string>
    type Note = string?
    type Found = Response
    type Kind = Shape
    type ById = map<int, Found>
    struct Request { path: string, tags: Tags = [] }
    struct Response { status: int = 200, body: string, note: Note = none }
    enum Shape { Square { side: int }, Empty }
    error Gone { tags: Tags }

    PEP;
foreach ([
    'names for types' => [$types . <<<'PEP'
        fn home(request: Request): Response { Found { body: request.path + request.tags.join(",") } }
        fn loud(next: Handler): Handler { fn(request) { let found = next(request)
            Response { status: found.status, body: found.body + "!" } } }
        let around: list<Middleware> = [loud, loud]
        let mut handle: Handler = home
        for one in around { handle = one(handle) }
        let plain: fn(Request): Response = handle
        let mut known: ById = [5: plain(Request { path: "/a", tags: ["x"] })]
        (known[6] ?? Response { body: "new" }).status = 404
        for id, found in known { print("{id} {found.status} {found.body}") }
        let note: Note = "n"
        let maybe: Handler? = none
        print("{note ?? "-"} {maybe == none}")
        let shape = Kind.Square { side: 3 }
        print(shape == Shape.Square { side: 3 })
        let read: Tags = json.read("[\"a\",\"b\"]")?
        print(json.write(read) + json.write(Request { path: "/", tags: read }))
        fn lose(tags: Tags): Found fails Gone { fail Gone { tags } }
        print((lose(read) catch { Gone { tags } -> Found { body: tags.join("+") } }).body)
        // As a name of your own the word is fine.
        let type = "type"
        print(type)
        PEP, "5 200 /ax!!\n6 404 new\nn true\ntrue\n[\"a\",\"b\"]{\"path\":\"/\",\"tags\":[\"a\",\"b\"]}\na+b\ntype\n"],
    'fields that are only named' => [<<<'PEP'
        struct Count { word: string, count: int = 1, tags: list<string> = [] }
        struct Route { path: string, handle: fn(int): int }
        enum Shape { Box { side: int, name: string }, Dot { side: int }, Empty }
        error Broken { word: string, count: int }
        fn double(n: int): int { n * 2 }
        fn make(word: string, count: int): Count { Count { word, count } }
        fn lose(word: string): int fails Broken { let count = word.len
            fail Broken { word, count } }
        let mut word = "crab" + "s"
        let mut tags = ["a", "b"]
        let first = Count { word, tags }
        word += "!"
        tags.push("c")
        let second = Count {
            word
            count: 2
            tags
        }
        print(json.write([first, second, make(word, 3)]))
        let handle = fn(n: int): int { n + first.count }
        let path = "/"
        print(Route { path, handle }.handle(4))
        let side = 3
        let name = "box"
        for shape in [Shape.Box { side, name }, Shape.Dot { side }, Shape.Box { name: "b", side }] {
            if shape == Shape.Box { side, name } { print("the box") } else if shape == (Shape.Dot { side }) { print("the dot") } else { print("other") }
        }
        print(lose(word) catch { Broken { word: w, count } -> { print(w)
            count } })
        // A function of the program is a value too.
        let routes = [Route { path, handle: double }]
        print(routes[0].handle(4))
        fn time(time: int): string { json.write(At { time }) }
        struct At { time: int }
        print(time(5))
        PEP, "[{\"word\":\"crabs\",\"count\":1,\"tags\":[\"a\",\"b\"]},{\"word\":\"crabs!\",\"count\":2,\"tags\":[\"a\",\"b\",\"c\"]},{\"word\":\"crabs!\",\"count\":3,\"tags\":[]}]\n5\nthe box\nthe dot\nother\ncrabs!\n6\n8\n{\"time\":5}\n"],
    'an assert about a failure' => [<<<'PEP'
        error NotFound
        error TooFew { left: int, names: list<string> }
        fn take(stock: list<string>, count: int): list<string> fails NotFound, TooFew {
            if count == 0 { fail NotFound }
            if count > stock.len { fail TooFew { left: stock.len, names: stock } }
            stock.slice(0, count)
        }
        fn check(n: int) fails NotFound { if n == 0 { fail NotFound } }
        let mut stock = ["a" + "b", "c" + "d"]
        for i in 0..3 {
            assert take(stock, 0) fails NotFound
            assert take(stock + ["e{i}"], 9) fails TooFew
            stock.push("x{i}")
            assert check(0) fails
            assert take(take(stock, 2)?, 3) fails
        }
        let which = take
        assert which([], 1) fails TooFew
        assert file.read("/there/is/nothing") fails file.Problem
        print(stock.len)
        PEP, "5\n"],
    'out of the program' => [<<<'PEP'
        fn pick(n: int): string {
            if n == 1 { return "one" }
            print("no {n}")
            program.exit(0)
        }
        error Gone
        fn find(n: int): string fails Gone { if n > 3 { fail Gone }
            "found {n}" }
        let mut kept = ["a" + "b"]
        let maybe: string? = kept.first()
        let there = maybe ?? program.exit(3)
        print(there + pick(1))
        for i in 0..9 {
            let mut more = kept + ["{i}"]
            let found = find(i) catch { Gone -> { print("gone at {i}")
                more = []
                program.exit(0) } }
            kept = more
            print(found)
        }
        print("never")
        PEP, "abone\nfound 0\nfound 1\nfound 2\nfound 3\ngone at 4\n"],
] as $name => [$source, $expected]) {
    modes($name, $source, $expected);
}

foreach ([
    'program.exit(4)' => ['', '', 4],
    "let a: int? = none\nlet b = a ?? program.exit(2)\nprint(b)" => ['', '', 2],
    "print(match 5 { 5 -> program.exit(3), _ -> \"x\" })" => ['', '', 3],
    "if 1 == 1 { program.exit(5) } else { program.exit(6) }\nprint(1)" => ['', '', 5],
    // What stood after it for who had to give a value.
    "fn stop(why: string): string {\nprint(why)\nprogram.exit(2)\n\"\"\n}\nlet a: string? = none\nprint(a ?? stop(\"why\"))" => ["why\n", '', 2],
    "program.exit(1)\nlet y = if 1 == 2 { \"a\" } else { \"b\" }\nfor c in y.chars() { print(c) }" => ['', '', 1],
    "while true { program.exit(7) }" => ['', '', 7],
] as $source => $expected) {
    same("leaves: {$source}", $expected, program($source));
}

// What happened instead of the failure.
$source = <<<'PEP'
    error NotFound
    error TooFew { left: int, name: string, all: list<int> }
    struct User { name: string }
    fn find(id: int): User fails NotFound, TooFew {
        if id == 1 { fail NotFound }
        if id == 2 { fail TooFew { left: 3, name: "a", all: [1] } }
        User { name: "Dau" }
    }
    fn check(id: int) fails NotFound { if id == 1 { fail NotFound } }
    fn name(id: int): string fails NotFound { if id == 1 { fail NotFound }
        "x{id}" }
    fn number(id: int): int? fails NotFound { if id == 1 { fail NotFound }
        if id == 2 { none } else { id } }
    fn handler(id: int): (fn(int): User) fails NotFound { if id == 1 { fail NotFound }
        fn(n) { User { name: "" } } }

    test "right" {
        assert find(1) fails NotFound
        assert find(2) fails TooFew
        assert find(2) fails
        assert check(1) fails NotFound
        assert handler(1) fails
    }
    test "another" { assert find(2) fails NotFound }
    test "and another" { assert find(1) fails TooFew }
    test "a struct" { assert find(3) fails NotFound }
    test "nothing" { assert check(3) fails }
    test "a text" { assert name(3) fails NotFound }
    test "a number" { assert number(3) fails NotFound }
    test "none" { assert number(2) fails NotFound }
    test "a function" { assert handler(2) fails NotFound }
    test "leaves" {
        let mut seen = ["a"]
        for id in [3, 1] {
            seen.push("b")
            find(id) catch { NotFound -> return, _ -> {} }
        }
        assert false
    }
    test "leaves at once" {
        return
    }
    test "exits" { let user = find(1) catch { _ -> program.exit(3) }
        print(user.name) }
    PEP;
$folder = files(['test.pep' => $source]);
$shown = "ok      right\nFAILED  another\nFAILED  and another\nFAILED  a struct\nFAILED  nothing\nFAILED  a text\nFAILED  a number\nFAILED  none\nFAILED  a function\nok      leaves\nok      leaves at once\nFAILED  exits\n3 of 12 tests passed\n";
$said = <<<'TEXT'
    test.pep:24:18  This failed with TooFew { left: 3, name: a, all: ... } and not with NotFound
    test.pep:25:22  This failed with NotFound and not with TooFew
    test.pep:26:19  This did not fail, and gave User { name: "Dau" }
    test.pep:27:18  This did not fail
    test.pep:28:17  This did not fail, and gave "x3"
    test.pep:29:19  This did not fail, and gave 3
    test.pep:30:15  This did not fail, and gave none
    test.pep:31:21  This did not fail

    TEXT;
same('tests of failures', [$shown, $said, 1], execute("cd {$folder} && {$pep} test test.pep"));

// A name for a set of errors is put in where it stands, alone, next to others and in another set.
modes('sets of errors', <<<'PEP'
    error Gone
    error Late { by: int }
    type Never = json.Invalid
    type Ours = Gone | Late
    type All = Ours |
        Never
    type Read = fn(string): int fails All
    struct Reader { read: Read }
    fn read(text: string): int fails Ours, Never {
        if text == "" { fail Gone }
        if text.len > 3 { fail Late { by: text.len - 3 } }
        json.read(text)?
    }
    fn again(reader: Reader, text: string): int fails Late, All, Gone { (reader.read)(text)? + 1 }
    fn only(text: string): int fails Ours { read(text) catch { json.Invalid -> -1 }? }
    let reader = Reader { read }
    for text in ["41", "", "12345", "x"] {
        print(again(reader, text) catch { Gone -> 0, Late { by } -> by, json.Invalid -> -5 })
        print(only(text) catch { _ -> -2 })
    }
    let same: fn(string): int fails Gone, Late, json.Invalid = read
    print(same == reader.read)
    PEP, "42\n41\n0\n-2\n2\n-2\n-5\n-1\ntrue\n");
$long = "error A\nerror B\ntype AB = A | B\nfn f(n: int): int fails %s { if n == 0 { fail A }\n if n == 1 { fail B }\n n }\nprint(f(2)?)";
same('a set leaves nothing in the program', (new Compiler(sprintf($long, 'A, B'), 'test.pep'))->compile(), (new Compiler(sprintf($long, 'AB'), 'test.pep'))->compile());

// Names for types go from file to file like the types themselves.
$folder = files([
    'main.pep' => <<<'PEP'
        use "web/router"
        use "web/types" as t

        fn home(context: t.Context): t.Answer { t.Answer { body: "home {context.path}" } }
        let handle: t.Handler = router.loud(home)
        let all: router.Handlers = [handle, fn(context) { t.Answer { body: "2" } }]
        for one in all { print(one(t.Context { path: "/" }).body) }
        assert router.lose() fails t.Gone
        PEP,
    'web/types.pep' => "pub type Handler = fn(Context): Answer\npub type Answer = Response\npub struct Context { path: string }\npub struct Response { body: string }\npub error Gone\n",
    'web/router.pep' => "use \"types\"\npub type Handlers = list<types.Handler>\npub fn loud(next: types.Handler): types.Handler { fn(context) { let body = next(context).body + \"!\"\n types.Answer { body } } }\npub fn lose() fails types.Gone { fail types.Gone }\n",
    'wrong.pep' => "use \"web/types\"\nlet handle: types.Handler = 5\nlet other: types.Hidden = 5\n",
    'missing.pep' => "use \"web/types\"\nlet handle: types.Handler = 5\n",
    'private.pep' => "struct Request { path: string }\npub type Handler = fn(Request): int\ntype Inner = int\npub fn f(a: Inner) { }\n",
    'loop.pep' => "use \"loop2\"\npub type A = list<loop2.B>\n",
    'loop2.pep' => "use \"loop\"\npub type B = loop.A\n",
    'fails.pep' => "use \"web/types\"\nfn f(): int fails types.Gone { 5 }\nassert f() fails types.Gone",
    'other.pep' => "use \"web/types\"\nerror Mine\nfn f(): int fails types.Gone, Mine { fail types.Gone }\nassert f() fails Mine",
    'methods.pep' => "use \"web/router\"\nuse \"web/types\"\nlet handle: types.Handler = fn(context) { types.Answer { body: \"\" } }\nlet context = types.Context { path: \"/\" }\ncontext.read()\nhandle.loud()\n",
]);
$sets = files([
    'main.pep' => "use \"app\"\ntype Mine = app.Problems | Own\nerror Own\nfn f(n: int): int fails Mine { if n == 0 { fail Own }\n app.run(n)? }\nfor n in 0..3 { print(f(n) catch { Own -> 10, app.Stop { status } -> status, app.Gone -> 30 }) }\nlet run: app.Run = app.run\nprint(run(5)?)",
    'app.pep' => "pub error Stop { status: int }\npub error Gone\npub type Problems = Stop | Gone\npub type Run = fn(int): int fails Problems\npub fn run(n: int): int fails Problems { if n == 1 { fail Stop { status: 20 } }\n if n == 2 { fail Gone }\n n }",
    'private.pep' => "error A\npub error B\ntype C = B\npub type One = A\npub type Two = B | A\npub type Three = C\npub fn f(): int fails C { 1 }",
    'wrong.pep' => "use \"app\"\nlet a: app.Problems = 1\nfn f(): int { app.run(1)? }\nfn g(): int fails Problems { 1 }\nfn h(): int fails app.Nothing { 1 }",
]);
$inSets = static fn(string $file): array => execute("cd {$sets} && {$pep} run {$file}.pep");
same('sets of errors in files', ["10\n20\n30\n5\n", '', 0], $inSets('main'));
same('what a pub set names', ['', implode('', array_map(static fn(array $one): string => "private.pep:{$one[0]}  `{$one[1]}` is private to this file, and `{$one[2]}` is `pub`. What a `pub` names has to be `pub` as well.\nWrite: pub {$one[3]} {$one[1]}\n", [['4:16', 'A', 'One', 'error'], ['5:20', 'A', 'Two', 'error'], ['6:18', 'C', 'Three', 'type'], ['7:23', 'C', 'f', 'type']])), 1], $inSets('private'));
same('mistakes with a set of another file', ['', "wrong.pep:5:19  There is no `Nothing` in app.pep. It has `Stop`, `Gone`, `Problems`, `Run`, `run`.\n", 1], $inSets('wrong'));
file_put_contents("{$sets}/wrong.pep", str_replace('app.Nothing', 'app.Gone', (string) file_get_contents("{$sets}/wrong.pep")));
same('more of them', ['', "wrong.pep:2:8  `app.Problems` is a set of errors, and stands only after `fails`.\nWrite: fails app.Problems\nwrong.pep:3:25  This function has to say that it can fail with `app.Problems`, which is `app.Stop` and `app.Gone`.\nWrite: fails app.Problems\nwrong.pep:4:19  There is no error `Problems`.\nWrite: app.Problems\n", 1], $inSets('wrong'));

file_put_contents("{$folder}/web/types.pep", file_get_contents("{$folder}/web/types.pep") . "type Hidden = int\n");
$run = static fn(string $file, string $command = 'run'): array => execute("cd {$folder} && {$pep} {$command} {$file}.pep");
same('names for types in files', ["home /!\n2\n", '', 0], $run('main'));
same('one that is private', ['', "wrong.pep:3:12  `Hidden` is private to its file. Put `pub` before it in web/types.pep, line 6.\nWrite: pub type Hidden\n", 1], $run('wrong'));
same('its name in a message', ['', "missing.pep:2:29  `handle` is `types.Handler` (`fn(types.Context): types.Response`), but this is an `int`.\n", 1], $run('missing'));
same('what a pub type names', ['', "private.pep:2:23  `Request` is private to this file, and `Handler` is `pub`. What a `pub` names has to be `pub` as well.\nWrite: pub struct Request\nprivate.pep:4:13  `Inner` is private to this file, and `f` is `pub`. What a `pub` names has to be `pub` as well.\nWrite: pub type Inner\n", 1], $run('private'));
same('a circle of files', ['', "loop2.pep:2:10  `B` would have itself in it, without end. Only a `struct` or an `enum` can have that.\n", 1], $run('loop'));
same('the name of an error', ['', "fails.pep:3:1  This did not fail, and gave 5\n", 1], $run('fails'));
same('and of another', ['', "other.pep:4:1  This failed with types.Gone and not with Mine\n", 1], $run('other'));
same('functions of other files are no methods', ['', "methods.pep:5:9  `types.Context` has no `read(...)`. What does something with it is a function that takes it, as in `read(context)`.\nmethods.pep:6:8  `loud` is a function and no method of the value, which goes in first.\nWrite: router.loud(handle)\n", 1], $run('methods'));
