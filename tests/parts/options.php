<?php

declare(strict_types=1);

// The options of a command as a struct, with program.options and program.readOptions.

require __DIR__ . '/../support.php';

$struct = <<<'PEP'
    enum State { Open = "open", InWork = "in work" }
    struct Given { tag: string?, done: bool = false, top: int = 10, where: list<string> = [], color: bool = true, dryRun: bool, share: float?, state: State?, n: list<int>, title: string = "none" }
    fn show(args: list<string>, use: string = "") {
        let read: program.Options<Given> = program.readOptions(args, use)
        print(json.write(read.value) + " " + json.write(read.words) + " {read.help} " + json.write(read.problems))
    }

    PEP;
$value = static fn(array $other = []): string => json_encode($other + ['tag' => null, 'done' => false, 'top' => 10, 'where' => [], 'color' => true, 'dryRun' => false, 'share' => null, 'state' => null, 'n' => [], 'title' => 'none']);
$sorted = static function (string $json): array {
    $all = json_decode($json, true);
    ksort($all);

    return $all;
};
foreach ([
    ['[]', [], [], false, []],
    ['["a", "--tag", "x y", "b", "--done"]', ['tag' => 'x y', 'done' => true], ['a', 'b'], false, []],
    // Empty is a text like any other. `none` is only what was left out.
    ['["--tag=", "--title=", "--where="]', ['tag' => '', 'title' => '', 'where' => ['']], [], false, []],
    ['["--tag", "", "--title", ""]', ['tag' => '', 'title' => ''], [], false, []],
    ['["--tag=x", "--tag="]', ['tag' => ''], [], false, []],
    ['["--tag=a=b", "--where", "-x", "--where", "", "--top", "-5"]', ['tag' => 'a=b', 'where' => ['-x', ''], 'top' => -5], [], false, []],
    // Of one that is there twice the last counts, also when the first is wrong.
    ['["--top", "x", "--top=7"]', ['top' => 7], [], false, []],
    ['["--no-color", "--dry-run", "--no-done", "-n", "1", "-n=2"]', ['color' => false, 'dryRun' => true, 'n' => [1, 2]], [], false, []],
    ['["-", "-5", "-.5", "", "--", "--tag", "--"]', [], ['-', '-5', '-.5', '', '--tag', '--'], false, []],
    ['["--share", "1.5", "--state", "in work"]', ['share' => 1.5, 'state' => 'in work'], [], false, []],
    ['["--help", "--top", "x"]', [], [], true, ['--top needs a whole number, and got "x".']],
    ['["-h"]', [], [], true, []],
    ['["--top", "9223372036854775808", "--share=1,5", "--state", "Open", "-n", "1", "-n", "z"]', ['n' => [1, 0]], [], false, [
        '--top is too large a number, and got "9223372036854775808".', '--share needs a number, and got "1,5".', '--state needs one of open, in work, and got "Open".', '-n needs a whole number, and got "z".',
    ]],
    ['["--top="]', [], [], false, ['--top needs a whole number, and got "".']],
    ['["--state="]', [], [], false, ['--state needs one of open, in work, and got "".']],
    ['["--tag"]', [], [], false, ['--tag needs a value.']],
    ['["--tag", "--done"]', ['done' => true], [], false, ['--tag needs a value.']],
    ['["--top", "4", "--top", ""]', [], [], false, ['--top needs a whole number, and got "".']],
    ['["--top", "4", "--top"]', [], [], false, ['--top needs a value.']],
    ['["--help=yes"]', [], [], false, ['--help takes no value.']],
    ['["--done", "--done=no"]', [], [], false, ['--done takes no value.']],
    ['["--done=yes", "--no-top"]', [], [], false, ['--done takes no value.', 'There is no --no-top.']],
    ['["--colour", "--tga", "--dryrun", "--whe", "-t", "--Done", "-n5", "--x", "---"]', [], [], false, [
        'There is no --colour. Did you mean --color?', 'There is no --tga. Did you mean --tag?', 'There is no --dryrun. Did you mean --dry-run?', 'There is no --whe. Did you mean --where?', 'There is no -t. Did you mean --tag?',
        'There is no --Done. Did you mean --done?', 'There is no -n5. Did you mean -n?', 'There is no --x.', 'There is no ---.',
    ]],
    ['["--where=" + [255].fromBytes()]', ['where' => ['']], [], false, ['--where is not valid UTF-8.']],
    // How many words there may be.
    ['["a"], "x list"', [], ['a'], false, ['There is no place for "a".']],
    ['["a"], "x show ID"', [], ['a'], false, []],
    ['[], "x show ID"', [], [], false, ['ID is missing.']],
    ['["a", "b"], "x show ID"', [], ['a', 'b'], false, ['There is no place for "b".']],
    ['[], "x show [ID]"', [], [], false, []],
    ['["a", "b"], "x show [ID]"', [], ['a', 'b'], false, ['There is no place for "b".']],
    ['[], "x rm ID..."', [], [], false, ['ID is missing.']],
    ['["a", "b", "c"], "x rm ID..."', [], ['a', 'b', 'c'], false, []],
    ['["a", "b", "c"], "x rm [ID]..."', [], ['a', 'b', 'c'], false, []],
    ['["a"], "x cp FROM... TO"', [], ['a'], false, ['TO is missing.']],
    ['["a", "b"], "x FILE count|sum"', [], ['a', 'b'], false, []],
    ['["a", "b"], "x FILE to"', [], ['a', 'b'], false, []],
    ['["--tpo", "5"], "x"', [], ['5'], false, ['There is no --tpo. Did you mean --top?']],
] as [$args, $other, $words, $help, $problems]) {
    [$output, $errors, $status] = program("{$struct}show({$args})");
    $lines = preg_match('/^(\{.*\}) (\[.*\]) (true|false) (\[.*\])\n$/s', $output, $found) === 1 ? $found : [];
    same("options {$args}", [$sorted($value($other)), $words, $help, $problems, '', 0], [$sorted($lines[1] ?? '[]'), json_decode($lines[2] ?? '', true), ($lines[3] ?? '') === 'true', json_decode($lines[4] ?? '', true), $errors, $status]);
}

// The same struct from a query, where an empty field is one that nobody has filled in, and from CSV.
same('options, a query and CSV', ["{\"a\":\"\",\"b\":\"\"} {\"a\":null,\"b\":\"\"} {\"a\":null,\"b\":\"\"} {\"a\":\"x\",\"b\":\"y\"}\n", '', 0], program(<<<'PEP'
    struct Two { a: string?, b: string = "d" }
    let given: program.Options<Two> = program.readOptions(["-a=", "-b="])
    let asked: json.Read<Two> = http.readValues("a=&b=")
    let row: Two = csv.read(",", ["a", "b"])?
    let full: Two = csv.read("x,y", ["a", "b"])?
    print([given.value, asked.value, row, full].map(fn(two) { json.write(two) }).join(" "))
    PEP));

// The end of a command that was used wrongly.
$source = <<<'PEP'
    struct Given { title: string, top: int = 10, state: list<string>, color: bool = true, help: bool = false }
    struct Plain { v: bool = false }
    match program.args().first() ?? "" {
        "a" -> {
            let given: program.Options<Given> = program.options(program.args().slice(1), "x a FILE")
            print(json.write(given.value) + given.words[0])
        }
        "b" -> {
            let given: program.Options<Plain> = program.options(program.args().slice(1), "x b")
            print("{given.value.v}")
        }
        _ -> program.wrongUse("", "x a FILE\nx b")
    }
    PEP;
file_put_contents("{$directory}/x.pep", $source);
$pep = (string) realpath(__DIR__ . '/../../bin/pep');
same('build', ['', '', 0], execute([$pep, 'build', "{$directory}/x.pep"]));
$usage = "Usage: x a FILE --title TEXT [--top NUMBER] [--state TEXT]... [--no-color] [--help]\n";
foreach ([
    [['a', 'f', '--title', 'T'], ["{\"title\":\"T\",\"top\":10,\"state\":[],\"color\":true,\"help\":false}f\n", '', 0]],
    [['a', '--top=x'], ['', "--title is missing.\n--top needs a whole number, and got \"x\".\nFILE is missing.\n{$usage}", 2]],
    // The field `help` is the program's own.
    [['a', 'f', '--title', 'T', '--help'], ["{\"title\":\"T\",\"top\":10,\"state\":[],\"color\":true,\"help\":true}f\n", '', 0]],
    [['b', '-v'], ["true\n", '', 0]],
    [['b', '--x', '--help'], ["Usage: x b [-v]\n", '', 0]],
    [[], ['', "Usage: x a FILE\n       x b\n", 2]],
] as [$args, $expected]) {
    same('x ' . implode(' ', $args), $expected, execute(["{$directory}/x", ...$args]));
}
// An option of one letter has one `-`, and its `--no-` is what the usage says.
same('--no- of one letter', ["x [--no-v] [--no-long] | false true | true false | There is no --no-w.\n", '', 0], program(<<<'PEP'
    struct Both { v: bool = true, long: bool = true }
    let a: program.Options<Both> = program.readOptions(["--no-v"], "x")
    let b: program.Options<Both> = program.readOptions(["--no-long", "-v"], "x")
    let c: program.Options<Both> = program.readOptions(["--no-w"], "x")
    print("{a.usage} {a.problems.join(";")}| {a.value.v} {a.value.long} | {b.value.v} {b.value.long} | {c.problems.join(";")}")
    PEP));
same('wrongUse gives any value', ['', "No.\nUsage: x\n", 2], program("fn f(n: int?): int { n ?? program.wrongUse(\"No.\", \"x\") }\nprint(f(none))"));

modes('options and memory', <<<'PEP'
    enum State { New, Done = "done" }
    struct F { tag: string, all: list<string> = ["d"], n: list<int>?, state: State?, most: int? }
    fn any<T>(args: list<string>): program.Options<T> { program.readOptions(args, "x") }
    let mut kept: list<program.Options<F>> = []
    for i in 0..40 {
        let mut args = ["--tag", "a{i}", "--most={i}", "w{i}"]
        for j in 0..i { args += ["--all", "b{j}", "-n", if j % 2 == 0 { "x{j}" } else { "{j}" }] }
        kept.push(any(args))
    }
    let last = kept[3]
    let many = kept[39]
    kept = []
    print(json.write(last.value) + last.problems.join(" ") + last.words.join(","))
    print("{many.value.all[38]} {(many.value.n ?? []).len} {many.problems.len}")
    PEP, "{\"tag\":\"a3\",\"all\":[\"b0\",\"b1\",\"b2\"],\"n\":[0,1,0],\"state\":null,\"most\":3}-n needs a whole number, and got \"x0\". -n needs a whole number, and got \"x2\". There is no place for \"w3\".w3\nb38 39 21\n");
