// A connection of TCP that a program speaks on itself: net.connect, net.readLine, net.read, net.write, net.secure and net.close.
//
// How a host is found, how a connection begins and waits, and all of TLS is that of http.send: see client.pep and tls.pep. Only what is kept between
// two calls is here. As an answer of http.open, a connection has a memory of its own that takes the place of the scratch memory while something
// is done for it, @net_inside, and what TLS leaves there stays until it is closed.
//
// What follows NET in a comment of a library file is a line of its own in a program with this file: see Library.php.
//
// Such a memory: 0 the next one of the same owner, 8 its number, 16 whether somebody waits for it, 24 whether it goes over TLS, 32 whether the server has
// said all, 40 how many seconds a call may take, 48 and 56 from where to where in the room there is something that nobody has got, 64 where its scratch
// memory goes on, 72 the async.attempt that opened it, or 0. For the call that runs: 80 the most that it takes, 88 and 96 where in the room its
// line starts and how long that is, 104 what came of it: 1 a line, 2 the end, 3 more than that, 112 the port or whether the certificate is looked at, 120 the host and 128 the `trust` or
// what is written. From 1024 on is the connection as in client.pep, at 2048 what went wrong for good, at 8192 the room of 2 MB that is read into, and from 2105344 on its
// scratch memory.
//
// It belongs to the request that opened it, or to the script, also when a piece of its work did. That one has the first of them at 960, and the script at
// 968 how many there ever were in this process. When the request is over, @http_give closes what is left, and an async.attempt that has made a
// mistake closes those that were opened in it.
//
// Two pieces of work cannot wait for the same one, not even one to read and one to write: the loop wakes one task for a file.

// What kind of thing went wrong, as with http.Reason: what was asked for, finding the host, the connection, the time, the certificate, something that the server
// must not say there, or a line that is too long.
enum net.Reason { Call, Host, Connection, Time, Certificate, Answer, Size }

error net.Failed { reason: net.Reason, problem: string }

// `id` means something only here, and the checker lets nobody else make one.
struct net.Connection { id: int }

// Opens a connection. Each later call for it may take these `seconds` too, unless it says another number.
fn net.connect(host: string, port: int, seconds: int = 30): net.Connection fails net.Failed {
    @net_time(seconds, "net.connect")
    let name = @net_host(host)
    if name == "" { fail net.Failed { reason: net.Reason.Call, problem: "`{@net_shown(host)}` cannot be the name of a host." } }
    if port < 1 || port > 65535 { fail net.Failed { reason: net.Reason.Call, problem: "A port is one of 1 to 65535, and this one is {port}." } }
    let place = @copy_plain(@word(name))
    let n = @map_memory(33554432)
    @store(n + 40, seconds)
    @store(n + 64, n + 2105344)
    @store(n + 112, port)
    @store(n + 120, place)
    @net_begin(n, seconds)
    @net_inside(n, @code(@net_talk))
    let c = n + 1024
    if @load(c + 24) != 0 {
        let kind = @load(c + 32)
        let problem: string = if kind == 4 { "{name} was not there within {@net_seconds(seconds)}." } else { @value(@copy_plain(@load(c + 24))) }
        // ATTEMPT: let isLimit = kind == 4 && @limit_was(@load(c + 8))
        @net_end(n)
        // ATTEMPT: if isLimit { @limit_tell() }
        fail net.Failed { reason: @net_reason(kind), problem }
    }
    let root = @net_root()
    @store(PROGRAM + 968, @load(PROGRAM + 968) + 1)
    @store(n + 8, @load(PROGRAM + 968))
    @store(n, @load(root + 960))
    @store(root + 960, n)
    // ATTEMPT: @async_holds(n + 72)
    net.Connection { id: @load(n + 8) }
}

// TLS from here on, with a certificate that is for this host. A connection for which this fails is closed, so nothing can go on without it.
fn net.secure(connection: net.Connection, host: string, verify: bool = true, trust: string = "") fails net.Failed {
    let n = @net_of(connection.id)
    @net_good(n)?
    if @load(n + 24) == 1 { @net_stop("This connection goes over TLS already, and `net.secure` can only be called once for it.") }
    let name = @net_host(host)
    let place = @copy_plain(@word(name))
    @store(n + 112, if verify { 1 } else { 0 })
    @store(n + 120, place)
    @store(n + 128, @word(trust))
    @net_begin(n, @load(n + 40))
    if name == "" { @link_wrong(n + 1024, 1, @copy_plain(@word("`{@net_shown(host)}` cannot be the name of a host."))) } else { @net_inside(n, @code(@net_shake)) }
    @net_look(n, "TLS was not ready within {@net_seconds(@load(n + 40))}.", false)?
}

// The next line, without its \r\n or \n, or `none` when the server has said all. One of more than `limit` bytes is a failure, and stays there for net.read.
fn net.readLine(connection: net.Connection, limit: int = 65536, seconds: int? = none): string? fails net.Failed {
    if limit < 1 || limit > 1048576 { @net_stop("The `limit` of `net.readLine` can be 1 to 1048576 bytes, which is 1 MB. This one is {limit}.") }
    let n = @net_of(connection.id)
    let time = seconds ?? @load(n + 40)
    @net_time(time, "net.readLine")
    @net_good(n)?
    @store(n + 80, limit)
    @store(n + 104, 0)
    @net_begin(n, time)
    @net_inside(n, @code(@net_line))
    @net_look(n, "No whole line came from the server within {@net_seconds(time)}.", true)?
    let got = @load(n + 104)
    if got == 3 { fail net.Failed { reason: net.Reason.Size, problem: "The server sent a line of more than {limit} bytes." } }
    if got == 2 {
        if @load(n + 48) == @load(n + 56) { return none }
        fail net.Failed { reason: net.Reason.Connection, problem: "The server closed the connection in the middle of a line." }
    }
    @value(@copied_text(n + 8192 + @load(n + 88), @load(n + 96)))
}

// What comes next, as soon as there is something, and at most so many bytes of it. `none` when the server has said all.
fn net.read(connection: net.Connection, most: int = 65536, seconds: int? = none): string? fails net.Failed {
    if most < 1 || most > 1048576 { @net_stop("`net.read` can take 1 to 1048576 bytes at once, which is 1 MB. This was {most}.") }
    let n = @net_of(connection.id)
    let time = seconds ?? @load(n + 40)
    @net_time(time, "net.read")
    @net_good(n)?
    if @load(n + 48) == @load(n + 56) {
        @store(n + 80, most)
        @net_begin(n, time)
        @net_inside(n, @code(@net_piece))
        @net_look(n, "Nothing came from the server within {@net_seconds(time)}.", true)?
    }
    let from = @load(n + 48)
    let size = most.min(@load(n + 56) - from)
    if size == 0 { return none }
    @store(n + 48, from + size)
    @value(@copied_text(n + 8192 + from, size))
}

// Sends all of it, as it is. That it is sent does not say that the server has read it.
fn net.write(connection: net.Connection, text: string) fails net.Failed {
    let n = @net_of(connection.id)
    @net_good(n)?
    @store(n + 128, @word(text))
    @net_begin(n, @load(n + 40))
    @net_inside(n, @code(@net_send))
    // It may have said why it closed the connection, and that can still be read.
    let c = n + 1024
    if @load(n + 24) == 0 && @load(c + 32) == 3 {
        let problem: string = @value(@copy_plain(@load(c + 24)))
        @store(c + 24, 0)
        @store(c + 32, 0)
        fail net.Failed { reason: net.Reason.Connection, problem }
    }
    @net_look(n, "The server did not take all of a text within {@net_seconds(@load(n + 40))}.", false)?
}

// Nothing happens when it is closed already.
fn net.close(connection: net.Connection) {
    let n = @net_find(connection.id)
    if n == 0 { return }
    // Its memory is what the other one works in.
    if @load(n + 16) == 1 { @net_stop("Another piece of work waits for this connection. Wait for that before `net.close`.") }
    @net_drop(n)
}

// What is asked for

fn @net_stop(problem: string) { @stop(@place(@word("")), @word(problem)) }

fn @net_time(seconds: int, who: string) {
    if seconds < 1 || seconds > 86400 { @net_stop("The `seconds` of `{who}` can be 1 to 86400, which is a day. This was {seconds}.") }
}

fn @net_seconds(seconds: int): string { if seconds == 1 { "1 second" } else { "{seconds} seconds" } }

fn @net_shown(host: string): string { @value(@client_shown(@word(host))) }

// A host as client.pep wants it, or "". An address with colons may stand in brackets, as in a URL.
fn @net_host(host: string): string {
    let mut name = host.lower()
    if name.startsWith("[") && name.endsWith("]") {
        name = name.slice(1, -1)
        if !name.contains(":") { return "" }
    }
    if name.endsWith(".") { name = name.slice(0, -1) }
    if @client_is_host(name) { name } else { "" }
}

fn @net_reason(kind: int): net.Reason {
    match kind {
        1 -> net.Reason.Call
        2 -> net.Reason.Host
        4 -> net.Reason.Time
        5 -> net.Reason.Certificate
        7 -> net.Reason.Size
        8 -> net.Reason.Answer
        // 6 is an end that TLS did not announce.
        _ -> net.Reason.Connection
    }
}

// Whose they are

fn @net_root(): int {
    let mut task = @get(46)
    // ASYNC: if @load(task + 344) != 0 { task = @load(task + 344) }
    task
}

// The one with this number, if it is open and belongs to who asks, or 0.
fn @net_find(id: int): int {
    let mut n = @load(@net_root() + 960)
    while n != 0 && @load(n + 8) != id { n = @load(n) }
    n
}

fn @net_of(id: int): int {
    let n = @net_find(id)
    if n == 0 { @net_stop("This connection is closed, or somebody else has opened it: one of the script is not for the requests of its server, and one of a request not for the next.") }
    if @load(n + 16) == 1 { @net_stop("Another piece of work waits for this connection. Only one can use it at a time.") }
    n
}

// Takes it out of the row, and gives everything back.
fn @net_drop(n: int) {
    let mut place = @net_root() + 960
    while @load(place) != 0 && @load(place) != n { place = @load(place) }
    if @load(place) == n { @store(place, @load(n)) }
    // ATTEMPT: @async_let_go(n + 72)
    @net_end(n)
}

fn @net_end(n: int) {
    let mark = @get(0)
    @client_close(n + 1024)
    @set(0, mark)
    @call(11, n, 33554432, 0)
}

// A request is over, with all that it has opened. The loop calls this.
fn @nets_over(task: int) {
    let mut n = @load(task + 960)
    @store(task + 960, 0)
    while n != 0 {
        let next = @load(n)
        @net_end(n)
        n = next
    }
}

// Those of an async.attempt that is over: closed after a mistake.
fn @nets_give_back(attempt: int, isRight: bool) {
    let mut n = @load(@net_root() + 960)
    while n != 0 {
        let next = @load(n)
        if @load(n + 72) == attempt {
            // ATTEMPT: if isRight { @async_hand_on(n + 72) }
            // One that a piece outside of it waits for is the memory that piece works in. It stays until the request is over.
            // ATTEMPT: if !isRight && @load(n + 16) == 1 { @async_let_go(n + 72) }
            if !isRight && @load(n + 16) == 0 { @net_drop(n) }
        }
        n = next
    }
}

// The script gets a loop. From now on that says when something has come.
fn @nets_watch() {
    let mut n = @load(PROGRAM + 960)
    while n != 0 {
        if @load(n + 1024) != 0 { @watch(@load(n + 1024) - 1) }
        n = @load(n)
    }
}

// Around each call

// Until when it has time.
fn @net_begin(n: int, seconds: int) {
    let mut until = @client_clock() + seconds * 1000
    // ATTEMPT: until = @limit_first(until)
    @store(n + 1024 + 8, until)
    @store(n + 1024 + 16, until)
}

// Runs this with the memory of the connection as scratch memory. A mistake in it, which nobody should ever see, goes on in who asks once all is as it was.
fn @net_inside(n: int, function: int) {
    let mark = @get(0)
    let end = @get(48)
    let start = @get(49)
    @store(n + 16, 1)
    @set(49, n + 2105344)
    @set(48, n + 33488896)
    @set(0, @load(n + 64))
    let isRight = @guarded(function, n) == 1
    // What TLS has made is what all later calls need. What those make is gone after each.
    if @load(n + 24) == 1 && @load(n + 64) == n + 2105344 { @store(n + 64, @get(0)) }
    @set(0, mark)
    @set(48, end)
    @set(49, start)
    @store(n + 16, 0)
    if !isRight { @leave() }
    // From here on it is in the row, or closed.
    // MOMENT: @store(@get(46) + 360, 0)
}

// Fails as it did before, when that was for good.
fn @net_good(n: int) fails net.Failed {
    let c = n + 1024
    if @load(c + 24) != 0 { fail net.Failed { reason: @net_reason(@load(c + 32)), problem: @value(@copy_plain(@load(c + 24))) } }
}

// Fails when something went wrong. `late` is what is said when it was the time. With `isKept` nothing is lost then, as what came is only used in whole
// lines, pieces and records, and whoever asks again reads on. All else is for good, and the connection is closed at once.
fn @net_look(n: int, late: string, isKept: bool) fails net.Failed {
    let c = n + 1024
    if @load(c + 24) == 0 { return }
    let kind = @load(c + 32)
    let problem: string = if kind == 4 { late } else { @value(@copy_plain(@load(c + 24))) }
    let mut kept = problem
    // ATTEMPT: let isLimit = kind == 4 && @limit_was(@load(c + 8))
    // ATTEMPT: if isLimit { kept = "The time of an `async.attempt` was over in the middle of what was sent here, so this connection is closed." }
    // With something in 232 it was in the middle of what TLS had to send.
    if isKept && kind == 4 && @load(c + 232) == 0 {
        @store(c + 24, 0)
        @store(c + 32, 0)
    } else {
        let size = kept.len.min(4096)
        @store(n + 2048, 0)
        @store(n + 2056, size)
        @copy(n + 2064, @word(kept) + 16, size)
        @store(c + 24, n + 2048)
        let mark = @get(0)
        @client_close(c)
        @set(0, mark)
    }
    // ATTEMPT: if isLimit { @limit_tell() }
    fail net.Failed { reason: @net_reason(kind), problem }
}

// Inside of its memory. Each gives 1.

fn @net_talk(n: int): int {
    @client_connect(n + 1024, @load(n + 120), @load(n + 112))
    1
}

fn @net_shake(n: int): int {
    let c = n + 1024
    // Whoever is between here and the server could have put it behind the answer to STARTTLS. Read later, it would count as something that the server has said over TLS.
    if @load(n + 48) != @load(n + 56) {
        @link_wrong(c, 8, @word("There is something from before TLS that was not read yet. Anybody on the way could have sent it, so this connection is not safe."))
        return 1
    }
    // This is not HTTP, and tls.pep must not say so.
    @store(c + 248, 1)
    if @tls_open(c, @load(n + 120), @load(n + 112) == 1, @load(n + 128)) { @store(n + 24, 1) }
    1
}

fn @net_send(n: int): int {
    let text = @load(n + 128)
    if @load(n + 24) == 1 { @tls_send(n + 1024, text + 16, @load(text + 8)) } else { @link_write(n + 1024, text + 16, @load(text + 8)) }
    1
}

fn @net_piece(n: int): int {
    @net_more(n, @load(n + 80))
    1
}

// Reads into the room behind what is there. How much, 0 at the end, or -1.
fn @net_more(n: int, most: int): int {
    if @load(n + 32) == 1 { return 0 }
    let room = n + 8192
    let rest = @load(n + 56) - @load(n + 48)
    // A line can have 1 MB, so there is always room for a piece of this size after it.
    if rest == 0 || 2097152 - @load(n + 56) < most.max(16640) {
        @http_move_down(room, room + @load(n + 48), rest)
        @store(n + 48, 0)
        @store(n + 56, rest)
    }
    let to = room + @load(n + 56)
    let count = if @load(n + 24) == 1 { @tls_receive(n + 1024, to) } else { @link_read(n + 1024, to, most) }
    if count > 0 { @store(n + 56, @load(n + 56) + count) }
    if count == 0 { @store(n + 32, 1) }
    count
}

fn @net_line(n: int): int {
    let limit = @load(n + 80)
    // How much of the line was looked at already.
    let mut seen = 0
    while true {
        let from = n + 8192 + @load(n + 48)
        let there = @load(n + 56) - @load(n + 48)
        let end = seen + @find_byte(from + seen, 10, there - seen)
        // The \r right before the end is no part of it, and may be there before the \n.
        let length = if end > 0 && @load_byte(from + end - 1) == 13 { end - 1 } else { end }
        if length > limit {
            @store(n + 104, 3)
            return 1
        }
        if end < there {
            @store(n + 88, @load(n + 48))
            @store(n + 96, length)
            @store(n + 48, @load(n + 48) + end + 1)
            @store(n + 104, 1)
            return 1
        }
        seen = there
        let count = @net_more(n, 65536)
        if count < 0 { return 1 }
        // One that never stops gets no more time than one that says nothing.
        if count > 0 && @link_is_late(n + 1024) { return 1 }
        if count == 0 {
            @store(n + 104, 2)
            return 1
        }
    }
}
