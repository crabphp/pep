// What tests/soak.php asks for hours: a bit of everything that a real application does.
// Started with its address, that of the database, and a directory for files.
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
    var sum = 0
    var most: Line? = none
    var lines: list<Line> = []
    var byTag: map<string, int> = []
    var bySize: map<string, list<string>> = []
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
    mysql.run("start transaction")?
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
        mysql.run("rollback")?
        return http.text("rolled back")
    }
    mysql.run("commit")?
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
    var kept: map<string, list<string>> = []
    var sum = 0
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
    var shares: list<string> = []
    for value in numbers.values { shares.push((value / numbers.by).format(numbers.places)) }
    Worked {
        sum: numbers.values.sum(), least: numbers.values.min(), most: numbers.values.max(), sorted: numbers.values.sorted(),
        shares: shares, whole: numbers.values.sum().round().toInt(),
    }
}

// A form with files. They go to the disk and back, whatever bytes they have.
fn form(request: http.Request): Form fails file.Problem {
    var files: list<Sent> = []
    let uploads = http.uploads(request)
    var back: list<string> = []
    for upload in uploads {
        let path = "{program.args()[2]}/{crypto.token()}"
        file.write(path, upload.body)?
        back.push(file.read(path)?)
        file.delete(path)?
        files.push(Sent { name: upload.name, file: upload.file, type: upload.type, length: upload.body.len, hash: crypto.sha256(upload.body) })
    }
    var bodies: list<string> = []
    for upload in uploads { bodies.push(upload.body) }
    Form { fields: http.fields(request), files: files, same: back == bodies }
}

fn blob(id: int, body: string): http.Response fails mysql.Duplicate {
    mysql.run("insert into pep_soak_blobs values (?, ?)", id, body)?
    let kept: string = mysql.one("select data from pep_soak_blobs where id = ?", id) catch { mysql.NoRow -> "nothing" }
    mysql.run("delete from pep_soak_blobs where id = ?", id)?
    http.Response { type: "application/octet-stream", body: kept }
}

fn answer(request: http.Request): http.Response fails Refused, mysql.Duplicate, file.Problem {
    if request.path.startsWith("/static/") {
        return http.static(request, program.args()[2] + "/../public") ?? http.Response { status: 404, body: "no file" }
    }
    let values = http.values(request.query)
    match request.method + " " + request.path {
        "GET /" -> http.text("Hello")
        "POST /bill" -> http.json(json.write(readOrder(request)?))
        "POST /echo" -> http.Response { body: request.body, headers: [http.Header { name: "X-Length", value: "{request.body.len}" }] }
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
            var changed = row(id)?
            changed.note = values["note"]
            changed.tags.push(changed.title)
            changed.amount += 1
            mysql.run("update pep_soak_rows set note = ?, tags = ?, amount = ? where id = ?", changed.note, changed.tags, changed.amount, id)?
            http.json(json.write(changed))
        }
        "DELETE /row" -> http.text("{mysql.run("delete from pep_soak_rows where id = ?", (values["id"] ?? "").toInt() ?? 0)?.changed}")
        "POST /move" -> move(request)?
        "GET /sleep" -> {
            // Not `select sleep(`, which tests/mysql.php kills wherever it sees it on the same server.
            let slept: int = mysql.one("select 0 + sleep(? / 1000)", (request.query.toInt() ?? 0)) catch { mysql.NoRow -> 9 }
            http.text("{slept}")
        }
        "GET /hold" -> {
            // Much memory, for as long as the database takes.
            var body = ""
            for i in 0..request.query.toInt() ?? 0 { body += "line {i} of a text that nobody gets\n" }
            let slept: int = mysql.one("select 0 + sleep(0.2)") catch { mysql.NoRow -> 9 }
            http.text("{body.len + slept}")
        }
        "GET /big" -> {
            var body = ""
            for i in 0..request.query.toInt() ?? 0 { body += "line {i} of a long answer\n" }
            http.text(body)
        }
        "POST /file" -> http.text(inFile(request.query, request.body)?)
        "POST /form" -> http.json(json.write(form(request)?))
        "POST /blob" -> blob((values["id"] ?? "").toInt() ?? 0, request.body)?
        "POST /numbers" -> {
            let numbers: Numbers = json.read(request.body) catch { json.Invalid { field, problem } -> fail Refused { status: 422, problem: "{field} {problem}" } }
            http.json(json.write(work(numbers)))
        }
        "GET /churn" -> http.text(churn(request.query.toInt() ?? 0))
        "GET /mistake" -> http.text(["only one"][request.query.toInt() ?? 1])
        "GET /hash" -> http.text(crypto.hashPassword(request.query))
        "GET /time" -> http.text(time.iso(time.read(values["at"] ?? "") ?? fail Refused { status: 422, problem: "no time" }))
        "GET /sign" -> http.text(crypto.sign(request.query, "key"))
        _ -> fail Refused { status: 404, problem: "there is no {request.path}" }
    }
}

fn handle(request: http.Request): http.Response {
    answer(request) catch {
        Refused { status, problem } -> http.Response { status: status, type: "application/json", body: json.write(Wrong { problem: problem }) }
        mysql.Duplicate -> http.Response { status: 409, body: "there already" }
        file.Problem { problem } -> http.Response { status: 500, body: problem }
    }
}

mysql.use(program.args()[1])
http.serveWith(program.args()[0], handle, http.Settings { bodyLimit: 3 * 1048576, log: true })?
print("stopped")
