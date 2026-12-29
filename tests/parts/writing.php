<?php

declare(strict_types=1);

// Files that are written piece by piece: file.create, file.put and file.finish.

require __DIR__ . '/../support.php';

$path = "{$directory}/out";
$pieces = $expected = '';
for ($i = 0; $i < 300; $i++) {
    // Around the size of the buffer, and mostly small.
    $length = mt_rand(0, 20) === 0 ? mt_rand(60_000, 140_000) : [0, 1, mt_rand(0, 3000), 65536, 65535][mt_rand(0, 40) === 0 ? mt_rand(3, 4) : mt_rand(0, 2)];
    $letter = chr(mt_rand(97, 122));
    $pieces .= "file.put(out, \"{$letter}\".repeat({$length}))?\n";
    $expected .= str_repeat($letter, $length);
}
file_put_contents($path, 'what was there before');
modes('all pieces, in their order', "let out = file.create(\"{$path}\")?\n{$pieces}file.finish(out)?\nfile.finish(out)?\nprint(crypto.sha256(file.read(\"{$path}\")?))", hash('sha256', $expected) . "\n");
modes('writers in lists and structs', <<<PEP
    struct Part { name: string, out: file.Writer }
    let mut parts: list<Part> = []
    for i in 0..5 { parts.push(Part { name: "{$directory}/part{i}", out: file.create("{$directory}/part{i}", "600")? }) }
    for i in 0..1000 { file.put(parts[i % 5].out, "{i}\\n")? }
    for part in parts { file.finish(part.out)? }
    for part in parts { print("{file.read(part.name)?.lines().map(fn(line) { line.toInt() ?? 0 }).sum()} {file.mode(part.name)?}") }
    PEP, implode('', array_map(static fn(int $i): string => array_sum(range($i, 999, 5)) . " 600\n", range(0, 4))));

// What nobody finishes is there at the end of the program, however that comes, but not after a mistake.
foreach (['' => 0, "\nprogram.exit(3)" => 3, "\nlet done = async.wait(async.start(fn() { time.sleep(0.01)\n 5 }))" => 0, "\nasync.start(fn() { time.sleep(0.01)\n 5 })\nprogram.exit(4)" => 4] as $end => $status) {
    @unlink($path);
    same('at the end' . strtok($end, '('), [['', '', $status], 'abc'], [program("let out = file.create(\"{$path}\")?\nfile.put(out, \"abc\")?{$end}"), @file_get_contents($path)]);
}
same('after a mistake in a script', [1, ''], [program("let out = file.create(\"{$path}\")?\nfile.put(out, \"abc\")?\nprint(1 / [0][0])")[2], file_get_contents($path)]);
$folder = files(['a.pep' => "test \"a\" {\nlet out = file.create(\"{$path}\")?\nfile.put(out, \"in a test\")?\n}\ntest \"b\" { assert file.read(\"{$path}\")? == \"in a test\"\nfile.put(file.create(\"{$path}\")?, \"b\")?\nreturn }\ntest \"c\" { assert file.read(\"{$path}\")? == \"b\" }"]);
same('at the end of a test', ["ok      a\nok      b\nok      c\n3 of 3 tests passed\n", '', 0], execute([(string) realpath(__DIR__ . '/../../bin/pep'), 'test', "{$folder}/a.pep"]));

// In an attempt: closed after a mistake, and else still open for who goes on, also from one in another.
same('attempts', ["1\nfirst\nfirst second third\n[]\n", '', 0], program(<<<PEP
    fn opened(): int { (file.list("/proc/self/fd") catch { _ -> [] }).len }
    let r1 = async.attempt(fn() { true })
    let before = opened()
    for i in 0..50 {
        let r2 = async.attempt(fn() {
            let out = file.create("{$path}")?
            file.put(out, "first")?
            print(1 / [0][0])
        })?
    }
    print(opened() - before + 1)
    print(file.read("{$path}")?)
    let outer = async.attempt(fn() {
        let inner = async.attempt(fn() {
            let out = file.create("{$path}")?
            file.put(out, "first ")?
            out
        })?
        match inner { Done { value } -> value, Mistake -> file.Writer { id: 0 } }
    })?
    match outer {
        Done { value } -> {
            file.put(value, "second ")?
            file.put(value, "third")?
            file.finish(value)?
        }
        Mistake { message } -> { print(message) }
    }
    print(file.read("{$path}")?)
    let left: list<string> = []
    print(json.write(left))
    PEP));

// What goes wrong.
foreach ([
    ["file.create(\"{$directory}/no/such\")?", 1, "file.Problem { path: {$directory}/no/such, problem: there is no such file }"],
    ["file.create(\"{$directory}\")?", 1, "file.Problem { path: {$directory}, problem: it is a directory }"],
    ["file.create(\"{$path}\", \"rw\")?", 1, '`rw` is no mode of a file. Write it like "600", which only the owner can read and write, or "644", which all can read.'],
    ["let out = file.create(\"{$path}\")?\nfile.finish(out)?\nfile.put(out, \"a\")?", 3, 'This file is closed, after `file.finish`, after a `file.put` that failed, or as the request that made it is over.'],
    ['file.put(file.Writer { id: 5 }, "a")?', 1, 'This file is closed, after `file.finish`, after a `file.put` that failed, or as the request that made it is over.'],
    ["let out = file.create(\"/dev/full\")?\nfile.put(out, \"a\")?\nfile.finish(out)?", 3, 'file.Problem { path: /dev/full, problem: the disk is full }'],
    ["let out = file.create(\"/dev/full\")?\nfile.put(out, \"a\".repeat(70000))?", 2, 'file.Problem { path: /dev/full, problem: the disk is full }'],
] as [$source, $line, $problem]) {
    [$output, $errors, $status] = program($source);
    same("writing: {$problem}", ['', 1, true], [$output, $status, str_starts_with($errors, "test.pep:{$line}:") && str_contains($errors, $problem) ?: $errors]);
}
same('not finished, on a full disk', ['', "`/dev/full` could not be written: the disk is full\n", 1], program("let out = file.create(\"/dev/full\")?\nfile.put(out, \"a\")?"));

// In a server each request has its own, and what it leaves open is there with the answer.
$folder = files(['a.pep' => <<<PEP
    fn handle(request: http.Request): http.Response {
        let out = file.create("{$directory}/" + request.path.slice(1)) catch { _ -> return http.Response { status: 404 } }
        file.put(out, request.path) catch { _ -> {} }
        async.wait(async.start(fn() { file.put(out, " piece") catch { _ -> {} }
            true }))
        let other = async.wait(async.start(fn() {
            let other = file.create("{$directory}/other") catch { _ -> file.Writer { id: 0 } }
            file.put(other, "other") catch { _ -> {} }
            other
        }))
        file.put(other, " goes on") catch { _ -> {} }
        if request.path == "/wrong" { print(1 / (request.body.len)) }
        http.text("ok")
    }
    test "in a server" {
        let server = http.start(handle)
        for i in 0..30 {
            assert http.get(server.address + "/r{i}")?.body == "ok"
            assert file.read("{$directory}/r{i}")? == "/r{i} piece"
            assert file.read("{$directory}/other")? == "other goes on"
            assert http.get(server.address + "/wrong")?.status == 500
            assert file.read("{$directory}/wrong")? == "/wrong piece"
        }
    }
    PEP]);
same('in a server', ["ok      in a server\n1 of 1 tests passed\n", '', 0], execute([(string) realpath(__DIR__ . '/../../bin/pep'), 'test', "{$folder}/a.pep"]));
