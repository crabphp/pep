<?php

declare(strict_types=1);

// Reading as much of some JSON as fits, against PHP.

use Pep\Compiler;

require __DIR__ . '/../support.php';

/** Values of a few types, what is left of them when some of it does not fit, and what is wrong. */
final class Fitting
{
    /** A field that was left out, of the kind that says so. */
    private const string GONE = 'nowhere to be seen';

    private const array FIELDS = [
        'Line' => ['quantity' => ['int'], 'name' => ['string', 'x'], 'tags' => ['list string'], 'gap' => ['field list string']],
        'Gaps' => ['a' => ['field int'], 'b' => ['field State'], 'c' => ['field Gaps'], 'd' => ['field map string string'], 'e' => ['field float']],
        'Order' => [
            'id' => ['int'], 'state' => ['State'], 'late' => ['State', 'done'], 'lines' => ['list Line'], 'prices' => ['map int float'], 'notes' => ['map string Line', ['k' => ['quantity' => 5, 'name' => 'n', 'tags' => [], 'gap' => self::GONE]]],
            'note' => ['field string'], 'size' => ['field int', 5], 'gaps' => ['Gaps'], 'line' => ['field Line'], 'on' => ['bool?'], 'off' => ['bool?', true], 'first' => ['Line'], 'last' => ['Line', ['quantity' => 9, 'name' => 'z', 'tags' => ['t'], 'gap' => null]], 'counts' => ['list int?', [1, null]], 'parent' => ['Order?'], 'title' => ['string'],
        ],
    ];

    /** @var list<string> */
    public array $problems = [];

    /** A `list int?` is always there. */
    private static function isMaybe(string $type): bool
    {
        return $type[-1] === '?' && !str_contains($type, ' ');
    }

    /** A value for a type, or now and then something else. */
    public static function random(string $type, int $depth = 0): mixed
    {
        if (mt_rand(0, 9) === 0) {
            return [1, 1.5, 'x', true, null, [], [[1, 'a']], new stdClass(), (object) ['name' => (object) ['b' => ["\n"]]]][mt_rand(0, 8)];
        }
        if (self::isMaybe($type)) {
            return $depth > 2 || mt_rand(0, 2) === 0 ? null : self::random(substr($type, 0, -1), $depth);
        }
        [$kind, $of] = explode(' ', $type, 2) + [1 => ''];
        if ($kind === 'field') {
            return $depth > 4 || mt_rand(0, 2) === 0 ? null : self::random($of, $depth);
        }
        if ($kind === 'list') {
            return array_map(static fn(): mixed => self::random($of, $depth + 1), array_fill(0, [0, 1, 2, 9][mt_rand(0, 3)], 0));
        }
        if ($kind === 'map') {
            [$key, $of] = explode(' ', $of, 2);
            $map = new stdClass();
            for ($i = mt_rand(0, 3); $i > 0; $i--) {
                $map->{$key === 'int' && mt_rand(0, 5) > 0 ? (string) mt_rand(-9, 9) : ['a', 'b c', 'é', '"', 'a.b', ''][mt_rand(0, 5)]} = self::random($of, $depth + 1);
            }
            return $map;
        }
        if (isset(self::FIELDS[$type])) {
            $value = new stdClass();
            $names = [...array_keys(self::FIELDS[$type]), 'other'];
            shuffle($names);
            foreach ($names as $name) {
                if (mt_rand(0, 6) > 0) {
                    $value->$name = self::random(self::FIELDS[$type][$name][0] ?? 'list string', $depth + 1);
                }
            }
            return $value;
        }

        return match ($type) { 'int' => mt_rand(-99, 99), 'float' => mt_rand(-99, 99) / 4, 'bool' => mt_rand(0, 1) === 1, 'string' => ['', 'a"b', 'é'][mt_rand(0, 2)], 'State' => ['New', 'done', 'new'][mt_rand(0, 2)] };
    }

    private function note(string $at, string $problem): void
    {
        $this->problems[] = "{$at} {$problem}";
    }

    /** What a value is where nothing is. */
    private static function nothing(string $type): mixed
    {
        return match (true) {
            self::isMaybe($type) => null,
            str_starts_with($type, 'field') => self::GONE,
            str_starts_with($type, 'list') => [],
            str_starts_with($type, 'map') => new stdClass(),
            isset(self::FIELDS[$type]) => array_map(static fn(array $field): mixed => array_key_exists(1, $field) ? $field[1] : self::nothing($field[0]), self::FIELDS[$type]),
            default => ['int' => 0, 'float' => 0.0, 'bool' => false, 'string' => '', 'State' => 'New'][$type],
        };
    }

    /** @return array{mixed, bool} What is left of a value, and whether all of it is something else. */
    private function fitted(mixed $value, string $type, string $at): array
    {
        if (self::isMaybe($type)) {
            return $value === null ? [null, false] : $this->fitted($value, substr($type, 0, -1), $at);
        }
        [$kind, $of] = explode(' ', $type, 2) + [1 => ''];
        if ($kind === 'field') {
            return $value === null ? [null, false] : $this->fitted($value, $of, $at);
        }
        $problem = match (true) {
            $kind === 'list' => is_array($value) ? null : 'needs a list',
            $kind === 'map', isset(self::FIELDS[$type]) => $value instanceof stdClass ? null : 'needs an object',
            $kind === 'int' => is_int($value) ? null : 'needs a whole number',
            $kind === 'float' => is_int($value) || is_float($value) ? null : 'needs a number',
            $kind === 'bool' => is_bool($value) ? null : 'needs true or false',
            $kind === 'string' => is_string($value) ? null : 'needs a text',
            $kind === 'State' => !is_string($value) ? 'needs a text' : (in_array($value, ['New', 'done'], true) ? null : 'is none of New, done'),
        };
        if ($problem !== null) {
            $this->note($at, $problem);
            return [null, true];
        }
        if ($kind === 'list') {
            return [array_map(fn(int $i): mixed => $this->orNothing($value[$i], $of, "{$at}[{$i}]"), array_keys($value)), false];
        }
        if ($kind === 'map') {
            [$key, $of] = explode(' ', $of, 2);
            $map = new stdClass();
            foreach ((array) $value as $name => $one) {
                $inside = preg_match('/^[^\x00-\x20".\[\]]+$/D', (string) $name) === 1 ? ltrim("{$at}.{$name}", '.') : $at . '[' . json_encode((string) $name, JSON_UNESCAPED_UNICODE) . ']';
                if ($key === 'int' && preg_match('/^-?\d+$/D', (string) $name) !== 1) {
                    $this->note($inside, 'needs a whole number as its name');
                } else {
                    $map->$name = $this->orNothing($one, $of, $inside);
                }
            }
            return [$map, false];
        }
        if (!isset(self::FIELDS[$type])) {
            return [$kind === 'float' ? (float) $value : $value, false];
        }
        $found = [];
        $without = self::nothing($type);
        foreach ((array) $value as $name => $one) {
            if (isset(self::FIELDS[$type][$name])) {
                [$fitted, $isOther] = $this->fitted($one, self::FIELDS[$type][$name][0], ltrim("{$at}.{$name}", '.'));
                $found[$name] = $isOther ? $without[$name] : $fitted;
            }
        }
        foreach (self::FIELDS[$type] as $name => $field) {
            if (!array_key_exists($name, $found) && !array_key_exists(1, $field) && !self::isMaybe($field[0]) && !str_starts_with($field[0], 'field')) {
                $this->note(ltrim("{$at}.{$name}", '.'), 'is missing');
            }
        }

        return [array_replace($without, $found), false];
    }

    private function orNothing(mixed $value, string $type, string $at): mixed
    {
        [$fitted, $isOther] = $this->fitted($value, $type, $at);

        return $isOther ? self::nothing($type) : $fitted;
    }

    /** Without the fields that are gone. */
    private static function written(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            return (object) array_map(self::written(...), (array) $value);
        }
        if (!is_array($value)) {
            return $value;
        }
        $written = array_map(self::written(...), array_filter($value, static fn(mixed $one): bool => $one !== self::GONE));

        // A struct in which nothing is left is no list.
        return $written === [] && $value !== [] ? new stdClass() : $written;
    }

    /** @return ?array{string, list<string>} What is read, as JSON, and what is wrong. */
    public static function of(mixed $value): ?array
    {
        $fitting = new self();
        [$fitted, $isOther] = $fitting->fitted($value, 'Order', '');

        return $isOther || count($fitting->problems) > 99 ? null : [json_encode(self::written($fitted), JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $fitting->problems];
    }
}

$start = <<<'PEP'
    enum State { New, Done = "done" }
    struct Line { quantity: int, name: string = "x", tags: list<string>, gap: json.Field<list<string>> }
    struct Gaps { a: json.Field<int>, b: json.Field<State>, c: json.Field<Gaps>, d: json.Field<map<string, string>>, e: json.Field<float> }
    struct Order { id: int, state: State, late: State = State.Done, lines: list<Line>, prices: map<int, float>, notes: map<string, Line> = ["k": Line { quantity: 5, name: "n", tags: [], gap: json.Field.Missing }],
        note: json.Field<string>, size: json.Field<int> = json.Field.Value { value: 5 }, gaps: Gaps, line: json.Field<Line>, on: bool?, off: bool? = true, first: Line, last: Line = Line { quantity: 9, name: "z", tags: ["t"], gap: json.Field.Null }, counts: list<int?> = [1, none], parent: Order?, title: string }
    fn all(text: string) {
        let read: json.Read<Order> = json.readAll(text) catch { json.Invalid { problems } -> {
            print("no " + problems.map(fn(p) { "{p.field} {p.problem}" }).join(";"))
            return
        } }
        // Where everything fits it is the same.
        let whole: Order? = json.read(text) catch { json.Invalid { problems } -> {
            if problems != read.problems { print("other problems") }
            none
        } }
        let again: Order = json.read(json.write(read.value)) catch { _ -> program.exit(1) }
        if again != read.value && !json.write(read.value).contains("null") { print("another one again") }
        if json.write(again) != json.write(read.value) && json.isThere(read.value.size) { print("others are left out") }
        if whole != none && whole != read.value { print("another value") }
        if (whole == none) == (read.problems.len == 0) { print("problems?") }
        print(json.write(read.value) + " " + read.problems.map(fn(p) { "{p.field} {p.problem}" }).join(";").replace("\n", " "))
    }

    PEP;
$literal = static fn(string $text): string => 'all("' . strtr($text, ['\\' => '\\\\', '"' => '\\"', '{' => '\\{', "\n" => '\\n']) . "\")\n";
$source = $start;
$expected = $texts = [];
while (count($texts) < 500) {
    $value = Fitting::random('Order');
    $found = Fitting::of($value);
    if ($found === null) {
        continue;
    }
    $texts[] = $text = json_encode($value, (mt_rand(0, 1) * JSON_PRETTY_PRINT) | JSON_THROW_ON_ERROR);
    $expected[] = $found[0] . ' ' . strtr(implode(';', $found[1]), "\n", ' ');
    $source .= $literal($text);
}
foreach ([0, 2] as $checking) {
    file_put_contents("{$directory}/program", (new Compiler($source, 'test.pep', $checking))->compile());
    chmod("{$directory}/program", 0o700);
    [$output] = execute(['timeout', '20', "{$directory}/program"]);
    $output = explode("\n", rtrim($output, "\n"));
    $wrong = array_keys(array_filter($expected, static fn(string $line, int $index): bool => $line !== ($output[$index] ?? null), ARRAY_FILTER_USE_BOTH));
    same("as much of random JSON as fits (checking {$checking})", [], array_map(static fn(int $i): array => [$texts[$i], $expected[$i], $output[$i] ?? null], array_slice($wrong, 0, 1)));
}
foreach ([
    '' => 'no  needs an object; ends too early',
    '[1]' => 'no  needs an object',
    '{"id":"x","state":nope}' => 'no id needs a whole number;state needs a text;state has something in it that is not JSON',
    '{"id":"x"} {' => 'no id needs a whole number;state is missing;lines is missing;prices is missing;gaps is missing;first is missing;title is missing; has something after its end',
    '{"lines":[' . str_repeat('1,', 500) . '1]}' => 'no ' . implode(';', array_map(static fn(int $i): string => "lines[{$i}] needs an object", range(0, 99))),
] as $text => $line) {
    same('nothing can be read of ' . substr($text, 0, 40), ["{$line}\n", '', 0], program($start . $literal($text)));
}
same('other types than a struct', ["5 0\n[1,0] 1\n{\"a\":\"\"} 1\nno\n", '', 0], program(<<<'PEP'
    fn some<T>(text: string): json.Read<T> fails json.Invalid { json.readAll(text)? }
    let a: json.Read<int> = some("5")?
    print("{a.value} {a.problems.len}")
    let b: json.Read<list<int>> = some("[1, true]")?
    print("{json.write(b.value)} {b.problems.len}")
    let c: json.Read<map<string, string>> = some('{"a": 5}')?
    print("{json.write(c.value)} {c.problems.len}")
    let d: json.Read<int> = some("[]") catch { json.Invalid -> json.Read { value: 7 } }
    print(if d.value == 7 { "no" } else { "yes" })
    PEP));
modes('as much as fits and memory', <<<'PEP'
    struct P { t: string, l: list<string> = ["d"], p: P? }
    var kept: list<json.Read<P>> = []
    for i in 0..60 {
        let read: json.Read<P> = json.readAll("\{\"t\":{i},\"l\":[\"a{i}\",5],\"p\":\{\"l\":{i},\"t\":\"t{i}\"\}\}") catch { _ -> json.Read { value: P { t: "", p: none } } }
        kept.push(read)
    }
    let last = kept[59]
    kept = []
    print(json.write(last))
    PEP, "{\"value\":{\"t\":\"\",\"l\":[\"a59\",\"\"],\"p\":{\"t\":\"t59\",\"l\":[\"d\"],\"p\":null}},\"problems\":[{\"field\":\"t\",\"problem\":\"needs a text\"},{\"field\":\"l[1]\",\"problem\":\"needs a text\"},{\"field\":\"p.l\",\"problem\":\"needs a list\"}]}\n");

// What a PATCH needs: `null` is something else than nothing.
$source = <<<'PEP'
    struct Note { title: string, note: string?, tags: list<string>? = none }
    struct Changes { title: string?, note: json.Field<string>, tags: json.Field<list<string>> }
    var kept: list<Changes> = []
    for i in 0..30 { for text in ['{}', '{"note":null}', '{"note":"new","tags":null}', '{"tags":["a","b"],"title":"T"}'] {
        let changes: Changes = json.read(text)?
        kept.push(changes)
    } }
    var note = Note { title: "t", note: "old", tags: ["x"] }
    for changes in kept.slice(-4) {
        note = Note { title: changes.title ?? note.title, note: json.changed(changes.note, note.note), tags: json.changed(changes.tags, note.tags) }
        print("{json.write(changes)} {json.write(note)} {json.isThere(changes.note)} {json.valueOf(changes.note) ?? "-"}")
    }
    var one: json.Field<list<string>> = kept[119].tags
    kept = []
    print(one == json.Field.Value { value: ["a", "b"] })
    one = json.Field.Null
    print(json.write([one, json.Field.Missing]))
    PEP;
modes('fields that can be left out', $source, <<<'TEXT'
    {"title":null} {"title":"t","note":"old","tags":["x"]} false -
    {"title":null,"note":null} {"title":"t","note":null,"tags":["x"]} true -
    {"title":null,"note":"new","tags":null} {"title":"t","note":"new","tags":null} true new
    {"title":"T","tags":["a","b"]} {"title":"T","note":"new","tags":["a","b"]} false -
    true
    [null,null]

    TEXT);
