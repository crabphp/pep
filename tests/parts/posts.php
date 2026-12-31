<?php

declare(strict_types=1);

// Texts for many, across processes: shared.post, shared.posts and shared.posted. With sockets of two workers it is in sockets.php.

require __DIR__ . '/../support.php';

modes('posts: ids, and what comes after one', <<<'PEP'
    fn shown(posts: list<shared.Post>): string { posts.map(fn(post) { "{post.id}={post.text}" }).join(" ") + "." }
    print("{shared.posted("a")} {shown(shared.posts("a", 0))} {shown(shared.posts("a", 7))}")
    print("{shared.post("a", "one")} {shared.post("a", "")} {shared.post("b", "other")} {shared.post("a", "three")}")
    print("{shared.posted("a")} {shared.posted("b")} {shared.posted("c")}")
    print("{shown(shared.posts("a", 0))} {shown(shared.posts("a", 1))} {shown(shared.posts("a", 3))} {shown(shared.posts("a", -5))} {shown(shared.posts("b", 0))}")
    // The number of the name is the newest id. A text of the same name is something else.
    shared.put("a", "a text", 60)
    print("{shared.count("a")} {shared.left("a")} {shared.text("a") ?? "none"} {shared.wait("a", 2, 60)} {shared.wait("a", 3, 0)}")
    // Forgotten, it starts anew. An id from before gets all.
    shared.forget("a")
    print("{shared.posted("a")} {shown(shared.posts("a", 0))} {shown(shared.posts("a", 2))} {shared.text("a") ?? "none"}")
    print("{shared.post("a", "new")} {shown(shared.posts("a", 0))} {shown(shared.posts("a", 3))} {shown(shared.posts("b", 0))}")
    // What was a channel can be a counter then, and the other way round.
    shared.forget("a")
    print("{shared.add("a", 5, 60)} {shared.posted("a")} {shown(shared.posts("a", 0))}")
    shared.forget("a")
    print("{shared.post("a", "again")} {shown(shared.posts("a", 0))}")
    PEP, "0 . .\n1 2 1 3\n3 1 0\n1=one 2= 3=three. 2= 3=three. . 1=one 2= 3=three. 1=other.\n3 86400 a text 3 3\n0 . . none\n1 1=new. 1=new. 1=other.\n5 0 .\n1 1=again.\n");

modes('posts: any bytes of any length', <<<'PEP'
    fn some(length: int, by: int): string {
        let mut all: list<int> = []
        for i in 0..length { all.push((i * by + length) % 256) }
        all.fromBytes()
    }
    for length in 0..100 {
        shared.post("bytes", some(length, 7))
        shared.post(some(length, 3), some(length, 5))
    }
    let mut wrong = 0
    let all = shared.posts("bytes", 0)
    for i, post in all { if post.id != i + 1 || post.text != some(i, 7) { wrong += 1 } }
    for length in 0..100 {
        let own = shared.posts(some(length, 3), 0)
        if own.len != 1 || own[0].text != some(length, 5) { wrong += 1 }
    }
    let large = some(65536, 11)
    shared.post("bytes", large)
    if shared.posts("bytes", 100)[0].text != large { wrong += 1 }
    print("{all.len} wrong: {wrong}")
    PEP, "100 wrong: 0\n");

foreach ([
    'shared.post("a", "b", 0)' => 'What is shared is kept for 1 second or more. This is 0. `shared.forget(key)` takes it away.',
    'shared.post("a", "x".repeat(65537))' => 'shared.post takes up to 65536 bytes, which is 64 KB. This text has 65537. Keep it in the database, a file or `shared.put`, and post where it is.',
    "shared.add(\"a\", 1, 9)\nshared.post(\"a\", \"b\")" => 'This name has a number of `shared.add`, and `shared.wait` could not tell that from the id of the newest post. Give the channel another name.',
    "shared.post(\"a\", \"b\")\nshared.add(\"a\", 1, 9)" => 'This name is a channel of `shared.post`, and its number is the id of the newest post. Give the number of `shared.add` another name.',
    "shared.post(\"a\", \"b\")\nshared.reserve(1048576)" => 'shared.reserve comes before anything else of `shared`, as it starts with nothing in it.',
] as $source => $message) {
    $line = substr_count($source, "\n") + 1;
    same("posts: {$source}", ['', "test.pep:{$line}:1  {$message}\n", 1], program($source));
}

// More than there is room for, in the smallest memory: 40 channels and texts of `shared.put` in the same rings. What is there of a channel are always its newest posts,
// one after the other and as they were.
$seed = mt_rand(1, 1_000_000);
same("posts: old ones are pushed out (seed {$seed})", ["wrong: 0, pushed out: true, one alone: true true\n", '', 0], program(<<<PEP
    shared.reserve(1048576)
    fn next(random: int): int { (random * 1103515245 + 12345) % 2147483648 }
    fn made(channel: int, id: int): string { "{channel} {id};".repeat((channel * 31 + id * 17) % 60) }
    let mut random = {$seed}
    let mut newest = (0..40).map(fn(_) { 0 })
    let mut wrong = 0
    let mut out = 0
    for i in 0..12000 {
        random = next(random)
        let channel = random / 65536 % 40
        newest[channel] += 1
        if shared.post("room {channel}", made(channel, newest[channel])) != newest[channel] { wrong += 1 }
        if i % 5 == 0 { shared.put("text {i % 300}", made(i, i), 60) }
        if i % 7 == 0 {
            let other = random / 131072 % 40
            let after = (newest[other] - random / 65536 % 200).max(0)
            let there = shared.posts("room {other}", after)
            let mut id = newest[other] - there.len
            if id < after { wrong += 1 }
            if id > after { out += 1 }
            for post in there {
                id += 1
                if post.id != id || post.text != made(other, id) { wrong += 1 }
            }
        }
    }
    // One that is as large as it can be is always there, and little else is.
    let large = "x".repeat(65536)
    for i in 0..20 { shared.post("large", large) }
    let there = shared.posts("large", 0)
    print("wrong: {wrong}, pushed out: {out > 10}, one alone: {there.len == 1 && there[0].id == 20} {there[0].text == large}")
    PEP));

// Another worker posts, and this one waits, and the other way round.
modes('posts: across workers', <<<'PEP'
    fn handle(request: http.Request): http.Response {
        if request.path == "/post" { return http.text("{shared.post("room", request.body)}") }
        let seen = request.query.toInt() ?? 0
        let now = shared.wait("room", seen, 30)
        http.text("{now} " + shared.posts("room", seen).map(fn(post) { post.text }).join(","))
    }
    shared.post("room", "from the script")
    let server = http.start(handle, http.Settings {}, 2)
    let from = time.milliseconds()
    print(http.get(server.address + "/wait?0")?.body)
    for round in 1..4 {
        let all = (0..6).map(fn(_) { async.start(fn() { (http.get(server.address + "/wait?{round}") catch { _ -> http.text("wrong") }).body }) })
        let own = async.start(fn() { shared.wait("room", round, 30) })
        time.sleep(0.05)
        if round == 2 { shared.post("room", "script") } else { http.post(server.address + "/post", "worker {round}")? }
        print("{async.wait(own)} {all.map(fn(one) { async.wait(one) }).unique().join("; ")}")
    }
    print(time.milliseconds() - from < 5000)
    PEP, "1 from the script\n2 2 worker 1\n3 3 script\n4 4 worker 3\ntrue\n");

// Each test starts with nothing, and time goes on when it says so. A script that only waits, and has nothing of posts.pep, wakes too.
$project = files([
    'waits.pep' => "shared.join(\"posts\")\nshared.add(\"ready\", 1, 60)\nprint(shared.wait(\"room\", 1, 20))\n",
    'posts.pep' => "shared.join(\"posts\")\nprint(shared.post(\"room\", \"from a script\"))\n",
    'test.pep' => <<<'PEP'
        test "one" {
            assert shared.post("room", "a") == 1
            assert shared.post("room", "b") == 2
        }
        test "another" {
            assert shared.posted("room") == 0
            assert shared.posts("room", 0).len == 0
            assert shared.post("room", "c") == 1
        }
        test "a lifetime, from the last post on" {
            shared.post("room", "a", 60)
            test.forward(40)
            shared.post("room", "b", 60)
            test.forward(40)
            assert shared.posts("room", 0).len == 2
            assert shared.left("room") == 20
            test.forward(21)
            assert shared.posted("room") == 0
            assert shared.posts("room", 0).len == 0
            assert shared.post("room", "c") == 1
            assert shared.posts("room", 0).len == 1
            test.forward(86399)
            assert shared.posted("room") == 1
            test.forward(2)
            assert shared.posted("room") == 0
        }
        test "with scripts" {
            shared.join("posts")
            assert shared.post("room", "first") == 1
            let other = test.start("waits.pep")
            assert shared.wait("ready", 0, 20) == 1
            assert test.run([], "", [], "posts.pep").output == "2\n"
            assert test.wait(other).output == "2\n"
            assert shared.posts("room", 1)[0].text == "from a script"
        }
        PEP,
]);
same('posts: in tests', ["ok      one\nok      another\nok      a lifetime, from the last post on\nok      with scripts\n4 of 4 tests passed\n", 0], (static fn(array $all): array => [$all[0], $all[2]])(execute([(string) realpath(__DIR__ . '/../../bin/pep'), 'test', "{$project}/test.pep"])));

// What follows starts processes of its own, as the server does.
$processes = <<<'PEP'
    fn start(): int {
        let id = @syscall(57, 0, 0, 0, 0, 0, 0)
        if id == 0 { @set(59, @syscall(39, 0, 0, 0, 0, 0, 0)) }
        id
    }
    fn end(status: int) { @syscall(231, status, 0, 0, 0, 0, 0) }
    fn wait(id: int): int {
        let place = @scratch(8)
        @store(place, 0)
        while @syscall(61, id, place, 0, 0, 0, 0) == -4 {}
        @load(place)
    }
    fn stop(id: int) { @syscall(62, id, 9, 0, 0, 0, 0) }
    fn sleep(microseconds: int) {
        let place = @scratch(16)
        @store(place, 0)
        @store(place + 8, microseconds * 1000)
        @syscall(35, place, 0, 0, 0, 0, 0)
    }
    // A text that says itself whether it is whole.
    fn whole(n: int): string { "{n},".repeat(n % 400 + 1) }
    fn isWhole(text: string): bool { text == whole(text.split(",")[0].toInt() ?? -1) }
    // Whether all that is there of a channel is whole and without a hole up to the newest.
    fn isRight(channel: string): bool {
        let newest = shared.posted(channel)
        let all = shared.posts(channel, newest - 20)
        let mut id = all[0].id
        for post in all {
            if post.id != id || !isWhole(post.text) { return false }
            id += 1
        }
        id > newest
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

same('posts: many processes at once', ["statuses 0, 12000 posts, in order true, locks 0\n", '', 0], raw($processes . <<<'PEP'
    shared.post("room", whole(0))
    let mut ids: list<int> = []
    for n in 0..4 {
        let id = start()
        if id == 0 {
            let mut wrong = 0
            let mut last = 0
            for i in 0..3000 {
                let own = shared.post("room", whole(i))
                if own <= last { wrong += 1 }
                last = own
                if i % 20 == 0 && !isRight("room") { wrong += 1 }
            }
            end(if wrong > 0 { 1 } else { 0 })
        }
        ids.push(id)
    }
    let mut statuses = 0
    for id in ids { statuses += wait(id) }
    print("statuses {statuses}, {shared.posted("room") - 1} posts, in order {isRight("room")}, locks {left()}")
    PEP, ['shared', 'posts']));

// A process that is killed where both locks are held, where the post is written and its id is not there yet, and at any moment.
[$output, $held, $status] = raw($processes . <<<'PEP'
    shared.post("room", whole(1))
    shared.post("room", whole(2))
    let page = @get(13)
    let first = @shared_channel(@shared_hash(@word("room"), page + 64))
    let second = @shared_hash(@word("room"), page + 80)
    let part = @shared_part(page, first)
    let set = @shared_set(page, first)
    for times in 1..3 {
        let id = start()
        if id == 0 {
            // As @shared_post does it. The page is that of this process, as it is not shared.
            @shared_lock(part)
            @store_shared(part + 32, page)
            @store_shared(page, part + 32)
            if times == 2 { @shared_lock(set) }
            stop(@syscall(39, 0, 0, 0, 0, 0, 0))
        }
        wait(id)
        let own = shared.post("room", whole(times))
        print("held {times}: {own} {isRight("room")} {left()}")
    }

    // This is what a kill just before the last store leaves.
    let mut row = set + 32
    while @load(row) != first || @load(row + 8) != second { row += 32 }
    @store(row + 24, 3)
    print("{shared.posted("room")} {shared.posts("room", 0).len} {isRight("room")}")
    print("{shared.post("room", "in its place")} {shared.posts("room", 2).map(fn(post) { "{post.id} {post.text}" }).join(";") == "3 {whole(1)};4 in its place"} {shared.posts("room", 0).len}")

    // A row of the index that has gone: the posts from before are not found, and those that come are.
    shared.forget("room")
    for i in 0..3 { shared.post("room", whole(i)) }
    @store(@shared_newest(page, part, first, second) + 8, 0)
    print("{shared.posts("room", 0).len} {shared.post("room", whole(3))} {shared.posts("room", 0).len}")

    // Two that post to the same channel, one of which is killed again and again.
    let lives = start()
    if lives == 0 {
        let mut wrong = 0
        for i in 0..20000 { if shared.post("room", whole(i)) < 1 || (i % 50 == 0 && !isRight("room")) { wrong += 1 } }
        end(if wrong > 0 { 1 } else { 0 })
    }
    for i in 0..60 {
        let id = start()
        if id == 0 { for j in 0..1000000000 { shared.post("room", whole(j)) } }
        sleep(300 + i * 7919 % 1500)
        stop(id)
        wait(id)
    }
    print("lives {wait(lives)}, right {isRight("room")}")
    // Alone, so that a lock that was held stays as Linux left it.
    let mut held = 0
    let large = "a".repeat(65000)
    for i in 0..200 {
        let id = start()
        if id == 0 { for j in 0..1000000000 { shared.post("large", large) } }
        sleep(200 + i * 7919 % 900)
        stop(id)
        wait(id)
        if left() > 2 { print("more than two locks") }
        if left() > 0 { held += 1 }
        let before = shared.posted("large")
        for post in shared.posts("large", before - 3) { if post.text != large { print("half a post") } }
        let own = shared.post("large", large)
        let now = shared.posts("large", before)
        if own != before + 1 || now.len != 1 || now[0].id != own { print("another id") }
        if left() != 0 { print("still locked") }
    }
    print("held {held > 10}")
    program.warn("{held}")
    PEP, ['shared', 'posts', 'program']);
same('posts: processes that are killed', ["held 1: 3 true 0\nheld 2: 4 true 0\n3 3 true\n4 true 4\n0 4 1\nlives 0, right true\nheld true\n", 0], [$output, $status]);
echo 'of 200 processes that were killed, so many held a lock: ', trim($held), "\n\n";
