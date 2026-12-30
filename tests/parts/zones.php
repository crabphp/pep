<?php

declare(strict_types=1);

// Time zones: against Python, which reads the same files of the system, with odd and broken files, and used wrongly.

require __DIR__ . '/../support.php';

$python = trim((string) shell_exec('command -v python3'));
$hasZones = is_file('/usr/share/zoneinfo/Europe/Amsterdam');
$hasZones || print("zones: no /usr/share/zoneinfo here, which the package tzdata brings, so most was not tried\n");

const SHOW = <<<'PEP'

    fn show(zone: string, year: int, month: int, day: int, hour: int, minute: int): string fails time.NoZone, time.NoMoment {
        let date = time.Date { year, month, day, hour, minute }
        let one = time.iso(time.fromLocal(zone, date)?)
        match time.local(zone, date)? {
            Once { moment } -> "once {time.iso(moment)} {one}"
            Twice { first, second } -> "twice {time.iso(first)} {time.iso(second)} {one}"
            Never { moment, shows } -> "never {time.iso(moment)} {shows.day}. {shows.hour}:{shows.minute} {one}"
        }
    }

    PEP;

modes('UTC needs no file', <<<'PEP'
    print("{time.offset("UTC", 0)?} {time.offset("UTC", int.max)?} {time.offset("UTC", int.min)?}")
    print(show("UTC", 2026, 1, 2, 3, 4)?)
    print(show("UTC", 2026, 1, 31, 24, 0)?)
    PEP . SHOW, "0 0 0\nonce 2026-01-02T03:04:00Z 2026-01-02T03:04:00Z\nonce 2026-02-01T00:00:00Z 2026-02-01T00:00:00Z\n");

// None of these names may come to Linux as a path, though most of them lead to a file with a zone.
$noNames = ['""', '"/usr/share/zoneinfo/UTC"', '"/UTC"', '"../zoneinfo/Europe/Amsterdam"', '"Europe/../Europe/Amsterdam"', '"./UTC"', '"Europe//Amsterdam"', '"Europe/Amsterdam/"', '"Europe/Amsterdam" + [0].fromBytes()', '" Europe/Amsterdam"', '"Europe/Amsterdam\n"', '"Éurope"', '"posix/Europe/Amsterdam"', '"right/Europe/Amsterdam"', '"tzdata.zi"', '"/"', '"."'];
$listed = implode(', ', $noNames);
modes('what is no name of a zone', <<<PEP
    for zone in [{$listed}] {
        let _ = time.offset(zone, 0) catch { time.NoZone { zone: same, problem } -> { print(if same == zone { problem } else { same })
            0 } }
    }
    let date = time.Date { year: 2026 }
    let a = if time.fromLocal("a b", date) catch { _ -> -1 } == -1 { true } else { false }
    let b = match time.local("a b", date) catch { _ -> time.Local.Once { moment: 5 } } { Once { moment } -> moment == 5, _ -> false }
    print("{a} {b}")
    PEP, str_repeat("this is no name of a zone, such as Europe/Amsterdam\n", count($noNames)) . "true true\n");

if ($hasZones) {
    modes('where clocks are odd', <<<'PEP'
        print("{time.offset("Asia/Kathmandu", 0)?} {time.offset("Asia/Kathmandu", 1000000000)?} {time.offset("Asia/Ho_Chi_Minh", 1000000000)?} {time.offset("Etc/GMT+5", 0)?}")
        // Half an hour more in summer.
        print(show("Australia/Lord_Howe", 2026, 4, 5, 1, 45)?)
        print(show("Australia/Lord_Howe", 2026, 10, 4, 2, 15)?)
        // There was no 30 December 2011.
        print(show("Pacific/Apia", 2011, 12, 30, 12, 0)?)
        print(show("Pacific/Apia", 2011, 12, 31, 0, 0)?)
        // An hour less in Ramadan.
        print(show("Africa/Casablanca", 2025, 2, 23, 2, 30)?)
        print(show("Africa/Casablanca", 2025, 4, 6, 2, 30)?)
        // The last summer time was that of 2019.
        print("{time.offset("America/Sao_Paulo", 1546300800)?} {time.offset("America/Sao_Paulo", 1767225600)?} {time.offset("America/Sao_Paulo", 4000000000)?}")
        // Two hours at once.
        print(show("Antarctica/Troll", 2026, 3, 29, 1, 30)?)
        print(show("Antarctica/Troll", 2026, 10, 25, 1, 30)?)
        // A rule that goes on, with the winter as what differs.
        print(show("Europe/Dublin", 2050, 10, 30, 1, 30)?)
        // What is too much goes on in the next.
        print(show("Europe/Amsterdam", 2026, 2, 57, 2, 30)?)
        print("{time.offset("Europe/Amsterdam", int.max)?} {time.offset("Europe/Amsterdam", int.min)?}")
        PEP . SHOW, <<<'TEXT'
        19800 20700 25200 -18000
        twice 2026-04-04T14:45:00Z 2026-04-04T15:15:00Z 2026-04-04T14:45:00Z
        never 2026-10-03T15:30:00Z 4. 2:30 2026-10-03T15:30:00Z
        never 2011-12-30T10:00:00Z 31. 0:0 2011-12-30T10:00:00Z
        once 2011-12-30T10:00:00Z 2011-12-30T10:00:00Z
        twice 2025-02-23T01:30:00Z 2025-02-23T02:30:00Z 2025-02-23T01:30:00Z
        never 2025-04-06T02:00:00Z 6. 3:0 2025-04-06T02:00:00Z
        -7200 -10800 -10800
        never 2026-03-29T01:00:00Z 29. 3:0 2026-03-29T01:00:00Z
        twice 2026-10-24T23:30:00Z 2026-10-25T01:30:00Z 2026-10-24T23:30:00Z
        twice 2050-10-30T00:30:00Z 2050-10-30T01:30:00Z 2050-10-30T00:30:00Z
        never 2026-03-29T01:00:00Z 29. 3:0 2026-03-29T01:00:00Z
        3600 1050

        TEXT);

    modes('no such zone, and pieces of work', <<<'PEP'
        for zone in ["Europe/Amsterdm", "europe/amsterdam", "Europe", "x".repeat(3000)] {
            let _ = time.offset(zone, 0) catch { time.NoZone { problem } -> { print(problem)
                0 } }
        }
        let all = async.map(["Europe/Paris", "Asia/Tokyo", "America/New_York", "No/Where", "Europe/Paris"], fn(zone) {
            time.sleep(0)
            "{time.offset(zone, 0) catch { _ -> return "none" }}"
        })
        print(all.join(" "))
        PEP, str_repeat("there is no such zone in /usr/share/zoneinfo\n", 4) . "3600 32400 -18000 none 3600\n");

    // A name comes from anybody, so one that is not there leaves nothing behind, also not in one round.
    [$output] = program(<<<'PEP'
        fn used(): int { (file.read("/proc/self/statm") catch { _ -> "0 0" }).split(" ")[1].toInt() ?? 0 }
        fn asked(i: int): int { time.offset("Nowhere/N{i}", 0) catch { _ -> 1 } + time.offset("a b{i}", 0) catch { _ -> 1 } }
        let mut sum = asked(0)
        let before = used()
        for i in 0..20000 { sum += asked(i) }
        print("{sum} {used() - before < 100}")
        PEP);
    same('names that are not there leave nothing', "40002 true\n", $output);
}

same('uncaught', ['', "test.pep:1:28  time.NoZone { zone: a b, problem: this is no name of a zone, such as Europe/Amsterdam }\n", 1], program('print(time.offset("a b", 0)?)'));

foreach ([
    'print(time.offset("UTC", 0))' => '`time.offset` can fail with `time.NoZone`. Pass that on with `?`, or handle it with `catch`.',
    'print(time.offset(0, "UTC")?)' => '`time.offset` needs a `string`, and this is an `int`.',
    'let m: int = time.local("UTC", time.Date { year: 2026 })?' => '`m` is an `int`, but this is `time.Local`.',
    'print(match time.local("UTC", time.Date { year: 2026 })? { Once { moment } -> moment })' => 'This `match` does not handle `Twice` and `Never`.',
    'print(time.fromLocal("UTC", 0)?)' => '`time.fromLocal` needs `time.Date`, and this is an `int`.',
    'fn f(): int { time.offset("UTC", 0)? }' => 'This function has to say that it can fail with `time.NoZone`.',
] as $source => $message) {
    same("refused: {$source}", "refused: {$message}", program($source)[1]);
}

// Reads questions from standard input, and gives the answers as tests/zones.py does. ZONE( finds a zone.
const ASK = <<<'PEP'
    let mut z = 0
    let mut name = ""
    for line in program.input().lines() {
        let words = line.split(" ")
        let number = words[1].toInt() ?? 0
        if words[0] == "zone" {
            name = words[1]
            z = @zone_in(FOLDER, name)?
            print(line)
        } else if words[0] == "offset" {
            print(@zone_offset(z, number))
        } else if words[0] == "date" {
            let n = words.slice(1).map(fn(one) { one.toInt() ?? 0 })
            print(told(name, time.Date { year: n[0], month: n[1], day: n[2], hour: n[3], minute: n[4], second: n[5] }))
        } else {
            print(shown(@zone_local(z, number)))
        }
    }

    fn shown(local: time.Local): string {
        match local {
            Once { moment } -> "{moment}"
            Twice { first, second } -> "{first} {second}"
            Never { moment, shows } -> "never {moment} {time.from(shows)}"
        }
    }

    fn told(name: string, date: time.Date): string {
        let local = time.local(name, date) catch {
            time.NoMoment { date: same } -> return if same == date { "no moment" } else { "another date" }
            time.NoZone -> return "no zone"
        }
        let one = time.fromLocal(name, date) catch { _ -> return "time.fromLocal fails" }
        let isOne = match local { Once { moment } -> one == moment, Twice { first } -> one == first, Never { moment } -> one == moment }
        if isOne { shown(local) } else { "time.fromLocal says {one}" }
    }

    PEP;

/** The first line that differs, with its question, or an empty text. */
$difference = static function (string $questions, string $expected, string $got): string {
    [$questions, $expected, $got] = array_map(static fn(string $text): array => explode("\n", $text), [$questions, $expected, $got]);
    $zone = '';
    foreach ($expected as $i => $line) {
        $zone = str_starts_with($questions[$i], 'zone') ? $questions[$i] : $zone;
        if ($line !== ($got[$i] ?? null)) {
            return "{$zone}, {$questions[$i]}: expected {$line}, got " . ($got[$i] ?? 'nothing');
        }
    }

    return '';
};

if ($python === '' || !$hasZones) {
    echo "zones: no python3 or no zones here, nothing was compared\n";
} else {
    $folder = files(['empty' => '']);
    [, $errors, $status] = execute([$python, (string) realpath(__DIR__ . '/../zones.py'), (string) $seed, $folder]);
    same('Python answers', ['', 0], [$errors, $status]);
    foreach (['every zone of the system' => [$folder, '/usr/share/zoneinfo', 400_000], 'rules written in other ways' => ["{$folder}/made", "{$folder}/made", 20_000]] as $name => [$about, $zones, $atLeast]) {
        [$questions, $expected] = [(string) file_get_contents("{$about}/questions"), (string) file_get_contents("{$about}/answers")];
        same("{$name}: enough questions", true, substr_count($questions, "\n") > $atLeast);
        [$output, $errors, $status] = raw(str_replace('FOLDER', "\"{$zones}\"", ASK), ['zones', 'time', 'program'], $questions);
        same("{$name}, as Python says", ['', '', 0], [$difference($questions, $expected, $output), $errors, $status]);
    }
}

// A file with a list of changes, the offsets they lead to, and the rule for what comes after.
$file = static function (array $changes, array $offsets, string $rule, int $first = 0): string {
    $half = static fn(array $changes, array $offsets): string => 'TZif2' . str_repeat("\0", 15) . pack('N6', 0, 0, 0, count($changes), count($offsets), 4)
        . implode('', array_map(static fn(int $one): string => pack('J', $one), $changes)) . implode('', array_map(chr(...), array_slice(array_keys($offsets), 1)))
        . implode('', array_map(static fn(int $one): string => pack('N', $one & 0xFFFFFFFF) . "\0\0", $offsets)) . "ABC\0";

    return $half([], [$first]) . $half($changes, [$first, ...$offsets]) . "\n{$rule}\n";
};
$whole = $file([0, 1000], [3600, -7200], 'ABC2');
$put = static fn(string $text, int $at, string $new): string => substr_replace($text, $new, $at, strlen($new));
// The first half has 44 + 6 + 4 bytes, and so the second starts at 54, its changes at 98, their kinds at 114 and the offsets at 116.
$files = [
    'Whole' => [$whole, '0 3600 -7200'],
    'Lasts' => [$file([0, 1000], [3600, 7200], ''), '0 3600 7200'],
    'Nothing/There' => [$file([], [], '', 60), '60 60 60'],
    'Empty' => ['', ''],
    'Text' => [str_repeat('no zone ', 40), ''],
    'Old' => [$put($put($whole, 4, "\0"), 58, "\0"), ''],
    'OldInside' => [$put($whole, 58, "\0"), ''],
    'NoTypes' => [$put($whole, 90, pack('N', 0)), ''],
    'Many' => [$put($whole, 86, "\xff\xff\xff\xff"), ''],
    'ManyInFirst' => [$put($whole, 32, "\xff\xff\xff\xff"), ''],
    'Leap' => [$put(substr_replace($whole, str_repeat("\0", 12), -6, 0), 82, pack('N', 1)), ''],
    'NoSuchKind' => [$put($whole, 115, "\3"), ''],
    'Backwards' => [$file([1000, 0], [3600, -7200], 'ABC2'), ''],
    'Twice' => [$file([1000, 1000], [3600, -7200], 'ABC2'), ''],
    'TooFar' => [$file([0, 1000], [93600, -7200], 'ABC2'), ''],
    'Ends' => [$file([PHP_INT_MIN, PHP_INT_MAX], [-93599, 93599], 'ABC2'), '-93599 -93599 -93599'],
    'TwoLines' => ["{$whole}ABC2\n", ''],
    'NoEnd' => [substr($whole, 0, -1), ''],
    'TooLarge' => [$put($whole . str_repeat("\0", 70_000), 94, pack('N', 70_004)), ''],
];
foreach (['ABC', 'AB1C', '2', 'ABC25', 'ABC2:60', 'ABC2:', 'ABC--2', '<ABC2', '<>2', 'ABC2 ', 'ABC2DEF', 'ABC2DEF,', 'ABC2DEF,M3.5.0', 'ABC2DEF,M3.5.0,', 'ABC2DEF,M13.5.0,M10.5.0', 'ABC2DEF,M0.5.0,M10.5.0', 'ABC2DEF,M3.6.0,M10.5.0', 'ABC2DEF,M3.0.0,M10.5.0', 'ABC2DEF,M3.5.7,M10.5.0', 'ABC2DEF,M3.5,M10.5.0', 'ABC2DEF,J0,J60',
    'ABC2DEF,J366,J60', 'ABC2DEF,366,J60', 'ABC2DEF,J1/168,J60', 'ABC2DEF,J1/,J60', 'ABC2DEF,J1,J60,J70', 'ABC2DEF25,J1,J60', ':America/New_York', "ABC2\0"] as $i => $rule) {
    $files["Rule{$i}"] = [$file([0, 1000], [3600, -7200], $rule), ''];
}
$zones = files(array_map(static fn(array $one): string => $one[0], $files));
mkdir("{$zones}/Folder");
// Nobody writes into this one, so who waits for that waits for ever.
execute(['mkfifo', "{$zones}/Pipe"]);
// One that has a whole zone in it is no file with a zone either.
execute(['mkfifo', "{$zones}/Filled"]);
$filled = fopen("{$zones}/Filled", 'r+');
fwrite($filled, $whole);
symlink('/dev/zero', "{$zones}/Device");
symlink('Loop', "{$zones}/Loop");
[$output, $errors, $status] = raw(<<<'PEP'
    let lines = program.input().lines()
    let folder = lines[0]
    fn asked(folder: string, name: string): string {
        let z = @zone_in(folder, name) catch { time.NoZone { problem } -> return problem.replace(folder, "FOLDER") }
        "{@zone_offset(z, -1)} {@zone_offset(z, 0)} {@zone_offset(z, 1000)}"
    }
    for name in lines.slice(1) { print("{name} {asked(folder, name)}") }
    print(asked(folder + "/not-there", "Any"))
    PEP, ['zones', 'time', 'program'], "{$zones}\n" . implode("\n", [...array_keys($files), 'Pipe', 'Filled', 'Device', 'Folder', 'Loop', 'Whole/Inside']));
$broken = 'its file in FOLDER is broken, or of a kind that is not read';
$expected = array_map(static fn(string $name, array $one): string => "{$name} " . ($one[1] === '' ? $broken : $one[1]), array_keys($files), $files);
same('files that are broken', [[...$expected, "Pipe {$broken}", "Filled {$broken}", "Device {$broken}", 'Folder there is no such zone in FOLDER', 'Loop its file in FOLDER cannot be read, as Linux says no with the number 40', 'Whole/Inside there is no such zone in FOLDER', 'there is no FOLDER on this machine, which the package tzdata brings'], '', 0], [explode("\n", rtrim($output)), $errors, $status]);

// Two ways to write a rule that Python reads in another way than POSIX and Linux: a day that counts from 0 with the 29th of February,
// and an offset that never ends. glibc agrees: TZ=ABC0DEF,120/0,300/0 date -d 2028-04-30.
$at = static fn(string $date): int => (int) gmdate('U', strtotime("{$date} UTC"));
$rules = files(['Days' => $file([], [], 'ABC0DEF,120/0,300/0'), 'Always' => $file([], [], 'ABC5DEF,0/0,J365/25'), 'South' => $file([], [], 'ABC0DEF,300/0,59/0')]);
$asked = ['Days' => ['2027-04-30 23:59:59' => 0, '2027-05-01' => 3600, '2027-10-27 22:59:59' => 3600, '2027-10-27 23:00' => 0, '2028-04-29 23:59:59' => 0, '2028-04-30' => 3600, '2028-10-26 22:59:59' => 3600, '2028-10-26 23:00' => 0],
    'Always' => ['2027-12-31 23:59:59' => -14400, '2028-01-01 03:59:59' => -14400, '2028-01-01 04:00' => -14400, '2028-01-01 05:00' => -14400, '2028-07-01' => -14400, '2029-01-01 04:30' => -14400],
    'South' => ['2027-01-01' => 3600, '2027-02-28 22:59:59' => 3600, '2027-02-28 23:00' => 0, '2027-10-27 23:59:59' => 0, '2027-10-28' => 3600, '2028-02-28 23:00' => 0]];
$questions = $expected = '';
foreach ($asked as $name => $moments) {
    $questions .= "zone {$name}\n" . implode('', array_map(static fn(string $date): string => 'offset ' . $at($date) . "\n", array_keys($moments)));
    $expected .= "zone {$name}\n" . implode("\n", $moments) . "\n";
}
[$output, $errors, $status] = raw(str_replace('FOLDER', "\"{$rules}\"", ASK), ['zones', 'time', 'program'], $questions);
same('rules as POSIX has them', ['', '', 0], [$difference($questions, $expected, $output), $errors, $status]);

// A change can be in the year next to its own: 2 January 06:00 of the next year, and 31 December of the one before. By hand and with
// glibc, TZ=ABC0DEF,J365/30,0/3 date -d @1798765200, as Python looks only at the year itself.
$rules = files(['Late' => $file([], [], 'ABC0DEF,J365/30,0/3'), 'Early' => $file([], [], 'ABC5DEF,J1/-22,J1/-5')]);
$questions = "zone Late\noffset 1798765200\nzone Early\nlocal 13569390000\noffset 13569404400\noffset 13569408000\n";
[$output, $errors, $status] = raw(str_replace('FOLDER', "\"{$rules}\"", ASK), ['zones', 'time', 'program'], $questions);
same('a change outside of its year', ["zone Late\n3600\nzone Early\n13569404400\n-14400\n-14400\n", '', 0], [$output, $errors, $status]);

// Cut off anywhere, and with other bytes in it. The last byte is at the end of a page, and Linux ends whoever reads the next one.
$samples = [$whole, $file([0], [3600], 'CET-1CEST,M3.5.0,M10.5.0/3'), $file([5], [0], '<-02>2<-01>,J60/-1,300/25:30:15'), ...$hasZones ? [(string) file_get_contents('/usr/share/zoneinfo/Asia/Kathmandu')] : []];
[$output, $errors, $status] = raw(<<<'PEP'
    let room = @map_memory(8192)
    // mprotect: the second page may not be touched.
    @syscall(10, room + 4096, 4096, 0, 0, 0, 0)
    let name = @word("Any")

    fn isRead(name: int, data: int, size: int): bool {
        if !@zone_parse(name, data, size) { return false }
        let z = @get(61)
        for moment in [int.min, -5000000000, 0, 1000, 1800000000, 5000000000, int.max] {
            let offset = @zone_offset(z, moment)
            assert offset > -93600 && offset < 93600
            if moment > int.min && moment < int.max {
                assert @zone_next(z, moment) > moment
                @zone_local(z, moment)
            }
        }
        // munmap
        @syscall(11, z, 136 + @load(z + 8) * 16 + 19, 0, 0, 0, 0)
        true
    }

    let lines = program.input().lines()
    // Any numbers that differ with the seed.
    let mut random = lines[0].toInt() ?? 1
    let mut whole = 0
    let mut cut = 0
    let mut changed = 0
    for line in lines.slice(1) {
        let data = line.fromHex() ?? ""
        let from = @word(data) + 16
        for size in 0..data.len + 1 {
            let place = room + 4096 - size
            @copy(place, from, size)
            if isRead(name, place, size) { if size == data.len { whole += 1 } else { cut += 1 } }
        }
        let place = room + 4096 - data.len
        for i in 0..5000 {
            @copy(place, from, data.len)
            for _ in 0..i % 3 + 1 {
                random = (random * 1103515245 + 12345) % 2147483648
                let at = random / 8 % data.len
                random = (random * 1103515245 + 12345) % 2147483648
                @store_byte(place + at, random / 1024 % 256)
            }
            if isRead(name, place, data.len) { changed += 1 }
        }
    }
    print("{whole} {cut} {changed > 100}")
    PEP, ['zones', 'time', 'program'], "{$seed}\n" . implode("\n", array_map(bin2hex(...), $samples)));
same('cut off and changed files', [count($samples) . " 0 true\n", '', 0], [$output, $errors, $status]);

// What was read once is kept: another file, or none, changes nothing until the program starts again. What was not there is looked for again.
[$output, $errors, $status] = raw(<<<'PEP'
    let folder = program.input()
    fn asked(folder: string, name: string): int { @zone_offset(@zone_in(folder, name) catch { _ -> return -1 }, 5000) }
    print("{asked(folder, "A")} {asked(folder, "B")}")
    file.rename(folder + "/A", folder + "/B")?
    file.rename(folder + "/New", folder + "/A")?
    print("{asked(folder, "A")} {asked(folder, "B")}")
    file.delete(folder + "/A")?
    print("{asked(folder, "A")} {asked(folder, "C")}")
    PEP, ['zones', 'time', 'program', 'file'], files(['A' => $whole, 'New' => $file([], [], 'ABC-5')]));
same('a zone is read once', ["-7200 -1\n-7200 -7200\n-7200 -1\n", '', 0], [$output, $errors, $status]);

// UTC without any file, each zone read once also when it shares its row with others (there are 64), and no file left open.
$many = files(array_fill_keys(array_map(static fn(int $i): string => "Zone{$i}", range(0, 299)), $whole));
[$output, $errors, $status] = raw(<<<'PEP'
    let folder = program.input()
    print(@zone_offset(@zone_in("/not/there", "UTC")?, 5000))
    let open = file.list("/proc/self/fd")?.len
    let mut first: list<int> = []
    let mut again: list<int> = []
    for i in 0..300 { first.push(@zone_in(folder, "Zone{i}")?) }
    for i in 0..300 { again.push(@zone_in(folder, "Zone{i}")?) }
    for i in 0..300 { let _ = @zone_in(folder, "Folder{i}") catch { _ -> 0 } }
    print("{first.unique().len} {first == again} {file.list("/proc/self/fd")?.len - open}")
    PEP, ['zones', 'time', 'program', 'file'], $many);
same('UTC, many zones and their files', ["0\n300 true 0\n", '', 0], [$output, $errors, $status]);

// What the reviewer of this found: such a date ran for ever, or was in 1970. Somebody can send it, so it is no mistake either.
modes('dates near the ends of int', <<<'PEP'
    for zone in ["UTC", "Europe/Amsterdam"] {
        for text in ["\{\"year\":292277026596,\"month\":12}", "\{\"year\":-292277022657,\"day\":28}", "\{\"year\":9223372036854775807,\"month\":9223372036854775807}", "\{\"year\":2026,\"second\":-9223372036854775808}"] {
            let date: time.Date = json.read(text)?
            print(time.fromLocal(zone, date) catch { time.NoMoment -> 1, time.NoZone -> 2 })
        }
    }
    PEP, $hasZones ? str_repeat("1\n", 8) : str_repeat("1\n", 4) . str_repeat("2\n", 4));
same('uncaught, too far', ['', "test.pep:1:73  time.NoMoment { date: ... }\n", 1], program('print(time.fromLocal("UTC", time.Date { year: 292277026596, month: 12 })?)'));
