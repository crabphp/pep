<?php

declare(strict_types=1);

// The memory that workers share: in one process first, and then in many that change the same things and are killed.
// tests/shared.php does the same with a server.

require __DIR__ . '/../support.php';

modes('shared: numbers and texts', <<<'PEP'
    print("{shared.count("a")} {shared.add("a", 1, 60)} {shared.add("a", 5, 60)} {shared.add("a", -10, 60)} {shared.count("a")} {shared.count("b")}")
    print(shared.text("a") ?? "none")
    print(shared.put("a", "one", 60) && shared.put("a", "two", 60) && shared.put("", "", 60))
    print("{shared.text("a") ?? "none"} {shared.text("") ?? "none"}. {shared.count("a")}")
    shared.forget("a")
    print("{shared.text("a") ?? "none"} {shared.count("a")} {shared.add("a", 0, 60)} {shared.add("a", 2, 60)}")
    print(shared.add("large", int.max, 60) == int.max && shared.add("large", int.min, 60) == -1)
    print(shared.add("long", 1, int.max) + shared.count("long"))
    // What was read is a copy.
    shared.put("a", "before", 60)
    let kept = shared.text("a") ?? "none"
    shared.put("a", "after!", 60)
    print("{kept} {shared.text("a") ?? "none"}")
    PEP, "0 1 6 -4 -4 0\nnone\ntrue\ntwo . -4\nnone 0 0 2\ntrue\n2\nbefore after!\n");

modes('shared: a lifetime', <<<'PEP'
    fn wait(milliseconds: int) { 
        let end = time.milliseconds() + milliseconds
        while time.milliseconds() < end {}
    }
    shared.add("short", 1, 1)
    shared.add("long", 1, 60)
    shared.put("short", "a", 1)
    shared.put("long", "b", 60)
    wait(500)
    // It counts from the first add, and from the last put.
    print("{shared.add("short", 1, 60)} {shared.text("short") ?? "none"}")
    shared.put("short", "c", 1)
    wait(600)
    print("{shared.count("short")} {shared.text("short") ?? "none"} {shared.count("long")} {shared.text("long") ?? "none"}")
    print(shared.add("short", 1, 60))
    wait(500)
    print("{shared.count("short")} {shared.text("short") ?? "none"}")
    PEP, "2 a\n0 c 1 b\n1\n1 none\n");

modes('shared: how long a number is kept', <<<'PEP'
    fn wait(milliseconds: int) {
        let end = time.milliseconds() + milliseconds
        while time.milliseconds() < end {}
    }
    shared.put("a", "a text has none", 60)
    print("{shared.left("a")} {shared.left("")}")
    shared.add("a", 0, 2)
    shared.add("b", 1, 60)
    shared.add("c", 1, int.max)
    print("{shared.left("a")} {shared.left("b")} {shared.left("c")}")
    wait(1200)
    // Rounded up, and as the first add said.
    shared.add("a", 5, 60)
    print("{shared.left("a")} {shared.left("b")}")
    wait(1000)
    print("{shared.left("a")} {shared.count("a")}")
    shared.forget("b")
    print(shared.left("b"))
    PEP, "0 0\n2 60 3153600000\n1 59\n0 0\n0\n");

// Every length of keys and texts, with any bytes, and what a mistake says.
modes('shared: any bytes', <<<'PEP'
    fn some(length: int, by: int): string {
        let mut all: list<int> = []
        for i in 0..length { all.push((i * by + length) % 256) }
        all.fromBytes()
    }
    let mut wrong = 0
    for length in 0..150 {
        if !shared.put(some(length, 7), some(length * 3, 5), 60) { wrong += 1 }
        if shared.add(some(length, 7), length, 60) != length { wrong += 1 }
    }
    for length in 0..150 {
        if shared.text(some(length, 7)) != some(length * 3, 5) { wrong += 1 }
        if shared.count(some(length, 7)) != length { wrong += 1 }
        if length > 1 && shared.text(some(length, 9)) != none { wrong += 1 }
    }
    let key = some(50000, 3)
    if !shared.put(key, some(100001, 3), 60) || shared.text(key) != some(100001, 3) || shared.text(key + "a") != none { wrong += 1 }
    if shared.add(key, 1, 60) != 1 || shared.add(key + "a", 1, 60) != 1 { wrong += 1 }
    print("wrong: {wrong}")
    PEP, "wrong: 0\n");
foreach ([
    'shared.add("a", 1, 0)' => 'What is shared is kept for 1 second or more. This is 0. `shared.forget(key)` takes it away.',
    'shared.put("a", "b", -5)' => 'What is shared is kept for 1 second or more. This is -5. `shared.forget(key)` takes it away.',
    "shared.add(\"a\", int.max, 9)\nshared.add(\"a\", 1, 9)" => 'A shared number does not fit in an int any more.',
    "shared.add(\"a\", int.min, 9)\nshared.add(\"a\", -1, 9)" => 'A shared number does not fit in an int any more.',
    'shared.reserve(1000)' => 'shared.reserve takes 1048576 bytes, which is 1 MB, to 68719476736, which is 64 GB. This is 1000.',
    "shared.add(\"a\", 1, 9)\nshared.reserve(1048576)" => 'shared.reserve comes before anything else of `shared`, as it starts with nothing in it.',
    // After `http.start` its workers have the old one.
    "let server = http.start(fn(request) { http.text(\"\") })\nshared.reserve(1048576)" => 'shared.reserve comes before anything else of `shared`, as it starts with nothing in it.',
] as $source => $message) {
    $line = substr_count($source, "\n") + 1;
    same("shared: {$source}", ['', "test.pep:{$line}:1  {$message}\n", 1], program($source));
}

modes('shared: waiting for a change', <<<'PEP'
    fn took(from: int, least: int, most: int): string {
        let now = time.milliseconds() - from
        if now >= least && now < most { "in time" } else { "after {now}" }
    }
    // A script that has no loop yet. Nobody else is there, so only what it sees at once or the time ends it.
    let mut from = time.milliseconds()
    print("{shared.wait("a", 1, 60)} {shared.wait("a", 0, 0)} {took(from, 0, 500)}")
    print("{shared.wait("a", 0, 1)} {took(from, 1000, 1800)}")
    shared.add("short", 3, 1)
    from = time.milliseconds()
    print("forgotten {shared.wait("short", 3, 60)} {took(from, 900, 2500)}")

    // Pieces, of which one changes what others wait for. Another key of these changes too.
    let waiting = (0..50).map(fn(i) { async.start(fn() { shared.wait("key {i % 5}", 0, 60) }) })
    from = time.milliseconds()
    async.start(fn() {
        for i in 0..5 {
            time.sleep(0.02)
            shared.add("key {i}", i + 1, 60)
            shared.add("other {i}", 1, 60)
        }
        true
    })
    print("{waiting.map(fn(one) { "{async.wait(one)}" }).slice(0, 7).join(" ")} {took(from, 100, 1500)}")
    print("the time of a piece {async.wait(async.start(fn() { shared.wait("b", 0, 1) }))}")

    // All workers of a server and this process, each way.
    fn handle(request: http.Request): http.Response {
        let seen = request.query.toInt() ?? 0
        match request.path {
            "/wait" -> http.text("{shared.wait("n", seen, 60)}")
            "/forget" -> {
                shared.forget("n")
                http.text("")
            }
            _ -> http.text("{shared.add("n", 1, 60)}")
        }
    }
    let server = http.start(handle, http.Settings {}, 3)
    for round in 0..3 {
        let all = (0..12).map(fn(_) { async.start(fn() { (http.get(server.address + "/wait?{round}") catch { _ -> http.text("wrong") }).body }) })
        time.sleep(0.1)
        from = time.milliseconds()
        if round == 1 { shared.add("n", 1, 60) } else { http.get(server.address + "/add")? }
        print("{all.map(fn(one) { async.wait(one) }).join("")} {took(from, 0, 1500)}")
    }
    from = time.milliseconds()
    async.start(fn() {
        time.sleep(0.05)
        (http.get(server.address + "/forget") catch { _ -> http.text("") }).status
    })
    print("{shared.wait("n", 3, 60)} {took(from, 50, 1500)}")
    PEP, "0 0 in time\n0 in time\nforgotten 0 in time\n1 2 3 4 5 1 2 in time\nthe time of a piece 0\n111111111111 in time\n222222222222 in time\n333333333333 in time\n0 in time\n");
[$output, $errors, $status] = program('shared.wait("a", 0, -1)');
same('shared: a wait that ends before it begins', [1, "test.pep:1:1  shared.wait takes 0 to 86400 seconds, which is a day. This was -1.\n"], [$status, $errors]);

// Each test starts with nothing in it.
[$output, , $status] = execute([(string) realpath(__DIR__ . '/../../bin/pep'), 'test', files(['a.pep' => "test \"a\" { assert shared.add(\"n\", 1, 9) == 1 }\ntest \"b\" { assert shared.add(\"n\", 1, 9) == 1 && shared.text(\"n\") == none }\n"]) . '/a.pep']);
same('shared: in tests', ["ok      a\nok      b\n2 of 2 tests passed\n", 0], [$output, $status]);

// More than there is room for. What was put last is always there, what is there is what was put, and the number that is
// kept for longest outlives any others.
foreach ([1048576, 1500001, 2097152] as $size) {
    $seed = mt_rand(1, 1_000_000);
    same("shared: a full region of {$size} bytes (seed {$seed})", ["wrong: 0, too large: true, kept: true, gone: true\n", '', 0], program(<<<PEP
        shared.reserve({$size})
        let mut random = {$seed}
        fn next(random: int): int { (random * 1103515245 + 12345) % 2147483648 }
        fn made(key: int, version: int): string { "{key} {version};" }
        let mut versions: map<int, int> = []
        let mut lengths: map<int, int> = []
        let mut wrong = 0
        let mut tooLarge = 0
        let mut kept = 0
        let mut gone = 0
        shared.add("year", 7, 31536000)
        for i in 0..30000 {
            random = next(random)
            let key = random / 65536 % 3000
            random = next(random)
            let most = if random / 65536 % 200 == 0 { 20000 } else { 60 }
            random = next(random)
            let times = random / 65536 % most
            let version = made(key, i)
            let fits = shared.put("{key}", version.repeat(times), 60)
            if fits {
                versions[key] = i
                lengths[key] = times
            } else {
                versions[key] = -1
                lengths[key] = 0
                tooLarge += 1
                if (version.len * times) < {$size} / 13 { wrong += 1 }
            }
            let now = shared.text("{key}")
            if fits && now != version.repeat(times) { wrong += 1 }
            if !fits && now != none { wrong += 1 }
            random = next(random)
            let other = random / 65536 % 3000
            if let text = shared.text("{other}") {
                kept += 1
                if text != made(other, versions[other] ?? -1).repeat(lengths[other] ?? 0) { wrong += 1 }
            } else { gone += 1 }
            if shared.add("n{i}", i, 60) != i || shared.count("n{i}") != i || shared.count("year") != 7 { wrong += 1 }
        }
        print("wrong: {wrong}, too large: {tooLarge > 0}, kept: {kept > 1000}, gone: {gone > 1000}")
        PEP));
}

// What follows starts processes of its own, as the server does.
$processes = <<<'PEP'
    fn start(): int {
        let id = @syscall(57, 0, 0, 0, 0, 0, 0)
        if id == 0 { @set(59, @syscall(39, 0, 0, 0, 0, 0, 0)) }
        id
    }
    fn end(status: int) { @syscall(231, status, 0, 0, 0, 0, 0) }
    // Gives the status.
    fn wait(id: int): int {
        let place = @scratch(8)
        @store(place, 0)
        while @syscall(61, id, place, 0, 0, 0, 0) == -4 {}
        @load(place)
    }
    fn sleep(microseconds: int) {
        let place = @scratch(16)
        @store(place, 0)
        @store(place + 8, microseconds * 1000)
        @syscall(35, place, 0, 0, 0, 0, 0)
    }
    // A text that says itself whether it is whole.
    fn whole(n: int): string { "{n},".repeat(n % 400 + 1) }
    fn isWhole(text: string): bool { text == whole(text.split(",")[0].toInt() ?? -1) }
    fn work(name: string, i: int): int {
        // The own one is there after the first round, and never seen as gone or with another time.
        let seconds = shared.left("own {name}")
        if seconds > 1000 || (seconds < 900 && shared.count("own {name}") > 0) { return 1 }
        shared.add("all", 1, 1000)
        shared.add("own {name}", 1, 1000)
        shared.add("one of {i % 50}", 2, 1000)
        shared.put("text {i % 5}", whole(i), 1000)
        if let text = shared.text("text {i % 7}") { if !isWhole(text) { return 1 } }
        0
    }
    // The locks that a process which died has left.
    fn left(): int {
        let page = @get(13)
        let mut count = 0
        for i in 0..@load(page + 56) + 1 { if @load(@load(page + 40) + i * 512) != 0 { count += 1 } }
        for i in 0..8 { if @load(@load(page + 96) + i * @load(page + 104)) != 0 { count += 1 } }
        count
    }

    PEP;

same('shared: many processes lose nothing', ["statuses 0, all 48000, own 8000 8000 8000 8000 8000 8000, some 1920 1920, locks 0\n", '', 0], raw($processes . <<<'PEP'
    let mut ids: list<int> = []
    for n in 0..6 {
        let id = start()
        if id == 0 {
            let mut wrong = 0
            for i in 0..8000 { wrong += work("{n}", i) }
            end(if wrong > 0 { 1 } else { 0 })
        }
        ids.push(id)
    }
    let mut statuses = 0
    for id in ids { statuses += wait(id) }
    let own = [0, 1, 2, 3, 4, 5].map(fn(n) { "{shared.count("own {n}")}" }).join(" ")
    print("statuses {statuses}, all {shared.count("all")}, own {own}, some {shared.count("one of 0")} {shared.count("one of 49")}, locks {left()}")
    PEP, ['shared']));

// One that is killed after it has changed a number and before it has rung: the next change wakes who waits. The loops of a server and of pieces of work are not in here.
$std = static fn(string $part): string => (string) file_get_contents(__DIR__ . "/../../src/std/{$part}.pep");
$waits = (string) preg_replace(['~// Somebody has rung.*?(?=fn @shared_is_bell)~s', '~// Until it rings for this set.*?(?=// A script that has no loop)~s', '~@watch\(.*\)~', '~@shared_rest\(page, set.*\)~'], '', $std('waiting'));
$waits = str_replace('let mut bits = ', "if @get(36) == 1 { @syscall(62, @syscall(39, 0, 0, 0, 0, 0, 0), 9, 0, 0, 0, 0) }\nlet mut bits = ", $waits, $count);
same('shared: one that is killed before it has rung', [1, "statuses 0 9, count 1\nin time true, count 2\n", '', 0], [$count, ...raw($processes . <<<'PEP'
    let page = @get(13)
    let from = @shared_clock(page)
    let waiting = start()
    if waiting == 0 {
        // The first change is told by nobody. This one waits on until the second.
        let mut number = 0
        while number < 2 && @shared_clock(page) - from < 4000 { number = shared.wait("bell", 0, 4) }
        print("in time {@shared_clock(page) - from < 2000}, count {number}")
        @flush()
        end(0)
    }
    sleep(200000)
    let killed = start()
    if killed == 0 {
        @set(36, 1)
        shared.add("bell", 1, 100)
        end(0)
    }
    let status = wait(killed)
    print("statuses 0 {status}, count {shared.count("bell")}")
    @flush()
    sleep(200000)
    shared.add("bell", 1, 100)
    wait(waiting)
    PEP . "\n" . str_replace('// WAIT: ', "\n", $std('shared')) . "\n" . $waits)]);

// kill -9 at any moment, while others go on. They lose nothing and never wait for the dead.
[$output, $held, $status] = raw($processes . <<<'PEP'
    let mut ids: list<int> = []
    for n in 0..3 {
        let id = start()
        if id == 0 {
            let mut wrong = 0
            for i in 0..30000 { wrong += work("{n}", i) }
            end(if wrong > 0 { 1 } else { 0 })
        }
        ids.push(id)
    }
    for i in 0..400 {
        let id = start()
        if id == 0 { for j in 0..1000000000 { work("dead", j) } }
        sleep(300 + i * 7919 % 1500)
        @syscall(62, id, 9, 0, 0, 0, 0)
        wait(id)
    }
    let mut statuses = 0
    for id in ids { statuses += wait(id) }
    let own = [0, 1, 2].map(fn(n) { "{shared.count("own {n}")}" }).join(" ")
    let dead = shared.count("own dead")
    let all = shared.count("all")
    // Each may have died between the two.
    print("statuses {statuses}, own {own}, all {all >= 90000 + dead && all <= 90400 + dead}, dead {dead > 400}")
    // Alone, so that a lock that was held stays as Linux left it.
    let mut held = 0
    // The last of those above may have left some that nobody has taken since.
    for i in 0..350 { work("dead", i) }
    let a = "a".repeat(200000)
    let b = "b".repeat(200000)
    let start = time.milliseconds()
    for i in 0..300 {
        let id = start()
        if id == 0 {
            for j in 0..1000000000 {
                work("dead", j)
                for k in 0..10 { shared.put("large", if k % 2 == 0 { a } else { b }, 1000) }
            }
        }
        sleep(200 + i * 7919 % 900)
        @syscall(62, id, 9, 0, 0, 0, 0)
        wait(id)
        if left() > 1 { print("more than one lock") }
        held += left()
        let large = shared.text("large") ?? a
        if large != a && large != b { print("half a text") }
        for j in 0..350 { shared.add("own after", 1, 1000)
            if work("dead", j) != 0 { print("a broken text") } }
        if left() != 0 { print("still locked") }
    }
    print("after {shared.count("own after")}, held {held > 50}")
    program.warn("{held}")
    PEP, ['shared', 'time', 'program']);
same('shared: processes that are killed', ["statuses 0, own 30000 30000 30000, all true, dead true\nafter 105000, held true\n", 0], [$output, $status]);
echo 'of 300 processes that were killed, so many held a lock: ', trim($held), "\n\n";
