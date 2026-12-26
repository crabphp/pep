<?php

declare(strict_types=1);

// The clock of a test, with test.setTime and test.forward.

require __DIR__ . '/../support.php';

$pep = (string) realpath(__DIR__ . '/../../bin/pep');
/** @return array{string, string, int} */
$test = static function (string $source) use ($pep, $directory): array {
    file_put_contents("{$directory}/clock.pep", $source);

    return execute(['timeout', '30', $pep, 'test', "{$directory}/clock.pep"]);
};

file_put_contents("{$directory}/other.pep", 'print(time.now())');
file_put_contents("{$directory}/plain.pep", 'print(program.args().len)');
same('the clock of a test', ["ok      expires\nok      goes back\nok      the script\nok      the next one starts with the real time\n4 of 4 tests passed\n", '', 0], $test(<<<'PEP'
    fn handle(request: http.Request): http.Response {
        shared.add("asked", 1, 1800)
        http.text("{time.now()} {shared.count("asked")}")
    }
    fn isNear(a: int, b: int): bool { a - b >= 0 && a - b < 5 }

    print("{time.now()} {shared.add("x", 1, 60)} {shared.left("x")}")

    test "expires" {
        let start = time.now()
        shared.put("a", "b", 1800)
        shared.add("n", 5, 1800)
        test.forward(1790)
        assert shared.text("a") == "b"
        assert shared.count("n") == 5
        assert shared.left("n") > 0 && shared.left("n") <= 10
        test.forward(11)
        assert shared.text("a") == none
        assert shared.count("n") == 0
        assert isNear(time.now(), start + 1801)
        test.forward(0)
        assert isNear(time.now(), start + 1801)
        // What only says how long something took stays as it is.
        let before = time.milliseconds()
        test.forward(1000)
        assert time.milliseconds() - before < 900000
        time.sleep(0.01)
    }

    test "goes back" {
        test.setTime(0)
        assert time.now() < 5
        assert shared.add("n", 1, 100) == 1
        assert shared.left("n") > 90
        let server = http.start(handle, http.Settings {}, 2)
        let first = http.get(server.address)?.body.split(" ")
        assert isNear(first[0].toInt() ?? 99, 0)
        assert first[1] == "1"
        test.forward(1801)
        let second = http.get(server.address)?.body.split(" ")
        assert isNear(second[0].toInt() ?? 0, 1801)
        assert second[1] == "1"
        assert shared.count("n") == 0
        test.setTime(253402300000)
        assert time.iso(time.now()).startsWith("9999-12-31T23:4")
        assert shared.add("n", 1, 3153600000) == 1
        assert shared.count("n") == 1
    }

    test "the script" {
        test.setTime(1000)
        let parts = test.run([], "", ["A": "b"]).output.trim().split(" ")
        assert isNear(parts[0].toInt() ?? 0, 1000)
        assert parts.slice(1) == ["1", "60"]
        let other = test.run(["x"], "", [], "other.pep")
        assert isNear(other.output.trim().toInt() ?? 0, 1000)
        let beside = test.start("other.pep")
        test.forward(500)
        assert isNear(test.wait(beside).output.trim().toInt() ?? 0, 1000)
        assert test.run([], "", [], "plain.pep").output == "0\n"
    }

    test "the next one starts with the real time" {
        assert time.now() > 1700000000
        assert isNear(test.run().output.split(" ")[0].toInt() ?? 0, time.now())
    }
    PEP));

foreach ([
    'test.forward(5)' => '`test.forward` works only in a test. Elsewhere the time is what it is.',
    'test.setTime(5)' => '`test.setTime` works only in a test. Elsewhere the time is what it is.',
] as $call => $problem) {
    same("{$call} in a script", ['', "test.pep:1:1  {$problem}\n", 1], program($call));
}
foreach ([
    'test.forward(-5)' => '`test.forward` takes the seconds that pass, 0 or more. This is -5. `test.setTime` can also go back.',
    'test.setTime(-1)' => '`test.setTime` takes a moment like that of `time.now()`, from 0 to 253402300799. This is -1.',
    'test.forward(253402300799)' => '`test.forward` cannot go beyond the year 9999.',
] as $call => $problem) {
    [$output, $errors, $status] = $test("test \"a\" { {$call} }");
    same("{$call} in a test", [true, 1], [str_contains($errors, $problem) ?: $errors, $status]);
}

// Waiting for something.
$folder = files(['a.pep' => <<<'PEP'
    print("working")
    time.sleep(0.2)
    print("done")

    test "waits" {
        let work = test.start("")
        test.until(fn() { test.output(work).contains("done") })
        assert test.output(work) == "working\ndone\n"
    }
    test "fails as what it asks does" {
        test.until(fn() { file.read("/no/such")? == "" })?
    }
    test "too long" {
        print("before")
        test.until(fn() { file.exists("/no/such") }, 1)
    }
    test "at once" { test.until(fn() { true }, 0) }
    PEP]);
[$output, $errors, $status] = execute([$pep, 'test', "{$folder}/a.pep"]);
same('test.until', ["ok      waits\nFAILED  fails as what it asks does\nbefore\nFAILED  too long\nok      at once\n2 of 4 tests passed\n", true, true, 1], [$output, str_contains($errors, 'a.pep:15:5  This was not so within 1 second.'), str_contains($errors, 'there is no such file'), $status]);
same('test.until outside of a test', "test.pep:1:1  `test.until` works only in a test. Elsewhere a loop with `time.sleep` does the same.\n", program('test.until(fn() { true })')[1]);
