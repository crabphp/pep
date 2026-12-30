<?php

declare(strict_types=1);

// Tests, files, and what a program is started with.

use Pep\Compiler;

require __DIR__ . '/../support.php';

$pep = (string) realpath(__DIR__ . '/../../bin/pep');
/** @return array{string, string, int} */
$run = static function (string $command, string $source, string $arguments = '', string $input = '') use ($pep, $directory): array {
    file_put_contents("{$directory}/program.pep", $source);
    file_put_contents("{$directory}/input", $input);

    return execute("cd {$directory} && timeout 20 {$pep} {$command} program.pep {$arguments} < input");
};

// Files, in every mode of memory.
mkdir("{$directory}/more");
foreach (['b.txt' => 'b', 'a.txt' => 'a', 'é' => '', '.hidden' => ''] as $name => $text) {
    file_put_contents("{$directory}/more/{$name}", $text);
}
file_put_contents("{$directory}/bytes", "a\xFF");
file_put_contents("{$directory}/locked", 'no');
chmod("{$directory}/locked", 0o000);
$long = str_repeat("line \u{e9}\n", 50_000);
file_put_contents("{$directory}/long", $long);
same('delete a folder', ["the folder is not empty\nfalse\nthere is no such file\nsomething in the path is not a directory\n", '', 0], program(strtr(<<<'PEP'
    fn say(path: string) { file.deleteFolder(path) catch { file.Problem { problem } -> print(problem) } }
    file.makeFolder("DIR/gone/below")?
    say("DIR/gone")
    file.deleteFolder("DIR/gone/below")?
    file.deleteFolder("DIR/gone")?
    print(file.exists("DIR/gone"))
    say("DIR/gone")
    file.write("DIR/plain", "")?
    say("DIR/plain")
    file.delete("DIR/plain")?
    PEP, ['DIR' => $directory])));
$source = <<<'PEP'
    fn say(path: string): string { file.read(path) catch { file.Problem { problem } -> problem } }
    let mut text = ""
    for i in 0..3 {
        file.write("DIR/new", "n{i}\n")?
        file.append("DIR/new", text)?
        text = file.read("DIR/new")? + "+"
    }
    print(text)
    print("{file.exists("DIR/new")} {file.exists("DIR/nothing")} {file.exists("DIR/more")}")
    file.delete("DIR/new")?
    for name in ["new", "", "bytes", "locked", "long/x"] { print(say("DIR/" + name)) }
    let mut name = "x"
    while name.len < 300 { name += name }
    print(say("DIR/" + name))
    print(file.list("DIR/more")?.join(" "))
    print((file.list("DIR/bytes") catch { file.Problem { problem } -> [problem] })[0])
    file.write("DIR/none/x", "") catch { file.Problem { problem } -> print(problem) }
    file.write("/dev/full", "x") catch { file.Problem { path, problem } -> print(path + ": " + problem) }
    file.delete("DIR/nothing") catch { _ -> print("not deleted") }
    let mut all = file.read("DIR/long")?
    all += all
    file.write("DIR/long2", all)?
    print("{all.len} {file.read("DIR/long2")?.split("\n").len}")
    PEP;
$expected = <<<'TEXT'
    n2
    n1
    n0
    +++
    true false true
    there is no such file
    it is a directory
    a�
    this program may not do that
    something in the path is not a directory
    the name is too long
    .hidden a.txt b.txt é
    something in the path is not a directory
    there is no such file
    /dev/full: the disk is full
    not deleted
    800000 100001

    TEXT;
modes('files', str_replace('DIR', $directory, $source), $expected);
// A part of a file, in every mode of memory, and of a large one, which is never read as a whole.
file_put_contents("{$directory}/digits", '0123456789');
file_put_contents("{$directory}/parts", $random = random_bytes(3_000_000));
posix_mkfifo("{$directory}/pipe", 0o600);
$sparse = fopen("{$directory}/sparse", 'w');
fwrite($sparse, "\x89PNG\r\n\x1a\nthe start");
ftruncate($sparse, 1 << 30);
fclose($sparse);
modes('parts of a file', strtr(<<<'PEP'
    fn part(name: string, from: int, length: int): string { file.part(name, from, length) catch { file.Problem { problem } -> problem } }
    print([part("DIR/digits", 0, 4), part("DIR/digits", 8, 4), part("DIR/digits", 9, 1), part("DIR/digits", 10, 1), part("DIR/digits", int.max, int.max), part("DIR/digits", 3, 0), part("DIR/digits", 2, int.max)].join("|"))
    for name in ["DIR", "DIR/nowhere", "DIR/pipe", ""] { print(part(name, 0, 5)) }
    print(crypto.sha256(part("DIR/parts", 1234, 2500000)))
    print(crypto.sha256(part("DIR/parts", 1000001, int.max)))
    PEP, ['DIR' => $directory]), "0123|89|9||||23456789\nit is a directory\nthere is no such file\nit is no file with an end, but a device or a pipe\nthere is no such file\n"
    . hash('sha256', substr($random, 1234, 2_500_000)) . "\n" . hash('sha256', substr($random, 1_000_001)) . "\n");
$guest = 0;
[$output, $errors, $status] = program(strtr(<<<'PEP'
    print(file.part("DIR/sparse", 0, 8)?.hex())
    print(file.part("DIR/sparse", 1, 3)?)
    print(file.part("DIR/sparse", file.size("DIR/sparse")? - 5, 12)?.len)
    for line in file.read("/proc/self/status")?.lines() { if line.startsWith("VmHWM") { print(line.slice(6).trim().split(" ")[0]) } }
    PEP, ['DIR' => $directory]), guest: $guest);
$lines = explode("\n", $output);
same('the start of a file of 1 GB', ['89504e470d0a1a0a', 'PNG', '5', true], [$lines[0], $lines[1] ?? $errors, $lines[2] ?? null, ($guest ?: (int) ($lines[3] ?? 99_999)) < 400 ?: $output]);
unlink("{$directory}/sparse");
foreach (['-3, 5' => '`file.part` counts from the start of the file, where the first byte is 0, and got -3. For the last 12 bytes write `file.part(path, file.size(path)? - 12, 12)`.', '0, -1' => '`file.part` gives so many bytes, 0 or more, and got -1. Write it like `file.part(path, 0, 12)`.'] as $values => $message) {
    same("a part {$values}", ['', "test.pep:1:7  {$message}\n", 1], program("print(file.part(\"{$directory}/digits\", {$values})?)"));
}
// The same of an upload, here one that a test makes up, in memory and in a file.
$made = 'http.Upload { name: "f", file: "a", body: "0123456789" }';
modes('parts of an upload', strtr(<<<'PEP'
    fn part(upload: http.Upload, from: int, length: int): string { http.part(upload, from, length) catch { file.Problem { problem } -> problem } }
    for upload in [MADE, http.Upload { name: "f", file: "a", body: "", path: "DIR/digits" }] {
        print([part(upload, 0, 4), part(upload, 8, 4), part(upload, 9, 1), part(upload, 10, 1), part(upload, int.max, int.max), part(upload, 3, 0), part(upload, 2, int.max)].join("|"))
    }
    print(part(http.Upload { name: "f", file: "a", body: "", path: "DIR/nowhere" }, 0, 5))
    PEP, ['DIR' => $directory, 'MADE' => $made]), "0123|89|9||||23456789\n0123|89|9||||23456789\nthere is no such file\n");
foreach (['-3, 5' => '`http.part` counts from the start of the file, where the first byte is 0, and got -3. For the last 12 bytes write `http.part(upload, upload.size - 12, 12)`.', '0, -1' => '`http.part` gives so many bytes, 0 or more, and got -1. Write it like `http.part(upload, 0, 12)`.'] as $values => $message) {
    same("a part {$values} of an upload", ['', "test.pep:1:7  {$message}\n", 1], program("print(http.part({$made}, {$values})?)"));
}
same('what was written is there', md5($long . $long), md5_file("{$directory}/long2"));
same('others may read a new file, as the umask says', 0o666 & ~umask(), fileperms("{$directory}/long2") & 0o777);
array_map(unlink(...), glob("{$directory}/more/{,.}[!.]*", GLOB_BRACE) ?: []);
rmdir("{$directory}/more");

// What a program is started with, and how it ends.
$source = <<<'PEP'
    let args = program.args()
    print("{args.len} " + args.join("|"))
    print((program.env("PEP_ONE") ?? "none") + (program.env("PEP_NONE") ?? "none") + (program.env("PEP_EMPTY") ?? "none") + (program.env("PEP_ON") ?? "none"))
    let text = program.input()
    print("{text.len} " + (text.split("\n").get(1) ?? "-"))
    if args.len == 0 { program.exit(7) }
    PEP;
putenv('PEP_ONE=1=é');
putenv('PEP_EMPTY=');
same('arguments', ["3 a b||é\n1=énonenone\n7 two\n", '', 0], $run('run', $source, "'a b' '' é", "one\ntwo"));
same('no arguments', ["0 \n1=énonenone\n0 -\n", '', 7], $run('run', $source));
same('long input', ["1 x\n1=énonenone\n400003 é\n", '', 0], $run('run', $source, 'x', str_repeat('x', 400_000) . "\né"));
putenv("PEP_ONE=\xFF");
same('any bytes come in as they are', ["2 x|\xFE\n\xFFnonenone\n5 \0\xFD\n", '', 0], $run('run', $source, "x '\xFE'", "a\xC3\n\0\xFD"));

// What is there: folders, links, and links that lead to themselves.
mkdir("{$directory}/tree/sub", 0o700, true);
file_put_contents("{$directory}/tree/five", 'fifth');
file_put_contents("{$directory}/tree/none", '');
symlink('..', "{$directory}/tree/sub/up");
symlink('five', "{$directory}/tree/to");
symlink('nowhere', "{$directory}/tree/lost");
symlink('round', "{$directory}/tree/round");
$source = <<<'PEP'
    fn size(path: string): string {
        let bytes = file.size(path) catch { file.Problem { problem } -> return problem }
        "{bytes}"
    }
    for name in [".", "sub", "sub/up", "five", "to", "none", "lost", "round", "nothing", "five/x", ""] {
        let path = if name == "" { "" } else { "tree/" + name }
        print("{name}: {file.isFolder(path)} {file.isLink(path)} {file.exists(path)} {size(path)}")
    }
    // Every folder once, as links are left out.
    fn below(folder: string): list<string> {
        let mut found: list<string> = []
        for name in file.list(folder) catch { _ -> return [] } {
            let path = folder + "/" + name
            if file.isLink(path) { continue }
            if file.isFolder(path) { found += below(path) } else { found.push(path) }
        }
        found
    }
    print(below("tree").join(" "))
    let mut kept = ""
    for i in 0..1000 { if file.isFolder("tree") { kept = "{i} {file.size("tree/five")?}" } }
    print(kept)
    PEP;
same('what is there', [<<<'TEXT'
    .: true false true it is a directory
    sub: true false true it is a directory
    sub/up: true true true it is a directory
    five: false false true 5
    to: false true true 5
    none: false false true 0
    lost: false true false there is no such file
    round: false true false a link in the path leads back to itself, or there are too many
    nothing: false false false there is no such file
    five/x: false false false something in the path is not a directory
    : false false false there is no such file
    tree/five tree/none
    999 5

    TEXT, '', 0], $run('run', $source));

// Standard error: any bytes, after what was printed before it, and nothing happens when nobody reads it.
$source = "print(1)\nprogram.warn(\"\")\nprogram.warn(\"a\" + [255].fromBytes() + \" b\")\nprogram.warn(\"long\".repeat(10000))\nprint(2)";
same('lines to standard error', ["1\n2\n", "\na\xFF b\n" . str_repeat('long', 10_000) . "\n", 0], $run('run', $source));
$source = "print(1)\nprogram.warn(\"out\")\nprint(2)";
$run('check', $source);
same('in order', "1\nout\n2\n", execute("cd {$directory} && {$pep} run program.pep 2>&1")[0]);
same('that nobody reads', ["1\n2\n", 0], array_values(array_diff_key(execute("cd {$directory} && {$pep} run program.pep 2>&-"), [1 => 0])));

// Tests.
$source = <<<'PEP'
    error Few { left: int }
    fn take(stock: int, count: int): int fails Few {
        if count > stock { fail Few { left: stock } }
        stock - count
    }
    fn deep(n: int): int { deep(n + 1) + 1 }
    print("the script")
    let outside = 1

    test "takes" {
        assert take(5, 2)? == 3
        let left = take(1, 2) catch { Few { left } -> left }
        assert left == 1 && left != 2
    }
    test "numbers" { assert take(5, 2)? > 3 }
    test "texts" {
        let mut text = "a"
        text += "b"
        assert text == "a" + "\"c"
    }
    test "truth" { assert !(1 == 1) }
    test "a failure" { print(take(1, 2)?) }
    test "a mistake" { assert [1][1] == 1 }
    test "deep" { print(deep(0)) }
    test "prints" { print("hello") }
    test "exits" { program.exit(4) }
    test "a request" {
        assert handle(http.Request { path: "/x" }).body == "/x"
    }
    fn handle(request: http.Request): http.Response { http.text(request.path) }
    PEP;
$shown = <<<'TEXT'
    ok      takes
    FAILED  numbers
    FAILED  texts
    FAILED  truth
    FAILED  a failure
    FAILED  a mistake
    FAILED  deep
    hello
    ok      prints
    FAILED  exits
    ok      a request
    3 of 10 tests passed

    TEXT;
$said = <<<'TEXT'
    program.pep:15:18  This is not so: 3 > 3
    program.pep:19:5  This is not so: "ab" == "a"c"
    program.pep:21:16  This is not so
    program.pep:22:36  Few { left: 1 }
    program.pep:23:30  There is no place 1 in this list, whose `len` is 1.
    program.pep:6:4  Too many calls inside each other.

    TEXT;
same('tests', [$shown, $said, 1], $run('test', $source));
same('run leaves tests out', ["the script\n", '', 0], $run('run', $source));
same('all pass', ["ok      one\n1 of 1 tests passed\n", '', 0], $run('test', 'test "one" { assert 1 < 2 }'));
same('no tests', ["There are no tests in this file. Write one: test \"adds\" { assert 1 + 1 == 2 }\n", '', 1], $run('test', 'print(1)'));
same('assert in the script', ['', "program.pep:2:1  This is not so: 1 == 2\n", 1], $run('run', "let a = 1\nassert a == 2"));

// Order. PHP compares texts by their bytes as well.
$texts = [];
for ($i = 0; $i < 700; $i++) {
    $texts[] = substr(str_repeat(['a', 'b', 'é', 'ab', '0'][mt_rand(0, 4)], 20), 0, mt_rand(0, 9) * 2) . ['', 'a', 'z', 'Z', ' '][mt_rand(0, 4)];
}
$sorted = $texts;
sort($sorted, SORT_STRING);
$numbers = array_map(static fn(): int => [mt_rand(-9, 9), mt_rand(), -mt_rand(), PHP_INT_MIN, PHP_INT_MAX][mt_rand(0, 4)], range(1, 777));
$ordered = $numbers;
sort($ordered);
$source = 'let mut texts: list<string> = [' . implode(', ', array_map(static fn(string $t): string => "\"{$t}\"", $texts)) . "]\n"
    . 'let numbers = [' . implode(', ', $numbers) . "]\n"
    . "let sorted = texts.sorted()\ntexts[0] = \"changed\"\ntexts = []\nprint(json.write(sorted))\nprint(json.write(numbers.sorted()))\nlet none1: list<int> = []\nprint(none1.sorted().len + [1].sorted().len)\n";
modes('sorted', $source, json_encode($sorted, JSON_UNESCAPED_UNICODE) . "\n" . json_encode($ordered) . "\n1\n");
$source = $expected = '';
for ($i = 0; $i < 300; $i++) {
    [$a, $b] = [$texts[mt_rand(0, 699)], $texts[mt_rand(0, 699)]];
    foreach (['<' => strcmp($a, $b) < 0, '<=' => strcmp($a, $b) <= 0, '>' => strcmp($a, $b) > 0, '>=' => strcmp($a, $b) >= 0, '==' => $a === $b] as $sign => $is) {
        $source .= "print(\"{$a}\" {$sign} \"{$b}\")\nif \"{$a}\" {$sign} \"{$b}\" { print(1) }\n";
        $expected .= $is ? "true\n1\n" : "false\n";
    }
}
same('order of texts', [$expected, '', 0], program($source));

// The script may end in a loop without an end, or in a failure. What the library and the program declare comes after it.
$loop = "let mut n = 0\nwhile true { n += 1\n if n == 3 { print(time.now() > 0)\n program.exit(n) } }";
foreach ([
    'a loop' => [$loop, "true\n", '', 3],
    'a loop before all declarations' => ["{$loop}\nfn f(): S { S { a: E.A } }\nstruct S { a: E }\nenum E { A }\nerror Bad\ntest \"f\" { f() }", "true\n", '', 3],
    'a loop that uses what comes after it' => ["while true { print(f())\n program.exit(4) }\nfn f(): int { time.now() * 0 }", "0\n", '', 4],
    'a loop in a function that never returns' => ["fn serve(): int { {$loop} }\nprint(serve())", "true\n", '', 3],
    'exit' => ["print(\"a\")\nprogram.exit(5)", "a\n", '', 5],
    'exit before a declaration' => ["program.exit(f())\nfn f(): int { 6 }", '', '', 6],
    'a failure' => ["error Bad { at: bool }\nfail Bad { at: time.now() > 0 }\nfn f() { }", '', "test.pep:2:1  Bad { at: true }\n", 1],
] as $name => [$source, $output, $errors, $status]) {
    same("a script that ends in {$name}", [$output, $errors, $status], program($source));
}
same('a test after a loop', ["ok      f\n1 of 1 tests passed\n", '', 0], execute([PHP_BINARY, '-n', __DIR__ . '/../../bin/pep', 'test', files(['a.pep' => "{$loop}\ntest \"f\" { assert f() == 1 }\nfn f(): int { 1 }"]) . '/a.pep']));

foreach ([
    "while true { let now = time.now() }\nfn f() { }\nprint(1)\nprint(2)" => '3:1 This is never reached.',
    "error Bad\nfail Bad\nstruct S { }\nprint(time.now())" => '4:1 This is never reached.',
    "fn f(): int { return time.now()\n print(1) }" => '2:2 This is never reached.',
    "fn f() { return\n fn g() { } }" => '2:5 A function cannot be inside another block. Move it to the top level.',
    'file.read("x")' => '1:1 `file.read` can fail with `file.Problem`. Pass that on with `?`, or handle it with `catch`. Write: file.read(...)?',
    'let file = 1' => '',
    "let a = 1\ntest \"x\" { assert a == 1 }" => '2:19 A test does not see `a`: it runs without the script. Make what it needs in the test, or make it a `const`, which every function sees. Write: const a = 1',
    'if true { test "x" { } }' => '1:16 A test cannot be inside another block. Move it to the top level.',
    'test "a{(1)}" { }' => '1:6 The name of a test is a plain text. Write: test "adds two numbers" {',
    'assert 1' => '1:8 An `assert` needs a `bool`, and this is an `int`.',
    'let test = 1' => '',
    "let mut l = [2, 1]\nl.sort()" => '2:3 A list is not sorted where it is. `sorted` gives a new one. Write: l.sorted()',
    'print("a" < 1)' => '1:13 `<` needs a `string`, and this is an `int`. Write: "1"',
    'print([true].sorted())' => '1:14 A `list<bool>` has no `sorted(...)`. Write: (...).sorted(fn(a, b) { ... })',
] as $source => $expected) {
    same("refuse {$source}", $expected, implode(' + ', array_map(
        static fn(Pep\Problem $p): string => "{$p->position->line}:{$p->position->column} {$p->getMessage()}" . ($p->write === null ? '' : " Write: {$p->write}"),
        (new Compiler($source, 'test.pep'))->check(),
    )));
}
