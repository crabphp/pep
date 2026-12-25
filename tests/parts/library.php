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
    same("JSON {$text}", ['', 'test.pep:3:' . (strlen(explode("\n", $program)[2])) . "  json.Invalid { field: {$field}, problem: {$problem} }\n", 1], program($program));
}
modes('JSON and memory', "struct P { t: string, l: list<string> = [\"d\"] }\nvar all: list<P> = []\nfor i in 0..50 { let p: P = json.read(\"\\{\\\"t\\\":\\\"a{i}\\\\n\\\"\\}\") catch { _ -> P { t: \"\" } }\n all.push(p) }\nvar text = json.write(all)\nall = []\nlet again: list<P> = json.read(text)?\ntext = \"\"\nprint(json.write(again[49]) + again[7].t)", "{\"t\":\"a49\\n\",\"l\":[\"d\"]}a7\n\n");
same('names', ["1 ab\n", '', 0], program("let error = 1\nlet ok = error == 2\n    || error == 1\n    && true\nprint(\"{error} \" + if ok { \"ab\" } else { \"\" })"));
foreach ([
    'let x = json.read("1")?' => [[1, 9, '`json.read` has to know what to give. Write the type.', 'let value: User = json.read(...)?']],
    'let x: int = json.read("1")' => [[1, 14, '`json.read` can fail with `json.Invalid`. Pass that on with `?`, or handle it with `catch`.', 'json.read(...)?']],
    'let json = 1' => [],
    "fn h(r: http.Request): string { \"\" }\nhttp.serve(\"127.0.0.1:1\", h)?" => [[2, 27, '`http.serve` needs a `fn(http.Request): http.Response`, and this is a `fn(http.Request): string`.', 'fn h(request: http.Request): http.Response {']],
    "error A\nfn h(r: http.Request): http.Response fails A { fail A }\nhttp.serve(\"127.0.0.1:1\", h)?" => [[3, 27, 'This function can fail with `A`, and here it may not fail. Handle it in the function with `catch`.', 'A -> ...']],
    'http.serve("127.0.0.1:1", 5)?' => [[1, 27, '`http.serve` needs a `fn(http.Request): http.Response`, and this is an `int`.', 'fn(request) { ... }']],
    'http.nothing()' => [[1, 1, 'There is no such thing in `http`. It has `Request`, `Header`, `Response`, `Settings`, `Upload`, `Client`, `CannotListen`, `text`, `json`, `redirect`, `redirectWith`, `makeHead`, `client`, `header`, `cookie`, `setCookie`, `values`, `fields`, `uploads`, `static`, `serve`, `serveWith`, `Call`, `Reason`, `Failed`, `get`, `post`, `postForm`, `isOk`, `headerOf` and `send`.', null]],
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
    [, $errors, $status] = program("mysql.use(\"mysql://a:b@{$address}/c\")\nmysql.run(\"select 1\")?");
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
    $others = [];
    same('guide: ' . (string) strtok($example, "\n"), [implode(' ', $shown[1]), '', 0], [strtr(trim($output), "\n", ' '), $errors, $status]);
    if (str_contains($example, 'test "')) {
        [$output, , $status] = execute([(string) realpath(__DIR__ . '/../../bin/pep'), 'test', files(['guide.pep' => $example]) . '/guide.pep']);
        same('tests in the guide: ' . (string) strtok($example, "\n"), 0, $status === 0 && str_contains($output, ' tests passed') ? 0 : $output);
    }
}

preg_match_all('/```pep server\n(.*?)```/s', (string) file_get_contents(__DIR__ . '/../../docs/guide.md'), $examples);
same('the servers in the guide', [array_fill(0, 7, []), []], [array_map(static fn(string $example): array => (new Compiler($example, 'guide.pep'))->check(), $examples[1]), (new Compiler((string) file_get_contents(__DIR__ . '/../../examples/server.pep'), 'server.pep'))->check()]);

// Values in a query, against PHP. They can be any bytes, so they are shown in hexadecimal.
$source = "fn show(values: map<string, string>) {\nvar all = \"\"\nfor name, value in values { all += \"{name.hex()}={value.hex()} \" }\nprint(all) }\n";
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
    var body = ""
    for i in 0..30 { body += part("name=\"n{i % 7}\"", "value {i}") + part("name=\"f{i}\"; filename=\"C:\\x\\{i}.txt\"\r\nContent-Type: text/plain; charset=x", "file {i}") }
    var request = http.Request { method: "POST", head: "Content-Type: multipart/form-data; boundary=\"B\"\r\n", body: body + "--B--" }
    body = ""
    print(json.write(http.fields(request)))
    var all: list<http.Upload> = []
    for upload in http.uploads(request) { all.push(upload) }
    request = http.Request { body: "a=1&b=c+d" }
    print("{all.len} {json.write(all[29])} {all[0].body}")
    print(json.write(http.fields(request)) + " {http.uploads(request).len}")
    for path in ["/a.css", "/", "/b", "/../a.css"] { print(ask(path, "")) }
    print(ask("/a.css", "If-Modified-Since: Sun, 06 Nov 1994 08:49:37 GMT\r\n"))
    print(ask("/a.css", "If-Modified-Since: Sun, 06 Nov 1994 08:49:36 GMT\r\n"))
    PEP), <<<'TEXT'
    {"n0":"value 28","n1":"value 29","n2":"value 23","n3":"value 24","n4":"value 25","n5":"value 26","n6":"value 27"}
    30 {"name":"f29","file":"29.txt","type":"text/plain","body":"file 29"} file 0
    {"a":"1","b":"c d"} 0
    200 text/css; charset=utf-8 p Last-Modified 1
    200 text/html; charset=utf-8 home Last-Modified 1
    none
    none
    304 text/plain; charset=utf-8  Last-Modified 1
    200 text/css; charset=utf-8 p Last-Modified 1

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
    var response = http.redirect("/login")
    response.headers.push(http.setCookie("a", "b", 5))
    print(json.write(response))
    for status in [301, 302, 303, 307, 308] { print(http.redirectWith("https://a.b/", status).status) }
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
    {"status":303,"type":"text/plain; charset=utf-8","body":"","headers":[{"name":"Location","value":"/login"},{"name":"Set-Cookie","value":"a=b; Max-Age=5; Path=/; HttpOnly; Secure; SameSite=Lax"}]}
    301
    302
    303
    307
    308

    TEXT, '', 0], program($source));

// The first example of the README.
preg_match('/```\n(.*?)```/s', (string) file_get_contents(__DIR__ . '/../../README.md'), $example);
same('README', ["Hello Dau\nHello Bang\n", '', 0], program($example[1]));

// A mistake inside the library is about what it was given, so it names the line that called it.
foreach ([
    "\n\nprint(time.from(time.Date { year: 9223372036854775807 }))" => 'test.pep:3:7  This result does not fit in an int.',
    "fn show(at: int): string {\n  time.iso(at) }\nprint(time.iso(0))\nprint(show(-9223372036854775807))" => 'test.pep:2:3  This result does not fit in an int.',
    // The inner call is done by then, and what is worked out for the outer one comes before it.
    "print(time.text(\n    time.from(time.Date { year: 9223372036854775807 })))" => 'test.pep:2:5  This result does not fit in an int.',
    "print(time.from(\n    time.Date { year: time.from(time.Date { year: 0 }) * 0 + 9223372036854775807 }))" => 'test.pep:1:7  This result does not fit in an int.',
    'print(http.makeHead(["A b": "c"]))' => 'test.pep:1:7  `A b` cannot be the name of a header.',
    'print(http.makeHead(["A": "b\nX: c"]))' => 'test.pep:1:7  The header `A` has a new line or another control character in its value.',
    'print(http.redirectWith("/", 200).status)' => 'test.pep:1:7  200 is no status of a redirect. Use 301, 302, 303, 307 or 308.',
    'print(crypto.random(6, 1))' => 'test.pep:1:7  crypto.random needs the smaller number first.',
    "let n = 1\nprint(crypto.random(-9223372036854775807, 9223372036854775807))" => 'test.pep:2:7  This result does not fit in an int.',
    "var a = [1]\nlet n = time.now()\na.insert(5, n)" => 'test.pep:3:3  There is no place 5 in this list, whose `len` is 1.',
    "fn h(r: http.Request): http.Response { http.text(\"\") }\nhttp.serveWith(\"127.0.0.1:1\", h, http.Settings { bodyLimit: -1 })?" => 'test.pep:2:1  The bodyLimit of a server can be 0 to 104857600 bytes, which is 100 MB. This one is -1.',
] as $source => $expected) {
    [, $errors, $status] = program($source);
    same("a mistake with the library: {$source}", ["{$expected}\n", 1], [$errors, $status]);
}
same('a mistake with the library in another file', ['', "times.pep:2:31  This result does not fit in an int.\n", 1], execute('cd ' . files([
    'main.pep' => "use \"times\"\nprint(times.show(9223372036854775807))",
    'times.pep' => "\npub fn show(year: int): int { time.from(time.Date { year: year }) }",
]) . ' && ' . realpath(__DIR__ . '/../../bin/pep') . ' run main.pep'));
