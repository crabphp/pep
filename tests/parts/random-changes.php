<?php

declare(strict_types=1);

// Random programs that ask for the same few things again and again while their variables change, against PHP and, as modes() does,
// against the same program without the optimizer. It is what finds a value that was worked out before a change and used after it.
// The other random programs hardly can: nearly each of their expressions has a number or a part of its own, so none comes twice.

require __DIR__ . '/../support.php';

final class RandomChanges
{
    /** What a program begins with, in Pep. Lists have at least four items, `i` and `j` and what is in `at` are places in them. */
    private const string DECLARED = <<<'PEP'
        struct Q { w: int, v: int }
        struct P { n: int, f: float, t: string, q: Q, l: list<int> }
        struct H { by: fn(int): int, n: int }
        enum Way { Gone, Some { count: int, size: float } }
        fn add(x: int, y: int): int { x + y }
        fn half(x: float): float { x * 0.5 }
        fn twice(x: int): int { x * 2 }
        fn next(x: int): int { x + 1 }
        fn moved(p: P, by: int): P {
            let mut c = p
            c.n += by
            c.q.w = c.n
            c.l[0] = by
            c
        }
        fn turned(l: list<int>, x: int): list<int> {
            let mut c = l
            c.push(x)
            c[0] = c.pop() ?? 0
            c
        }

        PEP;

    private const string DECLARED_PHP = <<<'PHP'
        function add($x, $y) { return $x + $y; }
        function half($x) { return $x * 0.5; }
        function twice($x) { return $x * 2; }
        function following($x) { return $x + 1; }
        function moved($p, $by) { $p['n'] += $by; $p['q']['w'] = $p['n']; $p['l'][0] = $by; return $p; }
        function turned($l, $x) { $l[0] = $x; return $l; }
        function p($v) { static $n = 0; if (++$n > 3000) throw new Over(); echo is_bool($v) ? ($v ? 'true' : 'false') : (is_float($v) ? json_encode($v, JSON_PRESERVE_ZERO_FRACTION) : $v), "\n"; }
        // What grows too far is no longer what this is about, and an int becomes a float in PHP then.
        function small($all) { foreach ($all as $v) if (is_array($v)) small($v); elseif (is_string($v) ? strlen($v) > 2000 : (is_int($v) ? abs($v) > 1e9 : is_float($v) && abs($v) > 1e6)) throw new Over(); }

        PHP;

    private int $names = 0;

    /** @var array<string, list<array{string, string}>> The few expressions of this program, by type. */
    private array $asked = [];

    /** @return array{string, string} */
    public function make(): array
    {
        $pep = self::DECLARED;
        $php = self::DECLARED_PHP;
        $calls = $same = '';
        for ($i = mt_rand(0, 2); $i > 0; $i--) {
            [$a, $b] = $this->body();
            $pep .= "fn work{$i}(c: int, h: float, u: string) {\n{$a}}\n";
            $php .= "function work{$i}(\$c, \$h, \$u) {\n{$b}}\n";
            $calls .= "work{$i}(5, 1.5, \"u\")\nwork{$i}(0, 0.25, \"\")\n";
            $same .= "work{$i}(5, 1.5, 'u');\nwork{$i}(0, 0.25, '');\n";
        }
        [$a, $b] = $this->body();

        return ["{$pep}let c = 3\nlet h = 0.5\nlet u = \"w\"\n{$a}{$calls}", "{$php}function script() {\n\$c = 3;\n\$h = 0.5;\n\$u = 'w';\n{$b}{$same}}\nscript();\n"];
    }

    /** All variables, and then statements. */
    private function body(): array
    {
        $n = static fn(): int => mt_rand(-3, 9);
        $f = static fn(): string => json_encode((float) mt_rand(-6, 12) / 4, JSON_PRESERVE_ZERO_FRACTION);
        $t = static fn(): string => ['""', '"a"', '"bc"'][mt_rand(0, 2)];
        $list = static fn(callable $of): string => '[' . implode(', ', array_map($of, range(0, 3))) . ']';
        $places = [0, 1, 2, 3];
        shuffle($places);
        $at = '[' . implode(', ', $places) . ']';
        $one = static fn(): array => [
            "P { n: {$n()}, f: {$f()}, t: {$t()}, q: Q { w: {$n()}, v: {$n()} }, l: {$list($n)} }",
        ];
        $pep = '';
        $same = '';
        $values = [
            'a' => (string) $n(), 'b' => (string) $n(), 'd' => mt_rand(0, 1) ? '[3][0]' : '3', 'i' => (string) mt_rand(0, 3), 'j' => (string) mt_rand(0, 3),
            'f' => $f(), 'g' => $f(), 's' => $t(), 't' => $t(), 'y' => 'true', 'z' => 'false',
            'xs' => $list($n), 'at' => $at, 'fs' => $list($f), 'ts' => $list($t), 'r' => $one()[0], 'ps' => $list(static fn(): string => $one()[0]), 'rows' => $list(static fn(): string => $list($n)),
            'o' => 'none', 'm' => '[1: 2, 3: 4]', 'k' => 'H { by: twice, n: 1 }', 'e' => 'Way.Gone',
        ];
        $types = ['o' => ': int?', 'm' => ': map<int, int>'];
        foreach ($values as $name => $value) {
            $pep .= "let mut {$name}" . ($types[$name] ?? '') . " = {$value}\n";
            // `P { n: 1, q: Q { w: 1 } }` is `['n' => 1, 'q' => ['w' => 1]]`.
            $value = preg_replace(['/\b[PQH] \{ /', '/ \}/', '/\b([a-z]+): /', '/\b([0-9]+): /'], ['[', ']', "'\\1' => ", '\1 => '], $value);
            $same .= "\${$name} = " . strtr($value, ['none' => 'null', 'Way.Gone' => '[0]', 'twice' => 'twice(...)', '[3][0]' => '3']) . ";\n";
        }
        $this->asked = ['int' => [], 'float' => [], 'string' => [], 'bool' => [], 'place' => []];
        foreach (['int' => 5, 'float' => 3, 'string' => 2, 'bool' => 2, 'place' => 2] as $type => $count) {
            for (; $count > 0; $count--) {
                $this->asked[$type][] = $this->expression($type);
            }
        }
        [$a, $b] = $this->statements(mt_rand(6, 16), 2);

        return [$pep . $a, $same . $b];
    }

    /** One without a number of its own, so that it is the same each time that it is asked for. The third is what it is made of, for a sum or the like. */
    private function expression(string $type): array
    {
        $a = $this->leaf($type);
        $b = $this->leaf($type);
        if ($type === 'int') {
            $sign = ['+', '-', '*', '&', '|', '^', '+', '*'][mt_rand(0, 7)];
            [$q, $s] = $this->leaf('float');
            [$t, $u] = $this->leaf('string');

            return match (mt_rand(0, 11)) {
                0, 1, 2, 3, 4 => ["{$a[0]} {$sign} {$b[0]}", "({$a[1]} {$sign} {$b[1]})", [$a, $b]],
                5 => ["add({$a[0]}, {$b[0]})", "add({$a[1]}, {$b[1]})"],
                6 => ["{$a[0]}.max({$b[0]})", "max({$a[1]}, {$b[1]})"],
                7 => ["{$a[0]} / c.max(2)", "intdiv({$a[1]}, max(2, \$c))"],
                8 => ["({$q}).floor().toInt()", "((int) floor({$s}))"],
                9 => ["({$t}).len", "strlen({$u})"],
                default => $a,
            };
        }
        if ($type === 'float') {
            $sign = ['+', '-', '*'][mt_rand(0, 2)];
            [$c, $d] = $this->leaf('int');

            return match (mt_rand(0, 6)) {
                0, 1, 2 => ["{$a[0]} {$sign} {$b[0]}", "({$a[1]} {$sign} {$b[1]})", [$a, $b]],
                3 => ["half({$a[0]})", "half({$a[1]})"],
                4 => ["({$a[0]}).abs()", "abs({$a[1]})"],
                5 => ["({$c}).toFloat()", "((float) {$d})"],
                default => $a,
            };
        }
        if ($type === 'string') {
            [$c, $d] = $this->leaf('int');

            return [["{$a[0]} + {$b[0]}", "({$a[1]} . {$b[1]})", [$a, $b]], $a, ["\"{{$c}}{{$a[0]}}\"", "({$d} . {$a[1]})"]][mt_rand(0, 2)];
        }
        if ($type === 'bool') {
            $sign = ['<', '<=', '>', '==', '!='][mt_rand(0, 4)];
            [$x, $y] = [$this->leaf($of = ['int', 'float', 'string'][mt_rand(0, 2)]), $this->leaf($of)];
            $sign = $of === 'string' ? '==' : $sign;

            return [["({$x[0]} {$sign} {$y[0]})", "({$x[1]} {$sign} {$y[1]})"], ["({$x[0]} {$sign} {$y[0]})", "({$x[1]} {$sign} {$y[1]})"], ['(y && z)', '($y && $z)'], ['y', '$y']][mt_rand(0, 3)];
        }

        return $a;
    }

    /** A variable, or what is somewhere in one. */
    private function leaf(string $type): array
    {
        $i = $this->place();
        $j = $this->place();

        return match ($type) {
            'int' => [
                ['a', '$a'], ['b', '$b'], ['d', '$d'], ['c', '$c'], ['a', '$a'], ['b', '$b'], ['i', '$i'],
                ["xs[{$i[0]}]", "\$xs[{$i[1]}]"], ["xs[{$i[0]}]", "\$xs[{$i[1]}]"], ['r.n', "\$r['n']"], ['r.q.w', "\$r['q']['w']"], ['r.q.v', "\$r['q']['v']"],
                ["r.l[{$i[0]}]", "\$r['l'][{$i[1]}]"], ["ps[{$i[0]}].n", "\$ps[{$i[1]}]['n']"], ["ps[{$i[0]}].q.w", "\$ps[{$i[1]}]['q']['w']"],
                ["ps[{$i[0]}].l[{$j[0]}]", "\$ps[{$i[1]}]['l'][{$j[1]}]"], ["rows[{$i[0]}][{$j[0]}]", "\$rows[{$i[1]}][{$j[1]}]"],
                ['(o ?? a)', '($o ?? $a)'], ['(m[b] ?? d)', '($m[$b] ?? $d)'], ['k.n', "\$k['n']"], ['k.by(a)', "\$k['by'](\$a)"],
                ['(if let x = o { x + a } else { b })', '($o !== null ? $o + $a : $b)'], ['(match e { Some { count } -> count, _ -> a })', '($e[0] === 1 ? $e[1] : $a)'], ['xs.len', 'count($xs)'],
            ][mt_rand(0, 23)],
            'float' => [
                ['f', '$f'], ['g', '$g'], ['h', '$h'], ['f', '$f'], ["fs[{$i[0]}]", "\$fs[{$i[1]}]"], ["fs[{$i[0]}]", "\$fs[{$i[1]}]"], ['r.f', "\$r['f']"], ["ps[{$i[0]}].f", "\$ps[{$i[1]}]['f']"],
                ['(match e { Some { size } -> size, _ -> g })', '($e[0] === 1 ? $e[2] : $g)'],
            ][mt_rand(0, 8)],
            'string' => [['s', '$s'], ['t', '$t'], ['u', '$u'], ["ts[{$i[0]}]", "\$ts[{$i[1]}]"], ['r.t', "\$r['t']"], ["ps[{$i[0]}].t", "\$ps[{$i[1]}]['t']"]][mt_rand(0, 5)],
            'bool' => [['y', '$y'], ['z', '$z']][mt_rand(0, 1)],
            'place' => [["at[{$i[0]}]", "\$at[{$i[1]}]"], ["at[{$i[0]}]", "\$at[{$i[1]}]"], ['j', '$j'], ["(a & 3)", '($a & 3)']][mt_rand(0, 3)],
        };
    }

    private function place(): array
    {
        return [['i', '$i'], ['i', '$i'], ['j', '$j'], ['0', '0'], ['at[i]', '$at[$i]']][mt_rand(0, 4)];
    }

    private function asked(string $type): array
    {
        return mt_rand(0, 5) === 0 ? $this->expression($type) : $this->asked[$type][array_rand($this->asked[$type])];
    }

    private function statements(int $count, int $depth): array
    {
        $pep = $php = '';
        for (; $count > 0; $count--) {
            $mark = $this->names++;
            [$a, $b] = $this->statement($depth);
            // So that shrink.php can leave it out of both.
            $pep .= "//< {$mark}\n{$a}//> {$mark}\n";
            $php .= "//< {$mark}\n{$b}//> {$mark}\n";
        }

        return [$pep, $php];
    }

    private function statement(int $depth): array
    {
        $kind = mt_rand(0, $depth > 0 ? 15 : 11);
        $id = $this->names++;
        $type = ['int', 'int', 'int', 'float', 'float', 'string', 'bool'][mt_rand(0, 6)];
        [$a, $b] = $this->asked($type);
        if ($kind < 3) {
            return ["print({$a})\n", "p({$b});\n"];
        }
        if ($kind === 3) {
            // A value that is kept, and said once more after something else.
            [$c, $d] = $this->change();

            return ["let v{$id} = {$a}\n{$c}print(v{$id})\nprint({$a})\n", "\$v{$id} = {$b};\n{$d}p(\$v{$id});\np({$b});\n"];
        }
        if ($kind === 4) {
            // A function that remembers them as they are now.
            [$c, $d] = $this->change();

            return ["let v{$id} = fn(): {$type} { {$a} }\n{$c}print(v{$id}())\nprint({$a})\n", "\$v{$id} = fn() => {$b};\n{$d}p(\$v{$id}());\np({$b});\n"];
        }
        if ($kind < 8) {
            return $this->change();
        }
        if ($kind < 12) {
            return $this->intoItself();
        }
        [$c, $d] = $this->statements(mt_rand(1, 5), $depth - 1);
        // What a round makes larger must not go on for ever.
        $c = "if a.abs() > 500 { a = 2 }\nif b.abs() > 500 { b = -1 }\nif f.abs() > 500 { f = 1.5 }\nif g.abs() > 500 { g = 0.5 }\nif s.len > 30 { s = \"s\" }\n{$c}";
        $d = "if (abs(\$a) > 500) \$a = 2;\nif (abs(\$b) > 500) \$b = -1;\nif (abs(\$f) > 500) \$f = 1.5;\nif (abs(\$g) > 500) \$g = 0.5;\nif (strlen(\$s) > 30) \$s = 's';\n{$d}";
        if ($kind === 12) {
            [$x, $y] = $this->asked('bool');
            [$e, $f] = $this->statements(mt_rand(1, 3), $depth - 1);

            return ["if {$x} {\n{$c}} else {\n{$e}}\n", "if ({$y}) {\n{$d}} else {\n{$f}}\n"];
        }
        if ($kind === 13) {
            return ["for n{$id} in 0..xs.len.min(4) {\na += xs[n{$id}]\n{$c}print(n{$id} + a)\n}\n", "for (\$n{$id} = 0, \$l{$id} = min(4, count(\$xs)); \$n{$id} < \$l{$id}; \$n{$id}++) {\n\$a += \$xs[\$n{$id}];\n{$d}p(\$n{$id} + \$a);\n}\n"];
        }
        if ($kind === 14) {
            return ["for x{$id} in fs {\ng = x{$id} + h\n{$c}print(x{$id} + h)\n}\n", "foreach (\$fs as \$x{$id}) {\n\$g = \$x{$id} + \$h;\n{$d}p(\$x{$id} + \$h);\n}\n"];
        }

        return ["let mut n{$id} = 0\nwhile n{$id} < 3 {\n{$c}n{$id} += 1\n}\n", "\$n{$id} = 0;\nwhile (\$n{$id} < 3) {\n{$d}\$n{$id} += 1;\n}\n"];
    }

    /** Puts what is asked for into something that it is worked out from, as `a += b` does for `a + b`, and asks for it before and after. */
    private function intoItself(): array
    {
        $type = ['int', 'int', 'float', 'string'][mt_rand(0, 3)];
        $sides = [];
        foreach ($this->asked[$type] as $asked) {
            foreach ($asked[2] ?? [] as $side) {
                // Only what can be assigned. `i` and `j` have to stay places.
                if (preg_match('/^(?:[abdfgst]|(?:xs|fs|ts)\[.*\]|(?:r|ps\[.*\]|k)\.(?!len|l\[).*|rows\[.*\]\[.*\]|r\.l\[.*\])$/', $side[0]) === 1 && !str_contains($side[0], '(')) {
                    $sides[] = [$asked, $side];
                }
            }
        }
        if ($sides === []) {
            return ["print(at[i])\ni = at[i]\nprint(at[i])\n", "p(\$at[\$i]);\n\$i = \$at[\$i];\np(\$at[\$i]);\n"];
        }
        [[$pep, $php, [$left, $right]], $side] = $sides[array_rand($sides)];
        $sign = substr($pep, strlen($left[0]) + 1, 1);
        $before = mt_rand(0, 1) ? ["print({$pep})\n", "p({$php});\n"] : ['', ''];
        $change = $side === $left && mt_rand(0, 1) ? "{$left[0]} {$sign}= {$right[0]}" : "{$side[0]} = {$pep}";
        [$c, $d] = mt_rand(0, 3) === 0 ? $this->change() : ['', ''];

        return ["{$before[0]}{$change}\n{$c}print({$pep})\n", "{$before[1]}{$side[1]} = {$php};\n{$d}small(get_defined_vars());\np({$php});\n"];
    }

    /** Changes a variable or something in it, mostly with what was asked for before. */
    private function change(): array
    {
        [$a, $b] = $this->asked('int');
        [$f, $g] = $this->asked('float');
        [$s, $t] = $this->asked('string');
        [$c, $d] = $this->asked('place');
        [$i, $j] = $this->place();
        $changes = [
            // A number, in each way that there is.
            ...array_fill(0, 5, $this->number([['a', '$a'], ['b', '$b'], ['d', '$d']][mt_rand(0, 2)], [$a, $b])),
            $this->number(['r.n', "\$r['n']"], [$a, $b]), $this->number(['r.q.w', "\$r['q']['w']"], [$a, $b]),
            $this->number(["xs[{$i}]", "\$xs[{$j}]"], [$a, $b]), $this->number(["xs[{$i}]", "\$xs[{$j}]"], [$a, $b]), $this->number(["ps[{$i}].n", "\$ps[{$j}]['n']"], [$a, $b]),
            $this->number(["ps[{$i}].q.w", "\$ps[{$j}]['q']['w']"], [$a, $b]), $this->number(["rows[{$i}][j]", "\$rows[{$j}][\$j]"], [$a, $b]), $this->number(["r.l[{$i}]", "\$r['l'][{$j}]"], [$a, $b]),
            ["(m[b] ?? a) += {$a}\n", "\$new = {$b};\n\$m[\$b] = (\$m[\$b] ?? \$a) + \$new;\n"], ["m[a] = {$a}\n", "\$m[\$a] = {$b};\n"], ["(o ?? d) += {$a}\n", "\$new = {$b};\n\$o = (\$o ?? \$d) + \$new;\n"], ["o = {$a}\n", "\$o = {$b};\n"], ["o = none\n", "\$o = null;\n"],
            // A place, from the list that it is a place in.
            ["i = {$c}\n", "\$i = {$d};\n"], ["i = at[i]\n", "\$i = \$at[\$i];\n"], ["j = {$c}\n", "\$j = {$d};\n"], ["at[{$i}] = {$c}\n", "\$at[{$j}] = {$d};\n"],
            // Floats, texts and bools.
            ...array_fill(0, 3, $this->float([['f', '$f'], ['g', '$g']][mt_rand(0, 1)], [$f, $g])), $this->float(['r.f', "\$r['f']"], [$f, $g]), $this->float(["fs[{$i}]", "\$fs[{$j}]"], [$f, $g]), $this->float(["ps[{$i}].f", "\$ps[{$j}]['f']"], [$f, $g]),
            ["s += {$s}\n", "\$s .= {$t};\n"], ["t = {$s}\n", "\$t = {$t};\n"], ["ts[{$i}] = {$s}\n", "\$ts[{$j}] = {$t};\n"], ["ts[{$i}] += {$s}\n", "\$new = {$t};\n\$ts[{$j}] .= \$new;\n"], ["r.t = {$s}\n", "\$r['t'] = {$t};\n"], ["ps[{$i}].t += {$s}\n", "\$new = {$t};\n\$ps[{$j}]['t'] .= \$new;\n"],
            ["y = {$this->asked('bool')[0]}\n", null], ["z = !z\n", "\$z = !\$z;\n"],
            // Whole lists and structs, and parts of one that go into another.
            ["xs.push({$a})\n", "\$xs[] = {$b};\n"], ["xs.insert({$i}, {$a})\n", "\$new = {$b};\narray_splice(\$xs, {$j}, 0, [\$new]);\n"], ["xs.push(a)\nlet _ = xs.remove({$i})\n", "\$xs[] = \$a;\narray_splice(\$xs, {$j}, 1);\n"],
            ["xs = turned(xs, {$a})\n", "\$xs = turned(\$xs, {$b});\n"], ["xs = rows[{$i}]\n", "\$xs = \$rows[{$j}];\n"], ["rows[{$i}] = xs\n", "\$rows[{$j}] = \$xs;\n"], ["r.l = xs\n", "\$r['l'] = \$xs;\n"],
            ["r = moved(r, {$a})\n", "\$r = moved(\$r, {$b});\n"], ["r = ps[{$i}]\n", "\$r = \$ps[{$j}];\n"], ["ps[{$i}] = r\n", "\$ps[{$j}] = \$r;\n"], ["ps[i] = ps[j]\n", "\$ps[\$i] = \$ps[\$j];\n"], ["ts[i] = ts[j]\n", "\$ts[\$i] = \$ts[\$j];\n"],
            ["r.q = ps[{$i}].q\n", "\$r['q'] = \$ps[{$j}]['q'];\n"], ["ps[{$i}].q = r.q\n", "\$ps[{$j}]['q'] = \$r['q'];\n"], ["r = P { ...r, n: {$a} }\n", "\$r['n'] = {$b};\n"], ["r.q = Q { w: r.q.v, v: r.q.w }\n", "\$r['q'] = ['w' => \$r['q']['v'], 'v' => \$r['q']['w']];\n"],
            ["k.by = next\n", "\$k['by'] = following(...);\n"], ["k.by = twice\n", "\$k['by'] = twice(...);\n"], ["k.n = k.by({$a})\n", "\$k['n'] = \$k['by']({$b});\n"], ["e = Way.Some { count: {$a}, size: f }\n", "\$e = [1, {$b}, \$f];\n"], ["e = Way.Gone\n", "\$e = [0];\n"],
            ["let _ = [a, b].map(fn(x) { x + a })\n(a, b)\n", null],
        ];
        do {
            [$pep, $php] = $changes[array_rand($changes)];
        } while ($php === null);

        return [$pep, "{$php}small(get_defined_vars());\n"];
    }

    /** @param array{string, string} $to @param array{string, string} $by */
    private function number(array $to, array $by): array
    {
        $sign = ['+', '-', '*', '&', '|', '^', '+', '+'][mt_rand(0, 7)];

        return match (mt_rand(0, 4)) {
            0 => ["{$to[0]} = {$by[0]}\n", "{$to[1]} = {$by[1]};\n"],
            // With itself on either side, and with the variable that is asked for most.
            1 => ["{$to[0]} = b {$sign} {$to[0]}\n", "{$to[1]} = \$b {$sign} {$to[1]};\n"],
            2 => ["{$to[0]} {$sign}= a\n", "{$to[1]} {$sign}= \$a;\n"],
            3 => ["{$to[0]} %= d.abs().max(2)\n", "{$to[1]} %= max(2, abs(\$d));\n"],
            4 => ["{$to[0]} {$sign}= {$by[0]}\n", "\$new = {$by[1]};\n{$to[1]} {$sign}= \$new;\n"],
        };
    }

    /** @param array{string, string} $to @param array{string, string} $by */
    private function float(array $to, array $by): array
    {
        $sign = ['+', '-', '*'][mt_rand(0, 2)];

        return match (mt_rand(0, 3)) {
            0 => ["{$to[0]} = {$by[0]}\n", "{$to[1]} = {$by[1]};\n"],
            1 => ["{$to[0]} = g {$sign} {$to[0]}\n", "{$to[1]} = \$g {$sign} {$to[1]};\n"],
            2 => ["{$to[0]} {$sign}= f\n", "{$to[1]} {$sign}= \$f;\n"],
            3 => ["{$to[0]} {$sign}= {$by[0]}\n", "\$new = {$by[1]};\n{$to[1]} {$sign}= \$new;\n"],
        };
    }

    /** What a program prints, or null when one of its values grows too far. */
    public static function twin(string $php, string $namespace): ?string
    {
        $isOver = false;
        ob_start();
        try {
            eval("namespace {$namespace};\nclass Over extends \\Exception {}\n{$php}");
        } catch (Exception $over) {
            if (!str_ends_with($over::class, '\Over')) {
                throw $over;
            }
            $isOver = true;
        } finally {
            $printed = (string) ob_get_clean();
        }

        return $isOver ? null : $printed;
    }
}

for ($i = 0; $i < 40; $i++) {
    [$pep, $php] = (new RandomChanges())->make();
    $expected = RandomChanges::twin($php, "Changes{$i}");
    if ($expected !== null && !modes("random changes {$i}", $pep, $expected)) {
        $place = sys_get_temp_dir() . "/pep-failed-{$seed}-{$share}-{$i}";
        file_put_contents("{$place}.pep", $pep);
        file_put_contents("{$place}.php", "<?php\nnamespace Changes{$i};\nclass Over extends \\Exception {}\n{$php}");
        echo "  the program is {$place}.pep, and {$place}.php does the same\n";
        break;
    }
}
