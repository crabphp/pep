// What tests/broken-library.php asks: each record of the input is a function and up to three texts for it.
// The answer to each is one line of JSON.
enum Kind { Small = "small", Large = "LARGE", Odd = "a \"b\" é" }
struct Inner { a: int, b: string? = none, c: list<Inner> = [] }
struct Outer { text: string, number: int = 5, yes: bool = false, inner: Inner?, many: map<string, Inner> = [], kind: Kind = Kind.Small, lists: list<list<int>> = [], maybe: list<string?> = [] }
struct Bad { field: string, problem: string }

error Wrong { bad: Bad }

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
        "outer" -> asOuter(text)?
        "kind" -> asKind(text)?
        _ -> asMissing(text)?
    }
}

fn file(what: string, path: string): string fails file.Problem {
    match what {
        "exists" -> "{file.exists(path)}"
        "read" -> json.write(file.read(path)?)
        "list" -> json.write(file.list(path)?)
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
        "split" -> json.write(a.split(b))
        "replace" -> json.write(a.replace(b, c))
        "trim" -> json.write(a.trim())
        "lower" -> json.write(a.lower())
        "upper" -> json.write(a.upper())
        "has" -> json.write([a.contains(b), a.startsWith(b), a.endsWith(b), a < b, a == b])
        "values" -> json.write(http.values(a))
        // It may be no text, which JSON cannot say.
        "cookie" -> if let value = http.cookie(http.Request { head: "Host: x\r\ncookie:{a}\r\nX: y\r\n" }, b) { json.write(value.hex()) } else { "null" }
        "header" -> json.write(http.header(http.Request { head: a }, b))
        "time.read" -> json.write(time.read(a))
        "time" -> {
            let date = time.date(a.toInt() ?? 0)
            json.write([time.text(a.toInt() ?? 0), time.iso(a.toInt() ?? 0), "{date.weekday}", "{time.from(date)}"])
        }
        "sha256" -> json.write(crypto.sha256(a))
        "sign" -> json.write(crypto.sign(a, b))
        "json" -> read(b, a) catch { json.Invalid { field, problem } -> "\{\"field\":{json.write(field)},\"problem\":{json.write(problem)}\}" }
        "file" -> file(b, a) catch { file.Problem { path, problem } -> "\{\"path\":{json.write(path)},\"problem\":{json.write(problem)}\}" }
        "check" -> json.write(crypto.checkPassword(a, b))
        _ -> "?"
    }
}

for record in program.input().split("RECORD") {
    let parts = record.split("FIELD")
    print(answer(parts[0], parts[1], parts[2], parts[3]))
}
