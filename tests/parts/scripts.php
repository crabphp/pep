<?php

declare(strict_types=1);

// test.run: the script of a file, run by its tests.

require __DIR__ . '/../support.php';

$pep = (string) realpath(__DIR__ . '/../../bin/pep');
$with = static fn(string $word): array => array_values(array_filter(glob('/proc/[0-9]*/cmdline') ?: [], static fn(string $file): bool => str_contains((string) @file_get_contents($file), $word)));

$source = <<<'PEP'
    use "lib/words"
    error Bad { what: string }
    const usage = "Usage: greet NAME"
    fn check(name: string) fails Bad { if name == "bad" { fail Bad { what: name } } }

    let args = program.args()
    let mut greeting = program.env("GREETING") ?? "Hello"
    let name = args.first() ?? {
        program.warn(usage)
        program.exit(2)
    }
    check(name)?
    if name == "zero" { print(1 / (args.len - 1)) }
    if name == "in" { print(program.input().len) }
    if name == "line" { while true { print(program.line() ?? break) } }
    if name == "hash" { print(crypto.hashPassword("a").slice(0, 7)) }
    if name == "deep" { print(words.deep(0)) }
    greeting += ", "
    print(greeting + args.join("|"))

    test "wrong use" {
        let result = test.run()
        assert result.status == 2
        assert result.output == ""
        assert result.errors == usage + "\n"
    }
    test "arguments, environment and input" {
        assert test.run(["Dau", "", "a b", "*", "é\n"]) == program.Result { status: 0, output: "Hello, Dau||a b|*|é\n\n", errors: "" }
        assert test.run(["Dau"], "", ["GREETING": "Ciao"]).output == "Ciao, Dau\n"
        assert test.run(["in"], "x".repeat(300000)).output == "300000\nHello, in\n"
        assert test.run(["line"], "a\nb").output == "a\nb\nHello, line\n"
        assert program.args() == ["outside"]
    }
    test "how it ends" {
        let failed = test.run(["bad"])
        assert failed.status == 1
        assert failed.errors.endsWith("Bad \{ what: bad }\n")
        let mistake = test.run(["zero"])
        assert mistake.status == 1
        assert mistake.output == ""
        assert mistake.errors.endsWith("Division by zero.\n")
        assert test.run(["deep"]).errors.contains("Too many calls")
        assert test.run(["hash"]).output.startsWith("$2y$04$")
    }
    fn greet(name: string): string { test.run([name]).output }
    test "in a function, and after a mistake of its own" {
        let mut all: list<string> = []
        for i in 0..20 { all.push(greet("{i}").trim()) }
        assert all[19] == "Hello, 19"
        assert test.run(["a" + [0].fromBytes()]).status == 0
    }
    PEP;
$folder = files(['a.pep' => $source, 'lib/words.pep' => "pub fn deep(n: int): int { deep(n + 1) + 1 }\ntest \"no script\" { assert test.run() == program.Result { status: 0, output: \"\", errors: \"\" } }"]);
[$output, $errors, $status] = execute([$pep, 'test', "{$folder}/a.pep", 'outside']);
same('the script in tests', ["ok      wrong use\nok      arguments, environment and input\nok      how it ends\nFAILED  in a function, and after a mistake of its own\n3 of 4 tests passed\n", 1], [$output, $status]);
same('what cannot be given to it', 1, preg_match('~^\S+a\.pep:\d+:\d+  The script did not run: there is a byte 0 in its name or an argument, where Linux would end it\.\n$~D', $errors));
same('a file without one', ["ok      no script\n1 of 1 tests passed\n", '', 0], execute([$pep, 'test', "{$folder}/lib/words.pep"]));
same('many files', true, str_ends_with(execute([$pep, 'test', '--side-by-side', $folder, 'outside'])[0], "4 of 5 tests passed in 2 files\n"));
same('run has no tests', ["Hello, Dau\n", '', 0], execute([$pep, 'run', "{$folder}/a.pep", 'Dau']));
// The script itself, as `pep run` has it: nothing that is deferred runs when a failure ends it.
$folder = files(['a.pep' => "error Bad\nfn bad() fails Bad { fail Bad }\ndefer { print(\"never\") }\nbad()?\ntest \"t\" { let result = test.run()\nprint(\"{result.status} [{result.output}] {result.errors.endsWith(\"a.pep:4:6  Bad\\n\")}\") }"]);
same('a failure ends the script with a defer', ["1 [] true\nok      t\n1 of 1 tests passed\n", '', 0], execute([$pep, 'test', "{$folder}/a.pep"]));
same('not in a script', ['', "test.pep:1:1  `test.run` works only in a test. Elsewhere `program.run` runs another program.\n", 1], program('test.run()'));
same('a variable of that name', ["1\n", '', 0], program("let test = 1\nprint(test)\ntest \"a\" { }"));

// Nothing is left, however the test ends: neither the script, nor what that has started, nor what that has left behind.
foreach ([
    'passes' => ['', 0, 'ok      t'],
    'fails' => ['assert word == ""', 1, 'FAILED  t'],
    'fails with an error' => ['file.read("nowhere")?', 1, 'FAILED  t'],
    'makes a mistake' => ['print(1 / (word.len - word.len))', 1, 'FAILED  t'],
    'calls without end' => ['print(deep(1))', 1, 'FAILED  t'],
    'ends the program' => ['program.exit(3)', 1, 'FAILED  t'],
] as $name => [$last, $status, $said]) {
    $word = 'pep' . bin2hex(random_bytes(8));
    // One in the background that holds no stream open, and one more below that.
    $left = 'program.run("sh", ["-c", "(sh -c \'sleep 300; :\' $0 & sleep 300; :) > /dev/null 2>&1 < /dev/null & setsid sh -c \'sleep 300; :\' $0 > /dev/null 2>&1 < /dev/null &", program.args()[0]])?';
    $folder = files(['a.pep' => "{$left}\nfn deep(n: int): int { deep(n + 1) + 1 }\ntest \"t\" {\nlet word = program.args()[0]\n{$left}\nassert test.run([word]).status == 0\n{$last}\n}\ntest \"next\" { }"]);
    [$output, , $got] = execute(['timeout', '30', $pep, 'test', "{$folder}/a.pep", $word]);
    same("a test that {$name}", [true, true, $status, []], [str_contains($output, "{$said}\n"), str_contains($output, "ok      next\n"), $got, $with($word)]);
}
foreach (['TERM', 'KILL'] as $signal) {
    foreach (['a.pep', ''] as $path) {
        $word = 'pep' . bin2hex(random_bytes(8));
        $folder = files(['a.pep' => "program.run(\"sh\", [\"-c\", \"echo > \$1; while :; do sleep 0.05; done\", program.args()[0], \"{$directory}/{$word}\"])?\ntest \"t\" { print(test.run([program.args()[0]]).status) }"]);
        $process = proc_open([$pep, 'test', "{$folder}/{$path}", $word], [1 => ['file', '/dev/null', 'w']], $pipes);
        for ($tries = 0; $tries < 1000 && !file_exists("{$directory}/{$word}"); $tries++) {
            usleep(10_000);
        }
        same('it runs', true, count($with($word)) > 2);
        proc_terminate($process, constant("SIG{$signal}"));
        proc_close($process);
        for ($tries = 0; $tries < 300 && $with($word) !== []; $tries++) {
            usleep(10_000);
        }
        same("nothing is left after {$signal}", [], $with($word));
    }
}

// What was there before the tests is not theirs: this shell becomes `pep test`, and its first program stays.
$word = 'pep' . bin2hex(random_bytes(8));
$folder = files(['a.pep' => 'test "t" { }']);
execute(['sh', '-c', 'sh -c "sleep 3; :" "$0" > /dev/null 2>&1 & exec "$1" test "$2"', $word, $pep, "{$folder}/a.pep"]);
same('a program from before the tests stays', 1, count($with($word)));
