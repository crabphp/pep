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

/** Runs a program that stops with a mistake with and without the optimizer, and in the junk modes: it prints all before that. */
function compareOpt(string $name, string $source, string $expectedError, string $printed = ''): void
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
        same("{$name} ({$mode}): stops", [1, true, $printed], [$status, str_contains($err, $expectedError), $out]);
    }
}

// 1. Bounds-check safety: shrinking or replacing a list inside `for` and `while` index loops must still trap.

compareOpt('for loop shrinking list with remove (strings)', <<<'PEP'
    fn go(words: list<string>): string {
        let mut xs = words
        let mut out = ""
        for i in 0..xs.len {
            if xs[i] == "drop" { let _ = xs.remove(i) }
            out += xs[i]
        }
        out
    }
    print(go(["a", "drop", "c", "drop"]))
    PEP, 'There is no place 2 in this list, whose `len` is 2.');

compareOpt('for loop shrinking list with remove (ints)', <<<'PEP'
    let mut xs = [1, 2, 3, 4]
    let mut sum = 0
    for i in 0..xs.len {
        if xs[i] % 2 == 0 { let _ = xs.remove(i) }
        sum += xs[i]
    }
    print(sum)
    PEP, 'There is no place 2 in this list, whose `len` is 2.');

compareOpt('for loop shrinking list of structs with pop', <<<'PEP'
    struct Item { name: string }
    let mut xs = [Item { name: "a" }, Item { name: "b" }, Item { name: "c" }]
    let mut out = ""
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
    let mut xs = [10, 20, 30]
    let mut sum = 0
    for i in 0..xs.len {
        if i == 1 { xs.clear() }
        sum += xs[i]
    }
    print(sum)
    PEP, 'There is no place 1 in this list, whose `len` is 0.');

compareOpt('for loop reassigning list to shorter one', <<<'PEP'
    let mut xs = [10, 20, 30]
    let mut sum = 0
    for i in 0..xs.len {
        if i == 0 { xs = [99] }
        sum += xs[i]
    }
    print(sum)
    PEP, 'There is no place 1 in this list, whose `len` is 1.');

compareOpt('while loop with saved len shrinking via remove', <<<'PEP'
    let mut xs = [1, 2, 3, 4]
    let n = xs.len
    let mut i = 0
    let mut sum = 0
    while i < n {
        if xs[i] % 2 == 0 { let _ = xs.remove(i) }
        sum += xs[i]
        i += 1
    }
    print(sum)
    PEP, 'There is no place 2 in this list, whose `len` is 2.');

compareOpt('while loop with saved len shrinking via pop', <<<'PEP'
    let mut xs = ["a", "b", "c"]
    let n = xs.len
    let mut i = 0
    let mut out = ""
    while i < n {
        if i == 0 { let _ = xs.pop() }
        out += xs[i]
        i += 1
    }
    print(out)
    PEP, 'There is no place 2 in this list, whose `len` is 2.');

compareOpt('for loop shrinking list inside struct field via pop', <<<'PEP'
    struct Box { xs: list<int> }
    let mut b = Box { xs: [1, 2, 3] }
    let mut sum = 0
    for i in 0..b.xs.len {
        if i == 0 { let _ = b.xs.pop() }
        sum += b.xs[i]
    }
    print(sum)
    PEP, 'There is no place 2 in this list, whose `len` is 2.');

compareOpt('for loop shrinking list inside struct field via remove', <<<'PEP'
    struct Box { xs: list<string> }
    let mut b = Box { xs: ["a", "b", "c"] }
    let mut out = ""
    for i in 0..b.xs.len {
        if i == 0 { let _ = b.xs.remove(0) }
        out += b.xs[i]
    }
    print(out)
    PEP, 'There is no place 2 in this list, whose `len` is 2.');

compareOpt('for loop replacing struct field list with empty list', <<<'PEP'
    struct Box { xs: list<int> }
    let mut b = Box { xs: [1, 2, 3] }
    let mut sum = 0
    for i in 0..b.xs.len {
        if i == 0 { b.xs = [] }
        sum += b.xs[i]
    }
    print(sum)
    PEP, 'There is no place 0 in this list, whose `len` is 0.');

modes('for loop growing list with push and insert stays valid', <<<'PEP'
    let mut xs = [1, 2, 3]
    let mut sum = 0
    for i in 0..xs.len {
        xs.push(xs[i] * 10)
        xs.insert(0, 99)
        sum += xs[i]
    }
    print("{sum} {xs.len}")
    PEP, "297 9\n");

modes('list passed to function and captured in closure keeps value semantics in loop', <<<'PEP'
    fn shrink(l: list<int>): int {
        let mut copy = l
        let _ = copy.pop()
        copy.len
    }
    let mut xs = [10, 20, 30, 40]
    let f = fn(): int {
        let mut copy = xs
        let _ = copy.remove(0)
        copy.len
    }
    let mut sum = 0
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
        let mut total = 0
        for i in 0..xs.len { total += xs[i] }
        total
    }
    print(sum([1, 2, 3]))
    PEP));
same('bounds check kept when loop calls pop', [1], $checkedIr(<<<'PEP'
    fn sum(words: list<int>): int {
        let mut xs = words
        let mut total = 0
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
    let mut x = 1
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
    let mut i = 1
    let mut f = 1.5
    let mut b = true
    let mut s = "old"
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
    let mut x = int.max
    let y = x + 1
    print(y)
    PEP, 'This result does not fit in an int.');

compareOpt('constant folding keeps shift range trap', <<<'PEP'
    let mut s = 64
    let y = 1 << s
    print(y)
    PEP, 'A shift goes from 0 to 63 places.');

modes('CSE respects struct field aliasing and unique-predecessor reuse', <<<'PEP'
    struct Pair { x: float, y: float }
    fn run(sameIndex: bool): string {
        let mut ps = [Pair { x: 1.0, y: 2.0 }, Pair { x: 3.0, y: 4.0 }]
        let i = 0
        let j = if sameIndex { 0 } else { 1 }
        // Mutating ps[j].x must invalidate CSE of ps[i].x when i == j, while preserving ps[i].y.
        let before = ps[i].x + ps[i].y
        ps[j].x += 10.0
        let after = ps[i].x + ps[i].y
        let mut zr = 1.5
        let mut zi = 0.5
        let mut acc = 0.0
        let mut n = 4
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
        let mut sum = 0
        for i in 0..n {
            // If n == 0, dividing by d == 0 must never run.
            sum += 10 / d
        }
        sum
    }
    fn promoteAndMutate(): string {
        let mut xs: list<Pt> = []
        for i in 0..4 { xs.push(Pt { x: i + 1, y: (i + 1) * 10 }) }
        let mut total = 0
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

// 4. A value that was worked out before a change is not used after it: `x += y` changes what `x + y` is, and `i = xs[i]` what `xs[i]` is.

modes('an int that changes by itself', <<<'PEP'
    let mut x = 2
    let y = [3][0]
    x += y
    print(x + y)
    PEP, "8\n");
modes('a float that changes by itself', <<<'PEP'
    let mut x = 2.0
    let y = [3.0][0]
    x *= y
    print(x * y)
    PEP, "18.0\n");
modes('an index that comes from its own list', <<<'PEP'
    let mut i = 0
    let xs = [1, 2]
    i = xs[i]
    print(xs[i])
    PEP, "2\n");

// Each operator, in each place where a program can have it: at the top, in a function, and in the rounds of a loop.
$around = static fn(string $body, string $type, string $y): array => [
    'at the top' => "let y = [{$y}][0]\n{$body}",
    'in a function' => "fn go(y: {$type}) {\n{$body}}\ngo({$y})\n",
    'in a loop' => "let y = [{$y}][0]\nfor _ in 0..2 {\n{$body}}\n",
    'in a loop in a function' => "fn go(y: {$type}) {\nlet mut n = 0\nwhile n < 2 {\n{$body}n += 1\n}\n}\ngo({$y})\n",
];
foreach (['int' => ['+', '-', '*', '/', '%', '&', '|', '^', '<<', '>>'], 'float' => ['+', '-', '*', '/']] as $type => $signs) {
    foreach ($signs as $sign) {
        $by = static fn(int|float $a, int|float $b): int|float => match ($sign) {
            '+' => $a + $b, '-' => $a - $b, '*' => $a * $b, '/' => is_int($a) ? intdiv($a, $b) : $a / $b, '%' => $a % $b, '&' => $a & $b, '|' => $a | $b, '^' => $a ^ $b, '<<' => $a << $b, '>>' => $a >> $b,
        };
        [$x, $y] = $type === 'int' ? [118, 3] : [118.0, 2.0];
        $said = [$by($x, $y), $by($by($x, $y), $y), $by($by($by($x, $y), $y), $y)];
        // The other way round: `z = y - z`.
        $z = $type === 'int' ? 2 : 0.5;
        $said = [...$said, $by($y, $z), $by($y, $by($y, $z))];
        $text = implode('', array_map(static fn(int|float $value): string => json_encode($value, JSON_PRESERVE_ZERO_FRACTION) . "\n", $said));
        [$x, $z, $y] = array_map(static fn(int|float $value): string => json_encode($value, JSON_PRESERVE_ZERO_FRACTION), [$x, $z, $y]);
        // `y % 0` and `y / 0` stop the program, so z stays above 0 there.
        $body = "let mut x = {$x}\nprint(x {$sign} y)\nx {$sign}= y\nprint(x {$sign} y)\nx = x {$sign} y\nprint(x {$sign} y)\nlet mut z = {$z}\nprint(y {$sign} z)\nz = y {$sign} z\nprint(y {$sign} z)\n";
        foreach ($around($body, $type, $y) as $where => $source) {
            modes("`{$sign}` of {$type} with a variable that it changes, {$where}", $source, str_repeat($text, str_contains($where, 'loop') ? 2 : 1));
        }
    }
}

modes('bools, texts and lists that change by themselves', <<<'PEP'
    fn go(no: bool, more: string, two: list<int>) {
        let mut b = true
        let mut s = "a"
        let mut all = [1]
        for _ in 0..2 {
            print(b == no)
            b = b == no
            print(b == no)
            print(s + more)
            s += more
            print(s + more)
            s = more + s
            print("{more + s} {(s + more).len}")
            all += two
            print((all + two).len)
            all = two + all
            print("{(two + all)[0]} {(two + all).len}")
        }
    }
    go(false, "x", [2, 3])
    let mut x = 1
    let y = [2][0]
    let mut isLess = x < y
    x += y
    isLess = x < y
    print(isLess)
    PEP, "false\ntrue\nax\naxx\nxxax 4\n5\n2 7\ntrue\nfalse\nxaxx\nxaxxx\nxxxaxx 6\n9\n2 11\nfalse\n");

modes('what is read again after it was changed: fields, items, keys and what is in them', <<<'PEP'
    struct In { v: int, w: int }
    struct P { x: int, f: float, t: string, in2: In, all: list<int> }
    fn go(n: int, i: int, j: int) {
        let mut p = P { x: 1, f: 1.5, t: "t", in2: In { v: 2, w: 3 }, all: [1, 2] }
        let mut ps = [p, P { ...p, x: 5 }]
        let mut m = ["a": 1]
        let mut xs = [1, 0, 2]
        for _ in 0..n {
            print("{p.x + p.in2.v} {p.f} {p.t} {p.all[i]} {ps[i].x} {ps[i].in2.w} {m["a"] ?? 0} {xs[i]}")
            p.x += p.in2.v
            p.in2.v = p.x + p.in2.v
            p.f = p.f + p.f
            p.t += p.t
            p.all[i] += p.x
            ps[j].x = ps[i].x + ps[j].x
            ps[i].in2.w += ps[j].in2.w
            ps[i].in2 = In { v: ps[i].in2.w, w: ps[i].in2.w + 1 }
            (m["a"] ?? 0) += m["a"] ?? 0
            xs[j] = xs[i] + xs[j]
            print("{p.x + p.in2.v} {p.f} {p.t} {p.all[i]} {ps[i].x} {ps[i].in2.w} {m["a"] ?? 0} {xs[i]}")
        }
    }
    go(2, 0, 0)
    go(1, 0, 1)
    PEP, "3 1.5 t 1 1 3 1 1\n8 3.0 tt 4 2 7 2 2\n8 3.0 tt 4 2 7 2 2\n21 6.0 tttt 12 4 15 4 4\n3 1.5 t 1 1 3 1 1\n8 3.0 tt 4 1 7 2 1\n");

modes('a place that comes from the place before it', <<<'PEP'
    struct Node { next: int, name: string }
    fn walk(all: list<Node>, from: int): string {
        let mut at = from
        let mut out = ""
        while all[at].next != at {
            out += all[at].name
            at = all[at].next
            out += all[at].name + "{all[at].next}"
        }
        out
    }
    print(walk([Node { next: 2, name: "a" }, Node { next: 1, name: "b" }, Node { next: 1, name: "c" }], 0))
    let rows = [[1, 2, 0], [2, 0, 1], [0, 1, 2]]
    let mut i = 0
    let mut j = 1
    for _ in 0..3 {
        i = rows[i][j]
        j = rows[i][j]
        print("{i}{j} {rows[i][j]} {rows[j][i]}")
    }
    PEP, "ac1cb1\n21 1 1\n10 2 2\n20 0 0\n");

modes('a variable that a call, a method or a function that remembers it has to do with', <<<'PEP'
    struct P { n: int, all: list<int> }
    fn moved(p: P, by: int): P {
        let mut c = p
        c.n += by
        c.all[0] = c.n
        c
    }
    fn add(x: int, y: int): int { x + y }
    fn go(y: int) {
        let mut p = P { n: 1, all: [1, 2] }
        let mut x = 10
        for _ in 0..2 {
            let was = fn(): int { x + y + p.all[0] }
            print("{p.n + y} {p.all[0]} {p.all.len} {add(x, y)}")
            p = moved(p, y)
            x = add(x, y)
            p.all.push(p.n + y)
            print("{p.n + y} {p.all[0]} {p.all.len} {add(x, y)} {was()} {x + y + p.all[0]}")
            p.all.insert(0, x + y)
            print("{p.all[0]} {p.all.pop() ?? 0} {p.all.len}")
        }
    }
    go(3)
    PEP, "4 1 2 13\n7 4 3 16 14 20\n16 7 3\n7 16 3 16\n10 7 4 19 32 26\n19 10 4\n");

modes('a value of an `if`, and one in only one of the ways to a place', <<<'PEP'
    fn go(y: int, n: int) {
        let mut x = 1
        for i in 0..n {
            let before = x + y
            if i % 2 == 0 { x += y } else { let same = x + y
                x = same - x }
            print("{before} {x + y}")
            x = if x > y { x + y } else { x * y }
            print("{x + y} {x * y}")
        }
    }
    go(4, 3)
    PEP, "5 9\n13 36\n13 8\n20 64\n20 24\n28 96\n");

// 5. Breakages of the optimizer that a review made on purpose and no test saw.

modes('what would stop the program does not in a loop without a round', <<<'PEP'
    fn go(a: int, b: int, n: int): int {
        let mut sum = 0
        for _ in 0..n {
            sum += a / b
            sum += a * a
            sum += a % b
        }
        sum
    }
    print(go(9223372036854775807, 0, 0))
    print(go(7, 2, 2))
    PEP, "0\n106\n");

compareOpt('a division that nobody needs still stops', <<<'PEP'
    fn go(a: int, b: int) {
        print("before")
        let unused = a / b
        print("after")
    }
    go(1, 0)
    PEP, 'Division by zero.', "before\n");

compareOpt('a product that nobody needs still stops, also in a loop', <<<'PEP'
    fn go(a: int, b: int) {
        print("before")
        for _ in 0..2 {
            let unused = a * b
        }
        print("after")
    }
    go(9223372036854775807, 2)
    PEP, 'This result does not fit in an int.', "before\n");

modes('a list that changes in each way during a loop over its places', <<<'PEP'
    struct Box { all: list<int> }
    fn longer(l: list<int>): list<int> {
        let mut c = l
        c.push(100)
        c
    }
    fn go(start: list<int>): string {
        let mut xs = start
        let mut out = ""
        for i in 0..xs.len {
            if i == 0 { xs.push(7) }
            if i == 1 { xs.insert(0, 8) }
            if i == 2 { xs = longer(xs) }
            xs[i] = xs[i] + 1
            out += "{xs[i]} "
        }
        let mut box = Box { all: xs }
        let grow = fn(l: list<int>): list<int> { l + xs }
        let mut i = 0
        let n = box.all.len
        while i < n {
            if i == 1 {
                let _ = box.all.remove(0)
                box.all.push(50)
            }
            if i == 4 { box.all = grow(box.all) }
            out += "{box.all[i]} "
            i += 1
        }
        out + "{xs.len} {box.all.len}"
    }
    print(go([1, 2, 3]))
    PEP, "2 3 3 8 3 3 7 100 50 6 12\n");

modes('a function in a field or a list, where another of a different type was', <<<'PEP'
    struct H { by: fn(int): int, n: int }
    struct T { name: string?, plain: string }
    fn twice(x: int): int { x * 2 }
    fn next(x: int): int { x + 1 }
    fn go(k: int): string {
        let mut h = H { by: twice, n: 1 }
        let mut all = [twice, next]
        let mut t = T { name: none, plain: "p" }
        let mut out = ""
        for i in 0..3 {
            out += "{h.by(i)} {all[0](i)} {t.name ?? "-"} "
            h.by = fn(x: int): int { x + k + i }
            all[0] = if i == 0 { next } else { fn(x: int): int { x * k } }
            t.name = t.plain + "{i}"
            out += "{h.by(i)} {all[0](i)} {t.name ?? "-"}\n"
            h.by = next
            if i == 1 { t.name = none }
        }
        out
    }
    print(go(10))
    PEP, "0 0 - 10 1 p0\n2 2 p0 12 10 p1\n3 20 - 14 20 p2\n\n");

compareOpt('a counter that goes one too far', <<<'PEP'
    let xs = [1, 2, 3]
    let mut i = 0
    let mut sum = 0
    while i <= xs.len {
        sum += xs[i]
        print(sum)
        i += 1
    }
    PEP, 'There is no place 3 in this list, whose `len` is 3.', "1\n3\n6\n");

compareOpt('a counter that starts below 0', <<<'PEP'
    fn go(xs: list<int>, from: int) {
        let mut i = from
        while i < xs.len {
            print(xs[i])
            i += 1
        }
    }
    go([1, 2, 3], 1)
    go([1, 2, 3], -1)
    PEP, 'There is no place -1 in this list, whose `len` is 3.', "2\n3\n");

compareOpt('an item that is read after the counter went on', <<<'PEP'
    fn go(xs: list<int>): int {
        let mut sum = 0
        let mut i = 0
        while i < xs.len {
            sum += xs[i]
            i += 1
            print(sum)
            sum += xs[i]
        }
        sum
    }
    print(go([1, 2, 3]))
    PEP, 'There is no place 3 in this list, whose `len` is 3.', "1\n5\n11\n");

modes('a value that nobody takes, in every round of a long loop, does not stay in memory', <<<'PEP'
    struct Big { a: int, b: int, c: int, d: int, e: int, f: int, g: int, h: int }
    fn make(): string { "x".repeat(500) }
    fn big(i: int): Big { Big { a: i, b: i, c: i, d: i, e: i, f: i, g: i, h: i } }
    fn go(by: fn(int): Big) {
        for i in 0..600000 {
            make()
            by(i)
        }
    }
    // A piece has less memory than a program, so it is here that keeping them shows.
    let out = async.attempt(fn() {
        go(big)
        for _ in 0..600000 { make() }
        "ok"
    })
    match out {
        Done { value } -> print(value)
        Mistake { message } -> print(message)
    }
    PEP, "ok\n");

modes('a value that nobody takes does not stay with who asked: in a function, one that is given, and one that asks itself', <<<'PEP'
    fn big(): string { "x".repeat(2000) }
    fn wrap(x: int): string {
        big()
        "ok"
    }
    fn asked(f: fn(): string, x: int): int {
        f()
        x
    }
    fn tree(d: int): list<int> {
        if d == 0 { return [1] }
        tree(d - 1)
        tree(d - 1)
        [d, d, d, d, d, d, d, d]
    }
    let out = async.attempt(fn() {
        let mut xs: list<int> = []
        for i in 0..200000 { xs.push(i) }
        let f = fn(): string { "y".repeat(3000) }
        "{xs.map(wrap).len} {xs.map(fn(x: int): int { asked(f, x) }).len} {tree(18).len}"
    })
    match out {
        Done { value } -> print(value)
        Mistake { message } -> print(message)
    }
    PEP, "200000 200000 8\n");

modes('a map that is written with a key twice does not leave the first value with who asked', <<<'PEP'
    fn one(a: string, b: string): map<string, string> { [a: "x".repeat(10000), b: "y"] }
    fn two(i: int): map<string, string> { ["a": "x".repeat(100), "b": "{i}"] }
    let out = async.attempt(fn() {
        let l = (0..100000).map(fn(i) { one("k", "k") }).len
        let mut sum = 0
        for i in 0..100000 { sum += (two(i)["b"] ?? "").len + one("p", "q").len }
        "{l} {sum}"
    })
    match out {
        Done { value } -> print(value)
        Mistake { message } -> print(message)
    }
    PEP, "100000 688890\n");

// 6. PEP_NO_OPTIMIZE environment switch disables optimization cleanly.
putenv('PEP_NO_OPTIMIZE=1');
try {
    same('PEP_NO_OPTIMIZE=1 runs identically', ["1 7 5\n", '', 0], program(<<<'PEP'
        let mut x = 1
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
