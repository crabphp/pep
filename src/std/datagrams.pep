// Datagrams of UDP: net.bind, net.receive, net.sendTo, net.local and net.closeSocket. A program gets this file when it names one of them or what is in relays.pep, which has the sockets whose
// datagrams go to a function.
//
// A socket has a page of memory, `u`, and Linux keeps its datagrams until somebody reads them. All that comes is read into one place for the whole process and copied from there at once, as nothing waits in between.
//
// Of the script's own task, 1136 is where the state of this process is, or 0: 0 a table with the `u` of each file by its number, 8 the place to read into, with 64 bytes for who has sent it behind its 65536, 16
// how many sockets there ever were, and for relays.pep 24 the first one that belongs to the worker, 32 the table of their names, 40 the second in which it was last looked for those whose time is over, and
// 48 whether they are closed for good, and 56 how long the datagram in that place is for the function that starts now, 64 and 72 what @relay_memory puts back. A task has at 1144 the first of the sockets that belong to it, and at 1136 the socket whose datagram it works on, or 0.
//
// Of `u`: 0 the next one of the same owner, 8 its number, 16 the request or script it belongs to, or 0 for the worker, 24 its file, 32 the kind of its address, 2 or 10, 40 the async.attempt that opened it, or 0, 48 the
// task that waits in net.receive, or 0, 56 the first one that waits for room to send, 64 how many datagrams since others had a turn, 72 whether it was told that the server stops, 80 whether it is closed. For
// relays.pep: 88 its function, or 0, 96 how many of these may run, 104 how many do, 112 whether it waits until one of them is over, 120 the second in which its time is over, or 0, 128 the next one with
// the same place in the table of the names, 136 whether it is one of a listener. From 1024 on is an address for Linux, and at 2048 its name.
//
// In the table of the files it is a 4, with `u` at 8. Linux says once for all that has come that there is something. A task that waits for room to send has the next one at 456, as in streams.pep:
// it never waits in both.
//
// What follows DATAGRAMS in a comment of a library file is a line of its own in a program with this file, and RELAYS in one with relays.pep: see Library.php.

// `id` means something only here, and the checker lets nobody else make one.
struct net.Socket { id: int }

// What has come, and from whom. `bytes` are any bytes, and can be none.
struct net.Datagram { address: string, port: int, bytes: string }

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
    }
    let end = @client_clock() + seconds * 1000
    let room = @load(@datagrams() + 8)
    while true {
        let size = @datagram_read(u, room)
        if size >= 0 { return @datagram_made(room, size) }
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

// Sends one datagram. That it is sent does not say that it arrives, and nobody is told when it does not.
fn net.sendTo(socket: net.Socket, address: string, port: int, bytes: string) fails net.Failed {
    let mut u = @datagram_of(socket.id)
    let mut end = 0
    let kept = @scratch(32)
    let mut size = 0
    while u != 0 {
        if size == 0 {
            size = @datagram_to(@word(address), port, @load(u + 32), kept)
            if size < 0 { fail net.Failed { reason: net.Reason.Call, problem: @datagram_no_address(address, port, size) } }
            @store(u + 64, @load(u + 64) + 1)
            if @load(u + 64) > 256 {
                @store(u + 64, 0)
                @datagram_pause(0)
                u = @datagram_of(socket.id)
                continue
            }
        }
        // sendto, without waiting and without a signal.
        let sent = @syscall(44, @load(u + 24), @word(bytes) + 16, bytes.len, 16448, kept, size)
        if sent >= 0 { return }
        if sent == -4 { continue }
        if sent == -90 { fail net.Failed { reason: net.Reason.Size, problem: "A datagram can have 65507 bytes, and this one has {bytes.len}." } }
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
    file
}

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
    // One that was closed meanwhile is not there any more.
    let id = @load(u + 8)
    @task_wait(seconds)
    // STOPPING: @store(task + 376, 0)
    if @load(@load(@datagrams()) + id % 65536 * 8) == u { @store(u + 48, 0) }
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

// The loop has heard of this one.
fn @datagram_ready(s: int, u: int, events: int) {
    if @load(u + 56) != 0 && @and(events, 4) != 0 {
        @datagram_events(u, 3, 2147483649)
        @datagram_room(u)
    }
    if @load(u + 48) != 0 && @and(events, 1) != 0 {
        let task = @load(u + 48)
        @store(u + 48, 0)
        @task_ready(task)
    } // RELAYS: if @load(u + 88) != 0 { @relay_ready(s, u) }
}

// Reads the next datagram into the room, with who has sent it behind it. How long it is, or what Linux says, below 0. There is always room for the largest that there can be.
fn @datagram_read(u: int, room: int): int {
    while true {
        @store(room + 65600, 28)
        // recvfrom, without waiting.
        let size = @syscall(45, @load(u + 24), room, 65536, 64, room + 65536, room + 65600)
        // Interrupted, or somebody has said that an earlier one did not arrive: that is no reason to stop.
        if size != -4 && size != -111 && size != -113 && size != -101 { return size }
    }
}

fn @datagram_made(room: int, size: int): net.Datagram {
    let from = @net_who(room + 65536)
    net.Datagram { address: from.address, port: from.port, bytes: @value(@copied_text(room, size)) }
}
