// Accounts, logging in with a cookie, and notes that only their owner sees.
//
//     DATABASE_URL=mysql://user:password@127.0.0.1:3306/notes pep run examples/login.pep
//
// POST /register   {"email": "dau@example.com", "password": "a long one"}
// POST /login      the same; answers with a cookie
// POST /logout
// GET  /me
// GET  /notes
// POST /notes      {"text": "Buy milk"}

enum Role { Member = "member", Admin = "admin" }

struct User { id: int, email: string, password: string, role: Role }
struct Credentials { email: string, password: string }
struct Me { id: int, email: string, role: Role }
struct NewNote { text: string }
struct Note { id: int, text: string, made: string }
struct Wrong { problem: string }

error Refused { status: int, problem: string }

fn setUp() fails mysql.Duplicate {
    mysql.run("create table if not exists users (id int primary key auto_increment, email varchar(190) not null unique, password varchar(255) not null, role varchar(10) not null)")?
    // Only a hash of the token: whoever reads this table cannot log in with it.
    mysql.run("create table if not exists sessions (token char(64) primary key, user_id int not null, ends bigint not null)")?
    mysql.run("create table if not exists notes (id int primary key auto_increment, user_id int not null, text text not null, made datetime not null, key (user_id))")?
}

fn read(request: http.Request): Credentials fails Refused {
    let given: Credentials = json.read(request.body) catch {
        json.Invalid { field, problem } -> fail Refused { status: 422, problem: "{field} {problem}".trim() }
    }
    let email = given.email.trim().lower()
    if !email.contains("@") || email.len > 190 { fail Refused { status: 422, problem: "email is not an address" } }
    if given.password.len < 8 { fail Refused { status: 422, problem: "password needs at least 8 letters" } }
    Credentials { email: email, password: given.password }
}

fn register(request: http.Request): http.Response fails Refused {
    let given = read(request)?
    let made = mysql.run("insert into users (email, password, role) values (?, ?, ?)", given.email, crypto.hashPassword(given.password), Role.Member) catch {
        mysql.Duplicate -> fail Refused { status: 409, problem: "this email has an account already" }
    }
    http.Response { status: 201, type: "application/json", body: json.write(Me { id: made.id, email: given.email, role: Role.Member }) }
}

fn login(request: http.Request): http.Response fails Refused {
    let given = read(request)?
    let user: User? = mysql.one("select * from users where email = ?", given.email) catch { mysql.NoRow -> none }
    // Also without an account it takes as long as a wrong password, so that nobody can tell which it was.
    let hash = if let found = user { found.password } else { "$2y$12$abcdefghijklmnopqrstuuVpZ9W0f0aSPkRUTrOOFrCoRZlO3u8qW" }
    let isRight = crypto.checkPassword(given.password, hash)
    let account = user ?? fail Refused { status: 401, problem: "email or password is wrong" }
    if !isRight { fail Refused { status: 401, problem: "email or password is wrong" } }

    let token = crypto.token()
    let week = 7 * 86400
    mysql.run("delete from sessions where ends < ?", time.now()) catch { _ -> {} }
    mysql.run("insert into sessions values (?, ?, ?)", crypto.sha256(token), account.id, time.now() + week) catch { _ -> {} }
    http.Response { status: 204, headers: [http.setCookie("session", token, week)] }
}

fn logout(request: http.Request): http.Response {
    if let token = http.cookie(request, "session") {
        mysql.run("delete from sessions where token = ?", crypto.sha256(token)) catch { _ -> {} }
    }
    http.Response { status: 204, headers: [http.setCookie("session", "", 0)] }
}

fn userOf(request: http.Request): Me fails Refused {
    let token = http.cookie(request, "session") ?? fail Refused { status: 401, problem: "log in first" }
    mysql.one(
        "select users.id, email, role from sessions join users on users.id = user_id where token = ? and ends > ?",
        crypto.sha256(token), time.now(),
    ) catch { mysql.NoRow -> fail Refused { status: 401, problem: "log in first" } }
}

fn notes(user: Me): list<Note> { mysql.query("select id, text, made from notes where user_id = ? order by id", user.id) }

fn addNote(user: Me, request: http.Request): http.Response fails Refused {
    let new: NewNote = json.read(request.body) catch { json.Invalid { field, problem } -> fail Refused { status: 422, problem: "{field} {problem}" } }
    let made = time.text(time.now())
    let done = mysql.run("insert into notes (user_id, text, made) values (?, ?, ?)", user.id, new.text, made) catch {
        mysql.Duplicate { problem } -> fail Refused { status: 409, problem: problem }
    }
    http.Response { status: 201, type: "application/json", body: json.write(Note { id: done.id, text: new.text, made: made }) }
}

fn answer(request: http.Request): http.Response fails Refused {
    match request.method + " " + request.path {
        "POST /register" -> register(request)?
        "POST /login" -> login(request)?
        "POST /logout" -> logout(request)
        "GET /me" -> http.json(json.write(userOf(request)?))
        "GET /notes" -> http.json(json.write(notes(userOf(request)?)))
        "POST /notes" -> addNote(userOf(request)?, request)?
        _ -> fail Refused { status: 404, problem: "there is no {request.path}" }
    }
}

fn handle(request: http.Request): http.Response {
    answer(request) catch {
        Refused { status, problem } -> http.Response { status: status, type: "application/json", body: json.write(Wrong { problem: problem }) }
    }
}

error NoDatabase { write: string }

fn connect() fails NoDatabase, mysql.Duplicate {
    mysql.use(program.env("DATABASE_URL") ?? fail NoDatabase { write: "DATABASE_URL=mysql://user:password@127.0.0.1:3306/notes" })
    setUp()?
}

connect()?
http.serve(program.env("ADDRESS") ?? "127.0.0.1:8080", handle)?

// Tests, for a database that may be written to.

fn ask(method: string, path: string, body: string, cookie: string): http.Response {
    handle(http.Request { method: method, path: path, body: body, head: "Cookie: other=1; {cookie}\r\n" })
}

// The cookie as a browser would send it back.
fn cookieIn(response: http.Response): string {
    for header in response.headers { if header.name == "Set-Cookie" { return header.value.split(";")[0] } }
    ""
}

test "register, log in, write notes and log out" {
    connect()?
    let first = json.write(Credentials { email: "{crypto.token()}@example.com", password: "a long password" })
    let second = json.write(Credentials { email: "{crypto.token()}@example.com", password: "another password" })
    assert ask("POST", "/register", first, "").status == 201
    assert ask("POST", "/register", first, "").status == 409
    assert ask("POST", "/register", second, "").status == 201
    assert ask("GET", "/notes", "", "").status == 401

    let cookie = cookieIn(ask("POST", "/login", first, ""))
    assert cookie.startsWith("session=")
    let me: Me = json.read(ask("GET", "/me", "", cookie).body)?
    assert me.role == Role.Member
    assert ask("POST", "/notes", "\{\"text\":\"Buy milk\"\}", cookie).status == 201
    let mine: list<Note> = json.read(ask("GET", "/notes", "", cookie).body)?
    assert mine.len == 1 && mine[0].text == "Buy milk"
    assert time.now() - (time.read(mine[0].made) ?? 0) < 60

    let other = cookieIn(ask("POST", "/login", second, ""))
    assert ask("GET", "/notes", "", other).body == "[]"

    assert ask("POST", "/logout", "", cookie).status == 204
    assert ask("GET", "/me", "", cookie).status == 401
    assert ask("GET", "/me", "", other).status == 200
    mysql.run("delete users, sessions from users left join sessions on user_id = users.id where users.id >= ?", me.id)?
    mysql.run("delete from notes where user_id = ?", me.id)?
}

test "a wrong login" {
    connect()?
    let email = "{crypto.token()}@example.com"
    assert ask("POST", "/register", json.write(Credentials { email: email, password: "short" }), "").status == 422
    assert ask("POST", "/register", json.write(Credentials { email: "nobody", password: "a long password" }), "").status == 422
    assert ask("POST", "/register", json.write(Credentials { email: email, password: "a long password" }), "").status == 201
    assert ask("POST", "/login", json.write(Credentials { email: email, password: "a wrong password" }), "").status == 401
    assert ask("POST", "/login", json.write(Credentials { email: "x" + email, password: "a long password" }), "").status == 401
    assert ask("GET", "/me", "", "session=guess").status == 401
    mysql.run("delete from users where email = ?", email)?
}
