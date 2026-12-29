<?php

declare(strict_types=1);

// Answers that are read piece by piece, downloads into files and bodies out of them, in a script. tests/gateway.php and `tests/client.php open` have
// what servers can do wrong, and tests/http.php headers of real requests.

require __DIR__ . '/../support.php';

$there = "{$directory}/there";
mkdir($there);
file_put_contents("{$there}/large", $large = str_repeat(random_bytes(70_001), 31));
file_put_contents("{$there}/65536", substr($large, 0, 65536));
file_put_contents("{$there}/empty", '');
file_put_contents("{$there}/old", 'old');
modes('answers piece by piece', strtr(<<<'PEP'
    fn handle(request: http.Request): http.Response {
        let count = request.query.toInt() ?? 0
        match request.path {
            "/count" -> http.stream(["X-Kind": "count"], fn(send) {
                for i in 0..count {
                    send("{i} ")
                    time.sleep(0.01)
                }
            })
            "/file" -> http.file("THERE/large") catch { _ -> http.text("none") }
            "/sum" -> http.text("{request.method} {request.body.len} {crypto.sha256(request.body)} {http.header(request, "Content-Type") ?? "none"} {http.header(request, "Content-Length") ?? "none"}")
            "/gone" -> http.Response { status: 404, body: "there is no such thing" }
            "/moved" -> http.redirect("/count?2")
            "/kept" -> http.redirect("/sum", 307)
            "/empty" -> http.text("")
            _ -> http.text("{request.path} {shared.add(request.path, 1, 60)}")
        }
    }

    fn all(answer: http.Response): string fails http.Failed {
        let mut text = ""
        while true { text += http.read(answer)? ?? break }
        text
    }

    fn told(path: string): string { "{file.size(path) catch { _ -> -1 }} {crypto.sha256(file.read(path) catch { _ -> "" })}" }

    fn downloaded(call: http.Call, limit: int = 100000000): string {
        let answer = http.download(call, "THERE/new", limit) catch {
            http.Failed { reason, problem } -> return "{reason}: {problem} {file.list("THERE") catch { _ -> [] }.len}"
            file.Problem { path, problem } -> return "{path.slice(-4)}: {problem}"
        }
        "{answer.status} {answer.body} {told("THERE/new")}"
    }

    let server = http.start(handle, http.Settings { bodyLimit: 10000000 })
    let base = server.address
    let answer = http.open(http.Call { url: base + "/count?3" })?
    print("{answer.status} {answer.body.len} {http.headerOf(answer, "X-Kind") ?? "none"} {answer.tries}")
    print(http.read(answer)? ?? "none")
    // The script gets a loop in the middle of it, for its pieces of work, and loses it again.
    print(async.map([1, 2, 3], fn(i) { i * 2 }).map(fn(i) { "{i}" }).join(" "))
    print(async.wait(async.start(fn() { all(answer)? }))?)
    print(http.read(answer)? ?? "none")

    // Two that are open at the same time, one that is left, and one that is closed.
    let one = http.open(http.Call { url: base + "/count?4" })?
    let two = http.open(http.Call { url: base + "/count?5" })?
    print("{http.read(two)? ?? ""}{http.read(one)? ?? ""}{all(two)?}{all(one)?}")
    let left = http.open(http.Call { url: base + "/count?1000" })?
    http.close(left)
    http.close(left)
    print(http.read(left)? ?? "closed")
    print(all(http.open(http.Call { url: base + "/moved", follow: true })?)?)
    print("{all(http.open(http.Call { url: base + "/empty" })?)?.len} {all(http.open(http.Call { url: base + "/file", method: "HEAD" })?)?.len}")
    print(http.open(http.Call { url: "http://127.0.0.1:1/" }) catch { http.Failed { reason, tries } -> { http.text("{reason} {tries}") } }.body)
    print(crypto.sha256(all(http.open(http.Call { url: base + "/file" })?)?) == "SUM")
    // A mistake ends an attempt, and closes what that has open.
    let before = (file.list("/proc/self/fd") catch { _ -> [] }).len
    for i in 0..30 {
        let outcome = async.attempt(fn() {
            let open = http.open(http.Call { url: base + "/count?1000" }) catch { _ -> return 0 }
            let piece = http.read(open) catch { _ -> none }
            if piece == none { return 1 }
            1 / (i - i)
        })
        match outcome {
            Done -> print("done")
            Mistake { message } -> if message != "Division by zero." { print(message) }
        }
    }
    let handed = async.attempt(fn() { http.open(http.Call { url: base + "/count?2" }) catch { _ -> http.text("") } })
    match handed {
        Done { value } -> print(all(value)?)
        Mistake { message } -> print(message)
    }
    print((file.list("/proc/self/fd") catch { _ -> [] }).len <= before + 2)

    // Into a file.
    let call = http.Call { url: base + "/file" }
    print(downloaded(call) == "200  LENGTH SUM")
    print(downloaded(call, LENGTH) == "200  LENGTH SUM")
    file.delete("THERE/new") catch { _ -> print("not there") }
    print(downloaded(call, LENGTH - 1))
    print(downloaded(http.Call { url: base + "/count?300" }, 100))
    print(downloaded(http.Call { url: base + "/gone" }))
    print(file.exists("THERE/new"))
    print(downloaded(http.Call { url: base + "/empty" }).slice(0, 7))
    print(http.download(call, "THERE/nowhere/new") catch { http.Failed { problem } -> http.text(problem)
        file.Problem { problem } -> http.text(problem) }.body)
    http.download(http.Call { url: base + "/x" }, "THERE/old") catch { _ -> print("not there") }
    print("{file.read("THERE/old")?} {file.list("THERE")?.len}")

    // Out of a file.
    for name in ["large", "65536", "empty"] {
        let sent = http.send(http.Call { url: base + "/sum", method: "PUT", file: "THERE/" + name, type: "text/x" })?.body
        print("{name} {sent.contains(" {told("THERE/" + name)} text/x ")}")
    }
    let headers = [http.Header { name: "Content-Type", value: "a/b" }]
    let kept = http.Call { url: base + "/kept", method: "POST", file: "THERE/old", headers }
    print(http.send(http.Call { ...kept, follow: true })?.body.slice(0, 7))
    print(http.makeRequest(kept).body)
    print(all(http.open(http.Call { ...kept, url: base + "/sum" })?)?.split(" ").slice(3).join(" "))
    for wrong in [http.Call { ...kept, file: "THERE/nothing" }, http.Call { ...kept, file: "THERE" }, http.Call { ...kept, body: "a" }, http.Call { ...kept, method: "GET" }] {
        print(http.send(wrong) catch { http.Failed { reason, problem } -> { http.text("{reason}: {problem}") } }.body)
    }

    // Headers.
    let request = http.Request { head: "A: 1\r\nb:2\nA:  3 \r\nnothing\r\n: x\r\nConnection: B, close\r\nTE: x\r\nHost: y\r\nX: a:b\r\n" }
    let shown = fn(all: list<http.Header>): string { all.map(fn(header) { "{header.name}={header.value}" }).join(" ") }
    print(shown(http.headers(request)))
    print(shown(http.passOn(http.headers(request))))
    print(http.headers(http.Request {}).len)
    PEP, ['THERE' => $there, 'SUM' => hash('sha256', $large), 'LENGTH' => (string) strlen($large)]), strtr(<<<'TEXT'
    200 0 count 1
    0 
    2 4 6
    1 2 
    none
    0 0 1 2 3 4 1 2 3 
    closed
    0 1 
    0 0
    Connection 1
    true
    0 1 
    true
    true
    true
    Size: The answer has more than MOST bytes. If that is right, give http.download a larger limit. 4
    Size: The answer has more than 100 bytes. If that is right, give http.download a larger limit. 4
    404 there is no such thing -1 e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855
    false
    200  0 
    there is no such file
    /x 1 5
    large true
    65536 true
    empty true
    POST 4 
    /x 1
    a/b 4
    Call: The `file` of a call cannot be read: there is no such file.
    Call: The `file` of a call is no file, but a folder, a device or a pipe.
    Call: A call has a `file` or a `body`, a `form` or `uploads`, and only one of them.
    Call: A call with a `file` needs a `method` that sends a body, such as "PUT".
    A=1 b=2 A=3 Connection=B, close TE=x Host=y X=a:b
    A=1 A=3 X=a:b
    0

    TEXT, ['MOST' => (string) (strlen($large) - 1)]));

// One that breaks off is a failure, and makes no file.
[$output, $errors, $status] = program(strtr(<<<'PEP'
    let server = http.start(fn(request) {
        http.stream([], fn(send) {
            send("some")
            time.sleep(0.01)
            print("{1 / request.body.len}")
        })
    })
    let answer = http.open(http.Call { url: server.address })?
    print(http.read(answer)? ?? "none")
    print((http.read(answer) catch { http.Failed { problem } -> { problem } }) ?? "none")
    print((http.read(answer) catch { http.Failed { problem } -> { problem } }) ?? "none")
    print(http.download(http.Call { url: server.address }, "THERE/broken") catch {
        http.Failed { problem } -> http.text(problem)
        file.Problem { problem } -> http.text(problem)
    }.body)
    print(file.list("THERE")?.join(" "))
    PEP, ['THERE' => $there]));
$broken = 'The connection ended before the answer was complete.';
same('an answer that breaks off', ["some\n{$broken}\nnone\n{$broken}\n65536 empty large new old\n", str_repeat("test.pep:5:19  Division by zero.\n", 2), 0], [$output, $errors, $status]);

// A file in a call, in programs that name nothing else about files. `path` of a request is another one, so an upload has none there.
file_put_contents("{$there}/some", 'some bytes');
[$output, $errors, $status] = program("let server = http.start(fn(request) { http.text(request.body) })\nprint(http.send(http.Call { url: server.address, method: \"PUT\", file: \"{$there}/some\" })?.body)");
same('a call with a file, and no other word of it', ["some bytes\n", '', 0], [$output, $errors, $status]);
[$output, $errors, $status] = program(<<<PEP
    let call = http.Call { url: "/", method: "POST", form: ["a": "b"], uploads: [http.Upload { name: "x", file: "y", path: "{$there}/some" }, http.Upload { name: "z", file: "y", body: "more" }] }
    let request = http.makeRequest(call)
    print(http.uploads(request).map(fn(one) { "{one.name} {one.body} {one.size}" }).join(", ") + " " + (http.fields(request)["a"] ?? ""))
    let server = http.start(fn(asked) { http.text(http.uploads(asked).map(fn(one) { one.body }).join(", ")) })
    print(http.send(http.Call { ...call, url: server.address })?.body)
    print(http.makeRequest(http.Call { ...call, uploads: [http.Upload { name: "x", file: "y", path: "{$there}/gone" }] }).body)
    PEP);
same('an upload from a file', ["x some bytes 10, z more 4 b\nsome bytes, more\n", "test.pep:6:7  The file `{$there}/gone` of an upload cannot be read: there is no such file.\n", 1], [$output, $errors, $status]);
foreach ([
    "file: \"{$there}/gone\"" => 'The `file` of a call cannot be read: there is no such file.',
    "file: \"{$there}\"" => 'The `file` of a call is no file, but a folder, a device or a pipe.',
    "file: \"{$there}/some\", body: \"a\"" => 'A call has a `file` or a `body`, a `form` or `uploads`, and only one of them.',
] as $given => $said) {
    same("a request with {$given}", ['', "test.pep:1:7  {$said}\n", 1], program("print(http.makeRequest(http.Call { url: \"/\", method: \"POST\", {$given} }).body)"));
}
same('and a request with a path beside one', "\"size\":1}\n", substr(program('print(json.write(http.uploads(http.makeRequest(http.Call { url: "/", method: "POST", uploads: [http.Upload { name: "x", file: "y", body: "a" }] }))[0]))' . "\nprint(http.Request { path: \"/\" }.path)")[0], -12, 10));

// Closing an answer that a piece of work reads at that moment: the reader works in the memory of the answer, which went back to Linux.
[$output, $errors, $status] = program(<<<'PEP'
    let server = http.start(fn(request) {
        http.stream([], fn(send) {
            send("first")
            time.sleep(0.5)
            send("second")
        })
    })
    let answer = http.open(http.Call { url: server.address })?
    print(http.read(answer)? ?? "none")
    let reader = async.start(fn() { http.read(answer) catch { _ -> "failed" } ?? "end" })
    let outcome = async.attempt(fn() {
        http.close(answer)
        1
    })
    match outcome {
        Mistake { message } -> print(message)
        Done -> print("closed")
    }
    print(async.wait(reader))
    http.close(answer)
    print(http.read(answer)? ?? "closed")
    PEP);
same('closing an answer that a piece reads', ["first\nAnother piece of work is reading this answer. Wait for it before `http.close`.\nsecond\nclosed\n", '', 0], [$output, $errors, $status]);

// The numbers in an answer, a server and a piece of work mean something to the running program. Written by hand they once
// closed an answer under its reader, ended the whole group of processes, and made a text of a number.
foreach ([
    "let answer = http.open(http.Call { url: \"http://127.0.0.1:1/\" })?\nprint(http.read(http.Response { stream: answer.stream })? ?? \"\")" => 'Only the library sets `stream` of `http.Response`, and the running program trusts what is in it. Leave it out.',
    "let answer = http.open(http.Call { url: \"http://127.0.0.1:1/\" })?\nlet mut other = http.text(\"\")\nother.stream = answer.stream" => 'Only the library sets `stream` of `http.Response`, and the running program trusts what is in it.',
    "let a = async.start(fn(): int { 42 })\nlet mut b = async.start(fn(): string { \"x\" })\nb.id = a.id" => 'Only the library sets `id` of `async.Task`, and the running program trusts what is in it.',
    "let mut raw = json.rawOf(1)\nraw.text = \"}\"" => 'Only the library sets `text` of `json.Raw`, and the running program trusts what is in it.',
    "let answer = http.open(http.Call { url: \"http://127.0.0.1:1/\" })?\nlet other: http.Response = json.read(\"{}\")?" => null,
] as $source => $said) {
    [$output, $errors, $status] = program($source);
    same('a number of the library by hand: ' . strtok($source, "\n"), $said === null ? [true, -1] : ["refused: {$said}", -1], [$said === null ? str_contains($errors, 'which only the library makes') : $errors, $status]);
}
// And one that keeps what another one has is still fine.
same('an answer with the fields of another', ["201 a\n", '', 0], program("let answer = http.Response { ...http.text(\"a\"), status: 201 }\nprint(\"{answer.status} {answer.body}\")"));

// Nothing else of the client is named: the files that the client needs were not taken along, and the compiler ended with a trace.
same('http.close alone', ["fine\n", '', 0], program("http.close(http.Response {})\nprint(\"fine\")"));
// A struct that only the library makes, under another name.
foreach ([
    "type Mine = async.Task<string>\nlet a = async.start(fn(): int { 42 })\nlet b = Mine { id: a.id }" => ['Only `async.start` makes an `async.Task`.', 'async.start(fn() { ... })'],
    "type Any<T> = async.Task<T>\nlet a = async.start(fn(): int { 42 })\nlet b: Any<string> = Any { id: a.id }" => ['Only `async.start` makes an `async.Task`.', 'async.start(fn() { ... })'],
    "type R = json.Raw\nlet r = R { text: \"x\" }" => ['Only `json.read` and `json.rawOf` make a `json.Raw`, so what is in it is always JSON.', 'json.rawOf(...)'],
    "type R = http.Response\nlet r = R { file: 3 }" => ['Only the library sets `file` of `http.Response`, and the running program trusts what is in it. Leave it out.', ''],
    'let p = test.Process {}' => ['Only `test.start` makes a `test.Process`.', 'test.start("script.pep")'],
] as $source => [$said, $proposal]) {
    same("made under another name: {$said} " . strlen($source), ['', "refused: {$said}", -1], program($source));
}
same('another name for a struct of the library that can be made', ["201\n", '', 0], program("type R = http.Response\nlet r = R { status: 201 }\nprint(r.status)"));
same('a task goes through a generic function', ["hi\nb\n7\n", '', 0], program("fn id<T>(x: T): T { x }\nfn both<T>(a: T, b: T): T { b }\nfn first<T>(xs: list<T>): T { xs[0] }\nprint(async.wait(id(async.start(fn(): string { \"hi\" }))))\nprint(async.wait(both(async.start(fn(): string { \"a\" }), async.start(fn(): string { \"b\" }))))\nprint(async.wait(first([async.start(fn(): int { 7 })])))"));
// An `http.Server` can be made by hand, for a server that another program started: then it has no processes. Numbers that are none do nothing.
same('http.stop with a number that is no process', ["before\nafter\n", '', 0], program("let server = http.start(fn(request) { http.text(\"\") })\nprint(\"before\")\nhttp.stop(http.Server { address: \"\", processes: [0, 1, -5, 4294967296, 4611686018427387904] })\nprint(\"after\")\nhttp.stop(server)"));
