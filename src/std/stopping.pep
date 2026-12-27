// A program that hears that it should stop. A program gets this file when it names program.stopping.
//
// Words of the runtime: 23 whether it was told, 24 a file of Linux that can be read from then on, which wakes whoever sleeps,
// 25 some memory for the function that Linux calls. A task has at 368 whether it has asked and was told no (1) or
// knows already (2), and at 376 whether it is in time.sleep or shared.wait. The second of these comes back early also when nobody has asked yet.
//
// What follows STOPPING in a comment of a library file is a line of its own in a program with this file.

// Whether TERM, INT (Ctrl+C) or HUP came. In a request: whether the server stops, or a new version takes over.
fn program.stopping(): bool {
    let isStopping = @get(23) != 0
    @store(@get(46) + 368, if isStopping { 2 } else { 1 })
    isStopping
}

// At the start of the script and of each test.
fn @stopping_start() {
    let memory = @map_memory(69632)
    @store(memory + 128, 1)
    @set(25, memory)
    // eventfd2: never waiting, and closed in programs that this one starts.
    let file = @call(290, 0, 526336, 0)
    if file < 0 { @stop(@word(""), @word("Linux gives no more files.")) }
    @set(24, file)
    // sigaltstack: that of a task is no place for what Linux puts there.
    @store(memory, memory + 4096)
    @store(memory + 16, 65536)
    @call(131, memory, 0, 0)
    @stopping_hear(memory, 1)
    @stopping_hear(memory, 2)
    @stopping_hear(memory, 15)
    @fill(memory, 0, 64)
}

fn @stopping_hear(memory: int, signal: int) {
    // rt_sigaction: the function, on the other stack, going on with most calls of Linux; how it comes back; the other two wait.
    @store(memory, @code(@stopping_told))
    @store(memory + 8, 469762048)
    @store(memory + 16, @signal_end())
    @store(memory + 24, 16387)
    @syscall(13, signal, memory, memory + 32, 8, 0, 0)
    // Whoever started this program with nohup or in the background did not want it to hear that.
    if @load(memory + 32) == 1 { @syscall(13, signal, memory + 32, 0, 8, 0, 0) }
}

// Linux calls this in the middle of anything, so it touches nothing that others use. From now on each of them ends the program.
fn @stopping_told(signal: int) {
    @set(23, 1)
    let memory = @get(25)
    @syscall(13, 1, memory, 0, 8, 0, 0)
    @syscall(13, 2, memory, 0, 8, 0, 0)
    @syscall(13, 15, memory, 0, 8, 0, 0)
    @syscall(1, @get(24), memory + 128, 8, 0, 0, 0)
}

// Whether time.sleep comes back early. That is only one of each task that has asked: the one that it is in when the signal comes, or
// else the next one, as the signal can come right after it has asked. All others are meant, and take as long as they say.
fn @stopping_is_new(): bool {
    let task = @get(46)
    let isNew = @get(23) != 0 && @load(task + 368) == 1
    if isNew { @store(task + 368, 2) }
    isNew
}

// time.sleep of a script that has no loop. False when the signal is nothing to it.
fn @stopping_sleep(time: int): bool {
    if @load(@get(46) + 368) != 1 { return false }
    let asked = @scratch(8)
    @store(asked, @get(24) + 4294967296)
    // ppoll, with nanoseconds. It ends with the time, with the signal or when that came just before.
    while @syscall(271, asked, 1, time, 0, 8, 0) == -4 && @get(23) == 0 { }
    if @get(23) != 0 { @store(@get(46) + 368, 2) }
    true
}
