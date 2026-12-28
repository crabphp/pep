<?php

declare(strict_types=1);

// Tests for the IR optimizer passes, bounds-check safety, interpolation order, and the no-optimize switch.

use Pep\Compiler;
use Pep\Ir\LoadItem;
use Pep\Lexer;
use Pep\Lowering;
use Pep\Memory;
use Pep\Optimize;
use Pep\Parser;
use Pep\Runtime;

require __DIR__ . '/../support.php';

/** Runs a program both with and without the optimizer (and in junk modes) and returns [optResult, noOptResult]. */
function compareOpt(string $name, string $source, string $expectedError): void
{
    global $directory;
    $compiler = new Compiler($source, 'opt.pep');
    foreach (['normal' => [0, false, true], 'no optimize' => [0, false, false], 'junk' => [1, false, true], 'junk and reuse' => [2, false, true]] as $mode => [$checking, $copyAll, $optimize]) {
        $bin = $compiler->with($checking, $copyAll, $optimize)->compile();
        if (is_array($bin)) {
            same("{$name} ({$mode}): compiles", '', $bin[0]->getMessage());
            return;
        }
        file_put_contents("{$directory}/program", $bin);
        chmod("{$directory}/program", 0o700);
        [$out, $err, $status] = execute(['timeout', '10', "{$directory}/program"]);
        same("{$name} ({$mode}): stops", [1, true], [$status, str_contains($err, $expectedError)]);
    }
}

// 1. Bounds-check safety: shrinking or replacing a list inside `for` and `while` index loops must still trap.

compareOpt('for loop shrinking list with remove (strings)', <<<'PEP'
    fn go(words: list<string>): string {
        var xs = words
        var out = ""
        for i in 0..xs.len {
            if xs[i] == "drop" { let _ = xs.remove(i) }
            out += xs[i]
        }
        out
    }
    print(go(["a", "drop", "c", "drop"]))
    PEP, 'There is no place 2 in this list, whose `len` is 2.');

compareOpt('for loop shrinking list with remove (ints)', <<<'PEP'
    var xs = [1, 2, 3, 4]
    var sum = 0
    for i in 0..xs.len {
        if xs[i] % 2 == 0 { let _ = xs.remove(i) }
        sum += xs[i]
    }
    print(sum)
    PEP, 'There is no place 2 in this list, whose `len` is 2.');

compareOpt('for loop shrinking list of structs with pop', <<<'PEP'
    struct Item { name: string }
    var xs = [Item { name: "a" }, Item { name: "b" }, Item { name: "c" }]
    var out = ""
    for i in 0..xs.len {
        if i == 0 {
            let _ = xs.pop()
            let _ = xs.pop()
        }
        out += xs[i].name
    }
    print(out)
    PEP, 'There is no place 1 in this list, whose `len` is 1.');

compareOpt('for loop clearing list', <<<'PEP'
    var xs = [10, 20, 30]
    var sum = 0
    for i in 0..xs.len {
        if i == 1 { xs.clear() }
        sum += xs[i]
    }
    print(sum)
    PEP, 'There is no place 1 in this list, whose `len` is 0.');

compareOpt('for loop reassigning list to shorter one', <<<'PEP'
    var xs = [10, 20, 30]
    var sum = 0
    for i in 0..xs.len {
        if i == 0 { xs = [99] }
        sum += xs[i]
    }
    print(sum)
    PEP, 'There is no place 1 in this list, whose `len` is 1.');

compareOpt('while loop with saved len shrinking via remove', <<<'PEP'
    var xs = [1, 2, 3, 4]
    let n = xs.len
    var i = 0
    var sum = 0
    while i < n {
        if xs[i] % 2 == 0 { let _ = xs.remove(i) }
        sum += xs[i]
        i += 1
    }
    print(sum)
    PEP, 'There is no place 2 in this list, whose `len` is 2.');

compareOpt('while loop with saved len shrinking via pop', <<<'PEP'
    var xs = ["a", "b", "c"]
    let n = xs.len
    var i = 0
    var out = ""
    while i < n {
        if i == 0 { let _ = xs.pop() }
        out += xs[i]
        i += 1
    }
    print(out)
    PEP, 'There is no place 2 in this list, whose `len` is 2.');

compareOpt('for loop shrinking list inside struct field via pop', <<<'PEP'
    struct Box { xs: list<int> }
    var b = Box { xs: [1, 2, 3] }
    var sum = 0
    for i in 0..b.xs.len {
        if i == 0 { let _ = b.xs.pop() }
        sum += b.xs[i]
    }
    print(sum)
    PEP, 'There is no place 2 in this list, whose `len` is 2.');

compareOpt('for loop shrinking list inside struct field via remove', <<<'PEP'
    struct Box { xs: list<string> }
    var b = Box { xs: ["a", "b", "c"] }
    var out = ""
    for i in 0..b.xs.len {
        if i == 0 { let _ = b.xs.remove(0) }
        out += b.xs[i]
    }
    print(out)
    PEP, 'There is no place 2 in this list, whose `len` is 2.');

compareOpt('for loop replacing struct field list with empty list', <<<'PEP'
    struct Box { xs: list<int> }
    var b = Box { xs: [1, 2, 3] }
    var sum = 0
    for i in 0..b.xs.len {
        if i == 0 { b.xs = [] }
        sum += b.xs[i]
    }
    print(sum)
    PEP, 'There is no place 0 in this list, whose `len` is 0.');

modes('for loop growing list with push and insert stays valid', <<<'PEP'
    var xs = [1, 2, 3]
    var sum = 0
    for i in 0..xs.len {
        xs.push(xs[i] * 10)
        xs.insert(0, 99)
        sum += xs[i]
    }
    print("{sum} {xs.len}")
    PEP, "297 9\n");

modes('list passed to function and captured in closure keeps value semantics in loop', <<<'PEP'
    fn shrink(l: list<int>): int {
        var copy = l
        let _ = copy.pop()
        copy.len
    }
    var xs = [10, 20, 30, 40]
    let f = fn(): int {
        var copy = xs
        let _ = copy.remove(0)
        copy.len
    }
    var sum = 0
    for i in 0..xs.len {
        sum += xs[i] + shrink(xs) + f()
    }
    print(sum)
    PEP, "124\n");

// Verify bounds-check elimination directly on IR: removed when safe, kept when resized.
$checkedIr = static function (string $source): array {
    $lexer = new Lexer($source);
    $script = (new Parser($lexer->tokens()))->script();
    $checked = (new Pep\Checker([]))->check($script);
    $routines = (new Lowering($checked))->lower(false);
    foreach ($routines as $r) {
        Memory::manage($r, false);
    }
    array_push($routines, ...Runtime::routines($routines, $checked, 0, false));
    Optimize::all($routines);
    $checks = 0;
    foreach ($routines as $r) {
        if ($r->name === 'sum') {
            foreach ($r->blocks as $b) {
                foreach ($b->steps as $s) {
                    if ($s instanceof LoadItem && $s->position !== null) {
                        $checks++;
                    }
                }
            }
        }
    }
    return [$checks];
};
same('bounds check elided on read-only 0..xs.len loop', [0], $checkedIr(<<<'PEP'
    fn sum(xs: list<int>): int {
        var total = 0
        for i in 0..xs.len { total += xs[i] }
        total
    }
    print(sum([1, 2, 3]))
    PEP));
same('bounds check kept when loop calls pop', [1], $checkedIr(<<<'PEP'
    fn sum(words: list<int>): int {
        var xs = words
        var total = 0
        for i in 0..xs.len {
            if i == 0 { let _ = xs.pop() }
            total += xs[i]
        }
        total
    }
    print(sum([1, 2, 3]))
    PEP));

// 2. Text interpolation evaluation order: earlier interpolated values must be read before later blocks mutate them.

modes('interpolation reads int before later block mutates it', <<<'PEP'
    var x = 1
    let none1: int? = none
    let t = """
      {x} {none1 ?? {
        x = 5
        7
      }} {x}
      """
    print(t)
    PEP, "1 7 5\n");

modes('interpolation reads float, bool, int, string in left-to-right order', <<<'PEP'
    var i = 1
    var f = 1.5
    var b = true
    var s = "old"
    let n: int? = none
    let out = """
      {i}|{f}|{b}|{s}|{n ?? {
        i = 9
        f = 2.5
        b = false
        s = "new"
        0
      }}|{i}|{f}|{b}|{s}
      """
    print(out)
    PEP, "1|1.5|true|old|0|9|2.5|false|new\n");

// 3. Per-pass optimizer tests: constant/branch folding, CSE + overflow safety, LICM + register promotion, inlining.

modes('constant folding and signed power-of-two div/rem', <<<'PEP'
    fn check(x: int): string {
        let a = x + 0
        let b = a * 1
        let c = b - 0
        let d = c / 1
        let e = (d * 0) + (0 & d) + (d | 0)
        let f = e ^ 0
        "{f} {f / 2} {f % 2} {f / 4} {f % 4} {f / 8} {f % 8}"
    }
    print(check(-7))
    print(check(7))
    print(check(-8))
    print(check(0))
    PEP, "-7 -3 -1 -1 -3 0 -7\n7 3 1 1 3 0 7\n-8 -4 0 -2 0 -1 0\n0 0 0 0 0 0 0\n");

compareOpt('constant folding keeps integer overflow trap', <<<'PEP'
    var x = int.max
    let y = x + 1
    print(y)
    PEP, 'This result does not fit in an int.');

compareOpt('constant folding keeps shift range trap', <<<'PEP'
    var s = 64
    let y = 1 << s
    print(y)
    PEP, 'A shift goes from 0 to 63 places.');

modes('CSE respects struct field aliasing and unique-predecessor reuse', <<<'PEP'
    struct Pair { x: float, y: float }
    fn run(sameIndex: bool): string {
        var ps = [Pair { x: 1.0, y: 2.0 }, Pair { x: 3.0, y: 4.0 }]
        let i = 0
        let j = if sameIndex { 0 } else { 1 }
        // Mutating ps[j].x must invalidate CSE of ps[i].x when i == j, while preserving ps[i].y.
        let before = ps[i].x + ps[i].y
        ps[j].x += 10.0
        let after = ps[i].x + ps[i].y
        var zr = 1.5
        var zi = 0.5
        var acc = 0.0
        var n = 4
        while n > 0 && zr * zr + zi * zi <= 100.0 {
            acc += zr * zr - zi * zi
            zr += 0.25
            n -= 1
        }
        "{before} {after} {acc}"
    }
    print(run(true))
    print(run(false))
    PEP, "3.0 13.0 13.375\n3.0 3.0 13.375\n");

compareOpt('CSE does not replace checked overflow with unchecked result', <<<'PEP'
    fn boom(a: int, b: int): int {
        let x = a + b
        let y = a + b
        x + y
    }
    print(boom(int.max, 1))
    PEP, 'This result does not fit in an int.');

modes('LICM does not hoist trapping ops out of zero-trip loops and handles register promotion', <<<'PEP'
    struct Pt { x: int, y: int }
    fn zeroTrip(n: int, d: int): int {
        var sum = 0
        for i in 0..n {
            // If n == 0, dividing by d == 0 must never run.
            sum += 10 / d
        }
        sum
    }
    fn promoteAndMutate(): string {
        var xs: list<Pt> = []
        for i in 0..4 { xs.push(Pt { x: i + 1, y: (i + 1) * 10 }) }
        var total = 0
        for i in 0..4 {
            for j in i + 1..4 {
                xs[i].x += xs[j].y
                total += xs[i].x + xs[j].x
            }
        }
        "{total} {xs[0].x} {xs[1].x} {xs[2].x} {xs[3].x}"
    }
    print(zeroTrip(0, 0))
    print(promoteAndMutate())
    PEP, "0\n330 91 72 43 4\n");

modes('inlining small leaf functions preserves behavior and recursion terminates', <<<'PEP'
    fn addOne(x: int): int { x + 1 }
    fn mix(a: int, b: int): int { addOne(a) * 2 + addOne(b) }
    fn fact(n: int): int { if n <= 1 { 1 } else { n * fact(n - 1) } }
    fn scaled(x: float): float { x * 2.5 + 1.0 }
    print("{mix(3, 4)} {fact(6)} {scaled(2.0)}")
    PEP, "13 720 6.0\n");

// 4. PEP_NO_OPTIMIZE environment switch disables optimization cleanly.
putenv('PEP_NO_OPTIMIZE=1');
try {
    same('PEP_NO_OPTIMIZE=1 runs identically', ["1 7 5\n", '', 0], program(<<<'PEP'
        var x = 1
        let n: int? = none
        let t = """
          {x} {n ?? {
            x = 5
            7
          }} {x}
          """
        print(t)
        PEP));
} finally {
    putenv('PEP_NO_OPTIMIZE');
}
