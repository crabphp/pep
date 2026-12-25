// An HTTP/1.1 server.
//
// Functions whose names start with @ use raw operations and check nothing by
// themselves, as in runtime.pep. Each has the reason why it is right.
//
// One process watches over the workers, one for each processor. They share the
// listening socket and nothing else. A worker reads from any connection that
// has something and starts a task for each complete request in it. Most are over
// at once. One that waits, for a database, steps aside until that has answered,
// and its connection waits with it. A connection only has memory of its own while
// a request or an answer is incomplete.

// `path` and `query` are as they were sent, with %20 and the like in them.
struct http.Request { method: string = "GET", path: string = "/", query: string = "", head: string = "", body: string = "" }

struct http.Header { name: string, value: string }

struct http.Response { status: int = 200, type: string = "text/plain; charset=utf-8", body: string = "", headers: list<http.Header> = [] }

error http.CannotListen { address: string, problem: string }

fn http.text(body: string): http.Response { http.Response { body: body } }

fn http.json(body: string): http.Response { http.Response { type: "application/json", body: body } }

// What the client said in a header, or "" when it is not there.
fn http.header(request: http.Request, name: string): string? { @value(@http_header(@word(request.head), @word(name))) }

// A cookie that the client sent back.
fn http.cookie(request: http.Request, name: string): string? {
    for part in (http.header(request, "Cookie") ?? "").split(";") {
        let cookie = part.trim()
        if cookie.startsWith(name + "=") { return @value(@part(@word(cookie), name.len + 1, cookie.len)) }
    }
    none
}

// The header that gives the client a cookie for so many seconds, or takes it away with 0. No script
// can read it, other sites cannot send it along with their forms, and it never goes over plain HTTP
// but to this machine itself.
fn http.setCookie(name: string, value: string, seconds: int): http.Header {
    http.Header { name: "Set-Cookie", value: "{name}={value}; Max-Age={seconds}; Path=/; HttpOnly; Secure; SameSite=Lax" }
}

// What comes after the `?`, by name: `page=2&q=a+b` is `["page": "2", "q": "a b"]`. The same
// form is in the body of a request that an HTML form sends. Of a name that is there twice
// the last counts, and what is no text after decoding is left out.
fn http.values(text: string): map<string, string> {
    var values: map<string, string> = []
    for part in text.split("&") {
        if part == "" { continue }
        let from = @word(part) + 16
        let length = @find_byte(from, 61, part.len)
        let name = @http_decode(from, length)
        let value = if length == part.len { @word("") } else { @http_decode(from + length + 1, part.len - length - 1) }
        if name == 0 || value == 0 { continue }
        let key: string = @value(name)
        values[key] = @value(value)
    }
    values
}

// A `+` is a space, and `%C3%A9` two bytes. Gives 0 when that makes no text.
fn @http_decode(from: int, length: int): int {
    let text = @scratch(16 + length)
    var to = text + 16
    var at = from
    let end = from + length
    while at < end {
        let byte = @load_byte(at)
        let high = if byte == 37 && at + 2 < end { @http_hex(@load_byte(at + 1)) } else { -1 }
        let low = if high >= 0 { @http_hex(@load_byte(at + 2)) } else { -1 }
        if low >= 0 {
            @store_byte(to, high * 16 + low)
            at += 3
        } else {
            @store_byte(to, if byte == 43 { 32 } else { byte })
            at += 1
        }
        to += 1
    }
    @store(text, 0)
    @store(text + 8, to - text - 16)
    if @is_utf8(text + 16, to - text - 16) { text } else { 0 }
}

fn @http_hex(byte: int): int {
    if byte >= 48 && byte <= 57 { byte - 48 } else if byte >= 65 && byte <= 70 { byte - 55 } else if byte >= 97 && byte <= 102 { byte - 87 } else { -1 }
}

// Answers requests until it is told to stop, with Ctrl+C or a TERM signal.
fn http.serve(address: string, handle: http.Handler) fails http.CannotListen {
    let place = @http_address(@word(address))
    if place < 0 { fail http.CannotListen { address: address, problem: "write it like 127.0.0.1:8080" } }
    let listener = @http_listen(place)
    if listener == -98 { fail http.CannotListen { address: address, problem: "something else uses this port" } }
    if listener == -13 { fail http.CannotListen { address: address, problem: "ports below 1024 need more rights" } }
    if listener < 0 { fail http.CannotListen { address: address, problem: "Linux refused it, with error {-listener}" } }
    print("Listening on http://{address}")
    @http_watch(listener, @word(handle))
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
    var ip = 0
    var at = 0
    for i in 0..4 {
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
    var number = 0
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

// The process that watches over the workers

fn @http_watch(listener: int, handle: int) {
    let memory = @map_memory(65536)
    let count = @http_processors(memory)
    // HUP, INT, TERM and CHLD come through a file from now on, and end nothing by themselves.
    @store(memory, 81923)
    @syscall(14, 0, memory, 0, 8, 0, 0)
    let signals = @syscall(289, -1, memory, 8, 524288, 0, 0)
    let workers = memory + 1024
    @flush()
    for i in 0..count { @store(workers + i * 8, @http_worker(listener, handle, memory)) }
    var isOver = false
    while !isOver {
        let read = @call(0, signals, memory + 256, 128)
        if read < 1 { continue }
        if @load(memory + 256) % 4294967296 != 17 {
            isOver = true
            continue
        }
        while true {
            let ended = @syscall(61, -1, memory, 1, 0, 0, 0)
            if ended < 1 { break }
            for i in 0..count {
                if @load(workers + i * 8) == ended {
                    print("A worker ended by itself, and another takes its place.")
                    @flush()
                    // Not at once, or one that cannot start would keep a processor busy.
                    @store(memory, 0)
                    @store(memory + 8, 100000000)
                    @call(35, memory, 0, 0)
                    @store(workers + i * 8, @http_worker(listener, handle, memory))
                }
            }
        }
    }
    @call(3, listener, 0, 0)
    for i in 0..count { @call(62, @load(workers + i * 8), 15, 0) }
    for i in 0..count { @syscall(61, @load(workers + i * 8), memory, 0, 0, 0, 0) }
}

// How many processors this program may use.
fn @http_processors(memory: int): int {
    let size = @call(204, 0, 128, memory)
    var count = 0
    for i in 0..size {
        var bits = @load_byte(memory + i)
        while bits > 0 {
            count += bits % 2
            bits /= 2
        }
    }
    if count < 1 { 1 } else { count }
}

fn @http_worker(listener: int, handle: int, memory: int): int {
    let id = @call(57, 0, 0, 0)
    if id != 0 { return id }
    // The new process. It ends with the one that watches.
    @call(157, 1, 15, 0)
    // So that connections to a database that were opened before are not taken for its own.
    @set(59, @call(39, 0, 0, 0))
    // Of the signals it only waits for TERM; Ctrl+C is for the one that watches.
    @store(memory, 16384)
    let signals = @syscall(289, -1, memory, 8, 526336, 0, 0)
    @http_work(listener, handle, signals)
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
// stopping, 104 the signals.
//
// About the request it looks at: 200 how long the method is, 208 where the
// target is and 216 how long, 224 the length up to the body, 232 of the body,
// 240 whether the connection stays, 248 whether the client waits for a go, 256
// the minor version, 264 how many hosts, 272 whether the length was given, 280
// the length of all when that is known, 288 where it starts.
//
// From 512 on is the date as text, from 1024 room for what Linux reads and
// writes, and from 2048 on which bytes a name can have.
//
// What the task of a request knows: 136 the file of its connection, 144 whether
// that stays, 152 the minor version.
//
// A connection has 128 bytes, at the number of its file: 0 whether it is open, 8
// what was read of an incomplete request and 16 how much, 24 what is left to
// send, 32 from where and 40 how much, 48 when its time is over, 56 what comes
// after sending: 0 the next request, 1 closing, 2 closing once the client has,
// 64 the task that works on a request, 72 whether it is not listened to meanwhile.

fn @http_work(listener: int, handle: int, signals: int) {
    let s = @map_memory(8192)
    @store(s + 8, listener)
    @store(s + 16, handle)
    @store(s + 24, @map_memory(8192))
    @store(s + 32, @map_memory(1114112))
    @store(s + 40, @map_memory(4294967296))
    @store(s + 56, @map_memory(8388608))
    @store(s + 104, signals)
    @http_name_bytes(s + 2048)
    let epoll = @call(291, 524288, 0, 0)
    @store(s, epoll)
    @set(40, epoll)
    @set(41, @load(s + 56))
    @set(42, @map_memory(32768))
    @http_accepting(s, 1)
    @http_events(s, 1, signals, 1)
    @http_tick(s)
    while true {
        @flush()
        // At most a second, and not at all when a task only let others go first.
        let count = @syscall(232, epoll, @load(s + 24), 256, if @get(57) == 0 { 1000 } else { 0 }, 0, 0)
        @http_tick(s)
        for i in 0..count {
            let event = @load(s + 24) + i * 12
            let socket = @load(event + 4)
            if socket == listener {
                @http_accept(s)
            } else if socket == signals {
                @http_stop(s)
            } else if @load(@http_connection(s, socket)) == 2 {
                @http_waited(s, socket)
            } else {
                @http_ready(s, socket, @load(event) % 4294967296)
            }
        }
        // Tasks that others have made ready, such as one that waited for a free connection to the database.
        // Only those that are ready now: one that is ready again after its turn comes after the next events.
        var next = @get(57)
        @set(57, 0)
        while next != 0 {
            let task = next
            next = @load(task + 128)
            @http_resume(s, task, 1)
        }
        if @load(s + 96) == 1 && @load(s + 64) == 0 { return }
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

fn @http_accepting(s: int, on: int) {
    if @load(s + 88) == on { return }
    @store(s + 88, on)
    @http_events(s, if on == 1 { 1 } else { 2 }, @load(s + 8), 268435457)
}

fn @http_connection(s: int, socket: int): int { @load(s + 56) + socket * 128 }

// Once a second: the date, and the connections whose time is over.
fn @http_tick(s: int) {
    let memory = s + 1024
    // The coarse clocks, which are right to a few milliseconds: 6 only goes forward, 5 is the date.
    @call(228, 6, memory, 0)
    let now = @load(memory)
    if now == @load(s + 72) { return }
    @store(s + 72, now)
    @set(56, now)
    @call(228, 5, memory, 0)
    @http_date(s + 512, @load(memory))
    for socket in 0..@load(s + 80) + 1 {
        let c = @http_connection(s, socket)
        if @load(c) == 1 && @load(c + 48) < now { @http_close(s, socket) }
    }
    for i in 0..@get(43) {
        let task = @load(@get(42) + i * 8)
        if @load(task + 88) == 2 && @load(task + 96) < now { @http_resume(s, task, 0) }
    }
    if @load(s + 96) == 0 { @http_accepting(s, 1) }
}

fn @http_accept(s: int) {
    for i in 0..64 {
        // accept4: not blocking, closed in programs that this one starts.
        let socket = @syscall(288, @load(s + 8), 0, 0, 526336, 0, 0)
        if socket < 0 {
            // No files left: no new connections until some have closed. Asking again at once would never end.
            if socket == -24 || socket == -23 { @http_accepting(s, 0) }
            return
        }
        if socket > 65535 {
            @call(3, socket, 0, 0)
            return
        }
        let memory = s + 1024
        @store(memory, 1)
        // TCP_NODELAY: an answer goes out whole, and never waits for more.
        @syscall(54, socket, 6, 1, memory, 4, 0)
        let c = @http_connection(s, socket)
        @store(c, 1)
        @store(c + 48, @load(s + 72) + 30)
        @store(s + 64, @load(s + 64) + 1)
        if socket > @load(s + 80) { @store(s + 80, socket) }
        @http_events(s, 1, socket, 1)
    }
}

fn @http_close(s: int, socket: int) {
    let c = @http_connection(s, socket)
    @http_forget_input(c)
    @http_forget_output(c)
    @fill(c, 0, 128)
    // This takes it out of epoll as well.
    @call(3, socket, 0, 0)
    @store(s + 64, @load(s + 64) - 1)
}

fn @http_forget_input(c: int) {
    if @load(c + 8) != 0 { @call(11, @load(c + 8), 1114176, 0) }
    @store(c + 8, 0)
    @store(c + 16, 0)
}

fn @http_forget_output(c: int) {
    if @load(c + 24) != 0 { @call(11, @load(c + 24), @load(c + 32) + @load(c + 40), 0) }
    @store(c + 24, 0)
}

// No new connections, and only what has started still gets its answer.
fn @http_stop(s: int) {
    @call(0, @load(s + 104), s + 1024, 128)
    @store(s + 96, 1)
    @http_accepting(s, 0)
    @call(3, @load(s + 8), 0, 0)
    for socket in 0..@load(s + 80) + 1 {
        let c = @http_connection(s, socket)
        if @load(c) == 1 {
            if @load(c + 8) == 0 && @load(c + 24) == 0 && @load(c + 64) == 0 { @http_close(s, socket) } else { @store(c + 48, @load(s + 72) + 5) }
        }
    }
}

fn @http_ready(s: int, socket: int, events: int) {
    let c = @http_connection(s, socket)
    // It may have been closed a moment ago, for another event.
    if @load(c) == 0 { return }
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
    if @load(c + 24) != 0 { @http_send_rest(s, c, socket) } else { @http_read(s, c, socket) }
}

fn @http_read(s: int, c: int, socket: int) {
    let before = @load(c + 16)
    let kept = @load(c + 8)
    // An incomplete request has room for the largest that is accepted, so this is never full.
    let data = if kept == 0 { @load(s + 32) } else { kept + 64 }
    let count = @call(0, socket, data + before, 1114112 - before)
    if count == -11 || count == -4 { return }
    if count < 1 {
        @http_close(s, socket)
        return
    }
    // After a refusal the client may still be sending. Closing now would lose the refusal on its way.
    if @load(c + 56) == 2 { return }
    let total = before + count
    if kept != 0 {
        // Looking at it again costs time, so only when that can change something.
        let whole = @load(kept)
        if whole > total || (whole == 0 && total < 65536 && @http_head_ends(data, before, total) == 0) {
            @store(c + 16, total)
            return
        }
    }
    @http_process(s, c, socket, data, total)
}

// Whether an empty line came with what is new. Also one that ends wrong, so that it is refused now and not later.
fn @http_head_ends(data: int, before: int, total: int): int {
    var at = if before > 3 { before - 3 } else { 0 }
    while at < total {
        at += @find_byte(data + at, 10, total - at)
        if at + 1 < total && @load_byte(data + at + 1) == 10 { return 1 }
        if at + 2 < total && @load_byte(data + at + 1) == 13 && @load_byte(data + at + 2) == 10 { return 1 }
        at += 1
    }
    0
}

// Answers all complete requests in the data, and keeps the rest.
fn @http_process(s: int, c: int, socket: int, data: int, total: int) {
    var at = 0
    var sent = 1
    @store(s + 280, 0)
    while at < total && sent == 1 && @load(c + 56) == 0 && @load(c + 64) == 0 {
        let size = @http_parse(s, data + at, total - at)
        if size == 0 { break }
        if size < 0 {
            @http_refuse(s, -size)
            @store(c + 56, 2)
            at = total
            break
        }
        let task = @task_take()
        if task == 0 {
            @http_refuse(s, 503)
            @store(c + 56, 2)
            at = total
            break
        }
        @store(task + 136, socket)
        @store(task + 144, @load(s + 240))
        @store(task + 152, @load(s + 256))
        @store(s + 288, data + at)
        at += size
        if @task_begin(task, @code(@http_answer), s) == 2 {
            @store(c + 64, task)
            break
        }
        @task_give(task)
        if @load(s + 240) == 0 || @load(s + 96) == 1 {
            @store(c + 56, 1)
            at = total
        }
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
        @http_forget_input(c)
        if sent == 1 { @store(c + 48, now + if @load(c + 64) == 0 { 60 } else { 3600 }) }
    } else {
        var kept = @load(c + 8)
        if kept == 0 || at > 0 {
            // The time for a request counts from its first byte, however slowly the others come.
            @store(c + 48, now + if @load(c + 64) == 0 { 30 } else { 3600 })
        }
        if kept == 0 {
            kept = @map_memory(1114176)
            @store(c + 8, kept)
        }
        if data + at != kept + 64 { @copy(kept + 64, data + at, rest) }
        @store(c + 16, rest)
        @store(kept, @load(s + 280))
        if @load(s + 280) != 0 && @load(s + 248) == 1 && sent == 1 && @load(c + 64) == 0 {
            @store(s + 248, 0)
            let go = @word("HTTP/1.1 100 Continue\r\n\r\n")
            @syscall(44, socket, go + 16, 25, 16384, 0, 0)
        }
    }
    if sent == 1 && @load(c + 64) == 0 { @http_sent(s, c, socket) }
}

// Something that a task waits for.
fn @http_waited(s: int, socket: int) {
    let place = @http_connection(s, socket)
    let task = @load(place + 8)
    if task == 0 { @store(place + 16, 1) } else { @http_resume(s, task, 1) }
}

fn @http_resume(s: int, task: int, reason: int) {
    // It may have been made ready twice, by what it waited for and by its time.
    if @load(task + 88) != 2 { return }
    @store(task + 104, reason)
    if @task_go(task) == 2 { return }
    let socket = @load(task + 136)
    let stays = @load(task + 144)
    @task_give(task)
    let c = @http_connection(s, socket)
    if @load(c + 64) != task {
        // The client left before the answer was there.
        @store(s + 48, 0)
        return
    }
    @store(c + 64, 0)
    if stays == 0 || @load(s + 96) == 1 { @store(c + 56, 1) }
    let sent = @http_send(s, c, socket)
    if sent < 0 {
        @http_close(s, socket)
        return
    }
    if sent == 1 { @http_go_on(s, c, socket) }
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
    }
    // It may be closed by now, or wait again.
    if @load(c + 72) == 1 && @load(c + 64) == 0 && @load(c + 24) == 0 {
        @store(c + 72, 0)
        @http_events(s, 3, socket, 1)
    }
}

// Everything is sent.
fn @http_sent(s: int, c: int, socket: int) {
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
    var at = 0
    while at < total {
        // Without a signal when the client is gone.
        let count = @syscall(44, socket, output + at, total - at, 16384, 0, 0)
        if count == -4 { continue }
        if count == -11 {
            let rest = @map_memory(total - at)
            @copy(rest, output + at, total - at)
            @store(c + 24, rest)
            @store(c + 32, 0)
            @store(c + 40, total - at)
            @store(c + 48, @load(s + 72) + 30)
            // Nothing more is read before this is gone. That is what slows down a client that does not read.
            @http_events(s, 3, socket, 4)
            at = total
        } else if count < 1 {
            return -1
        } else {
            at += count
        }
    }
    if total > 4194304 { @forget(output, total) }
    if @load(c + 24) == 0 { 1 } else { 0 }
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
        @store(c + 32, @load(c + 32) + count)
        @store(c + 40, @load(c + 40) - count)
        @store(c + 48, @load(s + 72) + 30)
    }
    @http_forget_output(c)
    @store(c + 72, 0)
    @http_events(s, 3, socket, 1)
    @http_go_on(s, c, socket)
}

// Reading a request
//
// Anything that two programs could understand differently is refused, as that
// is how one request is hidden in another.

// The size of the request, 0 when there has to come more, or a status below 0.
fn @http_parse(s: int, data: int, total: int): int {
    @store(s + 232, 0)
    @store(s + 248, 0)
    @store(s + 264, 0)
    @store(s + 272, 0)
    @store(s + 280, 0)
    let line = @find_control(data, total)
    if line > 8192 { return -414 }
    if line + 1 >= total { return if line < total && @load_byte(data + line) != 13 { -400 } else { 0 } }
    if @load_byte(data + line) != 13 || @load_byte(data + line + 1) != 10 { return -400 }
    let method = @find_byte(data, 32, line)
    if method == 0 || method > 20 || method == line || !@http_is_name(s, data, method) { return -400 }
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
    var at = line + 2
    while true {
        if at > 65536 { return -431 }
        var length = @find_control(data + at, total - at)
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
    if minor == 1 && @load(s + 264) != 1 { return -400 }
    if !@is_utf8(data, at) { return -400 }
    @store(s + 224, at)
    let all = at + @load(s + 232)
    if all > total {
        @store(s + 280, all)
        return 0
    }
    if !@is_utf8(data + at, all - at) { return -400 }
    all
}

// One line `name: value`. Gives a status when it is wrong, or 0.
fn @http_field(s: int, from: int, length: int): int {
    let name = @find_byte(from, 58, length)
    if name == 0 || name == length || !@http_is_name(s, from, name) { return 400 }
    if name != 4 && name != 6 && name != 10 && name != 14 && name != 17 { return 0 }
    var value = from + name + 1
    var size = length - name - 1
    while size > 0 && @http_is_space(@load_byte(value)) {
        value += 1
        size -= 1
    }
    while size > 0 && @http_is_space(@load_byte(value + size - 1)) { size -= 1 }
    if name == 4 && @http_same(from, @word("host"), 4) {
        @store(s + 264, @load(s + 264) + 1)
    } else if name == 14 && @http_same(from, @word("content-length"), 14) {
        let number = @http_number(value, size)
        if number < 0 || (@load(s + 272) == 1 && @load(s + 232) != number) { return 400 }
        if number > 1048576 { return 413 }
        @store(s + 272, 1)
        @store(s + 232, number)
    } else if name == 17 && @http_same(from, @word("transfer-encoding"), 17) {
        return 501
    } else if name == 6 && @http_same(from, @word("expect"), 6) {
        if size != 12 || !@http_same(value, @word("100-continue"), 12) { return 417 }
        @store(s + 248, 1)
    } else if name == 10 && @http_same(from, @word("connection"), 10) {
        if @http_has(value, size, @word("close"), 5) {
            @store(s + 240, 0)
        } else if @http_has(value, size, @word("keep-alive"), 10) {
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
    var at = 0
    while at < length {
        let end = at + @find_byte(from + at, 44, length - at)
        while at < end && @http_is_space(@load_byte(from + at)) { at += 1 }
        var last = end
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

fn @http_is_name(s: int, from: int, length: int): bool {
    for i in 0..length {
        if @load_byte(s + 2048 + @load_byte(from + i)) == 0 { return false }
    }
    true
}

fn @http_header(head: int, name: int): int {
    let data = head + 16
    let total = @load(head + 8)
    let wanted = @load(name + 8)
    var at = 0
    while at < total {
        let length = @find_byte(data + at, 13, total - at)
        if length > wanted && @load_byte(data + at + wanted) == 58 && @http_same_name(data + at, name + 16, wanted) {
            var from = at + wanted + 1
            var end = at + length
            while from < end && @http_is_space(@load_byte(data + from)) { from += 1 }
            while end > from && @http_is_space(@load_byte(data + end - 1)) { end -= 1 }
            return @copied_text(data + from, end - from)
        }
        at += length + 2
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
        body: @value(if @load(s + 232) == 0 { @word("") } else { @copied_text(data + @load(s + 224), @load(s + 232)) }),
    }
    let isHead = request.method == "HEAD"
    let address = @guarded(@load(s + 16), @word(request))
    // The last thing that may wait. From here on the answer is in a place that all requests share.
    @task_settle()
    @store(s + 240, @load(task + 144))
    @store(s + 256, @load(task + 152))
    if address == 0 || !@http_respond(s, @value(address), isHead) {
        @http_respond(s, http.Response { status: 500, body: "Something went wrong here.\n" }, isHead)
    }
}

fn @http_refuse(s: int, status: int) {
    @store(s + 240, 0)
    @store(s + 256, 1)
    let scratch = @get(0)
    @http_respond(s, http.Response { status: status, body: "{@http_reason(status)}\n" }, false)
    @release(scratch)
}

fn @http_reason(status: int): string {
    if status == 200 { return "OK" }
    if status == 201 { return "Created" }
    if status == 204 { return "No Content" }
    if status == 301 { return "Moved Permanently" }
    if status == 302 { return "Found" }
    if status == 303 { return "See Other" }
    if status == 304 { return "Not Modified" }
    if status == 400 { return "Bad Request" }
    if status == 401 { return "Unauthorized" }
    if status == 403 { return "Forbidden" }
    if status == 404 { return "Not Found" }
    if status == 405 { return "Method Not Allowed" }
    if status == 409 { return "Conflict" }
    if status == 413 { return "Content Too Large" }
    if status == 414 { return "URI Too Long" }
    if status == 417 { return "Expectation Failed" }
    if status == 422 { return "Unprocessable Content" }
    if status == 429 { return "Too Many Requests" }
    if status == 431 { return "Request Header Fields Too Large" }
    if status == 500 { return "Internal Server Error" }
    if status == 501 { return "Not Implemented" }
    if status == 503 { return "Service Unavailable" }
    if status == 505 { return "HTTP Version Not Supported" }
    ""
}

// False, with a message for whoever runs the server, when the response cannot be sent as it is.
fn @http_respond(s: int, response: http.Response, isHead: bool): bool {
    let status = response.status
    if status < 200 || status > 599 { return @http_wrong("The status {status} is not one of 200 to 599.") }
    if @http_has_control(@word(response.type)) { return @http_wrong("The type of a response has a new line or another control character in it.") }
    for header in response.headers {
        let name = @word(header.name)
        if @load(name + 8) == 0 || !@http_is_name(s, name + 16, @load(name + 8)) { return @http_wrong("`{header.name}` cannot be the name of a header.") }
        if @http_has_control(@word(header.value)) { return @http_wrong("The header `{header.name}` has a new line or another control character in it.") }
        if @http_is_own(name) { return @http_wrong("The server writes the header `{header.name}` itself.") }
    }
    let body = @word(response.body)
    let size = @load(body + 8)
    if @load(s + 48) + size > 4000000000 { return @http_wrong("This response is too large.") }
    let start = @load(s + 40) + @load(s + 48)
    var to = start
    to = @http_put(to, @word("HTTP/1.1 "))
    to = @write_json_int(to, status)
    to = @http_put(to, @word(" "))
    to = @http_put(to, @word(@http_reason(status)))
    to = @http_put(to, @word("\r\nDate: "))
    @copy(to, s + 512, 29)
    to += 29
    let hasBody = status != 204 && status != 304
    if hasBody {
        to = @http_put(to, @word("\r\nContent-Type: "))
        to = @http_put(to, @word(response.type))
        to = @http_put(to, @word("\r\nContent-Length: "))
        to = @write_json_int(to, size)
    }
    for header in response.headers {
        to = @http_put(to, @word("\r\n"))
        to = @http_put(to, @word(header.name))
        to = @http_put(to, @word(": "))
        to = @http_put(to, @word(header.value))
    }
    if @load(s + 240) == 0 || @load(s + 96) == 1 {
        to = @http_put(to, @word("\r\nConnection: close"))
    } else if @load(s + 256) == 0 {
        to = @http_put(to, @word("\r\nConnection: keep-alive"))
    }
    to = @http_put(to, @word("\r\n\r\n"))
    if hasBody && !isHead { to = @http_put(to, body) }
    @store(s + 48, @load(s + 48) + to - start)
    true
}

fn @http_wrong(problem: string): bool {
    print(problem)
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

// Sun, 06 Nov 1994 08:49:37 GMT
fn @http_date(to: int, time: int) {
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
}

fn @http_two(to: int, number: int) {
    @store_byte(to, 48 + number / 10)
    @store_byte(to + 1, 48 + number % 10)
}
