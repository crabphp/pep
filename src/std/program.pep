// The program itself: what it was started with, and its end.
//
// Word 9 of the runtime is where Linux put all that: how many arguments, the
// place of each, a 0, and the place of each variable of the environment, and a 0.

// What stands after the name of the file: `pep run hello.pep Dau`.
fn program.args(): list<string> {
    let start = @get(9)
    let mut all: list<string> = []
    for i in 1..@load(start) {
        let from = @load(start + 8 + i * 8)
        let length = @find_byte(from, 0, 1048576)
        let argument: string = @value(@copied_text(from, length))
        all.push(argument)
    }
    all
}

// A variable of the environment, such as `DATABASE_URL`.
fn program.env(name: string): string? {
    let wanted = @word(name + "=")
    let mut at = @get(9) + 16 + @load(@get(9)) * 8
    while @load(at) != 0 {
        let from = @load(at)
        let length = @find_byte(from, 0, 1048576)
        if length > name.len && @equal(from, wanted + 16, name.len + 1) == 1 {
            return @value(@copied_text(from + name.len + 1, length - name.len - 1))
        }
        at += 8
    }
    none
}

// The number that Linux gave this process. In a request it is that of the worker which answers it.
fn program.processId(): int { @call(39, 0, 0, 0) }

// What the program says once and any function of any file reads later, in this process: `program.keep("money.currency", "EUR")`.
//
// The script's own task has at 1112 where that is, or 0. It is 1 MB from Linux, of which only what was used is real, and stays there for good:
// first where its end is, and from 8 on what is kept, one behind the other: [length of the name][length of the text][name][text], filled up to 8.
// What gets another text is taken out, all behind it moves down, and the new one comes last. So nothing is left over, and no address into it
// may leave this file: `program.kept` gives a copy. Nothing in here waits, so no piece of work ever sees half of a change.
fn program.keep(name: string, value: string) {
    if @load(PROGRAM + 1112) == 0 {
        let new = @map_memory(1048576)
        @store(new, new + 8)
        @store(PROGRAM + 1112, new)
    }
    let kept = @load(PROGRAM + 1112)
    let old = @kept_place(name)
    let oldSize = if old == 0 { 0 } else { @kept_size(@load(old), @load(old + 8)) }
    let end = @load(kept) - oldSize
    let size = @kept_size(name.len, value.len)
    if end + size > kept + 1048576 {
        @stop(@place(@word("")), @word("`program.keep` has room for 1 MB of names and texts together, and this text of {value.len} bytes does not fit any more. What is large or grows belongs into a file, a database or `shared`."))
    }
    if old != 0 { @copy(old, old + oldSize, end - old) }
    @store(end, name.len)
    @store(end + 8, value.len)
    @copy(end + 16, @word(name) + 16, name.len)
    @copy(end + 16 + name.len, @word(value) + 16, value.len)
    @store(kept, end + size)
}

fn program.kept(name: string): string? {
    let place = @kept_place(name)
    if place == 0 { none } else { @value(@copied_text(place + 16 + name.len, @load(place + 8))) }
}

fn @kept_size(name: int, value: int): int { (16 + name + value + 7) / 8 * 8 }

// Where the one with this name is, or 0.
fn @kept_place(name: string): int {
    let kept = @load(PROGRAM + 1112)
    if kept == 0 { return 0 }
    let mut at = kept + 8
    while at < @load(kept) {
        if @load(at) == name.len && @equal(at + 16, @word(name) + 16, name.len) == 1 { return at }
        at += @kept_size(@load(at), @load(at + 8))
    }
    0
}

// All that comes in on standard input, up to its end, whatever bytes it has.
fn program.input(): string {
    let text = @scratch(16)
    let mut length = 0
    // LINES: length = @lines_rest(text + 16)
    while true {
        let to = @scratch(65536)
        let count = @syscall(0, 0, text + 16 + length, 65536, 0, 0, 0)
        if count > 0 { length += count }
        @set(0, text + 16 + length)
        // Reading never waits when whoever started this program has said so. // ASYNC: if count == -11 { @async_watch(0) }
        if count == -11 { @wait_for(0, 0, 3600) }
        if count <= 0 && count != -4 && count != -11 { break }
    }
    @store(text, 0)
    @store(text + 8, length)
    @value(text)
}

// Writes a line to standard error, for what is not part of the result. In one piece, as other processes write there too.
fn program.warn(text: string) {
    // What was printed before comes out before it.
    @flush()
    let line = text + "\n"
    let from = @word(line) + 16
    let mut at = 0
    while at < line.len {
        let count = @syscall(1, 2, from + at, line.len - at, 0, 0, 0)
        if count > 0 { at += count } else if count != -4 { return }
    }
}

// Ends the program. 0 says that all went well. A request of a server is a task of its own in a process that has others,
// so there it is a mistake like any other, and ends only that request.
fn program.exit(status: int): never { // ASYNC: @async_exit(status)
    if @get(46) != @get(45) {
        @stop(@place(@word("")), @word("`program.exit` inside a request would end those of others too. Give a response with a status such as 500. A server is stopped from outside, with Ctrl+C or a TERM signal."))
    }
    @flush() // WRITES: @writes_end() // PROCESSES: @processes_end() // JOIN: @shared_part_with()
    // It does not come back from there, which the compiler cannot know.
    while true { @syscall(231, status, 0, 0, 0, 0, 0) }
}

// For who has used the command wrongly: says what is wrong and how to use it on standard error, and ends with the status 2.
fn program.wrongUse(problem: string, usage: string): never {
    program.warn((if problem == "" { "" } else { problem + "\n" }) + @usage_text(usage))
    program.exit(2)
}

// More lines than one stand below each other.
fn @usage_text(usage: string): string { "Usage: " + usage.replace("\n", "\n       ") }
