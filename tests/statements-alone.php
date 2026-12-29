<?php

declare(strict_types=1);

// A part of mysql.php: a statement that stands alone and gets into a deadlock with a transaction. MySQL takes back all of it, as the other one has changed
// more, and it is sent again. tests/parts/lying-database.php has the cases that a real one makes only by chance.

$pdo->exec('drop table if exists pep_alone');
$pdo->exec('create table pep_alone (id int primary key, amount int not null) engine=innodb');
foreach ([0, 2] as $checking) {
    [$output, $errors, $status] = program(<<<'PEP'
        struct Row { id: int, amount: int }
        fn run(sql: mysql.Sql): int { (mysql.run(sql) catch { mysql.Duplicate -> mysql.Done { changed: -1, id: 0 } }).changed }
        fn until(work: fn(): bool) {
            let mut tries = 0
            while !work() {
                tries += 1
                if tries > 4000 { program.exit(9) }
                time.sleep(0.005)
            }
        }
        // The other one has the second row, and wants the first one when the statement has that and waits for the second.
        fn against(name: string, work: fn(): string) {
            run("delete from pep_alone")
            run("insert into pep_alone values (1, 0), (2, 0), (3, 0)")
            shared.forget("held")
            let other = async.start(fn() {
                run("start transaction")
                mysql.run("insert into pep_alone values ?", (10000..13000).map(fn(id): list<int> { [id, 0] })) catch { mysql.Duplicate -> {} }
                run("update pep_alone set amount = amount + 1 where id = 2")
                shared.add("held", 1, 60)
                until(fn() {
                    let waiting: list<int> = mysql.query("select 1 from performance_schema.data_locks where object_schema = database() and object_name = 'pep_alone' and lock_status = 'WAITING'")
                    waiting.len > 0
                })
                run("update pep_alone set amount = amount + 1 where id = 1")
                run("delete from pep_alone where id > 9999")
                run("commit")
                true
            })
            until(fn() { shared.count("held") > 0 })
            let given = work()
            async.wait(other)
            let rows: list<int> = mysql.query("select amount from pep_alone order by id limit 3")
            print("{name}: {given}, {rows.map(fn(n) { "{n}" }).join(" ")}, {mysql.inTransaction()}")
        }

        against("run", fn() { "{run("update pep_alone set amount = amount + 10 where id in (1, 2)")}" })
        against("query", fn() {
            let rows: list<Row> = mysql.query("select * from pep_alone where id < 3 order by id for update")
            rows.map(fn(row) { "{row.id}={row.amount}" }).join(" ")
        })
        against("one", fn() {
            let row: Row = mysql.one("select * from pep_alone where id < 3 order by id for update") catch { mysql.NoRow -> return "none" }
            "{row.id}={row.amount}"
        })
        // Sorted, so that it has all of them before it gives the first one. After that it would be a mistake.
        against("each", fn() { "{mysql.each("select * from pep_alone where id < 3 order by amount, id for update", fn(row: Row) { print("{row.id}={row.amount}") })}" })
        // More than go in one statement, so they are in a transaction of their own.
        against("rows", fn() {
            let ids = [1] + (4..1600).map(fn(id) { id }) + [2]
            mysql.run("insert into pep_alone values ? on duplicate key update amount = amount + 5", ids.map(fn(id): list<int> { [id, 7] })) catch { mysql.Duplicate -> {} }
            "all"
        })
        against("in a transaction", fn() {
            match async.attempt(fn() {
                run("start transaction")
                run("update pep_alone set amount = amount + 10 where id in (1, 2)")
            }) { Done -> "done", Mistake { message } -> message }
        })
        PEP, $checking);
    same("statements that stand alone ({$checking})", [<<<'TEXT'
        run: 2, 11 11 0, false
        query: 1=1 2=1, 1 1 0, false
        one: 1=1, 1 1 0, false
        1=1
        2=1
        each: 2, 1 1 0, false
        rows: all, 6 6 0, false
        in a transaction: MySQL: Deadlock found when trying to get lock; try restarting transaction, 1 1 0, false

        TEXT, 0], [$output === '' ? $errors : $output, $status]);
}
$pdo->exec('drop table pep_alone');
