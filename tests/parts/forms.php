<?php

declare(strict_types=1);

// A query or a form as a struct, with http.readValues: what the fields get, against parse_str of PHP.

use Pep\Compiler;

require __DIR__ . '/../support.php';

final class FormFields
{
    /** What each field is: its type, whether it is a list, whether it may be missing, and what it is then. */
    private const array FIELDS = [
        'tag' => ['string', true, false, []], 'name' => ['string', false, false, null], 'search' => ['string', false, false, 'x'], 'note' => ['string', false, true, null],
        'page' => ['int', false, false, 1], 'id' => ['int', false, false, null], 'size' => ['int', false, true, null], 'ids' => ['int', true, false, [7]], 'price' => ['float', false, true, null], 'rate' => ['float', false, false, 0.5],
        'on' => ['bool', false, false, false], 'off' => ['bool', false, true, true], 'flags' => ['bool', true, true, null], 'state' => ['State', false, true, null], 'states' => ['State', true, false, []], 'sort' => ['Sort', false, false, 'New'], 'way' => ['Sort', false, false, null],
    ];

    public const string STRUCT = <<<'PEP'
        enum State { New, Done = "is done" }
        enum Sort { New, Title = "title" }
        struct Filter { tag: list<string>, name: string, search: string = "x", note: string?, page: int = 1, id: int, size: int?, ids: list<int> = [7], price: float?, rate: float = 0.5,
            on: bool = false, off: bool? = true, flags: list<bool>?, state: State?, states: list<State>, sort: Sort = Sort.New, way: Sort }
        fn show(text: string) {
            let read: json.Read<Filter> = http.readValues(text)
            print(json.write(read.value) + " " + read.problems.map(fn(p) { "{p.field} {p.problem}" }).join(";"))
        }

        PEP;

    public static function random(): string
    {
        $parts = [];
        for ($i = mt_rand(0, 25); $i > 0; $i--) {
            $name = mt_rand(0, 12) === 0 ? ['', 'other', 'pag', 'pages', '%zz', '%ff', 'a.b', 'tag[0]', '%00'][mt_rand(0, 8)] : array_rand(self::FIELDS);
            $name .= ['', '', '', '[]', '%5B%5d'][mt_rand(0, 4)];
            if (mt_rand(0, 9) === 0 && $name !== '') {
                $name = sprintf('%%%02x', ord($name[0])) . substr($name, 1);
            }
            $values = ['', 'a+b', 'caf%C3%A9', '%ff', '%zz%', '%4', '=', '=x', '%26%3D', '%00', '0', '1', '-5', '007', '+5', '5+', '1.5', '1e3', '1e999', '.5', '9223372036854775807', '-9223372036854775808', '9223372036854775808', '-', 'true', 'false', 'on', 'off', 'On', 'New', 'new', 'is+done', 'is%20done', 'title', '%C3', '%e2%82%ac', '%ed%a0%80', '%22%5C', '{}'];
            $parts[] = $name . (mt_rand(0, 9) === 0 ? '' : '=' . $values[array_rand($values)]);
            if (mt_rand(0, 9) === 0) {
                $parts[] = '';
            }
        }
        $text = implode('&', $parts);
        // Damaged somewhere.
        if ($text !== '' && mt_rand(0, 3) === 0) {
            $text[mt_rand(0, strlen($text) - 1)] = ['&', '=', '%', '+', "\xff", "\0", ']'][mt_rand(0, 6)];
        }

        return $text;
    }

    /** What parse_str finds: a text for each field, or a list of them. */
    private static function parsed(string $text): array
    {
        $parts = [];
        // The text ends for PHP at a byte 0 that is there as it is.
        foreach (explode('&', str_replace("\0", '%00', $text)) as $part) {
            // PHP makes other names of some, such as `a_b` of `a.b`, and a name with `[]` a list even where it is none.
            [$name, $value] = explode('=', $part, 2) + [1 => ''];
            $name = urldecode($name);
            $isList = str_ends_with($name, '[]');
            $name = $isList ? substr($name, 0, -2) : $name;
            if (isset(self::FIELDS[$name]) && (!$isList || self::FIELDS[$name][1])) {
                $parts[] = $name . (self::FIELDS[$name][1] ? '[]' : '') . "={$value}";
            }
        }
        parse_str(implode('&', $parts), $found);

        return $found;
    }

    /** @return array{mixed, ?string} The value, or what is wrong. */
    private static function read(string $text, string $type): array
    {
        $isWhole = preg_match('/^-?\d+$/D', $text) === 1;
        $isNumber = preg_match('/^-?\d+(\.\d+)?([eE][-+]?\d+)?$/D', $text) === 1;
        $value = match ($type) {
            'string' => $text,
            'int' => $isWhole && filter_var(preg_replace('/^(-?)0+(?=\d)/', '$1', $text), FILTER_VALIDATE_INT) !== false ? (int) $text : null,
            'float' => $isNumber && is_finite((float) $text) ? (float) $text : null,
            'bool' => ['true' => true, 'on' => true, '1' => true, 'false' => false, 'off' => false, '0' => false][$text] ?? null,
            'State' => in_array($text, ['New', 'is done'], true) ? $text : null,
            'Sort' => in_array($text, ['New', 'title'], true) ? $text : null,
        };

        return match (true) {
            !mb_check_encoding($text, 'UTF-8') => [null, 'is not valid UTF-8'],
            $value !== null => [$value, null],
            default => [null, match ($type) {
                'int' => $isWhole ? 'is too large a number' : 'needs a whole number',
                'float' => $isNumber ? 'is too large a number' : 'needs a number',
                'bool' => 'needs true or false',
                'State' => 'is none of New, is done',
                'Sort' => 'is none of New, title',
            }],
        };
    }

    /** What the program has to print for it. */
    public static function expected(string $text): string
    {
        $found = self::parsed($text);
        $values = $problems = [];
        foreach (self::FIELDS as $name => [$type, $isList, $isMaybe, $without]) {
            $nothing = ['string' => '', 'int' => 0, 'float' => 0.0, 'bool' => false, 'State' => 'New', 'Sort' => 'New'][$type];
            $given = array_filter((array) ($found[$name] ?? []), static fn(string $one): bool => $one !== '' || ($type === 'string' && !$isMaybe));
            $items = [];
            foreach (array_values($given) as $index => $one) {
                [$value, $problem] = self::read($one, $type);
                if ($problem !== null) {
                    $problems[] = $name . ($isList ? "[{$index}]" : '') . " {$problem}";
                }
                $items[] = $value ?? ($isList ? $nothing : $without ?? ($isMaybe ? null : $nothing));
            }
            if ($items === [] && $without === null && !$isMaybe) {
                $problems[] = "{$name} is missing";
            }
            $values[$name] = $items === [] ? $without ?? ($isMaybe ? null : $nothing) : ($isList ? $items : $items[0]);
        }

        return json_encode($values, JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . ' ' . implode(';', $problems);
    }
}

$texts = ['', '&', '=', '&&=&', 'tag', 'tag=', 'tag[]', 'page=1&page=', 'page=&page=2', 'ids=&ids[]=', 'page[]=5', 'tag=a&tag[]=b&tag=c', 'name=%', 'name=%4', 'id'];
while (count($texts) < 600) {
    $texts[] = FormFields::random();
}
$source = FormFields::STRUCT;
foreach ($texts as $text) {
    $source .= 'show("' . strtr($text, ['\\' => '\\\\', '"' => '\\"', '{' => '\\{', "\0" => '" + [0].fromBytes() + "', "\xff" => '" + [255].fromBytes() + "']) . "\")\n";
}
foreach ([0, 2] as $checking) {
    $program = (new Compiler($source, 'test.pep', $checking))->compile();
    file_put_contents("{$directory}/program", is_string($program) ? $program : throw $program[0]);
    chmod("{$directory}/program", 0o700);
    [$output] = execute(['timeout', '20', "{$directory}/program"]);
    $output = explode("\n", rtrim($output, "\n"));
    $wrong = array_keys(array_filter($texts, static fn(string $text, int $index): bool => FormFields::expected($text) !== ($output[$index] ?? null), ARRAY_FILTER_USE_BOTH));
    same("forms as parse_str reads them (checking {$checking})", [], array_map(static fn(int $i): array => [$texts[$i], FormFields::expected($texts[$i]), $output[$i] ?? null], array_slice($wrong, 0, 1)));
}

modes('a form and memory', <<<'PEP'
    enum State { New, Done = "done" }
    struct F { t: string, l: list<string> = ["d"], n: list<int>?, s: State?, m: int? }
    fn all<T>(text: string): json.Read<T> { http.readValues(text) }
    let mut kept: list<json.Read<F>> = []
    for i in 0..60 {
        kept.push(all("t=a{i}&m={i}&s=done" + "&n={i}&n=x&l[]=b+{i}".repeat(i)))
    }
    let last = kept[2]
    let many = kept[59]
    kept = []
    print(json.write(last))
    print("{many.value.l.len} {many.value.l[58]} {(many.value.n ?? []).len} {many.problems.len}")
    // No more than 100 problems, however many there are.
    let bad: json.Read<F> = http.readValues("n=x&".repeat(5000))
    print("{bad.problems.len} {bad.problems[99].field} {(bad.value.n ?? []).len} {bad.value.l.join(",")}")
    PEP, "{\"value\":{\"t\":\"a2\",\"l\":[\"b 2\",\"b 2\"],\"n\":[2,0,2,0],\"s\":\"done\",\"m\":2},\"problems\":[{\"field\":\"n[1]\",\"problem\":\"needs a whole number\"},{\"field\":\"n[3]\",\"problem\":\"needs a whole number\"}]}\n59 b 59 118 59\n100 n[98] 5000 d\n");
