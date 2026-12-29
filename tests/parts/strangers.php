<?php

declare(strict_types=1);

// What strangers send, read by the library in every mode of memory: tests/http.php sends such things over a network. A length that is
// worked out of it must never go below 0 or past the end.

require __DIR__ . '/../support.php';

// A line in a part of a form without a colon: the type was then whatever came after it in memory.
$form = <<<'PEP'
    fn shown(lines: string) {
        let body = "--B\r\n{lines}\r\n\r\nx\r\n--B--\r\n"
        let request = http.Request { method: "POST", head: http.makeHead(["Content-Type": "multipart/form-data; boundary=B"]), body }
        for one in http.uploads(request) { print("[{one.name}] [{one.file}] [{one.type}] [{one.body}]") }
        for name, value in http.fields(request) { print("{name}={value}") }
    }
    let name = "Content-Disposition: form-data; name=\"f\"; filename=\"a\"\r\n"
    for line in ["Content-Type", "content-type", "Content-Type:", "Content-Type: ", "Content-Type:;", "Content-Disposition", "A"] { shown(name + line) }
    shown("Content-Disposition")
    shown("Content-Disposition:")
    PEP;
modes('lines without a colon in a form', $form, str_repeat("[f] [a] [application/octet-stream] [x]\n", 7));

// A list of many small things becomes a text that is larger than the memory of a request. Only texts looked whether there is room, so it
// went on into the memory of the next one. The name is long so that this needs few of them.
$name = str_repeat('a', 2000);
[$output, , $status] = program(<<<PEP
    struct Row { {$name}: int }
    let other = async.start(fn() {
        time.sleep(0.5)
        "still here"
    })
    fn written(count: int): string {
        let outcome = async.attempt(fn() { json.write((0..count).map(fn(i) { Row { {$name}: i } })).len })
        match outcome {
            Done { value } -> "{value}"
            Mistake { message } -> message
        }
    }
    print(written(10))
    print(written(140000))
    print(async.wait(other))
    PEP);
same('JSON that is larger than memory', ["20071\nThere is not enough memory.\nstill here\n", 0], [$output, $status]);

// Which bytes the name of a header can have stood in memory that others had used before, so with luck any byte could be in one.
$listener = stream_socket_server('tcp://127.0.0.1:0');
$program = (new Pep\Compiler(<<<'PEP'
    fn asked(url: string): string {
        let answer = http.send(http.Call { url, limit: 1000 }) catch { http.Failed { reason, problem } -> return "{reason} {problem}" }
        "{answer.status}"
    }
    // What a function used is free at its end, and full of junk here.
    fn used(): int { "x".repeat(400000).len }
    print(used())
    print(asked(program.args()[0]))
    PEP, 'client.pep'))->with(2, false)->compile();
file_put_contents("{$directory}/client", $program);
chmod("{$directory}/client", 0o700);
foreach (["Transfer-Encoding : chunked\r\n\r\n0\r\n\r\n", "A\xffB: c\r\n\r\n"] as $rest) {
    $client = proc_open(["{$directory}/client", 'http://' . stream_socket_get_name($listener, false)], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    $socket = stream_socket_accept($listener, 10);
    fread($socket, 4096);
    fwrite($socket, "HTTP/1.1 200 OK\r\n{$rest}");
    fclose($socket);
    same('a header with a name that is none', ["400000\nAnswer The answer of the server is not HTTP.\n", 0], [stream_get_contents($pipes[1]), proc_close($client)]);
}

// A server on this machine that sends a little and then much. With segments as large as Linux takes there, it waits for a timer of 0.2
// seconds, three times for these 8 MB, which take 0.01 to 0.02 without: see @in_segments in runtime.pep.
$program = (new Pep\Compiler('print((http.get(program.args()[0]) catch { _ -> http.text("") }).body.len)', 'client.pep'))->with(0, false)->compile();
file_put_contents("{$directory}/client", $program);
$took = 9.0;
for ($try = 0; $try < 3 && $took > 0.25; $try++) {
    $client = proc_open(["{$directory}/client", 'http://' . stream_socket_get_name($listener, false)], [1 => ['pipe', 'w']], $pipes);
    $socket = stream_socket_accept($listener, 10);
    socket_set_option(socket_import_stream($socket), SOL_TCP, TCP_NODELAY, 1);
    fread($socket, 4096);
    $start = microtime(true);
    fwrite($socket, "HTTP/1.1 200 OK\r\nContent-Length: 8390908\r\n\r\n" . str_repeat('y', 2300));
    for ($i = 0; $i < 128; $i++) {
        fwrite($socket, str_repeat('x', 65_536));
    }
    $length = stream_get_contents($pipes[1]);
    $took = microtime(true) - $start;
    fclose($socket);
    proc_close($client);
}
same('a server on this machine that sends much', ["8390908\n", true], [$length, $took <= 0.25 ?: $took]);

// Everything that reads a head or a form, with damage, and with the first byte that nobody may touch right behind the text.
$lines = [];
$words = ["\r\n", "\r", "\n", "\r\n--B", '--', '"', '\\', ';', ':', '=', '%', '%4', '&', '+', ' ', "\t", '', "\xff"];
$whole = [
    "--B\r\nContent-Disposition: form-data; name=\"a\\\"b\"; filename=\"C:\\x.bin\"\r\nContent-Type: image/png; x=y\r\n\r\nabc\r\n--B  \r\ncontent-disposition: form-data; name=c\r\n\r\n\r\n--B--",
    "GET / HTTP/1.1\r\nHost: x\r\nCookie: a=%41%zz; b=2; =c; a\r\nContent-Type: multipart/form-data; boundary=\"B\"\r\n",
    'a=1&b=%41+%4&=&c&a[]=2&n=-5&f=1.5e3&on=on&&%',
    '{"a":"\\u00e9\\ud83d\\ude00\\n","n":-1.5e10,"l":[1,2,[true,false,null]],"o":{"x":{}}}',
    'https://user:p%41ss@[2001:db8::1]:8080/a/%20b?c=d&e#f',
];
for ($i = 0; $i < 12_000; $i++) {
    $bytes = $whole[$i % count($whole)];
    for ($j = mt_rand(0, 3); $j > 0; $j--) {
        $at = mt_rand(0, strlen($bytes));
        $bytes = match (mt_rand(0, 3)) {
            0 => substr($bytes, 0, $at),
            1 => substr_replace($bytes, $words[mt_rand(0, count($words) - 1)], $at, 0),
            2 => substr_replace($bytes, $words[mt_rand(0, count($words) - 1)], $at, mt_rand(1, 8)),
            3 => substr_replace($bytes, chr(mt_rand(0, 255)), $at, 1),
        };
    }
    $lines[] = ($i % count($whole)) . ' ' . bin2hex($bytes);
}
[$output, $errors, $status] = raw(<<<'PEP'
    // Two pages, and no more: what comes behind them is not there.
    let edge = @map_memory(12288) + 8192
    @call(11, edge, 4096, 0)
    let mut count = 0
    for line in program.input().trim().split("\n") {
        let bytes = line.slice(2).fromHex() ?? ""
        let place = edge - 16 - bytes.len
        @copy(place, @word(bytes), 16 + bytes.len)
        let text: string = @value(place)
        match line.slice(0, 1) {
            "0" -> {
                let request = http.Request { head: "Content-Type: multipart/form-data; boundary=B\r\n", body: text }
                count += http.fields(request).len + http.uploads(request).len
            }
            "1" -> {
                let request = http.Request { head: text }
                count += (http.cookie(request, "a") ?? "").len + (http.header(request, "Content-Type") ?? "").len + http.headers(request).len
                let type = @http_mark(place)
                count += http.uploads(http.Request { head: text, body: text }).len
            }
            "2" -> { count += http.values(text).len + http.allValues(text, "a").len }
            "3" -> { count += if json.valid(text) { 1 } else { 0 } }
            _ -> { count += (url.parse(text) catch { _ -> url.Parts { host: "" } }).host.len + if text.toFloat() == none { 0 } else { 1 } }
        }
    }
    print(count > 10000)
    PEP, ['http', 'watch', 'said', 'json', 'url', 'program', 'lines', 'file'], implode("\n", $lines) . "\n");
same('damage at the edge of what is there', ["true\n", '', 0], [$output, $errors, $status]);
