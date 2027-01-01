// An HTTP/1.1 server.
//
// Functions whose names start with @ use raw operations and check nothing by
// themselves, as in runtime.pep. Each has the reason why it is right.
//
// One process watches over the workers, one for each processor. They share the
// listening socket, how many connections each has and what shared.pep has. A worker reads from any connection that
// has something and starts a task for each complete request in it. Most are over
// at once. One that waits, for a database, steps aside until that has answered,
// and its connection waits with it. A connection only has memory of its own while
// a request or an answer is incomplete.

// `path` and `query` are as they were sent, with %20 and the like in them.
struct http.Request { method: string = "GET", path: string = "/", query: string = "", head: string = "", body: string = "" // BODIES: file: string = ""
}
struct http.Header { name: string, value: string }

// `tries` is how often http.send asked for it, and 0 when nobody did.
struct http.Response {
    status: int = 200
    type: string = "text/plain; charset=utf-8"
    body: string = ""
    headers: list<http.Header> = []
    tries: int = 0
    // FILES: file: int = 0 // STREAM: stream: int = 0 // ENDED: ended: int = 0
}

// `bodyLimit` is the most bytes that a body may have, up to 100 MB. With `log` there is a line for every answer.
// `problem` gives the answer where the server has to make one itself: it gets the status, which stays as it is, and its
// name, such as 413 and `Content Too Large`; http.asked and http.mistake say more. `stopLimit` is how many seconds the requests that have started get when it stops.
// http.serve calls `ready` with its address, such as `http://127.0.0.1:8080`, once clients can connect, and prints that address when there is none. `ended` hears of the end of each
// answer from http.stream, with its status: http.asked and http.askedAt say which one it was and since when.
struct http.Settings { bodyLimit: int = 1048576, log: bool = false, problem: (fn(int, string): http.Response)? = none, stopLimit: int = 30, ready: (fn(string))? = none, ended: (fn(int, http.End))? = none // BODIES: folder: http.Folder? = none
}
// How an answer from http.stream has ended: Linux has taken all of it, which the client may not have yet, the client has left before that, or a mistake or a failure broke it off.
enum http.End { Whole, Left, Broken }

// A file that a form sent: `name` is that of the field and `file` that of the file, without folders. `type` is
// what the client says that it is. `size` is how many bytes it has, wherever they are. An http.Call sends the same, and needs no size.
struct http.Upload { name: string, file: string, type: string = "application/octet-stream", body: string = "", size: int = 0 // BODIES: path: string = ""
}
// Who is at the other end of a connection. Behind a proxy that is the proxy.
struct http.Client { address: string = "127.0.0.1", port: int = 0 }

// A mistake in a handler, with the place that the log has. A response that cannot be sent has none: then `file` is "", and `line` and `column` are 0.
struct http.Mistake { file: string, line: int, column: int = 0, message: string }

error http.CannotListen { address: string, problem: string }

fn http.text(body: string): http.Response { http.Response { body: body } }

fn http.json(body: string): http.Response { http.Response { type: "application/json", body: body } }

// Whether the server makes this answer while it sends it, as from http.stream or http.open. Then `ended` of the settings hears of its end.
fn http.isStream(response: http.Response): bool {
    let mut isStream = false // STREAM: isStream = @stream_is_asked(response)
    isStream
}

// Sends the client to another address, where it asks with GET.
fn http.redirect(to: string, status: int = 303): http.Response {
    match status {
        301 | 302 | 303 | 307 | 308 -> http.Response { status: status, headers: [http.Header { name: "Location", value: to }] }
        _ -> {
            @stop(@place(@word("")), @word("{status} is no status of a redirect. Use 301, 302, 303, 307 or 308."))
            http.Response { }
        }
    }
}

// The `head` of a request with these headers, for a test.
fn http.makeHead(headers: map<string, string>): string {
    let names = @scratch(256)
    @fill(names, 0, 256)
    @http_name_bytes(names)
    let mut head = ""
    for name, value in headers {
        if name == "" || !@http_is_name(names, @word(name) + 16, name.len) { @stop(@place(@word("")), @word("`{name}` cannot be the name of a header.")) }
        if @http_has_control(@word(value)) { @stop(@place(@word("")), @word("The header `{name}` has a new line or another control character in its value.")) }
        head += "{name}: {value}\r\n"
    }
    head
}

// Who sent the request that is being answered. Outside of a server, as in a test, it is this machine with the port 0.
fn http.client(): http.Client { // RELAYS: if @relay_is_one() { @net_stop("`http.client` is about a request, and this is a datagram: its `address` and `port` say who has sent it.") } // TALKS: if @talk_is_one() { @net_stop("`http.client` is about a request, and this is a connection of `net.serve`: `net.peer(connection)` says who that is.") } // TEST: if @get(29) != 0 && @load_shared(@get(29)) == 1 { return http.Client { address: @value(@copied_text(@get(29) + 24, @load(@get(29) + 16))), port: @load(@get(29) + 8) } } // ASYNC: if @get(21) == 1 { return http.Client {} }
    let mut task = @get(46)
    if task == @get(45) { return http.Client {} } // ASYNC: if @async_is_in_request() { task = @async_request() }
    // When the client has left, its connection may be that of somebody else by now.
    let place = if @load(task + 216) != 0 { task + 216 } else { @get(41) + @load(task + 136) * 128 + 88 }
    http.Client {
        address: "{@load_byte(place + 4)}.{@load_byte(place + 5)}.{@load_byte(place + 6)}.{@load_byte(place + 7)}"
        port: @load_byte(place + 2) * 256 + @load_byte(place + 3)
    }
}

// The request that is being answered, for the function in http.Settings { problem }, which does not get it. Where the
// server refused one before the handler, it has what is known for sure, and "" for all else: see @http_known.
fn http.asked(): http.Request { // ASYNC: if @async_is_in_request() { return @value(@load(@async_request() + 232)) } // ASYNC: if @get(21) == 1 { return http.Request { method: "", path: "" } }
    let task = @get(46)
    if task == @get(45) { return http.Request { method: "", path: "" } }
    @value(@load(task + 232))
}

// When the server had all of the request that is being answered, as time.microseconds counts. Outside of a server that is now.
// Only a program with this function writes it down: see `SINCE` below, and Library.php.
fn http.askedAt(): int { // ASYNC: if @async_is_in_request() { return @load(@async_request() + 240) } // ASYNC: if @get(21) == 1 { return @async_microseconds() }
    let task = @get(46)
    if task != @get(45) { return @load(task + 240) }
    let memory = @scratch(16)
    @call(228, 1, memory, 0)
    @load(memory) * 1000000 + @load(memory + 8) / 1000
}

// What went wrong in the handler, for the function in http.Settings { problem }. `none` when nothing did, as for a request that is
// refused, and outside of a server. Only a program with this function writes it down: see `MISTAKE` below and Library.php.
//
// The machine code that ends a mistake puts what it says at word 33 of the runtime too, and its length in word 34. That is for the
// whole worker, so the task takes a copy at once.
fn http.mistake(): http.Mistake? {
    let mut task = @get(46)
    // ASYNC: if @async_is_in_request() { task = @async_request() }
    if @get(33) == 0 || task == @get(45) || @load(task + 416) == 0 || @load(@load(task + 416) + 8) == 0 { return none }
    let said = @said_parts(@value(@load(task + 416)))
    http.Mistake { file: said[0], line: said[1].toInt() ?? 0, column: said[2].toInt() ?? 0, message: said[3] }
}

// What the client said in a header, or `none` when it is not there.
fn http.header(request: http.Request, name: string): string? { @value(@http_header(@word(request.head), @word(name))) }

// A cookie that the client sent back, as http.setCookie got it. What others have set with a `%` that says
// nothing is given as it came.
fn http.cookie(request: http.Request, name: string): string? {
    for part in (http.header(request, "Cookie") ?? "").split(";") {
        let cookie = part.trim()
        if cookie.startsWith(name + "=") {
            let sent = @part(@word(cookie), name.len + 1, cookie.len)
            let value = @url_decoded(sent + 16, @load(sent + 8), 0)
            return @value(if value == 0 { sent } else { value })
        }
    }
    none
}

// The header that gives the client a cookie for so many seconds, or takes it away with 0. No script
// can read it, other sites cannot send it along with their forms, and it never goes over plain HTTP
// but to this machine itself. The value can be any bytes: those that a cookie cannot have are sent as `%3B`.
fn http.setCookie(name: string, value: string, seconds: int): http.Header {
    let names = @scratch(256)
    @fill(names, 0, 256)
    @http_name_bytes(names)
    if name == "" || !@http_is_name(names, @word(name) + 16, name.len) { @stop(@place(@word("")), @word("`{name}` cannot be the name of a cookie. Use letters, digits, - and _.")) }
    let sent: string = @value(@http_cookie_value(@word(value)))
    http.Header { name: "Set-Cookie", value: "{name}={sent}; Max-Age={seconds}; Path=/; HttpOnly; Secure; SameSite=Lax" }
}

fn @http_cookie_value(text: int): int {
    let length = @load(text + 8)
    let new = @scratch(16 + length * 3)
    let mut to = new + 16
    for i in 0..length {
        let byte = @load_byte(text + 16 + i)
        // Not a space, `"`, `%`, `,`, `;` or `\`, and nothing that is no ASCII.
        if byte > 32 && byte < 127 && byte != 34 && byte != 37 && byte != 44 && byte != 59 && byte != 92 {
            @store_byte(to, byte)
            to += 1
        } else {
            @store_byte(to, 37)
            @store_byte(to + 1, @http_digit(byte / 16))
            @store_byte(to + 2, @http_digit(byte % 16))
            to += 3
        }
    }
    @store(new, 0)
    @store(new + 8, to - new - 16)
    new
}

// What comes after the `?`, by name: `page=2&q=a+b` is `["page": "2", "q": "a b"]`. The same
// form is in the body of a request that an HTML form sends. Of a name that is there twice
// the last counts.
fn http.values(text: string): map<string, string> {
    let mut values: map<string, string> = []
    for part in text.split("&") {
        if part == "" { continue }
        let from = @word(part) + 16
        let length = @find_byte(from, 61, part.len)
        let key: string = @value(@http_decode(from, length))
        values[key] = @value(@http_value(from, length, part.len))
    }
    values
}

// All values of one name, in their order: `["a", "b"]` for `tag` in `tag=a&page=2&tag=b`.
fn http.allValues(text: string, name: string): list<string> {
    let mut values: list<string> = []
    for part in text.split("&") {
        if part == "" { continue }
        let from = @word(part) + 16
        let length = @find_byte(from, 61, part.len)
        let key: string = @value(@http_decode(from, length))
        if key == name { values.push(@value(@http_value(from, length, part.len))) }
    }
    values
}

// What comes after the `=`, which may not be there.
fn @http_value(from: int, name: int, length: int): int {
    if name == length { @word("") } else { @http_decode(from + name + 1, length - name - 1) }
}

// A `+` is a space, and `%C3%A9` two bytes.
fn @http_decode(from: int, length: int): int { @url_decoded(from, length, 1) }

// The text fields of a form, in both of the ways that HTML has to send one. Of a name that is there twice
// the last counts. A part that is broken or never ends is left out.
fn http.fields(request: http.Request): map<string, string> {
    let mut fields: map<string, string> = []
    let type = @word(http.header(request, "Content-Type") ?? "application/x-www-form-urlencoded")
    if @http_is_type(type, @word("application/x-www-form-urlencoded")) { return http.values(request.body) }
    let body = @word(request.body)
    let mark = @http_mark(type)
    let mut at = @http_first_part(body, mark)
    let mut read = 0
    while at >= 0 {
        let end = @http_part_end(body, mark, at)
        if end < 0 { break }
        // The compiler does not see what the raw operations here use, so it is given back by hand.
        let scratch = @get(0)
        let part = @http_part(body + 16 + at, end - at)
        if part != 0 && @load(part + 8) == 0 {
            let start = at + @load(part + 24)
            let name: string = @value(@load(part))
            fields[name] = @value(@copied_text(body + 16 + start, end - start))
        }
        @release(scratch)
        // A few milliseconds: then others have their turn.
        read += end - at + 1000
        if read > 4194304 {
            @task_turn()
            read = 0
        }
        at = @http_next_part(body, mark, end)
    }
    fields
}

// The files of a form with `enctype="multipart/form-data"`, byte for byte as they were sent. A field for
// a file in which nobody chose one is left out.
fn http.uploads(request: http.Request): list<http.Upload> {
    let mut uploads: list<http.Upload> = [] // BODIES: let mut number = 0
    let body = @word(request.body)
    let mark = @http_mark(@word(http.header(request, "Content-Type") ?? ""))
    let mut at = @http_first_part(body, mark)
    let mut read = 0
    while at >= 0 {
        let end = @http_part_end(body, mark, at)
        if end < 0 { break }
        // The compiler does not see what the raw operations here use, so it is given back by hand.
        let scratch = @get(0)
        let part = @http_part(body + 16 + at, end - at)
        if part != 0 && @load(part + 8) != 0 && @load(@load(part + 8) + 8) != 0 {
            let start = at + @load(part + 24)
            let mut size = end - start // BODIES: let one = @bodies_upload(body, number) // BODIES: if one != 0 { size = @load(one + 8) }
            uploads.push(http.Upload {
                name: @value(@load(part)),
                file: @value(@load(part + 8)),
                type: @value(@load(part + 16)),
                body: @value(@copied_text(body + 16 + start, end - start)),
                size, // BODIES: path: @bodies_upload_path(one),
            }) // BODIES: number += 1
        }
        @release(scratch)
        read += end - at + 1000
        if read > 4194304 {
            @task_turn()
            read = 0
        }
        at = @http_next_part(body, mark, end)
    }
    // With `return` the compiler makes one copy of all the files, and without it two.
    return uploads
}

// Whether a Content-Type is this one, whatever comes after a `;`. The second is in small letters.
fn @http_is_type(type: int, wanted: int): bool { @http_starts_type(type + 16, @load(type + 8), wanted) }

fn @http_starts_type(from: int, length: int, wanted: int): bool {
    let size = @load(wanted + 8)
    if length < size || !@http_same(from, wanted, size) { return false }
    if length == size { return true }
    let next = @load_byte(from + size)
    next == 59 || @http_is_space(next)
}

// What stands between the parts of a body: a new line, `--` and the boundary. 0 when it is not in parts.
fn @http_mark(type: int): int {
    if !@http_is_type(type, @word("multipart/form-data")) { return 0 }
    let boundary = @http_parameter(type + 16, @load(type + 8), @word("boundary"))
    if boundary == 0 || @load(boundary + 8) == 0 { return 0 }
    @join(@word("\r\n--"), boundary)
}

// Where the first part starts, or -1. The new line before its mark may be missing, as the body starts there.
fn @http_first_part(body: int, mark: int): int {
    if mark == 0 { return -1 }
    let size = @load(mark + 8)
    if @load(body + 8) >= size && @equal(body + 16, mark + 18, size - 2) == 1 && @http_mark_ends(body, size - 2) {
        return @http_next_part(body, mark, -2)
    }
    let end = @http_part_end(body, mark, 0)
    if end < 0 { -1 } else { @http_next_part(body, mark, end) }
}

// Where the next part starts, after the mark that is here, or -1 after the last.
fn @http_next_part(body: int, mark: int, end: int): int {
    let after = end + @load(mark + 8)
    if @load_byte(body + 16 + after) == 45 { -1 } else { @http_after_spaces(body, after) + 2 }
}

// Where the part ends that starts here: at the next mark, or -1. Without a mark the body was cut off.
fn @http_part_end(body: int, mark: int, from: int): int {
    let length = @load(body + 8)
    let mut at = from
    while true {
        at = @find(body, mark, at)
        if at >= length { return -1 }
        // It may also be the start of something longer in a file.
        if @http_mark_ends(body, at + @load(mark + 8)) { return at }
        at += 2
    }
}

// After a mark comes a new line, or `--` when it is the last. RFC 2046 allows spaces and tabs before the new line.
fn @http_mark_ends(body: int, at: int): bool {
    let end = @http_after_spaces(body, at)
    if end + 2 > @load(body + 8) { return false }
    let first = @load_byte(body + 16 + end)
    let second = @load_byte(body + 17 + end)
    (first == 13 && second == 10) || (end == at && first == 45 && second == 45)
}

fn @http_after_spaces(body: int, from: int): int {
    let length = @load(body + 8)
    let mut at = from
    while at < length && @http_is_space(@load_byte(body + 16 + at)) { at += 1 }
    at
}

// What the lines at the start of a part say: 0 its name, 8 that of the file or 0 when it is none, 16 its type, 24
// where its value starts. Gives 0 when it has no name or something is wrong.
fn @http_part(from: int, length: int): int {
    let mut name = 0
    let mut file = 0
    let mut type = 0
    let mut at = 0
    while true {
        let size = @find_byte(from + at, 13, length - at)
        if at + size + 1 >= length || @load_byte(from + at + size + 1) != 10 { return 0 }
        if size == 0 { break }
        let line = from + at
        let colon = @find_byte(line, 58, size)
        // One without a colon says nothing, whatever it starts with.
        if colon == size {
            at += size + 2
            continue
        }
        if colon == 19 && name == 0 && @http_same(line, @word("content-disposition"), 19) {
            name = @http_parameter(line, size, @word("name"))
            file = @http_parameter(line, size, @word("filename"))
        } else if colon == 12 && type == 0 && @http_same(line, @word("content-type"), 12) {
            type = @trim(@copied_text(line + 13, @find_byte(line + 13, 59, size - 13)))
        }
        at += size + 2
    }
    if name == 0 { return 0 }
    if file != 0 { file = @http_last_name(file) }
    // A type is a header, and those are text.
    if type == 0 || @load(type + 8) == 0 || !@is_text(type) { type = @word("application/octet-stream") }
    let part = @scratch(32)
    @store(part, name)
    @store(part + 8, file)
    @store(part + 16, type)
    @store(part + 24, at + 2)
    part
}

// The name of a file without the folders before it, as some clients send those. What is a folder itself has no name.
fn @http_last_name(file: int): int {
    let length = @load(file + 8)
    let mut start = length
    while start > 0 && @load_byte(file + 15 + start) != 47 && @load_byte(file + 15 + start) != 92 { start -= 1 }
    let name = @part(file, start, length)
    let isFolder = length - start < 3 && @equal(name + 16, @word("..") + 16, length - start) == 1
    if isFolder { @word("") } else { name }
}

// `b` for `name` in a line such as `form-data; name="b"; filename="c"`, or 0. In quotes, `\"` is a quote and `\\` a `\`.
fn @http_parameter(from: int, length: int, name: int): int {
    let mut at = @find_byte(from, 59, length)
    while at < length {
        at += 1
        while at < length && @http_is_space(@load_byte(from + at)) { at += 1 }
        let start = at
        while at < length && @load_byte(from + at) != 61 && @load_byte(from + at) != 59 { at += 1 }
        if at == length || @load_byte(from + at) == 59 { continue }
        let isIt = at - start == @load(name + 8) && @http_same(from + start, name, at - start)
        at += 1
        let first = at
        if at < length && @load_byte(from + at) == 34 {
            at += 1
            while at < length && @load_byte(from + at) != 34 { at += if @http_is_escape(from, at, length) { 2 } else { 1 } }
            if at >= length { return 0 }
            if isIt { return @http_unquoted(from, first + 1, at) }
            at += @find_byte(from + at, 59, length - at)
        } else {
            at += @find_byte(from + at, 59, length - at)
            if isIt { return @trim(@copied_text(from + first, at - first)) }
        }
    }
    0
}

fn @http_is_escape(from: int, at: int, length: int): bool {
    if @load_byte(from + at) != 92 || at + 1 >= length { return false }
    let next = @load_byte(from + at + 1)
    next == 34 || next == 92
}

fn @http_unquoted(from: int, start: int, end: int): int {
    let text = @scratch(16 + end - start)
    let mut to = text + 16
    let mut at = start
    while at < end {
        if @http_is_escape(from, at, end) { at += 1 }
        @store_byte(to, @load_byte(from + at))
        to += 1
        at += 1
    }
    @store(text, 0)
    @store(text + 8, to - text - 16)
    text
}

// Answers requests until it is told to stop, with Ctrl+C or a TERM signal.
fn http.serve(address: string, handle: fn(http.Request): http.Response, settings: http.Settings = http.Settings {}) fails http.CannotListen { @http_serve(address, @word(handle), settings)? }

fn @http_serve(address: string, handle: int, settings: http.Settings) fails http.CannotListen { // ASYNC: @async_is_no_server() // ASYNC: @async_end()
    @http_check(settings)
    let place = @http_address(@word(address))
    if place < 0 { fail http.CannotListen { address: address, problem: "write it like 127.0.0.1:8080" } }
    let given = @http_given(place)
    if given < 0 { fail http.CannotListen { address: address, problem: "a new version has to serve on the address of the old one. To change that, stop the server and start it again" } }
    let listener = if given > 0 { given } else { @http_listen(place) }
    // The old version may have been built by a Pep that did not do this.
    if given > 0 { @in_segments(given, place / 65536 / 16777216) }
    if listener == -98 { fail http.CannotListen { address: address, problem: "something else uses this port" } }
    if listener == -13 { fail http.CannotListen { address: address, problem: "ports below 1024 need more rights" } }
    if listener < 0 { fail http.CannotListen { address: address, problem: "Linux refused it, with error {-listener}" } }
    let memory = @scratch(32)
    @store(memory + 16, 16)
    // getsockname: for the port 0 Linux has taken a free one.
    @call(51, listener, memory, memory + 16)
    let open = "http://" + address.slice(0, address.lastIndexOf(":") ?? 0) + ":{@load_byte(memory + 2) * 256 + @load_byte(memory + 3)}" // READY: if settings.ready == none {
    print("Listening on {open}") // READY: }
    if let ready = settings.ready { ready(open) } // ASYNC: @async_finish()
    @http_watch(listener, handle, settings, if given > 0 { @call(110, 0, 0, 0) } else { 0 })
}

// The same for http.serve and http.start.
fn @http_check(settings: http.Settings) { // BODIES: @bodies_check(settings)
    if settings.bodyLimit < 0 || settings.bodyLimit > 104857600 { // BODIES: if !@bodies_fit(settings) {
        // BODIES: if settings.folder != none { @stop(@place(@word("")), @word("With a folder the bodyLimit of a server can be 1 to 1099511627776 bytes, which is 1 TB. This one is {settings.bodyLimit}.")) }
        @stop(@place(@word("")), @word("The bodyLimit of a server can be 0 to 104857600 bytes, which is 100 MB. This one is {settings.bodyLimit}.")) // BODIES: }
    }
    if settings.stopLimit < 1 || settings.stopLimit > 3600 {
        @stop(@place(@word("")), @word("The stopLimit of a server can be 1 to 3600 seconds. This one is {settings.stopLimit}."))
    }
}

// 127.0.0.1:8080 as one number, or -1.
fn @http_address(text: int): int {
    let from = text + 16
    let length = @load(text + 8)
    let colon = @find_byte(from, 58, length)
    if colon == length || length - colon > 6 { return -1 }
    let port = @http_number(from + colon + 1, length - colon - 1)
    if port < 0 || port > 65535 { return -1 }
    if colon == 9 && @equal(from, @word("localhost") + 16, 9) == 1 { return 2130706433 * 65536 + port }
    let mut ip = 0
    let mut at = 0
    for i in 0..4 {
        // Too few parts.
        if at > colon { return -1 }
        let part = if i == 3 { colon - at } else { @find_byte(from + at, 46, colon - at) }
        let number = @http_number(from + at, part)
        if number < 0 || number > 255 || part > 3 { return -1 }
        ip = ip * 256 + number
        at += part + 1
    }
    if at != colon + 1 { return -1 }
    ip * 65536 + port
}

// Digits only, and not so many that the number could be too large. Or -1.
fn @http_number(from: int, length: int): int {
    if length < 1 || length > 15 { return -1 }
    let mut number = 0
    for i in 0..length {
        let digit = @load_byte(from + i) - 48
        if digit < 0 || digit > 9 { return -1 }
        number = number * 10 + digit
    }
    number
}

fn @http_listen(place: int): int {
    let memory = @scratch(32)
    // socket: IPv4, a stream, not blocking, closed in programs that this one starts.
    let listener = @call(41, 2, 526337, 0)
    if listener < 0 { return listener }
    @store(memory, 1)
    // SO_REUSEADDR: a port that this program had a moment ago is free.
    @syscall(54, listener, 1, 2, memory, 4, 0)
    let port = place % 65536
    let ip = place / 65536
    @in_segments(listener, ip / 16777216)
    @store(memory, 2)
    @store_byte(memory + 2, port / 256)
    @store_byte(memory + 3, port % 256)
    @store_byte(memory + 4, ip / 16777216)
    @store_byte(memory + 5, ip / 65536 % 256)
    @store_byte(memory + 6, ip / 256 % 256)
    @store_byte(memory + 7, ip % 256)
    @store(memory + 8, 0)
    let bound = @call(49, listener, memory, 16)
    let result = if bound < 0 { bound } else { @call(50, listener, 4096, 0) }
    if result < 0 {
        @call(3, listener, 0, 0)
        return result
    }
    listener
}

// How many processors this program may use.
fn @http_processors(memory: int): int {
    let size = @call(204, 0, 128, memory)
    let mut count = 0
    for i in 0..size {
        let mut bits = @load_byte(memory + i)
        while bits > 0 {
            count += bits % 2
            bits /= 2
        }
    }
    if count < 1 { 1 } else { count }
}

fn @http_worker(listener: int, handle: int, settings: http.Settings, memory: int, counts: int, number: int, workers: int): int {
    let parent = @call(39, 0, 0, 0)
    let id = @call(57, 0, 0, 0)
    // Below 0 is what Linux says when it has no process: then there is none, and never a number that `kill` would read as a group.
    if id != 0 { return if id < 0 { 0 } else { id } }
    // The new process. It ends with the one that watches, which may have happened already.
    @call(157, 1, 15, 0)
    if @call(110, 0, 0, 0) != parent { @call(231, 1, 0, 0) }
    // So that connections to a database that were opened before are not taken for its own.
    @set(59, @call(39, 0, 0, 0))
    // Of the signals it waits for USR1, USR2 and TERM; Ctrl+C is for the one that watches.
    @store(memory, 18944)
    let signals = @syscall(289, -1, memory, 8, 526336, 0, 0) // SERVED: if @load(PROGRAM + 1128) != 0 { // SERVED: @served_work(settings.stopLimit, signals, number, workers, parent) // SERVED: @flush() // SERVED: @call(231, 0, 0, 0) // SERVED: } 
    @http_work(listener, handle, settings, signals, counts, number, workers, parent)
    @flush()
    @call(231, 0, 0, 0)
    0
}

// A worker
//
// Its state, by the place in bytes: 0 the epoll file, 8 the listener, 16 the
// handler, 24 room for events, 32 room to read into, 40 what is to be sent and
// 48 how long that is, 56 the files, 64 how many are open, 72 the time in
// seconds, 80 the highest file so far, 88 whether it accepts, 96 whether it is
// stopping, 104 the signals, 112 the largest body, 120 the lines of the log that
// are not written yet, or 0 without a log, and 128 how long they are, 136 the room
// for an incomplete request, 144 how many connections each worker has, 64 bytes for
// each in memory that all of them see, 152 which one this is and 160 how many there
// are, 168 until when it leaves new connections to the others, or 0, and 176 whether
// it has done so, 184 the number of the next task, from 1 on, that may have memory to
// give back, or 0.
//
// About the request it looks at: 200 how long the method is, 208 where the
// target is and 216 how long, 224 the length up to the body, 232 of the body,
// 240 whether the connection stays, 248 whether the client waits for a go, 256
// the minor version, 264 how many hosts, 272 whether the length was given, 280
// the length of all when that is known, 288 where it starts, 296 when the room to read
// into or for answers last had much in it, or 0, 360 whether its body
// is in chunks, and from 304 on how far those are: see @http_chunks. 368 is the
// status of the last answer, and 376 when that was there, in microseconds, or 0
// when other things came after it.
//
// 400 is where the settings are when the program gives the answers for problems, or 0, and 408 a task that is kept for those
// when there are no others left. 416 is where the data ends that a refused request is in.
//
// 472 is whether it has begun to close idle connections, as it stops, 480 the process that says when to stop, or 0 when
// anybody can, 488 when it looks at those next, in microseconds, or 0, 496 when stopping is over for good, in microseconds too, and 504 how many seconds it may take. The place of the
// listener is -1 once that is closed. A program with several listeners has one of these for each: see served.pep, which has the words from 2472 on.
//
// 384 is how far the date is ahead of the clock of the time limits, in nanoseconds, and 392 when it has its next second.
//
// From 512 on is the date as text, from 560 the same for the log, from 1024 room for what Linux reads and
// writes, and from 2048 on which bytes a name can have.
//
// What the task of a request knows: 136 the file of its connection, 144 whether
// that stays, or 2 when the head of its stream has told the client so, 152 the minor version, 200 how long its body is, 208 whether it has
// waited, 216 the address of the client once that has left, or 0, 224 the status with which
// a request is refused that cannot be read, 232 the request for http.asked, 240 the time for http.askedAt, 248 the functions of http.ended, 416 a text for http.mistake or 0, 496 how many files and locks
// it has that are open: see @http_held_over, 504 whether what it writes to stays open for its stream, 1120 the state of its listener in a program with served.pep. What is in between is for mysql.pep.
//
// A connection has 128 bytes, at the number of its file: 0 whether it is open, 8
// what was read of an incomplete request and 16 how much, 24 what is left to
// send, 32 from where and 40 how much, 48 when its time is over, 56 what comes
// after sending: 0 the next request, 1 closing, 2 closing once the client has,
// 64 the task that works on a request, 72 whether it is not listened to meanwhile,
// 80 whether the client was told to go on with the request that is incomplete, 88
// the address of the client as Linux writes it: two bytes for its kind, two for the
// port and four for the address, 96 one more than the number of the file that comes after what is left to send, or 0, 104 how
// far that is sent and 112 how long it is, 120 whether it ever had a request, or 2
// when it was idle and is about to be closed, as the server stops.
//
// Answers leave in the order of their requests, so there is one way out: @http_send.
// It adds to what is left to send, when there is some, and only @http_send_rest,
// which sends that, writes to a connection besides it.
//
// What was read of an incomplete request has 64 bytes before it: 0 the length of
// all when that is known, and from 8 on how far its chunks are.

fn @http_work(listener: int, handle: int, settings: http.Settings, signals: int, counts: int, number: int, workers: int, parent: int) {
    let s = @map_memory(8192)
    @store(s + 8, listener)
    @store(s + 16, handle)
    @store(s + 24, @map_memory(8192))
    @store(s + 32, @map_memory(1114112))
    @store(s + 40, @map_memory(4294967296))
    @store(s + 56, @map_memory(8388608))
    @store(s + 104, signals)
    @store(s + 112, settings.bodyLimit)
    // The head, the body, and always some more to read into, for the lines between chunks.
    @store(s + 136, settings.bodyLimit + 131072) // BODIES: @bodies_start(s, settings)
    @store(s + 144, counts)
    @store(s + 152, number)
    @store(s + 160, workers)
    @store(s + 480, parent)
    // MISTAKE: @set(33, @map_memory(4096))
    // FILES: @set(35, 1) // STREAM: @set(35, 1)
    // Beside a program it is killed two seconds after it was told to stop, and has to be done with its own end before that.
    @store(s + 504, if parent == 0 && settings.stopLimit > 1 { 1 } else { settings.stopLimit })
    // The one before it may have ended with some.
    @http_count(s, 0)
    if settings.log { @store(s + 120, @map_memory(4096)) }
    @http_name_bytes(s + 2048)
    let epoll = @call(291, 524288, 0, 0)
    if epoll < 0 || signals < 0 {
        // A worker that cannot hear of connections or of signals ends, and the one that watches starts another a moment later.
        print("A worker cannot start: Linux gives it no file to wait with. Too many files may be open.")
        @flush()
        @call(231, 1, 0, 0)
    }
    @store(s, epoll)
    @set(40, epoll)
    @set(41, @load(s + 56))
    @set(42, @map_memory(32768)) // TALKS: @set(42, @map_memory(262144)) // STREAM: @set(42, @map_memory(262144))
    // STREAM: if settings.ended != none { @store(s + 2328, @word(settings)) } // ENDED: @store(s + 2336, @map_memory(524288))
    if settings.problem != none {
        @store(s + 400, @word(settings))
        @store(s + 408, @task_take())
    }
    @http_accepting(s, 1)
    @http_events(s, 1, signals, 1)
    @http_tick(s)
    @set(60, 0)
    while true { // STREAM: if @load(s + 2304) != 0 { @stream_flush(s) }
        @flush()
        if @load(s + 128) != 0 { @http_write_log(s) }
        // At most a second, and not at all when a task only let others go first.
        let mut time = if @get(57) != 0 || @load(s + 184) != 0 { 0 } else if @load(s + 168) != 0 { 1 } else if @load(s + 96) == 1 { if @load(s + 488) != 0 { 5 } else { 100 } } else { 1000 } // ASYNC: time = @limit_wait(time)
        let count = @syscall(232, epoll, @load(s + 24), 256, time, 0, 0)
        @http_tick(s)
        @store(s + 376, 0)
        if @load(s + 168) != 0 && @load(s + 96) == 0 && @http_microseconds(s) >= @load(s + 168) {
            // The other workers had their chance.
            @store(s + 168, 0)
            @store(s + 176, 1)
            @http_accepting(s, 1)
        }
        for i in 0..count {
            let event = @load(s + 24) + i * 12
            let socket = @load(event + 4)
            if socket == @load(s + 8) {
                // Few at once, for the others to get theirs. A round with much to do takes more, or new
                // connections would wait for long.
                @http_accept(s, 1 + count / 16)
            } else if socket == signals {
                @http_stop(s) // STOPPING: if @load(s + 96) == 1 && @get(23) == 0 { @http_wake(s) }
            } else if @load(@http_connection(s, socket)) == 2 { // WAIT: if @shared_is_bell(socket) { @shared_ring() }
                @http_waited(s, socket)
            } else {
                @http_ready(s, socket, @and(@load(event), 4294967295))
            }
        }
        // Tasks that others have made ready, such as one that waited for a free connection to the database.
        // Only those that are ready now: one that is ready again after its turn comes after the next events.
        let mut next = @get(57)
        @set(57, 0)
        while next != 0 {
            let task = next
            next = @load(task + 128)
            @http_resume(s, task, 1)
        }
        // ASYNC: if @limit_is_due() { @http_limits(s) }
        if @load(s + 184) != 0 { @http_rest_task(s) }
        if @load(s + 96) == 1 && @http_is_over(s) { // BODIES: @bodies_stop(s)
            if @load(s + 128) != 0 { @http_write_log(s) }
            return
        }
    }
}

// epoll_ctl: 1 adds, 2 removes, 3 changes. Events: 1 to read, 4 to write, and
// 2^28 for the listener, so that one new connection wakes one worker.
fn @http_events(s: int, what: int, socket: int, events: int) {
    let memory = s + 1024
    @store(memory, events)
    @store(memory + 4, socket)
    @syscall(233, @load(s), what, socket, memory, 0, 0)
}

// Tasks whose wait is over: see @limit_arm.
fn @http_limits(s: int) {
    // ASYNC: let mut i = @limit_next(0)
    // ASYNC: while i >= 0 {
    // ASYNC: @http_resume(s, @load(@get(42) + i * 8), 0)
    // ASYNC: i = @limit_next(i + 1)
    // ASYNC: }
}

fn @http_accepting(s: int, on: int) { // TALKS: if on == 1 && @talk_is_full(s) { return }
    if @load(s + 88) == on { return }
    @store(s + 88, on)
    @http_events(s, if on == 1 { 1 } else { 2 }, @load(s + 8), 268435457)
}

fn @http_connection(s: int, socket: int): int { @load(s + 56) + socket * 128 }

// In every round: the date when it has a new second, and once a second the connections whose time is over.
fn @http_tick(s: int) {
    let memory = s + 1024
    // The clock that only goes forward. The date changes its second at another moment than this one.
    @call(228, 1, memory, 0)
    let now = @load(memory)
    let time = now * 1000000000 + @load(memory + 8)
    if now == @load(s + 72) {
        if time >= @load(s + 392) { @http_write_date(s, time) }
        return
    }
    @store(s + 72, now)
    @set(56, now)
    @store(s + 384, @http_from_clock_to_date(memory))
    @http_write_date(s, time)
    for socket in 0..@load(s + 80) + 1 {
        let c = @http_connection(s, socket) // SERVED: if !@served_has(s, socket) { continue }
        if @load(c) == 1 && @load(c + 48) < now { @http_close(s, socket) }
    }
    for i in 0..@get(43) {
        let task = @load(@get(42) + i * 8)
        if @load(task + 88) == 2 && @load(task + 96) < now { @http_resume(s, task, 0) }
    }
    @http_rest(s, now) // RELAYS: @relays_tick(s, now)
    if @load(s + 96) == 0 { @http_accepting(s, 1) }
}

// How many nanoseconds the date is ahead of the clock that only goes forward. That changes when somebody sets the date.
// The coarse kinds of both, 5 and 6, stand still for a few milliseconds and then move together, so what is read of the
// date between two equal times of the other one belongs to that.
fn @http_from_clock_to_date(memory: int): int {
    while true {
        @call(228, 6, memory, 0)
        @call(228, 5, memory + 16, 0)
        @call(228, 6, memory + 32, 0)
        if @load(memory) == @load(memory + 32) && @load(memory + 8) == @load(memory + 40) { break }
    }
    (@load(memory + 16) - @load(memory)) * 1000000000 + @load(memory + 24) - @load(memory + 8)
}

// The date at this time, and until when it is right.
fn @http_write_date(s: int, time: int) {
    let date = time + @load(s + 384)
    @store(s + 392, time + 1000000000 - date % 1000000000)
    let month = @http_date(s + 512, date / 1000000000)
    if @load(s + 120) == 0 { return }
    // From `Fri, 25 Dec 2026 05:06:07 GMT` to `2026-12-25T05:06:07Z`.
    let text = s + 560
    @copy(text, s + 524, 4)
    @store_byte(text + 4, 45)
    @http_two(text + 5, month + 1)
    @store_byte(text + 7, 45)
    @copy(text + 8, s + 517, 2)
    @store_byte(text + 10, 84)
    @copy(text + 11, s + 529, 8)
    @store_byte(text + 19, 90)
}

// Gives back to Linux what nobody has used for 3 seconds. The task that was over last is the first to be used
// again, so under a steady load the same few stay in use, and only what a peak has left behind comes to rest.
fn @http_rest(s: int, now: int) {
    @store(s + 184, 1)
    if @load(s + 296) != 0 && @load(s + 296) + 3 < now {
        @store(s + 296, 0)
        @forget(@load(s + 32), 1114112)
        @forget(@load(s + 40), 4194304)
    }
    if @get(12) != 0 { @guarded(@get(12), now) }
}

// The next task that has rested. One in each round of the loop, as Linux needs up to a millisecond for it.
fn @http_rest_task(s: int) {
    for i in @load(s + 184) - 1..@get(43) {
        let task = @load(@get(42) + i * 8)
        if @load(task + 88) == 0 && @load(task + 56) != 0 && @load(task + 56) + 3 < @load(s + 72) {
            @task_rest(task)
            @store(s + 184, i + 2)
            return
        }
    }
    @store(s + 184, 0)
}

// Linux wakes the worker that has waited for the listener longest. A worker that got a connection goes to the
// end of that row by leaving and coming back, so they take turns, and one that is busy is passed over.
//
// Of many at the same time, those that are awake first would still take most. So a worker with more than its
// share leaves them to the others for a millisecond, and then takes what is still there, as they may be busy.
fn @http_accept(s: int, most: int) {
    if @load(s + 8) < 0 { return }
    for i in 0..most {
        if @load(s + 176) == 0 && @load(s + 96) == 0 && @http_has_its_share(s) {
            @http_accepting(s, 0)
            @store(s + 168, @http_microseconds(s) + 1000)
            return
        } // TALKS: if @talk_is_full(s) { // TALKS: @http_accepting(s, 0) // TALKS: return } 
        let socket = @http_take(s)
        if socket < 0 {
            // No files left: no new connections until some have closed. Asking again at once would never end.
            if socket == -24 || socket == -23 { @http_accepting(s, 0) }
            return
        }
    }
    @store(s + 176, 0)
    if @load(s + 160) > 1 {
        @http_accepting(s, 0)
        @http_accepting(s, 1)
    }
}

// The next connection that waits, or an error of Linux.
fn @http_take(s: int): int { // TALKS: if @load(s + 2480) == 1 { return @talk_take(s) }
    // accept4: not blocking, closed in programs that this one starts. It writes who it is, in 16 bytes.
    let memory = s + 1024
    @store(memory + 16, 16)
    let socket = @syscall(288, @load(s + 8), memory, memory + 16, 526336, 0, 0)
    if socket < 0 { return socket }
    if socket > 65535 {
        @call(3, socket, 0, 0)
        return -24
    }
    let c = @http_connection(s, socket)
    @store(c, 1)
    @store(c + 88, @load(memory)) // SERVED: @served_owns(s, socket)
    @store(memory, 1)
    // TCP_NODELAY: an answer goes out whole, and never waits for more.
    @syscall(54, socket, 6, 1, memory, 4, 0)
    @store(c + 48, @load(s + 72) + 30)
    @http_count(s, 1)
    if socket > @load(s + 80) { @store(s + 80, socket) }
    @http_events(s, 1, socket, 1)
    socket
}
// How many connections are open, also for the other workers to see.
fn @http_count(s: int, change: int) {
    let open = @load(s + 64) + change
    @store(s + 64, open)
    @store(@load(s + 144) + @load(s + 152) * 64, open) // TALKS: if change < 0 && @load(s + 2488) != 0 && @load(s + 96) == 0 && @load(s + 168) == 0 { @http_accepting(s, 1) }
}

// Whether this worker has a quarter more connections than the average of all, and some.
fn @http_has_its_share(s: int): bool {
    let counts = @load(s + 144)
    let workers = @load(s + 160)
    let mut all = 0
    for i in 0..workers { all += @load(counts + i * 64) }
    @load(s + 64) * workers * 4 > all * 5 + workers * 16
}

fn @http_close(s: int, socket: int) {
    let c = @http_connection(s, socket)
    @http_forget_input(s, c)
    @http_forget_output(c)
    // A task that still works for this client may ask who it was.
    if @load(c + 64) != 0 { @store(@load(c + 64) + 216, @load(c + 88)) } // STREAM: if @load(c + 64) != 0 { @stream_left(@load(c + 64)) } // BODIES: @bodies_left(s, socket)
    // FILES: if @load(c + 96) != 0 { @files_close(@load(c + 96) - 1) }
    @fill(c, 0, 128)
    // This takes it out of epoll as well.
    @call(3, socket, 0, 0)
    @http_count(s, -1)
}

fn @http_forget_input(s: int, c: int) {
    if @load(c + 8) != 0 { @call(11, @load(c + 8), @load(s + 136) + 64, 0) }
    @store(c + 8, 0)
    @store(c + 16, 0)
}

fn @http_forget_output(c: int) {
    if @load(c + 24) != 0 { @call(11, @load(c + 24), @load(c + 32) + @load(c + 40), 0) }
    @store(c + 24, 0)
}

// Stopping
//
// Linux throws away connections that wait at a socket when the last process closes it, and cannot be told to only take no
// more. So the worker has Linux drop the first packet of new ones, goes on for a moment, takes those that are left and
// closes the socket then. Who was dropped tries again after a second, and is refused or gets the server that is there by
// then. When a new version takes over, that has the same socket, and this one only leaves it.
//
// In that moment each answer says that it is the last of its connection, so a client that asks often hears that in time.
// What is idle after it is closed. A client that asks right then gets no answer at all, and never a part of one.
fn @http_stop(s: int) {
    let memory = s + 1024
    while @call(0, @load(s + 104), memory, 128) == 128 {
        let signal = @and(@load(memory), 4294967295)
        let sender = @and(@load(memory + 12), 4294967295)
        let boss = @load(s + 480)
        // Others send TERM to all processes of the server, and the one that watches says then what to do.
        if @load(s + 96) == 1 || (boss != 0 && (if signal == 15 { @call(110, 0, 0, 0) == boss } else { sender != boss })) { continue }
        @store(s + 96, 1)
        @store(s + 168, 0)
        @store(s + 496, @http_microseconds(s) + @load(s + 504) * 1000000)
        // A server beside a program has only clients on this machine, whose packets are never on their way.
        @store(s + 488, @http_microseconds(s) + if boss == 0 { 0 } else { 200000 })
        if signal == 10 { @http_leave(s) } else { @http_drop_new(s) } // SERVED: @served_stop(s, signal) // RELAYS: @relays_stop()
    }
}

// A filter that passes over packets with SYN and without ACK, which begin a connection: load the byte 13 of the packet,
// keep the two bits, compare, and take none or all of it.
fn @http_drop_new(s: int) {
    let memory = s + 1024
    @store(memory, 5)
    @store(memory + 8, memory + 16)
    @store(memory + 16, 13 * 4294967296 + 48)
    @store(memory + 24, 18 * 4294967296 + 84)
    @store(memory + 32, 2 * 4294967296 + 16777237)
    @store(memory + 40, 6)
    @store(memory + 48, -4294967290)
    // SO_ATTACH_FILTER
    @syscall(54, @load(s + 8), 1, 26, memory, 16, 0)
}

// Takes all connections that wait, and then none any more. False when there are no files for them now.
fn @http_leave(s: int): bool {
    if @load(s + 8) < 0 { return true }
    // First, or Linux could still wake this worker for one that comes after it has looked.
    @http_accepting(s, 0)
    while true {
        let socket = @http_take(s)
        if socket == -24 || socket == -23 { return false }
        // Interrupted, or the client has left already.
        if socket < 0 && socket != -4 && socket != -103 { break }
    }
    @call(3, @load(s + 8), 0, 0)
    @store(s + 8, -1)
    true
}

// While it stops, in every round: whether nothing is left to do, or no time.
fn @http_is_over(s: int): bool {
    if @load(s + 488) != 0 && @http_microseconds(s) >= @load(s + 488) && @http_leave(s) {
        // Twice, half a second apart. Who has just come is about to ask, so the first time is not for those.
        let isLast = @load(s + 472) == 1 || @load(s + 480) == 0
        @store(s + 472, 1)
        @store(s + 488, if isLast { 0 } else { @http_microseconds(s) + 500000 })
        for socket in 0..@load(s + 80) + 1 {
            let c = @http_connection(s, socket)
            if @load(c) != 1 { continue } // SERVED: if !@served_has(s, socket) { continue }
            if @http_is_idle(c) {
                if isLast || @load(c + 120) == 1 { @http_dismiss(s, c, socket, isLast) }
            } else if isLast && @load(c + 120) == 2 { @http_close(s, socket) }
        }
    }
    if @http_microseconds(s) >= @load(s + 496) {
        print("The time to stop is over, and not all requests were finished.")
        return true
    }
    if @load(s + 488) != 0 || @load(s + 64) != 0 || @get(57) != 0 { return false } // RELAYS: if @load(@datagrams() + 96) != 0 { return false }
    // Those whose client has left are finished too.
    for i in 0..@get(43) { if @load(@load(@get(42) + i * 8) + 88) == 2 { return false } }
    true
}

fn @http_is_idle(c: int): bool { // BODIES: if @bodies_is_coming(c) { return false } // FILES: if @load(c + 96) != 0 { return false }
    @load(c + 8) == 0 && @load(c + 24) == 0 && @load(c + 56) == 0 && @load(c + 64) == 0
}

// Closes an idle connection while the server stops, unless a request has just come.
fn @http_dismiss(s: int, c: int, socket: int, isNow: bool) {
    // recvfrom: looks without taking, and without waiting.
    let count = @syscall(45, socket, s + 1024, 1, 66, 0, 0)
    if count > 0 { return }
    if count != -11 || isNow {
        @http_close(s, socket)
        return
    }
    // In two steps: a request that is on its way now would else be answered with an error of the connection.
    @store(c + 56, 2)
    @store(c + 120, 2)
    @call(48, socket, 1, 0)
    @store(c + 48, @load(s + 72) + 1)
}
fn @http_ready(s: int, socket: int, events: int) {
    let c = @http_connection(s, socket) // DATAGRAMS: if @load(c) == 4 { // DATAGRAMS: @datagram_ready(s, @load(c + 8), events) // DATAGRAMS: return } 
    // It may have been closed a moment ago, for another event.
    if @load(c) == 0 { return } // SOCKETS: if @load(c + 64) != 0 && @socket_ready(s, c, socket, events) { return }
    // Also while a task works: the answers before its own need not wait for it.
    if @load(c + 24) != 0 {
        @http_send_rest(s, c, socket)
        return
    }
    // The same for a file. When that was the last of it, the next requests may be at work by now, or wait for room themselves. This event says
    // nothing about those.
    // FILES: if @load(c + 96) != 0 {
    // FILES: @http_send_rest(s, c, socket)
    // FILES: return
    // FILES: }
    // OPEN: if @load(c + 64) != 0 && @open_is_left(s, @load(c + 64), socket) { // OPEN: @http_close(s, socket) // OPEN: return }
    if @load(c + 64) != 0 {
        // Its request is not answered yet. When the client is gone, nobody wants the answer any more;
        // else there is the next request already, and Linux would say so again and again.
        if @and(events, 24) != 0 {
            @http_close(s, socket)
        } else {
            @store(c + 72, 1)
            @http_events(s, 3, socket, 0)
        }
        return
    }
    @http_read(s, c, socket)
}

fn @http_read(s: int, c: int, socket: int) { // BODIES: if @load(s + 2400) != 0 && @bodies_of(socket) != 0 { @bodies_read(s, c, socket, @bodies_of(socket)) // BODIES: return } 
    let before = @load(c + 16)
    let kept = @load(c + 8)
    // An incomplete request has room for the largest that is accepted, so this is never full. Not more
    // than a part of something large at once, as others wait.
    let data = if kept == 0 { @load(s + 32) } else { kept + 64 }
    let room = @load(s + 136) - before
    let count = @call(0, socket, data + before, if room < 1114112 { room } else { 1114112 })
    if count == -11 || count == -4 { return }
    if count < 1 {
        @http_close(s, socket)
        return
    }
    // After a refusal the client may still be sending. Closing now would lose the refusal on its way.
    if @load(c + 56) == 2 {
        if count > 262144 { @store(s + 296, @load(s + 72)) }
        return
    }
    let total = before + count
    if kept != 0 && @load(kept + 32) != 0 {
        @http_chunks(s, kept + 8, data, total)
        if @http_wants_chunks(kept + 8) {
            @store(c + 16, @load(kept + 48))
            return
        }
    } else if kept != 0 {
        // Looking at it again costs time, so only when that can change something.
        let whole = @load(kept)
        if whole > total || (whole == 0 && total < 65536 && @http_head_ends(data, before, total) == 0) {
            @store(c + 16, total)
            return
        }
    }
    @http_process(s, c, socket, data, total) // BODIES: if @load(s + 2400) != 0 { @bodies_go_on(s, c, socket) }
}

// Whether an empty line came with what is new. Also one that ends wrong, so that it is refused now and not later.
fn @http_head_ends(data: int, before: int, total: int): int {
    let mut at = if before > 3 { before - 3 } else { 0 }
    while at < total {
        at += @find_byte(data + at, 10, total - at)
        if at + 1 < total && @load_byte(data + at + 1) == 10 { return 1 }
        if at + 2 < total && @load_byte(data + at + 1) == 13 && @load_byte(data + at + 2) == 10 { return 1 }
        at += 1
    }
    0
}

// Answers all complete requests in the data, and keeps the rest.
fn @http_process(s: int, c: int, socket: int, data: int, length: int) {
    let mut total = length
    let mut at = 0
    let mut sent = 1
    @store(s + 280, 0)
    // What is known of the chunks of a request that was incomplete, or that there are none so far.
    if data == @load(c + 8) + 64 { @copy(s + 304, data - 56, 56) } else { @store(s + 328, 0) }
    while at < total && sent == 1 && @load(c + 56) == 0 && @load(c + 64) == 0 {
        let size = @http_parse(s, data + at, total - at)
        if size == 0 { // BODIES: if @load(s + 2440) == 1 { // BODIES: @bodies_begin(s, c, socket, data + at, total - at) // BODIES: at = total // BODIES: break } 
            // Chunks that were read are shorter now.
            if @load(s + 328) != 0 { total = at + @load(s + 344) }
            break
        }
        @store(c + 80, 0)
        @store(c + 120, 1)
        if size < 0 {
            @http_refuse(s, c, socket, -size, data + total)
            @store(c + 56, 2)
            at = total
            break
        }
        let task = @task_take() // SERVED: if task != 0 { @store(task + 1120, s) }
        if task == 0 {
            @http_refuse(s, c, socket, 503, data + total)
            @store(c + 56, 2)
            at = total
            break
        }
        @store(task + 136, socket)
        @store(task + 144, @load(s + 240))
        @store(task + 152, @load(s + 256))
        @store(s + 288, data + at)
        at += size
        @store(task + 200, @load(s + 232)) // BODIES: if @load(s + 2456) != 0 { // BODIES: @store(task + 440, @load(s + 2456)) // BODIES: @store(task + 464, s) // BODIES: @store(s + 2456, 0) // BODIES: }
        @store(task + 208, 0)
        @store(task + 216, 0)
        if @task_begin(task, @code(@http_answer), s) == 2 {
            @store(c + 64, task)
            @store(task + 208, 1)
            @store(s + 376, 0)
            break
        }
        @http_give(s, task)
        if @load(s + 240) == 0 || @load(s + 96) == 1 {
            // A client that has sent more already may still be doing so. Linux would throw away the end of this answer for it.
            @store(c + 56, if at < total { 2 } else { 1 })
            at = total
        }
        // FILES: if @load(c + 96) != 0 { sent = @http_send(s, c, socket) } // STREAM: if @load(c + 24) != 0 { sent = @http_send(s, c, socket) }
        // Many requests at once: do not let the answers grow without end.
        if @load(s + 48) > 1048576 { sent = @http_send(s, c, socket) }
    }
    if sent == 1 { sent = @http_send(s, c, socket) }
    if sent < 0 {
        @http_close(s, socket)
        return
    }
    let now = @load(s + 72)
    let rest = total - at
    if rest == 0 {
        @http_forget_input(s, c)
        if sent == 1 { @store(c + 48, now + if @load(c + 64) == 0 { 60 } else { 3600 }) }
    } else {
        let mut kept = @load(c + 8)
        if (kept == 0 || at > 0) && sent == 1 {
            // The time for a request counts from its first byte, however slowly the others come.
            @store(c + 48, now + if @load(c + 64) == 0 { 30 } else { 3600 })
        }
        if kept == 0 {
            kept = @map_memory(@load(s + 136) + 64)
            @store(c + 8, kept)
        }
        if data + at != kept + 64 { @copy(kept + 64, data + at, rest) }
        // After something large, the memory goes back to Linux.
        if at > 4194304 { @forget(data + rest, at) }
        @store(c + 16, rest)
        @store(kept, @load(s + 280))
        @copy(kept + 8, s + 304, 56)
        if (@load(s + 280) != 0 || @load(s + 328) != 0) && @load(s + 248) == 1 && sent == 1 && @load(c + 64) == 0 && @load(c + 80) == 0 {
            @store(c + 80, 1)
            @store(s + 48, @http_put(@load(s + 40), @word("HTTP/1.1 100 Continue\r\n\r\n")) - @load(s + 40))
            sent = @http_send(s, c, socket)
            if sent < 0 {
                @http_close(s, socket)
                return
            }
        }
    }
    // The place that all connections are read into goes back as well when it had a part of something large.
    if length > 262144 && data == @load(s + 32) { @forget(data, length) }
    if sent == 1 && @load(c + 64) == 0 { @http_sent(s, c, socket) }
}

// Something that a task waits for.
fn @http_waited(s: int, socket: int) {
    let place = @http_connection(s, socket) // CLIENTS: if @load(place + 32) != 0 { // CLIENTS: @socket_heard(@load(place + 32)) // CLIENTS: return // CLIENTS: } // NET: if @load(place + 24) != 0 { // NET: @http_resume(s, @load(place + 24), 1) // NET: if @load(place) != 2 { return } // NET: } 
    let task = @load(place + 8)
    if task == 0 { @store(place + 16, 1) } else { @http_resume(s, task, 1) }
}

// The server stops: goes on with all requests that are in time.sleep. For a program with program.stopping, once.
fn @http_wake(s: int) {
    @set(23, 1)
    for i in 0..@get(43) {
        let task = @load(@get(42) + i * 8)
        if @load(task + 376) == 1 { @http_resume(s, task, 1) }
    }
}

fn @http_resume(s: int, task: int, reason: int) {
    // It may have been made ready twice, by what it waited for and by its time.
    if @load(task + 88) != 2 { return } // SERVED: if @served_elsewhere(s, task, reason) { return }
    @store(task + 104, reason)
    @store(s + 376, 0) // ASYNC: if @async_goes_on(task) { return }
    if @task_go(task) == 2 { return } // RELAYS: if @load(task + 1136) != 0 { // RELAYS: @relay_over(s, task) // RELAYS: return } // TALKS: if @load(s + 2480) == 1 { // TALKS: @http_give(s, task) // TALKS: return } 
    let socket = @load(task + 136)
    let stays = @load(task + 144)
    @http_give(s, task)
    let c = @http_connection(s, socket)
    if @load(c + 64) != task {
        // The client left before the answer was there.
        @http_emptied(s, @load(s + 48))
        @store(s + 48, 0)
        return
    }
    @store(c + 64, 0)
    // After a refusal it is known already what comes next. A stream whose head went out before the server was told to stop has not said that it
    // is the last answer. So what the client has sent behind it still gets one, and that says so.
    if @load(c + 56) == 0 && (stays == 0 || (stays == 1 && @load(s + 96) == 1)) { @store(c + 56, if @load(c + 8) == 0 { 1 } else { 2 }) }
    let sent = @http_send(s, c, socket)
    if sent < 0 {
        @http_close(s, socket)
        return
    }
    if sent == 1 { @http_go_on(s, c, socket) }
}

// The task is over. It would keep up to 4 MB for the next one, and with large bodies every task would soon do so.
fn @http_give(s: int, task: int) { // NET: @nets_over(task) // DATAGRAMS: @datagrams_over(task) // OPEN: @opens_over(task) // BODIES: if @load(task + 440) != 0 { // BODIES: @bodies_drop(s, @load(task + 440)) // BODIES: @store(task + 440, 0) // BODIES: }
    // FILES: @files_over(s, task)
    if @load(task + 200) > 1048576 {
        @forget(@load(task + 48), 16777216)
        @forget(@load(task + 536), @load(task + 512) - @load(task + 536))
    }
    @task_give(task)
    if @load(s + 400) != 0 && @load(s + 408) == 0 { @store(s + 408, @task_take()) }
}

// The answer is gone: the end, or the next request.
fn @http_go_on(s: int, c: int, socket: int) {
    if @load(c + 56) != 0 {
        if @load(c + 72) == 1 { @http_events(s, 3, socket, 1) }
        @http_sent(s, c, socket)
        return
    }
    if @load(c + 8) != 0 {
        @store(c + 48, @load(s + 72) + 30)
        @http_process(s, c, socket, @load(c + 8) + 64, @load(c + 16))
    } else {
        @store(c + 48, @load(s + 72) + 60)
    } // BODIES: if @load(s + 2400) != 0 { @bodies_go_on(s, c, socket) }
    // It may be closed by now, or wait again, also for room for the next file.
    // FILES: if @load(c + 96) != 0 { return }
    if @load(c + 72) == 1 && @load(c + 64) == 0 && @load(c + 24) == 0 {
        @store(c + 72, 0)
        @http_events(s, 3, socket, 1)
    }
    // The server stops, and this answer was made before.
    if @load(s + 472) == 1 && @load(c) == 1 && @http_is_idle(c) { @http_dismiss(s, c, socket, false) }
}

// Everything is sent.
fn @http_sent(s: int, c: int, socket: int) {
    // recvfrom: looks without taking, and without waiting. When something came that nobody reads any more,
    // Linux would answer closing now with throwing away what is still on its way to the client.
    if @load(c + 56) == 1 && @syscall(45, socket, s + 1024, 1, 66, 0, 0) > 0 { @store(c + 56, 2) }
    if @load(c + 56) == 1 {
        @http_close(s, socket)
    } else if @load(c + 56) == 2 {
        // shutdown: this side has nothing more to say, and waits a little for the other.
        @call(48, socket, 1, 0)
        @store(c + 48, @load(s + 72) + 2)
    }
}

// Sends what there is. 1 when all of it went, 0 when the rest has to wait, -1 when the client is gone.
fn @http_send(s: int, c: int, socket: int): int {
    let output = @load(s + 40)
    let total = @load(s + 48)
    @store(s + 48, 0)
    let mut at = 0
    // What is left of earlier answers goes first.
    let mut isWaiting = @load(c + 24) != 0
    while at < total && !isWaiting {
        // Without a signal when the client is gone.
        let count = @syscall(44, socket, output + at, total - at, 16384, 0, 0)
        if count == -11 {
            isWaiting = true
            @store(c + 48, @load(s + 72) + 30)
            // Nothing more is read before this is gone. That is what slows down a client that does not read.
            @http_events(s, 3, socket, 4)
        } else if count > 0 {
            at += count // ENDED: @ended_count(s, socket, count)
        } else if count != -4 {
            @http_emptied(s, total)
            return -1
        }
    }
    if at < total { @http_keep(c, output + at, total - at) }
    @http_emptied(s, total)
    // FILES: if !isWaiting && @load(c + 96) != 0 { return @files_begin(s, c, socket) }
    if isWaiting { 0 } else { 1 }
}

// Puts this after what is left to send.
fn @http_keep(c: int, from: int, size: int) {
    let left = if @load(c + 24) == 0 { 0 } else { @load(c + 40) }
    let rest = @map_memory(left + size)
    @copy(rest, @load(c + 24) + @load(c + 32), left)
    @copy(rest + left, from, size)
    @http_forget_output(c)
    @store(c + 24, rest)
    @store(c + 32, 0)
    @store(c + 40, left + size)
}

// The place for answers is free again. After something large, the memory goes back to Linux.
fn @http_emptied(s: int, total: int) {
    if total > 4194304 { @forget(@load(s + 40), total) } else if total > 262144 { @store(s + 296, @load(s + 72)) }
}

fn @http_send_rest(s: int, c: int, socket: int) {
    while @load(c + 40) > 0 {
        let count = @syscall(44, socket, @load(c + 24) + @load(c + 32), @load(c + 40), 16384, 0, 0)
        if count == -4 { continue }
        if count == -11 { return }
        if count < 1 {
            @http_close(s, socket)
            return
        }
        // ENDED: @ended_count(s, socket, count)
        @store(c + 32, @load(c + 32) + count)
        @store(c + 40, @load(c + 40) - count)
        @store(c + 48, @load(s + 72) + 30)
    }
    @http_forget_output(c)
    // FILES: if !@files_go_on(s, c, socket) { return }
    @store(c + 72, 0)
    @http_events(s, 3, socket, 1)
    if @load(c + 64) == 0 { @http_go_on(s, c, socket) } else { @store(c + 48, @load(s + 72) + 3600) } // STREAM: if @load(c + 64) != 0 { @stream_goes_on(@load(c + 64)) }
}

// Reading a request
//
// Anything that two programs could understand differently is refused, as that
// is how one request is hidden in another.

// The size of the request, 0 when there has to come more, or a status below 0.
fn @http_parse(s: int, data: int, total: int): int {
    @store(s + 232, 0)
    @store(s + 248, 0)
    @store(s + 2464, 0)
    @store(s + 264, 0)
    @store(s + 272, 0)
    @store(s + 280, 0)
    @store(s + 216, 0)
    @store(s + 360, 0)
    let line = @find_control(data, total)
    if line > 8192 { return -414 }
    if line + 1 >= total { return if line < total && @load_byte(data + line) != 13 { -400 } else { 0 } }
    if @load_byte(data + line) != 13 || @load_byte(data + line + 1) != 10 { return -400 }
    let method = @find_byte(data, 32, line)
    if method == 0 || method > 20 || method == line || !@http_is_name(s + 2048, data, method) { return -400 }
    let target = method + 1
    let size = @find_byte(data + target, 32, line - target)
    let version = target + size + 1
    if line - version != 8 || @equal(data + version, @word("HTTP/") + 16, 5) == 0 { return -400 }
    let minor = @load_byte(data + version + 7) - 48
    if @equal(data + version, @word("HTTP/1.") + 16, 7) == 0 || minor < 0 || minor > 1 { return -505 }
    if size == 0 || @load_byte(data + target) != 47 { return -400 }
    @store(s + 200, method)
    @store(s + 208, data + target)
    @store(s + 216, size)
    @store(s + 240, minor)
    @store(s + 256, minor)
    let mut at = line + 2
    while true {
        if at > 65536 { return -431 }
        let mut length = @find_control(data + at, total - at)
        while at + length < total && @load_byte(data + at + length) == 9 {
            // A tab is the one control character that a value may have.
            length += 1
            length += @find_control(data + at + length, total - at - length)
        }
        if at + length + 1 >= total {
            if at + length < total && @load_byte(data + at + length) != 13 { return -400 }
            return if total > 65536 { -431 } else { 0 }
        }
        if @load_byte(data + at + length) != 13 || @load_byte(data + at + length + 1) != 10 { return -400 }
        if length == 0 { break }
        let problem = @http_field(s, data + at, length)
        if problem != 0 { return -problem }
        at += length + 2
    }
    at += 2
    if at > 65536 { return -431 }
    // One `Host` at most, also from a client with HTTP/1.0: of two, a proxy before this server may have taken the other one.
    if @load(s + 264) > 1 || (minor == 1 && @load(s + 264) != 1) { return -400 }
    if !@is_utf8(data, at) { return -400 }
    @store(s + 224, at) // BODIES: if @load(s + 2400) != 0 { // BODIES: if @load(s + 2448) != 0 { // BODIES: @store(s + 232, @load(s + 2448) - 1) // BODIES: @store(s + 2448, 0) // BODIES: return at + @load(s + 232) } // BODIES: if @bodies_takes(s, data, at) { // BODIES: @store(s + 2440, 1) // BODIES: return 0 } // BODIES: }
    let mut end = at + @load(s + 232)
    let mut all = end
    if @load(s + 360) == 1 {
        // With a length as well, or in a version that has no chunks, two programs could see different ends.
        if minor == 0 || @load(s + 272) == 1 { return -400 }
        let chunks = s + 304
        if @load(chunks + 24) == 0 {
            @store(chunks, at)
            @store(chunks + 8, at)
            @store(chunks + 24, 1)
            @store(chunks + 32, 0)
            @store(chunks + 48, at)
        }
        @http_chunks(s, chunks, data, total)
        if @http_wants_chunks(chunks) { return 0 }
        let result = @load(chunks + 24)
        @store(chunks + 24, 0)
        if result < 0 { return result }
        end = @load(chunks + 8)
        all = @load(chunks)
        @store(s + 232, end - at)
    } else if all > total {
        @store(s + 280, all)
        return 0
    }
    all
}

// Chunks: each a line with its size in hexadecimal, that many bytes, and a new line. The bytes are moved together
// right where they are, so what is kept is never more than the body and a part of a line. What is known in between:
// 0 where to read on, 8 where the body ends so far, 16 how much of this chunk is still to come, 24 what comes next, 32
// how long the lines after the last chunk are, 40 how much there is of the request now, and 48 where the body starts.
//
// Next is 1 a size, 2 bytes, 3 the end of a chunk, 4 a line after the last chunk, 5 nothing more, or what is wrong, as
// a status below 0. It is 0 when nobody has looked yet.
fn @http_chunks(s: int, k: int, data: int, total: int) {
    let mut at = @load(k)
    let mut to = @load(k + 8)
    let mut next = @load(k + 24)
    while next > 0 && next < 5 {
        if next == 2 {
            let left = @load(k + 16)
            let count = if left < total - at { left } else { total - at }
            if count == 0 { break }
            @http_move_down(data + to, data + at, count)
            at += count
            to += count
            @store(k + 16, left - count)
            if count == left { next = 3 }
            continue
        }
        let mut length = @find_control(data + at, total - at)
        while next == 4 && at + length < total && @load_byte(data + at + length) == 9 {
            length += 1
            length += @find_control(data + at + length, total - at - length)
        }
        if length > (if next == 4 { 8192 } else { 1024 }) {
            next = if next == 4 { -431 } else { -400 }
            break
        }
        if (next == 3 && length > 0) || (at + length < total && @load_byte(data + at + length) != 13) {
            next = -400
            break
        }
        if at + length + 1 >= total { break }
        if @load_byte(data + at + length + 1) != 10 {
            next = -400
            break
        }
        if next == 3 {
            next = 1
        } else if next == 1 {
            let size = @http_chunk_size(data + at, length)
            if size < 0 {
                next = -400
            } else if size > @load(s + 112) - (to - @load(k + 48)) {
                next = -413
            } else {
                @store(k + 16, size)
                next = if size == 0 { 4 } else { 2 }
            }
        } else if length == 0 {
            next = 5
        } else {
            // Headers after the body. Nobody asks for them, but they have to be right.
            let name = @find_byte(data + at, 58, length)
            let all = @load(k + 32) + length + 2
            @store(k + 32, all)
            if name == 0 || name == length || !@http_is_name(s + 2048, data + at, name) { next = -400 } else if all > 65536 { next = -431 }
        }
        at += length + 2
    }
    if next > 0 && next < 5 {
        let rest = total - at
        @http_move_down(data + to, data + at, rest)
        at = to
        @store(k + 40, to + rest)
    }
    @store(k, at)
    @store(k + 8, to)
    @store(k + 24, next)
}

fn @http_wants_chunks(k: int): bool { @load(k + 24) > 0 && @load(k + 24) < 5 }

// `1a` or `1a;name=value`, of which only the size counts. Or -1.
fn @http_chunk_size(from: int, length: int): int {
    let digits = @find_byte(from, 59, length)
    if digits < 1 || digits > 15 { return -1 }
    let mut size = 0
    for i in 0..digits {
        let digit = @hex_digit(@load_byte(from + i))
        if digit < 0 { return -1 }
        size = size * 16 + digit
    }
    size
}

fn @http_move_down(to: int, from: int, length: int) {
    if to != from { @copy(to, from, length) }
}

// One line `name: value`. Gives a status when it is wrong, or 0.
fn @http_field(s: int, from: int, length: int): int {
    let name = @find_byte(from, 58, length)
    if name == 0 || name == length || !@http_is_name(s + 2048, from, name) { return 400 }
    if name != 4 && name != 6 && name != 10 && name != 14 && name != 17 { return 0 }
    let mut value = from + name + 1
    let mut size = length - name - 1
    while size > 0 && @http_is_space(@load_byte(value)) {
        value += 1
        size -= 1
    }
    while size > 0 && @http_is_space(@load_byte(value + size - 1)) { size -= 1 }
    if name == 4 && @http_same(from, @word("host"), 4) {
        @store(s + 264, @load(s + 264) + 1)
        // A name or an address, and a port: nothing of a path, a user or a space.
        for i in 0..size {
            let byte = @load_byte(value + i)
            if byte <= 32 || byte == 47 || byte == 64 || byte == 63 || byte == 35 || byte == 92 || byte >= 127 { return 400 }
        }
    } else if name == 14 && @http_same(from, @word("content-length"), 14) {
        let number = @http_number(value, size)
        if number < 0 || (@load(s + 272) == 1 && @load(s + 232) != number) { return 400 }
        if number > @load(s + 112) { return 413 }
        @store(s + 272, 1)
        @store(s + 232, number)
    } else if name == 17 && @http_same(from, @word("transfer-encoding"), 17) {
        // Anything else that a client did to the body, such as gzip, is not undone here.
        if size != 7 || !@http_same(value, @word("chunked"), 7) { return 501 }
        if @load(s + 360) == 1 { return 400 }
        @store(s + 360, 1)
    } else if name == 6 && @http_same(from, @word("expect"), 6) {
        if size != 12 || !@http_same(value, @word("100-continue"), 12) { return 417 }
        // A client with HTTP/1.0 would not know what to do with the go.
        @store(s + 248, @load(s + 256))
    } else if name == 10 && @http_same(from, @word("connection"), 10) {
        // Several of these lines are one list, and `close` in it counts, wherever it stands.
        if @http_has(value, size, @word("close"), 5) {
            @store(s + 240, 0)
            @store(s + 2464, 1)
        } else if @load(s + 2464) == 0 && @http_has(value, size, @word("keep-alive"), 10) {
            @store(s + 240, 1)
        }
    }
    0
}

fn @http_is_space(byte: int): bool { byte == 32 || byte == 9 }

// Whether the bytes are this text, which has to be in small letters.
fn @http_same(from: int, text: int, length: int): bool {
    for i in 0..length {
        let byte = @load_byte(from + i)
        let small = if byte >= 65 && byte <= 90 { byte + 32 } else { byte }
        if small != @load_byte(text + 16 + i) { return false }
    }
    true
}

// Whether a list such as `keep-alive, upgrade` has this word.
fn @http_has(from: int, length: int, word: int, size: int): bool {
    let mut at = 0
    while at < length {
        let end = at + @find_byte(from + at, 44, length - at)
        while at < end && @http_is_space(@load_byte(from + at)) { at += 1 }
        let mut last = end
        while last > at && @http_is_space(@load_byte(from + last - 1)) { last -= 1 }
        if last - at == size && @http_same(from + at, word, size) { return true }
        at = end + 1
    }
    false
}

// The bytes of a name: letters, digits and !#$%&'*+-.^_`|~
fn @http_name_bytes(table: int) {
    for i in 48..58 { @store_byte(table + i, 1) }
    for i in 65..91 {
        @store_byte(table + i, 1)
        @store_byte(table + i + 32, 1)
    }
    let others = @word("!#$%&'*+-.^_`|~")
    for i in 0..15 { @store_byte(table + @load_byte(others + 16 + i), 1) }
}

fn @http_is_name(names: int, from: int, length: int): bool {
    for i in 0..length {
        if @load_byte(names + @load_byte(from + i)) == 0 { return false }
    }
    true
}

fn @http_header(head: int, name: int): int {
    let data = head + 16
    let total = @load(head + 8)
    let wanted = @load(name + 8)
    let mut at = 0
    while at < total {
        // What clients send has only `\r\n`. A test may have written `\n`.
        let ended = @find_byte(data + at, 13, total - at)
        let length = @find_byte(data + at, 10, ended)
        if length > wanted && @load_byte(data + at + wanted) == 58 && @http_same_name(data + at, name + 16, wanted) {
            let mut from = at + wanted + 1
            let mut end = at + length
            while from < end && @http_is_space(@load_byte(data + from)) { from += 1 }
            while end > from && @http_is_space(@load_byte(data + end - 1)) { end -= 1 }
            return @copied_text(data + from, end - from)
        }
        at += length + if length < ended { 1 } else { 2 }
    }
    0
}

fn @http_same_name(a: int, b: int, length: int): bool {
    for i in 0..length {
        let first = @load_byte(a + i)
        let second = @load_byte(b + i)
        if (if first >= 65 && first <= 90 { first + 32 } else { first }) != (if second >= 65 && second <= 90 { second + 32 } else { second }) { return false }
    }
    true
}

// Answering

// A task: calls the handler and adds its response to what is to be sent. When the
// handler waits, `s` is about other requests by the time it goes on, so what is
// needed then is in the task.
fn @http_answer(s: int) {
    let task = @get(46)
    // The end of the last request is the start of this one when nothing was in between. Asking Linux takes time.
    let started = if @load(s + 120) == 0 { 0 } else if @load(s + 376) != 0 { @load(s + 376) } else { @http_microseconds(s) }
    // SINCE: @store(task + 240, @http_microseconds(s))
    let data = @load(s + 288)
    let method = @load(s + 200)
    let target = @load(s + 208)
    let size = @load(s + 216)
    let path = @find_byte(target, 63, size)
    let headers = target + size + 11
    let request = http.Request {
        method: @value(if method == 3 && @equal(data, @word("GET") + 16, 3) == 1 { @word("GET") } else { @copied_text(data, method) }),
        path: @value(@copied_text(target, path)),
        query: @value(if path == size { @word("") } else { @copied_text(target + path + 1, size - path - 1) }),
        head: @value(@copied_text(headers, data + @load(s + 224) - 2 - headers)),
        body: @value(if @load(s + 232) == 0 { @word("") } else { @copied_text(data + @load(s + 224), @load(s + 232)) }), // BODIES: file: if @load(task + 440) == 0 { "" } else { @bodies_file(s) },
    }
    // It has the body now. While it works, nobody needs a large one twice.
    if @load(s + 232) > 4194304 { @forget(data + @load(s + 224), @load(s + 232)) }
    @store(task + 232, @word(request))
    let isHead = request.method == "HEAD" // STREAM: @store(task + 424, 0) // STREAM: @store(task + 448, 0) // OPEN: @store(task + 472, 0) // ENDED: @store(task + 248, 0)
    // STOPPING: @store(task + 368, 0)
    // MISTAKE: let kept = @scratch(4112)
    // MISTAKE: @fill(kept, 0, 16)
    // MISTAKE: @store(task + 416, kept)
    // CAUSE: @store(task + 160, 0)
    let mut address = @guarded_value(@load(s + 16), @word(request))
    // CAUSE: if address == 0 && @load(task + 160) == 0 { @store(task + 160, 2) }
    // MISTAKE: if address == 0 { @said_keep(kept) }
    // What goes wrong from here on is no mistake of the last line that called the library.
    @set(60, 0)
    // STREAM: let isStream = address != 0 && !isHead && @stream_is_wanted(@value(address))
    // What the handler still writes to may be for the function of its stream.
    // STREAM WRITING: @store(task + 504, if isStream { 1 } else { 0 }) // STREAM PROCESSES: @store(task + 504, if isStream { 1 } else { 0 })
    @task_settle() // ASYNC: if !@async_settle(address != 0) { address = 0 } // HOLDS PROCESSES: @processes_over(task) // STREAM PROCESSES: @store(task + 504, 0) // STREAM WRITING: @store(task + 504, 0) // STREAM: if address != 0 && isStream { // STREAM: let sent = @stream_answer(s, @value(address)) // STREAM: if sent >= 0 { // STREAM: if @load(s + 120) != 0 { @stream_log(s, @value(address), request, sent, started) } // ENDED: if @load(task + 248) != 0 { @ended_tell(s, @ended_of(@value(address)), @load(task + 456), @load(@load(task + 248) + 48)) } // STREAM: if @load(s + 2328) != 0 { @stream_ended(s, @value(address)) } // STREAM: return // STREAM: } // STREAM: address = 0 // STREAM: }
    // What the client gets when something went wrong: 503 when that was only that the database is not there or too busy, see mysql.pep, or when
    // program.mistake says that something else is.
    let mut status = 500
    if address == 0 || !@http_can_send(s, @value(address)) {
        // MISTAKE: if @load(kept + 8) == 0 { @said_keep(kept) }
        // HOLDS: @http_held_over(task, false)
        // CAUSE: if address == 0 && @load(task + 160) == 1 { status = 503 }
        address = @http_ask_program(s, status)
        @task_settle() // ASYNC: if !@async_settle(address != 0) { address = 0 } // HOLDS PROCESSES: @processes_over(task)
    }
    // Nothing waits any more. From here on the answer is in a place that all requests share.
    @store(s + 240, @load(task + 144))
    @store(s + 256, @load(task + 152))
    let before = @load(s + 48)
    if address == 0 || !@http_respond(s, @value(address), isHead) {
        @http_respond(s, if status == 500 { http.Response { status: 500, body: "Something went wrong here.\n" } } else { @http_plain(status) }, isHead) // ENDED: address = 0
    }
    // With a large file it is over when that is sent: see @files_over. With a function for its end, when that is over.
    // ENDED: if @load(task + 248) == 0 {
    // HOLDS: if (@load(task + 496) != 0 || address == 0) && @load(task + 408) == 0 { @http_held_over(task, address != 0) }
    // ENDED: }
    if @load(s + 120) != 0 {
        // Nothing is sent when the client left while this waited.
        let isGone = @load(task + 208) == 1 && @load(@http_connection(s, @load(task + 136)) + 64) != task
        let ended = @http_microseconds(s)
        @store(s + 376, ended)
        let mut sent = if isGone { 0 } else { @load(s + 48) - before }
        // FILES: if !isGone { sent += @files_chosen(task) }
        @http_log(s, @word(request.method) + 16, request.method.len, @word(request.path) + 16, request.path.len, sent, ended - started)
    } // ENDED: if @load(task + 248) != 0 { @ended_answer(s, address, before) }
}

// What a request has open
//
// The files from file.open and the locks from file.lock belong to the request, also those that a piece of its work has opened. Nobody is left who
// could close them when its answer is done, and the worker goes on: so that is done here, however it has ended. An answer that is a large file is
// done when all of it is sent, long after the task, so until then they belong to that file: see @files_over. What follows HOLDS in a comment of a
// library file is for a program with a server and any of these.

// Writes down whose it is, at `place` in the table of those.
fn @http_holds(place: int) {
    let mut task = @get(46)
    if task == @get(45) { task = 0 } // ASYNC: if @get(21) == 1 { task = 0 } else if @async_is_in_request() { task = @async_request() }
    @store(place, task)
    if task != 0 { @store(task + 496, @load(task + 496) + 1) }
}

fn @http_lets_go(place: int) {
    let task = @load(place)
    if task != 0 { @store(task + 496, @load(task + 496) - 1) }
    @store(place, 0)
}

fn @http_held_over(task: int, isRight: bool) {
    // After a mistake also the one that the library itself had open for a moment.
    if !isRight { @http_drop_moment(task) }
    if @load(task + 496) != 0 { @http_held_by(task, 0) }
}

fn @http_drop_moment(task: int) {
    if @load(task + 360) == 0 { return }
    @unwatch(@load(task + 360))
    @call(3, @load(task + 360), 0, 0)
    @store(task + 360, 0)
}

// Closes all that this one has, or gives it to another one. Whoever has something has the count of it at 496.
fn @http_held_by(owner: int, next: int) {
    // The locks first: the table of the files is large, and is only gone through while there is something left.
    // HOLDS FILE: @file_held_by(owner, next)
    // HOLDS LINES: @lines_held_by(owner, next)
    @store(owner + 496, 0)
}

// `place` is where the table of the files or of the locks has whose it is.
fn @http_hands_on(place: int, next: int) {
    @store(@load(place) + 496, @load(@load(place) + 496) - 1)
    @store(place, next)
    @store(next + 496, @load(next + 496) + 1)
}

// A request that cannot be read, or for which there is no task. The program may have something to say about it, and that may
// wait, so it gets a task.
fn @http_refuse(s: int, c: int, socket: int, status: int, end: int) {
    let mut task = 0
    if @load(s + 400) != 0 {
        task = @task_take()
        if task == 0 {
            task = @load(s + 408)
            @store(s + 408, 0)
        }
    }
    if task == 0 {
        @http_answer_refused(s, status, false)
        return
    }
    @store(task + 136, socket) // SERVED: @store(task + 1120, s)
    @store(task + 144, 0)
    @store(task + 200, 0)
    @store(task + 208, 0)
    @store(task + 216, 0)
    @store(task + 224, status)
    @store(s + 416, end)
    if @task_begin(task, @code(@http_refused), s) == 2 {
        @store(c + 64, task)
        @store(task + 208, 1)
        @store(s + 376, 0)
        return
    }
    @http_give(s, task)
}

fn @http_refused(s: int) { @http_answer_refused(s, @load(@get(46) + 224), true) }

fn @http_answer_refused(s: int, status: int, isTask: bool) {
    let scratch = @get(0)
    let task = @get(46)
    // What it wanted, when its first line was right. When this has waited, that is gone.
    let size = @load(s + 216)
    let target = @load(s + 208)
    let method = if size == 0 { @word("-") } else { @copied_text(target - @load(s + 200) - 1, @load(s + 200)) }
    let path = if size == 0 { @word("-") } else { @copied_text(target, @find_byte(target, 63, size)) }
    let mut address = 0
    if isTask {
        // ENDED: @store(task + 248, 0)
        let request = @http_known(s)
        @store(task + 232, @word(request))
        // SINCE: @store(task + 240, @http_microseconds(s))
        // MISTAKE: @store(task + 416, 0)
        address = @http_ask_program(s, status)
    }
    if isTask { @task_settle() } // ASYNC: if isTask && !@async_settle(address != 0) { address = 0 } // HOLDS PROCESSES: if isTask { @processes_over(task) }
    @store(s + 240, 0)
    @store(s + 256, 1)
    let before = @load(s + 48)
    if address == 0 || !@http_respond(s, @value(address), false) {
        @http_respond(s, @http_plain(status), false) // ENDED: address = 0
    }
    // ENDED: if !isTask || @load(task + 248) == 0 {
    // HOLDS: if isTask && @load(task + 408) == 0 { @http_held_over(task, address != 0) }
    // ENDED: }
    if @load(s + 120) != 0 {
        let isGone = isTask && @load(task + 208) == 1 && @load(@http_connection(s, @load(task + 136)) + 64) != task
        let mut sent = if isGone { 0 } else { @load(s + 48) - before }
        // FILES: if !isGone { sent += @files_chosen(task) }
        @http_log(s, method + 16, @load(method + 8), path + 16, @load(path + 8), sent, 0)
    } // ENDED: if isTask && @load(task + 248) != 0 { @ended_answer(s, address, before) }
    @release(scratch)
}

// What is known for sure of a request that is refused. The method and the path when its first line is right. The head up to the
// first line that is wrong, that has not arrived or that is too much. The body never.
fn @http_known(s: int): http.Request {
    let size = @load(s + 216)
    let target = @load(s + 208)
    if size == 0 || !@is_utf8(target, size) { return http.Request { method: "", path: "" } }
    let path = @find_byte(target, 63, size)
    http.Request {
        method: @value(@copied_text(target - @load(s + 200) - 1, @load(s + 200))),
        path: @value(@copied_text(target, path)),
        query: @value(if path == size { @word("") } else { @copied_text(target + path + 1, size - path - 1) }),
        head: @value(@http_known_head(s, target + size + 11, target - @load(s + 200) - 1 + 65536)),
    }
}

// The lines from here that are right, up to the most that a head can have. They were only read up to the one for which the request
// is refused, so all of them get the same checks now. What they say is only for the program: the connection closes anyway.
fn @http_known_head(s: int, from: int, most: int): int {
    let end = if @load(s + 416) < most { @load(s + 416) } else { most }
    @store(s + 232, 0)
    @store(s + 2464, 0)
    @store(s + 264, 0)
    @store(s + 272, 0)
    @store(s + 360, 0)
    let mut at = from
    while at < end {
        let mut length = @find_control(at, end - at)
        while at + length < end && @load_byte(at + length) == 9 {
            length += 1
            length += @find_control(at + length, end - at - length)
        }
        if length == 0 || at + length + 1 >= end || @load_byte(at + length) != 13 || @load_byte(at + length + 1) != 10 { break }
        if @http_field(s, at, length) == 400 || !@is_utf8(at, length) { break }
        // A second host, or chunks where they cannot be.
        if @load(s + 264) > 1 || (@load(s + 360) == 1 && (@load(s + 272) == 1 || @load(s + 256) == 0)) { break }
        at += length + 2
    }
    @copied_text(from, at - from)
}

// What the server says by itself. After a 503 who asks is to come back a little later.
fn @http_plain(status: int): http.Response {
    http.Response { status: status, body: "{@http_reason(status)}\n", headers: if status == 503 { [http.Header { name: "Retry-After", value: "5" }] } else { [] } }
}

// The answer of the program for a status that the server gives by itself, or 0: when it has none, or makes a mistake.
fn @http_ask_program(s: int, status: int): int {
    if @load(s + 400) == 0 { return 0 }
    let asked = @scratch(16)
    @store(asked, @load(s + 400))
    @store(asked + 8, status)
    let address = @guarded(@code(@http_answer_of_program), asked)
    @set(60, 0)
    if address == 0 || !@http_can_send(s, @value(address)) { 0 } else { address }
}

fn @http_answer_of_program(asked: int): http.Response {
    let settings: http.Settings = @value(@load(asked))
    let status = @load(asked + 8)
    let problem = settings.problem ?? return http.Response { status: status }
    let given = problem(status, @http_reason(status)) // STREAM: if given.stream != 0 && given.body == "" { @stop(@word(""), @word("The function in `problem` of http.Settings has to give a whole answer, and no `http.stream`.")) }
    // An `http.json` alone would say that all is well.
    http.Response {
        status: status
        type: given.type
        body: given.body
        headers: if status == 503 && !given.headers.any(fn(header) { header.name.lower() == "retry-after" }) { given.headers + @http_plain(503).headers } else { given.headers }
        // FILES: file: given.file // ENDED: ended: given.ended
    }
}

// A line of the log: `2026-12-25T05:06:07Z GET /todos 200 312 0.42`. The query is left out, as it may have secrets.
fn @http_log(s: int, method: int, methodLength: int, path: int, pathLength: int, sent: int, took: int) {
    let shown = if pathLength > 1000 { 1000 } else { pathLength }
    if @load(s + 128) + shown * 3 + 120 > 4096 { @http_write_log(s) }
    let start = @load(s + 120) + @load(s + 128)
    let mut to = start
    @copy(to, s + 560, 20)
    @store_byte(to + 20, 32)
    to += 21
    @copy(to, method, methodLength)
    to += methodLength
    @store_byte(to, 32)
    to += 1
    for i in 0..shown {
        let byte = @load_byte(path + i)
        if byte < 127 {
            @store_byte(to, byte)
            to += 1
        } else {
            // Some of these mean something to a terminal.
            @store_byte(to, 37)
            @store_byte(to + 1, @http_digit(byte / 16))
            @store_byte(to + 2, @http_digit(byte % 16))
            to += 3
        }
    }
    if shown < pathLength { to = @http_put(to, @word("...")) }
    @store_byte(to, 32)
    to = @write_json_int(to + 1, @load(s + 368))
    @store_byte(to, 32)
    to = @write_json_int(to + 1, sent)
    @store_byte(to, 32)
    to = @write_json_int(to + 1, took / 1000)
    @store_byte(to, 46)
    @http_two(to + 1, took / 10 % 100)
    @store_byte(to + 3, 10)
    @store(s + 128, to + 4 - @load(s + 120))
}

fn @http_digit(number: int): int { if number < 10 { 48 + number } else { 55 + number } }

// Whole lines, and at most 4096 bytes at once: Linux never puts what others write in the middle of so little.
// When the log cannot be written, the server goes on without.
fn @http_write_log(s: int) {
    // What the handlers printed before it.
    @flush()
    let mut count = -4
    while count == -4 { count = @call(1, 1, @load(s + 120), @load(s + 128)) }
    @store(s + 128, 0)
}

fn @http_microseconds(s: int): int {
    @call(228, 1, s + 1024, 0)
    @load(s + 1024) * 1000000 + @load(s + 1032) / 1000
}

fn @http_reason(status: int): string {
    if status == 200 { return "OK" } // SOCKETS: if status == 101 { return "Switching Protocols" } // SOCKETS: if status == 426 { return "Upgrade Required" }
    if status == 201 { return "Created" }
    if status == 204 { return "No Content" }
    if status == 206 { return "Partial Content" }
    if status == 301 { return "Moved Permanently" }
    if status == 302 { return "Found" }
    if status == 303 { return "See Other" }
    if status == 304 { return "Not Modified" }
    if status == 307 { return "Temporary Redirect" }
    if status == 308 { return "Permanent Redirect" }
    if status == 400 { return "Bad Request" }
    if status == 401 { return "Unauthorized" }
    if status == 403 { return "Forbidden" }
    if status == 404 { return "Not Found" }
    if status == 405 { return "Method Not Allowed" }
    if status == 409 { return "Conflict" }
    if status == 413 { return "Content Too Large" }
    if status == 414 { return "URI Too Long" }
    if status == 416 { return "Range Not Satisfiable" }
    if status == 417 { return "Expectation Failed" }
    if status == 422 { return "Unprocessable Content" }
    if status == 429 { return "Too Many Requests" }
    if status == 431 { return "Request Header Fields Too Large" }
    if status == 500 { return "Internal Server Error" }
    if status == 501 { return "Not Implemented" }
    if status == 503 { return "Service Unavailable" }
    if status == 505 { return "HTTP Version Not Supported" } // BODIES: if status == 507 { return "Insufficient Storage" }
    ""
}

// False, with a message for whoever runs the server, when the response cannot be sent as it is.
fn @http_can_send(s: int, response: http.Response): bool {
    let status = response.status // SOCKETS: if @socket_is(response) { return @socket_can_send(s, response) }
    if status < 200 || status > 599 { return @http_wrong("The status {status} is not one of 200 to 599.") }
    if @http_has_control(@word(response.type)) { return @http_wrong("The type of a response has a new line or another control character in it.") }
    for header in response.headers {
        let name = @word(header.name)
        if @load(name + 8) == 0 || !@http_is_name(s + 2048, name + 16, @load(name + 8)) { return @http_wrong("`{header.name}` cannot be the name of a header.") }
        if @http_has_control(@word(header.value)) { return @http_wrong("The header `{header.name}` has a new line or another control character in it.") }
        if @http_is_own(name) { return @http_wrong("The server writes the header `{header.name}` itself.") }
    } // STREAM: if response.body == "" && response.stream != 0 && @stream_kept(response.stream) == 0 { return @http_wrong("The stream of this response was made for another request. Call `http.stream` for each answer.") }
    // FILES: if response.body == "" && @files_place(response.file) < 0 { return @http_wrong("The file of this response is closed, as it was opened for another request. Call `http.file` or `http.static` for each answer.") }
    true
}

// Adds a response to what is to be sent. False when there is no room for it.
fn @http_respond(s: int, response: http.Response, isHead: bool): bool {
    let mut status = response.status
    let body = @word(response.body)
    let mut size = @load(body + 8)
    // The head counts too: one text can be the value of many headers.
    let mut head = response.type.len + 1024
    for header in response.headers { head += header.name.len + header.value.len + 4 }
    if @load(s + 48) + size + head > 4000000000 { return @http_wrong("This response is too large.") }
    // FILES: let file = if size == 0 { @files_place(response.file) } else { 0 }
    // FILES: if file > 0 && status == 200 { status = @files_range(file, response, isHead) }
    // FILES: if file > 0 { size = @load(file + 40) }
    @store(s + 368, status)
    let start = @load(s + 40) + @load(s + 48)
    let mut to = start
    to = @http_put(to, @word("HTTP/1.1 "))
    to = @write_json_int(to, status)
    to = @http_put(to, @word(" "))
    to = @http_put(to, @word(@http_reason(status)))
    to = @http_put(to, @word("\r\nDate: "))
    @copy(to, s + 512, 29)
    to += 29
    let hasBody = status != 204 && status != 304 // SOCKETS: && status != 101 // STREAM: let isStream = @stream_is_wanted(response)
    if hasBody {
        to = @http_put(to, @word("\r\nContent-Type: "))
        to = @http_put(to, @word(response.type)) // STREAM: let end = to
        to = @http_put(to, @word("\r\nContent-Length: "))
        to = @write_json_int(to, size) // STREAM: if isStream { to = @stream_length(s, response.stream, end) }
    }
    for header in response.headers {
        to = @http_put(to, @word("\r\n"))
        to = @http_put(to, @word(header.name))
        to = @http_put(to, @word(": "))
        to = @http_put(to, @word(header.value))
    }
    // FILES: if file > 0 { to = @files_say(file, status, to) }
    // SOCKETS: if status == 101 {
    // SOCKETS: to = @http_put(to, @word("\r\nConnection: Upgrade\r\n\r\n")) // ENDED: @store(s + 2344, to - start)
    // SOCKETS: @store(s + 48, @load(s + 48) + to - start)
    // SOCKETS: return true
    // SOCKETS: }
    if @load(s + 240) == 0 || @load(s + 96) == 1 {
        to = @http_put(to, @word("\r\nConnection: close"))
    } else if @load(s + 256) == 0 {
        to = @http_put(to, @word("\r\nConnection: keep-alive"))
    }
    to = @http_put(to, @word("\r\n\r\n")) // ENDED: @store(s + 2344, to - start)
    if hasBody && !isHead { to = @http_put(to, body) }
    // FILES: if file > 0 && hasBody && !isHead { to = @files_put(file, to, size) }
    // FILES: if to == 0 { return @http_wrong("A file became shorter just before it was to be sent.") }
    @store(s + 48, @load(s + 48) + to - start)
    true
}

fn @http_wrong(problem: string): bool {
    print(problem)
    // MISTAKE: @set(34, if problem.len < 4096 { problem.len } else { 4096 })
    // MISTAKE: @copy(@get(33), @word(problem) + 16, @get(34))
    false
}

fn @http_put(to: int, text: int): int {
    let length = @load(text + 8)
    @copy(to, text + 16, length)
    to + length
}

fn @http_has_control(text: int): bool { @find_control(text + 16, @load(text + 8)) != @load(text + 8) }

// The headers that say where a response ends. Two of them could disagree.
fn @http_is_own(name: int): bool {
    let length = @load(name + 8)
    (length == 14 && @http_same(name + 16, @word("content-length"), 14))
        || (length == 17 && @http_same(name + 16, @word("transfer-encoding"), 17))
        || (length == 10 && @http_same(name + 16, @word("connection"), 10))
        || (length == 12 && @http_same(name + 16, @word("content-type"), 12))
        || (length == 4 && @http_same(name + 16, @word("date"), 4))
}

// Sun, 06 Nov 1994 08:49:37 GMT. Gives the month, from 0 on.
fn @http_date(to: int, time: int): int {
    let days = time / 86400
    let second = time % 86400
    // Counted in years that start in March, so that the day that is sometimes there comes last.
    let shifted = days + 719468
    let era = shifted / 146097
    let day = shifted - era * 146097
    let year = (day - day / 1460 + day / 36524 - day / 146096) / 365
    let dayOfYear = day - (365 * year + year / 4 - year / 100)
    let shiftedMonth = (5 * dayOfYear + 2) / 153
    let month = if shiftedMonth < 10 { shiftedMonth + 2 } else { shiftedMonth - 10 }
    let fullYear = year + era * 400 + if month < 2 { 1 } else { 0 }
    @copy(to, @word("SunMonTueWedThuFriSat") + 16 + (days + 4) % 7 * 3, 3)
    @copy(to + 3, @word(", ") + 16, 2)
    @http_two(to + 5, dayOfYear - (153 * shiftedMonth + 2) / 5 + 1)
    @store_byte(to + 7, 32)
    @copy(to + 8, @word("JanFebMarAprMayJunJulAugSepOctNovDec") + 16 + month * 3, 3)
    @store_byte(to + 11, 32)
    @http_two(to + 12, fullYear / 100)
    @http_two(to + 14, fullYear % 100)
    @store_byte(to + 16, 32)
    @http_two(to + 17, second / 3600)
    @store_byte(to + 19, 58)
    @http_two(to + 20, second / 60 % 60)
    @store_byte(to + 22, 58)
    @http_two(to + 23, second % 60)
    @copy(to + 25, @word(" GMT") + 16, 4)
    month
}

fn @http_two(to: int, number: int) {
    @store_byte(to, 48 + number / 10)
    @store_byte(to + 1, 48 + number % 10)
}

// All headers of a request, in their order, also one that is there several times.
fn http.headers(request: http.Request): list<http.Header> {
    let mut headers: list<http.Header> = []
    // What clients send has only `\r\n`. A test may have written `\n`.
    for line in request.head.lines() {
        let colon = line.indexOf(":") ?? continue
        if colon > 0 { headers.push(http.Header { name: line.slice(0, colon), value: line.slice(colon + 1).trim() }) }
    }
    return headers
}

// Those of them that go on to another server, or back to the client. The others are about one connection only, as `Connection` itself
// and all that it names, or are written by whoever sends the next one.
fn http.passOn(headers: list<http.Header>): list<http.Header> {
    let mut own = ["connection", "keep-alive", "proxy-connection", "proxy-authenticate", "proxy-authorization", "te", "trailer", "transfer-encoding", "upgrade", "host", "content-length", "expect"]
    for header in headers {
        if header.name.lower() == "connection" { for name in header.value.split(",") { own.push(name.trim().lower()) } }
    }
    let mut others: list<http.Header> = []
    for header in headers {
        // A tab is as good as a space, and nobody here sends one.
        if !own.contains(header.name.lower()) { others.push(http.Header { name: header.name, value: header.value.replace("\t", " ") }) }
    }
    return others
}
