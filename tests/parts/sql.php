<?php

declare(strict_types=1);

// `mysql.Sql`: what is one, and that no text from outside becomes a part of a statement but by `mysql.raw`. What the
// compiler says word for word is in tests/messages.txt, and what a server makes of them in tests/mysql.php.

use Pep\Compiler;
use Pep\Problem;

require __DIR__ . '/../support.php';

$outside = 'program.args().join("")';
$more = "let given = {$outside}\n";
foreach ([
    'a variable' => ['let sql: mysql.Sql = "select ?"' . "\nprint(sql)", "select ?\n"],
    'raw and long texts' => ["let a: mysql.Sql = 'select \"{x}\"'\nlet b: mysql.Sql = \"\"\"\n    select 1\n    from b\n    \"\"\"\nprint(\"{a} {b}\")", "select \"{x}\" select 1\nfrom b\n"],
    'constants' => ["const all = \"id, title\"\nconst from: mysql.Sql = \"from links\"\nconst most = 5\nlet a: mysql.Sql = \"select {all} {from} limit {most}\"\nlet b: mysql.Sql = from\nlet c: string = from\nprint(\"{a} {b} {c}\")", "select id, title from links limit 5 from links from links\n"],
    'parts with +' => ["let mut where: mysql.Sql = \"a = ?\"\nwhere += \" and b = ?\"\nlet all = \"select * from t where \" + where + \" limit \" + \"?\"\nlet more = where + \"!\"\nprint(all)\nprint(more)", "select * from t where a = ? and b = ? limit ?\na = ? and b = ?!\n"],
    'parts in braces' => ["let where: mysql.Sql = \"a = ?\"\nlet order: mysql.Sql = \"id\"\nlet all: mysql.Sql = \"where {where} order by {order}{if where == order { \" desc\" } else { \"\" }}\"\nprint(all)", "where a = ? order by id\n"],
    'a choice' => ["fn order(sort: string, more: mysql.Sql?): mysql.Sql { match sort { \"new\" -> \"id desc\", \"more\" -> more ?? \"id\", _ -> if sort == \"\" { return \"none\" } else { \"title\" } } }\nprint(order(\"new\", none) + order(\"more\", none) + order(\"more\", \"x\") + order(\"\", none) + order(\"a\", none))", "id descidxnonetitle\n"],
    'a list' => ["let mut all: list<mysql.Sql> = [\"a = ?\"]\nall.push(\"b = ?\")\nall += [\"c\"]\nlet where = all.join(\" and \")\nlet marks: mysql.Sql = [1, 2].map(fn(x) { \"?\" }).join(\", \")\nlet both = [where, \"x\"]\nprint(\"{where} {marks} {both.len} {all.contains(\"c\")} {all[0]}\")", "a = ? and b = ? and c ?, ? 2 true a = ?\n"],
    'a map' => ["let orders: map<string, mysql.Sql> = [\"new\": \"id desc\"]\nprint((orders[\"new\"] ?? \"id\") + (orders[\"old\"] ?? \" id\"))", "id desc id\n"],
    'fields, defaults and functions' => ["struct F { where: mysql.Sql = \"1 = 1\", order: mysql.Sql? = none }\nenum E { A { sql: mysql.Sql }, B }\nfn f(x: mysql.Sql = \"d\" + \"e\", o: mysql.Sql? = \"o\"): mysql.Sql { x + (o ?? \"\") }\nlet g: fn(mysql.Sql): mysql.Sql = fn(x) { x + f() }\nlet e = E.A { sql: \"in e\" }\nlet t: mysql.Sql = match e { A { sql } -> sql, B -> \"b\" }\nprint(F { }.where + g(\"g\") + f(\"x\", none) + t + (F { order: \"q\" }.order ?? \"\"))\nprint(F { } == F { where: \"1 = 1\" })", "1 = 1gdeoxin eq\ntrue\n"],
    'functions for any type' => ["struct Box<T> { one: T, all: list<T> = [] }\nfn same<T>(x: T): T { x }\nfn first<T>(all: list<T>, other: T): T { all.first() ?? other }\nlet a: mysql.Sql = same(\"a\")\nlet b: Box<mysql.Sql> = Box { one: \"b\", all: [a] }\nprint(\"{a}{same(b).one}{first(b.all, \"c\")}\" + \"{first([], a)}\")", "abaa\n"],
    'compared' => ["let a: mysql.Sql = \"a\"\nlet o: mysql.Sql? = a\nprint(a == \"a\")\nprint(\"b\" != a)\nprint(o == a)\nprint(match a { \"b\" -> 1, \"a\" -> 2, _ -> 3 })\nassert a == \"a\"", "true\ntrue\ntrue\n2\n"],
    'its text' => ["let a: mysql.Sql = \"sélect\"\nlet t = \"{a}\"\nprint(t.len + \"{a}\".charLen)\nprint(\"{a}\".contains(\"sé\"))\nlet s: string = \"ran {a}\"\nprint(s)", "13\ntrue\nran sélect\n"],
    'mysql.raw' => ["{$more}let mut a = mysql.raw(\"x\" + given)\nlet old = a\na += \" y\"\nlet all: list<mysql.Sql> = [\"x\"].map(fn(x) { mysql.raw(x) })\nprint(\"{a} {old} {all.join(\"\")} {mysql.raw(\"lit\")}\")", "x y x x lit\n"],
    'remembered' => ["fn f(where: mysql.Sql): fn(mysql.Sql): mysql.Sql { fn(x) { where + x } }\nprint(f(\"a\" + \"b\")(\"c\"))", "abc\n"],
] as $name => [$source, $expected]) {
    modes($name, $source, $expected);
}

// Every way that somebody else's text could try to get into a statement.
$row = "struct Row { id: int }\n";
foreach ([
    'in braces' => 'let r: list<int> = mysql.query("select 1 where 1 = {given}")',
    'with +' => 'let r: list<int> = mysql.query("select 1 where 1 = " + given)',
    'all of it' => 'let r: list<int> = mysql.query(given)',
    'by a function that takes a string' => "fn rows(sql: string, values: list<mysql.Value> = []): list<Row> { mysql.query(sql, values) }\nprint(rows(\"select 1 as id where 1 = {given}\").len)",
    'by a function that takes a statement' => "fn rows(sql: mysql.Sql): list<Row> { mysql.query(sql) }\nprint(rows(\"select 1 as id where 1 = {given}\").len)",
    'by a function that gives one' => "fn sql(x: string): mysql.Sql { \"a\" + x }",
    'with a return' => "fn sql(x: string): mysql.Sql { if x == \"\" { return x }\n \"a\" }",
    'by a field' => "struct F { where: mysql.Sql }\nlet f = F { where: given }",
    'by a changed field' => "struct F { where: mysql.Sql }\nlet mut f = F { where: \"a\" }\nf.where = given",
    'by a field that is a string' => "struct F { where: string }\nlet f = F { where: given }\nmysql.run(\"delete from a where {f.where}\")",
    'by an enum' => "enum E { A { sql: mysql.Sql } }\nlet e = E.A { sql: given }",
    'by a list' => "let mut all: list<mysql.Sql> = [\"a\"]\nall.push(given)",
    'by an item' => "let mut all: list<mysql.Sql> = [\"a\"]\nall[0] = given",
    'by a list that is written' => "let all: list<mysql.Sql> = [\"a\", given]",
    'by a list of strings' => "let all: list<mysql.Sql> = given.split(\",\")",
    'by a join' => "let sql: mysql.Sql = given.split(\",\").join(\" and \")",
    'by what a join puts between' => "let all: list<mysql.Sql> = [\"a\", \"b\"]\nlet sql = all.join(given)",
    'by a map' => "let m: map<string, mysql.Sql> = [\"a\": given]",
    'by a default' => "fn f(sql: mysql.Sql = program.args().join(\"\")) { print(sql) }",
    'by a function for any type' => "fn same<T>(x: T): T { x }\nlet sql: mysql.Sql = same(given)",
    'by a function for any type, with +' => "fn same<T>(x: T): T { x }\nlet sql: mysql.Sql = same(\"a\" + given)",
    'by a struct for any type' => "struct Box<T> { one: T }\nlet b: Box<mysql.Sql> = Box { one: given }",
    'by a function without a name' => "let f = fn(x: string): mysql.Sql { x }",
    'by a function without a name that says nothing' => "let f: fn(string): mysql.Sql = fn(x) { \"a {x}\" }",
    'by a map of a list' => "let all: list<mysql.Sql> = given.split(\",\").map(fn(x) { x })",
    'by another type of function' => "fn itself(x: string): string { x }\nlet f: fn(string): mysql.Sql = itself",
    'by ??' => "let o: string? = given\nlet sql: mysql.Sql = o ?? \"a\"",
    'by the other side of ??' => "let o: mysql.Sql? = none\nlet sql = o ?? given",
    'by an if' => "let sql: mysql.Sql = if given == \"\" { \"a\" } else { given }",
    'by a match' => "let sql: mysql.Sql = match given { \"a\" -> \"id\", _ -> given }",
    'by a pattern' => "let sql: mysql.Sql = match given { \"a\" -> \"id\", _ -> \"{given} desc\" }",
    'by a catch' => "let sql: mysql.Sql = file.read(\"a\") catch { _ -> \"a\" }",
    'by +=' => "let mut sql: mysql.Sql = \"a\"\nsql += given",
    'by += with braces' => "let mut sql: mysql.Sql = \"a\"\nsql += \" {given}\"",
    'by a type with a name' => "type Statement = mysql.Sql\nlet sql: Statement = given",
    'by JSON' => "let sql: mysql.Sql = json.read(given)?",
    'by JSON in a struct' => "struct F { all: list<mysql.Sql> }\nlet f: F = json.read(given)?",
    'by JSON for any type' => "fn read<T>(x: string): T fails json.Invalid { json.read(x)? }\nlet sql: mysql.Sql = read(given)?",
    'by JSON in parts' => "struct F { sql: mysql.Sql = \"a\" }\nlet f: json.Read<F> = json.readAll(given)?",
    'by a field that JSON may leave out' => "struct F { sql: json.Field<mysql.Sql> }\nlet f: F = json.read(given)?",
    'by a row' => "struct F { sql: mysql.Sql }\nlet f: F = mysql.one(\"select sql from a\")?",
    'by one column' => "let sql: mysql.Sql = mysql.one(\"select sql from a\")?",
    'by a column that may be null' => "let all: list<mysql.Sql?> = mysql.query(\"select sql from a\")",
    'by the text of one' => "let a: mysql.Sql = \"a\"\nlet text = \"{a}{given}\"\nmysql.run(\"delete from {text}\")",
    'by its text again' => "let a: mysql.Sql = \"a\"\nlet sql: mysql.Sql = \"{a}\".replace(\"a\", given)",
    'as a number' => "mysql.run(\"delete from a limit {given.len}\")",
    'as an enum' => "enum E { A, B }\nlet e = E.A\nmysql.run(\"delete from {e}\")",
    'by the library itself' => "let sql: mysql.Sql = @value(given)",
] as $name => $source) {
    $problems = (new Compiler($row . $more . $source, 'test.pep'))->check();
    same("refuse a text from outside: {$name}", 1, count($problems));
}

// Whether a `mysql.run` can fail is seen in the first word, and only when all of that is there.
$fails = static fn(string $sql): bool => array_any(
    (new Compiler("let x: mysql.Sql = \"a\"\nmysql.run({$sql})", 'test.pep'))->check(),
    static fn(Problem $problem): bool => str_contains($problem->getMessage(), 'can fail with `mysql.Duplicate`'),
);
foreach (['"delete from {x}"' => false, '"/* {x} */ delete from a"' => true, '"{x} delete from a"' => true, '"delete{x}"' => true, '"insert into {x}"' => true, 'x' => true, '"delete from " + x' => true] as $sql => $expected) {
    same("may fail: {$sql}", $expected, $fails($sql));
}
