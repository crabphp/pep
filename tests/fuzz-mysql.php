<?php

declare(strict_types=1);

// A database that lies: it speaks the protocol of MySQL up to the point where it sends something damaged, for as long as it is told:
//
//     php tests/fuzz-mysql.php [seconds] [seed]
//     php tests/fuzz-mysql.php <seed> <number> show     runs only that one, and prints all that both sides sent and what the program said
//
// Each time a program starts that asks in one of a few ways: mysql.one, query, run, each and transaction, in a script, in pieces and in async.attempt.
// It may end well, or with a mistake that says something. It may not crash, hang, tell what was never sent or use much memory. Freed memory is filled
// with junk, in half of them it is used again at once. No real database is asked.
//
// At the end come those that lie only about time, all at once in 40 seconds more: see late().

use Pep\Compiler;

require __DIR__ . '/../src/autoload.php';
require __DIR__ . '/ports.php';
ini_set('memory_limit', '256M');

const PROGRAM = <<<'PEP'
    enum State { Open, Done }
    struct Sub { t: string, l: list<int> }
    struct Row { id: int, t: string, m: string?, n: int?, f: float, b: bool, e: State, l: list<string>, s: Sub?, at: string, g: float? }
    struct Small { id: int, t: string? }
    error Enough { t: string }

    fn text(value: string?): string { (value ?? "none").hex() }
    fn show(row: Row) { print("{row.id} {text(row.t)} {text(row.m)} {row.n ?? 0} {row.f} {row.b} {row.e} {row.l.len} {text(row.l.join(","))} {text((row.s ?? Sub { t: "", l: [] }).t)} {text(row.at)} {row.g ?? 0.0}") }
    fn rows() {
        let all: list<Row> = mysql.query("select row, ?", "text")
        for row in all { show(row) }
        let numbers: list<int> = mysql.query("select int")
        print(numbers.len)
        let texts: list<string?> = mysql.query("select text where id in (?)", [1, 2, 3])
        for one in texts { print(text(one)) }
    }
    fn one() {
        let row: Row = mysql.one("select row") catch { mysql.NoRow -> return }
        show(row)
        let float: float = mysql.one("select float") catch { mysql.NoRow -> 1.5 }
        let at: string = mysql.one("select time") catch { mysql.NoRow -> "" }
        print("{float} {text(at)}")
    }
    fn run() {
        let done = mysql.run("insert into a values (?, ?, ?)", 1, "x".repeat(300), 2.5) catch { mysql.Duplicate { problem } -> {
            print(text(problem))
            return
        } }
        print("{done.changed} {done.id}")
        let many = mysql.run("insert into a (id, t) values ?", [Small { id: 1, t: "a" }, Small { id: 2, t: none }]) catch { mysql.Duplicate { problem } -> return }
        print(many.changed)
        print(mysql.run("delete from a where id > ?", 5).changed)
        let chosen: list<mysql.Value> = [1, "a", none]
        let small: list<Small> = mysql.query("select small where id > ? and t = ? or ?", chosen)
        for row in small { print("{row.id} {text(row.t)}") }
    }
    fn each() {
        let mut count = 0
        let seen = mysql.each("select row, ?", 1, fn(row: Row) { show(row) })
        print(seen)
        print(mysql.each("select small", fn(row: Small) {
            if row.id == 3 {
                let other: string? = mysql.one("select text") catch { mysql.NoRow -> none }
                print(text(other))
            }
            if row.id == 7 { fail Enough { t: row.t ?? "" } }
        }) catch { Enough { t } -> t.len })
    }
    fn change(isWrong: bool) {
        let done = mysql.transaction(fn() {
            let row: Small = mysql.one("select small for update") catch { mysql.NoRow -> Small { id: 5, t: "none" } }
            mysql.run("update a set t = ? where id = ?", row.t ?? "", row.id) catch { mysql.Duplicate { problem } -> print(text(problem)) }
            mysql.transaction(fn() {
                mysql.run("update a set id = 1") catch { mysql.Duplicate -> {} }
                if isWrong { fail Enough { t: "inner" + (row.t ?? "") } }
            }) catch { Enough { t } -> print(text(t)) }
            mysql.each("select small", fn(one: Small) { if one.id == 2 { fail Enough { t: one.t ?? "" } } }) catch { Enough { t } -> print(t.len) }
            if isWrong { fail Enough { t: "outer" } }
            [row]
        }, 3, mysql.Level.Serializable) catch { Enough { t } -> [Small { id: 0, t }] }
        for row in done { print("{row.id} {text(row.t)}") }
    }
    fn way(number: int) {
        match number {
            0 -> rows()
            1 -> one()
            2 -> run()
            3 -> each()
            4 -> change(false)
            _ -> change(true)
        }
    }
    fn told(number: int): string {
        match async.attempt(fn() { way(number) }) { Done -> "done", Mistake { message } -> "mistake {message.hex()}" }
    }

    mysql.use("mysql://canary:secret-canary@ADDRESS/shop")
    let number = (program.args()[0]).toInt() ?? 0
    match number / 6 {
        0 -> way(number % 6)
        1 -> {
            // A connection that is still good is used again.
            print(told(number % 6))
            print(told((number + 1) % 6))
            way(number % 6)
        }
        _ -> for one in async.map([number % 6, (number + 1) % 6, number % 6], fn(one) { told(one) }) { print(one) }
    }
    print("end")
    PEP;
/** The same for late(): what it is asked for, where, and whether in a piece. */
const LATE = <<<'PEP'
    struct Row { id: int, t: string }
    error Enough
    fn all(): string {
        let rows: list<Row> = mysql.query("select small")
        "{rows.len} {rows[0].t.len}"
    }
    fn first(): string {
        mysql.each("select small", fn(row: Row) { if row.id > 0 { fail Enough } }) catch { Enough -> return "enough" }
        "none"
    }
    fn way(name: string): string {
        match name { "all" -> all(), "first" -> first(), _ -> mysql.transaction(fn() { first() }) }
    }
    let args = program.args()
    mysql.use("mysql://canary:secret-canary@{args[0]}/shop")
    if args[2] == "attempt" {
        match async.attempt(fn() { way(args[1]) }) { Done { value } -> print(value), Mistake { message, cause } -> {
            program.warn("{cause}: {message}")
            program.exit(1)
        } }
    } else if args[2] == "piece" { for one in async.map([args[1]], fn(name) { way(name) }) { print(one) } } else { print(way(args[1])) }
    PEP;
/** In KB. An answer may have 40 MB, and becomes more than that in memory. */
const LIMIT = 400_000;
const NAMES = ['id' => [8, 3], 't' => [253, 252, 254], 'm' => [253], 'n' => [3, 1, 2, 9, 13], 'f' => [5, 4, 246], 'b' => [1], 'e' => [254], 'l' => [245, 252], 's' => [245], 'at' => [12, 7, 10, 11], 'g' => [5, 4]];

function pick(array $of): mixed
{
    return $of[mt_rand(0, count($of) - 1)];
}

/** A number in the form that MySQL has for it, or in a longer one. */
function counted(int $number, int $form = 0): string
{
    return match (max($form, $number < 251 ? 0 : ($number < 65536 ? 1 : ($number < 16777216 ? 2 : 3)))) {
        0 => chr($number),
        1 => "\xFC" . pack('v', $number),
        2 => "\xFD" . substr(pack('V', $number), 0, 3),
        3 => "\xFE" . pack('P', $number),
    };
}

function sized(string $text): string
{
    return counted(strlen($text), pick([0, 0, 0, 0, 0, 1, 2, 3])) . $text;
}

/** The numbers that hurt, and other bytes that mean something. Never 0xAA, which is junk. */
function nasty(): string
{
    return pick(["\xFB", "\xFC", "\xFD", "\xFE", "\xFF", "\0", "\1", "\xFC\xFF\xFF", "\xFD\xFF\xFF\xFF", "\xFE" . str_repeat("\xFF", 8), "\xFE" . pack('P', PHP_INT_MAX), "\xFE" . pack('P', PHP_INT_MIN), "\xFE" . pack('P', -17), "\xFE" . pack('P', -mt_rand(1, 100_000)),
        "\xFE" . pack('P', 1 << 58), "\xFE" . pack('P', 1 << 30), "\xFE" . pack('P', 100_000_000), "\xFE" . pack('P', 50_000_000), "\xFE" . pack('P', mt_rand(0, 300)), "\xFC" . pack('v', mt_rand(0, 1000)), chr(mt_rand(171, 255)), chr(mt_rand(0, 169))]);
}

function ok(int $state = 2): string
{
    return "\0" . counted(mt_rand(0, 3) === 0 ? mt_rand(0, 100_000) : 1) . counted(mt_rand(0, 300)) . pack('vv', $state, 0) . pick(['', '', sized('Rows matched: 1')]);
}

function refusal(): string
{
    return "\xFF" . pack('v', pick([1062, 1213, 1205, 1295, 1064, 1, 0, 65535])) . pick(['#42000', '#23000', '', '#4']) . pick(['Something is wrong', '', "\0", str_repeat('long ', 200)]);
}

/** @return list<string> What comes after the first packet of an answer with rows, and that itself. */
function result(string $sql, bool $isOld, int $state): array
{
    $names = match (true) {
        str_contains($sql, 'row') => array_keys(NAMES),
        str_contains($sql, 'small') => ['id', 't'],
        str_contains($sql, 'int') => ['n'],
        str_contains($sql, 'float') => ['f'],
        str_contains($sql, 'time') => ['at'],
        default => ['m'],
    };
    mt_rand(0, 9) === 0 && shuffle($names);
    mt_rand(0, 19) === 0 && $names[] = pick(['id', 'other', str_repeat('x', 256)]);
    $packets = [counted(count($names))];
    $types = [];
    foreach ($names as $name) {
        $types[] = $type = mt_rand(0, 40) === 0 ? mt_rand(0, 255) : pick(NAMES[$name] ?? [3]);
        $packets[] = column($name, $type);
    }
    $isOld && $packets[] = "\xFE" . pack('vv', 0, $state);
    for ($i = pick([0, 1, 1, 2, 3, 9]), $id = 1; $i > 0; $i--, $id++) {
        $nulls = array_fill(0, intdiv(count($names) + 9, 8), 0);
        $values = '';
        foreach ($names as $number => $name) {
            if (mt_rand(0, in_array($name, ['m', 'n', 's', 'g'], true) ? 3 : 200) === 0) {
                $nulls[intdiv($number + 2, 8)] |= 1 << ($number + 2) % 8;
            } else {
                $values .= value($name, $types[$number], $id);
            }
        }
        $packets[] = "\0" . pack('C*', ...$nulls) . $values;
    }
    $packets[] = $isOld ? "\xFE" . pack('vv', 0, $state) : "\xFE\0\0" . pack('vv', $state, 0);

    return $packets;
}

function column(string $name, int $type): string
{
    return sized('def') . sized('shop') . sized('a') . sized('a') . sized($name) . sized($name) . "\x0C" . pack('vVCvC', 255, 1020, $type, pick([0, 0, 32, 128]), pick([0, 2, 6, 31, 255])) . "\0\0";
}

function value(string $name, int $type, int $id): string
{
    return match (true) {
        $type === 8 => pack('P', $name === 'id' ? $id : pick([0, 1, -1, PHP_INT_MAX, PHP_INT_MIN])),
        $type === 3 || $type === 9 => pack('V', $name === 'id' ? $id : mt_rand(0, 0xFFFFFFFF)),
        $type === 2 || $type === 13 => pack('v', mt_rand(0, 65535)),
        $type === 1 => chr(mt_rand(0, 1)),
        $type === 5 => pack('e', pick([0.5, -1.0, 1e300, NAN, INF])),
        $type === 4 => pack('g', pick([0.1, -2.5, 1e30, NAN, 1e-40])),
        $type === 11 => pick(["\0", "\x08" . pack('CVCCC', mt_rand(0, 1), mt_rand(0, 40), 1, 2, 3), "\x0C" . pack('CVCCCV', 1, 3, 4, 5, 6, 789_000)]),
        in_array($type, [7, 10, 12], true) => pick(["\0", "\4" . pack('vCC', 2026, 12, 27), "\7" . pack('vCCCCC', 2026, 1, 2, 3, 4, 5), "\x0B" . pack('vCCCCCV', 2026, 1, 2, 3, 4, 5, 678_900)]),
        $type === 246 => sized(mt_rand(0, 9) === 0 ? pick(['99999999999999999999.5', '1e5', '-', '.']) : pick(['1.50', '-3', '0'])),
        $name === 'e' => sized(mt_rand(0, 99) === 0 ? 'Gone' : pick(['Open', 'Done'])),
        $name === 'l' => sized(pick([...array_fill(0, 9, '["a","b"]'), ...array_fill(0, 9, '[]'), '["a"', '[1]'])),
        $name === 's' => sized(pick([...array_fill(0, 40, '{"t":"x","l":[1,2]}'), '{"t":"x"}', 'null'])),
        default => sized(str_repeat(pick(['a', "\u{e9}", "\0"]), pick([0, 1, 5, 300, 70_000]))),
    };
}

/** What a server sends first: its version, a number, a salt and how it wants to hear the password. */
function hello(bool $isOld): string
{
    $able = 0xF7FF | ($isOld ? 0x81FF_0000 & ~0x0100_0000 : 0x81FF_0000);

    return "\x0A" . pick(['8.4.9', '5.7.44-log', '11.4.2-MariaDB']) . "\0" . pack('V', 7) . 'saltsalt' . "\0" . pack('v', $able & 0xFFFF) . "\xFF" . pack('v', 2) . pack('v', $able >> 16) . "\x15" . str_repeat("\0", 10) . 'saltsaltsalt' . "\0"
        . pick(['caching_sha2_password', 'mysql_native_password', mt_rand(0, 49) === 0 ? 'sha256_password' : 'caching_sha2_password']) . "\0";
}

/** A public key of 2048 bits, as the server sends it. Whether anybody can open what is locked with it does not matter here. */
function publicKey(): string
{
    $number = "\xC1";
    while (strlen($number) < 256) {
        $number .= chr(mt_rand(1, 169));
    }
    $der = "\x30\x82\x01\x22\x30\x0D\x06\x09\x2A\x86\x48\x86\xF7\x0D\x01\x01\x01\x05\x00\x03\x82\x01\x0F\x00\x30\x82\x01\x0A\x02\x82\x01\x01\x00{$number}\x02\x03\x01\x00\x01";

    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

/**
 * One connection. It gets each packet of the program, and gives what to answer.
 *
 * @return \Generator<int, list<string>|null, string, void>
 */
function served(): \Generator
{
    $isOld = mt_rand(0, 3) === 0;
    yield [hello($isOld)];
    $end = pick([[ok()], [ok()], ["\1\3", ok()], mt_rand(0, 9) === 0 ? ["\1\4"] : [ok()], ["\xFEmysql_native_password\0" . 'saltsaltsaltsaltsalt' . "\0"], ["\xFEcaching_sha2_password\0" . 'saltsaltsaltsaltsalt' . "\0"], mt_rand(0, 9) === 0 ? [refusal()] : [ok()]]);
    $asked = yield $end;
    if ($end[0] === "\1\4") {
        $asked = yield ["\1" . publicKey()];
    }
    if (count($end) === 1 && $end[0][0] !== "\0") {
        $asked = yield [ok()];
    }
    $statements = [];
    $state = 2;
    while (true) {
        $sql = substr($asked, 1);
        if ($asked === '' || $asked[0] === "\x19") {
            $answer = [];
        } elseif ($asked[0] === "\x03") {
            $state = str_starts_with($sql, 'start') ? 3 : (str_starts_with($sql, 'commit') || $sql === 'rollback' ? 2 : $state);
            $answer = [ok($state)];
        } elseif ($asked[0] === "\x16") {
            $statements[] = $sql;
            $values = substr_count($sql, '?');
            $isAsking = str_starts_with($sql, 'select');
            $columns = $isAsking ? result($sql, $isOld, $state) : [];
            $columns = array_slice($columns, 1, $isAsking ? ord($columns[0]) : 0);
            $end = $isOld ? ["\xFE" . pack('vv', 0, $state)] : [];
            $answer = ["\0" . pack('Vvv', count($statements), count($columns), $values) . "\0\0\0", ...($values > 0 ? [...array_fill(0, $values, column('?', 253)), ...$end] : []), ...($columns === [] ? [] : [...$columns, ...$end])];
        } else {
            $sql = $statements[(unpack('V', substr($asked . "\0\0\0\0", 1, 4))[1] ?? 0) - 1] ?? 'select 1';
            $answer = str_starts_with($sql, 'select') ? result($sql, $isOld, $state) : [ok($state)];
        }
        $asked = yield $answer;
    }
}

/**
 * The bytes of an answer, damaged when it is its turn.
 *
 * @param list<string> $packets
 * @return array{string, bool} And whether the server hangs up after them.
 */
function framed(array $packets, int &$number, bool $isDamaged): array
{
    if (!$isDamaged || $packets === []) {
        return [implode('', array_map(static function (string $packet) use (&$number): string {
            return substr(pack('V', strlen($packet)), 0, 3) . chr($number++ % 256) . $packet;
        }, $packets)), false];
    }
    $which = mt_rand(0, count($packets) - 1);
    $what = mt_rand(0, 21);
    $packet = &$packets[$which];
    $at = mt_rand(0, max(0, strlen($packet) - 1));
    match (true) {
        $what < 3 => $packet = substr_replace($packet, nasty(), $at, mt_rand(0, 9)),
        $what < 5 => $packet = substr_replace($packet, nasty(), pick([0, 1, 2, 9, $at]), 0),
        $what < 7 => $packet = substr_replace($packet, chr((ord($packet[$at] ?? "\0") + mt_rand(1, 255)) % 256 ?: 1), $at, 1),
        $what < 9 => $packet = substr($packet, 0, $at),
        $what === 9 => $packet = '',
        $what === 10 => $packet .= str_repeat(nasty(), mt_rand(1, 50)),
        $what === 11 => $packet = pick([refusal(), ok(), "\xFE", "\xFE\0\0\2\0", "\xFF", "\xFF\1", "\0", "\1\4", "\1\3", "\1"]),
        $what === 12 => array_splice($packets, $which, 0, [pick([refusal(), ok(), "\xFE", "\xFE\0\0\2\0", '', "\1\4", $packet])]),
        $what === 13 => array_splice($packets, $which, mt_rand(1, 3)),
        $what === 14 => $packets = array_fill(0, pick([10, 1000, 70_000]), pick([strlen($packet) < 100 ? $packet : "\1", "\1\4", "\1", "\xFEmysql_native_password\0abc"])),
        // Columns: how many there are, in the first packet of a statement and in that of a result.
        $what === 15 => $packets[0] = strlen($packets[0]) > 9 ? substr_replace($packets[0], pick(["\xFF\xFF", "\0\0", pack('v', mt_rand(0, 65535))]), pick([5, 7]), 2) : nasty(),
        $what === 16 => shuffle($packets),
        default => null,
    };
    unset($packet);
    $which = min($which, max(0, count($packets) - 1));
    $bytes = '';
    foreach ($packets as $index => $packet) {
        $length = strlen($packet);
        if ($index === $which && $what === 17) {
            $length = max(0, pick([$length - 1, $length + 1, 0, $length + mt_rand(1, 300), 16_000_000, 16_000_001, 0xFFFFFF, mt_rand(0, $length)]));
        }
        $bytes .= substr(pack('V', $length), 0, 3) . chr($what === 18 ? mt_rand(0, 169) : $number % 256) . $packet;
        $number++;
    }

    return match ($what) {
        19, 20 => [substr($bytes, 0, mt_rand(0, strlen($bytes))), true],
        default => [$bytes, false],
    };
}

/**
 * Databases that say what is right, but too late or without end. Whoever asks has to get away from them, and not from one that is only slow.
 *
 * @return list<string> What went wrong.
 */
function late(string $program): array
{
    $frame = static fn(string $packet, int $number): string => substr(pack('V', strlen($packet)), 0, 3) . chr($number % 256) . $packet;
    $row = static fn(int $size): string => $frame("\0\0" . pack('P', 1) . "\xFD" . substr(pack('V', $size), 0, 3) . str_repeat('x', $size), 4);
    $columns = $frame("\2", 1) . $frame(column('id', 8), 2) . $frame(column('t', 253), 3);
    $end = $frame("\xFE\0\0\2\0\0\0", 5);
    // What it sends after so many seconds.
    $bytes = static fn(string $text, int $size): array => array_combine(range(1, (int) ceil(strlen($text) / $size)), str_split($text, $size));
    do {
        $hello = $frame(hello(false), 0);
    } while (!str_contains($hello, 'caching'));
    $slow = 'The database sends too slowly';
    $unwanted = 'for 30 seconds the database still sent rows that nobody wants';
    // What it is asked, what it sends at once, and then after so many seconds, or rows as fast as it can. Then what the program says: a mistake
    // after 30 seconds, or what it prints.
    $cases = [
        'a login, byte by byte' => ['all script', null, $bytes($hello, 1), $slow],
        'a row, byte by byte' => ['all script', $columns, $bytes($row(90), 1), $slow],
        'a row, byte by byte, in a piece' => ['all piece', $columns, $bytes($row(90), 1), $slow],
        // Which of the two it is: the database is not to be had now, or nobody has said how many rows there may be.
        'no answer at all, in an attempt' => ['all attempt', '', [], 'Unavailable: The database did not answer within 30 seconds.'],
        'a row, byte by byte, in an attempt' => ['all attempt', $columns, $bytes($row(90), 1), "Unavailable: {$slow}"],
        'rows without end in an attempt' => ['inside attempt', $columns, null, 'Wrong: The function of `mysql.each` has failed, and '],
        'rows without end' => ['first script', $columns, null, $unwanted],
        'rows without end in a transaction' => ['inside script', $columns, null, $unwanted],
        'rows without end in a transaction in a piece' => ['inside piece', $columns, null, $unwanted],
        'a row each second that nobody wants' => ['inside script', $columns, $bytes(str_repeat($row(9), 99), strlen($row(9))), $slow],
        'a row now and then' => ['all script', $columns, [12 => $row(9), 24 => $row(9), 36 => $row(9) . $end], "3 9\n"],
        'a large row that takes long' => ['all script', $columns, $bytes($row(5_000_000) . $end, 130_000), "1 5000000\n"],
    ];
    $many = str_repeat($row(9), 3000);
    $all = [];
    foreach ($cases as $name => [$way, $atOnce]) {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $process = proc_open(['taskset', '-c', processors(), $program, (string) stream_socket_get_name($listener, false), ...explode(' ', $way)], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        $socket = stream_socket_accept($listener, 5);
        stream_set_blocking($socket, false);
        $atOnce === null || fwrite($socket, $hello);
        // The last three: when it began to be late, for how many seconds it is, and what does not fit into the socket yet.
        $all[$name] = [$process, $pipes, $socket, $atOnce === null ? microtime(true) : null, 0, ''];
    }
    [$wrong, $read, $isLoggedIn] = [[], [], []];
    while ($all !== []) {
        usleep(1000);
        foreach ($all as $name => [$process, $pipes, $socket, $since, $count, $left]) {
            [, $atOnce, $later, $expected] = $cases[$name];
            $status = proc_get_status($process);
            $took = microtime(true) - ($since ?? microtime(true));
            if (!$status['running'] || $took > 50) {
                $status['running'] && proc_terminate($process, SIGKILL);
                $said = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
                $isRight = str_ends_with($expected, "\n") ? $said === $expected && $took > 35 : str_contains($said, $expected) && $status['exitcode'] === 1 && $took > 28 && $took < 36;
                $isRight || $wrong[] = "{$name}: after " . round($took, 1) . ' seconds, with the status ' . $status['exitcode'] . ': ' . substr($said, 0, 300);
                fclose($socket);
                proc_close($process);
                unset($all[$name]);
                continue;
            }
            if ($since !== null) {
                if ($later === null) {
                    // What did not fit comes first, or a row would be broken.
                    $left = $left === '' ? $many : $left;
                } elseif ($took >= $count + 1) {
                    $left .= $later[++$count] ?? '';
                }
                $left = $left === '' ? '' : substr($left, (int) @fwrite($socket, $left));
                [$all[$name][4], $all[$name][5]] = [$count, $left];
                continue;
            }
            $read[$name] = ($read[$name] ?? '') . @fread($socket, 65536);
            while (strlen($read[$name]) >= 4 && strlen($read[$name]) >= 4 + ($length = unpack('V', substr($read[$name], 0, 3) . "\0")[1])) {
                $number = ord($read[$name][3]) + 1;
                $asked = substr($read[$name], 4, $length);
                $read[$name] = substr($read[$name], 4 + $length);
                fwrite($socket, match (true) {
                    !isset($isLoggedIn[$name]) => $frame("\0\0\0\2\0\0\0", $number),
                    $asked[0] === "\x03" => $frame("\0\0\0\3\0\0\0", 1),
                    $asked[0] === "\x16" => $frame("\0" . pack('Vvv', 1, 2, 0) . "\0\0\0", 1) . $frame(column('id', 8), 2) . $frame(column('t', 253), 3),
                    $asked[0] === "\x17" => $atOnce,
                    default => '',
                });
                $isLoggedIn[$name] = true;
                if ($asked[0] === "\x17") {
                    $all[$name][3] = microtime(true);
                }
            }
        }
    }

    return $wrong;
}

$isShown = ($argv[3] ?? '') === 'show';
$seconds = $isShown ? 60 : (int) ($argv[1] ?? 60);
$seed = $isShown ? (int) $argv[1] : (int) ($argv[2] ?? random_int(1, 1_000_000));
$listener = stream_socket_server('tcp://127.0.0.1:0');
$directory = '/dev/shm/peptest-fuzz-' . bin2hex(random_bytes(6));
mkdir($directory, 0o700);
register_shutdown_function(static function () use ($directory): void {
    exec('rm -rf ' . escapeshellarg($directory));
});
$compiler = new Compiler(str_replace('ADDRESS', (string) stream_socket_get_name($listener, false), PROGRAM), 'fuzz.pep');
foreach ([1, 2] as $checking) {
    $program = $compiler->with($checking, false)->compile();
    if (is_array($program)) {
        exit("fuzz.pep:{$program[0]->position->line}: {$program[0]->getMessage()}\n");
    }
    file_put_contents("{$directory}/program{$checking}", $program);
    chmod("{$directory}/program{$checking}", 0o700);
}
$processor = processors();
$wrong = 0;
$kinds = [];

/** @return array{int, string, string, bool, int} The status of the program, what it said, its errors, whether it had to be ended, and its memory in KB. */
$play = static function (int $number) use ($seed, $listener, $directory, $processor, $isShown): array {
    mt_srand($seed * 1_000_003 + $number);
    $way = mt_rand(0, 17);
    // Which answers are damaged. Counting all connections, the first is the hello.
    $damaged = array_fill_keys(array_map(static fn(): int => pick([mt_rand(0, 3), mt_rand(2, 30)]), range(1, pick([1, 1, 1, 2, 3]))), true);
    $isSlow = mt_rand(0, 9) === 0;
    // Rows without an end: more than anybody may keep.
    $isEndless = mt_rand(0, 399) === 0;
    $process = proc_open(['taskset', '-c', $processor, "{$directory}/program" . ($number % 2 + 1), (string) $way], [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$directory}/output", 'w'], 2 => ['file', "{$directory}/errors", 'w']], $pipes);
    $id = proc_get_status($process)['pid'];
    $sockets = $servers = $read = $numbers = [];
    $answers = $memory = 0;
    $from = $last = microtime(true);
    $say = static function (string $who, string $bytes) use ($isShown): void {
        $isShown && print($who . ' ' . strlen($bytes) . ': ' . chunk_split(bin2hex(substr($bytes, 0, 400)), 8, ' ') . (strlen($bytes) > 400 ? '...' : '') . "\n");
    };
    $isEnded = false;
    // At once, as one that copies without an end soon has all memory of the machine.
    $isTooMuch = static function () use ($id, &$memory): bool {
        if (preg_match('/^VmHWM:\s+(\d+)/m', (string) @file_get_contents("/proc/{$id}/status"), $found) === 1) {
            $memory = max($memory, (int) $found[1]);
        }

        return $memory > LIMIT;
    };
    $send = static function (int $key, ?array $packets) use ($isTooMuch, &$sockets, &$servers, &$numbers, &$answers, &$isEndless, $damaged, $isSlow, $say): void {
        $isLast = false;
        if ($isEndless && count($packets ?? []) > 4 && strlen($packets[count($packets) - 2]) < 40 && strlen($packets[count($packets) - 2]) > 9) {
            // Then it hangs up.
            $isEndless = false;
            $row = $packets[count($packets) - 2];
            $frame = substr(pack('V', strlen($row)), 0, 3) . "\1{$row}";
            [$bytes] = framed(array_slice($packets, 0, -1), $numbers[$key], false);
            $bytes .= str_repeat($frame, intdiv(44_000_000, strlen($frame)));
            $isLast = true;
        } else {
            [$bytes, $isLast] = framed($packets ?? [], $numbers[$key], isset($damaged[$answers]));
        }
        $answers += $packets === [] ? 0 : 1;
        $say("server {$key}", $bytes);
        $size = $isSlow && strlen($bytes) < 3000 ? mt_rand(1, 20) : 1 << 20;
        for ($at = 0; $at < strlen($bytes); $at += $count) {
            $count = @fwrite($sockets[$key], substr($bytes, $at, $size));
            if ($count === false || $count === 0 || ($at % (1 << 20) === 0 && $at > 0 && $isTooMuch())) {
                // It has gone, takes nothing for a second, or has had more than enough.
                $isLast = true;
                break;
            }
            $size < 100 && usleep(100);
        }
        if ($isLast) {
            fclose($sockets[$key]);
            unset($sockets[$key], $servers[$key]);
        }
    };
    while (proc_get_status($process)['running']) {
        $ready = [$listener, ...$sockets];
        $none = null;
        $count = stream_select($ready, $none, $none, 0, 2000);
        $now = microtime(true);
        if ($isTooMuch() || $now - $from > 10) {
            $isEnded = $memory <= LIMIT;
            proc_terminate($process, SIGKILL);
            break;
        }
        if ($count === 0) {
            // It works for long when it has to lock its password.
            $isWaiting = preg_match('/^State:\s+S/m', (string) @file_get_contents("/proc/{$id}/status")) === 1;
            $last = $isWaiting ? $last : $now;
            if ($now - $last > 0.012 && $sockets !== []) {
                // Everybody waits: the program for more than there is.
                array_map(fclose(...), $sockets);
                $sockets = $servers = [];
            }
            continue;
        }
        $last = $now;
        if (in_array($listener, $ready, true)) {
            $socket = stream_socket_accept($listener);
            stream_set_timeout($socket, 1);
            $sockets[] = $socket;
            $key = array_key_last($sockets);
            $read[$key] = '';
            $numbers[$key] = 0;
            $servers[$key] = served();
            $send($key, $servers[$key]->current());
        }
        foreach ($ready as $socket) {
            $key = array_search($socket, $sockets, true);
            if ($key === false) {
                continue;
            }
            $bytes = @fread($socket, 1 << 20);
            if ($bytes === false || $bytes === '') {
                fclose($socket);
                unset($sockets[$key], $servers[$key]);
                continue;
            }
            $say("program {$key}", $bytes);
            $read[$key] .= $bytes;
            while (isset($sockets[$key]) && strlen($read[$key]) >= 4 && strlen($read[$key]) >= 4 + ($length = unpack('V', substr($read[$key], 0, 3) . "\0")[1])) {
                $numbers[$key] = ord($read[$key][3]) + 1;
                $packet = substr($read[$key], 4, $length);
                $read[$key] = substr($read[$key], 4 + $length);
                $send($key, $servers[$key]->send($packet));
            }
        }
    }
    array_map(fclose(...), $sockets);
    $status = proc_get_status($process);
    proc_close($process);

    return [$status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'], (string) file_get_contents("{$directory}/output"), (string) file_get_contents("{$directory}/errors"), $isEnded, $memory];
};

$number = $isShown ? (int) $argv[2] : 0;
for ($end = microtime(true) + $seconds; microtime(true) < $end && $wrong < 10; $number++) {
    [$status, $output, $errors, $isEnded, $memory] = $play($number);
    if ($isShown) {
        echo "status {$status}, {$memory} KB\n{$output}{$errors}";
        break;
    }
    // Checking says at the end how many blocks nobody has freed. And what the database says can have more than one line.
    $lines = preg_split('/\n/', (string) preg_replace('/^0 \d+$/m', '', $errors), -1, PREG_SPLIT_NO_EMPTY);
    $problem = match (true) {
        $memory > LIMIT => "it has used {$memory} KB",
        $isEnded => 'it did not end within 10 seconds',
        $status !== 0 && $status !== 1 => "it crashed, with the status {$status}",
        // Also when it ends well: a `rollback` after a deadlock may go wrong, and then the next try has another connection.
        ($status === 1 || $lines !== []) && preg_match('/^(fuzz\.pep(:\d+:\d+)?  |At the end of a (request|transaction): )/', $lines[0] ?? '') !== 1 => 'it does not say what is wrong',
        $status === 0 && !str_ends_with($output, "end\n") => 'it did not come to its end',
        str_contains($output, 'aaaaaaaa') || str_contains($errors, "\xAA\xAA") || str_contains($output, '-6148914691236517206') => 'it tells junk',
        str_contains($output . $errors, bin2hex('secret-canary')) || str_contains($errors, 'secret-canary') => 'it tells the password',
        default => null,
    };
    $kind = $status === 0 ? (str_contains($output, 'mistake') ? 'mistakes in it' : 'right') : 'ended by a mistake';
    $kinds[$kind] = ($kinds[$kind] ?? 0) + 1;
    if ($problem !== null) {
        $wrong++;
        echo "{$number}: {$problem}\n  ", substr((string) json_encode($lines, JSON_INVALID_UTF8_SUBSTITUTE), 0, 600), "\n  ", substr((string) json_encode($output, JSON_INVALID_UTF8_SUBSTITUTE), -300), "\n  php tests/fuzz-mysql.php {$seed} {$number} show\n";
    }
}
if (!$isShown) {
    file_put_contents("{$directory}/late", (new Compiler(LATE, 'late.pep'))->compile());
    chmod("{$directory}/late", 0o700);
    foreach (late("{$directory}/late") as $problem) {
        $wrong++;
        echo "late: {$problem}\n";
    }
    ksort($kinds);
    echo $wrong === 0 ? "nothing found in {$number} programs" : "{$wrong} found in {$number} programs", " (seed {$seed}); ", json_encode($kinds), "\n";
    exit($wrong === 0 ? 0 : 1);
}
