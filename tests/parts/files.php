<?php

declare(strict_types=1);

// Tests, files, and what a program is started with.

use Ceb\Compiler;

require __DIR__ . '/../support.php';

$ceb = (string) realpath(__DIR__ . '/../../bin/ceb');
/** @return array{string, string, int} */
$run = static function (string $command, string $source, string $arguments = '', string $input = '') use ($ceb, $directory): array {
    file_put_contents("{$directory}/program.ceb", $source);
    file_put_contents("{$directory}/input", $input);

    return execute("cd {$directory} && timeout 20 {$ceb} {$command} program.ceb {$arguments} < input");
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
$source = <<<'CEB'
    fn say(path: string): string { file.read(path) catch { file.Problem { problem } -> problem } }
    var text = ""
    for i in 0..3 {
        file.write("DIR/new", "n{i}\n")?
        file.append("DIR/new", text)?
        text = file.read("DIR/new")? + "+"
    }
    print(text)
    print("{file.exists("DIR/new")} {file.exists("DIR/nothing")} {file.exists("DIR/more")}")
    file.delete("DIR/new")?
    for name in ["new", "", "bytes", "locked", "long/x"] { print(say("DIR/" + name)) }
    var name = "x"
    while name.len < 300 { name += name }
    print(say("DIR/" + name))
    print(file.list("DIR/more")?.join(" "))
    print((file.list("DIR/bytes") catch { file.Problem { problem } -> [problem] })[0])
    file.write("DIR/none/x", "") catch { file.Problem { problem } -> print(problem) }
    file.write("/dev/full", "x") catch { file.Problem { path, problem } -> print(path + ": " + problem) }
    file.delete("DIR/nothing") catch { _ -> print("not deleted") }
    var all = file.read("DIR/long")?
    all += all
    file.write("DIR/long2", all)?
    print("{all.len} {file.read("DIR/long2")?.split("\n").len}")
    CEB;
$expected = <<<'TEXT'
    n2
    n1
    n0
    +++
    true false true
    there is no such file
    it is a directory
    it is not UTF-8 text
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
same('what was written is there', md5($long . $long), md5_file("{$directory}/long2"));
same('others may read a new file, as the umask says', 0o666 & ~umask(), fileperms("{$directory}/long2") & 0o777);
array_map(unlink(...), glob("{$directory}/more/{,.}[!.]*", GLOB_BRACE) ?: []);
rmdir("{$directory}/more");

// What a program is started with, and how it ends.
$source = <<<'CEB'
    let args = program.args()
    print("{args.len} " + args.join("|"))
    print((program.env("CEB_ONE") ?? "none") + (program.env("CEB_NONE") ?? "none") + (program.env("CEB_EMPTY") ?? "none") + (program.env("CEB_ON") ?? "none"))
    let text = program.input()
    print("{text.len} " + (text.split("\n").get(1) ?? "-"))
    if args.len == 0 { program.exit(7) }
    CEB;
putenv('CEB_ONE=1=é');
putenv('CEB_EMPTY=');
same('arguments', ["3 a b||é\n1=énonenone\n7 two\n", '', 0], $run('run', $source, "'a b' '' é", "one\ntwo"));
same('no arguments', ["0 \n1=énonenone\n0 -\n", '', 7], $run('run', $source));
same('long input', ["1 x\n1=énonenone\n400003 é\n", '', 0], $run('run', $source, 'x', str_repeat('x', 400_000) . "\né"));
same('input that is no text', "What came in is not UTF-8 text.\n", $run('run', $source, 'x', "\xFF")[1]);
same('an argument that is no text', "Argument 2 of the program is not UTF-8 text.\n", $run('run', $source, "x '\xFF'")[1]);

// Tests.
$source = <<<'CEB'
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
        var text = "a"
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
    CEB;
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
    program.ceb:15:18  This is not so: 3 > 3
    program.ceb:19:5  This is not so: "ab" == "a"c"
    program.ceb:21:16  This is not so
    program.ceb:22:36  Few { left: 1 }
    program.ceb:23:30  There is no such place in this list.
    program.ceb:6:4  Too many calls inside each other.

    TEXT;
same('tests', [$shown, $said, 1], $run('test', $source));
same('run leaves tests out', ["the script\n", '', 0], $run('run', $source));
same('all pass', ["ok      one\n1 of 1 tests passed\n", '', 0], $run('test', 'test "one" { assert 1 < 2 }'));
same('no tests', ["There are no tests in this file. Write one: test \"adds\" { assert 1 + 1 == 2 }\n", '', 1], $run('test', 'print(1)'));
same('assert in the script', ['', "program.ceb:2:1  This is not so: 1 == 2\n", 1], $run('run', "let a = 1\nassert a == 2"));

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
$source = 'var texts: list<string> = [' . implode(', ', array_map(static fn(string $t): string => "\"{$t}\"", $texts)) . "]\n"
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

foreach ([
    'file.read("x")' => '1:1 `file.read` can fail with `file.Problem`. Pass that on with `?`, or handle it with `catch`. Write: file.read(...)?',
    'let file = 1' => '1:5 `file` is a part of the standard library. Choose another name.',
    "let a = 1\ntest \"x\" { assert a == 1 }" => '2:19 A test does not see `a`: it runs without the script. Make what it needs in the test.',
    'if true { test "x" { } }' => '1:16 A test cannot be inside another block. Move it to the top level.',
    'test "a{1}" { }' => '1:6 The name of a test is a plain text. Write: test "adds two numbers" {',
    'assert 1' => '1:8 An `assert` needs a `bool`, and this is an `int`.',
    'let test = 1' => '',
    "var l = [2, 1]\nl.sort()" => '2:3 A list is not sorted where it is. `sorted` gives a new one. Write: l.sorted()',
    'print("a" < 1)' => '1:13 `<` needs a `string`, and this is an `int`. Write: "{...}"',
    'print([true].sorted())' => '1:14 A `list<bool>` has no `sorted(...)`.',
] as $source => $expected) {
    same("refuse {$source}", $expected, implode(' + ', array_map(
        static fn(Ceb\Problem $p): string => "{$p->position->line}:{$p->position->column} {$p->getMessage()}" . ($p->write === null ? '' : " Write: {$p->write}"),
        (new Compiler($source, 'test.ceb'))->check(),
    )));
}
