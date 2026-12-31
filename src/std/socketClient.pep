// A WebSocket that a program opens to a server: http.openSocket. What is done with it then is in frames.pep, as for those of http.socket.
//
// It is a connection of net.pep: how that begins, over TLS too, whose it is and when it is closed is all there, and the number of the socket is that of the connection. From the
// answer of the server on, the calls of net.pep are not for it.
//
// Reading and sending never wait in here. What Linux does not take is kept, and goes out when the loop says that there is room. When there is nothing to read, TLS comes back at once, as it
// does when a time is over. All waiting is in @socket_wait, for the server, the time and a number of shared.pep at once. So one piece of work can send while another one receives, also over TLS, where reading
// can have to send too. A script that has no loop waits with poll.
//
// At 248 a connection has the memory of the socket, `r`, 73728 bytes. Those words that a stream has too mean the same: 8 is 0, 16 the connection, 24 whether it is broken, 32 the first task that waits for room, 72 how
// much was sent, 112 how much since others had a turn, 136 whether nothing can be sent any more, while what has come can still be read, 144 whether TLS owes the server new keys, 160 what frames.pep has, which is at 1024 here. Then 40 how many calls work with it, 48 the memory with what is still to be sent, or 0, 56 its size, 64 and 80 from where to where in it that is, 96 when Linux
// took something last, 104 whether it was the program that closed it, 120 and 128 what TLS gets and gives, 256 to 511 for calls of Linux, and from 2048 on a frame that is made ready.
//
// The table of the files has the address of `r` at 32, so the loop knows whom to wake. Of one that is over nothing stays but a row in a table for the last 64, at 1168 of the script: [number][whether the program knows]
// [code][length][reason]. So who has closed a socket can still ask with which code the server has answered.
//
// What follows CLIENTS in a comment of a library file is a line of its own in a program with this file: see Library.php.

// Opens a WebSocket at an address with wss:// or ws://. The call can have a `query`, `headers`, a `token` or a `user`, `seconds` until the answer of the server is there, `connectSeconds`, `verify` and
// `trust`. Its `limit` is how many bytes a message of the server can have. After `ping` seconds without anything from the server it is asked whether it is still there.
fn http.openSocket(call: http.Call, ping: int = 20): http.Socket fails http.Failed {
    @client_settings(call)
    if ping < 1 || ping > 1800 { @socket_stop("The `ping` of `http.openSocket` can be 1 to 1800 seconds. This one is {ping}.") }
    if call.limit < 1 { @socket_stop("The `limit` of a call for `http.openSocket` is how many bytes a message can have, 1 to 104857600. This one is {call.limit}.") }
    if call.method != "GET" || call.body != "" || @client_has_form(call) || call.retries != 0 || call.follow { @socket_stop("A call for `http.openSocket` has no `method`, no `body`, `form` or `uploads`, no `retries` and no `follow`.") }
    // OPEN: if call.file != "" { @socket_stop("A call for `http.openSocket` has no `file`.") }
    let small = call.url.slice(0, 8).lower()
    // The address of a server as http.start gives it is as good.
    let isPlain = small.startsWith("ws://") || small.startsWith("http://")
    if !isPlain && !small.startsWith("wss://") && small != "https://" { fail http.Failed { reason: http.Reason.Call, problem: "The address of a WebSocket starts with wss:// or ws://, and this one is `{@net_shown(call.url)}`." } }
    let mut problem: string = @value(@client_problem(call))
    for header in call.headers {
        let name = header.name.lower()
        if name == "upgrade" || (name.startsWith("sec-websocket-") && name != "sec-websocket-protocol") { problem = "Pep writes the header `{header.name}` itself." }
    }
    if problem != "" { fail http.Failed { reason: http.Reason.Call, problem } }
    let place = @client_place(@word((if isPlain { "http" } else { "https" }) + call.url.slice(call.url.indexOf(":") ?? 0)))
    if @load(place) < 0 { fail http.Failed { reason: http.Reason.Call, problem: @value(@load(place + 8)) } }
    @client_ask_for(place, call.query)
    let chance = @scratch(16)
    @chance(chance, 16)
    let key: string = @value(@base64_letters(chance, 16, @word("ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/"), 1))
    let plain: string = @value(@client_request(call, place, "GET", false, true))
    // No header of the call can have a new line in it, so there is only one of these.
    let request = plain.replace("\r\nConnection: close\r\n", "\r\nConnection: Upgrade\r\nUpgrade: websocket\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: {key}\r\n")
    let until = @client_clock() + call.seconds * 1000
    let connection = net.connect(@value(@load(place + 8)), @load(place + 16), call.connectSeconds.min(call.seconds)) catch {
        net.Failed { reason, problem: why } -> fail http.Failed { reason: @socket_reason(reason), problem: why, tries: 1 }
    }
    let id = connection.id
    let n = @net_find(id)
    let c = n + 1024
    @store(c + 8, until)
    // ATTEMPT: @store(c + 8, @limit_first(until))
    @store(c + 16, @load(c + 8))
    @store(n + 80, @load(place))
    @store(n + 112, if call.verify { 1 } else { 0 })
    @store(n + 120, @load(place + 8))
    @store(n + 128, @word(call.trust))
    @store(n + 88, @word(request))
    @net_inside(n, @code(@socket_greets))
    if @load(c + 24) != 0 {
        let kind = @load(c + 32)
        let said: string = if kind == 4 { "There was no complete answer within {call.seconds} seconds." } else { @value(@copy_plain(@load(c + 24))) }
        // ATTEMPT: let isLimit = kind == 4 && @limit_was(@load(c + 8))
        @net_drop(n)
        // ATTEMPT: if isLimit { @limit_tell() }
        fail http.Failed { reason: @client_reason(kind), problem: said, tries: 1 }
    }
    let answer = http.Request { head: @value(@copied_text(@load(c + 48), @load(c + 56) - @load(c + 48))) }
    let wrong = if @load(c + 40) == 101 { @socket_wrong(answer, call, key) } else { "The server answered with the status {@load(c + 40)}, and not with a WebSocket.{@socket_says(n, answer)}" }
    if wrong != "" {
        @net_drop(n)
        fail http.Failed { reason: http.Reason.Answer, problem: wrong, tries: 1 }
    }
    @socket_opens(n, call.limit, ping)
    http.Socket { id, protocol: http.header(answer, "Sec-WebSocket-Protocol") ?? "" }
}

fn @socket_reason(reason: net.Reason): http.Reason {
    match reason {
        Call -> http.Reason.Call
        Host -> http.Reason.Host
        Connection -> http.Reason.Connection
        Time -> http.Reason.Time
        Certificate -> http.Reason.Certificate
        Answer -> http.Reason.Answer
        Size -> http.Reason.Size
    }
}

// TLS when it is wanted, the request, and the head of the answer. In the memory of the connection. What comes behind the head stays in its room.
fn @socket_greets(n: int): int {
    let c = n + 1024
    let isSecure = @load(n + 80) == 1
    if isSecure {
        @net_shake(n)
        if @load(c + 24) != 0 { return 1 }
    }
    let request = @load(n + 88)
    let isSent = if isSecure { @tls_send(c, request + 16, @load(request + 8)) } else { @link_write(c, request + 16, @load(request + 8)) }
    if !isSent { return 1 }
    // As in @client_read.
    let s = @scratch(2304)
    @fill(s, 0, 2304)
    @http_name_bytes(s + 2048)
    let room = n + 8192
    let mut start = 0
    let mut total = 0
    while true {
        if total > start {
            let size = @client_head(c, s, room + start, total - start)
            if size < 0 { return 1 }
            if size > 0 {
                start += size
                if @load(c + 40) >= 200 || @load(c + 40) == 101 { break }
                if start > 65536 {
                    @client_bad(c, @word("The server sent more than 64 KB before its answer."))
                    return 1
                }
                continue
            }
        }
        let count = if isSecure { @tls_receive(c, room + total) } else { @link_read(c, room + total, 65536) }
        if count < 0 || @link_is_late(c) { return 1 }
        if count == 0 {
            if total == 0 { @link_wrong(c, 3, @word("The server closed the connection without an answer.")) } else { @client_bad(c, @word("The connection ended before the answer was complete.")) }
            return 1
        }
        total += count
    }
    @store(n + 48, start)
    @store(n + 56, total)
    1
}

// What is not right about an answer with the status 101, or "".
fn @socket_wrong(answer: http.Request, call: http.Call, key: string): string {
    let mut isUpgrade = false
    let mut isSocket = false
    let mut accepts: list<string> = []
    let mut chosen: list<string> = []
    let mut isOther = false
    for header in http.headers(answer) {
        match header.name.lower() {
            "connection" -> { if @socket_has(header.value, "upgrade") { isUpgrade = true } }
            "upgrade" -> { if header.value.lower() == "websocket" { isSocket = true } }
            "sec-websocket-accept" -> accepts.push(header.value)
            "sec-websocket-protocol" -> chosen.push(header.value)
            "sec-websocket-extensions" -> { isOther = true }
            _ -> {}
        }
    }
    if !isUpgrade || !isSocket { return "The server wants to speak something else than WebSocket." }
    if accepts != [@socket_accept(key)] { return "The `Sec-WebSocket-Accept` of the server is not right for this request." }
    if isOther { return "The server uses an extension that nobody has asked for." }
    let mut asked: list<string> = []
    for header in call.headers { if header.name.lower() == "sec-websocket-protocol" { for name in header.value.split(",") { asked.push(name.trim()) } } }
    if chosen.len > 1 || chosen.any(fn(name) { !asked.contains(name) }) { return "The server has chosen a protocol that nobody has asked for." }
    ""
}

// The start of the body that came with another answer, where its length is known, for the message.
fn @socket_says(n: int, answer: http.Request): string {
    if http.header(answer, "Content-Length") == none { return "" }
    let from = @load(n + 48)
    let said: string = @value(@copied_text(n + 8192 + from, (@load(n + 56) - from).min(200)))
    let first = said.trim().split("\n")[0].trim()
    if first == "" || !first.isUtf8() || @http_has_control(@word(first)) { "" } else { " It says: {first}" }
}

// From here on it is a WebSocket.
fn @socket_opens(n: int, most: int, ping: int) {
    let c = n + 1024
    let r = @map_memory(73728)
    let k = r + 1024
    @store(r + 16, n)
    @store(r + 160, k)
    @store(k, @load(n + 8))
    @store(k + 8, most)
    @store(k + 16, ping * 1000)
    @store(k + 48, n + 8192)
    @store(k + 56, @load(n + 48))
    @store(k + 64, @load(n + 56))
    @store(k + 72, n + 8192)
    @store(k + 80, -1)
    @store(k + 152, @shared_clock(@get(13)))
    @store(r + 96, @load(k + 152))
    // The time is over when it says so, and nothing in here waits.
    @store(c + 8, 4611686018427387904)
    @store(c + 248, 3)
    @store(n + 248, r)
    // What the start of TLS has needed goes back to Linux.
    let first = if @load(n + 24) == 1 { @load(n + 64) } else { n + 2105344 }
    @forget(first, n + 33488896 - first)
    @socket_seen(n)
}

// The loop is to know it, also one that a script gets later.
fn @socket_seen(n: int) {
    if @load(n + 248) == 0 || @load(n + 1024) == 0 || @get(41) == 0 { return }
    @store(@get(41) + (@load(n + 1024) - 1) * 128 + 32, @load(n + 248))
}

// Whose it is

fn @socket_open_of(id: int): int {
    let n = @net_find(id)
    if n == 0 || @load(n + 248) == 0 { @socket_stop("This socket is closed, or somebody else has opened it: one of the script is not for the requests of its server, and one of a request not for the next.") }
    @load(n + 248)
}

// While somebody works with it, an async.attempt that is over does not take it away.
fn @socket_uses(r: int) {
    if @load(r + 8) != 0 { return }
    @store(r + 40, @load(r + 40) + 1)
    @store(@load(r + 16) + 144, 1)
}

fn @socket_unused(r: int) {
    if @load(r + 8) != 0 { return }
    @store(r + 40, @load(r + 40) - 1)
    if @load(r + 40) == 0 { @store(@load(r + 16) + 144, 0) }
}

// The end of a call. The last one after the end of the socket gives back what that had.
fn @socket_leaves(r: int) {
    if @load(r + 8) != 0 { return }
    @socket_unused(r)
    if @load(r + 40) != 0 { return }
    let k = @load(r + 160)
    let n = @load(r + 16)
    if @load(k + 552) > 65536 && @load(k + 136) == 0 {
        // As in @socket_wait: what a large message went through. Behind what nobody has looked at yet.
        @forget(r + 2048, 71680)
        @forget(n + 8192 + @load(k + 64), 2097152 - @load(k + 64))
    }
    if @load(k + 200) == 1 {
        let row = @socket_row(@load(k))
        @store(row, @load(k))
        @store(row + 8, if @load(r + 104) == 1 { 0 } else { 1 })
        @store(row + 16, @load(k + 192))
        @store(row + 24, @load(k + 264))
        @copy(row + 32, k + 272, @load(k + 264))
        @net_drop(n)
    } else if @load(r + 24) == 1 && @load(n + 1024) != 0 {
        // The program has not asked yet how it ended, and maybe never does.
        @store(n + 1024 + 248, 1)
        let mark = @get(0)
        @client_close(n + 1024)
        @set(0, mark)
    }
}

fn @socket_row(id: int): int {
    if @load(PROGRAM + 1168) == 0 { @store(PROGRAM + 1168, @map_memory(10240)) }
    @load(PROGRAM + 1168) + id % 64 * 160
}

// http.receive for one that is over.
fn @socket_remembered(id: int): http.Message {
    let row = @socket_row(id)
    if @load(row) != id || id == 0 { @socket_open_of(id) }
    if @load(row + 8) == 1 {
        @task_turn()
        @socket_stop("`http.receive` has given `Closed` for this socket already, and nothing comes after that. Leave the loop there, with `break`.")
    }
    @store(row + 8, 1)
    http.Message.Closed { code: @load(row + 16), reason: @value(@copied_text(row + 32, @load(row + 24))) }
}

// http.closeSocket: waits for the answer of the server, unless somebody is in http.receive, who hears it. What still comes before it is thrown away.
fn @socket_hangs_up(r: int, code: int, reason: string) {
    let k = @load(r + 160)
    if @load(r + 24) == 0 && @load(k + 184) == 0 && @load(k + 168) == 0 {
        @socket_say_close(r, k, code, @word(reason) + 16, reason.len)
        @store(k + 176, @shared_clock(@get(13)) + 5000)
    }
    if @load(k + 40) == 1 {
        @socket_wake(r)
        return
    }
    if @load(k + 200) == 1 { return }
    @socket_uses(r)
    @socket_waits_for_close(r, k)
    @store(r + 104, 1)
    @socket_leaves(r)
}

// Until the close of the server is there, or the time at 176 is over. Messages are thrown away.
fn @socket_waits_for_close(r: int, k: int) {
    while true {
        let kind = @socket_receive(r, k, 86400, 0, 0)
        if kind == 3 { return }
        if kind != 0 && @shared_clock(@get(13)) >= @load(k + 176) {
            // It never stops talking.
            @socket_ends(r)
            @socket_is_over(k, 2, 1006, @word("The server did not answer the close."))
            @store(k + 200, 1)
            return
        }
    }
}

// Its request is over, and the loop of the server calls this. What was sent goes out, and the server hears that this side goes away and may answer: a task of its own does that, for
// up to two seconds, as at the end of the function of a server. False when there is none.
fn @socket_lingers(n: int, owner: int): bool {
    let task = @task_take()
    if task == 0 { return false }
    // It is nobody's request, and has no connection.
    @store(task + 136, 0)
    @store(task + 144, 0)
    @store(task + 200, 0)
    @store(task + 208, 1)
    @store(task + 216, 0)
    @store(task + 1120, @load(owner + 1120))
    // STREAM: @store(task + 424, 0) // STREAM: @store(task + 448, 0)
    // STOPPING: @store(task + 368, 0)
    if @task_begin(task, @code(@socket_says_goodbye), n) != 2 { @task_give(task) }
    true
}

fn @socket_says_goodbye(n: int) {
    let r = @load(n + 248)
    let k = @load(r + 160)
    // Whoever was in the middle of it when a mistake came is over.
    @store(k + 24, 0)
    @store(k + 40, 0)
    if @load(k + 184) == 0 {
        if @load(k + 168) == 0 { @socket_say_close(r, k, 1001, k, 0) }
        @store(k + 176, @shared_clock(@get(13)) + 2000)
        @socket_waits_for_close(r, k)
    }
    @net_end(n)
}

// Its request or its script is over, or it is closed. Without a goodbye so far, the server hears that this side goes away.
fn @socket_over_with(n: int) {
    let r = @load(n + 248)
    let k = @load(r + 160)
    if @load(r + 24) == 0 && @load(k + 184) == 0 && @load(k + 168) == 0 { @socket_say_close(r, k, 1001, k, 0) }
    // From here on TLS writes by itself again, for its own goodbye. Behind something that is still to be sent that would be no record any more.
    @store(n + 1024 + 248, 1)
    if @load(r + 80) != @load(r + 64) { @store(n + 1024 + 136, 0) }
    // Also when another process has a copy of it, as a server that was started meanwhile.
    if @load(n + 1024) != 0 {
        let mark = @get(0)
        if @load(n + 1024 + 136) != 0 { @tls_close(n + 1024) }
        @set(0, mark)
        @store(n + 1024 + 136, 0)
        @call(48, @load(n + 1024) - 1, 1, 0)
    }
    if @load(k + 120) != 0 { @call(11, @load(k + 120), @load(k + 8) + 16, 0) }
    if @load(r + 48) != 0 { @call(11, @load(r + 48), @load(r + 56), 0) }
    @store(n + 248, 0)
    @call(11, r, 73728, 0)
}

// Nothing can be sent any more. What the server has said before it left is still there, and http.receive gives that first, and then the end.
fn @socket_breaks(r: int) {
    if @load(r + 24) == 1 || @load(r + 136) == 1 { return }
    @store(r + 136, 1)
    @socket_drops_queue(r)
    @call(48, @load(@load(r + 16) + 1024) - 1, 2, 0)
    @socket_lets_in(r)
    @socket_wake(r)
}

// Nothing can come either.
fn @socket_ends(r: int) {
    @socket_breaks(r)
    @store(r + 24, 1)
}

fn @socket_drops_queue(r: int) {
    if @load(r + 48) != 0 { @call(11, @load(r + 48), @load(r + 56), 0) }
    @store(r + 48, 0)
    @store(r + 56, 0)
    @store(r + 64, 0)
    @store(r + 80, 0)
}

// Waiting

// Those that wait for room, or for the end.
fn @socket_lets_in(r: int) {
    let mut next = @load(r + 32)
    @store(r + 32, 0)
    while next != 0 {
        let task = next
        next = @load(task + 456)
        @task_ready(task)
    }
}

// The loop has heard of it.
fn @socket_heard(r: int) {
    if @load(r + 24) == 0 { @socket_flushes(r) }
    @socket_wake(r)
}

// One who sends, for up to 30 seconds in which the server takes nothing.
fn @socket_waits_out(r: int) {
    let left = (@load(r + 96) + 30000 - @shared_clock(@get(13))).max(0)
    if @get(46) == @get(45) { @socket_polls(r, -1, left, true) } else { @socket_wait_for_room(r, (left + 999) / 1000) }
    if @load(r + 24) == 0 && @socket_is_full(r) && @shared_clock(@get(13)) >= @load(r + 96) + 30000 { @socket_breaks(r) }
}

// A script that has no loop, for so many milliseconds: the server, a number in shared and a signal to stop.
fn @socket_polls(r: int, bell: int, left: int, isSending: bool) {
    @flush()
    let mark = @get(0)
    let asked = @scratch(24)
    // Only what this looks at when it goes on, or poll would come back for it again and again: 1 is to read, and 4 room to write. See @socket_listens.
    let isBlocked = isSending || (@socket_is_full(r) && @load(@load(r + 160) + 560) == 1)
    @store(asked, @load(@load(r + 16) + 1024) - 1 + if isBlocked { 17179869184 } else if @socket_is_full(r) { 21474836480 } else { 4294967296 })
    // -1 is none.
    @store(asked + 8, if bell < 0 { 4294967295 } else { @load_shared(@get(13) + 184) - 1 + 4294967296 })
    @store(asked + 16, 4294967295)
    // STOPPING: if !isSending && @load(@get(46) + 368) != 2 { @store(asked + 16, @get(24) + 4294967296) }
    // poll. It may come back for a signal, and then whoever asked looks again.
    @call(7, asked, 3, left)
    @set(0, mark)
    if bell >= 0 { while @syscall(45, @load_shared(@get(13) + 184) - 1, @get(13) + 392, 8, 64, 0, 0) >= 0 { } }
    if @load(r + 24) == 0 { @socket_flushes(r) }
}

// Sending

// A frame with a mask of its own, whole. Every byte of the client goes through this.
fn @socket_give_masked(r: int, first: int, from: int, size: int) {
    if @load(r + 24) == 1 || @load(r + 136) == 1 { return }
    let all = size + 14
    let room = if all <= 65536 { r + 2048 } else { @map_memory(all) }
    @store_byte(room, first)
    let mut to = room + 2
    if size < 126 { @store_byte(room + 1, 128 + size) } else if size < 65536 {
        @store_byte(room + 1, 254)
        @put_two(to, size)
        to += 2
    } else {
        @store_byte(room + 1, 255)
        for i in 0..8 { @store_byte(to + i, @shift_right(size, 56 - i * 8) % 256) }
        to += 8
    }
    @chance(to, 4)
    @copy(r + 240, to, 4)
    @copy(r + 244, to, 4)
    to += 4
    let mask = @load(r + 240)
    let mut i = 0
    while i + 8 <= size {
        @store(to + i, @xor(@load(from + i), mask))
        i += 8
    }
    while i < size {
        @store_byte(to + i, @xor(@load_byte(from + i), @load_byte(r + 240 + i % 8)))
        i += 1
    }
    let n = @load(r + 16)
    let length = to + size - room
    @store(r + 72, @load(r + 72) + length)
    if @load(n + 24) == 1 {
        @store(r + 120, room)
        @store(r + 128, length)
        @socket_inside(n, @code(@socket_locks))
    } else { @socket_out(r, room, length) }
    if all > 65536 { @call(11, room, all, 0) }
}

// As @net_inside, which would take the mark that somebody else reads from it.
fn @socket_inside(n: int, function: int) {
    let mark = @get(0)
    let end = @get(48)
    let start = @get(49)
    @set(49, n + 2105344)
    @set(48, n + 33488896)
    @set(0, @load(n + 64))
    let isRight = @guarded(function, n) == 1
    @set(0, mark)
    @set(48, end)
    @set(49, start)
    if !isRight { @leave() }
}

fn @socket_locks(n: int): int {
    let r = @load(n + 248)
    @socket_pays(n)
    @tls_send(n + 1024, @load(r + 120), @load(r + 128))
    1
}

// The server has asked for new keys. While something still waits to be sent, one answer does for all that it asks.
fn @socket_owes(c: int): bool {
    let r = @load(c - 776)
    if !@socket_is_full(r) { return false }
    @store(r + 144, 1)
    true
}

// That answer, before anything else is locked with the old ones.
fn @socket_pays(n: int): int {
    let r = @load(n + 248)
    if @load(r + 144) == 1 {
        @store(r + 144, 0)
        @tls_answer(n + 1024)
    }
    1
}

// To Linux, or behind what waits already. False when the server is gone. TLS comes here with each record.
fn @socket_out(r: int, from: int, size: int): bool {
    if @load(r + 24) == 1 || @load(r + 136) == 1 { return false }
    let socket = @load(@load(r + 16) + 1024) - 1
    let mut at = 0
    while at < size && !@socket_is_full(r) {
        // Without a signal when the server is gone.
        let count = @syscall(44, socket, from + at, size - at, 16384, 0, 0)
        if count > 0 { at += count } else if count == -11 { break } else if count != -4 {
            @socket_breaks(r)
            return false
        }
    }
    if at == size { return true }
    let more = size - at
    let start = @load(r + 64)
    let there = @load(r + 80) - start
    if there == 0 { @store(r + 96, @shared_clock(@get(13))) }
    if @load(r + 80) + more > @load(r + 56) {
        // Twice as large, so that what waits is not copied for each record.
        let large = ((there + more) * 2).max(65536)
        let new = @map_memory(large)
        @copy(new, @load(r + 48) + start, there)
        if @load(r + 48) != 0 { @call(11, @load(r + 48), @load(r + 56), 0) }
        @store(r + 48, new)
        @store(r + 56, large)
        @store(r + 64, 0)
        @store(r + 80, there)
    }
    @copy(@load(r + 48) + @load(r + 80), from + at, more)
    @store(r + 80, @load(r + 80) + more)
    true
}

// There may be room again.
fn @socket_flushes(r: int) {
    if !@socket_is_full(r) { return }
    let socket = @load(@load(r + 16) + 1024) - 1
    let now = @shared_clock(@get(13))
    while @socket_is_full(r) {
        let count = @syscall(44, socket, @load(r + 48) + @load(r + 64), @load(r + 80) - @load(r + 64), 16384, 0, 0)
        if count == -4 { continue }
        if count == -11 { return }
        if count < 0 {
            @socket_breaks(r)
            return
        }
        @store(r + 64, @load(r + 64) + count)
        @store(r + 96, now)
    }
    @socket_drops_queue(r)
    if @load(r + 144) == 1 { @socket_inside(@load(r + 16), @code(@socket_pays)) }
    // As in @socket_ready: the time to answer counts from here.
    let k = @load(r + 160)
    @store(k + 152, now)
    if @load(k + 160) != 0 { @store(k + 160, now) }
    @socket_lets_in(r)
}

// Receiving

// See @socket_read. The room of the connection is large enough for what came with the answer, and later for a small rest and 64 KB behind it.
fn @socket_read_open(r: int, k: int): int {
    let n = @load(r + 16)
    let room = n + 8192
    let rest = @load(k + 64) - @load(k + 56)
    @http_move_down(room, room + @load(k + 56), rest)
    @store(k + 56, 0)
    @store(k + 64, rest)
    let mut count = -4
    if @load(n + 24) == 1 {
        @store(r + 120, room + rest)
        @socket_inside(n, @code(@socket_unlocks))
        count = @load(r + 128)
    } else {
        while count == -4 { count = @call(0, @load(n + 1024) - 1, room + rest, 65536) }
    }
    if count == -11 { return 0 }
    if count < 1 {
        @socket_ends(r)
        return -1
    }
    @store(k + 64, rest + count)
    @store(k + 152, @shared_clock(@get(13)))
    count
}

// Gives at 128 how much there is, -11 when nothing whole has come and 0 at the end.
fn @socket_unlocks(n: int): int {
    let c = n + 1024
    let r = @load(n + 248)
    let count = @tls_receive(c, @load(r + 120))
    let isLater = count < 0 && @load(c + 32) == 10
    if isLater {
        @store(c + 24, 0)
        @store(c + 32, 0)
    }
    @store(r + 128, if isLater { -11 } else { count })
    1
}

// In place of @link_wait: whoever reads comes back, and nothing that has come is lost.
fn @socket_comes_back(c: int): bool {
    @link_wrong(c, 10, @word(""))
    false
}
