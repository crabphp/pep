<?php

declare(strict_types=1);

// A part of mysql.php: lists as values, which are their items in `in (?)` and JSON everywhere else.

$pdo->exec('drop table if exists pep_lists');
$pdo->exec("create table pep_lists (id int primary key, n bigint null, f double not null, t varchar(300) not null, b varbinary(300) not null, e enum('Open', 'Done', 'Not yet') not null, d bool not null, j json null)");
$pieces = ["'", '"', '\\', '?', "\n", '%', '`', 'é', "\u{1F980}", '-- ', '{', 'a', 'in (?)', "\0"];
$insert = $pdo->prepare('insert into pep_lists values (?, ?, ?, ?, ?, ?, ?, ?)');
$rows = [];
$pdo->beginTransaction();
foreach (range(1, 6000) as $id) {
    $text = $pieces[mt_rand(0, count($pieces) - 1)] . $pieces[mt_rand(0, count($pieces) - 1)] . $id % 1500;
    // Written out, as PDO sends 14 digits only.
    $rows[$id] = [$id, $id % 7 === 0 ? null : mt_rand(-3000, 3000), mt_rand(-50, 50) / 8, $text, chr(mt_rand(128, 255)) . "\xFF'" . chr($id % 256), ['Open', 'Done', 'Not yet'][$id % 3], $id % 2, $id % 5 === 0 ? null : json_encode([$id % 4])];
    $insert->execute($rows[$id]);
}
$pdo->commit();

/** @param list<mixed> $list A list as it stands in a program. Texts in hexadecimal, as they can be any bytes. */
$written = static fn(array $list, string $type): string => '[' . implode(', ', array_map(static fn(mixed $item): string => match ($type) {
    'string' => 'made("' . bin2hex($item) . '")',
    'float' => json_encode($item, JSON_PRESERVE_ZERO_FRACTION),
    'State' => 'State.' . str_replace('Not yet', 'NotYet', $item),
    'bool' => $item ? 'true' : 'false',
    default => (string) $item,
}, $list)) . ']';
$start = "enum State { Open, Done, NotYet = \"Not yet\" }\nstruct Sum { count: int, sum: int }\nfn made(hex: string): string { hex.fromHex() ?? \"\" }\n"
    . "fn show(sum: Sum) { print(\"{sum.count} {sum.sum}\") }\n";
$columns = ['id' => 'int', 'n' => 'int', 'f' => 'float', 't' => 'string', 'b' => 'string', 'e' => 'State', 'd' => 'bool'];
$numbers = array_flip(array_keys($columns));
// What stands around it, with `@` for the column and `#` for the `?`, and whether another value comes before it and after it.
$places = [
    '@ in (#)', '@ not in (#)', '@ IN(#)', "@ Not  In\n(\n #\t)", 'not (@ in (#))', '(@ in (#)) is null', '@ in (/* , ? */ #)', "@ in ( # -- ? )\n)", "@ in (# # it's )\n)",
    "'in (?' <> 'it''s \\' ?' and `id` > 0 and @ in (#)", "id in (select id from pep_lists where @ in (#))", '(id, 1) in (select id, 1 from pep_lists where @ not in (#))', '@ in (#) and 1 = 1',
];
$cases = [];
foreach ($columns as $column => $type) {
    foreach ([0, 1, 2, 16, 17, 40, 300] as $length) {
        $place = $places[mt_rand(0, count($places) - 1)];
        $cases[] = [$column, $type, $length, $place];
    }
}
foreach ($places as $place) {
    foreach ([0, 3] as $length) {
        $column = array_rand($columns);
        $cases[] = [$column, $columns[$column], $length, $place];
    }
}
foreach (['id', 'n', 'f', 't', 'b'] as $column) {
    foreach (['@ in (#)', '@ not in (#)'] as $place) {
        $cases[] = [$column, $columns[$column], 5000, $place];
    }
}
$source = $start;
$expected = '';
foreach ($cases as $number => [$column, $type, $length, $place]) {
    $list = array_map(static fn(): mixed => $rows[mt_rand(1, 6000)][$numbers[$column]] ?? 5, range(1, max(1, $length)));
    $list = $length === 0 ? [] : $list;
    [$low, $high] = [mt_rand(0, 500), mt_rand(3000, 7000)];
    $around = static fn(string $middle): string => "select count(*) count, coalesce(cast(sum(id) as signed), 0) sum from pep_lists where id > ? and {$middle} and id < ?";
    $statement = str_replace('@', $column, $place);
    // PDO has no lists, so it gets one `?` for each item. An empty one it cannot have: then `in` is false and `not in` true.
    $sql = $length === 0
        ? $around((string) preg_replace('/\b\w+\s+(not\s+)?in\s*\((?:[^#()]|\/\*.*?\*\/)*#(?!\s*it)[^()]*(?:\)\n)?\)/i', '($1 false)', $statement))
        : $around(preg_replace('/#(?! it)/', implode(', ', array_fill(0, $length, '?')), $statement, 1));
    $query = $pdo->prepare($sql);
    $query->bindValue(1, $low, PDO::PARAM_INT);
    foreach ($list as $index => $item) {
        $query->bindValue($index + 2, is_float($item) ? var_export($item, true) : $item, is_int($item) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $query->bindValue($length + 2, $high, PDO::PARAM_INT);
    $query->execute();
    $expected .= implode(' ', $query->fetch(PDO::FETCH_NUM)) . "\n";
    $text = text($around(preg_replace('/#(?! it)/', '?', $statement, 1)));
    // Half of them are only known while running.
    $text = $number % 2 === 0 ? $text : 'later(' . $text . ')';
    $source .= "fn case{$number}() {\nlet list: list<{$type}> = {$written($list, $type)}\nshow(mysql.one({$text}, {$low}, list, {$high}) catch { _ -> Sum { count: -1, sum: 0 } })\n}\ncase{$number}()\n";
}
$source .= "fn later(sql: mysql.Sql): mysql.Sql { sql + \" \" }\n";
foreach ([0, 2] as $checking) {
    [$output, $errors, $status] = program($source, $checking);
    [$wanted, $got] = [explode("\n", $expected), explode("\n", $output)];
    $wrong = array_filter(array_keys($wanted), static fn(int $i): bool => $wanted[$i] !== ($got[$i] ?? null));
    same('lists in `in (?)` as with PDO (checking ' . $checking . ')', [[], $checking === 0 ? '' : '0', 0], [array_map(static fn(int $i): array => [$cases[$i] ?? null, $wanted[$i], $got[$i] ?? null], array_slice($wrong, 0, 3)), $checking === 0 ? $errors : strtok($errors, ' '), $status]);
}

// Several lists in one statement, in a loop of all lengths, and in what changes rows. Lengths share statements.
$source = $start . <<<'PEP'
    let mut ids: list<int> = []
    let mut names: list<string> = []
    let mut wrong = 0
    for i in 0..400 {
        let count: int = mysql.one("select count(*) from pep_lists where (id in (?) or id not in (?)) and id not in (?) and 'x' not in (?)", ids, ids, ids, names)?
        if count != 6000 - i { wrong += 1 }
        ids.push(i * 3 + 1)
        names.push("n{i}")
    }
    let prepared: int = mysql.one("select count(*) from performance_schema.prepared_statements_instances where sql_text like '%where (id in (%'")?
    print("{wrong} {prepared > 40 && prepared < 70}")
    let most: int = mysql.one("select count(*) from pep_lists where id not in (?)", "a".repeat(65535).bytes())?
    print(most)
    let done = mysql.run("update pep_lists set j = ? where id in (?)", [7, 8], [1, 2, 9999])?
    print(done.changed)
    print(mysql.run("delete from pep_lists where id in (?)", [3, 4]).changed)
    print(mysql.run("delete from pep_lists where id in (?)", ids.slice(0, 0)).changed)
    let sure: list<int>? = [1, 2]
    let found: list<string> = mysql.query("select j from pep_lists where id in (?) order by id", sure)
    print(found.join(" "))
    PEP;
same('several lists, and those that change rows', ["0 true\n5999\n2\n2\n0\n[7, 8] [7, 8]\n", '', 0], program($source));
// Null is in no list, so with `not in` it only counts when that is empty.
same('null and lists', ["0 0 1 1 0\n", '', 0], program("fn count(sql: mysql.Sql, list: list<int>): int { mysql.one(sql, list) catch { _ -> -1 } }\nlet no: list<int> = []\n"
    . "print(\"{count(\"select count(*) from pep_lists where id = 7 and n in (?)\", no)} {count(\"select count(*) from pep_lists where id = 7 and n not in (?)\", [1])} {count(\"select count(*) from pep_lists where id = 7 and n not in (?)\", no)} {count(\"select 5 in (?)\", [5, 6])} {count(\"select null in (?)\", no)}\")"));

// Everywhere else a list is JSON.
$json = [
    "select concat(?, '')" => '[1,2]', "select concat('in (', ?, ')')" => 'in ([1,2])', "select concat(/* in ( */ ? /* ) */, '')" => '[1,2]',
    "select if('[1,2]' in (concat(?, '')), 'yes', 'no')" => 'yes', "select if(1 in (json_length(?), 2), 'yes', 'no')" => 'no', "select if(json_contains(?, '2'), 'yes', 'no')" => 'yes',
    "select if(2 member of (?), 'yes', 'no')" => null, "select group_concat(x) from (select x from json_table(?, '\$[*]' columns (x int path '\$')) j where x in (select 2)) k" => '2',
    "select if('[1,2]' in (select concat(?, '')), 'yes', 'no')" => 'yes', "select if('[1,2]' in (select ?), 'yes', 'no')" => 'yes',
];
$json = array_filter($json, static fn(?string $value): bool => $value !== null);
$source = "fn text(sql: mysql.Sql, list: list<int>): string { mysql.one(sql, list) catch { _ -> \"nothing\" } }\n" . implode("\n", array_map(static fn(string $sql): string => 'print(text(' . text($sql) . ', [1, 2]))', array_keys($json)));
same('a list is JSON everywhere else', [implode("\n", $json) . "\n", '', 0], program($source));

// Where nobody can tell what is meant, it says so.
foreach ([
    ['id in (?, ?)', '1, [1]', 'A list in `in (...)` has to be alone there. Write `in (?)`, and put the other values into the list.'],
    ['id in (?, 5)', '[1]', 'A list in `in (...)` has to be alone there. Write `in (?)`, and put the other values into the list.'],
    ['id not in (5, ?)', '[1]', 'A list in `in (...)` has to be alone there. Write `in (?)`, and put the other values into the list.'],
    ['id in ((?))', '[1]', 'A list in `in (...)` has to be alone there. Write `in (?)`, and put the other values into the list.'],
    ['(id, n) in ((?, ?))', '1, [1]', 'A list in `in (...)` has to be alone there. Write `in (?)`, and put the other values into the list.'],
    ['id in (?)', '[[1]]', '`in (?)` takes a list of int, float, string, bool or an enum without data. Make one with `map`.'],
    ['id in (?)', 'maybe()', 'This list for `in (?)` is `none`. Write `?? []` after it, for a list with nothing in it.'],
    ['id in (?)', '[0.0 + 1.5e308 * 10.0]', 'A database has no `nan` and no `inf`. Use a `float?` that is `none` for them.'],
    ['id in (?)', 'many()', 'MySQL takes at most 65535 values in one statement, and here are 65600'],
] as [$where, $values, $problem]) {
    same("refuse {$where} with {$values}", ['', "test.pep:2:15  {$problem}\n", 1], program("let x: int? = mysql.one(\"select id from pep_lists where {$where}\", {$values})?\n"
        . "fn maybe(): list<int>? { none }\nfn many(): list<int> { \"a\".repeat(65600).bytes() }"));
}
same('a wrong number of values besides a list', "test.pep:3:22  This statement takes 2 values, and got 1: select id from pep_lists where id in (?) and id = ?\n", program("let sql: mysql.Sql = \"select id from pep_lists where id in (?)\" + \" and id = ?\"\nlet all: list<int> = mysql.query(sql, [1, 2, 3])")[1]);
$pdo->exec('drop table pep_lists');
