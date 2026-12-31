// A client for HTTP/1.1: http.get, http.post and http.send. With https it speaks TLS 1.3, which is in tls.pep.
//
// Each call has a connection of its own, which is closed at its end. In a task of a server it waits as a query does,
// and others go on meanwhile. Everything it needs is in the scratch memory of its task, so nothing is left behind.
//
// Inside, what goes wrong is written down in the connection, and only http.send makes a failure of it: so a
// connection is always closed again.

// What to ask for. `query` comes after the `?` of the address, and `form` is a body as an HTML form sends it, also
// with files in `uploads`. `seconds` is the
// time for everything, and `connectSeconds` that until the server is there. With `retries` it asks again after `pause` seconds when the
// server cannot be reached or has a problem of its own, or when the server says to, if that is not after `pauseLimit`. `limit` is how many bytes the body of the answer may have.
struct http.Call {
    url: string
    method: string = "GET"
    query: map<string, string> = []
    headers: list<http.Header> = []
    body: string = ""
    type: string = "application/json"
    form: map<string, string> = []
    uploads: list<http.Upload> = []
    token: string = ""
    user: string = ""
    password: string = ""
    seconds: int = 30
    connectSeconds: int = 10
    retries: int = 0
    pause: int = 1
    pauseLimit: int = 60
    follow: bool = false
    limit: int = 10485760
    verify: bool = true
    trust: string = "" // OPEN: file: string = ""
}

// What kind of thing went wrong: the call itself, finding the host, the connection to it, the time, its certificate, an
// answer that is not right, or one that is too large.
enum http.Reason { Call, Host, Connection, Time, Certificate, Answer, Size }

// `tries` is how often it asked, and 0 for a call that cannot be sent.
error http.Failed { reason: http.Reason, problem: string, tries: int = 0 }

fn http.get(url: string): http.Response fails http.Failed { http.send(http.Call { url: url })? }

// Sends JSON. For another body, or more to say, there is http.send.
fn http.post(url: string, body: string): http.Response fails http.Failed { http.send(http.Call { url: url, method: "POST", body: body })? }

fn http.postForm(url: string, form: map<string, string>): http.Response fails http.Failed { http.send(http.Call { url: url, method: "POST", form: form })? }

// Whether the status is one of 200 to 299.
fn http.isOk(answer: http.Response): bool { answer.status >= 200 && answer.status < 300 }

// A header of an answer, whatever letters are large in its name. Its Content-Type is `type`.
fn http.headerOf(answer: http.Response, name: string): string? {
    for header in answer.headers {
        if header.name.lower() == name.lower() { return header.value }
    }
    if name.lower() == "content-type" && answer.type != "" { return answer.type }
    none
}

// What a client has to send back as the header `Cookie` after this answer, with `before` as what it has sent so far. A cookie that was taken away, as
// http.setCookie does with 0 seconds, is not in it any more. Paths, hosts and dates are not looked at.
fn http.cookiesOf(answer: http.Response, before: string = ""): string {
    let mut cookies: map<string, string> = []
    for cookie in before.split(";") { if let at = cookie.indexOf("=") { cookies[cookie.slice(0, at).trim()] = cookie.slice(at + 1).trim() } }
    for header in answer.headers {
        if header.name.lower() != "set-cookie" { continue }
        let parts = header.value.split(";").map(fn(part) { part.trim() })
        let at = parts[0].indexOf("=") ?? continue
        let name = parts[0].slice(0, at).trim()
        let isGone = parts.any(fn(part) { part.lower().startsWith("max-age=") && (part.slice(8).toInt() ?? 1) <= 0 })
        if isGone { cookies.remove(name) } else { cookies[name] = parts[0].slice(at + 1).trim() }
    }
    let mut all: list<string> = []
    for name, value in cookies { all.push(name + "=" + value) }
    all.join("; ")
}

fn http.send(call: http.Call): http.Response fails http.Failed {
    @client_settings(call)
    let problem: string = @value(@client_problem(call))
    if problem != "" { fail http.Failed { reason: http.Reason.Call, problem: problem } }
    let mut tries = 0
    while true {
        tries += 1
        let isLast = tries > call.retries
        let answer = @client_follow(call, tries) catch {
            http.Failed { reason, problem: why } -> {
                if isLast || !(reason == http.Reason.Host || reason == http.Reason.Connection || reason == http.Reason.Time) {
                    fail http.Failed { reason: reason, problem: why, tries: if reason == http.Reason.Call { 0 } else { tries } }
                }
                @client_pause(call.pause)
                continue
            }
        }
        if isLast || !(answer.status == 429 || answer.status >= 500) { return answer }
        let after = @client_after(answer) ?? call.pause
        // To ask before that is no use, and longer nobody here wants to wait. The answer says how long it would be.
        if after > call.pauseLimit && after != call.pause { return answer } // OPEN: @open_forget(answer)
        @client_pause(after)
    }
}

// How many seconds the server wants to be left alone, as a number or as a date, where it says so.
fn @client_after(answer: http.Response): int? {
    if answer.status != 429 && answer.status != 503 { return none }
    let text = http.headerOf(answer, "Retry-After") ?? return none
    let from = @word(text) + 16
    let mut digits = 0
    while digits < text.len && @load_byte(from + digits) >= 48 && @load_byte(from + digits) <= 57 { digits += 1 }
    if digits > 0 && digits == text.len { return text.toInt() ?? int.max }
    // `Fri, 25 Dec 2026 05:06:07 GMT`
    if text.len != 29 || !text.endsWith(" GMT") { return none }
    let mut month = 1
    while month < 13 && @equal(from + 8, @word("JanFebMarAprMayJunJulAugSepOctNovDec") + 13 + month * 3, 3) == 0 { month += 1 }
    let date = time.Date { year: @http_number(from + 12, 4), month, day: @http_number(from + 5, 2), hour: @http_number(from + 17, 2), minute: @http_number(from + 20, 2), second: @http_number(from + 23, 2) }
    if month == 13 || date.year < 1970 || date.day < 1 || date.hour < 0 || date.minute < 0 || date.second < 0 { return none }
    0.max(time.from(date) - time.now())
}

// The request that a server gets when this call is sent, for a test that gives it to a handler. So the address may also
// be only a path.
fn http.makeRequest(call: http.Call): http.Request { // OPEN: if call.file != "" { return http.makeRequest(@open_read(call)) } // UPLOADS: if @parts_has_file(call) { return http.makeRequest(@parts_read(call)) }
    let problem: string = @value(@client_problem(call))
    if problem != "" { @stop(@place(@word("")), @word(problem)) }
    let place = @client_place(@word(if call.url.startsWith("/") { "http://localhost" + call.url } else { call.url }))
    if @load(place) < 0 { @stop(@place(@word("")), @load(place + 8)) }
    @client_ask_for(place, call.query)
    let request = @client_request(call, place, call.method.upper(), true, true)
    let from = request + 16
    // `POST /path?query HTTP/1.1`, then the headers, an empty line and the body.
    let line = @find_byte(from, 13, @load(request + 8))
    let method = @find_byte(from, 32, line)
    let target = from + method + 1
    let size = line - method - 10
    let path = @find_byte(target, 63, size)
    let end = @find(request, @word("\r\n\r\n"), line) + 2
    http.Request {
        method: @value(@copied_text(from, method)),
        path: @value(@copied_text(target, path)),
        query: @value(if path == size { @word("") } else { @copied_text(target + path + 1, size - path - 1) }),
        head: @value(@copied_text(from + line + 2, end - line - 2)),
        body: @value(@copied_text(from + end + 2, @load(request + 8) - end - 2)),
    }
}

// One try, and where the answer says that something is elsewhere, up to five more if that is wanted.
fn @client_follow(call: http.Call, tries: int): http.Response fails http.Failed { // OPEN: if @load(@get(46) + 472) == 1 { return @open_follow(call, tries)? }
    let mut address = call.url
    let mut method = call.method.upper()
    let mut hasBody = true
    let mut isSame = true
    let mut count = 0
    let start = @client_clock()
    while true {
        // All that is raw here is gone at the end of the round. Only the address goes on to the next.
        let place = @client_place(@word(address))
        if @load(place) < 0 { fail http.Failed { reason: if count == 0 { http.Reason.Call } else { http.Reason.Answer }, problem: @value(@load(place + 8)) } }
        if count == 0 { @client_ask_for(place, call.query) }
        let c = @scratch(256)
        @fill(c, 0, 256)
        @store(c + 8, start + call.seconds * 1000)
        @store(c + 16, start + call.seconds * 1000)
        // ATTEMPT: @store(c + 8, @limit_first(@load(c + 8)))
        // ATTEMPT: @store(c + 16, @load(c + 8))
        let request = @client_request(call, place, method, hasBody, isSame)
        // Everything between these two is raw, so that nothing leaves in between.
        @client_talk(c, call, place, request, method == "HEAD")
        @client_close(c) // ATTEMPT: if @load(c + 24) != 0 && @load(c + 32) == 4 && @limit_was(@load(c + 8)) { @limit_tell() }
        if @load(c + 24) != 0 { fail http.Failed { reason: @client_reason(@load(c + 32)), problem: @value(@client_said(c, call)) } }
        let status = @load(c + 40)
        let to = if call.follow && (status == 301 || status == 302 || status == 303 || status == 307 || status == 308) { @client_location(c) } else { 0 }
        if to == 0 {
            let mut headers = @client_headers(c)
            // An answer to HEAD has no body, and how long that would be is what was asked: the one case where this header says something.
            if method == "HEAD" {
                let size = @client_value(c, "content-length")
                if size != 0 { headers.push(http.Header { name: "Content-Length", value: @value(@client_clean(size)) }) }
            }
            return http.Response { status: status, type: @value(@client_type(c)), body: @value(@client_body(c)), headers: headers, tries: tries }
        }
        count += 1
        if count > 5 { fail http.Failed { reason: http.Reason.Answer, problem: "The server sent the call to another address more than 5 times." } }
        let joined = @client_joined(place, to)
        let next = @client_place(joined)
        if @load(next) < 0 { fail http.Failed { reason: http.Reason.Answer, problem: "The server sent the call to an address that is not right." } }
        if @load(place) == 1 && @load(next) == 0 { fail http.Failed { reason: http.Reason.Answer, problem: "The server sent the call from https to http, where everybody can read it." } }
        let isThere = @load(next) == @load(place) && @load(next + 16) == @load(place + 16) && @same_text(@load(next + 8), @load(place + 8)) == 1
        // Only 307 and 308 say that the same is to be sent again.
        if status < 307 && method != "HEAD" && (status == 303 || method == "POST") {
            method = "GET"
            hasBody = false
        }
        if !isThere {
            // The other one is somebody else, whom neither the headers nor the body are for.
            isSame = false // OPEN: if hasBody && call.file != "" { fail http.Failed { reason: http.Reason.Answer, problem: "The server sent the call with its body to another host. Ask that one yourself if you trust it." } }
            if hasBody && (call.body != "" || @client_has_form(call)) { fail http.Failed { reason: http.Reason.Answer, problem: "The server sent the call with its body to another host. Ask that one yourself if you trust it." } }
        }
        address = @value(joined)
    }
}

fn @client_reason(number: int): http.Reason {
    match number {
        1 -> http.Reason.Call
        2 -> http.Reason.Host
        3 -> http.Reason.Connection
        4 -> http.Reason.Time
        5 -> http.Reason.Certificate
        6 -> http.Reason.Answer
        _ -> http.Reason.Size
    }
}

// What is a mistake of the program, and not of the data it works with.
fn @client_settings(call: http.Call) {
    if call.seconds < 1 || call.seconds > 86400 || call.connectSeconds < 1 || call.connectSeconds > 86400 { @stop(@place(@word("")), @word("The `seconds` and the `connectSeconds` of a call can be 1 to 86400.")) }
    if call.retries < 0 || call.pause < 0 || call.pause > 86400 { @stop(@place(@word("")), @word("The `retries` and the `pause` of a call cannot be below 0, and a pause is at most 86400 seconds.")) }
    if call.pauseLimit < 0 || call.pauseLimit > 86400 { @stop(@place(@word("")), @word("The `pauseLimit` of a call can be 0 to 86400 seconds. This one is {call.pauseLimit}.")) }
    if call.limit < 0 || call.limit > 104857600 { @stop(@place(@word("")), @word("The `limit` of a call can be 0 to 104857600 bytes, which is 100 MB. This one is {call.limit}.")) }
}

// Why a call cannot be sent, or "". What a stranger wrote must not add a header or a second request.
fn @client_problem(call: http.Call): int {
    let names = @scratch(256)
    @fill(names, 0, 256)
    @http_name_bytes(names)
    let method = @word(call.method)
    if call.method == "" || !@http_is_name(names, method + 16, call.method.len) || call.method == "CONNECT" { return @word("`{call.method}` cannot be the method of a call.") }
    if call.body != "" && call.uploads.len > 0 { return @word("A call has a `body` or `uploads`, and not both.") }
    if call.body != "" && call.form.len > 0 { return @word("A call has a `body` or a `form`, and not both.") }
    if call.token != "" && call.user != "" { return @word("A call has a `token` or a `user`, and not both.") }
    if call.user.contains(":") { return @word("The `user` of a call cannot have a `:` in it.") } // OPEN: if call.file != "" && @open_file_problem(call) != "" { return @word(@open_file_problem(call)) }
    if @http_has_control(@word(call.type)) || @http_has_control(@word(call.token)) { return @word("The `type` or the `token` of a call has a new line or another control character in it.") }
    if call.uploads.len > 0 {
        let verb = call.method.upper()
        if verb == "GET" || verb == "HEAD" { return @word("A call with `uploads` needs a `method` that sends a body, such as \"POST\".") }
        for name, value in call.form {
            if @http_has_control(@word(name)) { return @word("The name of a field in the `form` of a call has a new line or another control character in it.") }
        }
        for upload in call.uploads { // UPLOADS: if @parts_problem(upload) != "" { return @word(@parts_problem(upload)) }
            if @http_has_control(@word(upload.name)) || @http_has_control(@word(upload.file)) || @http_has_control(@word(upload.type)) {
                return @word("The `name`, the `file` or the `type` of an upload has a new line or another control character in it.")
            }
        }
    }
    for header in call.headers {
        let name = @word(header.name)
        if header.name == "" || !@http_is_name(names, name + 16, header.name.len) { return @word("`{header.name}` cannot be the name of a header.") }
        if @http_has_control(@word(header.value)) { return @word("The header `{header.name}` has a new line or another control character in it.") }
        let small = header.name.lower()
        if small == "host" || small == "content-length" || small == "transfer-encoding" || small == "connection" { return @word("Pep writes the header `{header.name}` itself.") }
        if small == "content-type" && call.uploads.len > 0 { return @word("Pep writes the header `{header.name}` of a call with `uploads` itself.") }
        if small == "authorization" && (call.token != "" || call.user != "") { return @word("A call has a `token`, a `user` or the header `Authorization`, and only one of them.") }
    }
    @word("")
}

// Milliseconds that only go forward.
fn @client_clock(): int {
    let mark = @get(0)
    let memory = @scratch(16)
    @call(228, 1, memory, 0)
    let now = @load(memory) * 1000 + @load(memory + 8) / 1000000
    @set(0, mark)
    now
}

fn @client_pause(seconds: int) {
    if seconds == 0 { return }
    if @get(46) != @get(45) { // ASYNC: @limit_arm(@limit_first(@limit_clock() + seconds * 1000))
        // When that was the end of an async.attempt, the next try finds no time left and says so.
        @task_wait(seconds)
        return
    }
    let time = @scratch(16)
    @store(time, seconds)
    @store(time + 8, 0)
    @call(35, time, 0, 0)
}

// Addresses
//
// A place is 0 whether it is https, or -1 when the address is not right, 8 the host in small letters, or what is wrong, 16 the
// port, 24 what comes after that, from the `/` on, and 32 the host as it stands in a request.

fn @client_place(url: int): int {
    let text: string = @value(url)
    let place = @scratch(40)
    @store(place, -1)
    let start = text.slice(0, 8).lower()
    let isSecure = start == "https://"
    let given: string = @value(@client_shown(url))
    @store(place + 8, @word("An address starts with https:// or http://, and this one is `{given}`."))
    if !isSecure && !start.startsWith("http://") { return place }
    let rest = text.slice(if isSecure { 8 } else { 7 })
    let mut end = 0
    while end < rest.len {
        let byte = @load_byte(@word(rest) + 16 + end)
        if byte == 47 || byte == 63 || byte == 35 { break }
        end += 1
    }
    let host = rest.slice(0, end)
    if host.contains("@") {
        @store(place + 8, @word("An address with a name and a password in it is not safe. Use the `user` and the `password` of http.Call."))
        return place
    }
    // [::1]:8080 or example.com:8080
    let colon = host.lastIndexOf(":") ?? -1
    let bracket = host.lastIndexOf("]") ?? -1
    let hasPort = colon > bracket
    let mut name = (if hasPort { host.slice(0, colon) } else { host }).lower()
    let shown = name
    if name.startsWith("[") && name.endsWith("]") {
        name = name.slice(1, -1)
        if !name.contains(":") { name = "" }
    } else if name.contains(":") {
        name = ""
    }
    // A dot at the end says that nothing comes after it, which is so anyway.
    if name.endsWith(".") { name = name.slice(0, -1) }
    let port = if hasPort && host.len > colon + 1 { @http_number(@word(host) + 17 + colon, host.len - colon - 1) } else if isSecure { 443 } else { 80 }
    if port < 1 || port > 65535 {
        @store(place + 8, @word("The port in this address is not one of 1 to 65535."))
        return place
    }
    if !@client_is_host(name) {
        @store(place + 8, @word("There is no host in this address, or one that cannot be."))
        return place
    }
    let after = rest.slice(end)
    let target = after.slice(0, after.indexOf("#") ?? after.len)
    @store(place, if isSecure { 1 } else { 0 })
    @store(place + 8, @copy_plain(@word(name)))
    @store(place + 16, port)
    @store(place + 24, @client_target(@word(if target.startsWith("/") { target } else { "/" + target })))
    @store(place + 32, @copy_plain(@word(if port == (if isSecure { 443 } else { 80 }) { shown } else { "{shown}:{port}" })))
    place
}

// A text in scratch memory, whatever it comes from. What the raw operations keep is nothing the compiler knows of.
fn @copy_plain(text: int): int { @copied_text(text + 16, @load(text + 8)) }

fn @client_is_host(name: string): bool {
    if name == "" || name.len > 253 { return false }
    if name.contains(":") { return @client_ip(@word(name)) != 0 }
    let mut before = 46
    for i in 0..name.len {
        let byte = @load_byte(@word(name) + 16 + i)
        let isLetter = (byte >= 97 && byte <= 122) || (byte >= 48 && byte <= 57) || byte == 45 || byte == 95
        // Never two dots next to each other.
        if !isLetter && (byte != 46 || before == 46) { return false }
        before = byte
    }
    true
}

// What cannot stand in the first line of a request is written with a `%`: spaces, control characters and all that is no ASCII.
fn @client_target(text: int): int {
    let length = @load(text + 8)
    let new = @scratch(16 + length * 3)
    let mut to = new + 16
    for i in 0..length {
        let byte = @load_byte(text + 16 + i)
        if byte > 32 && byte < 127 {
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

// An address in a message: not all of a long one, and nothing that means something to a terminal.
fn @client_shown(url: int): int { @client_target(@slice(url, 0, 200)) }

fn @client_values(values: map<string, string>): string {
    let mut parts: list<string> = []
    for name, value in values { parts.push(name.urlEncode() + "=" + value.urlEncode()) }
    parts.join("&")
}

fn @client_has_form(call: http.Call): bool { call.form.len > 0 || call.uploads.len > 0 }

// What stands between the parts of a form with files. By chance it is in none of them, and that is checked as well.
fn @client_boundary(call: http.Call): string {
    let bytes = @scratch(16)
    while true {
        @chance(bytes, 16)
        let boundary: string = @value(@join(@word("Pep"), @hex_text(bytes, 16)))
        if !call.form.values().any(fn(value) { value.contains(boundary) }) && !call.uploads.any(fn(upload) { upload.body.contains(boundary) }) { return boundary }
    }
}

// Writes a form with files, and gives how long it is. To the place 0 it writes nothing.
fn @client_parts(to: int, call: http.Call, boundary: string): int {
    let mut at = 0
    for name, value in call.form { at = @client_part(to, at, "--{boundary}\r\nContent-Disposition: form-data; name={@client_quoted(name)}\r\n\r\n", value) }
    for upload in call.uploads {
        at = @client_part(to, at, "--{boundary}\r\n{@client_file_head(upload)}\r\n\r\n", upload.body)
    }
    let end = "--{boundary}--\r\n"
    if to != 0 { @http_put(to + at, @word(end)) }
    at + end.len
}

fn @client_file_head(upload: http.Upload): string {
    let type = if upload.type == "" { "" } else { "\r\nContent-Type: " + upload.type }
    "Content-Disposition: form-data; name={@client_quoted(upload.name)}; filename={@client_quoted(upload.file)}{type}"
}

fn @client_part(to: int, at: int, head: string, value: string): int {
    if to != 0 { @http_put(@http_put(@http_put(to + at, @word(head)), @word(value)), @word("\r\n")) }
    at + head.len + value.len + 2
}

// As @http_parameter reads it, and most others do.
fn @client_quoted(text: string): string { "\"" + text.replace("\\", "\\\\").replace("\"", "\\\"") + "\"" }

fn @client_ask_for(place: int, query: map<string, string>) {
    if query.len == 0 { return }
    let target: string = @value(@load(place + 24))
    let between = if !target.contains("?") { "?" } else if target.endsWith("?") || target.endsWith("&") { "" } else { "&" }
    @store(place + 24, @copy_plain(@word(target + between + @client_values(query))))
}

// Where a Location leads, from the place that it came from.
fn @client_joined(place: int, location: int): int {
    let to: string = @value(location)
    let host: string = @value(@load(place + 32))
    let scheme = if @load(place) == 1 { "https:" } else { "http:" }
    let small = to.slice(0, 8).lower()
    if small.startsWith("http://") || small == "https://" { return location }
    if to.startsWith("//") { return @copy_plain(@word(scheme + to)) }
    let target: string = @value(@load(place + 24))
    let path = target.slice(0, target.indexOf("?") ?? target.len)
    let next = if to.startsWith("/") { to } else if to.startsWith("?") { path + to } else { path.slice(0, (path.lastIndexOf("/") ?? 0) + 1) + to }
    let end = next.indexOf("?") ?? next.len
    let mut parts: list<string> = []
    let all = next.slice(1, end).split("/")
    for i, part in all {
        let isLast = i == all.len - 1
        if part == ".." { parts.pop() } else if part != "." { parts.push(part) }
        if isLast && (part == ".." || part == ".") { parts.push("") }
    }
    @copy_plain(@word(scheme + "//" + host + "/" + parts.join("/") + next.slice(end)))
}

// The request

fn @client_request(call: http.Call, place: int, method: string, hasBody: bool, isSame: bool): int { // OPEN: @store(@get(46) + 480, 0) // UPLOADS: @store(@get(46) + 1048, 0)
    let target: string = @value(@load(place + 24))
    let host: string = @value(@load(place + 32))
    let mut text = "{method} {target} HTTP/1.1\r\nHost: {host}\r\nConnection: close\r\n"
    let mut hasAgent = false
    let mut hasType = false
    // Those are for the host that was asked for, and for no other that it leads to.
    if isSame {
        for header in call.headers {
            let small = header.name.lower()
            if small == "user-agent" { hasAgent = true }
            if small == "content-type" {
                hasType = true
                if !hasBody { continue }
            }
            text += header.name + ": " + header.value + "\r\n"
        }
        if call.token != "" { text += "Authorization: Bearer " + call.token + "\r\n" }
        if call.user != "" { text += "Authorization: Basic " + (call.user + ":" + call.password).base64() + "\r\n" }
    }
    if !hasAgent { text += "User-Agent: Pep\r\n" } // OPEN: if hasBody && call.file != "" { return @open_request(call, text, hasType) }
    // UPLOADS: if hasBody && @parts_has_file(call) { return @parts_request(call, text) }
    if hasBody && call.uploads.len > 0 {
        let boundary = @client_boundary(call)
        let size = @client_parts(0, call, boundary)
        text += "Content-Length: {size}\r\nContent-Type: multipart/form-data; boundary={boundary}\r\n\r\n"
        // The files are only copied once, as they can be large.
        let request = @scratch(16 + text.len + size)
        @store(request, 0)
        @store(request + 8, text.len + size)
        @client_parts(@http_put(request + 16, @word(text)), call, boundary)
        return request
    }
    let body = if !hasBody { "" } else if call.form.len > 0 { @client_values(call.form) } else { call.body }
    if body != "" || method == "POST" || method == "PUT" || method == "PATCH" { text += "Content-Length: {body.len}\r\n" }
    if body != "" && !hasType { text += "Content-Type: " + (if call.form.len > 0 { "application/x-www-form-urlencoded" } else { call.type }) + "\r\n" }
    @copy_plain(@word(text + "\r\n" + body))
}

// A connection
//
// `c`: 0 its file and one more, or 0, 8 until when it has time, in milliseconds, and 16 until when everything has, 24 what went wrong, or
// 0, and 32 of which kind that is, as in @client_reason. 40 the status of the answer, 48 and 56 where its headers start and
// end, 64 to 240 what tls.pep keeps, 248 a place with where its body is and how long, or a 1 for one of net.pep, a 2 for one of talks.pep and a 3 for one of socketClient.pep.

// Always gives -1.
fn @link_wrong(c: int, reason: int, problem: int): int {
    if @load(c + 24) == 0 {
        @store(c + 24, problem)
        @store(c + 32, reason)
    }
    -1
}

fn @link_is_late(c: int): bool {
    if @client_clock() < @load(c + 8) { return false }
    @link_wrong(c, 4, @word(""))
    true
}

// What went wrong, for whoever called. What took too long is said here, as only the call knows how long that was.
fn @client_said(c: int, call: http.Call): int {
    if @load(c + 32) != 4 { return @load(c + 24) }
    if @load(c + 8) < @load(c + 16) { @word("The server was not there within {call.connectSeconds} seconds.") } else { @word("There was no complete answer within {call.seconds} seconds.") }
}

// Waits until there is something to read, or room to write.
fn @link_wait(c: int, writing: int): bool { // CLIENTS: if @load(c + 248) == 3 { return @socket_comes_back(c) } // TALKS: if writing == 0 && @talk_stops(c) { return false }
    let left = @load(c + 8) - @client_clock()
    // The loop alone looks at the clock once a second, and the time of the call may be over before that of an async.attempt.
    // ASYNC: if left > 0 { @limit_arm(@load(c + 8)) } // NET: if left > 0 && writing == 1 { return @net_wait_for_room(c, left) } // NET: if left > 0 && (@load(c + 248) == 1 || @load(c + 248) == 2) { @net_gives_back(c - 1024) } // TALKS: @talk_rests(c, 1)
    if left > 0 { @wait_for(@load(c) - 1, writing, (left + 999) / 1000) } // TALKS: @talk_rests(c, 0)
    // It can also be nothing at all, and then whoever asked tries again.
    !@link_is_late(c)
}

// Sends all of it, as it is.
fn @link_write(c: int, from: int, length: int): bool { // CLIENTS: if @load(c + 248) == 3 { return @socket_out(@load(c - 776), from, length) }
    let mut at = 0
    while at < length {
        // Without a signal when the other side is gone.
        let count = @syscall(44, @load(c) - 1, from + at, length - at, 16384, 0, 0)
        if count > 0 {
            at += count
        } else if count == -11 {
            if !@link_wait(c, 1) { return false }
        } else if count != -4 {
            @link_wrong(c, 3, @word("The server closed the connection."))
            return false
        }
    }
    true
}

// What comes in, as it is: how many bytes, 0 at the end, or -1.
fn @link_read(c: int, to: int, room: int): int {
    while true {
        let count = @call(0, @load(c) - 1, to, room)
        if count >= 0 { return count }
        if count == -11 {
            if !@link_wait(c, 0) { return -1 }
        } else if count != -4 {
            return @link_wrong(c, 3, @word("The server broke off the connection."))
        }
    }
}

// Opens a socket to an address, or gives a number below 0. `kind` is 1 for TCP and 2 for UDP.
fn @link_open(c: int, kind: int, ip: int, port: int): int {
    let family = @load(ip)
    let socket = @call(41, family, kind + 526336, 0)
    if socket < 0 { return socket }
    if socket > 65535 {
        @call(3, socket, 0, 0)
        return -24
    }
    @store(c, socket + 1)
    if kind == 1 { @in_segments(socket, if family == 2 { @load_byte(ip + 8) } else { 0 }) }
    // MOMENT: @store(@get(46) + 360, socket)
    let address = @scratch(32)
    @fill(address, 0, 32)
    @store_byte(address, family)
    @put_two(address + 2, port)
    @copy(address + (if family == 2 { 4 } else { 8 }), ip + 8, if family == 2 { 4 } else { 16 }) // NET: if @load(c + 248) == 1 { @copy(c - 864, address, 28) }
    let started = @call(42, socket, address, if family == 2 { 16 } else { 28 })
    // Only now, as Linux says that a socket is ready when it is not even connecting.
    @watch(socket)
    started
}

fn @link_close(c: int) {
    if @load(c) == 0 { return }
    @unwatch(@load(c) - 1)
    @call(3, @load(c) - 1, 0, 0)
    // MOMENT: @store(@get(46) + 360, 0)
    @store(c, 0)
}

fn @client_close(c: int) { // OPEN: @open_end_file()
    if @load(c) != 0 && @load(c + 136) != 0 { @tls_close(c) }
    @link_close(c)
}

// All of a call: finds the host, connects, sends the request and reads the answer. What comes of it is in the connection.
fn @client_talk(c: int, call: http.Call, place: int, request: int, isHead: bool) {
    // The answer once here and once as what the call gives, and some more for all that is in between.
    let room = call.limit + 262144
    if room + call.limit + 4194304 > @get(48) - @get(0) {
        @link_wrong(c, 7, @word("There is no room for an answer of up to {call.limit} bytes. Give the call a smaller `limit`."))
        return
    }
    let whole = @load(c + 16)
    let first = @client_clock() + call.connectSeconds * 1000
    if first < whole { @store(c + 8, first) }
    if !@client_connect(c, @load(place + 8), @load(place + 16)) { return }
    let isSecure = @load(place) == 1
    if isSecure && !@tls_open(c, @load(place + 8), call.verify, @word(call.trust)) { return }
    @store(c + 8, whole)
    let isSent = if isSecure { @tls_send(c, request + 16, @load(request + 8)) } else { @link_write(c, request + 16, @load(request + 8)) }
    if !isSent {
        if isSecure || @load(c + 32) != 3 { return }
        // It may have answered already, and not want the rest.
        @store(c + 24, 0)
    } // OPEN: if @load(@get(46) + 480) != 0 && !@open_give_file(c, isSecure) { return } // UPLOADS: if @load(@get(46) + 1048) != 0 && !@parts_send(c, isSecure, call, request) { return }
    @client_read(c, isSecure, @scratch(room), room, call.limit, isHead)
}

// Connects to the first address of the host that answers.
fn @client_connect(c: int, host: int, port: int): bool {
    let until = @load(c + 8)
    let ips = @scratch(8 * 24)
    // What was wrong with the first one is what is told.
    let mut first = 0
    // Addresses with four numbers first, and only without those, or when none works, the long ones.
    for family in [2, 10] {
        let count = @client_find(c, host, family, ips)
        if count < 0 {
            if first != 0 && @load(c + 32) != 4 { @store(c + 24, first) }
            return false
        }
        for i in 0..count {
            // One that never answers must not take all the time from the others.
            let now = @client_clock()
            let isLast = i == count - 1
            if !isLast { @store(c + 8, now + (until - now) / 2) }
            let started = @link_open(c, 1, ips + i * 24, port)
            let mut problem = started
            if started == -115 {
                problem = -110
                if @link_wait(c, 1) {
                    // SO_ERROR: whether it worked.
                    let memory = @scratch(16)
                    @store(memory, 0)
                    @store(memory + 8, 4)
                    @syscall(55, @load(c) - 1, 1, 4, memory, memory + 8, 0)
                    problem = -(@load(memory) & 4294967295)
                }
            }
            @store(c + 8, until)
            if problem == 0 {
                // TCP_NODELAY: what is sent goes out, and never waits for more.
                let one = @scratch(8)
                @store(one, 1)
                @syscall(54, @load(c) - 1, 6, 1, one, 4, 0)
                // What went wrong with others does not count any more.
                @store(c + 24, 0)
                return true
            }
            @link_close(c)
            if problem == -110 && @client_clock() >= until { return false }
            @store(c + 24, 0)
            if first == 0 { first = @client_no_link(host, port, problem) }
        }
    }
    if first == 0 { @link_wrong(c, 2, @join(@join(@word("There is no host `"), host), @word("`."))) } else { @link_wrong(c, 3, first) }
    false
}

fn @client_no_link(host: int, port: int, problem: int): int {
    let name: string = @value(host)
    @word(if problem == -111 {
        "Nothing listens at {name} on port {port}."
    } else if problem == -110 {
        "{name} does not answer on port {port}."
    } else if problem == -101 || problem == -113 {
        "There is no way to {name} from here."
    } else if problem == -24 || problem == -23 {
        "Linux gives no more files for connections."
    } else {
        "Cannot connect to {name} on port {port}: Linux error {-problem}."
    })
}

// Finding a host

// An address as it is written: 0 its family, 2 or 10, and from 8 on its 4 or 16 bytes. Or 0.
fn @client_ip(text: int): int {
    let from = text + 16
    let length = @load(text + 8)
    let ip = @scratch(24)
    @fill(ip, 0, 24)
    if @find_byte(from, 58, length) == length {
        @store(ip, 2)
        return if @ip_four(ip + 8, from, from + length) { ip } else { 0 }
    }
    @store(ip, 10)
    if @ip_eight(ip + 8, from, from + length) { ip } else { 0 }
}

// 127.0.0.1, with all four numbers and no zeros before them: some programs read those as octal.
fn @ip_four(to: int, from: int, end: int): bool {
    let mut at = from
    for i in 0..4 {
        if at > end { return false }
        let size = if i == 3 { end - at } else { @find_byte(at, 46, end - at) }
        let number = @http_number(at, size)
        if size > 3 || number < 0 || number > 255 || (size > 1 && @load_byte(at) == 48) { return false }
        @store_byte(to + i, number)
        at += size + 1
    }
    at == end + 1
}

// 2001:db8::1, also with the last part like 127.0.0.1.
fn @ip_eight(to: int, from: int, end: int): bool {
    let mut at = from
    let mut count = 0
    let mut gap = -1
    if at < end && @load_byte(at) == 58 {
        if at + 1 == end || @load_byte(at + 1) != 58 { return false }
        at += 1
    }
    while at < end {
        if @load_byte(at) == 58 {
            // The second of two next to each other: as many zeros as there is room for, and only once.
            if gap >= 0 { return false }
            gap = count
            at += 1
            continue
        }
        if count > 14 { return false }
        let size = @find_byte(at, 58, end - at)
        if at + size == end && @find_byte(at, 46, size) != size {
            if count > 12 || !@ip_four(to + count, at, end) { return false }
            count += 4
            at = end
            continue
        }
        if size < 1 || size > 4 { return false }
        let mut number = 0
        for i in 0..size {
            let digit = @hex_digit(@load_byte(at + i))
            if digit < 0 { return false }
            number = number * 16 + digit
        }
        @put_two(to + count, number)
        count += 2
        at += size
        if at < end {
            at += 1
            if at == end { return false }
        }
    }
    if gap < 0 { return count == 16 }
    if count > 14 { return false }
    // What came after the gap goes to the end.
    for i in 0..count - gap {
        @store_byte(to + 15 - i, @load_byte(to + count - 1 - i))
        @store_byte(to + count - 1 - i, 0)
    }
    true
}

// Up to 8 addresses of this family, 24 bytes each as @client_ip gives them. How many, or -1.
fn @client_find(c: int, host: int, family: int, to: int): int {
    let own = @client_ip(host)
    if own != 0 {
        if @load(own) != family { return 0 }
        @copy(to, own, 24)
        return 1
    }
    let files = @scratch(65536)
    let length = @read_into(@word("/etc/hosts"), files, 65536)
    let known = @hosts_find(files, if length < 0 { 0 } else { length }, host, family, to)
    if known > 0 { return known }
    let name: string = @value(host)
    if name == "localhost" || name.endsWith(".localhost") {
        @copy(to, @client_ip(@word(if family == 2 { "127.0.0.1" } else { "::1" })), 24)
        return 1
    }
    let servers = @scratch(72)
    let size = @read_into(@word("/etc/resolv.conf"), files, 65536)
    let mut count = @dns_servers(files, if size < 0 { 0 } else { size }, servers)
    if count == 0 {
        @copy(servers, @client_ip(@word("127.0.0.1")), 24)
        count = 1
    }
    @dns_find(c, servers, count, 53, host, family, to)
}

// Lines such as `127.0.0.1 localhost other # comment`.
fn @hosts_find(from: int, length: int, host: int, family: int, to: int): int {
    let end = from + length
    let mut at = from
    let mut count = 0
    while at < end {
        let line = @find_byte(at, 10, end - at)
        let last = at + @find_byte(at, 35, line)
        let mut place = at
        let mut ip = 0
        let mut word = 0
        while place < last && count < 8 {
            while place < last && @is_blank(@load_byte(place)) { place += 1 }
            let start = place
            while place < last && !@is_blank(@load_byte(place)) { place += 1 }
            if place == start { break }
            if word == 0 {
                ip = @client_ip(@copied_text(start, place - start))
                if ip == 0 || @load(ip) != family { break }
            } else if place - start == @load(host + 8) && @is_small(start, host + 16, place - start) {
                @copy(to + count * 24, ip, 24)
                count += 1
                break
            }
            word += 1
        }
        at += line + 1
    }
    count
}

// The first three `nameserver` of resolv.conf.
fn @dns_servers(from: int, length: int, to: int): int {
    let text: string = @value(@copied_text(from, length))
    let mut count = 0
    for line in text.lines() {
        let words = line.replace("\t", " ").trim().split(" ")
        if words[0] != "nameserver" || count == 3 { continue }
        for word in words.slice(1) {
            if word == "" { continue }
            let ip = @client_ip(@word(word))
            if ip != 0 {
                @copy(to + count * 24, ip, 24)
                count += 1
            }
            break
        }
    }
    count
}

// DNS (RFC 1035)

// Asks one server after the other, all of them twice. How many addresses there are, or -1 when nobody has answered.
fn @dns_find(c: int, servers: int, count: int, port: int, host: int, family: int, to: int): int {
    // A name of parts, each with its length: at most 63, and 253 together, as @client_is_host has seen to.
    let question = @scratch(600)
    let end = @dns_question(question, host, if family == 2 { 1 } else { 28 })
    if end == 0 { return 0 }
    let packet = @scratch(4096)
    let until = @load(c + 8)
    for round in 0..2 {
        for i in 0..count {
            // Nobody can answer a question that he has not seen, as each has a number and a port of its own.
            @chance(question, 2)
            let started = @link_open(c, 2, servers + i * 24, port)
            let now = @client_clock()
            let own = now + 2000 + round * 2000
            @store(c + 8, if own < until { own } else { until })
            let mut found = -1
            if started == 0 && @call(1, @load(c) - 1, question, end - question) == end - question {
                while found == -1 {
                    // Not through @link_read: a server that is not there is no reason to give up.
                    let length = @call(0, @load(c) - 1, packet, 4096)
                    if length == -4 { continue }
                    if length == -11 {
                        if !@link_wait(c, 0) { break }
                        continue
                    }
                    if length < 0 { break }
                    found = @dns_answers(packet, length, question, end, family, to)
                    // Something that is no answer to this could be from anybody: go on listening, but not for ever.
                    if found == -1 && @link_is_late(c) { break }
                }
            }
            @link_close(c)
            @store(c + 8, until)
            @store(c + 24, 0)
            if found >= 0 { return found }
            if @client_clock() >= until { return @link_wrong(c, 4, @word("")) }
        }
    }
    @link_wrong(c, 2, @join(@join(@word("No DNS server could say where `"), host), @word("` is.")))
}

// Writes what to ask, and gives where it ends, or 0 when no host can have this name.
fn @dns_question(to: int, host: int, kind: int): int {
    @fill(to, 0, 12)
    // One question, the server is to ask others, and at the end it says how large the answer may be.
    @store_byte(to + 2, 1)
    @store_byte(to + 5, 1)
    @store_byte(to + 11, 1)
    let mut at = to + 12
    let mut from = host + 16
    let end = from + @load(host + 8)
    while from < end {
        let size = @find_byte(from, 46, end - from)
        if size < 1 || size > 63 { return 0 }
        @store_byte(at, size)
        @copy(at + 1, from, size)
        at += size + 1
        from += size + 1
    }
    @store_byte(at, 0)
    at = @put_two(at + 1, kind)
    at = @put_two(at, 1)
    @put_hex(at, "00002904d0000000000000")
}

// How many addresses are in an answer. -1 when it is none to this question, and -2 when the server could not say.
fn @dns_answers(packet: int, length: int, question: int, questionEnd: int, family: int, to: int): int {
    // The same number, and an answer.
    if length < 12 || @load_two(packet) != @load_two(question) || (@load_byte(packet + 2) & 248) != 128 { return -1 }
    // The question again, letter by letter. After it come the 11 bytes about the size.
    let size = questionEnd - question - 23
    if @load_two(packet + 4) != 1 || length < 12 + size || !@dns_same(packet + 12, question + 12, size) { return -1 }
    let result = @load_byte(packet + 3) & 15
    // 3: there is no such name.
    if result == 3 { return 0 }
    if result != 0 { return -2 }
    let kind = if family == 2 { 1 } else { 28 }
    let name = @scratch(256)
    let wanted = @scratch(256)
    @dns_name(packet, length, 12, wanted)
    let mut count = 0
    // A name can stand for another one, and that for a third.
    for i in 0..9 {
        let mut at = 12 + size
        let mut isMoved = false
        for j in 0..@load_two(packet + 6) {
            at = @dns_name(packet, length, at, name)
            if at < 0 || at + 10 > length { break }
            let bytes = @load_two(packet + at + 8)
            let data = at + 10
            if data + bytes > length { break }
            if @load_two(packet + at + 2) == 1 && @dns_same(name, wanted, 256) {
                let what = @load_two(packet + at)
                if what == kind && bytes == (if family == 2 { 4 } else { 16 }) && count < 8 {
                    @store(to + count * 24, family)
                    @copy(to + count * 24 + 8, packet + data, bytes)
                    count += 1
                } else if what == 5 && !isMoved && count == 0 {
                    let next = @scratch(256)
                    if @dns_name(packet, length, data, next) == data + bytes {
                        @copy(wanted, next, 256)
                        isMoved = true
                    }
                }
            }
            at = data + bytes
        }
        if count > 0 { return count }
        // One that did not fit into the packet is not one that is not there.
        if !isMoved { return if (@load_byte(packet + 2) & 2) == 0 { 0 } else { -2 } }
    }
    0
}

// Whether the bytes are the same, for letters whether they are large or not.
fn @dns_same(a: int, b: int, length: int): bool { @http_same_name(a, b, length) }

// Copies the name at this place, with what it points to, into 256 bytes that are zero after it. Gives where it ends, or -1.
fn @dns_name(packet: int, length: int, from: int, to: int): int {
    @fill(to, 0, 256)
    let mut at = from
    let mut size = 0
    let mut end = -1
    // Each step only goes back, so it never turns in a circle.
    let mut limit = from
    while at < length {
        let count = @load_byte(packet + at)
        if count == 0 { return if end < 0 { at + 1 } else { end } }
        if count >= 192 {
            if at + 1 >= length { return -1 }
            let next = (count - 192) * 256 + @load_byte(packet + at + 1)
            if next >= limit { return -1 }
            if end < 0 { end = at + 2 }
            at = next
            limit = next
            continue
        }
        if count > 63 || at + 1 + count > length || size + 1 + count > 254 { return -1 }
        @copy(to + size, packet + at, count + 1)
        size += count + 1
        at += count + 1
    }
    -1
}

// Reading the answer

fn @client_read(c: int, isSecure: bool, data: int, room: int, limit: int, isHead: bool) {
    // What the server part keeps about a request, as far as its functions need it here.
    let s = @scratch(2304)
    @fill(s, 0, 2304)
    @http_name_bytes(s + 2048)
    @store(s + 112, limit)
    let mut start = 0
    let mut total = 0
    // 0 the head, 1 a length, 2 chunks, 3 until the end.
    let mut kind = 0
    let mut body = 0
    let mut length = 0
    let chunks = @scratch(56)
    while true {
        if kind == 0 && total > start {
            let size = @client_head(c, s, data + start, total - start)
            if size < 0 { return }
            if size > 0 {
                let status = @load(c + 40)
                if status < 200 {
                    // Something in between, such as "go on": the answer itself comes after it.
                    if status == 101 {
                        @client_bad(c, @word("The server wants to speak something else than HTTP."))
                        return
                    }
                    start += size
                    if start > 65536 {
                        @client_bad(c, @word("The server sent more than 64 KB before its answer."))
                        return
                    }
                    continue
                }
                body = start + size
                if isHead || status == 204 || status == 304 {
                    @client_got(c, data + body, 0)
                    return
                }
                kind = if @load(s + 360) == 1 { 2 } else if @load(s + 272) == 1 { 1 } else { 3 }
                length = @load(s + 232)
                if length > limit {
                    @client_large(c, limit)
                    return
                }
                @store(chunks, body)
                @store(chunks + 8, body)
                @store(chunks + 16, 0)
                @store(chunks + 24, 1)
                @store(chunks + 32, 0)
                @store(chunks + 40, 0)
                @store(chunks + 48, body)
            }
        }
        if kind == 1 && total - body >= length {
            @client_got(c, data + body, length)
            return
        }
        if kind == 2 {
            @http_chunks(s, chunks, data, total)
            let next = @load(chunks + 24)
            if next == -413 {
                @client_large(c, limit)
                return
            }
            if next < 0 {
                @client_bad(c, @word("The body of the answer is in chunks that are not right."))
                return
            }
            if next == 5 {
                @client_got(c, data + body, @load(chunks + 8) - body)
                return
            }
            total = @load(chunks + 40)
        }
        if kind == 3 && total - body > limit {
            @client_large(c, limit)
            return
        }
        // There is always room for one more record: more than the head, the body and a line between chunks is never kept.
        if room - total < 16640 {
            @client_large(c, limit)
            return
        }
        let count = if isSecure { @tls_receive(c, data + total) } else { @link_read(c, data + total, if room - total < 1048576 { room - total } else { 1048576 }) }
        if count < 0 { return }
        if !isSecure && @link_is_late(c) { return }
        if count == 0 {
            if kind == 3 {
                @client_got(c, data + body, total - body)
                return
            }
            if total == 0 { @link_wrong(c, 3, @word("The server closed the connection without an answer.")) } else { @client_bad(c, @word("The connection ended before the answer was complete.")) }
            return
        }
        total += count
    }
}

fn @client_bad(c: int, problem: int) { @link_wrong(c, 6, problem) }

fn @client_large(c: int, limit: int) { @link_wrong(c, 7, @word("The answer has more than {limit} bytes. If that is right, give the call a larger `limit`.")) }

fn @client_got(c: int, body: int, length: int) {
    let got = @scratch(16)
    @store(got, body)
    @store(got + 8, length)
    @store(c + 248, got)
}

// Reads the head of an answer: how long it is, 0 when there has to come more, or -1. What it says about the body goes where the server part
// has it for a request.
fn @client_head(c: int, s: int, data: int, total: int): int {
    @store(s + 232, 0)
    @store(s + 272, 0)
    @store(s + 360, 0)
    let mut at = 0
    let mut count = 0
    while true {
        if at > 65536 { return @link_wrong(c, 7, @word("The headers of the answer have more than 64 KB.")) }
        let mut length = @find_control(data + at, total - at)
        while at + length < total && @load_byte(data + at + length) == 9 {
            length += 1
            length += @find_control(data + at + length, total - at - length)
        }
        if at + length + 1 >= total {
            if at + length < total && @load_byte(data + at + length) != 13 { return @client_no_http(c) }
            if total > 65536 { return @link_wrong(c, 7, @word("The headers of the answer have more than 64 KB.")) }
            return 0
        }
        if @load_byte(data + at + length) != 13 || @load_byte(data + at + length + 1) != 10 { return @client_no_http(c) }
        let line = data + at
        at += length + 2
        if count == 0 {
            // HTTP/1.1 200 OK
            let status = if length < 12 || @equal(line, @word("HTTP/1.") + 16, 7) == 0 || @load_byte(line + 7) < 48 || @load_byte(line + 7) > 49 || @load_byte(line + 8) != 32 || (length > 12 && @load_byte(line + 12) != 32) { -1 } else { @http_number(line + 9, 3) }
            if status < 100 || status > 599 { return @client_no_http(c) }
            @store(c + 40, status)
            @store(c + 48, data + at)
        } else if length == 0 {
            @store(c + 56, data + at)
            break
        } else {
            let name = @find_byte(line, 58, length)
            if name == 0 || name == length || !@http_is_name(s + 2048, line, name) { return @client_no_http(c) }
            if !@client_field(s, line, name, length) { return @link_wrong(c, 6, @word("The answer says in more than one way how long it is.")) }
        }
        count += 1
    }
    if @load(s + 360) == 1 && @load(s + 272) == 1 { return @link_wrong(c, 6, @word("The answer says in more than one way how long it is.")) }
    at
}

fn @client_no_http(c: int): int { @link_wrong(c, 6, @word("The answer of the server is not HTTP.")) }

// The two headers that say where the body ends.
fn @client_field(s: int, line: int, name: int, length: int): bool {
    if name != 14 && name != 17 { return true }
    let mut value = line + name + 1
    let mut end = line + length
    while value < end && @http_is_space(@load_byte(value)) { value += 1 }
    while end > value && @http_is_space(@load_byte(end - 1)) { end -= 1 }
    if name == 14 && @http_same(line, @word("content-length"), 14) {
        let number = @http_number(value, end - value)
        if number < 0 || (@load(s + 272) == 1 && @load(s + 232) != number) { return false }
        @store(s + 272, 1)
        @store(s + 232, number)
    } else if name == 17 && @http_same(line, @word("transfer-encoding"), 17) {
        if end - value != 7 || !@http_same(value, @word("chunked"), 7) || @load(s + 360) == 1 { return false }
        @store(s + 360, 1)
    }
    true
}

// What the call gives

fn @client_body(c: int): int {
    let got = @load(c + 248)
    @copied_text(@load(got), @load(got + 8))
}

// The value of the first header with this name, or 0.
fn @client_value(c: int, name: string): int {
    let head = @copied_text(@load(c + 48), @load(c + 56) - @load(c + 48))
    @http_header(head, @word(name))
}

fn @client_type(c: int): int {
    let type = @client_value(c, "content-type")
    if type == 0 { @word("") } else { @client_clean(type) }
}

fn @client_location(c: int): int { @client_value(c, "location") }

// A tab is as good as a space, and the server part refuses it in what it sends.
fn @client_clean(text: int): int {
    for i in 0..@load(text + 8) { if @load_byte(text + 16 + i) == 9 { @store_byte(text + 16 + i, 32) } }
    text
}

// All but those about this one connection and those that a server writes itself, so that an answer can be passed on.
fn @client_headers(c: int): list<http.Header> {
    let mut headers: list<http.Header> = []
    let end = @load(c + 56) - 2
    let mut at = @load(c + 48)
    while at < end {
        let length = @find_byte(at, 13, end - at)
        let name = @find_byte(at, 58, length)
        let text = @copied_text(at, name)
        let isOfConnection = (name == 10 && @http_same(at, @word("keep-alive"), 10)) || (name == 7 && @http_same(at, @word("trailer"), 7)) || (name == 7 && @http_same(at, @word("upgrade"), 7))
        if !@http_is_own(text) && !isOfConnection {
            headers.push(http.Header { name: @value(text), value: @value(@client_clean(@trim(@copied_text(at + name + 1, length - name - 1)))) })
        }
        at += length + 2
    } // PASSING: headers = @client_passed(c, headers)
    return headers
}

// Without those that the `Connection` of the answer names, for a program that passes answers on.
fn @client_passed(c: int, headers: list<http.Header>): list<http.Header> {
    let head: string = @value(@copied_text(@load(c + 48), @load(c + 56) - @load(c + 48)))
    let own = http.headers(http.Request { head }).filter(fn(header) { header.name.lower() == "connection" })
    let others = http.passOn(own + headers)
    return others
}
