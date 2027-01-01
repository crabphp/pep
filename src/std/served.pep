// Several listeners in one program: program.serve, http.listener and, with talks.pep, net.listener. A program gets this file when it names one of them or net.serve.
//
// http.serve does not go through here, and a program without these names has nothing of it.
//
// One process watches over the workers, as in watch.pep, and each worker takes connections from all listeners in one loop. So there is one reload, one stop and one
// `stopLimit` for all. A worker has for each listener a state of its own as in http.pep, `s`, with the settings, the places to read and write, and how many connections it has
// there. They share what is there once in a process: the epoll file, the table of the files, the tasks and the signals. Each function of http.pep gets the `s` of the connection that
// it is about, and so does all that is on top of it.
//
// Of the script's own task, 1128 is where the listeners are, or 0 when nobody serves here, or http.serve does: 0 how many, 8 how many connections each worker has at each, which all
// processes see, 24 how many workers there are, 16 the program that this one replaces, or 0. From 64 on 64 bytes for each: 0 its kind, 8 its socket, 16 the function, 24 the http.Settings, 32 the most connections of a worker,
// or 0, 40 the seconds of each call, 48 its address as it was written, and 56 see below.
//
// The kind is 0 for HTTP, 1 for connections that a function owns, see talks.pep, and 2 for datagrams, see relays.pep: that has a socket for each worker, of which 8 is the first, and 56 a list of all.
//
// Of `s`, 2472 is a table with the `s` of each file by its number, or 0 with http.serve and http.start, 2480 the kind, 2488 the most connections, or 0, 2496 the seconds of a call, 2504 when stopping is over for
// good, 2512 all of them and 2520 how many, in the first of them, 2528 the number of the first file that no connection of talks.pep may have. In the table of the files a socket that listens is a 3.
//
// What follows SERVED in a comment of a library file is a line of its own in a program with this file, and TALKS in one with talks.pep as well: see Library.php.

// What http.listener, net.listener and net.datagramListener make. Its fields mean something only here, and the checker lets nobody else make one.
struct program.Listener { kind: int, address: string, work: fn(int), settings: http.Settings, connections: int, seconds: int }

// What is about the whole program. `stopLimit` is how many seconds all that has started gets when it stops.
struct program.Serving { stopLimit: int = 30 }

// What http.serve serves, as one of several. The `stopLimit` is that of program.Serving.
fn http.listener(address: string, handle: fn(http.Request): http.Response, settings: http.Settings = http.Settings {}): program.Listener {
    @http_check(settings)
    @served_own_limit(settings.stopLimit, "http.Settings")
    program.Listener { kind: 0, address, work: @value(@word(handle)), settings, connections: 0, seconds: 0 }
}

// Serves all of them with the same workers until it is told to stop, with Ctrl+C or a TERM signal.
fn program.serve(listeners: list<program.Listener>, settings: program.Serving = program.Serving {}) fails http.CannotListen {
    if listeners.len < 1 || listeners.len > 64 { @served_wrong("`program.serve` takes 1 to 64 listeners, and these are {listeners.len}. `http.listener`, `net.listener` and `net.datagramListener` make them.") }
    if settings.stopLimit < 1 || settings.stopLimit > 3600 { @served_wrong("The stopLimit of `program.Serving` can be 1 to 3600 seconds. This one is {settings.stopLimit}.") }
    @served_serve(listeners, settings.stopLimit)?
}

fn @served_wrong(problem: string) { @stop(@place(@word("")), @word(problem)) }

fn @served_own_limit(limit: int, name: string) {
    if limit != 30 { @served_wrong("The `stopLimit` is about the whole program here. Leave it out of the `{name}`, and write `program.serve([...], program.Serving \{ stopLimit: {limit} \})`.") }
}

fn @served_serve(listeners: list<program.Listener>, limit: int) fails http.CannotListen { // ASYNC: @async_is_no_server() // ASYNC: @async_end()
    let rows = @map_memory(8192)
    let count = listeners.len
    @store(rows, count)
    let workers = @http_processors(@scratch(128))
    let counts = @syscall(9, 0, count * workers * 64, 3, 33, -1, 0)
    if counts < 0 { @no_memory() }
    @store(rows + 8, counts)
    @store(rows + 24, workers)
    // A struct is its fields, one behind the other.
    for i in 0..count {
        let one = @load(@word(listeners) + 16 + i * 8)
        let row = rows + 64 + i * 64
        @store(row, @load(one))
        @store(row + 48, @load(one + 8))
        @store(row + 16, @load(one + 16))
        @store(row + 24, @load(one + 24))
        @store(row + 32, @load(one + 32))
        @store(row + 40, @load(one + 40))
        // None so far.
        @store(row + 8, -1)
    }
    @served_open(rows) catch {
        http.CannotListen { address, problem } -> {
            @served_close(rows, 0)
            fail http.CannotListen { address, problem }
        }
    }
    // Whoever has a function for it says it in its own way.
    for i in 0..count {
        let own: http.Settings = @value(@load(rows + 64 + i * 64 + 24))
        if own.ready == none { print("Listening on {@served_shown(rows + 64 + i * 64)}") }
    }
    for i in 0..count {
        let row = rows + 64 + i * 64
        let own: http.Settings = @value(@load(row + 24))
        if let ready = own.ready { ready(@served_shown(row)) }
    } // ASYNC: @async_finish()
    @store(PROGRAM + 1128, rows)
    @http_watch(@load(rows + 72), 0, http.Settings { stopLimit: limit }, @load(rows + 16))
    // The first process, once all have ended.
    @store(PROGRAM + 1128, 0)
    @call(11, rows, 8192, 0)
    @call(11, counts, count * workers * 64, 0)
}

// Before the workers are there

// Gives each listener its socket: that of the version that this one replaces, or a new one.
fn @served_open(rows: int) fails http.CannotListen {
    let count = @load(rows)
    let addresses = @scratch(count * 32)
    @fill(addresses, 0, count * 32)
    for i in 0..count {
        let row = rows + 64 + i * 64
        let text = @load(row + 48)
        if !@served_address(@load(row), text, addresses + i * 32) {
            let problem = if @load(row) == 0 { "write it like 127.0.0.1:8080" } else { "write it like 127.0.0.1:7000 or [::1]:7000" }
            fail http.CannotListen { address: @value(@copied_text(text + 16, @load(text + 8))), problem }
        }
    }
    let first = @served_given(rows, addresses)
    let shown: string = @value(@copied_text(@load(rows + 112) + 16, @load(@load(rows + 112) + 8)))
    if first < 0 { fail http.CannotListen { address: shown, problem: "a new version has to serve on all addresses of the old one, and on no others. To change that, stop the server and start it again" } }
    @store(rows + 16, first)
    for i in 0..count {
        let row = rows + 64 + i * 64
        if first == 0 { @store(row + 8, if @load(row) == 2 { @served_datagrams(row, addresses + i * 32, @load(rows + 24)) } else { @served_listen(addresses + i * 32) }) }
        let socket = @load(row + 8)
        if socket >= 0 { continue }
        let text = @load(row + 48)
        let address: string = @value(@copied_text(text + 16, @load(text + 8)))
        if socket == -98 { fail http.CannotListen { address, problem: "something else uses this port" } }
        if socket == -13 { fail http.CannotListen { address, problem: "ports below 1024 need more rights" } }
        if socket == -99 { fail http.CannotListen { address, problem: "this machine has no such address" } }
        fail http.CannotListen { address, problem: "Linux refused it, with error {-socket}" }
    }
}

// Writes the address as Linux wants it, in 28 bytes that are 0. False when it is none.
fn @served_address(kind: int, text: int, to: int): bool {
    // NET: if kind != 0 && @load(text + 8) > 0 && @load_byte(text + 16) == 91 { return @net_long_address(text, to) }
    let place = @http_address(text)
    if place < 0 { return false }
    @store_byte(to, 2)
    @store_byte(to + 2, place / 256 % 256)
    @store_byte(to + 3, place % 256)
    for i in 0..4 { @store_byte(to + 4 + i, @shift_right(place, 40 - i * 8) % 256) }
    true
}

fn @served_size(address: int): int { if @load_byte(address) == 2 { 16 } else { 28 } }

// In what segments: see @in_segments.
fn @served_segments(socket: int, address: int) {
    // ::1 is this machine as well as 127.0.0.1.
    let isOwn = @load_byte(address) == 10 && @load(address + 8) == 0 && @load(address + 16) == 72057594037927936
    @in_segments(socket, if isOwn { 127 } else if @load_byte(address) == 2 { @load_byte(address + 4) } else { 0 })
}

// As @http_listen, for both kinds of address. Below 0 is what Linux says.
fn @served_listen(address: int): int {
    // socket: a stream, not blocking, closed in programs that this one starts.
    let socket = @call(41, @load_byte(address), 526337, 0)
    if socket < 0 { return socket }
    let memory = @scratch(8)
    @store(memory, 1)
    // SO_REUSEADDR: a port that this program had a moment ago is free.
    @syscall(54, socket, 1, 2, memory, 4, 0)
    @store(memory, 0)
    // IPV6_V6ONLY is off: [::] is every address of this machine, also those with four numbers.
    if @load_byte(address) == 10 { @syscall(54, socket, 41, 26, memory, 4, 0) }
    @served_segments(socket, address)
    let bound = @call(49, socket, address, @served_size(address))
    let result = if bound < 0 { bound } else { @call(50, socket, 4096, 0) }
    if result < 0 {
        @call(3, socket, 0, 0)
        return result
    }
    socket
}

// The sockets from the program that this one is to replace, as in @http_given: for each listener that with its address, and one with the port 0 takes what is left of its
// address. Gives the number of that program, 0 when there is none, and -1 when it had other addresses.
fn @served_given(rows: int, addresses: int): int {
    let name = @word("PEP_LISTENER=")
    let mut at = @get(9) + 16 + @load(@get(9)) * 8
    while @load(at) != 0 && @equal(@load(at), name + 16, 13) == 0 { at += 8 }
    if @load(at) == 0 { return 0 }
    let from = @load(at) + 13
    let size = @find_byte(from, 0, 1048576)
    let mut place = @find_byte(from, 32, size)
    let parent = @call(110, 0, 0, 0)
    // Programs that the new one starts have the same environment, but not this parent.
    if @http_number(from, place) != parent { return 0 }
    let count = @load(rows)
    let bound = @scratch(40)
    let kind = @scratch(8)
    let mut taken = 0
    let mut isOther = false
    while place < size {
        place += 1
        let length = @find_byte(from + place, 32, size - place)
        let socket = @http_number(from + place, length)
        place += length
        @fill(bound, 0, 40)
        @store(bound + 32, 28)
        // getsockname
        if socket < 0 || @call(51, socket, bound, bound + 32) < 0 { return 0 }
        // fcntl: closed again in programs that this one starts.
        @call(72, socket, 2, 1)
        // SO_TYPE: 1 a stream, 2 datagrams. Both can have the same address.
        @store(bound + 32, 4)
        @store(kind, 0)
        @syscall(55, socket, 1, 3, kind, bound + 32, 0)
        let mut found = 0
        for isAny in 0..2 {
            for i in 0..count {
                let row = rows + 64 + i * 64
                if found != 0 || (@load(row) == 2) != (@load(kind) == 2) { continue }
                // Of datagrams there are more with the same address, also when that was one with the port 0.
                if @load(row + 8) >= 0 && (@load(row) != 2 || !@served_is_beside(@load(row + 8), bound)) { continue }
                if @load(row + 8) >= 0 || @served_is_same(addresses + i * 32, bound, isAny == 1) { found = row }
            }
        }
        if found == 0 {
            isOther = true
            continue
        }
        if @load(found + 8) < 0 { taken += 1 }
        // RELAYS: if @load(found) == 2 { // RELAYS: @relays_add(found, socket) // RELAYS: continue // RELAYS: }
        @store(found + 8, socket)
        @served_segments(socket, bound)
    }
    if isOther || taken != count { return -1 }
    // prctl: it ends with the one that watches over it.
    @call(157, 1, 15, 0)
    parent
}

fn @served_is_same(wanted: int, bound: int, isAny: bool): bool {
    let hasPort = @load_byte(wanted + 2) != 0 || @load_byte(wanted + 3) != 0
    if hasPort == isAny { return false }
    @load_byte(wanted) == @load_byte(bound) && (isAny || @equal(wanted + 2, bound + 2, 2) == 1) && @equal(wanted + 4, bound + 4, 24) == 1
}

// Whether this socket has the same address as the other one.
fn @served_is_beside(socket: int, bound: int): bool {
    let own = @scratch(40)
    @fill(own, 0, 40)
    @store(own + 32, 28)
    // getsockname
    @call(51, socket, own, own + 32)
    @equal(own, bound, 28) == 1
}

// A socket for each worker. Without relays.pep there is no such listener.
fn @served_datagrams(row: int, address: int, workers: int): int {
    let mut first = -1
    // RELAYS: first = @relays_open(row, address, workers)
    first
}

// Closes those that are open, from this one on.
fn @served_close(rows: int, from: int) { // RELAYS: @relays_each(rows, 0)
    for i in from..@load(rows) { if @load(rows + 72 + i * 64) >= 0 { @call(3, @load(rows + 72 + i * 64), 0, 0) } }
}

// Where it can be reached, with the port that Linux has taken for a 0.
fn @served_shown(row: int): string {
    let memory = @scratch(40)
    @store(memory + 32, 28)
    // getsockname
    @call(51, @load(row + 8), memory, memory + 32)
    let address: string = @value(@load(row + 48))
    (if @load(row) == 0 { "http://" } else { "" }) + address.slice(0, address.lastIndexOf(":") ?? 0) + ":{@load_byte(memory + 2) * 256 + @load_byte(memory + 3)}"
}

// The process that watches: see watch.pep, which does this for the first one itself.

fn @served_shut() {
    let rows = @load(PROGRAM + 1128)
    if rows != 0 { @served_close(rows, 1) }
}

// In the process that becomes the new version: the sockets stay open there.
fn @served_hand_over() {
    let rows = @load(PROGRAM + 1128)
    if rows != 0 { for i in 1..@load(rows) { @call(72, @load(rows + 72 + i * 64), 2, 0) } } // RELAYS: if rows != 0 { @relays_each(rows, 1) }
}

fn @served_named(parent: int): int {
    let rows = @load(PROGRAM + 1128)
    let mut said = "PEP_LISTENER={parent}"
    for i in 0..@load(rows) {
        said += " {@load(rows + 72 + i * 64)}"
        let files = @load(rows + 120 + i * 64)
        if files != 0 { for j in 1..@load(files) { said += " {@load(files + 8 + j * 8)}" } }
    }
    let given = @scratch(said.len + 1)
    @store_byte(given + said.len, 0)
    @copy(given, @word(said) + 16, said.len)
    given
}

// A worker. As @http_work, for all listeners.

fn @served_work(limit: int, signals: int, number: int, workers: int, parent: int) {
    let rows = @load(PROGRAM + 1128)
    let count = @load(rows)
    let epoll = @call(291, 524288, 0, 0)
    if epoll < 0 || signals < 0 {
        print("A worker cannot start: Linux gives it no file to wait with. Too many files may be open.")
        @flush()
        @call(231, 1, 0, 0)
    }
    @set(40, epoll)
    @set(41, @map_memory(8388608))
    @set(42, @map_memory(262144))
    // MISTAKE: @set(33, @map_memory(4096))
    // FILES: @set(35, 1) // STREAM: @set(35, 1)
    // BODIES: @set(27, @map_memory(524288))
    let owners = @map_memory(524288)
    let events = @map_memory(8192)
    let all = @map_memory(4096)
    for i in 0..count {
        let row = rows + 64 + i * 64
        let s = @map_memory(8192)
        @store(all + i * 8, s)
        @store(s, epoll)
        // Nobody comes to a socket for datagrams.
        @store(s + 8, if @load(row) == 2 { -1 } else { @load(row + 8) })
        @store(s + 16, @load(row + 16))
        @store(s + 24, events)
        @store(s + 32, @map_memory(1114112))
        @store(s + 40, @map_memory(4294967296))
        @store(s + 56, @get(41))
        @store(s + 104, signals)
        @store(s + 144, @load(rows + 8) + i * workers * 64)
        @store(s + 152, number)
        @store(s + 160, workers)
        @store(s + 480, parent)
        @store(s + 504, limit)
        @store(s + 2472, owners)
        @store(s + 2480, @load(row))
        @store(s + 2488, @load(row + 32))
        @store(s + 2496, @load(row + 40)) // TALKS: @store(s + 2528, @net_files())
        // What a connection that is closing still sends is read as that of a request.
        @store(s + 136, 1114112 + 131072)
        if @load(row) == 0 { @served_http(s, @value(@load(row + 24))) }
        // The one before it may have ended with some.
        @http_count(s, 0)
        if @load(row) != 2 {
            @served_owns(s, @load(s + 8))
            @store(@http_connection(s, @load(s + 8)), 3)
            @http_accepting(s, 1)
        } // RELAYS: if @load(row) == 2 { @relays_begin(row, number, workers) }
        @http_tick(s)
    }
    // What is there once is in the first.
    let first = @load(all)
    @store(first + 2512, all)
    @store(first + 2520, count)
    @http_events(first, 1, signals, 1)
    @set(60, 0)
    while true {
        let mut time = if @get(57) != 0 || @load(first + 184) != 0 { 0 } else { 1000 }
        for i in 0..count {
            let s = @load(all + i * 8) // STREAM: if @load(s + 2304) != 0 { @stream_flush(s) }
            if @load(s + 128) != 0 { @http_write_log(s) }
            if @load(s + 168) != 0 { time = time.min(1) }
            if @load(s + 96) == 1 { time = time.min(if @load(s + 488) != 0 { 5 } else { 100 }) }
        }
        @flush() // ASYNC: time = @limit_wait(time)
        let came = @syscall(232, epoll, events, 256, time, 0, 0)
        for i in 0..count {
            let s = @load(all + i * 8)
            @http_tick(s)
            @store(s + 376, 0)
            if @load(s + 168) != 0 && @load(s + 96) == 0 && @http_microseconds(s) >= @load(s + 168) {
                // The other workers had their chance.
                @store(s + 168, 0)
                @store(s + 176, 1)
                @http_accepting(s, 1)
            }
        }
        for i in 0..came {
            let event = events + i * 12
            let socket = @load(event + 4)
            if socket == signals {
                @http_stop(first) // STOPPING: if @load(first + 96) == 1 && @get(23) == 0 { @http_wake(first) }
                continue
            }
            let kind = @load(@http_connection(first, socket))
            if kind == 2 { // WAIT: if @shared_is_bell(socket) { @shared_ring() }
                @http_waited(first, socket)
                continue
            }
            // DATAGRAMS: if kind == 4 {
            // DATAGRAMS: @http_ready(first, socket, @and(@load(event), 4294967295))
            // DATAGRAMS: continue
            // DATAGRAMS: }
            let s = @load(owners + socket * 8)
            if kind == 3 { @http_accept(s, 1 + came / 16) } else if s != 0 { @http_ready(s, socket, @and(@load(event), 4294967295)) }
        }
        // Tasks that others have made ready, as in @http_work.
        let mut next = @get(57)
        @set(57, 0)
        while next != 0 {
            let task = next
            next = @load(task + 128)
            @http_resume(first, task, 1)
        } // ASYNC: if @limit_is_due() { @http_limits(first) }
        if @load(first + 184) != 0 { @http_rest_task(first) }
        if @load(first + 96) == 1 && @served_is_over(first) {
            // BODIES: for socket in 0..65536 { if @load(owners + socket * 8) != 0 { @bodies_left(@load(owners + socket * 8), socket) } }
            // BODIES: for i in 0..count { @bodies_stop(@load(all + i * 8)) }
            for i in 0..count { if @load(@load(all + i * 8) + 128) != 0 { @http_write_log(@load(all + i * 8)) } }
            return
        }
    }
}

// What the settings of http.Settings are in the state, as at the start of @http_work.
fn @served_http(s: int, settings: http.Settings) {
    @store(s + 112, settings.bodyLimit)
    @store(s + 136, settings.bodyLimit + 131072) // BODIES: @bodies_start(s, settings)
    if settings.log { @store(s + 120, @map_memory(4096)) }
    @http_name_bytes(s + 2048)
    // STREAM: if settings.ended != none { @store(s + 2328, @word(settings)) } // ENDED: @store(s + 2336, @map_memory(524288))
    if settings.problem != none {
        @store(s + 400, @word(settings))
        @store(s + 408, @task_take())
    }
}

// The connection with this number is one of this listener.
fn @served_owns(s: int, socket: int) { if @load(s + 2472) != 0 { @store(@load(s + 2472) + socket * 8, s) } }

fn @served_has(s: int, socket: int): bool { @load(s + 2472) == 0 || @load(@load(s + 2472) + socket * 8) == s }

// A task goes on with the state of its own listener, whoever has woken it. True when that was another one, and it is done.
fn @served_elsewhere(s: int, task: int, reason: int): bool {
    let own = @load(task + 1120)
    if own == 0 || own == s || @load(s + 2472) == 0 { return false }
    @http_resume(own, task, reason)
    true
}

// The first one was told to stop, and this tells the others.
fn @served_stop(first: int, signal: int) {
    if @load(first + 2512) == 0 { return }
    let all = @load(first + 2512)
    // One end of the time for all: see @served_is_over.
    @store(first + 2504, @load(first + 496))
    for i in 0..@load(first + 2520) {
        let s = @load(all + i * 8)
        @store(s + 96, 1)
        @store(s + 168, 0)
        @store(s + 496, 9223372036854775807)
        @store(s + 488, @load(first + 488))
    }
    for i in 1..@load(first + 2520) {
        let s = @load(all + i * 8)
        if signal == 10 { @http_leave(s) } else { @http_drop_new(s) }
    }
}

// While it stops, in every round: whether nothing is left to do, or no time.
fn @served_is_over(first: int): bool {
    if @http_microseconds(first) >= @load(first + 2504) {
        print("The time to stop is over, and not all requests and connections were finished.")
        return true
    }
    let mut isOver = true
    for i in 0..@load(first + 2520) { if !@http_is_over(@load(@load(first + 2512) + i * 8)) { isOver = false } }
    isOver
}
