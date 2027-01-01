// The WebSockets of a server: http.socket. How one speaks and what its memory has is in frames.pep, which a client has too.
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
// What follows SOCKETS in a comment of a library file is a line of its own in a program with this file: see Library.php.

// `most` is how many bytes a message of the client can have, and `ping` after how many seconds without anything from the client it is asked whether it is still there. With `origins`, such as
// `https://shop.example`, only pages from there can connect.
struct http.SocketSettings { most: int = 1048576, ping: int = 20, origins: list<string> = [] }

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

// The client is gone, or a send has failed. http.receive gives what has come before that, and then the end.
fn @socket_gone(r: int) {
    if @load(r + 160) == 0 { return }
    @socket_saves(r, @load(r + 160))
    @socket_wake(r)
}

// Takes what Linux still has of this client, as its connection is closed next. More than 16 MB there never is, unless somebody has set Linux up for that.
fn @socket_saves(r: int, k: int) {
    let socket = @load(r + 16)
    // recvfrom: looks without taking, and without waiting.
    if @load(k + 184) != 0 || @syscall(45, socket, @load(r + 8) + 1024, 1, 66, 0, 0) < 1 { return }
    let rest = @load(k + 64) - @load(k + 56)
    let size = rest + 16842752
    // Not with @map_memory: without memory it is lost, but this can be the loop, which must go on.
    let room = @syscall(9, 0, size, 3, 16418, -1, 0)
    if room < 0 { return }
    @copy(room, @load(k + 48) + @load(k + 56), rest)
    let mut total = rest
    while total < rest + 16777216 {
        let count = @syscall(45, socket, room + total, 65536, 64, 0, 0)
        if count == -4 { continue }
        if count < 1 { break }
        total += count
    }
    @socket_give_room(k)
    @store(k + 48, room)
    @store(k + 64, total)
    @store(k + 72, room)
    @store(k + 80, size)
}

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

// Waiting and sending

// Before a wait: the loop is to say when something comes. Behind a ping that waits for room nothing is read, and Linux would say again and again that there is more.
fn @socket_listens(r: int, k: int) {
    if @load(r + 8) == 0 { return }
    let s = @load(r + 8)
    let socket = @load(r + 16)
    let c = @http_connection(s, socket)
    if @load(c + 24) != 0 { @http_events(s, 3, socket, if @load(k + 560) == 1 { 4 } else { 5 }) } else if @load(c + 72) == 1 {
        @store(c + 72, 0)
        @http_events(s, 3, socket, 1)
    }
}

// What the connection has not given to Linux yet.
fn @socket_kept(r: int): int {
    let s = @load(r + 8)
    let c = @http_connection(s, @load(r + 16))
    (if @load(c + 24) == 0 { 0 } else { @load(c + 40) }) + if @load(s + 2304) == r { @load(s + 2312) } else { 0 }
}

// Bytes for the client. Small ones are collected as those of a stream, and leave when the task waits. It never waits itself.
fn @socket_collects(r: int, from: int, size: int) {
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

// Reads behind what is there, which is less than one small frame. How much, 0 when nothing has come, -1 at the end.
fn @socket_read_served(r: int, k: int): int {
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
        // An hour without anything ends a connection, and this was something.
        if @load(c + 24) == 0 { @store(c + 48, @load(s + 72) + 3600) }
        return count
    }
}
