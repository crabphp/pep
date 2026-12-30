// What a program does when one answer has ended: http.ended.
//
// An answer has the number of the last function that was given to it, and each function that of the one before it. The request keeps them, so
// an answer can be changed and copied like any other. Each of them is called once, whatever becomes of the answer: one that another took the place of was
// never sent.
//
// The function belongs to the request, so the task has to wait until the answer is gone. For http.stream it is there anyway. For any other
// answer the task sends that itself, @ended_answer, and then waits like a stream whose function is over: see @stream_is_sent.
//
// What follows ENDED in a comment of a library file is a line of its own in a program with this file: see Library.php.
//
// Of the worker, 2336 is a table with how many bytes Linux has taken for each connection, whatever they were, and 2344 how long the head of the last answer
// is. A request has at 248 the first of its functions, each in its owned memory: 0 the next one, 8 its number, 16 the function, 24 the line that
// gave it, 32 the number of the one before it, or 0, 40 whether it belongs to the answer that was sent, 48 only in the first one: how much of the body of a stream was taken.
//
// What is sent has this in the memory of a stream (streams.pep): 176 what the table had when the first byte of this answer came, 184 where on its way out
// the last piece of the body ends, 192 how long that piece is, 200 how long the body is up to there, 208 how much went out with the head and all that
// is around the pieces, 216 whether a file became shorter, and 224 what the table had when the client left.

// Calls `work` once when this answer has ended, with how it did and how many bytes of its body Linux has taken. Outside of a server, as in a test that calls the
// handler, that is at once.
fn http.ended<E>(response: http.Response, work: fn(http.End, int) fails E): http.Response {
    let function = fn(told: int) {
        let call: fn(http.End, int): int = @value(@word(work))
        let value = call(@ended_how(@load(told)), @load(told + 8))
        @ended_failed(@told(work, @failure(work), value))
    }
    if @get(35) == 0 {
        let told = @scratch(16)
        @store(told, 0)
        @store(told + 8, if response.status == 204 || response.status == 304 { 0 } else { response.body.len })
        @invoke(@word(function), told)
        return response
    }
    http.Response { ...response, ended: @ended_keep(@word(function), response.ended) }
}

fn @ended_how(number: int): http.End {
    match number {
        0 -> http.End.Whole
        1 -> http.End.Left
        _ -> http.End.Broken
    }
}

fn @ended_failed(told: int) {
    if told != 0 { @stop(@place(@word("")), @join(@word("The function of this `http.ended` has failed: "), told)) }
}

// As @stream_keep.
fn @ended_keep(function: int, before: int): int {
    let task = @stream_request()
    let own = @get(1)
    @set(1, task + 512)
    let count = @load(@get(1) + 8)
    let one = @own(56)
    @set(37, @get(37) + 1)
    @store(one, @load(task + 248))
    @store(one + 8, @get(37))
    @store(one + 16, @keep_function(function))
    @store(one + 24, @get(60))
    // Only one that was there before this one can come before it.
    @store(one + 32, if before > 0 && before < @get(37) { before } else { 0 })
    @store(one + 40, 0)
    @store(one + 48, 0)
    @store(@get(1) + 8, count)
    @set(1, own)
    @store(task + 248, one)
    @get(37)
}

// Linux has taken so many bytes for this connection.
fn @ended_count(s: int, socket: int, count: int) {
    let place = @load(s + 2336) + socket * 8
    @store(place, @load(place) + count)
}

// The first byte of this answer comes behind all that its connection still has to send.
fn @ended_begins(r: int) {
    let s = @load(r + 8)
    let c = @http_connection(s, @load(r + 16))
    @store(r + 176, @load(@load(s + 2336) + @load(r + 16) * 8) + (if @load(c + 24) == 0 { 0 } else { @load(c + 40) }) + @load(s + 48))
}

// A piece of the body goes out, and `upto` is where in that it ends. All of the one before it is sent by then.
fn @ended_framed(r: int, size: int, upto: int) {
    @store(r + 184, @load(r + 208) + upto)
    @store(r + 192, size)
    @store(r + 200, @load(r + 200) + size)
    @store(r + 208, @load(r + 208) + @load(r + 104))
}

// The client has left. Its number can be that of another connection before the task goes on.
fn @ended_left(r: int) {
    if @load(r + 24) == 0 { @store(r + 224, @load(@load(@load(r + 8) + 2336) + @load(r + 16) * 8)) }
}

// How much of the body Linux has taken: all, but for what is behind the last byte that it took.
fn @ended_taken(r: int): int {
    if @load(r + 176) < 0 { return 0 }
    let all = (if @load(r + 24) == 1 { @load(r + 224) } else { @load(@load(@load(r + 8) + 2336) + @load(r + 16) * 8) }) - @load(r + 176)
    @load(r + 200) - (@load(r + 184) - all).max(0).min(@load(r + 192))
}

// The file that is sent on this connection is shorter than it was.
fn @ended_broke(c: int) {
    let r = @load((if @load(c + 64) == 0 { @get(46) } else { @load(c + 64) }) + 448)
    if r != 0 { @store(r + 216, 1) }
}

// Sends an answer that is no stream, and is written behind `before` in the place for answers. Then calls the functions. `address` is that of the
// response, or 0 when the server has made another one.
fn @ended_answer(s: int, address: int, before: int) {
    let task = @get(46)
    let socket = @load(task + 136)
    let c = @http_connection(s, socket)
    let mut end = 1
    let mut taken = 0
    if @load(task + 208) == 1 && @load(c + 64) != task {
        // The client left while the handler waited, and nobody else may get this.
        @http_emptied(s, @load(s + 48))
        @store(s + 48, 0)
    } else {
        let r = @scratch(232)
        @fill(r, 0, 232)
        @store(r, 1)
        @store(r + 8, s)
        @store(r + 16, socket)
        @store(r + 88, task)
        let size = @load(s + 48) - before - @load(s + 2344) // FILES: let file = @load(task + 408)
        @store(r + 200, size) // FILES: if file != 0 { @store(r + 200, @load(file + 40)) }
        @store(r + 192, @load(r + 200))
        @store(r + 184, @load(s + 2344) + @load(r + 200))
        @store(s + 48, before)
        @ended_begins(r)
        @store(s + 48, before + @load(s + 2344) + size)
        // FILES: if file != 0 { @files_hand_over(task, file, c) }
        // As with a stream, the client counts on it from here on that the connection stays.
        if @load(task + 144) == 1 && @load(s + 96) == 0 { @store(task + 144, 2) }
        @store(task + 448, r)
        if @http_send(s, c, socket) < 0 { @stream_lost(r) }
        @guarded(@code(@stream_is_sent), r)
        @store(task + 448, 0)
        taken = @ended_taken(r)
        end = if @load(r + 216) == 1 { 2 } else if taken == @load(r + 200) && (taken > 0 || @load(r + 24) == 0) { 0 } else { 1 }
    }
    @ended_tell(s, if address == 0 { 0 } else { @ended_of(@value(address)) }, end, taken)
}

fn @ended_of(response: http.Response): int { response.ended }

// Calls all functions of this request. `id` is that of the answer that was sent. Then what the request had open is given back.
fn @ended_tell(s: int, id: int, end: int, taken: int) {
    let task = @get(46)
    let first = @load(task + 248)
    let mut next = id
    while next != 0 {
        let mut one = first
        while one != 0 && @load(one + 8) != next { one = @load(one) }
        // It was given to an answer of another request.
        if one == 0 { break }
        @store(one + 40, 1)
        next = @load(one + 32)
    }
    let mut isRight = true
    let mut one = first
    while one != 0 {
        let mark = @get(0)
        let told = @scratch(24)
        @store(told, if @load(one + 40) == 1 { end } else { 2 })
        @store(told + 8, if @load(one + 40) == 1 { taken } else { 0 })
        @store(told + 16, one)
        let mut isDone = @guarded(@code(@ended_call), told) == 1
        @set(60, 0)
        @task_settle() // ASYNC: if !@async_settle(isDone) { isDone = false } // HOLDS PROCESSES: @processes_over(task)
        // HOLDS: if !isDone { @http_drop_moment(task) }
        if !isDone { isRight = false }
        @set(0, mark)
        one = @load(one)
    }
    @store(task + 248, 0)
    // HOLDS: @http_held_over(task, isRight)
    @store(s + 240, @load(task + 144))
    @store(s + 256, @load(task + 152))
}

fn @ended_call(told: int): int {
    let one = @load(told + 16)
    @set(60, @load(one + 24))
    @invoke(@load(one + 16), told)
    1
}
