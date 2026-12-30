<?php

declare(strict_types=1);

// program.keep and program.kept: what a program says once for all of its process.

use Pep\Compiler;

require __DIR__ . '/../support.php';

modes('kept: read, replaced and copied', <<<'PEP'
    fn say(): string { "{program.kept("a") ?? "-"} {program.kept("b") ?? "-"} {program.kept("") ?? "-"} {program.kept("ab") ?? "-"}" }
    print(say())
    program.keep("a", "one")
    program.keep("b", "two" + "{1 + 1}")
    print(say())
    // What was read is a copy: the one in there moves, and is written over.
    let before = program.kept("a") ?? "-"
    let other = program.kept("b") ?? "-"
    program.keep("a", "a longer one")
    program.keep("a", "x".repeat(3))
    program.keep("b", "")
    print("{before} {other} {say()}")
    program.keep("", "no name")
    program.keep("ab", program.kept("a") ?? "-")
    program.keep("a", (program.kept("a") ?? "-") + "!")
    print(say())
    // Any bytes, and whole ones: a name is not the start of another.
    program.keep([0, 255].fromBytes(), [255, 0, 7].fromBytes())
    print("{(program.kept([0, 255].fromBytes()) ?? "").hex()} {program.kept([0].fromBytes()) == none}")
    PEP, "- - - -\none two2 - -\none two2 xxx  - -\nxxx!  no name xxx\nff0007 true\n");

// The old text is given back: 40 texts of 100 KB are four times the room. All others stay what they were, whatever moves over what.
modes('kept: nothing is left over', <<<'PEP'
    for i in 0..30 { program.keep("name {i}", "{i}".repeat(i * 7)) }
    for i in 0..40 {
        program.keep("large", "{i % 10}".repeat(100000 + i))
        program.keep("name {i % 30}", "{i % 30}".repeat((i % 30) * 7))
    }
    let mut wrong = 0
    for i in 0..30 { if program.kept("name {i}") != "{i}".repeat(i * 7) { wrong += 1 } }
    print("{wrong} {program.kept("large") == "9".repeat(100039)}")
    PEP, "0 true\n");

// Too much is refused before anything has changed.
$full = "fn told(outcome: async.Outcome<bool>): string { match outcome { Done -> \"done\", Mistake { message, line } -> \"{line}: {message}\" } }\nprogram.keep(\"a\", \"small\")\n"
    . "print(told(async.attempt(fn() { program.keep(\"b\", \"x\".repeat(SIZE))\ntrue })))\nprint(\"{program.kept(\"a\") ?? \"-\"} {(program.kept(\"b\") ?? \"\").len}\")";
// 1 MB without the 8 bytes at its start, 24 for `a` and its text, and 17 for the lengths and the name of `b`.
same('kept: all of the room', ["done\nsmall 1048527\n", '', 0], program(str_replace('SIZE', '1048527', $full)));
same('kept: more than there is room', ["3: `program.keep` has room for 1 MB of names and texts together, and this text of 1048528 bytes does not fit any more. What is large or grows belongs into a file, a database or `shared`.\nsmall 0\n", '', 0], program(str_replace('SIZE', '1048528', $full)));

same('kept: pieces of work see the same, and a mistake takes nothing away', ["no one\nleft\nfrom a piece\n", '', 0], program(<<<'PEP'
    let zero = [0][0]
    let waits = async.start(fn() {
        let first = program.kept("a") ?? "no one"
        time.sleep(0.02)
        first
    })
    let r = async.attempt(fn() {
        program.keep("a", "left")
        1 / zero
    })
    print(async.wait(waits))
    print(program.kept("a") ?? "none")
    async.map([1], fn(_) {
        program.keep("a", "from a piece")
        true
    })
    print(program.kept("a") ?? "none")
    PEP));

// Another file, tests that begin with nothing, and a server: its workers have what was there at the start, and each its own from then on.
$folder = files([
    'money.pep' => <<<'PEP'
        pub fn use(currency: string) { program.keep("money.currency", currency) }
        pub fn show(cents: int): string { "{cents / 100} {program.kept("money.currency") ?? "EUR"}" }
        PEP,
    'app.pep' => <<<'PEP'
        use "money"
        fn handle(request: http.Request): http.Response {
            if request.query != "" { money.use(request.query) }
            http.text("{money.show(1200)} {program.processId()}")
        }
        fn get(server: http.Server, target: string): list<string> fails http.Failed { http.get(server.address + target)?.body.split(" ") }
        test "another file reads it" {
            money.use("CHF")
            assert money.show(1200) == "12 CHF"
        }
        test "a test begins with nothing" { assert money.show(1200) == "12 EUR" }
        test "a worker has what was kept before it" {
            money.use("CHF")
            let server = http.start(handle)
            assert get(server, "/")?[1] == "CHF"
            assert get(server, "/?SEK")?[1] == "SEK"
            assert get(server, "/")?[1] == "SEK"
            assert money.show(1200) == "12 CHF"
        }
        test "each worker has its own" {
            money.use("CHF")
            let server = http.start(handle, http.Settings {}, 2)
            let first = get(server, "/?SEK")?
            // Linux chooses who answers, so ask until it was the other one.
            for i in 0..200 {
                let next = get(server, "/")?
                assert next[1] == if next[2] == first[2] { "SEK" } else { "CHF" }
                if next[2] != first[2] { break }
            }
        }
        PEP,
]);
[$output, $errors, $status] = execute([PHP_BINARY, '-n', __DIR__ . '/../../bin/pep', 'test', "{$folder}/app.pep"]);
same('kept: files, tests and workers', ["ok      another file reads it\nok      a test begins with nothing\nok      a worker has what was kept before it\nok      each worker has its own\n4 of 4 tests passed\n", 0], [$output . ($status === 0 ? '' : $errors), $status]);
