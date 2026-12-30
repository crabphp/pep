// Answers of others that are read piece by piece: http.open, http.read, http.close and http.download. And a body that is sent from a file.
//
// Everything of client.pep is in the scratch memory of who calls. An answer that is read later has to outlive that, so it has a memory of its
// own: while something is done for it, that takes the place of the scratch memory, @open_inside, and what is left there stays until it is closed.
//
// What follows OPEN in a comment of a library file is a line of its own in a program with this file, and a comment with ATTEMPT OPEN or ASYNC OPEN
// only when it has that part as well: see Library.php.
//
// Such a memory starts like a stream of streams.pep, as an answer can be passed on in the same way: 0 the next one of the same request, 8 its number, 16 a 0 where a
// stream has its function, 24 the line that has opened it. Then 32 what the last look gave: 1 a piece, 2 the end, 3 a problem, 40 whether it goes over TLS, 48 how the end is
// known: 0 there is no body, 1 a length, 2 chunks, 3 the end of the connection, 56 how much is still to come, 64 to 120 how far its chunks are, 120
// and 128 where the piece is and how long, 136 and 144 from where to where in the room there is something that was not looked at, 152 its `Content-Length`, or -1,
// 160 how many seconds a piece may take, 168 where its scratch memory goes on, 176 the async.attempt that opened it, or 0, 184 whether somebody waits for a piece, 192 the
// call, 200 the place, 208 the request, 216 whether that is HEAD, 224 whether its connection stays without a look at the certificate, 232 one more than the number of the file that http.download has open for it, or 0, and 240 its name. From 1024 on is the connection, at 4096 what
// the server part keeps about a request, at 8192 the room that is read into, and from 262144 on its scratch memory.
//
// A request, and the script, has the first of them at 432. A task has a 1 at 472 while it is in http.open, at 480 one more than the number of the file that its call sends as a body, or
// 0, and at 488 how long that is.

// Asks like http.send, and comes back when the head of the answer is there. Its body is read with http.read, or passed on when a handler gives this answer.
fn http.open(call: http.Call): http.Response fails http.Failed {
    let task = @get(46)
    @store(task + 472, 1)
    let answer = http.send(call) catch {
        http.Failed { reason, problem, tries } -> {
            @store(task + 472, 0)
            fail http.Failed { reason, problem, tries }
        }
    }
    @store(task + 472, 0)
    answer
}

// The next piece of an answer from http.open, as it came, or `none` after the last. Then its connection is closed.
fn http.read(answer: http.Response): string? fails http.Failed {
    let o = @open_of(answer.stream)
    if o == 0 { return none }
    let got = @open_next(o)
    if got == 3 {
        let problem: string = @value(@open_said(o))
        let reason = @client_reason(@load(o + 1024 + 32))
        @open_look(o)
        @open_close(o)
        fail http.Failed { reason, problem, tries: answer.tries }
    }
    if got == 2 {
        @open_close(o)
        return none
    }
    @value(@copied_text(@load(o + 120), @load(o + 128)))
}

// When it was the time of an async.attempt that is over. It is not closed here, as whoever has opened it outside of that reads on: nothing of it is lost, since
// what came is only used in whole pieces and records.
fn @open_look(o: int) {
    // ATTEMPT: let c = o + 1024
    // ATTEMPT: if @load(c + 32) != 4 || !@limit_was(@load(c + 8)) { return }
    // ATTEMPT: if @load(o + 232) != 0 { @open_drop_part(@load(o + 232) - 1, @value(@load(o + 240))) }
    // ATTEMPT: if @load(c + 232) == 0 {
    // ATTEMPT: @store(c + 24, 0)
    // ATTEMPT: @store(c + 32, 0)
    // ATTEMPT: @store(o + 32, 1)
    // ATTEMPT: } else {
    // But for a half record that this side has sent.
    // ATTEMPT: @store(c + 24, @word("The time of an `async.attempt` was over in the middle of what TLS had to send, so nothing more can be read."))
    // ATTEMPT: @store(c + 32, 3)
    // ATTEMPT: }
    // ATTEMPT: @limit_tell()
}

// For who does not read up to the end. Then there are no more pieces.
fn http.close(answer: http.Response) {
    let o = @open_of(answer.stream)
    // Its memory is what the reader works in.
    if o != 0 && @load(o + 184) == 1 { @stop(@place(@word("")), @word("Another piece of work is reading this answer. Wait for it before `http.close`.")) }
    if o != 0 { @open_close(o) }
}

// Asks, and puts the body of the answer into a file, which has its name only once all of it is there. An answer whose status is not one of 200 to 299 makes no file, and
// has its body as always.
fn http.download(call: http.Call, path: string, limit: int = 1073741824): http.Response fails http.Failed, file.Problem {
    let answer = http.open(call)?
    defer { http.close(answer) }
    if !http.isOk(answer) {
        let mut body = ""
        while true {
            body += http.read(answer)? ?? break
            if body.len > call.limit { fail http.Failed { reason: http.Reason.Size, problem: "The answer has more than {call.limit} bytes. If that is right, give the call a larger `limit`.", tries: answer.tries } }
        }
        return http.Response { ...answer, body, stream: 0 }
    }
    // Each piece of the answer goes through the scratch memory, and a mistake would leave the file open and on the disk.
    @room(524288)
    let part = path + ".part-" + @open_chance()
    // open: to write, new, and closed when another program starts.
    let opened = @file_call(2, part, 524481, 438)
    if opened < 0 { fail file.Problem { path, problem: @file_problem(opened) } }
    // When the time of an async.attempt is over, the file goes first.
    let o = @open_of(answer.stream)
    if o != 0 {
        @store(o + 232, opened + 1)
        @store(o + 240, @word(part))
    }
    let size = @open_save(answer, opened, limit, part) catch {
        http.Failed { reason, problem } -> {
            @open_drop_part(opened, part)
            fail http.Failed { reason, problem, tries: answer.tries }
        }
        file.Problem { problem } -> {
            @open_drop_part(opened, part)
            fail file.Problem { path, problem }
        }
    }
    @call(3, opened, 0, 0)
    file.rename(part, path) catch {
        file.Problem { problem } -> {
            file.delete(part) catch { _ -> {} }
            fail file.Problem { path, problem }
        }
    }
    http.Response { ...answer, stream: 0 }
}

fn @open_drop_part(opened: int, part: string) {
    @call(3, opened, 0, 0)
    file.delete(part) catch { _ -> {} }
}

fn @open_chance(): string {
    let bytes = @scratch(16)
    @call(318, bytes, 16, 0)
    @value(@hex_text(bytes, 16))
}

// Writes all of the answer, and gives how much it was.
fn @open_save(answer: http.Response, opened: int, limit: int, path: string): int fails http.Failed, file.Problem {
    let isTooMuch = "The answer has more than {limit} bytes. If that is right, give http.download a larger limit."
    let known = @open_known(answer.stream)
    if known > limit { fail http.Failed { reason: http.Reason.Size, problem: isTooMuch } }
    let mut size = 0
    while true {
        let piece = http.read(answer)? ?? break
        size += piece.len
        if size > limit { fail http.Failed { reason: http.Reason.Size, problem: isTooMuch } }
        let mut at = 0
        while at < piece.len {
            let count = @call(1, opened, @word(piece) + 16 + at, piece.len - at)
            if count == -4 { continue }
            if count <= 0 { fail file.Problem { path, problem: @file_problem(count) } }
            at += count
        }
    }
    size
}

// The answer with this number, if it is open and belongs to who asks, or 0.
fn @open_of(id: int): int {
    if id == 0 { return 0 }
    let mut o = @load(@stream_request() + 432)
    while o != 0 && @load(o + 8) != id { o = @load(o) }
    o
}

// How long its body is, where the server has said that, or -1.
fn @open_known(id: int): int {
    let o = @open_of(id)
    if o == 0 { -1 } else { @load(o + 152) }
}

// Takes it out of the row, and gives everything back.
fn @open_close(o: int) {
    let mut place = @stream_request() + 432
    while @load(place) != 0 && @load(place) != o { place = @load(place) }
    if @load(place) == o { @store(place, @load(o)) }
    @open_end(o)
}

fn @open_end(o: int) {
    // ATTEMPT OPEN: @async_let_go(o + 176)
    let mark = @get(0)
    @client_close(o + 1024)
    @set(0, mark)
    @call(11, o, 33554432, 0)
}

// A request is over, with all that it has opened.
fn @opens_over(task: int) {
    let mut o = @load(task + 432)
    @store(task + 432, 0)
    while o != 0 {
        let next = @load(o)
        // ATTEMPT OPEN: @store(o + 176, 0)
        @open_end(o)
        o = next
    }
}

// Those of an async.attempt that is over: closed after a mistake.
fn @opens_give_back(attempt: int, isRight: bool) {
    let mut o = @load(@stream_request() + 432)
    while o != 0 {
        let next = @load(o)
        if @load(o + 176) == attempt {
            // ATTEMPT OPEN: if isRight { @async_hand_on(o + 176) }
            // One that a piece reads at this moment is the memory that piece works in. It stays until the request is over.
            // ATTEMPT OPEN: if !isRight && @load(o + 184) == 1 { @async_let_go(o + 176) }
            if !isRight && @load(o + 184) == 0 { @open_close(o) }
        }
        o = next
    }
}

// The script gets a loop. From now on that says when something has come.
fn @opens_watch() {
    let mut o = @load(@get(46) + 432)
    while o != 0 {
        if @load(o + 1024) != 0 { @watch(@load(o + 1024) - 1) }
        o = @load(o)
    }
}

// Runs this with the memory of the answer as scratch memory. A mistake in it, which nobody should ever see, goes on in who asks once all is as it was.
fn @open_inside(o: int, function: int) {
    let mark = @get(0)
    let end = @get(48)
    let start = @get(49)
    @set(49, o + 262144)
    @set(48, o + 33488896)
    @set(0, @load(o + 168))
    let isRight = @guarded(function, o) == 1
    let after = @get(0)
    @set(0, mark)
    @set(48, end)
    @set(49, start)
    if !isRight {
        @store(o + 184, 0)
        @leave()
    }
    // What the first one has made is what all others need. What those make is gone after each.
    if @load(o + 32) == 0 { @store(o + 168, after) }
}

// Asking

// One try, like @client_follow, up to the head of the answer.
fn @open_follow(call: http.Call, tries: int): http.Response fails http.Failed {
    let mut address = call.url
    let mut method = call.method.upper()
    let mut hasBody = true
    let mut isSame = true
    let mut count = 0
    let start = @client_clock()
    while true {
        let place = @client_place(@word(address))
        if @load(place) < 0 { fail http.Failed { reason: if count == 0 { http.Reason.Call } else { http.Reason.Answer }, problem: @value(@load(place + 8)) } }
        if count == 0 { @client_ask_for(place, call.query) }
        // Also for the place that a redirect names, which is found in a copy of the whole head.
        @room(262144)
        let request = @client_request(call, place, method, hasBody, isSame)
        let o = @map_memory(33554432)
        let c = o + 1024
        let mut whole = start + call.seconds * 1000 // ATTEMPT: whole = @limit_first(whole)
        @store(c + 16, whole)
        @store(c + 8, whole.min(@client_clock() + call.connectSeconds * 1000))
        @store(o + 24, @get(60))
        @store(o + 160, call.seconds)
        @store(o + 168, o + 262144)
        @store(o + 192, @word(call))
        @store(o + 200, place)
        @store(o + 208, request)
        @store(o + 216, if method == "HEAD" { 1 } else { 0 })
        @open_inside(o, @code(@open_talk))
        // MOMENT: @store(@get(46) + 360, 0)
        if @load(c + 24) != 0 {
            let problem: string = @value(@copy_plain(@client_said(c, call)))
            let reason = @client_reason(@load(c + 32))
            let isLimit = @load(c + 32) == 4 // ATTEMPT: && @limit_was(@load(c + 8))
            @open_end(o) // ATTEMPT: if isLimit { @limit_tell() }
            fail http.Failed { reason, problem }
        }
        let status = @load(c + 40)
        let to = if call.follow && (status == 301 || status == 302 || status == 303 || status == 307 || status == 308) { @client_location(c) } else { 0 }
        if to == 0 {
            // ATTEMPT OPEN: @async_holds(o + 176)
            let task = @stream_request()
            @set(37, @get(37) + 1)
            @store(o + 8, @get(37))
            @store(o, @load(task + 432))
            @store(task + 432, o)
            return http.Response { status, type: @value(@client_type(c)), headers: @client_headers(c), tries, stream: @get(37) }
        }
        @open_end(o)
        count += 1
        if count > 5 { fail http.Failed { reason: http.Reason.Answer, problem: "The server sent the call to another address more than 5 times." } }
        let joined = @client_joined(place, to)
        let next = @client_place(joined)
        if @load(next) < 0 { fail http.Failed { reason: http.Reason.Answer, problem: "The server sent the call to an address that is not right." } }
        if @load(place) == 1 && @load(next) == 0 { fail http.Failed { reason: http.Reason.Answer, problem: "The server sent the call from https to http, where everybody can read it." } }
        let isThere = @load(next) == @load(place) && @load(next + 16) == @load(place + 16) && @same_text(@load(next + 8), @load(place + 8)) == 1
        if status < 307 && method != "HEAD" && (status == 303 || method == "POST") {
            method = "GET"
            hasBody = false
        }
        if !isThere {
            isSame = false
            if hasBody && (call.body != "" || call.file != "" || @client_has_form(call)) { fail http.Failed { reason: http.Reason.Answer, problem: "The server sent the call with its body to another host. Ask that one yourself if you trust it." } }
        }
        address = @value(joined)
    }
}

// An answer that http.send does not take, as it asks again.
fn @open_forget(answer: http.Response) {
    let o = @open_of(answer.stream)
    if o != 0 { @open_close(o) }
}

// Like @client_talk, up to the head.
fn @open_talk(o: int): int {
    let c = o + 1024
    let call: http.Call = @value(@load(o + 192))
    let place = @load(o + 200)
    let request = @load(o + 208)
    let isSecure = @load(place) == 1
    if !@client_connect(c, @load(place + 8), @load(place + 16)) { return 1 }
    if isSecure && !@tls_open(c, @load(place + 8), call.verify, @word(call.trust)) { return 1 }
    @store(o + 40, if isSecure { 1 } else { 0 })
    @store(c + 8, @load(c + 16))
    let isSent = if isSecure { @tls_send(c, request + 16, @load(request + 8)) } else { @link_write(c, request + 16, @load(request + 8)) }
    if !isSent {
        if isSecure || @load(c + 32) != 3 { return 1 }
        @store(c + 24, 0)
    }
    if @load(@get(46) + 480) != 0 && !@open_give_file(c, isSecure) { return 1 }
    // UPLOADS: if @load(@get(46) + 1048) != 0 && !@parts_send(c, isSecure, call, request) { return 1 }
    // Whoever closes this answer later may be another task.
    @open_end_file()
    @open_head(o)
    1
}

// Reads into the room behind what is there. How much, 0 at the end, or -1.
fn @open_more(o: int): int {
    let c = o + 1024
    let to = o + 8192 + @load(o + 144)
    let count = if @load(o + 40) == 1 { @tls_receive(c, to) } else { @link_read(c, to, 196608 - @load(o + 144)) }
    if count < 0 { return -1 }
    @store(o + 144, @load(o + 144) + count)
    if count > 0 && @load(o + 40) == 0 && @link_is_late(c) { -1 } else { count }
}

fn @open_head(o: int) {
    let c = o + 1024
    let s = o + 4096
    @http_name_bytes(s + 2048)
    // Whoever reads says when it is too much.
    @store(s + 112, 4611686018427387904)
    @store(o + 152, -1)
    let mut start = 0
    while true {
        let total = @load(o + 144)
        if total > start {
            let size = @client_head(c, s, o + 8192 + start, total - start)
            if size < 0 { return }
            if size > 0 {
                let status = @load(c + 40)
                start += size
                if status == 101 {
                    @client_bad(c, @word("The server wants to speak something else than HTTP."))
                    return
                }
                if status < 200 {
                    if start > 65536 {
                        @client_bad(c, @word("The server sent more than 64 KB before its answer."))
                        return
                    }
                    continue
                }
                @store(o + 136, start)
                if @load(s + 272) == 1 { @store(o + 152, @load(s + 232)) }
                @store(o + 56, @load(s + 232))
                @store(o + 48, if @load(o + 216) == 1 || status == 204 || status == 304 { 0 } else if @load(s + 360) == 1 { 2 } else if @load(s + 272) == 1 { 1 } else { 3 })
                @store(o + 88, 1)
                return
            }
        }
        let count = @open_more(o)
        if count < 0 { return }
        if count == 0 {
            if total == 0 { @link_wrong(c, 3, @word("The server closed the connection without an answer.")) } else { @client_bad(c, @word("The connection ended before the answer was complete.")) }
            return
        }
    }
}

// Reading

// 1 when there is a piece now, 2 after the last one, or 3 when something went wrong.
fn @open_next(o: int): int {
    if @load(o + 184) == 1 { @stop(@place(@word("")), @word("Another piece of work is reading this answer. Only one can do that at a time.")) }
    if @load(o + 32) > 1 { return @load(o + 32) }
    let c = o + 1024
    let mut until = @client_clock() + @load(o + 160) * 1000 // ATTEMPT: until = @limit_first(until)
    @store(c + 8, until)
    @store(c + 16, until)
    @store(o + 184, 1)
    @store(o + 32, 3)
    @open_inside(o, @code(@open_piece))
    @store(o + 184, 0)
    // MOMENT: @store(@get(46) + 360, 0)
    @load(o + 32)
}

fn @open_piece(o: int): int {
    let c = o + 1024
    let room = o + 8192
    let how = @load(o + 48)
    while true {
        let from = @load(o + 136)
        let there = @load(o + 144) - from
        if how == 0 || (how == 1 && @load(o + 56) == 0) || (how == 2 && @load(o + 88) == 5) {
            @store(o + 32, 2)
            return 1
        }
        if there > 0 {
            let mut size = there
            let mut used = there
            if how == 1 {
                size = there.min(@load(o + 56))
                used = size
                @store(o + 56, @load(o + 56) - size)
            } else if how == 2 {
                let chunks = o + 64
                @store(chunks, 0)
                @store(chunks + 8, 0)
                @store(chunks + 48, 0)
                @http_chunks(o + 4096, chunks, room + from, there)
                if @load(chunks + 24) < 0 {
                    @client_bad(c, @word("The body of the answer is in chunks that are not right."))
                    return 1
                }
                size = @load(chunks + 8)
                used = @load(chunks)
                // What is left of a line has moved right behind the piece.
                if @load(chunks + 24) != 5 { @store(o + 144, from + @load(chunks + 40)) }
            }
            @store(o + 136, from + used)
            if size > 0 {
                @store(o + 120, room + from)
                @store(o + 128, size)
                @store(o + 32, 1)
                return 1
            }
            if how == 2 && @load(o + 88) == 5 { continue }
        }
        // All that is there is a part of a line.
        let rest = @load(o + 144) - @load(o + 136)
        @http_move_down(room, room + @load(o + 136), rest)
        @store(o + 136, 0)
        @store(o + 144, rest)
        let count = @open_more(o)
        if count < 0 { return 1 }
        if count == 0 {
            if how == 3 { @store(o + 32, 2) } else { @client_bad(c, @word("The connection ended before the answer was complete.")) }
            return 1
        }
    }
}

// What went wrong while it was read.
fn @open_said(o: int): int {
    if @load(o + 1024 + 32) == 4 { @word("Nothing more of the answer came for {@load(o + 160)} seconds.") } else { @copy_plain(@load(o + 1024 + 24)) }
}

// Passing on

// The function of a stream that is the answer of somebody else. Its head goes first, as the first piece may take long.
fn @open_pass(o: int) {
    let r = @load(@get(46) + 448)
    @stream_send_bytes(r, 0, 0)
    while true {
        // When the client leaves, nobody has to wait for the next piece. What it has said since is for the loop, but that can be its end.
        @store(r + 168, o)
        if @open_is_left(@load(r + 8), @get(46), @load(r + 16)) {
            @store(r + 168, 0)
            @stream_lost(r)
            @stream_leave()
        }
        let got = @open_next(o)
        @store(r + 168, 0)
        if @load(r + 24) == 1 { @stream_leave() }
        if got == 2 { return }
        if got == 3 { @stop(@place(@word("")), @join(@word("The answer that is passed on here broke off: "), @open_said(o))) }
        @stream_send_bytes(r, @load(o + 120), @load(o + 128))
    }
}

// Whether the client of an answer that is passed on has closed its side. It could still be listening, but a browser that has left looks the same, and
// the other server may have nothing to say for hours. So it counts as gone, as with most gateways.
fn @open_is_left(s: int, task: int, socket: int): bool {
    let r = @load(task + 448)
    // recvfrom: looks without taking, and without waiting.
    r != 0 && @load(r + 168) != 0 && @syscall(45, socket, s + 1024, 1, 66, 0, 0) == 0
}

// The client of a stream has left while that waits for a piece. It goes on at once, and finds that its time is over.
fn @open_give_up(r: int) {
    let o = @load(r + 168)
    if o == 0 { return }
    @store(r + 168, 0)
    let c = o + 1024
    @store(c + 8, 0)
    // What comes from there now must not make it ready a second time.
    if @load(c) != 0 { @store(@get(41) + (@load(c) - 1) * 128 + 8, 0) }
    @task_ready(@load(r + 88))
}

// A body from a file

// The end of the head for a call that sends a file, which stays open for that.
fn @open_request(call: http.Call, text: string, hasType: bool): int {
    let task = @get(46)
    @room(16384 + text.len * 2)
    let opened = @file_call(2, call.file, 526336, 0)
    let mut size = 0
    if opened >= 0 {
        // fstat: its size is at 48.
        let about = @scratch(144)
        @call(5, opened, about, 0)
        size = @load(about + 48)
    }
    // -1 is for one that has gone since the call was looked at.
    @store(task + 480, if opened < 0 { -1 } else { opened + 1 })
    @store(task + 488, size)
    let type = if hasType { "" } else if call.type == "application/json" { "Content-Type: application/octet-stream\r\n" } else { "Content-Type: {call.type}\r\n" }
    @copy_plain(@word("{text}Content-Length: {size}\r\n{type}\r\n"))
}

// Why the file of a call cannot be sent, or "".
fn @open_file_problem(call: http.Call): string {
    if call.body != "" || call.form.len > 0 || call.uploads.len > 0 { return "A call has a `file` or a `body`, a `form` or `uploads`, and only one of them." }
    @room(16384)
    let opened = @file_call(2, call.file, 526336, 0)
    if opened < 0 { return "The `file` of a call cannot be read: {@file_problem(opened)}." }
    let about = @scratch(144)
    @call(5, opened, about, 0)
    @call(3, opened, 0, 0)
    if @load_byte(about + 25) / 16 != 8 { return "The `file` of a call is no file, but a folder, a device or a pipe." }
    let verb = call.method.upper()
    if verb == "GET" || verb == "HEAD" { "A call with a `file` needs a `method` that sends a body, such as \"PUT\"." } else { "" }
}

// For a test that gives the request to a handler, where all of it is in memory.
fn @open_read(call: http.Call): http.Call {
    let problem = @open_file_problem(call)
    if problem != "" { @stop(@place(@word("")), @word(problem)) }
    http.Call { ...call, file: "", type: if call.type == "application/json" { "application/octet-stream" } else { call.type }, body: file.read(call.file) catch { _ -> "" } }
}

// Sends it. When the server takes no more, it may have answered already, and that counts.
fn @open_give_file(c: int, isSecure: bool): bool {
    let task = @get(46)
    let opened = @load(task + 480) - 1
    let size = @load(task + 488)
    if opened < 0 {
        @link_wrong(c, 1, @word("The `file` of a call was deleted before it was sent."))
        return false
    }
    let mark = @get(0)
    let room = @scratch(65536)
    let mut at = 0
    while at < size {
        let count = @call(0, opened, room, 65536.min(size - at))
        if count == -4 { continue }
        if count <= 0 {
            @link_wrong(c, 1, @word("The `file` of a call became shorter while it was sent."))
            return false
        }
        let isSent = if isSecure { @tls_send(c, room, count) } else { @link_write(c, room, count) }
        if !isSent {
            if isSecure || @load(c + 32) != 3 { return false }
            @store(c + 24, 0)
            break
        }
        at += count
        // Neither the file nor the server may ever have to wait.
        if at % 1048576 == 0 { @task_turn() }
    }
    @set(0, mark)
    true
}

fn @open_end_file() {
    let task = @get(46)
    if @load(task + 480) > 0 { @call(3, @load(task + 480) - 1, 0, 0) }
    @store(task + 480, 0)
}
