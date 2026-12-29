<?php

declare(strict_types=1);

// async.attempt: work whose mistake is a value, and what is given back after one. In a server: tests/async.php, and with a
// database tests/mysql.php.

require __DIR__ . '/../support.php';

$start = <<<'PEP'
    struct User { name: string, tags: list<string> = [] }
    error Gone { name: string, seen: list<string> = [] }
    error Closed
    let zero = [0][0]
    fn turn() { time.sleep(0) }
    fn find(name: string): User fails Gone, Closed {
        if name.len == 1 { fail Gone { name: name + "?", seen: [name, "x" + name] } }
        if name.len == 2 { fail Closed }
        if name.len == 3 { return User { name: name.repeat(1 / (name.len - 3)) } }
        User { name: name + "!", tags: [name] }
    }

    PEP;

foreach ([
    'a value, a mistake and a failure' => [<<<'PEP'
        fn told(name: string): string {
            match async.attempt(fn() { find(name)? }) catch { Gone { seen } -> return seen.join("+"), Closed -> return "closed" } {
                Done { value } -> value.name + value.tags[0]
                Mistake { message, file, line, column } -> "{message} {file}:{line}:{column}"
            }
        }
        for name in ["Dave", "a", "bb", "ccc", "Dave"] { print(told(name)) }
        PEP, "Dave!Dave\na+xa\nclosed\nDivision by zero. test.pep:9:58\nDave!Dave\n"],
    'work that gives nothing gives true' => [<<<'PEP'
        fn say(name: string) fails Gone { if name == "" { fail Gone { name } }
        print(name) }
        match async.attempt(fn() { say("one")? })? { Done { value } -> print(value), Mistake -> {} }
        match async.attempt(fn() { if zero == 0 { print("two") } }) { Done -> print("done"), Mistake -> {} }
        let r1 = async.attempt(fn() { print(1 / zero) })
        let r2 = async.attempt(fn() { })
        let r3 = async.attempt(fn() { say("")? }) catch { _ -> { print("gone")
            async.Outcome.Done { value: true } } }
        match async.attempt(fn() { find("a") catch { Gone { seen } -> print(seen.len), Closed -> print("closed") } }) { Done { value } -> print(value), Mistake -> {} }
        match async.attempt(fn() { find("Dave") catch { _ -> print("no") } }) { Done { value } -> print(value), Mistake -> {} }
        PEP, null],
    'results of every type' => [<<<'PEP'
        enum Shape { Empty, Named { name: string, sides: list<int> } }
        let mark = "m" + "!"
        fn of<T>(outcome: async.Outcome<T>, other: T): T { match outcome { Done { value } -> value, Mistake -> other } }
        print(of(async.attempt(fn() { 7 }), 1) + of(async.attempt(fn() { 1 / zero }), 2))
        print(of(async.attempt(fn() { 2.5 }), 0.0))
        let some = async.attempt(fn(): string? { turn()
        mark })
        let nothing = async.attempt(fn(): string? { none })
        print(match some { Done { value } -> value ?? "none", Mistake -> "mistake" })
        print(match nothing { Done { value } -> value ?? "none", Mistake -> "mistake" })
        print(of(async.attempt(fn() { [[mark], [mark, mark]] }), [])[1].len)
        print(match of(async.attempt(fn() { Shape.Named { name: mark, sides: [1, 2] } }), Shape.Empty) { Named { name, sides } -> "{name}{sides[1]}", Empty -> "empty" })
        print(of(async.attempt(fn() { fn(x: string): string { x + mark } }), fn(x) { x })("f"))
        let mut kept = of(async.attempt(fn() { ["k": [mark]] }), [])
        kept["l"] = [mark, mark]
        print("{kept.len} {(kept["k"] ?? []).len}")
        let outcome = async.attempt(fn() { [mark] })
        let same = async.attempt(fn() { [mark] })
        print(outcome == same)
        let task = async.attempt(fn() { find(mark + mark)? })?
        print(match task { Done { value } -> value.name, _ -> "other" })
        PEP, null],
    'the work has copies, and the caller goes on with its own' => [<<<'PEP'
        let mut list = ["a" + "b"]
        let first = async.attempt(fn() { turn()
            let mut own = list
            own.push("mine")
            own[2 + zero] })
        list.push("c")
        list[0] = "z"
        let more = "over" + "write"
        match first { Mistake { message } -> print("{message} {list.join(",")} {more}"), Done { value } -> print(value) }
        PEP, "There is no place 2 in this list, whose `len` is 2. z,c overwrite\n"],
    'one in another, and in pieces' => [<<<'PEP'
        fn told(outcome: async.Outcome<string>): string { match outcome { Done { value } -> value, Mistake { message, line } -> "{message}{line}" } }
        print(told(async.attempt(fn() {
            let inner = async.attempt(fn() { turn()
                "{1 / zero}" })
            turn()
            told(inner) + "+" + told(async.attempt(fn() { "right" }))
        })))
        print(told(async.attempt(fn() {
            let r4 = async.attempt(fn() { "{1 / zero}" })
            "{[1][5]}"
        })))
        let all = async.map([1, 2, 3, 4], fn(n) { told(async.attempt(fn() { turn()
            if n % 2 == 0 { "{n / zero}" } else { "n{n}" } })) }, 3)
        print(all.join(" "))
        // The mistake of a piece is one of the work that started it: the first is what is told.
        print(told(async.attempt(fn() {
            let one = async.start(fn() { turn()
                "{[1][7]}" })
            async.start(fn() { time.sleep(0.01)
                "{1 / zero}" })
            async.wait(one)
        })))
        print(told(async.attempt(fn() {
            async.start(fn() { 1 / zero })
            "nobody waited"
        })))
        print(told(async.attempt(fn() { async.map([1, 2, 3], fn(n) { n / (n - 2) }).len.toString(2) })))
        let before = async.start(fn() { turn()
            "early" })
        print(told(async.attempt(fn() { async.wait(before) + "!" })))
        PEP, null],
    // The work goes on in the scratch memory of who calls: what is there stays, and what it gives may be that.
    'values of the caller, and of others that wait' => [<<<'PEP'
        fn tried(name: string, by: int): string {
            let before = [name + "<", "{by}"]
            let same = async.attempt(fn() { before })
            let part = async.attempt(fn() { turn()
                let long = name.repeat(100)
                turn()
                [before[0], long.slice(0, 3), "{long.len / by}"] })
            let first = async.attempt(fn() { let own = name + "-" + name
                turn()
                own })
            let after = [">" + name]
            before.join("") + (match same { Done { value } -> value.join(""), Mistake -> "never" }) +
                (match part { Done { value } -> value.join(" "), Mistake { message, line } -> message + "{line}" }) + after[0] +
                (match first { Done { value } -> value, Mistake -> "never" })
        }
        for line in async.map(["ab", "cd", "ef", "gh"], fn(name) { tried(name, if name == "cd" { zero } else { 2 }) + tried(name + "!", 1) }, 3) { print(line) }
        fn deep(n: int, zero: int): string {
            let own = "{n}"
            let below = async.attempt(fn() { if n == 0 { "{1 / zero}" } else { deep(n - 1, zero) } })
            own + (match below { Done { value } -> value, Mistake -> "x" }) + own
        }
        print(deep(5, zero))
        fn failing(n: int): string fails Gone {
            let own = "own" + "{n}"
            let got = async.attempt(fn() { let seen = [own, own + "?"]
                if n > 1 { fail Gone { name: seen[1], seen } }
                seen.len })?
            own + (match got { Done { value } -> "{value}", Mistake -> "" })
        }
        for n in 0..4 { print(failing(n) catch { Gone { name, seen } -> name + seen.join(",") }) }
        PEP, "ab<2ab<2ab< aba 100>abab-abab!<1ab!<1ab!< ab! 300>ab!ab!-ab!\ncd<0cd<0Division by zero.18>cdcd-cdcd!<1cd!<1cd!< cd! 300>cd!cd!-cd!\nef<2ef<2ef< efe 100>efef-efef!<1ef!<1ef!< ef! 300>ef!ef!-ef!\ngh<2gh<2gh< ghg 100>ghgh-ghgh!<1gh!<1gh!< gh! 300>gh!gh!-gh!\n543210x012345\nown02\nown12\nown2?own2,own2?\nown3?own3,own3?\n"],
    'large ones' => ["let all = async.attempt(fn() { \"x\".repeat(3000000) })\nmatch all { Done { value } -> print(value.len), Mistake -> {} }\nlet broken = async.attempt(fn() { let mut l = [\"a\".repeat(3000000)]\nl.push(l[0])\nl[2 + zero] })\nprint(match broken { Done -> \"done\", Mistake { line } -> \"{line}\" })", "3000000\n16\n"],
    // It leaves the function without a name, as it would one with a name.
    'a return in the work' => [<<<'PEP'
        fn of<T>(outcome: async.Outcome<T>, other: T): T { match outcome { Done { value } -> value, Mistake -> other } }
        let mark = "m" + "!"
        fn only(n: int): bool {
            match async.attempt(fn() {
                defer { print("left {n}") }
                if n == 0 { return }
                for i in 0..n { if i == 2 { return } }
                let part = ["m" + "!"].get(n) ?? return
                print(part)
            }) { Done { value } -> value, Mistake -> false }
        }
        print([0, 1, 5].all(only))
        print(of(async.attempt(fn() { if zero == 0 { return mark + "early" }
            "late" }), "?"))
        print(match async.attempt(fn() { if zero == 0 { return none }
            mark }) { Done { value } -> value ?? "none", Mistake -> "?" })
        print(of(async.attempt(fn() { if zero == 1 { return [mark] }
            [] }), ["?"]).len)
        print(of(async.attempt(fn() { while true { if zero == 0 { return 2.5 } } }), 0.0))
        print(of(async.attempt(fn() { let name = find("a") catch { Gone { name } -> return name, Closed -> return "closed" }
            name.tags.join("") }), "?"))
        print([1, 2, 3].map(fn(n) { if n == 2 { return mark }
            let inner = [n].map(fn(m) { if m == 1 { return "one" }
                "{m}" })
            inner.join("") }).join(" "))
        print(async.wait(async.start(fn() { if zero == 0 { return 7 }
            8 })) + async.map([1, 2], fn(n) { if n == 1 { return 10 }
            n }).sum())
        PEP, "left 0\nleft 1\nleft 5\ntrue\nm!early\nnone\n0\n2.5\na?\none m! 3\n19\n"],
] as $name => [$source, $expected]) {
    $expected ??= [
        'work that gives nothing gives true' => "one\ntrue\ntwo\ndone\ngone\n2\ntrue\ntrue\n",
        'results of every type' => "9\n2.5\nm!\nnone\n2\nm!2\nfm!\n2 1\ntrue\nm!m!!\n",
        'one in another, and in pieces' => "Division by zero.15+right\nThere is no place 5 in this list, whose `len` is 1.21\nn1 Division by zero.24 n3 Division by zero.24\nThere is no place 7 in this list, whose `len` is 1.29\nDivision by zero.35\nDivision by zero.38\nearly!\n",
    ][$name];
    modes($name, $start . $source, $expected);
}


// What is told, and where it goes.
$folder = files(['main.pep' => <<<'PEP'
    use "jobs"
    fn deep(n: int): int { deep(n + 1) + 1 }
    fn told<T>(outcome: async.Outcome<T>): string { match outcome { Done -> "done", Mistake { message, file, line } -> "{file.split("/").last() ?? ""}:{line} {message}" } }
    print("before")
    print(told(async.attempt(fn() { jobs.run(0) })))
    print(told(async.attempt(fn() { time.sleep(-1) })))
    print(told(async.attempt(fn() { "x".repeat(300000000) })))
    print(told(async.attempt(fn() { deep(1) })))
    print(told(async.attempt(fn() { if 1 == 1 { program.exit(3) } })))
    print(told(async.attempt(fn() { http.start(fn(request) { http.text("") }) })))
    print(told(async.attempt(fn() { http.serve("127.0.0.1:0", fn(request) { http.text("") }) catch { _ -> {} } })))
    print(told(async.attempt(fn() { json.write(["\"\n"]) + "{[1][9]}" })))
    print("after")
    PEP, 'jobs.pep' => "pub fn run(n: int): int {\n    10 / n\n}\n"]);
[$output, $errors, $status] = execute([PHP_BINARY, __DIR__ . '/../../bin/pep', 'run', "{$folder}/main.pep"]);
$told = [
    'jobs.pep:2 Division by zero.',
    'main.pep:6 time.sleep takes 0 to 86400 seconds, which is a day. This was -1.0.',
    'main.pep:0 There is not enough memory.',
    'main.pep:2 Too many calls inside each other.',
    'main.pep:9 `program.exit` inside a piece of work would end the others in the middle. Give back what is wrong, and call it in the script.',
    'main.pep:10 A request cannot start a server. Start it in the script or in the test.',
    'main.pep:11 A piece of work cannot be a server. Call `http.serve` in the script.',
    'main.pep:12 There is no place 9 in this list, whose `len` is 1.',
];
same('what a mistake says, and not on standard error', [implode("\n", ['before', ...$told, 'after']) . "\n", '', 0], [$output, $errors, $status]);

// A mistake of the caller stays one of the caller.
foreach ([
    'after an attempt' => ["let zero = [0][0]\nlet r5 = async.attempt(fn() { 1 / zero })\nprint(\"on\")\nprint(1 / zero)", ["on\n", "test.pep:4:9  Division by zero.\n", 1]],
    'of each kind, after an attempt' => ["let zero = [0][0]\nlet r6 = async.attempt(fn() { [1][3 + zero] })\nprint([1][4 + zero])", ['', "test.pep:3:10  There is no place 4 in this list, whose `len` is 1.\n", 1]],
    'in the library, after an attempt' => ["let r7 = async.attempt(fn() { time.sleep(-1) })\ntime.sleep(-2)", ['', "test.pep:2:1  time.sleep takes 0 to 86400 seconds, which is a day. This was -2.0.\n", 1]],
    'what a program that wants a log writes' => ["let outcome = async.attempt(fn() { 1 / [0][0] })\nmatch outcome { Done -> {}, Mistake { message, file, line, column } -> program.warn(\"{file}:{line}:{column}  {message}\") }", ['', "test.pep:1:38  Division by zero.\n", 0]],
    'in a piece beside it' => ["let zero = [0][0]\nasync.start(fn() { time.sleep(0)\n1 / zero })\nlet r8 = async.attempt(fn() { time.sleep(0.02)\n5 })\nprint(\"never\")", ['', "test.pep:3:3  Division by zero.\n", 1]],
    'passed on' => ["let zero = [0][0]\nfn some(zero: int): int { let one = async.attempt(fn() { 1 / zero })\nmatch one { Done { value } -> value, Mistake -> async.passOn(one) } }\nprint(some(1))\nprint(some(zero))\nprint(\"never\")", ["1\n", "test.pep:2:60  Division by zero.\n", 1]],
    'passed on, as it was' => ["let zero = [0][0]\nlet one = async.attempt(fn() { [1][3 + zero] })\nlet two = async.attempt(fn(): int { let three = async.attempt(fn(): int { async.passOn(one) })\nif three == one { print(\"the same\") }\nasync.passOn(three) })\nprint(two == one)\nprint(told(async.attempt(fn() { \"x\".repeat(300000000) })) == told(async.attempt(fn(): string { async.passOn(async.attempt(fn() { \"x\".repeat(300000000) })) })))\nfn told(one: async.Outcome<string>): string { match one { Done -> \"\", Mistake { message, file } -> file + message } }", ["the same\ntrue\ntrue\n", '', 0]],
    'passed on when there is none' => ["let one = async.attempt(fn() { 1 })\nasync.passOn(one)", ['', "test.pep:2:1  `async.passOn` is for a `Mistake`, and this is `Done`. Call it in the arm of the `match` for that.\n", 1]],
    'a failure at the top' => ["let r9 = async.attempt(fn() { file.read(\"/there/is/none\")? })?\nprint(\"never\")", ['', "test.pep:1:62  file.Problem { path: /there/is/none, problem: there is no such file }\n", 1]],
] as $name => [$source, $expected]) {
    same($name, $expected, program($source));
}

// What the work held. A file of a gigabyte is too much for the memory of a piece, and none of it is on the disk or read.
$folder = files(['lines' => "one\ntwo\n", 'large' => '']);
ftruncate(fopen("{$folder}/large", 'r+'), 1 << 30);
[$output, $errors, $status] = program(str_replace('FOLDER', $folder, <<<'PEP'
    let zero = [0][0]
    fn files(): int { (file.list("/proc/self/fd") catch { _ -> program.exit(1) }).len }
    fn open(): file.Reader { file.open("FOLDER/lines") catch { _ -> program.exit(1) } }
    fn next(outcome: async.Outcome<file.Reader>): string { match outcome { Done { value } -> file.line(value) ?? "closed", Mistake -> "mistake" } }
    let r10 = async.attempt(fn() { 1 / zero })
    let own = open()
    let before = files()
    // Closed after a mistake, wherever in it they were opened.
    for i in 0..50 {
        let r11 = async.attempt(fn() {
            let one = open()
            file.lock("FOLDER/a") catch { _ -> {} }
            async.wait(async.start(fn() { open() }))
            let r12 = async.attempt(fn() { open() })
            let r13 = async.attempt(fn() { file.lock("FOLDER/b") catch { _ -> {} } })
            let r14 = async.attempt(fn() { open()
                1 / zero })
            file.lock("FOLDER/c") catch { _ -> {} }
            file.close(one)
            1 / zero
        })
        let r15 = async.attempt(fn() { (http.file("FOLDER/large") catch { _ -> program.exit(1) }).body.len })
        let r16 = async.attempt(fn() { (http.file("FOLDER/none") catch { _ -> program.exit(1) }).body.len })
    }
    print(files() - before)
    print(file.line(own) ?? "closed")
    // Open for whoever goes on when there was none.
    let reader = async.attempt(fn() { open() })
    print(next(reader) + next(reader) + next(reader))
    let r17 = async.attempt(fn() { file.lock("FOLDER/a") catch { _ -> {} } })
    let other = program.run("flock", ["-n", "FOLDER/a.lock", "true"]) catch { _ -> program.exit(1) }
    file.unlock("FOLDER/a")
    let free = program.run("flock", ["-n", "FOLDER/a.lock", "true"]) catch { _ -> program.exit(1) }
    print("{other.status} {free.status} {files() - before}")
    // A `defer` does not run after a mistake, and does on every other way.
    let r18 = async.attempt(fn() { defer { print("cleaned") }
        1 / (zero + 1) })
    let r19 = async.attempt(fn() { defer { print("not this one") }
        1 / zero })
    // Pieces are waited for.
    let r20 = async.attempt(fn() { async.start(fn() { time.sleep(0.02)
        print("piece")
        true })
        1 / zero })
    print("end")
    PEP));
same('what it held is given back', ["0\none\nonetwoclosed\n1 0 0\ncleaned\npiece\nend\n", 0], [$output === '' ? $errors : $output, $status]);

// In a handler: the request goes on, and only a mistake of its own is one of the server. And in a test.
$folder = files(['a.pep' => <<<'PEP'
    fn told(outcome: async.Outcome<int>): string { match outcome { Done { value } -> "{value}", Mistake { message, line } -> "{message}{line}" } }
    fn wrong(status: int, reason: string): http.Response {
        let mistake = http.mistake() ?? return http.text("none")
        http.text("{status} {mistake.message}{mistake.line}")
    }
    fn answer(request: http.Request): string {
        let zero = [0][0]
        let one = async.attempt(fn() { time.sleep(0.01)
            http.asked().path.len / zero })
        if request.path == "/own" { return "{[1, 2][7]}" }
        if request.path == "/piece" { async.start(fn() { time.sleep(0.01)
            [1, 2][8] }) }
        told(one) + told(async.attempt(fn() { http.asked().path.len }))
    }
    fn get(url: string): string { (http.get(url) catch { _ -> return "failed" }).body }
    test "in a handler" {
        let server = http.start(fn(request) { http.text(answer(request)) }, http.Settings { problem: wrong })
        let all = async.map(["/a", "/own", "/piece", "/bcd"], fn(path) { get(server.address + path) })
        assert all == ["Division by zero.92", "500 There is no place 7 in this list, whose `len` is 2.10", "500 There is no place 8 in this list, whose `len` is 2.12", "Division by zero.94"]
    }
    test "in a test" {
        let zero = [0][0]
        assert told(async.attempt(fn() { 1 / zero })) == "Division by zero.23"
        assert told(async.attempt(fn() { 1 })) == "1"
    }
    PEP]);
[$output, $errors, $status] = execute([PHP_BINARY, __DIR__ . '/../../bin/pep', 'test', "{$folder}/a.pep"]);
same('in handlers and tests', ["ok      in a handler\nok      in a test\n2 of 2 tests passed\n", 0], [$output . ($status === 0 ? '' : $errors), $status]);
