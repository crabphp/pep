<?php

declare(strict_types=1);

// Arms of a `match` with a condition. The messages are in messages.txt, and random programs with them in random-memory.php.

require __DIR__ . '/../support.php';

modes('arms with conditions, in order', <<<'PEP'
    struct Request { method: string, path: string }
    enum Discount { Fixed { from: int, amount: int }, Named { name: string, codes: list<string> }, None }
    const limit = 100
    fn answer(request: Request, isOpen: bool): string {
        match request.path.split("/").slice(1) {
            [""] if request.method == "GET" -> "home"
            ["links"] if request.method == "GET" -> "all"
            ["links"] if request.method == "POST" && isOpen -> "new"
            ["links", id] if request.method == "GET" -> "one " + id
            ["links", id] if (id.toInt() ?? 0) > 5 -> "changed " + id
            ["links", "last"] -> "never"
            _ if !isOpen -> "closed"
            _ -> "nothing"
        }
    }
    fn off(discount: Discount, sum: int): string {
        match discount {
            Fixed { amount, from } if sum >= from && amount < limit -> "{amount} off"
            Named { name, codes } if codes.contains(name) -> {
                let mut all = codes
                all.push(name + "!")
                all.join("+")
            }
            Fixed { from } if sum > 0 -> "from {from}"
            Named { name: other } -> other
            None if sum > limit -> "none, though large"
            None -> "none"
            Fixed -> "nothing"
        }
    }
    fn size(n: int): string {
        match n {
            0 -> "none"
            1 | 2 | limit if n % 2 == 0 -> "small and even, or {limit}"
            1 -> "one"
            _ if n < 0 -> "less"
            _ if n > limit -> "large"
            _ -> "some"
        }
    }
    fn checked(name: string): bool { print("asked " + name)
    name.len > 2 }
    fn turn(isOn: bool, n: int): int { match isOn { true if n > 1 -> 1, false -> 2, true -> 3 } }
    for request in [["GET", "/"], ["GET", "/links"], ["POST", "/links"], ["GET", "/links/4"], ["POST", "/links/4"], ["POST", "/links/7"], ["PUT", "/x"]] {
        let one = Request { method: request[0], path: request[1] }
        print(answer(one, true) + ", " + answer(one, false))
    }
    let named = Discount.Named { name: "a" + "b", codes: ["x", "a" + "b"] }
    print([off(Discount.Fixed { from: 10, amount: 5 }, 10), off(Discount.Fixed { from: 10, amount: 5 }, 9), off(Discount.Fixed { from: 10, amount: 500 }, 0)].join(", "))
    print([off(named, 1), off(Discount.Named { name: "c", codes: [] }, 1), off(Discount.None, 101), off(Discount.None, 1)].join(", "))
    print([0, 1, 2, 100, -4, 500, 50].map(size).join(", "))
    // The condition is asked only where the pattern fits, once, and no further than the first that is so.
    match "ab" { "x" if checked("x") -> print("x"), "ab" if checked("ab") -> print("ab"), _ if checked("rest") -> print("rest"), _ if checked("more") -> print("more"), _ -> {} }
    print("{turn(true, 2)}{turn(true, 1)}{turn(false, 9)}")
    let mut text = "a" + "b"
    let kept = match text { "ab" if text.startsWith("a") -> { text += "c"
    text }, _ -> text }
    text = match kept { _ if kept == text -> [kept, text].join("="), _ -> "other" }
    print(text)
    PEP, <<<'TEXT'
    home, home
    all, all
    new, closed
    one 4, one 4
    nothing, closed
    changed 7, changed 7
    nothing, closed
    5 off, from 10, nothing
    x+ab+ab!, c, none, though large, none
    none, one, small and even, or 100, small and even, or 100, less, large, some
    asked ab
    asked rest
    rest
    132
    abc=abc

    TEXT);

// `none` on the left of `==` is as on the right.
modes('`none` on the left side', <<<'PEP'
    let x: int? = 1
    let y: string? = none
    print("{none == x} {none != x} {none == y} {none != y}")
    if none != x && none == y { print("so") }
    PEP, "false true true false\nso\n");
same('`none == none` says nothing', ['', 'refused: `none` alone does not tell what is missing. Write the type.', -1], program("print(none == none)"));
