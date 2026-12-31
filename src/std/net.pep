// A connection of TCP that a program speaks on itself: net.connect, net.readLine, net.read, net.write, net.finish, net.secure, net.peer and net.close. Those that a program takes are in
// talks.pep, and all but the first and net.secure work on them too.
//
// How a host is found, how a connection begins and waits, and all of TLS is that of http.send: see client.pep and tls.pep. Only what is kept between
// two calls is here. As an answer of http.open, a connection has a memory of its own that takes the place of the scratch memory while something
// is done for it, @net_inside, and what TLS leaves there stays until it is closed.
//
// What follows NET in a comment of a library file is a line of its own in a program with this file: see Library.php.
//
// Such a memory: 0 the next one of the same owner, 8 its number, 16 whether somebody reads from it now, or does what nobody else may do at the same time, 24 whether it goes over TLS, 32 whether the server has
// said all, 40 how many seconds a call may take, 48 and 56 from where to where in the room there is something that nobody has got, 64 where its scratch
// memory goes on, 72 the async.attempt that opened it, or 0. For the call that runs: 80 the most that it takes, 88 and 96 where in the room its
// line starts and how long that is, 104 what came of it: 1 a line, 2 the end, 3 more than that, 112 the port or whether the certificate is looked at, 120 the host and 128 the `trust` or
// what is written. From 1024 on is the connection as in client.pep, at 2048 what went wrong for good, at 8192 the room of 2 MB that is read into, and from 2105344 on its
// scratch memory.
// 136 how many bytes this memory has, 144 whether somebody writes to it now, 152 for one of talks.pep, or 0, 160 to 187 who is at the other end, as Linux writes it (see @link_open), 224 whether it is broken for good, 192 whether
// it was told that the server stops, 200 see talks.pep, 208 how much came and went since somebody waited, 216 whether net.finish was called, 232 how many calls since something was read have come back at once with nothing, 240 how much was done since others had a turn: see @net_turn, 248 what makes it a WebSocket, see socketClient.pep, or 0. At 1536 is a second connection as in client.pep, of which only the first
// words are used: the same socket, with the time and what went wrong for the one who writes.
//
// It belongs to the request that opened it, or to the script, also when a piece of its work did. That one has the first of them at 960, and the script at
// 968 how many there ever were in this process. When the request is over, @http_give closes what is left, and an async.attempt that has made a
// mistake closes those that were opened in it.
//
// One piece of work can read from it while another one writes. The table of the files has the task that waits for something to read at 8, as for all files, and the one that waits for room at 24,
// and the loop wakes both. Over TLS each of the two may have to do what the other one does, so there only one can use it. Two that read, or two that write, would mix what they say.
//
// Without TLS a call works in the scratch memory of whoever calls, as nothing of it stays.

// What kind of thing went wrong, as with http.Reason: what was asked for, finding the host, the connection, the time, the certificate, something that the server
// must not say there, or a line that is too long.
enum net.Reason { Call, Host, Connection, Time, Certificate, Answer, Size }

error net.Failed { reason: net.Reason, problem: string }

// `id` means something only here, and the checker lets nobody else make one.
struct net.Connection { id: int }

// Who is at the other end. Behind a proxy that is the proxy.
struct net.Peer { address: string, port: int }

// Opens a connection. Each later call for it may take these `seconds` too, unless it says another number.
fn net.connect(host: string, port: int, seconds: int = 30): net.Connection fails net.Failed {
    @net_time(seconds, "net.connect")
    let name = @net_host(host)
    if name == "" { fail net.Failed { reason: net.Reason.Call, problem: "`{@net_shown(host)}` cannot be the name of a host." } }
    if port < 1 || port > 65535 { fail net.Failed { reason: net.Reason.Call, problem: "A port is one of 1 to 65535, and this one is {port}." } }
    let place = @copy_plain(@word(name))
    // Whether it is there can be known at once, and a loop that tries until it is must not keep the others waiting.
    @task_turn()
    // ATTEMPT: @limit_look()
    let n = @map_memory(33554432)
    @store(n + 40, seconds)
    @store(n + 136, 33554432)
    @store(n + 1024 + 248, 1)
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
    // What it took to find the host.
    @forget(n + 2105344, 31383552)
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
    let n = @net_of(connection.id, 0)
    if @load(n + 152) != 0 { @net_stop("`net.secure` is for a connection from `net.connect`. A server of Pep has no TLS: let a proxy in front of it speak that.") }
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
    let n = @net_of(connection.id, 1)
    let time = seconds ?? @load(n + 40)
    @net_time(time, "net.readLine")
    @net_good(n)?
    @store(n + 80, limit)
    @store(n + 104, 0)
    @net_begin(n, time)
    @net_run(n, 16, @code(@net_line))
    @net_look(n, "No whole line came from the server within {@net_seconds(time)}.", true)?
    let got = @load(n + 104)
    if got != 1 { @store(n + 232, @load(n + 232) + 1) }
    if got == 3 { fail net.Failed { reason: net.Reason.Size, problem: @net_said(n, "The server sent a line of more than {limit} bytes.") } }
    if got == 2 {
        if @load(n + 48) == @load(n + 56) { return none }
        fail net.Failed { reason: net.Reason.Connection, problem: @net_said(n, "The server closed the connection in the middle of a line.") }
    }
    @net_has_read(n, @load(n + 96))
    @value(@copied_text(n + 8192 + @load(n + 88), @load(n + 96)))
}

// What comes next, as soon as there is something, and at most so many bytes of it. `none` when the server has said all.
fn net.read(connection: net.Connection, most: int = 65536, seconds: int? = none): string? fails net.Failed {
    if most < 1 || most > 1048576 { @net_stop("`net.read` can take 1 to 1048576 bytes at once, which is 1 MB. This was {most}.") }
    let n = @net_of(connection.id, 1)
    let time = seconds ?? @load(n + 40)
    @net_time(time, "net.read")
    @net_good(n)?
    if @load(n + 48) == @load(n + 56) {
        @store(n + 80, most)
        @net_begin(n, time)
        @net_run(n, 16, @code(@net_piece))
        @net_look(n, "Nothing came from the server within {@net_seconds(time)}.", true)?
    }
    let from = @load(n + 48)
    let size = most.min(@load(n + 56) - from)
    if size == 0 {
        @store(n + 232, @load(n + 232) + 1)
        return none
    }
    @store(n + 48, from + size)
    @net_has_read(n, size)
    @value(@copied_text(n + 8192 + from, size))
}

// Sends all of it, as it is. That it is sent does not say that the server has read it.
fn net.write(connection: net.Connection, text: string) fails net.Failed {
    let n = @net_of(connection.id, 2)
    @net_good(n)?
    if @load(n + 216) == 1 { @net_stop("`net.finish` has said for this connection that nothing more comes, so `net.write` cannot send anything.") }
    @store(n + 128, @word(text))
    let c = n + 1024
    if @load(n + 24) == 1 { @net_begin(n, @load(n + 40)) } else {
        let w = n + 1536
        @store(w, @load(c))
        @store(w + 8, @net_until(@load(n + 40)))
        @store(w + 24, 0)
        @store(w + 32, 0)
    }
    @net_run(n, 144, @code(@net_send))
    @store(n + 208, @load(n + 208) + text.len)
    @store(n + 240, @load(n + 240) + text.len + 500)
    if @load(n + 24) == 0 && @load(n + 224) == 0 && @load(n + 1536 + 24) != 0 {
        // It may have said why it closed the connection, and that can still be read.
        if @load(n + 1536 + 32) == 3 {
            @store(n + 232, @load(n + 232) + 1)
            fail net.Failed { reason: net.Reason.Connection, problem: @net_said(n, @value(@load(n + 1536 + 24))) }
        }
        @store(c + 8, @load(n + 1536 + 8))
        @store(c + 24, @load(n + 1536 + 24))
        @store(c + 32, @load(n + 1536 + 32))
    }
    // Something else that whoever reads has met only now is told there.
    if @load(n + 24) == 1 || @load(n + 224) == 1 || @load(n + 1536 + 24) != 0 { @net_look(n, "The server did not take all of a text within {@net_seconds(@load(n + 40))}.", false)? }
}

// Says that nothing more comes from here. The other side sees the end once it has read all, and what it still sends can be read.
fn net.finish(connection: net.Connection) {
    let n = @net_find(connection.id)
    if n == 0 { return }
    if @load(n + 24) == 1 { @net_stop("`net.finish` cannot be used on a connection that goes over TLS. `net.close` ends it for both sides.") }
    if @load(n + 144) == 1 { @net_stop("Another piece of work still writes to this connection. Wait for that before `net.finish`.") }
    if @load(n + 216) == 1 { return }
    @store(n + 216, 1)
    // shutdown
    if @load(n + 1024) != 0 { @call(48, @load(n + 1024) - 1, 1, 0) }
}

// Who is at the other end, also when that has left. An address with four numbers is always written as that.
fn net.peer(connection: net.Connection): net.Peer {
    let n = @net_find(connection.id)
    if n == 0 { @net_closed() }
    @net_who(n + 160)
}

// Nothing happens when it is closed already.
fn net.close(connection: net.Connection) {
    let n = @net_find(connection.id)
    if n == 0 { return }
    // Its memory is what the other one works in.
    if @net_is_used(n) { @net_stop("Another piece of work waits for this connection. Wait for that before `net.close`.") }
    @net_drop(n)
}

// What is asked for

fn @net_stop(problem: string) { @stop(@place(@word("")), @word(problem)) }

fn @net_time(seconds: int, who: string) {
    if seconds < 1 || seconds > 86400 { @net_stop("The `seconds` of `{who}` can be 1 to 86400, which is a day. This was {seconds}.") }
}

fn @net_seconds(seconds: int): string { if seconds == 1 { "1 second" } else { "{seconds} seconds" } }

fn @net_shown(host: string): string { @value(@client_shown(@word(host))) }

// What went wrong, in the words for who is at the other end.
fn @net_said(n: int, text: string): string { if @load(n + 152) == 0 { text } else { text.replace("The server", "The client").replace("the server", "the client") } }

// `[::1]:7000` as Linux wants it, in 28 bytes that are 0. False when it is none.
fn @net_long_address(text: int, to: int): bool {
    let from = text + 16
    let length = @load(text + 8)
    let end = @find_byte(from, 93, length)
    if end + 2 >= length || @load_byte(from + end + 1) != 58 || length - end > 7 { return false }
    let port = @http_number(from + end + 2, length - end - 2)
    let ip = @client_ip(@copied_text(from + 1, end - 1))
    if port < 0 || port > 65535 || ip == 0 || @load(ip) != 10 { return false }
    @store_byte(to, 10)
    @store_byte(to + 2, port / 256)
    @store_byte(to + 3, port % 256)
    @copy(to + 8, ip + 8, 16)
    true
}

// Who that is, in 28 bytes as Linux writes them. ::ffff:1.2.3.4 is how a socket for both kinds shows one with four numbers.
fn @net_who(from: int): net.Peer {
    let port = @load_byte(from + 2) * 256 + @load_byte(from + 3)
    let isMapped = @load_byte(from) == 10 && @load(from + 8) == 0 && @load_byte(from + 16) + @load_byte(from + 17) == 0 && @load_byte(from + 18) == 255 && @load_byte(from + 19) == 255
    if @load_byte(from) != 10 || isMapped {
        let at = from + if isMapped { 20 } else { 4 }
        return net.Peer { address: "{@load_byte(at)}.{@load_byte(at + 1)}.{@load_byte(at + 2)}.{@load_byte(at + 3)}", port }
    }
    net.Peer { address: @net_shown_long(from + 8), port }
}

// An address of 16 bytes as RFC 5952 has it: small letters, no 0 in front, and `::` for the first of the longest rows of two or more parts that are 0.
fn @net_shown_long(from: int): string {
    let mut best = 8
    let mut most = 1
    for i in 0..8 {
        let mut end = i
        while end < 8 && @load_byte(from + end * 2) == 0 && @load_byte(from + end * 2 + 1) == 0 { end += 1 }
        if end - i > most {
            best = i
            most = end - i
        }
    }
    let mut text = ""
    let mut i = 0
    while i < 8 {
        if i == best {
            text += "::"
            i += most
            continue
        }
        if i > 0 && i != best + most { text += ":" }
        let part = @load_byte(from + i * 2) * 256 + @load_byte(from + i * 2 + 1)
        let digits = "0123456789abcdef"
        for shift in [12, 8, 4, 0] { if (part >> shift) > 0 || shift == 0 { text += digits.slice((part >> shift) % 16, (part >> shift) % 16 + 1) } }
        i += 1
    }
    text
}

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
        4 | 9 -> net.Reason.Time
        5 -> net.Reason.Certificate
        7 -> net.Reason.Size
        8 -> net.Reason.Answer
        // 6 is an end that TLS did not announce.
        _ -> net.Reason.Connection
    }
}

// Whether less than three quarters of the files that this process may have are open. The rest is for requests, the database and what the functions open. Linux always gives the lowest number
// that is free, so one more file tells.
fn @net_has_files(most: int): bool {
    // dup
    let next = @call(32, @get(40), 0, 0)
    if next < 0 { return false }
    @call(3, next, 0, 0)
    next < most
}

// How many of them connections and sockets for datagrams may take, out of /proc/self/limits, or of the usual 1024.
fn @net_files(): int {
    let mark = @get(0)
    let text = @scratch(4112)
    let length = @read_into(@word("/proc/self/limits"), text + 16, 4096)
    @store(text, 0)
    @store(text + 8, if length < 0 { 0 } else { length })
    let name = "Max open files"
    let mut at = @find(text, @word(name), 0) + name.len
    let mut files = 0
    while at < length && @load_byte(text + 16 + at) == 32 { at += 1 }
    while at < length && @load_byte(text + 16 + at) >= 48 && @load_byte(text + 16 + at) <= 57 {
        files = (files * 10 + @load_byte(text + 16 + at) - 48).min(65536)
        at += 1
    }
    @set(0, mark)
    (if files == 0 { 1024 } else { files }) * 3 / 4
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

// For one who reads (1), who writes (2), or who does what nobody else may do at the same time (0).
fn @net_of(id: int, how: int): int {
    let known = @net_find(id)
    if known != 0 && (@load(known + 232) != 0 || @load(known + 240) >= 262144) { @net_turn(known) }
    // Another piece of work may have closed it meanwhile.
    let n = @net_find(id)
    if n == 0 { @net_closed() }
    let isTaken = if how == 0 || @load(n + 24) == 1 { @net_is_used(n) } else { @load(n + if how == 1 { 16 } else { 144 }) == 1 }
    if isTaken { @net_stop("Another piece of work waits for this connection. One can read from it while another one writes, and only one at a time once it goes over TLS.") }
    n
}

// A loop that calls again and again for a connection that has nothing more to give never waits, and would keep the worker from all others, and from hearing that the server stops. So
// before each such call the others have their turn, and from the tenth on it takes a second. One that always has something to do lets them go first now and then.
fn @net_turn(n: int) {
    let task = @get(46)
    if task == @get(45) { return }
    @store(n + 240, 0)
    if @load(n + 232) < 10 { @task_turn() } else {
        // ATTEMPT: @limit_here()
        // As in time.sleep: it goes on when the server stops.
        @store(task + 376, 1)
        @task_wait(1)
        @store(task + 376, 0)
    }
    // ATTEMPT: @limit_look()
}

fn @net_has_read(n: int, size: int) {
    @store(n + 208, @load(n + 208) + size)
    @store(n + 232, 0)
    @store(n + 240, @load(n + 240) + size + 500)
}

fn @net_closed() { @net_stop("This connection is closed, or somebody else has opened it: one of the script is not for the requests of its server, and one of a request not for the next.") }

fn @net_is_used(n: int): bool { @load(n + 16) == 1 || @load(n + 144) == 1 }

// Takes it out of the row, and gives everything back.
fn @net_drop(n: int) {
    let mut place = @net_root() + 960
    while @load(place) != 0 && @load(place) != n { place = @load(place) }
    if @load(place) == n { @store(place, @load(n)) }
    // ATTEMPT: @async_let_go(n + 72)
    @net_end(n)
}

fn @net_end(n: int) {
    // CLIENTS: if @load(n + 248) != 0 { @socket_over_with(n) }
    // TALKS: if @load(n + 152) != 0 { @talk_close(n) }
    let mark = @get(0)
    @client_close(n + 1024)
    @set(0, mark)
    @call(11, n, @load(n + 136), 0)
}

// A request is over, with all that it has opened. The loop calls this.
fn @nets_over(task: int) {
    let mut n = @load(task + 960)
    @store(task + 960, 0)
    while n != 0 {
        let next = @load(n)
        let mut isLater = false
        // CLIENTS: if @load(n + 248) != 0 { isLater = @socket_lingers(n, task) }
        if !isLater { @net_end(n) }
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
            // ATTEMPT: if !isRight && @net_is_used(n) { @async_let_go(n + 72) }
            if !isRight && !@net_is_used(n) { @net_drop(n) }
        }
        n = next
    }
}

// The script gets a loop. From now on that says when something has come.
fn @nets_watch() {
    let mut n = @load(PROGRAM + 960)
    while n != 0 {
        if @load(n + 1024) != 0 { @watch(@load(n + 1024) - 1) }
        // CLIENTS: @socket_seen(n)
        n = @load(n)
    }
}

// Around each call

fn @net_until(seconds: int): int {
    let mut until = @client_clock() + seconds * 1000
    // ATTEMPT: until = @limit_first(until)
    until
}

// Until when it has time.
fn @net_begin(n: int, seconds: int) {
    let until = @net_until(seconds)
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

// The same for what can be done while another one uses it too. `place` is where that is written down.
fn @net_run(n: int, place: int, function: int) {
    if @load(n + 24) == 1 {
        @net_inside(n, function)
        return
    }
    let mark = @get(0)
    @store(n + place, 1)
    let isRight = @guarded(function, n) == 1
    @set(0, mark)
    @store(n + place, 0)
    if !isRight { @leave() }
}

// @link_wait of one who writes. False when the time is over.
fn @net_wait_for_room(c: int, left: int): bool {
    let task = @get(46)
    if task == @get(45) { @wait_for(@load(c) - 1, 1, (left + 999) / 1000) } else {
        let place = @get(41) + (@load(c) - 1) * 128 + 24
        @store(place, task)
        @task_wait((left + 999) / 1000)
        @store(place, 0)
    }
    !@link_is_late(c)
}

// Right before a wait for something to read. What a lot of bytes needed goes back to Linux, as this may take hours.
fn @net_gives_back(n: int) {
    if @load(n + 208) < 65536 { return }
    @store(n + 208, 0)
    if @load(n + 48) == @load(n + 56) { @forget(n + 8192, 2097152) }
    if @get(46) != @get(45) && @load(n + 24) == 0 { @forget(@get(0), @get(48) - @get(0)) }
}

// Fails as it did before, when that was for good.
fn @net_good(n: int) fails net.Failed {
    let c = n + 1024
    if @load(c + 24) != 0 {
        @store(n + 232, @load(n + 232) + 1)
        fail net.Failed { reason: @net_reason(@load(c + 32)), problem: @value(@copy_plain(@load(c + 24))) }
    }
}

// Fails when something went wrong. `late` is what is said when it was the time. With `isKept` nothing is lost then, as what came is only used in whole
// lines, pieces and records, and whoever asks again reads on. All else is for good, and the connection is closed at once.
fn @net_look(n: int, late: string, isKept: bool) fails net.Failed {
    let c = n + 1024
    if @load(c + 24) == 0 { return }
    if @load(n + 224) == 1 {
        // The other one who uses it has met that.
        @net_shut(n)
        @net_good(n)?
    }
    let kind = @load(c + 32)
    let mut isStopping = kind == 9
    // TALKS: if kind == 4 && @load(n + 152) != 0 && @get(23) != 0 && @load(n + 192) == 0 && @load(c + 8) == @load(n + 200) {
    // TALKS: @store(n + 192, 1)
    // TALKS: isStopping = true
    // TALKS: }
    let problem: string = if isStopping { "The server stops." } else { @net_said(n, if kind == 4 { late } else { @value(@copy_plain(@load(c + 24))) }) }
    let mut kept = problem
    // ATTEMPT: let isLimit = kind == 4 && @limit_was(@load(c + 8))
    // ATTEMPT: if isLimit { kept = "The time of an `async.attempt` was over in the middle of what was sent here, so this connection is closed." }
    // With something in 232 it was in the middle of what TLS had to send.
    if isKept && (kind == 4 || kind == 9) && @load(c + 232) == 0 {
        @store(c + 24, 0)
        @store(c + 32, 0)
    } else {
        let size = kept.len.min(4096)
        @store(n + 2048, 0)
        @store(n + 2056, size)
        @copy(n + 2064, @word(kept) + 16, size)
        @store(c + 24, n + 2048)
        @store(n + 224, 1)
        @net_shut(n)
    }
    // ATTEMPT: if isLimit { @limit_tell() }
    fail net.Failed { reason: @net_reason(kind), problem }
}

// Closes one that is broken for good. While another one still uses it, that only hears of its end, and then does this itself.
fn @net_shut(n: int) {
    let c = n + 1024
    if @net_is_used(n) {
        if @load(c) != 0 { @call(48, @load(c) - 1, 2, 0) }
        return
    } // TALKS: if @load(n + 152) != 0 { @talk_close(n) }
    let mark = @get(0)
    @client_close(c)
    @set(0, mark)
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
    if @tls_open(c, @load(n + 120), @load(n + 112) == 1, @load(n + 128)) { @store(n + 24, 1) }
    1
}

fn @net_send(n: int): int {
    let text = @load(n + 128)
    if @load(n + 24) == 1 { @tls_send(n + 1024, text + 16, @load(text + 8)) } else { @link_write(n + 1536, text + 16, @load(text + 8)) }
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
