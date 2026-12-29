<?php

declare(strict_types=1);

// The pieces of the HTTP client that read what strangers say: TLS against the example of RFC 8448, and certificates, DNS and
// addresses, right ones and damaged ones, right before memory that nobody may touch. The client as a whole is in ../client.php.

require __DIR__ . '/../support.php';
require __DIR__ . '/../authority.php';
require __DIR__ . '/../ports.php';

const ALL = ['http', 'watch', 'said', 'client', 'tls', 'certificate', 'keys', 'cipher', 'hash', 'program', 'time'];

// All of a connection that RFC 8448, 3, shows: every secret, and every byte that the client sends.
$trace = json_decode((string) file_get_contents(__DIR__ . '/../keys/rfc8448.json'), true, flags: JSON_THROW_ON_ERROR);
[$output, $errors, $status] = raw(<<<'PEP'
    let words = program.input().trim().split(" ")
    fn @given(word: string): int { @word(word.fromHex() ?? "") }
    fn show(from: int, length: int) {
        let shown: string = @value(@hex_text(from, length))
        print(shown)
    }
    let c = @scratch(256)
    @fill(c, 0, 256)
    // Both ends of a connection inside of this program.
    let pair = @scratch(8)
    @syscall(53, 1, 526337, 0, pair, 0, 0)
    let end = @shift_right(@load(pair), 32)
    @store(c, (@load(pair) & 4294967295) + 1)
    @store(c + 8, @client_clock() + 5000)
    @store(c + 136, @scratch(327680))
    @store(c + 184, @scratch(66560))
    @store(c + 208, @scratch(16640))
    let hello = @given(words[1])
    let answer = @given(words[2])
    @copy(@load(c + 136), hello + 16, 196)
    @copy(@load(c + 136) + 196, answer + 16, 90)
    @store(c + 144, 286)
    @store(c + 152, 286)
    @store(c + 112, 32)
    @store(c + 120, 1)
    @store(c + 128, 16)
    // The key of the server is at the end of its hello, before the version.
    let shared = @tls_shared(c, answer + 16 + 48, @given(words[0]) + 16, false)
    @tls_handshake_keys(c, shared)
    show(@load(c + 168), 32)
    show(@load(c + 160), 32)
    show(@load(c + 176), 32)
    let flight = @given(words[3])
    @call(1, end, flight + 16, @load(flight + 8))
    print(@load_byte(@tls_message(c)))
    let message = @tls_message(c)
    print(@load_byte(message))
    let leaf = @certificate(message + 11, @load_byte(message + 9) * 256 + @load_byte(message + 10))
    print(@tls_proof(c, leaf))
    print(@tls_finish(c))
    show(@load(c + 168), 32)
    show(@load(c + 160), 32)
    let sent = @scratch(300)
    // The mark that means nothing is 6 bytes, and the example has none.
    @call(0, end, sent, 6)
    show(sent, @call(0, end, sent, 300))
    let data = @scratch(16640)
    for i in 0..50 { @store_byte(data + i, i) }
    @tls_send(c, data, 50)
    show(sent, @call(0, end, sent, 300))
    for i in 4..7 { @call(1, end, @given(words[i]) + 16, words[i].len / 2) }
    show(data, @tls_receive(c, data))
    print(@tls_receive(c, data))
    @tls_close(c)
    show(sent, @call(0, end, sent, 300))
    print(@load(c + 24))
    PEP, ALL, implode(' ', [...array_map(static fn(string $name): string => $trace[$name], ['secret', 'clientHello', 'serverHello', 'flight', 'ticket', 'serverData', 'serverAlert'])]));
same('RFC 8448', [[
    $trace['clientHandshake'], $trace['serverHandshake'], $trace['master'], '8', '11', 'true', 'true', $trace['clientApplication'], $trace['serverApplication'],
    $trace['clientFinished'], $trace['clientData'], bin2hex(implode('', array_map(chr(...), range(0, 49)))), '0', $trace['clientAlert'], '0',
], '', 0], [explode("\n", trim($output)), $errors, $status]);

// Certificates, as OpenSSL reads them, and with damage: whatever comes, nothing after the last byte is read.
$authority = new Authority($directory);
$root = $authority->make('/CN=Root', null, ['basicConstraints=critical,CA:true,pathlen:3', 'keyUsage=critical,keyCertSign'], 'rsa2048');
$rules = ['subjectAltName=DNS:a.example,DNS:*.b.example,IP:10.0.0.1,IP:2001:db8::1,email:x@y.example,URI:http://a/', 'extendedKeyUsage=serverAuth,clientAuth', 'keyUsage=critical,digitalSignature', 'certificatePolicies=2.23.140.1.2.1', 'nameConstraints=critical,permitted;DNS:example,excluded;IP:10.0.0.0/255.0.0.0,permitted;dirName:company'];
$certificates = [
    Authority::bytes($root[0]),
    Authority::bytes($authority->make('/C=VN/O=Pep/CN=leaf', $root, $rules)[0]),
    Authority::bytes($authority->make('/CN=leaf', $root, $rules, 'ec384', ['-sha384', '-sigopt', 'rsa_padding_mode:pss', '-sigopt', 'rsa_pss_saltlen:digest'])[0]),
];
$lines = array_map(bin2hex(...), $certificates);
$expected = ['1 1 3 20200101000000 20990101000000', '2 1 -1 20200101000000 20990101000000', '3 2 -1 20200101000000 20990101000000'];
for ($i = 0; $i < 6000; $i++) {
    $bytes = $certificates[$i % 3];
    for ($j = mt_rand(1, 3); $j > 0; $j--) {
        $at = mt_rand(0, strlen($bytes) - 1);
        // Mostly lengths and kinds near the start, as those lead somewhere else.
        $at = mt_rand(0, 1) ? $at : mt_rand(0, min(200, strlen($bytes) - 1));
        $bytes = match (mt_rand(0, 4)) {
            0 => substr($bytes, 0, $at),
            1 => substr_replace($bytes, random_bytes(mt_rand(1, 3)), $at, mt_rand(0, 3)),
            2 => substr_replace($bytes, ["\x30\x84\xff\xff\xff\xff", "\x30\x80", "\x30\x82\xff\xff", "\x30\x7f", "\x02\x00", "\x03\x01\x00", "\xff\xff"][mt_rand(0, 6)], $at, mt_rand(1, 6)),
            default => substr_replace($bytes, chr(ord($bytes[$at] ?? "\0") ^ (1 << mt_rand(0, 7))), $at, 1),
        } ?: "\0";
    }
    $lines[] = bin2hex($bytes);
}
$guard = <<<'PEP'

    // A copy of the bytes, right before a page that nobody may touch.
    fn @at_the_edge(text: int): int {
        let length = @load(text + 8)
        let place = @get(15)
        @copy(place - length, text + 16, length)
        place - length
    }
    fn @edge() {
        let memory = @map_memory(1048576)
        @call(11, memory + 1044480, 4096, 0)
        @set(15, memory + 1044480)
    }
    PEP;
[$output, $errors, $status] = raw(<<<'PEP'
    @edge()
    let mut broken = 0
    let mut read = 0
    let v = @scratch(88)
    let host = @word("a.example")
    for i, line in program.input().trim().split("\n") {
        let text = @word(line.fromHex() ?? "")
        let length = @load(text + 8)
        let x = @certificate(@at_the_edge(text), length)
        if x == 0 {
            broken += 1
            continue
        }
        read += 1
        // All that looks at one later. What it says does not matter for those with damage.
        @fill(v, 0, 88)
        @store(v + 8, host)
        @store(v + 16, x)
        @store(v + 72, 20261225000000)
        let problem = @certificate_problem(v, x)
        let isFor = @certificate_is_for(x, host) && @certificate_is_for(x, @lower(@word("C.b.example"))) && @certificate_is_for(x, @word("10.0.0.1")) && @certificate_is_for(x, @word("2001:DB8:0::1"))
        let names = @certificate_names(x)
        let who = @certificate_whose(x + 48)
        let may = @load(x + 200) != 0 && @certificate_may_name(x, v)
        let hash = @scratch(64)
        let isRight = i > 60 || @certificate_signature(x, @load(x + 120), 32, hash, @load(x + 136), @load(x + 144))
        if i < 3 { print("{@load(x + 80)} {@load(x + 120)} {@load(x + 160)} {@load(x + 64)} {@load(x + 72)}") }
        if i == 1 { print("{isFor} {problem} {may} {isRight}") }
    }
    print(broken + read)
    print(broken > read)
    PEP . $guard, ALL, implode("\n", $lines) . "\n");
$output = trim($output);
same('certificates', ["{$expected[0]}\n{$expected[1]}\ntrue 0 false false\n{$expected[2]}\n6003\ntrue", '', 0], [$output, $errors, $status]);

// Addresses, against PHP.
$words = ['127.0.0.1', '0.0.0.0', '255.255.255.255', '256.1.1.1', '1.2.3', '1.2.3.4.5', '01.2.3.4', '1.2.3.4 ', '', '1..2.3', '::', '::1', '1::', '2001:db8::1', '1:2:3:4:5:6:7:8', '1:2:3:4:5:6:7', '1:2:3:4:5:6:7::', '::2:3:4:5:6:7:8', '1::2::3', ':1::2', '1:2:3:4:5:6:7:8:9', '::ffff:1.2.3.4', '::1.2.3', '1:2:3:4:5:6:1.2.3.4', '1:2:3:4:5:6:7:1.2.3.4', '12345::', 'g::', '1:', ':1', ':', ':::', '1:::2', 'FE80::ABCD', '::1:', '1.2.3.4::'];
for ($i = 0; $i < 1500; $i++) {
    $words[] = implode('', array_map(static fn(): string => ['1', 'a', 'ff', '0', ':', ':', '::', '.', '12'][mt_rand(0, 8)], range(0, mt_rand(1, 14))));
}
[$output, $errors, $status] = raw(<<<'PEP'
    @edge()
    for word in program.input().split("\n").slice(0, -1) {
        // The text has its length before it, so all of it goes to the edge.
        let text = @at_the_edge_whole(@word(word))
        let ip = @client_ip(text)
        let shown: string = if ip == 0 { "no" } else { @value(@hex_text(ip + 8, if @load(ip) == 2 { 4 } else { 16 })) }
        print(shown)
    }
    fn @at_the_edge_whole(text: int): int {
        let place = @get(15) - 16 - @load(text + 8)
        @copy(place, text, 16 + @load(text + 8))
        place
    }
    PEP . $guard, ALL, implode("\n", $words) . "\n");
foreach (explode("\n", trim($output)) as $i => $line) {
    same("address {$words[$i]}", ($known = @inet_pton($words[$i])) === false ? 'no' : bin2hex($known), $line);
}
same('addresses end well', ['', 0], [$errors, $status]);

// The files of the system.
[$output] = raw(<<<'PEP'
    let to = @scratch(300)
    let text = @word("# x\n127.0.0.1\tlocalhost  Me.example # other\n::1 localhost\n10.0.0.1 other two\nx y\n 10.0.0.2  two\n10.0.0.3 #two")
    for name in ["localhost", "me.example", "two", "other", "x", "y", "10.0.0.1", "#"] {
        let count = @hosts_find(text + 16, @load(text + 8), @word(name), 2, to)
        let shown: string = @value(@hex_text(to + 8, if count > 0 { 4 } else { 0 }))
        print("{name} {count} {shown} {@hosts_find(text + 16, @load(text + 8), @word(name), 10, to)}")
    }
    let config = @word("# nameserver 1.1.1.1\nsearch a\nnameserver 10.0.0.1\nnameserver   ::1 # x\nnameserver\t8.8.8.8\nnameserver 9.9.9.9\n")
    print(@dns_servers(config + 16, @load(config + 8), to))
    print("{@load(to)} {@load(to + 24)} {@load_byte(to + 56)}")
    PEP, ALL);
same('hosts and servers', "localhost 1 7f000001 1\nme.example 1 7f000001 0\ntwo 2 0a000001 0\nother 1 0a000001 0\nx 0  0\ny 0  0\n10.0.0.1 0  0\n# 0  0\n3\n2 10 8\n", $output);

// DNS: a server here that says what the name asks for.
$name = static fn(string $text): string => implode('', array_map(static fn(string $part): string => chr(strlen($part)) . $part, explode('.', $text))) . "\0";
$record = static fn(string $of, int $kind, string $data): string => $of . pack('nnNn', $kind, 1, 60, strlen($data)) . $data;
$server = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
$port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
$self = "\xc0\x0c";
$reply = static fn(string $question, string $answers, int $count, int $flags = 0x8180): string => substr($question, 0, 2) . pack('nnnnn', $flags, 1, $count, 0, 0) . substr($question, 12, -11) . $answers;
$replies = [
    'one' => static fn(string $q): array => [$reply($q, $record($self, 1, "\1\2\3\4"), 1)],
    'three' => static fn(string $q): array => [$reply($q, $record($self, 1, "\1\1\1\1") . $record($self, 1, "\2\2\2\2") . $record($self, 1, "\3\3\3\3"), 3)],
    'many' => static fn(string $q): array => [$reply($q, str_repeat($record($self, 1, "\1\1\1\1"), 20), 20)],
    'alias' => static fn(string $q): array => [$reply($q, $record($self, 5, $name('Other.Example')) . $record($name('third.example'), 1, "\3\3\3\3") . $record($name('other.example'), 5, $name('third.example')), 3)],
    'circle' => static fn(string $q): array => [$reply($q, $record($self, 5, $name('b.example')) . $record($name('b.example'), 5, substr($q, 12, -15)), 2)],
    'stranger' => static fn(string $q): array => [$reply($q, $record($name('other.example'), 1, "\1\2\3\4"), 1)],
    'none' => static fn(string $q): array => [$reply($q, '', 0, 0x8183)],
    'empty' => static fn(string $q): array => [$reply($q, '', 0)],
    'broken' => static fn(string $q): array => [$reply($q, '', 0, 0x8182)],
    'cut' => static fn(string $q): array => [$reply($q, '', 0, 0x8380)],
    'silent' => static fn(): array => [],
    // Before the right one come some that are not for this question.
    'forged' => static fn(string $q): array => ['x', "\0\0" . substr($reply($q, $record($self, 1, "\6\6\6\6"), 1), 2), $q, $reply(substr_replace($q, 'X', 14, 1), $record($self, 1, "\6\6\6\6"), 1), $reply($q, $record($self, 1, "\1\2\3\4"), 1)],
    'pointer' => static fn(string $q): array => [$reply($q, "\xc0" . chr(12 + strlen($q) - 23) . pack('nnNn', 1, 1, 60, 4) . 'abcd', 1)],
    'short' => static fn(string $q): array => [substr($reply($q, $record($self, 1, "\1\2\3\4"), 1), 0, -2)],
    'lies' => static fn(string $q): array => [$reply($q, $record($self, 1, "\1\2\3\4\5"), 1000)],
];
$child = pcntl_fork();
if ($child === 0) {
    while (true) {
        $question = (string) stream_socket_recvfrom($server, 2000, 0, $from);
        foreach ($replies[substr($question, 13, ord($question[12]))]($question) as $answer) {
            stream_socket_sendto($server, $answer, 0, $from);
        }
    }
}
$asked = array_keys($replies);
[$output, $errors, $status] = raw(strtr(<<<'PEP'
    let servers = @scratch(48)
    @copy(servers, @client_ip(@word("127.0.0.1")), 24)
    let to = @scratch(300)
    for name in program.input().trim().split(" ") {
        let c = @scratch(256)
        @fill(c, 0, 256)
        @store(c + 8, @client_clock() + (if name == "silent.example" { 300 } else { 1200 }))
        let count = @dns_find(c, servers, 1, PORT, @word(name), 2, to)
        let shown: string = @value(@hex_text(to + 8, if count > 0 { 4 } else { 0 }))
        print("{count} {shown} {@load(c + 32)}")
    }
    let long: string = "a".repeat(64) + ".example"
    print(@dns_question(@scratch(600), @word(long), 1))
    PEP, ['PORT' => $port]), ALL, implode(' ', array_map(static fn(string $name): string => "{$name}.example", $asked)));
posix_kill($child, SIGKILL);
pcntl_waitpid($child, $code);
same('DNS', [
    'one' => '1 01020304 0', 'three' => '3 01010101 0', 'many' => '8 01010101 0', 'alias' => '1 03030303 0', 'circle' => '0  0', 'stranger' => '0  0', 'none' => '0  0', 'empty' => '0  0',
    'broken' => '-1  2', 'cut' => '-1  2', 'silent' => '-1  4', 'forged' => '1 01020304 0', 'pointer' => '0  0', 'short' => '0  0', 'lies' => '0  0', 0 => '0',
], array_combine([...$asked, 0], array_pad(explode("\n", trim($output)), count($asked) + 1, '')));
same('DNS ends well', ['', 0], [$errors, $status]);

// Answers of DNS and hellos of TLS with damage, at the edge.
$question = "\x12\x34\1\0\0\1\0\0\0\0\0\1" . $name('a.example') . "\0\1\0\1" . hex2bin('00002904d0000000000000');
$good = $reply($question, $record($self, 5, $name('Other.Example')) . $record("\xc0\x27", 1, "\3\3\3\3") . $record($name('other.example'), 1, "\3\3\3\3"), 3);
$extensions = substr(hex2bin($trace['clientHello']), 41 + 6 + 2);
$lines = [];
for ($i = 0; $i < 8000; $i++) {
    $bytes = [$good, $extensions][$i % 2];
    for ($j = mt_rand(0, 4); $j > 0; $j--) {
        $at = mt_rand(0, strlen($bytes) - 1);
        $bytes = mt_rand(0, 3) === 0 ? substr($bytes, 0, $at + 1) : substr_replace($bytes, random_bytes(1), $at, 1);
    }
    $lines[] = bin2hex($bytes);
}
[$output, $errors, $status] = raw(strtr(<<<'PEP'
    @edge()
    let question = @word("QUESTION".fromHex() ?? "")
    let to = @scratch(300)
    let mut found = 0
    let mut fit = 0
    for i, line in program.input().trim().split("\n") {
        let text = @word(line.fromHex() ?? "")
        let from = @at_the_edge(text)
        let end = from + @load(text + 8)
        if i % 2 == 0 {
            let count = @dns_answers(from, end - from, question + 16, question + 16 + @load(question + 8), 2, to)
            if count > 0 { found += 1 }
            if count < -2 || count > 8 { print("wrong") }
        } else if @tls_extensions_fit(from, end) {
            fit += 1
            @tls_extension(from, end, 51)
            @tls_only(from, end, 1, 2, 3)
        }
    }
    print("{found > 500 && found < 4000} {fit > 500 && fit < 4000}")
    PEP . $guard, ['QUESTION' => bin2hex($question)]), ALL, implode("\n", $lines));
same('damage at the edge', ["true true\n", '', 0], [$output, $errors, $status]);
