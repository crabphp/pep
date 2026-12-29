<?php

declare(strict_types=1);

// Tests of other scripts of a project: test.run with a script, and test.start for one that runs beside the test.

require __DIR__ . '/../support.php';

$pep = (string) realpath(__DIR__ . '/../../bin/pep');
/** The processes that have this word in their arguments. */
$with = static fn(string $word): array => array_values(array_filter(glob('/proc/[0-9]*/cmdline') ?: [], static fn(string $file): bool => str_contains((string) @file_get_contents($file), $word)));
$project = [
    'admin.pep' => <<<'PEP'
        use "shop/names"
        let name = program.args().first() ?? {
            program.warn("Usage: admin NAME")
            program.exit(2)
        }
        print("{program.env("GREETING") ?? "Hello"} {names.clean(name)}, {program.input()}")
        print(crypto.hashPassword("a").slice(0, 7))
        PEP,
    'shop/names.pep' => 'pub fn clean(name: string): string { name.trim() }',
    // It says when it is ready, and then works until it is stopped, or up to the end of a job.
    'worker.pep' => <<<'PEP'
        let args = program.args()
        print("ready {args.join(" ")}")
        program.warn("to standard error")
        if args.contains("--once") { program.exit(7) }
        if args.contains("--mistake") { print(1 / (args.len - 1)) }
        if args.contains("--read") { print(program.input()) }
        if args.contains("--child") { program.run("sh", ["-c", "while :; do sleep 0.05; done", args[0]])? }
        if args.contains("--stubborn") { program.run("sh", ["-c", "trap '' TERM; echo > $1; while :; do sleep 0.05; done", "sh", args[1]])? }
        while !args.contains("--read") { time.sleep(0.02) }
        PEP,
    'server.pep' => <<<'PEP'
        fn handle(request: http.Request): http.Response { http.text("from the script") }
        http.serve("127.0.0.1:{program.args()[0]}", handle)?
        print("after it")
        PEP,
];
$ready = "fn ready(process: test.Process) { while !test.output(process).contains(\"ready\") { time.sleep(0.005) } }\n";

$folder = files($project + ['tests/admin.pep' => $ready . <<<'PEP'
    const worker = "worker"
    fn admin(arguments: list<string>): program.Result { test.run(arguments, "in", ["GREETING": "Ciao"], "admin.pep") }
    print("the script of the test")
    test "a command" {
        assert admin([" Dau "]).output == "Ciao Dau, in\n$2y$04$\n"
        assert admin([]) == program.Result { status: 2, output: "", errors: "Usage: admin NAME\n" }
        assert test.run(["a"], "", [], "/admin").output.startsWith("Hello a")
        assert test.run(["a"], "", [], "../admin").output.startsWith("Hello a")
        assert test.run(["a"], "", [], "../admin.pep").output.startsWith("Hello a")
        assert [""].map(fn(name) { test.run([name], "", [], "admin.pep").status })[0] == 0
        assert test.run() == program.Result { status: 0, output: "the script of the test\n", errors: "" }
    }
    test "a worker" {
        let process = test.start("worker.pep", ["--queues=mail"], ["A": "b"])
        ready(process)
        let result = test.stop(process)
        assert result == program.Result { status: 143, output: "ready --queues=mail\n", errors: "to standard error\n" }
        // It is known as long as the test runs.
        assert test.wait(process) == result
        assert test.kill(process) == result
        assert test.stop(process) == result
        assert file.exists("/proc/{process.id}")
    }
    test "one that is killed, and two others" {
        let all = ["a", "b", "c"].map(fn(name) { test.start(worker, [name]) })
        for process in all { ready(process) }
        assert test.kill(all[1]).status == 137
        assert test.output(all[0]) == "ready a\n"
        assert test.stop(all[2]).status == 143
        assert test.stop(all[0]).status == 143
    }
    test "how they end" {
        assert test.wait(test.start("worker.pep", ["--once"])).status == 7
        let wrong = test.wait(test.start("worker.pep", ["--mistake"]))
        assert wrong.status == 1
        assert wrong.errors.contains("worker.pep:5:") && wrong.errors.contains("Division by zero.")
        let much = "0123456789".repeat(100_000)
        assert test.wait(test.start("worker.pep", ["--read"], [], much)).output == "ready --read\n" + much + "\n"
        assert test.wait(test.start("")).output == "the script of the test\n"
        for i in 0..50 { assert test.wait(test.start("worker.pep", ["--once"])).status == 7 }
    }
    test "seconds that no clock has" {
        // The moment to wait for once went around the largest number, and was over at once.
        let wrong = async.attempt(fn() { test.wait(test.start("worker.pep", ["--once"]), 9223372036854775807).status })
        match wrong {
            Mistake { message } -> assert message == "A test waits 0 to 86400 seconds for a script, which is a day. This is 9223372036854775807."
            Done -> assert false
        }
        assert test.wait(test.start("worker.pep", ["--once"]), 86400).status == 7
    }
    test "a server" {
        let port = program.args()[0]
        let server = test.start("server.pep", [port])
        while !test.output(server).contains("Listening") { time.sleep(0.005) }
        assert http.get("http://127.0.0.1:{port}")?.body == "from the script"
        let result = test.stop(server)
        assert result.status == 0
        assert result.output.endsWith("after it\n")
    }
    PEP]);
require __DIR__ . '/../ports.php';
$said = "ok      a command\nok      a worker\nok      one that is killed, and two others\nok      how they end\nok      seconds that no clock has\nok      a server\n6 of 6 tests passed\n";
same('tests of other scripts', [$said, '', 0], execute(['timeout', '60', $pep, 'test', "{$folder}/tests/admin.pep", (string) free_port()]));
same('from another folder', [$said, '', 0], execute(['sh', '-c', 'cd "$0" && exec "$@"', "{$folder}/tests", $pep, 'test', 'admin.pep', (string) free_port()]));
same('the script of the file itself', ["the script of the test\n", '', 0], execute([$pep, 'run', "{$folder}/tests/admin.pep"]));

// Nothing is left, however the test ends. What a script has started goes with it.
foreach ([
    'passes' => ['', 0], 'fails' => ['assert process.id == 0', 1], 'makes a mistake' => ['print([1][process.files.len])', 1], 'ends the program' => ['program.exit(3)', 1],
    'waits too long' => ['test.wait(process, 0)', 1], 'fails with an error' => ['file.read("/nothing")?', 1],
] as $name => [$last, $status]) {
    $word = 'pep' . bin2hex(random_bytes(8));
    file_put_contents("{$folder}/tests/ends.pep", "{$ready}test \"t\" {\nlet process = test.start(\"worker.pep\", [\"{$word}\", \"--child\"])\nready(process)\ntime.sleep(0.05)\n{$last}\n}\ntest \"next\" { }");
    [$output, , $got] = execute(['timeout', '60', $pep, 'test', "{$folder}/tests/ends.pep"]);
    for ($tries = 0; $tries < 200 && $with($word) !== []; $tries++) {
        // The child of the script gets a TERM from Linux, and is nobody's to wait for.
        usleep(10_000);
    }
    same("a test that {$name}", [$status, true, []], [$got, str_contains($output, "ok      next\n"), $with($word)]);
}
// What they have printed is shown, but only when the test fails, and for a script that a piece has started too.
$shown = static function (string $last) use ($folder, $ready, $pep): array {
    file_put_contents("{$folder}/tests/ends.pep", $ready . "test \"t\" {\nlet one = test.start(\"worker.pep\", [\"--once\", \"b c\"])\nasync.wait(async.start(fn() { test.wait(test.start(\"worker.pep\", [\"--mistake\"])).status }))\ntest.wait(one)\ntest.wait(test.start(\"\"))\n{$last}\n}\ntest \"next\" { assert 1 == 2 }\nprogram.exit(0)");

    return execute(['timeout', '60', $pep, 'test', "{$folder}/tests/ends.pep"]);
};
[$output, $errors, $status] = $shown('assert one.id == 0');
same('what the scripts of a failed test printed', [1, "FAILED  t\nFAILED  next\n0 of 2 tests passed\n", 1], [
    preg_match('~^\S+ends\.pep:7:\d+  This is not so: \d+ == 0\n\S+/worker\.pep --once b c printed:\nready --once b c\n\S+/worker\.pep --once b c wrote to standard error:\nto standard error\n\S+/worker\.pep --mistake printed:\nready --mistake\n\S+/worker\.pep --mistake wrote to standard error:\nto standard error\n\S+/worker\.pep:5:41  Division by zero\.\n\S+ends\.pep:9:\d+  This is not so: 1 == 2\n$~D', $errors) ?: $errors, $output, $status,
]);
[$output, $errors] = $shown('');
same('and not of one that passed', ["ok      t\nFAILED  next\n1 of 2 tests passed\n", 1], [$output, substr_count($errors, "\n")]);
$word = 'pep' . bin2hex(random_bytes(8));
file_put_contents("{$folder}/tests/ends.pep", "{$ready}test \"t\" {\nready(test.start(\"worker.pep\", [\"{$word}\"]))\nprogram.warn(\"runs\")\nwhile true { }\n}");
foreach (['TERM', 'KILL'] as $signal) {
    $process = proc_open([$pep, 'test', "{$folder}/tests/ends.pep"], [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);
    fgets($pipes[2]);
    same("it runs before {$signal}", 1, count($with($word)));
    proc_terminate($process, constant("SIG{$signal}"));
    proc_close($process);
    for ($tries = 0; $tries < 200 && $with($word) !== []; $tries++) {
        usleep(10_000);
    }
    same("and not after it", [], $with($word));
}

// What cannot be.
$folder = files($project + ['broken.pep' => "print(1)\nprint(\$x)", 'uses.pep' => "use \"lib/wrong\"\nprint(wrong.f())", 'lib/wrong.pep' => 'pub fn f(): int { "a" }']);
$place = "{$folder}/tests/a.pep";
mkdir("{$folder}/tests");
foreach ([
    'test.start("broken.pep")' => "{$folder}/broken.pep:2:7  Pep has no `$` on variables.\nWrite: x\n",
    'test.run([], "", [], "/uses")' => "{$folder}/lib/wrong.pep:1:19  `f` gives back an `int`, not a `string`.\n",
    'test.run([], "", [], "nothing.pep")' => "{$place}:1:33  There is no script `nothing.pep`. It is looked for in the folder of this file and in those above it.\n",
    'test.start("../../admin.pep")' => "{$place}:1:23  There is no script `../../admin.pep`. It is looked for in the folder of this file and in those above it.\n",
    'test.start("wor" + "ker.pep")' => "{$place}:1:29  The script is compiled along with this test, so its name has to stand here as a text, or as a `const`.\nWrite: \"worker.pep\"\n",
    'let f = test.start f("worker.pep", [], [], "")' => "{$place}:1:31  Which script this is was not known when the test was compiled. Write its name in the call of `test.run` or `test.start`.\n",
    'test.kill(test.Process { id: 1, files: [] })' => "{$place}:1:37  Only the library sets `id` of `test.Process`, and the running program trusts what is in it. Leave it out.\n",
    'test.stop(test.Process { id: -1, files: [] })' => "{$place}:1:37  Only the library sets `id` of `test.Process`, and the running program trusts what is in it. Leave it out.\n",
    'test.start("worker.pep", [[0].fromBytes()])' => "{$place}:1:12  The script did not run: there is a byte 0 in an argument or in `env`, or a name in `env` is empty or has a `=`.\n",
] as $source => $message) {
    file_put_contents($place, 'test "t" { ' . str_replace(' f(', "\nf(", $source) . ' }');
    [, $errors, $status] = execute([$pep, 'test', $place]);
    same($source, [str_replace(':1:31', ':2:1', $message), 1], [$errors, $status]);
}
file_put_contents($place, "test \"t\" {\nlet process = test.start(\"worker.pep\", [\"--stubborn\", \"{$folder}/stubborn\"])\nwhile !file.exists(\"{$folder}/stubborn\") { time.sleep(0.01) }\nassert test.stop(process).status == 143\n}");
same('a script goes also when what it has started does not', ["ok      t\n1 of 1 tests passed\n", '', 0], execute([$pep, 'test', $place]));
same('outside of a test', ['', "test.pep:1:1  `test.start` works only in a test. Elsewhere `program.run` runs another program and waits for it.\n", 1], program('test.start("")'));
file_put_contents($place, 'test "t" { test.start("broken.pep") }');
same('check looks for the script only', ['', '', 0], execute([$pep, 'check', $place]));
file_put_contents($place, 'test "t" { test.start("none.pep") }');
same('and says when there is none', 1, execute([$pep, 'check', $place])[2]);
