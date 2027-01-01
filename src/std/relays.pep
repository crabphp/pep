// Sockets whose datagrams go to a function: net.serveDatagrams and net.datagramListener, and net.startDatagrams, which opens one while the server runs. A program gets this file when it names one of them.
//
// Each datagram is a task, as a request is, so its function can wait and others go on. A task is used again once it is over, and all memory of a datagram goes with that: most functions never wait, and then
// one task does all of them. The loop reads up to 64 datagrams of a socket before others have their turn. When a socket has as many functions at work as it may, the next datagrams wait in Linux, which
// throws away what does not fit there, as any router does.
//
// A listener is of the kind 2 in served.pep. It has a socket for each worker, made before these are there, all with the same address (SO_REUSEPORT): Linux chooses by the address and port of the sender, so
// all datagrams of one client come to the same worker. A row has at 56 a list of them: how many, and then their numbers. A new version gets all of them, and its workers share them out, whatever their number is.
//
// A socket from net.startDatagrams belongs to the worker in which it was opened. It lives until somebody closes it, its time is over or the server stops. Its function is a copy in the owned memory of the
// script, which each worker has for itself, as no task lives as long.

// `atOnce` is how many datagrams a worker works on at the same time, for those whose function waits. `ready` gets the address once datagrams are taken. `stopLimit` is how many seconds the functions have when the server stops.
struct net.DatagramSettings { atOnce: int = 1000, stopLimit: int = 30, ready: (fn(string))? = none }

// Why a socket from net.startDatagrams is over: its seconds were, net.closeSocket has closed it, or the server stops or makes room for a new version.
enum net.End { Time, Closed, Stop }

// A datagram that did not arrive, as somebody on the way or the machine there has said: where it was sent to, what was wrong, and the `type` and `code` of that message of ICMP. `mtu` is how large a packet can be, when it was too large.
struct net.Undelivered { address: string, port: int, problem: string, type: int, code: int, mtu: int = 0 }

// Calls `work` with each datagram that comes to this address, until it is told to stop, with Ctrl+C or a TERM signal.
fn net.serveDatagrams(address: string, work: fn(net.Socket, net.Datagram), settings: net.DatagramSettings = net.DatagramSettings {}) fails http.CannotListen {
    if settings.stopLimit < 1 || settings.stopLimit > 3600 { @net_stop("The stopLimit of `net.DatagramSettings` can be 1 to 3600 seconds. This one is {settings.stopLimit}.") }
    @served_serve([@relay_listener(address, work, settings)], settings.stopLimit)?
}

// The same as one of several, for program.serve. The `stopLimit` is that of program.Serving.
fn net.datagramListener(address: string, work: fn(net.Socket, net.Datagram), settings: net.DatagramSettings = net.DatagramSettings {}): program.Listener {
    @served_own_limit(settings.stopLimit, "net.DatagramSettings")
    @relay_listener(address, work, settings)
}

fn @relay_listener(address: string, work: fn(net.Socket, net.Datagram), settings: net.DatagramSettings): program.Listener {
    if settings.atOnce < 1 || settings.atOnce > 3000 { @net_stop("The `atOnce` of `net.DatagramSettings` can be 1 to 3000 for each worker. This was {settings.atOnce}.") }
    program.Listener { kind: 2, address, work: @value(@word(work)), settings: http.Settings { ready: settings.ready }, connections: settings.atOnce, seconds: 0 }
}

// Opens a socket for this worker, whose datagrams go to `work`, and goes on. It outlives whoever has opened it. With a `name`, net.named finds it, and with `seconds` it is closed after that time, unless net.keepFor says another one.
// It fails when the worker has `most` of them already, or three quarters of its files are open: whoever sends a datagram can make a program open one, and the rest is for all others. `ended` is called with its name once it is closed, whatever the reason, unless the worker is killed.
fn net.startDatagrams(address: string, work: fn(net.Socket, net.Datagram), name: string = "", seconds: int = 0, most: int = 1000, ended: (fn(string, net.End))? = none): net.Socket fails net.Failed {
    if @get(41) == 0 || @get(46) == @get(45) { @net_stop("`net.startDatagrams` works in a server, where the worker takes the datagrams. A script opens a socket with `net.bind`, and gets them with `net.receive`.") }
    // ASYNC: if @get(21) == 1 { @net_stop("`net.startDatagrams` works in a server, where the worker takes the datagrams. A script opens a socket with `net.bind`, and gets them with `net.receive`.") }
    if seconds != 0 { @relay_time(seconds, "net.startDatagrams") }
    if most < 1 || most > 30000 { @net_stop("The `most` of `net.startDatagrams` can be 1 to 30000 for each worker. This was {most}.") }
    if name.len > 200 { @net_stop("The name of a socket can have 200 bytes. This one has {name.len}.") }
    let state = @datagrams()
    if @load(state + 32) == 0 { @store(state + 32, @map_memory(131072)) }
    if name != "" && @relay_named(name) != 0 { @net_stop("There is a socket with the name `{name}` in this worker already. Ask `net.named` first.") }
    if @load(state + 48) == 1 { fail net.Failed { reason: net.Reason.Connection, problem: "The server stops." } }
    if @load(state + 88) >= most { fail net.Failed { reason: net.Reason.Connection, problem: "This worker has {@load(state + 88)} sockets from `net.startDatagrams` already." } }
    if @load(state + 80) == 0 { @store(state + 80, @net_files()) }
    if !@net_has_files(@load(state + 80)) { fail net.Failed { reason: net.Reason.Connection, problem: "Three quarters of the files of this worker are open, and the rest is not for sockets like this one." } }
    let place = @scratch(32)
    if !@datagram_address(@word(address), place) { fail net.Failed { reason: net.Reason.Call, problem: "`{@net_shown(address)}` is no address to bind to. Write it like 127.0.0.1:3478 or [::1]:3478, or with the port 0 for a free one." } }
    let file = @datagram_open(place, false)
    if file < 0 { fail net.Failed { reason: net.Reason.Connection, problem: @datagram_refused(address, file) } }
    let u = @datagram_new(file, 0)
    @store(u, @load(state + 24))
    @store(state + 24, u)
    @store(state + 88, @load(state + 88) + 1)
    @relay_memory()
    @store(u + 88, @keep_function(@word(work)))
    if let told = ended { @store(u + 152, @keep_function(@word(told))) }
    @relay_memory_back()
    @store(u + 96, 1000)
    if seconds != 0 { @store(u + 120, @get(56) + seconds) }
    if name != "" {
        @store(u + 2048, 0)
        @store(u + 2056, name.len)
        @copy(u + 2064, @word(name) + 16, name.len)
        let row = @relay_row(name)
        @store(u + 128, @load(row))
        @store(row, u)
    }
    net.Socket { id: @load(u + 8) }
}

// The socket that net.startDatagrams has opened in this worker with this name, if it is still there.
fn net.named(name: string): net.Socket? {
    let u = @relay_named(name)
    if u == 0 { return none }
    net.Socket { id: @load(u + 8) }
}

// The names of all sockets that net.startDatagrams has opened in this worker and that are still there, the newest first. Those without a name are not in it.
fn net.names(): list<string> {
    let mut names: list<string> = []
    if @load(PROGRAM + 1136) == 0 { return names }
    let mut u = @load(@datagrams() + 24)
    while u != 0 {
        if @load(u + 2056) != 0 { names.push(@value(@copied_text(u + 2064, @load(u + 2056)))) }
        u = @load(u)
    }
    return names
}

// From now on `work` hears of each datagram of this socket of which somebody says that it did not arrive. Most that are lost are lost without a word. `false` when the socket is closed already.
fn net.hearUndelivered(socket: net.Socket, work: fn(net.Undelivered)): bool {
    let u = @datagram_of(socket.id)
    if u == 0 { return false }
    if @load(u + 16) != 0 || @load(u + 136) == 1 { @net_stop("`net.hearUndelivered` is for a socket from `net.startDatagrams`.") }
    if @load(u + 168) != 0 { @net_stop("This socket has a function for what did not arrive already.") }
    @relay_memory()
    @store(u + 168, @keep_function(@word(work)))
    @relay_memory_back()
    let memory = @scratch(8)
    @store(memory, 1)
    // IP_RECVERR, also for IPv4 through a socket of IPv6, and IPV6_RECVERR.
    @syscall(54, @load(u + 24), 0, 11, memory, 4, 0)
    if @load(u + 32) == 10 { @syscall(54, @load(u + 24), 41, 25, memory, 4, 0) }
    true
}

// From now on it is closed after so many seconds, however many it had left. `false` when it is closed already.
fn net.keepFor(socket: net.Socket, seconds: int): bool {
    @relay_time(seconds, "net.keepFor")
    let u = @datagram_of(socket.id)
    if u == 0 { return false }
    if @load(u + 16) != 0 || @load(u + 136) == 1 { @net_stop("`net.keepFor` is for a socket from `net.startDatagrams`.") }
    @store(u + 120, @get(56) + seconds)
    true
}

fn @relay_time(seconds: int, who: string) { if seconds < 1 || seconds > 86400 { @net_stop("The `seconds` of `{who}` can be 1 to 86400, which is a day. This was {seconds}.") } }

// Those of a worker

// What is made in owned memory from here to @relay_memory_back is that of the script, which nothing ever gives back as a whole.
fn @relay_memory() {
    let state = @datagrams()
    // Not in scratch memory: the loop comes here too, and never gives any back.
    @store(state + 64, @get(1))
    @set(1, PROGRAM + 512)
    @store(state + 72, @load(PROGRAM + 520))
}

fn @relay_memory_back() {
    @store(PROGRAM + 520, @load(@datagrams() + 72))
    @set(1, @load(@datagrams() + 64))
}

// The place in the table of the names for this one. FNV-1a.
fn @relay_row(name: string): int {
    let mut hash = 2166136261
    for i in 0..name.len { hash = @and(@xor(hash, @load_byte(@word(name) + 16 + i)) * 16777619, 4294967295) }
    @load(@datagrams() + 32) + hash % 16384 * 8
}

fn @relay_named(name: string): int {
    if @load(PROGRAM + 1136) == 0 || @load(@datagrams() + 32) == 0 { return 0 }
    let mut u = @load(@relay_row(name))
    while u != 0 && (@load(u + 2056) != name.len || @equal(u + 2064, @word(name) + 16, name.len) == 0) { u = @load(u + 128) }
    u
}

// It is closed: out of the row of the worker and the names.
fn @relay_leave(u: int) {
    @store(@datagrams() + 88, @load(@datagrams() + 88) - 1)
    let mut place = @datagrams() + 24
    while @load(place) != 0 && @load(place) != u { place = @load(place) }
    if @load(place) == u { @store(place, @load(u)) }
    if @load(u + 2056) != 0 {
        place = @relay_row(@value(u + 2048))
        while @load(place) != 0 && @load(place) != u { place = @load(place) + 128 }
        if @load(place) == u { @store(place, @load(u + 128)) }
    }
    if @load(u + 152) != 0 {
        // Its function is one more that runs for it, from now on, so its memory stays.
        @store(u + 104, @load(u + 104) + 1)
        @store(u, 0)
        let last = @load(@datagrams() + 104)
        @store(if last == 0 { @datagrams() + 96 } else { last }, u)
        @store(@datagrams() + 104, u)
        @relays_tell()
    }
    if @load(u + 104) == 0 { @relay_forget(u) }
}

// Starts the functions for those that are over, up to 100 at the same time. The loop runs them, as this can be called in the middle of another one.
fn @relays_tell() {
    let state = @datagrams()
    while @load(state + 96) != 0 && @load(state + 112) < 100 {
        let task = @task_take()
        // The next second tries again.
        if task == 0 { return }
        let u = @load(state + 96)
        @store(state + 96, @load(u))
        if @load(u) == 0 { @store(state + 104, 0) }
        @store(state + 112, @load(state + 112) + 1)
        @relay_prepare(task, u, 2)
        // As in @task_begin, but it begins when the loop comes to it, like one that has waited.
        @store(task + 64, @code(@relay_answer))
        @store(task + 72, u)
        @store(task - 8, @code(@task_main))
        @store(task, task - 56)
        @store(task + 16, 0)
        @store(task + 88, 2)
        @store(task + 376, 0)
        @task_ready(task)
    }
}

// Nobody runs its function any more.
fn @relay_forget(u: int) {
    if @load(u + 136) == 1 || @load(u + 88) == 0 { return }
    @relay_memory()
    @free_function(@load(u + 88))
    if @load(u + 152) != 0 { @free_function(@load(u + 152)) }
    if @load(u + 168) != 0 { @free_function(@load(u + 168)) }
    @relay_memory_back()
    @store(u + 88, 0)
}

// Once a second: those whose time is over, and those that had no task for the next datagram.
fn @relays_tick(s: int, now: int) {
    let state = @load(PROGRAM + 1136)
    if state == 0 || @load(state + 40) == now { return }
    @store(state + 40, now)
    @relays_tell()
    let mut u = @load(state + 24)
    while u != 0 {
        let next = @load(u)
        if @load(u + 120) != 0 && @load(u + 120) <= now {
            @store(u + 160, 1)
            @datagram_close(u)
        } else if @load(u + 112) == 1 && @load(u + 104) < @load(u + 96) { @relay_again(u) }
        u = next
    }
}

// The server stops: no more datagrams. The sockets of the listeners stay until the worker ends, as functions that still run answer there.
fn @relays_stop() {
    let state = @datagrams()
    if @load(state + 48) == 1 { return }
    @store(state + 48, 1)
    let mut u = @load(state + 24)
    while u != 0 {
        let next = @load(u)
        if @load(u + 136) == 1 {
            @datagram_events(u, 3, 2147483648)
            @store(u + 112, 0)
        } else {
            @store(u + 160, 2)
            @datagram_close(u)
        }
        u = next
    }
}

// The next datagrams

// Linux says again what there is.
fn @relay_again(u: int) {
    @store(u + 112, 0)
    @datagram_events(u, 3, if @load(u + 56) == 0 { 2147483649 } else { 2147483653 })
}

fn @relay_ready(s: int, u: int, events: int) {
    let state = @datagrams()
    let room = @load(state + 8)
    let id = @load(u + 8)
    let mut hasErrors = @load(u + 168) != 0 && @and(events, 8) != 0
    for _ in 0..64 {
        if @load(state + 48) == 1 { return }
        let task = if @load(u + 104) >= @load(u + 96) { 0 } else { @task_take() }
        if task == 0 {
            // Goes on when one of its functions is over, or a second later.
            @store(u + 112, 1)
            return
        }
        if hasErrors && !@relay_read_error(u, room) { hasErrors = false }
        let size = if hasErrors { 0 } else { @datagram_read(u, room) }
        if size < 0 {
            @task_give(task)
            return
        }
        @store(state + 56, size)
        @store(u + 104, @load(u + 104) + 1)
        @relay_prepare(task, u, if hasErrors { 1 } else { 0 })
        if @task_begin(task, @code(@relay_answer), u) != 2 { @relay_over(s, task) }
        // Its function may have closed the socket.
        if @load(@load(state) + id % 65536 * 8) != u || @load(u + 8) != id { return }
    }
    // There may be more, after others had their turn.
    @relay_again(u)
}

// The words of a task that works for this socket: see datagrams.pep.
fn @relay_prepare(task: int, u: int, kind: int) {
    @store(task + 136, 0)
    @store(task + 200, 0)
    @store(task + 208, 1)
    // SERVED: @store(task + 1120, 0)
    @store(task + 1136, u)
    // Nobody has sent the last one that net.receive gave, as that is not for this socket.
    @store(task + 1152, u + 1088)
    @store(task + 1160, kind)
}

// The task of a datagram, of one that did not arrive, or of the end of a socket.
fn @relay_answer(u: int) {
    let task = @get(46)
    // What a request has in these words must not be that of the one before.
    @store(task + 216, 0)
    // STREAM: @store(task + 424, 0) // STREAM: @store(task + 448, 0) // OPEN: @store(task + 472, 0) // ENDED: @store(task + 248, 0)
    // STOPPING: @store(task + 368, 0)
    // MISTAKE: @store(task + 416, 0)
    // CAUSE: @store(task + 160, 0)
    // SINCE: @call(228, 1, task + 1024, 0)
    // SINCE: @store(task + 240, @load(task + 1024) * 1000000 + @load(task + 1032) / 1000)
    let kind = @load(task + 1160)
    let request = http.Request { method: "", path: "" }
    @store(task + 232, @word(request))
    let isRight = @guarded(if kind == 0 { @code(@relay_work) } else if kind == 1 { @code(@relay_work_error) } else { @code(@relay_work_end) }, u) == 1
    @set(60, 0)
    @task_settle() // ASYNC: @async_settle(isRight) // HOLDS PROCESSES: @processes_over(task)
    // HOLDS: @http_held_over(task, isRight)
}

fn @relay_work(u: int): int {
    let state = @datagrams()
    let about = @scratch(64)
    @datagram_about(u, @load(state + 8), about)
    @store(@get(46) + 1152, about)
    let datagram = @datagram_made(u, @load(state + 8), @load(state + 56))
    let work: fn(net.Socket, net.Datagram) = @value(@load(u + 88))
    work(net.Socket { id: @load(u + 8) }, datagram)
    1
}

fn @relay_work_end(u: int): int {
    let work: fn(string, net.End) = @value(@load(u + 152))
    work(@value(@copied_text(u + 2064, @load(u + 2056))), match @load(u + 160) {
        1 -> net.End.Time
        2 -> net.End.Stop
        _ -> net.End.Closed
    })
    1
}

// The next message of Linux about a datagram of this socket that did not arrive, into the room: 65536 where that was sent to, and at 66048 the number of the error, 66056 and 66064 the type and the code of ICMP, and 66072 what
// it says besides. False when there is none.
fn @relay_read_error(u: int, room: int): bool {
    let message = room + 65664
    while true {
        @store(message, room + 65536)
        @store(message + 8, 28)
        @store(message + 16, room + 65728)
        @store(message + 24, 1)
        @store(message + 32, room + 65792)
        @store(message + 40, 256)
        @store(message + 48, 0)
        @store(room + 65728, room)
        @store(room + 65736, 65536)
        // recvmsg, from the row of the errors and without waiting.
        let size = @syscall(47, @load(u + 24), message, 8256, 0, 0, 0)
        if size == -4 { continue }
        if size < 0 { return false }
        let mut at = room + 65792
        let end = at + @load(message + 40)
        while at + 32 <= end && @load(at) >= 16 {
            // IP_RECVERR or IPV6_RECVERR: four bytes with the error, one each for who says it, its type and its code, and from 8 on four for what it says besides.
            let kind = @load(at + 8)
            if kind == 47244640256 || kind == 107374182441 {
                // 2 and 3 are ICMP of both kinds. What this machine says itself was told to who has sent it.
                let who = @load_byte(at + 20)
                if who == 2 || who == 3 {
                    @store(room + 66048, @and(@load(at + 16), 4294967295))
                    @store(room + 66056, @load_byte(at + 21))
                    @store(room + 66064, @load_byte(at + 22))
                    @store(room + 66072, @and(@load(at + 24), 4294967295))
                    return true
                }
            }
            at += (@load(at) + 7) / 8 * 8
        }
    }
}

fn @relay_work_error(u: int): int {
    let room = @load(@datagrams() + 8)
    let error = @load(room + 66048)
    let who = @net_who(room + 65536)
    let problem = if error == 111 { "Nothing listens there on this port." } else if error == 90 { "It was too large for the way in one piece." } else if error == 101 || error == 113 { "There is no way to there." } else { "Linux error {error}." }
    let said = net.Undelivered { address: who.address, port: who.port, problem, type: @load(room + 66056), code: @load(room + 66064), mtu: if error == 90 { @load(room + 66072) } else { 0 } }
    let work: fn(net.Undelivered) = @value(@load(u + 168))
    work(said)
    1
}

// Its function is over.
fn @relay_over(s: int, task: int) {
    let u = @load(task + 1136)
    let isEnd = @load(task + 1160) == 2
    @store(task + 1136, 0)
    @http_give(s, task)
    @store(u + 104, @load(u + 104) - 1)
    if @load(u + 80) == 1 {
        if @load(u + 104) == 0 {
            @relay_forget(u)
            @call(11, u, 4096, 0)
        }
    } else if @load(u + 112) == 1 { @relay_again(u) }
    if isEnd {
        @store(@datagrams() + 112, @load(@datagrams() + 112) - 1)
        @relays_tell()
    }
}

// Whether what runs is the function of a datagram, or a piece of its work.
fn @relay_is_one(): bool { @net_root() != PROGRAM && @load(@net_root() + 1136) != 0 }

// Listeners: see served.pep

// Opens a socket for each worker. The first one is alone for a moment, so that an address that another program has is refused, although Linux would let it have the same.
fn @relays_open(row: int, address: int, workers: int): int {
    let probe = @datagram_open(address, false)
    if probe < 0 { return probe }
    let bound = @scratch(40)
    @fill(bound, 0, 40)
    @store(bound + 32, 28)
    // getsockname: with the port 0 Linux has taken one, which all of them get.
    @call(51, probe, bound, bound + 32)
    @call(3, probe, 0, 0)
    for i in 0..workers {
        let file = @datagram_open(bound, true)
        if file < 0 { return file }
        @relays_add(row, file)
    }
    @load(row + 8)
}

fn @relays_add(row: int, file: int) {
    if @load(row + 56) == 0 {
        @store(row + 56, @map_memory(524288))
        @store(row + 8, file)
    }
    let files = @load(row + 56)
    @store(files, @load(files) + 1)
    @store(files + @load(files) * 8, file)
}

// All but the first of each row, which served.pep knows: closes them (0) or leaves them open for the program that comes (1).
fn @relays_each(rows: int, what: int) {
    for i in 0..@load(rows) {
        let files = @load(rows + 64 + i * 64 + 56)
        if files != 0 { for j in 1..@load(files) { @call(if what == 0 { 3 } else { 72 }, @load(files + 8 + j * 8), 2, 0) } }
    }
}

// The sockets of this listener that are for this worker, and none of the others.
fn @relays_begin(row: int, number: int, workers: int) {
    let files = @load(row + 56)
    let state = @datagrams()
    for i in 0..@load(files) {
        let file = @load(files + 8 + i * 8)
        if i % workers != number {
            @call(3, file, 0, 0)
            continue
        }
        let u = @datagram_new(file, 0)
        @store(u, @load(state + 24))
        @store(state + 24, u)
        @store(u + 88, @load(row + 16))
        @store(u + 96, @load(row + 32))
        @store(u + 136, 1)
    }
}
