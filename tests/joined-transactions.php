<?php

declare(strict_types=1);

// A part of mysql.php: `mysql.transaction` inside another one, and after a `start transaction`.

// Random ones inside each other, which fail, and whose failure is handled or not. PHP says what is there then.
$programs = [];
for ($round = 0; $round < 25; $round++) {
    $number = 0;
    // Gives the lines, and what they do to a list: the new list, or null with the list when the failure goes on.
    $make = static function (int $depth) use (&$make, &$number): array {
        $lines = ['store(' . ($first = ++$number) . ')?'];
        $steps = [static fn(array $all): array => [[...$all, $first], false]];
        for ($i = mt_rand(1, 4); $i > 0; $i--) {
            $n = ++$number;
            $kind = $depth === 0 ? mt_rand(0, 2) : mt_rand(0, 6);
            if ($kind <= 1) {
                $lines[] = "store({$n})?";
                $steps[] = static fn(array $all): array => [[...$all, $n], false];
            } elseif ($kind === 2 && $i === 1 && mt_rand(0, 1)) {
                $lines[] = "if on { fail Bad { n: {$n} } }";
                $steps[] = static fn(array $all): array => [$all, true];
            } elseif ($kind > 2) {
                [$inner, $do] = $make($depth - 1);
                $isHandled = mt_rand(0, 2) > 0;
                $lines[] = "mysql.transaction(fn() {\n{$inner}\ntrue\n})" . ($isHandled ? ' catch { _ -> {} }' : '?');
                $steps[] = static function (array $all) use ($do, $isHandled): array {
                    [$after, $isWrong] = $do($all);

                    // What it did itself is gone, and all before it is there.
                    return $isWrong ? [$all, !$isHandled] : [$after, false];
                };
            } else {
                $lines[] = 'if !mysql.inTransaction() { print("no") }';
                $steps[] = static fn(array $all): array => [$all, false];
            }
        }

        return [implode("\n", $lines), static function (array $all) use ($steps): array {
            foreach ($steps as $step) {
                [$all, $isWrong] = $step($all);
                if ($isWrong) {
                    return [$all, true];
                }
            }

            return [$all, false];
        }];
    };
    [$lines, $do] = $make(3);
    $programs[] = [$lines, ...$do([])];
}
$source = $functions . <<<'PEP'
    error Bad { n: int }
    fn store(n: int) fails mysql.Duplicate { mysql.run("insert into pep_joined values (?)", n)? }
    fn stored(): string {
        let text = many("select id from pep_joined order by id").map(fn(n) { "{n}" }).join(" ")
        mysql.run("delete from pep_joined")
        text
    }

    PEP;
$wanted = '';
foreach ($programs as $index => [$lines, $all, $isWrong]) {
    $source .= "fn case{$index}(on: bool) fails Bad, mysql.Duplicate {\nmysql.transaction(fn() {\n{$lines}\nstore(1000)?\n})?\n}\ncase{$index}(true) catch { _ -> {} }\nprint(stored())\n"
        . "fn hand{$index}(on: bool) fails Bad, mysql.Duplicate {\n{$lines}\n}\nmysql.run(\"start transaction\")\nhand{$index}(true) catch { _ -> {} }\nprint(mysql.inTransaction())\nmysql.run(\"commit\")\nprint(\"{mysql.inTransaction()} {stored()}\")\n";
    // Without one around them, what was done before the failure stays.
    $wanted .= ($isWrong ? '' : implode(' ', [...$all, 1000])) . "\ntrue\nfalse " . implode(' ', $all) . "\n";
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
        var rows: list<int> = []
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
        49 Division by zero. 100 100 0
        52 Division by zero. 100 100 0
        54 `mysql.transaction` begins, commits and rolls back by itself. To roll back, let its function fail. Take this out: commit
        56 This statement has ended the transaction and kept what it did so far, as MySQL does for some. Do it outside of `mysql.transaction`: create table if not exists pep_none (id int)
        twice
        -3 -2 -1

        TEXT, 0], [$output, $status]);
    $pdo->exec('update pep_stock set amount = 0 where id = 3');
}
$pdo->exec('drop table pep_joined');
