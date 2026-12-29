<?php

declare(strict_types=1);

// A part of mysql.php: a list that a function gives back as mysql.query made it stays where it is. See Leaving.php.

$pdo->exec('drop table if exists pep_back');
$pdo->exec('create table pep_back (id int primary key, t varchar(300) not null, m varchar(50) null, n bigint null, e varchar(9) not null)');
$insert = $pdo->prepare('insert into pep_back values (?, ?, ?, ?, ?)');
$rows = [];
foreach (range(1, 300) as $id) {
    $rows[$id] = [$id, "t{$id}" . str_repeat('é', $id % 90), $id % 3 === 0 ? null : "m{$id}", $id % 4 === 0 ? null : -$id, ['Open', 'Done'][$id % 2]];
    $insert->execute($rows[$id]);
}
$shown = static fn(int $from, int $to): string => implode(',', array_map(static fn(array $row): string => "{$row[0]}{$row[1]}" . ($row[2] ?? '-') . ($row[3] ?? 0), array_slice($rows, $from - 1, max(0, $to - $from + 1))));
$many = implode(', ', array_map(static fn(int $number): string => "{$number} c{$number}", range(1, 900)));
$source = <<<PEP
    enum State { Open, Done }
    struct Row { id: int, t: string, m: string?, n: int? }
    struct Kind { id: int, e: State }
    struct Page { rows: list<Row>, next: int }
    struct Wide { id: int, c900: int }
    error Empty { rows: list<Row> }
    fn some(from: int, to: int): list<Row> { mysql.query("select * from pep_back where id between ? and ? order by id", from, to) }
    fn again(from: int, to: int): list<Row> { some(from, to) }
    fn like(start: string): list<Row> { let mut text = start
        text += "%"
        mysql.query("select id, t, m, n from pep_back where t like ? order by id", text) }
    fn page(from: int): Page { Page { rows: again(from, from + 9), next: from + 10 } }
    fn full(from: int, to: int): list<Row> fails Empty { let rows = again(from, to)
        if rows.len == 0 { fail Empty { rows: some(1, 2) } }
        rows }
    fn sure(from: int, to: int): list<Row> { full(from, to) catch { Empty { rows } -> rows } }
    fn either(isFirst: bool): list<Row> { if isFirst { return some(1, 3) }
        let other = some(200, 230)
        other.slice(0, 2) }
    fn names(): list<string?> { mysql.query("select m from pep_back order by id") }
    fn numbers(): list<int> { mysql.query("select id from pep_back order by id desc") }
    fn kinds(): list<Kind> { mysql.query("select id, e from pep_back order by id") }
    fn wide(): list<Wide> { mysql.query("select id, {$many} from pep_back where id < 4 order by id") }
    fn deep(n: int): string { let rows = some(n, n + 1)
        if n == 0 { "" } else { deep(n - 1) + "{rows[0].id}" } }
    fn show(rows: list<Row>): string { rows.map(fn(row) { "{row.id}{row.t}{row.m ?? "-"}{row.n ?? 0}" }).join(",") }

    let first = again(1, 100)
    let mut kept = again(5, 9)
    let second = like("t2")
    kept[0].t += "!"
    kept.push(some(300, 300)[0])
    for i in 0..5 { let rows = page(i * 10 + 1)
        kept = if i % 2 == 0 { rows.rows } else { kept }
        print("{rows.next} {show(rows.rows)}") }
    print(show(first))
    print(show(kept))
    print(second.len)
    print(show(sure(290, 400)) + show(sure(400, 500)) + show(either(true)) + show(either(false)))
    print("{names().map(fn(one) { one ?? "-" }).join("")} {numbers().map(fn(one) { "{one}" }).join("")}")
    print(kinds().map(fn(one) { "{one.id}{one.e}" }).join(""))
    print(wide().map(fn(one) { "{one.id} {one.c900}" }).join(","))
    print(deep(9))
    print(async.map([1, 50, 100], fn(from) { again(from, from + 40) }).map(fn(rows) { show(rows) }).join(";"))
    let tried = async.attempt(fn() { sure(7, 8) })
    let inside = mysql.transaction(fn() { mysql.run("delete from pep_back where id = 8")
        let left = again(7, 9)
        if left.len == 2 { fail Empty { rows: left } }
        left }) catch { Empty { rows } -> rows }
    print(show(match tried { Done { value } -> value, Mistake -> [] }) + show(inside))
    PEP;
$parts = [];
for ($i = 0; $i < 5; $i++) {
    $parts[] = $i * 10 + 11 . ' ' . $shown($i * 10 + 1, $i * 10 + 10);
}
array_push(
    $parts,
    $shown(1, 100),
    $shown(41, 50),
    (string) count(array_filter($rows, static fn(array $row): bool => str_starts_with($row[1], 't2'))),
    $shown(290, 300) . $shown(1, 2) . $shown(1, 3) . $shown(200, 201),
    implode('', array_map(static fn(array $row): string => $row[2] ?? '-', $rows)) . ' ' . implode('', range(300, 1)),
    implode('', array_map(static fn(array $row): string => $row[0] . $row[4], $rows)),
    '1 900,2 900,3 900',
    '123456789',
    implode(';', [$shown(1, 41), $shown(50, 90), $shown(100, 140)]),
    $shown(7, 8) . $shown(7, 7) . ',' . $shown(9, 9),
);
$everyWay('lists that functions give back', $source, implode("\n", $parts) . "\n");

// Nothing is copied on its way, and little stays beside it: a function that asks once more for each of 2,000 calls inside each other.
$program = (new Pep\Compiler('mysql.use("' . $address . "\")\n" . <<<'PEP'
    struct Row { id: int, t: string }
    fn all(): list<Row> { mysql.query("select id, t from pep_back") }
    fn two(): list<Row> { all() }
    fn deep(n: int): int { let rows = none1()
        if n == 0 { rows.len } else { rows.len + deep(n - 1) } }
    fn none1(): list<Row> { mysql.query("select id, t from pep_back where id < ?", 0) }
    let rows = two()
    print("{rows.len} {deep(2000)}")
    PEP, 'test.pep'))->with(2, false)->compile();
file_put_contents("{$directory}/back", $program);
chmod("{$directory}/back", 0o700);
$process = proc_open(['timeout', '30', "{$directory}/back"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
[$output, $errors] = [stream_get_contents($pipes[1]), stream_get_contents($pipes[2])];
same('a list of rows is not copied on its way', ["300 0\n", 0, true], [$output, proc_close($process), preg_match('/^0 (\d+)$/', trim($errors), $found) === 1 && (int) $found[1] < 1000 ?: $errors]);
$pdo->exec('drop table pep_back');
