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
