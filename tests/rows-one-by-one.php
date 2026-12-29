<?php

declare(strict_types=1);

// A part of mysql.php: the rows of a statement one by one, `mysql.each`.

$pdo->exec('drop table if exists pep_each');
$pdo->exec('create table pep_each (id int primary key, t varchar(300) not null, m varchar(50) null, n bigint null, f double not null, e varchar(9) not null, l json not null, s json null)');
$pieces = ["'", '"', '\\', "\n", 'é', "\u{1F980}", 'a', 'bc', ''];
$some = static fn(int $most): string => implode('', array_map(static fn(): string => $pieces[array_rand($pieces)], range(0, mt_rand(0, $most))));
$insert = $pdo->prepare('insert into pep_each values (?, ?, ?, ?, ?, ?, ?, ?)');
$rows = [];
$pdo->beginTransaction();
foreach (range(1, 3000) as $id) {
    $sub = mt_rand(0, 2) === 0 ? null : ['t' => $some(3), 'l' => array_map(static fn(): int => mt_rand(0, 99), range(0, mt_rand(0, 3)))];
    $rows[$id] = ['id' => $id, 't' => $some(8), 'm' => mt_rand(0, 2) === 0 ? null : $some(3), 'n' => mt_rand(0, 2) === 0 ? null : mt_rand(-5, 5), 'f' => mt_rand(1, 50) / 8.0, 'e' => ['Open', 'Done'][mt_rand(0, 1)], 'l' => array_map(static fn(): string => $some(3), range(1, mt_rand(1, 4))), 's' => $sub];
    $insert->execute(array_map(static fn(mixed $value): mixed => is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : (is_float($value) ? var_export($value, true) : $value), array_values($rows[$id])));
}
$pdo->commit();
$start = <<<'PEP'
    enum State { Open, Done }
    struct Sub { t: string, l: list<int> }
    struct Row { id: int, t: string, m: string?, n: int?, f: float, e: State, l: list<string>, s: Sub? }
    error Enough { t: string, row: Row }
    error Other { l: list<string> }
    fn show(row: Row) { print(json.write(row)) }

    PEP;
$json = static fn(mixed $value): string => str_replace('\/', '/', json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)) . "\n";

/** The same in every way to use memory, as in tests/parts/random-memory.php. */
$everyWay = static function (string $name, string $source, string $expected) use ($directory, $address): void {
    $compiler = new Pep\Compiler('mysql.use("' . $address . "\")\n{$source}", 'test.pep');
    foreach ([[0, false], [0, true], [1, false], [2, false], [2, true]] as [$checking, $copyAll]) {
        $program = $compiler->with($checking, $copyAll)->compile();
        if (is_array($program)) {
            same("{$name}: compiles", '', "{$program[0]->position->line}: {$program[0]->getMessage()}\n{$source}");
            return;
        }
        file_put_contents("{$directory}/every", $program);
        chmod("{$directory}/every", 0o700);
        $process = proc_open(['timeout', '30', "{$directory}/every"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        [$output, $errors] = [stream_get_contents($pipes[1]), stream_get_contents($pipes[2])];
        $status = proc_close($process);
        // Only the first line that differs, as all of it is long.
        [$wanted, $got] = [explode("\n", $expected), explode("\n", $output)];
        $line = array_find_key($wanted, static fn(string $one, int $at): bool => $one !== ($got[$at] ?? null)) ?? count($wanted) - 1;
        same("{$name} (" . $checking . ($copyAll ? ', copy all' : '') . ')', [$line, $wanted[$line], count($wanted), $checking === 0 ? '' : '0', 0], [$line, $got[$line] ?? null, count($got), $checking === 0 ? $errors : strtok($errors, ' '), $status]);
    }
};

// Random programs: what a function does with a row, what it remembers, and how it stops.
for ($round = 0; $round < 12; $round++) {
    $source = $start;
    $expected = '';
    for ($part = 0; $part < 4; $part++) {
        [$low, $size] = [mt_rand(0, 2900), mt_rand(0, 60)];
        $wanted = array_slice($rows, $low, $size, true);
        $stop = mt_rand(0, 1) ? $low + mt_rand(1, 70) : 9999;
        $way = mt_rand(0, 5);
        $body = [
            'show(row)',
            "let mut copy = row\ncopy.l.push(more + row.t)\nif let sub = copy.s { copy.l += sub.l.map(fn(x) { \"{x}\" + more }) }\ncopy.s = none\nshow(copy)",
            "let mut all = kept\nall.push(row)\nall += all\nprint(all.map(fn(x) { x.t + more }).join(\"|\"))",
            "let other: Row = mysql.one(\"select * from pep_each where id = ?\", 3001 - row.id) catch { _ -> row }\nprint(json.write([other.t, row.t, more]))",
            "let count = mysql.each(\"select l from pep_each where id < ?\", row.id % 4, fn(l: string) { print(l + more + row.t) })\nprint(count)",
            "let all: list<string> = mysql.transaction(fn() { mysql.query(\"select t from pep_each where id in (?) order by id\", [row.id, 1]) })\nprint(json.write(all + row.l))",
        ][$way];
        $more = $some(2) . $part;
        $source .= "let kept{$part}: list<Row> = mysql.query(\"select * from pep_each where id in (?) order by id\", [3, 5])\nlet more{$part} = (\"" . bin2hex($more) . "\".fromHex() ?? \"\") + \"!\"\n"
            . "fn part{$part}(kept: list<Row>, more: string): int fails Enough, Other {\nmysql.each(\"select * from pep_each where id > ? order by id limit {$size}\", {$low}, fn(row: Row) {\n{$body}\n"
            . "if row.id == {$stop} { " . ($part % 2 === 0 ? 'fail Enough { t: row.t + more, row }' : 'fail Other { l: row.l + [more] }') . " }\n})?\n}\n"
            . "print(part{$part}(kept{$part}, more{$part}) catch {\nEnough { t, row } -> {\nprint(t + row.t)\n-1\n}\nOther { l } -> {\nprint(json.write(l))\n-2\n}\n})\n";
        $more .= '!';
        $count = 0;
        foreach ($wanted as $row) {
            $id = $row['id'];
            $copy = $row;
            $copy['l'][] = $more . $row['t'];
            array_push($copy['l'], ...array_map(static fn(int $x): string => $x . $more, $row['s']['l'] ?? []));
            $copy['s'] = null;
            $expected .= [
                static fn(): string => $json($row),
                static fn(): string => $json($copy),
                static fn(): string => implode('|', array_map(static fn(int $x): string => $rows[$x]['t'] . $more, [3, 5, $id, 3, 5, $id])) . "\n",
                static fn(): string => $json([$rows[3001 - $id]['t'], $row['t'], $more]),
                static fn(): string => implode('', array_map(static fn(int $x): string => $pdo->query("select l from pep_each where id = {$x}")->fetchColumn() . $more . $row['t'] . "\n", $id % 4 > 1 ? range(1, $id % 4 - 1) : [])) . max(0, $id % 4 - 1) . "\n",
                static fn(): string => $json([...$id === 1 ? [] : [$rows[1]['t']], $row['t'], ...$row['l']]),
            ][$way]();
            $count++;
            if ($id === $stop) {
                $expected .= $part % 2 === 0 ? $row['t'] . $more . $row['t'] . "\n" : $json([...$row['l'], $more]);
                $count = $part % 2 === 0 ? -1 : -2;
                break;
            }
        }
        $expected .= "{$count}\n";
    }
    $everyWay("rows one by one, program {$round}", $source, $expected);
}

// All of a table in the memory that one row needs, and what a function does that wants no more.
$pdo->exec("insert into pep_each select a.id * 3000 + b.id, repeat('x', 200), 'm', 1, 1, 'Open', '[]', null from pep_each a join pep_each b on a.id <= 60 and b.id <= 3000");
$source = $start . <<<'PEP'
    fn peak(): int { ((file.read("/proc/self/status") catch { _ -> "" }).lines().find(fn(line) { line.startsWith("VmHWM") }) ?? "").replace("VmHWM:", "").replace("kB", "").trim().toInt() ?? 0 }
    fn connections(): int { mysql.one("select count(*) from information_schema.processlist where db = database()") catch { _ -> -1 } }
    mysql.each("select * from pep_each where id < 100", fn(row: Row) { })
    let before = peak()
    print(mysql.each("select * from pep_each", fn(row: Row) { }))
    print(peak() - before < 12000)
    mysql.run("set @kept = 5")
    // The connection of a script stays, with what was set there.
    for i in 1..20 { mysql.each("select * from pep_each", fn(row: Row) { if row.id == i { fail Enough { t: "", row } } }) catch { Enough -> {} } }
    let kept: int = mysql.one("select @kept")?
    print(kept)
    // In a transaction too, which goes on.
    let left = mysql.transaction(fn() {
        mysql.run("update pep_each set t = 'changed' where id = 1")?
        mysql.each("select * from pep_each order by id", fn(row: Row) { if row.id == 1 { fail Enough { t: row.t, row } } }) catch { Enough { t } -> print(t) }
        mysql.run("update pep_each set t = 'again' where id = 2")?
        mysql.inTransaction()
    })?
    print(left)
    let both: list<string> = mysql.query("select t from pep_each where id < 3 order by id")
    print(both)
    // Mistakes leave nothing open, here nor inside.
    for i in 0..30 {
        let r1 = async.attempt(fn() { mysql.each("select * from pep_each", fn(row: Row) {
            let one: int = mysql.one("select 1") catch { _ -> 0 }
            print(1 / (one - 1))
        }) })
        let r2 = async.attempt(fn() { mysql.transaction(fn() { mysql.each("select * from pep_each", fn(row: Row) { print(row.l[5]) }) }) })
        let r3 = async.attempt(fn() { mysql.each("select * from pep_each", fn(row: Row) { mysql.transaction(fn() { mysql.each("select 1", fn(n: int) { print(1 / (n - 1)) }) }) }) })
        let r4 = async.attempt(fn() { mysql.each("select * from pep_each", fn(row: Row) { if row.id == 5 { mysql.each("select 'x' as id", fn(x: int) { }) } }) })
    }
    time.sleep(0.2)
    print(connections() < 4)
    // Pieces of work, with the row and more connections.
    let sums = async.map([1, 2, 3], fn(i) { mysql.each("select id from pep_each where id <= ?", i * 10, fn(id: int) { async.map([1, 2], fn(x) { let n: int = mysql.one("select ?", x) catch { _ -> 0 }
     n }) }) })
    print(json.write(sums))
    PEP;
$source = str_replace("print(both)", 'print(both.join(" "))', $source);
[$output, $errors, $status] = program($source);
same('large results and those that are left', ["183000 rows\ntrue\n5\nchanged\ntrue\nchanged again\ntrue\n[10,20,30]\n", '', 0], [preg_replace('/^(\d+)$/m', '$1 rows', $output, 1), $errors, $status]);
same('and the transaction was committed', 'changed again', implode(' ', $pdo->query('select t from pep_each where id < 3 order by id')->fetchAll(PDO::FETCH_COLUMN)));

// The script gets its loop while the rows are on their way.
same('a loop in the middle', ["183000\n", '', 0], program('print(mysql.each("select id from pep_each", fn(id: int) { if id == 1 { mysql.transaction(fn() { true }) } }))'));

foreach ([
    ['mysql.each("select id from pep_each where id = 1", fn(x: string) { })', 'The column `id` is a number, and the field is a text.'],
    ['mysql.each("select 1 as a", fn(x: Row) { })', 'This statement gives no column `id`, which the struct has.'],
    ['mysql.each("nonsense", fn(x: int) { })', "MySQL: You have an error in your SQL syntax; check the manual that corresponds to your MySQL server version for the right syntax to use near 'nonsense' at line 1"],
    ['mysql.each("delete from pep_each where id = -1", fn(x: int) { })', 'This statement gives no rows. Use mysql.run for it.'],
    ['mysql.each("select id from pep_each where 1 / 0 or exp(id * 100) > 0", fn(x: int) { })', "MySQL: DOUBLE value is out of range in 'exp((`{$database}`.`pep_each`.`id` * 100))'"],
    ['mysql.transaction(fn() { mysql.each("select id from pep_each", fn(x: int) { mysql.run("delete from pep_each") }) })', 'The rows of `mysql.each` are still on their way, and a transaction has only one connection. Ask for all of it in one statement, such as with a `join`, or take the rows with `mysql.query`.'],
] as [$call, $problem]) {
    [$output, $errors, $status] = program("{$start}{$call}");
    same("each: {$problem}", ['', $problem . "\n", 1], [$output, preg_replace('/^test.pep:8:\d+  /', '', $errors), $status]);
}

// A server with one worker: others go on, connections come back, and those that wait for one another give way.
$server = proc_open(['taskset', '-c', processors(), build($start . strtr(<<<'PEP'
    struct Small { id: int, t: string }
    fn handle(request: http.Request): http.Response {
        if request.path == "/all" { return http.text("{mysql.each("select * from pep_each", fn(row: Row) { })}") }
        if request.path == "/inside" {
            let count = mysql.each("select id from pep_each limit 300", fn(id: int) {
                let same: int = mysql.one("select ?", id) catch { _ -> 0 }
                if same != id { fail Other { l: [] } }
            }) catch { Other -> -1 }
            return http.text("{count}")
        }
        if request.path == "/first" {
            mysql.each("select id from pep_each", fn(id: int) { fail Other { l: [] } }) catch { Other -> {} }
            return http.text("one")
        }
        if request.path == "/stream" {
            return http.stream([], fn(send) {
                let count = mysql.each("select id, t from pep_each order by id", fn(row: Small) { send("{row.id} {row.t}\n") })
                send("{count} {mysql.inTransaction()}")
            })
        }
        if request.path == "/wrong" { mysql.each("select id from pep_each order by id", fn(id: int) { if id == 3 { print(1 / (id - 3)) } }) }
        http.text("{mysql.inTransaction()}")
    }
    mysql.use("ADDRESS")
    http.serve("SERVER", handle)?
    PEP, ['ADDRESS' => $address, 'SERVER' => '127.0.0.1:' . PORT]), 2)], [1 => ['file', "{$directory}/each", 'a'], 2 => ['file', "{$directory}/each", 'a']], $pipes);
for ($try = 0; $try < 200 && !@fsockopen('127.0.0.1', PORT); $try++) {
    usleep(20_000);
}
$ask = static function (string $path) {
    fwrite($socket = connect(), "GET {$path} HTTP/1.0\r\n\r\n");

    return $socket;
};
$body = static fn($socket): string => explode("\r\n\r\n", (string) stream_get_contents($socket), 2)[1] ?? '';
$all = array_map(static fn(): mixed => $ask('/all'), range(1, 3));
$slowest = 0;
for ($i = 0; $i < 20; $i++) {
    $from = microtime(true);
    same('a request beside them', 'false', $body($ask('/')));
    $slowest = max($slowest, microtime(true) - $from);
}
same('waits for nobody', true, $slowest < 0.25 ?: $slowest);
same('three that read all', ['183000'], array_values(array_unique(array_map($body, $all))));
same('with a question for each row', ['300'], array_values(array_unique(array_map($body, array_map(static fn(): mixed => $ask('/inside'), range(1, 5))))));
same('the first row only', ['one'], array_values(array_unique(array_map(static fn(): string => $body($ask('/first')), range(1, 40)))));
same('mistakes', ["Something went wrong here.\n"], array_values(array_unique(array_map(static fn(): string => $body($ask('/wrong')), range(1, 40)))));
same('and it still works', ['300'], array_values(array_unique(array_map($body, array_map(static fn(): mixed => $ask('/inside'), range(1, 5))))));
// An answer that is made of the rows while they come: for who reads all of it slowly, and for who goes away in the middle.
$all = $body($ask('/stream'));
$wanted = hash_init('md5');
foreach ($pdo->query('select id, t from pep_each order by id') as $row) {
    hash_update($wanted, "{$row['id']} {$row['t']}\n");
}
hash_update($wanted, '183000 false');
same('rows in a stream', hash_final($wanted), md5($all));
for ($i = 0; $i < 25; $i++) {
    $socket = $ask('/stream');
    fread($socket, 100_000);
    fclose($socket);
}
$slow = array_map(static fn(): mixed => $ask('/stream'), range(1, 4));
usleep(200_000);
same('others while four wait for their clients', 'false', $body($ask('/')));
same('who all get the same', [$all], array_values(array_unique(array_map($body, $slow))));
same('and it still works after that', ['300'], array_values(array_unique(array_map($body, array_map(static fn(): mixed => $ask('/inside'), range(1, 5))))));
proc_terminate($server);
for ($try = 0; $try < 1000 && proc_get_status($server)['running']; $try++) {
    usleep(10_000);
}
same('and no connection', 0, (int) $pdo->query("select count(*) from information_schema.processlist where db = '{$database}' and id <> connection_id()")->fetchColumn());
same('and nothing is left of the rows', false, str_contains((string) file_get_contents("{$directory}/each"), 'left owned memory'));
$server = null;
$pdo->exec('drop table pep_each');
