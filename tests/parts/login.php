<?php

declare(strict_types=1);

// Time and crypto, against PHP.

use Pep\Compiler;

require __DIR__ . '/../support.php';

$write = static fn(string $text): string => '"' . strtr($text, ['\\' => '\\\\', '"' => '\\"', '{' => '\\{', "\n" => '\\n']) . '"';

// Dates: at the edges, and anywhere from year 0 to 9999.
$source = "struct Out { a: string, b: string, c: time.Date, d: bool, e: bool, f: bool }\n"
    . "fn show(s: int) { let d = time.date(s)\n print(json.write(Out { a: time.text(s), b: time.iso(s), c: d, d: time.from(d) == s, e: time.read(time.text(s)) != none && (time.read(time.text(s)) ?? 0) == s, f: (time.read(time.iso(s)) ?? 0) == s })) }\n";
$expected = '';
$moments = [0, -1, 1, 86399, 86400, -86400, -86401, -62167219200, 253402300799, 951782400, 951868799, 4107542399, 4107542400, 1709164800, 1709251199];
for ($i = 0; $i < 400; $i++) {
    $moments[] = mt_rand(-62_167_219, 253_402_300) * 1000 + mt_rand(0, 999);
}
foreach ($moments as $moment) {
    $date = new DateTimeImmutable("@{$moment}");
    $numbers = array_map(intval(...), explode(' ', $date->format('Y n j G i s N')));
    $expected .= json_encode([
        'a' => $date->format('Y-m-d H:i:s'), 'b' => $date->format('Y-m-d\TH:i:s\Z'),
        'c' => array_combine(['year', 'month', 'day', 'hour', 'minute', 'second', 'weekday'], $numbers), 'd' => true, 'e' => true, 'f' => true,
    ]) . "\n";
    $source .= "show({$moment})\n";
}
same('dates', [$expected, '', 0], program($source));
$source = $expected = '';
foreach ([
    '2026-12-25' => '2026-12-25', '2024-02-29' => '2024-02-29', '2026-02-29' => null, '2026-13-01' => null, '2026-00-01' => null, '2026-01-00' => null,
    '2026-04-31' => null, '2026-01-99' => null, '2026-1-1' => null, '' => null, 'tomorrow' => null, '2026-12-25 05:06' => '2026-12-25 05:06', '2026-12-25 05:06:' => null,
    '2026-12-25 05:06:07.' => null, '2026-12-25 05:06:07.123456' => '2026-12-25 05:06:07', '2026-12-25T05:06:07.5Z' => '2026-12-25 05:06:07',
    '2026-12-25T05:06:07+07:00' => '2026-12-24 22:06:07', '2026-12-25T05:06:07-02:30' => '2026-12-25 07:36:07', '2026-12-25T05:06Z' => '2026-12-25 05:06',
    '2026-12-25 24:00:00' => null, '2026-12-25 05:60:00' => null, '2026-12-25 05:06:60' => null, '2026-12-25x05:06:07' => null, '2026-12-25T05:06:07Zz' => null,
    '2026-12-25T05:06:07+0700' => null, '2026-12-25T05:06:07+07:0' => null, '2026-12-25 05:06:07 ' => null, '2026-12-25 5:06:07' => null, '2026-12-2é' => null,
] as $text => $moment) {
    $source .= "print(time.read({$write((string) $text)}) ?? 7)\n";
    $expected .= ($moment === null ? 7 : strtotime("{$moment} UTC")) . "\n";
}
same('reading dates', [$expected, '', 0], program($source));
same('what is too much goes on', ["2026-02-28\n2027-01-31\n2025-12-01\n2026-03-01\n", '', 0], program(<<<'PEP'
    fn day(date: time.Date): string { time.text(time.from(date)).split(" ")[0] }
    print(day(time.Date { year: 2026, month: 3, day: 0 }))
    print(day(time.Date { year: 2026, month: 13, day: 31 }))
    print(day(time.Date { year: 2026, month: 0 }))
    print(day(time.Date { year: 2026, month: 2, day: 28, hour: 24 }))
    PEP));
$before = time();
same('microseconds', ["true\n", '', 0], program("let a = time.microseconds()\nlet b = time.milliseconds()\nlet c = time.microseconds()\nprint(a <= c && a / 1000 <= b && b <= c / 1000 && c - a < 1_000_000)"));
[$output] = program("let a = time.milliseconds()\nprint(time.now())\nprint(time.milliseconds() - a < 1000 && time.milliseconds() >= a)");
[$now, $isShort] = explode("\n", $output);
same('now', [true, 'true'], [$before <= (int) $now && (int) $now <= time(), $isShort]);

// Never too short, and in a script not in the way of a signal. A server is in tests/http.php.
same('sleeping', ["true\ntrue\ntrue\n", '', 0], program(<<<'PEP'
    fn over(seconds: float): int {
        let start = time.microseconds()
        time.sleep(seconds)
        time.microseconds() - start - (seconds * 1000000).toInt()
    }
    let short = over(0.05)
    let long = over(1)
    print(short >= 0 && short < 500_000)
    print(long >= 0 && long < 500_000)
    print(over(0) < 100_000)
    PEP));
foreach (['-1' => '-1.0', '86401' => '86401.0', '-0.001' => '-0.001', '(0 - 1.0).sqrt()' => 'nan', '1.0e300 * 1.0e300' => 'inf'] as $seconds => $shown) {
    same("sleeping {$seconds}", ['', "test.pep:1:1  time.sleep takes 0 to 86400 seconds, which is a day. This was {$shown}.\n", 1], program("time.sleep({$seconds})"));
}

// Hashes of every length up to three blocks, and with keys on both sides of one block.
$source = $expected = '';
for ($length = 0; $length < 200; $length++) {
    $text = $key = '';
    while (strlen($text) < $length) {
        $text .= chr(mt_rand(33, 126));
        $key .= mt_rand(0, 1) ? chr(mt_rand(33, 126)) : '';
    }
    $source .= "print(crypto.sha256({$write($text)}) + crypto.sign({$write($text)}, {$write($key)}))\n";
    $expected .= hash('sha256', $text) . hash_hmac('sha256', $text, $key) . "\n";
}
same('SHA-256 and HMAC', [$expected, '', 0], program($source));

// What old protocols need: at each length around the blocks of 64 bytes, with any bytes, and a key that is longer than a block.
$source = $expected = '';
foreach ([0, 1, 54, 55, 56, 57, 63, 64, 65, 119, 120, 128, 1000, 70_000] as $length) {
    $text = $length === 0 ? '' : substr(str_repeat(hash('sha512', "t{$length}", true), intdiv($length, 64) + 1), 0, $length);
    $key = substr(str_repeat(hash('sha256', "k{$length}", true), 4), 0, $length % 130);
    $source .= "let t{$length} = \"" . bin2hex($text) . "\".fromHex() ?? \"-\"\nlet k{$length} = \"" . bin2hex($key) . "\".fromHex() ?? \"-\"\nprint(\"{crypto.oldMd5(t{$length})} {crypto.oldHmacSha1(t{$length}, k{$length})} {crypto.crc32(t{$length})}\")\n";
    $expected .= md5($text) . ' ' . hash_hmac('sha1', $text, $key) . ' ' . crc32($text) . "\n";
}
same('MD5, HMAC-SHA1 and CRC-32', [$expected, '', 0], program($source));
// The key of TURN for a user, and what a STUN message is signed and marked with.
same('as STUN uses them', [md5('user:realm:pass') . ' ' . hash_hmac('sha1', "\x00\x01\x00\x00", md5('user:realm:pass', true)) . ' ' . (crc32("\x00\x01") ^ 0x5354554e) . "\n", '', 0], program(<<<'PEP'
    let key = crypto.oldMd5("user:realm:pass")
    let message = [0, 1, 0, 0].fromBytes()
    print("{key} {crypto.oldHmacSha1(message, key.fromHex() ?? "")} {crypto.crc32([0, 1].fromBytes()).bigEndian(4).xor("STUN").bigEndianAt(0, 4)}")
    PEP));

// bcrypt, both ways, with the lowest cost so that there can be many.
$source = $expected = '';
foreach (['', 'a', 'é', str_repeat('x', 71), str_repeat('x', 72), str_repeat('x', 73), str_repeat('long ', 30), ...array_map(static fn(): string => bin2hex(random_bytes(mt_rand(1, 30))), range(1, 25))] as $password) {
    $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
    $other = substr_replace($hash, $hash[59] === 'a' ? 'b' : 'a', 40, 1);
    $older = '$2' . ['a', 'b'][mt_rand(0, 1)] . substr($hash, 3);
    $source .= "print(\"{crypto.checkPassword({$write($password)}, \"{$hash}\")} {crypto.checkPassword({$write($password)}, \"{$older}\")} {crypto.checkPassword(\"y\" + {$write($password)}, \"{$hash}\")} {crypto.checkPassword({$write($password)}, \"{$other}\")}\")\n";
    $expected .= 'true true false ' . ($other === $hash ? 'true' : 'false') . "\n";
}
same('hashes from PHP', [$expected, '', 0], program($source));
[$output] = program('for password in ["secret é", ""] { print(crypto.hashPassword(password)) }');
[$one, $two] = explode("\n", $output);
same('hashes for PHP', [true, true, false, 12], [password_verify('secret é', $one), password_verify('', $two), password_verify('secret', $one), password_get_info($one)['options']['cost']]);
$hash = password_hash('a', PASSWORD_BCRYPT, ['cost' => 4]);
$source = '';
$bad = ['', 'a', substr($hash, 0, 59), "{$hash}a", '$2x$' . substr($hash, 4), '$2y$03$' . substr($hash, 7), '$2y$32$' . substr($hash, 7), '$2y$1:$' . substr($hash, 7), '$2y$04.' . substr($hash, 7), substr_replace($hash, '!', 12, 1)];
foreach ($bad as $text) {
    $source .= 'print(crypto.checkPassword("a", ' . $write($text) . "))\n";
}
same('hashes that are none', [str_repeat("false\n", count($bad)), '', 0], program($source));
same('a hash of another kind', ['', "test.pep:1:1  This hash was made with Argon2, and Pep knows only bcrypt.\n", 1], program('crypto.checkPassword("a", "$argon2id$v=19$m=65536")'));

// Chance.
[$output] = program(<<<'PEP'
    let mut seen: map<string, bool> = []
    for i in 0..2000 { seen[crypto.token()] = true }
    print("{seen.len} {crypto.token().len}")
    let mut counts: map<int, int> = []
    for i in 0..60000 { (counts[crypto.random(-2, 3)] ?? 0) += 1 }
    let mut right = counts.len == 6
    for number, count in counts { if number < -2 || number > 3 || count < 9500 || count > 10500 { right = false } }
    print(right)
    print(crypto.random(5, 5))
    for i in 0..100 { if crypto.random(0, 9223372036854775806) < 0 { print("below") } }
    print("{crypto.same("ab", "ab")} {crypto.same("ab", "ac")} {crypto.same("ab", "abc")} {crypto.same("", "")}")
    PEP);
same('chance', "2000 43\ntrue\n5\ntrue false false true\n", $output);
// A code: every letter comes as often as any other, also when there are 62 of them, and with letters of more than one byte.
[$output, $errors, $status] = program(<<<'PEP'
    fn most(count: int, letters: int, code: string): string {
        let mut counts: map<string, int> = []
        for letter in code.chars() { (counts[letter] ?? 0) += 1 }
        let mean = count / letters
        "{counts.len} {counts.values().all(fn(n) { n > mean * 8 / 10 && n < mean * 12 / 10 })}"
    }
    print(most(124000, 62, (0..124).map(fn(_) { crypto.code(1000) }).join("")))
    print(most(20000, 4, (0..20).map(fn(_) { crypto.code(1000, "aé7-") }).join("")))
    let mut seen: map<string, bool> = []
    for i in 0..2000 { seen[crypto.code(8)] = true }
    print("{seen.len} {crypto.code(8).len} {crypto.code(1).len} {crypto.code(6, "0123456789").toInt() != none}")
    PEP);
same('codes', ["62 true\n4 true\n2000 8 1 true\n", '', 0], [$output, $errors, $status]);
modes('memory of all this', str_replace('HASH', $hash, <<<'PEP'
    let mut all: list<string> = []
    for i in 0..5 { all.push(crypto.sha256("a{i}") + crypto.sign("{i}", "k") + time.text(i * 86400)) }
    if crypto.checkPassword("a", "HASH") { all.push("right") }
    print(all.len)
    let date = time.date(86400)
    all = []
    print(date.day)
    PEP), "6\n2\n");

// Cookies.
same('cookies', ["1 b=c - \nsession=a; Max-Age=60; Path=/; HttpOnly; Secure; SameSite=Lax\n", '', 0], program(<<<'PEP'
    let request = http.Request { head: "Accept: x\r\ncookie: a=1; ab=b=c;  c=\r\n" }
    print("{http.cookie(request, "a") ?? "-"} {http.cookie(request, "ab") ?? "-"} {http.cookie(request, "b") ?? "-"} {http.cookie(request, "c") ?? "-"}")
    print(http.setCookie("session", "a", 60).value)
    PEP));

// The texts of an enum, and names that are also modules.
$status = "enum Status { Open = \"open\", Done = \"it is \\\"\\{done\\}\\\"\", Late }\n";
same('texts of an enum', ["open it is \"{done}\" Late true\n[\"open\",\"it is \\\"{done}\\\"\"]\nLate\nis none of open, it is \"{done}\", Late\n", '', 0], program($status . <<<'PEP'
    print("{Status.Open} {Status.Done} {Status.Late} {Status.Open == Status.Open}")
    print(json.write([Status.Open, Status.Done]))
    let late: Status = json.read("\"Late\"")?
    print(match late { Open -> "wrong", Done -> "wrong", Late -> "{late}" })
    let bad: Status = json.read("\"Open\"") catch { json.Invalid { problem } -> {
        print(problem)
        Status.Open
    } }
    PEP));
same('names of modules', ["3 a 5 {\"file\":\"x\"}\n", '', 0], program(<<<'PEP'
    struct Upload { file: string }
    fn length(file: string, time: int): int { file.trim().len + time }
    let time = 5
    let file = Upload { file: "x" }
    let json = json.write(file)
    let mut crypto = ["a"]
    crypto.push("b")
    print("{length(" a ", 2)} {crypto[0]} {time} {json}")
    PEP));
foreach ([
    'file.raed("x")' => '1:1 There is no such thing in `file`. It has `Problem`, `read`, `part`, `write`, `replace`, `append`, `delete`, `deleteFolder`, `makeFolder`, `rename`, `exists`, `isFolder`, `isLink`, `size`, `changed`, `mode`, `setMode`, `list`, `lock`, `unlock`, `embedded`, `Reader`, `open`, `line`, `close`, `Writer`, `create`, `put` and `finish`. Write: file.read',
    'enum E { A = "x", B = "x" }' => '1:19 Two variants would be the same text: `x`.',
    'enum E { A = "B", B }' => '1:19 Two variants would be the same text: `B`.',
    'enum E { A = "x", B { n: int } }' => '1:10 Only an enum without data is a text.',
    'enum E { A = 1 }' => '1:14 What a variant is as text is a plain text. Write: A = "a"',
    'enum E { A = "{(1)}" }' => '1:14 What a variant is as text is a plain text. Write: A = "a"',
] as $source => $expected) {
    same("refuse {$source}", $expected, implode(' + ', array_map(
        static fn(Pep\Problem $p): string => "{$p->position->line}:{$p->position->column} {$p->getMessage()}" . ($p->write === null ? '' : " Write: {$p->write}"),
        (new Compiler($source, 'test.pep'))->check(),
    )));
}
