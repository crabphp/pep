// What tests/http.php asks.
struct Seen { method: string, path: string, query: string, agent: string?, missing: string?, length: int, body: string }

fn spend(depth: int): int { if depth == 0 { 0 } else { spend(depth - 1) + spend(depth - 1) } }

fn number(text: string): int { json.read(text) catch { _ -> 0 } }

fn mistake(n: int): string {
    var kept: list<string> = []
    for i in 0..1000 { kept.push("kept {i}") }
    kept[n]
}

fn handle(request: http.Request): http.Response {
    if request.path == "/big" {
        var body = ""
        let line = "0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ-\n"
        for i in 0..number(request.query) { body += line }
        return http.text(body)
    }
    if request.path == "/mistake" { return http.text(mistake(number(request.query))) }
    if request.path == "/deep" { return http.text("{endless(1)}") }
    if request.path == "/spend" { return http.text("{spend(number(request.query))}") }
    if request.path == "/header" {
        return http.Response { headers: [http.Header { name: "X-Given", value: request.body }, http.Header { name: "X-Two", value: "2" }] }
    }
    if request.path == "/hash" { return http.text(crypto.hashPassword(request.query)) }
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

fn endless(n: int): int { endless(n + 1) + 1 }

http.serve("127.0.0.1:18398", handle)?
print("stopped")
