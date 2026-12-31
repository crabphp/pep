<?php

declare(strict_types=1);

// The standard library, as far as it needs no other program: JSON, and what the checker says.

use Pep\Compiler;

require __DIR__ . '/../support.php';

// JSON. What Pep reads and writes again has to be what PHP makes of the same text.
final class RandomJson
{
    /** What PHP reads as this type, or null when Pep has to refuse it. */
    public static function order(mixed $value): ?array
    {
        if (!$value instanceof stdClass || !is_int($value->id ?? null) || !is_array($value->items ?? null)) {
            return null;
        }
        $items = [];
        foreach ($value->items as $item) {
            if (!$item instanceof stdClass || !is_string($item->name ?? null)) {
                return null;
            }
            $on = property_exists($item, 'on') ? $item->on : true;
            $tags = property_exists($item, 'tags') ? $item->tags : ['new'];
            if (!is_bool($on) || !is_array($tags) || array_any($tags, static fn(mixed $tag): bool => !is_string($tag))) {
                return null;
            }
            $note = $item->note ?? null;
            $count = $item->count ?? null;
            $state = property_exists($item, 'state') ? $item->state : 'New';
            if (($note !== null && !is_string($note)) || ($count !== null && !is_int($count)) || !in_array($state, ['New', 'Done'], true)) {
                return null;
            }
            $items[] = ['name' => $item->name, 'on' => $on, 'tags' => $tags, 'note' => $note, 'count' => $count, 'state' => $state];
        }

        return ['id' => $value->id, 'items' => $items];
    }

    public static function text(): string
    {
        $order = ['id' => [0, -1, mt_rand(), PHP_INT_MAX, PHP_INT_MIN][mt_rand(0, 4)], 'items' => []];
        for ($i = mt_rand(0, 3); $i > 0; $i--) {
            $item = ['name' => self::string()];
            if (mt_rand(0, 1)) {
                $item['tags'] = array_map(self::string(...), array_fill(0, mt_rand(0, 12), 0));
            }
            if (mt_rand(0, 1)) {
                $item['on'] = (bool) mt_rand(0, 1);
            }
            if (mt_rand(0, 1)) {
                $item['note'] = mt_rand(0, 1) ? null : self::string();
            }
            if (mt_rand(0, 1)) {
                $item['count'] = [null, 0, -5, mt_rand()][mt_rand(0, 3)];
            }
            if (mt_rand(0, 1)) {
                $item['state'] = ['New', 'Done', 'Done', 'done', null][mt_rand(0, 10) === 0 ? mt_rand(3, 4) : mt_rand(0, 2)];
            }
            if (mt_rand(0, 3) === 0) {
                $item[self::string() . 'x'] = [null, 1.5, -2e30, [[]], new stdClass(), ['a' => [true, 'b']]][mt_rand(0, 5)];
            }
            $order['items'][] = $item;
        }
        $keys = array_keys($order);
        shuffle($keys);
        $flags = JSON_UNESCAPED_SLASHES * mt_rand(0, 1) | JSON_UNESCAPED_UNICODE * mt_rand(0, 1) | JSON_PRETTY_PRINT * mt_rand(0, 1);
        $text = json_encode(array_replace(array_flip($keys), $order), $flags | JSON_THROW_ON_ERROR);
        // Half of them with some damage.
        for ($i = mt_rand(0, 1) * mt_rand(1, 3); $i > 0; $i--) {
            $at = mt_rand(0, strlen($text));
            $piece = ['"', '\\', '{', '}', '[', ']', ',', ':', ' ', '0', '-', '.5', 'e1', 'null', 'true', '\\ud800', '\\u00e9', "\n", "\x01", "\xC3", "\xED\xA0\x80", "\u{1F600}"][mt_rand(0, 21)];
            $text = substr_replace($text, mt_rand(0, 2) ? $piece : '', $at, mt_rand(0, 2));
        }

        return $text;
    }

    private static function string(): string
    {
        $text = '';
        for ($i = [0, 3, 40][mt_rand(0, 2)]; $i > 0; $i--) {
            $text .= ['a', 'Z', ' ', '"', '\\', '/', "\n", "\t", "\x02", "\x7F", 'é', '€', "\u{1F980}", '{', '<'][mt_rand(0, 14)];
        }

        return $text;
    }
}

$source = "enum State { New, Done }\nstruct Item { name: string, on: bool = true, tags: list<string> = [\"new\"], note: string?, count: int?, state: State = State.New }\nstruct Order { id: int, items: list<Item> }\n"
    . "fn again(text: string) {\nlet order: Order = json.read(text) catch { _ -> {\nprint(\"refused\")\nreturn\n} }\nprint(json.write(order))\n}\n";
$expected = [];
$texts = [];
while (count($texts) < 1_500) {
    $text = RandomJson::text();
    // A program is UTF-8 itself, so other bytes are for tests/http.php. And PHP reads `-0` as a float.
    if (preg_match('//u', $text) !== 1 || str_contains($text, '-0')) {
        continue;
    }
    $texts[] = $text;
    $source .= 'again("' . strtr($text, ['\\' => '\\\\', '"' => '\\"', '{' => '\\{', "\n" => '\\n', "\t" => '\\t', "\r" => '\\r']) . "\")\n";
    $order = RandomJson::order(json_decode($text, false, 100));
    $expected[] = $order === null ? 'refused' : json_encode($order, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
}
[$output, $errors, $status] = program($source);
$output = explode("\n", rtrim($output, "\n"));
foreach ($expected as $index => $line) {
    if (($output[$index] ?? null) !== $line) {
        same("JSON {$texts[$index]}", $line, $output[$index] ?? $errors);
        break;
    }
}
same('random JSON', [count($expected), 0], [count($output), $status]);
same('some JSON is right and some is not', true, count(array_keys($expected, 'refused')) > 200 && count(array_keys($expected, 'refused')) < 1_300);
foreach ([
    '' => ['', 'needs an object'],
    '[]' => ['', 'needs an object'],
    '{"id":1}' => ['items', 'is missing'],
    '{"id":1.0,"items":[]}' => ['id', 'needs a whole number'],
    '{"id":01,"items":[]}' => ['id', 'needs a whole number'],
    '{"id":9223372036854775808,"items":[]}' => ['id', 'is too large a number'],
    '{"id":-9223372036854775809,"items":[]}' => ['id', 'is too large a number'],
    '{"id":1,"items":[{"name":"a"},{"name":null}]}' => ['items[1].name', 'needs a text'],
    '{"id":1,"items":[{"name":"a","on":1}]}' => ['items[0].on', 'needs true or false'],
    '{"id":1,"items":[{"name":"a","tags":["b",2]}]}' => ['items[0].tags[1]', 'needs a text'],
    '{"id":1,"items":[]} x' => ['', 'has something after its end'],
    '{"id":1,"items":[],}' => ['', 'needs a name in quotes for each field'],
    '{"id":1,"items":[],"x":' . str_repeat('[', 200) . str_repeat(']', 200) . '}' => ['', 'is nested too deeply'],
] as $text => [$field, $problem]) {
    $program = "struct Item { name: string, on: bool = true, tags: list<string> = [] }\nstruct Order { id: int, items: list<Item> }\nlet order: Order = json.read(\"" . strtr((string) $text, ['"' => '\\"', '{' => '\\{']) . "\")?";
    same("JSON {$text}", ['', 'test.pep:3:' . (strlen(explode("\n", $program)[2])) . "  json.Invalid { field: {$field}, problem: {$problem}, problems: ... }\n", 1], program($program));
}
// Any JSON, against PHP: what is right, damaged, and any bytes. Those are written in hexadecimal.
$source = "fn check(hex: string) { print(json.valid(hex.fromHex() ?? \"\")) }\n";
$expected = [];
$texts = ['', ' ', 'null', 'nul', 'nullx', 'true', 'false', ' 0 ', '-0', '-', '01', '1.', '.5', '1e5', '1E+5', '1e', '1e999', '-1.5e-3', '99999999999999999999', '""', '"a', '"\\u12"', '"\\ud83d\\ude00"', '"\\ude00"', '"\\ud83d"', '"\\x"', "\"\t\"", "\"\x7F\"",
    "\"\xC3\"", "\"\xED\xA0\x80\"", "\xEF\xBB\xBF1", "1\0", "\v1", '[1,]', '[,1]', '[1 2]', '{"a":1,"a":2}', '{"\\u0000a":1}', '{a:1}', "{'a':1}", '{"a"}', '{"a":}', '{"a":1,}', '{}', '[]', '[}', '1 2', '[] []', '// a', 'NaN',
    ...array_merge(...array_map(static fn(int $deep): array => [str_repeat('[', $deep) . str_repeat(']', $deep), str_repeat('{"a":', $deep) . '1' . str_repeat('}', $deep)], [99, 100, 101, 100_000]))];
while (count($texts) < 3_000) {
    $texts[] = count($texts) % 10 === 0 ? substr(str_shuffle('[]{}",:0123-+.eE truefalsn\\u'), 0, mt_rand(1, 6)) : RandomJson::text();
}
foreach ($texts as $text) {
    $source .= 'check("' . (strlen($text) > 100_000 ? bin2hex($text[0]) . '".repeat(100000) + "' : bin2hex($text)) . "\")\n";
    // PHP counts one more: with 100 it takes 99 of them.
    $expected[] = json_validate($text, 101) ? 'true' : 'false';
}
foreach ([0, 2] as $checking) {
    file_put_contents("{$directory}/program", (new Compiler($source, 'test.pep', $checking))->compile());
    chmod("{$directory}/program", 0o700);
    [$output] = execute(['timeout', '20', "{$directory}/program"]);
    $output = explode("\n", rtrim($output, "\n"));
    $wrong = array_keys(array_diff_assoc($expected, $output));
    same("any JSON (checking {$checking})", [count($texts), []], [count($output), array_map(static fn(int $i): array => [substr($texts[$i], 0, 200), $expected[$i]], array_slice($wrong, 0, 1))]);
}
same('some of it is right and some is not', true, count(array_keys($expected, 'true')) > 500 && count(array_keys($expected, 'false')) > 500);
modes('any JSON and memory', "let mut right = 0\nfor i in 0..2000 { if json.valid('[\"' + \"\\\\n\".repeat(i) + '\",{\"a\\n\":[') { right += 1 }\nif json.valid('{\"a\\n\":' + \"{i}\" + '}') { right += 1 } }\nprint(right)", "2000\n");

// All problems of a text, each with its field.
$start = "enum State { New, Done }\nstruct Line { quantity: int, name: string, tags: list<string> = [] }\nstruct Order { id: int, state: State, lines: list<Line>, prices: map<int, float> = [], notes: map<string, Line>, on: bool?, parent: Order? }\n"
    . "fn all(text: string) {\nlet order: Order = json.read(text) catch { json.Invalid { field, problem, problems } -> {\n"
    . "print(if problems[0] == json.Problem { field, problem } { problems.map(fn(p) { \"{p.field}|{p.problem}\" }).join(\";\").replace(\"\\n\", \" \") } else { \"another one first\" })\nreturn\n} }\nprint(json.write(order))\n}\n";
$named = static fn(string $around, string|int $name): string => match (true) {
    is_int($name) => "{$around}[{$name}]",
    preg_match('/^[^\x00-\x20".\[\]]+$/D', $name) !== 1 => "{$around}[" . json_encode($name, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ']',
    default => $around === '' ? $name : "{$around}.{$name}",
};
/** What is wrong with a value for a type, in the order in which it is written: first what is there, and then what is missing. */
$problems = static function (mixed $value, string $type, string $at) use (&$problems, $named): array {
    if ($type[-1] === '?') {
        return $value === null ? [] : $problems($value, substr($type, 0, -1), $at);
    }
    if (str_starts_with($type, 'list ')) {
        return is_array($value) ? array_merge(...array_map(static fn(int $i): array => $problems($value[$i], substr($type, 5), $named($at, $i)), array_keys($value))) : ["{$at}|needs a list"];
    }
    if (str_starts_with($type, 'map ')) {
        [, $key, $of] = explode(' ', $type, 3);
        $found = [];
        if (!$value instanceof stdClass) {
            return ["{$at}|needs an object"];
        }
        foreach ((array) $value as $name => $item) {
            array_push($found, ...$key === 'int' && preg_match('/^-?\d+$/D', (string) $name) !== 1 ? [$named($at, (string) $name) . '|needs a whole number as its name'] : $problems($item, $of, $named($at, (string) $name)));
        }
        return $found;
    }
    $fields = [
        'Line' => ['quantity' => 'int', 'name' => 'string', 'tags' => 'list string'],
        'Order' => ['id' => 'int', 'state' => 'State', 'lines' => 'list Line', 'prices' => 'map int float', 'notes' => 'map string Line', 'on' => 'bool?', 'parent' => 'Order?'],
    ][$type] ?? null;
    if ($fields !== null) {
        if (!$value instanceof stdClass) {
            return ["{$at}|needs an object"];
        }
        $found = [];
        foreach ((array) $value as $name => $item) {
            array_push($found, ...isset($fields[$name]) ? $problems($item, $fields[$name], $named($at, $name)) : []);
        }
        foreach ($fields as $name => $of) {
            if (!property_exists($value, $name) && $of[-1] !== '?' && !in_array($name, ['tags', 'prices'], true)) {
                $found[] = $named($at, $name) . '|is missing';
            }
        }
        return $found;
    }

    return match ($type) {
        'int' => is_int($value) ? [] : ["{$at}|needs a whole number"],
        'float' => is_int($value) || is_float($value) ? [] : ["{$at}|needs a number"],
        'bool' => is_bool($value) ? [] : ["{$at}|needs true or false"],
        'string' => is_string($value) ? [] : ["{$at}|needs a text"],
        'State' => !is_string($value) ? ["{$at}|needs a text"] : (in_array($value, ['New', 'Done'], true) ? [] : ["{$at}|is none of New, Done"]),
    };
};
/** A value for a type, or now and then something else. */
$random = static function (string $type, int $depth = 0) use (&$random): mixed {
    if (mt_rand(0, 9) === 0) {
        return [1, 1.5, 'x', true, null, [], [[1, 'a']], new stdClass(), (object) ['a' => (object) ['b' => ["\n"]]]][mt_rand(0, 8)];
    }
    if ($type[-1] === '?') {
        return $depth > 2 || mt_rand(0, 2) === 0 ? null : $random(substr($type, 0, -1), $depth);
    }
    if (str_starts_with($type, 'list ')) {
        return array_map(static fn(): mixed => $random(substr($type, 5), $depth + 1), array_fill(0, mt_rand(0, 3), 0));
    }
    if (str_starts_with($type, 'map ')) {
        [, $key, $of] = explode(' ', $type, 3);
        $map = new stdClass();
        for ($i = mt_rand(0, 3); $i > 0; $i--) {
            $map->{($key === 'int' && mt_rand(0, 5) > 0 ? (string) mt_rand(-9, 9) : ['a', 'b c', 'é', '"', '', '[', 'a.b', '0]', "\n\\", 'a\\'][mt_rand(0, 9)])} = $random($of, $depth + 1);
        }
        return $map;
    }
    $fields = ['Line' => ['quantity' => 'int', 'name' => 'string', 'tags' => 'list string'], 'Order' => ['id' => 'int', 'state' => 'State', 'lines' => 'list Line', 'prices' => 'map int float', 'notes' => 'map string Line', 'on' => 'bool?', 'parent' => 'Order?', 'other' => 'list Line']][$type] ?? null;
    if ($fields !== null) {
        $value = new stdClass();
        $names = array_keys($fields);
        shuffle($names);
        foreach ($names as $name) {
            if (mt_rand(0, 9) > 0) {
                $value->$name = $random($fields[$name], $depth + 1);
            }
        }
        return $value;
    }

    return match ($type) { 'int' => mt_rand(-99, 99), 'float' => mt_rand(-99, 99) / 4, 'bool' => mt_rand(0, 1) === 1, 'string' => ['', 'a"b', 'é'][mt_rand(0, 2)], 'State' => ['New', 'Done', 'new'][mt_rand(0, 2)] };
};
$source = $start;
$expected = $texts = [];
while (count($texts) < 600) {
    $value = $random('Order');
    $found = $problems($value, 'Order', '');
    if ($found === [] || count($found) > 99) {
        continue;
    }
    $texts[] = $text = json_encode($value, (mt_rand(0, 1) * JSON_PRETTY_PRINT) | JSON_THROW_ON_ERROR);
    $expected[] = strtr(implode(';', $found), "\n", ' ');
    $source .= 'all("' . strtr($text, ['\\' => '\\\\', '"' => '\\"', '{' => '\\{', "\n" => '\\n']) . "\")\n";
}
foreach ([0, 2] as $checking) {
    file_put_contents("{$directory}/program", (new Compiler($source, 'test.pep', $checking))->compile());
    chmod("{$directory}/program", 0o700);
    [$output] = execute(['timeout', '20', "{$directory}/program"]);
    $output = explode("\n", rtrim($output, "\n"));
    $wrong = array_keys(array_filter($expected, static fn(string $line, int $index): bool => $line !== ($output[$index] ?? null), ARRAY_FILTER_USE_BOTH));
    same("all problems of random JSON (checking {$checking})", [], array_map(static fn(int $i): array => [$texts[$i], $expected[$i], $output[$i] ?? null], array_slice($wrong, 0, 1)));
}
same('some have many problems', true, max(array_map(static fn(string $line): int => substr_count($line, ';'), $expected)) > 8);
$written = static fn(string $text): string => 'all("' . strtr($text, ['\\' => '\\\\', '"' => '\\"', '{' => '\\{']) . "\")\n";
foreach ([
    // What is no JSON ends it, after what was found before.
    '{"id":"a","state":nope}' => 'id|needs a whole number;state|needs a text;state|has something in it that is not JSON',
    '{"id":null,"lines":[{"quantity":"a"},{"quantity":1 "name":2}]}' => 'id|needs a whole number;lines[0].quantity|needs a whole number;lines[0].name|is missing;lines[1]|has something wrong in it, such as a missing comma',
    '{"id":1.5} x' => 'id|needs a whole number;state|is missing;lines|is missing;notes|is missing;|has something after its end',
    '{"id":true,"parent":{"parent":{"lines":[[' => 'id|needs a whole number;parent.parent.lines[0]|needs an object;parent.parent.lines[0]|ends too early',
    '{"other":[[' => '|ends too early',
    '{"id":"a","other":' . str_repeat('[', 200) . str_repeat(']', 200) . '}' => 'id|needs a whole number;|is nested too deeply',
    // 100 are enough.
    '{"lines":[' . str_repeat('1,', 500) . '1]}' => implode(';', array_map(static fn(int $i): string => "lines[{$i}]|needs an object", range(0, 99))),
] as $text => $line) {
    same('all problems of ' . substr($text, 0, 80), ["{$line}\n", '', 0], program($start . $written($text)));
}
// A key of a map can be anything, and two places never read the same.
$keys = ['a', 'a.b', '[', '[0]', ']', '', '"', 'a b', "\t", '-3', 'a\\', '["a"]', "\u{e9}"];
$text = json_encode(array_fill_keys($keys, ['a' => 1]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
$source = "fn all(text: string) { let all: map<string, map<string, string>> = json.read(text) catch { json.Invalid { problems } -> {\nfor wrong in problems { print(wrong.field) }\nreturn\n} } }\n";
same('keys in the place of a problem', [<<<'TEXT'
    a.a
    ["a.b"].a
    ["["].a
    ["[0]"].a
    ["]"].a
    [""].a
    ["\""].a
    ["a b"].a
    ["\t"].a
    -3.a
    a\.a
    ["[\"a\"]"].a
    é.a

    TEXT, '', 0], program($source . $written($text)));
// A name can be as long as the text, and must not come back a hundred times.
$source = "let name = \"n\".repeat(1000000)\nlet lines = \"\\{\\\"tags\\\":[\" + \"1,\".repeat(200) + \"1]\\}\"\n"
    . "all(\"\\{\\\"notes\\\":\\{\\\"{name}\\\":{lines}\\}\\}\")\n";
[$output, $errors, $status] = program($start . $source);
same('problems below a long name', ['notes.' . str_repeat('n', 1000000) . '.tags[0]|needs a text', '', 0], [rtrim($output), $errors, $status]);
modes('all problems and memory', "struct P { t: string, l: list<int> = [] }\nlet mut kept: list<json.Problem> = []\nfor i in 0..60 { let p: P = json.read(\"\\{\\\"l\\\":[{i},\\\"a\\\",\\\"b\\\"]\\}\") catch { json.Invalid { problems } -> {\nkept += problems\nP { t: \"\" }\n} } }\n"
    . "print(kept.len)\nprint(kept[178].field + kept[179].field + kept[179].problem)", "180\nl[2]tis missing\n");
modes('JSON and memory', "struct P { t: string, l: list<string> = [\"d\"] }\nlet mut all: list<P> = []\nfor i in 0..50 { let p: P = json.read(\"\\{\\\"t\\\":\\\"a{i}\\\\n\\\"\\}\") catch { _ -> P { t: \"\" } }\n all.push(p) }\nlet mut text = json.write(all)\nall = []\nlet again: list<P> = json.read(text)?\ntext = \"\"\nprint(json.write(again[49]) + again[7].t)", "{\"t\":\"a49\\n\",\"l\":[\"d\"]}a7\n\n");
same('names', ["1 ab\n", '', 0], program("let error = 1\nlet ok = error == 2\n    || error == 1\n    && true\nprint(\"{error} \" + if ok { \"ab\" } else { \"\" })"));
foreach ([
    'let x = json.read("1")?' => [[1, 9, '`json.read` has to know what to give. Write the type.', 'let x: ... = json.read("1")?']],
    'let x: int = json.read("1")' => [[1, 14, '`json.read` can fail with `json.Invalid`. Pass that on with `?`, or handle it with `catch`.', 'json.read(...)?']],
    'let json = 1' => [],
    "fn h(r: http.Request): string { \"\" }\nhttp.serve(\"127.0.0.1:1\", h)?" => [[2, 27, '`http.serve` needs a `fn(http.Request): http.Response`, and this is a `fn(http.Request): string`.', 'fn h(request: http.Request): http.Response {']],
    "error A\nfn h(r: http.Request): http.Response fails A { fail A }\nhttp.serve(\"127.0.0.1:1\", h)?" => [[3, 27, 'This function can fail with `A`, and here it may not fail. Handle it in the function with `catch`.', 'A -> ...']],
    'http.serve("127.0.0.1:1", 5)?' => [[1, 27, '`http.serve` needs a `fn(http.Request): http.Response`, and this is an `int`.', 'fn(request) { ... }']],
    'http.nothing()' => [[1, 1, 'There is no such thing in `http`. It has `Request`, `Header`, `Response`, `Settings`, `End`, `Upload`, `Client`, `Mistake`, `CannotListen`, `text`, `json`, `isStream`, `redirect`, `makeHead`, `client`, `asked`, `askedAt`, `mistake`, `header`, `cookie`, `setCookie`, `values`, `allValues`, `fields`, `uploads`, `serve`, `headers`, `passOn`, `file`, `static`, `Piece`, `stream`, `pieces`, `ended`, `Folder`, `saveUpload`, `saveBody`, `part`, `Call`, `Reason`, `Failed`, `get`, `post`, `postForm`, `isOk`, `headerOf`, `cookiesOf`, `send`, `makeRequest`, `open`, `read`, `close`, `download`, `Server`, `start`, `stop`, `setClient`, `readValues`, `event`, `eventRetry`, `eventComment`, `Socket`, `Message`, `sendText`, `sendBytes`, `receive`, `closeSocket`, `SocketSettings`, `socket`, `openSocket` and `listener`.', null]],
    'let x = @word("a")' => [[1, 9, 'Pep does not know `@`.', null]],
] as $source => $expected) {
    same("refuse {$source}", $expected, array_map(
        static fn(Pep\Problem $p): array => [$p->position->line, $p->position->column, $p->getMessage(), $p->write],
        (new Compiler($source, 'test.pep'))->check(),
    ));
}
same('an address that is none', ['', "test.pep:2:26  http.CannotListen { address: 1.2.3:80, problem: write it like 127.0.0.1:8080 }\n", 1], program("fn h(r: http.Request): http.Response { http.text(\"\") }\nhttp.serve(\"1.2.3:80\", h)?"));
// With too few parts: what comes after the address in memory is not looked at.
foreach (['1.2:80', '1:80', ':80', '1.2.3:80', '1.2.3.:80', '....:80', '1.2.3.4.5:80'] as $address) {
    same("the address {$address}", ['', 'test.pep:2:' . 18 + strlen($address) . "  http.CannotListen { address: {$address}, problem: write it like 127.0.0.1:8080 }\n", 1], program("fn h(r: http.Request): http.Response { http.text(\"\") }\nhttp.serve(\"{$address}\", h)?"));
    [, $errors, $status] = program("mysql.use(\"mysql://a:b@{$address}/c\")\nmysql.run(\"select 1\")");
    same("the database at {$address}", [1, 1], [$status, preg_match('/^test\.pep:[12]:\d+  /', $errors)]);
}

// The guide shows what its examples print.
// One with the name of a file, as in "```pep shop/users.pep", is for the next one without.
preg_match_all('/```pep(?: (\S+\.pep))?\n(.*?)```/s', (string) file_get_contents(__DIR__ . '/../../docs/guide.md'), $examples);
$others = [];
foreach ($examples[2] as $index => $example) {
    if ($examples[1][$index] !== '') {
        $others[$examples[1][$index]] = $example;
        continue;
    }
    preg_match_all('~// -> (.*)~', $example, $shown);
    [$output, $errors, $status] = program($example, files($others) . '/guide.pep');
    same('guide: ' . (string) strtok($example, "\n"), [implode(' ', $shown[1]), ...str_contains($example, 'Usage: greet') ? ["Usage: greet NAME\n", 2] : ['', 0]], [strtr(trim($output), "\n", ' '), $errors, $status]);
    if (str_contains($example, 'test "')) {
        [$output, , $status] = execute([(string) realpath(__DIR__ . '/../../bin/pep'), 'test', files(['guide.pep' => $example] + $others) . '/guide.pep']);
        same('tests in the guide: ' . (string) strtok($example, "\n"), 0, $status === 0 && str_contains($output, ' tests passed') ? 0 : $output);
    }
    $others = [];
}

// One that is a command with commands in it, and says how to use it when it is started without any.
preg_match_all('/```pep notes\n(.*?)```/s', (string) file_get_contents(__DIR__ . '/../../docs/guide.md'), $examples);
same('a command in the guide', 1, count($examples[1]));
same('it says how to use it', ['', "Usage: notes add TEXT\n       notes list\n       notes remove ID...\n", 2], program($examples[1][0] ?? ''));
[$output] = execute([(string) realpath(__DIR__ . '/../../bin/pep'), 'test', files(['guide.pep' => $examples[1][0] ?? '']) . '/guide.pep']);
same('its tests', true, str_contains($output, '2 of 2 tests passed') ?: $output);

preg_match_all('/```pep server\n(.*?)```/s', (string) file_get_contents(__DIR__ . '/../../docs/guide.md'), $examples);
same('the servers in the guide', [array_fill(0, count($examples[1]), []), []], [array_map(static fn(string $example): array => (new Compiler($example, 'guide.pep'))->check(), $examples[1]), (new Compiler((string) file_get_contents(__DIR__ . '/../../examples/server.pep'), 'server.pep'))->check()]);

// Its index has every section and all names of the library, and leads nowhere else.
$guide = (string) preg_replace('/^```.*?^```$/ms', '', (string) file_get_contents(__DIR__ . '/../../docs/guide.md'));
preg_match_all('/^(#{2,3}) (.*)$/m', $guide, $headings);
$place = static fn(string $heading): string => str_replace(' ', '-', (string) preg_replace('/[^a-z0-9 -]/', '', strtolower($heading)));
$index = explode("\n## ", $guide, 3)[1];
foreach ($headings[2] as $i => $heading) {
    if ($headings[1][$i] === '##' && $heading !== 'Where to find what') {
        same("the index of the guide has the section {$heading}", true, str_contains($index, "(#{$place($heading)})"));
    }
}
preg_match_all('/\]\(#([^)]*)\)/', $guide, $links);
same('links in the guide', [], array_values(array_diff($links[1], array_map($place, $headings[2]))));
$names = array_merge(...array_map(static fn(string $module): array => array_map(static fn(string $name): string => "{$module}.{$name}", Pep\Library::names($module)), Pep\Lexer::MODULES));
same('names that the index of the guide does not have', [], array_values(array_filter($names, static fn(string $name): bool => !str_contains($index, "`{$name}`"))));

// Values in a query, against PHP. They can be any bytes, so they are shown in hexadecimal.
$source = "fn show(values: map<string, string>) {\nlet mut all = \"\"\nfor name, value in values { all += \"{name.hex()}={value.hex()} \" }\nprint(all) }\n";
$expected = '';
for ($i = 0; $i < 300; $i++) {
    $text = '';
    for ($j = mt_rand(0, 12); $j > 0; $j--) {
        $text .= ['a', 'b', '=', '&', '+', '%20', '%C3%A9', '%c3%a9', '%', '%2', '%zz', '1', 'é', '%3D', '%26', '%FF', '%00'][mt_rand(0, 16)];
    }
    $values = [];
    foreach (explode('&', $text) as $part) {
        if ($part !== '') {
            [$name, $value] = explode('=', $part, 2) + [1 => ''];
            [$name, $value] = [urldecode($name), urldecode($value)];
            $values[$name] = $value;
        }
    }
    $source .= "show(http.values(\"{$text}\"))\n";
    foreach ($values as $name => $value) {
        $expected .= bin2hex((string) $name) . '=' . bin2hex($value) . ' ';
    }
    $expected .= "\n";
}
same('values in a query', [$expected, '', 0], program($source));
$source = "fn show(text: string, name: string) { print(http.allValues(text, name).map(fn(v) { v.hex() }).join(\",\") + \" {http.allValues(text, name).len}\") }\n";
$expected = '';
for ($i = 0; $i < 200; $i++) {
    $text = implode('&', array_map(static fn(): string => ['', 'tag', 't%61g', 'tag%5B%5D', 'a', 'Tag', 'tag+'][mt_rand(0, 6)] . ['', '=', '=a', '=b+c', '=%26%3D', '=a=b', '=%FF'][mt_rand(0, 6)], array_fill(0, mt_rand(1, 7), 0)));
    foreach (['tag', 'tag[]', ''] as $name) {
        $values = [];
        foreach (explode('&', $text) as $part) {
            if ($part !== '' && urldecode(explode('=', $part, 2)[0]) === $name) {
                $values[] = bin2hex(urldecode(explode('=', $part, 2)[1] ?? ''));
            }
        }
        $source .= "show(\"{$text}\", \"{$name}\")\n";
        $expected .= implode(',', $values) . ' ' . count($values) . "\n";
    }
}
same('all values of one name', [$expected, '', 0], program($source));

// Forms and files without a server, in every mode of memory. tests/uploads.php has the rest.
mkdir("{$directory}/public");
file_put_contents("{$directory}/public/a.css", 'p');
file_put_contents("{$directory}/public/index.html", 'home');
touch("{$directory}/public/a.css", 784_111_777);
modes('forms and files', str_replace('DIR', $directory, <<<'PEP'
    fn part(line: string, value: string): string { "--B\r\nContent-Disposition: form-data; {line}\r\n\r\n{value}\r\n" }
    fn ask(path: string, more: string): string {
        let answer = http.static(http.Request { path: path, head: more }, "DIR/public") ?? return "none"
        "{answer.status} {answer.type} {answer.body} {answer.headers[0].name} {answer.headers.len}"
    }
    let mut body = ""
    for i in 0..30 { body += part("name=\"n{i % 7}\"", "value {i}") + part("name=\"f{i}\"; filename=\"C:\\x\\{i}.txt\"\r\nContent-Type: text/plain; charset=x", "file {i}") }
    let mut request = http.Request { method: "POST", head: "Content-Type: multipart/form-data; boundary=\"B\"\r\n", body: body + "--B--" }
    body = ""
    print(json.write(http.fields(request)))
    let mut all: list<http.Upload> = []
    for upload in http.uploads(request) { all.push(upload) }
    request = http.Request { body: "a=1&b=c+d" }
    print("{all.len} {json.write(all[29])} {all[0].body}")
    print(json.write(http.fields(request)) + " {http.uploads(request).len}")
    for path in ["/a.css", "/", "/b", "/../a.css"] { print(ask(path, "")) }
    print(ask("/a.css", "If-Modified-Since: Sun, 06 Nov 1994 08:49:37 GMT\r\n"))
    print(ask("/a.css", "If-Modified-Since: Sun, 06 Nov 1994 08:49:36 GMT\r\n"))
    fn send(path: string, headers: map<string, string>): string {
        let mut answer = http.file(path, headers) catch { file.Problem { problem } -> return problem }
        answer.headers.push(http.Header { name: "X-Last", value: "1" })
        "{answer.status} {answer.type} {answer.body} {answer.headers.map(fn(header) { header.name + "=" + header.value }).join(" ")}"
    }
    print(send("DIR/public/a.css", []))
    print(send("DIR/public/a.css", ["content-TYPE": "text/csv", "X-A": "b c", "X-B": ""]))
    print(send("DIR/public", []))
    print(send("DIR/public/none", []))
    print(send("/dev/null", []))
    PEP), <<<'TEXT'
    {"n0":"value 28","n1":"value 29","n2":"value 23","n3":"value 24","n4":"value 25","n5":"value 26","n6":"value 27"}
    30 {"name":"f29","file":"29.txt","type":"text/plain","body":"file 29","size":7} file 0
    {"a":"1","b":"c d"} 0
    200 text/css; charset=utf-8 p Last-Modified 1
    200 text/html; charset=utf-8 home Last-Modified 1
    none
    none
    304 text/plain; charset=utf-8  Last-Modified 1
    200 text/css; charset=utf-8 p Last-Modified 1
    200 text/css; charset=utf-8 p X-Last=1
    200 text/csv p X-A=b c X-B= X-Last=1
    it is a directory
    there is no such file
    it is no file with an end, but a device or a pipe

    TEXT);
array_map(unlink(...), glob("{$directory}/public/*") ?: []);
rmdir("{$directory}/public");

// Requests for a test, and answers that send the client elsewhere.
$source = <<<'PEP'
    fn show(request: http.Request): string { "{http.cookie(request, "session") ?? "-"} {http.cookie(request, "b") ?? "-"} {http.header(request, "x-a") ?? "-"}" }
    let made = http.makeHead(["Cookie": "session=abc; b=1", "X-A": " a:b "])
    print(json.write(made))
    print(show(http.Request { head: made }))
    // Written by hand, with the ends of lines of a text.
    for head in ["Cookie: session=abc; b=1\nX-A: a", "Cookie: session=abc; b=1\nX-A: a\n", "X-B: 1\r\nCookie: session=abc\nX-A: a\r\nX-C: 1", "\n\nX-A: a\n", "Cookie: session=abc\rX-A: a", "\n", "X-A\nX-A:\n"] {
        print(show(http.Request { head: head }))
    }
    let form = http.Request { method: "POST", head: http.makeHead(["Content-Type": "application/x-www-form-urlencoded"]), body: "a=1&b=c+d" }
    print(json.write(http.fields(form)))
    print(json.write(http.Request { }))
    let mut response = http.redirect("/login")
    response.headers.push(http.setCookie("a", "b", 5))
    print(json.write(response))
    for status in [301, 302, 303, 307, 308] { print(http.redirect("https://a.b/", status).status) }
    PEP;
same('requests and redirects', [<<<'TEXT'
    "Cookie: session=abc; b=1\r\nX-A:  a:b \r\n"
    abc 1 a:b
    abc 1 a
    abc 1 a
    abc - a
    - - a
    abc - -
    - - -
    - - 
    {"a":"1","b":"c d"}
    {"method":"GET","path":"/","query":"","head":"","body":""}
    {"status":303,"type":"text/plain; charset=utf-8","body":"","headers":[{"name":"Location","value":"/login"},{"name":"Set-Cookie","value":"a=b; Max-Age=5; Path=/; HttpOnly; Secure; SameSite=Lax"}],"tries":0}
    301
    302
    303
    307
    308

    TEXT, '', 0], program($source));

// The request that a server gets for a call. tests/client-forms.php compares forms with files with those that are sent.
$source = <<<'PEP'
    fn show(call: http.Call) {
        let request = http.makeRequest(call)
        print("{request.method} {request.path} [{request.query}] {request.body} " + request.head.replace("\r\n", "|"))
    }
    show(http.Call { url: "/" })
    show(http.Call { url: "/a b?x=1#y", query: ["q": "a b"], token: "t" })
    show(http.Call { url: "https://shop.example/todos", method: "post", body: "[1]", headers: [http.Header { name: "Cookie", value: "a=b" }] })
    show(http.Call { url: "/form", method: "POST", form: ["a": "b c"] })
    let picture = http.Upload { name: "picture", file: "a.png", type: "image/png", body: "\r\n--Pep" }
    let request = http.makeRequest(http.Call { url: "/", method: "POST", form: ["title": "Crab"], uploads: [picture, http.Upload { name: "none", file: "", body: "" }] })
    print(http.fields(request)["title"] ?? "none")
    print(http.uploads(request) == [http.Upload { ...picture, size: picture.body.len }])
    PEP;
same('requests of calls', [<<<'TEXT'
    GET / []  Host: localhost|Connection: close|User-Agent: Pep|
    GET /a%20b [x=1&q=a%20b]  Host: localhost|Connection: close|Authorization: Bearer t|User-Agent: Pep|
    POST /todos [] [1] Host: shop.example|Connection: close|Cookie: a=b|User-Agent: Pep|Content-Length: 3|Content-Type: application/json|
    POST /form [] a=b%20c Host: localhost|Connection: close|User-Agent: Pep|Content-Length: 7|Content-Type: application/x-www-form-urlencoded|
    Crab
    true

    TEXT, '', 0], program($source));
modes('requests of calls and memory', <<<'PEP'
    let mut kept: list<http.Request> = []
    for i in 0..40 {
        let mut form = ["n": "{i}"]
        form["x{i}"] = "y".repeat(i)
        kept.push(http.makeRequest(http.Call { url: "/{i}", method: "POST", form, uploads: [http.Upload { name: "f", file: "{i}.txt", body: "body {i}" }] }))
    }
    print(kept[39].path + (http.fields(kept[39])["n"] ?? "") + http.uploads(kept[7])[0].body + http.uploads(kept[39])[0].file)
    PEP, "/3939body 739.txt\n");

// The first example of the README.
preg_match('/```\n(.*?)```/s', (string) file_get_contents(__DIR__ . '/../../README.md'), $example);
same('README', ["Hello Dau\nHello Bang\n", '', 0], program($example[1]));

// A mistake inside the library is about what it was given, so it names the line that called it.
foreach ([
    "\n\nprint(time.from(time.Date { year: 9223372036854775807 }))" => 'test.pep:3:7  This result does not fit in an int.',
    "fn show(year: int): string {\n  time.iso(time.from(time.Date { year: year })) }\nprint(time.iso(0))\nprint(show(9223372036854775807))" => 'test.pep:2:12  This result does not fit in an int.',
    // The inner call is done by then, and what is worked out for the outer one comes before it.
    "print(time.text(\n    time.from(time.Date { year: 9223372036854775807 })))" => 'test.pep:2:5  This result does not fit in an int.',
    "print(time.from(\n    time.Date { year: time.from(time.Date { year: 0 }) * 0 + 9223372036854775807 }))" => 'test.pep:1:7  This result does not fit in an int.',
    'print(http.makeHead(["A b": "c"]))' => 'test.pep:1:7  `A b` cannot be the name of a header.',
    'print(http.makeHead(["A": "b\nX: c"]))' => 'test.pep:1:7  The header `A` has a new line or another control character in its value.',
    'print(http.makeRequest(http.Call { url: "nowhere" }).path)' => 'test.pep:1:7  An address starts with https:// or http://, and this one is `nowhere`.',
    'print(http.makeRequest(http.Call { url: "/", uploads: [http.Upload { name: "a", file: "b", body: "" }] }).path)' => 'test.pep:1:7  A call with `uploads` needs a `method` that sends a body, such as "POST".',
    'print(http.redirect("/", 200).status)' => 'test.pep:1:7  200 is no status of a redirect. Use 301, 302, 303, 307 or 308.',
    'print(crypto.code(0))' => 'test.pep:1:7  The length of `crypto.code` can be 1 to 1000. This one is 0.',
    'print(crypto.code(8, "a"))' => 'test.pep:1:7  `crypto.code` chooses from the letters that it gets, and needs at least two.',
    'print(crypto.random(6, 1))' => 'test.pep:1:7  crypto.random needs the smaller number first.',
    "let mut a = [1]\nlet n = time.now()\na.insert(5, n)" => 'test.pep:3:3  There is no place 5 in this list, whose `len` is 1.',
    "fn h(r: http.Request): http.Response { http.text(\"\") }\nhttp.serve(\"127.0.0.1:1\", h, http.Settings { bodyLimit: -1 })?" => 'test.pep:2:1  The bodyLimit of a server can be 0 to 104857600 bytes, which is 100 MB. This one is -1.',
    "fn h(r: http.Request): http.Response { http.text(\"\") }\nhttp.serve(\"127.0.0.1:1\", h, http.Settings { stopLimit: 0 })?" => 'test.pep:2:1  The stopLimit of a server can be 1 to 3600 seconds. This one is 0.',
] as $source => $expected) {
    [, $errors, $status] = program($source);
    same("a mistake with the library: {$source}", ["{$expected}\n", 1], [$errors, $status]);
}
same('a mistake with the library in another file', ['', "times.pep:2:31  This result does not fit in an int.\n", 1], execute('cd ' . files([
    'main.pep' => "use \"times\"\nprint(times.show(9223372036854775807))",
    'times.pep' => "\npub fn show(year: int): int { time.from(time.Date { year: year }) }",
]) . ' && ' . realpath(__DIR__ . '/../../bin/pep') . ' run main.pep'));

// What a round of review found at the edges: a name in JSON that is no UTF-8 and that nobody asked for, numbers by chance over more
// than half of all there are, the earliest second, and a name of the library right after the dots of a range.
modes('edges of json.read, crypto.random, time.date and a range', <<<'PEP'
    struct User { name: string }
    let bad = '{"name":"ok","' + ("ff".fromHex() ?? "") + '":1}'
    let refused = User { name: "refused" }
    let u: User = json.read(bad) catch { _ -> refused }
    print("{json.valid(bad)} {u.name}")
    let mut seen = 0
    for _ in 0..200 {
        let a = crypto.random(0, int.max)
        let b = crypto.random(int.min, int.max)
        let c = crypto.random(int.min, 0)
        let d = crypto.random(-5, int.max - 6)
        if a >= 0 && c <= 0 && d >= -5 && d <= int.max - 6 { seen += 1 }
        if b < 0 { seen += 1000 }
    }
    print("{seen % 1000} {seen / 1000 > 50 && seen / 1000 < 150}")
    print("{time.date(int.min).year} {time.date(-1).year} {time.date(-86400).day} {time.date(-86401).day} {time.date(0).day} {time.date(86399).day} {time.date(int.max).year}")
    for i in 0..crypto.random(1, 1) { print(i) }
    print((0..int.min + 3 - int.min).len)
    PEP, "false refused\n200 true\n-292277022657 1969 31 30 1 1 292277026596\n0\n3\n");
