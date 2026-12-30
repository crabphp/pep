// Other programs that run beside this one, while that goes on: program.start and what belongs to it. How one is started is in run.pep.
//
// What a program writes comes through two pipes. Nothing reads those in the background, as a script has nobody who could: only the functions
// below do, all that they need and no more, so what nobody asks for waits in Linux, and the program with it. What was read and not given yet
// has a place in memory, up to some 60 MB of each pipe. Nothing of it is ever dropped: what does not fit waits in the pipe, @process_is_full, and whoever would wait
// for ever then hears so.
//
// Two tasks can wait for the same program. They stand in a row, and the first one that goes on lets all others look again.
//
// A program belongs to the script or the request that started it, or to an async.attempt in there, as a file from file.open does. Linux tells it with
// TERM when this process is gone, however that ended. For those that do not listen there is one more process, @process_guard, which waits for the
// same moment and ends what is left two seconds later. It starts with the first program, and again with the next one when somebody has killed it. All it knows is
// the table, and all it keeps is a few pages: see @process_guarding.
//
// What follows PROCESSES in a comment of a library file is a line of its own in a program with this file, and a comment with ASYNC PROCESSES, ATTEMPT
// PROCESSES, HOLDS PROCESSES or STREAM PROCESSES only when it has that part as well: see Library.php.
//
// The script's own task has at 1064 the table, which only the process that made it uses, and its guard sees: 0 the number of that process, 8 that of
// the guard, 16 how many programs were ever started, 24 how many places were ever used, 64 to 256 and 512 to 2048 room for calls of Linux. From 4096 on are 2000 places
// with 256 bytes: 0 which one it is, or 0, 8 its number in Linux, 16 its status, or -1, 24 whether its files are open, 32 the file that says when it is over, 40 the
// async.attempt it belongs to, or 0, 48 the request, or 0, 56 the first task that waits for it, 72 the
// memory for what was read, or 0, 80 how many tasks wait for it or are about to look, 88 whether its result was given, 176 how much it is that nobody
// had got when it was over, 184 when Linux started it. For the output from 96 on, and for the errors from 136 on: 0 the file, or -1, 8 and 16 from where to
// where there is something that nobody has got, 24 how far that has no end of a line, 32 where the result starts. A task has at 1072 the next one in the row.

// `id` is its number in Linux. `number` means something only here, and the checker lets nobody else make one.
struct program.Process { id: int, command: string, number: int }

// Starts it and goes on. With `shown` it writes to where this program writes, and there is nothing to read.
fn program.start(command: string, arguments: list<string> = [], env: map<string, string> = [], input: string = "", shown: bool = false): program.Process fails program.Problem {
    let files = @run_files(command)
    let places = @run_places(files)
    let given = @run_arguments([@run_name(command)] + arguments)
    let around = @run_environment(@run_env(command, env))
    let refused = @run_refused(places, given, around)
    if refused != "" { fail program.Problem { command, problem: refused } }
    // From here on nothing may run out of memory: see @run.
    @room(16384)
    // ATTEMPT: @limit_look()
    let table = @processes_table()
    if table < 0 { fail program.Problem { command, problem: @run_problem(table) } }
    let p = @process_place(table)
    if p == 0 { fail program.Problem { command, problem: "100 programs of `program.start` run already" } }
    // Two numbers for each: to read and to write. -1 is none.
    let pipes = @scratch(16)
    @store(pipes, -1)
    @store(pipes + 8, -1)
    let from = @memory_file(@word(input) + 16, input.len)
    let room = if shown { 0 } else { @syscall(9, 0, 134217728, 3, 16418, -1, 0) }
    let mut problem = from.min(room)
    for i in 0..2 {
        // pipe2: closed when another program starts.
        if !shown && problem >= 0 { problem = @call(293, pipes + i * 8, 524288, 0) }
    }
    let id = if problem < 0 { problem } else if shown { @run_spawn(places, files.len, given, around, from, -1, -1) } else { @run_spawn(places, files.len, given, around, from, @run_file(pipes, 1), @run_file(pipes, 3)) }
    @call(3, from, 0, 0)
    @call(3, @run_file(pipes, 1), 0, 0)
    @call(3, @run_file(pipes, 3), 0, 0)
    let mut ended = if id < 0 { id } else { @process_open(id) }
    // The loop has room for so many: see @watch.
    if ended.max(if shown { 0 } else { @run_file(pipes, 0).max(@run_file(pipes, 2)) }) > 65535 {
        if ended >= 0 { @call(3, ended, 0, 0) }
        ended = -24
    }
    if ended < 0 {
        if id > 0 {
            @call(62, id, 9, 0)
            @run_status(id, 0)
        }
        @call(3, @run_file(pipes, 0), 0, 0)
        @call(3, @run_file(pipes, 2), 0, 0)
        if room > 0 { @call(11, room, 134217728, 0) }
        fail program.Problem { command, problem: @run_problem(ended) }
    }
    @fill(p, 0, 256)
    @store(p + 72, room)
    @store(p + 32, ended)
    @store(p + 16, -1)
    @store(p + 8, id)
    @store(p + 184, @process_began(id, table + 512))
    for i in 0..2 {
        let file = if shown { -1 } else { @run_file(pipes, i * 2) }
        @store(p + 96 + i * 40, file)
        // fcntl: reading never waits.
        if file >= 0 { @call(72, file, 4, 2048) }
    }
    @store(p + 24, 1)
    @store(table + 16, @load(table + 16) + 1)
    @store(p, @load(table + 16) * 4096 + (p - table - 4096) / 256)
    // ATTEMPT: @async_holds(p + 40) // HOLDS: @http_holds(p + 48)
    @process_watch(p)
    program.Process { id, command, number: @load(p) }
}

// The next line that it has written, to standard output or to standard error, or `none` after the last.
fn program.nextLine(process: program.Process, seconds: int? = none): string? fails program.Problem {
    let p = @process_of(process)
    let end = @process_limit(seconds, "program.nextLine")
    let mut isLate = false
    while true {
        // Nothing more is read while one of them has a whole line, so none of the two can hide the other.
        for i in 0..2 {
            let line = @process_line(p, i)
            if line != none { return line }
        }
        // It may run on without them.
        if @load(p + 96) < 0 && @load(p + 136) < 0 { return none }
        if @process_is_full(p, 0) || @process_is_full(p, 1) { fail program.Problem { command: process.command, problem: "it wrote a line of more than 60 MB" } }
        if isLate { fail program.Problem { command: process.command, problem: "it wrote no whole line within " + @process_seconds(seconds ?? 0) } }
        let isNew = @process_look(p, 1)
        isLate = @process_goes_on(p, end, isNew)
    }
}

// What it has written to standard output and nobody has got yet, without waiting for more.
fn program.output(process: program.Process): string { @process_said(@process_of(process), 0) }

// The same for standard error.
fn program.errors(process: program.Process): string { @process_said(@process_of(process), 1) }

// Sends it a signal, such as "HUP".
fn program.signal(process: program.Process, name: string) {
    let number = @process_signal_number(name)
    if number == 0 {
        @stop(@place(@word("")), @word("There is no signal `{name}` here. It can be HUP, INT, QUIT, KILL, USR1, USR2, ALRM, TERM, CONT, STOP, TSTP or WINCH."))
    }
    @process_tell(@process_of(process), number)
}

// Waits until it is over. After so many seconds it fails, and the program runs on.
fn program.wait(process: program.Process, seconds: int? = none): program.Result fails program.Problem {
    let p = @process_of(process)
    if !@process_until(p, if seconds == none { -2 } else { @process_limit(seconds, "program.wait") }) {
        let isFull = @process_is_full(p, 0) || @process_is_full(p, 1)
        fail program.Problem { command: process.command, problem: if isFull { "it has written more than 60 MB that nobody has read, and waits for that" } else { "it still runs after " + @process_seconds(seconds ?? 0) } }
    }
    @process_result(p)
}

// Asks it to end, with a TERM signal, and ends it with KILL when it still runs after so many seconds.
fn program.stop(process: program.Process, seconds: int = 10): program.Result {
    let p = @process_of(process)
    let end = @process_limit(seconds, "program.stop")
    @process_tell(p, 15)
    if !@process_until(p, end) { @process_end_now(p) }
    @process_result(p)
}

// Ends it at once, in the middle of whatever it does, with a KILL signal.
fn program.kill(process: program.Process): program.Result {
    let p = @process_of(process)
    @process_end_now(p)
    @process_result(p)
}

fn @process_seconds(seconds: int): string { if seconds == 1 { "1 second" } else { "{seconds} seconds" } }

// Until when, in the milliseconds of @process_clock, or -1 for as long as it takes.
fn @process_limit(seconds: int?, name: string): int {
    let count = seconds ?? return -1
    if count < 0 || count > 31536000 { @stop(@place(@word("")), @word("The time of `{name}` can be 0 to 31536000 seconds, which is a year. This one is {count}.")) }
    @process_clock() + count * 1000
}

// The table

// That of this process, or 0. A worker of a server has a copy of what the script had, and that is none of its own.
fn @processes(): int {
    let table = @load(PROGRAM + 1064)
    if table != 0 && @load(table) == @call(39, 0, 0, 0) { table } else { 0 }
}

// The same, made when there is none yet, or below 0 why there can be none.
fn @processes_table(): int {
    let mut table = @processes()
    // wait4: whether the guard is still there.
    if table != 0 && @syscall(61, @load(table + 8), 0, 1, 0, 0, 0) == 0 { return table }
    let isNew = table == 0
    // mmap: shared, for the guard.
    if isNew { table = @syscall(9, 0, 516096, 3, 33, -1, 0) }
    if table < 0 { return table }
    @store(table, @call(39, 0, 0, 0))
    let guard = @process_guard(table)
    if guard < 0 {
        if isNew { @call(11, table, 516096, 0) }
        return guard
    }
    @store(table + 8, guard)
    @store(PROGRAM + 1064, table)
    table
}

// A place for one more, or 0 when 100 run. What is known of those that are over stays until nothing else is free, or until all of them together
// have more than 100 MB.
fn @process_place(table: int): int {
    let mut free = 0
    let mut running = 0
    let mut kept = 0
    for i in 0..@load(table + 24) {
        let p = table + 4096 + i * 256
        if @load(p) == 0 {
            free = p
            continue
        }
        // Whoever starts many and never asks for them has no files left otherwise.
        @process_check(p)
        if @load(p + 24) == 1 { running += 1 } else { kept += @load(p + 176) }
    }
    while kept > 104857600 {
        let first = @process_oldest(table)
        if first == 0 { break }
        kept -= @load(first + 176)
        @process_forget(first)
        free = first
    }
    if running >= 100 { return 0 }
    if free != 0 { return free }
    let count = @load(table + 24)
    if count < 2000 {
        @store(table + 24, count + 1)
        return table + 4096 + count * 256
    }
    let first = @process_oldest(table)
    if first != 0 { @process_forget(first) }
    first
}

// Of those that are over, whom nobody will miss first: the oldest whose result was given, or else the oldest, but never the last one that was started.
// 0 when there is none.
fn @process_oldest(table: int): int {
    let mut first = 0
    for i in 0..@load(table + 24) {
        let p = table + 4096 + i * 256
        if @load(p) == 0 || @load(p + 24) == 1 || @load(p + 80) != 0 || @load(p) / 4096 == @load(table + 16) { continue }
        if first == 0 || @load(p + 88) > @load(first + 88) || (@load(p + 88) == @load(first + 88) && @load(p) < @load(first)) { first = p }
    }
    first
}

fn @process_of(process: program.Process): int {
    let table = @processes()
    let p = table + 4096 + process.number % 4096 * 256
    if table == 0 || @load(p) != process.number {
        @stop(@place(@word("")), @word("`{process.command}` is not known here any more. A program of `program.start` is ended with the script, the request or the `async.attempt` that started it, and only that can ask about it. Of those that are over the last 1000 are kept, and 100 MB of what they wrote."))
    }
    p
}

// Nobody asks for it any more. It is over, or belongs to another user who lets nobody end it.
fn @process_forget(p: int) {
    for i in 0..3 { @process_close(p + if i == 0 { 32 } else { 56 + i * 40 }) }
    if @load(p + 72) != 0 { @call(11, @load(p + 72), 134217728, 0) }
    // ATTEMPT: @async_let_go(p + 40) // HOLDS: @http_lets_go(p + 48)
    @store(p, 0)
}

// Reading. Nothing from here on takes scratch memory, but for what gives a text: it also runs after a mistake that has used up all of that.

// Reads what there is, but no more than so many times 64 KB of each. Whether there was anything.
fn @process_look(p: int, times: int): bool {
    @process_check(p)
    if @load(p + 24) == 0 { return true }
    let output = @process_read(p, 0, times)
    let errors = @process_read(p, 1, times)
    output || errors
}

// Whether it is over. Then all that it has written is in the pipes, and what it has started itself may write on: so only as much is read as those can hold.
fn @process_check(p: int) {
    if @load(p + 24) == 0 { return }
    if @load(p + 16) < 0 {
        let status = @run_over(@load(p + 8), 0, @load(PROGRAM + 1064) + 128)
        if status == -1 { return }
        // Below 0 is one that something else in this process has waited for, and that nobody knows any more.
        @store(p + 16, status.max(0))
    }
    for i in 0..2 {
        @process_read(p, i, 17)
        @process_close(p + 96 + i * 40)
    }
    @process_close(p + 32)
    @store(p + 24, 0)
    // Only the pages with what nobody has got stay. What is behind the end was used before.
    @store(p + 176, 0)
    for i in 0..2 {
        let s = p + 96 + i * 40
        let base = @load(p + 72) + i * 67108864
        @store(p + 176, @load(p + 176) + @load(s + 16) - @load(s + 8))
        if @load(p + 72) != 0 {
            @forget(base, @load(s + 8))
            @forget(base + @load(s + 16), 67108864 - @load(s + 16))
        }
    }
    @process_wake(p)
}

fn @process_read(p: int, index: int, times: int): bool {
    let s = p + 96 + index * 40
    let base = @load(p + 72) + index * 67108864
    let mut isNew = false
    let mut left = times
    while left > 0 && @load(s) >= 0 {
        // Once it is over there is room for all that a pipe can hold.
        if @load(s + 16) + 65536 > 65994752 && @load(p + 16) < 0 {
            if @process_is_full(p, index) { return isNew }
            @process_move(s, base)
        }
        let count = @call(0, @load(s), base + @load(s + 16), 65536)
        if count == -4 { continue }
        if count == -11 { break }
        isNew = true
        left -= 1
        if count <= 0 { @process_close(s) } else { @store(s + 16, @load(s + 16) + count) }
    }
    isNew
}

// Whether nobody has got the more than 60 MB that are here, so that nothing more is read of this pipe: 17 times 64 KB less than the place has, less what makes it worth
// to move the rest.
fn @process_is_full(p: int, index: int): bool {
    let s = p + 96 + index * 40
    @load(s) >= 0 && @load(s + 16) + 65536 > 65994752 && @load(s + 8) < 1048576
}

// Moves what nobody has got to the start.
fn @process_move(s: int, base: int) {
    let from = @load(s + 8)
    let length = @load(s + 16) - from
    @copy(base, base + from, length)
    @store(s + 8, 0)
    @store(s + 16, length)
    @store(s + 24, (@load(s + 24) - from).max(0))
}

// `place` is where the number of the file is.
fn @process_close(place: int) {
    let file = @load(place)
    if file < 0 { return }
    @unwatch(file)
    @call(3, file, 0, 0)
    @store(place, -1)
}

// The next whole line of one of them, or what is behind the last one when nothing more can come.
fn @process_line(p: int, index: int): string? {
    let s = p + 96 + index * 40
    let base = @load(p + 72) + index * 67108864
    let from = @load(s + 8)
    let to = @load(s + 16)
    let seen = from.max(@load(s + 24))
    let end = seen + @find_byte(base + seen, 10, to - seen)
    if end == to {
        @store(s + 24, to)
        if @load(s) >= 0 || from == to { return none }
    }
    let line: string = @value(@copied_text(base + from, if end < to && end > from && @load_byte(base + end - 1) == 13 { end - 1 - from } else { end - from }))
    @process_taken(p, index, to.min(end + 1))
    line
}

fn @process_said(p: int, index: int): string {
    @process_look(p, 16)
    let s = p + 96 + index * 40
    let text: string = @value(@copied_text(@load(p + 72) + index * 67108864 + @load(s + 8), @load(s + 16) - @load(s + 8)))
    @process_taken(p, index, @load(s + 16))
    text
}

// All before `upto` was given.
fn @process_taken(p: int, index: int, upto: int) {
    let s = p + 96 + index * 40
    let wasFull = @process_is_full(p, index)
    @store(s + 8, upto)
    // It can be read again, and Linux tells nobody a second time that something is there.
    if wasFull { @process_wake(p) }
    // Once it is over the result may still start somewhere before that.
    if upto < @load(s + 16) || @load(p + 24) == 0 { return }
    if upto > 1048576 { @forget(@load(p + 72) + index * 67108864, upto) }
    @store(s + 8, 0)
    @store(s + 16, 0)
    @store(s + 24, 0)
}

// The first time it is what nobody has got by then, and later the same.
fn @process_result(p: int): program.Result {
    if @load(p + 88) == 0 {
        for i in 0..2 {
            @store(p + 128 + i * 40, @load(p + 104 + i * 40))
            @store(p + 104 + i * 40, @load(p + 112 + i * 40))
        }
        @store(p + 88, 1)
    }
    program.Result { status: @load(p + 16), output: @process_rest_of(p, 0), errors: @process_rest_of(p, 1) }
}

fn @process_rest_of(p: int, index: int): string {
    let s = p + 96 + index * 40
    @value(@copied_text(@load(p + 72) + index * 67108864 + @load(s + 32), @load(s + 16) - @load(s + 32)))
}

// Waiting

// Waits until it is over, and false when it still runs at that time. -1 is for as long as it takes, and -2 the same, but not when it waits itself until somebody reads.
fn @process_until(p: int, end: int): bool {
    let mut isLate = false
    while @load(p + 24) == 1 {
        if isLate { return false }
        let isNew = @process_look(p, 16)
        if end == -2 && (@process_is_full(p, 0) || @process_is_full(p, 1)) { return false }
        isLate = @process_goes_on(p, end, isNew)
    }
    true
}

// After a look: lets others go on when there was something, and else waits for more. Whether the time is over.
fn @process_goes_on(p: int, end: int, isNew: bool): bool {
    // The time of an async.attempt, unless that of this call was over first. Nobody stands in the row or keeps the place here, and what was read stays.
    // ATTEMPT: if end < 0 || @limit_first(end) != end { @limit_look() }
    let left = if end < 0 { 3600000 } else { (end - @process_clock()).min(3600000) }
    if left <= 0 { return true }
    // Until it has looked again nobody else may get this place.
    @store(p + 80, @load(p + 80) + 1)
    if isNew { @task_turn() } else { @process_rest(p, left) }
    @store(p + 80, @load(p + 80) - 1)
    false
}

// Until something comes, it is over or so many milliseconds are.
fn @process_rest(p: int, time: int) {
    let task = @get(46)
    if task == @get(45) {
        // What was printed is there meanwhile.
        @flush()
        @process_poll(p, time)
        return
    }
    @store(task + 1072, @load(p + 56))
    @store(p + 56, task)
    @process_wakes(p, task)
    // ASYNC: @limit_arm(@limit_first(@process_clock() + time))
    @task_wait((time + 999) / 1000)
    @process_wake(p)
}

// Whom the loop wakes when one of its files has something.
fn @process_wakes(p: int, task: int) {
    if @get(41) == 0 { return }
    for i in 0..3 { if @process_file(p, i) >= 0 { @store(@get(41) + @process_file(p, i) * 128 + 8, task) } }
}

// All that wait for it look again.
fn @process_wake(p: int) {
    @process_wakes(p, 0)
    let mut next = @load(p + 56)
    @store(p + 56, 0)
    while next != 0 {
        let task = next
        next = @load(task + 1072)
        if task != @get(46) { @task_ready(task) }
    }
}

fn @process_watch(p: int) { for i in 0..3 { if @process_file(p, i) >= 0 { @watch(@process_file(p, i)) } } }

// The one that says when it is over, and the two that it writes to.
fn @process_file(p: int, index: int): int { @load(p + if index == 0 { 32 } else { 56 + index * 40 }) }

// The script gets a loop. From now on that says when something has come.
fn @processes_watch() {
    let table = @processes()
    if table == 0 { return }
    for i in 0..@load(table + 24) {
        let p = table + 4096 + i * 256
        if @load(p) != 0 && @load(p + 24) == 1 { @process_watch(p) }
    }
}

// The end

fn @process_end_now(p: int) {
    @process_tell(p, 9)
    @process_until(p, -1)
}

// Ends all whose place has this owner at `at`, or all there are when that is 0.
fn @processes_finish(at: int, owner: int) {
    let table = @processes()
    if table == 0 { return }
    let count = @load(table + 24)
    // First all are told, so they have the same two seconds.
    for i in 0..count {
        let p = table + 4096 + i * 256
        if @load(p) != 0 && (at == 0 || @load(p + at) == owner) { @process_tell(p, 15) }
    }
    let end = @process_clock() + 2000
    for i in 0..count {
        let p = table + 4096 + i * 256
        if @load(p) == 0 || (at != 0 && @load(p + at) != owner) { continue }
        // Nobody can end one of another user, such as with sudo, and nobody may wait for that for ever.
        if !@process_until(p, end) && @process_tell(p, 9) >= 0 { @process_until(p, -1) }
        @process_forget(p)
    }
}

// The end of the script. Whoever waits in it now is not asked any more.
fn @processes_end() {
    let table = @processes()
    if table == 0 { return }
    @set(45, @get(46))
    @processes_finish(0, 0)
    // It would find nothing to do and end right after this process. But until then nobody could write to the file of the program, such as to build it again.
    if @syscall(61, @load(table + 8), 0, 1, 0, 0, 0) == 0 { @end_now(@load(table + 8)) }
}

// The end of a request, but for its stream, before the first byte of its answer: this may wait.
fn @processes_over(task: int) { if @load(task + 496) != 0 && @load(task + 504) == 0 { @processes_finish(48, task) } }

// Those of an async.attempt that is over: ended after a mistake.
fn @processes_give_back(attempt: int, isRight: bool) {
    let table = @processes()
    if table == 0 { return }
    if !isRight { @processes_finish(40, attempt) }
    for i in 0..@load(table + 24) {
        let p = table + 4096 + i * 256
        if @load(p) != 0 && @load(p + 40) == attempt {
            // ATTEMPT: @async_hand_on(p + 40)
        }
    }
}

// The process that watches over workers waits for the end of any process: see watch.pep. `how` is what Linux says about it.
fn @process_reaped(id: int, how: int) {
    let table = @processes()
    if table == 0 { return }
    for i in 0..@load(table + 24) {
        let p = table + 4096 + i * 256
        if @load(p) != 0 && @load(p + 8) == id && @load(p + 16) < 0 { @store(p + 16, if how % 128 != 0 { 128 + how % 128 } else { how / 256 }) }
    }
}

// Linux: all numbers of calls, signals and layouts that only this file needs. The others are in run.pep, beside what they are for.

// pidfd_open: a file that can be read once the process is over, closed when another program starts. It stays that process, also when its number has a new owner.
fn @process_open(id: int): int { @call(434, id, 0, 0) }

// pidfd_send_signal, and below 0 when this program may not do that. When it is over already nobody gets it.
fn @process_tell(p: int, signal: int): int {
    @process_check(p)
    if @load(p + 24) == 1 { @syscall(424, @load(p + 32), signal, 0, 0, 0, 0) } else { 0 }
}

fn @process_signal_number(name: string): int {
    match name {
        "HUP" -> 1
        "INT" -> 2
        "QUIT" -> 3
        "KILL" -> 9
        "USR1" -> 10
        "USR2" -> 12
        "ALRM" -> 14
        "TERM" -> 15
        "CONT" -> 18
        "STOP" -> 19
        "TSTP" -> 20
        "WINCH" -> 28
        _ -> 0
    }
}

// Milliseconds that no change of the time of day changes: clock_gettime.
fn @process_clock(): int {
    // A place that is there also before the first program.
    @process_clock_at(PROGRAM + 1080)
}

fn @process_clock_at(time: int): int {
    @call(228, 1, time, 0)
    @load(time) * 1000 + @load(time + 8) / 1000000
}

// When the process with this number was started, in the hundredths of a second that Linux counts, or 0 when there is none or Linux does not say: together with the
// number that is one process for ever. `room` is 1536 bytes.
fn @process_began(id: int, room: int): int {
    let mut size = 1
    let mut rest = id
    while rest > 9 {
        rest /= 10
        size += 1
    }
    @copy(room, @word("/proc/") + 16, 6)
    rest = id
    for i in 0..size {
        @store_byte(room + 5 + size - i, 48 + rest % 10)
        rest /= 10
    }
    @copy(room + 6 + size, @word("/stat") + 16, 5)
    @store_byte(room + 11 + size, 0)
    // open: to read, and closed when another program starts.
    let opened = @call(2, room, 524288, 0)
    if opened < 0 { return 0 }
    let mut at = room + @call(0, opened, room, 1536)
    let end = at
    @call(3, opened, 0, 0)
    // The name of the program stands in ( ) and can have any byte in it. The 20th word behind that is what is wanted.
    while at > room && @load_byte(at - 1) != 41 { at -= 1 }
    for i in 0..20 { at += @find_byte(at, 32, (end - at).max(0)) + 1 }
    let mut began = 0
    while at < end && @load_byte(at) > 47 {
        began = began * 10 + @load_byte(at) - 48
        at += 1
    }
    began
}

// poll: for each the file, and in the higher half that it waits to read. It passes over a number below 0.
fn @process_poll(p: int, time: int) {
    let asked = @load(PROGRAM + 1064) + 64
    for i in 0..3 { @store(asked + i * 8, if @process_file(p, i) < 0 || (i > 0 && @process_is_full(p, i - 1)) { 4294967295 } else { @process_file(p, i) + 4294967296 }) }
    @call(7, asked, 3, time)
}

// PAGE_SIZE on ARM, where the kernel is built with pages of 4, 16 or 64 KB: see Target::pageSize(). It says so behind the environment, in pairs: 6 is the size of a page.
// Word 9 is where the arguments are, see program.pep.
fn @process_page(): int {
    let mut at = @get(9) + 16 + @load(@get(9)) * 8
    while @load(at) != 0 { at += 8 }
    at += 8
    while @load(at) != 0 && @load(at) != 6 { at += 16 }
    if @load(at) == 6 { @load(at + 8) } else { 65536 }
}

// Only for ARM: munmap from here to the end of all addresses. How many there are depends on the kernel, 2^48 at most unless a program asks for more, and Linux refuses
// a range that goes beyond them (-22). So this asks for half as many until it is right.
fn @process_unmap(from: int) {
    let mut end = 281474976710656
    while end > from && @call(11, from, end - from, 0) == -22 { end /= 2 }
}

// Starts the process that ends what does not end by itself when this one is gone. Its number, or below 0 why there is none.
fn @process_guard(table: int): int {
    // fork
    let id = @call(57, 0, 0, 0)
    if id == 0 { @guarded(@code(@process_guarding), table) }
    id
}

// The guard. It has a copy of all memory of the program as that is now, and would be the only one to keep it from then on. So it gives back everything but the program itself,
// the words of the runtime, the table and the few pages of the stack that it stands on: from there on it can make no value, and never come back.
fn @process_guarding(table: int): int {
    let parent = @load(table)
    let memory = table + 64
    let page = PAGE_SIZE
    // rt_sigprocmask: it holds back all signals, as a Ctrl+C is for all processes of the terminal, and this one is needed after it.
    @store(memory, -1)
    @syscall(14, 2, memory, 0, 8, 0, 0)
    // prctl: USR1 when this process is gone.
    @call(157, 1, 10, 0)
    // close_range: whoever reads what this program prints would wait for the end of this one too.
    if @call(436, 0, 4294967295, 0) < 0 { for i in 0..65536 { @call(3, i, 0, 0) } }
    // Word 62 is where the stack was when @guarded called this. Below that are 64 KB for all that comes.
    let low = @get(62) / page * page - 65536
    let high = low + (65536 + 2 * page)
    // The stack of the script, from the first whole page of it to its end: see Layout.php. madvise, as it belongs to the program: not needed any more (4).
    let first = 268443648
    let last = (335548960 + (page - 1)) / page * page
    let isTask = low >= last
    if isTask { @call(28, first, last - first, 4) } else {
        if low > first { @call(28, first, low - first, 4) }
        if high < last { @call(28, high, last - high, 4) }
    }
    // munmap: all addresses behind that but for the table and, for a task, its stack.
    let mut from = last
    if isTask && low < table {
        @call(11, from, low - from, 0)
        from = high
    }
    @call(11, from, table - from, 0)
    from = table + (516096 + (page - 1)) / page * page
    if isTask && low > table {
        @call(11, from, low - from, 0)
        from = high
    }
    // ARM: @process_unmap(from)
    @call(11, from, 140737488351232 - from, 0)
    // rt_sigtimedwait for that signal, until the process above is another one: getppid.
    @store(memory, 512)
    while @call(110, 0, 0, 0) == parent { @syscall(128, memory, 0, 0, 8, 0, 0) }
    let count = @load(table + 24)
    for i in 0..count {
        let p = table + 4096 + i * 256
        let isLeft = @load(p) != 0 && @load(p + 24) == 1 && @load(p + 16) < 0
        let mut file = if isLeft { @process_open(@load(p + 8)) } else { -1 }
        // Its number may be that of a stranger by now. The file is one process for ever, so what is true of the number after it was opened is true of that.
        if file >= 0 && (@load(p + 184) == 0 || @process_began(@load(p + 8), table + 512) != @load(p + 184)) {
            @call(3, file, 0, 0)
            file = -1
        }
        @store(p + 32, file)
    }
    let end = @process_clock_at(table + 80) + 2000
    for i in 0..count {
        let file = @load(table + 4096 + i * 256 + 32)
        if file < 0 { continue }
        @store(memory, file + 4294967296)
        if @call(7, memory, 1, (end - @process_clock_at(table + 80)).max(0)) == 0 { @syscall(424, file, 9, 0, 0, 0, 0) }
    }
    @call(231, 0, 0, 0)
    0
}
