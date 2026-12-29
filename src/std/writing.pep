// Files that are written piece by piece, through a buffer. A program gets this file when it names something of it.
//
// Word 39 of the runtime is a table with 64 bytes for each number that Linux gives to an open file: 0 which file.Writer it is or 0, 8 its room of
// 64 KB, with the path as a text behind that, 16 how much of the room is used, 24 the async.attempt that made it, or 0, 32 the request that it
// belongs to, or the script, 40 the next one that is open. The first is none: it has how many there were, at 8 @writes_over for the runtime, and
// the first that is open at 40.
//
// What follows WRITES in a comment is for a program with this file.

// A program can make a file.Writer itself. One that is not in the table is one that is closed.
struct file.Writer { id: int }

// A new file to write with file.put, or one that is there, emptied. With a mode, such as "600", it has that before anything is in it.
fn file.create(path: string, mode: string = ""): file.Writer fails file.Problem {
    let rights = if mode == "" { -1 } else { @file_mode(mode) }
    @room(16384)
    // Before the file, which nobody would close when there is no memory for it.
    if @get(39) == 0 {
        @set(39, @map_memory(67108864))
        @store(@get(39) + 8, @code(@writes_over))
    }
    // open: to write, made when it is not there, emptied but with a mode, and closed when another program starts.
    let mut opened = if mode == "" { @file_call(2, path, 524865, 438) } else { @file_call(2, path, 524353, 384) }
    if opened == 0 {
        // This program was started without standard input. fcntl: the next number from 3 on.
        opened = @syscall(72, 0, 1030, 3, 0, 0, 0)
        @syscall(3, 0, 0, 0, 0, 0, 0)
    }
    if opened == -24 || opened >= 1048576 { fail file.Problem { path: path, problem: "too many files are open. Close each with `file.finish`" } }
    if opened < 0 { fail file.Problem { path: path, problem: @file_problem(opened) } }
    if mode != "" {
        // fchmod and ftruncate
        let mut problem = @syscall(91, opened, rights, 0, 0, 0, 0)
        if problem == 0 { problem = @syscall(77, opened, 0, 0, 0, 0, 0) }
        if problem < 0 {
            @syscall(3, opened, 0, 0, 0, 0, 0)
            fail file.Problem { path: path, problem: @file_problem(problem) }
        }
    }
    let table = @get(39)
    @store(table, @load(table) + 1)
    let writer = file.Writer { id: @load(table) * 1048576 + opened }
    let place = table + opened * 64
    let room = @map_memory_for(65552 + path.len, opened)
    @store(place, writer.id)
    @store(place + 8, room)
    @store(@load(place + 8) + 65544, path.len)
    @copy(@load(place + 8) + 65552, @word(path) + 16, path.len)
    @store(place + 16, 0)
    let task = @get(46)
    @store(place + 24, 0)
    // ATTEMPT: @store(place + 24, @load(task + 352))
    // A piece of work belongs to one of these too.
    @store(place + 32, if @load(task + 344) == 0 { task } else { @load(task + 344) })
    @store(place + 40, @load(table + 40))
    @store(table + 40, place)
    writer
}

// Writes this behind what was put there before. It is in the file after file.finish, or as soon as 64 KB are together.
fn file.put(writer: file.Writer, text: string) fails file.Problem {
    let place = @writes_place(writer.id)
    if place == 0 { @stop(@place(@word("")), @word("This file is closed, after `file.finish`, after a `file.put` that failed, or as the request that made it is over.")) }
    let mut problem = 0
    if text.len > 65536 - @load(place + 16) { problem = @writes_flush(place) }
    if problem == 0 && text.len > 65536 { problem = @writes_out(place, @word(text) + 16, text.len) } else if problem == 0 {
        @copy(@load(place + 8) + @load(place + 16), @word(text) + 16, text.len)
        @store(place + 16, @load(place + 16) + text.len)
    }
    if problem < 0 {
        let path: string = @value(@writes_path(place))
        @writes_close(place)
        fail file.Problem { path, problem: @file_problem(problem) }
    }
}

// Writes what is left and closes the file. Only now all of it is there.
fn file.finish(writer: file.Writer) fails file.Problem {
    let place = @writes_place(writer.id)
    if place == 0 { return }
    let path: string = @value(@writes_path(place))
    let mut problem = @writes_flush(place)
    let closed = @writes_close(place)
    if problem == 0 { problem = closed }
    if problem < 0 { fail file.Problem { path, problem: @file_problem(problem) } }
}

fn @writes_place(id: int): int {
    let opened = if id < 0 { 0 } else { id % 1048576 }
    if opened == 0 || @get(39) == 0 || @load(@get(39) + opened * 64) != id { 0 } else { @get(39) + opened * 64 }
}

// A copy, as the room goes with the file.
fn @writes_path(place: int): int { @copied_text(@load(place + 8) + 65552, @load(@load(place + 8) + 65544)) }

fn @writes_flush(place: int): int {
    let used = @load(place + 16)
    @store(place + 16, 0)
    @writes_out(place, @load(place + 8), used)
}

// 0, or less for a problem.
fn @writes_out(place: int, from: int, size: int): int {
    let mut at = 0
    while at < size {
        let count = @syscall(1, (place - @get(39)) / 64, from + at, size - at, 0, 0, 0)
        if count == -4 { continue }
        if count < 0 { return count }
        at += count
    }
    0
}

fn @writes_close(place: int): int {
    let mut before = @get(39)
    while @load(before + 40) != 0 && @load(before + 40) != place { before = @load(before + 40) }
    if @load(before + 40) == place { @store(before + 40, @load(place + 40)) }
    // munmap
    @syscall(11, @load(place + 8), 65552 + @load(@load(place + 8) + 65544), 0, 0, 0, 0)
    @store(place, 0)
    @syscall(3, (place - @get(39)) / 64, 0, 0, 0, 0, 0)
}

// The end of a request, or with the number of its task that of the script: what nobody has finished is written and closed.
fn @writes_over(task: int) {
    // STREAM WRITING: if @load(task + 504) == 1 { return }
    let mut place = @load(@get(39) + 40)
    while place != 0 {
        let next = @load(place + 40)
        if @load(place + 32) == task {
            let path = @writes_path(place)
            let mut problem = @writes_flush(place)
            let closed = @writes_close(place)
            if problem == 0 { problem = closed }
            if problem < 0 { @stop(@word(""), @join(@join(@join(@word("`"), path), @word("` could not be written: ")), @word(@file_problem(problem)))) }
        }
        place = next
    }
}

// The end of the script or a test.
fn @writes_end() { if @get(39) != 0 { @writes_over(@get(46)) } }

// Those of an async.attempt that is over: written and closed after a mistake. Else they belong to the one around it.
fn @writes_give_back(task: int, attempt: int, isRight: bool) {
    if attempt == 0 || attempt != @load(task + 336) || @get(39) == 0 { return }
    let mut place = @load(@get(39) + 40)
    while place != 0 {
        let next = @load(place + 40)
        if @load(place + 24) == attempt {
            if isRight { @store(place + 24, @load(attempt + 40)) } else {
                @writes_flush(place)
                @writes_close(place)
            }
        }
        place = next
    }
}
