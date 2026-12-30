// Other programs, run beside this one, and in a test the script of its file and others of the project.
//
// There is no shell: Linux gets the arguments one by one. What goes in and what comes out goes through pipes, all at the
// same time, as a program may write much before it reads. In a server the request waits, and others go on.

// `status` is 0 when all went well, and 128 and the number of the signal when one has ended the program, as shells say it.
struct program.Result { status: int, output: string, errors: string }

// `problem` says why it did not run, or not up to its end.
error program.Problem { command: string, problem: string }

// The environment is that of this program, and what `env` has. `limit` is how many bytes the program may print, all together, and `seconds` how
// long it may run, or 0 for as long as it wants.
fn program.run(command: string, arguments: list<string> = [], input: string = "", env: map<string, string> = [], limit: int = 104857600, seconds: int = 0): program.Result fails program.Problem {
    if seconds < 0 || seconds > 31536000 { @stop(@place(@word("")), @word("The time of `program.run` can be 1 to 31536000 seconds, which is a year, or 0 for no limit. This one is {seconds}.")) }
    if limit < 0 || limit > 1073741824 {
        @stop(@place(@word("")), @word("The limit of `program.run` can be 0 to 1073741824 bytes, which is 1 GB. This one is {limit}."))
    }
    @run(@run_files(command), command, arguments, input, env, limit, seconds)?
}

// Where the program of this name can be.
fn @run_files(command: string): list<string> {
    if command == "" || command.contains("/") { return [command] }
    // An empty folder in there would mean the one where the program runs, in which anybody may have put something.
    (program.env("PATH") ?? "/usr/local/bin:/usr/bin:/bin").split(":").filter(fn(folder) { folder != "" }).map(fn(folder) { folder + "/" + command })
}

// What the program gets as its own name. In a test this program once more is the script of the file and not the tests: see @test_script.
fn @run_name(command: string): string {
    // TEST: if command == "/proc/self/exe" { return @script_name() }
    command
}

// And what a test gives to every script.
fn @run_env(command: string, env: map<string, string>): map<string, string> {
    // TEST: if command == "/proc/self/exe" { return @test_env(env) }
    env
}

// Why these arguments, or this environment, cannot be given to a program, or "".
fn @run_refused(places: int, given: int, around: int): string {
    if given == 0 || @load(places) == 0 { return "there is a byte 0 in its name or an argument, where Linux would end it" }
    if around == 0 { "a variable of `env` has a byte 0 in it, or a name that is empty or has a `=`" } else { "" }
}

fn @run_places(files: list<string>): int {
    let places = @scratch(files.len * 8 + 8)
    // Without any folder in PATH there is none, and that is not refused here.
    @store(places, 1)
    for i, path in files { @store(places + i * 8, @file_path(path)) }
    places
}

// Runs the script of the file that is tested, or another one of the project, as `pep run` would, in a process of its own.
fn test.run(arguments: list<string> = [], input: string = "", env: map<string, string> = [], script: string = ""): program.Result {
    if @get(29) == 0 { @stop(@place(@word("")), @word("`test.run` works only in a test. Elsewhere `program.run` runs another program.")) }
    @room(65536)
    let opened = @test_program(script)
    let result = @run([@test_place(opened)], @test_name(script), arguments, input, @test_env(env), 104857600, 0) catch {
        program.Problem { problem } -> {
            if opened >= 0 { @call(3, opened, 0, 0) }
            @stop(@place(@word("")), @word("The script did not run: {problem}."))
            program.Result { status: 1, output: "", errors: "" }
        }
    }
    if opened >= 0 { @call(3, opened, 0, 0) }
    result
}

// With the time that this test has, for @test_moved in the script, and what @test_shared is there.
fn @test_env(env: map<string, string>): map<string, string> {
    let shared = env.merged(["PEP_TEST_SHARED": @test_shared()])
    if @test_moved() == 0 { shared } else { shared.merged(["PEP_TEST_MOVED": "{@test_moved()}"]) }
}

// A script that runs beside the test. `files` are the numbers of two files in memory, with its output and its errors.
struct test.Process { id: int, files: list<int> }

// Starts another script of the project, or with `""` that of the file, and goes on. When the test ends, however it does, Linux kills
// the script with it, and the process that runs the tests waits for that: see test.pep.
fn test.start(script: string, arguments: list<string> = [], env: map<string, string> = [], input: string = ""): test.Process {
    if @get(29) == 0 { @stop(@place(@word("")), @word("`test.start` works only in a test. Elsewhere `program.run` runs another program and waits for it.")) }
    let given = @run_arguments([@test_name(script)] + arguments)
    let around = @run_environment(@test_env(env))
    if given == 0 || around == 0 { @stop(@place(@word("")), @word("The script did not run: there is a byte 0 in an argument or in `env`, or a name in `env` is empty or has a `=`.")) }
    // Only now the files, which a mistake would leave open.
    @room(65536)
    let opened = @test_program(script)
    let places = @scratch(8)
    @store(places, @file_path(@test_place(opened)))
    let from = @memory_file(@word(input) + 16, input.len)
    let files = [@memory_file(0, 0), @memory_file(0, 0)]
    let id = if from < 0 || files[0] < 0 || files[1] < 0 { from.min(files[0]).min(files[1]) } else { @run_spawn(places, 1, given, around, from, files[0], files[1]) }
    if from >= 0 { @call(3, from, 0, 0) }
    if opened >= 0 { @call(3, opened, 0, 0) }
    if id < 0 { @stop(@place(@word("")), @word("The script did not run: {@run_problem(id)}.")) }
    @test_started(files[0], files[1], ([if script == "" { "The script of this file" } else { @test_name(script) }] + arguments).join(" "))
    test.Process { id, files }
}

// What it has printed so far.
fn test.output(process: test.Process): string { @test_read(process, 0) }

// Waits until it ends by itself.
fn test.wait(process: test.Process, seconds: int = 10): program.Result {
    @test_patience(seconds)
    if !@test_ends(process, seconds) {
        @stop(@place(@word("")), @word("The script still runs after {seconds} seconds. To end it, call `test.stop` or `test.kill`. To wait longer, write how many seconds: `test.wait(process, 60)`."))
    }
    @test_result(process)
}

// Asks it to end, with a TERM signal, and waits until it has.
fn test.stop(process: test.Process, seconds: int = 10): program.Result {
    @test_patience(seconds)
    if @test_status(process) < 0 { @call(62, process.id, 15, 0) }
    if !@test_ends(process, seconds) {
        @call(62, process.id, 9, 0)
        @stop(@place(@word("")), @word("The script did not end within {seconds} seconds of a TERM signal, and was killed."))
    }
    @test_result(process)
}

// Ends it at once, in the middle of whatever it does, with a KILL signal.
fn test.kill(process: test.Process): program.Result {
    if @test_status(process) < 0 { @call(62, process.id, 9, 0) }
    @test_ends(process, 86400)
    @test_result(process)
}

// Its status, or -1 while it runs. Nobody takes that away from Linux before the test is over, so until then no other process gets this
// number, and a signal never meets a stranger.
// How long to wait at most. poll takes 32 bits: more than 24 days would be a negative number there, which waits for ever.
fn @run_left(end: int): int {
    let left = end - @run_clock()
    if left > 3600000 { 3600000 } else { left }
}

fn @test_patience(seconds: int) {
    if seconds < 0 || seconds > 86400 { @stop(@place(@word("")), @word("A test waits 0 to 86400 seconds for a script, which is a day. This is {seconds}.")) }
}

fn @test_status(process: test.Process): int {
    if process.id <= 1 { @stop(@place(@word("")), @word("There is no such process. A `test.Process` comes from `test.start`, in the same test.")) }
    // Leaving it there (16777216).
    let status = @run_over(process.id, 16777216, @scratch(128))
    if status == -2 { @stop(@place(@word("")), @word("There is no such process. A `test.Process` comes from `test.start`, in the same test.")) }
    status
}

// Whether the program with this number is over: its status, -1 while it runs, or -2 when Linux knows of none. `about` is room for 128 bytes.
fn @run_over(id: int, how: int, about: int): int {
    @fill(about, 0, 128)
    let mut result = -4
    // waitid for this number: only when it has ended (4), and without waiting (1).
    while result == -4 { result = @syscall(247, 1, id, about, 5 + how, 0, 0) }
    if result < 0 { return -2 }
    if @and(@load(about + 16), 4294967295) == 0 { return -1 }
    let status = @and(@load(about + 24), 4294967295)
    // It has ended by itself (1), or by a signal.
    if @and(@load(about + 8), 4294967295) == 1 { status } else { 128 + status }
}

fn @test_ends(process: test.Process, seconds: int): bool {
    // What was printed is there meanwhile.
    @flush()
    let memory = @scratch(16)
    @call(228, 1, memory, 0)
    let end = @load(memory) + seconds
    let part = @load(memory + 8)
    while @test_status(process) < 0 {
        @call(228, 1, memory, 0)
        if @load(memory) > end || (@load(memory) == end && @load(memory + 8) >= part) { return false }
        // nanosleep, a millisecond.
        @store(memory, 0)
        @store(memory + 8, 1000000)
        @call(35, memory, 0, 0)
    }
    true
}

fn @test_result(process: test.Process): program.Result {
    program.Result { status: @test_status(process), output: @test_read(process, 0), errors: @test_read(process, 1) }
}

fn @test_read(process: test.Process, index: int): string {
    @test_status(process)
    let about = @scratch(144)
    // fstat: its size is at 48.
    if process.files.len != 2 || @call(5, process.files[index], about, 0) < 0 { return "" }
    let size = @load(about + 48)
    if size + 1048576 > @get(48) - @get(0) { @no_memory() }
    let text = @scratch(16 + size)
    let mut length = 0
    while length < size {
        // pread64, as the place in the file is that of the script.
        let count = @syscall(17, process.files[index], text + 16 + length, size - length, length, 0, 0)
        if count <= 0 { break }
        length += count
    }
    @store(text, 0)
    @store(text + 8, length)
    @value(text)
}

// The number of a file in memory with the program of another script, or -1 for the script of the file. The compiler has put the
// program behind the name and a byte 0: see Compiler::scripts().
fn @test_program(script: string): int {
    if script == "" { return -1 }
    let from = @word(script) + 16
    let name = @find_byte(from, 0, script.len)
    if name == script.len { @stop(@place(@word("")), @word("Which script this is was not known when the test was compiled. Write its name in the call of `test.run` or `test.start`.")) }
    let opened = @memory_file(from + name + 1, script.len - name - 1)
    if opened < 0 { @stop(@place(@word("")), @word("The script did not run: {@run_problem(opened)}.")) }
    opened
}

// This program once more, with a name that @test_script knows, or the other one.
fn @test_place(opened: int): string { if opened < 0 { "/proc/self/exe" } else { "/proc/self/fd/{opened}" } }

fn @test_name(script: string): string { if script == "" { @script_name() } else { script.slice(0, @find_byte(@word(script) + 16, 0, script.len)) } }

// A file without a name, with these bytes in it, or below 0 why there is none. memfd_create: closed when another program starts.
fn @memory_file(from: int, length: int): int {
    let name = @scratch(8)
    @store(name, 0)
    let opened = @call(319, name, 1, 0)
    if opened < 0 { return opened }
    let mut at = 0
    while at < length {
        let count = @call(1, opened, from + at, length - at)
        if count <= 0 && count != -4 {
            @call(3, opened, 0, 0)
            return if count < 0 { count } else { -12 }
        }
        if count > 0 { at += count }
    }
    // lseek: whoever gets it reads from the start.
    @call(8, opened, 0, 0)
    opened
}

// Starts the first of these files that is there, waits until it is over, and gives all that it printed.
fn @run(files: list<string>, name: string, arguments: list<string>, input: string, env: map<string, string>, limit: int, seconds: int): program.Result fails program.Problem {
    let places = @run_places(files)
    let given = @run_arguments([@run_name(name)] + arguments)
    let around = @run_environment(@run_env(name, env))
    let refused = @run_refused(places, given, around)
    if refused != "" { fail program.Problem { command: name, problem: refused } }
    // ATTEMPT: @limit_look()
    // From here on files, a process and memory are open that only the end of this function gives back, so nothing in between may run out of memory.
    @room(16384)
    // Two numbers for each: to read and to write.
    let pipes = @scratch(24)
    for i in 0..3 {
        // pipe2: closed when another program starts.
        let problem = @call(293, pipes + i * 8, 524288, 0)
        if problem < 0 {
            for j in 0..i * 2 { @call(3, @run_file(pipes, j), 0, 0) }
            fail program.Problem { command: name, problem: @run_problem(problem) }
        }
    }
    let id = @run_spawn(places, files.len, given, around, @run_file(pipes, 0), @run_file(pipes, 3), @run_file(pipes, 5))
    for i in [0, 3, 5] { @call(3, @run_file(pipes, i), 0, 0) }
    if id < 0 {
        for i in [1, 2, 4] { @call(3, @run_file(pipes, i), 0, 0) }
        fail program.Problem { command: name, problem: @run_problem(id) }
    }
    // For each stream where it comes together, and how long it is.
    let room = limit + 65536
    let output = @map_memory(room)
    let errors = @map_memory(room)
    let lengths = @scratch(16)
    let mut end = if seconds == 0 { 0 } else { @run_clock() + seconds * 1000 } // ATTEMPT: end = @limit_first(end)
    let isAll = @run_talk(@run_file(pipes, 1), @run_file(pipes, 2), @run_file(pipes, 4), input, output, errors, lengths, limit, end)
    // kill
    if !isAll { @call(62, id, 9, 0) }
    let mut status = @run_status(id, if isAll { end } else { 0 })
    let isLate = status < 0
    if isLate {
        // With TERM it can finish, and has two seconds for that.
        @call(62, id, 15, 0)
        status = @run_status(id, @run_clock() + 2000)
        if status < 0 {
            @call(62, id, 9, 0)
            status = @run_status(id, 0)
        }
    }
    // What is thrown away is not copied first: there may be no room for it, and that would be said in place of this.
    if !isAll || isLate {
        @call(11, output, room, 0)
        @call(11, errors, room, 0)
        if !isAll { fail program.Problem { command: name, problem: "it printed more than {limit} bytes, and was stopped" } }
        // ATTEMPT: if @limit_was(end) { @limit_tell() }
        fail program.Problem { command: name, problem: "it still ran after {seconds} " + (if seconds == 1 { "second" } else { "seconds" }) + ", and was stopped" }
    }
    // A mistake ends this here, and in a server only this request: then these two would stay for ever.
    if @load(lengths) + @load(lengths + 8) + 1024 > @get(48) - @get(0) {
        @call(11, output, room, 0)
        @call(11, errors, room, 0)
        @no_memory()
    }
    let result = program.Result { status, output: @value(@copied_text(output, @load(lengths))), errors: @value(@copied_text(errors, @load(lengths + 8))) }
    @call(11, output, room, 0)
    @call(11, errors, room, 0)
    result
}

// Starts it in a process of its own, with these three files for what it reads, writes and says to standard error, or those of this program for one below 0.
// Gives its number once it runs, or below 0 why it does not. Whoever calls it has asked for the memory before: see @room.
fn @run_spawn(places: int, count: int, given: int, around: int, input: int, output: int, errors: int): int {
    let files = @scratch(32)
    // rt_sigaction for CHLD. Whoever started this program may have ignored it, and that is handed on: then Linux forgets the status of each that ends, and gives its number
    // to the next one, which would get the signals that are meant for this.
    @fill(files, 0, 32)
    @syscall(13, 17, files, 0, 8, 0, 0)
    @store(files, input)
    @store(files + 8, output)
    @store(files + 16, errors)
    // pipe2: the last one says why the program could not start, and closes when it did.
    let problem = @call(293, files + 24, 524288, 0)
    if problem < 0 { return problem }
    let said = @run_file(files, 6)
    @store(files + 24, @run_file(files, 7))
    let parent = @call(39, 0, 0, 0)
    // It may take long, and what was printed is there meanwhile. Nor may the new process print it again.
    @flush()
    // fork
    let id = @call(57, 0, 0, 0)
    if id == 0 { @run_child(places, count, given, around, files, parent) }
    @call(3, @load(files + 24), 0, 0)
    let why = if id < 0 { id } else { @run_said(said) }
    @call(3, said, 0, 0)
    if why == 0 { return id }
    if id > 0 { @run_status(id, 0) }
    why
}

// Why the new process could not become the program, or 0.
fn @run_said(from: int): int {
    let said = @scratch(8)
    let mut count = -4
    while count == -4 { count = @call(0, from, said, 8) }
    if count == 8 { @load(said) } else { 0 }
}

// The numbers of pipes have 4 bytes each.
fn @run_file(pipes: int, index: int): int { @and(@load(pipes + index * 4), 4294967295) }

// The new process. It becomes the program, or says why not.
fn @run_child(places: int, count: int, given: int, around: int, files: int, parent: int) {
    // prctl: it ends with the process that started it. TERM lets it clean up, and in a test nothing may be left.
    @call(157, 1, if @get(29) != 0 { 9 } else { 15 }, 0)
    if @call(110, 0, 0, 0) != parent { @call(231, 1, 0, 0) }
    // fcntl: numbers that are not 0 to 2, which these may have when this program was started without them.
    let input = @call(72, @load(files), 1030, 10)
    let output = @call(72, @load(files + 8), 1030, 10)
    let errors = @call(72, @load(files + 16), 1030, 10)
    let said = @call(72, @load(files + 24), 1030, 10)
    // dup2, which does nothing with a number below 0.
    @call(33, input, 0, 0)
    @call(33, output, 1, 0)
    @call(33, errors, 2, 0)
    // A server holds back some signals, which this one would never get.
    let memory = @scratch(8)
    @store(memory, 0)
    @syscall(14, 2, memory, 0, 8, 0, 0)
    // And it does not hear when nobody reads what it writes any more. This one shall, as every program expects.
    let usual = @scratch(32)
    @fill(usual, 0, 32)
    @syscall(13, 13, usual, 0, 8, 0, 0)
    let mut problem = -2
    for i in 0..count {
        // execve, which comes back only when it did not work. In the next folder may be one that does.
        let one = @call(59, @load(places + i * 8), given, around)
        if one == -13 || (one != -2 && one != -20) { problem = one }
        if one != -13 && one != -2 && one != -20 { break }
    }
    @store(memory, problem)
    @call(1, said, memory, 8)
    @call(231, 127, 0, 0)
}

// Milliseconds that no change of the time of day changes.
fn @run_clock(): int {
    let time = @scratch(16)
    @call(228, 1, time, 0)
    @load(time) * 1000 + @load(time + 8) / 1000000
}

// Writes and reads until the program has closed all, or until its end, when that is not 0. False when it printed too much.
fn @run_talk(to: int, from: int, other: int, input: string, output: int, errors: int, lengths: int, limit: int, end: int): bool {
    let files = @scratch(24)
    @store(files, to)
    @store(files + 8, from)
    @store(files + 16, other)
    @store(lengths, 0)
    @store(lengths + 8, 0)
    // For poll: the number, and from the fifth byte on what it waits for, 1 to read or 4 to write.
    let asked = @scratch(24)
    // What SIGPIPE does: nothing (1), and what it did before.
    let ignored = @scratch(64)
    @fill(ignored, 0, 64)
    @store(ignored, 1)
    // fcntl: writing never waits, or the program could wait for this one meanwhile.
    @call(72, to, 4, 2048)
    for i in 0..3 {
        @store(asked + i * 8, @load(files + i * 8) + if i == 0 { 17179869184 } else { 4294967296 })
        @watch(@load(files + i * 8))
    }
    let mut written = 0
    let mut isAll = true
    if input == "" { @run_close(files, asked, 0) }
    while isAll && @load(files) + @load(files + 8) + @load(files + 16) != -3 {
        let left = if end == 0 { 3600000 } else { @run_left(end) }
        if left <= 0 { break }
        if @get(46) == @get(45) {
            // Nothing came, or a signal in between, and that says nothing about them.
            if @call(7, asked, 3, left) <= 0 { continue }
        } else if @call(7, asked, 3, 0) == 0 {
            // ASYNC: @limit_arm(end)
            @run_wait(files, (left + 999) / 1000)
            continue
        }
        for i in 0..3 {
            let file = @load(files + i * 8)
            if file < 0 || @load_byte(asked + i * 8 + 6) == 0 { continue }
            if i == 0 {
                // rt_sigaction: a program that reads no more is no reason to end this one.
                @syscall(13, 13, ignored, ignored + 32, 8, 0, 0)
                let count = @call(1, file, @word(input) + 16 + written, input.len - written)
                @syscall(13, 13, ignored + 32, 0, 8, 0, 0)
                if count > 0 { written += count }
                if written == input.len || (count < 0 && count != -4 && count != -11) { @run_close(files, asked, 0) }
                continue
            }
            let length = @load(lengths + i * 8 - 8)
            let count = @call(0, file, if i == 1 { output + length } else { errors + length }, 65536)
            if count == -4 || count == -11 { continue }
            if count <= 0 { @run_close(files, asked, i) } else { @store(lengths + i * 8 - 8, length + count) }
            if @load(lengths) + @load(lengths + 8) > limit {
                isAll = false
                break
            }
        }
    }
    for i in 0..3 { @run_close(files, asked, i) }
    isAll
}

fn @run_close(files: int, asked: int, index: int) {
    let file = @load(files + index * 8)
    if file < 0 { return }
    @unwatch(file)
    @call(3, file, 0, 0)
    @store(files + index * 8, -1)
    // poll passes over a number below 0.
    @store(asked + index * 8, 4294967295)
}

// In a server: until something comes for one of them. Meanwhile others go on.
fn @run_wait(files: int, seconds: int) {
    for i in 0..3 { if @load(files + i * 8) >= 0 { @store(@get(41) + @load(files + i * 8) * 128 + 8, @get(46)) } }
    @task_wait(seconds)
    for i in 0..3 { if @load(files + i * 8) >= 0 { @store(@get(41) + @load(files + i * 8) * 128 + 8, 0) } }
}

// The status of a program that is over, or -1 when it still runs at its end, unless that is 0.
fn @run_status(id: int, end: int): int {
    let place = @scratch(8)
    @store(place, 0)
    // It may go on for long after it has closed all streams. pidfd_open: in a server, a file that can be read when it is over.
    let ended = if @get(46) == @get(45) && end == 0 { -1 } else { @call(434, id, 0, 0) }
    if ended >= 0 {
        @watch(ended)
        while @syscall(61, id, place, 1, 0, 0, 0) == 0 {
            let left = if end == 0 { 3600000 } else { @run_left(end) }
            if left <= 0 {
                @unwatch(ended)
                @call(3, ended, 0, 0)
                return -1
            }
            if @get(46) == @get(45) {
                // For poll: the file, and in the higher half that it waits to read.
                @store(place, ended + 4294967296)
                @call(7, place, 1, left)
                @store(place, 0)
            } else { // ASYNC: @limit_arm(end)
                @wait_for(ended, 0, (left + 999) / 1000)
            }
        }
        @unwatch(ended)
        @call(3, ended, 0, 0)
    } else {
        // wait4, again when a signal came in between.
        while @syscall(61, id, place, 0, 0, 0, 0) == -4 { }
    }
    let status = @load(place) % 65536
    if status % 128 != 0 { 128 + status % 128 } else { status / 256 }
}

// As Linux wants them: the place of each, with a 0 behind it, and then a 0. That is 0 when one of them has a 0 in it.
fn @run_arguments(all: list<string>): int {
    let places = @scratch(all.len * 8 + 8)
    for i, text in all {
        let place = @file_path(text)
        if place == 0 { return 0 }
        @store(places + i * 8, place)
    }
    @store(places + all.len * 8, 0)
    places
}

// The same for the environment of this program, with these variables added or in the place of others.
fn @run_environment(env: map<string, string>): int {
    let mut all: list<string> = []
    for name, value in env {
        if name == "" || name.contains("=") { return 0 }
        all.push(name + "=" + value)
    }
    let first = @get(9) + 16 + @load(@get(9)) * 8
    let mut count = 0
    while @load(first + count * 8) != 0 { count += 1 }
    let added = @run_arguments(all)
    if added == 0 { return 0 }
    let places = @scratch((count + all.len + 1) * 8)
    @copy(places, added, all.len * 8)
    let mut to = places + all.len * 8
    for i in 0..count {
        let from = @load(first + i * 8)
        let name: string = @value(@copied_text(from, @find_byte(from, 61, @find_byte(from, 0, 1048576))))
        if env.has(name) { continue }
        @store(to, from)
        to += 8
    }
    @store(to, 0)
    places
}

fn @run_problem(number: int): string {
    match number {
        -2 | -20 -> "there is no such program"
        -13 | -1 -> "this program may not run it"
        -7 -> "its arguments and the environment are too long"
        -8 -> "it is nothing that Linux can run. A script needs a first line such as `#!/bin/sh`"
        -11 | -12 -> "Linux gives no more processes"
        -24 | -23 -> "too many files are open"
        _ -> "Linux error {-number}"
    }
}
