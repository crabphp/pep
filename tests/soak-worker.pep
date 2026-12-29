// The worker beside the server of tests/soak.php: it takes jobs out of a table until it is told to stop, with a share of them going wrong.
// Started with its name, the address of the database, a directory for files, and the address of the second server.
//
// A job of the kind "whole" is taken, done and deleted in one transaction, so it is done once. One of the kind "leased" is
// marked first, and done outside of a transaction: when its worker dies, another one takes it once `due` is over, so it is done at least once.
struct Job { id: int, kind: string, source: int, target: int, amount: int, note: string }

error Unwanted { problem: string }

const lease = 5

// What comes back from a piece has some KB, so that one that is not freed is seen soon.
fn note(id: int): string { "note {id} ".repeat(300) }

fn name(): string { program.args()[0] }

// 0 to 99, so that what goes wrong the first time goes well at some later one.
fn luck(): int { crypto.random(0, 99) }

fn change(sql: mysql.Sql, values: list<mysql.Value>): int {
    let done = mysql.run(sql, values) catch { mysql.Duplicate -> return 0 }
    done.changed
}

fn finish(id: int) {
    change("delete from pep_soak_jobs where id = ?", [id])
    change("insert into pep_soak_done values (?, 1) on duplicate key update times = times + 1", [id])
}

fn find(): Job? {
    mysql.one("select id, kind, source, target, amount, note from pep_soak_jobs where due <= unix_timestamp() order by due, id limit 1 for update skip locked") catch { mysql.NoRow -> none }
}

// A whole job is over after this, and a leased one still has to be done.
fn take(): Job? fails Unwanted {
    mysql.transaction(fn(): Job? {
        let job = find() ?? return none
        if job.note != note(job.id) { program.warn("job {job.id} has another note") }
        if job.kind == "leased" {
            change("update pep_soak_jobs set due = unix_timestamp() + ?, worker = ? where id = ?", [lease, name(), job.id])
            return job
        }
        finish(job.id)
        change("update pep_soak_shared set amount = amount - ? where id = ?", [job.amount, job.source])
        let luck = luck()
        if luck < 10 { time.sleep(0.005) }
        // In the middle and at the end: nothing of it may stay.
        if luck < 15 { fail Unwanted { problem: "half " + job.note } }
        change("update pep_soak_shared set amount = amount + ? where id = ?", [job.amount, job.target])
        if luck < 20 { fail Unwanted { problem: "whole " + job.note } }
        if luck < 30 { print("never {[luck][luck + 1]}") }
        job
    }, 60, mysql.Level.ReadCommitted)?
}

// With a file and a lock that are open when something goes wrong.
fn work(job: Job, lane: int) fails Unwanted, file.Problem {
    let path = "{program.args()[2]}/{name()}-{lane}"
    file.write(path, "one\ntwo\n")?
    file.lock(path)?
    let reader = file.open(path)?
    let first = file.line(reader) ?? ""
    let luck = luck()
    time.sleep(luck.toFloat() / 20_000)
    if luck < 4 { print("never {luck / (luck - luck)}") }
    if luck < 8 { print("never {[first][luck]}") }
    if luck < 12 { print("never {"x".repeat(300_000_000)}") }
    if luck < 16 { print("never {async.map(0..5, fn(i) { 10 / (i - 3) }).len}") }
    if luck < 20 { change("update pep_soak_nowhere set a = ?", [luck]) }
    // The second server may be down, which is no reason to do it again.
    if luck < 40 { http.get("http://{program.args()[3]}/slow") catch { http.Failed -> {} } }
    file.close(reader)
    file.unlock(path)
    if luck > 90 { fail Unwanted { problem: "leased " + job.note } }
}

// Gives what was done, or nothing when there was no job.
fn next(lane: int): string? fails Unwanted, file.Problem {
    let job = take()? ?? return none
    if job.kind == "whole" { return job.note }
    let isDone = match async.attempt(fn() { work(job, lane)? }) catch { _ -> async.Outcome.Done { value: false } } {
        Done { value } -> value
        Mistake -> false
    }
    if isDone { mysql.transaction(fn() { finish(job.id) }) } else {
        change("update pep_soak_jobs set due = unix_timestamp(), worker = '' where id = ? and worker = ?", [job.id, name()])
    }
    "{isDone} " + job.note
}

// Nearly all of the 256 MB that a piece can have for its `let mut` variables, of which this uses only half, as each text has a block of 64 KB. So
// it is a mistake when an earlier piece at this place has left some MB behind.
fn full(): string {
    let outcome = async.attempt(fn() {
        let some = "x".repeat(32768)
        let mut all: list<string> = []
        for i in 0..3950 { all.push(some + "{i}") }
        all.len
    })
    match outcome {
        Done -> "full"
        Mistake { message } -> message
    }
}

// Whether a piece has all of its memory, and how many connections to the database this worker can still use at once, which are 10. The soak asks by making a file.
fn probe() fails file.Problem {
    let asked = "{program.args()[2]}/probe-{name()}"
    if !file.exists(asked) { return }
    let isFull = file.read(asked)? == "full"
    let ids = async.map(0..10, fn(_): int { mysql.one("select connection_id() + sleep(0.3)") catch { mysql.NoRow -> 0 } })
    let mut different: map<string, bool> = []
    for id in ids { different["{id}"] = true }
    file.replace(asked + ".answer", "{different.len} {if isFull { full() } else { "full" }}")?
    file.delete(asked)?
}

// Not in an `async.attempt`, whose memory all goes at its end. What is not freed here stays for as long as this runs.
fn overview(): int {
    let waiting = mysql.transaction(fn() {
        let some: list<string> = mysql.query("select note from pep_soak_jobs order by id limit 3")
        note(1) + some.join("")
    })
    let notes = async.map(0..3, fn(i) { note(i) + waiting.slice(0, 1000) })
    notes.map(fn(note) { note.len }).sum()
}

fn lane(lane: int): bool fails file.Problem {
    while !program.stopping() {
        // Only this one, as it keeps its connection, and lends it while it waits for pieces.
        if lane == 0 {
            probe()?
            overview()
        }
        let isOne = match async.attempt(fn() { next(lane)? }) catch { _ -> async.Outcome.Done { value: "failed" } } {
            Done { value } -> value != none
            Mistake { message, line } -> {
                // Only what was wanted.
                if !message.startsWith("There is no place ") { program.warn("{line}: {message}") }
                true
            }
        }
        if !isOne { time.sleep(0.2) }
    }
    true
}

mysql.use(program.args()[1])
async.map(0..3, fn(i) { lane(i)? })?
print("{name()} says bye")
