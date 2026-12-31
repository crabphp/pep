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
// with ASYNC MYSQL only when it has the database as well: see Library.php. What follows ASYNC CAUSE is for one whose mistakes
// can have a cause: with the database, or with program.mistake.
//
// What follows ALONE is for a program with async.attempt or mysql.transaction, ATTEMPT for one with the first of them, and MOMENT for one
// with that or with a server that may have files open: see @http_held_over.
//
// Words of the runtime: 17 the places for results, 18 the first free one, 19 how many were ever used, 20 how many pieces
// run in this process, 21 whether a script or a test has a loop now, 22 the last number that a place got.
// The script's own task has at 1104 when the first time limit of a task that waits is over, or 0: see @limit_arm.
//
// A place for a result has 64 bytes: 0 the result, 8 whether the piece runs (1), has given it (2), made a mistake (3) or has
// failed (3 and the number of the error, whose fields are the result then, as after any call that fails), 16 the first
// task that waits for it, 24 its number, or 0 when nobody has it, 32 the next one of the same starter, or the next free one. A
// number is never used twice, so one whose starter is over is noticed. 40 the text of its failure, 48 the text of the place where it was
// started, and 56 whether somebody has waited for it. Those of async.map are the first 24 bytes only, in its own
// scratch memory.
//
// What a task knows from 256 on: the first place for a result of its pieces, 264 how many of them run, 272 whether it waits
// until one of them is over, 280 whether one made a mistake, 304, only for a request and the script, how many run below
// it at any depth, 312 the next task that waits for the same result, 392 the number of the last piece there was when it heard of a failure, 352 the async.attempt that all of it is in, whose mistakes
// are not written to standard error, or 0, 360 a file
// that the library has open for a moment, or 0. And only a piece: 288 its place for the result, 296 its
// starter, 320 its work, 328 what that gets, 336 where async.map counts those that run, or 0, 344 the request or script it is part of,
// 848 to 920 what it has begun in SQLite: see sqliteBridge.pep, 960 and 968 the connections of net.pep, 1056 when it has to be over, and 1096 when what it waits for now is: see @limit_arm.
// 1120 is for served.pep, where the script has 1128 instead, and 1136 and 1144 for datagrams.pep. 1168 of the script is what socketClient.pep remembers of closed ones. sockets.pep takes none of its own: what a socket has is in the memory of its stream, for which a task has 448. It waits as a stream (456) and as shared.wait (368, 376, 1040) do.

// The piece of an async.attempt has no scratch memory of its own but goes on in that of its starter, which does nothing but wait. So what
// it gives is where any other function would leave it, and nobody has to copy it. After a mistake the end goes back to where it was.
// Until the piece is over nothing that runs in the starter may take scratch memory, which is @async_begin, @async_late and @async_rest.
//
// Whoever calls async.attempt or mysql.transaction waits for one piece, with this in its owned memory or in the scratch memory of the call: 0 whether it
// runs, 8 whether it has failed, as for async.map, 16 which of the two it is (1 or 2), 24 whether a transaction has to begin
// again, 32 how many files and locks it has that are open, or how many tries are left, 40 the async.attempt around it, or 0, 48 the place for the result, and
// from 72 on, only for async.attempt, a text with what the mistake said. Behind that, at 4184, is what transaction.pep has to know, and at 4208 whether
// the database was not available (1) or the time was over (2): see mysql.pep. At 4216 is when its own time is over, or 0, and at 4224 how many seconds that were.

// `id` means something only here, and the checker lets nobody else make one.
struct async.Task<T, fails E> { id: int }

// Starts `work` beside what comes after this. async.wait gives what it gives, and fails with what it fails with.
fn async.start<T, E>(work: fn(): T fails E): async.Task<T, E> {
    async.Task {
        id: @async_start(@word(fn(_: int) {
            // Only the word that comes back, which is the result or what is known about the failure.
            let call: fn(): int = @value(@word(work))
            let value = call()
            let problem = @failure(work)
            let told = @told(work, problem, value)
            let before = @async_to_starter()
            if problem != 0 { @store(@load(@get(46) + 288) + 40, @keep_text(told)) }
            @async_done(@kept(work, problem, value), problem, before)
        }))
    }
}

// The result, as soon as it is there. Also a second time.
fn async.wait<T, E>(task: async.Task<T, E>): T fails E {
    // Like a function that can fail it leaves the number of the error behind.
    let ask: fn(int): T fails E = @value(@word(@async_wait))
    ask(task.id)?
}

// What `async.wait(task, seconds)` calls: see GenericChecker::call(). `none` when it is not over by then.
fn @async_wait_within<T, E>(task: async.Task<T, E>, seconds: float): T? fails E {
    let end = @limit_after(seconds, @word("async.wait"))
    if !@async_comes(task.id, end) { return none }
    let ask: fn(int): T fails E = @value(@word(@async_wait))
    ask(task.id)?
}

// Calls `work` for each item, for `limit` of them at the same time, and gives the results in the order of the items. When one
// fails it starts no more, and fails like the first of them, in that order.
fn async.map<T, R, E>(items: list<T>, work: fn(T): R fails E, limit: int = 10): list<R> fails E {
    let places = @async_all(items.len, limit, @word(fn(i: int) {
        let call: fn(T): int = @value(@word(work))
        let value = call(items[i])
        let problem = @failure(work)
        let before = @async_to_starter()
        @async_done(@kept(work, problem, value), problem, before)
    }))
    // It runs when the copy is made that this gives.
    defer { for i in 0..items.len { if @load(places + i * 24 + 8) != 0 { @freed(work, @async_problem(places + i * 24), @load(places + i * 24)) } } }
    let count = items.len
    let copied = fn(): list<R> fails E {
        let outcome: fn(int): list<R> fails E = @value(@word(@async_outcome))
        // Made in here, as what was there before is not copied on the way out.
        outcome(@async_together(places, count))?
    }
    copied()?
}

// What came of async.attempt. `file`, `line` and `column` are where the mistake was, or "" and 0 when that is not known.
// `cause` says whether to try again later makes sense.
enum async.Outcome<T> { Done { value: T }, Mistake { message: string, file: string, line: int, column: int, cause: async.Cause = async.Cause.Wrong } }

// Of a mistake: something is wrong in the program, in a statement or in how it is set up, or the database could not be reached, did not answer in
// time, or all connections stayed busy too long. Or the time of the attempt was over.
enum async.Cause { Wrong, Unavailable, TimeOver }

// Runs `work` as a piece and waits for it. A mistake ends only that, and is a value here, in place of a line on standard error. It
// fails with what `work` fails with. What `work` gave stays where it is, as this function takes back no scratch memory: see
// STAYS in Lowering.php. So nothing large may be left there beside it, and what is known about the attempt is in owned memory.
// After so many `seconds` it makes a mistake where it waits.
fn async.attempt<T, E>(work: fn(): T fails E, seconds: float? = none): async.Outcome<T> fails E {
    let attempt = @async_attempt(@word(fn(_: int) {
        // Nothing in here may be a value in scratch memory: then the end of this function would take back what the work has made.
        let call: fn(): int = @value(@word(work))
        let value = call()
        @async_left(value, @failure(work))
    }), if let limit = seconds { @limit_after(limit, @word("async.attempt")) } else { 0 }, if let limit = seconds { @word("{limit}") } else { 0 })
    if @load(attempt + 56) == 3 {
        let said = @said_parts(@value(attempt + 72))
        let cause = match @load(attempt + 4208) {
            1 -> async.Cause.Unavailable
            2 -> async.Cause.TimeOver
            _ -> async.Cause.Wrong
        }
        @disown(attempt, 4232)
        return async.Outcome.Mistake { message: said[3], file: said[0], line: said[1].toInt() ?? 0, column: said[2].toInt() ?? 0, cause }
    }
    let outcome: fn(int): T fails E = @value(@word(@async_attempted))
    async.Outcome.Done { value: outcome(attempt)? }
}

// Makes the mistake of an attempt once more, as it was: whoever wants only some of them hands on the others. Around it that is a mistake like any other.
fn async.passOn<T>(outcome: async.Outcome<T>): never {
    match outcome {
        Done -> @async_stop(@word("`async.passOn` is for a `Mistake`, and this is `Done`. Call it in the arm of the `match` for that."))
        Mistake { message, file, line, column, cause } -> {
            // ASYNC CAUSE: if cause == async.Cause.Unavailable { @store(@get(46) + 160, 1) }
            // ATTEMPT: if cause == async.Cause.TimeOver { @limit_told() }
            let place = file + (if line > 0 { ":{line}" } else { "" }) + if column > 0 { ":{column}" } else { "" }
            @stop(@word(if place == "" { "" } else { place + "  " }), @word(message))
        }
    }
    // It does not come back from there, which the compiler cannot know.
    while true { @leave() }
}

fn @async_stop(problem: int) { @stop(@place(@word("")), problem) }

// Starting

fn @async_start(work: int): int {
    let task = @get(46)
    if @get(17) == 0 { @set(17, @map_memory(67108864)) }
    let mut place = @get(18)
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
    @store(place + 48, @get(60))
    @store(place + 56, 0)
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
    let above = @load(starter + 344)
    let root = if above == 0 { starter } else { above }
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
    // ATTEMPT: @store(task + 352, if place == group + 48 && @load(group + 16) == 1 { group } else { @load(starter + 352) })
    // ATTEMPT: @store(task + 1056, if place == group + 48 && @load(group + 16) == 1 { @limit_first(@load(group + 4216)) } else { @load(starter + 1056) })
    // MOMENT: @store(task + 360, 0)
    // ASYNC CAUSE: @store(task + 160, 0)
    // STOPPING: @store(task + 368, 0) // STREAM: @store(task + 448, 0) // OPEN: @store(task + 472, 0)
    @store(starter + 264, @load(starter + 264) + 1)
    @store(root + 304, @load(root + 304) + 1)
    @set(20, @get(20) + 1)
    if group != 0 { @store(group, @load(group) + 1) }
    let line = @get(60)
    let loop = @get(45)
    // When it waits for the first time it goes back to the loop, and that is this task for so long. @async_late looks at the clock then,
    // and not before, as most never wait and asking Linux takes longer than all the rest.
    @set(45, starter)
    // As in @task_begin, without its calls.
    @store(task + 72, place)
    @store(task - 8, @code(@async_main))
    @store(task, task - 56)
    @store(task + 16, 0)
    @store(task + 88, 1)
    @switch(task)
    let state = @load(task + 88)
    @set(45, loop)
    @set(60, line)
    if state == 3 { @task_give(task) } else if @get(21) == 1 { @async_late(task) }
    true
}

// In place of @task_main, for pieces.
fn @async_main(task: int) {
    @guarded(@code(@async_piece), @load(task + 72))
    // It has done so itself, unless a mistake has ended it on the way.
    if @load(task + 112) != 0 { @task_settle() }
    @store(task + 88, 3)
    @switch(@get(45))
}

// A piece from its start to its end.
fn @async_piece(place: int) {
    let task = @get(46)
    let group = @load(task + 336)
    // ATTEMPT: let isAttempt = group != 0 && place == group + 48 && @load(group + 16) == 1
    // ATTEMPT: let mark = @get(0)
    // ATTEMPT: let end = @get(48)
    // ATTEMPT: if isAttempt { @async_share(@load(@load(task + 296) + 8), @load(@load(task + 296) + 40), @load(@load(task + 296) + 48)) }
    @guarded(@code(@async_work), task)
    // What has to happen at its end takes the time that it needs.
    // ATTEMPT: @store(task + 1056, 0)
    // After a mistake it may be that of the starter.
    @set(1, task + 512)
    // MOMENT: if @load(place + 8) == 1 { @async_drop_open(task) }
    // ATTEMPT: if @load(place + 8) == 1 { @async_mistake(task) }
    // ASYNC CAUSE: if @load(place + 8) == 1 && @load(task + 160) == 0 { @store(task + 160, 2) }
    // Its connection to the database first, as its own pieces may wait for one.
    if @load(task + 112) != 0 || @get(39) != 0 { @task_settle() }
    let isWhole = @async_settle(@load(place + 8) == 2)
    // SQLITE: if @load(task + 848) != 0 { @sqlite_over(task) }
    // AGAIN: if !isWhole && place == group + 48 { @store(group + 24, 0) }
    // ATTEMPT AGAIN: if isAttempt && @load(group + 4184) > 1 { @transaction_return(group, isWhole && @load(place + 8) != 1) }
    let isRight = isWhole && @load(place + 8) != 1 // ATTEMPT WRITES: @writes_give_back(task, @load(task + 352), isRight)
    // ATTEMPT: if isAttempt && @load(group + 32) != 0 { @async_give_back(group, isRight) }
    // Nothing waits from here on.
    if !isRight { @store(place + 8, 3) }
    let starter = @load(task + 296) // ATTEMPT: if isAttempt { @async_unshare(starter, isRight, mark, end) }
    let root = @load(task + 344) // ALONE: let wasWrong = @load(starter + 280)
    @store(starter + 264, @load(starter + 264) - 1)
    @store(root + 304, @load(root + 304) - 1)
    @set(20, @get(20) - 1)
    if group != 0 { @store(group, @load(group) - 1) }
    // ASYNC CAUSE: let wasAway = @load(starter + 160)
    // The first mistake says what the starter ends with.
    // ASYNC CAUSE: if !isRight && @load(starter + 280) == 0 && @load(starter + 160) == 0 { @store(starter + 160, @load(task + 160)) }
    if !isRight { @store(starter + 280, 1) } // ALONE: if !isRight && place == group + 48 && (@load(group + 16) == 1 || @load(group + 24) == 1) { @store(starter + 280, wasWrong) }
    // ASYNC CAUSE: if !isRight && @load(starter + 280) == 0 { @store(starter + 160, wasAway) }
    // async.map starts no more.
    if group != 0 && @load(place + 8) > 3 { @store(group + 8, 1) }
    if @load(starter + 272) == 1 {
        @store(starter + 272, 0)
        @task_ready(starter)
    }
    // Those of async.map have nobody else who waits for them.
    if group == 0 { @store(place + 56, @or(@load(place + 56), 2)) }
    let mut next = if group == 0 { @load(place + 16) } else { 0 }
    while next != 0 {
        let waiting = next
        next = @load(waiting + 312)
        @task_ready(waiting)
    }
    // A request may have this task next. Those from 256 to 280 are 0 already.
    @store(task + 288, 0)
    @store(task + 296, 0)
    @store(task + 304, 0)
    @store(task + 312, 0)
    @store(task + 320, 0)
    @store(task + 328, 0)
    @store(task + 336, 0)
    @store(task + 344, 0)
    // ATTEMPT: @store(task + 352, 0)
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

fn @async_done(result: int, problem: int, before: int) {
    let task = @get(46)
    // What async.start keeps goes with all memory of the starter, so nobody has to free it.
    if @load(task + 336) == 0 { @store(@get(1) + 8, before) }
    @set(1, task + 512)
    let place = @load(task + 288)
    @store(place, result)
    @store(place + 8, if problem == 0 { 2 } else { 3 + problem })
}

// The same for async.attempt, where it stays where it is.
fn @async_left(result: int, problem: int) {
    let place = @load(@get(46) + 288)
    @store(place, result)
    @store(place + 8, if problem == 0 { 2 } else { 3 + problem })
}

// From here on the scratch memory of this piece is what its starter has left, of the script not more than a task has.
fn @async_share(mark: int, end: int, start: int) {
    @set(0, mark)
    @set(48, if end - mark > 268369920 { mark + 268369920 } else { end })
    @set(49, start)
}

// `mark` and `end` are those of its own.
fn @async_unshare(starter: int, isRight: bool, mark: int, end: int) {
    if isRight { @store(starter + 8, @get(0)) } else { @release(@load(starter + 8)) }
    @set(0, mark)
    @set(48, end)
    @set(49, mark)
}

// Waiting

fn @async_problem(place: int): int { if @load(place + 8) > 3 { @load(place + 8) - 3 } else { 0 } }

// What is in a place, as a function that can fail gives it: the number of the error goes into word 6, and else a 0.
fn @async_outcome(place: int): int {
    let state = @load(place + 8)
    if state > 3 { @store(@get(46) + 392, @get(22)) }
    @set(6, if state > 3 { state - 3 } else { 0 })
    @load(place)
}

// The same for async.attempt, which needs its place no more.
fn @async_attempted(attempt: int): int {
    let result = @async_outcome(attempt + 48)
    @disown(attempt, 4232)
    result
}

fn @async_wait(id: int): int {
    @async_comes(id, 0)
    let place = @get(17) + id % 1048576 * 64
    @store(place + 56, @or(@load(place + 56), 1))
    if @load(place + 8) == 3 || @load(@get(46) + 280) == 1 { @leave() }
    @async_outcome(place)
}

// Waits until this piece is over, or until this moment, when that is not 0. Then it is false.
fn @async_comes(id: int, end: int): bool {
    let place = @get(17) + id % 1048576 * 64
    if id < 1 || @get(17) == 0 || @load(place + 24) != id {
        @async_stop(@word("This piece of work was started by one that is over, and its result went with that. Wait for it there, and give back what it gives."))
    }
    let task = @get(46)
    // Not when its function has given its result, but when it is over: until then it waits for its own pieces and its database,
    // and what it started still has its place here.
    if @and(@load(place + 56), 2) == 0 {
        @async_lend()
        let mut isOwn = false
        while @load(place + 24) == id && @and(@load(place + 56), 2) == 0 {
            @store(task + 312, @load(place + 16))
            @store(place + 16, task)
            @limit_arm(if isOwn { end } else { @limit_first(end) })
            if @task_wait(3600) == 1 { continue }
            // Nobody has woken it, so it is still in the row.
            let mut before = place + 16
            while @load(before) != 0 && @load(before) != task { before = @load(before) + 312 }
            if @load(before) == task { @store(before, @load(task + 312)) }
            @store(task + 312, 0)
            // Its own seconds were over first, so the work goes on.
            let isOver = end != 0 && @limit_clock() >= end
            if isOver && @limit_first(end) == end { return @async_comes_later(task) }
            // One that this task has started has the same limit, and says itself where it waited.
            // ATTEMPT: if !isOwn && @limit_is_over() { isOwn = @async_is_own(task, place) }
            // ATTEMPT: if !isOwn { @limit_look() }
            if isOver { return @async_comes_later(task) }
        }
        if @load(place + 24) != id { @leave() }
    }
    true
}

fn @async_comes_later(task: int): bool {
    // Another one of its pieces may have made a mistake meanwhile.
    if @load(task + 280) == 1 { @leave() }
    false
}

fn @async_is_own(task: int, place: int): bool {
    let mut own = @load(task + 256)
    while own != 0 && own != place { own = @load(own + 32) }
    own != 0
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
    // ASYNC MYSQL: if c != 0 && @load(c + 8) == 0 && @load(c + 24) % 2 == 0 && @load(c + 216) == 0 { @mysql_end(c) }
}

// Runs one piece and waits for it. A mistake that is nobody's but the caller's ends the caller too.
fn @async_alone(work: int, group: int) {
    let task = @get(46)
    if !@async_begin(group + 48, work, 0, group) { @async_too_many() }
    while @load(group) != 0 { @async_rest(task) }
    if @load(task + 280) == 1 { @leave() }
}

// `end` is when its time is over, or 0, and `seconds` a text of how long that is.
fn @async_attempt(work: int, end: int, seconds: int): int {
    // Where the machine code puts what a mistake says, for the whole process.
    if @get(33) == 0 { @set(33, @map_memory(4096)) }
    let task = @get(46)
    let attempt = @own(4232)
    @store(attempt, 0)
    @store(attempt + 8, 0)
    @store(attempt + 16, 1)
    @store(attempt + 24, 0)
    @store(attempt + 32, 0)
    @store(attempt + 40, @load(task + 352))
    @store(attempt + 48, 0)
    @store(attempt + 56, 0)
    @store(attempt + 64, 0)
    @store(attempt + 72, 0)
    @store(attempt + 80, 0)
    @store(attempt + 4208, 0)
    @store(attempt + 4216, end)
    @store(attempt + 4224, seconds)
    // ATTEMPT AGAIN: @store(attempt + 4184, if @load(task + 384) != 0 || @transaction_lends(task) { 1 } else { 0 })
    // For when the connection is lost before @transaction_taken has come to these.
    // ATTEMPT AGAIN: @store(attempt + 4192, 0)
    // ATTEMPT AGAIN: @store(attempt + 4200, 0)
    // The connection of a script stays its own, with all that belongs to it. Those of others have to do for many.
    if task != PROGRAM && @load(task + 168) != 0 { @async_lend() }
    // As @async_alone.
    if !@async_begin(attempt + 48, work, 0, attempt) { @async_too_many() }
    while @load(attempt) != 0 { @async_rest(task) }
    if @load(task + 280) == 1 { @leave() }
    // ATTEMPT AGAIN: @transaction_goes_on(attempt)
    // It may have been the time of one around this.
    if @load(attempt + 56) == 3 { @limit_look() }
    attempt
}

// Time limits
//
// A task that waits is only ever woken by what it waits for, or because its time is over: @task_wait gives 0 then, and whoever called it leaves the row
// that it stands in, closes what it has open, and says so. All that waits had to be able to do that before there was a limit for work. So that is all
// a limit does: the wait is over earlier, and once all is cleaned up, @limit_look makes a mistake at that place. Nothing is ever ended from outside.
//
// Each task knows at 1056 when its work has to be over, 0 is never: that of the async.attempt it is in, or of one around that, whichever is first. It is 0 again
// once the work is over, as a `rollback` and the wait for its pieces have to come to their end. What can be ended calls @limit_here right before
// it waits. All else, such as the wait for its own pieces, which have the same limit, does not, and is not ended.
//
// Times are milliseconds of the clock that only goes forward. The loop waits no longer than until the first of them.

fn @limit_clock(): int {
    // As in @async_clock, not in scratch memory.
    let time = @get(46) + 1024
    @call(228, 1, time, 0)
    @load(time) * 1000 + @load(time + 8) / 1000000
}

// So many seconds from now, and never before.
fn @limit_after(seconds: float, who: int): int {
    // `nan` is not in between either.
    if !(seconds >= 0 && seconds <= 86400) { @async_stop(@join(@join(@word("The seconds of `"), who), @word("` can be 0 to 86400, which is a day. This was {seconds}."))) }
    @limit_clock() + if seconds == 0 { 0 } else { (seconds * 1000).toInt() + 2 }
}

// This moment or the end of the time for this task, whichever comes first. 0 is never.
fn @limit_first(end: int): int {
    let own = @load(@get(46) + 1056)
    if own == 0 || (end != 0 && end < own) { end } else { own }
}

// The next wait of this task ends at this moment. Whoever calls this waits right after it, and nowhere before.
fn @limit_arm(end: int) {
    // A script that has no loop yet waits by itself. Nobody would take this away again, and it would end the first wait with a loop.
    if end == 0 || @get(46) == @get(45) { return }
    @store(@get(46) + 1096, end)
    if @load(PROGRAM + 1104) == 0 || end < @load(PROGRAM + 1104) { @store(PROGRAM + 1104, end) }
}

fn @limit_here() { @limit_arm(@load(@get(46) + 1056)) }

// Whether a wait that was to end at this moment has ended because of the limit, and not because its own time was over first.
fn @limit_was(end: int): bool { end != 0 && end == @load(@get(46) + 1056) }

fn @limit_is_over(): bool { @load(@get(46) + 1056) != 0 && @limit_clock() >= @load(@get(46) + 1056) }

// Only where all is as it would be after any other mistake.
fn @limit_look() { if @limit_is_over() { @limit_tell() } }

fn @limit_tell() {
    // The one whose time it was.
    let mut attempt = @load(@get(46) + 352)
    while attempt != 0 && @load(attempt + 4216) != @load(@get(46) + 1056) { attempt = @load(attempt + 40) }
    let seconds: string = if attempt == 0 { "" } else { @value(@load(attempt + 4224)) }
    let shown = if seconds.endsWith(".0") { seconds.slice(0, -2) } else { seconds }
    let problem = "This still waited when the time of its `async.attempt` was over: {shown} " + if shown == "1" { "second." } else { "seconds." }
    @limit_told()
    @async_stop(@word(problem))
}

// The mistake that comes now is one of these, for the attempt that hears of it. The first one that it hears of counts.
fn @limit_told() {
    // ASYNC CAUSE: @store(@get(46) + 160, 2)
    let attempt = @load(@get(46) + 352)
    if attempt != 0 && @load(attempt + 80) == 0 { @store(attempt + 4208, 2) }
}

// How many milliseconds a loop can wait, at most this many.
fn @limit_wait(most: int): int {
    if @load(PROGRAM + 1104) == 0 { return most }
    (@load(PROGRAM + 1104) - @limit_clock()).max(0).min(most)
}

// Whether to look for those whose wait is over, with @limit_next.
fn @limit_is_due(): bool {
    if @load(PROGRAM + 1104) == 0 || @limit_clock() < @load(PROGRAM + 1104) { return false }
    // Those that go on waiting say it again.
    @store(PROGRAM + 1104, 0)
    true
}

fn @limit_ends(task: int, now: int): bool {
    let end = @load(task + 1096)
    // It does not wait, or what it waited for has come: see @task_ready.
    if end == 0 { return false }
    if end <= now { return true }
    if @load(PROGRAM + 1104) == 0 || end < @load(PROGRAM + 1104) { @store(PROGRAM + 1104, end) }
    false
}

// The first task from this number on whose wait is over, or -1.
fn @limit_next(from: int): int {
    let now = @limit_clock()
    for i in from..@get(43) { if @limit_ends(@load(@get(42) + i * 8), now) { return i } }
    -1
}

// What the library had open for a moment when a mistake ended the piece.
fn @async_drop_open(task: int) {
    if @load(task + 360) == 0 { return }
    @unwatch(@load(task + 360))
    @call(3, @load(task + 360), 0, 0)
    @store(task + 360, 0)
}

// A piece somewhere in an async.attempt has just made a mistake, and nobody else has run since. The first one is what is told.
fn @async_mistake(task: int) {
    // Not when it is only to begin again.
    // AGAIN: if @load(task + 336) != 0 && @load(task + 288) == @load(task + 336) + 48 && @load(@load(task + 336) + 24) == 1 { return }
    let attempt = @load(task + 352)
    if attempt == 0 { return }
    // ATTEMPT AGAIN: if @load(attempt + 4184) == 4 { return }
    // What it has set there, and its locks, are no business of who gets the connection next.
    // ASYNC MYSQL: if @load(task + 168) != 0 { @store(@load(task + 168) + 112, 1) }
    // One of its own pieces has told it already.
    if @load(attempt + 80) == 0 {
        @said_keep(attempt + 72)
        // ASYNC CAUSE: if @load(task + 160) == 1 { @store(attempt + 4208, 1) }
    }
}

// The files that were opened and the locks that were taken in an async.attempt: `place` is where the table of those has whose it is.
fn @async_holds(place: int) {
    let attempt = @load(@get(46) + 352)
    @store(place, attempt)
    if attempt != 0 { @store(attempt + 32, @load(attempt + 32) + 1) }
}

fn @async_let_go(place: int) {
    let attempt = @load(place)
    if attempt != 0 { @store(attempt + 32, @load(attempt + 32) - 1) }
    @store(place, 0)
}

// At the end of an async.attempt. After a mistake they are closed. Else they are open for whoever goes on, and belong to the one around it.
fn @async_give_back(attempt: int, isRight: bool) {
    // ATTEMPT FILE: @file_give_back(attempt, isRight)
    // ATTEMPT LINES: @lines_give_back(attempt, isRight) // ATTEMPT OPEN: @opens_give_back(attempt, isRight) // ATTEMPT PROCESSES: @processes_give_back(attempt, isRight) // NET: @nets_give_back(attempt, isRight) // DATAGRAMS: @datagrams_give_back(attempt, isRight)
}

// From one async.attempt to the one around it, if there is one.
fn @async_hand_on(place: int) {
    let around = @load(@load(place) + 40)
    @async_let_go(place)
    @store(place, around)
    if around != 0 { @store(around + 32, @load(around + 32) + 1) }
}

// Gives the places with the results. Those of pieces that were not started, as one had failed, have a 0 at 8.
fn @async_all(count: int, limit: int, work: int): int {
    if limit < 1 || limit > 1000 { @async_stop(@word("The limit of `async.map` can be 1 to 1000 pieces at once. This one is {limit}.")) }
    let task = @get(46)
    let places = @scratch(count * 24 + 16)
    // How many run, and whether one has failed.
    let group = places + count * 24
    @fill(places, 0, count * 24 + 16)
    if count > 0 { @async_lend() }
    for i in 0..count {
        while @load(group) >= limit { @async_rest(task) }
        while @load(task + 280) == 0 && @load(group + 8) == 0 && !@async_begin(places + i * 24, work, i, group) {
            if @load(group) == 0 { @async_too_many() }
            @async_rest(task)
        }
        if @load(task + 280) == 1 || @load(group + 8) == 1 { break }
    }
    while @load(group) != 0 { @async_rest(task) }
    if @load(task + 280) == 1 { @leave() }
    places
}

// The place of the first one that failed, or one with a list of all results, which only what copies it at once can use.
fn @async_together(places: int, count: int): int {
    let place = @scratch(32 + count * 8)
    let list = place + 16
    @store(place, list)
    @store(place + 8, 2)
    @store(list, 0)
    @store(list + 8, count)
    for i in 0..count {
        if @load(places + i * 24 + 8) > 3 { return places + i * 24 }
        @set_item(list, i, @load(places + i * 24))
    }
    place
}

// The first piece of a task that has failed while nobody waited for it, or 0. Those that ran already when the task heard of another
// failure do not count: it has mostly left then, before it came to the line that waits for them.
fn @async_lost(task: int): int {
    let mut place = @load(task + 256)
    let mut lost = 0
    while place != 0 {
        if @load(place + 8) > 3 && @and(@load(place + 56), 1) == 0 && @load(place + 24) / 1048576 > @load(task + 392) { lost = place }
        place = @load(place + 32)
    }
    lost
}

// Makes a mistake of it, at the line that has started it.
fn @async_tell(place: int) {
    @stop(@load(place + 48), @join(@join(@word("This work has failed, and nobody has waited for it: "), @load(place + 40)), @word(". Take its result with `async.wait`, and a `?` or a `catch`.")))
}

// The end of whoever may have started some: a request, or a piece. Waits for all of them, and says whether none made a mistake.
// `isRight` is whether it has come to its own end. Then one that has failed unheard is a mistake too.
fn @async_settle(isRight: bool): bool {
    let task = @get(46)
    if @load(task + 256) == 0 && @load(task + 264) == 0 && @load(task + 280) == 0 {
        // Most have started nothing.
        @store(task + 392, 0)
        return true
    }
    while @load(task + 264) != 0 { @async_rest(task) }
    if isRight && @load(task + 280) == 0 {
        let lost = @async_lost(task)
        if lost != 0 {
            @guarded(@code(@async_tell), lost)
            // ATTEMPT: @async_mistake(task)
            @store(task + 280, 1)
        }
    }
    let mut place = @load(task + 256)
    while place != 0 {
        let next = @load(place + 32)
        @store(place + 24, 0)
        @store(place + 32, @get(18))
        @set(18, place)
        place = next
    }
    let isWhole = @load(task + 280) == 0
    @store(task + 256, 0)
    @store(task + 280, 0)
    @store(task + 392, 0)
    isWhole
}

// The end of the script or a test, or of what the script does before it is a server for good.
fn @async_end() {
    @async_finish()
    let lost = @async_lost(PROGRAM)
    if lost != 0 { @async_tell(lost) }
}

// The same for the script and a test, at their end and before a server starts, whose workers are copies of this process. The
// results stay, as a handler can remember a piece.
fn @async_finish() {
    let task = @get(46)
    if task != PROGRAM { return }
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
    if task == PROGRAM && @get(21) == 1 {
        @flush() // WRITES: @writes_end() // PROCESSES: @processes_end() // JOIN: @shared_part_with()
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
    // STOPPING: @watch(@get(24))
    // ASYNC MYSQL: @mysql_watch() // ASYNC OPEN: @opens_watch() // ASYNC PROCESSES: @processes_watch() // ASYNC WAIT: @shared_watch() // NET: @nets_watch() // DATAGRAMS: @datagrams_watch()
}

// The connections to the database that the script has already: see mysql.pep. From now on the loop says when something has come.
fn @mysql_watch() {
    let own = @load(@get(46) + 168)
    if own != 0 { @watch(@load(own)) } // EACH: @mysql_watch_busy()
    let d = @get(58)
    if d == 0 || @load(d + 56) != @get(59) { return }
    let mut c = @load(d + 40)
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
    @set(45, PROGRAM)
    @set(21, 0)
}

fn @async_microseconds(): int {
    let time = @scratch(16)
    @call(228, 1, time, 0)
    @load(time) * 1000000 + @load(time + 8) / 1000
}

fn @async_clock() {
    // Not in scratch memory: whoever has just started an async.attempt that waits looks here too, and all behind its end belongs to that.
    let time = @get(46) + 1024
    @call(228, 1, time, 0)
    @set(56, @load(time))
}

fn @async_loop(loop: int) {
    let room = @scratch(3072)
    @async_late(PROGRAM)
    while true {
        let isReady = @get(57) != 0
        // What was printed is there while all of them wait.
        if !isReady { @flush() }
        let before = @get(56)
        let count = @syscall(232, @get(40), room, 256, if isReady { 0 } else { @limit_wait(1000) }, 0, 0)
        @async_clock()
        for i in 0..count {
            let file = @get(41) + @load(room + i * 12 + 4) * 128 // STOPPING: if @load(room + i * 12 + 4) == @get(24) { @async_wake() } // WAIT: if @shared_is_bell(@load(room + i * 12 + 4)) { @shared_ring() }
            // DATAGRAMS: if @load(file) == 4 { @datagram_ready(0, @load(file + 8), @and(@load(room + i * 12), 4294967295)) }
            if @load(file) != 2 { continue } // CLIENTS: if @load(file + 32) != 0 { // CLIENTS: @socket_heard(@load(file + 32)) // CLIENTS: continue // CLIENTS: } // NET: if @load(file + 24) != 0 { // NET: @async_resume(@load(file + 24), 1) // NET: if @load(file) != 2 { continue } // NET: } 
            if @load(file + 8) == 0 { @store(file + 16, 1) } else { @async_resume(@load(file + 8), 1) }
        }
        let mut next = @get(57)
        @set(57, 0)
        while next != 0 {
            let task = next
            next = @load(task + 128)
            @async_resume(task, 1)
        }
        // After what has come, which was there in time.
        if @limit_is_due() { @async_limits() }
        // Once a second, and after that for the same reason.
        if @get(56) != before { @async_tick() }
    }
}

fn @async_tick() {
    let now = @get(56)
    if @load(PROGRAM + 96) < now { @async_resume(PROGRAM, 0) }
    for i in 0..@get(43) {
        let task = @load(@get(42) + i * 8)
        if @load(task + 88) == 2 && @load(task + 96) < now { @async_resume(task, 0) }
        // As in a server: what nobody has used for 3 seconds goes back to Linux.
        if @load(task + 88) == 0 && @load(task + 56) != 0 && @load(task + 56) + 3 < now { @task_rest(task) }
    }
    if @get(12) != 0 { @guarded(@get(12), now) }
}

fn @async_limits() {
    if @limit_ends(PROGRAM, @limit_clock()) { @async_resume(PROGRAM, 0) }
    let mut i = @limit_next(0)
    while i >= 0 {
        @async_resume(@load(@get(42) + i * 8), 0)
        i = @limit_next(i + 1)
    }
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

// In a program with program.stopping, once: goes on with all who sleep.
fn @async_wake() {
    if @load(PROGRAM + 376) == 1 { @async_resume(PROGRAM, 1) }
    for i in 0..@get(43) {
        let task = @load(@get(42) + i * 8)
        if @load(task + 376) == 1 { @async_resume(task, 1) }
    }
}
