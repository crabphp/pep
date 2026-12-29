<?php

declare(strict_types=1);

// A database that sends what is not in the protocol of MySQL, one thing at a time. tests/fuzz-mysql.php has found these, and looks for more.

use Pep\Compiler;

require __DIR__ . '/../support.php';

$listener = stream_socket_server('tcp://127.0.0.1:0');
$compiler = new Compiler(str_replace('ADDRESS', (string) stream_socket_get_name($listener, false), <<<'PEP'
    struct Row { id: int, at: string, name: string? }
    mysql.use("mysql://a:b@ADDRESS/c")
    match program.args()[0] {
        "run" -> {
            let done = mysql.run("insert into a values (1)") catch { mysql.Duplicate { problem } -> mysql.Done { changed: -1, id: problem.len } }
            print("{done.changed} {done.id}")
        }
        "each" -> print(mysql.each("select 1", fn(row: Row) { print("{row.id} {row.at} {row.name ?? "none"}") }))
        "long" -> {
            let rows: list<Row> = mysql.query("select 1")
            let mut length = 0
            for row in rows { length += (row.name ?? "").len }
            print("{rows.len} {length}")
        }
        "piece" -> print(async.wait(async.start(fn() {
            let done1 = mysql.run("insert into a values (1)") catch { mysql.Duplicate -> mysql.Done { changed: -1, id: 0 } }
            print("one {done1.changed}")
            let done2 = mysql.run("insert into a values (2)") catch { mysql.Duplicate -> mysql.Done { changed: -1, id: 0 } }
            print("two {done2.changed}")
            true
        })))
        "call" -> print((mysql.run("call other(1)") catch { mysql.Duplicate -> mysql.Done { changed: -1, id: 0 } }).changed)
        "floats" -> {
            let all: list<float> = mysql.query("select 1")
            let status = file.read("/proc/self/status") catch { _ -> "" }
            let used = (status.split("\n").find(fn(line) { line.startsWith("VmHWM:") }) ?? "").slice(6).replace("kB", "").trim().toInt() ?? 0
            print("{all.len} {all[0] == 0.0} {if used < 30000 { "little" } else { "{used} KB" }}")
        }
        _ -> {
            let rows: list<Row> = mysql.query("select 1")
            for row in rows { print("{row.id} {row.at} {row.name ?? "none"}") }
        }
    }
    PEP), 'test.pep');
$program = $compiler->with(1, false)->compile();
is_string($program) || exit("{$program[0]->position->line}: {$program[0]->getMessage()}\n");
file_put_contents("{$directory}/liar", $program);
chmod("{$directory}/liar", 0o700);

$frame = static fn(array $packets): string => implode('', array_map(static fn(string $packet): string => substr(pack('V', strlen($packet)), 0, 3) . "\1{$packet}", $packets));
$text = static fn(string $text): string => chr(strlen($text)) . $text;
$column = static fn(string $name, int $type): string => "\3def" . str_repeat("\1a", 3) . $name . "\0" . "\x0C" . pack('vVCvC', 255, 100, $type, 0, 0) . "\0\0";
$hello = "\x0A8.4.9\0" . pack('V', 7) . 'saltsalt' . "\0\xFF\xF7\xFF\2\0\xFF\x81\x15" . str_repeat("\0", 10) . "saltsaltsalt\0mysql_native_password\0";
$ok = "\0\1\0\2\0\0\0";
$prepared = "\0" . pack('Vvv', 1, 0, 0) . "\0\0\0";
$columns = ["\3", $column($text('id'), 8), $column($text('at'), 12), $column($text('name'), 253)];
$end = "\xFE\0\0\2\0\0\0";
$id = pack('P', 5);
$at = "\4" . pack('vCC', 2026, 12, 27);

/** Says these one after another, each when the program has sent something, and gives what that says and how long it took. */
$told = static function (array $answers, string $way = 'query', bool $ends = false) use ($listener, $directory, $frame): array {
    $from = microtime(true);
    $process = proc_open(['timeout', '-s', 'KILL', '5', "{$directory}/liar", $way], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $socket = stream_socket_accept($listener, 5);
    foreach ($answers as $index => $packets) {
        if ($index > 0 && (string) fread($socket, 100_000) === '') {
            break;
        }
        @fwrite($socket, $frame($packets));
    }
    // The end of the connection comes together with the last answer.
    $ends && stream_socket_shutdown($socket, STREAM_SHUT_WR);
    stream_set_blocking($pipes[1], false);
    // It goes on reading until the program closes the connection.
    stream_set_timeout($socket, 5);
    while (($bytes = @fread($socket, 100_000)) !== '' && $bytes !== false) {
    }
    fclose($socket);
    stream_set_blocking($pipes[1], true);
    $output = (string) stream_get_contents($pipes[1], 10_000);
    $errors = (string) stream_get_contents($pipes[2], 10_000);
    $status = proc_close($process);

    return [$output, (string) preg_replace(['/^test.pep:\d+:\d+  /', '/\d+ \d+\n$/'], '', $errors), $status, microtime(true) - $from < 3];
};

$rows = static fn(string ...$rows): array => [[$hello], [$ok], [$prepared], [...$columns, ...$rows]];
$wrong = "The database sent something that is not in the protocol of MySQL.\n";
$right = "\0\0{$id}{$at}" . $text('crab');
// Linux says once that something came. When that was the answer and the end together, the next question has to look before it waits, or it waits 30 seconds for nothing.
same('the end comes with an answer, in a piece', ["one 1\n", "The database closed the connection.\n", 1, true], $told([[$hello], [$ok], [$prepared], [$ok]], 'piece', true));
same('rows that are right', ["5 2026-12-27 00:00:00 crab\n5 2026-12-27 00:00:00 none\n", '', 0, true], $told($rows($right, "\0\x10{$id}{$at}", $end)));
foreach ([
    'an error of two bytes' => [[[$hello], [$ok], ["\xFF\x28"]], $wrong],
    'an error of three bytes' => [[[$hello], [$ok], ["\xFF\x28\4"]], "MySQL: an error without a word\n"],
    'an error without a state' => [[[$hello], [$ok], ["\xFF\x28\4No"]], "MySQL: No\n"],
    'an error in place of a row' => [$rows($right, "\xFF\x28\4"), "MySQL: an error without a word\n"],
    'an error of one byte in place of a row' => [$rows($right, "\xFF"), $wrong],
    'an error first of all' => [[["\xFF\x10\4Too many connections"]], "MySQL: Too many connections\n"],
    'a text that is longer than its row' => [$rows("\0\0{$id}{$at}\x20crab", $end), $wrong],
    'a text of less than nothing' => [$rows("\0\0{$id}{$at}\xFE" . str_repeat("\xFF", 8), $end), $wrong],
    'a text of 2 to the power of 62' => [$rows("\0\0{$id}{$at}\xFE" . pack('P', 1 << 62), $end), $wrong],
    'a text of 100 MB' => [$rows("\0\0{$id}{$at}\xFE" . pack('P', 100_000_000), $end), $wrong],
    'a row that ends in a number' => [$rows("\0\0\5\0"), $wrong],
    'a row that ends in its nulls' => [$rows("\0"), $wrong],
    'a row that starts with something else' => [$rows("\1\0{$id}{$at}" . $text('crab')), $wrong],
    'a time of 5 bytes' => [$rows("\0\0{$id}\5" . pack('vCCC', 2026, 12, 27, 1) . $text('crab')), $wrong],
    'an end that is cut off' => [$rows($right, "\xFE\0"), $wrong],
    'a packet with nothing in it' => [$rows($right, ''), $wrong],
    'more columns than there can be' => [[[$hello], [$ok], [$prepared], ["\xFE" . pack('P', 1 << 57)]], $wrong],
    'less than no columns' => [[[$hello], [$ok], [$prepared], ["\xFE" . pack('P', -8)]], $wrong],
    'a wish for a file' => [[[$hello], [$ok], [$prepared], ["\xFB/etc/passwd"]], $wrong],
    'a column with a name of less than nothing' => [[[$hello], [$ok], [$prepared], ["\1", $column("\xFE" . pack('P', -100), 8)]], $wrong],
    'a column that is cut off' => [[[$hello], [$ok], [$prepared], ["\1", "\3def\1a\1a\1a\2id\0\x0C"]], $wrong],
    'a statement without a number' => [[[$hello], [$ok], ["\0\1"]], $wrong],
    'a hello that is cut off' => [[[substr($hello, 0, 30)]], "What answers at this address is not MySQL.\n"],
    'a login without an end' => [[[$hello], array_fill(0, 200_000, "\1\3")], $wrong],
    'a login that nobody knows' => [[[$hello], ["\7"]], $wrong],
    'another salt that is cut off' => [[[$hello], ["\xFEmysql_native_password\0salt"]], $wrong],
] as $name => [$answers, $problem]) {
    foreach (['query', 'each'] as $way) {
        [$output, $errors, $status, $isQuick] = $told($answers, $way);
        // What came before it is told by mysql.each.
        same("{$name}, {$way}", ['', $problem, 1, true], [$way === 'each' ? (string) preg_replace('/^(5 2026-12-27 00:00:00 crab\n)*/', '', $output) : $output, $errors, $status, $isQuick]);
    }
}
foreach ([
    'what a statement changed is cut off' => [[[$hello], [$ok], [$prepared], ["\0\1"]], ['', $wrong, 1, true]],
    // Its number is not read out of the length of what comes after it, which is 1062 here.
    'an error without a number before more' => [[[$hello], [$ok], [$prepared], ["\xFF", str_repeat('a', 1062)]], ['', $wrong, 1, true]],
    'a duplicate without a word' => [[[$hello], [$ok], [$prepared], ["\xFF" . pack('v', 1062)]], ["-1 23\n", '', 0, true]],
] as $name => [$answers, $expected]) {
    same($name, $expected, $told($answers, 'run'));
}
// A deadlock, or a lock that was not free in time, takes back all of a statement that stands alone, which is then sent again. Not one of a transaction, and
// not a procedure.
$busy = "\xFF" . pack('v', 1213) . '#40001Deadlock found';
$late = "\xFF" . pack('v', 1205) . '#HY000Lock wait timeout exceeded';
$start = [[$hello], [$ok], [$prepared]];
$done = ["\0\4\0\2\0\0\0"];
$all = [...$columns, $right, $end];
$five = "5 2026-12-27 00:00:00 crab\n";
foreach ([
    'a deadlock' => [[[$busy], $done], 'run', ["4 0\n", '', 0, true]],
    'a deadlock and a lock' => [[[$busy], [$late], $done], 'run', ["4 0\n", '', 0, true]],
    'three deadlocks' => [[[$busy], [$busy], [$busy], $done], 'run', ['', "MySQL: Deadlock found\n", 1, true]],
    'three locks' => [[[$late], [$late], [$late], $done], 'run', ['', "MySQL: Lock wait timeout exceeded\n", 1, true]],
    'a deadlock in a procedure' => [[[$busy], $done], 'call', ['', "MySQL: Deadlock found\n", 1, true]],
    'a deadlock of a query' => [[[$busy], $all], 'query', [$five, '', 0, true]],
    'a deadlock after a row' => [[[...$columns, $right, $busy], $all], 'query', [$five, '', 0, true]],
    'three deadlocks after a row' => [[[...$columns, $right, $busy], [$busy], [...$columns, $busy], $all], 'query', ['', "MySQL: Deadlock found\n", 1, true]],
    'a deadlock before the rows' => [[[$busy], $all], 'each', ["{$five}1\n", '', 0, true]],
    'a deadlock before the first row' => [[[...$columns, $busy], $all], 'each', ["{$five}1\n", '', 0, true]],
    'a deadlock when the function has had a row' => [[[...$columns, $right, $busy], $all], 'each', [$five, "MySQL: Deadlock found\n", 1, true]],
] as $name => [$answers, $way, $expected]) {
    same($name, $expected, $told([...$start, ...$answers], $way));
}
// What is calculated for a FLOAT that is shown as 0 is gone after each.
$small = ["\1", substr_replace($column($text('f'), 4), "\2", -3, 1), ...array_fill(0, 100_000, "\0\0" . pack('g', 1e-40)), $end];
same('many small numbers', ["100000 true little\n", '', 0, true], $told([...$start, $small], 'floats'));
// The same name where a message has it.
$answers = [[$hello], [$ok], [$prepared], ["\3", $column($text('id'), 8), $column($text('at'), 8), $column($text('name'), 253), "\0\0{$id}{$id}" . $text('crab'), $end]];
same('a column of another type', ['', "The column `at` is a number, and the field is a text.\n", 1, true], $told($answers));
same('a column of another type, each', ['', "The column `at` is a number, and the field is a text.\n", 1, true], $told($answers, 'each'));

// Large rows after a small one: without @in_segments in runtime.pep, Linux waits for a timer of 0.04 seconds in
// three of four. All of it takes 0.01, and the one in the middle of nine counts.
$row = static fn(int $size): string => "\0\0{$id}{$at}\xFD" . substr(pack('V', $size), 0, 3) . str_repeat('x', $size);
$times = [];
for ($try = 0; $try < 9; $try++) {
    $process = proc_open(['timeout', '-s', 'KILL', '20', "{$directory}/liar", 'long'], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    $socket = stream_socket_accept($listener, 5);
    socket_set_option(socket_import_stream($socket), SOL_TCP, TCP_NODELAY, 1);
    foreach ($rows() as $index => $packets) {
        $index === 0 || fread($socket, 100_000);
        fwrite($socket, $frame($packets));
    }
    $start = microtime(true);
    fwrite($socket, $frame([$row(2300)]));
    for ($i = 0; $i < 60; $i++) {
        fwrite($socket, $frame([$row(65_000)]));
    }
    fwrite($socket, $frame([$end]));
    $output = (string) stream_get_contents($pipes[1]);
    $times[] = microtime(true) - $start;
    fclose($socket);
    proc_close($process);
}
sort($times);
same('large rows come without a pause', ["61 3902300\n", true], [$output, $times[4] <= 0.035 ?: $times]);

// Before `mysql.use`, in a script that asks nothing else: there was no task to look at, and the program ended with a signal.
same('mysql.inTransaction before mysql.use', ["false\n", '', 0], program('print(mysql.inTransaction())'));
same('and the others say that there is no database', ["0\n", "test.pep:2:1  There is no database yet. Say which one with mysql.use(\"mysql://user:password@127.0.0.1:3306/shop\")\n", 1], program("print(mysql.connections().open)\nmysql.run(\"select 1\")"));
