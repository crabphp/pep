// Work that runs at once: pieces of a request, of a script or of a test.
//
// A piece is a task like a request, with a stack and memory of its own: see runtime.pep. It starts at once, inside the call
// that makes it, and that goes on when the piece waits for the first time or is over. From then on the loop goes on with it.
// In a server that is the loop of the worker. A script and a test have none, so the first piece makes them one: a task that
// only waits for files, @async_loop. The script is then a task like the others, for as long as it takes, so all that can wait
// steps aside there as in a server.
//
// Whoever starts a piece owns it. Before its memory goes, it waits for all of its pieces, @async_settle. So a piece can
// always write its result into the owned memory of its starter: that is there, and nobody else uses it at that moment, as only
// one task runs at a time.
//
// What follows ASYNC in a comment of a library file is a line of its own in a program with this file, and a comment
// with ASYNC MYSQL only when it has the database as well: see Library.php.
//
// Words of the runtime: 17 the places for results, 18 the first free one, 19 how many were ever used, 20 how many pieces
// run in this process, 21 whether a script or a test has a loop now, 22 the last number that a place got.
//
// A place for a result has 64 bytes: 0 the result, 8 whether the piece runs (1), has given it (2) or made a mistake (3), 16 the
// first task that waits for it, 24 its number, or 0 when nobody has it, 32 the next one of the same starter, or the next free
// one. A number is never used twice, so one whose starter is over is noticed. Those of async.map are the first 24 bytes only,
// in its own scratch memory.
//
// What a task knows from 256 on: the first place for a result of its pieces, 264 how many of them run, 272 whether it waits
// until one of them is over, 280 whether one made a mistake, 304, only for a request and the script, how many run below
// it at any depth, 312 the next task that waits for the same result. And only a piece: 288 its place for the result, 296 its
// starter, 320 its work, 328 what that gets, 336 where async.map counts those that run, or 0, 344 the request or script it is part of.

// `id` means something only here, and the checker lets nobody else make one.
struct async.Task<T> { id: int }

// Starts `work` beside what comes after this. async.wait gives what it gives.
fn async.start<T>(work: fn(): T): async.Task<T> {
    async.Task {
        id: @async_start(@word(fn(_: int) {
            let value = work()
            let before = @async_to_starter()
            @async_done(@kept(value), before)
        }))
    }
}

// The result, as soon as it is there. Also a second time.
fn async.wait<T>(task: async.Task<T>): T { @value(@async_wait(task.id)) }

// Calls `work` for each item, for `limit` of them at the same time, and gives the results in the order of the items.
fn async.map<T, R>(items: list<T>, work: fn(T): R, limit: int = 10): list<R> {
    let results = @async_all(items.len, limit, @word(fn(i: int) {
        let value = work(items[i])
        let before = @async_to_starter()
        @async_done(@kept(value), before)
    }))
    let all: list<R> = @value(results)
    var mine = all
    @freed(all)
    mine
}

fn @async_stop(problem: int) { @stop(@place(@word("")), problem) }

// Starting

fn @async_start(work: int): int {
    let task = @get(46)
    if @get(17) == 0 { @set(17, @map_memory(67108864)) }
    var place = @get(18)
    if place != 0 { @set(18, @load(place + 32)) } else {
        if @get(19) == 1048575 { @async_stop(@word("There are a million results of `async.start`, which stay until what started them is over. `async.map` keeps none.")) }
        @set(19, @get(19) + 1)
        place = @get(17) + @get(19) * 64
    }
    @set(22, @get(22) + 1)
    let id = @get(22) * 1048576 + (place - @get(17)) / 64
    @store(place + 16, 0)
    @store(place + 24, id)
    @store(place + 32, @load(task + 256))
    @store(task + 256, place)
    if !@async_begin(place, work, 0, 0) { @async_too_many() }
    id
}

fn @async_too_many() {
    @async_stop(@word("Too many pieces of work at once: a request or a script can have 1000, and all requests of a worker together 3000. `async.map(items, work, 10)` starts the next one when one is over."))
}

// False when there are too many already. The piece runs until it waits or is over.
fn @async_begin(place: int, work: int, given: int, group: int): bool {
    let starter = @get(46)
    let root = if @load(starter + 344) == 0 { starter } else { @load(starter + 344) }
    if @load(root + 304) >= 1000 || @get(20) >= 3000 { return false }
    if starter == @get(45) { @async_open() }
    let task = @task_take()
    if task == 0 { return false }
    @store(place + 8, 1)
    @store(task + 288, place)
    @store(task + 296, starter)
    @store(task + 320, work)
    @store(task + 328, given)
    @store(task + 336, group)
    @store(task + 344, root)
    @store(starter + 264, @load(starter + 264) + 1)
    @store(root + 304, @load(root + 304) + 1)
    @set(20, @get(20) + 1)
    if group != 0 { @store(group, @load(group) + 1) }
    let line = @get(60)
    let loop = @get(45)
    if @get(21) == 1 { @async_clock() }
    // When it waits for the first time it goes back to the loop, and that is this task for so long.
    @set(45, starter)
    let state = @task_begin(task, @code(@async_piece), place)
    @set(45, loop)
    @set(60, line)
    if state == 3 { @task_give(task) } else if @get(21) == 1 { @async_late(task) }
    true
}

// A piece from its start to its end.
fn @async_piece(place: int) {
    let task = @get(46)
    @guarded(@code(@async_work), task)
    // After a mistake it may be that of the starter.
    @set(1, task + 512)
    // Its connection to the database first, as its own pieces may wait for one.
    @task_settle()
    let isRight = @async_settle() && @load(place + 8) == 2
    // Nothing waits from here on.
    @store(place + 8, if isRight { 2 } else { 3 })
    let starter = @load(task + 296)
    let root = @load(task + 344)
    let group = @load(task + 336)
    @store(starter + 264, @load(starter + 264) - 1)
    @store(root + 304, @load(root + 304) - 1)
    @set(20, @get(20) - 1)
    if group != 0 { @store(group, @load(group) - 1) }
    if !isRight { @store(starter + 280, 1) }
    if @load(starter + 272) == 1 {
        @store(starter + 272, 0)
        @task_ready(starter)
    }
    // Those of async.map have nobody else who waits for them.
    var next = if group == 0 { @load(place + 16) } else { 0 }
    while next != 0 {
        let waiting = next
        next = @load(waiting + 312)
        @task_ready(waiting)
    }
    @fill(task + 256, 0, 96)
}

fn @async_work(task: int) {
    let work = @load(task + 320)
    // async.map waits as long as this runs. Whoever called async.start goes on, and may lose or change what the function remembers.
    @invoke(if @load(task + 336) == 0 { @copy_function(work) } else { work }, @load(task + 328))
}

// From here to @async_done all that is made in owned memory is that of the starter.
fn @async_to_starter(): int {
    let heap = @load(@get(46) + 296) + 512
    @set(1, heap)
    @load(heap + 8)
}

fn @async_done(result: int, before: int) {
    let task = @get(46)
    // What async.start keeps goes with all memory of the starter, so nobody has to free it.
    if @load(task + 336) == 0 { @store(@get(1) + 8, before) }
    @set(1, task + 512)
    let place = @load(task + 288)
    @store(place, result)
    @store(place + 8, 2)
}

// Waiting

fn @async_wait(id: int): int {
    let place = @get(17) + id % 1048576 * 64
    if id < 1 || @get(17) == 0 || @load(place + 24) != id {
        @async_stop(@word("This piece of work was started by one that is over, and its result went with that. Wait for it there, and give back what it gives."))
    }
    let task = @get(46)
    if @load(place + 8) == 1 {
        @async_lend()
        @store(task + 312, @load(place + 16))
        @store(place + 16, task)
        while @load(place + 8) == 1 { @task_wait(3600) }
    }
    if @load(place + 8) == 3 || @load(task + 280) == 1 { @leave() }
    @load(place)
}

// Until one of its own pieces is over.
fn @async_rest(task: int) {
    @store(task + 272, 1)
    @task_wait(3600)
    @store(task + 272, 0)
}

// Whoever waits for others needs no connection to the database meanwhile, but they may. In a transaction it has to keep it.
fn @async_lend() {
    // ASYNC MYSQL: let c = @load(@get(46) + 168)
    // ASYNC MYSQL: if c != 0 && @load(c + 8) == 0 && @load(c + 24) % 2 == 0 { @mysql_end(c) }
}

// Gives a list in owned memory, with the results in it.
fn @async_all(count: int, limit: int, work: int): int {
    if limit < 1 || limit > 1000 { @async_stop(@word("The limit of `async.map` can be 1 to 1000 pieces at once. This one is {limit}.")) }
    let task = @get(46)
    let places = @scratch(count * 24 + 8)
    // How many run.
    let group = places + count * 24
    @store(group, 0)
    if count > 0 { @async_lend() }
    for i in 0..count {
        while @load(group) >= limit { @async_rest(task) }
        while @load(task + 280) == 0 && !@async_begin(places + i * 24, work, i, group) {
            if @load(group) == 0 { @async_too_many() }
            @async_rest(task)
        }
        if @load(task + 280) == 1 { break }
    }
    while @load(group) != 0 { @async_rest(task) }
    if @load(task + 280) == 1 { @leave() }
    let list = @own_growing(16 + count * 8)
    @store(list + 8, count)
    for i in 0..count { @set_item(list, i, @load(places + i * 24)) }
    list
}

// The end of whoever may have started some: a request, or a piece. Waits for all of them, and says whether none made a mistake.
fn @async_settle(): bool {
    let task = @get(46)
    while @load(task + 264) != 0 { @async_rest(task) }
    var place = @load(task + 256)
    while place != 0 {
        let next = @load(place + 32)
        @store(place + 24, 0)
        @store(place + 32, @get(18))
        @set(18, place)
        place = next
    }
    let isRight = @load(task + 280) == 0
    @store(task + 256, 0)
    @store(task + 280, 0)
    isRight
}

// The same for the script and a test, at their end and before a server starts, whose workers are copies of this process. The
// results stay, as a handler can remember a piece.
fn @async_finish() {
    let task = @get(46)
    if task != 17592186044416 { return }
    if @load(task + 264) != 0 { @async_lend() }
    while @load(task + 264) != 0 { @async_rest(task) }
    if @load(task + 280) == 1 { @leave() }
    if @get(21) == 1 { @async_close() }
}

// Nor can one be a server, which would never end.
fn @async_is_no_server() {
    if @load(@get(46) + 288) != 0 { @async_stop(@word("A piece of work cannot be a server. Call `http.serve` in the script.")) }
}

// Called by the loop of a server, for a task that can go on. False when that is no piece.
fn @async_goes_on(task: int): bool {
    if @load(task + 288) == 0 { return false }
    if @task_go(task) == 3 { @task_give(task) }
    true
}

// program.exit, of the script, which has a loop now, or of a piece of it. In a server what follows says why not.
fn @async_exit(status: int) {
    let task = @get(46)
    if task == 17592186044416 && @get(21) == 1 {
        @flush()
        @call(231, status, 0, 0)
    }
    if @get(21) == 1 { @async_stop(@word("`program.exit` inside a piece of work would end the others in the middle. Give back what is wrong, and call it in the script.")) }
}

// Something that is read as it comes and is not from this library, such as standard input.
fn @async_watch(file: int) { if @get(41) != 0 { @watch(file) } }

// Whether what runs is a piece of a request, for what asks about that. In a script with a loop, word 21 is 1.
fn @async_is_in_request(): bool { @get(21) == 0 && @load(@get(46) + 288) != 0 }

fn @async_request(): int { @load(@get(46) + 344) }

// The loop of a script or a test

fn @async_open() {
    // epoll_create1: closed in programs that this one starts.
    let epoll = @call(291, 524288, 0, 0)
    if epoll < 0 { @async_stop(@word("Linux gives no more files.")) }
    @set(40, epoll)
    @set(41, @map_memory(8388608))
    @set(42, @map_memory(32768))
    @async_clock()
    let loop = @task_take()
    if loop == 0 { @no_memory() }
    // As in @task_begin, but it begins when the script waits.
    @store(loop - 8, @code(@async_loop))
    @store(loop, loop - 56)
    @store(loop + 16, 0)
    @store(loop + 88, 1)
    @set(45, loop)
    @set(21, 1)
    // ASYNC MYSQL: @mysql_watch()
}

// The connections to the database that the script has already: see mysql.pep. From now on the loop says when something has come.
fn @mysql_watch() {
    let own = @load(@get(46) + 168)
    if own != 0 { @watch(@load(own)) }
    let d = @get(58)
    if d == 0 || @load(d + 56) != @get(59) { return }
    var c = @load(d + 40)
    while c != 0 {
        @watch(@load(c))
        c = @load(c + 56)
    }
}

fn @async_close() {
    for i in 0..@get(43) { @call(11, @load(@get(42) + i * 8) - 1048576, 536870912, 0) }
    @call(11, @get(42), 32768, 0)
    @call(11, @get(41), 8388608, 0)
    @call(3, @get(40), 0, 0)
    @set(40, 0)
    @set(41, 0)
    @set(42, 0)
    @set(43, 0)
    @set(44, 0)
    @set(45, 17592186044416)
    @set(21, 0)
}

fn @async_microseconds(): int {
    let time = @scratch(16)
    @call(228, 1, time, 0)
    @load(time) * 1000000 + @load(time + 8) / 1000
}

fn @async_clock() {
    let mark = @get(0)
    let time = @scratch(16)
    @call(228, 1, time, 0)
    @set(56, @load(time))
    @set(0, mark)
}

fn @async_loop(loop: int) {
    let room = @scratch(3072)
    @async_late(17592186044416)
    while true {
        let isReady = @get(57) != 0
        // What was printed is there while all of them wait.
        if !isReady { @flush() }
        let before = @get(56)
        let count = @syscall(232, @get(40), room, 256, if isReady { 0 } else { 1000 }, 0, 0)
        @async_clock()
        for i in 0..count {
            let file = @get(41) + @load(room + i * 12 + 4) * 128
            if @load(file) != 2 { continue }
            if @load(file + 8) == 0 { @store(file + 16, 1) } else { @async_resume(@load(file + 8), 1) }
        }
        var next = @get(57)
        @set(57, 0)
        while next != 0 {
            let task = next
            next = @load(task + 128)
            @async_resume(task, 1)
        }
        // Once a second, and after what has come: that was there in time.
        if @get(56) != before { @async_tick() }
    }
}

fn @async_tick() {
    let now = @get(56)
    if @load(17592186044416 + 96) < now { @async_resume(17592186044416, 0) }
    for i in 0..@get(43) {
        let task = @load(@get(42) + i * 8)
        if @load(task + 88) == 2 && @load(task + 96) < now { @async_resume(task, 0) }
        // As in a server: what nobody has used for 3 seconds goes back to Linux.
        if @load(task + 88) == 0 && @load(task + 56) != 0 && @load(task + 56) + 3 < now { @task_rest(task) }
    }
    if @get(12) != 0 { @guarded(@get(12), now) }
}

fn @async_resume(task: int, reason: int) {
    if @load(task + 88) != 2 { return }
    @store(task + 104, reason)
    if @task_go(task) == 3 { @task_give(task) } else { @async_late(task) }
}

// It may have worked for long before it waits, and nobody has looked at the clock. What it waits for has its time from now on.
fn @async_late(task: int) {
    let before = @get(56)
    @async_clock()
    @store(task + 96, @load(task + 96) + @get(56) - before)
}
