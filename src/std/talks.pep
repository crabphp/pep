// Connections that a program takes and speaks on itself: net.serve and net.listener. A program gets this file when it names one of them.
//
// Each connection is a task, as a request is, whose function gets a net.Connection. That is one of net.pep, so all that is there works on it, and waits, fails and ends
// in the same way. It belongs to its task and is closed when that is over. What is different: nothing of it ever goes over TLS, so it has no scratch memory of its own, the program
// says "the client" where it would say "the server", and it is told once that the server stops.
//
// How the workers get their connections, stop and give way to a new version is in served.pep and http.pep: here is only what is not about HTTP there. When a connection is closed, the socket
// goes to the server for the moment that this can take: as after the last answer of HTTP, what the client still sends is read and thrown away for up to two seconds, since Linux would else
// take from it what is on its way there. So it counts among those of the worker until it is really closed.
//
// In the memory of a connection, see net.pep: 152 the state of the server, 200 until when its client can speak first although the server stops, in milliseconds.
//
// What follows TALKS in a comment of a library file is a line of its own in a program with this file: see Library.php.

// `connections` is how many a worker has at the same time, if there are files for them: see @talk_has_files. More wait in Linux until one of these is closed, or another worker takes them. `seconds` is what each call for a connection
// may take, unless it says another number. `ready` gets the address, such as `127.0.0.1:7000`, once clients can connect. `stopLimit` is how many seconds the functions have when the server stops.
struct net.Settings { connections: int = 1000, seconds: int = 30, stopLimit: int = 30, ready: (fn(string))? = none }

// Takes connections and calls `work` with each, until it is told to stop, with Ctrl+C or a TERM signal.
fn net.serve(address: string, work: fn(net.Connection), settings: net.Settings = net.Settings {}) fails http.CannotListen {
    if settings.stopLimit < 1 || settings.stopLimit > 3600 { @net_stop("The stopLimit of `net.Settings` can be 1 to 3600 seconds. This one is {settings.stopLimit}.") }
    @served_serve([@talk_listener(address, work, settings)], settings.stopLimit)?
}

// The same as one of several, for program.serve. The `stopLimit` is that of program.Serving.
fn net.listener(address: string, work: fn(net.Connection), settings: net.Settings = net.Settings {}): program.Listener {
    @served_own_limit(settings.stopLimit, "net.Settings")
    @talk_listener(address, work, settings)
}

fn @talk_listener(address: string, work: fn(net.Connection), settings: net.Settings): program.Listener {
    if settings.connections < 1 || settings.connections > 30000 { @net_stop("The `connections` of `net.Settings` can be 1 to 30000 for each worker. This was {settings.connections}.") }
    @net_time(settings.seconds, "net.Settings")
    program.Listener { kind: 1, address, work: @value(@word(work)), settings: http.Settings { ready: settings.ready }, connections: settings.connections, seconds: settings.seconds }
}

// `[::1]:7000`, as in @served_address.
fn @talk_address(text: int, to: int): bool {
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

// Taking

// As many as it may have, unless it stops: then it takes those that are there already.
fn @talk_is_full(s: int): bool { @load(s + 2488) != 0 && @load(s + 96) == 0 && (@load(s + 64) >= @load(s + 2488) || !@talk_has_files(s)) }

// Whether less than three quarters of the files that this process may have are open. The rest is for requests, the database and what the functions open. Linux always gives the lowest number
// that is free, so one more file tells.
fn @talk_has_files(s: int): bool {
    // dup
    let next = @call(32, @load(s), 0, 0)
    if next < 0 { return false }
    @call(3, next, 0, 0)
    next < @load(s + 2528)
}

// How many of them connections may take, out of /proc/self/limits, or of the usual 1024.
fn @talk_files(): int {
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

// The next connection that waits, whose function starts at once, or an error of Linux. In place of @http_take.
fn @talk_take(s: int): int {
    let task = @task_take()
    // As when there are no files: it takes none until the next second.
    if task == 0 { return -24 }
    let memory = s + 1024
    @fill(memory, 0, 40)
    @store(memory + 32, 28)
    // accept4: not blocking, closed in programs that this one starts. It writes who it is, in 16 or 28 bytes.
    let socket = @syscall(288, @load(s + 8), memory, memory + 32, 526336, 0, 0)
    // From Linux and not with @map_memory, which would end the worker when there is none.
    let n = if socket < 0 { socket } else if socket > 65535 { -24 } else { @syscall(9, 0, 2105344, 3, 16418, -1, 0) }
    if n < 0 {
        if socket >= 0 { @call(3, socket, 0, 0) }
        @task_give(task)
        return n
    }
    @copy(n + 160, memory, 28)
    @store(memory, 1)
    // TCP_NODELAY: what is sent goes out, and never waits for more.
    @syscall(54, socket, 6, 1, memory, 4, 0)
    let mark = @get(0)
    @watch(socket)
    @set(0, mark)
    @served_owns(s, socket)
    if socket > @load(s + 80) { @store(s + 80, socket) }
    @http_count(s, 1)
    @store(PROGRAM + 968, @load(PROGRAM + 968) + 1)
    @store(n + 8, @load(PROGRAM + 968))
    @store(n + 40, @load(s + 2496))
    @store(n + 136, 2105344)
    @store(n + 152, s)
    @store(n + 200, @client_clock() + 500)
    @store(n + 1024, socket + 1)
    @store(n + 1024 + 248, 2)
    @store(task + 136, socket)
    @store(task + 200, 0)
    @store(task + 208, 1)
    @store(task + 960, n)
    @store(task + 1120, s)
    if @task_begin(task, @code(@talk_answer), n) != 2 { @http_give(s, task) }
    socket
}

// The task of a connection.
fn @talk_answer(n: int) {
    let task = @get(46)
    let s = @load(n + 152)
    // What a request has in these words must not be that of the one before.
    let request = http.Request { method: "", path: "" }
    @store(task + 216, 0)
    @store(task + 232, @word(request))
    @store(task + 240, @http_microseconds(s))
    // STREAM: @store(task + 424, 0) // STREAM: @store(task + 448, 0) // OPEN: @store(task + 472, 0) // ENDED: @store(task + 248, 0)
    // STOPPING: @store(task + 368, 0)
    // MISTAKE: @store(task + 416, 0)
    // CAUSE: @store(task + 160, 0)
    let id = @load(n + 8)
    let isRight = @guarded(@code(@talk_work), n) == 1
    // After a mistake nobody goes on with it, and pieces of its work that still wait for the client hear that at once. It may be closed already.
    let left = if isRight { 0 } else { @net_find(id) }
    if left != 0 && @load(left + 1024) != 0 { @call(48, @load(left + 1024) - 1, 2, 0) }
    // What goes wrong from here on is no mistake of the last line that called the library.
    @set(60, 0)
    @task_settle() // ASYNC: @async_settle(isRight) // HOLDS PROCESSES: @processes_over(task)
    // HOLDS: @http_held_over(task, isRight)
}

fn @talk_work(n: int): int {
    let work: fn(net.Connection) = @value(@load(@load(n + 152) + 16))
    work(net.Connection { id: @load(n + 8) })
    1
}

// Whether what runs is the function of a connection, or a piece of its work.
fn @talk_is_one(): bool {
    let task = @net_root()
    task != @get(45) && @load(task + 1120) != 0 && @load(@load(task + 1120) + 2480) == 1
}

// Waiting

// Before a wait for the client: whether to come back instead, as the server stops. Once for each connection. One that has come just now may still say what it wants.
fn @talk_stops(c: int): bool {
    if @load(c + 248) != 2 || @get(23) == 0 { return false }
    let n = c - 1024
    if @load(n + 192) == 1 { return false }
    if @client_clock() < @load(n + 200) {
        // The end of this wait says the same.
        @store(c + 8, @load(c + 8).min(@load(n + 200)))
        return false
    }
    @store(n + 192, 1)
    @link_wrong(c, 9, @word(""))
    true
}

// Right before and after a wait for the client.
fn @talk_rests(c: int, isWaiting: int) {
    if @load(c + 248) != 2 { return }
    // As in time.sleep: @http_wake goes on with it when the server stops.
    @store(@get(46) + 376, isWaiting)
}

// The end

// Hands the socket to the server, which closes it.
fn @talk_close(n: int) {
    let c = n + 1024
    if @load(c) == 0 { return }
    let s = @load(n + 152)
    let socket = @load(c) - 1
    @store(c, 0)
    @unwatch(socket)
    let k = @http_connection(s, socket)
    @store(k, 1)
    if @load(n + 224) == 1 {
        // It is broken, or its client took nothing any more.
        @http_close(s, socket)
        return
    }
    @store(k + 56, 1)
    @http_sent(s, k, socket)
    if @load(k) == 1 { @http_events(s, 3, socket, 1) }
}
