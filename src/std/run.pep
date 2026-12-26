// Other programs, run beside this one, and in a test the script of its file.
//
// There is no shell: Linux gets the arguments one by one. What goes in and what comes out goes through pipes, all at the
// same time, as a program may write much before it reads. In a server the request waits, and others go on.

// `status` is 0 when all went well, and 128 and the number of the signal when one has ended the program, as shells say it.
struct program.Result { status: int, output: string, errors: string }

// `problem` says why it did not run, or not up to its end.
error program.Problem { command: string, problem: string }

// The environment is that of this program, and what `env` has. `limit` is how many bytes the program may print, all together.
fn program.run(command: string, arguments: list<string> = [], input: string = "", env: map<string, string> = [], limit: int = 104857600): program.Result fails program.Problem {
    if limit < 0 || limit > 1073741824 {
        @stop(@place(@word("")), @word("The limit of `program.run` can be 0 to 1073741824 bytes, which is 1 GB. This one is {limit}."))
    }
    var files = [command]
    if command != "" && !command.contains("/") {
        // An empty folder in there would mean the one where the program runs, in which anybody may have put something.
        files = (program.env("PATH") ?? "/usr/local/bin:/usr/bin:/bin").split(":").filter(fn(folder) { folder != "" }).map(fn(folder) { folder + "/" + command })
    }
    @run(files, command, arguments, input, env, limit)?
}

// Runs the script of the file that is tested, as `pep run` would, in a process of its own.
fn test.run(arguments: list<string> = [], input: string = "", env: map<string, string> = []): program.Result {
    if @get(29) == 0 { @stop(@place(@word("")), @word("`test.run` works only in a test. Elsewhere `program.run` runs another program.")) }
    // This program once more, with a name that @test_script knows.
    let moved = if @test_moved() == 0 { env } else { env.merged(["PEP_TEST_MOVED": "{@test_moved()}"]) }
    @run(["/proc/self/exe"], @script_name(), arguments, input, moved, 104857600) catch {
        program.Problem { problem } -> {
            @stop(@place(@word("")), @word("The script did not run: {problem}."))
            program.Result { status: 1, output: "", errors: "" }
        }
    }
}

// Starts the first of these files that is there, waits until it is over, and gives all that it printed.
fn @run(files: list<string>, name: string, arguments: list<string>, input: string, env: map<string, string>, limit: int): program.Result fails program.Problem {
    let places = @scratch(files.len * 8 + 8)
    for i, path in files { @store(places + i * 8, @file_path(path)) }
    let given = @run_arguments([name] + arguments)
    let around = @run_environment(env)
    if given == 0 || (files.len > 0 && @load(places) == 0) { fail program.Problem { command: name, problem: "there is a byte 0 in its name or an argument, where Linux would end it" } }
    if around == 0 { fail program.Problem { command: name, problem: "a variable of `env` has a byte 0 in it, or a name that is empty or has a `=`" } }
    // Two numbers for each: to read and to write. The last one says why the program could not start, and closes when it did.
    let pipes = @scratch(64)
    for i in 0..4 {
        // pipe2: closed when another program starts.
        let problem = @call(293, pipes + i * 8, 524288, 0)
        if problem < 0 {
            for j in 0..i * 2 { @call(3, @run_file(pipes, j), 0, 0) }
            fail program.Problem { command: name, problem: @run_problem(problem) }
        }
    }
    let parent = @call(39, 0, 0, 0)
    // It may take long, and what was printed is there meanwhile.
    @flush()
    // fork
    let id = @call(57, 0, 0, 0)
    if id == 0 { @run_child(places, files.len, given, around, pipes, parent) }
    for i in [0, 3, 5, 7] { @call(3, @run_file(pipes, i), 0, 0) }
    var problem = id
    if id > 0 {
        let said = @scratch(8)
        var count = -4
        while count == -4 { count = @call(0, @run_file(pipes, 6), said, 8) }
        problem = if count == 8 { @load(said) } else { 0 }
    }
    @call(3, @run_file(pipes, 6), 0, 0)
    if problem < 0 {
        for i in [1, 2, 4] { @call(3, @run_file(pipes, i), 0, 0) }
        if id > 0 { @run_status(id) }
        fail program.Problem { command: name, problem: @run_problem(problem) }
    }
    // For each stream where it comes together, and how long it is.
    let room = limit + 65536
    let output = @map_memory(room)
    let errors = @map_memory(room)
    let lengths = @scratch(16)
    let isAll = @run_talk(@run_file(pipes, 1), @run_file(pipes, 2), @run_file(pipes, 4), input, output, errors, lengths, limit)
    // kill
    if !isAll { @call(62, id, 9, 0) }
    let status = @run_status(id)
    // A mistake ends this here, and in a server only this request: then these two would stay for ever.
    if @load(lengths) + @load(lengths + 8) + 1024 > @get(48) - @get(0) {
        @call(11, output, room, 0)
        @call(11, errors, room, 0)
        @no_memory()
    }
    let result = program.Result { status, output: @value(@copied_text(output, @load(lengths))), errors: @value(@copied_text(errors, @load(lengths + 8))) }
    @call(11, output, room, 0)
    @call(11, errors, room, 0)
    if !isAll { fail program.Problem { command: name, problem: "it printed more than {limit} bytes, and was stopped" } }
    result
}

// The numbers of pipes have 4 bytes each.
fn @run_file(pipes: int, index: int): int { @load(pipes + index * 4) % 4294967296 }

// The new process. It becomes the program, or says why not.
fn @run_child(places: int, count: int, given: int, around: int, pipes: int, parent: int) {
    // prctl: it ends with the process that started it. TERM lets it clean up, and in a test nothing may be left.
    @call(157, 1, if @get(29) != 0 { 9 } else { 15 }, 0)
    if @call(110, 0, 0, 0) != parent { @call(231, 1, 0, 0) }
    // fcntl: numbers that are not 0 to 2, which these may have when this program was started without them.
    let input = @call(72, @run_file(pipes, 0), 1030, 10)
    let output = @call(72, @run_file(pipes, 3), 1030, 10)
    let errors = @call(72, @run_file(pipes, 5), 1030, 10)
    let said = @call(72, @run_file(pipes, 7), 1030, 10)
    // dup2
    @call(33, input, 0, 0)
    @call(33, output, 1, 0)
    @call(33, errors, 2, 0)
    // A server holds back some signals, which this one would never get.
    let memory = @scratch(8)
    @store(memory, 0)
    @syscall(14, 2, memory, 0, 8, 0, 0)
    var problem = -2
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

// Writes and reads until the program has closed all. False when it printed too much.
fn @run_talk(to: int, from: int, other: int, input: string, output: int, errors: int, lengths: int, limit: int): bool {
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
    var written = 0
    var isAll = true
    if input == "" { @run_close(files, asked, 0) }
    while isAll && @load(files) + @load(files + 8) + @load(files + 16) != -3 {
        if @get(46) == @get(45) { @call(7, asked, 3, -1) } else if @call(7, asked, 3, 0) == 0 {
            @run_wait(files)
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
fn @run_wait(files: int) {
    for i in 0..3 { if @load(files + i * 8) >= 0 { @store(@get(41) + @load(files + i * 8) * 128 + 8, @get(46)) } }
    @task_wait(3600)
    for i in 0..3 { if @load(files + i * 8) >= 0 { @store(@get(41) + @load(files + i * 8) * 128 + 8, 0) } }
}

fn @run_status(id: int): int {
    let place = @scratch(8)
    @store(place, 0)
    // It may go on for long after it has closed all streams. pidfd_open: in a server, a file that can be read when it is over.
    let ended = if @get(46) == @get(45) { -1 } else { @call(434, id, 0, 0) }
    if ended >= 0 {
        @watch(ended)
        while @syscall(61, id, place, 1, 0, 0, 0) == 0 { @wait_for(ended, 0, 3600) }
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
    var all: list<string> = []
    for name, value in env {
        if name == "" || name.contains("=") { return 0 }
        all.push(name + "=" + value)
    }
    let first = @get(9) + 16 + @load(@get(9)) * 8
    var count = 0
    while @load(first + count * 8) != 0 { count += 1 }
    let added = @run_arguments(all)
    if added == 0 { return 0 }
    let places = @scratch((count + all.len + 1) * 8)
    @copy(places, added, all.len * 8)
    var to = places + all.len * 8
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
