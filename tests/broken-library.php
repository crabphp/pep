<?php

declare(strict_types=1);

// Hostile texts for the library, and the same functions in PHP. See broken.php, which runs this.

use Pep\Compiler;

/** JSON read strictly and by type, as Pep reads it. Everything that is wrong throws. */
final class StrictJson
{
    private int $at = 0;
    private int $depth = 0;

    public function __construct(private readonly string $text) {}

    /** @return array{string, mixed} Its kind and what is in it. */
    public function tree(): array
    {
        $tree = $this->any();
        $this->blank();
        if ($this->at !== strlen($this->text)) {
            throw new DomainException('more after the end');
        }

        return $tree;
    }

    private function blank(): void
    {
        $this->at += strspn($this->text, " \t\r\n", $this->at);
    }

    private function take(string $pattern): ?string
    {
        if (preg_match("/\\G{$pattern}/", $this->text, $found, 0, $this->at) !== 1) {
            return null;
        }
        $this->at += strlen($found[0]);

        return $found[0];
    }

    private function any(): array
    {
        $this->blank();
        $word = $this->take('(?:true|false|null)');
        if ($word !== null) {
            return $word === 'null' ? ['null', null] : ['bool', $word === 'true'];
        }
        $number = $this->take('-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?');
        if ($number !== null) {
            return ['number', $number];
        }
        $text = $this->take('"(?:[^"\\\\\x00-\x1f]|\\\\["\\\\\/bfnrt]|\\\\u[0-9a-fA-F]{4})*+"');
        if ($text !== null) {
            $value = json_decode($text);
            return is_string($value) ? ['text', $value] : throw new DomainException('a wrong text');
        }
        $open = $this->take('[\[{]') ?? throw new DomainException('something else');
        if (++$this->depth > 100) {
            throw new DomainException('too deep');
        }
        $items = [];
        $close = $open === '{' ? '\}' : '\]';
        $this->blank();
        if ($this->take($close) === null) {
            do {
                $key = null;
                if ($open === '{') {
                    $this->blank();
                    $key = $this->any();
                    $this->blank();
                    if ($key[0] !== 'text' || $this->take(':') === null) {
                        throw new DomainException('no name');
                    }
                }
                $items[] = [$key[1] ?? null, $this->any()];
                $this->blank();
            } while ($this->take(',') !== null);
            $this->take($close) ?? throw new DomainException('no end');
        }
        $this->depth--;

        return [$open === '{' ? 'object' : 'list', $items];
    }

    /** As what Pep's json.write would make of it, once it is a value of this type. */
    public static function as(array $tree, string|array $type): string
    {
        [$kind, $value] = $tree;
        if (is_string($type) && str_ends_with($type, '?')) {
            return $kind === 'null' ? 'null' : self::as($tree, substr($type, 0, -1));
        }
        $wrong = new DomainException('another type');
        if ($type === 'int') {
            if ($kind !== 'number' || preg_match('/^-?[0-9]+$/', $value) !== 1) {
                throw $wrong;
            }
            $digits = $value === '-0' ? '0' : $value;
            return (string) (int) $digits === $digits ? $digits : throw $wrong;
        }
        if ($type === 'float') {
            return $kind === 'number' && is_finite((float) $value) ? json_encode((float) $value, JSON_PRESERVE_ZERO_FRACTION) : throw $wrong;
        }
        if ($type === 'string' || $type === 'bool') {
            return $kind === ($type === 'bool' ? 'bool' : 'text') ? json_encode($value, JSON_THROW_ON_ERROR) : throw $wrong;
        }
        if ($type === 'Kind') {
            return $kind === 'text' && in_array($value, ['small', 'LARGE', "a \"b\" \u{e9}"], true) ? json_encode($value) : throw $wrong;
        }
        if (is_string($type) && preg_match('/^list<(.+)>$/', $type, $found) === 1) {
            return $kind === 'list' ? '[' . implode(',', array_map(static fn(array $item): string => self::as($item[1], $found[1]), $value)) . ']' : throw $wrong;
        }
        if ($kind !== 'object') {
            throw $wrong;
        }
        $all = [];
        if (is_string($type) && preg_match('/^map<string, (.+)>$/', $type, $found) === 1) {
            foreach ($value as [$name, $item]) {
                // With a letter before it, or PHP would make numbers of some names.
                $all['k' . $name] = json_encode((string) $name) . ':' . self::as($item, $found[1]);
            }
            return '{' . implode(',', $all) . '}';
        }
        $fields = [
            'Inner' => ['a' => ['int', null], 'b' => ['string?', 'null'], 'c' => ['list<Inner>', '[]']],
            'Outer' => ['text' => ['string', null], 'number' => ['int', '5'], 'yes' => ['bool', 'false'], 'inner' => ['Inner?', 'null'], 'many' => ['map<string, Inner>', '{}'], 'kind' => ['Kind', '"small"'], 'lists' => ['list<list<int>>', '[]'], 'maybe' => ['list<string?>', '[]'], 'size' => ['float', '0.5']],
        ][$type];
        foreach ($value as [$name, $item]) {
            if (isset($fields[$name])) {
                $all[$name] = self::as($item, $fields[$name][0]);
            }
        }
        foreach ($fields as $name => [, $default]) {
            $all[$name] ??= $default ?? throw $wrong;
        }

        return '{' . implode(',', array_map(static fn(string $name): string => "\"{$name}\":{$all[$name]}", array_keys($fields))) . '}';
    }
}

/** Makes texts that are likely to hurt, and knows the answer of PHP. */
final class Hostile
{
    private const array PIECES = [
        '', ' ', "\t", "\r", "\n", "\0", "\x0b", "\x0c", "\x7f", "\x01", 'a', 'A', 'z', 'Z', '0', '9', '-', '+', '%', '&', '=', ';', ',', '.', ':', '/', '\\', '"', "'", '{', '}', '[', ']',
        "\u{e9}", "\u{c9}", "\u{1F980}", "\u{feff}", "\u{2028}", "\u{85}", "\u{a0}", '%20', '%C3%A9', '%c3', '%FF', '%00', '%zz', '%', '%2', '%25', '%3D', '%26', '%ED%A0%80', '%F0%9F%A6%80', 'ab', 'aab', "\xff", "\xc3", "\x80",
    ];

    public function text(int $most = 12): string
    {
        $text = '';
        for ($i = mt_rand(0, $most); $i > 0; $i--) {
            $text .= self::PIECES[array_rand(self::PIECES)];
        }

        return mt_rand(0, 60) === 0 ? str_repeat($text, mt_rand(2, 2_000)) : $text;
    }

    /** A part of the text, so that it is found; or any other. */
    private function part(string $text): string
    {
        $letters = str_split($text);
        if ($text === '') {
            return $this->text(2);
        }

        return mt_rand(0, 3) === 0 ? $this->text(2) : implode('', array_slice($letters, mt_rand(0, count($letters) - 1), mt_rand(1, 3)));
    }

    private function number(): string
    {
        return match (mt_rand(0, 7)) {
            0 => (string) PHP_INT_MAX, 1 => (string) PHP_INT_MIN, 2 => '9223372036854775808', 3 => '-9223372036854775809',
            4 => str_repeat('0', mt_rand(1, 30)) . mt_rand(), 5 => ['-', '', '--1', '+1', '1-', '-0', '00', ' 1', '1 ', "1\0", '1e3', '0x1', '1.0'][mt_rand(0, 12)],
            default => (string) (mt_rand(-1, 1) * mt_rand(0, PHP_INT_MAX >> mt_rand(0, 62))),
        };
    }

    /** JSON that is nearly right for the type, or right. */
    private function json(string $type, int $depth = 0): string
    {
        $blank = [' ', "\n", '', '', '', '', ''][mt_rand(0, 6)];
        if (mt_rand(0, 25) === 0) {
            $type = ['int', 'string', 'bool', 'list<int>', 'Inner', 'null', 'number'][mt_rand(0, 6)];
        }
        if (str_ends_with($type, '?')) {
            $type = mt_rand(0, 2) === 0 ? 'null' : substr($type, 0, -1);
        }
        $many = $depth > 3 ? 0 : mt_rand(0, 3);
        $fields = static fn(array $all): array => array_filter($all, static fn(): bool => mt_rand(0, 3) > 0);
        $object = fn(array $all): string => '{' . implode(',', array_map(fn(string $name, string $of): string => "{$blank}\"" . (mt_rand(0, 15) === 0 && ctype_alpha($name[0]) ? '\u00' . bin2hex($name[0]) . substr($name, 1) : $name) . "\"{$blank}:" . $this->json($of, $depth + 1), array_keys($all), $all)) . '}';

        return $blank . match (true) {
            $type === 'int' => $this->number() ?: '7',
            $type === 'float' && mt_rand(0, 2) > 0 => json_encode(mt_rand() / mt_rand(1, 1_000_000) * 10 ** mt_rand(-30, 30)),
            $type === 'number' || $type === 'float' => ['1e999', '-1e400', '1e-400', '123456789012345678901234567890', '4.9e-324', '0.1e1', '1.5', '1e5', '-0.0', '1E+2', '1.', '.5', '01', '-', '1e', 'NaN', '-1.25e-3'][mt_rand(0, 16)],
            $type === 'null' => 'null',
            $type === 'bool' => ['true', 'false', 'True', 'tru', '1'][min(4, mt_rand(0, 12) >> 1) % 5],
            $type === 'Kind' => ['"small"', '"LARGE"', '"a \"b\" \u00e9"', "\"a \\\"b\\\" \u{e9}\"", '"Small"', '""', '"small\u0000"'][mt_rand(0, 6)],
            $type === 'string' => mt_rand(0, 2) > 0
                ? json_encode($this->text(5), JSON_INVALID_UTF8_SUBSTITUTE | (mt_rand(0, 1) ? JSON_UNESCAPED_UNICODE : 0))
                : '"' . ['\ud83e\udd80', '\ud83e', '\udd80', '\ud83ex', '\ud83e\u0041', '\u00e', '\u0000', '\x', '\/\b\f\n\r\t', '\\', "\t", '\u00E9\u00e9', '\ud83e\ud83e\udd80', "\0"][mt_rand(0, 13)] . '"',
            str_starts_with($type, 'list<') => '[' . implode(',', array_map(fn(): string => $this->json(substr($type, 5, -1), $depth + 1), array_fill(0, $many, 0))) . ']',
            str_starts_with($type, 'map<') => $object($many === 0 ? [] : array_combine(['a', '1', "\u{e9}"], array_fill(0, 3, substr($type, 12, -1)))),
            $type === 'Inner' => $object(['a' => 'int'] + $fields(['b' => 'string?', 'x' => 'number', 'c' => $depth > 3 ? 'list<int>' : 'list<Inner>'])),
            default => $object(['text' => 'string'] + $fields(['number' => 'int', 'yes' => 'bool', 'inner' => 'Inner?', 'other' => 'Inner', 'many' => 'map<string, Inner>', 'kind' => 'Kind', 'lists' => 'list<list<int>>', 'maybe' => 'list<string?>', 'size' => 'float'])),
        } . $blank;
    }

    /** @return array{list<string>, mixed} The function with its texts, and what is right; see the end of library(). */
    public function make(int $number): array
    {
        $a = $this->text();
        $b = $this->part($a);
        $c = $this->text(3);
        $what = ['toInt', 'toFloat', 'split', 'replace', 'trim', 'lower', 'upper', 'has', 'values', 'cookie', 'header', 'time.read', 'time', 'sha256', 'sign', 'json', 'json', 'json', 'json', 'json', 'file'][mt_rand(0, 20)];
        switch ($what) {
            case 'toInt':
                $a = mt_rand(0, 1) ? $this->number() : $a;
                $plain = preg_match('/^(-?)0*([0-9]+)$/D', $a, $m) === 1 ? ($m[2] === '0' ? '0' : $m[1] . $m[2]) : null;
                return [[$what, $a, '', ''], $plain !== null && (string) (int) $plain === $plain ? (int) $plain : null];
            case 'toFloat':
                $a = [$this->number(), $this->number() . '.' . mt_rand(), $this->number() . ['e', 'E', 'e+', 'e-'][mt_rand(0, 3)] . mt_rand(0, 400), '.5', '5.', '1e', 'inf', 'nan', '1_0', $a][mt_rand(0, 9)];
                $value = preg_match('/^-?[0-9]+(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?$/D', $a) === 1 ? (float) $a : null;
                return [[$what, $a, '', ''], 'true ' . json_encode($value !== null && is_finite($value) ? $value : -7.5, JSON_PRESERVE_ZERO_FRACTION)];
            case 'split':
                return [[$what, $a, $b, ''], $b === '' ? [$a] : explode($b, $a)];
            case 'replace':
                return [[$what, $a, $b, $c], $b === '' ? $a : str_replace($b, $c, $a)];
            case 'trim':
                return [[$what, $a, '', ''], trim($a, " \t\n\r\x0b\x0c")];
            case 'lower':
                return [[$what, $a, '', ''], strtolower($a)];
            case 'upper':
                return [[$what, $a, '', ''], strtoupper($a)];
            case 'has':
                $b = mt_rand(0, 3) === 0 ? $a : $b;
                return [[$what, $a, $b, ''], [str_contains($a, $b), str_starts_with($a, $b), str_ends_with($a, $b), strcmp($a, $b) < 0, $a === $b]];
            case 'values':
                $right = [];
                foreach (explode('&', $a) as $part) {
                    [$name, $value] = [...explode('=', $part, 2), ''];
                    [$name, $value] = [urldecode($name), urldecode($value)];
                    if ($part !== '') {
                        // As base64 at once: PHP would make a number of a name like `0`.
                        $right[base64_encode($name)] = base64_encode($value);
                    }
                }
                return [[$what, $a, '', ''], $right];
            case 'cookie':
                // Without what the server refuses before anyone sees it.
                $a = (string) preg_replace('/[\x00-\x08\x0a-\x1f\x7f]/', '', $a . '; ' . $b . '=' . $c);
                $b = (string) preg_replace('/[\x00-\x1f\x7f;=]/', '', $b);
                $right = null;
                foreach (explode(';', trim($a, " \t")) as $part) {
                    $part = trim($part, " \t\n\r\x0b\x0c");
                    if (str_starts_with($part, "{$b}=")) {
                        $right = substr($part, strlen($b) + 1);
                        // Decoded, unless there is a `%` that says nothing.
                        $right = preg_match('/%(?![0-9a-fA-F]{2})/', $right) === 1 ? $right : rawurldecode($right);
                        break;
                    }
                }
                return [[$what, $a, $b, ''], $right];
            case 'header':
                // Any text at all, as a test can make a request by hand. No crash is all that is asked.
                return [[$what, $a, $b, ''], new stdClass()];
            case 'time.read':
                $a = $this->moment();
                return [[$what, $a, '', ''], self::seconds($a)];
            case 'time':
                $seconds = mt_rand(0, 3) === 0 ? [0, -1, 86399, 951782400, 4107542400, -62135596800, -62167219200, 253402300799][mt_rand(0, 7)] : mt_rand(-62167219200, 253402300799);
                return [[$what, (string) $seconds, '', ''], [gmdate('Y-m-d H:i:s', $seconds), gmdate('Y-m-d\TH:i:s\Z', $seconds), gmdate('N', $seconds), (string) $seconds]];
            case 'sha256':
                return [[$what, $a, '', ''], hash('sha256', $a)];
            case 'sign':
                $b = str_repeat($b, mt_rand(1, 40));
                return [[$what, $a, $b, ''], hash_hmac('sha256', $a, $b)];
            case 'json':
                $kinds = ['int' => 'int', 'float' => 'float', 'text' => 'string', 'bool' => 'bool', 'map' => 'map<string, list<int>>', 'outer' => 'Outer', 'kind' => 'Kind', 'missing' => 'list<bool?>'];
                $kind = mt_rand(0, 1) ? 'outer' : array_rand($kinds);
                $a = mt_rand(0, 40) === 0 ? str_repeat('[', $n = mt_rand(98, 102)) . str_repeat(']', $n) : $this->json($kinds[$kind]);
                if (mt_rand(0, 60) === 0) {
                    // In a field that is not there, where nobody looks at the type.
                    $a = '{"a":[],"z":' . $a . '}';
                }
                if (mt_rand(0, 2) === 0 && $a !== '') {
                    $letters = str_split($a);
                    $at = mt_rand(0, count($letters) - 1);
                    array_splice($letters, $at, mt_rand(0, 3), [['', '', '"', '\\', ',', ':', '{', '}', '[', ']', "\0", 'null', '1', "\u{e9}", ' '][mt_rand(0, 14)]]);
                    $a = implode('', $letters);
                }
                try {
                    $right = json_decode(StrictJson::as((new StrictJson($a))->tree(), $kinds[$kind]), true, 512, JSON_THROW_ON_ERROR);
                } catch (DomainException) {
                    $right = null;
                    $isWrong = true;
                }
                return [[$what, $a, $kind, ''], ['json', $right, isset($isWrong)]];
        }
        // Files. What a path is not allowed to be, and what it can.
        $path = ['', '.', '..', '/', '//', './/x', 'x/', 'x/y', 'x', 'y', "x\0", "\0", str_repeat('n', 255), str_repeat('n', 256), str_repeat('d/', 2_100), '/dev/null', '/proc/self/nothing', '/root/x', "new\nline", ' ', "\u{1F980}", 'bytes', 'locked', 'dir', 'dir/', 'loop', 'dangling', 'dir/../x', '-rf', '~', '*'][mt_rand(0, 30)];
        $does = ['exists', 'read', 'list', 'append', 'write', 'delete'][mt_rand(0, 5)];

        return [['file', $path, $does, ''], ['file', $does, $path]];
    }

    private function moment(): string
    {
        if (mt_rand(0, 9) === 0) {
            return $this->text();
        }
        $two = static fn(int $most): string => sprintf('%02d', mt_rand(0, 12) === 0 ? mt_rand(0, 99) : mt_rand(0, $most));
        $text = sprintf('%04d', mt_rand(0, 3) ? mt_rand(1900, 2100) : mt_rand(0, 9999)) . '-' . $two(12) . '-' . $two(31);
        if (mt_rand(0, 4) > 0) {
            $text .= ['T', ' ', 't', '_'][min(3, mt_rand(0, 8) >> 1) % 4] . $two(23) . ':' . $two(59) . (mt_rand(0, 3) ? ':' . $two(59) . ['', '', '.5', '.123456', '.', ',5'][mt_rand(0, 5)] : '');
            $text .= ['', 'Z', 'z', '+07:00', '-' . $two(23) . ':' . $two(59), '+0700', '+07', ' UTC'][mt_rand(0, 7)];
        }

        return mt_rand(0, 6) === 0 ? substr_replace($text, ['', 'x', '-', '1', "\0", "\u{e9}"][mt_rand(0, 5)], mt_rand(0, strlen($text)), mt_rand(0, 2)) : $text;
    }

    private static function seconds(string $text): ?int
    {
        if (preg_match('/^(\d{4})-(\d\d)-(\d\d)(?:[ T](\d\d):(\d\d)(?::(\d\d)(?:\.\d+)?)?(Z|([+-])(\d\d):(\d\d))?)?$/D', $text, $m) !== 1) {
            return null;
        }
        $m += array_fill(0, 11, '');
        [, $year, $month, $day, $hour, $minute, $second, , , $hours, $minutes] = array_map(intval(...), $m);
        if ($month < 1 || $month > 12 || $day < 1 || $day > 31 || $hour > 23 || $minute > 59 || $second > 59 || $hours > 23 || $minutes > 59) {
            return null;
        }
        // checkdate and gmmktime have ideas of their own about years below 100.
        $date = new DateTimeImmutable('2000-01-01 00:00:00 UTC')->setDate($year, $month, $day)->setTime($hour, $minute, $second);
        if ((int) $date->format('j') !== $day) {
            return null;
        }

        return $date->getTimestamp() - ($m[8] === '-' ? -1 : 1) * ($hours * 3600 + $minutes * 60);
    }
}

/** What Linux says to PHP, in the words of Pep. */
function filed(string $does, string $path): mixed
{
    if (str_contains($path, "\0")) {
        return $does === 'exists' ? false : 'there is no such file';
    }
    clearstatcache();
    error_clear_last();
    $result = match ($does) {
        'exists' => $path !== '' && file_exists($path),
        'read' => is_dir($path) ? 'it is a directory' : @file_get_contents($path === '' ? '/nothing/at/all' : $path),
        'list' => ($names = @scandir($path === '' ? '/nothing/at/all' : $path)) === false ? false : array_values(array_diff($names, ['.', '..'])),
        'append' => @file_put_contents($path === '' ? '/nothing/at/all' : $path, 'more', FILE_APPEND) !== false,
        'write' => @file_put_contents($path === '' ? '/nothing/at/all' : $path, 'all') !== false,
        'delete' => @unlink($path),
    };
    return $does === 'exists' || $result !== false ? $result : null;
}

/** Every text as base64, as broken.pep writes it. */
function based(mixed $value): mixed
{
    if (!is_array($value)) {
        return is_string($value) ? base64_encode($value) : $value;
    }
    $all = [];
    foreach ($value as $name => $item) {
        $all[array_is_list($value) ? $name : base64_encode((string) $name)] = based($item);
    }

    return $all;
}

function library(int $seed, int $count, string $directory): int
{
    $source = str_replace(['"RECORD"', '"FIELD"'], ["\"\x1e\"", "\"\x1f\""], (string) file_get_contents(__DIR__ . '/broken.pep'));
    $compiler = new Compiler($source, 'broken.pep');
    $failed = 0;
    $asked = 0;
    // A thousand at once, and in turns as users get it and in the strictest mode of memory.
    for ($round = 0; $round * 1_000 < $count; $round++) {
        mt_srand($seed * 1_000_003 + $round);
        $hostile = new Hostile();
        $program = $compiler->with($round % 2 === 0 ? 2 : 0, false)->compile();
        if (is_array($program)) {
            exit("broken.pep:{$program[0]->position->line}: {$program[0]->getMessage()}\n");
        }
        $place = "{$directory}/library";
        @unlink($place);
        file_put_contents($place, $program);
        chmod($place, 0o700);
        $questions = $right = [];
        for ($i = 0; $i < 1_000; $i++) {
            [$question, $answer] = $hostile->make($i);
            $questions[] = $question;
            $right[] = $answer;
        }
        $asked += count($questions);
        // Two places that are the same at the start, one for Pep and one for PHP.
        $places = ["{$directory}/pep", "{$directory}/php"];
        foreach ($places as $one) {
            mkdir($one);
            mkdir("{$one}/dir");
            file_put_contents("{$one}/dir/b", 'b');
            file_put_contents("{$one}/dir/a", 'a');
            file_put_contents("{$one}/bytes", "a\xff");
            file_put_contents("{$one}/locked", 'no');
            chmod("{$one}/locked", 0);
            symlink('loop', "{$one}/loop");
            symlink('nowhere', "{$one}/dangling");
        }
        chdir($places[0]);
        [$output, $errors, $status] = attempt($place, $directory, implode("\x1e", array_map(static fn(array $question): string => implode("\x1f", $question), $questions)), $places[0], 60, 500_000_000);
        $lines = explode("\n", $output);
        array_pop($lines);
        if ($status !== 0 || count($lines) !== count($questions) || ($errors !== '' && preg_match('/^0 \d+\n$/', $errors) !== 1)) {
            $failed++;
            $last = $questions[min(count($lines), count($questions) - 1)];
            echo "FAILED library, round {$round}: ended with ", var_export($status, true), ' after ', count($lines), ' answers and says ', var_export(substr($errors, 0, 300), true), "\n  the next question was ", substr(var_export($last, true), 0, 600), "\n";
        }
        chdir($places[1]);
        foreach ($lines as $i => $line) {
            $got = json_decode($line, true);
            $answer = $right[$i];
            $isRight = json_last_error() === JSON_ERROR_NONE;
            if ($answer instanceof stdClass) {
                // Only an answer.
            } elseif (($answer[0] ?? null) === 'json' && $questions[$i][0] === 'json') {
                $isRight = $isRight && ($answer[2] ? is_array($got) && array_keys($got) === ['field', 'problem'] && $got['problem'] !== '' : $got === $answer[1]);
            } elseif ($questions[$i][0] === 'file') {
                $answer = filed($answer[1], $answer[2]);
                // Where PHP says only that it did not work, Pep has to say why.
                $isRight = is_array($got) && isset($got['problem']) ? $answer === null || $answer === $got['problem'] : $got === based($answer);
            } else {
                $isText = in_array($questions[$i][0], ['split', 'replace', 'trim', 'lower', 'upper', 'cookie', 'header'], true);
                $isRight = $isRight && $got === ($isText ? based($answer) : $answer);
            }
            if (!$isRight) {
                $failed++;
                echo "FAILED library, round {$round}, question {$i}: ", substr(var_export($questions[$i], true), 0, 700), "\n  expected ", substr(var_export($answer, true), 0, 500), "\n  got      ", substr($line, 0, 500), "\n";
            }
        }
        chdir('/');
        foreach ($places as $one) {
            exec('rm -rf ' . escapeshellarg($one));
        }
        if ($failed > 20) {
            break;
        }
    }
    echo "{$asked} hostile texts for the library\n";

    return $failed;
}
