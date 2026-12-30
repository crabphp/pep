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
        let mut kept = async.wait(l)
        kept.push("mine")
        let mut user = async.wait(u)
        user.name += "changed"
        user.tags.push("more")
        print("{async.wait(i)} {async.wait(x)} {async.wait(b)} {async.wait(t)} {async.wait(fixed)} {kept.join("+")} {async.wait(l).join("+")} {async.wait(ll)[1][0]} {async.wait(ll)[0].len}")
        print("{async.wait(none1) ?? "none"} {async.wait(some) ?? "none"} {async.wait(number) ?? 0} {user.name}{user.tags.len} {async.wait(u).name}{async.wait(u).tags[0]}{async.wait(u).score}")
        let shape = match async.wait(e) { Named { name, sides } -> "{name}{sides.sum()}", Empty -> "empty" }
        let empty = match async.wait(e0) { Named { name } -> name, Empty -> "empty" }
        print("{shape} {empty} {async.wait(s)} {(async.wait(m)[mark] ?? [])[0]} {async.wait(m).len} {async.wait(f)("y")} {async.wait(g)("z")} {async.wait(users)[1].tags.len}")
        PEP, "7 2.5 true m!t fixed m!+x+mine m!+x 3 2\nnone m! 4 m!changed2 m!am!1.5\nm!9 empty Large vm! 2 ym! z! 2\n"],
    'a piece has copies of what it uses' => [<<<'PEP'
        let mut text = "a" + "b"
        let mut list = [text]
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
        let mut all: list<Later<list<string>>> = []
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
        let mut mine = async.map(words, fn(word) { [word, word + by] }, 3)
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
    'a defer in a piece' => ["let done = async.start(fn() { defer { print(\"closed\") }\n let mut text = \"a\"\n defer { text += \"b\"\n print(text) }\n turn()\n text + \"!\" })\nprint(async.wait(done))", "ab\nclosed\na!\n"],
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
    'a piece that fails' => [<<<'PEP'
        error Gone { name: string, seen: list<string> = [] }
        error Closed
        error Late { days: int }
        fn find(name: string): User fails Gone, Closed {
            turn()
            if name.len == 1 { fail Gone { name: name + "?", seen: [name, "x" + name] } }
            if name.len == 2 { fail Closed }
            User { name: name + "!" }
        }
        fn tell(task: async.Task<User, Gone | Closed>): string {
            (async.wait(task) catch { Gone { name, seen } -> User { name: name + seen.join("+") }, Closed -> User { name: "closed" } }).name
        }
        let all = ["a", "bb", "ccc"].map(fn(name) { async.start(fn() { find(name)? }) })
        print(all.map(tell).join(" "))
        print(all.reversed().map(tell).join(" "))
        let sure: async.Task<User> = async.start(fn() { find("a") catch { _ -> User { name: "none" } } })
        print(async.wait(sure).name + async.wait(all[2])?.name)
        // At once, before anybody waits, and with a mark of the piece itself.
        let quick = async.start(fn() { if all.len == 3 { fail Late { days: all.len } }
        "no" })
        print("{async.wait(quick) catch { Late { days } -> "late {days}" }}")
        // Through a piece that waits for another one.
        let outer = async.start(fn() {
            let inner = async.start(fn() { find("z")? })
            turn()
            async.wait(inner)?.name + "."
        })
        print(async.wait(outer) catch { Gone { name, seen } -> name + seen.join("-"), Closed -> "closed" })
        fn started(name: string): async.Task<User, Gone | Closed> { async.start(fn() { find(name)? }) }
        fn first(names: list<string>): string fails Gone, Closed {
            let tasks = names.map(started)
            let mut out = ""
            for task in tasks { out += async.wait(task)?.name }
            out
        }
        print(first(["ddd", "eee"])?)
        print(first(["ddd", "e", "ff"]) catch { Gone { seen } -> seen.join(","), Closed -> "closed" })
        // What a later piece writes there does not change it.
        let one = async.start(fn() { find("q")? })
        let before = async.wait(one) catch { Gone { seen } -> User { name: "f", tags: seen }, Closed -> User { name: "g" } }
        for i in 0..20 { async.wait(async.start(fn() { find("name{i}")? })) catch { _ -> continue } }
        print(before.tags.join(",") + tell(one))
        PEP, "a?a+xa closed ccc!\nccc! closed a?a+xa\nnoneccc!\nlate 3\nz?z-xz\nddd!eee!\ne,xe\nq,xqq?q+xq\n"],
    'a map in which some fail' => [<<<'PEP'
        error Gone { name: string, seen: list<string> = [] }
        error Closed
        fn work(n: int): list<string> fails Gone, Closed {
            time.sleep(if n % 2 == 0 { 0.01 } else { 0 })
            if n == 4 { fail Gone { name: "four" + "!", seen: ["s{n}"] } }
            if n == 7 { fail Closed }
            print("did {n}")
            ["n{n}", "x"]
        }
        fn shown(all: list<int>, limit: int): string {
            let done = async.map(all, work, limit) catch { Gone { name, seen } -> [[name], seen], Closed -> [["closed"]] }
            done.map(fn(one) { one.join("+") }).join(" ")
        }
        print(shown([1, 2, 3], 2))
        print(shown([1, 4, 7, 6, 5], 3))
        print(shown([7, 4, 1], 1))
        print(shown([], 1))
        let again = async.map([[1, 2], [3, 4], [7]], fn(row) { async.map(row, fn(n) { work(n)?.len }, 1)?.sum() }, 1) catch { Gone { name } -> [name.len], Closed -> [] }
        print(again.sum())
        print(async.map(["a"], fn(name): string? fails Closed { if name == "b" { fail Closed }
        none })?[0] ?? "none")
        PEP, "did 1\ndid 3\ndid 2\nn1+x n2+x n3+x\ndid 1\nfour! s4\nclosed\n\ndid 1\ndid 2\ndid 3\n5\nnone\n"],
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
    let mut numbers: list<int> = []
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
        let mut numbers: list<int> = []
        for i in 0..200 { numbers.push(i + n) }
        async.map(numbers, fn(i) { if i % 3 == 0 { time.sleep(0) }
        "text {i}".repeat(50).len }, 50).sum()
    }
    // Counted here and not by another program: one that looks from outside may see the ends of its own pipes, which close a moment later.
    fn files(): int { (file.list("/proc/self/fd") catch { _ -> program.exit(1) }).len }
    async.wait(async.start(fn() { round(0) }))
    let open = files()
    let before = status("VmRSS:")
    let mut sum = 0
    for n in 0..100 { sum += round(n) }
    let more = status("VmRSS:") - before
    print("{sum > 0} {more < 1000} {files() - open}")
    let mut last = 0
    for n in 0..5000 { last = async.wait(async.start(fn() { n })) }
    print(last)
    error Gone { text: string }
    let bytes = status("VmRSS:")
    let mut failed = 0
    for n in 0..2000 {
        let all = async.map([1, 2, 3, 4], fn(i) { if i == 3 { fail Gone { text: "gone {n}".repeat(100) } }
        "text {n}".repeat(100) }, 2) catch { Gone { text } -> [text.slice(0, 1)] }
        failed += all.len
    }
    print("{failed} {status("VmRSS:") - bytes < 1000}")
    PEP);
same('20,000 pieces leave nothing behind', ["true true 0\n4999\n2000 true\n", '', 0], [$output, $errors, $status]);

// Failures that somebody waited for, or that came after another one was heard, are none.
modes('failures and who hears of them', <<<'PEP'
    error Gone { name: string, seen: list<string> = [] }
    error Closed
    fn go(n: int): string fails Gone, Closed {
        time.sleep(if n % 2 == 0 { 0 } else { 0.002 })
        if n == 1 { fail Gone { name: "g" + "{n}", seen: ["a" + "b"] } }
        if n == 2 { fail Closed }
        "went {n}"
    }
    fn both(first: int, second: int): string {
        let a = async.start(fn() { go(first)? })
        let b = async.start(fn() { go(second)? })
        joined(a, b) catch { Gone { name } -> name, Closed -> "closed" }
    }
    fn joined(a: async.Task<string, Gone | Closed>, b: async.Task<string, Gone | Closed>): string fails Gone, Closed { async.wait(a)? + " " + async.wait(b)? }
    fn told(outcome: async.Outcome<string>): string { match outcome { Done { value } -> value, Mistake { message, line } -> "{line} {message}" } }
    print("{both(3, 4)}, {both(1, 2)}, {both(2, 1)}, {both(3, 1)}")
    // The first of those that nobody heard of is told.
    print(told(async.attempt(fn() {
        let fine = async.start(fn() { go(3)? })
        let a = async.start(fn() { go(1)? })
        let b = async.start(fn() { go(2)? })
        "never"
    })))
    // One that is started after another failure was heard counts again.
    print(told(async.attempt(fn() {
        let a = async.start(fn() { go(1)? })
        let heard = async.wait(a) catch { _ -> "heard" }
        let b = async.start(fn() { go(2)? })
        heard
    })))
    print(told(async.attempt(fn() {
        let a = async.start(fn() { go(1)? })
        async.map([4, 2], fn(n) { go(n)? }) catch { _ -> return "left" }
        async.wait(a) catch { _ -> "no" }
    })))
    // A piece that waits for one is somebody. What it fails with itself is another matter.
    print(told(async.attempt(fn() {
        let a = async.start(fn() { go(1)? })
        let b = async.start(fn() { async.wait(a) catch { _ -> "b heard" } })
        async.wait(b)
    })))
    print(told(async.attempt(fn() {
        let a = async.start(fn() { go(1)? })
        let b = async.start(fn() { async.wait(a)? })
        "never"
    })))
    let mut all: list<string> = []
    for i in 0..50 {
        all.push(both(i % 5, i % 3))
    }
    print(all.join("").len)
    PEP, <<<'TEXT'
    went 3 went 4, g1, closed, g1
    20 This work has failed, and nobody has waited for it: Gone { name: g1, seen: ... }. Take its result with `async.wait`, and a `?` or a `catch`.
    28 This work has failed, and nobody has waited for it: Closed. Take its result with `async.wait`, and a `?` or a `catch`.
    left
    b heard
    44 This work has failed, and nobody has waited for it: Gone { name: g1, seen: ... }. Take its result with `async.wait`, and a `?` or a `catch`.
    297

    TEXT);

// Mistakes.
foreach ([
    'a division by zero' => ["let zero = [0][0]\nlet a = async.start(fn() { time.sleep(0.01)\n1 / zero })\nprint(\"before\")\nprint(async.wait(a))\nprint(\"after\")", ["before\n", "test.pep:3:3  Division by zero.\n", 1]],
    'one that nobody waited for' => ["let zero = [0][0]\nasync.start(fn() { time.sleep(0.01)\n1 / zero })\nprint(\"end\")", ["end\n", "test.pep:3:3  Division by zero.\n", 1]],
    'a failure that nobody waited for' => ["error Gone { name: string, n: int }\nfn go(n: int): int fails Gone { fail Gone { name: \"a\" + \"b\", n } }\nlet a = async.start(fn() { go(1)? })\nlet b = async.start(fn() { time.sleep(0.01)\ngo(2)? })\nprint(\"end\")", ["end\n", "test.pep:3:9  This work has failed, and nobody has waited for it: Gone { name: ab, n: 1 }. Take its result with `async.wait`, and a `?` or a `catch`.\n", 1]],
    'in a piece, which is a mistake of that' => ["error Gone\nfn go(): int fails Gone { fail Gone }\nprint(async.wait(async.start(fn() { let a = async.start(fn() { go()? })\n5 })))", ['', "test.pep:3:45  This work has failed, and nobody has waited for it: Gone. Take its result with `async.wait`, and a `?` or a `catch`.\n", 1]],
    'before the script is a server' => ["let a = async.start(fn() { time.sleep(0.01)\nfile.read(\"/there/is/none\")? })\nhttp.serve(\"127.0.0.1:0\", fn(request) { http.text(\"\") })?", ['', "test.pep:1:9  This work has failed, and nobody has waited for it: file.Problem { path: /there/is/none, problem: there is no such file }. Take its result with `async.wait`, and a `?` or a `catch`.\n", 1]],
    'the end of the program does not look' => ["error Gone\nfn go(): int fails Gone { fail Gone }\nlet a = async.start(fn() { go()? })\nprogram.exit(0)", ['', '', 0]],
    'a mistake of its own comes first' => ["error Gone\nfn go(): int fails Gone { fail Gone }\nlet zero = [0][0]\nprint(async.wait(async.start(fn() { let a = async.start(fn() { go()? })\n5 / zero })))", ['', "test.pep:5:3  Division by zero.\n", 1]],
    'in a piece of a piece' => ["let zero = [0][0]\nlet a = async.start(fn() { async.start(fn() { 1 / zero })\ntime.sleep(0.01)\n5 })\nprint(async.wait(a))", ['', "test.pep:2:49  Division by zero.\n", 1]],
    'in a map no other one starts' => ["let zero = [0][0]\nprint(async.map([1, 2, 3, 4, 5, 6], fn(n) { print(n)\ntime.sleep(if n == 2 { 0.02 } else { 0.3 })\nif n == 2 { 1 / zero } else { n } }, 2).sum())", ["1\n2\n", "test.pep:4:15  Division by zero.\n", 1]],
    'a failure at the top' => ["let a = async.start(fn() { file.read(\"/there/is/none\")? })\nprint(\"before\")\nprint(async.wait(a)?)", ["before\n", "test.pep:3:20  file.Problem { path: /there/is/none, problem: there is no such file }\n", 1]],
    'a mistake counts more than a failure' => ["let zero = [0][0]\nprint((async.map([1, 2], fn(n) { if n == 1 { time.sleep(0)\nfile.read(\"/there/is/none\")? }\n1 / zero }) catch { _ -> [5] }).len)", ['', "test.pep:4:3  Division by zero.\n", 1]],
    'the script makes one while pieces run' => ["let zero = [0][0]\nasync.start(fn() { time.sleep(5)\nprint(\"never\")\n1 })\nprint(1 / zero)", ['', "test.pep:5:9  Division by zero.\n", 1]],
    'calls without end' => ["fn deep(n: int): int { deep(n + 1) + 1 }\nlet a = async.start(fn() { deep(1) })\nprint(async.wait(a))", ['', null, 1]],
    'too many at once' => ["for i in 0..1001 { async.start(fn() { time.sleep(1)\ni }) }", ['', "test.pep:1:20  Too many pieces of work at once: a request or a script can have 1000, and all requests of a worker together 3000. `async.map(items, work, 10)` starts the next one when one is over.\n", 1]],
    'a limit of nothing' => ["print(async.map([1], fn(n) { n }, 0).len)", ['', "test.pep:1:7  The limit of `async.map` can be 1 to 1000 pieces at once. This one is 0.\n", 1]],
    // async.wait once came back when the function of a piece had ended, while its own pieces still ran: one of those could be waited for and be gone meanwhile.
    'a piece is over when its pieces are' => ["let outer = async.start(fn() { let _ = async.start(fn() { time.sleep(0.1)\nprint(\"inside\")\n1 })\n\"outer\" })\nprint(async.wait(outer))", ["inside\nouter\n", '', 0]],
    'a piece of a piece that still runs' => ["let outer = async.start(fn() { async.start(fn() { time.sleep(0.1)\n\"in\" + \"side\" }) })\nprint(async.wait(async.wait(outer)))", ['', "test.pep:3:7  This piece of work was started by one that is over, and its result went with that. Wait for it there, and give back what it gives.\n", 1]],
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
    test "a failure that nobody hears of" {
        let a = async.start(fn() { file.read("/there/is/none")? })
        assert true
    }
    test "an answer to HEAD says how long the body would be" {
        let server = http.start(fn(request) { http.text("abc") })
        let head = http.send(http.Call { method: "HEAD", url: server.address })?
        assert http.headerOf(head, "Content-Length") == "3"
        assert head.body == ""
        let whole = http.send(http.Call { url: server.address })?
        assert http.headerOf(whole, "Content-Length") == none
        assert http.passOn(head.headers).filter(fn(h) { h.name == "Content-Length" }).len == 0
    }
    test "one that is waited for when there is a server" {
        let a = async.start(fn() { file.read("/there/is/none")? })
        let server = http.start(fn(request) { http.text("up") })
        assert get(server.address) == "up"
        assert async.wait(a) fails file.Problem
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
same('in tests', ["ok      at once\nFAILED  a mistake\nFAILED  a failure that nobody hears of\nok      an answer to HEAD says how long the body would be\nok      one that is waited for when there is a server\nok      beside a server\nok      the script\n5 of 7 tests passed\n", true, true, 1], [$output, str_contains($errors, 'a.pep:8:7  Division by zero.'), str_contains($errors, 'a.pep:12:13  This work has failed, and nobody has waited for it: file.Problem { path: /there/is/none'), $status]);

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
