// The process that watches over the workers of http.serve, and how a new version of the program takes its place.
//
// USR2 tells it to start the program once more, from its file as that is now. The new one gets the socket that listens, so
// nothing that waits there is lost, and says with USR1 that it serves. Only then the old workers get USR1 and go. The new
// program is watched over like a worker, so the server keeps its number, and later versions take over in the same way.
//
// Workers, and a program that was started like this, only do what the one above them says: USR1 when others take over, and
// USR2 to stop. Ctrl+C and systemd may send their signals to all of them, and each would count twice. But Linux sends them
// a TERM when the one above them is gone, and then they listen to that.
//
// Its memory, by the place in bytes: 0 to 511 for calls of Linux, 512 the program that serves in place of its own workers, or
// 0, 520 the one that is starting, or 0, 528 whether it stops, 536 when its own workers are out of time, or 0, 544 whether
// another program has taken over, 552 the status that one ended with, 560 which signals were held back before, 568 how
// many workers of its own there are. From 1024 on are the numbers of those, and then of up to 64 programs, or 0.

fn @http_watch(listener: int, handle: int, settings: http.Settings, first: int) {
    let memory = @map_memory(65536)
    let count = @http_processors(memory)
    @store(memory + 568, count)
    // rt_sigaction: when nobody reads the log any more, as a pipe whose reader has ended, that shall end no worker and not this one.
    // The lines are lost then, and the server answers on.
    @store(memory, 1)
    // What was asked about the processors is still there.
    @fill(memory + 8, 0, 24)
    @syscall(13, 13, memory, 0, 8, 0, 0)
    // HUP, INT, USR1, USR2, TERM and CHLD come through a file from now on, and end nothing by themselves.
    @store(memory, 84483)
    @syscall(14, 0, memory, memory + 560, 8, 0, 0)
    let signals = @syscall(289, -1, memory, 8, 526336, 0, 0)
    // Without it nothing could stop this server.
    if signals < 0 { @stop(@place(@word("")), @word("The server cannot start: Linux gives it no file for its signals. Too many files may be open.")) }
    // Shared, so that each worker can tell how many connections the others have.
    let counts = @syscall(9, 0, count * 64, 3, 33, -1, 0)
    if counts < 0 { @no_memory() }
    @flush()
    for i in 0..count {
        let id = @http_worker(listener, handle, settings, memory, counts, i, count)
        if id == 0 {
            // Better none than fewer than asked for, which nobody would notice.
            @http_tell_workers(memory, 9)
            @stop(@place(@word("")), @word("The server cannot start: Linux gives it no process for a worker."))
        }
        @store(memory + 1024 + i * 8, id)
    }
    // kill
    if first != 0 { @call(62, first, 10, 0) }
    while @load(memory + 528) == 0 || @http_has_others(memory) {
        // poll
        @store(memory, signals + 4294967296)
        @call(7, memory, 1, if @load(memory + 536) == 0 { -1 } else { 1000 })
        if @load(memory + 536) != 0 && @http_seconds(memory) > @load(memory + 536) {
            // One that had its time and some more is in the middle of something that does not end.
            @store(memory + 536, 0)
            @http_tell_workers(memory, 9)
        }
        if @call(0, signals, memory + 256, 128) != 128 { continue }
        let signal = @and(@load(memory + 256), 4294967295)
        let sender = @and(@load(memory + 268), 4294967295)
        if signal == 17 {
            @http_after_end(listener, handle, settings, memory, counts)
        } else if signal == 10 && sender == @load(memory + 520) {
            @http_change_over(memory, settings.stopLimit)
        } else if first != 0 && sender == first && (signal == 10 || signal == 12) {
            @http_end_all(listener, memory, settings.stopLimit, signal)
        } else if signal == 10 || (first != 0 && @call(110, 0, 0, 0) == first) {
            // From somebody who has nothing to say here.
            continue
        } else if signal == 12 {
            if @load(memory + 528) == 0 { @http_start_new(listener, memory) }
        } else {
            @http_end_all(listener, memory, settings.stopLimit, 12)
        }
    }
    // What the script does after http.serve is up to the version that serves last.
    if @load(memory + 544) == 1 {
        @flush() // PROCESSES: @processes_end() // JOIN: @shared_part_with()
        @call(231, @load(memory + 552), 0, 0)
    }
}

fn @http_seconds(memory: int): int {
    @call(228, 1, memory, 0)
    @load(memory)
}

fn @http_has_others(memory: int): bool {
    for i in 0..@load(memory + 568) + 64 { if @load(memory + 1024 + i * 8) != 0 { return true } }
    false
}

fn @http_tell_workers(memory: int, signal: int) {
    for i in 0..@load(memory + 568) {
        let id = @load(memory + 1024 + i * 8)
        if id > 1 { @call(62, id, signal, 0) }
    }
}

// Some processes ended.
fn @http_after_end(listener: int, handle: int, settings: http.Settings, memory: int, counts: int) {
    let count = @load(memory + 568)
    while true {
        // wait4, without waiting
        @store(memory, 0)
        let ended = @syscall(61, -1, memory, 1, 0, 0, 0)
        if ended < 1 { return }
        let how = @load(memory) % 65536 // PROCESSES: @process_reaped(ended, how)
        for i in 0..count + 64 {
            let place = memory + 1024 + i * 8
            if @load(place) != ended { continue }
            @store(place, 0)
            if i < count && @load(memory + 528) == 0 && @load(memory + 544) == 0 {
                print("A worker ended by itself, and another takes its place.")
                @flush()
                // Not at once, or one that cannot start would keep a processor busy.
                @store(memory, 0)
                @store(memory + 8, 100000000)
                @call(35, memory, 0, 0)
                let mut again = @http_worker(listener, handle, settings, memory, counts, i, count)
                let mut tries = 0
                // Linux may have no process just now. It waits for up to 5 seconds, and what came as a signal is still there afterwards.
                while again == 0 && tries < 50 {
                    @store(memory, 0)
                    @store(memory + 8, 100000000)
                    @call(35, memory, 0, 0)
                    again = @http_worker(listener, handle, settings, memory, counts, i, count)
                    tries += 1
                }
                if again == 0 {
                    print("Linux gives no process for another worker, so the server goes on with one less.")
                    @flush()
                }
                @store(place, again)
            }
        }
        if ended == @load(memory + 520) {
            @store(memory + 520, 0)
            if @load(memory + 528) == 0 {
                print("The new version ended before it served anything, so the old one goes on.")
                @flush()
            }
        } else if ended == @load(memory + 512) {
            // As shells say it when a signal ended it.
            @store(memory + 552, if how % 128 != 0 { 128 + how % 128 } else { how / 256 })
            @store(memory + 512, 0)
            // There is nobody left who serves, so whoever started all this should know.
            if @load(memory + 528) == 0 { @http_end_all(listener, memory, settings.stopLimit, 12) }
        }
    }
}

// The new version serves, so the old one can go, with what its script has started: the new script has its own, and what stands behind http.serve never runs here.
fn @http_change_over(memory: int, limit: int) {
    let old = @load(memory + 512)
    @store(memory + 512, @load(memory + 520))
    @store(memory + 520, 0)
    // It does not serve for long when all stop already.
    if @load(memory + 528) == 1 { return }
    if @load(memory + 544) == 1 { @call(62, old, 10, 0) } else {
        @http_tell_workers(memory, 10)
        @store(memory + 536, @http_seconds(memory) + limit + 3) // PROCESSES: @processes_end()
    }
    @store(memory + 544, 1)
}

// All stop: USR2 when the server ends, and USR1 when another program takes over. The second time it is at once.
fn @http_end_all(listener: int, memory: int, limit: int, signal: int) {
    let count = @load(memory + 568)
    if @load(memory + 528) == 1 {
        @http_tell_workers(memory, 9)
        for i in count..count + 64 { if @load(memory + 1024 + i * 8) != 0 { @call(62, @load(memory + 1024 + i * 8), 12, 0) } }
        return
    }
    @store(memory + 528, 1) // STOPPING: @set(23, 1)
    if signal == 10 { @store(memory + 544, 1) }
    @http_tell_workers(memory, signal)
    if @load(memory + 512) != 0 { @call(62, @load(memory + 512), 12, 0) }
    if @load(memory + 520) != 0 { @call(62, @load(memory + 520), 12, 0) }
    if @load(memory + 536) == 0 { @store(memory + 536, @http_seconds(memory) + limit + 3) }
    @call(3, listener, 0, 0) // SERVED: @served_shut()
}

// Starts the program from its file, with the arguments and the environment that this one had.
fn @http_start_new(listener: int, memory: int) {
    // One that has not come far enough yet is an older version.
    if @load(memory + 520) != 0 { @call(62, @load(memory + 520), 9, 0) }
    @store(memory + 520, 0)
    let start = memory + 1024 + @load(memory + 568) * 8
    let mut place = 0
    for i in 0..64 { if @load(start + i * 8) == 0 { place = start + i * 8 } }
    if place == 0 {
        print("Too many old versions still work, so no new one starts.")
        @flush()
        return
    }
    let parent = @call(39, 0, 0, 0)
    let id = @call(57, 0, 0, 0)
    if id > 0 {
        @store(place, id)
        @store(memory + 520, id)
    }
    if id != 0 { return }
    // prctl: it ends with the one that watches.
    @call(157, 1, 15, 0)
    if @call(110, 0, 0, 0) != parent { @call(231, 1, 0, 0) }
    // fcntl: the socket stays open in the new program.
    @call(72, listener, 2, 0) // SERVED: @served_hand_over()
    @syscall(14, 2, memory + 560, 0, 8, 0, 0)
    let first = @get(9) + 16 + @load(@get(9)) * 8
    let mut count = 0
    while @load(first + count * 8) != 0 { count += 1 }
    let around = @scratch(count * 8 + 16)
    let said = @word("PEP_LISTENER={parent} {listener}")
    let given = @scratch(80)
    @fill(given, 0, 80)
    @copy(given, said + 16, @load(said + 8))
    @store(around, given) // SERVED: if @load(PROGRAM + 1128) != 0 { @store(around, @served_named(parent)) }
    @copy(around + 8, first, count * 8 + 8)
    // Behind the environment Linux says more in pairs: 31 is the path that this program was started with.
    let mut at = first + count * 8 + 8
    while @load(at) != 0 && @load(at) != 31 { at += 16 }
    let path = @load(at + 8)
    // execve, which comes back only when it did not work.
    let problem = @call(59, path, @get(9) + 8, around)
    let name: string = @value(@copied_text(path, @find_byte(path, 0, 4096)))
    print("Linux does not start {name}, with error {-problem}.")
    @flush()
    @call(231, 1, 0, 0)
}

// The socket that listens, from the program that this one is to replace. 0 when nobody gave one, and -1 when it is for
// another address.
fn @http_given(place: int): int {
    let name = @word("PEP_LISTENER=")
    let mut at = @get(9) + 16 + @load(@get(9)) * 8
    while @load(at) != 0 && @equal(@load(at), name + 16, 13) == 0 { at += 8 }
    if @load(at) == 0 { return 0 }
    let from = @load(at) + 13
    let size = @find_byte(from, 0, 64)
    let space = @find_byte(from, 32, size)
    // Programs that the new one starts have the same environment, but not this parent.
    if @http_number(from, space) != @call(110, 0, 0, 0) { return 0 }
    // The old one has several listeners: see served.pep.
    if space + 1 + @find_byte(from + space + 1, 32, size - space - 1) < size { return -1 }
    let listener = @http_number(from + space + 1, size - space - 1)
    let memory = @scratch(32)
    @store(memory + 16, 16)
    // getsockname
    if listener < 0 || @call(51, listener, memory, memory + 16) < 0 { return 0 }
    // The port comes first there, and then the address.
    let mut bound = 0
    for i in [4, 5, 6, 7, 2, 3] { bound = bound * 256 + @load_byte(memory + i) }
    // One that takes any port goes on with that.
    if bound != place && (place % 65536 != 0 || bound / 65536 != place / 65536) { return -1 }
    // fcntl: closed again in programs that this one starts.
    @call(72, listener, 2, 1)
    @call(157, 1, 15, 0)
    listener
}
