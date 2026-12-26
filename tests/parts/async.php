<?php

declare(strict_types=1);

// Work that runs at once, in scripts, commands and tests. In a server: tests/async.php, and with a database tests/mysql.php.

require __DIR__ . '/../support.php';

$start = <<<'PEP'
    struct User { name: string, tags: list<string> = [], score: float = 1.5 }
    enum Shape { Empty, Named { name: string, sides: list<int> } }
    enum Size { Small, Large }
    struct Later<T> { task: async.Task<T>, name: string }
    fn turn() { time.sleep(0) }
    fn slow(text: string): string {
        time.sleep(0.05)
        text + "!"
    }

    PEP;

foreach ([
    'started and waited for, twice' => ["let a = async.start(fn() { slow(\"a\" + \"b\") })\nlet b = async.start(fn() { slow(\"c\") })\nprint(async.wait(b) + async.wait(a) + async.wait(b))\nprint(async.wait(a).len)", "c!ab!c!\n3\n"],
    'a result of every type' => [<<<'PEP'
        let mark = "m" + "!"
        let i = async.start(fn() { turn()
        7 })
        let x = async.start(fn() { turn()
        2.5 })
        let b = async.start(fn() { true })
        let t = async.start(fn() { turn()
        mark + "t" })
        let fixed = async.start(fn() { "fixed" })
        let l = async.start(fn() { turn()
        [mark, "x"] })
        let ll = async.start(fn() { turn()
        [[1, 2], [3]] })
        let none1 = async.start(fn(): string? { none })
        let some = async.start(fn(): string? { turn()
        mark })
        let number = async.start(fn(): int? { turn()
        4 })
        let u = async.start(fn() { turn()
        User { name: mark, tags: ["a" + mark] } })
        let e = async.start(fn() { turn()
        Shape.Named { name: mark, sides: [4, 5] } })
        let e0 = async.start(fn() { Shape.Empty })
        let s = async.start(fn() { Size.Large })
        let m = async.start(fn() { turn()
        [mark: ["v" + mark], "k": []] })
        let f = async.start(fn() { turn()
        fn(y: string): string { y + mark } })
        let g = async.start(fn() { slow })
        let users = async.start(fn() { turn()
        [User { name: "one" }, User { name: mark, tags: [mark, mark] }] })
        turn()
        var kept = async.wait(l)
        kept.push("mine")
        var user = async.wait(u)
        user.name += "changed"
        user.tags.push("more")
        print("{async.wait(i)} {async.wait(x)} {async.wait(b)} {async.wait(t)} {async.wait(fixed)} {kept.join("+")} {async.wait(l).join("+")} {async.wait(ll)[1][0]} {async.wait(ll)[0].len}")
        print("{async.wait(none1) ?? "none"} {async.wait(some) ?? "none"} {async.wait(number) ?? 0} {user.name}{user.tags.len} {async.wait(u).name}{async.wait(u).tags[0]}{async.wait(u).score}")
        let shape = match async.wait(e) { Named { name, sides } -> "{name}{sides.sum()}", Empty -> "empty" }
        let empty = match async.wait(e0) { Named { name } -> name, Empty -> "empty" }
        print("{shape} {empty} {async.wait(s)} {(async.wait(m)[mark] ?? [])[0]} {async.wait(m).len} {async.wait(f)("y")} {async.wait(g)("z")} {async.wait(users)[1].tags.len}")
        PEP, "7 2.5 true m!t fixed m!+x+mine m!+x 3 2\nnone m! 4 m!changed2 m!am!1.5\nm!9 empty Large vm! 2 ym! z! 2\n"],
    'a piece has copies of what it uses' => [<<<'PEP'
        var text = "a" + "b"
        var list = [text]
        let one = async.start(fn() { turn()
        turn()
        text + list.join("-") })
        text += "changed"
        list.push("more")
        list[0] = "gone"
        for i in 0..100 { list.push("x{i}") }
        list = []
        print(async.wait(one) + text)
        fn made(n: int): async.Task<string> {
            let words = ["w{n}", "v"]
            async.start(fn() { turn()
            words.join(",") })
        }
        let all = [made(1), made(2)]
        let more = ["over" + "writes", "what" + "was", "in scratch"]
        print(async.wait(all[1]) + async.wait(all[0]) + more[0])
        PEP, "ababab" . "changed\nw2,vw1,voverwrites\n"],
    'pieces in pieces, and one that waits for another' => [<<<'PEP'
        fn tree(depth: int): list<string> {
            if depth == 0 { return ["leaf"] }
            let left = async.start(fn() { tree(depth - 1) })
            let right = async.start(fn() { turn()
            tree(depth - 1) })
            async.wait(left) + async.wait(right)
        }
        print(tree(5).len)
        let first = async.start(fn() { slow("first") })
        let second = async.start(fn() { async.wait(first) + "second" })
        let third = async.start(fn() { async.wait(second) + async.wait(first) })
        print(async.wait(third))
        PEP, "32\nfirst!secondfirst!\n"],
    'a piece in a struct, a list and a result' => [<<<'PEP'
        var all: list<Later<list<string>>> = []
        for i in 0..5 { all.push(Later { task: async.start(fn() { turn()
        ["r{i}"] }), name: "n{i}" }) }
        all.push(all[0])
        print(all.map(fn(one) { one.name + async.wait(one.task)[0] }).join(" "))
        let task = async.start(fn() { "x" + "y" })
        let by = ["a": task]
        let f = fn(): string { async.wait(task) }
        if let same = by["a"] { print("{same == task} {f()}") }
        PEP, "n0r0 n1r1 n2r2 n3r3 n4r4 n0r0\ntrue xy\n"],
    'map in the order of the items' => [<<<'PEP'
        let words = ["dd", "a", "ccc", "", "bb"]
        let by = "-" + ">"
        print(async.map(words, fn(word) { time.sleep(word.len.toFloat() / 100)
        word + by }).join(" "))
        print(async.map([3, 1, 2], fn(n) { turn()
        n * 2 }, 1).sum())
        print(async.map(words, slow, 2).join(""))
        var mine = async.map(words, fn(word) { [word, word + by] }, 3)
        mine[0].push("more")
        mine.push([])
        print("{mine.len} {mine[0].len} {mine[2][1]}")
        let nothing: list<string> = []
        print(async.map(nothing, fn(word) { word }).len)
        print(async.map(words, fn(word): string? { if word == "" { none } else { word } }).map(fn(word) { word ?? "-" }).join(","))
        let kinds = async.map([1, 2], fn(n) { if n == 1 { Shape.Empty } else { Shape.Named { name: "n{n}", sides: [n] } } })
        print(match kinds[1] { Named { name, sides } -> "{name}{sides[0]}", Empty -> "empty" })
        print(async.map([1, 2], fn(n) { fn(m: int): int { n * 10 + m } }).map(fn(f) { f(5) }).sum())
        PEP, "dd-> a-> ccc-> -> bb->\n12\ndd!a!ccc!!bb!\n6 3 ccc->\n0\ndd,a,ccc,-,bb\nn22\n40\n"],
    'a map in a map' => ["let rows = async.map([1, 2, 3], fn(row) { async.map([1, 2, 3, 4], fn(column) { turn()\n row * column }, 2) }, 2)\nprint(rows.map(fn(row) { row.sum() }).sum())", "60\n"],
    'nobody waits for it' => ["let mark = \"x\" + \"y\"\nasync.start(fn() { time.sleep(0.05)\n print(\"late \" + mark)\n true })\nprint(\"end of the script\")", "end of the script\nlate xy\n"],
    'a defer in a piece' => ["let done = async.start(fn() { defer { print(\"closed\") }\n var text = \"a\"\n defer { text += \"b\"\n print(text) }\n turn()\n text + \"!\" })\nprint(async.wait(done))", "ab\nclosed\na!\n"],
    'a piece that handles what can fail' => [<<<'PEP'
        error Gone { name: string }
        fn find(name: string): User fails Gone { if name.len == 1 { fail Gone { name } }
        User { name } }
        let some = async.start(fn() { find("Dau") catch { _ -> none } })
        let nobody = async.start(fn() { find("x") catch { _ -> none } })
        let text = async.map(["a", "bb"], fn(name) { let user = find(name) catch { Gone { name: gone } -> User { name: "no " + gone } }
        user.name })
        print("{(async.wait(some) ?? User { name: "?" }).name} {(async.wait(nobody) ?? User { name: "?" }).name} {text.join(",")}")
        PEP, "Dau ? no a,bb\n"],
    'large results' => ["let all = async.map([1, 2, 3], fn(n) { turn()\n \"x\".repeat(n * 1500000) }, 2)\nprint(all.map(fn(text) { text.len }).sum())", "9000000\n"],
] as $name => [$source, $expected]) {
    modes($name, preg_match('/\bturn\(|slow|User|Shape|Later/', $source) === 1 ? $start . $source : $source, $expected);
}

// How long it takes.
same('three that sleep end together', ["true\n", '', 0], program(<<<'PEP'
    let from = time.milliseconds()
    let all = [0.2, 0.2, 0.2].map(fn(seconds) { async.start(fn() { time.sleep(seconds)
    1 }) })
    let sum = all.map(fn(one) { async.wait(one) }).sum()
    let took = time.milliseconds() - from
    print(sum == 3 && took >= 200 && took < 390)
    PEP));
same('never more than the limit', ["10 100\n", '', 0], program(<<<'PEP'
    var numbers: list<int> = []
    for i in 0..100 { numbers.push(i) }
    let most = async.map(numbers, fn(i) {
        let now = shared.add("running", 1, 60)
        time.sleep(0.002 * (i % 5 + 1).toFloat())
        shared.add("running", -1, 60)
        shared.add("done", 1, 60)
        now
    }, 10)
    print("{most.max() ?? 0} {shared.count("done")}")
    PEP));
same('what a script does goes on while pieces wait, and the other way round', ["piece 1\nscript\npiece 2\nscript again\n", '', 0], program(<<<'PEP'
    async.start(fn() { print("piece 1")
    time.sleep(0.1)
    print("piece 2")
    true })
    print("script")
    time.sleep(0.2)
    print("script again")
    PEP));

// Nothing is left: thousands of them, one after the other and at once.
[$output, $errors, $status] = program(<<<'PEP'
    fn status(name: string): int {
        let text = file.read("/proc/self/status") catch { _ -> return 0 }
        for line in text.lines() { if line.startsWith(name) { return line.slice(name.len, line.len).replace("kB", "").trim().toInt() ?? 0 } }
        0
    }
    fn round(n: int): int {
        var numbers: list<int> = []
        for i in 0..200 { numbers.push(i + n) }
        async.map(numbers, fn(i) { if i % 3 == 0 { time.sleep(0) }
        "text {i}".repeat(50).len }, 50).sum()
    }
    fn files(): int { (program.run("sh", ["-c", "ls /proc/$PPID/fd"]) catch { _ -> program.exit(1) }).output.lines().len }
    async.wait(async.start(fn() { round(0) }))
    let open = files()
    let before = status("VmRSS:")
    var sum = 0
    for n in 0..100 { sum += round(n) }
    let more = status("VmRSS:") - before
    print("{sum > 0} {more < 1000} {files() - open}")
    var last = 0
    for n in 0..5000 { last = async.wait(async.start(fn() { n })) }
    print(last)
    PEP);
same('20,000 pieces leave nothing behind', ["true true 0\n4999\n", '', 0], [$output, $errors, $status]);

// Mistakes.
foreach ([
    'a division by zero' => ["let zero = [0][0]\nlet a = async.start(fn() { time.sleep(0.01)\n1 / zero })\nprint(\"before\")\nprint(async.wait(a))\nprint(\"after\")", ["before\n", "test.pep:3:3  Division by zero.\n", 1]],
    'one that nobody waited for' => ["let zero = [0][0]\nasync.start(fn() { time.sleep(0.01)\n1 / zero })\nprint(\"end\")", ["end\n", "test.pep:3:3  Division by zero.\n", 1]],
    'in a piece of a piece' => ["let zero = [0][0]\nlet a = async.start(fn() { async.start(fn() { 1 / zero })\ntime.sleep(0.01)\n5 })\nprint(async.wait(a))", ['', "test.pep:2:49  Division by zero.\n", 1]],
    'in a map no other one starts' => ["let zero = [0][0]\nprint(async.map([1, 2, 3, 4, 5, 6], fn(n) { print(n)\ntime.sleep(if n == 2 { 0.02 } else { 0.3 })\nif n == 2 { 1 / zero } else { n } }, 2).sum())", ["1\n2\n", "test.pep:4:15  Division by zero.\n", 1]],
    'the script makes one while pieces run' => ["let zero = [0][0]\nasync.start(fn() { time.sleep(5)\nprint(\"never\")\n1 })\nprint(1 / zero)", ['', "test.pep:5:9  Division by zero.\n", 1]],
    'calls without end' => ["fn deep(n: int): int { deep(n + 1) + 1 }\nlet a = async.start(fn() { deep(1) })\nprint(async.wait(a))", ['', null, 1]],
    'too many at once' => ["for i in 0..1001 { async.start(fn() { time.sleep(1)\ni }) }", ['', "test.pep:1:20  Too many pieces of work at once: a request or a script can have 1000, and all requests of a worker together 3000. `async.map(items, work, 10)` starts the next one when one is over.\n", 1]],
    'a limit of nothing' => ["print(async.map([1], fn(n) { n }, 0).len)", ['', "test.pep:1:7  The limit of `async.map` can be 1 to 1000 pieces at once. This one is 0.\n", 1]],
    'a piece of a piece that is over' => ["let outer = async.start(fn() { async.start(fn() { \"in\" + \"side\" }) })\nprint(async.wait(async.wait(outer)))", ['', "test.pep:2:7  This piece of work was started by one that is over, and its result went with that. Wait for it there, and give back what it gives.\n", 1]],
    'the end of the program in a piece' => ["async.wait(async.start(fn() { if 1 == 1 { program.exit(3) }\n1 }))", ['', "test.pep:1:43  `program.exit` inside a piece of work would end the others in the middle. Give back what is wrong, and call it in the script.\n", 1]],
    'the end of the program while pieces run' => ["async.start(fn() { time.sleep(5)\nprint(\"never\")\n1 })\nprint(\"out\")\nprogram.exit(3)", ["out\n", '', 3]],
] as $name => [$source, $expected]) {
    [$output, $errors, $status] = program($source);
    same($name, $expected, [$output, $expected[1] === null ? null : $errors, $status]);
}

// In tests: each waits for its pieces, and a mistake in one is a mistake of the test.
$folder = files(['a.pep' => <<<'PEP'
    fn double(n: int): int { time.sleep(0.01)
    n * 2 }
    fn get(url: string): string { (http.get(url) catch { _ -> return "gone" }).body }
    test "at once" { assert async.map([1, 2], double) == [2, 4] }
    test "a mistake" {
        let zero = [0][0]
        async.start(fn() { time.sleep(0.01)
        1 / zero })
        assert true
    }
    test "beside a server" {
        let before = async.start(fn() { double(4) })
        let server = http.start(fn(request) { time.sleep(0.1)
        http.text("{async.wait(before)}" + request.path) })
        let from = time.milliseconds()
        let all = async.map(["/a", "/b", "/c"], fn(path) { get(server.address + path) })
        assert all == ["8/a", "8/b", "8/c"]
        assert time.milliseconds() - from < 280
        http.stop(server)
        let again = http.start(fn(request) { http.text(request.path) })
        assert async.map(["/x"], fn(path) { get(again.address + path) }) == ["/x"]
    }
    test "the script" { assert test.run(["x"]).output == "x and 6\n" }
    print("{program.args()[0]} and {async.map([1, 2], double).sum()}")
    PEP]);
[$output, $errors, $status] = execute([PHP_BINARY, __DIR__ . '/../../bin/pep', 'test', "{$folder}/a.pep"]);
same('in tests', ["ok      at once\nFAILED  a mistake\nok      beside a server\nok      the script\n3 of 4 tests passed\n", true, 1], [$output, str_contains($errors, 'a.pep:8:7  Division by zero.'), $status]);

// Other programs, files and standard input.
same('other programs at the same time', ["true\nabc\n", '', 0], program(<<<'PEP'
    let from = time.milliseconds()
    let all = async.map(["a", "b", "c"], fn(text) { (program.run("sh", ["-c", "sleep 0.2; cat"], text) catch { _ -> program.Result { status: 1, output: "?", errors: "" } }).output })
    print(time.milliseconds() - from < 500)
    print(all.join(""))
    PEP));
same('lines that come in while pieces run', ["one two\n", '', 0], (static function (): array {
    global $directory;
    program("let a = async.start(fn() { time.sleep(0.05)\n\"two\" })\nlet line = program.line() ?? \"none\"\nprint(line + \" \" + async.wait(a))");
    return execute(['timeout', '10', "{$directory}/program"], "one\n");
})());
