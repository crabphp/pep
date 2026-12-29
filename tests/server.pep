// What tests/http.php asks. It runs this twice: as it is, and with settings.
struct Seen { method: string, path: string, query: string, agent: string?, missing: string?, length: int, body: string }

fn spend(depth: int): int { if depth == 0 { 0 } else { spend(depth - 1) + spend(depth - 1) } }

fn number(text: string): int { json.read(text) catch { _ -> 0 } }

fn mistake(n: int): string {
    let mut kept: list<string> = []
    for i in 0..1000 { kept.push("kept {i}") }
    kept[n]
}

struct Sent { name: string, file: string, type: string, length: int }

struct Form { fields: map<string, string>, files: list<Sent> }

// JSON is only for text, so other bytes are shown in hexadecimal.
fn shown(text: string): string { if text.isUtf8() { text } else { "hex:" + text.hex() } }

// Keeps the files that came, for the test to compare.
fn form(request: http.Request): http.Response {
    let mut files: list<Sent> = []
    for i, upload in http.uploads(request) {
        file.write("DIRECTORY/kept-{request.query}-{i}", upload.body) catch { file.Problem { problem } -> return http.Response { status: 500, body: problem } }
        files.push(Sent { name: shown(upload.name), file: shown(upload.file), type: upload.type, length: upload.body.len })
    }
    let mut fields: map<string, string> = []
    for name, value in http.fields(request) { fields[shown(name)] = shown(value) }
    http.json(json.write(Form { fields: fields, files: files }))
}

fn handle(request: http.Request): http.Response {
    if http.header(request, "X-Static") != none {
        return http.static(request, "DIRECTORY/public") ?? http.Response { status: 404, body: "not a file" }
    }
    if request.path == "/form" { return form(request) }
    if request.path == "/echo" { return http.Response { type: "application/octet-stream", body: request.body } }
    if request.path == "/print" { print("printed {request.query}") }
    if request.path == "/nowhere" { return http.static(request, "DIRECTORY/nothing") ?? http.text("") }
    if request.path == "/big" {
        let mut body = ""
        let line = "0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ-\n"
        for i in 0..number(request.query) { body += line }
        return http.text(body)
    }
    if request.path == "/mistake" { return http.text(mistake(number(request.query))) }
    if request.path == "/exit" { program.exit(number(request.query)) }
    if request.path == "/late-exit" { return http.text(turned() + left()) }
    if request.path == "/deep" { return http.text("{endless(1)}") }
    if request.path == "/spend" { return http.text("{spend(number(request.query))}") }
    if request.path == "/header" {
        return http.Response { headers: [http.Header { name: "X-Given", value: request.body }, http.Header { name: "X-Two", value: "2" }] }
    }
    if request.path == "/hash" { return http.text(crypto.hashPassword(request.query)) }
    if request.path == "/peak" {
        let mut body = ""
        for i in 0..number(request.query) { body += "0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ-\n" }
        return http.text("{turned()} {body.len}")
    }
    if request.path == "/cookie" {
        let name = http.values(request.query)["name"] ?? "session"
        return http.Response { headers: [http.setCookie(name, request.body, 60)], body: http.cookie(request, name) ?? "none" }
    }
    if request.path == "/type" { return http.Response { type: request.body, body: "body" } }
    if request.path == "/sleep" {
        let seconds = request.query.toFloat() ?? 0.0
        let start = time.microseconds()
        time.sleep(seconds)
        // How much too long it was, or that it was not long enough.
        let over = time.microseconds() - start - (seconds * 1000000).toInt()
        return http.text(if over < 0 { "too short" } else { "{over / 1000}" })
    }
    if request.path == "/turns" { return http.text(turned()) }
    if request.path == "/wait" { return http.text(crypto.hashPassword(time.text(0)).slice(0, crypto.random(number(request.query), 1))) }
    if request.path == "/name" { return http.Response { headers: [http.Header { name: request.body, value: "1" }] } }
    if request.path == "/status" { return http.Response { status: number(request.query), body: "body" } }
    http.json(json.write(Seen {
        method: request.method,
        path: request.path,
        query: request.query,
        agent: http.header(request, "User-Agent"),
        missing: http.header(request, "X-Nothing"),
        length: request.body.len,
        body: if request.body.len < 100 { request.body } else { "" },
    }))
}

fn left(): string { program.exit(3) }

// Lets others go first, without working for long. The hash is of another password.
fn turned(): string { if crypto.checkPassword("", "$2y$06$abcdefghijklmnopqrstuu5s2v8.iXieOjg/.AySBTTZIIVFJeBui") { "" } else { "turned" } }

fn endless(n: int): int { endless(n + 1) + 1 }

http.serve("ADDRESS", handle)?
print("stopped")
