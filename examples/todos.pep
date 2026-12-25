// A small but complete API over MySQL.
//
//     DATABASE_URL=mysql://user:password@127.0.0.1:3306/todos pep run examples/todos.pep
//
// GET    /todos?status=open&search=milk&page=2
// POST   /todos          {"title": "Buy milk", "note": "two", "tags": ["shop"]}
// GET    /todos/5
// PATCH  /todos/5        {"status": "done"}: only what is there changes
// DELETE /todos/5
// GET    /tags           how many open todos each tag has

enum Status { Open = "open", Done = "done" }

struct Todo { id: int, title: string, note: string?, status: Status, tags: list<string> }
struct NewTodo { title: string, note: string? = none, tags: list<string> = [] }
struct Changes { title: string?, note: string?, status: Status?, tags: list<string>? }
struct Page { todos: list<Todo>, page: int, more: bool }
struct Wrong { field: string, problem: string }

error NotFound
error Refused { field: string, problem: string }

fn setUp() {
    mysql.run("create table if not exists todos (id int primary key auto_increment, title varchar(200) not null, note text, status varchar(10) not null default 'open', tags json not null)") catch { _ -> {} }
}

fn find(id: int): Todo fails NotFound {
    mysql.one("select * from todos where id = ?", id) catch { mysql.NoRow -> fail NotFound }
}

fn checkTitle(title: string): string fails Refused {
    let clean = title.trim()
    if clean == "" { fail Refused { field: "title", problem: "is empty" } }
    if clean.len > 200 { fail Refused { field: "title", problem: "is longer than 200 bytes" } }
    clean
}

fn create(new: NewTodo): Todo fails Refused, NotFound {
    let title = checkTitle(new.title)?
    let made = mysql.run("insert into todos (title, note, tags) values (?, ?, ?)", title, new.note, new.tags) catch {
        mysql.Duplicate { problem } -> fail Refused { field: "", problem: problem }
    }
    find(made.id)?
}

fn change(id: int, changes: Changes): Todo fails Refused, NotFound {
    var todo = find(id)?
    if let title = changes.title { todo.title = checkTitle(title)? }
    if changes.note != none { todo.note = changes.note }
    todo.status = changes.status ?? todo.status
    todo.tags = changes.tags ?? todo.tags
    mysql.run("update todos set title = ?, note = ?, status = ?, tags = ? where id = ?", todo.title, todo.note, todo.status, todo.tags, id) catch { _ -> {} }
    todo
}

fn page(values: map<string, string>): Page fails Refused {
    let size = 20
    let number = (values["page"] ?? "1").toInt() ?? 0
    if number < 1 { fail Refused { field: "page", problem: "is no number from 1 on" } }
    let status = values["status"]
    let search = values["search"] ?? ""
    var todos: list<Todo> = mysql.query(
        "select * from todos where (? is null or status = ?) and instr(title, ?) order by id limit ? offset ?",
        status, status, search, size + 1, (number - 1) * size,
    )
    // One more than fits tells whether there is another page.
    let more = todos.len > size
    if more { todos.pop() }
    Page { todos: todos, page: number, more: more }
}

fn countTags(): map<string, int> {
    let todos: list<Todo> = mysql.query("select * from todos where status = 'open'")
    var counts: map<string, int> = []
    for todo in todos { for tag in todo.tags { (counts[tag] ?? 0) += 1 } }
    counts
}

fn delete(id: int) fails NotFound {
    let done = mysql.run("delete from todos where id = ?", id) catch { _ -> fail NotFound }
    if done.changed == 0 { fail NotFound }
}

fn answer(request: http.Request): http.Response fails NotFound, Refused, json.Invalid {
    match request.path.split("/") {
        ["", "todos"] -> match request.method {
            "GET" -> http.json(json.write(page(http.values(request.query))?))
            "POST" -> {
                let new: NewTodo = json.read(request.body)?
                http.Response { status: 201, type: "application/json", body: json.write(create(new)?) }
            }
            _ -> http.Response { status: 405 }
        }
        ["", "todos", text] -> {
            let id = text.toInt() ?? fail NotFound
            match request.method {
                "GET" -> http.json(json.write(find(id)?))
                "PATCH" -> {
                    let changes: Changes = json.read(request.body)?
                    http.json(json.write(change(id, changes)?))
                }
                "DELETE" -> {
                    delete(id)?
                    http.Response { status: 204 }
                }
                _ -> http.Response { status: 405 }
            }
        }
        ["", "tags"] -> http.json(json.write(countTags()))
        _ -> fail NotFound
    }
}

fn handle(request: http.Request): http.Response {
    answer(request) catch {
        NotFound -> http.Response { status: 404 }
        Refused { field, problem } -> refused(field, problem)
        json.Invalid { field, problem } -> refused(field, problem)
    }
}

fn refused(field: string, problem: string): http.Response {
    http.Response { status: 422, type: "application/json", body: json.write(Wrong { field: field, problem: problem }) }
}

error NoDatabase { write: string }

fn connect() fails NoDatabase {
    mysql.use(program.env("DATABASE_URL") ?? fail NoDatabase { write: "DATABASE_URL=mysql://user:password@127.0.0.1:3306/todos" })
    setUp()
}

connect()?
http.serve(program.env("ADDRESS") ?? "127.0.0.1:8080", handle)?

// Tests, for a database that may be written to. Each leaves nothing behind.

fn ask(method: string, path: string, body: string): http.Response {
    let parts = path.split("?")
    handle(http.Request { method: method, path: parts[0], query: parts.get(1) ?? "", body: body })
}

test "make, change and delete a todo" {
    connect()?
    let made = ask("POST", "/todos", "\{\"title\":\" Buy milk \",\"tags\":[\"shop\"]\}")
    assert made.status == 201
    let todo: Todo = json.read(made.body)?
    assert todo.title == "Buy milk"
    assert todo.note == none
    assert todo.status == Status.Open

    let changed = ask("PATCH", "/todos/{todo.id}", "\{\"status\":\"done\",\"note\":\"two\"\}")
    assert changed.status == 200
    let after = find(todo.id)?
    assert after.title == "Buy milk"
    assert (after.note ?? "") == "two"
    assert after.status == Status.Done

    assert ask("DELETE", "/todos/{todo.id}", "").status == 204
    assert ask("GET", "/todos/{todo.id}", "").status == 404
    assert ask("DELETE", "/todos/{todo.id}", "").status == 404
}

test "what is wrong is said" {
    connect()?
    assert ask("POST", "/todos", "\{\"title\":\"  \"\}").body == "\{\"field\":\"title\",\"problem\":\"is empty\"\}"
    assert ask("POST", "/todos", "\{\}").body == "\{\"field\":\"title\",\"problem\":\"is missing\"\}"
    assert ask("POST", "/todos", "\{\"title\":5\}").status == 422
    assert ask("GET", "/todos?page=x", "").status == 422
    assert ask("GET", "/nothing", "").status == 404
    assert ask("PUT", "/todos", "").status == 405
}

test "pages, search and tags" {
    connect()?
    let word = "word{program.args().len}zq"
    var ids: list<int> = []
    for i in 0..45 { ids.push(create(NewTodo { title: "{word} {i}", tags: [word, "{word}{i % 2}"] })?.id) }
    let first: Page = json.read(ask("GET", "/todos?search={word}+", "").body)?
    let last: Page = json.read(ask("GET", "/todos?search={word}+&page=3&status=open", "").body)?
    let counts = countTags()
    for id in ids { delete(id)? }
    assert first.todos.len == 20 && first.more
    assert last.todos.len == 5 && !last.more
    assert (counts[word] ?? 0) == 45
    assert (counts[word + "1"] ?? 0) == 22
}
