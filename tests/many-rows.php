<?php

declare(strict_types=1);

// A part of mysql.php: many rows in one statement, `values ?`. PDO, which writes one after the other, says what is right.

$make = static fn(): mixed => $pdo->exec("drop table if exists pep_many; create table pep_many (id int primary key auto_increment, name varchar(300) unique, n bigint null, f double null, b bool null, e varchar(20) null, j json null, t longtext null) charset=utf8mb4 collate=utf8mb4_bin");
$all = static fn(): array => $pdo->query('select id, name, n, f, b, e, j, md5(t), length(t) from pep_many order by id')->fetchAll(PDO::FETCH_NUM);
$start = "enum State { Open, Done, NotYet = \"Not yet\" }\nstruct Row { id: int = 0, name: string, n: int?, f: float?, b: bool?, e: State?, j: list<string>, t: string = \"\" }\n";

// Random rows, of a number that fits in one statement or not, by way of a struct and as lists.
$pieces = ["'", '"', '\\', '?', "\n", 'é', "\u{1F980}", '-- ', '),(', 'a', "\0"];
foreach ([1, 2, 16, 17, 999, 1000, 1001, 2500, mt_rand(3, 4000)] as $count) {
    $make();
    $source = 'var rows: list<Row> = []' . "\n";
    $values = [];
    for ($i = 0; $i < min($count, 40); $i++) {
        $values[] = $value = [implode('', array_map(static fn(): string => $pieces[array_rand($pieces)], range(1, mt_rand(1, 5)))), mt_rand(0, 3) === 0 ? null : mt_rand(-9_000_000_000, 9_000_000_000), mt_rand(0, 3) === 0 ? null : mt_rand(-50, 50) / 8, [null, true, false][mt_rand(0, 2)], [null, 'Open', 'Done', 'Not yet'][mt_rand(0, 3)], mt_rand(0, 1) ? [] : ['x', 'é"']];
        $source .= 'rows.push(Row { name: ("' . bin2hex($value[0]) . '".fromHex() ?? ""), n: ' . json_encode($value[1]) . ', f: ' . json_encode($value[2], JSON_PRESERVE_ZERO_FRACTION) . ', b: ' . json_encode($value[3])
            . ', e: ' . ($value[4] === null ? 'null' : 'State.' . str_replace('Not yet', 'NotYet', $value[4])) . ', j: ' . json_encode($value[5], JSON_UNESCAPED_UNICODE) . " })\n";
    }
    $source = str_replace(': null', ': none', $source) . "let few = rows\nrows = []\nfor i in 0..{$count} {\nlet row = few[i % few.len]\nrows.push(Row { ...row, name: row.name + \"{i}\" })\n}\n";
    $insert = $pdo->prepare('insert into pep_many (name, n, f, b, e, j) values (?, ?, ?, ?, ?, ?)');
    $pdo->beginTransaction();
    for ($i = 0; $i < $count; $i++) {
        $value = $values[$i % count($values)];
        $insert->execute([$value[0] . $i, $value[1], $value[2], $value[3] === null ? null : (int) $value[3], $value[4], json_encode($value[5], JSON_UNESCAPED_UNICODE)]);
    }
    $pdo->commit();
    $wanted = $all();
    $ways = [
        'mysql.run("insert into pep_many (name, n, f, b, e, j) values ?", rows)?',
        "let sql: mysql.Sql = \"insert into pep_many(`j`, name, b,\\n n, f , e)\\nVALUES\\t? \"\nmysql.run(sql, rows)?",
        'mysql.run("insert into pep_many (name, n, f, b, e, j) values ?", rows.map(fn(row): list<mysql.Value> { [row.name, row.n, row.f, row.b, row.e, row.j] }))?',
        "let table: mysql.Sql = \"pep_many\"\nlet done: mysql.Done = mysql.transaction(fn() { mysql.run(\"insert into {table} (name, n, f, b, e, j) values ?\", rows)? })?",
    ];
    foreach ($ways as $number => $way) {
        $make();
        $way = str_contains($way, 'let done') ? $way : preg_replace('/^mysql\.run/m', 'let done = mysql.run', $way);
        same("{$count} rows, way {$number}", [["{$count} 1\n", $number % 2 === 0 ? '' : '0', 0], $wanted], [(static function () use ($start, $source, $way, $number): array {
            [$output, $errors, $status] = program("{$start}{$source}{$way}\nprint(\"{done.changed} {done.id}\")", $number % 2 === 0 ? 0 : 2);

            return [$output, $number % 2 === 0 ? $errors : strtok($errors, ' '), $status];
        })(), $all()]);
    }
}

// All of them or none, however many statements it takes, and in a transaction that goes on nothing but them is taken back.
$make();
[$output, $errors, $status] = program($start . <<<'PEP'
    fn count(): int { mysql.one("select count(*) from pep_many") catch { _ -> -1 } }
    fn store(rows: list<Row>): string {
        let done = mysql.run("insert into pep_many (name, t, j) values ?", rows) catch { mysql.Duplicate { problem } -> return problem }
        "{done.changed}"
    }
    var rows: list<Row> = []
    for i in 0..3500 { rows.push(Row { name: "n{i}", n: none, f: none, b: none, e: none, j: [], t: if i % 700 == 0 { "é".repeat(400000) } else { "" } }) }
    rows[3400].name = "n5"
    print(store(rows))
    print(count())
    mysql.transaction(fn() {
        mysql.run("insert into pep_many (name) values ('first')")?
        print(store(rows))
        print(count())
        mysql.run("insert into pep_many (name) values ('last')")?
    })?
    print(count())
    mysql.run("start transaction")
    print(store(rows.slice(0, 3400)))
    mysql.run("rollback")
    print(count())
    rows[3400].name = "n3400"
    print(store(rows))
    print(store([]))
    // What comes after the rows, with a value of its own.
    let again = mysql.run("insert into pep_many (name, n) values ? as new on duplicate key update n = new.n + ?, e = ?", [["n1", 5], ["first", 6], ["other", 7]], 100, State.Done)?
    print(again.changed)
    let sums: list<int> = mysql.query("select n from pep_many where n is not null order by n")
    print(sums == [7, 105, 106])
    print(mysql.run("replace into pep_many (name, n) values ?", [["n1", 1]])?.changed)
    print(mysql.run("insert ignore into pep_many (name) values ?", ["n1", "n2", "new"])?.changed)
    // Few statements stay prepared.
    for i in 1..200 { mysql.run("insert ignore into pep_many (name) values ?", rows.slice(0, i))? }
    let prepared: int = mysql.one("select count(*) from performance_schema.prepared_statements_instances where sql_text like 'insert ignore into pep_many (name) values (%'")?
    print(prepared)
    PEP, 2);
same('all or none', ["Duplicate entry 'n5' for key 'pep_many.name'\n0\nDuplicate entry 'n5' for key 'pep_many.name'\n1\n2\n3400\n2\n3500\n0\n5\ntrue\n2\n1\n16\n", '0', 0], [$output, strtok($errors, ' '), $status]);

// What only the running program can know.
foreach ([
    ['let sql: mysql.Sql = "insert into pep_many (name, colour) values ?"', 'sql, rows', 'This statement has a column `colour`, and the rows have no field with that name.'],
    ['let sql: mysql.Sql = "insert into pep_many values ?"', 'sql, rows', 'Which field goes into which column is said by their names, so write the columns: `insert into users (name, email) values ?`.'],
    ['let sql: mysql.Sql = "insert into pep_many (name, n) values ?"', 'sql, [["a", "b"], ["c"]]', 'These rows have values for 2 columns, and the one at 1 for 1.'],
    ['let sql: mysql.Sql = "insert into pep_many (name, n) values ?"', 'sql, ["a"]', 'Each of these rows is one value, and this statement has 2 columns. Give a list of structs or of lists.'],
    ['let sql: mysql.Sql = "insert into pep_many (name, n) values ?"', 'sql, rows, 5', 'This statement takes 1 value, and got 2: insert into pep_many (name, n) values ?'],
    ['let sql: mysql.Sql = "insert into pep_many (name, n) values (?)" + if rows.len == 9 { "values ?" } else { "" }', 'sql, lists', 'A list of rows stands right behind the word `values`, without parentheses: `insert into users (name, email) values ?`.'],
    ['let sql: mysql.Sql = "insert into pep_many (name) values ?"', 'sql, maybe', 'These rows are `none`. Write `?? []` after them, for a list with nothing in it.'],
    ['', '"insert into pep_many (f) values ?", [0.0 + 1.5e308 * 10.0]', 'A database has no `nan` and no `inf`. Use a `float?` that is `none` for them.'],
    ['', '"insert into pep_many (name) values ?", ["x".repeat(400)]', "MySQL: Data too long for column 'name' at row 1"],
] as [$before, $call, $problem]) {
    same("rows: {$problem}", ['', "test.pep:8:1  {$problem}\n", 1], program($start . "let rows = [Row { name: \"a\", n: 1, f: 1, b: true, e: none, j: [] }]\nlet lists: list<list<mysql.Value>> = [[\"a\", 1]]\nlet maybe: list<string>? = none\n{$before}\nmysql.run({$call})?"));
}
$pdo->exec('drop table pep_many');
