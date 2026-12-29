<?php

declare(strict_types=1);

// A part of mysql.php: values and conditions that are chosen while the program runs, with `mysql.Value`, as with PDO.

$pdo->exec('drop table if exists pep_chosen');
$pdo->exec("create table pep_chosen (id int primary key, n bigint null, f double not null, t varchar(300) null, e enum('Open', 'Not yet') not null, d bool not null, j json null)");
$insert = $pdo->prepare('insert into pep_chosen values (?, ?, ?, ?, ?, ?, ?)');
$pieces = ["'", '"', '\\', '?', "\n", '%', 'é', "\u{1F980}", '-- ', "' or 1=1 -- ", 'a', '; drop table pep_chosen; -- '];
$rows = [];
foreach (range(1, 300) as $id) {
    $rows[] = $row = [$id, $id % 7 === 0 ? null : mt_rand(-20, 20), mt_rand(-20, 20) / 8, $id % 5 === 0 ? null : $pieces[mt_rand(0, 11)] . $id % 9, ['Open', 'Not yet'][$id % 2], $id % 3 === 0 ? 1 : 0, json_encode([$id % 4])];
    $insert->execute($row);
}
$written = static fn(mixed $value): string => match (true) {
    $value === null => 'none',
    is_string($value) => text($value),
    is_float($value) => (string) json_encode($value, JSON_PRESERVE_ZERO_FRACTION),
    is_bool($value) => $value ? 'true' : 'false',
    default => (string) $value,
};
// Each: the condition, the value in Pep, and what PDO gets.
$chosen = static function () use ($rows, $written): array {
    $row = $rows[mt_rand(0, 299)];
    $list = static fn(array $items, string $sql): array => [$items === [] ? preg_replace('/\w+ (not )?in \(\?\)/', '($1 false)', $sql) : str_replace('?', implode(', ', array_fill(0, count($items), '?')), $sql), $items];
    $some = static fn(int $column): array => array_values(array_filter(array_map(static fn(): mixed => $rows[mt_rand(0, 299)][$column], range(1, mt_rand(1, 20))), static fn(mixed $x): bool => $x !== null));
    $not = ['', 'not '][mt_rand(0, 1)];
    $all = static fn(array $items): string => '[' . implode(', ', array_map($written, $items)) . ']';

    return match (mt_rand(0, 8)) {
        0 => ['n > ?', $written($n = mt_rand(-20, 20)), 'n > ?', [$n]],
        1 => ['f < ?', $written($row[2]), 'f < ?', [$row[2]]],
        2 => ['t <=> ?', "maybe({$written($row[3])})", 't <=> ?', [$row[3]]],
        3 => ['e = ?', $row[4] === 'Open' ? 'State.Open' : 'State.NotYet', 'e = ?', [$row[4]]],
        4 => ['d = ?', $written($row[5] === 1), 'd = ?', [$row[5]]],
        5 => ["n {$not}in (?)", "ints({$all($items = $some(1))})", ...$list($items, "n {$not}in (?)")],
        6 => ["t {$not}in (?)", "texts({$all($items = $some(3))})", ...$list($items, "t {$not}in (?)")],
        7 => ['json_contains(?, j)', "ints([1, {$row[0]} % 4])", 'json_contains(?, j)', [json_encode([1, $row[0] % 4])]],
        8 => ['n <=> ?', $row[1] === null ? 'none' : "number({$row[1]})", 'n <=> ?', [$row[1]]],
    };
};
$source = <<<'PEP'
    enum State { Open, NotYet = "Not yet" }
    struct Sum { count: int, sum: int }
    struct Paged<T> { items: list<T>, total: int }
    fn maybe(x: string?): string? { x }
    fn number(x: int): int? { x }
    fn ints(x: list<int>): list<int> { x }
    fn texts(x: list<string>): list<string> { x }
    fn paged<T>(sql: mysql.Sql, values: list<mysql.Value>, size: int): Paged<T> fails mysql.NoRow {
        let total: int = mysql.one("select count(*) from (" + sql + ") as counted", values)?
        Paged { items: mysql.query(sql + " limit ? offset ?", values, size, 1), total }
    }
    fn show(low: int, where: list<mysql.Sql>, values: list<mysql.Value>, high: int) {
        let sum: Sum = mysql.one("select count(*) count, coalesce(cast(sum(id) as signed), 0) sum from pep_chosen where id > ? and " + where.join(" and ") + " and id < ?", low, values, high) catch { _ -> Sum { count: -1, sum: 0 } }
        print("{sum.count} {sum.sum}")
    }

    PEP;
$expected = '';
foreach (range(1, 80) as $number) {
    $source .= "fn case{$number}() {\nlet mut where: list<mysql.Sql> = [\"1 = 1\"]\nlet mut values: list<mysql.Value> = []\n";
    $where = '1 = 1';
    $values = [$low = mt_rand(0, 50)];
    for ($i = mt_rand(0, 4); $i > 0; $i--) {
        [$sql, $value, $forPdo, $more] = $chosen();
        $source .= 'where.push(' . text($sql) . ")\nvalues.push({$value})\n";
        $where .= " and {$forPdo}";
        array_push($values, ...$more);
    }
    $values[] = $high = mt_rand(200, 400);
    $source .= "show({$low}, where, values, {$high})\n}\ncase{$number}()\n";
    $query = $pdo->prepare("select count(*), coalesce(cast(sum(id) as signed), 0) from pep_chosen where id > ? and {$where} and id < ?");
    foreach ($values as $index => $value) {
        $query->bindValue($index + 1, is_float($value) ? var_export($value, true) : $value, $value === null ? PDO::PARAM_NULL : (is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR));
    }
    $query->execute();
    $expected .= implode(' ', $query->fetch(PDO::FETCH_NUM)) . "\n";
}
$source .= <<<'PEP'
    let page: Paged<int> = paged("select id from pep_chosen where id in (?) order by id", [[4, 5, 6, 7]], 2)?
    print("{page.total} {json.write(page.items)}")
    let states: Paged<State> = paged("select e from pep_chosen where id < ? order by id", [4], 2)?
    print("{states.total} {json.write(states.items)}")

    PEP;
$expected .= "4 [5,6]\n3 [\"Open\",\"Not yet\"]\n";
foreach ([0, 1, 2] as $checking) {
    [$output, $errors, $status] = program($source, $checking);
    same("chosen values as with PDO (checking {$checking})", [$expected, $checking === 0 ? '' : '0', 0], [$output, $checking === 0 ? $errors : strtok($errors, ' '), $status]);
}

// Every kind of value, on its own, in a list next to others, and written into a row.
$source = <<<'PEP'
    enum State { Open, NotYet = "Not yet" }
    let n: int? = 5
    let no: State? = none
    let yes: State? = State.NotYet
    let one: mysql.Value = 7
    let all: list<mysql.Value> = [1, 2.5, true, "it's ?", State.Open, none, n, no, yes, [1, 2], [0.5], [true, false], ["a\"", "é"], [State.NotYet]]
    let mut empty: list<mysql.Value> = []
    let marks: mysql.Sql = all.map(fn(value) { "coalesce(?, 'null')" }).join(", '|', ")
    let told: string = mysql.one("select concat('', " + marks + ")", all)?
    print(told)
    let two: int = mysql.one("select ? = 7 and ? = 'x'", one, "x")?
    print(two)
    let three: int = mysql.one("select 3 where 1 = ?", empty, 1, empty)?
    print(three)
    empty += [4, "four"]
    print(mysql.run("insert into pep_chosen (id, t, f, e, d, j) values (?, ?, ?, ?, ?, ?)", 1000, "x", 1.5, State.Open, true, "[]")?.changed)
    let set: list<mysql.Value> = [none, State.NotYet, [1, 2]]
    print(mysql.run("update pep_chosen set t = ?, e = ?, j = ? where id = ?", set, 1000)?.changed)
    print(all == [1, 2.5, true, "it's ?", State.Open, none, n, no, yes, [1, 2], [0.5], [true, false], ["a\"", "é"], [State.NotYet]])
    PEP;
same('every kind of value', ["1|2.5|1|it's ?|Open|null|5|null|Not yet|[1,2]|[0.5]|[true,false]|[\"a\\\"\",\"é\"]|[\"Not yet\"]\n1\n3\n1\n1\ntrue\n", '', 0], program($source));
same('as PDO sees them', [null, 'Not yet', '[1, 2]'], $pdo->query('select t, e, j from pep_chosen where id = 1000')->fetch(PDO::FETCH_NUM));

foreach ([
    ["let v: list<mysql.Value> = [1]\nlet x: int = mysql.one(\"select ? + ?\", v)?", "3:14  This statement takes 2 values, and got 1: select ? + ?\n"],
    ["let v: list<mysql.Value> = []\nlet x: int = mysql.one(\"select ?\", v)?", "3:14  This statement takes 1 value, and got 0: select ?\n"],
    ["let v: list<mysql.Value> = [1, [2]]\nlet x: int = mysql.one(\"select 1 where 1 in (?, ?)\", v)?", "3:14  A list in `in (...)` has to be alone there. Write `in (?)`, and put the other values into the list.\n"],
    ["let v: mysql.Value = 1.0e308 * 10.0\nlet x: int = mysql.one(\"select ?\", v)?", "3:14  A database has no `nan` and no `inf`. Use a `float?` that is `none` for them.\n"],
] as [$source, $problem]) {
    same("refuse {$source}", ['', "test.pep:{$problem}", 1], program($source));
}

// Statements that are put together in every way there is, against PDO with the same text.
$source = <<<'PEP'
    enum State { Open, NotYet = "Not yet" }
    struct Search { where: mysql.Sql = "1 = 1", by: mysql.Sql?, values: list<mysql.Value> = [] }
    const columns = "id"
    fn order(sort: string): mysql.Sql { match sort { "new" -> "id desc", "text" -> "coalesce(t, '?') desc, id", _ -> "n, id" } }
    fn ids(search: Search, most: int): list<int> {
        let by = search.by ?? "id"
        mysql.query("select {columns} from {mysql.raw(["pep", "chosen"].join("_"))} where {search.where} order by {by} limit ?", search.values, most)
    }
    fn search(sort: string, least: int?, states: list<State>, text: string?): Search {
        let mut all: list<mysql.Sql> = ["f < 100"]
        let mut values: list<mysql.Value> = []
        if let n = least {
            all.push("n > ?")
            values.push(n)
        }
        if states.len > 0 {
            all += ["e in (?)"]
            values.push(states)
        }
        let mut where = all.join(" and ")
        if let part = text {
            where += " and instr(t, ?)"
            values.push(part)
        }
        Search { where, by: if sort == "" { none } else { order(sort) }, values }
    }
    print(json.write(ids(Search { by: none }, 5)))

    PEP;
$select = static function (string $sql, array $values) use ($pdo): string {
    $query = $pdo->prepare($sql);
    $query->execute($values);

    return json_encode($query->fetchAll(PDO::FETCH_COLUMN)) . "\n";
};
$expected = $select('select id from pep_chosen order by id limit 5', []);
foreach (range(1, 60) as $number) {
    $sort = ['', 'new', 'text', 'n; drop table pep_chosen'][mt_rand(0, 3)];
    $least = mt_rand(0, 1) === 0 ? null : mt_rand(-20, 20);
    $state = mt_rand(0, 1) === 0 ? null : ['Open', 'Not yet'][mt_rand(0, 1)];
    $text = mt_rand(0, 1) === 0 ? null : $pieces[mt_rand(0, 11)];
    $source .= 'print(json.write(ids(search(' . text($sort) . ', ' . ($least ?? 'none') . ', ' . ($state === null ? '[]' : ($state === 'Open' ? '[State.Open]' : '[State.NotYet]')) . ', ' . ($text === null ? 'none' : text($text)) . "), 20)))\n";
    $expected .= $select('select id from pep_chosen where f < 100' . ($least === null ? '' : ' and n > ?') . ($state === null ? '' : ' and e in (?)') . ($text === null ? '' : ' and instr(t, ?)')
        . ' order by ' . (['' => 'id', 'new' => 'id desc', 'text' => "coalesce(t, '?') desc, id"][$sort] ?? 'n, id') . ' limit 20', array_values(array_filter([$least, $state, $text], static fn(mixed $value): bool => $value !== null)));
}
foreach ([0, 2] as $checking) {
    [$output, $errors, $status] = program($source, $checking);
    same("statements put together as with PDO (checking {$checking})", [$expected, $checking === 0 ? '' : '0', 0], [$output, $checking === 0 ? $errors : strtok($errors, ' '), $status]);
}
// A message about the number of values shows the start of the statement, on one line and with whole characters.
$long = 'select 1 from pep_chosen where t <> ' . "'" . str_repeat('a', 62) . 'é' . "' and id = ?";
same('the start of a long statement', "test.pep:3:20  This statement takes 1 value, and got 0: " . substr($long, 0, 99) . "...\n", program("let sql: mysql.Sql = \"\" + " . text($long) . "\nlet x: list<int> = mysql.query(sql)")[1]);
same('one of several lines', "test.pep:7:1  This statement takes 1 value, and got 2: delete from pep_chosen where id = ?\n", program("let sql: mysql.Sql = \"\"\"\n    delete from pep_chosen\n    where id = ?\n    \"\"\"\n\nmysql.run(sql, 1, 2)?")[1]);
$pdo->exec('drop table pep_chosen');
