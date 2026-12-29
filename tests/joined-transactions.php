<?php

declare(strict_types=1);

// A part of mysql.php: `mysql.transaction` inside another one, and after a `start transaction`, and `async.attempt` in one.

// Random ones inside each other, which fail, and whose failure is handled or not. In between are attempts, which make mistakes. PHP says what is there then.
$programs = [];
for ($round = 0; $round < 25; $round++) {
    $number = 0;
    // Gives the lines, and what they do to a list: the new list, and 0, 1 when a failure goes on or 2 for a mistake.
    $make = static function (int $depth, bool $isAttempt = false) use (&$make, &$number): array {
        $lines = ['store(' . ($first = ++$number) . ')?'];
        $steps = [static fn(array $all): array => [[...$all, $first], 0]];
        for ($i = mt_rand(1, 4); $i > 0; $i--) {
            $n = ++$number;
            $kind = $depth === 0 ? mt_rand(0, 2) : mt_rand(0, 8);
            if ($kind <= 1) {
                $lines[] = "store({$n})?";
                $steps[] = static fn(array $all): array => [[...$all, $n], 0];
            } elseif ($kind === 2 && $i === 1 && mt_rand(0, 1)) {
                $isMistake = $isAttempt && mt_rand(0, 2) > 0;
                $lines[] = $isMistake ? 'if on { broken() }' : "if on { fail Bad { n: {$n} } }";
                $steps[] = static fn(array $all): array => [$all, $isMistake ? 2 : 1];
            } elseif ($kind > 6 && $depth < 3) {
                // Only inside of a `mysql.transaction`: elsewhere it has a connection of its own.
                [$inner, $do] = $make($depth - 1, true);
                $isHandled = mt_rand(0, 2) > 0;
                $lines[] = "match async.attempt(fn() {\n{$inner}\ntrue\n})" . ($isHandled ? ' catch { _ -> async.Outcome.Done { value: false } }' : '?') . ' { Done -> {}, Mistake { message } -> if message != "Division by zero." { print(message) } }';
                $steps[] = static function (array $all) use ($do, $isHandled): array {
                    [$after, $wrong] = $do($all);

                    // A mistake takes back what it did, and a failure is one like any other.
                    return $wrong === 2 ? [$all, 0] : [$after, $isHandled ? 0 : $wrong];
                };
            } elseif ($kind > 2) {
                [$inner, $do] = $make($depth - 1, $isAttempt);
                $isHandled = mt_rand(0, 2) > 0;
                $lines[] = "mysql.transaction(fn() {\n{$inner}\ntrue\n})" . ($isHandled ? ' catch { _ -> {} }' : '?');
                $steps[] = static function (array $all) use ($do, $isHandled): array {
                    [$after, $wrong] = $do($all);

                    // What it did itself is gone, and all before it is there.
                    return $wrong === 0 ? [$after, 0] : [$all, $wrong === 1 && $isHandled ? 0 : $wrong];
                };
            } else {
                $lines[] = 'if !mysql.inTransaction() { print("no") }';
                $steps[] = static fn(array $all): array => [$all, 0];
            }
        }

        return [implode("\n", $lines), static function (array $all) use ($steps): array {
            foreach ($steps as $step) {
                [$all, $wrong] = $step($all);
                if ($wrong !== 0) {
                    return [$all, $wrong];
                }
            }

            return [$all, 0];
        }];
    };
    [$lines, $do] = $make(3);
    $programs[] = [$lines, ...$do([])];
}
$source = $functions . <<<'PEP'
    error Bad { n: int }
    fn broken() { print(1 / [0][0]) }
    fn store(n: int) fails mysql.Duplicate { mysql.run("insert into pep_joined values (?)", n)? }
    fn stored(): string {
        let text = many("select id from pep_joined order by id").map(fn(n) { "{n}" }).join(" ")
        mysql.run("delete from pep_joined")
        text
    }

    PEP;
$wanted = '';
foreach ($programs as $index => [$lines, $all, $wrong]) {
    $source .= "fn case{$index}(on: bool) fails Bad, mysql.Duplicate {\nmysql.transaction(fn() {\n{$lines}\nstore(1000)?\n})?\n}\ncase{$index}(true) catch { _ -> {} }\nprint(stored())\n"
        . "fn hand{$index}(on: bool) fails Bad, mysql.Duplicate {\n{$lines}\n}\nmysql.run(\"start transaction\")\nhand{$index}(true) catch { _ -> {} }\nprint(mysql.inTransaction())\nmysql.run(\"commit\")\nprint(\"{mysql.inTransaction()} {stored()}\")\n";
    // Without one around them, what was done before the failure stays.
    $wanted .= ($wrong !== 0 ? '' : implode(' ', [...$all, 1000])) . "\ntrue\nfalse " . implode(' ', $all) . "\n";
}
$pdo->exec('drop table if exists pep_joined');
$pdo->exec('create table pep_joined (id int primary key) engine=innodb');
foreach ([0, 2] as $checking) {
    [$output, $errors, $status] = program($source, $checking);
    same("transactions inside each other ({$checking})", [$wanted, $checking === 0 ? '' : '0', 0], [$output, $checking === 0 ? $errors : strtok($errors, ' '), $status]);
}

// Only the outermost begins again. What an inner one gives, with values in memory, and mistakes, pieces, `mysql.each` and rows in it.
$pdo->exec('delete from pep_stock');
$pdo->exec('insert into pep_stock values (1, 100), (2, 100), (3, 0)');
foreach ([0, 2] as $checking) {
    [$output, $errors, $status] = program($functions . <<<'PEP'
        fn twice(name: string): list<string> { mysql.transaction(fn() { [name, name + "!"] }) }
        let sums = async.map([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12], fn(i) {
            mysql.transaction(fn() {
                shared.add("began", 1, 60)
                let text = mysql.transaction(fn() {
                    let from = lock(i % 2 + 1)
                    time.sleep(0.004)
                    "text {from}".repeat(3)
                }, 1)
                mysql.transaction(fn() { mysql.transaction(fn() {
                    add((i + 1) % 2 + 1, 1)
                    add(i % 2 + 1, -1)
                }) })
                text
            }, 60).len
        }, 4)
        print("{sums.len} {all()} {shared.count("began") >= 12}")
        mysql.transaction(fn() { print(twice("a").join(" ")) })
        print(mysql.inTransaction())
        print(async.wait(async.start(fn() { mysql.transaction(fn() { async.wait(async.start(fn() { mysql.inTransaction() })) }) })))
        // After a mistake in it nothing is left of either.
        print(told(async.attempt(fn() { mysql.transaction(fn() { add(1, 5)
            mysql.transaction(fn() { add(1, 5)
                1 / (sums.len - 12) }) }) })) + " " + all())
        print(told(async.attempt(fn() { mysql.run("start transaction")
            mysql.transaction(fn() { add(1, 5)
                1 / (sums.len - 12) }) })) + " " + all())
        print(told(async.attempt(fn() { mysql.run("start transaction")
            mysql.transaction(fn() { mysql.run("commit") }) })))
        print(told(async.attempt(fn() { mysql.run("start transaction")
            mysql.transaction(fn() { mysql.run("create table if not exists pep_none (id int)") }) })))
        mysql.run("drop table if exists pep_none")
        // The same level is no other one, and this transaction is one like the first.
        let level = mysql.Level.Serializable
        mysql.transaction(fn() { mysql.transaction(fn() { add(3, 1) }, 3, level) }, 3, level)
        // Rows that need several statements in one that is inside: only what they are is taken back.
        let mut rows: list<int> = []
        for i in 0..2500 { rows.push(i) }
        rows.push(5)
        mysql.transaction(fn() {
            mysql.run("insert into pep_joined values (-1)")?
            mysql.transaction(fn() {
                mysql.run("insert into pep_joined values (-2)")?
                mysql.run("insert into pep_joined values ?", rows) catch { mysql.Duplicate -> { print("twice") } }
                mysql.run("insert into pep_joined values (-3)")?
            })?
        })?
        print(many("select id from pep_joined order by id").map(fn(n) { "{n}" }).join(" "))
        mysql.run("delete from pep_joined")
        PEP, $checking);
    same("the outermost begins again ({$checking})", [<<<'TEXT'
        12 100 100 0 true
        a a!
        false
        false
        55 Division by zero. 100 100 0
        58 Division by zero. 100 100 0
        60 `mysql.transaction` begins, commits and rolls back by itself. To roll back, let its function fail. Take this out: commit
        62 This statement has ended the transaction and kept what it did so far, as MySQL does for some. Do it outside of `mysql.transaction`: create table if not exists pep_none (id int)
        twice
        -3 -2 -1

        TEXT, 0], [$output, $status]);
    $pdo->exec('update pep_stock set amount = 0 where id = 3');
}

// An attempt in a transaction, on its connection: what it sees, a deadlock in it, which begins all again, and all that it may do to the connection.
$pdo->exec('update pep_stock set amount = 100');
$pdo->exec('update pep_stock set amount = 0 where id = 3');
foreach ([0, 2] as $checking) {
    [$output, $errors, $status] = program($functions . <<<'PEP'
        let zero = [0][0]
        fn number(sql: mysql.Sql): int { mysql.one(sql) catch { mysql.NoRow -> -1 } }
        fn joined(): string { let text = many("select id from pep_joined order by id").map(fn(n) { "{n}" }).join(" ")
            mysql.run("delete from pep_joined")
            text }
        fn open(): int { number("select count(*) from information_schema.innodb_trx where trx_mysql_thread_id in (select id from information_schema.processlist where db = database())") }
        fn store(n: int) { mysql.run("insert into pep_joined values (?)", n) catch { mysql.Duplicate -> print("twice") } }
        // It sees what is not committed yet, and nothing is on another connection.
        let first = number("select connection_id()")
        mysql.transaction(fn() {
            store(1)
            let one = async.attempt(fn() {
                store(2)
                "{number("select count(*) from pep_joined")} {number("select connection_id()") == first} {mysql.inTransaction()}"
            })
            match one { Done { value } -> print(value), Mistake { message } -> print(message) }
            print(told(async.attempt(fn() { store(3)
                1 / zero })))
            // Twice inside each other: the inner asks first, and only its own is taken back.
            print(told(async.attempt(fn() {
                print(told(async.attempt(fn() { store(4)
                    1 / zero })))
                store(5)
            })))
            print(told(async.attempt(fn() {
                store(6)
                print(told(async.attempt(fn() { store(7) })))
                mysql.transaction(fn() { store(8)
                    1 / zero })
            })))
            // One that asks nothing, and a wrong statement.
            print(told(async.attempt(fn() { 1 / zero })))
            print(told(async.attempt(fn() { store(9)
                number("select nope from pep_joined") })))
            // Its own pieces are not in it, and a mistake of one is one of the attempt.
            print(told(async.attempt(fn() {
                store(10)
                print(async.wait(async.start(fn() { "{mysql.inTransaction()} {number("select count(*) from pep_joined")}" })))
                async.start(fn() { 1 / zero })
                true
            })))
            // In the middle of rows, which are read to their end.
            print(told(async.attempt(fn() { store(11)
                mysql.each("select 1 union all select 2 union all select 3", fn(n: int) { print(n / (n - 2)) }) })))
            mysql.each("select id from pep_joined order by id", fn(id: int) {
                print("{id} {told(async.attempt(fn() { number("select 1") }))}")
            })
            print(told(async.attempt(fn() { mysql.run("commit") })))
            store(12)
        })
        print("{joined()} {open()} {mysql.inTransaction()}")
        // A failure takes back nothing, as that of any other function, but in a transaction inside.
        mysql.transaction(fn() {
            let r1 = async.attempt(fn() { store(1)
                if zero == 0 { fail Short { id: 1, left: [] } } }) catch { Short -> async.Outcome.Done { value: true } }
            let r2 = async.attempt(fn() { mysql.transaction(fn() { store(2)
                if zero == 0 { fail Short { id: 1, left: [] } } })? }) catch { Short -> async.Outcome.Done { value: true } }
        })
        print("{joined()} {open()}")
        // After a `start transaction` too, when a `mysql.transaction` is in it.
        mysql.run("start transaction")
        mysql.transaction(fn() { store(1)
            print(told(async.attempt(fn() { store(2)
                1 / zero }))) })
        mysql.run("commit")
        print("{joined()} {open()}")
        // Statements that end the transaction. The attempt hears of it, and so does all around it.
        print(told(async.attempt(fn() { mysql.transaction(fn() { store(1)
            print(told(async.attempt(fn() { mysql.run("create table if not exists pep_none (id int)") })))
            print("never") }) })))
        mysql.run("drop table if exists pep_none")
        joined()
        print(told(async.attempt(fn() { mysql.transaction(fn() { store(1)
            print(told(async.attempt(fn() { print(told(async.attempt(fn() {
                mysql.run("kill connection_id()") catch { _ -> {} }
                store(2) }))) })))
            print("never") }) })))
        print("[{joined()}] {open()}")
        // Deadlocks, in one attempt and in one inside another.
        let sums = async.map([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12], fn(i) {
            mysql.transaction(fn() {
                shared.add("began", 1, 60)
                let way = if i % 2 == 0 { 1 } else { 2 }
                add(way, 1)
                match async.attempt(fn() {
                    time.sleep(0.004)
                    match async.attempt(fn() { add(3 - way, -1)
                        "ok".repeat(2) }) { Done { value } -> value, Mistake { message } -> message }
                }) { Done { value } -> value, Mistake { message } -> message }
            }, 60)
        }, 4)
        print("{sums.unique().join(",")} {all()} {shared.count("began") > 12}")
        // The last try is a mistake, of the transaction and not only of the attempt.
        print(told(async.attempt(fn() { mysql.transaction(fn() {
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
            print(told(async.attempt(fn() { lock(2) })))
            print("never")
        }, 1) })))
        time.sleep(0.05)
        print("{all()} {open()}")
        PEP, $checking);
    same("attempts in a transaction ({$checking})", [<<<'TEXT'
        2 true true
        49 Division by zero.
        53 Division by zero.
        done
        done
        60 Division by zero.
        63 Division by zero.
        33 MySQL: Unknown column 'nope' in 'field list'
        false 0
        70 Division by zero.
        -1
        75 Division by zero.
        1 BUSY
        2 BUSY
        5 BUSY
        79 `mysql.transaction` begins, commits and rolls back by itself. To roll back, let its function fail. Take this out: commit
        1 2 5 12 0 false
        1 0
        95 Division by zero.
        1 0
        100 OVER: This statement has ended the transaction and kept what it did so far, as MySQL does for some. Do it outside of `mysql.transaction`: create table if not exists pep_none (id int)
        105 OVER: MySQL: Query execution was interrupted
        [] 0
        okok 100 100 0 true
        138 OVER: MySQL: Deadlock found when trying to get lock; try restarting transaction
        100 100 0 0

        TEXT, $checking === 0 ? '' : '0', 0], [strtr($output, [
            '33 The rows of `mysql.each` are still on their way, and a transaction has only one connection. Ask for all of it in one statement, such as with a `join`, or take the rows with `mysql.query`.' => 'BUSY',
            'MySQL has ended the transaction around this `async.attempt`, or its connection is gone, so nothing after it could be a part of it' => 'OVER',
        ]), $checking === 0 ? $errors : strtok($errors, ' '), $status]);
    $pdo->exec('update pep_stock set amount = 0 where id = 3');
}
$pdo->exec('drop table pep_joined');
