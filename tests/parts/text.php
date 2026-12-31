<?php

declare(strict_types=1);

// What a string can do, against PHP: with any bytes, places outside of it, and in every mode of memory.

use Pep\Compiler;

require __DIR__ . '/../support.php';

/** One character of UTF-8, or one byte that is no part of one. */
const CHARACTER = '/[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}|[\x80-\xFF]/s';

/** @return list<string> */
function characters(string $text): array
{
    preg_match_all(CHARACTER, $text, $found);

    return $found[0];
}

function padded(string $text, int $width, string $with, bool $isLeft): string
{
    $missing = $width - count(characters($text));
    $fill = '';
    for ($i = 0; $i < $missing; $i++) {
        $fill .= characters($with)[$i % count(characters($with))];
    }

    return $isLeft ? $fill . $text : $text . $fill;
}

/** @return list<string> */
function linesOf(string $text): array
{
    $lines = preg_split('/\r?\n/', $text) ?: [];
    if (end($lines) === '') {
        array_pop($lines);
    }

    return $lines;
}

/** Any bytes, but with what could go wrong more often than by chance. */
function randomBytes(): string
{
    $pieces = ['a', 'b', 'ab', 'aa', ' ', "\n", "\r\n", "\r", "\t", "\0", 'é', 'ế', "\u{1F980}", '<', '>', '&', '"', "'", '%', '%4', '%41', '+', '=', '/', '~', 'QUJD', "\xFF", "\x80", "\xC3", "\xE1\xBA", "\xF0\x9F", "\xED\xA0\x80", "\xC0\x80", "\xF4\x90\x80\x80", '0', '9f', 'Zz'];
    $text = '';
    for ($i = [0, 1, 2, 5, 12, 40][mt_rand(0, 5)]; $i > 0; $i--) {
        $text .= mt_rand(0, 9) === 0 ? random($pieces) . chr(mt_rand(0, 255)) : random($pieces);
    }

    return $text;
}

/** @param list<mixed> $from */
function random(array $from): mixed
{
    return $from[mt_rand(0, count($from) - 1)];
}

$source = <<<'PEP'
    fn at(place: int?): string { "{place ?? -1}" }
    fn all(texts: list<string>): string { let mut out = "{texts.len}:"
        for text in texts { out += text.hex() + "," }
        out }
    fn go(a: string, b: string, from: int, to: int) {
        let s = a.fromHex() ?? "?"
        let p = b.fromHex() ?? "?"
        print("{s.slice(from).hex()} {s.slice(from, to).hex()} {at(s.indexOf(p))} {at(s.lastIndexOf(p))} {s.charLen} {s.isUtf8()} {s.reversed().hex()}")
        print("{all(s.chars())} {all(s.lines())} {s.trimLeft().hex()} {s.trimRight().hex()} {s.repeat(to.abs() % 4).hex()}")
        print("{s.padLeft(from, p + ".").hex()} {s.padRight(from, p + ".").hex()} {s.bytes().fromBytes() == s} {s.bytes().sum()}")
        print("{s.base64()} {(s.fromBase64() ?? "none").hex()} {(s.fromHex() ?? "none").hex()} {s.base64().fromBase64() == s} {s.hex().fromHex() == s}")
        print("{s.urlEncode()} {(s.urlDecode() ?? "none").hex()} {s.urlEncode().urlDecode() == s} {s.escapeHtml().hex()}")
    }

    PEP;
$source = str_replace('to.abs() % 4', '(if to < 0 { -(to / 2) } else { to / 2 }) % 4', $source);
$expected = '';
$bool = static fn(bool $is): string => $is ? 'true' : 'false';
$all = static fn(array $texts): string => count($texts) . ':' . implode('', array_map(static fn(string $text): string => bin2hex($text) . ',', $texts));
for ($i = 0; $i < 400; $i++) {
    [$s, $p] = [randomBytes(), mt_rand(0, 2) > 0 ? random(['', 'a', 'ab', "\xFF", 'é', "\n"]) : randomBytes()];
    if ($s !== '' && mt_rand(0, 2) === 0) {
        $p = substr($s, mt_rand(0, strlen($s) - 1), mt_rand(1, 3));
    }
    // Text that means something to those that read it.
    $s = match (mt_rand(0, 7)) {
        0 => base64_encode($s),
        1 => rtrim(base64_encode($s), '='),
        2 => bin2hex($s),
        3 => rawurlencode($s),
        default => $s,
    };
    [$from, $to] = [random([0, 1, 2, 5, -1, -2, -7, 40, PHP_INT_MIN, mt_rand(-50, 50)]), random([0, 1, 3, -1, -3, 60, PHP_INT_MAX, PHP_INT_MIN, mt_rand(-50, 50)])];
    // Not as wide as the largest int, which is a mistake of its own.
    $source .= 'go("' . bin2hex($s) . '", "' . bin2hex($p) . "\", {$from}, {$to})\n";
    $length = strlen($s);
    $place = static fn(int $at): int => (int) max(0, min($length, $at < 0 ? $at + $length : $at));
    $part = static fn(int $a, int $b): string => $b > $a ? substr($s, $a, $b - $a) : '';
    $expected .= bin2hex($part($place($from), $length)) . ' ' . bin2hex($part($place($from), $place($to))) . ' ' . json_encode(strpos($s, $p)) . ' ' . json_encode(strrpos($s, $p))
        . ' ' . count(characters($s)) . ' ' . $bool(mb_check_encoding($s, 'UTF-8')) . ' ' . bin2hex(implode('', array_reverse(characters($s)))) . "\n"
        . $all(characters($s)) . ' ' . $all(linesOf($s)) . ' ' . bin2hex(ltrim($s, " \t\n\v\f\r")) . ' ' . bin2hex(rtrim($s, " \t\n\v\f\r")) . ' ' . bin2hex(str_repeat($s, (int) abs(intdiv($to, 2) % 4))) . "\n"
        . bin2hex(padded($s, $from, $p . '.', true)) . ' ' . bin2hex(padded($s, $from, $p . '.', false)) . ' true ' . array_sum(unpack('C*', $s) ?: []) . "\n"
        . base64_encode($s) . ' ' . bin2hex(($d = base64_decode($s, true)) === false ? 'none' : $d) . ' ' . bin2hex(($d = @hex2bin($s)) === false ? 'none' : $d) . " true true\n"
        . rawurlencode($s) . ' ' . bin2hex(preg_match('/%(?![0-9A-Fa-f]{2})/', $s) === 1 ? 'none' : rawurldecode($s)) . ' true ' . bin2hex(strtr($s, ['&' => '&amp;', '"' => '&quot;', "'" => '&#039;', '<' => '&lt;', '>' => '&gt;'])) . "\n";
    if (mb_check_encoding($s, 'UTF-8') && mb_check_encoding($p, 'UTF-8')) {
        // That the twins above are what PHP means as well.
        same('twins', [mb_str_split($s), mb_strlen($s), htmlspecialchars($s, ENT_QUOTES), mb_str_pad($s, max(0, $from), $p . '.', STR_PAD_LEFT, 'UTF-8')], [characters($s), count(characters($s)), strtr($s, ['&' => '&amp;', '"' => '&quot;', "'" => '&#039;', '<' => '&lt;', '>' => '&gt;']), padded($s, $from, $p . '.', true)]);
    }
}
$expected = str_replace(' false false ', ' -1 -1 ', $expected);
modes('any bytes', $source, $expected);

// Every byte alone, and every pair of the first two of a character.
$source = "let mut kept: list<string> = []\nfor i in 0..256 {\nlet s = [i].fromBytes()\nkept.push(s)\nprint(\"{s.hex()} {s.isUtf8()} {s.charLen} {s.byteAt(0)} {s.urlEncode()} {s.base64()}\")\n"
    . "let mut line = \"\"\nfor j in 0..256 { let t = [i, j, 128, 191].fromBytes()\nline += \"{t.charLen}{if t.isUtf8() { \"+\" } else { \"-\" }}\" }\nprint(line) }\nprint(kept.join(\"\").hex())";
$expected = '';
for ($i = 0; $i < 256; $i++) {
    $s = chr($i);
    $expected .= bin2hex($s) . ' ' . $bool(mb_check_encoding($s, 'UTF-8')) . " 1 {$i} " . rawurlencode($s) . ' ' . base64_encode($s) . "\n";
    for ($j = 0; $j < 256; $j++) {
        $t = $s . chr($j) . "\x80\xBF";
        $expected .= count(characters($t)) . (mb_check_encoding($t, 'UTF-8') ? '+' : '-');
    }
    $expected .= "\n";
}
same('every byte', [$expected . bin2hex(implode('', array_map(chr(...), range(0, 255)))) . "\n", '', 0], program($source));

// A part is a value of its own, whatever happens to where it came from.
modes('parts stay', <<<'PEP'
    let mut s = "one two " + "three"
    let first = s.slice(0, 3)
    let letters = s.chars()
    let same = s.replace("", "x")
    let lines = "{s}\n{s}".lines()
    s += " and much more, so that it needs another place, and then another one after that"
    s = "gone"
    for i in 0..3 { s += s }
    print(first + letters.slice(-2).join("") + "|" + same + "|" + lines.join(";"))
    fn half(s: string): string { s.slice(0, s.len / 2) }
    let mut t = "abcdefgh" + "ijklmnop"
    while t.len > 1 { t = half(t) }
    print(t)
    let words = "b a".split(" ")
    print(words[1].padLeft(3, words[0]) + words[0].repeat(3) + words[0].trimLeft())
    PEP, "oneee|one two three|one two three;one two three\na\nbbabbbb\n");
modes('large texts', <<<'PEP'
    let s = "0123456789abcde\n".repeat(200000)
    print("{s.len} {s.charLen} {s.lines().len} {s.lastIndexOf("0") ?? -1} {s.indexOf("x") ?? -1} {(s.base64().fromBase64() ?? "") == s} {(s.hex().fromHex() ?? "") == s} {s.reversed().reversed() == s}")
    print("{("").repeat(9000000000000000000).len} {("é").repeat(100000).charLen} {("é").repeat(100000).slice(1).charLen}")
    PEP, "3200000 3200000 200000 3199984 -1 true true true\n0 100000 100000\n");

// Bytes as they are, in and out of files, and where they are no text for JSON.
$bytes = implode('', array_map(chr(...), range(0, 255)));
file_put_contents("{$directory}/bytes", $bytes);
mkdir("{$directory}/full");
file_put_contents("{$directory}/full/a", '');
modes('files of bytes', str_replace('DIR', $directory, <<<'PEP'
    let all = file.read("DIR/bytes")?
    print("{all.len} {all.byteAt(200)} {all.isUtf8()} {all.slice(0, 128).isUtf8()}")
    file.write("DIR/copy", all + all.reversed())?
    file.append("DIR/copy", [0, 255].fromBytes())?
    print(json.write([all.slice(0, 3), all.base64().slice(0, 4)]))
    let folder = "DIR/new-" + crypto.token() + [255].fromBytes()
    file.makeFolder(folder + "/a//b/")?
    file.makeFolder(folder + "/a/b")?
    file.write(folder + "/a/x", "1")?
    file.rename(folder + "/a/x", folder + "/a/b/y")?
    print(file.list(folder + "/a")?.join(",") + " " + file.read(folder + "/a/b/y")?)
    file.rename(folder + "/a", folder + "/c")?
    print(file.exists(folder + "/c/b/y"))
    fn say(path: string, problem: string) { print((if path.contains("new-") { path.slice(path.lastIndexOf("/") ?? 0) } else { path.replace("DIR", "") }) + ": " + problem) }
    file.makeFolder("DIR/bytes") catch { file.Problem { path, problem } -> say(path, problem) }
    file.makeFolder("DIR/bytes/a/b") catch { file.Problem { path, problem } -> say(path, problem) }
    file.makeFolder("") catch { file.Problem { path, problem } -> print(problem) }
    file.rename("DIR/none", "DIR/other") catch { file.Problem { path, problem } -> say(path, problem) }
    file.rename("DIR/bytes", "DIR/none/other") catch { file.Problem { path, problem } -> say(path, problem) }
    file.rename("DIR/copy", folder) catch { file.Problem { path, problem } -> say(path, problem) }
    file.rename(folder + "/c", "DIR/full") catch { file.Problem { path, problem } -> say(path, problem) }
    file.rename("a" + [0].fromBytes(), "b") catch { file.Problem { path, problem } -> print(problem) }
    file.makeFolder("/proc/none/a") catch { file.Problem { path, problem } -> print(path) }
    file.delete(folder + "/c/b/y")?
    PEP), <<<'TEXT'
    256 200 false true
    ["\u0000\u0001\u0002","AAEC"]
    b 1
    true
    /bytes: something with this name is there already
    /bytes/a/b: something in the path is not a directory
    there is no such file
    /none: there is no such file
    /none/other: there is no such file
    /copy: it is a directory
    /c: the folder is not empty
    there is no such file
    /proc/none/a

    TEXT);

same('the copy', $bytes . strrev($bytes) . "\0\xFF", file_get_contents("{$directory}/copy"));
exec('rm -rf ' . escapeshellarg($directory) . '/new-*');

// Numbers as bytes, the highest first, and what `xor` makes.
[$source, $expected] = ['', ''];
for ($i = 0; $i < 200; $i++) {
    $width = mt_rand(1, 8);
    $number = $width === 8 ? random([PHP_INT_MIN, PHP_INT_MAX, -1, random_int(PHP_INT_MIN, PHP_INT_MAX)]) : random([0, (1 << $width * 8) - 1, mt_rand(0, (1 << $width * 8) - 1)]);
    $written = substr(pack('J', $number), 8 - $width);
    [$before, $a] = [randomBytes(), randomBytes()];
    $b = $a === '' ? '' : random_bytes(strlen($a));
    $source .= 'go(' . ($number === PHP_INT_MIN ? 'int.min' : $number) . ", {$width}, \"" . bin2hex($before) . '", "' . bin2hex($a) . '", "' . bin2hex($b) . "\")\n";
    $expected .= bin2hex($written) . " {$number} " . bin2hex($a ^ $b) . "\n";
}
modes('numbers as bytes, and xor', <<<'PEP'
    fn go(number: int, width: int, before: string, a: string, b: string) {
        let bytes = (before.fromHex() ?? "") + number.bigEndian(width) + "behind"
        print("{number.bigEndian(width).hex()} {bytes.bigEndianAt(before.len / 2, width)} {(a.fromHex() ?? "").xor(b.fromHex() ?? "").hex()}")
    }

    PEP . $source, $expected);

// Mistakes while running.
foreach ([
    'print("abc".byteAt(3))' => '1:13  There is no place 3 in this string, whose `len` is 3.',
    'print("abc".byteAt(-1))' => '1:13  There is no place -1 in this string, whose `len` is 3.',
    'print("".byteAt(0))' => '1:10  There is no place 0 in this string, whose `len` is 0.',
    'print("a".repeat(-1))' => '1:11  A string cannot be repeated -1 times.',
    'print("ab".repeat(9000000000000000000).len)' => null,
    'print("ab".repeat(40000000000).len)' => null,
    'print("a".padLeft(9000000000000000000, "bc").len)' => null,
    'print("a".padLeft(5, ""))' => '1:11  There has to be something to fill up with, such as " ".',
    'print("a".padRight(0, ""))' => '1:11  There has to be something to fill up with, such as " ".',
    'print("abc".bigEndianAt(2, 2))' => '1:13  There is no number of 2 bytes at place 2 in this string, whose `len` is 3.',
    'print("abc".bigEndianAt(-1, 1))' => '1:13  There is no number of 1 byte at place -1 in this string, whose `len` is 3.',
    'print("abc".bigEndianAt(int.max, 1))' => '1:13  There is no number of 1 byte at place 9223372036854775807 in this string, whose `len` is 3.',
    'print("abc".bigEndianAt(0, 0))' => '1:13  A number can have 1 to 8 bytes, and not 0.',
    'print(1.bigEndian(9))' => '1:9  A number can have 1 to 8 bytes, and not 9.',
    'print(65536.bigEndian(2))' => '1:13  65536 does not fit into 2 bytes.',
    'print((-1).bigEndian(1))' => '1:12  -1 does not fit into 1 byte.',
    'print("a".xor("bc"))' => '1:11  `xor` needs two strings of the same length, and these have 1 and 2 bytes.',
    'print([1, 256].fromBytes())' => '1:16  256 is not a byte. Those go from 0 to 255.',
    'print([1, -1].fromBytes())' => '1:15  -1 is not a byte. Those go from 0 to 255.',
    "struct T { m: map<string, int> }\nprint(json.write([T { m: [[255].fromBytes(): 1] }]))" => '2:7  JSON is UTF-8 text, and this string has other bytes in it. Write it as `.base64()`.',
    "let mut s: string? = [255].fromBytes()\nprint(json.write([\"a\"]))\nprint(json.write(s))" => '3:7  JSON is UTF-8 text, and this string has other bytes in it. Write it as `.base64()`.',
] as $source => $expected) {
    [$output, $errors, $status] = program($source);
    same($source, ['test.pep' . ($expected === null ? '  There is not enough memory.' : ":{$expected}") . "\n", 1], [$errors, $status]);
}

// What is refused, also what other languages call these.
$refused = [
    'let a = s.slice()' => '1:11 `slice` takes 1 or 2 values, and got 0.',
    'let a = s.slice(1, 2, 3)' => '1:11 `slice` takes 1 or 2 values, and got 3.',
    'let a = s.slice("a")' => '1:17 `slice` needs an `int`, and this is a `string`.',
    'let a = s.charLen()' => '1:11 `charLen` is not called. Write: charLen',
    'let a = s.padLeft(3)' => '1:11 `padLeft` takes 2 values, and got 1. Write: s.padLeft(3, " ")',
    'let a = s.xor(1)' => '1:15 `xor` needs a `string`, and this is an `int`. Write: "1"',
    'let a = s.bigEndianAt(1)' => '1:11 `bigEndianAt` takes 2 values, and got 1.',
    'let a = s.getUint16(4)' => '1:11 A `string` has no `getUint16(...)`. Write: s.bigEndianAt(4, 2)',
    'let a = s.fromBytes()' => '1:11 A `string` has no `fromBytes(...)`.',
    'let a = ["a"].fromBytes()' => '1:15 A `list<string>` has no `fromBytes(...)`.',
    'let a = s.trim' => '1:11 `trim` is called with `( )`. As a value, write a function that calls it: `fn(x) { x.trim() }`. Write: trim()',
    'let a = s.length' => '1:11 A `string` has no `length`. Write: len',
    'let a = s.length()' => '1:11 A `string` has no `length(...)`. Write: s.len',
    's.len = 3' => '1:3 `len` cannot change by itself. It says what is there.',
    's.charLen += 1' => '1:3 `charLen` cannot change by itself. It says what is there.',
    'let a = s[0]' => '1:10 Only a list has items and a map has keys, and this is a `string`. Write: s.slice(0, 1)',
    'let a = s[i]' => '1:10 Only a list has items and a map has keys, and this is a `string`. Write: s.slice(i, i + 1)',
    'let a = s[-1]' => '1:10 Only a list has items and a map has keys, and this is a `string`. Write: s.slice(-1)',
    'let a = s[-2]' => '1:10 Only a list has items and a map has keys, and this is a `string`. Write: s.slice(-2, -1)',
    'let a = s.charAt(i)' => '1:11 A `string` has no `charAt(...)`. Write: s.slice(i, i + 1)',
    'let a = s.substring(1)' => '1:11 A `string` has no `substring(...)`. Write: s.slice(1)',
    'let a = s.substring(1, 2)' => '1:11 A `string` has no `substring(...)`. Write: s.slice(1, 2)',
    'let a = s.substr(1, 2)' => '1:11 A `string` has no `substr(...)`. Write: s.slice(1, 3)',
    'let a = (s + "b").includes("a")' => '1:19 A `string` has no `includes(...)`. Write: (...).contains("a")',
    'let a = s.toUpperCase()' => '1:11 A `string` has no `toUpperCase(...)`. Write: s.upper()',
    'let a = s.isEmpty()' => '1:11 A `string` has no `isEmpty(...)`. Write: s.len == 0',
    'let a = s.map(u => u)' => '1:17 A function without a name is written with `fn` and `{ }`. Write: fn(x) { x + 1 }',
    'let a = strlen(s)' => '1:9 There is no function `strlen`. Write: s.len',
    'let a = mb_strlen(s)' => '1:9 There is no function `mb_strlen`. Write: s.charLen',
    'let a = strlen(s + "a")' => '1:9 There is no function `strlen`. Write: (...).len',
    'let a = strlen()' => '1:9 There is no function `strlen`. Write: (...).len',
    'let a = substr(s, 1)' => '1:9 There is no function `substr`. Write: s.slice(1)',
    'let a = substr(s, 1, 4)' => '1:9 There is no function `substr`. Write: s.slice(1, 5)',
    'let a = substr(s, 0, i)' => '1:9 There is no function `substr`. Write: s.slice(0, i)',
    'let a = substr(s, i, i)' => '1:9 There is no function `substr`. Write: s.slice(i, i + i)',
    'let a = substr(s, 1, -1)' => '1:9 There is no function `substr`. Write: s.slice(1, -1)',
    'let a = substr(s, -3, 2)' => '1:9 There is no function `substr`. Write: s.slice(-3, -1)',
    'let a = substr(s, -3, 3)' => '1:9 There is no function `substr`. Write: s.slice(-3)',
    'let a = str_contains(s, "a")' => '1:9 There is no function `str_contains`. Write: s.contains("a")',
    'let a = strpos(s, "\n")' => '1:9 There is no function `strpos`. Write: s.indexOf("\n")',
    'let a = str_replace("a", "b", s)' => '1:9 There is no function `str_replace`. Write: s.replace("a", "b")',
    'let a = explode(",", s)' => '1:9 There is no function `explode`. Write: s.split(",")',
    'let a = implode(",", ["a"])' => '1:9 There is no function `implode`. Write: (...).join(",")',
    'let a = htmlspecialchars(s)' => '1:9 There is no function `htmlspecialchars`. Write: s.escapeHtml()',
    'let a = base64_encode(s)' => '1:9 There is no function `base64_encode`. Write: s.base64()',
    'let a = file_get_contents(s)' => '1:9 There is no function `file_get_contents`. Write: file.read(s)?',
    'let a = nothing(s)' => '1:9 There is no function `nothing`.',
];
foreach ($refused as $source => $expected) {
    $problems = (new Compiler("let mut s = \"abc\"\nlet i = 1\n{$source}", 'test.pep'))->check();
    same("refuse {$source}", $expected, implode(' + ', array_map(static fn(Pep\Problem $p): string => $p->position->line - 2 . ":{$p->position->column} {$p->getMessage()}" . ($p->write === null ? '' : " Write: {$p->write}"), $problems)));
}
