// What tests/mysql.php asks. ADDRESS is replaced by that of the database.
struct Row { id: int, text: string }

fn number(text: string): int { json.read(text) catch { _ -> 0 } }

fn work(request: http.Request): string {
    let n = number(request.query)
    if request.path == "/plain" { return "plain" }
    if request.path == "/sleep" {
        let slept: int = mysql.one("select sleep(? / 1000)", n) catch { mysql.NoRow -> 9 }
        return "{slept}"
    }
    if request.path == "/row" {
        let row: Row = mysql.one("select id, text from pep_rows where id = ?", n) catch { mysql.NoRow -> return "no row {n}" }
        return "{row.id} {row.text}"
    }
    if request.path == "/connection" {
        let id: int = mysql.one("select connection_id()") catch { mysql.NoRow -> 0 }
        return "{id}"
    }
    if request.path == "/open" {
        // A transaction that nobody ends, in a request that may end with a mistake.
        mysql.run("start transaction") catch { _ -> return "" }
        mysql.run("insert into pep_rows (id, text) values (?, 'open')", n) catch { mysql.Duplicate { problem } -> return problem }
        if request.body == "mistake" { return [""][n] }
        if request.body == "commit" { mysql.run("commit") catch { _ -> return "" } }
        return "open {n}"
    }
    if request.path == "/wrong" {
        let all: list<int> = mysql.query("select nothing from pep_rows")
        return "{all.len}"
    }
    if request.path == "/big" {
        let all: list<Row> = mysql.query("select id, repeat('x', ?) text from pep_rows where id <= 100", n)
        var size = 0
        for row in all { size += row.text.len }
        return "{size}"
    }
    "?"
}

fn handle(request: http.Request): http.Response { http.text(work(request)) }

mysql.use("ADDRESS")
// A connection of the script itself, which the workers must not share.
let count: int = mysql.one("select count(*) from pep_rows")?
print("{count} rows")
http.serve("127.0.0.1:18397", handle)?
