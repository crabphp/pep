use "@sqlite/sqlite"

struct Product { id: int, name: string, price: float, live: bool, data: string, note: string? }
struct Pair { id: int, name: string }
struct Number { n: int }
struct Action { kind: int, id: int, delta: int }
struct Sum { n: int, total: int }
error Cancel

fn cancel(tx: sqlite.Database): int fails Cancel | sqlite.Errors {
    sqlite.exec(tx, "delete from product")?
    fail Cancel
}

fn failInside(tx: sqlite.Database): int fails sqlite.Errors {
    sqlite.exec(tx, "delete from product")?
    let empty: list<int> = []
    empty[0]
}

let args = program.args()
let mode = args[0]
let db = sqlite.open(args[1], if mode == "busy" { 75 } else { 2000 })?
let n = (args.get(2) ?? "0").toInt() ?? 0

if mode == "write" {
    sqlite.exec(db, "create table product(id integer primary key, name text unique, price real, live integer, data blob, note text)")?
    let data = [0, 1, 127, 128, 255].fromBytes()
    let result = sqlite.run(db, "insert into product(name,price,live,data,note) values(?,?,?,?,?)",
        ["O'Brien ?; --", -0.25, true, sqlite.bytes(data), none])?
    print(json.write(result))
    let first: Product = sqlite.one(db, "select * from product where id=?", [result.id])?
    if first.data != data || !first.live || first.note != none { program.exit(2) }
    sqlite.exec(db, "insert into product(name) values(?)", [first.name]) catch {
        sqlite.Duplicate -> print("duplicate")
    }?
    let absent: Product = sqlite.one(db, "select * from product where id=?", [-1]) catch {
        sqlite.NoRow -> first
    }?
    if absent != first { program.exit(3) }
    sqlite.exec(db, "create table child(parent references product(id))")?
    sqlite.exec(db, "insert into child values (2)") catch {
        sqlite.Problem { code } -> print("fk {code}")
    }?
    let tx = sqlite.begin(db)?
    sqlite.exec(tx, "delete from product")?
    sqlite.rollback(tx)?
    let answer = sqlite.transaction(db, cancel) catch { Cancel -> 42 }?
    print(answer)
    let attempted = async.attempt(fn() { sqlite.transaction(db, failInside)? })?
    match attempted {
        Mistake -> print("mistake")
        Done -> program.exit(4)
    }
    let after: Product = sqlite.one(db, "select * from product")?
    if after != first { program.exit(5) }
} else if mode == "read" {
    let rows: list<Product> = sqlite.query(db, "select note,data,live,price,name,id from product order by id")?
    if rows.len != 2 || rows[1].data != [255, 0].fromBytes() || rows[1].note != "" || rows[1].live { program.exit(6) }
    sqlite.each(db, "select id, name from product order by id", [], fn(p: Pair) { print(json.write(p)) })?
    let check: Number = sqlite.one(db, "select ? as n", [int.min])?
    print(check.n)
} else if mode == "stream" {
    // More than the 16 MiB result limit. Interrupt one visitor, then reuse db.
    let sql: mysql.Sql = "with recursive seq(n) as (values(1) union all select n+1 from seq where n<?) select n as id,? as name from seq"
    let count = sqlite.each(db, sql, [20000, "x".repeat(1024)], fn(item: Pair) {
        if item.name.len != 1024 { program.exit(9) }
    })?
    print(count)
    let stopped = sqlite.each(db, sql, [20, "stop"], fn(item: Pair) {
        if item.id == 7 { fail Cancel }
    }) catch { Cancel -> 7 }?
    print(stopped)
    let row: Number = sqlite.one(db, "select 1 as n")?
    print(row.n)
} else if mode == "random" {
    let actions: list<Action> = json.read(program.input())?
    sqlite.exec(db, "create table tally(id integer primary key, value integer)")?
    let tx = sqlite.begin(db)?
    for a in actions {
        if a.kind == 0 {
            sqlite.exec(tx, "insert or replace into tally values(?,?)", [a.id, a.delta])?
        } else if a.kind == 1 {
            sqlite.exec(tx, "update tally set value=value+? where id<=?", [a.delta, a.id])?
        } else if a.kind == 2 {
            sqlite.exec(tx, "delete from tally where id=?", [a.id])?
        } else {
            sqlite.exec(tx, "insert into tally values(?,?) on conflict(id) do update set value=value-excluded.value", [a.id, a.delta])?
        }
        let sum: Sum = sqlite.one(tx, "select count(*) as n, coalesce(sum(value),0) as total from tally where id>=?", [a.id])?
        print(json.write(sum))
    }
    sqlite.commit(tx)?
} else if mode == "kill" {
    let tx = sqlite.begin(db)?
    sqlite.exec(tx, "insert into ledger values(?,?)", [n, "committed"])?
    sqlite.commit(tx)?
    program.warn("ack {n}")
    let partial = sqlite.begin(db)?
    sqlite.exec(partial, "insert into ledger values(?,?)", [-n, "partial"])?
    program.warn("inside")
    // Many dirty pages spill into WAL before COMMIT. This transaction never commits.
    for i in 0..2000 {
        if i == 1400 { program.warn("spill") }
        sqlite.exec(partial, "insert into spill values(?,zeroblob(4096))", [i])?
    }
    time.sleep(2)
} else if mode == "writer" {
    for i in 0..100 {
        let id = n + i
        sqlite.exec(db, "insert into ledger values(?,?)", [id, "pep"])?
    }
} else if mode == "busy" || mode == "fault" {
    sqlite.exec(db, "insert into ledger values(?,?)", [n, "test"]) catch {
        sqlite.Problem { code } -> print("error {code}")
    }?
} else if mode == "speed" {
    sqlite.exec(db, "create table item(id integer primary key,name text)")?
    let start = time.microseconds()
    let tx = sqlite.begin(db)?
    for i in 1..10001 {
        sqlite.exec(tx, "insert into item values(?,?)", [i, "lime"])?
    }
    sqlite.commit(tx)?
    let batch = time.microseconds()
    for i in 10001..10201 {
        sqlite.exec(db, "insert into item values(?,?)", [i, "lime"])?
    }
    let alone = time.microseconds()
    let mut sum = 0
    for i in 0..100000 {
        if i == 1000 || i == 99000 {
            program.warn("sample {json.write(sqlite.memory(db)?)}")
            let line = program.line()
            if line == none { program.exit(7) }
        }
        let item: Pair = sqlite.one(db, "select id,name from item where id=?", [i % 10000 + 1])?
        sum += item.id
    }
    let finish = time.microseconds()
    program.warn("sample {json.write(sqlite.memory(db)?)}")
    if program.line() == none { program.exit(8) }
    print("{batch - start} {alone - batch} {finish - alone} {sum}")
}
sqlite.close(db)?
