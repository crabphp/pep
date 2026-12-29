<?php

declare(strict_types=1);

// A function that fails with what the one that it gets fails with. The messages are in messages.txt, pieces of work that
// fail in async.php, and random programs with it in random-more.php.

use Pep\Compiler;

require __DIR__ . '/../support.php';

$start = <<<'PEP'
    error Bad { why: string, places: list<string> = [] }
    error Late { days: int }
    error Gone
    type Problems = Bad | Gone
    fn risky(n: int): string fails Bad, Late, Gone {
        if n == 1 { fail Bad { why: "why {n}", places: ["a{n}", "b"] } }
        if n == 2 { fail Late { days: n } }
        if n == 3 { fail Gone }
        "ok {n}"
    }
    fn bad(n: int): string fails Bad { if n == 1 { fail Bad { why: "only {n}" } }
    "good {n}" }
    fn told(n: int, work: fn(int): string fails Bad, Late, Gone): string {
        work(n) catch { Bad { why, places } -> why + places.join("+"), Late { days } -> "late {days}", Gone -> "gone" }
    }
    fn twice<T, E>(work: fn(): T fails E): T fails E { work() catch { _ -> return work()? } }

    PEP;

foreach ([
    'nothing, one and several' => [<<<'PEP'
        print(twice(fn() { 1 + 1 }))
        print(twice(fn() { bad(2)? })?)
        print(twice(fn() { bad(1)? }) catch { Bad { why } -> why })
        print(told(1, fn(n) { twice(fn() { risky(n)? })? }))
        print(told(2, fn(n) { twice(fn() { risky(n)? })? }))
        print(told(3, fn(n) { twice(fn() { risky(n)? })? }))
        print(told(4, fn(n) { twice(fn() { risky(n)? })? }))
        let n = twice(fn() { if risky(9)?.len > 100 { fail Gone }
        if 1 == 1 { fail Late { days: 7 } }
        1 }) catch { Late { days } -> days, _ -> 0 }
        print(n)
        PEP, "2\ngood 2\nonly 1\nwhy 1a1+b\nlate 2\ngone\nok 4\n7\n"],
    'a retry and a transaction' => [<<<'PEP'
        fn retry<T, E>(times: int, work: fn(int): T fails E): T fails E {
            for i in 1..times { return work(i) catch { _ -> continue } }
            work(times)?
        }
        fn inside<T, E>(name: string, work: fn(): T fails E): T fails E | Late {
            print("begin " + name)
            let mut state = "rollback " + name
            defer { print(state) }
            let value = work()?
            if name == "late" { fail Late { days: 1 } }
            state = "commit " + name
            value
        }
        print(retry(3, fn(i) { risky(4 - i)? + "!" }) catch { Bad { why, places } -> why + places[0], Late -> "late", Gone -> "gone" })
        print(retry(4, fn(i) { risky(i)? + "!" }) catch { _ -> "none" })
        print(retry(1, fn(i) { "{i}" }))
        print(inside("a", fn() { [risky(5)?, bad(6)?] }) catch { Bad { why } -> [why], Late -> [], Gone -> [] })
        print(inside("b", fn() { risky(1)? }) catch { Bad { why } -> why, Late -> "late", Gone -> "gone" })
        print(inside("late", fn() { 5 }) catch { Late { days } -> days })
        print(inside("late", fn() { bad(3)? }) catch { Bad { why } -> why, Late { days } -> "late {days}" })
        PEP, null],
    'an empty use of a set with a name next to it' => [<<<'PEP'
        fn either<E>(n: int, work: fn(int): string fails E | Bad): string fails E {
            work(n) catch { Bad { why } -> "caught " + why }?
        }
        fn all<E>(n: int, work: fn(int): string fails E | Bad): string {
            work(n) catch { Bad { why } -> "caught " + why, _ -> "other" }
        }
        print(either(1, bad))
        print(either(1, fn(n) { "x{n}" }))
        print(either(1, risky) catch { Late -> "late", Gone -> "gone" })
        print(either(2, risky) catch { Late { days } -> "late {days}", Gone -> "gone" })
        print(all(1, bad) + all(3, risky) + all(4, risky) + all(5, fn(n) { "x{n}" }))
        PEP, "caught only 1\nx1\ncaught why 1\nlate 2\ncaught only 1otherok 4x5\n"],
    'what several functions fail with' => [<<<'PEP'
        fn both<T, E>(a: fn(): T fails E, b: fn(): T fails E): list<T> fails E { [a()?, b()?] }
        fn chain<A, B, E, F>(a: fn(): A fails E, b: fn(A): B fails F): B fails E | F { b(a()?)? }
        fn gone(): string fails Gone { fail Gone }
        print(both(fn() { bad(1)? }, gone) catch { Bad { why } -> [why], Gone -> ["gone"] })
        print(both(fn() { "a" }, gone) catch { Gone -> ["gone"] })
        print(both(fn() { "a" }, fn() { "b" }))
        print(both(fn(): string fails Late { "a" }, fn() { bad(1)? }) catch { Bad { why } -> [why], Late -> ["late"] })
        print([chain(fn() { bad(2)? }, fn(text) { text.len }) catch { Bad -> 0 }].map(fn(n) { "{n}" }))
        print([chain(fn() { 1 }, fn(n) { risky(n)? }) catch { Bad { places } -> places[0], Late -> "", Gone -> "" }])
        print([chain(fn() { 1 }, fn(n) { "{n}" })])
        PEP, "only 1\ngone\na,b\nonly 1\n6\na1\n1\n"],
    'in types, structs and enums' => [<<<'PEP'
        type Work<T, E> = fn(T): string fails E
        struct Job<T, E> { name: string, work: Work<T, E>, more: list<T> = [] }
        enum Step<T, E> { Done { value: T }, Later { work: fn(): T fails E } }
        fn run<T, E>(job: Job<T, E>, x: T): string fails E { job.name + ": " + job.work(x)? }
        fn finish<T, E>(step: Step<T, E>): T fails E {
            match step { Done { value } -> value, Later { work } -> work()? }
        }
        fn go(work: Work<int, Problems>): string { work(1) catch { Bad { why } -> why, Gone -> "gone" } }
        fn same<T, E>(work: Work<T, E>): Work<T, E> { work }
        fn over<E>(job: Job<int, E | Late>): string fails E { run(job, 2) catch { Late { days } -> "over {days}" }? }
        let job = Job { name: "j" + "ob", work: risky }
        print(run(job, 1) catch { Bad { why } -> why, _ -> "other" })
        print(run(job, 7) catch { _ -> "other" })
        print(run(Job { name: "sure", work: fn(x: string) { x + x } }, "a"))
        let plain: Job<int> = Job { name: "p", work: fn(x) { "{x}" } }
        print(run(plain, 3))
        let some: Job<int, Bad | Gone> = Job { name: "q", work: bad }
        print(run(some, 1) catch { Bad { why } -> why, Gone -> "gone" })
        print(finish(Step.Done { value: [1, 2] }).len)
        print(finish(Step.Later { work: fn() { bad(1)? } }) catch { Bad { why } -> why })
        let mut step: Step<string, Bad> = Step.Done { value: "a" + "b" }
        print(finish(step) catch { Bad -> "bad" })
        step = Step.Later { work: fn() { bad(2)? } }
        print(finish(step)?)
        print(go(bad))
        print(go(same(fn(n) { if n == 1 { fail Gone }
        "x" })))
        print(over(job) catch { _ -> "other" })
        print(over(Job { name: "o", work: fn(x) { if x == 2 { fail Late { days: 9 } }
        "no" } }))
        PEP, "why 1\njob: ok 7\nsure: aa\np: 3\nonly 1\n2\nonly 1\nab\ngood 2\nonly 1\ngone\nover 2\nover 9\n"],
    'as values, in lists and in functions that remember' => [<<<'PEP'
        fn later<T, E>(work: fn(): T fails E): (fn(): T fails E) { fn() { work()? } }
        fn logged<T, E>(name: string, next: fn(T): string fails E): (fn(T): string fails E) {
            fn(x) { let text = next(x) catch { _ -> return next(x)? }
            name + text }
        }
        fn each<T, E>(items: list<T>, all: list<fn(T): string fails E>): string fails E {
            let mut out = ""
            for item in items { for one in all { out += one(item)? + ";" } }
            out
        }
        let f: fn(fn(): int fails Bad): int fails Bad = twice
        print(f(fn() { bad(1)?.len }) catch { Bad { why } -> why.len })
        let g: fn(fn(): int): int = twice
        print(g(fn() { 3 }))
        print(later(fn() { bad(1)? })() catch { Bad { why } -> why })
        print(later(fn() { "sure" })())
        print(twice(later(later(fn() { bad(4)? })))?)
        let handle = logged("one ", logged("two ", risky))
        print(told(1, handle) + told(2, handle) + told(5, handle))
        print(logged("a", logged("b", fn(x: int) { "{x}" }))(5))
        print(each([5, 1], [bad, bad]) catch { Bad { why } -> why })
        let none1: list<fn(int): string> = []
        print("<" + each([5, 1], none1) + ">")
        print(each([5, 1], [fn(x: int): string { "{x}" }]))
        PEP, "6\n3\nonly 1\nsure\ngood 4\nwhy 1a1+blate 2one two ok 5\nab5\nonly 1\n<>\n5;1;\n"],
    'calling itself, with more each time' => [<<<'PEP'
        fn deep<T, E>(n: int, work: fn(): T fails E): T fails E {
            if n == 0 { return work()? }
            deep(n - 1, fn() { work()? })?
        }
        fn more<E>(n: int, work: fn(): string fails E): string {
            if n == 0 { return work() catch { _ -> "caught" } }
            more(n - 1, fn(): string fails E | Gone { if n == 3 { fail Gone }
            work()? })
        }
        print(deep(5, fn() { bad(1)? }) catch { Bad { why } -> why })
        print(deep(5, fn() { "x" + "y" }))
        print(more(2, fn() { "a" + "b" }) + more(4, fn() { "a" + "b" }) + more(1, fn() { bad(1)? }))
        PEP, "only 1\nxy\nabcaughtcaught\n"],
    'an error that is a result, and nothing given' => [<<<'PEP'
        fn last<T, E>(value: T, before: (fn(): T fails E)? = none): T fails E {
            let work = before ?? return value
            work()?
        }
        fn run<E>(work: fn() fails E) fails E { work()?
        print("done") }
        let made = twice(fn() { if 1 == 2 { fail Bad { why: "failed" } }
        Bad { why: "given", places: ["x" + "y"] } }) catch { Bad { why } -> Bad { why: "caught " + why } }
        print(made.why + made.places.join(""))
        print(last("alone"))
        print(last("both", fn() { bad(1)? }) catch { Bad { why } -> why })
        run(fn() { bad(1)? }) catch { Bad { why } -> print(why) }
        run(fn() { print("x") })
        run(fn() { bad(2)? })?
        PEP, "givenxy\nalone\nonly 1\nonly 1\nx\ndone\ndone\n"],
    'what may be missing, numbers and what a variable gets' => [<<<'PEP'
        fn keep<T, E>(all: list<T>, work: fn(): T fails E): list<T> fails E {
            let mut mine = all
            mine.push(work()?)
            let mut one = work()?
            one = work()?
            mine[0] = one
            mine
        }
        let a: string? = twice(fn() { bad(2)? })?
        let b: string? = twice(fn(): string? { if bad(2)?.len > 100 { "x" } else { none } })?
        let c: float = twice(fn() { if bad(1)?.len > 1 { 1.5 } else { 2.5 } }) catch { _ -> 0.5 }
        print((a ?? "none") + (b ?? "none") + "{c}")
        print(keep(["z" + "z"], fn() { bad(2)? })?)
        print(keep(["z" + "z"], fn() { bad(1)? }) catch { Bad { why } -> [why] })
        print(keep([[1, 2]], fn() { [3] })[1].len)
        let mut text = twice(fn() { bad(2)? })?
        text += "!"
        text = twice(fn() { text + "?" })
        print(text)
        PEP, "good 2none0.5\ngood 2,good 2\nonly 1\n1\ngood 2!?\n"],
] as $name => [$source, $expected]) {
    // A list is shown joined.
    $source = (string) preg_replace_callback('/^print\((\[|both|keep|inside\("a")(.*)\)$/m', static fn(array $found): string => str_ends_with($found[2], '.len') ? $found[0] : "print(({$found[1]}{$found[2]}).join(\",\"))", $source);
    $expected ??= "why 1a1\nok 4!\n1\nbegin a\ncommit a\nok 5,good 6\nbegin b\nrollback b\nwhy 1\nbegin late\nrollback late\n1\nbegin late\nrollback late\nlate 1\n";
    modes($name, $start . $source, $expected);
}

$files = [
    'app/work.pep' => <<<'PEP'
        pub error Busy { by: string }
        pub type Work<T, E> = fn(): T fails E
        pub struct Job<T, E> { work: Work<T, E> }
        pub fn run<T, E>(job: Job<T, E>, isBusy: bool): T fails E, Busy {
            if isBusy { fail Busy { by: "me" } }
            job.work()?
        }
        PEP,
    'main.pep' => <<<'PEP'
        use "app/work"
        error Busy { n: int }
        fn mine(n: int): int fails Busy { if n > 1 { fail Busy { n } }
        n }
        fn tell(job: work.Job<int, Busy | work.Busy>, isBusy: bool): string {
            "{work.run(job, isBusy) catch { Busy { n } -> n * 10, work.Busy { by } -> by.len }}"
        }
        print(tell(work.Job { work: fn() { mine(5)? } }, false) + tell(work.Job { work: fn() { mine(5)? } }, true))
        print(work.run(work.Job { work: fn() { 7 } }, false)?)
        test "both" {
            assert work.run(work.Job { work: fn() { mine(5)? } }, false) fails Busy
            assert work.run(work.Job { work: fn() { mine(5)? } }, true) fails work.Busy
        }
        PEP,
];
$folder = files($files);
modes('over several files', $files['main.pep'], "502\n7\n", file: "{$folder}/main.pep");
same('in tests', ["ok      both\n1 of 1 tests passed\n", '', 0], execute([PHP_BINARY, __DIR__ . '/../../bin/pep', 'test', "{$folder}/main.pep"]));

// A failure that reaches the top of the script.
same('at the top', ['', "test.pep:17:30  Bad { why: only 1, places: ... }\n", 1], program($start . 'print(twice(fn() { bad(1)? })?)'));

// It costs nothing: where nothing can fail, the program is the same as without the word.
$size = static fn(string $source): int => strlen((string) (new Compiler($source, 'test.pep'))->compile());
same('as large as without failures', $size("fn go<T>(work: fn(): T): T { let x = work()\nx }\nprint(go(fn() { \"a\" + \"b\" }))"), $size("fn go<T, E>(work: fn(): T fails E): T fails E { let x = work()?\nx }\nprint(go(fn() { \"a\" + \"b\" }))"));
