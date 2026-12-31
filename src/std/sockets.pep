// WebSockets: http.socket, http.sendText, http.sendBytes, http.receive and http.closeSocket. This is RFC 6455 without extensions.
//
// A socket is an http.stream (streams.pep) whose head is a 101 and whose function speaks frames: the request keeps the function, the server calls it in
// the task of the request once the handler and all around it are done, and what does not fit into the connection is kept there as for any answer.
// Its number is that of a stream plus 2^40, so nobody can take one for the other. What is different here: nothing ends the function when the client
// leaves, as it hears of that from http.receive.
//
// The loop of the server never reads for a socket. It wakes the task that is in http.receive, and that reads and takes apart what has come: into the place that
// all connections of the worker are read into, and only what is left when the task lets others go on gets memory of its own. So one that waits
// has nothing but its task. While nobody receives, nothing is read, which slows down the client.
//
// A frame of ours is always given to the connection whole. So other pieces of work can send, and a pong can come, at any moment. A message is
// only given when Linux has taken all that was there before, so there is never more than one of them that waits. A ping is
// only looked at then too, as a client that asks and never reads would else fill the memory.
//
// What follows SOCKETS in a comment of a library file is a line of its own in a program with this file: see Library.php.
//
// The memory of a stream has at 160 the address of what follows, in the scratch memory of its task, or 0 when it is none of these:
//
// 0 the number, 8 the most bytes of a message, 16 after how many milliseconds a ping is sent, 24 the task that waits in http.receive, or 0, 32 whether
// that also waits for a number of shared.pep, 40 whether somebody is in http.receive, 48 where the bytes that came are, or 0, 56 and 64 from where to
// where in there nobody has looked at them, 72 the memory of its own for these, or 0, and 80 its size, 88 how much of a frame is still
// to come, 96 whether it is in the middle of one, 104 whether that is the last of its message, 112 what the message is: 1 text, 2 bytes, 0 none, 120 the memory in
// which it is put together, or 0, 128 how long it is so far, 136 where a message is that is whole, and 144 how long that is, 152 when something came last, 160 when a
// ping was sent since then, or 0, 168 whether a close was sent, 176 until when the client can answer that, 184 whether it is over: 1 when the client has
// closed it, 2 when this side has given up, 192 with which code, 200 whether the program knows, 208 how much was done since others had a
// turn, 216 the number that has changed, 224 the mask of the frame, twice, 232 to 247 room for the next one, 248 whether the function has made a mistake, 256
// a text with the reason, 400 to 543 a small frame to send, 544 whether the last call gave a message, 552 how many bytes the program got and gave since it waited, 560 whether a ping of the client
// waits until there is room for the answer, 568 how much the client had confirmed when this was last looked at, 576 whether http.receive has said that the server stops, and 584 where
// the last ping or close stands in all that was sent.

// `id` means something only here, and the checker lets nobody else make one.
struct http.Socket { id: int }

// `most` is how many bytes a message of the client can have, and `ping` after how many seconds without anything from the client it is asked whether it is still there. With `origins`, such as
// `https://shop.example`, only pages from there can connect.
struct http.SocketSettings { most: int = 1048576, ping: int = 20, origins: list<string> = [] }

// What http.receive gives: a message, the new number of its key, nothing until its time was over or the server stops, or the end.
enum http.Message { Text { text: string }, Bytes { bytes: string }, Changed { count: int }, Nothing, Closed { code: int, reason: string } }

// Makes a WebSocket of this request, for which `work` runs once the answer is sent. A request that cannot become one gets 400, 403 or 426.
fn http.socket<E>(request: http.Request, work: fn(http.Socket) fails E, settings: http.SocketSettings = http.SocketSettings {}): http.Response {
    let most = settings.most
    let ping = settings.ping
    if most < 1 || most > 104857600 { @socket_stop("The `most` of `http.SocketSettings` can be 1 to 104857600 bytes, which is 100 MB. This one is {most}.") }
    if ping < 1 || ping > 1800 { @socket_stop("The `ping` of `http.SocketSettings` can be 1 to 1800 seconds. This one is {ping}.") }
    for origin in settings.origins {
        if (origin.indexOf("://") ?? 0) < 1 || origin.split("/").len != 3 { @socket_stop("`{origin}` is no origin. Write it as a browser does, like https://shop.example, without a `/` at its end.") }
    }
    let status = @socket_asked(request, settings.origins)
    if status != 101 {
        return http.Response { status, body: "{@http_reason(status)}\n", headers: if status == 426 { [http.Header { name: "Upgrade", value: "websocket" }, @socket_version()] } else { [@socket_version()] } }
    }
    let function = fn(_: int) {
        // Only the word that comes back, which is what is known about a failure.
        let call: fn(http.Socket): int = @value(@word(work))
        let value = call(http.Socket { id: @socket_begin(most, ping) })
        @socket_failed(@told(work, @failure(work), value))
    }
    let headers = [http.Header { name: "Upgrade", value: "websocket" }, http.Header { name: "Sec-WebSocket-Accept", value: @socket_accept(http.header(request, "Sec-WebSocket-Key") ?? "") }]
    http.Response { status: 101, headers, stream: @socket_keep(@word(function)) }
}

// Sends a text, and waits while the client has not taken what was sent before. `false` when the socket is closed.
fn http.sendText(socket: http.Socket, text: string): bool {
    if !@is_text(@word(text)) { @socket_stop("This text is not UTF-8, and a browser would close the socket for it. `http.sendBytes` sends any bytes.") }
    @socket_send(socket.id, "http.sendText", 1, @word(text))
}

// The same for any bytes, which a page gets as a Blob or an ArrayBuffer.
fn http.sendBytes(socket: http.Socket, bytes: string): bool { @socket_send(socket.id, "http.sendBytes", 2, @word(bytes)) }

// The next message, as soon as it is there, for so many seconds at most. With a `key` it also comes back when the number of that in `shared`, or the newest id of that channel, is another one than `seen`.
fn http.receive(socket: http.Socket, seconds: int, key: string = "", seen: int = 0): http.Message {
    if seconds < 0 || seconds > 86400 { @socket_stop("http.receive takes 0 to 86400 seconds, which is a day. This was {seconds}.") }
    let r = @socket_of(socket.id, "http.receive")
    let k = @load(r + 160)
    if @load(k + 40) == 1 { @socket_stop("Another piece of work waits in `http.receive` for this socket already. Only one can.") }
    // Others get their turn first, as an async.attempt in a loop could come back here for ever.
    if @load(k + 200) == 1 { @task_turn() }
    if @load(k + 200) == 1 { @socket_stop("`http.receive` has given `Closed` for this socket already, and nothing comes after that. Leave the loop there, with `break`.") }
    match @socket_receive(r, k, seconds, if key == "" { 0 } else { @word(key) }, seen) {
        1 -> http.Message.Text { text: @value(@socket_taken(k)) }
        2 -> http.Message.Bytes { bytes: @value(@socket_taken(k)) }
        3 -> http.Message.Closed { code: @load(k + 192), reason: @value(@copied_text(k + 272, @load(k + 264))) }
        4 -> http.Message.Changed { count: @load(k + 216) }
        _ -> http.Message.Nothing
    }
}

// Says to the client that this is the end, and why. http.receive gives `Closed` once it has answered, or after 5 seconds.
fn http.closeSocket(socket: http.Socket, code: int = 1000, reason: string = "") {
    if !@socket_is_code(code) { @socket_stop("{code} is no code that can be sent. Use 1000 when all is well, or one of 3000 to 4999 with a meaning of your own.") }
    if reason.len > 123 || !@is_text(@word(reason)) { @socket_stop("The reason of `http.closeSocket` can have up to 123 bytes of UTF-8. This one has {reason.len}.") }
    let r = @socket_of(socket.id, "http.closeSocket")
    let k = @load(r + 160)
    if @load(r + 24) == 1 || @load(k + 184) != 0 || @load(k + 168) == 1 { return }
    @socket_say_close(r, k, code, @word(reason) + 16, reason.len)
    @store(k + 176, @shared_clock(@get(13)) + 5000)
    // Whoever is in http.receive has to look at the time again.
    @socket_wake(r)
}

fn @socket_stop(problem: string) { @stop(@place(@word("")), @word(problem)) }

fn @socket_failed(told: int) {
    if told != 0 { @stop(@place(@word("")), @join(@word("The function of this `http.socket` has failed: "), told)) }
}

// The handshake

fn @socket_version(): http.Header { http.Header { name: "Sec-WebSocket-Version", value: "13" } }

// The status for this request, 101 when all is right.
fn @socket_asked(request: http.Request, origins: list<string>): int {
    // A list can be in several headers.
    let mut isUpgrade = false
    let mut isSocket = false
    let mut keys = 0
    for header in http.headers(request) {
        match header.name.lower() {
            "connection" -> { if @socket_has(header.value, "upgrade") { isUpgrade = true } }
            "upgrade" -> { if @socket_has(header.value, "websocket") { isSocket = true } }
            "sec-websocket-key" -> { keys += 1 }
            _ -> {}
        }
    }
    if !isSocket { return 426 }
    // In HTTP/1.0 there is no other protocol to go on with.
    if request.method != "GET" || !isUpgrade || request.body != "" || (@get(35) != 0 && @load(@stream_request() + 152) == 0) { return 400 }
    if (http.header(request, "Sec-WebSocket-Version") ?? "") != "13" { return 426 }
    let key = http.header(request, "Sec-WebSocket-Key") ?? ""
    if keys != 1 || key.len != 24 || (key.fromBase64() ?? "").len != 16 { return 400 }
    if origins.len > 0 {
        let origin = (http.header(request, "Origin") ?? "").lower()
        if !origins.any(fn(one) { one.lower() == origin }) { return 403 }
    }
    101
}

fn @socket_has(value: string, word: string): bool { value.split(",").any(fn(part) { part.replace("\t", " ").trim().lower() == word }) }

fn @socket_accept(key: string): string {
    let text = @word(key + "258EAFA5-E914-47DA-95CA-C5AB0DC85B11")
    @value(@base64_letters(@sha1(text + 16, @load(text + 8)), 20, @word("ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/"), 1))
}

// Keeps the function for after the handler. Outside of a server, as in a test, there is nobody to talk to, and it never runs.
fn @socket_keep(function: int): int {
    if @get(35) == 0 { return 0 }
    let id = @stream_keep(function) + 1099511627776
    @store(@load(@stream_request() + 424) + 8, id)
    id
}

fn @socket_is(response: http.Response): bool { response.stream >= 1099511627776 && response.body == "" }

// As for any other answer, but with the one status that no other can have.
fn @socket_can_send(s: int, response: http.Response): bool {
    if response.status != 101 { return @http_wrong("The answer of `http.socket` was given the status {response.status}. Leave it as it is, or give another `http.Response`.") }
    if @stream_kept(response.stream) == 0 { return @http_wrong("The socket of this response was made for another request. Call `http.socket` for each.") }
    @http_can_send(s, http.Response { ...response, status: 200, stream: 0 })
}

// The start and the end

// Before the function runs: this stream is a socket.
fn @socket_prepare(r: int, response: http.Response) {
    if !@socket_is(response) { return }
    let k = @scratch(592)
    @fill(k, 0, 592)
    @store(k, response.stream)
    // Neither chunks nor a length, and the end of the connection says nothing.
    @store(r + 64, 3)
    @store(r + 160, k)
}

// Sends the head, and gives the number of the socket.
fn @socket_begin(most: int, ping: int): int {
    let task = @get(46)
    let r = @load(task + 448)
    let k = @load(r + 160)
    let s = @load(r + 8)
    @store(k + 8, most)
    @store(k + 16, ping * 1000)
    @store(k + 152, @get(56) * 1000)
    if @load(r + 24) == 0 { @stream_head(r, 0, 0) }
    // What came right behind the request is still in the place that all are read into. When this waits, the server puts it away, as for the next request.
    if @load(task + 208) == 0 { @task_turn() }
    if @load(r + 24) == 1 { return @load(k) }
    let c = @http_connection(s, @load(r + 16))
    if @load(c + 8) != 0 {
        let size = @load(c + 16)
        @socket_room(k, @load(c + 8) + 64, size)
        @http_forget_input(s, c)
    }
    @load(k)
}

// The function is over, and all that it has started. Says so to the client, and waits shortly for its answer.
fn @socket_over(r: int) {
    let k = @load(r + 160)
    if @load(r + 24) == 0 && @load(k + 184) == 0 && @load(k + 168) == 0 { @socket_say_close(r, k, if @load(k + 248) == 1 { 1011 } else if @get(23) != 0 { 1001 } else { 1000 }, k, 0) }
    let end = @shared_clock(@get(13)) + 2000
    while @load(r + 24) == 0 && @load(k + 184) == 0 {
        let kind = @socket_next(r, k)
        if kind == 3 { break }
        let left = end - @shared_clock(@get(13))
        if left <= 0 { break }
        if kind == 0 { @socket_wait(r, k, 0, 0, -1, left) }
    }
    // One that has not answered may still be sending. Closing at once could take from it what is on its way.
    if @load(r + 24) == 0 && @load(k + 184) != 1 { @store(@http_connection(@load(r + 8), @load(r + 16)) + 56, 2) }
}

// Whatever has happened: gives its memory back, and the connection never sees another request.
fn @socket_end(r: int, isRight: bool) {
    let k = @load(r + 160)
    if !isRight { @store(k + 248, 1) }
    // An async.attempt around a mistake may have left it like this.
    @store(k + 24, 0)
    @guarded(@code(@socket_over), r)
    @socket_give_message(k)
    @socket_give_room(k)
    @store(@get(46) + 144, 0)
}

// Whose it is

fn @socket_of(id: int, who: string): int {
    let r = @stream_running()
    if r == 0 || @load(r + 160) == 0 || @load(@load(r + 160)) != id { @socket_stop("This socket is not that of the function that calls `{who}`. A socket works only in the function that `http.socket` got, and in what that calls or starts. For others use `shared.post`, and give `http.receive` that channel.") }
    r
}

// Waiting, and being woken

// Until something comes, there is room to send, the number of this set changes or the time is over, in milliseconds.
fn @socket_wait(r: int, k: int, page: int, set: int, bell: int, left: int) {
    // STREAM MYSQL: @stream_lend()
    if @load(r + 24) == 1 { return }
    let s = @load(r + 8)
    let socket = @load(r + 16)
    let c = @http_connection(s, socket)
    @socket_put_away(k)
    if @load(k + 552) > 65536 {
        // What the program made of a large message is in memory that nobody uses now, and it may wait for hours. That goes back to Linux.
        @store(k + 552, 0)
        @forget(@get(0), @get(48) - @get(0))
    }
    // Behind a ping that waits for room nothing is read, and Linux would say again and again that there is more.
    if @load(c + 24) != 0 { @http_events(s, 3, socket, if @load(k + 560) == 1 { 4 } else { 5 }) } else if @load(c + 72) == 1 {
        @store(c + 72, 0)
        @http_events(s, 3, socket, 1)
    }
    @store(k + 208, 0)
    @store(k + 32, if bell >= 0 { 1 } else { 0 })
    @store(k + 24, @get(46))
    // ASYNC: @limit_arm(@limit_first(@shared_clock(@get(13)) + left))
    @shared_rest(page, set, bell, (left + 999) / 1000)
    @store(k + 24, 0)
}

fn @socket_wake(r: int) {
    let k = @load(r + 160)
    let task = @load(k + 24)
    if task == 0 { return }
    @store(k + 24, 0)
    if @load(k + 32) == 1 {
        // The number has changed in the same moment, and it goes on already.
        if @load(task + 1040) == 0 { return }
        @shared_leave(@get(13), task)
    }
    @store_shared(task + 376, 0)
    @task_ready(task)
}

// The client is gone, and http.receive says so.
fn @socket_gone(r: int) { if @load(r + 160) != 0 { @socket_wake(r) } }

// The loop has heard of this connection. False when it has no socket.
fn @socket_ready(s: int, c: int, socket: int, events: int): bool {
    let task = @load(c + 64)
    let r = @load(task + 448)
    if r == 0 || @load(r + 160) == 0 { return false }
    let k = @load(r + 160)
    if @load(c + 24) != 0 && @and(events, 28) != 0 {
        @http_send_rest(s, c, socket)
        if @load(c + 64) != task { return true }
        if @load(c + 24) == 0 {
            // The time to answer counts from here, as a ping or a close was behind all that.
            let now = @shared_clock(@get(13))
            @store(k + 152, now)
            if @load(k + 160) != 0 { @store(k + 160, now) }
            if @load(k + 176) != 0 { @store(k + 176, now + 5000) }
            @socket_wake(r)
        }
    }
    if @and(events, 1) != 0 && @load(k + 24) != 0 {
        // Also when the client is gone: what it has said before that is still there.
        @socket_wake(r)
        return true
    }
    if @and(events, 24) != 0 {
        @http_close(s, socket)
        return true
    }
    if @and(events, 1) != 0 {
        // Nobody asks now, and Linux would say so again and again.
        if @load(c + 24) != 0 { @http_events(s, 3, socket, 4) } else {
            @store(c + 72, 1)
            @http_events(s, 3, socket, 0)
        }
    }
    true
}

// Sending

fn @socket_send(id: int, who: string, kind: int, text: int): bool {
    let r = @socket_of(id, who)
    let k = @load(r + 160)
    let c = @http_connection(@load(r + 8), @load(r + 16))
    while @load(r + 24) == 0 && @load(k + 168) == 0 && @load(k + 184) == 0 && @load(c + 24) != 0 {
        // ATTEMPT: @limit_here()
        @socket_wait_for_room(r)
        // ATTEMPT: @limit_look()
    }
    if @load(r + 24) == 1 || @load(k + 168) == 1 || @load(k + 184) != 0 { return false }
    let size = @load(text + 8)
    let head = k + 232
    @store_byte(head, 128 + kind)
    let mut length = 2
    if size < 126 { @store_byte(head + 1, size) } else if size < 65536 {
        @store_byte(head + 1, 126)
        @store_byte(head + 2, size / 256)
        @store_byte(head + 3, size % 256)
        length = 4
    } else {
        @store_byte(head + 1, 127)
        for i in 0..8 { @store_byte(head + 2 + i, @shift_right(size, 56 - i * 8) % 256) }
        length = 10
    }
    @socket_give(r, head, length)
    @socket_give(r, text + 16, size)
    @store(k + 552, @load(k + 552) + size)
    // Who never has to wait for its client lets the others have their turn.
    @store(r + 112, @load(r + 112) + size + 100)
    if @load(r + 112) >= 262144 {
        @store(r + 112, 0)
        @task_turn()
    }
    // STREAM MYSQL: @stream_lend()
    @load(r + 24) == 0
}

// As @stream_wait, but whoever waits goes on when the client is gone.
fn @socket_wait_for_room(r: int) {
    let task = @get(46)
    // STREAM MYSQL: @stream_lend()
    @store(task + 456, @load(r + 32))
    @store(r + 32, task)
    if @task_wait(3600) == 0 {
        let mut place = r + 32
        while @load(place) != 0 && @load(place) != task { place = @load(place) + 456 }
        if @load(place) == task { @store(place, @load(task + 456)) }
    }
}

// Bytes for the client. Small ones are collected as those of a stream, and leave when the task waits. It never waits itself.
fn @socket_give(r: int, from: int, size: int) {
    let s = @load(r + 8)
    if @load(r + 24) == 1 { return }
    @store(r + 72, @load(r + 72) + size)
    if @load(s + 2304) != 0 && (@load(s + 2304) != r || @load(s + 2312) + size > 65536) { @stream_flush(s) }
    if size > 65536 {
        @stream_frame(r, from, size)
        @stream_out(r, from, size)
        return
    }
    if @load(r + 24) == 1 { return }
    if @load(s + 2320) == 0 { @store(s + 2320, @map_memory(69632)) }
    let there = if @load(s + 2304) == r { @load(s + 2312) } else { 0 }
    @copy(@load(s + 2320) + 32 + there, from, size)
    @store(s + 2304, r)
    @store(s + 2312, there + size)
}

// A ping, a pong or a close, with up to 125 bytes.
fn @socket_control(r: int, k: int, kind: int, from: int, size: int) {
    @store_byte(k + 400, 128 + kind)
    @store_byte(k + 401, size)
    @copy(k + 402, from, size)
    @socket_give(r, k + 400, size + 2)
}

fn @socket_say_close(r: int, k: int, code: int, reason: int, size: int) {
    @socket_marks(r, k)
    @store(k + 168, 1)
    if code == 0 {
        @socket_control(r, k, 8, k, 0)
        return
    }
    @store_byte(k + 402, code / 256)
    @store_byte(k + 403, code % 256)
    @copy(k + 404, reason, size)
    @store_byte(k + 400, 136)
    @store_byte(k + 401, size + 2)
    @socket_give(r, k + 400, size + 4)
}

// Whether a close can have this code. 1004, 1005, 1006 and 1015 only mean something to a program.
fn @socket_is_code(code: int): bool { (code >= 1000 && code <= 1003) || (code >= 1007 && code <= 1014) || (code >= 3000 && code <= 4999) }

// Receiving

// What http.receive gives: 0 nothing, 1 a text, 2 bytes, 3 the end, 4 another number.
fn @socket_receive(r: int, k: int, seconds: int, key: int, seen: int): int {
    let page = @get(13)
    let first = if key == 0 { 0 } else { @shared_hash(key, page + 64) }
    let second = if key == 0 { 0 } else { @shared_hash(key, page + 80) }
    let set = if key == 0 { 0 } else { @shared_set(page, first) }
    @store(k + 40, 1)
    let kind = @socket_waited(r, k, seconds, page, set, first, second, seen)
    @store(k + 40, 0)
    if kind == 3 { @store(k + 200, 1) }
    kind
}

fn @socket_waited(r: int, k: int, seconds: int, page: int, set: int, first: int, second: int, seen: int): int {
    let mut end = -1
    while true {
        // Before all else, or a client that never stops talking would keep the server.
        // Once for the socket, as each async.attempt is a task of its own.
        if @get(23) != 0 && @load(k + 576) == 0 && @load(@get(46) + 368) != 2 {
            @store(@get(46) + 368, 2)
            @store(k + 576, 1)
            return 0
        }
        // One that always has something to say must not hide that the number has changed.
        if @load(k + 544) == 1 {
            @store(k + 544, 0)
            if set != 0 && @socket_counts(k, page, set, first, second, seen, @shared_bell(page)) { return 4 }
        }
        let kind = @socket_next(r, k)
        if kind == 1 || kind == 2 { @store(k + 544, 1) }
        if kind != 0 && kind != 6 { return kind }
        if @get(23) != 0 && @load(k + 168) == 0 {
            // It was told so already, and would still wait. No socket keeps a server from stopping.
            let reason = @word("The server stops.")
            @socket_say_close(r, k, 1001, reason + 16, @load(reason + 8))
            return @socket_is_over(k, 2, 1001, reason)
        }
        let now = @shared_clock(page)
        if end < 0 { end = now + seconds * 1000 }
        // ATTEMPT: if @limit_is_over() {
        // ATTEMPT: @store(k + 40, 0)
        // ATTEMPT: @limit_look()
        // ATTEMPT: }
        let mut left = end - now
        let mut bell = -1
        if set != 0 {
            bell = @shared_bell(page)
            if @socket_counts(k, page, set, first, second, seen, bell) { return 4 }
            // As in shared.wait: it is another one as well when it is forgotten, and without a socket to wake this process it looks once a second.
            if @load_shared(page + 264) > 0 { left = left.min(@load_shared(page + 264)) }
            if bell < 0 { left = left.min(1000) }
        }
        if now >= end { return 0 }
        if @load(r + 24) == 0 && @load(@http_connection(@load(r + 8), @load(r + 16)) + 24) != 0 {
            // It still takes what was sent before, or has 30 seconds to do so. A ping would come too late, behind all that.
        } else if @load(k + 168) == 1 {
            if now >= @load(k + 176) && @socket_takes(r, k) { @store(k + 176, now + 5000) }
            if now >= @load(k + 176) {
                @stream_lost(r)
                return @socket_is_over(k, 2, 1006, @word("The client did not answer the close."))
            }
            left = left.min(@load(k + 176) - now)
        } else if @load(k + 160) != 0 {
            if now >= @load(k + 160) + @load(k + 16) && @socket_takes(r, k) { @store(k + 160, now) }
            if now >= @load(k + 160) + @load(k + 16) {
                @stream_lost(r)
                return @socket_is_over(k, 2, 1006, @word("The client did not answer a ping."))
            }
            left = left.min(@load(k + 160) + @load(k + 16) - now)
        } else if now >= @load(k + 152) + @load(k + 16) {
            @socket_marks(r, k)
            @socket_control(r, k, 9, k, 0)
            @store(k + 160, now)
            left = left.min(@load(k + 16))
        } else { left = left.min(@load(k + 152) + @load(k + 16) - now) }
        if kind == 0 { @socket_wait(r, k, page, set, bell, left) }
    }
}

// Whether the client has taken more of what was sent before the last ping or close since this was last asked. Linux alone keeps up to some MB, and that is all in
// front of them. The ping itself does not count, nor what came after it, as the Linux of a client confirms those also when its program is dead.
fn @socket_takes(r: int, k: int): bool {
    let memory = @load(r + 8) + 1024
    if !@socket_info(r, memory) { return false }
    let taken = @load(memory + 128).min(@load(k + 584))
    let isMore = taken > @load(k + 568)
    @store(k + 568, taken)
    isMore
}

// Right before a ping or a close is given: where in all that goes to the client it stands, and how much of that it has.
fn @socket_marks(r: int, k: int) {
    let s = @load(r + 8)
    let memory = s + 1024
    if !@socket_info(r, memory) { return }
    let c = @http_connection(s, @load(r + 16))
    let kept = (if @load(c + 24) == 0 { 0 } else { @load(c + 40) }) + if @load(s + 2304) == r { @load(s + 2312) } else { 0 }
    // What was sent, without what was sent again, what Linux still has to send, and what it has not got yet.
    @store(k + 584, @load(memory + 208) - @load(memory + 216) + @and(@load(memory + 152), 4294967295) + kept)
    @store(k + 568, @load(memory + 128))
}

// getsockopt: TCP_INFO, from 8 on. In there are at 120 the bytes that the other side has confirmed, at 144 those that are not sent yet, at 200 those that were sent and at 208
// how many of these again.
fn @socket_info(r: int, memory: int): bool {
    @fill(memory, 0, 232)
    @store(memory, 216)
    @load(r + 24) == 0 && @syscall(55, @load(r + 16), 6, 11, memory + 8, memory, 0) == 0
}

// Whether the number of the key is another one by now. If not, whoever changes it rings from here on.
fn @socket_counts(k: int, page: int, set: int, first: int, second: int, seen: int, bell: int): bool {
    let number = @shared_look(page, set, first, second, seen, bell)
    @store(k + 216, number)
    number != seen
}

fn @socket_is_over(k: int, how: int, code: int, reason: int): int {
    @store(k + 184, how)
    @store(k + 192, code)
    @store(k + 256, 0)
    @store(k + 264, @load(reason + 8))
    @copy(k + 272, reason + 16, @load(reason + 8))
    3
}

// This side ends it, as the client does not keep to the protocol or sends too much.
fn @socket_refuse(r: int, k: int, code: int, reason: int): int {
    if @load(k + 168) == 0 { @socket_say_close(r, k, code, reason + 16, @load(reason + 8)) }
    @socket_is_over(k, 2, code, reason)
}

// What there is, without waiting: 0 nothing, 1 a text, 2 bytes, 3 the end, and 6 not yet known, as the others had a turn.
fn @socket_next(r: int, k: int): int {
    if @load(k + 136) != 0 { @socket_give_message(k) }
    @store(k + 560, 0)
    while true {
        if @load(k + 184) != 0 { return 3 }
        if @load(k + 208) >= 262144 {
            @store(k + 208, 0)
            @socket_put_away(k)
            @task_turn()
            return 6
        }
        let step = @socket_step(r, k)
        if step == 4 { continue }
        if step == 5 {
            @store(k + 560, 1)
            return 0
        }
        if step != 0 {
            // Others may read into the same place before this is called again.
            if step != 3 { @socket_put_rest_away(k) }
            return step
        }
        let count = @socket_read(r, k)
        if count == 0 { return 0 }
        if count < 0 { return @socket_is_over(k, 2, 1006, @word("")) }
    }
}

// Reads behind what is there, which is less than one small frame. How much, 0 when nothing has come, -1 at the end.
fn @socket_read(r: int, k: int): int {
    if @load(r + 24) == 1 { return -1 }
    let s = @load(r + 8)
    let c = @http_connection(s, @load(r + 16))
    if @load(k + 56) == @load(k + 64) {
        @socket_give_room(k)
        @store(k + 48, @load(s + 32))
    } else {
        @socket_put_rest_away(k)
        let rest = @load(k + 64) - @load(k + 56)
        @http_move_down(@load(k + 48), @load(k + 48) + @load(k + 56), rest)
        @store(k + 56, 0)
        @store(k + 64, rest)
    }
    while true {
        let count = @call(0, @load(r + 16), @load(k + 48) + @load(k + 64), 65536)
        if count == -4 { continue }
        if count == -11 { return 0 }
        if count < 1 {
            @stream_lost(r)
            return -1
        }
        @store(k + 64, @load(k + 64) + count)
        @store(k + 152, @get(56) * 1000)
        @store(k + 160, 0)
        // An hour without anything ends a connection, and this was something.
        if @load(c + 24) == 0 { @store(c + 48, @load(s + 72) + 3600) }
        return count
    }
}

// Goes on by one frame or a part of one: 0 when there has to come more, 1 a text and 2 bytes that are whole, 3 the end, 4 when it went on, and 5 when Linux has to
// send something first.
fn @socket_step(r: int, k: int): int {
    let at = @load(k + 48) + @load(k + 56)
    let there = @load(k + 64) - @load(k + 56)
    if @load(k + 96) == 1 { return @socket_more(r, k, at, there) }
    if there < 2 { return 0 }
    let kind = @load_byte(at)
    let short = @load_byte(at + 1) - 128
    if @and(kind, 112) != 0 { return @socket_refuse(r, k, 1002, @word("A reserved bit is set.")) }
    if short < 0 { return @socket_refuse(r, k, 1002, @word("A frame of a client needs a mask.")) }
    let code = kind % 16
    if code > 10 || (code > 2 && code < 8) { return @socket_refuse(r, k, 1002, @word("There is no such kind of frame.")) }
    if code > 7 && (kind < 128 || short > 125) { return @socket_refuse(r, k, 1002, @word("A ping, a pong or a close is too long or in parts.")) }
    if code == 0 && @load(k + 112) == 0 { return @socket_refuse(r, k, 1002, @word("There is no message that this goes on with.")) }
    if code > 0 && code < 3 && @load(k + 112) != 0 { return @socket_refuse(r, k, 1002, @word("The message before this one is not whole.")) }
    let wide = if short == 126 { 2 } else if short == 127 { 8 } else { 0 }
    if there < wide + 6 { return 0 }
    let mut size = short
    if wide != 0 {
        size = 0
        // Of eight bytes only 1 to 127 can be in the first, and that is far too much anyway.
        if wide == 8 && @load_byte(at + 2) > 127 { return @socket_refuse(r, k, 1002, @word("The length of a frame is wrong.")) }
        for i in 0..wide { size = size * 256 + @load_byte(at + 2 + i) }
        if size < (if wide == 2 { 126 } else { 65536 }) { return @socket_refuse(r, k, 1002, @word("The length of a frame is wrong.")) }
    }
    let mask = at + 2 + wide
    let body = mask + 4
    let head = wide + 6
    for i in 0..8 { @store_byte(k + 224 + i, @load_byte(mask + i % 4)) }
    if code > 7 {
        if there < head + size { return 0 }
        // A pong has to wait until what was sent before is gone.
        if code == 9 && @load(r + 24) == 0 && @load(@http_connection(@load(r + 8), @load(r + 16)) + 24) != 0 { return 5 }
        @socket_unmask(k, body, body, size)
        @store(k + 56, @load(k + 56) + head + size)
        @store(k + 208, @load(k + 208) + 500)
        if code == 8 { return @socket_closes(r, k, body, size) }
        if code == 9 && @load(k + 168) == 0 { @socket_control(r, k, 10, body, size) }
        return 4
    }
    if size > @load(k + 8) - @load(k + 128) { return @socket_refuse(r, k, 1009, @word("A message is larger than this server takes.")) }
    @store(k + 208, @load(k + 208) + 500)
    if code != 0 { @store(k + 112, code) }
    if code != 0 && kind > 127 && there >= head + size {
        // Most are like this: whole, and here already.
        @socket_unmask(k, body, body, size)
        @store(k + 56, @load(k + 56) + head + size)
        return @socket_whole(r, k, body, size)
    }
    @store(k + 56, @load(k + 56) + head)
    @store(k + 88, size)
    @store(k + 96, 1)
    @store(k + 104, if kind > 127 { 1 } else { 0 })
    4
}

// The next bytes of a message that comes in parts.
fn @socket_more(r: int, k: int, at: int, there: int): int {
    let size = there.min(@load(k + 88))
    if @load(k + 120) == 0 { @store(k + 120, @map_memory(@load(k + 8) + 16)) }
    @socket_unmask(k, @load(k + 120) + @load(k + 128), at, size)
    @store(k + 56, @load(k + 56) + size)
    @store(k + 88, @load(k + 88) - size)
    @store(k + 128, @load(k + 128) + size)
    if @load(k + 88) > 0 { return 0 }
    @store(k + 96, 0)
    if @load(k + 104) == 1 { @socket_whole(r, k, @load(k + 120), @load(k + 128)) } else { 4 }
}

fn @socket_whole(r: int, k: int, at: int, size: int): int {
    let kind = @load(k + 112)
    @store(k + 112, 0)
    @store(k + 128, 0)
    if kind == 1 && !@is_utf8(at, size) { return @socket_refuse(r, k, 1007, @word("A text is not UTF-8.")) }
    @store(k + 136, at)
    @store(k + 144, size)
    kind
}

fn @socket_closes(r: int, k: int, at: int, size: int): int {
    let code = if size < 2 { 0 } else { @load_byte(at) * 256 + @load_byte(at + 1) }
    if size == 1 || (size > 1 && !@socket_is_code(code)) { return @socket_refuse(r, k, 1002, @word("A close has a wrong code.")) }
    if size > 2 && !@is_utf8(at + 2, size - 2) { return @socket_refuse(r, k, 1007, @word("The reason of a close is not UTF-8.")) }
    // The same code back, unless this is the answer to ours.
    if @load(k + 168) == 0 { @socket_say_close(r, k, code, at, 0) }
    @store(k + 184, 1)
    @store(k + 192, if size == 0 { 1005 } else { code })
    @store(k + 256, 0)
    @store(k + 264, (size - 2).max(0))
    @copy(k + 272, at + 2, (size - 2).max(0))
    3
}

// Takes the mask away from so many bytes, and turns it to where the next ones start. Both places can be the same.
fn @socket_unmask(k: int, to: int, from: int, size: int) {
    let mask = @load(k + 224)
    let mut i = 0
    while i + 8 <= size {
        @store(to + i, @xor(@load(from + i), mask))
        i += 8
    }
    while i < size {
        @store_byte(to + i, @xor(@load_byte(from + i), @load_byte(k + 224 + i % 8)))
        i += 1
    }
    if size % 4 == 0 { return }
    for j in 0..8 { @store_byte(k + 232 + j, @load_byte(k + 224 + (j + size) % 4)) }
    @store(k + 224, @load(k + 232))
}

// The memory of what has come

// The message that is whole, as a text for the program.
fn @socket_taken(k: int): int {
    let text = @copied_text(@load(k + 136), @load(k + 144))
    @store(k + 208, @load(k + 208) + @load(k + 144))
    @store(k + 552, @load(k + 552) + @load(k + 144))
    @socket_give_message(k)
    text
}

fn @socket_give_message(k: int) {
    @store(k + 136, 0)
    if @load(k + 120) == 0 { return }
    @call(11, @load(k + 120), @load(k + 8) + 16, 0)
    @store(k + 120, 0)
}

// Memory of its own that starts with these bytes, and has room for the next ones behind them.
fn @socket_room(k: int, from: int, size: int) {
    let room = @map_memory(size + 69632)
    @copy(room, from, size)
    @store(k + 48, room)
    @store(k + 56, 0)
    @store(k + 64, size)
    @store(k + 72, room)
    @store(k + 80, size + 69632)
}

// What nobody has looked at leaves the place that all are read into. A message that is whole can still be there.
fn @socket_put_rest_away(k: int) {
    if @load(k + 48) != 0 && @load(k + 48) != @load(k + 72) && @load(k + 56) != @load(k + 64) { @socket_room(k, @load(k + 48) + @load(k + 56), @load(k + 64) - @load(k + 56)) }
}

// The same before this waits, and nothing is kept for what has no more bytes.
fn @socket_put_away(k: int) {
    if @load(k + 56) == @load(k + 64) { @socket_give_room(k) } else { @socket_put_rest_away(k) }
}

fn @socket_give_room(k: int) {
    if @load(k + 72) != 0 { @call(11, @load(k + 72), @load(k + 80), 0) }
    @store(k + 48, 0)
    @store(k + 56, 0)
    @store(k + 64, 0)
    @store(k + 72, 0)
}
