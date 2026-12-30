// Answers that are a file: http.file, and http.static for a folder of them.
//
// In a server such an answer has the number of an open file and no body. The server writes its head as always, and then the
// file goes from Linux to the client in pieces, @files_send, with the other connections in between. A small one goes out in
// one piece with its head. Outside of a server, as in a test that calls the handler, all of the file is the body.
//
// What follows FILES in a comment of http.pep is a line of its own in a program with this file: see Library.php.
//
// Words of the runtime: 35 is 1 in a worker of a server, 36 how many files were ever opened here. The table of open files,
// word 41, has for each of these: 0 a 3, 8 the number that `file` of the response has, which is never used twice, 16 how
// long it was when it was opened, 24 the place of the next one of this request, 32 from where on it is sent and 40 how much of it, 48 and 56 when it was
// changed, in seconds and the nanoseconds after those, 72 whether a client may ask for a part of it, and 80 whether the server writes an ETag. While it is sent, 64 is how many files and locks its request has left to it, as
// @http_held_by counts them. A task has at 400 the place of its first
// one, and at 408 that of the one that is its answer, if it is large. A connection has that from 96 on.

// This file, with the type that its name says. `headers` can have another `Content-Type`.
fn http.file(path: string, headers: map<string, string> = []): http.Response fails file.Problem {
    // All that takes memory of its own before the file is open: a mistake after that would leave it so.
    let mut type = @http_type_of(@value(@http_ending(@file_path(path))))
    let mut others: list<http.Header> = []
    for name, value in headers { if name.lower() == "content-type" { type = value } else { others.push(http.Header { name, value }) } }
    @room(16384)
    // open: to read, not waiting for a pipe, and closed when another program starts.
    let opened = @file_call(2, path, 526336, 0)
    if opened < 0 { fail file.Problem { path, problem: if opened == -24 { "too many files are open" } else { @file_problem(opened) } } }
    // fstat: what it is at 24 and its size at 48.
    let about = @scratch(144)
    let known = @call(5, opened, about, 0)
    if known < 0 {
        @call(3, opened, 0, 0)
        fail file.Problem { path, problem: @file_problem(known) }
    }
    let kind = @load_byte(about + 25) / 16
    if kind != 8 || opened > 65535 {
        @call(3, opened, 0, 0)
        fail file.Problem { path, problem: if kind == 8 { "too many files are open" } else if kind == 4 { @file_problem(-21) } else { "it is no file with an end, but a device or a pipe" } }
    }
    @files_answer(opened, about, type, others)
}

// The file in this folder that the path asks for, or `none` so that the handler goes on. A path that ends with
// `/` asks for its index.html. What starts with a dot is never there, and neither is what is outside of the folder,
// also when a link in it leads there.
fn http.static(request: http.Request, folder: string): http.Response? {
    if request.method != "GET" && request.method != "HEAD" { return none }
    let path = @http_file_path(@word(request.path))
    if path == 0 { return none }
    let file = @http_open(folder, path)
    if file < 0 { return none }
    // fstat: what it is at 24, its size at 48 and when it changed at 88.
    let about = @scratch(144)
    let mut known = -4
    while known == -4 { known = @call(5, file, about, 0) }
    if known < 0 {
        // It is there, and Linux does not say what it is: that is not "no such file".
        @call(3, file, 0, 0)
        @stop(@place(@word("")), @word("http.static cannot read a file: Linux error {-known}."))
    }
    if @and(@load(about + 24), 61440) != 32768 {
        @call(3, file, 0, 0)
        return none
    }
    let mut headers: list<http.Header> = []
    let changed = @load(about + 88)
    // Years with four digits only.
    if changed >= 0 && changed < 253402300800 {
        let date = @scratch(48)
        @store(date, 0)
        @store(date + 8, 29)
        @http_date(date + 16, changed)
        headers.push(http.Header { name: "Last-Modified", value: @value(date) })
        // With If-None-Match the other one does not count, and that asks for something that no file here has.
        let since = if http.header(request, "If-None-Match") == none { http.header(request, "If-Modified-Since") ?? "" } else { "" }
        if @http_moment(@word(since)) >= @http_moment(date) {
            @call(3, file, 0, 0)
            return http.Response { status: 304, headers: headers }
        }
    }
    if file > 65535 {
        @call(3, file, 0, 0)
        @stop(@place(@word("")), @word("http.static cannot open a file: too many are open."))
    }
    @files_answer(file, about, @http_type_of(@value(@http_ending(path))), headers)
}

// The place of a file inside of a folder, with a 0 after it for Linux, or 0 for a path that cannot be one. What
// is written in more than one way, or could mean something to Linux, is no such place: `//`, `.`, `..`, a `/` as `%2F`.
fn @http_file_path(text: int): int {
    let from = text + 16
    let length = @load(text + 8)
    if length == 0 || @load_byte(from) != 47 { return 0 }
    let path = @scratch(length + 16)
    let mut to = path
    let mut at = 1
    let mut isStart = true
    while at < length {
        let mut byte = @load_byte(from + at)
        at += 1
        if byte == 37 {
            let high = if at + 1 < length { @hex_digit(@load_byte(from + at)) } else { -1 }
            let low = if high >= 0 { @hex_digit(@load_byte(from + at + 1)) } else { -1 }
            if low < 0 { return 0 }
            byte = high * 16 + low
            at += 2
            if byte == 47 { return 0 }
        }
        if byte < 32 || byte == 92 || byte == 127 || (isStart && (byte == 46 || byte == 47)) { return 0 }
        isStart = byte == 47
        @store_byte(to, byte)
        to += 1
    }
    if isStart {
        @copy(to, @word("index.html") + 16, 10)
        to += 10
    }
    @store_byte(to, 0)
    path
}

// Opens it to read, or gives a number below 0 when there is no such file for others to see.
fn @http_open(folder: string, path: int): int {
    // Also for the headers of the request that http.static looks at while the file is open.
    @room(131072)
    let place = @scratch(folder.len + 1)
    @copy(place, @word(folder) + 16, folder.len)
    @store_byte(place + folder.len, 0)
    // open: only as a place to start from, which has to be a directory. Closed in programs that this one starts.
    let start = if @find_byte(place, 0, folder.len) != folder.len { -2 } else { @call(2, place, 2686976, 0) }
    if start == -2 || start == -20 { @stop(@place(@word("")), @word("There is no folder `{folder}` for http.static. A name without a / at its start counts from where the program was started.")) }
    if start < 0 { @stop(@place(@word("")), @word("http.static cannot open the folder `{folder}`: Linux error {-start}.")) }
    // openat2, where Linux itself takes care that nothing leads out of the folder, also when a link changes at
    // this moment. Not waiting, as for a pipe that would never end.
    let how = @scratch(24)
    @store(how, 526592)
    @store(how + 8, 0)
    @store(how + 16, 10)
    let mut file = -11
    for i in 0..10 { if file == -11 || file == -4 { file = @syscall(437, start, path, how, 24, 0, 0) } }
    // A filter in front of Linux, as systemd's RestrictSUIDSGID or a container, cannot look into what openat2 gets and says
    // that there is no such call. So does a Linux before 5.6. Then the path is walked here, with the same rules.
    if file == -38 { file = @http_walk(start, path) }
    @call(3, start, 0, 0)
    // No files left, no memory, or a disk that does not answer: that says nothing about this one.
    if file == -23 || file == -24 || file == -12 || file == -5 || file == -4 { @stop(@place(@word("")), @word("http.static cannot open a file: Linux error {-file}.")) }
    file
}

// As openat2 with "nothing above the start" (RESOLVE_BENEATH): one part of the path after the other, each from the
// folder that was opened for the part before, and never through a link, so nothing that changes meanwhile leads out. A
// link is read and its parts are walked in the same way; `..` goes back to a folder that was opened on the way, and
// above the start there is none. Linux x86-64: openat is 257 and readlinkat 267.
fn @http_walk(start: int, path: int): int {
    // The folders on the way, the start first: a path of less than 4096 bytes has at most 2047 of them.
    let folders = @scratch(2048 * 8)
    let mut depth = 0
    let mut current = start
    // What is still to walk. A link puts its parts in front.
    let mut rest = @scratch(8192)
    let mut other = @scratch(8192)
    // As Linux does with a path that long (ENAMETOOLONG): none of it is walked.
    let length = @find_byte(path, 0, 4096)
    if length == 4096 { return -36 }
    @copy(rest, path, length)
    @store_byte(rest + length, 0)
    let name = @scratch(256)
    let mut at = 0
    let mut links = 0
    let mut file = -2
    let mut isOver = false
    while !isOver {
        while @load_byte(rest + at) == 47 { at += 1 }
        let size = @find_byte(rest + at, 47, @find_byte(rest + at, 0, 8192))
        let mut after = at + size
        while @load_byte(rest + after) == 47 { after += 1 }
        let isLast = @load_byte(rest + after) == 0
        if size == 0 {
            // It ends with a folder, which is no file to send.
            isOver = true
        } else if size > 255 {
            file = -36
            isOver = true
        } else if size == 1 && @load_byte(rest + at) == 46 {
            at = after
        } else if size == 2 && @load_byte(rest + at) == 46 && @load_byte(rest + at + 1) == 46 {
            if depth == 0 {
                file = -18
                isOver = true
            } else {
                @call(3, current, 0, 0)
                depth -= 1
                current = @load(folders + depth * 8)
                at = after
            }
        } else {
            @copy(name, rest + at, size)
            @store_byte(name + size, 0)
            // The last one to read, without waiting for a pipe; the others only as a place to go on from (O_PATH), which
            // must be folders. Never through a link (O_NOFOLLOW), and closed in programs that this one starts.
            let mut opened = -4
            while opened == -4 { opened = @syscall(257, current, name, if isLast && size == after - at { 657664 } else { 2818048 }, 0, 0, 0) }
            let target = if opened == -40 || opened == -20 { @syscall(267, current, name, other, 4096, 0, 0) } else { -1 }
            if target > 0 {
                // A link. One that starts at the root leads out, as for openat2.
                links += 1
                let left = @find_byte(rest + after, 0, 8192)
                if links > 40 || target >= 4096 || @load_byte(other) == 47 || target + 1 + left >= 8000 {
                    file = if links > 40 { -40 } else { -18 }
                    isOver = true
                } else {
                    // A `/` at the end of a path asks for a folder, also behind a link: only between the two.
                    let between = if left > 0 || after > at + size { 1 } else { 0 }
                    @store_byte(other + target, 47)
                    @copy(other + target + between, rest + after, left)
                    @store_byte(other + target + between + left, 0)
                    let was = rest
                    rest = other
                    other = was
                    at = 0
                }
            } else if opened < 0 || (isLast && size == after - at) {
                file = opened
                isOver = true
            } else if depth == 2047 {
                @call(3, opened, 0, 0)
                file = -36
                isOver = true
            } else {
                @store(folders + depth * 8, current)
                depth += 1
                current = opened
                at = after
            }
        }
    }
    while depth > 0 {
        @call(3, current, 0, 0)
        depth -= 1
        current = @load(folders + depth * 8)
    }
    file
}

// What comes after the last dot of a name.
fn @http_ending(path: int): int {
    let length = @find_byte(path, 0, 65536)
    let mut at = length
    while at > 0 && @load_byte(path + at - 1) != 46 && @load_byte(path + at - 1) != 47 { at -= 1 }
    if at == 0 || @load_byte(path + at - 1) == 47 { @word("") } else { @lower(@copied_text(path + at, length - at)) }
}

fn @http_type_of(ending: string): string {
    match ending {
        "html" | "htm" -> "text/html; charset=utf-8"
        "css" -> "text/css; charset=utf-8"
        "js" | "mjs" -> "text/javascript; charset=utf-8"
        "json" | "map" -> "application/json"
        "txt" | "md" -> "text/plain; charset=utf-8"
        "csv" -> "text/csv; charset=utf-8"
        "xml" -> "application/xml"
        "svg" -> "image/svg+xml"
        "png" -> "image/png"
        "jpg" | "jpeg" -> "image/jpeg"
        "gif" -> "image/gif"
        "webp" -> "image/webp"
        "avif" -> "image/avif"
        "ico" -> "image/x-icon"
        "woff" -> "font/woff"
        "woff2" -> "font/woff2"
        "ttf" -> "font/ttf"
        "mp3" -> "audio/mpeg"
        "mp4" -> "video/mp4"
        "webm" -> "video/webm"
        "pdf" -> "application/pdf"
        "zip" -> "application/zip"
        "wasm" -> "application/wasm"
        "webmanifest" -> "application/manifest+json"
        _ -> "application/octet-stream"
    }
}

// `Sun, 06 Nov 1994 08:49:37 GMT` as a number that is larger for a later one, only to compare. -1 when it is none.
fn @http_moment(text: int): int {
    let from = text + 16
    if @load(text + 8) != 29 || @equal(from + 25, @word(" GMT") + 16, 4) == 0 { return -1 }
    if @load_byte(from + 3) != 44 || @load_byte(from + 4) != 32 || @load_byte(from + 7) != 32 || @load_byte(from + 11) != 32 || @load_byte(from + 16) != 32 || @load_byte(from + 19) != 58 || @load_byte(from + 22) != 58 { return -1 }
    let mut month = 0
    while month < 12 && @equal(from + 8, @word("JanFebMarAprMayJunJulAugSepOctNovDec") + 16 + month * 3, 3) == 0 { month += 1 }
    let day = @http_number(from + 5, 2)
    let year = @http_number(from + 12, 4)
    let hour = @http_number(from + 17, 2)
    let minute = @http_number(from + 20, 2)
    let second = @http_number(from + 23, 2)
    if month == 12 || day < 1 || day > 31 || year < 0 || hour < 0 || hour > 23 || minute < 0 || minute > 59 || second < 0 || second > 60 { return -1 }
    ((((year * 12 + month) * 32 + day) * 24 + hour) * 60 + minute) * 61 + second
}

// Whoever has the file open, and what fstat says about it. In a server it stays open until the request is over, or the answer is sent.
fn @files_answer(opened: int, about: int, type: string, headers: list<http.Header>): http.Response {
    let size = @load(about + 48)
    if @get(35) == 0 {
        let text = @files_text(opened, size)
        // One copy with `return`.
        return http.Response { type, body: @value(text), headers }
    }
    let mut task = @get(46)
    // ASYNC: if @async_is_in_request() { task = @async_request() }
    let place = @get(41) + opened * 128
    @set(36, @get(36) + 1)
    @fill(place, 0, 128)
    @store(place, 3)
    @store(place + 8, @get(36) * 65536 + opened)
    @store(place + 16, size)
    @store(place + 24, @load(task + 400))
    @store(place + 40, size)
    @copy(place + 48, about + 88, 16)
    @store(task + 400, place)
    http.Response { type, headers, file: @load(place + 8) }
}

// All of it, or what is there when it became shorter. Closes it.
fn @files_text(opened: int, size: int): int {
    // MOMENT: @store(@get(46) + 360, opened)
    if size + 1048576 > @get(48) - @get(0) { @no_memory() }
    let text = @scratch(16 + size)
    let mut length = 0
    while length < size {
        let count = @call(0, opened, text + 16 + length, size - length)
        if count == -4 { continue }
        if count <= 0 { break }
        length += count
    }
    @call(3, opened, 0, 0)
    // MOMENT: @store(@get(46) + 360, 0)
    @store(text, 0)
    @store(text + 8, length)
    text
}

// Where the table has the file of a response: 0 when it has none, and -1 when that is not open any more.
fn @files_place(id: int): int {
    if id == 0 { return 0 }
    let place = @get(41) + id % 65536 * 128
    if id > 0 && @load(place) == 3 && @load(place + 8) == id { place } else { -1 }
}

// Which part of its file this answer with the status 200 has: that is what the client asks for with `Range`, when it is one part and right. Gives the status: 206
// for a part, 416 for one that is not there, and else 200 for all of it. A program that has a header about parts itself does all of this itself.
fn @files_range(place: int, response: http.Response, isHead: bool): int {
    let request: http.Request = @value(@load(@get(46) + 232))
    if request.method != "GET" && !isHead { return 200 }
    // By what the client can know the file again.
    let mut tag = ""
    let mut changed = ""
    for header in response.headers {
        match header.name.lower() {
            "accept-ranges" | "content-range" -> { return 200 }
            "etag" -> { tag = header.value }
            "last-modified" -> { changed = header.value }
            _ -> {}
        }
    }
    @store(place + 72, 1)
    if tag == "" && changed == "" {
        tag = @files_tag(place)
        @store(place + 80, 1)
    }
    if isHead || http.header(request, "Range") == none { return 200 }
    let mut asked: list<string> = []
    for header in http.headers(request) { if header.name.lower() == "range" { asked.push(header.value) } }
    if asked.len != 1 || !asked[0].slice(0, 6).lower().startsWith("bytes=") { return 200 }
    // The part that is missing of a file that was another one then would be of no use.
    // The one of the two that this answer does not have is empty, and so may the header be.
    if let known = http.header(request, "If-Range") { if known == "" || (known != changed && (known != tag || known.startsWith("W/"))) { return 200 } }
    let range = asked[0].slice(6)
    let middle = range.indexOf("-") ?? return 200
    let size = @load(place + 16)
    let mut from = @files_number(range.slice(0, middle))
    let mut to = @files_number(range.slice(middle + 1))
    if from == -1 || to == -1 || (from == -2 && to == -2) || (to >= 0 && to < from) { return 200 }
    if from == -2 {
        // The last bytes. Of nothing that is all of it, for which there is no part.
        if to > 0 && size == 0 { return 200 }
        from = if to == 0 { size } else { (size - to).max(0) }
        to = size
    }
    if from >= size {
        @store(place + 40, 0)
        return 416
    }
    @store(place + 32, from)
    @store(place + 40, (if to == -2 { size } else { size.min(to + 1) }) - from)
    206
}

// Digits as a number, which is at most 2^62, however many there are. -2 for nothing, and -1 for anything else.
fn @files_number(text: string): int {
    if text == "" { return -2 }
    let mut number = 0
    for i in 0..text.len {
        let digit = text.byteAt(i) - 48
        if digit < 0 || digit > 9 { return -1 }
        number = if number > 400000000000000000 { 4611686018427387904 } else { number * 10 + digit }
    }
    number
}

// Another one for each time that the file was changed. As it is no date, no browser guesses from it how long it may keep the answer.
fn @files_tag(place: int): string { "\"{@load(place + 48)}-{@load(place + 56)}-{@load(place + 16)}\"" }

// The headers about parts.
fn @files_say(place: int, status: int, start: int): int {
    if @load(place + 72) == 0 { return start }
    let mut to = @http_put(start, @word("\r\nAccept-Ranges: bytes"))
    if @load(place + 80) == 1 { to = @http_put(to, @word("\r\nETag: " + @files_tag(place))) }
    let from = @load(place + 32)
    let size = @load(place + 16)
    if status == 206 { to = @http_put(to, @word("\r\nContent-Range: bytes {from}-{from + @load(place + 40) - 1}/{size}")) }
    if status == 416 { to = @http_put(to, @word("\r\nContent-Range: bytes */{size}")) }
    to
}

// The body of an answer. A small file goes right behind the head, and 0 says that it is not that long any more. A large one
// follows when all before it is sent.
fn @files_put(place: int, to: int, size: int): int {
    if size > 65536 {
        @store(@get(46) + 408, place)
        return to
    }
    let mut at = 0
    while at < size {
        // pread64
        let count = @syscall(17, (place - @get(41)) / 128, to + at, size - at, @load(place + 32) + at, 0, 0)
        if count == -4 { continue }
        if count <= 0 { return 0 }
        at += count
    }
    to + size
}

// How much of the file comes after the head, for the log.
fn @files_chosen(task: int): int { if @load(task + 408) == 0 { 0 } else { @load(@load(task + 408) + 40) } }

// A request is over: the connection gets the file that is its answer, and all others that it opened are closed.
fn @files_over(s: int, task: int) {
    let chosen = @load(task + 408)
    let mut place = @load(task + 400)
    if place == 0 { return }
    @store(task + 400, 0)
    @store(task + 408, 0)
    let c = @http_connection(s, @load(task + 136))
    // It may have left while the handler waited, and its number may be that of another one by now.
    let isThere = @load(task + 208) == 0 || @load(c + 64) == task
    while place != 0 {
        let next = @load(place + 24)
        let opened = (place - @get(41)) / 128
        if place == chosen && isThere {
            @store(c + 96, opened + 1)
            @store(c + 104, @load(place + 32))
            @store(c + 112, @load(place + 32) + @load(place + 40))
            @fill(place, 0, 128)
            // What the request has locked and not given back may be about this file.
            if @load(task + 496) != 0 { @http_held_by(task, place + 64 - 496) }
        } else {
            @call(3, opened, 0, 0)
            @fill(place, 0, 128)
        }
        place = next
    }
    // Nothing of it is sent, as the client has left.
    @http_held_over(task, true)
}

// The connection gets the file that is the answer of this request before that is over, for http.ended. What the request has open stays with it.
fn @files_hand_over(task: int, file: int, c: int) {
    let mut place = task + 400
    while @load(place) != file {
        // Not one of this request.
        if @load(place) == 0 { return }
        place = @load(place) + 24
    }
    @store(place, @load(file + 24))
    @store(task + 408, 0)
    @store(c + 96, (file - @get(41)) / 128 + 1)
    @store(c + 104, @load(file + 32))
    @store(c + 112, @load(file + 32) + @load(file + 40))
    @fill(file, 0, 128)
}

// Closes one that was an answer, and what its request had open.
fn @files_close(opened: int) {
    let place = @get(41) + opened * 128
    if @load(place + 64) != 0 { @http_held_by(place + 64 - 496, 0) }
    @call(3, opened, 0, 0)
}

// Sends the first piece. As @http_send: 1 when that was all, 0 when the rest has to wait, -1 when it cannot go on.
fn @files_begin(s: int, c: int, socket: int): int {
    @store(c + 48, @load(s + 72) + 30)
    let sent = @files_send(s, c, socket)
    // Nothing more is read before all of it is gone.
    if sent == 0 { @http_events(s, 3, socket, 4) } // ENDED: if sent == 1 && @load(c + 64) != 0 { @stream_goes_on(@load(c + 64)) }
    sent
}

// There is room for more. False when it is not all sent yet, or never will be.
fn @files_go_on(s: int, c: int, socket: int): bool {
    if @load(c + 96) == 0 { return true }
    let sent = @files_send(s, c, socket)
    if sent < 0 { @http_close(s, socket) }
    sent == 1
}

// One piece of half a megabyte, as others wait. The length is in the head already, so when the file has become shorter there is
// no way to tell the client but to close the connection.
fn @files_send(s: int, c: int, socket: int): int {
    let left = @load(c + 112) - @load(c + 104)
    // rt_sigaction: sendfile has no way to say that a client that is gone shall be no signal.
    let ignored = s + 1024
    @fill(ignored, 0, 64)
    @store(ignored, 1)
    @syscall(13, 13, ignored, ignored + 32, 8, 0, 0)
    // sendfile, which also moves the place at c + 104.
    let count = @syscall(40, socket, @load(c + 96) - 1, c + 104, if left < 524288 { left } else { 524288 }, 0, 0)
    @syscall(13, 13, ignored + 32, 0, 8, 0, 0)
    if count == -11 || count == -4 { return 0 }
    if count == 0 { print("A file became shorter while it was sent, so its answer was broken off.") }
    // ENDED: if count == 0 || count == -5 { @ended_broke(c) }
    if count <= 0 { return -1 }
    // ENDED: @ended_count(s, socket, count)
    @store(c + 48, @load(s + 72) + 30)
    if count < left { return 0 }
    @files_close(@load(c + 96) - 1)
    @store(c + 96, 0)
    1
}
