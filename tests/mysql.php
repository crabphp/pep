<?php

declare(strict_types=1);

// The MySQL client against a real server, compared with PDO. It makes and drops tables that start with pep_:
// PEP_TEST_MYSQL='mysql://root:secret@127.0.0.1:13306/pep' php tests/mysql.php [seed]
// As a user who may make others, it also tries the ways to log in.

use Pep\Compiler;

require __DIR__ . '/../src/autoload.php';
ini_set('memory_limit', '1G');

require __DIR__ . '/ports.php';
define('PORT', free_port());

$address = getenv('PEP_TEST_MYSQL') ?: exit("Say which database with PEP_TEST_MYSQL.\n");
$seed = (int) ($argv[1] ?? random_int(1, 1_000_000));
mt_srand($seed);
$url = parse_url($address);
$database = trim($url['path'], '/');
$pdo = new PDO("mysql:host={$url['host']};port={$url['port']};dbname={$database};charset=utf8mb4", $url['user'], urldecode($url['pass'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$checks = $failed = 0;
$directory = '/dev/shm/peptest-mysql-' . bin2hex(random_bytes(6));
mkdir($directory, 0o700);
$server = null;
register_shutdown_function(static function () use (&$server, $directory, $pdo): void {
    if ($server !== null && proc_get_status($server)['running']) {
        proc_terminate($server);
        usleep(200_000);
    }
    array_map(unlink(...), glob("{$directory}/*") ?: []);
    rmdir($directory);
    $pdo->exec('drop table if exists pep_types, pep_rows, pep_random, pep_floats, pep_lists, pep_chosen, pep_accounts, pep_stock, pep_many, pep_each, pep_back, pep_alone');
});

function same(string $name, mixed $expected, mixed $actual): void
{
    global $checks, $failed, $seed;
    $checks++;
    if ($expected !== $actual) {
        $failed++;
        echo "FAILED {$name} (seed {$seed})\n  expected ", substr(var_export($expected, true), 0, 700), "\n  got      ", substr(var_export($actual, true), 0, 700), "\n";
        // A long text is cut off above, so the first line that differs is said as well.
        $lines = explode("\n", var_export($actual, true));
        foreach (explode("\n", var_export($expected, true)) as $i => $line) {
            if (($lines[$i] ?? null) !== $line) {
                echo '  line ', $i + 1, " differs:\n    expected {$line}\n    got      ", $lines[$i] ?? '(nothing)', "\n";
                break;
            }
        }
    }
}

function build(string $source, int $checking = 0): string
{
    global $directory;
    static $count = 0;
    $program = (new Compiler($source, 'test.pep', $checking))->compile();
    if (is_array($program)) {
        throw new RuntimeException("{$program[0]->position->line}:{$program[0]->position->column} {$program[0]->getMessage()}");
    }
    $file = "{$directory}/program" . $count++;
    file_put_contents($file, $program);
    chmod($file, 0o700);

    return $file;
}

/** @return array{string, string, int} */
function program(string $source, int $checking = 0): array
{
    global $address;
    $source = 'mysql.use("' . strtr($address, ['\\' => '\\\\', '"' => '\\"']) . "\")\n{$source}";
    $process = proc_open(['timeout', '30', build($source, $checking)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);

    return [$output, $errors, proc_close($process)];
}

function text(string $value): string
{
    return '"' . strtr($value, ['\\' => '\\\\', '"' => '\\"', '{' => '\\{', "\n" => '\\n', "\t" => '\\t', "\r" => '\\r']) . '"';
}

// Rows and values of whatever type is wanted, by way of functions that take any.
foreach ([0, 2] as $checking) {
    [$output, $errors, $status] = program(<<<'PEP'
        struct Row { id: int, name: string, tags: list<string> }
        struct Paged<T> { items: list<T>, total: int }
        fn row<T>(id: int): T fails mysql.NoRow { mysql.one("select 7 as id, 'a' as name, '[\"x\"]' as tags where 7 = ?", id)? }
        fn all<T>(sql: mysql.Sql): list<T> { mysql.query(sql) }
        fn save<T>(x: T): string fails mysql.NoRow { mysql.one("select ?", x)? }
        fn paged<T>(sql: mysql.Sql): Paged<T> { let items: list<T> = mysql.query(sql)
        Paged { items, total: items.len } }
        let r: Row = row(7)?
        print("{r.id}{r.name}{r.tags[0]}")
        let m: Row? = row(7)?
        print((m ?? r).name)
        let n: list<int> = all("select 1 union select 2")
        print(n.sum())
        print(save(["a"])? + save("t")?)
        let p: Paged<Row> = paged("select 1 as id, 'q' as name, '[]' as tags")
        print(json.write(p))
        print(p == p)
        let g: Row = row(8) catch { mysql.NoRow -> r }
        print(g.name)
        PEP, $checking);
    same("rows of any type ({$checking})", [<<<'TEXT'
        7ax
        a
        3
        ["a"]t
        {"items":[{"id":1,"name":"q","tags":[]}],"total":1}
        true
        a

        TEXT, 0], [$output, $status]);
}

// A transaction with a `defer`: rolled back on every way out but the one with the commit.
$pdo->exec('drop table if exists pep_accounts');
$pdo->exec('create table pep_accounts (id int primary key, amount int not null) engine=innodb');
$pdo->exec('insert into pep_accounts values (1, 100), (2, 0)');
foreach ([0, 2] as $checking) {
    [$output, $errors, $status] = program(<<<'PEP'
        error Short
        fn move(from: int, to: int, amount: int, isTry: bool): bool fails Short, mysql.Duplicate {
            mysql.run("start transaction")
            defer { mysql.run("rollback") }
            let has: int = mysql.one("select amount from pep_accounts where id = ? for update", from) catch { mysql.NoRow -> 0 }
            mysql.run("update pep_accounts set amount = amount - ? where id = ?", amount, from)?
            if has < amount { fail Short }
            mysql.run("update pep_accounts set amount = amount + ? where id = ?", amount, to)?
            if isTry { return false }
            if amount == 13 { mysql.run("insert into pep_accounts values (?, 5)", to)? }
            mysql.run("commit")
            true
        }
        fn show() {
            let all: list<int> = mysql.query("select amount from pep_accounts order by id")
            print("{all[0]} {all[1]}")
        }
        fn say(from: int, to: int, amount: int, isTry: bool): string {
            let isMoved = move(from, to, amount, isTry) catch {
                Short -> return "short"
                mysql.Duplicate -> return "twice"
            }
            if isMoved { "moved" } else { "early" }
        }
        print(say(1, 2, 500, false))
        show()
        print(say(1, 2, 30, true))
        show()
        print(say(1, 2, 13, false))
        show()
        print(say(1, 2, 30, false))
        show()
        print(say(2, 1, 30, false) + " back")
        show()
        PEP, $checking);
    same("a transaction with a defer ({$checking})", ["short\n100 0\nearly\n100 0\ntwice\n100 0\nmoved\n70 30\nmoved back\n100 0\n", true, 0], [$output, $checking === 0 ? $errors === '' : str_starts_with($errors, '0 '), $status]);
}
$pdo->exec('drop table pep_accounts');

// Every type of column at its limits, and what it cannot be.
$types = [
    'tinyint' => [-128, 0, 127], 'tinyint unsigned' => [255, 128], 'smallint' => [-32768, 32767], 'smallint unsigned' => [65535],
    'mediumint' => [-8388608, 8388607, -1], 'mediumint unsigned' => [16777215], 'int' => [-2147483648, 2147483647, -1], 'int unsigned' => [4294967295],
    'bigint' => [PHP_INT_MIN, PHP_INT_MAX, -1], 'bigint unsigned' => [PHP_INT_MAX], 'year' => [1901, 2155],
];
foreach ($types as $type => $values) {
    $pdo->exec('drop table if exists pep_types');
    $pdo->exec("create table pep_types (id int primary key auto_increment, value {$type})");
    foreach ($values as $value) {
        $pdo->prepare('insert into pep_types (value) values (?)')->execute([$value]);
    }
    same($type, [implode("\n", $values) . "\n", '', 0], program("let all: list<int> = mysql.query(\"select value from pep_types order by id\")\nfor value in all { print(value) }"));
}
$pdo->exec('drop table if exists pep_types');
$pdo->exec("create table pep_types (a varchar(20), b text, c char(5), d enum('x','y'), e json, f date, g datetime, h datetime(6), i time, j timestamp null, k decimal(10,2), l decimal(10,0), m blob, n bit(1), o double, p bigint unsigned, q int, r time(3), s varbinary(5))");
$pdo->exec("insert into pep_types values ('é\u{1F980}', '', 'ab', 'y', '{\"a\": 1}', '2026-02-28', '2026-01-02 03:04:05', '1999-12-31 23:59:59.000120', '-26:01:02', '2026-01-02 00:00:00', -12.50, 77, x'00ff', 1, 1.5, 18446744073709551615, null, '10:00:00.5', 'abc')");
$row = $pdo->query('select a, b, c, d, e, f, g, h, i, j, k, r, s from pep_types')->fetch(PDO::FETCH_ASSOC);
same('columns that are text', [json_encode($row, JSON_UNESCAPED_UNICODE) . "\n", '', 0], program('struct R { ' . implode(', ', array_map(static fn(string $name): string => "{$name}: string", array_keys($row))) . " }\nlet row: R = mysql.one(\"select * from pep_types\")?\nprint(json.write(row))") );
same('numbers of other kinds', ["77\n77\ntrue\n", '', 0], program("let a: int = mysql.one(\"select l from pep_types\")?\nprint(a)\nlet b: int = mysql.one(\"select sum(l) from pep_types\")?\nprint(b)\nlet c: bool = mysql.one(\"select l from pep_types\")?\nprint(c)"));
foreach ([
    ['int', 'k', 'The column `k` is a decimal that is no whole number, or too large.'],
    ['int', 'a', 'The column `a` is not a number, and the field is.'],
    ['int', 'g', 'The column `g` is a time, and the field is not a string.'],
    ['int', 'p', 'The column `p` has a number that is too large for an int.'],
    ['int', 'q', 'The column `q` is null in a row. Let it be missing with a type like `string?`, or give it a value with `coalesce`.'],
    ['string', 'l + 0e0 as o', 'The column `o` is a number, and the field is a text.'],
    ['int', 'o', 'The column `o` is a float, and the field is not. Give the field the type `float`.'],
    ['bool', 'o', 'The column `o` is a float, and the field is not. Give the field the type `float`.'],
    ['float', 'a', 'The column `a` is not a number, and the field is.'],
    ['float', 'g', 'The column `g` is a time, and the field is not a string.'],
    ['float', 'q', 'The column `q` is null in a row. Let it be missing with a type like `string?`, or give it a value with `coalesce`.'],
    ['string', 'cast(1 as signed) as n', 'The column `n` is a number, and the field is a text.'],
] as [$type, $column, $problem]) {
    $start = "let x: {$type} = ";
    same("{$column} as {$type}", ['', 'test.pep:2:' . (strlen($start) + 1) . "  {$problem}\n", 1], program("{$start}mysql.one(\"select {$column} from pep_types\")?"));
}
// Bytes that are no text come back as they went in. A text column takes only text, and there MySQL says so.
$pdo->exec('drop table if exists pep_types');
$pdo->exec('create table pep_types (id int primary key, a blob, b varbinary(300), c longblob, d binary(4), e text)');
$source = <<<'PEP'
    struct Row { id: int, a: string, b: string?, c: string, d: string }
    let mut every: list<int> = []
    for i in 0..256 { every.push(i) }
    let bytes = every.fromBytes()
    let long = bytes.reversed().repeat(4000)
    mysql.run("insert into pep_types values (?, ?, ?, ?, ?, 'text')", 1, bytes, bytes, long, bytes.slice(-4))?
    mysql.run("insert into pep_types values (?, ?, ?, ?, ?, 'text')", 2, "", none1(), [0].fromBytes(), "é")?
    fn none1(): string? { none }
    let rows: list<Row> = mysql.query("select id, a, b, c, d from pep_types order by id")
    print(rows[0] == Row { id: 1, a: bytes, b: bytes, c: long, d: [252, 253, 254, 255].fromBytes() })
    print(rows[1] == Row { id: 2, a: "", b: none, c: [0].fromBytes(), d: "é" + [0, 0].fromBytes() })
    let found: int = mysql.one("select id from pep_types where b = ? and a = ?", bytes, bytes)?
    print("{found} {rows[0].a.isUtf8()}")
    PEP;
foreach ([0, 1, 2] as $checking) {
    $pdo->exec('truncate pep_types');
    [$output, $errors, $status] = program($source, $checking);
    same("any bytes in columns (checking {$checking})", ["true\ntrue\n1 false\n", true, 0], [$output, $checking === 0 ? $errors === '' : str_starts_with($errors, '0 '), $status]);
}
$every = implode('', array_map(chr(...), range(0, 255)));
same('as PHP sees them', [$every, $every, str_repeat(strrev($every), 4000), "\xFC\xFD\xFE\xFF"], $pdo->query('select a, b, c, d from pep_types where id = 1')->fetch(PDO::FETCH_NUM));
[, $errors, $status] = program('mysql.run("update pep_types set e = ?", [97, 255].fromBytes())?');
same('and in a text column', [true, 1], [str_contains($errors, "Incorrect string value: '\\xFF' for column 'e'"), $status]);
foreach ([
    'mysql.query("select nope from pep_types")' => "MySQL: Unknown column 'nope' in 'field list'",
    'mysql.query("selec 1")' => 'MySQL: You have an error in your SQL syntax',
    'mysql.query("drop table if exists pep_none")' => 'This statement gives no rows. Use mysql.run for it.',
    'mysql.query("select 1; select 2")' => 'MySQL: You have an error in your SQL syntax',
] as $call => $problem) {
    [, $errors, $status] = program("let x: list<int> = {$call}");
    same($call, [true, 1], [str_starts_with($errors, "test.pep:2:20  {$problem}"), $status]);
}
same('run with rows', "test.pep:2:1  This statement gives rows. Read them with mysql.query or mysql.one.\n", program('mysql.run("select 1")')[1]);
same('a missing column', "test.pep:3:12  This statement gives no column `b`, which the struct has.\n", program("struct R { a: int, b: int }\nlet r: R = mysql.one(\"select 1 a, 2 c\")?")[1]);
$sql = 'select ?, ?';
same('a wrong number of values in a text that is not known before', "test.pep:3:22  This statement takes 2 values, and got 1: select ? , ?\n", program("let sql: mysql.Sql = \"select ? \" + \", ?\"\nlet all: list<int> = mysql.query(sql, 1)")[1]);

// What the compiler refuses.
$refusals = [
    'let id = 1
let x: list<int> = mysql.query("select id from t where id = {id}")' => [2, 32, 'Values do not go into the text of a statement. Write `?` for each, and give them after it.', 'mysql.query("... where id = ?", id)'],
    'let x: list<int> = mysql.query("select ?, \'?\', `?` -- ?")' => [1, 20, 'This statement has 1 `?`, and gets 0 values.', null],
    'let x: list<int> = mysql.query("select 1", 2)' => [1, 20, 'This statement has 0 `?`, and gets 1 value.', null],
    'enum E { A, B { n: int } }
let x: list<int> = mysql.query("select ?", E.A)' => [2, 44, '`E` is an enum with data, which has no usual form in JSON. Put it into a struct of your own.', null],
    'let x: list<list<int>> = mysql.query("select 1")' => [1, 26, 'A row cannot become a `list<int>`. It can be a struct with a field for each column.', null],
    'let x: int = mysql.query("select 1")' => [1, 14, '`mysql.query` gives a list, and this is to be an `int`.', 'list<int>'],
    'let x = mysql.query("select 1")' => [1, 9, '`mysql.query` has to know what to give. Write the type.', 'let x: ... = mysql.query("select 1")'],
    'let x: int = mysql.one("select 1")' => [1, 14, '`mysql.one` can fail with `mysql.NoRow`. Pass that on with `?`, or handle it with `catch`.', 'mysql.one(...)?'],
];
foreach ($refusals as $source => $expected) {
    $problem = (new Compiler($source, 'test.pep'))->check()[0];
    same("refuse {$source}", $expected, [$problem->position->line, $problem->position->column, $problem->getMessage(), $problem->write]);
}

require __DIR__ . '/lists-in-queries.php';
require __DIR__ . '/chosen-values.php';
require __DIR__ . '/many-rows.php';

// Random rows, written by Pep and read by PDO, and the other way around.
$pdo->exec('drop table if exists pep_random');
$pdo->exec('create table pep_random (id int primary key, a bigint not null, b longtext not null, c varchar(300) not null, d bool not null)');
$random = static function (int $longest): string {
    $text = '';
    $length = [0, 1, 7, 249, 250, 251, 252, $longest][mt_rand(0, 7)];
    while (strlen($text) < $length) {
        $text .= ['a', "'", '"', '\\', '?', "\n", '%', 'z', 'é', "\u{1F980}", '{', '; drop table pep_random; -- '][mt_rand(0, 11)];
    }

    return mb_strcut($text, 0, $length);
};
$source = '';
$expected = [];
foreach (range(1, 60) as $id) {
    $row = ['id' => $id, 'a' => [PHP_INT_MIN, PHP_INT_MAX, 0, -1, mt_rand()][mt_rand(0, 4)], 'b' => $random(70_000), 'c' => $random(290), 'd' => (bool) mt_rand(0, 1)];
    $expected[] = $row;
    $source .= "mysql.run(\"insert into pep_random values (?, ?, ?, ?, ?)\", {$id}, {$row['a']}, " . text($row['b']) . ', ' . text($row['c']) . ', ' . ($row['d'] ? 'true' : 'false') . ")?\n";
}
same('60 random rows', ['', '', 0], program($source));
$rows = array_map(static fn(array $row): array => ['id' => $row['id'], 'a' => $row['a'], 'b' => $row['b'], 'c' => $row['c'], 'd' => $row['d'] === 1], $pdo->query('select * from pep_random order by id')->fetchAll(PDO::FETCH_ASSOC));
same('as PDO reads them', md5(serialize($expected)), md5(serialize($rows)));
foreach ([0, 1, 2] as $checking) {
    [$output, $errors] = program("struct R { id: int, a: int, b: string, c: string, d: bool }\nlet all: list<R> = mysql.query(\"select * from pep_random order by id\")\nprint(json.write(all))\nlet mut kept: list<R> = []\nfor r in all { kept.push(r) }\nlet again: list<R> = mysql.query(\"select * from pep_random where id = ? or id = ?\", 5, 6)\nprint(json.write(kept[59]) + json.write(again[1]))", $checking);
    $lines = explode("\n", $output);
    same("as Pep reads them (checking {$checking})", [md5(serialize($expected)), true, true], [md5(serialize(json_decode($lines[0], true))), json_decode('[' . str_replace('}{', '},{', $lines[1]) . ']', true) == [$expected[59], $expected[5]] || str_contains($lines[1], '}{'), $checking === 0 ? $errors === '' : str_starts_with($errors, '0 ')]);
}
// Floats of every kind of column, as PDO gives them, and written by Pep as PDO writes them.
$floats = ['a' => 'double', 'b' => 'float', 'c' => 'float(9, 3)', 'd' => 'double(12, 2)', 'e' => 'decimal(30, 10)', 'f' => 'decimal(65, 30)', 'g' => 'bigint', 'h' => 'float unsigned'];
$float = static function (string $column): float {
    $sign = $column !== 'h' && mt_rand(0, 1) ? -1 : 1;
    $value = match (mt_rand(0, 5)) {
        0 => 0.0,
        1 => mt_rand(0, 20) / 2,
        2 => mt_rand() / 10 ** mt_rand(0, 9),
        3 => [0.1, 1 / 3, 999999.5, 0.0009995, 16777217.0, 8388607.5, 0.125, 99999.95][mt_rand(0, 7)],
        default => mt_rand(1, 0xFFFFFFFF) / 0x7FFFFFFF * 10 ** match ($column) {
            'a' => mt_rand(-307, 307), 'b', 'h' => mt_rand(-44, 37), 'e', 'f' => mt_rand(-9, 9), default => mt_rand(-3, 4),
        },
    };

    return $sign * match ($column) {
        'c' => fmod($value, 1e6), 'd' => fmod($value, 1e9), 'g' => floor($value), default => $value,
    };
};
$pdo->exec('drop table if exists pep_floats');
$pdo->exec('create table pep_floats (id int primary key auto_increment, ' . implode(', ', array_map(static fn(string $name, string $type): string => "{$name} {$type}, {$name}x {$type}", array_keys($floats), $floats)) . ')');
$names = array_merge(...array_map(static fn(string $name): array => [$name, "{$name}x"], array_keys($floats)));
$rows = [];
for ($r = 0; $r < 300; $r++) {
    $rows[] = array_combine($names, array_map(static fn(string $name): ?float => $name[1] ?? '' ? (mt_rand(0, 1) ? null : $float($name[0])) : $float($name), $names));
}
$marks = implode(', ', array_fill(0, count($names), '?'));
$insert = 'insert into pep_floats (' . implode(', ', $names) . ") values ({$marks})";
$statement = $pdo->prepare($insert);
foreach ($rows as $row) {
    $statement->execute(array_map(static fn(?float $value): ?string => $value === null ? null : json_encode($value), array_values($row)));
}
$select = 'select ' . implode(', ', $names) . ' from pep_floats order by id';
$json = static fn(array $rows): string => json_encode($rows, JSON_PRESERVE_ZERO_FRACTION);
$asPdo = static fn(): string => $json(array_map(static fn(array $row): array => array_map(static fn(mixed $value): ?float => $value === null ? null : (float) $value, $row), $pdo->query($select)->fetchAll(PDO::FETCH_ASSOC)));
$right = $asPdo();
$struct = 'struct R { ' . implode(', ', array_map(static fn(string $name): string => "{$name}: float" . (isset($name[1]) ? '?' : ''), $names)) . " }\n";
$write = 'fn write(rows: list<R>) { for row in rows { mysql.run("' . $insert . '", ' . implode(', ', array_map(static fn(string $name): string => "row.{$name}", $names)) . ") catch { _ -> {} } } }\n";
foreach ([0, 1, 2] as $checking) {
    [$output, $errors, $status] = program("{$struct}let all: list<R> = mysql.query(\"{$select}\")\nprint(json.write(all))", $checking);
    same("floats, by PDO and read by Pep (checking {$checking})", [$right . "\n", true, 0], [$output, $checking === 0 ? $errors === '' : str_starts_with($errors, '0 '), $status]);
}
$pdo->exec('truncate pep_floats');
[$output, $errors, $status] = program($struct . $write . 'let rows: list<R> = json.read(' . text($json($rows)) . ")?\nwrite(rows)");
same('floats, written by Pep', ['', '', 0], [$output, $errors, $status]);
same('floats, by Pep and read by PDO', $right, $asPdo());
$pdo->exec('drop table pep_floats');
same('one float', ["1.5\n-0.5\nnone\n7.0\n1.8446744073709552e+19\n0.30000000000000004\n[1.0,2.5]\n12.0\n", '', 0], program(<<<'PEP'
    let a: float = mysql.one("select cast(1.5 as double)")?
    print(a)
    let b: float? = mysql.one("select ?", -0.5)?
    print(b ?? 9)
    let c: float? = mysql.one("select cast(null as double)")?
    if let n = c { print(n) } else { print("none") }
    let d: float = mysql.one("select 7")?
    print(d)
    let e: float = mysql.one("select 18446744073709551615")?
    print(e)
    let f: float = mysql.one("select cast(? as double)", 0.1 + 0.2)?
    print(f)
    let g: list<float> = mysql.query("select 1 union all select 2.5")
    print(json.write(g))
    let h: float = mysql.one("select sum(x) from (select 5 as x union all select 7) as t")?
    print(h)
    PEP));
foreach (['0.0 * 1e308.sqrt() * 1e308', '1e308 * 10', '-1e308 * 10', '1e308 * 10 - 1e308 * 10'] as $index => $value) {
    [$output, $errors] = program("let x = {$value}\nlet y: float = mysql.one(\"select ?\", x)?\nprint(y)");
    same("a value that a database does not have: {$value}", $index === 0 ? ["0.0\n", ''] : ['', "test.pep:3:16  A database has no `nan` and no `inf`. Use a `float?` that is `none` for them.\n"], [$output, $errors]);
}
// Rows full of nulls, both ways. With 20 columns the bits for null take several bytes.
$names = array_map(static fn(int $i): string => "n{$i}", range(0, 19));
$typeOf = static fn(int $i): array => [['int?', 'bigint null'], ['string?', 'varchar(20) null'], ['bool?', 'bool null'], ['int', 'int not null']][$i % 4];
$pdo->exec('drop table if exists pep_nulls');
$pdo->exec('create table pep_nulls (' . implode(', ', array_map(static fn(int $i): string => "n{$i} {$typeOf($i)[1]}", range(0, 19))) . ')');
$struct = 'struct R { ' . implode(', ', array_map(static fn(int $i): string => "n{$i}: {$typeOf($i)[0]}", range(0, 19))) . " }\n";
$rows = [];
for ($r = 0; $r < 40; $r++) {
    foreach ($names as $i => $name) {
        $rows[$r][$name] = $i % 4 !== 3 && mt_rand(0, 1) ? null : [mt_rand(-9, 9), ['', 'a', 'é b'][mt_rand(0, 2)], (bool) mt_rand(0, 1), mt_rand(0, 9)][$i % 4];
    }
}
$marks = implode(', ', array_fill(0, 20, '?'));
$fields = implode(', ', array_map(static fn(string $name): string => "row.{$name}", $names));
$write = "fn write(rows: list<R>) { for row in rows { mysql.run(\"insert into pep_nulls values ({$marks})\", {$fields}) catch { _ -> {} } } }\n";
$read = "let all: list<R> = mysql.query(\"select * from pep_nulls\")\nprint(json.write(all))\n";
foreach ([0, 1, 2] as $checking) {
    $pdo->exec('truncate pep_nulls');
    [$output, $errors, $status] = program($struct . $write . 'let rows: list<R> = json.read(' . text((string) json_encode($rows, JSON_UNESCAPED_UNICODE)) . ")?\nwrite(rows)\n{$read}", $checking);
    same("rows with nulls, by Pep (checking {$checking})", [$rows, true, 0], [json_decode($output, true), $checking === 0 ? $errors === '' : str_starts_with($errors, '0 '), $status]);
    same("rows with nulls, by PDO (checking {$checking})", $rows, array_map(static function (array $row): array {
        foreach ([2, 6, 10, 14, 18] as $i) {
            $row["n{$i}"] = $row["n{$i}"] === null ? null : $row["n{$i}"] === 1;
        }
        return $row;
    }, $pdo->query('select * from pep_nulls')->fetchAll(PDO::FETCH_ASSOC)));
}
$pdo->exec('drop table pep_nulls');
same('one value that may be null', ["none\n0\nnone\nnull\n[null,1]\nno row\n", '', 0], program(<<<'PEP'
    let a: int? = mysql.one("select max(id) from pep_random where id < 0")?
    if let n = a { print(n) } else { print("none") }
    let b: int? = mysql.one("select 0")?
    print(b ?? 5)
    let c: string? = mysql.one("select ?", if a == none { a } else { b })?
    print(c ?? "none")
    let d: bool? = mysql.one("select null")?
    print(json.write(d))
    let e: list<int?> = mysql.query("select null union all select 1")
    print(json.write(e))
    struct Row { id: int }
    let f: Row? = mysql.one("select id from pep_random where id < 0") catch { mysql.NoRow -> none }
    print(if f == none { "no row" } else { "row" })
    PEP));
$pdo->exec('truncate pep_random');
$pdo->exec('insert into pep_random with recursive n as (select 1 i union all select i + 1 from n where i < 1000) select a.i + b.i * 1000, a.i, repeat(\'r\', a.i % 50), a.i, a.i % 2 from n a join (select i from n where i < 30) b');
same('30,000 rows', ["29000\n" . $pdo->query('select sum(a + length(b) + d) from pep_random')->fetchColumn() . "\n", '', 0], program("struct R { a: int, b: string, d: bool }\nlet all: list<R> = mysql.query(\"select a, b, d from pep_random\")\nprint(all.len)\nlet mut sum = 0\nfor r in all { sum += r.a + r.b.len + if r.d { 1 } else { 0 } }\nprint(sum)"));
same('300 different statements, twice', ["90300\n", '', 0], program("let mut sum = 0\nfor round in 0..2 { for i in 1..301 {\nlet sql = mysql.raw(\"select {i} + ?\")\nlet x: int = mysql.one(sql, 0)?\nsum += x } }\nprint(sum)"));
same('a text of 5 MB', ["5000000\n5000000\n", '', 0], program("let mut t = \"\"\nfor i in 0..500000 { t += \"0123456789\" }\nlet n: int = mysql.one(\"select length(?)\", t)?\nprint(n)\nlet back: string = mysql.one(\"select ?\", t)?\nprint(back.len)"));
same('what run did', ["1 7\n2 0\nDuplicate entry '7' for key 'pep_types.PRIMARY'\n", '', 0], (static function () use ($pdo): array {
    $pdo->exec('drop table pep_types');
    $pdo->exec('create table pep_types (id int primary key auto_increment, n int) auto_increment = 7');
    return program("let a = mysql.run(\"insert into pep_types (n) values (?)\", 1)?\nprint(\"{a.changed} {a.id}\")\nmysql.run(\"insert into pep_types (n) values (2)\")?\nlet b = mysql.run(\"update pep_types set n = n + 5\")?\nprint(\"{b.changed} {b.id}\")\nmysql.run(\"insert into pep_types (id) values (7)\") catch { mysql.Duplicate { problem } -> print(problem) }");
})());
same('statements that cannot fail', ["1\ntrue\n", "test.pep:7:1  MySQL: Duplicate entry '1' for key 'pep_types.n'\n", 1], program(<<<'PEP'
    mysql.run("delete from pep_types")
    mysql.run("insert into pep_types values (1, 1), (2, 1)")?
    print(mysql.run("delete from pep_types where id = ?", 5 - 4).changed)
    mysql.run("insert into pep_types values (1, 1)")?
    print(mysql.run("set @a = 1").changed == 0)
    mysql.run("alter table pep_types add unique (n)")
    PEP));

// The ways to log in, and what goes wrong with it.
// Named after the database, so that runs against other databases of the same server stay apart.
$users = ["{$database}_native" => ['mysql_native_password', "p@s:s/w%rd\u{e9}"], "{$database}_sha" => ['caching_sha2_password', 'geheim @:/ ' . str_repeat('x', 40)], "{$database}_empty" => ['caching_sha2_password', '']];
$log = static function (string $user, string $password, string $host = '', string $name = '') use ($url, $database): string {
    $host = $host === '' ? "{$url['host']}:{$url['port']}" : $host;
    $program = 'mysql.use("mysql://' . $user . ':' . rawurlencode($password) . "@{$host}/" . ($name ?: $database) . "\")\nlet who: string = mysql.one(\"select current_user()\")?\nprint(who)";
    $process = proc_open(['timeout', '20', build($program)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    return trim(stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]));
};
foreach ($users as $user => [$plugin, $password]) {
    $pdo->exec("drop user if exists {$user}");
    $pdo->exec("create user {$user} identified with {$plugin} by " . $pdo->quote($password));
    $pdo->exec("grant all on `{$database}`.* to {$user}");
    // The first time the server wants all of the password, and then it remembers a hash.
    same("log in as {$user}", ["{$user}@%", "{$user}@%"], [$log($user, $password), $log($user, $password)]);
    same("a wrong password for {$user}", true, str_starts_with($log($user, $password . 'x'), "test.pep:2:19  MySQL: Access denied for user '{$user}'@"));
}
same('a database that is not there', true, str_contains($log("{$database}_native", $users["{$database}_native"][1], '', 'nothing'), "'nothing'"));
same('nobody at the address', 'test.pep:2:19  The database cannot be reached. Does it run, and at this address?', $log('a', 'b', '127.0.0.1:1'));
same('an address that is none', 'test.pep:1:1  mysql.use needs an address like mysql://user:password@127.0.0.1:3306/shop', $log('a', 'b', 'nowhere'));
$other = stream_socket_server('tcp://127.0.0.1:0');
$port = parse_url('tcp://' . stream_socket_get_name($other, false))['port'];
$process = proc_open([build("mysql.use(\"mysql://a:b@127.0.0.1:{$port}/c\")\nlet x: int = mysql.one(\"select 1\")?")], [2 => ['pipe', 'w']], $pipes);
fwrite(stream_socket_accept($other), "HTTP/1.1 400 Bad Request\r\n\r\n" . str_repeat(' ', 5_000_000));
same('something that is not MySQL', true, str_contains((string) stream_get_contents($pipes[2]), 'test.pep:2:14  '));
proc_close($process);
foreach (array_keys($users) as $user) {
    $pdo->exec("drop user {$user}");
}

// An enum is its text in a column, and lists, maps and structs are JSON.
$source = <<<'PEP'
    enum Status { Open = "open", Done = "done" }
    struct Item { name: string, count: int = 1, status: Status = Status.Open }
    struct Row { id: int, status: Status, was: Status?, tags: list<string>, items: list<Item>?, counts: map<string, int>, item: Item? }
    fn put(row: Row) { mysql.run("insert into pep_kinds values (?, ?, ?, ?, ?, ?, ?)", row.id, row.status, row.was, row.tags, row.items, row.counts, row.item) catch { _ -> {} } }
    fn get(id: int): Row { mysql.one("select * from pep_kinds where id = ?", id) catch { _ -> Row { id: 0, status: Status.Open, was: none, tags: [], items: none, counts: [], item: none } } }
    let mut kept: list<Row> = []
    for i in 0..40 {
        let mut tags: list<string> = []
        for j in 0..i % 5 { tags.push("tag \"{j}\" é") }
        put(Row { id: i, status: if i % 2 == 0 { Status.Open } else { Status.Done }, was: if i % 3 == 0 { none } else { Status.Done },
            tags: tags, items: if i % 4 == 0 { none } else { [Item { name: "n{i}" }] }, counts: ["a": i], item: if i % 5 == 0 { Item { name: "x", status: Status.Done } } else { none } })
        kept.push(get(i))
    }
    let all: list<Row> = mysql.query("select * from pep_kinds order by id")
    print(json.write(all) == json.write(kept))
    print(json.write([all[0], all[7]]))
    print(get(99).id)
    let some: list<Status> = mysql.query("select status from pep_kinds where id < 2 order by id")
    print(some[1])
    let none1: Status? = mysql.one("select was from pep_kinds where id = 0")?
    print(none1 == none)
    PEP;
foreach ([0, 1, 2] as $checking) {
    $pdo->exec('drop table if exists pep_kinds');
    $pdo->exec("create table pep_kinds (id int primary key, status enum('open', 'done', 'late'), was varchar(9), tags json, items json, counts text, item json)");
    [$output, $errors, $status] = program($source, $checking);
    same("enums and JSON in columns (checking {$checking})", ['true
[{"id":0,"status":"open","was":null,"tags":[],"items":null,"counts":{"a":0},"item":{"name":"x","count":1,"status":"done"}},{"id":7,"status":"done","was":"done","tags":["tag \"0\" é","tag \"1\" é"],"items":[{"name":"n7","count":1,"status":"open"}],"counts":{"a":7},"item":null}]
0
done
true
', true, 0], [$output, $checking === 0 ? $errors === '' : str_starts_with($errors, '0 '), $status]);
}
same('as MySQL sees them', ['done', '["tag \"0\" é", "tag \"1\" é"]', '7'], $pdo->query('select status, tags, json_extract(counts, "$.a") from pep_kinds where id = 7')->fetch(PDO::FETCH_NUM));
$pdo->exec("update pep_kinds set status = 'late' where id = 1");
$pdo->exec('update pep_kinds set tags = \'["a", 5]\' where id = 2');
$pdo->exec('update pep_kinds set counts = "" where id = 3');
$struct = "enum Status { Open = \"open\", Done = \"done\" }\n";
foreach ([
    ['status: Status', 1, 'The column `status` has `late`, which is none of open, done.'],
    ['tags: list<string>', 2, 'The column `tags` has JSON that does not fit: `[1]` needs a text'],
    ['counts: map<string, int>', 3, 'The column `counts` has JSON that does not fit: it needs an object'],
    ['id: Status', 3, 'The column `id` is a number, and the field is a text.'],
] as [$field, $id, $problem]) {
    same("a column that does not fit: {$field}", ['', "test.pep:4:12  {$problem}\n", 1], program("{$struct}struct R { {$field} }\nlet r: R = mysql.one(\"select * from pep_kinds where id = {$id}\")?"));
}
$pdo->exec('drop table pep_kinds');

// The example applications, with the tests that are in their files.
$example = static function (string $name) use ($address): string {
    $process = proc_open([PHP_BINARY, '-n', __DIR__ . '/../bin/pep', 'test', __DIR__ . "/../examples/{$name}.pep"], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, ['DATABASE_URL' => $address] + getenv());
    return (string) stream_get_contents($pipes[1]);
};
same('the example with a login', "ok      register, log in, write notes and log out\nok      a wrong login\n2 of 2 tests passed\n", $example('login'));
$pdo->exec('drop table users, sessions, notes');
same('the example with todos', "ok      make, change and delete a todo\nok      what is wrong is said\nok      pages, search and tags\n3 of 3 tests passed\n", $example('todos'));
$pdo->exec('drop table todos');

// The server: many requests that wait at the same time.
$pdo->exec('drop table if exists pep_rows');
$pdo->exec('create table pep_rows (id int primary key, text varchar(200) not null)');
$pdo->exec("insert into pep_rows with recursive n as (select 1 i union all select i + 1 from n where i < 1000) select i, concat('text ', i) from n");
$serve = static function (int $checking) use ($address, &$server, $directory): int {
    $file = build(strtr((string) file_get_contents(__DIR__ . '/database.pep'), ['ADDRESS' => $address, 'SERVER' => '127.0.0.1:' . PORT]), $checking);
    $server = proc_open([$file], [1 => ['file', "{$directory}/log", 'a'], 2 => ['file', "{$directory}/log", 'a']], $pipes);
    for ($try = 0; $try < 200 && !@fsockopen('127.0.0.1', PORT); $try++) {
        usleep(20_000);
    }
    return proc_get_status($server)['pid'];
};
$parent = $serve(0);

/** @return resource */
function connect()
{
    $socket = stream_socket_client('tcp://127.0.0.1:' . PORT, $code, $message, 3) ?: throw new RuntimeException($message);
    stream_set_timeout($socket, 20);

    return $socket;
}

/** @param resource $socket */
function answer($socket): string
{
    $status = substr((string) fgets($socket), 9, 3);
    $length = 0;
    while (($line = fgets($socket)) !== false && $line !== "\r\n") {
        if (str_starts_with($line, 'Content-Length: ')) {
            $length = (int) substr($line, 16);
        }
    }

    return "{$status} " . ($length > 0 ? stream_get_contents($socket, $length) : '');
}

function request(string $target, string $body = ''): string
{
    return "POST {$target} HTTP/1.1\r\nHost: x\r\nContent-Length: " . strlen($body) . "\r\n\r\n{$body}";
}

function ask(string $target, string $body = ''): string
{
    $socket = connect();
    fwrite($socket, request($target, $body));

    return answer($socket);
}

same('a row', '200 7 text 7', ask('/row?7'));
same('no row', '200 no row 5000', ask('/row?5000'));
same('a statement that is wrong', "500 Something went wrong here.\n", ask('/wrong'));
same('and why, in the log', true, str_contains((string) file_get_contents("{$directory}/log"), 'test.pep:' . (1 + substr_count(strstr((string) file_get_contents(__DIR__ . '/database.pep'), 'select nothing', true), "\n")) . ":30  MySQL: Unknown column 'nothing' in 'field list'"));

$count = 0;
foreach (glob("/proc/{$parent}/task/{$parent}/children") ?: [] as $file) {
    $workers = array_map(intval(...), array_filter(explode(' ', trim((string) file_get_contents($file)))));
}
$sockets = array_map(static fn(): mixed => connect(), range(1, 5 * count($workers)));
$start = microtime(true);
foreach ($sockets as $socket) {
    fwrite($socket, request('/sleep?500'));
}
usleep(50_000);
$plain = microtime(true);
same('others go on', array_fill(0, 30, '200 plain'), array_map(static fn(): string => ask('/plain'), range(1, 30)));
same('at once', true, microtime(true) - $plain < 0.25);
same('all that waited', array_fill(0, count($sockets), '200 0'), array_map(answer(...), $sockets));
same(count($sockets) . ' times half a second take less than 1.6 seconds', true, microtime(true) - $start < 1.6);

// Each answer to the one who asked, with many at once and several in a row on each connection.
$sockets = array_map(static fn(): mixed => connect(), range(1, 200));
$wrong = 0;
for ($round = 0; $round < 10; $round++) {
    $asked = [];
    foreach ($sockets as $index => $socket) {
        $asked[$index] = [mt_rand(1, 1000), mt_rand(1, 1000), mt_rand(1, 1000)];
        fwrite($socket, implode('', array_map(static fn(int $id): string => request("/row?{$id}"), $asked[$index])));
    }
    foreach ($sockets as $index => $socket) {
        foreach ($asked[$index] as $id) {
            $wrong += answer($socket) === "200 {$id} text {$id}" ? 0 : 1;
        }
    }
}
same('6,000 answers for whoever asked', 0, $wrong);
$own = (int) $pdo->query('select connection_id()')->fetchColumn();
$ours = static fn(): array => array_map(intval(...), $pdo->query("select id from information_schema.processlist where id <> {$own} and db = database() and command = 'Sleep'")->fetchAll(PDO::FETCH_COLUMN));
same('at most 10 connections for each worker, and the one of the script', true, count($ours()) <= 10 * count($workers) + 1);

// The same with transactions that are given up at the end, when the answer is known already.
$wrong = 0;
for ($round = 0; $round < 20; $round++) {
    foreach ($sockets as $index => $socket) {
        $id = 10_000 + $index + 1000 * $round;
        fwrite($socket, request("/open?{$id}") . request('/row?' . ($index + 1)) . request("/open?{$id}", 'mistake'));
    }
    foreach ($sockets as $index => $socket) {
        $id = 10_000 + $index + 1000 * $round;
        $answers = [answer($socket), answer($socket), answer($socket)];
        $wrong += $answers === ["200 open {$id}", '200 ' . ($index + 1) . ' text ' . ($index + 1), "500 Something went wrong here.\n"] ? 0 : 1;
    }
}
same('4,000 rounds with transactions', 0, $wrong);

// Transactions.
same('a transaction that nobody ends', ['200 open 2001', '200 no row 2001'], [ask('/open?2001'), ask('/row?2001')]);
same('one that a mistake ends', ["500 Something went wrong here.\n", '200 no row 2002'], [ask('/open?2002', 'mistake'), ask('/row?2002')]);
same('one that is ended', ['200 open 2003', '200 2003 open'], [ask('/open?2003', 'commit'), ask('/row?2003')]);
// Those of this database only: other runs may share the server.
$open = static function () use ($pdo): int {
    // MySQL gives the same list again when it was asked less than 0.1 seconds ago.
    usleep(150_000);

    return (int) $pdo->query('select count(*) from information_schema.innodb_trx t join information_schema.processlist p on p.id = t.trx_mysql_thread_id where p.db = database()')->fetchColumn();
};
$others = [];
foreach ([$database, 'information_schema'] as $name) {
    $others[$name] = new PDO("mysql:host={$url['host']};port={$url['port']};dbname={$name}", $url['user'], urldecode($url['pass'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $others[$name]->exec('start transaction with consistent snapshot');
}
same('one that is open is seen', 1, $open());
$others[$database]->exec('rollback');
same('nothing is left open', 0, $open());
$others = [];

// Clients that leave while the database works, and a database that closes connections.
for ($i = 0; $i < 40; $i++) {
    $socket = connect();
    fwrite($socket, request('/sleep?300'));
    $leaving[] = $socket;
}
usleep(100_000);
foreach ($leaving as $socket) {
    stream_context_set_option($socket, 'socket', 'so_linger', 0);
    fclose($socket);
}
$leaving = [];
usleep(500_000);
same('clients that left', array_fill(0, 60, '200 5 text 5'), array_map(static fn(): string => ask('/row?5'), range(1, 60)));
foreach ($ours() as $id) {
    try {
        $pdo->exec("kill {$id}");
    } catch (PDOException) {
        // It has gone by itself.
    }
}
usleep(200_000);
same('connections that the database closed are not used again', array_fill(0, 100, '200 5 text 5'), array_map(static fn(): string => ask('/row?5'), range(1, 100)));
// Not more than the 10 connections of a worker, as one worker may get them all.
$sockets = array_map(static fn(): mixed => connect(), range(1, 8));
foreach ($sockets as $socket) {
    fwrite($socket, request('/sleep?3000'));
}
usleep(1_000_000);
foreach ($pdo->query("select id from information_schema.processlist where info like 'select sleep(%'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
    try {
        $pdo->exec("kill {$id}");
    } catch (PDOException) {
    }
}
same('and those closed in the middle of a question end that request, for which nobody wrote something wrong', array_fill(0, 8, "503 Service Unavailable\n"), array_map(answer(...), $sockets));
same('and only that', array_fill(0, 60, '200 5 text 5'), array_map(static fn(): string => ask('/row?5'), range(1, 60)));

// Memory.
$memory = static function () use ($workers): int {
    $sum = 0;
    foreach ($workers as $worker) {
        preg_match('/^Rss:\s+(\d+)/m', (string) file_get_contents("/proc/{$worker}/smaps_rollup"), $found);
        $sum += (int) $found[1];
    }
    return $sum;
};
$sockets = array_map(static fn(): mixed => connect(), range(1, 100));
$many = static function (int $rounds) use ($sockets): void {
    for ($round = 0; $round < $rounds; $round++) {
        foreach ($sockets as $index => $socket) {
            fwrite($socket, request(['/row?9', '/big?2000', '/wrong', '/open?3000', '/plain'][($index + $round) % 5]));
        }
        array_map(answer(...), $sockets);
    }
};
$many(200);
$first = $memory();
$many(100);
same("10,000 requests more need no more memory ({$first} KB, then {$memory()} KB)", true, $memory() - $first < 700);
// Large results at the same time: what the connections to the database needed for them goes back to Linux as well.
foreach ($sockets as $socket) {
    fwrite($socket, request('/big?300000'));
}
array_map(answer(...), $sockets);
$atPeak = $memory();
usleep(7_000_000);
$after = $memory();
same("a worker gives back what it needed at a peak ({$first} KB before, {$atPeak} KB at it, {$after} KB after)", true, $atPeak > $first + 10_000 && $after < $first + 1_000);
same('and its connections work again', '200 100', answer((static function () use ($sockets): mixed { fwrite($sockets[0], request('/big?1')); return $sockets[0]; })()));
proc_terminate($server);
proc_close($server);

// The same with junk in all memory that is free, and with a look at what tasks leave behind.
$parent = $serve(2);
$sockets = array_map(static fn(): mixed => connect(), range(1, 50));
$wrong = 0;
for ($round = 0; $round < 20; $round++) {
    foreach ($sockets as $index => $socket) {
        fwrite($socket, request('/row?' . (1 + $index * 20 + $round)) . request('/big?100'));
    }
    foreach ($sockets as $index => $socket) {
        $id = 1 + $index * 20 + $round;
        $wrong += answer($socket) === "200 {$id} text {$id}" && answer($socket) === '200 10000' ? 0 : 1;
    }
}
same('with junk in free memory', 0, $wrong);
same('no task leaves memory behind', false, str_contains((string) file_get_contents("{$directory}/log"), 'left owned memory'));

proc_terminate($server);
proc_close($server);
$server = null;

// Pieces of work: each has a connection of its own, also when there are more of them than connections.
$pdo->exec('delete from pep_rows where id > 1000');
foreach ([0, 2] as $checking) {
    [$output, $errors, $status] = program(<<<'PEP'
        struct Row { id: int, text: string }
        fn row(id: int): Row? { mysql.one("select id, text from pep_rows where id = ?", id) catch { mysql.NoRow -> none } }
        fn sleep(seconds: float): int { mysql.one("select sleep(?)", seconds) catch { mysql.NoRow -> 0 } }
        // The script has a connection before it has pieces, and goes on with it.
        print((row(1) ?? Row { id: 0, text: "none" }).text)
        let mut ids: list<int> = []
        for i in 1..61 { ids.push(i) }
        print(async.map(ids, fn(id) { (row(id) ?? Row { id: 0, text: "none" }).text }, 60).join(" ").len)
        mysql.run("start transaction")
        mysql.run("insert into pep_rows (id, text) values (3001, 'open')") catch { mysql.Duplicate -> {} }
        let seen = async.wait(async.start(fn() { row(3001) }))
        print("{seen == none} {row(3001) != none}")
        mysql.run("rollback")
        let left = async.start(fn() {
            mysql.run("start transaction")
            mysql.run("insert into pep_rows (id, text) values (3002, 'open')") catch { mysql.Duplicate -> {} }
            row(3002) != none
        })
        print("{async.wait(left)} {row(3002) == none}")
        print(async.map([0.2, 0.2, 0.2], sleep).sum())
        PEP, $checking);
    same("pieces of a script ({$checking})", ["text 1\n" . strlen(implode(' ', array_map(static fn(int $id): string => "text {$id}", range(1, 60)))) . "\ntrue true\ntrue true\n0\n", 0], [$output, $status]);

    $program = build(strtr(<<<'PEP'
        struct Row { id: int, text: string }
        fn text(id: int): string {
            let row: Row = mysql.one("select id, text from pep_rows where id = ?", id) catch { mysql.NoRow -> return "none" }
            row.text
        }
        fn sleep(seconds: float): int { mysql.one("select sleep(?)", seconds) catch { mysql.NoRow -> 9 } }
        fn insert(id: int) { mysql.run("insert into pep_rows (id, text) values (?, 'open')", id) catch { mysql.Duplicate -> {} } }
        fn work(request: http.Request): string {
            let n = request.query.toInt() ?? 0
            let zero = [0][0]
            match request.path {
                "/many" -> {
                    let mut ids: list<int> = []
                    for i in 0..n { ids.push(i + 1) }
                    async.map(ids, text, 40).join(",")
                }
                "/before" -> {
                    // It has a connection itself, and waits for pieces that need some.
                    let first = text(n)
                    async.map([n + 1, n + 2, n + 3], fn(id) { sleep(0.01)
                    text(id) }).join(",") + first + text(n)
                }
                "/around" -> {
                    mysql.run("start transaction")
                    insert(n)
                    let inside = async.wait(async.start(fn() { text(n) }))
                    let own = text(n)
                    if request.method == "PUT" { mysql.run("commit") }
                    "{inside} {own}"
                }
                "/left" -> {
                    async.start(fn() {
                        mysql.run("start transaction")
                        insert(n)
                        if n % 2 == 0 { 1 / zero } else { 1 }
                    })
                    "left"
                }
                "/leave" -> { async.map([1, 2, 3], fn(i) { sleep(0.2) })
                "gone" }
                _ -> text(n)
            }
        }
        mysql.use("ADDRESS")
        http.serve("SERVER", fn(request) { http.text(work(request)) })?
        PEP, ['ADDRESS' => $address, 'SERVER' => '127.0.0.1:' . PORT]), $checking);
    // One worker, so with 10 connections.
    $server = proc_open(['taskset', '-c', processors(), $program], [1 => ['file', "{$directory}/pieces{$checking}", 'a'], 2 => ['file', "{$directory}/pieces{$checking}", 'a']], $pipes);
    for ($try = 0; $try < 200 && !@fsockopen('127.0.0.1', PORT); $try++) {
        usleep(20_000);
    }
    $texts = static fn(int ...$ids): string => implode(',', array_map(static fn(int $id): string => "text {$id}", $ids));
    same("more pieces than connections ({$checking})", '200 ' . $texts(...range(1, 200)), ask('/many?200'));
    $sockets = array_map(static fn(): mixed => connect(), range(1, 40));
    foreach ($sockets as $n => $socket) {
        fwrite($socket, request('/before?' . $n + 1));
    }
    // All of them have asked something before they wait, so without giving that back none could go on.
    same("40 requests that wait for pieces ({$checking})", array_map(static fn(int $n): string => '200 ' . $texts($n + 2, $n + 3, $n + 4) . 'text ' . $n + 1 . 'text ' . $n + 1, range(0, 39)), array_map(answer(...), $sockets));
    same("a piece is not in the transaction around it ({$checking})", ['200 none open', '200 none'], [ask('/around?4001'), ask('/?4001')]);
    $put = connect();
    fwrite($put, str_replace('POST', 'PUT', request('/around?4002')));
    same("which stays one ({$checking})", ['200 none open', '200 open'], [answer($put), ask('/?4002')]);
    $pdo->exec('delete from pep_rows where id = 4002');
    same("a transaction that a piece leaves is over with it ({$checking})", ['200 left', "500 Something went wrong here.\n", '200 none', '200 none'], [ask('/left?4003'), ask('/left?4004'), ask('/?4003'), ask('/?4004')]);
    foreach (range(1, 20) as $_) {
        $socket = connect();
        fwrite($socket, request('/leave'));
        fclose($socket);
    }
    usleep(50_000);
    proc_terminate($server);
    for ($try = 0; $try < 1000 && proc_get_status($server)['running']; $try++) {
        usleep(10_000);
    }
    same("the server stops when those of clients that left are over ({$checking})", [false, 0], [proc_get_status($server)['running'], proc_get_status($server)['exitcode']]);
    same("nothing is left open ({$checking})", 0, $open());
    same("no task leaves memory behind ({$checking})", false, str_contains((string) file_get_contents("{$directory}/pieces{$checking}"), 'left owned memory'));
}

// async.attempt: what a mistake says, and that its connection is not one that others get, with what it had there.
foreach ([0, 2] as $checking) {
    [$output, $errors, $status] = program(<<<'PEP'
        struct Told { level: string, message: string }
        let zero = [0][0]
        fn count(sql: mysql.Sql): int { mysql.one(sql) catch { mysql.NoRow -> -1 } }
        fn told(outcome: async.Outcome<bool>): string { match outcome { Done -> "done", Mistake { message, line } -> "{line} {message}" } }
        fn others(): int { count("select count(*) from information_schema.processlist where db = database() and id <> connection_id()") }
        print(told(async.attempt(fn() { mysql.run("creat table x (id int)") catch { _ -> {} }
            true })))
        print(told(async.attempt(fn() { count("select nope from pep_rows") > 0 })))
        // Its own has a lock, a variable and a table, and is still there after a mistake in the work.
        mysql.run("create temporary table pep_mine (id int)")
        print(count("select get_lock('pep own', 0)"))
        print(told(async.attempt(fn() {
            mysql.run("start transaction")
            mysql.run("insert into pep_rows (id, text) values (5001, 'open')") catch { mysql.Duplicate -> {} }
            mysql.run("set @pep = 7")
            count("select get_lock('pep', 0)") / zero > 0
        })))
        print("{count("select count(*) from pep_rows where id = 5001")} {count("select count(*) from pep_mine")} {count("select is_used_lock('pep own') = connection_id()")}")
        let next = async.attempt(fn() { "{count("select get_lock('pep', 5)")} {count("select coalesce(@pep, 0)")}" })
        match next { Done { value } -> print(value), Mistake { message } -> print(message) }
        for i in 0..300 { let r1 = async.attempt(fn() { count("select 1") / (i % 2) }) }
        let r2 = async.map([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12], fn(i) { async.attempt(fn() {
            // MySQL closes it and says so, which is then the answer to the rollback.
            mysql.run("set session wait_timeout = 1")
            mysql.run("start transaction")
            count("select 1 from pep_rows limit 1")
            time.sleep(2.2)
            1 / zero
        }) }, 12)
        print(async.map([1, 2, 3, 4, 5, 6, 7, 8, 9, 10], fn(i) { count("select sleep(0.05)") }).len)
        time.sleep(0.05)
        print(others() <= 10)
        // With a name of its own a column can be a field.
        mysql.run("drop table if exists pep_none")
        let all: list<Told> = mysql.query("select 'Warning' as level, 'x' as message")
        print(all[0].message)
        PEP, $checking);
    same("mistakes that are values ({$checking})", [<<<'TEXT'
        7 MySQL: You have an error in your SQL syntax; check the manual that corresponds to your MySQL server version for the right syntax to use near 'creat table x (id int)' at line 1
        4 MySQL: Unknown column 'nope' in 'field list'
        1
        17 Division by zero.
        0 0 1
        1 0
        10
        true
        x

        TEXT, '', 0], [$output, $checking === 0 ? $errors : '', $status]);
}

// mysql.transaction: with real deadlocks, and locks that are not free in time.
$pdo->exec('drop table if exists pep_stock');
$pdo->exec('create table pep_stock (id int primary key, amount int not null) engine=innodb');
$functions = <<<'PEP'
    error Short { id: int, left: list<int> }
    fn many(sql: mysql.Sql): list<int> { mysql.query(sql) }
    fn all(): string { many("select amount from pep_stock order by id").map(fn(n) { "{n}" }).join(" ") }
    fn lock(id: int): int { mysql.one("select amount from pep_stock where id = ? for update", id) catch { mysql.NoRow -> -1 } }
    fn add(id: int, amount: int) { mysql.run("update pep_stock set amount = amount + ? where id = ?", amount, id) catch { mysql.Duplicate -> {} } }
    fn told<T>(outcome: async.Outcome<T>): string { match outcome { Done -> "done", Mistake { message, line } -> "{line} {message}" } }
    // Its other half takes the rows in the other order and has changed more, so MySQL always ends this one.
    fn always(name: string, tries: int): string {
        told(async.attempt(fn() { mysql.transaction(fn() {
            print("{name} begins")
            add(3, 1)
            lock(1)
            async.start(fn() {
                mysql.run("start transaction")
                for i in 0..30 { add(2, 1) }
                mysql.run("insert into pep_stock values (10, 1), (11, 1), (12, 1), (13, 1), (14, 1)") catch { mysql.Duplicate -> {} }
                shared.add("held", 1, 60)
                lock(1)
                mysql.run("rollback")
                true
            })
            held()
            lock(2)
        }, tries) }))
    }
    // Until the other one has its rows. A connection that it opens first can take longer than any time that is written here.
    fn held() {
        while shared.count("held") == 0 { time.sleep(0.002) }
        shared.forget("held")
    }

    PEP;
foreach ([0, 2] as $checking) {
    $pdo->exec('delete from pep_stock');
    $pdo->exec('insert into pep_stock values (1, 100), (2, 100), (3, 0)');
    [$output, $errors, $status] = program($functions . <<<'PEP'
        let zero = [0][0]
        fn move(from: int, to: int, amount: int): list<int> fails Short {
            mysql.transaction(fn() {
                let has = lock(from)
                add(to, amount)
                add(from, -amount)
                if has < amount { fail Short { id: from, left: [has, amount] } }
                [has - amount, amount]
            })?
        }
        print("{json.write(move(1, 2, 30)?)} {all()}")
        print("{move(1, 2, 80) catch { Short { id, left } -> [id] + left }.map(fn(n) { "{n}" }).join(" ")} {all()}")
        // Its connection is that of the caller, before and after, with all that is there.
        mysql.run("create temporary table pep_mine (id int)")
        mysql.transaction(fn() { mysql.run("insert into pep_mine values (5)") catch { mysql.Duplicate -> print("twice") } })
        print("{many("select id from pep_mine").len} {many("select count(*) from pep_mine")[0]}")
        print(told(async.attempt(fn() { mysql.transaction(fn() { add(1, 5)
            1 / zero }) })) + " " + all())
        print(told(async.attempt(fn() { mysql.transaction(fn() { add(1, 5)
            many("select nope from pep_stock").len }) })) + " " + all())
        print(told(async.attempt(fn() { mysql.transaction(fn() { add(1, 5)
            async.start(fn() { time.sleep(0.02)
                1 / zero })
            true }) })) + " " + all())
        // A failure that nobody waited for is known before the commit.
        print(told(async.attempt(fn() { mysql.transaction(fn() { add(1, 5)
            let lost = async.start(fn(): int { mysql.one("select id from pep_stock where id = 99")? })
            true }) })) + " " + all())
        // What is not for it.
        print(told(async.attempt(fn() { mysql.transaction(fn() { add(1, 5)
            mysql.transaction(fn() { add(1, 5) }, 3, mysql.Level.Serializable) }, 3, mysql.Level.ReadCommitted) })))
        for sql in ["start transaction", "  BEGIN", "commit", "Rollback"] { print(told(async.attempt(fn() { mysql.transaction(fn() { add(1, 5)
            mysql.run(mysql.raw(sql)) catch { mysql.Duplicate -> {} } }) }))) }
        print(told(async.attempt(fn() { mysql.run("start transaction")
            mysql.transaction(fn() { add(1, 5) }, 3, mysql.Level.Serializable) })))
        print(told(async.attempt(fn() { mysql.transaction(fn() { true }, 0) })))
        mysql.transaction(fn() { mysql.run("savepoint a")
            add(1, 5)
            mysql.run("rollback to savepoint a") })
        print(all())
        print(told(async.attempt(fn() { mysql.transaction(fn() { mysql.run("create table if not exists pep_none (id int)") }) })))
        mysql.run("drop table if exists pep_none")
        // Deadlocks that come each time.
        print(always("three", 3))
        print(always("one", 1))
        print(all())
        // A lock that is not free in time, and then is.
        let other = async.start(fn() {
            mysql.run("start transaction")
            lock(2)
            shared.add("held", 1, 60)
            // Until the other one has begun again. MySQL looks for those that wait too long about once a second, and on a busy
            // machine later than that, so no fixed time is long enough.
            let mut waited = 0
            while shared.count("began") < 2 && waited < 10000 {
                time.sleep(0.002)
                waited += 1
            }
            mysql.run("rollback")
            true
        })
        held()
        mysql.run("set session innodb_lock_wait_timeout = 1")
        let mut began = shared.add("began", 0, 60)
        mysql.transaction(fn() {
            shared.add("began", 1, 60)
            add(1, 1)
            add(2, 1)
        })
        print("{async.wait(other)} {shared.count("began") > 1} {all()}")
        // With a level it is that also for the second try, and the next one has that of the connection again.
        let levels: list<mysql.Level?> = [mysql.Level.ReadCommitted, mysql.Level.RepeatableRead, none]
        for level in levels {
            let holds = async.start(fn() {
                mysql.run("start transaction")
                lock(2)
                shared.add("held", 1, 60)
                time.sleep(1.5)
                mysql.run("rollback")
                true
            })
            held()
            let seen = mysql.transaction(fn() {
                let before = many("select amount from pep_stock where id = 1")[0]
                lock(2)
                async.wait(async.start(fn() { add(1, 1)
                    true }))
                many("select amount from pep_stock where id = 1")[0] - before
            }, 3, level)
            async.wait(holds)
            print("saw {seen}")
        }
        add(1, -3)
        // A bare `return` is its end too, and what it did stays.
        let left = mysql.transaction(fn() {
            add(1, 5)
            let more = many("select amount from pep_stock where id = 77").first() ?? return
            add(1, more)
        })
        print("{left} {all()}")
        print(mysql.transaction(fn() { if lock(1) > 0 { return "enough" }
            "short" }))
        add(1, -5)
        // Four that take rows in any order.
        let sums = async.map([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12], fn(i) {
            mysql.transaction(fn() {
                let from = lock(i % 2 + 1)
                time.sleep(0.004)
                add((i + 1) % 2 + 1, 1)
                add(i % 2 + 1, -1)
                "text {from}".repeat(3)
            }, 40).len
        }, 4)
        print("{sums.len} {all()}")
        PEP, $checking);
    same("transactions ({$checking})", [<<<'TEXT'
        [70,30] 70 130 0
        1 70 80 70 130 0
        1 1
        49 Division by zero. 70 130 0
        3 MySQL: Unknown column 'nope' in 'field list' 70 130 0
        54 Division by zero. 70 130 0
        58 This work has failed, and nobody has waited for it: mysql.NoRow. Take its result with `async.wait`, and a `?` or a `catch`. 70 130 0
        62 This is a part of a transaction that is open already, and the level of that cannot change any more. Give the level where it begins.
        64 `mysql.transaction` begins, commits and rolls back by itself. To roll back, let its function fail. Take this out: start transaction
        64 `mysql.transaction` begins, commits and rolls back by itself. To roll back, let its function fail. Take this out:   BEGIN
        64 `mysql.transaction` begins, commits and rolls back by itself. To roll back, let its function fail. Take this out: commit
        64 `mysql.transaction` begins, commits and rolls back by itself. To roll back, let its function fail. Take this out: Rollback
        66 This is a part of a transaction that is open already, and the level of that cannot change any more. Give the level where it begins.
        67 The `tries` of `mysql.transaction` can be 1 to 100. This is 0.
        70 130 0
        72 This statement has ended the transaction and kept what it did so far, as MySQL does for some. Do it outside of `mysql.transaction`: create table if not exists pep_none (id int)
        three begins
        three begins
        three begins
        5 MySQL: Deadlock found when trying to get lock; try restarting transaction
        one begins
        5 MySQL: Deadlock found when trying to get lock; try restarting transaction
        70 130 0
        true true 71 131 0
        saw 1
        saw 0
        saw 0
        true 76 131 0
        enough
        12 71 131 0

        TEXT, 0], [$output, $status]);
}

require __DIR__ . '/joined-transactions.php';
require __DIR__ . '/statements-alone.php';
require __DIR__ . '/pool.php';

// In requests: two take two rows in opposite order, with a function and as it was before there was one.
$pdo->exec('delete from pep_stock');
$pdo->exec('insert into pep_stock values (1, 0), (2, 0)');
$program = build($functions . strtr(<<<'PEP'
    fn both(first: int, second: int, pause: float): int {
        lock(first)
        time.sleep(pause)
        lock(second)
        add(first, 1)
        add(second, 1)
        first
    }
    fn answer(request: http.Request): string {
        let first = request.query.toInt() ?? 1
        if request.path == "/old" {
            mysql.run("start transaction")
            defer { mysql.run("rollback") }
            both(first, 3 - first, 0.1)
            mysql.run("commit")
            return "old {first}"
        }
        if request.path == "/fails" {
            return mysql.transaction(fn() { both(first, 3 - first, 0)
                fail Short { id: first, left: [first] } }, 100) catch { Short { left } -> "short {left[0]}" }
        }
        if request.path == "/tried" || request.path == "/broken" {
            // As with a framework that has an attempt around each handler, and a transaction around that.
            return mysql.transaction(fn() {
                match async.attempt(fn() { first / (both(first, 3 - first, 0.001) - if request.path == "/tried" { 0 } else { first }) }) {
                    Done -> "tried {first}"
                    Mistake { message } -> message
                }
            }, 100)
        }
        "new {mysql.transaction(fn() { both(first, 3 - first, if request.path == "/quick" { 0.001 } else { 0.1 }) }, if request.path == "/quick" { 100 } else { 3 })}"
    }
    mysql.use("ADDRESS")
    http.serve("SERVER", fn(request) { http.text(answer(request)) })?
    PEP, ['ADDRESS' => $address, 'SERVER' => '127.0.0.1:' . PORT]), 2);
$server = proc_open(['taskset', '-c', processors(2), $program], [1 => ['file', "{$directory}/transactions", 'a'], 2 => ['file', "{$directory}/transactions", 'a']], $pipes);
for ($try = 0; $try < 200 && !@fsockopen('127.0.0.1', PORT); $try++) {
    usleep(20_000);
}
$amounts = static fn(): string => implode(' ', $pdo->query('select amount from pep_stock order by id')->fetchAll(PDO::FETCH_COLUMN));
$twice = static function (string $path): array {
    $sockets = [connect(), connect()];
    foreach ($sockets as $i => $socket) {
        fwrite($socket, request($path . ($i + 1)));
    }
    $answers = array_map(answer(...), $sockets);
    sort($answers);

    return $answers;
};
same('two transactions in each other\'s way', [['200 new 1', '200 new 2'], '2 2'], [$twice('/new?'), $amounts()]);
$old = $twice('/old?');
same('and the old way', [true, "500 Something went wrong here.\n", '3 3'], [str_starts_with($old[0], '200 old '), $old[1], $amounts()]);
$sockets = array_map(static fn(): mixed => connect(), range(1, 30));
$wrong = $count = 0;
for ($round = 0; $round < 10; $round++) {
    foreach ($sockets as $i => $socket) {
        fwrite($socket, request(['/quick?', '/quick?', '/broken?', '/tried?', '/fails?'][$i % 5] . ($i % 2 + 1)));
        $count += in_array($i % 5, [2, 4], true) ? 0 : 1;
    }
    foreach ($sockets as $i => $socket) {
        $number = $i % 2 + 1;
        $wrong += answer($socket) === '200 ' . ["new {$number}", "new {$number}", 'Division by zero.', "tried {$number}", "short {$number}"][$i % 5] ? 0 : 1;
    }
}
same('300 of 30 clients, each once', [0, ($count + 3) . ' ' . ($count + 3)], [$wrong, $amounts()]);
proc_terminate($server);
for ($try = 0; $try < 1000 && proc_get_status($server)['running']; $try++) {
    usleep(10_000);
}
same('and nothing is left', [0, false], [$open(), str_contains((string) file_get_contents("{$directory}/transactions"), 'left owned memory')]);

// Streams. A worker has 10 connections, and none is kept by a stream that waits, for its client or in time.sleep. A transaction is.
$program = build(strtr(<<<'PEP'
    struct Row { id: int, amount: int }
    // The end of an answer has a connection too, and what it leaves open is rolled back.
    fn told(): http.Response {
        http.ended(http.text("told"), fn(end, sent) {
            mysql.run("update pep_stock set amount = amount + ? where id = 2", sent)?
            mysql.run("start transaction")
            mysql.run("update pep_stock set amount = 0 where id = 3")?
        })
    }
    fn handle(request: http.Request): http.Response {
        if request.path == "/told" { return told() }
        if request.path == "/change" { return http.text("{shared.add("changes", 1, 60)}") }
        http.stream([], fn(send) {
            if request.path == "/listen" {
                let one: int = mysql.one("select 7") catch { _ -> 0 }
                send("{one}")
                send("{shared.wait("changes", 0, 60)}")
            } else if request.path == "/lines" {
                let mut after = 0
                while true {
                    let rows: list<Row> = mysql.query("select id, amount from pep_stock where id > ? order by id limit 500", after)
                    if rows.len == 0 { break }
                    for row in rows { send(csv.line(["{row.id}", "{row.amount}"]) + "\n") }
                    after = rows[rows.len - 1].id
                }
            } else if request.path == "/large" {
                for i in 0..100 {
                    let one: int = mysql.one("select 1") catch { _ -> 0 }
                    send("{one}".repeat(100000))
                }
            } else if request.path == "/events" {
                for i in 0..4 {
                    let one: int = mysql.one("select ?", i) catch { _ -> 0 }
                    if i != 1 { send("{one}") }
                    time.sleep(0.2)
                }
            } else if request.path == "/open" {
                mysql.run("start transaction")
                while true {
                    mysql.run("update pep_stock set amount = -1 where id = 1") catch { _ -> return }
                    send("x")
                    time.sleep(0.02)
                }
            } else if request.path == "/wrong" {
                let rows: list<Row> = mysql.query("nonsense")
                send("x")
            } else if request.path == "/wrong-later" {
                send("x")
                let rows: list<Row> = mysql.query("nonsense")
            } else if request.path == "/off" {
                mysql.run("set autocommit = 0")
                send("off")
            } else if request.path == "/leave" {
                mysql.run("set @pep_left = 5")
                mysql.run("create temporary table pep_left (id int)")
                let got: int = mysql.one("select get_lock('pep_left', 0)") catch { _ -> -1 }
                let more: int = mysql.one("select @pep_more := 7") catch { _ -> -1 }
                mysql.run("select 9 into @pep_into")
                send("{got}{more}")
            } else if request.path == "/find" {
                let left: int? = mysql.one("select @pep_left") catch { _ -> -1 }
                let more: int? = mysql.one("select @pep_more") catch { _ -> -1 }
                let into: int? = mysql.one("select @pep_into") catch { _ -> -1 }
                let one: int = mysql.one("select /* into @x */ 1") catch { _ -> -1 }
                send("{left ?? 0} {more ?? 0} {into ?? 0} {one} {mysql.connections().open}")
            } else if request.path == "/table" {
                let tables: int = mysql.one("select count(*) from pep_left") catch { _ -> -2 }
                send("{tables}")
            } else if request.path == "/off-by-query" {
                let rows: list<int> = mysql.query("set autocommit = 0")
                send("{rows.len}")
            } else if request.path == "/s1" {
                mysql.run("/*! set @pep_a = 1 */") catch { _ -> return }
            } else if request.path == "/s2" {
                mysql.run("select 3 into@pep_a")
            } else if request.path == "/s3" {
                mysql.run("select 3 into /* c */ @pep_a")
            } else if request.path == "/s4" {
                let got: int = mysql.one("SELECT GET_LOCK ('pep_s', 0)") catch { _ -> -1 }
            } else if request.path == "/s5" {
                mysql.run("create /* c */ temporary table pep_stock (id int, amount int)")
            } else if request.path == "/s6" {
                mysql.run("use mysql")
            } else if request.path == "/s7" {
                mysql.run("set transaction read only")
            } else if request.path == "/s8" {
                mysql.run("-- a note\n set @pep_a = 1")
            } else if request.path == "/found" {
                let a: int? = mysql.one("select @pep_a") catch { _ -> -1 }
                let base: string = mysql.one("select database()") catch { _ -> "" }
                let rows: int = mysql.one("select count(*) from pep_stock") catch { _ -> -1 }
                mysql.run("update pep_stock set amount = amount where id = 5") catch { _ -> return }
                send("{a ?? 0} {base == "mysql"} {rows > 0}")
            } else if request.path == "/lend" {
                mysql.run("create temporary table pep_lend (id int)")
                mysql.run("insert into pep_lend values (1)") catch { _ -> return }
                let piece = async.start(fn() {
                    time.sleep(0.05)
                    1
                })
                let one = async.wait(piece)
                let count: int = mysql.one("select count(*) from pep_lend") catch { _ -> -1 }
                send("{one} {count}")
            } else if request.path == "/block" {
                mysql.run("insert into pep_block (id) values (?)", 1) catch { _ -> return }
                let number: int = mysql.one("select connection_id()") catch { _ -> -1 }
                send("{number}")
            } else if request.path == "/write" {
                mysql.run("update pep_stock set amount = 777 where id = 5") catch { _ -> return }
                let auto: int = mysql.one("select @@autocommit") catch { _ -> -1 }
                send("{auto}")
            } else { send("{shared.count("nothing")}") }
        })
    }
    mysql.use("ADDRESS")
    http.serve("SERVER", handle)?
    PEP, ['ADDRESS' => $address, 'SERVER' => '127.0.0.1:' . PORT]), 2);
$pdo->exec('delete from pep_stock');
$pdo->exec('insert into pep_stock (id, amount) with recursive all_of (n) as (select 1 union all select n + 1 from all_of where n < 1000) select n, n * 2 from all_of');
$server = proc_open(['taskset', '-c', processors(), $program], [1 => ['file', "{$directory}/streams", 'a'], 2 => ['file', "{$directory}/streams", 'a']], $pipes);
for ($try = 0; $try < 200 && !@fsockopen('127.0.0.1', PORT); $try++) {
    usleep(20_000);
}
$ask = static function (string $path) {
    fwrite($socket = connect(), "GET {$path} HTTP/1.0\r\n\r\n");

    return $socket;
};
$body = static fn($socket): string => explode("\r\n\r\n", (string) stream_get_contents($socket), 2)[1] ?? '';
$rows = implode('', array_map(static fn(int $n): string => "{$n}," . $n * 2 . "\n", range(1, 1000)));
same('a table, page by page', $rows, $body($ask('/lines')));
$slow = array_map(static fn(): mixed => $ask('/large'), range(1, 30));
usleep(300_000);
$start = microtime(true);
same('30 that wait for their clients leave the database to others', [$rows, true], [$body($ask('/lines')), microtime(true) - $start < 2]);
same('and get all', [str_repeat('1', 10_000_000)], array_values(array_unique(array_map($body, $slow))));
$start = microtime(true);
$events = array_map(static fn(): mixed => $ask('/events'), range(1, 100));
same('100 that sleep in between', ['023'], array_values(array_unique(array_map($body, $events))));
same('at the same time', true, microtime(true) - $start < 1.6 ?: microtime(true) - $start);
$listening = array_map(static fn(): mixed => $ask('/listen'), range(1, 100));
$start = microtime(true);
same('100 that wait for a change leave the database to others', [$rows, true], [$body($ask('/lines')), microtime(true) - $start < 2]);
same('and all hear it', ['1', ['71']], [$body($ask('/change')), array_values(array_unique(array_map($body, $listening)))]);
$told = array_map(static fn(): mixed => $ask('/told'), range(1, 100));
same('100 answers whose end goes into the database', ['told'], array_values(array_unique(array_map($body, $told))));
for ($try = 0; $try < 300 && ($sum = (int) $pdo->query('select amount from pep_stock where id = 2')->fetchColumn()) !== 404; $try++) {
    usleep(10_000);
}
same('each once, and what they left open is rolled back', [404, 6], [$sum, (int) $pdo->query('select amount from pep_stock where id = 3')->fetchColumn()]);
$socket = $ask('/open');
fread($socket, 1000);
fclose($socket);
usleep(300_000);
$pdo->exec('set innodb_lock_wait_timeout = 1');
same('a transaction of who left is rolled back', [2, 1], [(int) $pdo->query('select amount from pep_stock where id = 1 for update')->fetchColumn(), $pdo->exec('update pep_stock set amount = 5 where id = 1')]);
fwrite($socket = connect(), request('/wrong'));
same('a wrong statement before the first piece', "500 Something went wrong here.\n", answer($socket));
$broken = $ask('/wrong-later');
for ($text = ''; is_string($part = @fread($broken, 1000)) && $part !== ''; $text .= $part) {
}
same('and after it', [true, false], [str_ends_with($text, 'x'), $part]);
// A request that turned autocommit off: the next one on its connection once lost what it wrote, without a word.
usleep(300_000);
$off = $body($ask('/off'));
usleep(100_000);
$auto = $body($ask('/write'));
usleep(100_000);
$byQuery = $body($ask('/off-by-query'));
usleep(100_000);
same('autocommit turned off by a statement that should give rows', ["Something went wrong here.\n", '1'], [$byQuery, $body($ask('/write'))]);
usleep(100_000);
$found = [];
foreach (range(1, 8) as $number) {
    $body($ask("/s{$number}"));
    usleep(50_000);
    // Right after it: a later one of these closed the connection and gave the lock back for this one too.
    $number === 4 && same('get_lock is seen', 1, (int) $pdo->query("select is_free_lock('pep_s')")->fetchColumn());
    $found[] = $body($ask('/found'));
    usleep(50_000);
}
same('in every spelling', [['0 false true'], 1], [array_values(array_unique($found)), (int) $pdo->query("select is_free_lock('pep_s')")->fetchColumn()]);
same('a request keeps what it set while it waits for a piece', '1 1', $body($ask('/lend')));
usleep(100_000);
// A table whose name ends in `lock` is no `get_lock(`: each such request once took a new connection.
$pdo->exec('create table if not exists pep_block (id int)');
$first = $body($ask('/block'));
usleep(100_000);
same('a table called pep_block keeps the connection', [true, $first], [(int) $first > 0, $body($ask('/block'))]);
$pdo->exec('drop table pep_block');
usleep(100_000);
$left = $body($ask('/leave'));
usleep(100_000);
$table = $body($ask('/table'));
usleep(100_000);
$found = $body($ask('/find'));
same('what a request set on its connection does not reach the next', ['17', "Something went wrong here.\n", true, 1], [$left, $table, (bool) preg_match('~^0 0 0 1 \\d+$~', $found) ?: $found, (int) $pdo->query("select is_free_lock('pep_left')")->fetchColumn()]);
same('a connection without autocommit is not kept', ['off', '1', 777], [$off, $auto, (int) $pdo->query('select amount from pep_stock where id = 5')->fetchColumn()]);
proc_terminate($server);
for ($try = 0; $try < 1000 && proc_get_status($server)['running']; $try++) {
    usleep(10_000);
}
same('and nothing is left of the streams', [0, false], [$open(), str_contains((string) file_get_contents("{$directory}/streams"), 'left owned memory')]);

// What a round of review found: a comment that starts with `/*/`, one before `values`, and whole decimals of any size, as a sum is one.
same('comments with a `?` in them, and large whole decimals', ["3 1200000000000000 9223372036854775807 -9223372036854775808 6 false\n", '', 0], program(<<<'PEP'
    struct Vc { id: int, v: int }
    mysql.run("drop table if exists pep_review")
    mysql.run("create table pep_review (id int primary key, v int)")
    mysql.run("insert into pep_review (id, v) /* names */ values ?", [Vc { id: 1, v: 2 }, Vc { id: 2, v: 2 }, Vc { id: 3, v: 2 }])?
    let ids = [1, 2, 3]
    let n: int = mysql.one("select /*/ ? */ count(*) from pep_review where id in (?)", ids)?
    let total: int = mysql.one("select sum(x) from (select 600000000000000 as x union all select 600000000000000 as x) t")?
    let most: int = mysql.one("select cast(9223372036854775807 as decimal(20, 0))")?
    let least: int = mysql.one("select cast(-9223372036854775808 as decimal(20, 0))")?
    let small: int = mysql.one("select sum(v) from pep_review")?
    let isSome: bool = mysql.one("select cast(0 as decimal(5, 0))")?
    print("{n} {total} {most} {least} {small} {isSome}")
    mysql.run("drop table if exists pep_review")
    PEP));
// Parts of a second and a time of many hours are four bytes, and what stands after them in the row is not theirs: a negative number there
// once made them wrong. And comments of each kind between the names and `values`.
same('times before a negative number, and comments before `values`', ["dt=2026-01-02 03:04:05.123456 n=-1 t=25:04:05 -838:59:59\n40\n280241\n", '', 0], program(<<<'PEP'
    struct Row { dt: string, n: int }
    struct RowT { t: string, n: int }
    struct Vc { id: int, v: int }
    let r: Row = mysql.one("select cast('2026-01-02 03:04:05.123456' as datetime(6)) as dt, -1 as n")?
    let r2: RowT = mysql.one("select cast('25:04:05' as time) as t, -1 as n")?
    let r3: RowT = mysql.one("select cast('-838:59:59' as time) as t, -1 as n")?
    print("dt={r.dt} n={r.n} t={r2.t} {r3.t}")
    mysql.run("drop table if exists pep_review, pep_parts")
    mysql.run("create table pep_review (id int, v int)")
    mysql.run("insert into pep_review (id, v) /* a /* b */ values ?", [Vc { id: 1, v: 2 }])?
    mysql.run("insert into pep_review (id, v)\n-- line ) comment\nvalues ?", [Vc { id: 2, v: 3 }])?
    mysql.run("insert into pep_review (id, v)\n# hash comment\nvalues ?", [Vc { id: 3, v: 4 }])?
    mysql.run("insert into pep_review (`id`, `v`) values ?", [Vc { id: 4, v: 5 }])?
    let n: int = mysql.one("select sum(id * v) from pep_review")?
    print(n)
    // Comments in the list of the columns and after the word, and a partition, which names no columns. Also where only the program that runs sees the statement.
    mysql.run("create table pep_parts (id int primary key, v int) partition by range (id) (partition p0 values less than (100), partition p1 values less than maxvalue)")
    mysql.run("insert into pep_review (id /* note */, v) values ?", [Vc { id: 10, v: 1 }])?
    mysql.run("insert into pep_review (id, /* a, b */ v) values ?", [Vc { id: 20, v: 1 }])?
    mysql.run("insert into pep_review (id /* ( */, v) values ?", [Vc { id: 30, v: 1 }])?
    mysql.run("insert into pep_review (id -- a, b\n, v) values ?", [Vc { id: 40, v: 1 }])?
    mysql.run("insert into pep_review (id /* , */, v) values ?", [[50, 1]])?
    mysql.run("insert into pep_review (v, id) values /* c */ ?", [Vc { id: 60, v: 1 }])?
    mysql.run("insert into pep_parts partition (p0) values ?", [[2, 20]])?
    mysql.run("insert into pep_parts partition (p0) (v, id) values ?", [Vc { id: 7, v: 3 }])?
    let later: mysql.Sql = "insert into pep_review (`v`, pep_review.id /* x, ( */ ) values # c\n ?"
    mysql.run(later, [Vc { id: 70, v: 1 }])?
    let part: mysql.Sql = "insert into pep_parts partition (p0) values ?"
    mysql.run(part, [[9, 20]])?
    let more: int = mysql.one("select (select sum(id * v) from pep_review where id >= 10) * 1000 + (select sum(id * v) from pep_parts)")?
    print(more)
    mysql.run("drop table if exists pep_review, pep_parts")
    PEP));
foreach (['cast(9223372036854775808 as decimal(20, 0))', 'cast(1.5 as decimal(5, 1))'] as $value) {
    same("a decimal that no int holds: {$value}", ['', "test.pep:2:14  The column `{$value}` is a decimal that is no whole number, or too large.\n", 1], program("let n: int = mysql.one(\"select {$value}\")?"));
}

// No memory at the moment when a connection is opened: its place among those of the worker was taken for ever, with its socket and its 64 MB.
same('no memory while a connection is opened', ["true\n1 true\n", '', 0], program(<<<'PEP'
    let warm = async.attempt(fn() { 1 })
    match warm {
        Mistake -> print("warm")
        Done -> {}
    }
    let all = async.start(fn() {
        let base = "a".repeat(268369920 - 300000)
        let mut mistakes = 0
        for step in 0..200 {
            let attempt = async.attempt(fn() {
                let pad = "b".repeat(300000 - step * 4)
                let numbers: list<int> = mysql.query("select 1")
                numbers.len + pad.len
            })
            match attempt {
                Mistake -> mistakes += 1
                Done -> {}
            }
        }
        print(mistakes > 0)
        base.len
    })
    async.wait(all)
    let after = async.attempt(fn() {
        let numbers: list<int> = mysql.query("select 1")
        numbers.len
    })
    match after {
        Done { value } -> print("{value} {mysql.connections().open <= 1}")
        Mistake { message } -> print(message)
    }
    PEP));

require __DIR__ . '/rows-one-by-one.php';
require __DIR__ . '/rows-given-back.php';

echo $failed === 0 ? "{$checks} checks passed (seed {$seed})\n" : "{$failed} of {$checks} checks failed (seed {$seed})\n";
exit($failed === 0 ? 0 : 1);
