<?php

declare(strict_types=1);

// The parts of an address, with url.parse, and an address out of them.

require __DIR__ . '/../support.php';

$written = static fn(string $text): string => '"' . strtr($text, ['\\' => '\\\\', '"' => '\\"', '{' => '\\{', "\n" => '\\n', "\t" => '\\t']) . '"';
$source = <<<'PEP'
    fn show(text: string) {
        let parts = url.parse(text) catch {
            url.Invalid { problem } -> {
                print(problem)
                return
            }
        }
        let again = url.text(parts)
        let same = if (url.parse(again) catch { _ -> url.Parts { host: "wrong" } }) == parts { "" } else { " and not back" }
        print("{parts.scheme}|{parts.user}|{parts.password}|{parts.host}|{parts.port}|{parts.path}|{parts.query}|{parts.fragment} " + url.origin(parts) + " {again}{same}")
    }

    PEP;
$unseen = 'has a space or something else that nobody sees in it. A space is %20';
$start = 'does not start like https://';
$number = 'has a number as its host that is not written like 127.0.0.1';
$host = 'has a host that cannot be one';
$six = 'has no right IPv6 address in the [ ]';
$percent = 'has a % without two digits of a hexadecimal number behind it';
$port = 'has a port that is not from 1 to 65535';
$cases = [
    'https://example.com' => 'https|||example.com|443|/|| https://example.com https://example.com/',
    'HTTP://Example.COM:80/A?b=C#D' => 'http|||example.com|80|/A|b=C|D http://example.com http://example.com/A?b=C#D',
    'http://example.com:8080?a=1&b[]=2?/' => 'http|||example.com|8080|/|a=1&b[]=2?/| http://example.com:8080 http://example.com:8080/?a=1&b[]=2?/',
    'https://me:p%40ss@example.com/x' => 'https|me|p@ss|example.com|443|/x|| https://example.com https://me:p%40ss@example.com/x',
    'https://example.com@evil.example/' => 'https|example.com||evil.example|443|/|| https://evil.example https://example.com@evil.example/',
    'https://example.com#@evil.example/' => 'https|||example.com|443|/||@evil.example/ https://example.com https://example.com/#@evil.example/',
    'https://example.com?@evil.example/' => 'https|||example.com|443|/|@evil.example/| https://example.com https://example.com/?@evil.example/',
    'mysql://root:x@127.0.0.1:3306/shop' => 'mysql|root|x|127.0.0.1|3306|/shop|| mysql://127.0.0.1:3306 mysql://root:x@127.0.0.1:3306/shop',
    // A number that no int holds is still a number.
    'http://99999999999999999999/' => $number,
    'http://1.2.99999999999999999999/' => $number,
    'http://a.99999999999999999999x/' => 'http|||a.99999999999999999999x|80|/|| http://a.99999999999999999999x http://a.99999999999999999999x/',
    'mysql://db_1/shop' => 'mysql|||db_1|0|/shop|| mysql://db_1 mysql://db_1/shop',
    'https://example.com/a/../b//c/%2e%2E?#' => 'https|||example.com|443|/a/../b//c/%2e%2E|| https://example.com https://example.com/a/../b//c/%2e%2E',
    'https://vi.example/Cà_phê?q="é"<|>#ü' => 'https|||vi.example|443|/C%C3%A0_ph%C3%AA|q=%22%C3%A9%22%3C%7C%3E|%C3%BC https://vi.example https://vi.example/C%C3%A0_ph%C3%AA?q=%22%C3%A9%22%3C%7C%3E#%C3%BC',
    'http://[::1]:80/' => 'http|||[::1]|80|/|| http://[::1] http://[::1]/',
    'http://[2001:DB8:0:0:1:0:0:1]' => 'http|||[2001:db8::1:0:0:1]|80|/|| http://[2001:db8::1:0:0:1] http://[2001:db8::1:0:0:1]/',
    'http://[0:0:0:0:0:0:0:0]' => 'http|||[::]|80|/|| http://[::] http://[::]/',
    'http://[1:0:3:4:5:6:7:8]' => 'http|||[1:0:3:4:5:6:7:8]|80|/|| http://[1:0:3:4:5:6:7:8] http://[1:0:3:4:5:6:7:8]/',
    'http://[1::]:81' => 'http|||[1::]|81|/|| http://[1::]:81 http://[1::]:81/',
    'http://[::ffff:127.0.0.1]' => 'http|||[::ffff:7f00:1]|80|/|| http://[::ffff:7f00:1] http://[::ffff:7f00:1]/',
    'http://xn--caf-dma.example' => 'http|||xn--caf-dma.example|80|/|| http://xn--caf-dma.example http://xn--caf-dma.example/',
    'http://1.example' => 'http|||1.example|80|/|| http://1.example http://1.example/',
    '' => $start, 'example.com' => $start, '/login' => $start, '//evil.example' => $start, 'javascript:alert(1)' => $start, 'https:/example.com' => $start, 'https:example.com' => $start, '://a' => $start, '1a://b' => $start, 'ja va://b' => $unseen,
    " https://a" => $unseen, "https://a\n" => $unseen, "https://a\tb/" => $unseen, "https://a/b c" => $unseen,
    'https:\\\\a' => 'has a \\ in it', 'https://a\\@b' => 'has a \\ in it', 'https://a/\\' => 'has a \\ in it',
    'https://' => 'has no host', 'https:///a' => 'has no host', 'https://:80' => 'has no host', 'https://me@' => 'has no host', 'https://me@/a' => 'has no host',
    'https://a@b@c' => 'has more than one @ before its path', 'https://a:b:c' => 'has more than one : in its host. An IPv6 address stands in [ ]', 'https://::1/' => 'has more than one : in its host. An IPv6 address stands in [ ]',
    'https://a:' => $port, 'https://a:0' => $port, 'https://a:65536' => $port, 'https://a:x' => $port, 'https://a:-1' => $port, 'https://a:+1' => $port, 'https://a:000080' => $port,
    'https://a..b' => $host, 'https://-a.b' => $host, 'https://a-.b' => $host, 'https://a!b' => $host, 'https://a%62' => $host, 'https://.a' => $host, 'https://' . str_repeat('a', 64) => $host, 'https://' . str_repeat('a.', 127) . 'b' => $host,
    'https://a.' => 'has a dot at the end of its host', 'https://1.2.3.4.' => 'has a dot at the end of its host',
    'https://café.example' => 'has a host with other letters than a to z. Write the name that DNS has for it, which starts with xn--',
    'http://127.1' => $number, 'http://2130706433' => $number, 'http://0x7f000001' => $number, 'http://0x7f.1' => $number, 'http://0177.0.0.1' => $number, 'http://1.2.3.256' => $number, 'http://a.1' => $number, 'http://1.2.3.4.5' => $number, 'http://127.0.0.01' => $number,
    'http://[::1' => 'has more than one : in its host. An IPv6 address stands in [ ]', 'http://[]' => $six, 'http://[:1]' => $six, 'http://[1::2::3]' => $six, 'http://[:::]' => $six, 'http://[1:2:3:4:5:6:7]' => $six, 'http://[1:2:3:4:5:6:7::8]' => $six, 'http://[12345::]' => $six, 'http://[g::]' => $six, 'http://[-1::]' => $six,
    'http://[fe80::1%25eth0]' => $six, 'http://[::1.2.3]' => $six, 'http://[1.2.3.4::]' => $six, 'http://[127.0.0.1]' => $six, 'http://a[::1]' => $host, 'http://[::1]a' => 'has something between its host and its path', 'http://[::1]]' => $six,
    'https://a/%' => $percent, 'https://a/%4' => $percent, 'https://a/?q=100%' => $percent, 'https://a/#%zz' => $percent, 'https://%@a' => $percent, 'https://a/%?41' => $percent,
];
foreach (array_keys($cases) as $address) {
    $source .= "show({$written((string) $address)})\n";
}
[$output, $errors, $status] = program($source);
$output = explode("\n", rtrim($output, "\n"));
foreach (array_values($cases) as $i => $expected) {
    same('the address ' . array_keys($cases)[$i], $expected, $output[$i] ?? null);
}
same('all addresses', ['', 0], [$errors, $status]);

// None of these gets through, whatever stands where: an address that is read is the same once more, and its host is made of nothing but what a host has.
$pieces = ['http', 'https', ':', '/', '//', '://', '@', '?', '#', '[', ']', '::', '.', 'a', 'b.example', '127.0.0.1', '1', '0x', '%', '%41', '%2F', '-', '_', 'é', '\\', ' ', '"', '80', '&', '='];
$all = [];
for ($i = 0; $i < 1_500; $i++) {
    $address = ['https://', 'http://', ''][mt_rand(0, 4) % 3];
    for ($j = mt_rand(1, 8); $j > 0; $j--) {
        $address .= $pieces[array_rand($pieces)];
    }
    $all[] = $address;
}
[$output, $errors, $status] = program(substr($source, 0, (int) strpos($source, 'show("')) . implode('', array_map(static fn(string $one): string => "show({$written($one)})\n", $all)));
$lines = explode("\n", rtrim($output, "\n"));
same('random addresses', [count($all), '', 0], [count($lines), $errors, $status]);
$read = preg_grep('/^(?:has|does) /', $lines, PREG_GREP_INVERT) ?: [];
same('some can be read', true, count($read) > 50 && count($read) < 1_400 ?: count($read));
same('and are the same again', [], array_values(array_filter($read, static fn(string $line): bool => preg_match('~^[a-z][^| ]*\|[^ ]*\|(?:[a-z0-9._-]+|\[[0-9a-f:]+\])\|\d+\|/[!-\x7e]* [a-z][a-z0-9+.-]*://\S+ [a-z][a-z0-9+.-]*://[!-\x7e]+$~D', $line) !== 1)));

same('made and compared', [<<<'TEXT'
    https://example.com/a%20b%3Fc?q=red%20crab&n=1%262#top
    http://[::1]:8080/%25zz%41
    https://a%3Ab:%40@example.com/?a%23b
    true true false false false false false true
    red crab

    TEXT, '', 0], program(<<<'PEP'
    print(url.text(url.Parts { host: "Example.com", path: "a b?c", query: url.query(["q": "red crab", "n": "1&2"]), fragment: "top" }))
    print(url.text(url.Parts { scheme: "http", host: "[0::1]", port: 8080, path: "/%zz%41" }))
    print(url.text(url.Parts { host: "example.com", port: 443, user: "a:b", password: "@", query: "a#b" }))
    let same = url.sameOrigin("https://a.example/x", "HTTPS://A.example:443")
    let user = url.sameOrigin("https://me:pw@a.example/x", "https://a.example")
    let port = url.sameOrigin("https://a.example:444", "https://a.example")
    let scheme = url.sameOrigin("http://a.example:443", "https://a.example")
    let host = url.sameOrigin("https://b.a.example", "https://a.example")
    let wrong = url.sameOrigin("/x", "https://a.example")
    let both = url.sameOrigin("/x", "/x")
    let six = url.sameOrigin("http://[::1]", "http://[0:0:0:0:0:0:0:1]:80")
    print("{same} {user} {port} {scheme} {host} {wrong} {both} {six}")
    print(http.values(url.parse("https://a/?q=red+crab")?.query)["q"] ?? "")
    PEP));
foreach ([
    'url.Parts { host: "a/b" }' => '`a/b` is no host: the address has a host that cannot be one.',
    'url.Parts { host: "" }' => '`` is no host: the address has no host.',
    'url.Parts { host: "a", scheme: "a b" }' => '`a b` is no scheme of an address, such as https.',
    'url.Parts { host: "a", port: 70000 }' => 'The port of an address is 1 to 65535, or 0 for the usual one. This one is 70000.',
] as $parts => $problem) {
    same("text of {$parts}", ['', "test.pep:1:7  {$problem}\n", 1], program("print(url.text({$parts}))"));
}

modes('addresses and memory', <<<'PEP'
    let mut kept: list<url.Parts> = []
    for i in 0..60 {
        let text = "https://u{i}:p@h{i}.example:{i + 1}/" + "é".repeat(i % 5) + "?a={i}#f{i}"
        kept.push(url.parse(text) catch { _ -> continue })
        kept[i].query += "&" + url.query(["n": "{i} "])
    }
    let last = kept[4]
    let many = kept.map(fn(parts) { url.text(parts) })
    kept = []
    print(url.text(last) + " {many.len} {many[59]}")
    print(url.parse("https://a b") catch { url.Invalid { problem } -> url.Parts { host: problem } }.host.slice(0, 11))
    PEP, "https://u4:p@h4.example:5/%C3%A9%C3%A9%C3%A9%C3%A9?a=4&n=4%20#f4 60 https://u59:p@h59.example:60/%C3%A9%C3%A9%C3%A9%C3%A9?a=59&n=59%20#f59\nhas a space\n");
