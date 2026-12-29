// What tests/broken-library.php asks: each record of the input is a function and up to three texts for it.
// The answer to each is one line of JSON, in which every text of any bytes stands as base64.
enum Kind { Small = "small", Large = "LARGE", Odd = "a \"b\" é" }
struct Inner { a: int, b: string? = none, c: list<Inner> = [] }
struct Outer { text: string, number: int = 5, yes: bool = false, inner: Inner?, many: map<string, Inner> = [], kind: Kind = Kind.Small, lists: list<list<int>> = [], maybe: list<string?> = [], size: float = 0.5 }
struct Bad { field: string, problem: string }

error Wrong { bad: Bad }

fn text(value: string?): string { if let there = value { "\"" + there.base64() + "\"" } else { "null" } }
fn texts(values: list<string>): string {
    let mut all: list<string> = []
    for value in values { all.push(text(value)) }
    "[" + all.join(",") + "]"
}
fn pairs(values: map<string, string>): string {
    let mut all: list<string> = []
    for name, value in values { all.push(text(name) + ":" + text(value)) }
    "\{" + all.join(",") + "}"
}

fn asInt(text: string): string fails json.Invalid {
    let value: int = json.read(text)?
    json.write(value)
}
fn asText(text: string): string fails json.Invalid {
    let value: string = json.read(text)?
    json.write(value)
}
fn asBool(text: string): string fails json.Invalid {
    let value: bool = json.read(text)?
    json.write(value)
}
fn asMap(text: string): string fails json.Invalid {
    let value: map<string, list<int>> = json.read(text)?
    json.write(value)
}
fn asOuter(text: string): string fails json.Invalid {
    let value: Outer = json.read(text)?
    json.write(value)
}
fn asFloat(text: string): string fails json.Invalid {
    let value: float = json.read(text)?
    json.write(value)
}
fn asKind(text: string): string fails json.Invalid {
    let value: Kind = json.read(text)?
    json.write(value)
}
fn asMissing(text: string): string fails json.Invalid {
    let value: list<bool?> = json.read(text)?
    json.write(value)
}

fn read(kind: string, text: string): string fails json.Invalid {
    match kind {
        "int" -> asInt(text)?
        "text" -> asText(text)?
        "bool" -> asBool(text)?
        "map" -> asMap(text)?
        "float" -> asFloat(text)?
        "outer" -> asOuter(text)?
        "kind" -> asKind(text)?
        _ -> asMissing(text)?
    }
}

fn file(what: string, path: string): string fails file.Problem {
    match what {
        "exists" -> "{file.exists(path)}"
        "read" -> text(file.read(path)?)
        "list" -> texts(file.list(path)?)
        "append" -> {
            file.append(path, "more")?
            "true"
        }
        "write" -> {
            file.write(path, "all")?
            "true"
        }
        _ -> {
            file.delete(path)?
            "true"
        }
    }
}

fn answer(what: string, a: string, b: string, c: string): string {
    match what {
        "toInt" -> json.write(a.toInt())
        "toFloat" -> "\"{(a.toFloat() ?? (0.0 / 1)).isFinite()} {a.toFloat() ?? -7.5}\""
        "split" -> texts(a.split(b))
        "replace" -> text(a.replace(b, c))
        "trim" -> text(a.trim())
        "lower" -> text(a.lower())
        "upper" -> text(a.upper())
        "has" -> json.write([a.contains(b), a.startsWith(b), a.endsWith(b), a < b, a == b])
        "values" -> pairs(http.values(a))
        "cookie" -> text(http.cookie(http.Request { head: "Host: x\r\ncookie:{a}\r\nX: y\r\n" }, b))
        "header" -> text(http.header(http.Request { head: a }, b))
        "time.read" -> json.write(time.read(a))
        "time" -> {
            let date = time.date(a.toInt() ?? 0)
            json.write([time.text(a.toInt() ?? 0), time.iso(a.toInt() ?? 0), "{date.weekday}", "{time.from(date)}"])
        }
        "sha256" -> json.write(crypto.sha256(a))
        "sign" -> json.write(crypto.sign(a, b))
        "json" -> read(b, a) catch { json.Invalid { field, problem } -> "\{\"field\":{text(field)},\"problem\":{json.write(problem)}\}" }
        "file" -> file(b, a) catch { file.Problem { path, problem } -> "\{\"path\":{text(path)},\"problem\":{json.write(problem)}\}" }
        "check" -> json.write(crypto.checkPassword(a, b))
        _ -> "?"
    }
}

for record in program.input().split("RECORD") {
    let parts = record.split("FIELD")
    print(answer(parts[0], parts[1], parts[2], parts[3]))
}
