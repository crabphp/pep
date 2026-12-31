// Answers that are made piece by piece: http.stream.
//
// In a server such an answer has no body but the number of a function, which the request keeps. When the handler and all around it
// are done, the server calls that function in the same task: @stream_answer. What it gives to `send` is collected for all streams
// of the worker in one place, and goes to the client when 64 KB are there, when another stream has something, or when the task
// waits, as the loop looks there before it waits itself. What does not fit into the socket is kept by the connection, as for any
// answer, and until that is gone the next `send` waits. So a stream never has more than twice 64 KB outside of its function, and
// an open one that waits has nothing but the few pages of its task.
//
// Outside of a server, as in a test that calls the handler, http.stream calls the function at once, and all of it is the body.
//
// What follows STREAM in a comment of a library file is a line of its own in a program with this file, and a comment with STREAM MYSQL,
// STREAM ASYNC or STREAM WRITING only when it has that part as well: see Library.php.
//
// Words of the runtime: 35 is 1 in a worker of a server, 37 how many streams were ever made here, 38 the last stream that was made
// outside of a server.
//
// A request has at 424 the first of the streams that it made, each in its owned memory: 0 the next one, 8 its number, which is what
// `stream` of the response has, 16 the function, 24 the line of the program that made it. At 448 a task has the stream whose function runs in it:
//
// 0 whether it is one of a server (1) or is only collected (2), 8 the worker, 16 the socket, 24 whether the client is gone, 32 the first
// task that waits in a `send`, 40 whether one is in the middle of one, 48 the response, 56 whether its head is sent, 64 how the client
// sees the end: 0 when the connection closes, 1 by chunks, 2 by the length in the head, 72 how many bytes were given so far, 80 how
// many there have to be, 88 the task of the request, 160 what sockets.pep has, 112 how many bytes went out since others had a turn, 168 the answer from open.pep of which it waits for a piece, or 0, 144 how long its head was. When it is
// only collected: 120 the text so far and 128 for each piece its length and its time, 136 when it began, 152 whose owned memory that is in. A task that waits in a
// `send` has the next one at 456.
//
// Of the worker, 2304 is the stream that has something in the place where it is collected, or 0, 2312 how much, 2320 that place, and 2328 the settings when they have `ended`, or 0.

// One piece of an answer: what it was, and how many milliseconds after the start it came.
struct http.Piece { text: string, after: int }

// An answer that `work` makes while it is sent, with what it gives to its `send`. `headers` can have the `Content-Type`.
fn http.stream<E>(headers: map<string, string>, work: fn(fn(string)) fails E): http.Response {
    let mut type = "text/plain; charset=utf-8"
    let mut others: list<http.Header> = []
    for name, value in headers { if name.lower() == "content-type" { type = value } else { others.push(http.Header { name, value }) } }
    let function = fn(_: int) {
        // Only the word that comes back, which is what is known about a failure.
        let call: fn(fn(string)): int = @value(@word(work))
        let value = call(@stream_send)
        @stream_failed(@told(work, @failure(work), value))
    }
    if @get(35) == 0 {
        let collected = @stream_collected(@word(function))
        return http.Response { type, body: @value(@load(collected)), headers: others, stream: @load(collected + 8) }
    }
    http.Response { type, headers: others, stream: @stream_keep(@word(function)) }
}

// The pieces of an answer that a test got from its handler, as they were given to `send`.
fn http.pieces(answer: http.Response): list<http.Piece> {
    let mut pieces: list<http.Piece> = []
    let mut stream = @get(38)
    while stream != 0 && @load(stream + 8) != answer.stream { stream = @load(stream) }
    if stream == 0 || answer.stream == 0 {
        @stop(@place(@word("")), @word("`http.pieces` takes the answer of `http.stream` that a test got by calling the handler. What a server answers comes in the pieces that the network makes of it."))
    }
    let all = @load(stream + 16)
    let mut at = 0
    for i in 0..@load(all + 8) / 16 {
        let length = @load(all + 16 + i * 16)
        pieces.push(http.Piece { text: answer.body.slice(at, at + length), after: @load(all + 24 + i * 16) })
        at += length
    }
    pieces
}

fn @stream_failed(told: int) {
    if told != 0 { @stop(@place(@word("")), @join(@word("The function of this `http.stream` has failed: "), told)) }
}

// Outside of a server

// Calls the function, and gives a place with the whole text and the number under which its pieces are known.
fn @stream_collected(function: int): int {
    let task = @get(46)
    let r = @scratch(176)
    @fill(r, 0, 176)
    @store(r, 2)
    @store(r + 120, @word(""))
    @store(r + 128, @word(""))
    @store(r + 136, @stream_clock())
    @store(r + 152, @get(1))
    let around = @load(task + 448)
    @store(task + 448, r)
    let place = @get(60)
    @invoke(function, 0)
    @set(60, place)
    // STREAM ASYNC: while @load(task + 264) != 0 { @async_rest(task) }
    @store(task + 448, around)
    let collected = @scratch(16)
    @store(collected, @copy_text(@load(r + 120)))
    // What stays belongs to the script, whoever has asked. It is never freed, so it does not count.
    let own = @get(1)
    let pieces = @copy_text(@load(r + 128))
    @free_text(@load(r + 120))
    @free_text(@load(r + 128))
    @set(1, PROGRAM + 512)
    let count = @load(@get(1) + 8)
    let stream = @own(32)
    @set(37, @get(37) + 1)
    @store(stream, @get(38))
    @store(stream + 8, @get(37))
    @store(stream + 16, @keep_text(pieces))
    @set(38, stream)
    @store(@get(1) + 8, count)
    @set(1, own)
    @store(collected + 8, @get(37))
    collected
}

fn @stream_collect(r: int, text: int) {
    let own = @get(1)
    let mark = @get(0)
    let piece = @scratch(32)
    @store(piece, 0)
    @store(piece + 8, 16)
    @store(piece + 16, @load(text + 8))
    @store(piece + 24, (@stream_clock() - @load(r + 136)) / 1000)
    @set(1, @load(r + 152))
    @append(r + 120, text)
    @append(r + 128, piece)
    @set(1, own)
    @set(0, mark)
}

fn @stream_clock(): int {
    let mark = @get(0)
    let time = @scratch(16)
    @call(228, 1, time, 0)
    let now = @load(time) * 1000000 + @load(time + 8) / 1000
    @set(0, mark)
    now
}

// In a server

// The task of the request that this one works for.
fn @stream_request(): int {
    let mut task = @get(46)
    // STREAM ASYNC: if @load(task + 344) != 0 { task = @load(task + 344) }
    task
}

// Keeps the function until the request is over, and gives its number.
fn @stream_keep(function: int): int {
    let task = @stream_request()
    let own = @get(1)
    // All of it goes with the memory of the request, so nobody has to free it.
    @set(1, task + 512)
    let count = @load(@get(1) + 8)
    let stream = @own(32)
    @set(37, @get(37) + 1)
    @store(stream, @load(task + 424))
    @store(stream + 8, @get(37))
    @store(stream + 16, @keep_function(function))
    @store(stream + 24, @get(60))
    @store(@get(1) + 8, count)
    @set(1, own)
    @store(task + 424, stream)
    @get(37)
}

// The stream with this number, if this request has made it, or 0.
fn @stream_kept(id: int): int {
    let mut stream = @load(@get(46) + 424)
    while stream != 0 && @load(stream + 8) != id { stream = @load(stream) }
    // OPEN: if stream == 0 { return @open_of(id) }
    stream
}

// Whether the body of this response has to be made while it is sent.
fn @stream_is_wanted(response: http.Response): bool { response.stream != 0 && response.body == "" && response.status != 204 && response.status != 304 }

// The same for a program, also in a test that has called the handler. For HEAD nothing is made.
fn @stream_is_asked(response: http.Response): bool {
    if @get(35) == 0 { return response.stream != 0 && response.status != 204 && response.status != 304 }
    @stream_is_wanted(response) && http.asked().method != "HEAD"
}

// Makes and sends all of the answer. How many bytes that were, or -1 when nothing at all was sent and something has gone wrong.
fn @stream_answer(s: int, response: http.Response): int {
    if !@http_can_send(s, response) { return -1 }
    let task = @get(46)
    let r = @scratch(232)
    @fill(r, 0, 232)
    @store(r, 1) // ENDED: @store(r + 176, -1)
    @store(r + 8, s)
    @store(r + 16, @load(task + 136))
    // While the handler waited, the client may have left.
    @store(r + 24, if @load(task + 208) == 0 || @load(@http_connection(s, @load(task + 136)) + 64) == task { 0 } else { 1 })
    @store(r + 48, @word(response))
    @store(r + 64, if @load(task + 152) == 0 { 0 } else { 1 })
    @store(r + 88, task)
    // OPEN: @store(r + 80, @open_known(response.stream))
    // OPEN: if @load(r + 80) >= 0 { @store(r + 64, 2) }
    // SOCKETS: @socket_prepare(r, response)
    if @load(r + 64) == 0 {
        // A client with HTTP/1.0 takes the end of the connection for the end of the answer. So that must not look like one before all is
        // sent, also when this process is killed. The connection does not stay.
        @store(task + 144, 0)
        if @load(r + 24) == 0 { @stream_linger(r, 1) }
    }
    @store(task + 448, r)
    // What happened at the end of the handler, such as to its connection, is over.
    // STREAM CAUSE: @store(task + 160, 0)
    let stream = @stream_kept(response.stream)
    let mut isRight = @guarded(@code(@stream_work), stream) == 1
    // STREAM CAUSE: if !isRight && @load(task + 160) == 0 { @store(task + 160, 2) }
    // MISTAKE: if !isRight && @load(r + 24) == 0 { @said_keep(@load(task + 416)) }
    @set(60, 0)
    @task_settle() // ASYNC: if !@async_settle(isRight) { isRight = false } // HOLDS PROCESSES: @processes_over(task)
    // MISTAKE: if !isRight && @load(r + 24) == 0 && @load(@load(task + 416) + 8) == 0 { @said_keep(@load(task + 416)) }
    // SOCKETS: if @load(r + 160) != 0 { @socket_end(r, isRight) }
    @store(task + 448, 0)
    // ENDED: if @load(task + 248) != 0 {
    // HOLDS: if @load(r + 24) == 1 || !isRight { @http_drop_moment(task) }
    // ENDED: } else {
    // HOLDS: @http_held_over(task, @load(r + 24) == 0 && isRight)
    // ENDED: }
    if @load(r + 24) == 0 && !isRight && @load(r + 56) == 0 {
        if @load(r + 64) == 0 { @stream_linger(r, 0) }
        return -1
    }
    if @load(r + 24) == 0 && isRight { isRight = @stream_end(r) }
    if @load(r + 24) == 0 && !isRight {
        // What was made before is sent, and then the connection ends without the end of the answer.
        if @load(s + 2304) == r { @stream_flush(s) }
        @store(task + 144, 0)
        if @load(r + 64) == 0 { @stream_reset(r) }
    }
    let mut isHeard = @load(s + 2328) != 0 // ENDED: if @load(task + 248) != 0 { isHeard = true }
    if isHeard {
        let isBroken = @load(r + 24) == 0 && !isRight
        let mut isAwaited = @load(r + 24) == 0 && isRight // ENDED: if isBroken && @load(r + 64) != 0 { isAwaited = true }
        if isAwaited {
            // Until then the client can still leave.
            @store(task + 448, r)
            @guarded(@code(@stream_is_sent), r)
            @store(task + 448, 0)
        }
        // Nobody waits in a `send` any more, and this is only for @stream_ended.
        @store(task + 456, if isBroken { 2 } else { @load(r + 24) }) // ENDED: if @load(task + 248) != 0 { @store(@load(task + 248) + 48, @ended_taken(r)) }
    }
    @store(s + 240, @load(task + 144))
    @store(s + 256, @load(task + 152))
    @load(r + 144) + @load(r + 72)
}

// In the place of a length. A client with HTTP/1.0 knows no chunks, and only sees that the connection ends.
fn @stream_length(s: int, id: int, to: int): int {
    // OPEN: if @open_known(id) >= 0 { return @write_json_int(@http_put(to, @word("\r\nContent-Length: ")), @open_known(id)) }
    if @load(s + 256) == 1 { return @http_put(to, @word("\r\nTransfer-Encoding: chunked")) }
    @store(s + 240, 0)
    to
}

fn @stream_log(s: int, response: http.Response, request: http.Request, sent: int, started: int) {
    let ended = @http_microseconds(s)
    @store(s + 376, ended)
    @store(s + 368, response.status)
    @http_log(s, @word(request.method) + 16, request.method.len, @word(request.path) + 16, request.path.len, sent, ended - started)
}

fn @stream_work(stream: int): int {
    @set(60, @load(stream + 24))
    // OPEN: if @load(stream + 16) == 0 {
    // OPEN: @open_pass(stream)
    // OPEN: return 1
    // OPEN: }
    @invoke(@load(stream + 16), 0)
    1
}

fn @stream_is_sent(r: int) {
    let c = @http_connection(@load(r + 8), @load(r + 16))
    // Only http.ended has a file here: see ended.pep.
    while @load(r + 24) == 0 && (@load(c + 24) != 0 || @load(c + 96) != 0) { @stream_wait(r) }
}

// Tells the program that this answer is over. It may do in there what a handler may.
fn @stream_ended(s: int, response: http.Response) {
    let task = @get(46)
    let told = @scratch(24)
    @store(told, @load(s + 2328))
    @store(told + 8, response.status)
    @store(told + 16, @load(task + 456))
    let isRight = @guarded(@code(@stream_tell), told) == 1
    @set(60, 0)
    @task_settle() // ASYNC: @async_settle(isRight) // HOLDS PROCESSES: @processes_over(task)
    // HOLDS: @http_held_over(task, isRight)
    @store(s + 240, @load(task + 144))
    @store(s + 256, @load(task + 152))
}

fn @stream_tell(told: int): int {
    let settings: http.Settings = @value(@load(told))
    if let ended = settings.ended {
        ended(@load(told + 8), match @load(told + 16) {
            0 -> http.End.Whole
            1 -> http.End.Left
            _ -> http.End.Broken
        })
    }
    1
}

// The function has come to its end. False when that is not the end of the answer.
fn @stream_end(r: int): bool {
    let s = @load(r + 8)
    if @load(r + 56) == 0 { @stream_head(r, 0, 0) }
    if @load(r + 64) == 2 && @load(r + 72) != @load(r + 80) { return false }
    if @load(s + 2304) == r { @stream_flush(s) }
    if @load(r + 64) == 1 { @stream_out(r, @word("0\r\n\r\n") + 16, 5) }
    if @load(r + 64) == 0 && @load(r + 24) == 0 { @stream_linger(r, 0) }
    true
}

// SO_LINGER: whether closing the socket is an error for the client, also when Linux closes it because this process has ended.
fn @stream_linger(r: int, on: int) {
    let memory = @load(r + 8) + 1024
    @store(memory, on)
    @syscall(54, @load(r + 16), 1, 13, memory, 8, 0)
}

// Ends the connection with an error for the client: connect with the address 0. What else happens to it is up to the server, as for any that has ended.
fn @stream_reset(r: int) {
    let memory = @load(r + 8) + 1024
    @fill(memory, 0, 16)
    @call(42, @load(r + 16), memory, 16)
}

// What a program gets as `send`.
fn @stream_send(text: string) {
    let r = @stream_running()
    if r == 0 { @stop(@place(@word("")), @word("This `send` belongs to an `http.stream` whose function is over.")) }
    if @load(r) == 2 {
        @stream_collect(r, @word(text))
        return
    }
    @stream_send_bytes(r, @word(text) + 16, text.len)
}

fn @stream_send_bytes(r: int, from: int, size: int) {
    if @load(r + 24) == 1 { @stream_leave() }
    // Here, before anything of it is on its way, a time limit can end it.
    // ATTEMPT: while @load(@get(46) + 1056) != 0 && (@load(r + 40) == 1 || @load(@http_connection(@load(r + 8), @load(r + 16)) + 24) != 0) {
    // ATTEMPT: @limit_here()
    // ATTEMPT: @stream_wait(r)
    // ATTEMPT: @limit_look()
    // ATTEMPT: }
    // Another piece of work may be in the middle of a long text.
    while @load(r + 40) == 1 { @stream_wait(r) }
    @store(r + 40, 1)
    @stream_give(r, from, size)
    @store(r + 40, 0)
    if @load(r + 32) != 0 { @stream_wake(r) }
    if @load(r + 24) == 1 { @stream_leave() }
    // STREAM MYSQL: @stream_lend()
}

// The stream whose function has called this, also from a piece of work.
fn @stream_running(): int {
    let mut task = @get(46)
    // STREAM ASYNC: while @load(task + 448) == 0 && @load(task + 296) != 0 { task = @load(task + 296) }
    @load(task + 448)
}

fn @stream_give(r: int, from: int, size: int) {
    let s = @load(r + 8)
    let c = @http_connection(s, @load(r + 16))
    if @load(r + 64) == 2 && @load(r + 72) + size > @load(r + 80) { @stop(@place(@word("")), @word("This answer is longer than its `Content-Length` says.")) }
    @store(r + 72, @load(r + 72) + size)
    let mut at = 0
    if @load(r + 56) == 0 {
        // The first piece goes at once, with the head.
        at = size.min(65536)
        @stream_head(r, from, at)
    }
    while at < size && @load(r + 24) == 0 {
        if @load(c + 24) != 0 {
            // ATTEMPT: @limit_here()
            @stream_wait(r)
            // ATTEMPT: if @limit_is_over() {
            // ATTEMPT: @stream_rest(r, from + at, size - at)
            // ATTEMPT: return
            // ATTEMPT: }
            continue
        }
        if @load(s + 2304) != r && @load(s + 2304) != 0 { @stream_flush(s) }
        if @load(s + 2320) == 0 { @store(s + 2320, @map_memory(69632)) }
        let there = if @load(s + 2304) == r { @load(s + 2312) } else { 0 }
        let part = (size - at).min(65536 - there)
        @copy(@load(s + 2320) + 32 + there, from + at, part)
        @store(s + 2304, r)
        @store(s + 2312, there + part)
        at += part
        if there + part < 65536 { break }
        @stream_flush(s)
        @store(r + 112, @load(r + 112) + 65536)
        if @load(r + 112) >= 262144 {
            // Who never has to wait for its client lets the others have their turn.
            @store(r + 112, 0)
            @task_turn()
        }
    }
}

// The time of an async.attempt is over in the middle of a text, and the client has to get all of it: the connection keeps the rest, in one chunk.
fn @stream_rest(r: int, from: int, size: int) {
    let s = @load(r + 8)
    if @load(s + 2304) == r { @stream_flush(s) }
    let room = @map_memory(size + 64)
    @copy(room + 32, from, size)
    let start = @stream_frame(r, room + 32, size)
    @stream_out(r, start, @load(r + 104))
    @call(11, room, size + 64, 0)
}

// Sends the head, with the first piece behind it, and all that the connection still has to answer before it.
fn @stream_head(r: int, from: int, size: int) {
    let s = @load(r + 8)
    let task = @load(r + 88)
    let socket = @load(r + 16)
    @store(r + 56, 1)
    @store(s + 240, @load(task + 144))
    @store(s + 256, @load(task + 152))
    let before = @load(s + 48) // ENDED: @ended_begins(r)
    let hasHead = @http_respond(s, @value(@load(r + 48)), false) // ENDED: @store(r + 208, @load(s + 48) - before)
    // Without a head nothing may follow, as that would be taken for one.
    if !hasHead {
        @stream_lost(r)
        return
    }
    // From here on the client counts on it that the connection stays, also when the server is told to stop meanwhile.
    if @load(task + 144) == 1 && @load(s + 96) == 0 { @store(task + 144, 2) }
    @store(r + 144, @load(s + 48) - before)
    if size > 0 {
        let to = @load(s + 40) + @load(s + 48)
        @copy(to + 32, from, size)
        let start = @stream_frame(r, to + 32, size)
        // Right behind the head.
        let length = @load(r + 104)
        @copy(to, start, length)
        @store(s + 48, @load(s + 48) + length)
    }
    if @http_send(s, @http_connection(s, socket), socket) < 0 { @stream_lost(r) }
}

// Writes what makes a chunk of this around it, where 16 bytes have to be free before it and 2 after it. Gives where it starts now, and leaves at 104 how long
// it is.
fn @stream_frame(r: int, from: int, size: int): int {
    @store(r + 104, size)
    if @load(r + 64) != 1 {
        // ENDED: @ended_framed(r, size, size)
        return from
    }
    @store_byte(from - 2, 13)
    @store_byte(from - 1, 10)
    @store_byte(from + size, 13)
    @store_byte(from + size + 1, 10)
    let mut start = from - 2
    let mut left = size
    while left > 0 {
        start -= 1
        @store_byte(start, @http_digit(left % 16))
        left /= 16
    }
    @store(r + 104, from + size + 2 - start) // ENDED: @ended_framed(r, size, from + size - start)
    start
}

// Sends what was collected, whichever stream it is of.
fn @stream_flush(s: int) {
    let r = @load(s + 2304)
    @store(s + 2304, 0)
    let start = @stream_frame(r, @load(s + 2320) + 32, @load(s + 2312))
    @stream_out(r, start, @load(r + 104))
}

// Bytes for the client, after all that is still to be sent. It never waits: what does not fit is kept.
fn @stream_out(r: int, from: int, size: int) {
    if @load(r + 24) == 1 { return }
    let s = @load(r + 8)
    let socket = @load(r + 16)
    let c = @http_connection(s, socket)
    let mut at = 0
    if @load(c + 24) == 0 {
        while at < size {
            let count = @syscall(44, socket, from + at, size - at, 16384, 0, 0)
            if count == -11 { break }
            if count > 0 {
                at += count // ENDED: @ended_count(s, socket, count)
            } else if count != -4 {
                @stream_lost(r)
                return
            }
        }
        // An hour without anything ends it.
        @store(c + 48, @load(s + 72) + if at < size { 30 } else { 3600 })
        if at < size { @http_events(s, 3, socket, 4) }
    }
    if at < size { @http_keep(c, from + at, size - at) }
}

// Sending has failed. Closing the socket now would take it from under the server, but Linux says from now on that it has ended.
fn @stream_lost(r: int) {
    // A client with HTTP/1.0 takes a plain end for the end of the answer: it has to see that this one broke.
    if @load(r + 64) == 0 && @load(r + 24) == 0 { @stream_reset(r) }
    @call(48, @load(r + 16), 2, 0)
    @stream_is_gone(r)
}

fn @stream_is_gone(r: int) {
    let s = @load(r + 8) // ENDED: @ended_left(r)
    @store(r + 24, 1)
    if @load(s + 2304) == r { @store(s + 2304, 0) }
    @stream_wake(r)
    // OPEN: @open_give_up(r)
    // SOCKETS: @socket_gone(r)
}

// The server closes the connection of this task, which still works.
fn @stream_left(task: int) {
    let r = @load(task + 448)
    if r != 0 { @stream_is_gone(r) }
}

// All that was left to send is gone.
fn @stream_goes_on(task: int) {
    let r = @load(task + 448)
    if r != 0 { @stream_wake(r) }
}

// Until there is room again, or another one is no longer in the middle of its text.
fn @stream_wait(r: int) {
    let task = @get(46)
    // STREAM MYSQL: @stream_lend()
    @store(task + 456, @load(r + 32))
    @store(r + 32, task)
    if @task_wait(3600) == 0 {
        // Nobody has woken it, so it is still in the row.
        let mut place = r + 32
        while @load(place) != 0 && @load(place) != task { place = @load(place) + 456 }
        if @load(place) == task { @store(place, @load(task + 456)) }
    }
    if @load(r + 24) == 1 { @stream_leave() }
}

fn @stream_wake(r: int) {
    let mut next = @load(r + 32)
    @store(r + 32, 0)
    while next != 0 {
        let task = next
        next = @load(task + 456)
        @task_ready(task)
    }
}

// The client is gone. This ends the function as a mistake does, but it is none, so nothing is written. An async.attempt around it hears of it.
fn @stream_leave() {
    if @get(33) != 0 {
        let text = @word("The client of this `http.stream` has left.\n")
        @set(34, @load(text + 8))
        @copy(@get(33), text + 16, @load(text + 8))
    }
    @leave()
}

// Whoever waits for a client needs no connection to the database meanwhile, but others may. In a transaction it has to keep it.
fn @stream_lend() {
    if @get(35) == 0 || @stream_running() == 0 { return }
    // STREAM MYSQL: let c = @load(@get(46) + 168)
    // STREAM MYSQL: if c != 0 && @load(c + 8) == 0 && @load(c + 24) % 2 == 0 && @load(c + 216) == 0 { @mysql_end(c) }
}
