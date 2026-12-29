<?php

declare(strict_types=1);

// What lists and maps can do, and whole values compared, against PHP and in every mode of memory.

use Pep\Compiler;

require __DIR__ . '/../support.php';

/** Random work on a few lists and maps. PHP does the same while the program is written, so nothing has to be translated. */
final class RandomLists
{
    private const array TYPES = ['int' => 'int', 'float' => 'float', 'string' => 'string', 'S' => 'S', 'list<int>' => 'list<int>', 'string?' => 'string?', 'E' => 'E', 'map<string, int>' => 'map<string, int>'];

    private string $source = "struct S { t: string, n: int? = none, tags: list<string> = [] }\nenum E { Empty, Two { a: string, b: list<float> }, One { s: S } }\n";
    private string $expected = '';
    private int $names = 0;

    /** @return array{string, string} */
    public function make(): array
    {
        foreach (self::TYPES as $type) {
            $this->work($type);
        }
        for ($i = 0; $i < 3; $i++) {
            $this->maps(random(['int', 'string', 'S']), random([true, false]));
        }

        return [$this->source, $this->expected];
    }

    private function say(string $source, string $expected): void
    {
        $this->source .= "print({$source})\n";
        $this->expected .= "{$expected}\n";
    }

    /** What an `assert` shows is a value of any type as text, so it is used here as well: see text(). */
    private function work(string $type): void
    {
        $id = 'l' . $this->names++;
        $list = $this->some($type);
        $isInOrder = in_array($type, ['int', 'float', 'string'], true);
        $this->source .= "let mut {$id}: list<{$type}> = {$this->written($list, "list<{$type}>")}\nlet mut {$id}kept: list<list<{$type}>> = []\n";
        $kept = [];
        for ($i = 0; $i < 25; $i++) {
            [$from, $to, $value, $more] = [mt_rand(-6, 6), mt_rand(-6, 6), $this->value($type), $this->some($type)];
            [$x, $m] = [$this->written($value, $type), $this->written($more, "list<{$type}>")];
            $same = $this->place($list, $value);
            switch (mt_rand(0, $isInOrder ? 18 : 14)) {
                case 0:
                    $kept[] = array_slice($list, 0);
                    $this->source .= "{$id}kept.push({$id})\n";
                    break;
                case 1:
                    $this->source .= "{$id} = {$id}.slice({$from})\n";
                    $list = $this->slice($list, $from, PHP_INT_MAX);
                    break;
                case 2:
                    // The slice stays what it was, whatever comes after it.
                    $this->source .= "let s{$id}{$i} = {$id}.slice({$from}, {$to})\n{$id}.push({$x})\nif {$id}.len > 2 { {$id}[0] = {$id}[1] }\n{$id}kept.push(s{$id}{$i})\n";
                    $kept[] = $this->slice($list, $from, $to);
                    $list[] = $value;
                    if (count($list) > 2) {
                        $list[0] = $list[1];
                    }
                    break;
                case 3:
                    $this->say("\"{{$id}.contains({$x})} {{$id}.indexOf({$x}) ?? -1}\"", ($same < 0 ? 'false' : 'true') . " {$same}");
                    break;
                case 4:
                    $isLast = mt_rand(0, 1) === 1;
                    $found = $list === [] ? null : $list[$isLast ? count($list) - 1 : 0];
                    $name = $isLast ? 'last' : 'first';
                    // What may be missing is compared as a whole.
                    $this->say("{$id}.{$name}() == {$x}", $found !== null && $this->same($found, $value) || ($found === null && $value === null) ? 'true' : 'false');
                    $this->source .= "let f{$id}{$i} = {$id}.{$name}()\n{$id}.insert(0, {$x})\nif let g = f{$id}{$i} { {$id}.push(g) }\n";
                    array_unshift($list, $value);
                    if ($found !== null) {
                        $list[] = $found;
                    }
                    break;
                case 5:
                    $at = mt_rand(0, count($list));
                    $this->source .= "{$id}.insert({$at}, {$x})\n";
                    array_splice($list, $at, 0, [$value]);
                    break;
                case 6:
                    if ($list !== []) {
                        $at = mt_rand(0, count($list));
                        $this->source .= "{$id}.insert({$at}, {$id}[{$id}.len / 2])\n";
                        array_splice($list, $at, 0, [$list[intdiv(count($list), 2)]]);
                    }
                    break;
                case 7:
                    $isThere = $from >= 0 && $from < count($list);
                    $gone = $isThere ? array_splice($list, $from, 1)[0] : null;
                    $this->say("{$id}.remove({$from}) == {$x}", ($gone === null ? $value === null : $value !== null && $this->same($gone, $value)) ? 'true' : 'false');
                    break;
                case 8:
                    $this->source .= "{$id}kept.push({$id}.reversed())\n";
                    $kept[] = array_reverse($list);
                    break;
                case 9:
                    $this->source .= "{$id} = {$m} + {$id} + {$id}.slice(-1)\n";
                    $list = [...$more, ...$list, ...array_slice($list, -1)];
                    break;
                case 10:
                    $this->source .= random(["{$id} += {$m}\n", "{$id} = {$id} + {$m}\n", "let m{$id}{$i}: list<{$type}> = {$m}\n{$id} += m{$id}{$i}\n", "let mut m{$id}{$i}: list<{$type}> = {$m}\n{$id} += m{$id}{$i}\n"]);
                    array_push($list, ...$more);
                    break;
                case 11:
                    if (count($list) < 30) {
                        $this->source .= random(["{$id} += {$id}\n", "{$id} = {$id} + {$id}\n", "{$id} += {$id}.slice(0)\n"]);
                        array_push($list, ...$list);
                    }
                    break;
                case 12:
                    if (mt_rand(0, 2) === 0) {
                        $this->source .= "{$id}.clear()\n";
                        $list = [];
                    }
                    break;
                case 13:
                    $isSame = count($list) === count($more) && $this->same($list, $more);
                    $this->say("\"{{$id} == {$m}} {{$id} != {$id}.slice(0)} {{$id}kept.contains({$id})} {{$m} == {$id}}\"", ($isSame ? 'true' : 'false') . ' false ' . ($this->place($kept, $list) < 0 ? 'false' : 'true') . ' ' . ($isSame ? 'true' : 'false'));
                    break;
                case 14:
                    $this->source .= "for i, q in {$id} { if i < 3 { {$id}.insert(i, q)\n {$id}.remove({$id}.len - 1) } }\n";
                    foreach ($list as $at => $item) {
                        if ($at < 3) {
                            array_splice($list, $at, 0, [$item]);
                            array_pop($list);
                        }
                    }
                    break;
                case 15:
                    $this->source .= "{$id}kept.push({$id}.unique())\n";
                    $kept[] = array_values(array_unique($list, $type === 'string' ? SORT_STRING : SORT_REGULAR));
                    break;
                case 16:
                    [$low, $high] = $list === [] ? [null, null] : [min($list), max($list)];
                    $this->say("\"{{$id}.min() == {$x}} {{$id}.max() == {$x}} {{$id}.min() == {$id}.sorted().first()} {{$id}.max() == {$id}.sorted().last()}\"", ($low !== null && $this->same($low, $value) ? 'true' : 'false') . ' ' . ($high !== null && $this->same($high, $value) ? 'true' : 'false') . ' true true');
                    break;
                case 17:
                    if ($type !== 'string') {
                        $this->say("{$id}.sum()", $type === 'int' ? (string) array_sum($list) : json_encode((float) array_sum($list), JSON_PRESERVE_ZERO_FRACTION));
                    }
                    break;
                case 18:
                    $this->source .= "{$id} = {$id}.unique().sorted()\n";
                    $list = array_values(array_unique($list, $type === 'string' ? SORT_STRING : SORT_REGULAR));
                    sort($list, $type === 'string' ? SORT_STRING : SORT_REGULAR);
                    break;
            }
        }
        $this->say("{$id} == {$this->written($list, "list<{$type}>")}", 'true');
        $this->say("{$id}kept == {$this->written($kept, "list<list<{$type}>>")}", 'true');
        $this->source .= "assert {$id} == {$this->written($list, "list<{$type}>")}\n";
    }

    private function maps(string $type, bool $isText): void
    {
        $id = 'm' . $this->names++;
        $key = $isText ? 'string' : 'int';
        $of = "map<{$key}, {$type}>";
        $map = $this->entries($type, $isText);
        $this->source .= "let mut {$id}: {$of} = {$this->written($map, $of)}\nlet {$id}old = {$id}\n";
        $old = $map;
        for ($i = 0; $i < 12; $i++) {
            $more = $this->entries($type, $isText);
            $m = $this->written($more, $of);
            $name = $isText ? 'k' . mt_rand(0, 5) : mt_rand(0, 5);
            $isSame = count($map) === count($more) && $this->same($map, $more);
            switch (mt_rand(0, 5)) {
                case 0:
                    $this->source .= "{$id} = {$id}.merged({$m})\n";
                    $map = array_replace($map, $more);
                    break;
                case 1:
                    $this->source .= "{$id} = {$id}old.merged({$id})\n";
                    $map = array_replace($old, $map);
                    break;
                case 2:
                    $this->source .= "{$id}.remove({$this->written($name, $key)})\n";
                    unset($map[$name]);
                    break;
                case 3:
                    $this->say("\"{{$id} == {$m}} {{$id} != {$m}} {{$id} == {$id}.merged({$id})}\"", $isSame ? 'true false true' : 'false true true');
                    break;
                case 4:
                    if (mt_rand(0, 2) === 0) {
                        $this->source .= "{$id}.clear()\n";
                        $map = [];
                    }
                    break;
                case 5:
                    $value = $this->value($type);
                    $this->source .= "{$id}[{$this->written($name, $key)}] = {$this->written($value, $type)}\n";
                    $map[$name] = $value;
                    break;
            }
        }
        // In another order it is the same map, and its keys are in the order in which they came.
        $this->say("{$id} == {$this->written(array_reverse($map, true), $of)}", 'true');
        $this->say("{$id}.keys() == {$this->written(array_keys($map), "list<{$key}>")}", 'true');
        $this->say("{$id}old == {$this->written($old, $of)}", 'true');
    }

    /** @return array<mixed> */
    private function entries(string $type, bool $isText): array
    {
        $map = [];
        for ($i = mt_rand(0, 3); $i > 0; $i--) {
            $map[$isText ? 'k' . mt_rand(0, 5) : mt_rand(0, 5)] = $this->value($type);
        }

        return $map;
    }

    /** @param list<mixed> $list @return list<mixed> */
    private function slice(array $list, int $from, int $to): array
    {
        $place = static fn(int $at): int => max(0, min(count($list), $at < 0 ? $at + count($list) : $at));

        return array_slice($list, $place($from), max(0, $place($to) - $place($from)));
    }

    private function same(mixed $a, mixed $b): bool
    {
        if (is_array($a) && is_array($b)) {
            return count($a) === count($b) && array_all($a, fn(mixed $item, int|string $key): bool => array_key_exists($key, $b) && $this->same($item, $b[$key]));
        }

        // 0.0 and -0.0 are the same.
        return is_float($a) && is_float($b) ? $a == $b : $a === $b;
    }

    /** @param list<mixed> $list */
    private function place(array $list, mixed $value): int
    {
        foreach ($list as $at => $item) {
            if ($this->same($item, $value)) {
                return $at;
            }
        }

        return -1;
    }

    /** @return list<mixed> */
    private function some(string $type): array
    {
        $list = [];
        for ($i = random([0, 1, 2, 3, 6]); $i > 0; $i--) {
            $list[] = $this->value($type);
        }

        return $list;
    }

    /** Out of few, so that some are the same. */
    private function value(string $type): mixed
    {
        return match ($type) {
            'int' => random([0, 1, 2, 3, -1, -7, 1 << 40]),
            'float' => random([0.0, -0.0, 0.5, -1.5, 1e300, 3.0]),
            'string' => random(['', 'a', 'b', 'ab', 'é', 'a much longer text that needs more than one word']),
            'string?' => random([null, '', 'a', 'b']),
            'list<int>' => random([[], [1], [1, 2], [2, 1]]),
            'map<string, int>' => random([[], ['a' => 1], ['a' => 1, 'b' => 2], ['b' => 2, 'a' => 1]]),
            'S' => ['t' => random(['', 'a', 'b']), 'n' => random([null, 0, 1]), 'tags' => random([[], ['a'], ['a', 'b']])],
            'E' => random([[0], [1, random(['a', 'b']), random([[], [0.5], [-0.0], [0.0]])], [2, $this->value('S')]]),
        };
    }

    private function written(mixed $value, string $type): string
    {
        if ($type[-1] === '?') {
            return $value === null ? 'none' : $this->written($value, substr($type, 0, -1));
        }
        if (str_starts_with($type, 'list<')) {
            return '[' . implode(', ', array_map(fn(mixed $item): string => $this->written($item, substr($type, 5, -1)), $value)) . ']';
        }
        if (str_starts_with($type, 'map<')) {
            [$key, $of] = explode(', ', substr($type, 4, -1), 2);
            $entries = array_map(fn(int|string $name, mixed $item): string => $this->written($name, $key) . ': ' . $this->written($item, $of), array_keys($value), $value);
            return '[' . implode(', ', $entries) . ']';
        }

        return match ($type) {
            'int' => (string) $value,
            'float' => json_encode($value, JSON_PRESERVE_ZERO_FRACTION),
            // Now and then not a fixed text, which is never copied.
            'string' => mt_rand(0, 2) > 0 ? "\"{$value}\"" : "(\"\" + \"{$value}\")",
            'S' => "S { t: {$this->written($value['t'], 'string')}, n: {$this->written($value['n'], 'int?')}, tags: {$this->written($value['tags'], 'list<string>')} }",
            'E' => match ($value[0]) {
                0 => 'E.Empty',
                1 => "E.Two { a: {$this->written($value[1], 'string')}, b: {$this->written($value[2], 'list<float>')} }",
                2 => "E.One { s: {$this->written($value[1], 'S')} }",
            },
        };
    }
}

/** @param list<mixed> $from */
function random(array $from): mixed
{
    return $from[mt_rand(0, count($from) - 1)];
}

for ($i = 0; $i < 12; $i++) {
    [$source, $expected] = (new RandomLists())->make();
    if (!modes("random lists {$i}", $source, $expected)) {
        file_put_contents('/dev/shm/peptest-failed-lists.pep', $source);
        file_put_contents('/dev/shm/peptest-failed-lists.txt', $expected);
        echo "  the program is /dev/shm/peptest-failed-lists.pep, and what it should print is beside it\n";
        break;
    }
}

$types = "struct U { name: string, tags: list<string> = [] }\nenum Shape { Box { w: int, of: U }, Empty }\nenum Level { Low = \"low\", High }\n";
foreach ([
    'nan' => ["let nan = 1e308 * 10 - 1e308 * 10\nlet l = [nan, 1.0, nan, -0.0, 0.0]\nprint(\"{l.contains(nan)} {l.contains(0)} {l.indexOf(0.0) ?? -1} {l.unique().len} {l.min() ?? 9} {l.max() ?? 9} {[nan] == [nan]} {l == l} {[0.0] == [-0.0]}\")", "false true 3 4 -0.0 nan false false true\n"],
    'nothing in it' => ["let l: list<string> = []\nlet n: list<int> = []\nprint(\"{l.first() ?? \"-\"} {l.last() ?? \"-\"} {l.min() ?? \"-\"} {n.max() ?? -1} {n.sum()} {l.unique().len} {l.reversed().len} {(l + l).len} {l.slice(-3, 5).len} {l.contains(\"\")} {l == []} {[] != l} {n.fromBytes().len}\")", "- - - -1 0 0 0 0 0 false true false 0\n"],
    'sums' => ["print([9223372036854775807, -1, 1].sum())\nprint([0.1, 0.2, 0.3].sum())\nprint([1, 2.5].sum() * 2)", "9223372036854775807\n0.6000000000000001\n7.0\n"],
    'what may be missing' => ["let a: string? = \"x\" + \"y\"\nlet b: string? = none\nlet n: int? = 5\nlet f: float? = 5\nprint(\"{a == \"xy\"} {(\"xy\" == a)} {a == b} {b == b} {b != \"\"} {n == 5} {5 == n} {f == 5} {5 == f} {n != 6}\")\nif a == \"xy\" && b != a { print(\"yes\") }\nlet mut l: list<int?> = [1, none]\nl.push(none)\nprint(\"{l.contains(none)} {l.indexOf(1) ?? -1} {l == [1, none, none]} {l.first() == 1} {l.last() == none}\")", "true true false true true true true true true true\nyes\ntrue 0 true true true\n"],
    'whole values' => [$types . "let u = U { name: \"a\" }\nlet mut v = u\nprint(\"{u == v} {[u, v].unique2()}\")", null],
    'enums' => [$types . "let a = Shape.Box { w: 1, of: U { name: \"a\", tags: [\"t{(1)}\"] } }\nprint(\"{a == Shape.Box { w: 1, of: U { name: \"a\", tags: [\"t1\"] } }} {a == Shape.Empty} {Shape.Empty == Shape.Empty} {[Level.Low, Level.High].indexOf(Level.High) ?? -1} {[Level.Low] == [Level.High]}\")", "true false true 1 false\n"],
    'an enum that may be missing' => [$types . "struct T { level: Level? = none }\nlet a = T { level: Level.High }\nprint(\"{a.level == Level.High} {Level.Low == a.level} {T { }.level == Level.Low} {a == T { }} {[a.level, none].indexOf(none) ?? -1} {[Level.Low: 1].len}\")", null],
    'after a removal' => ["let mut a = [\"x\": [1], \"y\": [2], \"z\": [3]]\nlet b = [\"z\": [3], \"x\": [1]]\nprint(a == b)\na.remove(\"y\")\nprint(\"{a == b} {b == a} {a.merged(b) == a} {a.merged([\"y\": []]).keys().join(\"\")}\")\na.remove(\"x\")\na.remove(\"z\")\nprint(\"{a == []} {a.merged(b) == b} {b.merged(a) == b}\")", "false\ntrue true true xzy\ntrue true true\n"],
    'in places' => ["struct Box { all: list<list<string>> = [], by: map<string, list<int>> = [] }\nlet mut b = Box { }\nb.all += [[\"a{(1)}\"], []]\nb.all[1] += b.all[0]\nb.all[1].insert(0, b.all[0][0] + \"!\")\nb.all += b.all\n(b.by[\"k\"] ?? []) += [1, 2]\n(b.by[\"k\"] ?? []) += b.by[\"k\"] ?? []\n(b.by[\"k\"] ?? []).insert(1, 9)\nlet r = (b.by[\"k\"] ?? []).remove(0)\nprint(json.write(b))\nb.all[0].clear()\n(b.by[\"k\"] ?? []).clear()\n(b.by[\"n\"] ?? [5]).clear()\nprint(json.write(b) + \"{r ?? 0}\")\nb.all.clear()\nb.by.clear()\nprint(json.write(b))", "{\"all\":[[\"a1\"],[\"a1!\",\"a1\"],[\"a1\"],[\"a1!\",\"a1\"]],\"by\":{\"k\":[9,2,1,2]}}\n{\"all\":[[],[\"a1!\",\"a1\"],[\"a1\"],[\"a1!\",\"a1\"]],\"by\":{\"k\":[],\"n\":[]}}1\n{\"all\":[],\"by\":{}}\n"],
    'a list of its own kind' => ["struct Node { name: string, inside: list<Node> = [] }\nlet mut n = Node { name: \"r{(0)}\" }\nfor i in 0..3 { n.inside += [n, Node { name: \"c{i}\" }]\n n.inside += n.inside[0].inside }\nfn count(n: Node): int { let mut sum = 1\n for i in n.inside { sum += count(i) }\n sum }\nprint(\"{count(n)} {n.inside.len} {n == n} {n.inside.contains(Node { name: \"c2\" })} {n.inside[0] == n}\")", null],
    'while it is used' => ["let mut l = [\"a{(1)}\", \"b{(1)}\", \"c{(1)}\"]\nfor x in l { l.clear()\n l += [x, x + \"!\"]\n l.insert(1, l[0]) }\nprint(l.join(\",\"))\nlet part = l.slice(0, 2)\nlet low = l.min() ?? \"\"\nl.clear()\nl += [\"zzz{(1)}\", \"yyy{(2)}\"]\nprint(part.join(\",\") + low + l.join(\",\"))\nl.insert(l.len - 1, l.remove(0) ?? \"\")\nprint(l.join(\",\"))", "c1,c1,c1!\nc1,c1c1zzz1,yyy2\nyyy2,zzz1\n"],
    'out of functions' => ["fn most(l: list<string>): string? { l.max() }\nfn rest(l: list<string>): list<string> { l.slice(1) }\nfn both(a: list<string>, b: list<string>): list<string> { a + b }\nlet mut l = [\"b{(1)}\", \"a{(1)}\"]\nlet m = most(l)\nlet r = rest(l)\nlet two = both(l, r)\nl = [\"x\"]\nprint((m ?? \"-\") + r.join(\",\") + two.join(\",\"))\nlet mut g = [\"k\": \"v{(1)}\"]\nfn with(m: map<string, string>): map<string, string> { m.merged([\"n{(1)}\": \"w{(1)}\"]) }\nlet h = with(g)\ng.clear()\nprint(json.write(h))", "b1a1b1,a1,a1\n{\"k\":\"v1\",\"n1\":\"w1\"}\n"],
] as $name => [$source, $expected]) {
    if ($name === 'whole values') {
        $source = str_replace('{[u, v].unique2()}', '{[u, v].contains(U { name: "a", tags: [] })} {u != U { name: "a", tags: ["b"] }}', $source);
        $expected = "true true true\n";
    }
    if ($name === 'an enum that may be missing') {
        $source = str_replace(' {[Level.Low: 1].len}', '', $source);
        $expected = "true false false false 1\n";
    }
    if ($name === 'a list of its own kind') {
        $count = 1;
        [$node, $all] = [static fn(array $inside): array => $inside, []];
        for ($i = 0; $i < 3; $i++) {
            $first = $all;
            $all = [...$all, $first, []];
            $all = [...$all, ...$all[0]];
        }
        $counted = static function (array $inside) use (&$counted): int { return 1 + array_sum(array_map($counted, $inside)); };
        $expected = $counted($all) . ' ' . count($all) . " true true false\n";
    }
    modes($name, $source, $expected);
}
modes('large lists', <<<'PEP'
    let mut l: list<int> = []
    for i in 0..300000 { l += [i % 1000] }
    print("{l.len} {l.sum()} {l.unique().len} {l.contains(1000)} {l.indexOf(999) ?? -1} {l.max() ?? 0} {(l + l).len} {l.reversed().reversed() == l}")
    let mut words: list<string> = []
    for i in 0..60000 { words = words + ["w{i % 300}"] }
    print("{words.len} {words.unique().len} {words == words.slice(0)}")
    while l.len > 299000 { l.remove(0) }
    print(l[0])
    PEP, "300000 149850000 1000 false 999 999 600000 true\n60000 300 true\n0\n");

// Mistakes while running, and both sides of an `assert`.
foreach ([
    "let mut l = [1]\nl.insert(2, 1)" => '2:3  There is no place 2 in this list, whose `len` is 1.',
    "let mut l = [1]\nl.insert(-1, 1)" => '2:3  There is no place -1 in this list, whose `len` is 1.',
    'print([9223372036854775807, 1].sum())' => '1:32  This result does not fit in an int.',
    "assert [1, 2] == [1]" => '1:1  This is not so: [1, 2] == [1]',
    "let a: string? = none\nassert a == \"x\\n\"" => '2:1  This is not so: none == "x\n"',
    "let a: int? = 4\nassert a != 4" => '2:1  This is not so: 4 != 4',
    "{$types}assert [U { name: \"a\" }] == []" => '4:1  This is not so: [U { name: "a", tags: [] }] == []',
    "{$types}let e: map<string, float?> = []\nassert Shape.Box { w: -1, of: U { name: \"\", tags: [\"b\"] } } == Shape.Empty" => '5:1  This is not so: Shape.Box { w: -1, of: U { name: "", tags: ["b"] } } == Shape.Empty',
    "{$types}assert [\"a\": Level.Low, \"b\": Level.High] == [\"a\": Level.High]" => '4:1  This is not so: ["a": Level.Low, "b": Level.High] == ["a": Level.High]',
    "assert [1: [true]] == [2: [0.5 > 1.0]]" => '1:1  This is not so: [1: [true]] == [2: [false]]',
    "let a: list<float?> = [1.5, none]\nassert a == [1]" => '2:1  This is not so: [1.5, none] == [1.0]',
    'assert [[255].fromBytes()] == []' => "1:1  This is not so: [\"ff\".fromHex()] == []",
] as $source => $expected) {
    [$output, $errors, $status] = program($source);
    same($source, ["test.pep:{$expected}\n", 1], [$errors, $status]);
}
[, $errors, $code] = program("struct Node { next: Node? = none }\nlet mut a = Node { }\nfor i in 0..3000000 { a = Node { next: a } }\nprint(a == a)");
same('too deep to compare', ["test.pep  A value is nested too deeply.\n", 1], [$errors, $code]);

// What is refused, also what other languages call these.
foreach ([
    'let b = l + 1' => '`+` joins two lists of the same type, and these are a `list<int>` and an `int`. Write: l + [1]',
    'let b = 1 + l' => '`+` joins two lists of the same type, and these are an `int` and a `list<int>`. Write: [1] + l',
    'let b = l + ["a"]' => 'This list has an `int` in it, and this is a `string`.',
    'let b = l + s' => '`+` joins two lists of the same type, and these are a `list<int>` and a `list<string>`.',
    'let b = l + g' => '`+` needs a `list<int>`, and this is a `list<int>?`. Write: g ?? ...',
    'l += 1' => '`l` is a `list<int>`, but this is an `int`. Write: l.push(1)',
    'l -= [1]' => '`-=` works on `int` and `float`, and `l` is a `list<int>`.',
    'g += [1]' => '`g` may be missing. Say what it starts from. Write: (g ?? []) += ...',
    'm += m' => '`+=` works on `int` and `float`, and `m` is a `map<string, int>`. Write: m = m.merged(...)',
    'let b = m + m' => '`+` does not say which value counts when both maps have a key. In `merged` it is that of the second. Write: m.merged(m)',
    'let b = l == s' => '`==` compares two of the same type, not `list<int>` and `list<string>`.',
    'let b = l == 1' => '`==` compares two of the same type, not `list<int>` and `int`.',
    'let b = g == s' => '`==` compares two of the same type, not `list<int>?` and `list<string>`.',
    'let b = l.contains("a")' => '`contains` needs an `int`, and this is a `string`.',
    'let b = [m].unique()' => 'A `list<map<string, int>>` has no `unique(...)`.',
    'let b = s.sum()' => 'A `list<string>` has no `sum(...)`.',
    'let b = [true].max()' => 'A `list<bool>` has no `max(...)`.',
    'let b = l.first' => '`first` is called with `( )`. As a value, write a function that calls it: `fn(x) { x.first() }`. Write: first()',
    'let b = l.length' => 'A `list<int>` has no `length`. Write: len',
    'let b = m.keys' => '`keys` is called with `( )`. As a value, write a function that calls it: `fn(x) { x.keys() }`. Write: keys()',
    'l.len = 1' => '`len` cannot change by itself. It says what is there.',
    'f.insert(0, 1)' => '`f` cannot change. Only a `let mut` can. Write: let mut f = ...',
    'f.clear()' => '`f` cannot change. Only a `let mut` can. Write: let mut f = ...',
    'g.clear()' => 'This may be missing: it is a `list<int>?`. Say what comes there then. Write: (g ?? []).clear(...)',
    'let b = l.insert(0, 1)' => '`insert` gives no value back.',
    'l.append(1)' => 'A `list<int>` has no `append(...)`. Write: l.push(1)',
    'let b = l.includes(1)' => 'A `list<int>` has no `includes(...)`. Write: l.contains(1)',
    'l.reverse()' => 'A `list<int>` has no `reverse(...)`. Write: l = l.reversed()',
    'l.shift()' => 'A `list<int>` has no `shift(...)`. Write: l.remove(0)',
    'l.concat(l)' => 'A `list<int>` has no `concat(...)`. Write: l + l',
    'let b = l.length()' => 'A `list<int>` has no `length(...)`. Write: l.len',
    'let b = l.map(double)' => 'There is nothing called `double`.',
    'let b = l.map(x => x * 2)' => 'A function without a name is written with `fn` and `{ }`. Write: fn(x) { x + 1 }',
    'let b = l.find((x, i) => x > 2)' => 'A function without a name is written with `fn` and `{ }`. Write: fn(x) { x + 1 }',
    'let b = l.filter(|x| x > 2)' => 'A function without a name is written with `fn` and `{ }`. Write: fn(x) { x + 1 }',
    'let b = array_map(l, l)' => 'There is no function `array_map`. Write: l.map(l)',
    'let b = count(l)' => 'There is no function `count`. Write: l.len',
    'let b = in_array(1, l)' => 'There is no function `in_array`. Write: l.contains(1)',
    'array_push(l, 1)' => 'There is no function `array_push`. Write: l.push(1)',
    'let b = array_slice(l, 1, 2)' => 'There is no function `array_slice`. Write: l.slice(1, 3)',
    'let b = max(l)' => 'There is no function `max`. Write: l.max()',
    'let b = max(1, 2)' => 'Pep has no function `max`. It is a method of the value. Write: 1.max(2)',
    'let b = array_key_exists("a", m)' => 'There is no function `array_key_exists`. Write: m.has("a")',
    'let b = isset(m["a"])' => 'There is no function `isset`. Write: m["a"] != none',
    'let b = m.items()' => 'A `map<string, int>` has no `items(...)`. Write: for key, value in m {',
    'm.update(m)' => 'A `map<string, int>` has no `update(...)`. Write: m = m.merged(m)',
    'match 1 { 1 => print(1), _ => print(2) }' => 'Pep writes `->`. Write: ->',
] as $source => $expected) {
    $problems = (new Compiler("let mut l = [1]\nlet f = [1]\nlet s = [\"a\"]\nlet mut m = [\"a\": 1]\nlet mut g: list<int>? = none\n{$source}", 'test.pep'))->check();
    same("refuse {$source}", $expected, implode(' + ', array_map(static fn(Pep\Problem $p): string => $p->getMessage() . ($p->write === null ? '' : " Write: {$p->write}"), $problems)));
}

// An empty one has the type of the other side, whichever comes first.
modes('an empty list or map on one side', <<<'PEP'
    enum Kind { Few { all: list<string> }, None, Other }
    let known = ["a", "b"]
    let missing: string? = none
    for kind in [Kind.Few { all: ["x"] }, Kind.None, Kind.Other] {
        for isNew in [true, false] {
            let mut names = if isNew { [] } else { known }
            names.push("c{names.len}")
            let mut more = match kind { None -> [], Few { all } -> all, Other -> { let n = names.len
                if n == 1 { [] } else { [] } } }
            more += names
            let mut by = if isNew { ["k": more] } else { [] }
            by["n"] = more
            let maybe = if isNew { [] } else { [known].get(0) }
            let there = if let m = missing { [] } else { [m2(names)] }
            print("{names.join(",")} {more.join(",")} {by.len} {(maybe ?? ["none"]).len} {there[0].len}")
        }
    }
    fn m2(l: list<string>): list<string> { l + l }
    PEP, <<<'TEXT'
    c0 x,c0 2 0 2
    a,b,c2 x,a,b,c2 1 2 6
    c0 c0 2 0 2
    a,b,c2 a,b,c2 1 2 6
    c0 c0 2 0 2
    a,b,c2 a,b,c2 1 2 6

    TEXT);
