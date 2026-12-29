<?php

declare(strict_types=1);

// Answers that are made piece by piece, outside of a server and in tests. tests/streams.php has those of a server.

require __DIR__ . '/../support.php';

modes('a stream without a server', <<<'PEP'
    error Broken { at: int }
    struct Row { id: int, name: string }

    fn rows(after: int): list<Row> { (after + 1..(after + 4).min(8)).map(fn(id) { Row { id, name: "row {id}" } }) }

    fn export(): http.Response {
        http.stream(["content-type": "text/csv", "X-Kind": "rows"], fn(send) {
            send("id,name\n")
            let mut after = 0
            while true {
                let page = rows(after)
                if page.len == 0 { break }
                for row in page { send("{row.id},{row.name}\n") }
                after = page[page.len - 1].id
            }
        })
    }

    fn failing(at: int): http.Response fails Broken {
        if at < 0 { fail Broken { at } }
        http.stream([], fn(send) {
            for i in 0..at { send("{i}") }
            if at > 3 { fail Broken { at } }
        })
    }

    let answer = export()
    print("{answer.status} {answer.type} {http.headerOf(answer, "X-Kind") ?? "none"} {answer.body.len}")
    print(answer.body)
    let pieces = http.pieces(answer)
    print("{http.isStream(answer)} {http.isStream(http.text("a"))} {http.isStream(http.Response { ...answer, status: 204 })}")
    print("{pieces.len} {pieces.map(fn(piece) { piece.text }).join("") == answer.body} {pieces[7].text.trim()} {pieces.all(fn(piece) { piece.after < 1000 })}")

    // Copies, others in between, and a body that was changed.
    let empty = http.stream([], fn(send) { })
    let nothing = http.stream([], fn(send) { send("") })
    print("{http.pieces(answer).len} {http.pieces(empty).len} {http.pieces(nothing).len} {http.pieces(http.Response { ...answer, status: 500 })[0].text.trim()} {empty.body.len}")
    print(failing(3)?.body)
    print(failing(-1) catch { Broken { at } -> { http.text("broken at {at}") } }.body)

    // When they came. One inside of another, and pieces of work.
    let slow = http.stream([], fn(send) {
        send("a")
        time.sleep(0.03)
        let inner = http.stream([], fn(write) {
            write("x")
            write("y")
        })
        send(inner.body + "{http.pieces(inner).len}")
        async.map([3, 1, 2], fn(i) {
            time.sleep(i.toFloat() / 50)
            send("{i}")
            true
        })
    })
    let times = http.pieces(slow)
    print("{slow.body} {times[0].after < 25} {times[1].after >= 30} {times[4].after >= 85}")
    let mut text = "{answer.body.len}"
    for i in 0..300 { text = http.stream([], fn(send) { for j in 0..20 { send("{i} {j} ") } }).body }
    print(text.len)
    // A mistake in there can be handled as any other.
    match async.attempt(fn() { failing(5) catch { _ -> http.text("") } }) {
        Done -> print("done")
        Mistake { message, line } -> print("{line}: {message}")
    }
    print(export().body.len)
    PEP, <<<'TEXT'
    200 text/csv rows 64
    id,name
    1,row 1
    2,row 2
    3,row 3
    4,row 4
    5,row 5
    6,row 6
    7,row 7

    true false false
    8 true 7,row 7 true
    8 0 1 id,name 0
    012
    broken at -1
    axy2123 true true true
    130
    21: The function of this `http.stream` has failed: Broken { at: 5 }
    64

    TEXT);

[$output, $errors, $status] = program(<<<'PEP'
    let answer = http.stream([], fn(send) {
        send("a")
        print(1 / answered(0))
    })
    fn answered(x: int): int { x }
    PEP);
same('a mistake is one', [1, "test.pep:3:13  Division by zero.\n"], [$status, $errors]);
[, $errors, $status] = program('print(http.pieces(http.text("a")).len)');
same('pieces of another answer', [1, "test.pep:1:7  `http.pieces` takes the answer of `http.stream` that a test got by calling the handler. What a server answers comes in the pieces that the network makes of it.\n"], [$status, $errors]);
modes('events for a browser', <<<'PEP'
    print(http.event("one") + http.event("a\nb\r\nc\rd\n", "7", "news") + http.event("") + http.eventRetry(1500) + http.eventComment() + http.eventComment("a\nb") + ".")
    PEP, "data: one\n\nid: 7\nevent: news\ndata: a\ndata: b\ndata: c\ndata: d\ndata: \n\ndata: \n\nretry: 1500\n\n: \n\n: a\n: b\n\n.\n");
foreach ([
    'http.event("a", "1\n2")' => 'The `id` of an event has a new line or another control character in it.',
    'http.event("a", "", "b\r")' => 'The `name` of an event has a new line or another control character in it.',
    'http.eventRetry(-1)' => 'http.eventRetry takes 0 milliseconds or more. This was -1.',
] as $source => $problem) {
    same($source, [1, "test.pep:1:7  {$problem}\n"], array_reverse(array_slice(program("print({$source})"), 1)));
}
modes('the end of an answer without a server', <<<'PEP'
    error Bad { at: int }
    fn told(answer: http.Response, name: string): http.Response { http.ended(answer, fn(end, sent) { print("{name} {end} {sent}") }) }

    let answer = told(told(http.stream(["X-A": "b"], fn(send) { send("abc") }), "first"), "second")
    print("{answer.body} {http.headerOf(answer, "X-A") ?? "none"} {http.isStream(answer)} {http.pieces(answer).len}")
    print(told(http.Response { status: 204, body: "never" }, "nothing").status)
    match async.attempt(fn() { http.ended(answer, fn(end, sent) { if sent == 3 && end == http.End.Whole { fail Bad { at: sent } } }) }) {
        Done -> print("done")
        Mistake { message, line } -> print("{line}: {message}")
    }
    PEP, "first Whole 3\nsecond Whole 3\nabc b true 1\nnothing Whole 0\n204\n7: The function of this `http.ended` has failed: Bad { at: 3 }\n");
foreach ([
    'http.ended(http.text("a"), fn(end, sent) { })' => '`http.ended` changes nothing, and what it gives is not used.',
    'http.stream([], fn(send) { send("a") })' => '`http.stream` changes nothing, and what it gives is not used.',
    'let a = http.stream([], fn(send) { send(5) })' => '`send` needs a `string`, and this is an `int`.',
    'let a = http.stream(fn(send) { })' => '`http.stream` takes 2 values, and got 1.',
] as $source => $problem) {
    same($source, "refused: {$problem}", program($source)[1]);
}
