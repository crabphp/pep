// Files and standard input line by line, with only a part of them in memory.
//
// Word 15 of the runtime is a table with 64 bytes for each number that Linux gives to an open file: 0 which file.Reader it is
// or 0, 8 its room, 16 how large that is, 24 and 32 from where to where in there is what was read and not given yet, 40
// whether that is the end of the file, 48 the async.attempt that opened it, or 0, 56 the request in a server that did, or 0. The first is standard input. It has no reader, and at 56 how many
// readers there were.
//
// A program can make a file.Reader itself. One that is not in the table is one that was closed.

struct file.Reader { id: int }

// A file to read line by line, with file.line.
fn file.open(path: string): file.Reader fails file.Problem {
    @room(16384)
    // Before the file, which nobody would close when there is no memory for it.
    @lines_table()
    // open: to read, and closed when another program starts.
    let mut opened = @file_call(2, path, 524288, 0)
    if opened == 0 {
        // This program was started without standard input. That number stays free, as it means a reader that is closed. fcntl:
        // the next one from 3 on.
        opened = @syscall(72, 0, 1030, 3, 0, 0, 0)
        @syscall(3, 0, 0, 0, 0, 0, 0)
    }
    if opened == -24 || opened >= 1048576 { fail file.Problem { path: path, problem: "too many files are open. Close each with `file.close`" } }
    if opened < 0 { fail file.Problem { path: path, problem: @file_problem(opened) } }
    let table = @lines_table()
    let count = @load(table + 56) + 1
    @store(table + 56, count)
    let reader = file.Reader { id: count * 1048576 + opened }
    @lines_begin(table + opened * 64, reader.id)
    // ATTEMPT: @async_holds(table + opened * 64 + 48) // HOLDS: @http_holds(table + opened * 64 + 56)
    // Linux opens some things that cannot be read, such as a folder, and says so only here.
    let problem = @lines_more(opened)
    if problem < 0 {
        file.close(reader)
        fail file.Problem { path: path, problem: @file_problem(problem) }
    }
    reader
}

// The next line, without its end, which is \n or \r\n. After the last one the file is closed.
fn file.line(reader: file.Reader): string? {
    let opened = @lines_file(reader.id)
    if opened == 0 { return none }
    let line = @lines_next(opened)
    if line == none { file.close(reader) }
    line
}

// For who does not read up to the end. Then there are no more lines.
fn file.close(reader: file.Reader) {
    let opened = @lines_file(reader.id)
    if opened == 0 { return }
    @lines_close(opened)
}

fn @lines_close(opened: int) {
    let place = @get(15) + opened * 64
    // ATTEMPT: @async_let_go(place + 48)
    // HOLDS: @http_lets_go(place + 56)
    // munmap
    @syscall(11, @load(place + 8), @load(place + 16), 0, 0, 0, 0)
    @store(place, 0)
    @syscall(3, opened, 0, 0, 0, 0, 0)
}

// The files of an async.attempt that is over: closed after a mistake. Linux gives the lowest numbers first, so they come soon.
fn @lines_give_back(attempt: int, isRight: bool) {
    let mut opened = 1
    while @load(attempt + 32) > 0 && @get(15) != 0 && opened < 1048576 {
        let place = @get(15) + opened * 64
        if @load(place) != 0 && @load(place + 48) == attempt {
            // ATTEMPT: if isRight { @async_hand_on(place + 48) }
            if !isRight { @lines_close(opened) }
        }
        opened += 1
    }
}

// The files of a request that is over, or of what it has left them to: closed, or left to `next`.
fn @lines_held_by(owner: int, next: int) {
    let mut opened = 1
    while @load(owner + 496) > 0 && @get(15) != 0 && opened < 1048576 {
        let place = @get(15) + opened * 64
        if @load(place) != 0 && @load(place + 56) == owner {
            if next == 0 { @lines_close(opened) } // HOLDS: if next != 0 { @http_hands_on(place + 56, next) }
        }
        opened += 1
    }
}

// The next line of standard input.
fn program.line(): string? {
    let table = @lines_table()
    if @load(table) == 0 { @lines_begin(table, 1) }
    @lines_next(0)
}

fn @lines_table(): int {
    if @get(15) == 0 { @set(15, @map_memory(67108864)) }
    @get(15)
}

// Its number, or 0 when it is closed.
fn @lines_file(id: int): int {
    let opened = if id < 0 { 0 } else { id % 1048576 }
    if opened == 0 || @get(15) == 0 || @load(@get(15) + opened * 64) != id { 0 } else { opened }
}

fn @lines_begin(place: int, id: int) {
    @fill(place, 0, 48)
    // Number 1 is the standard input.
    let room = @map_memory_for(65536, if id == 1 { -1 } else { id % 1048576 })
    @store(place, id)
    @store(place + 8, room)
    @store(place + 16, 65536)
}

// Until there is more. A task has to hear of that from the loop, and false is when Linux cannot tell the loop about this file:
// then nothing would ever wake the task.
fn @lines_wait(opened: int): bool {
    if @get(46) != @get(45) && @get(41) != 0 {
        @watch(opened)
        // epoll_ctl, to add it once more: it is there already, or it cannot be.
        let mark = @get(0)
        let event = @scratch(16)
        @store(event, 2147491845)
        @store(event + 4, opened)
        let added = @syscall(233, @get(40), 1, opened, event, 0, 0)
        @set(0, mark)
        if added != -17 {
            @unwatch(opened)
            return false
        }
    }
    @wait_for(opened, 0, 3600)
    true
}

// Reads more behind what is there, and gives how much, 0 at the end, or less than 0 for a problem.
fn @lines_more(opened: int): int {
    let place = @get(15) + opened * 64
    let from = @load(place + 24)
    let to = @load(place + 32)
    if to == @load(place + 16) {
        if from > 0 {
            @copy(@load(place + 8), @load(place + 8) + from, to - from)
            @store(place + 24, 0)
            @store(place + 32, to - from)
        } else {
            // mremap: twice the room, wherever that is.
            let room = @syscall(25, @load(place + 8), to, to * 2, 1, 0, 0)
            if room < 0 { @no_memory() }
            @store(place + 8, room)
            @store(place + 16, to * 2)
        }
    }
    // Who is to answer has to see the question first.
    if opened == 0 { @flush() }
    let mut count = -4
    while count == -4 || count == -11 {
        // Reading never waits when whoever started this program has said so.
        if count == -11 && !@lines_wait(opened) { break }
        count = @syscall(0, opened, @load(place + 8) + @load(place + 32), @load(place + 16) - @load(place + 32), 0, 0, 0)
    }
    if count > 0 { @store(place + 32, @load(place + 32) + count) } else if count == 0 { @store(place + 40, 1) }
    count
}

fn @lines_next(opened: int): string? {
    let place = @get(15) + opened * 64
    // How much of the line was looked at already.
    let mut seen = 0
    while true {
        let from = @load(place + 8) + @load(place + 24)
        let length = @load(place + 32) - @load(place + 24)
        let end = seen + @find_byte(from + seen, 10, length - seen)
        if end < length {
            @store(place + 24, @load(place + 24) + end + 1)
            return @value(@copied_text(from, if end > 0 && @load_byte(from + end - 1) == 13 { end - 1 } else { end }))
        }
        if @load(place + 40) == 1 {
            if length == 0 { return none }
            @store(place + 24, @load(place + 32))
            return @value(@copied_text(from, length))
        }
        seen = length
        let count = @lines_more(opened)
        if count < 0 { @stop(@place(@word("")), @word("The next line could not be read: Linux error {-count}.")) }
    }
}

// Copies what was read of standard input and not given yet to the end of scratch memory, and gives how much that is.
fn @lines_rest(to: int): int {
    let table = @lines_table()
    if @load(table) == 0 { return 0 }
    let length = @load(table + 32) - @load(table + 24)
    let room = @scratch(length)
    @copy(to, @load(table + 8) + @load(table + 24), length)
    @store(table + 24, @load(table + 32))
    @set(0, to + length)
    length
}
