// Waiting until a number of shared.pep changes, whichever process changes it: shared.wait.
//
// A set of counters has behind its lock 16 bytes with a bit for each process that has somebody who waits for one of them, and at 24 how often one was
// changed. Whoever changes a number rings at each of those processes and takes the bits away, all of it with the lock: a byte for a socket that the loop of that
// process looks at like any other. That one goes through its own waiting tasks, and those whose set was changed since they looked do so again. So a task that
// waits costs nothing, a change that nobody waits for costs a look at two words, and one with many who wait costs one call of Linux for each process.
//
// The socket has a name that all processes with this memory know: `pep`, 16 bytes by chance and the number of the bit. A process takes the first name that is free
// when it waits for the first time, and Linux gives it back when that ends. So nothing has to be made before the workers are there, and nothing is
// left of one that was killed. Another user of the machine may see the name and ring too, but then they only look.
//
// One that is killed after it has changed the number and before it has rung at all of them has left their bits, so the next change wakes them, or the end of the time.
//
// What follows WAIT in a comment of a library file is a line of its own in a program with this file, and a comment with ASYNC WAIT only when it has
// async.pep as well: see Library.php.
//
// Of the page in word 13: 176 the socket to ring with, 184 one more than that of this process, or 0, 192 word 59 when it was made, 200 its number, 208 the tasks that wait,
// 32 bytes for each: [task][set][how often that was changed], and 216 how many those are, 248 the chance in the name, 264 how long the number that was
// just read is kept, 240 how often its set was changed, 272 a name for Linux, 392 to 431 for its calls. A task has at 1040 its place among those that wait, + 1, or 0.

// Waits until the number of this key, or the newest id of this channel, is another one than `seen`, for so many seconds at most, and gives what it is then.
fn shared.wait(key: string, seen: int, seconds: int): int {
    if seconds < 0 || seconds > 86400 { @stop(@place(@word("")), @word("shared.wait takes 0 to 86400 seconds, which is a day. This was {seconds}.")) }
    let page = @get(13)
    let first = @shared_hash(@word(key), page + 64)
    let second = @shared_hash(@word(key), page + 80)
    let set = @shared_set(page, first)
    let end = @shared_clock(page) + seconds * 1000
    while true {
        let bell = @shared_bell(page)
        let number = @shared_look(page, set, first, second, seen, bell)
        if number != seen { return number } // ATTEMPT: if @limit_first(end) != end { @limit_look() }
        // STOPPING: if @get(23) != 0 && @load(@get(46) + 368) != 2 {
        // STOPPING: @store_shared(@get(46) + 368, 2)
        // STOPPING: return number
        // STOPPING: }
        let mut left = end - @shared_clock(page)
        if left <= 0 { return number }
        // It is another one as well when it is forgotten.
        if @load_shared(page + 264) > 0 { left = left.min(@load_shared(page + 264)) }
        // Without a socket, as when there are no files left, it looks once a second.
        if bell < 0 { left = left.min(1000) }
        // STREAM MYSQL: @stream_lend()
        if @get(46) == @get(45) { @shared_poll(page, left) } else { // ASYNC: @limit_arm(@limit_first(@shared_clock(page) + left))
            @shared_rest(page, set, bell, (left + 999) / 1000)
        }
    }
}

fn @shared_clock(page: int): int {
    @call(228, 1, page + 416, 0)
    @load_shared(page + 416) * 1000 + @load_shared(page + 424) / 1000000
}

fn @shared_sender(page: int) {
    // socket: AF_UNIX for single messages, never waiting, closed in programs that this one starts.
    let socket = @call(41, 1, 526338, 0)
    if socket < 0 { @stop(@word(""), @word("Linux gives no more files.")) }
    @store_shared(page + 176, socket)
    @call(318, page + 248, 16, 0)
}

// The name with this number, 24 bytes of it. A 0 in front makes it one that is no file.
fn @shared_name(page: int, number: int): int {
    let name = page + 272
    @store_shared(name, 123580973056001)
    @copy(name + 6, page + 248, 16)
    @store_byte_shared(name + 22, number)
    @store_byte_shared(name + 23, 0)
    name
}

// The number of this process, or -1. One that was made out of another has the socket of that, which is none of its own.
fn @shared_bell(page: int): int {
    if @load_shared(page + 184) != 0 && @load_shared(page + 192) == @get(59) { return @load_shared(page + 200) }
    if @load_shared(page + 184) != 0 { @call(3, @load_shared(page + 184) - 1, 0, 0) }
    @store_shared(page + 184, 0)
    @store_shared(page + 216, 0)
    let socket = @call(41, 1, 526338, 0)
    if socket < 0 { return -1 }
    let mut number = 0
    // bind
    while number < 126 && socket < 65536 && @call(49, socket, @shared_name(page, number), 24) != 0 { number += 1 }
    if number == 126 || socket > 65535 {
        @call(3, socket, 0, 0)
        return -1
    }
    if @load_shared(page + 208) == 0 { @store_shared(page + 208, @map_memory(1048576)) }
    @store_shared(page + 184, socket + 1)
    @store_shared(page + 192, @get(59))
    @store_shared(page + 200, number)
    @watch(socket)
    number
}

// The loop of a script or a test comes later than its first wait.
fn @shared_watch() {
    let page = @get(13)
    if @load_shared(page + 184) != 0 && @load_shared(page + 192) == @get(59) { @watch(@load_shared(page + 184) - 1) }
}

// As @shared_count. When it is still what was seen, whoever changes it from here on rings at this process.
fn @shared_look(page: int, set: int, first: int, second: int, seen: int, bell: int): int {
    let now = @shared_now(page)
    let mut number = 0
    let mut left = 0
    @shared_lock(set)
    let mut row = set + 32
    while row < set + 512 {
        if @shared_is(row, first, second) && @load_shared(row + 16) > now {
            number = @load_shared(row + 24)
            left = @load_shared(row + 16) - now
            break
        }
        row += 32
    }
    if number == seen && bell >= 0 {
        let word = set + 8 + bell / 63 * 8
        @store_shared(word, @or(@load_shared(word), @double(1, bell % 63)))
    }
    @store_shared(page + 240, @load_shared(set + 24))
    @shared_unlock(set)
    @store_shared(page + 264, left)
    number
}

// Something has changed in this set. Still with the lock: one that is killed in here leaves the bits of all for whoever changes something next.
fn @shared_tell(set: int) {
    let page = @get(13)
    // First, as this is what those who wait look at when it rings.
    @store_shared(set + 24, @load_shared(set + 24) + 1)
    for i in 0..2 {
        let mut bits = @load_shared(set + 8 + i * 8)
        if bits == 0 { continue }
        let mut number = i * 63
        while bits != 0 {
            // sendto, without waiting and without a signal. One that has more of these than it has read finds out anyway, and one that is gone needs none.
            if @and(bits, 1) == 1 { @syscall(44, @load_shared(page + 176), page, 1, 16448, @shared_name(page, number), 24) }
            bits = @shift_right(bits, 1)
            number += 1
        }
        @store_shared(set + 8 + i * 8, 0)
    }
}

// Somebody has rung: all whose set has changed go on.
fn @shared_ring() {
    let page = @get(13)
    // recvfrom, until there is no more.
    while @syscall(45, @load_shared(page + 184) - 1, page + 392, 8, 64, 0, 0) >= 0 { }
    let mut i = @load_shared(page + 216) - 1
    while i >= 0 {
        let place = @load_shared(page + 208) + i * 32
        let task = @load_shared(place)
        if @load_shared(@load_shared(place + 8) + 24) != @load_shared(place + 16) {
            @shared_leave(page, task)
            // STOPPING: @store_shared(task + 376, 0)
            @task_ready(task)
        }
        i -= 1
    }
}

fn @shared_is_bell(socket: int): bool { @load_shared(@get(13) + 184) == socket + 1 }

// Until it rings for this set, or the time is over.
fn @shared_rest(page: int, set: int, bell: int, seconds: int) {
    let task = @get(46)
    if bell >= 0 {
        let count = @load_shared(page + 216)
        let place = @load_shared(page + 208) + count * 32
        @store_shared(place, task)
        @store_shared(place + 8, set)
        @store_shared(place + 16, @load_shared(page + 240))
        @store_shared(page + 216, count + 1)
        @store_shared(task + 1040, count + 1)
    }
    // STOPPING: @store_shared(task + 376, 1)
    @task_wait(seconds)
    // STOPPING: @store_shared(task + 376, 0)
    if @load(task + 1040) != 0 { @shared_leave(page, task) }
}

// The last one takes its place.
fn @shared_leave(page: int, task: int) {
    let place = @load_shared(page + 208) + (@load(task + 1040) - 1) * 32
    let last = @load_shared(page + 208) + (@load_shared(page + 216) - 1) * 32
    @store_shared(@load_shared(last) + 1040, @load(task + 1040))
    @copy(place, last, 24)
    @store_shared(page + 216, @load_shared(page + 216) - 1)
    @store_shared(task + 1040, 0)
}

// A script that has no loop.
fn @shared_poll(page: int, time: int) {
    // What was printed is there meanwhile.
    @flush()
    let mut count = 1
    @store_shared(page + 400, @load_shared(page + 184) - 1 + 4294967296)
    // STOPPING: @store_shared(page + 408, @get(24) + 4294967296)
    // STOPPING: if @load(@get(46) + 368) != 2 { count = 2 }
    // poll. It may come back for a signal, and then whoever asked looks again.
    @call(7, page + 400, count, time)
    while @load_shared(page + 184) != 0 && @syscall(45, @load_shared(page + 184) - 1, page + 392, 8, 64, 0, 0) >= 0 { }
}
