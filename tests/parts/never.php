<?php

declare(strict_types=1);

// Functions that do not come back. The messages are in messages.txt.

require __DIR__ . '/../support.php';

$start = <<<'PEP'
    fn usage(status: int): never {
        program.warn("Usage: x")
        program.exit(status)
    }
    struct App { name: string, stop: fn(string): never = fn(text) { say(text, 0) } }
    fn say(text: string, status: int): never {
        let mut all = [text, "!"]
        all.push("")
        print(all.join(""))
        program.exit(status)
    }

    PEP;

// Where it is not called, all is as without it. Where it is, nothing comes after it.
modes('in every place that wants a value', $start . <<<'PEP'
    fn first(words: list<string>): string { words.first() ?? usage(2) }
    fn sized(n: int): list<string> {
        match n {
            0 -> usage(2)
            1 -> ["one" + "!"]
            _ -> if n < 9 { ["many", "{n}"] } else { say("too many", 3) }
        }
    }
    fn half(n: int): int {
        if n % 2 == 0 { return n / 2 }
        say("odd {n}", 0)
    }
    fn found(app: App, words: list<string>, i: int): string { words.get(i) ?? app.stop("nothing at {i}") }
    fn size(path: string): int { (file.size(path) catch { _ -> usage(1) }).max(0) }
    fn loop(n: int): never {
        let mut i = 0
        while true {
            i += 1
            if i < n { continue }
            say("round {i}", 0)
        }
    }
    let app = App { name: "a" + "b" }
    let mut text = first(["a" + "b", "c"])
    text += found(app, [text], 0)
    let end: fn(int): never = loop
    print(text + sized(1)[0] + sized(5).join(","))
    print("{half(8)} {size("/dev/null")}")
    let word = if text.len > 100 { usage(1) } else { "w" + text }
    print(word)
    let n: int = if text.len == 4 { 5 } else { end(3) }
    end(n)
    print("not here")
    PEP, "ababone!many,5\n4 0\nwabab\nround 5!\n");

foreach ([
    'after a `??`' => ["let name = program.args().first() ?? usage(2)\nprint(name)", ['', "Usage: x\n", 2]],
    'in a field' => ["let app = App { name: \"a\" }\nlet no: string? = none\nprint(no ?? app.stop(app.name))", ["a!\n", '', 0]],
    'in a function that fails' => ["fn f(n: int): int fails file.Problem { if n == 1 { file.read(\"/there/is/none\")? }\nsay(\"in f\", 4) }\nprint(f(2)?)", ["in f!\n", '', 4]],
    'in a function that is given' => ["fn go<T, E>(work: fn(): T fails E): T fails E { work()? }\nprint(go(fn(): int { say(\"given\", 5) }))", ["given!\n", '', 5]],
    'with a `defer`, as with `program.exit`' => ["fn f(): int {\ndefer { print(\"deferred\") }\nsay(\"f\", 0)\n}\nprint(f())", ["f!\n", '', 0]],
] as $name => [$source, $expected]) {
    same($name, $expected, program($start . $source));
}
