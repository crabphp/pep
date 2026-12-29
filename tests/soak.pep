// What tests/soak.php asks for hours: a bit of everything that a real application does.
// Started with its address, that of the database, a directory for files, and the address of the second server that
// it calls. With one more it says what it begins.
const version = "one"

enum Size { Small = "small", Middle = "middle", Large = "large" }

struct Item { name: string, price: int, count: int = 1, size: Size = Size.Middle, tags: list<string> = [] }
struct Order { customer: string, note: string?, items: list<Item>, extra: map<string, int> = [] }
struct Line { name: string, total: int, note: string? }
struct Bill { customer: string, note: string?, total: int, lines: list<Line>, byTag: map<string, int>, tagNames: list<string>, bySize: map<string, list<string>>, most: string?, extra: map<string, int> }
struct Wrong { problem: string }

struct Row { id: int, title: string, note: string?, size: Size, tags: list<string>, amount: int }
struct NewRow { id: int, title: string, note: string?, size: Size, tags: list<string> = [], amount: int }
struct Move { from: int, to: int, amount: int, how: string }
struct Moved { from: int, to: int }

struct Numbers { values: list<float>, by: float = 1, places: int = 2 }
struct Worked { sum: float, least: float?, most: float?, sorted: list<float>, shares: list<string>, whole: int }
struct Sent { name: string, file: string, type: string, length: int, hash: string }
struct Form { fields: map<string, string>, files: list<Sent>, same: bool }

error Refused { status: int, problem: string }

fn total(item: Item): int fails Refused {
    if item.count < 1 { fail Refused { status: 422, problem: "{item.name} has the count {item.count}" } }
    item.price * item.count
}

fn bill(order: Order): Bill fails Refused {
    let mut sum = 0
    let mut most: Line? = none
    let mut lines: list<Line> = []
    let mut byTag: map<string, int> = []
    let mut bySize: map<string, list<string>> = []
    for i, item in order.items {
        let all = total(item)?
        let line = Line { name: item.name.trim(), total: all, note: if item.count > 1 { "{item.count} of {item.price}" } else { none } }
        sum += all
        for tag in item.tags { (byTag[tag.lower()] ?? 0) += all }
        (bySize["{item.size}"] ?? []).push("{i}:{item.name}")
        if let before = most { if all > before.total { most = line } } else { most = line }
        lines.push(line)
    }
    Bill {
        customer: order.customer.upper(), note: order.note, total: sum, lines: lines, byTag: byTag, tagNames: byTag.keys().sorted(),
        bySize: bySize, most: if let line = most { line.name } else { none }, extra: order.extra,
    }
}

fn readOrder(request: http.Request): Bill fails Refused {
    let order: Order = json.read(request.body) catch {
        json.Invalid { field, problem } -> fail Refused { status: 422, problem: "{field} {problem}" }
    }
    bill(order)?
}

fn addRow(request: http.Request): http.Response fails Refused, mysql.Duplicate {
    let new: NewRow = json.read(request.body) catch { json.Invalid { field, problem } -> fail Refused { status: 422, problem: "{field} {problem}" } }
    let done = mysql.run("insert into pep_soak_rows (id, title, note, size, tags, amount) values (?, ?, ?, ?, ?, ?)", new.id, new.title, new.note, new.size, new.tags, new.amount)?
    http.Response { status: 201, body: "{done.changed}" }
}

fn row(id: int): Row fails Refused {
    mysql.one("select * from pep_soak_rows where id = ?", id) catch { mysql.NoRow -> fail Refused { status: 404, problem: "no row {id}" } }
}

fn amount(id: int): int fails Refused {
    mysql.one("select amount from pep_soak_accounts where id = ? for update", id) catch { mysql.NoRow -> fail Refused { status: 404, problem: "no account {id}" } }
}

// Moves an amount between two accounts, or stops in the middle in every way there is.
fn move(request: http.Request): http.Response fails Refused, mysql.Duplicate {
    let move: Move = json.read(request.body) catch { json.Invalid { problem } -> fail Refused { status: 422, problem: problem } }
    mysql.run("start transaction")
    // Always in the same order, or two of them could wait for each other.
    let first = amount(if move.from < move.to { move.from } else { move.to })?
    let second = amount(if move.from < move.to { move.to } else { move.from })?
    let has = if move.from < move.to { first } else { second }
    mysql.run("update pep_soak_accounts set amount = amount - ? where id = ?", move.amount, move.from)?
    if has < move.amount { fail Refused { status: 409, problem: "only {has}" } }
    if move.how == "mistake" { return http.text([move.how][move.amount + 1]) }
    if move.how == "leave" { return http.text("left") }
    mysql.run("update pep_soak_accounts set amount = amount + ? where id = ?", move.amount, move.to)?
    let from = amount(move.from)?
    let to = amount(move.to)?
    if move.how == "rollback" {
        mysql.run("rollback")
        return http.text("rolled back")
    }
    mysql.run("commit")
    http.json(json.write(Moved { from: from, to: to }))
}

fn inFile(name: string, text: string): string fails file.Problem {
    let path = "{program.args()[2]}/{name}"
    file.write(path, text)?
    file.append(path, "\n{text.len}")?
    let all = file.read(path)?
    let isThere = file.list(program.args()[2])?.join("/").contains(name)
    file.delete(path)?
    "{isThere} {file.exists(path)} {all}"
}

// A map that grows and shrinks, and lists in it that move.
fn churn(rounds: int): string {
    let mut kept: map<string, list<string>> = []
    let mut sum = 0
    for i in 0..rounds {
        (kept["k{i % 37}"] ?? []).push("value {i}")
        if i % 5 == 0 { if let gone = kept.remove("k{i % 23}") { sum += gone.len } }
        if i % 11 == 0 { kept["k{i % 7}"] = kept["k{i % 13}"] ?? ["new"] }
        if i % 3 == 0 { if let last = (kept["k{i % 19}"] ?? continue).pop() { sum += last.len } }
    }
    for name, values in kept { sum += name.len * values.len }
    "{kept.len} {sum}"
}

fn work(numbers: Numbers): Worked {
    let mut shares: list<string> = []
    for value in numbers.values { shares.push((value / numbers.by).format(numbers.places)) }
    Worked {
        sum: numbers.values.sum(), least: numbers.values.min(), most: numbers.values.max(), sorted: numbers.values.sorted(),
        shares: shares, whole: numbers.values.sum().round().toInt(),
    }
}

// The body, wherever it is: a large one is in a file.
fn whole(request: http.Request): string fails file.Problem { if request.file == "" { request.body } else { file.read(request.file)? } }

// A form with files. They go to the disk and back, whatever bytes they have.
fn form(request: http.Request): Form fails file.Problem {
    let mut files: list<Sent> = []
    let uploads = http.uploads(request)
    let mut back: list<string> = []
    let mut bodies: list<string> = []
    for upload in uploads {
        let path = "{program.args()[2]}/{crypto.token()}"
        let sent = if upload.path == "" { upload.body } else { file.read(upload.path)? }
        bodies.push(sent)
        http.saveUpload(upload, path)?
        back.push(file.read(path)?)
        file.delete(path)?
        files.push(Sent { name: upload.name, file: upload.file, type: upload.type, length: sent.len, hash: crypto.sha256(sent) })
    }
    Form { fields: http.fields(request), files: files, same: back == bodies }
}

fn blob(id: int, body: string): http.Response fails mysql.Duplicate {
    mysql.run("insert into pep_soak_blobs values (?, ?)", id, body)?
    let kept: string = mysql.one("select data from pep_soak_blobs where id = ?", id) catch { mysql.NoRow -> "nothing" }
    mysql.run("delete from pep_soak_blobs where id = ?", id)
    http.Response { type: "application/octet-stream", body: kept }
}

// Work at once

struct Together { twice: int, text: string, picky: string, below: int }

fn twice(n: int): int { mysql.one("select 2 * ?", n) catch { mysql.NoRow -> -1 } }

fn picky(n: int): string fails Refused {
    let asked = twice(n)
    if n % 3 == 0 { fail Refused { status: 422, problem: "picky about {n}" } }
    "fine with {asked}"
}

// Pieces that ask the database, sleep, fail, and have pieces of their own, and one that nobody waits for.
fn together(n: int, how: string): Together fails Refused {
    let asked = async.start(fn() { twice(n) })
    let text = async.start(fn() {
        time.sleep(0.002)
        "text {n}".repeat(n % 50)
    })
    let failing = async.start(fn() { picky(n)? })
    let below = async.start(fn() { async.map(0..n % 5, fn(i) { twice(i) }).sum() })
    async.start(fn() {
        time.sleep(0.003)
        twice(n)
    })
    if how == "mistake" {
        async.start(fn() {
            time.sleep(0.001)
            [n][n + 1]
        })
    }
    // Then nobody hears that `failing` has failed, which is a mistake.
    if how == "leave" { fail Refused { status: 409, problem: "left {n}" } }
    if how == "pass" { return Together { twice: async.wait(asked), text: async.wait(text), picky: async.wait(failing)?, below: async.wait(below) } }
    let problem = async.wait(failing) catch { Refused { problem } -> problem }
    Together { twice: async.wait(asked), text: async.wait(text), picky: problem, below: async.wait(below) }
}

fn lanes(count: int, limit: int, bad: int, how: string): int fails Refused {
    async.map(0..count, fn(i) {
        if i % 3 == 1 { twice(i) } else if i % 3 == 2 { time.sleep(0.001) }
        if i == bad && how == "fail" { fail Refused { status: 422, problem: "piece {i}" } }
        if i == bad { [count][i + 1] } else { i * i }
    }, limit)?.sum()
}

// What the second server says to each of these, asked at the same time.
fn services(kinds: string): list<string> {
    async.map(kinds.split(","), fn(kind) {
        let answer = http.send(http.Call { url: "http://{program.args()[3]}/{kind}", seconds: 1 }) catch { http.Failed { reason } -> return "{reason}" }
        "{answer.status} {answer.body.len}"
    }, 3)
}

// Mistakes as values, each with a file and a lock that are open at that moment.

fn risky(kind: string, path: string): string fails Refused, file.Problem {
    file.lock(path)?
    let reader = file.open(path)?
    let first = file.line(reader) ?? ""
    // Others run now, while both are open.
    let two = twice(1)
    match kind {
        "division" -> "{two / (two - 2)}"
        "place" -> [first][two]
        "sql" -> {
            let nothing: list<int> = mysql.query("select nothing from pep_soak_nowhere")
            "{nothing.len}"
        }
        // Refused before any of it is used.
        "memory" -> "x".repeat(300_000_000)
        "exit" -> program.exit(two)
        "piece" -> "{async.map(0..5, fn(i) { 10 / (twice(i) - 4) }).sum()}"
        "taken" -> {
            // Rolled back, as the connection is closed.
            mysql.run("start transaction")
            mysql.run("update pep_soak_shared set amount = amount + 1 where id = 7") catch { mysql.Duplicate -> {} }
            [first][two]
        }
        _ -> {
            file.close(reader)
            file.unlock(path)
            if kind == "fail" { fail Refused { status: 422, problem: first } }
            first
        }
    }
}

fn attempt(kind: string, name: string): string fails file.Problem {
    let path = "{program.args()[2]}/held-{name}"
    file.write(path, "first\nsecond\nthird\n")?
    let said = attempted(kind, path)?
    // It was given back, or this would be a mistake.
    file.lock(path)?
    file.unlock(path)
    file.delete(path + ".lock")?
    file.delete(path)?
    said
}

fn attempted(kind: string, path: string): string fails file.Problem {
    let outcome = async.attempt(fn() { risky(kind, path)? }) catch {
        Refused { problem } -> return "failed: {problem}"
        file.Problem { path: where, problem } -> fail file.Problem { path: where, problem }
    }
    match outcome {
        Done { value } -> "done: {value}"
        Mistake { message } -> "mistake: {message}"
    }
}

// One more in a file that all workers of all servers write, each when it has the lock. Nothing waits in between.
fn count(name: string, isMistake: bool): string fails file.Problem {
    let path = "{program.args()[2]}/../counts/{name}"
    let outcome = async.attempt(fn() {
        file.lock(path)?
        let before = file.read(path)?.toInt() ?? 0
        if isMistake { return "{before / (before - before)}" }
        file.write(path, "{before + 1}")?
        file.unlock(path)
        "counted"
    })?
    match outcome {
        Done { value } -> value
        Mistake { message } -> message
    }
}

// Answers that are made piece by piece, and those of others

// So many lines, of which each has its number. In the middle it can make a mistake, with a file and a lock that are open then.
fn lines(count: int, how: string, name: string): http.Response {
    let path = "{program.args()[2]}/held-{name}"
    http.stream(["Content-Type": "text/csv"], fn(send) {
        let mut reader: file.Reader? = none
        if how == "mistake" {
            file.write(path, "first\nsecond\n")?
            file.lock(path)?
            reader = file.open(path)?
            // They are open all the same when the names are gone.
            file.delete(path)?
            file.delete(path + ".lock")?
        }
        for i in 0..count {
            if i % 100 == 50 { twice(i) }
            if i % 100 == 99 { time.sleep(0.001) }
            if how == "mistake" && i == count / 2 { send([how][i + 1]) }
            send("line {i}\n")
        }
    })
}

// The answer of the second server as it comes, or what was wrong with it.
fn passed(kind: string): http.Response {
    http.open(http.Call { url: "http://{program.args()[3]}/{kind}", seconds: 1 }) catch { http.Failed { reason } -> http.Response { status: 502, body: "{reason}" } }
}

// The same, read here piece by piece, up to its end or only the first one, or into a file.
fn fetched(kind: string, how: string): string fails file.Problem {
    let call = http.Call { url: "http://{program.args()[3]}/{kind}", seconds: 1 }
    if how == "file" {
        let path = "{program.args()[2]}/{crypto.token()}"
        let answer = http.download(call, path) catch {
            http.Failed { reason } -> return "{reason}"
            file.Problem { path: where, problem } -> fail file.Problem { path: where, problem }
        }
        if !http.isOk(answer) { return "{answer.status} {answer.body.len}" }
        let size = file.size(path)?
        file.delete(path)?
        return "{answer.status} {size}"
    }
    let answer = http.open(call) catch { http.Failed { reason } -> return "{reason}" }
    let mut size = 0
    while true {
        let piece = http.read(answer) catch { http.Failed { reason } -> return "{reason}" }
        size += (piece ?? break).len
        // It is left open then, for the server to close.
        if how == "first" { return "{answer.status} first" }
        if how == "mistake" { return [how][size] }
    }
    "{answer.status} {size}"
}

// Transactions and jobs

struct Transfer { from: int, to: int, amount: int, how: string }

// In the order that the client says, so that some wait for each other, and MySQL ends one of them.
fn transfer(request: http.Request): string fails Refused {
    let move: Transfer = json.read(request.body) catch { json.Invalid { problem } -> fail Refused { status: 422, problem: problem } }
    // How often it is begun, which the client counts: that many deadlocks there were.
    let key = "transfer {shared.add("transfers", 1, 86400)}"
    let done = mysql.transaction(fn() {
        shared.add(key, 1, 60)
        mysql.run("update pep_soak_shared set amount = amount - ? where id = ?", move.amount, move.from) catch { mysql.Duplicate -> {} }
        let slept: int = mysql.one("select 0 + sleep(0.002)") catch { mysql.NoRow -> 9 }
        mysql.run("update pep_soak_shared set amount = amount + ? where id = ?", move.amount, move.to) catch { mysql.Duplicate -> {} }
        if move.how == "fail" { fail Refused { status: 409, problem: "not wanted" } }
        if move.how == "mistake" { return [move.how][move.amount + slept] }
        "moved {move.amount}"
    }, 60)?
    "{done}, begun {shared.count(key)}"
}

struct Job { id: int, kind: string, from: int, to: int, amount: int }

fn addJob(request: http.Request): http.Response fails Refused, mysql.Duplicate {
    let job: Job = json.read(request.body) catch { json.Invalid { problem } -> fail Refused { status: 422, problem: problem } }
    mysql.run("insert into pep_soak_jobs (id, kind, source, target, amount, note) values (?, ?, ?, ?, ?, ?)", job.id, job.kind, job.from, job.to, job.amount, "note {job.id} ".repeat(300))?
    http.Response { status: 202, body: "{job.id}" }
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

// The number of this process, whether a piece has all of its memory, and how many connections to the database it can still use at once, which are 10.
fn probe(isFull: bool): string fails file.Problem {
    let ids = async.map(0..10, fn(_): int { mysql.one("select connection_id() + sleep(0.3)") catch { mysql.NoRow -> 0 } })
    let mut different: map<string, bool> = []
    for id in ids { different["{id}"] = true }
    "{file.read("/proc/self/stat")?.split(" ")[0]} {different.len} {if isFull { full() } else { "full" }}"
}

fn answer(request: http.Request): http.Response fails Refused, mysql.Duplicate, file.Problem {
    if request.path.startsWith("/static/") {
        return http.static(request, program.args()[2] + "/../public") ?? http.Response { status: 404, body: "no file" }
    }
    if request.path.startsWith("/files/") { return http.file(program.args()[2] + "/../public/static/large/" + request.path.slice(7), ["X-Version": version])? }
    let values = http.values(request.query)
    match request.method + " " + request.path {
        "GET /" -> http.text("Hello")
        "POST /bill" -> http.json(json.write(readOrder(request)?))
        "POST /echo" -> {
            let body = whole(request)?
            http.Response { body, headers: [http.Header { name: "X-Length", value: "{body.len}" }] }
        }
        "GET /lines" -> lines((values["count"] ?? "").toInt() ?? 0, values["how"] ?? "", values["name"] ?? "")
        "GET /passed" -> passed(request.query)
        "GET /fetched" -> http.text(fetched(values["kind"] ?? "", values["how"] ?? "")?)
        "GET /values" -> http.json(json.write(values))
        "GET /cookie" -> {
            let name = values["name"] ?? "session"
            let value = http.cookie(request, name) ?? fail Refused { status: 401, problem: "no {name}" }
            http.Response { status: 204, headers: [http.setCookie(name, value + "!", 60)] }
        }
        "POST /rows" -> addRow(request)?
        "GET /rows" -> {
            let from = (values["from"] ?? "").toInt() ?? fail Refused { status: 422, problem: "from" }
            let rows: list<Row> = mysql.query("select * from pep_soak_rows where id between ? and ? order by id", from, from + 9)
            http.json(json.write(rows))
        }
        "GET /row" -> http.json(json.write(row((values["id"] ?? "").toInt() ?? 0)?))
        "PATCH /row" -> {
            let id = (values["id"] ?? "").toInt() ?? 0
            let mut changed = row(id)?
            changed.note = values["note"]
            changed.tags.push(changed.title)
            changed.amount += 1
            mysql.run("update pep_soak_rows set note = ?, tags = ?, amount = ? where id = ?", changed.note, changed.tags, changed.amount, id)?
            http.json(json.write(changed))
        }
        "DELETE /row" -> http.text("{mysql.run("delete from pep_soak_rows where id = ?", (values["id"] ?? "").toInt() ?? 0).changed}")
        "POST /move" -> move(request)?
        "GET /sleep" -> {
            // Not `select sleep(`, which tests/mysql.php kills wherever it sees it on the same server.
            let slept: int = mysql.one("select 0 + sleep(? / 1000)", (request.query.toInt() ?? 0)) catch { mysql.NoRow -> 9 }
            http.text("{slept}")
        }
        "GET /hold" -> {
            // Much memory, for as long as the database takes.
            let mut body = ""
            for i in 0..request.query.toInt() ?? 0 { body += "line {i} of a text that nobody gets\n" }
            let slept: int = mysql.one("select 0 + sleep(0.2)") catch { mysql.NoRow -> 9 }
            http.text("{body.len + slept}")
        }
        "GET /big" -> {
            let mut body = ""
            for i in 0..request.query.toInt() ?? 0 { body += "line {i} of a long answer\n" }
            http.text(body)
        }
        "POST /file" -> http.text(inFile(request.query, request.body)?)
        "POST /form" -> http.json(json.write(form(request)?))
        "POST /blob" -> blob((values["id"] ?? "").toInt() ?? 0, whole(request)?)?
        "POST /numbers" -> {
            let numbers: Numbers = json.read(request.body) catch { json.Invalid { field, problem } -> fail Refused { status: 422, problem: "{field} {problem}" } }
            http.json(json.write(work(numbers)))
        }
        "GET /churn" -> http.text(churn(request.query.toInt() ?? 0))
        "GET /mistake" -> http.text(["only one"][request.query.toInt() ?? 1])
        "GET /hash" -> http.text(crypto.hashPassword(request.query))
        "GET /time" -> http.text(time.iso(time.read(values["at"] ?? "") ?? fail Refused { status: 422, problem: "no time" }))
        "GET /sign" -> http.text(crypto.sign(request.query, "key"))
        "GET /version" -> http.text(version)
        "GET /together" -> http.json(json.write(together((values["n"] ?? "").toInt() ?? 0, values["how"] ?? "")?))
        "GET /lanes" -> http.text("{lanes((values["count"] ?? "").toInt() ?? 0, (values["limit"] ?? "").toInt() ?? 10, (values["bad"] ?? "").toInt() ?? -1, values["how"] ?? "")?}")
        "GET /services" -> http.json(json.write(services(values["kinds"] ?? "")))
        "GET /attempt" -> http.text(attempt(values["kind"] ?? "", values["name"] ?? "")?)
        "GET /count" -> http.text(count(values["name"] ?? "", values["how"] == "mistake")?)
        "POST /transfer" -> http.text(transfer(request)?)
        "POST /jobs" -> addJob(request)?
        "GET /patient" -> {
            // Until a new version comes, or for a moment.
            let mut rounds = 0
            while !program.stopping() && rounds < 20 {
                time.sleep(0.005)
                rounds += 1
            }
            http.text("patient")
        }
        "GET /probe" -> http.text(probe(request.query == "full")?)
        _ -> fail Refused { status: 404, problem: "there is no {request.path}" }
    }
}

fn handle(request: http.Request): http.Response {
    // The server that is replaced says which requests it has begun, as each of these has to have an answer.
    if program.args().len > 4 { print("begun {http.header(request, "X-Id") ?? "one without a number"}") }
    answer(request) catch {
        Refused { status, problem } -> http.Response { status: status, type: "application/json", body: json.write(Wrong { problem: problem }) }
        mysql.Duplicate -> http.Response { status: 409, body: "there already" }
        file.Problem { problem } -> http.Response { status: 500, body: problem }
    }
}

mysql.use(program.args()[1])
let folder = http.Folder { path: program.args()[2] + "/../bodies", from: 100000 }
http.serve(program.args()[0], handle, http.Settings { bodyLimit: 3 * 1048576, log: true, folder })?
print("stopped")
