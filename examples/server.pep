struct NewTodo { title: string, done: bool = false }
struct Todo { id: int, title: string, done: bool }

fn problem(status: int, text: string): http.Response {
    http.Response { status: status, body: text + "\n" }
}

fn create(request: http.Request): http.Response {
    let input: NewTodo = json.read(request.body) catch {
        json.Invalid { field, problem: reason } -> return problem(422, "{field} {reason}")
    }
    if input.title.len == 0 { return problem(422, "title is empty") }
    http.Response {
        status: 201,
        type: "application/json",
        body: json.write(Todo { id: 3, title: input.title, done: input.done }),
    }
}

fn handle(request: http.Request): http.Response {
    if request.path == "/" { return http.text("Hello from Pep\n") }
    if request.path == "/todos" {
        if request.method == "POST" { return create(request) }
        return http.json(json.write([
            Todo { id: 1, title: "Learn Pep", done: true },
            Todo { id: 2, title: "Build something", done: false },
        ]))
    }
    problem(404, "There is no {request.path}")
}

http.serve("127.0.0.1:8080", handle)?
