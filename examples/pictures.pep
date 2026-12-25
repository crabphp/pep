// Pictures that people send with a form, and a page that shows them all.
//
//     mkdir pictures
//     FOLDER=pictures pep run examples/pictures.pep
//
// GET  /          the page
// POST /          a form with the text field `title` and the files `picture`
// GET  /<name>    a picture, or anything else in the folder

error Refused { status: int, problem: string }

fn folder(): string { program.env("FOLDER") ?? "pictures" }

// What strangers wrote, as text in a page.
fn plain(text: string): string { text.replace("&", "&amp;").replace("<", "&lt;").replace(">", "&gt;").replace("\"", "&quot;") }

fn ending(type: string): string fails Refused {
    match type {
        "image/png" -> "png"
        "image/jpeg" -> "jpg"
        "image/gif" -> "gif"
        "image/webp" -> "webp"
        _ -> fail Refused { status: 422, problem: "{type} is not a picture" }
    }
}

fn keep(request: http.Request): http.Response fails Refused, file.Problem {
    let uploads = http.uploads(request)
    if uploads.len == 0 { fail Refused { status: 422, problem: "choose a picture" } }
    let title = http.fields(request)["title"] ?? ""
    // All of them are looked at before the first is kept.
    for upload in uploads { ending(upload.type)? }
    for upload in uploads {
        // A name of our own: those of strangers could replace a picture that is there, or be a page with a script.
        let name = crypto.token()
        file.write(folder() + "/{name}.{ending(upload.type)?}", upload.body)?
        file.write(folder() + "/{name}.txt", if title == "" { upload.file } else { title })?
    }
    http.Response { status: 303, headers: [http.Header { name: "Location", value: "/" }] }
}

fn page(): http.Response fails file.Problem {
    var pictures = ""
    for name in file.list(folder())? {
        if name.endsWith(".txt") { continue }
        let title = file.read(folder() + "/" + name.split(".")[0] + ".txt") catch { file.Problem { problem } -> name }
        pictures += "<figure><img src=\"/{plain(name)}\" width=\"300\"><figcaption>{plain(title)}</figcaption></figure>\n"
    }
    let form = "<form method=\"post\" enctype=\"multipart/form-data\"><input name=\"title\"><input type=\"file\" name=\"picture\" multiple><button>Send</button></form>\n"
    http.Response { type: "text/html; charset=utf-8", body: "<!doctype html><title>Pictures</title>\n" + form + pictures }
}

fn answer(request: http.Request): http.Response fails Refused, file.Problem {
    match request.method + " " + request.path {
        "GET /" -> page()?
        "POST /" -> keep(request)?
        _ -> http.static(request, folder()) ?? fail Refused { status: 404, problem: "there is no {request.path}" }
    }
}

fn handle(request: http.Request): http.Response {
    answer(request) catch {
        Refused { status, problem } -> http.Response { status: status, body: problem + "\n" }
        file.Problem { path, problem } -> {
            print("{path}: {problem}")
            http.Response { status: 500, body: "The pictures cannot be read or kept now.\n" }
        }
    }
}

// Pictures of up to 20 MB in one form, and a line for each request.
http.serveWith(program.env("ADDRESS") ?? "127.0.0.1:8080", handle, http.Settings { bodyLimit: 20 * 1048576, log: true })?

// Tests, for a folder that may be written to: FOLDER=/tmp/pictures pep test examples/pictures.pep

fn send(title: string, name: string, type: string, body: string): http.Response {
    let head = "Content-Type: multipart/form-data; boundary=B\r\n"
    let field = "--B\r\nContent-Disposition: form-data; name=\"title\"\r\n\r\n{title}\r\n"
    let sent = "--B\r\nContent-Disposition: form-data; name=\"picture\"; filename=\"{name}\"\r\nContent-Type: {type}\r\n\r\n{body}\r\n"
    handle(http.Request { method: "POST", head: head, body: field + sent + "--B--\r\n" })
}

test "a picture is kept, shown and given back" {
    let title = "<b>{crypto.token()}"
    assert send(title, "../a.png", "image/png", "not really a picture").status == 303
    let before = handle(http.Request {}).body.split(plain(title))[0].split("src=\"")
    let path = before[before.len - 1].split("\"")[0]
    let picture = handle(http.Request { path: path })
    assert picture.type == "image/png"
    assert picture.body == "not really a picture"
    file.delete(folder() + path)?
    file.delete(folder() + path.replace(".png", ".txt"))?
    assert handle(http.Request { path: path }).status == 404
}

test "what is refused" {
    assert send("page", "a.html", "text/html", "<script>").status == 422
    assert send("nothing", "", "image/png", "").body == "choose a picture\n"
    assert handle(http.Request { method: "POST", body: "title=x" }).status == 422
    assert handle(http.Request { path: "/../secret" }).status == 404
}
