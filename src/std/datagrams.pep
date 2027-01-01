// Datagrams of UDP: net.bind, net.receive, net.sendTo, net.local and net.closeSocket. A program gets this file when it names one of them or what is in relays.pep, which has the sockets whose
// datagrams go to a function.
//
// A socket has a page of memory, `u`, and Linux keeps its datagrams until somebody reads them. All that comes is read into one place for the whole process and copied from there at once, as nothing waits in between.
//
// Of the script's own task, 1136 is where the state of this process is, or 0: 0 a table with the `u` of each file by its number, 8 the place to read into, with 64 bytes for who has sent it behind its 65536, 16
// how many sockets there ever were, and for relays.pep 24 the first one that belongs to the worker, 32 the table of their names, 40 the second in which it was last looked for those whose time is over, and
// 48 whether they are closed for good, and 56 how long the datagram in that place is for the function that starts now, 64 and 72 what @relay_memory puts back, 80 how many files may be open when net.startDatagrams opens one more, or 0, 88 how many of its sockets there are, 96 and 104 the first and the last of those whose end has to be told, and 112 how many are told now. A task has at 1144 the first of the sockets that belong to it, and at 1136 the socket whose datagram it works on, or 0, at 1152 then who has sent that: see @datagram_about, and at 1160 whether that is one of its own that did not arrive (1), or the end of the socket (2).
//
// Of `u`: 0 the next one of the same owner, 8 its number, 16 the request or script it belongs to, or 0 for the worker, 24 its file, 32 the kind of its address, 2 or 10, 40 the async.attempt that opened it, or 0, 48 the
// task that waits in net.receive, or 0, 56 the first one that waits for room to send, 64 how many datagrams since others had a turn, 72 whether it was told that the server stops, 80 whether it is closed. For
// relays.pep: 88 its function, or 0, 96 how many of these may run, 104 how many do, 112 whether it waits until one of them is over, 120 the second in which its time is over, or 0, 128 the next one with
// the same place in the table of the names, 136 whether it is one of a listener, 144 whether it takes what is sent to any address of this machine, 152 the function for its end, or 0, 160 why that is: 1 its time, 2 the server
// stops, or else 0, 168 the function for what did not arrive, or 0, and 176 and 184 what Linux does with datagrams that are too large when nobody says anything, and one more: see @datagram_in_one. At 1088 is who has sent the last datagram that net.receive gave. From 1024 on is an address for Linux, and at 2048 its name.
//
// In the table of the files it is a 4, with `u` at 8. Linux says once for all that has come that there is something. A task that waits for room to send has the next one at 456, as in streams.pep:
// it never waits in both.
//
// What follows DATAGRAMS in a comment of a library file is a line of its own in a program with this file, and RELAYS in one with relays.pep: see Library.php.

// `id` means something only here, and the checker lets nobody else make one.
struct net.Socket { id: int }

// What has come, and from whom. `bytes` are any bytes, and can be none. `to` is the address of this machine that it was sent to.
struct net.Datagram { address: string, port: int, bytes: string, to: string = "" }

// Opens a socket for datagrams at an address of this machine, such as `0.0.0.0:0`, where Linux takes a free port. It belongs to the request or the script, as what net.connect opens.
fn net.bind(address: string): net.Socket fails net.Failed {
    let place = @scratch(32)
    if !@datagram_address(@word(address), place) { fail net.Failed { reason: net.Reason.Call, problem: "`{@net_shown(address)}` is no address to bind to. Write it like 127.0.0.1:3478 or [::1]:3478, or with the port 0 for a free one." } }
    let file = @datagram_open(place, false)
    if file < 0 { fail net.Failed { reason: net.Reason.Connection, problem: @datagram_refused(address, file) } }
    let root = @net_root()
    let u = @datagram_new(file, root)
    @store(u, @load(root + 1144))
    @store(root + 1144, u)
    // ATTEMPT: @async_holds(u + 40)
    net.Socket { id: @load(u + 8) }
}

// The next datagram, as soon as there is one, or `none` after so many seconds.
fn net.receive(socket: net.Socket, seconds: int = 30): net.Datagram? fails net.Failed {
    if seconds < 0 || seconds > 86400 { @net_stop("net.receive takes 0 to 86400 seconds, which is a day. This was {seconds}.") }
    let u = @datagram_of(socket.id)
    if u == 0 {
        @datagram_pause(1)
        fail net.Failed { reason: net.Reason.Connection, problem: "This socket is closed." }
    }
    if @load(u + 88) != 0 { @net_stop("The datagrams of this socket go to its function, so `net.receive` gets none. `net.bind` opens one for `net.receive`.") }
    if @load(u + 48) != 0 { @net_stop("Another piece of work waits in `net.receive` for this socket already. Only one can.") }
    @store(u + 64, @load(u + 64) + 1)
    if seconds == 0 || @load(u + 64) > 256 {
        @store(u + 64, 0)
        // One that always has something, or asks again and again, lets the others go first.
        @datagram_pause(0)
        if @datagram_of(socket.id) != u { fail net.Failed { reason: net.Reason.Connection, problem: "This socket is closed." } }
        if @load(u + 48) != 0 { @net_stop("Another piece of work waits in `net.receive` for this socket already. Only one can.") }
    }
    let end = @client_clock() + seconds * 1000
    let room = @load(@datagrams() + 8)
    while true {
        let size = @datagram_read(u, room)
        if size >= 0 {
            @datagram_about(u, room, u + 1088)
            return @datagram_made(u, room, size)
        }
        if size != -11 { fail net.Failed { reason: net.Reason.Connection, problem: "Linux gives nothing from this socket, with error {-size}." } }
        // STOPPING: if @get(23) != 0 && @load(u + 72) == 0 {
        // STOPPING: @store(u + 72, 1)
        // STOPPING: return none
        // STOPPING: }
        if @client_clock() >= end { return none }
        @datagram_wait(u, end, 0)
        // ATTEMPT: @limit_look()
        if @datagram_of(socket.id) != u { fail net.Failed { reason: net.Reason.Connection, problem: "This socket is closed." } }
    }
}

// Sends one datagram. That it is sent does not say that it arrives, and nobody is told when it does not. On a machine with several addresses `from` says which one it leaves from, for a socket at 0.0.0.0 or
// [::]. Without it an answer to the datagram that the function works on, or to the last one that net.receive gave, leaves from where that came to, and Linux chooses for all others. With `whole` nobody on the way may cut it in parts, and one that is too large for the way is a failure.
fn net.sendTo(socket: net.Socket, address: string, port: int, bytes: string, from: string = "", whole: bool = false) fails net.Failed {
    let mut u = @datagram_of(socket.id)
    let mut end = 0
    let kept = @scratch(32)
    let mut size = 0
    let mut letter = 0
    let mut tries = 0
    while u != 0 {
        if size == 0 {
            size = @datagram_to(@word(address), port, @load(u + 32), kept)
            if size < 0 { fail net.Failed { reason: net.Reason.Call, problem: @datagram_no_address(address, port, size) } }
            letter = @datagram_letter(u, kept, @word(from), @word(bytes))
            if letter < 0 { fail net.Failed { reason: net.Reason.Call, problem: "`{@net_shown(from)}` is no address to send from through this socket." } }
            @store(u + 64, @load(u + 64) + 1)
            if @load(u + 64) > 256 {
                @store(u + 64, 0)
                @datagram_pause(0)
                u = @datagram_of(socket.id)
                continue
            }
        }
        if whole { @datagram_in_one(u, true) }
        // sendto or sendmsg, without waiting and without a signal.
        let sent = if letter == 0 { @syscall(44, @load(u + 24), @word(bytes) + 16, bytes.len, 16448, kept, size) } else { @syscall(46, @load(u + 24), letter, 16448, 0, 0, 0) }
        if whole { @datagram_in_one(u, false) }
        if sent >= 0 { return }
        if sent == -4 { continue }
        if @load(u + 168) != 0 && sent != -11 && sent != -105 && tries < 3 {
            // Of a socket that hears what did not arrive, Linux says that here too, once, whatever is sent now.
            tries += 1
            continue
        }
        if sent == -90 && whole && bytes.len <= 65507 { fail net.Failed { reason: net.Reason.Size, problem: "This datagram of {bytes.len} bytes is too large for the way to {address} in one piece." } }
        if sent == -90 { fail net.Failed { reason: net.Reason.Size, problem: "A datagram can have 65507 bytes, and this one has {bytes.len}." } }
        if letter != 0 && (sent == -22 || sent == -99 || sent == -101) { fail net.Failed { reason: net.Reason.Connection, problem: if from == "" { "There is no way back to {address} from the address that it has sent to." } else { "There is no way to {address} from {from}, which has to be an address of this machine." } } }
        // Linux has no room in the socket, or none at all just now.
        if sent != -11 && sent != -105 { fail net.Failed { reason: net.Reason.Connection, problem: @datagram_no_way(address, sent) } }
        if end == 0 { end = @client_clock() + 30000 }
        if @client_clock() >= end { fail net.Failed { reason: net.Reason.Time, problem: "Linux had no room for this datagram for 30 seconds." } }
        if sent == -105 { @datagram_pause(1) } else { @datagram_wait(u, end, 1) }
        // ATTEMPT: @limit_look()
        u = @datagram_of(socket.id)
    }
    @datagram_pause(0)
    fail net.Failed { reason: net.Reason.Connection, problem: "This socket is closed." }
}

// Its own address and port, such as the port that Linux has taken for a 0.
fn net.local(socket: net.Socket): net.Peer {
    let u = @datagram_of(socket.id)
    if u == 0 { @net_stop("This socket is closed, so it has no address.") }
    let place = @scratch(40)
    @fill(place, 0, 40)
    @store(place + 32, 28)
    // getsockname
    @call(51, @load(u + 24), place, place + 32)
    @net_who(place)
}

// The 4 or 16 bytes of an address, as protocols have them, or `none` when it is no address.
fn net.addressBytes(address: string): string? {
    let ip = @client_ip(@word(address))
    if ip == 0 { none } else { @value(@copied_text(ip + 8, if @load(ip) == 2 { 4 } else { 16 })) }
}

// The address with these 4 or 16 bytes as a text, or `none` when there are not as many.
fn net.addressText(bytes: string): string? {
    if bytes.len != 4 && bytes.len != 16 { return none }
    let place = @scratch(32)
    @fill(place, 0, 32)
    @store_byte(place, if bytes.len == 4 { 2 } else { 10 })
    @copy(place + if bytes.len == 4 { 4 } else { 8 }, @word(bytes) + 16, bytes.len)
    @net_who(place).address
}

// Nothing happens when it is closed already. Whoever waits for it goes on, and hears that it is closed.
fn net.closeSocket(socket: net.Socket) {
    let u = @datagram_of(socket.id)
    if u == 0 { return }
    // RELAYS: if @load(u + 136) == 1 { @net_stop("This socket is that of a listener, which all datagrams come to. It is closed when the server stops.") }
    @datagram_close(u)
}

// Addresses

fn @datagram_address(text: int, to: int): bool {
    @fill(to, 0, 32)
    if @load(text + 8) > 0 && @load_byte(text + 16) == 91 { return @net_long_address(text, to) }
    let place = @http_address(text)
    if place < 0 { return false }
    @store_byte(to, 2)
    @store_byte(to + 2, place / 256 % 256)
    @store_byte(to + 3, place % 256)
    for i in 0..4 { @store_byte(to + 4 + i, @shift_right(place, 40 - i * 8) % 256) }
    true
}

// Where to send it, for a socket of this kind, and how long that is. -1 when it is no address, -2 when the socket cannot reach that kind and -3 when the port is wrong. For each datagram, so it makes nothing.
fn @datagram_to(text: int, port: int, family: int, to: int): int {
    if port < 1 || port > 65535 { return -3 }
    let from = text + 16
    let length = @load(text + 8)
    @store(to, family)
    @store_byte(to + 2, port / 256)
    @store_byte(to + 3, port % 256)
    @store(to + 8, 0)
    let four = to + if family == 2 { 4 } else { 20 }
    if length < 16 && @ip_four(four, from, from + length) {
        if family == 2 { return 16 }
        // ::ffff:1.2.3.4
        @store_byte(to + 16, 0)
        @store_byte(to + 17, 0)
        @store_byte(to + 18, 255)
        @store_byte(to + 19, 255)
        @store_byte(to + 24, 0)
        @store_byte(to + 25, 0)
        @store_byte(to + 26, 0)
        @store_byte(to + 27, 0)
        return 28
    }
    let mark = @get(0)
    let ip = if @find_byte(from, 58, length) == length { 0 } else { @client_ip(text) }
    if ip != 0 && family == 10 {
        @copy(to + 8, ip + 8, 16)
        for i in 24..28 { @store_byte(to + i, 0) }
    }
    @set(0, mark)
    if ip == 0 { -1 } else if family == 2 { -2 } else { 28 }
}

fn @datagram_no_address(address: string, port: int, why: int): string {
    if why == -3 { return "A port is one of 1 to 65535, and this one is {port}." }
    if why == -2 { return "This socket has an address with four numbers, and `{address}` can only be reached from one like [::]:0." }
    "`{@net_shown(address)}` is no address to send to. Write it like 203.0.113.9 or 2001:db8::1, and never the name of a host."
}

fn @datagram_no_way(address: string, error: int): string {
    if error == -101 || error == -113 || error == -99 { return "There is no way to {address} from this socket." }
    if error == -1 || error == -13 { return "This machine does not let datagrams go to {address}." }
    "Linux does not send to {address}, with error {-error}."
}

fn @datagram_refused(address: string, error: int): string {
    if error == -98 { return "Something else uses {address}." }
    if error == -13 { return "Ports below 1024 need more rights." }
    if error == -99 { return "This machine has no such address as {address}." }
    if error == -24 || error == -23 { return "Linux gives no more files for sockets." }
    "Linux refused {address}, with error {-error}."
}

// Opening and closing

// The socket, or what Linux says, below 0. Several with `isShared` can have the same address, and Linux deals out what comes by who has sent it.
fn @datagram_open(address: int, isShared: bool): int {
    // socket: datagrams, not blocking, closed in programs that this one starts.
    let file = @call(41, @load_byte(address), 526338, 0)
    if file < 0 { return file }
    let memory = @scratch(8)
    @store(memory, 0)
    // IPV6_V6ONLY is off: [::] is every address of this machine, also those with four numbers.
    if @load_byte(address) == 10 { @syscall(54, file, 41, 26, memory, 4, 0) }
    @store(memory, 1)
    // SO_REUSEPORT
    if isShared { @syscall(54, file, 1, 15, memory, 4, 0) }
    let bound = if file > 65535 { -24 } else { @call(49, file, address, if @load_byte(address) == 2 { 16 } else { 28 }) }
    if bound < 0 {
        @call(3, file, 0, 0)
        return bound
    }
    // IP_PKTINFO or IPV6_RECVPKTINFO: Linux says of each datagram where it was sent to.
    if @datagram_is_wide(address) { if @load_byte(address) == 2 { @syscall(54, file, 0, 8, memory, 4, 0) } else { @syscall(54, file, 41, 49, memory, 4, 0) } }
    file
}

// Whether this is 0.0.0.0 or [::].
fn @datagram_is_wide(address: int): bool { if @load_byte(address) == 2 { @load_byte(address + 4) + @load_byte(address + 5) + @load_byte(address + 6) + @load_byte(address + 7) == 0 } else { @load(address + 8) == 0 && @load(address + 16) == 0 } }

// The state of this process.
fn @datagrams(): int {
    if @load(PROGRAM + 1136) == 0 {
        let state = @map_memory(4096)
        @store(state, @map_memory(524288))
        @store(state + 8, @map_memory(69632))
        @store(PROGRAM + 1136, state)
    }
    @load(PROGRAM + 1136)
}

fn @datagram_new(file: int, owner: int): int {
    let state = @datagrams()
    let u = @map_memory_for(4096, file)
    @store(state + 16, @load(state + 16) + 1)
    @store(u + 8, @load(state + 16) * 65536 + file)
    @store(u + 16, owner)
    @store(u + 24, file)
    @store(u + 1056, 28)
    // getsockname
    @call(51, file, u + 1024, u + 1056)
    @store(u + 32, @load_byte(u + 1024))
    @store(u + 144, if @datagram_is_wide(u + 1024) { 1 } else { 0 })
    @store(@load(state) + file * 8, u)
    @datagram_watch(u)
    u
}

// From now on the loop says when something has come. A script has one later, or never.
fn @datagram_watch(u: int) {
    if @get(41) == 0 { return }
    let place = @get(41) + @load(u + 24) * 128
    @fill(place, 0, 128)
    @store(place, 4)
    @store(place + 8, u)
    @datagram_events(u, 1, 2147483649)
}

// epoll_ctl: 1 adds, 2 removes, 3 changes, and also makes Linux say again what there is. Events: 1 to read, 4 to write, 2^31 for once for all that has come.
fn @datagram_events(u: int, what: int, events: int) {
    if @get(41) == 0 { return }
    let mark = @get(0)
    let event = @scratch(16)
    @store(event, events)
    @store(event + 4, @load(u + 24))
    @syscall(233, @get(40), what, @load(u + 24), event, 0, 0)
    @set(0, mark)
}

// The one with this number, or 0 when it is closed.
fn @datagram_of(id: int): int {
    let state = @load(PROGRAM + 1136)
    if state == 0 || id < 65536 { return 0 }
    let u = @load(@load(state) + id % 65536 * 8)
    if u == 0 || @load(u + 8) != id { return 0 }
    if @load(u + 16) != 0 && @load(u + 16) != @net_root() { @net_stop("Somebody else has opened this socket: one of the script is not for the requests of its server, and one of a request not for the next. `net.startDatagrams` opens one for the whole worker.") }
    u
}

fn @datagram_close(u: int) {
    // RELAYS: if @load(u + 16) == 0 { @relay_leave(u) }
    if @load(u + 16) != 0 {
        let mut place = @load(u + 16) + 1144
        while @load(place) != 0 && @load(place) != u { place = @load(place) }
        if @load(place) == u { @store(place, @load(u)) }
        // ATTEMPT: @async_let_go(u + 40)
    }
    @datagram_end(u)
}

// Out of Linux and all tables. Its memory goes when nobody works on one of its datagrams any more.
fn @datagram_end(u: int) {
    let file = @load(u + 24)
    // Another process may have the same socket, so closing it is not enough.
    @datagram_events(u, 2, 0)
    if @get(41) != 0 { @fill(@get(41) + file * 128, 0, 128) }
    @store(@load(@datagrams()) + file * 8, 0)
    @call(3, file, 0, 0)
    @store(u + 80, 1)
    // STOPPING: if @load(u + 48) != 0 { @store(@load(u + 48) + 376, 0) }
    if @load(u + 48) != 0 { @task_ready(@load(u + 48)) }
    @store(u + 48, 0)
    @datagram_room(u)
    if @load(u + 104) == 0 { @call(11, u, 4096, 0) }
}

// A request is over, with all that it has opened. The loop calls this.
fn @datagrams_over(task: int) {
    while @load(task + 1144) != 0 {
        let u = @load(task + 1144)
        @store(task + 1144, @load(u))
        @datagram_end(u)
    }
}

// Those of an async.attempt that is over: closed after a mistake.
fn @datagrams_give_back(attempt: int, isRight: bool) {
    let mut u = @load(@net_root() + 1144)
    while u != 0 {
        let next = @load(u)
        if @load(u + 40) == attempt {
            // ATTEMPT: if isRight { @async_hand_on(u + 40) }
            if !isRight { @datagram_close(u) }
        }
        u = next
    }
}

// The script gets a loop, or loses the one it had.
fn @datagrams_watch() {
    let mut u = @load(PROGRAM + 1144)
    while u != 0 {
        @datagram_watch(u)
        u = @load(u)
    }
}

// Waiting

// Lets the others go first, or waits for a second.
fn @datagram_pause(seconds: int) {
    // ATTEMPT: @limit_look()
    if @get(46) == @get(45) { return }
    if seconds == 0 { @task_turn() } else { // ATTEMPT: @limit_here()
        @task_wait(seconds)
    } // ATTEMPT: @limit_look()
}

// Until something comes or there is room to send, or this moment. It can also be nothing at all, and whoever asked looks again.
fn @datagram_wait(u: int, end: int, writing: int) {
    let task = @get(46)
    let left = (end - @client_clock()).max(1)
    let seconds = (left + 999) / 1000
    if task == @get(45) {
        @wait_for(@load(u + 24), writing, seconds)
        return
    }
    if writing == 1 {
        if @load(u + 56) == 0 { @datagram_events(u, 3, 2147483653) }
        @store(task + 456, @load(u + 56))
        @store(u + 56, task)
        // ASYNC: @limit_arm(@limit_first(end))
        if @task_wait(seconds) == 0 {
            // Nobody has woken it, so it is still in the row, and that is still there.
            let mut place = u + 56
            while @load(place) != 0 && @load(place) != task { place = @load(place) + 456 }
            if @load(place) == task { @store(place, @load(task + 456)) }
        }
        return
    }
    @store(u + 48, task)
    // STOPPING: @store(task + 376, 1)
    // ASYNC: @limit_arm(@limit_first(end))
    // One that was closed meanwhile is not there any more, and another one may have its file and its memory.
    let id = @load(u + 8)
    @task_wait(seconds)
    // STOPPING: @store(task + 376, 0)
    if @datagram_of(id) == u && @load(u + 48) == task { @store(u + 48, 0) }
}

// All who wait for room to send go on.
fn @datagram_room(u: int) {
    let mut next = @load(u + 56)
    @store(u + 56, 0)
    while next != 0 {
        let task = next
        next = @load(task + 456)
        @task_ready(task)
    }
}

// Whether datagrams of this socket may be cut in parts from here on. Another process can have the same socket, so that is only so around one that is sent.
fn @datagram_in_one(u: int, isOn: bool) {
    let mark = @get(0)
    let memory = @scratch(16)
    // IP_MTU_DISCOVER, also for IPv4 through a socket of IPv6, and IPV6_MTU_DISCOVER. 2 is never to cut, whatever Linux knows of the way.
    for i in 0..(if @load(u + 32) == 2 { 1 } else { 2 }) {
        let level = i * 41
        let option = 10 + i * 13
        if @load(u + 176 + i * 8) == 0 {
            @store(memory, 0)
            @store(memory + 8, 4)
            @syscall(55, @load(u + 24), level, option, memory, memory + 8, 0)
            // A 2 is what another process of this program has set for one of its own right now, and not how the socket is.
            @store(u + 176 + i * 8, (if @load(memory) == 2 { 1 } else { @load(memory) }) + 1)
        }
        @store(memory, if isOn { 2 } else { @load(u + 176 + i * 8) - 1 })
        @syscall(54, @load(u + 24), level, option, memory, 4, 0)
    }
    @set(0, mark)
}

// The loop has heard of this one.
fn @datagram_ready(s: int, u: int, events: int) {
    if @load(u + 56) != 0 && @and(events, 4) != 0 {
        @datagram_events(u, 3, 2147483649)
        @datagram_room(u)
    }
    if @load(u + 48) != 0 && @and(events, 1) != 0 {
        let task = @load(u + 48)
        @store(u + 48, 0)
        // Or the stop would go on with it as well, in the same round.
        // STOPPING: @store(task + 376, 0)
        @task_ready(task)
    } // RELAYS: if @load(u + 88) != 0 { @relay_ready(s, u, events) }
}

// Reads the next datagram into the room, with who has sent it at 65536 behind it, and at 65920 the address of this machine that it was sent to, with a 1 before that when it is known. How long it is, or what
// Linux says, below 0. There is always room for the largest that there can be.
fn @datagram_read(u: int, room: int): int {
    @store(room + 65920, 0)
    while true {
        let mut size = 0
        if @load(u + 144) == 0 {
            @store(room + 65600, 28)
            // recvfrom, without waiting.
            size = @syscall(45, @load(u + 24), room, 65536, 64, room + 65536, room + 65600)
        } else {
            // A message for Linux: the address and its size, one piece of memory, and room for what Linux says besides it. The same on x86-64 and ARM64.
            let message = room + 65664
            @store(message, room + 65536)
            @store(message + 8, 28)
            @store(message + 16, room + 65728)
            @store(message + 24, 1)
            @store(message + 32, room + 65792)
            @store(message + 40, 64)
            @store(message + 48, 0)
            @store(room + 65728, room)
            @store(room + 65736, 65536)
            // recvmsg
            size = @syscall(47, @load(u + 24), message, 64, 0, 0, 0)
            if size >= 0 && @load(message + 40) >= 28 { @datagram_told(room) }
        }
        // Interrupted, or somebody has said that an earlier one did not arrive: that is no reason to stop.
        if size >= 0 || size == -11 { return size }
        if size != -4 && size != -111 && size != -113 && size != -101 && @load(u + 168) == 0 { return size }
    }
}

// What Linux says besides: its length, then in four bytes each the protocol and what it is. For IPv4 the number of the network card, the address to answer from and the one in the datagram, for IPv6 only the last.
fn @datagram_told(room: int) {
    let said = room + 65792
    let kind = @load(said + 8)
    if kind == 34359738368 {
        @copy(room + 65928, said + 20, 4)
        // 0.0.0.0 is none.
        if @load_byte(said + 20) != 0 { @store(room + 65920, 1) }
    }
    if kind == 214748364841 {
        @copy(room + 65928, said + 16, 16)
        // Nobody can answer from an address of many.
        if @load_byte(said + 16) != 255 { @store(room + 65920, 1) }
    }
}

// Puts away, in 64 bytes, who has sent the datagram in the room, and from 32 on what is at 65920 there.
fn @datagram_about(u: int, room: int, to: int) {
    @copy(to, room + 65536, 32)
    @copy(to + 32, room + 65920, 24)
}

// The message for sendmsg when this has to leave from a certain address, 0 when Linux can choose, and -1 when `from` is no address for this socket.
fn @datagram_letter(u: int, kept: int, from: int, bytes: int): int {
    let isFour = @load(u + 32) == 2
    let mut address = 0
    if @load(from + 8) != 0 {
        let own = @scratch(32)
        if @datagram_to(from, 1, @load(u + 32), own) < 0 { return -1 }
        address = own + if isFour { 4 } else { 8 }
    } else if @load(u + 144) == 1 {
        let root = @net_root()
        let about = if root != PROGRAM && @load(root + 1136) == u { @load(root + 1152) } else { u + 1088 }
        let isSame = @load_byte(about) == @load_byte(kept) && @equal(about + 2, kept + 2, 2) == 1 && if isFour { @equal(about + 4, kept + 4, 4) == 1 } else { @equal(about + 8, kept + 8, 16) == 1 }
        if !isSame { return 0 }
        // An address that is only right in one network comes with the number of that.
        if !isFour { @copy(kept + 24, about + 24, 4) }
        if @load(about + 32) != 1 { return 0 }
        address = about + 40
    }
    if address == 0 { return 0 }
    let message = @scratch(128)
    @fill(message, 0, 128)
    @store(message, kept)
    @store(message + 8, if isFour { 16 } else { 28 })
    @store(message + 16, message + 56)
    @store(message + 24, 1)
    @store(message + 32, message + 80)
    @store(message + 40, if isFour { 32 } else { 40 })
    @store(message + 56, bytes + 16)
    @store(message + 64, @load(bytes + 8))
    // As @datagram_told reads it.
    @store(message + 80, if isFour { 28 } else { 36 })
    @store(message + 88, if isFour { 34359738368 } else { 214748364841 })
    @copy(message + 96 + if isFour { 4 } else { 0 }, address, if isFour { 4 } else { 16 })
    message
}

fn @datagram_made(u: int, room: int, size: int): net.Datagram {
    let who = @net_who(room + 65536)
    net.Datagram { address: who.address, port: who.port, bytes: @value(@copied_text(room, size)), to: @datagram_own(u, room) }
}

// The address of this machine that it was sent to, or "" when nobody knows.
fn @datagram_own(u: int, room: int): string {
    if @load(u + 144) == 0 { return @net_who(u + 1024).address }
    if @load(room + 65920) != 1 { return "" }
    let place = room + 65984
    @fill(place, 0, 32)
    @store_byte(place, @load(u + 32))
    @copy(place + if @load(u + 32) == 2 { 4 } else { 8 }, room + 65928, if @load(u + 32) == 2 { 4 } else { 16 })
    @net_who(place).address
}
