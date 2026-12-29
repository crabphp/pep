// Pep SQLite ABI 1
pub struct Database { key: int }
pub struct Done { changed: int, id: int }
pub error Problem { code: int, problem: string }
pub error Duplicate { problem: string }
pub error NoRow
pub type Errors = Problem | Duplicate

pub fn open(path: string, timeout: int = 100): Database fails Problem {
    let answer = sqliteRequest(0, 0, timeout, path, "", [])
    if answer.code != 0 { fail Problem { code: answer.code, problem: answer.problem } }
    Database { key: answer.id }
}

pub fn close(db: Database) fails Problem {
    let answer = sqliteRequest(1, db.key, 0, "", "", [])
    if answer.code != 0 { fail Problem { code: answer.code, problem: answer.problem } }
}

pub fn bytes(data: string): mysql.Value { mysql.Value.Texts { values: [data] } }

fn request(db: Database, op: int, sql: mysql.Sql, values: list<mysql.Value>): SqliteReply fails Errors {
    let answer = sqliteRequest(op, db.key, 0, "", sql, values)
    if answer.code == 1555 || answer.code == 2067 || answer.code == 2579 {
        fail Duplicate { problem: answer.problem }
    }
    if answer.code != 0 { fail Problem { code: answer.code, problem: answer.problem } }
    answer
}

pub fn exec(db: Database, sql: mysql.Sql, values: list<mysql.Value> = []) fails Errors {
    request(db, 2, sql, values)?
}

pub fn run(db: Database, sql: mysql.Sql, values: list<mysql.Value> = []): Done fails Errors {
    let answer = request(db, 3, sql, values)?
    Done { changed: answer.changed, id: answer.id }
}

fn decode<T>(names: list<string?>, row: list<string?>): T fails Problem {
    let read: json.Read<T> = sqliteDecode(names, row)
    if let first = read.problems.get(0) { fail Problem { code: 20, problem: "{first.field} {first.problem}" } }
    read.value
}

pub fn one<T>(db: Database, sql: mysql.Sql, values: list<mysql.Value> = []): T fails Errors, NoRow {
    let rows = request(db, 5, sql, values)?.rows
    if rows.len < 2 { fail NoRow }
    decode(rows[0], rows[1])?
}

pub fn query<T>(db: Database, sql: mysql.Sql, values: list<mysql.Value> = []): list<T> fails Errors {
    let rows = request(db, 4, sql, values)?.rows
    let mut result: list<T> = []
    for i in 1..rows.len {
        let value: T = decode(rows[0], rows[i])?
        result.push(value)
    }
    result
}

// One statement and one row at a time. The cursor holds the connection
// until this returns. Finish it even if the visitor fails or makes a mistake.
pub fn each<T, E>(db: Database, sql: mysql.Sql, values: list<mysql.Value>, visit: fn(T) fails E): int fails E | Errors {
    let cursor = Database { key: request(db, 10, sql, values)?.id }
    let mut finished = false
    defer {
        if !finished { sqliteRequest(12, cursor.key, 0, "", "", []) }
    }
    let outcome = async.attempt(fn() {
        let mut count = 0
        while true {
            let rows = request(cursor, 11, "", [])?.rows
            if rows.len == 0 { break }
            let value: T = decode(rows[0], rows[1])?
            visit(value)?
            count += 1
        }
        count
    })?
    request(cursor, 12, "", [])?
    finished = true
    match outcome {
        Done { value } -> value
        Mistake -> async.passOn(outcome)
    }
}

pub fn begin(db: Database): Database fails Problem {
    let answer = sqliteRequest(6, db.key, 0, "", "", [])
    if answer.code != 0 { fail Problem { code: answer.code, problem: answer.problem } }
    Database { key: answer.id }
}

pub fn commit(tx: Database) fails Problem {
    let answer = sqliteRequest(7, tx.key, 0, "", "", [])
    if answer.code != 0 { fail Problem { code: answer.code, problem: answer.problem } }
}

pub fn rollback(tx: Database) fails Problem {
    let answer = sqliteRequest(8, tx.key, 0, "", "", [])
    if answer.code != 0 { fail Problem { code: answer.code, problem: answer.problem } }
}

pub fn transaction<T, E>(db: Database, work: fn(Database): T fails E): T fails E | Problem {
    let tx = begin(db)?
    let mut finished = false
    defer {
        if !finished { rollback(tx) catch { Problem -> {} } }
    }
    // A mistake skips defer, so catch it in a piece and roll back before
    // passing it on to the request. Ordinary failures leave via defer.
    let outcome = async.attempt(fn() { work(tx)? })?
    match outcome {
        Done { value } -> {
            commit(tx)?
            finished = true
            value
        }
        Mistake -> {
            rollback(tx)?
            finished = true
            async.passOn(outcome)
        }
    }
}

pub struct Memory { used: int, peak: int }
pub fn memory(db: Database): Memory fails Problem {
    let answer = sqliteRequest(9, db.key, 0, "", "", [])
    if answer.code != 0 { fail Problem { code: answer.code, problem: answer.problem } }
    Memory { used: answer.changed, peak: answer.id }
}
