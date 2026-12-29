<?php

declare(strict_types=1);

// An error is a value: made, stored, passed on, compared, and at last failed with.

require __DIR__ . '/../support.php';

modes('an error as a value', <<<'PEP'
    error NotFound
    error Closed
    error Stop { status: int = 500, message: string = "", tags: list<string> = [] }
    struct Rule { name: string, problem: Stop, more: list<Stop> = [], gone: NotFound? = none }
    enum Outcome { Fine, Wrong { problem: Stop }, Missing { problem: NotFound } }

    fn notFound(what: string): Stop { Stop { status: 404, message: "There is no {what}", tags: [what] } }
    fn missing(): NotFound { NotFound }
    fn find(id: int): string fails Stop {
        if id == 0 { fail notFound("link") }
        if id == 1 { fail Stop }
        if id == 2 { fail Stop { status: 1 } }
        "found {id}"
    }
    fn stored(rule: Rule, at: int): int fails Stop, NotFound {
        let mut all = rule.more
        all.push(rule.problem)
        let one = all.get(at) ?? fail rule.gone ?? NotFound { }
        if at == 1 {
            let mut changed = one
            changed.tags.push("changed")
            changed.message += "!"
            fail changed
        }
        fail one
    }
    fn either(isFirst: bool): int fails Stop { fail if isFirst { Stop { status: 1 } } else { notFound("x") } }
    fn last(n: int): int fails NotFound {
        let mut gone = NotFound
        if n > 0 { gone = missing() }
        fail gone
    }
    fn told(work: fn(): int fails Stop): string {
        let n = work() catch { Stop { status, message, tags } -> return "{status} {message} {tags.join("+")}" }
        "{n}"
    }

    for id in 0..4 {
        print(find(id) catch { Stop { status, message, tags } -> "{status} [{message}] {tags.len}" })
    }
    let rule = Rule { name: "a", problem: notFound("rule"), more: [Stop { ...notFound("first"), status: 410 }] }
    for at in 0..3 {
        let n = stored(rule, at) catch {
            Stop { status, message, tags } -> {
                print("{message} {tags.join(",")}")
                status
            }
            NotFound -> -1
        }
        print(n)
    }
    print(either(true) catch { Stop { status } -> status })
    print(either(false) catch { Stop { status } -> status })
    print(last(0) catch { NotFound -> 5 } + last(1) catch { _ -> 6 })
    print(NotFound == missing())
    print(rule.problem == notFound("rule") && rule.problem != notFound("other"))
    if rule.problem == Stop { print("never") } else { print("other") }
    if missing() == NotFound {
        print("same")
    }
    let kept = notFound("kept")
    print(told(fn() { fail kept }))
    print(told(fn() { fail Stop { ...kept, status: 1 } }))
    let byName: map<string, Stop> = ["a": kept, "b": Stop]
    print((byName["a"] ?? Stop).status + (byName["c"] ?? Stop).status)
    let none1: NotFound? = none
    let some: NotFound? = NotFound
    print("{none1 == none} {some == none}")
    let all = [NotFound, missing()]
    print("{all.len} {all[0] == all[1]} {all.contains(NotFound)}")
    match Outcome.Wrong { problem: kept } { Wrong { problem } -> print(problem.message), _ -> print("no") }
    print(Outcome.Missing { problem: NotFound } == Outcome.Missing { problem: missing() })
    PEP, <<<'TEXT'
    404 [There is no link] 1
    500 [] 0
    1 [] 0
    found 3
    There is no first first
    410
    There is no rule! rule,changed
    404
    -1
    1
    404
    11
    true
    true
    other
    same
    404 There is no kept kept
    1 There is no kept kept
    904
    true false
    2 true true
    There is no kept
    true

    TEXT);

// What is thrown away at the end of a round or of a function is not what was failed with.
modes('an error made in a round', <<<'PEP'
    error Bad { l: list<string>, inner: list<Bad> = [] }
    fn deep(n: int): int fails Bad {
        let mut all: list<Bad> = []
        for i in 0..n {
            let mut bad = Bad { l: ["{i}"] }
            bad.l.push("x" + "{i}")
            all.push(bad)
            if i == 3 {
                bad.inner = all
                fail bad
            }
        }
        fail all.pop() ?? Bad { l: [] }
    }
    fn passed(bad: Bad): int fails Bad { fail bad }
    fn boxed<T>(x: T): list<T> { [x, x] }
    for n in 0..6 {
        let len = deep(n) catch { Bad { l, inner } -> {
            print(l.join(",") + " {inner.len}")
            let again = passed(boxed(Bad { l, inner })[1]) catch { Bad { l: other } -> other.len }
            again
        } }
        print(len)
    }
    PEP, " 0\n0\n0,x0 0\n2\n1,x1 0\n2\n2,x2 0\n2\n3,x3 4\n2\n3,x3 4\n2\n");

modes('an error of another file', "use \"app\"\nerror NotFound\nfn find(id: int): int fails app.Stop, NotFound, app.Gone { if id == 0 { fail app.notFound(\"link\") }\nif id == 1 { fail app.Gone }\nif id == 2 { fail NotFound }\nlet e: app.Gone = app.gone()\nfail e }\nfor i in 0..4 { print(find(i) catch { app.Stop { status } -> status, NotFound -> 2, app.Gone -> 1 }) }\n", "404\n1\n2\n1\n", file: files(['app.pep' => <<<'PEP'
    pub error Stop { status: int, message: string = "" }
    pub error Gone
    pub fn notFound(what: string): Stop { Stop { status: 404, message: "There is no {what}" } }
    pub fn gone(): Gone { Gone }
    PEP]) . '/main.pep');

// Like a struct in JSON, and in the message when nothing handles it.
modes('an error as JSON', <<<'PEP'
    error Stop { status: int, message: string = "x" }
    error Gone
    let stop = Stop { status: 5 }
    print(json.write([stop]))
    print(json.write(Gone))
    let again: Stop = json.read(json.write(stop))?
    print(again == stop)
    PEP, "[{\"status\":5,\"message\":\"x\"}]\n{}\ntrue\n");
// After a condition a `{` starts the block, unless it has fields in it. A struct with only its name has braces.
modes('an error in a condition', <<<'PEP'
    error Gone
    error A { n: int }
    struct U { n: int }
    let n = 1
    let a = A { n: 1 }
    let u = U { n: 1 }
    let gone: Gone? = Gone
    if a == A { n } { print(1) }
    if a == A { n: 1 } && u == U { n } { print(2) }
    if a != A { n: 2, } { print(3) } else { print(0) }
    if (gone ?? Gone) == Gone { print(4) }
    let x = if Gone != Gone { 5 } else if Gone {} == Gone { n } else { 7 }
    print(x)
    while Gone != Gone {
        print(0)
    }
    if a == A { ...a, n: 1 } { print(5) }
    print([if Gone == Gone { n }  else { 0 }].len)
    PEP, "1\n2\n3\n4\n1\n5\n1\n");
same('an error that nobody handles', ['', "test.pep:3:1  Stop { status: 5, message: x }\n", 1], program("error Stop { status: int, message: string = \"x\" }\nlet stop = [Stop { status: 5 }]\nfail stop[0]"));
