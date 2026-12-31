// Files. What is read and written are bytes, whatever they mean: `isUtf8` says whether they are text.

// `problem` says why, such as "there is no such file".
error file.Problem { path: string, problem: string }

fn file.read(path: string): string fails file.Problem {
    // open: to read, and closed when another program starts.
    let opened = @file_call(2, path, 524288, 0)
    if opened < 0 { fail file.Problem { path: path, problem: @file_problem(opened) } }
    // MOMENT: @store(@get(46) + 360, opened)
    let text = @scratch(16)
    let mut length = 0
    let mut step = 65536
    let mut problem = 0
    // Nothing else uses scratch memory in this loop, so what comes in goes on where the last ended.
    while true {
        let to = @scratch(step)
        let count = @syscall(0, opened, text + 16 + length, step, 0, 0, 0)
        if count == -4 {
            @set(0, to)
            continue
        }
        if count <= 0 {
            @set(0, text + 16 + length)
            problem = count
            break
        }
        length += count
        @set(0, text + 16 + length)
        if step < 1048576 { step *= 2 }
    }
    @syscall(3, opened, 0, 0, 0, 0, 0)
    // MOMENT: @store(@get(46) + 360, 0)
    if problem < 0 { fail file.Problem { path: path, problem: @file_problem(problem) } }
    @store(text, 0)
    @store(text + 8, length)
    @value(text)
}

// At most `length` bytes from the byte `from` on, less at the end of the file, and `""` behind it. Nothing else of it is read.
fn file.part(path: string, from: int, length: int): string fails file.Problem {
    if from < 0 { @stop(@place(@word("")), @word("`file.part` counts from the start of the file, where the first byte is 0, and got {from}. For the last 12 bytes write `file.part(path, file.size(path)? - 12, 12)`.")) }
    if length < 0 { @stop(@place(@word("")), @word("`file.part` gives so many bytes, 0 or more, and got {length}. Write it like `file.part(path, 0, 12)`.")) }
    // open: to read, not waiting for a pipe, and closed when another program starts.
    let opened = @file_call(2, path, 526336, 0)
    if opened < 0 { fail file.Problem { path: path, problem: @file_problem(opened) } }
    // MOMENT: @store(@get(46) + 360, opened)
    let text = @scratch(16)
    let mut size = 0
    let mut problem = 0
    // Room only for what is there, as `length` can be anything. As in file.read it goes on where the last ended.
    let mut step = 65536
    // No file is that long.
    let start = from.min(4611686018427387904)
    while size < length {
        let to = @scratch(step.min(length - size))
        // pread64
        let count = @syscall(17, opened, text + 16 + size, step.min(length - size), start + size, 0, 0)
        @set(0, text + 16 + size + count.max(0))
        if count == -4 { continue }
        if count <= 0 {
            problem = count
            break
        }
        size += count
        if step < 1048576 { step *= 2 }
    }
    @syscall(3, opened, 0, 0, 0, 0, 0)
    // MOMENT: @store(@get(46) + 360, 0)
    if problem < 0 { fail file.Problem { path: path, problem: @file_problem(problem) } }
    @store(text, 0)
    @store(text + 8, size)
    @value(text)
}

// All of the file is the text after this. With a mode, such as "600", it has that before anything is written.
fn file.write(path: string, text: string, mode: string = "") fails file.Problem {
    // open: to write, made when it is not there, and emptied, but with a mode only after it has that.
    let problem = if mode == "" { @file_put(path, text, 524865, -1) } else { @file_put(path, text, 524353, @file_mode(mode)) }
    if problem < 0 { fail file.Problem { path: path, problem: @file_problem(problem) } }
}

// The same for a file that others may read right now: they get the old one or the new one, and never a half. The text goes into a
// file beside it, on the disk and not only in memory, which then takes its name. Without a mode it keeps the one it had.
fn file.replace(path: string, text: string, mode: string = "") fails file.Problem {
    // Only "there is no such file" means that nothing is there. After any other answer of Linux nobody knows what is, and a
    // guess could put a file where a link was, or give a file that was for one person to all.
    let about = @scratch(144)
    // lstat
    let seen = @file_call(6, path, about, 0)
    if seen < 0 && seen != -2 { fail file.Problem { path: path, problem: @file_problem(seen) } }
    // Where a link leads, or that would be gone. Nothing is left of one that leads nowhere.
    let mut target = path
    if seen == 0 && @load_byte(about + 25) / 16 == 10 {
        @room(16384)
        // open: only its place.
        let place = @file_call(2, path, 2621440, 0)
        if place < 0 && place != -2 { fail file.Problem { path: path, problem: @file_problem(place) } }
        if place >= 0 {
            let room = @scratch(4096)
            // readlink
            let length = @file_call(89, "/proc/self/fd/{place}", room, 4096)
            @syscall(3, place, 0, 0, 0, 0, 0)
            if length < 1 || length > 4095 { fail file.Problem { path: path, problem: @file_problem(if length < 0 { length } else { -36 }) } }
            target = @value(@copied_text(room, length))
        }
    }
    let there = @file_call(4, target, about, 0)
    if there < 0 && there != -2 { fail file.Problem { path: path, problem: @file_problem(there) } }
    let isThere = there == 0
    if isThere && @load_byte(about + 25) / 16 == 4 { fail file.Problem { path: path, problem: @file_problem(-21) } }
    let rights = if mode != "" { @file_mode(mode) } else if isThere { @and(@load(about + 24), 511) } else { -1 }
    let random = @scratch(8)
    // getrandom
    @syscall(318, random, 8, 0, 0, 0, 0)
    let name: string = @value(@hex_text(random, 8))
    let beside = target.slice(0, (target.lastIndexOf("/") ?? -1) + 1) + ".{name}.tmp"
    // Or the new file would stay beside the old one.
    @room(32768)
    // open: to write, and only when it is new.
    let opened = @file_call(2, beside, 524481, if rights < 0 { 438 } else { 384 })
    if opened < 0 { fail file.Problem { path: path, problem: @file_problem(opened) } }
    // fchown: who may not give it to the old owner stays the owner. fchmod
    if isThere { @syscall(93, opened, @and(@load(about + 28), 4294967295), @and(@load(about + 32), 4294967295), 0, 0, 0) }
    let mut problem = if rights < 0 { 0 } else { @syscall(91, opened, rights, 0, 0, 0, 0) }
    // A second number for the open file, as the first is closed when all is written. fsync
    let again = @syscall(32, opened, 0, 0, 0, 0, 0)
    let written = @file_fill(opened, if problem < 0 { "" } else { text })
    if problem == 0 { problem = if written < 0 { written } else { @syscall(74, again, 0, 0, 0, 0, 0) } }
    @syscall(3, again, 0, 0, 0, 0, 0)
    if problem == 0 { problem = @syscall(82, @file_path(beside), @file_path(target), 0, 0, 0, 0) }
    if problem < 0 {
        @file_call(87, beside, 0, 0)
        fail file.Problem { path: path, problem: @file_problem(problem) }
    }
    // The new name is in the folder, which is written to the disk too: or after a power cut the old file could be back.
    let cut = target.lastIndexOf("/") ?? -1
    let folder = @file_call(2, if cut < 0 { "." } else if cut == 0 { "/" } else { target.slice(0, cut) }, 589824, 0)
    if folder >= 0 {
        @syscall(74, folder, 0, 0, 0, 0, 0)
        @syscall(3, folder, 0, 0, 0, 0, 0)
    }
}

fn file.append(path: string, text: string) fails file.Problem {
    let problem = @file_put(path, text, 525377, -1)
    if problem < 0 { fail file.Problem { path: path, problem: @file_problem(problem) } }
}

fn file.delete(path: string) fails file.Problem {
    let problem = @file_call(87, path, 0, 0)
    if problem < 0 { fail file.Problem { path: path, problem: @file_problem(problem) } }
}

// One with nothing in it.
fn file.deleteFolder(path: string) fails file.Problem {
    let problem = @file_call(84, path, 0, 0)
    if problem < 0 { fail file.Problem { path: path, problem: @file_problem(problem) } }
}

// With the folders above it. One that is there already is fine.
fn file.makeFolder(path: string) fails file.Problem {
    let mut problem = if path == "" { -2 } else { 0 }
    for i in 1..path.len + 1 {
        // Up to each `/`, and then all of it.
        if i < path.len && @load_byte(@word(path) + 16 + i) != 47 { continue }
        problem = @file_call(83, path.slice(0, i), 511, 0)
        if problem < 0 && problem != -17 { break }
    }
    if problem == -17 {
        // Something is there. Only a folder can be opened as one.
        let opened = @file_call(2, path, 2686976, 0)
        if opened >= 0 {
            @syscall(3, opened, 0, 0, 0, 0, 0)
            return
        }
    }
    if problem < 0 { fail file.Problem { path: path, problem: @file_problem(problem) } }
}

// Gives a file or folder another name or place. A file that has that name already is replaced.
fn file.rename(from: string, to: string) fails file.Problem {
    let place = @file_path(from)
    let other = @file_path(to)
    let problem = if place == 0 || other == 0 { -2 } else { @syscall(82, place, other, 0, 0, 0, 0) }
    if problem < 0 {
        // Linux does not say which of the two it is about.
        fail file.Problem { path: if problem == -2 && file.exists(from) { to } else { from }, problem: @file_problem(problem) }
    }
}

fn file.exists(path: string): bool {
    // The path with its 0 goes back: a function that gives no value in memory has no mark of its own.
    let mark = @get(0)
    let isThere = @file_call(21, path, 0, 0) == 0
    @set(0, mark)
    isThere
}

// Whether there is a folder, or a link to one.
fn file.isFolder(path: string): bool { @file_kind(4, path) == 4 }

// Whether it is a link, whatever that leads to.
fn file.isLink(path: string): bool { @file_kind(6, path) == 10 }

// How many bytes a file has.
fn file.size(path: string): int fails file.Problem {
    let about = @scratch(144)
    let mut problem = @file_call(4, path, about, 0)
    if problem == 0 && @load_byte(about + 25) / 16 == 4 { problem = -21 }
    if problem < 0 { fail file.Problem { path: path, problem: @file_problem(problem) } }
    @load(about + 48)
}

// When something in it was changed last, in seconds as time.now() gives them.
fn file.changed(path: string): int fails file.Problem {
    let about = @scratch(144)
    let problem = @file_call(4, path, about, 0)
    if problem < 0 { fail file.Problem { path: path, problem: @file_problem(problem) } }
    @load(about + 88)
}

// Who may do what with it, as `chmod` writes it: "644".
fn file.mode(path: string): string fails file.Problem {
    let about = @scratch(144)
    let problem = @file_call(4, path, about, 0)
    if problem < 0 { fail file.Problem { path: path, problem: @file_problem(problem) } }
    @and(@load(about + 24), 4095).toString(8).padLeft(3, "0")
}

fn file.setMode(path: string, mode: string) fails file.Problem {
    let problem = @file_call(90, path, @file_mode(mode), 0)
    if problem < 0 { fail file.Problem { path: path, problem: @file_problem(problem) } }
}

fn @file_mode(mode: string): int {
    let number = if mode.len < 3 || mode.len > 4 || mode.startsWith("-") { -1 } else { mode.toInt(8) ?? -1 }
    if number < 0 { @stop(@place(@word("")), @word("`{mode}` is no mode of a file. Write it like \"600\", which only the owner can read and write, or \"644\", which all can read.")) }
    number
}

// What Linux says it is, with stat (4) or, for a link itself, lstat (6): 4 is a folder, 8 a file and 10 a link. 0 when nothing is there.
fn @file_kind(call: int, path: string): int {
    let mark = @get(0)
    let about = @scratch(144)
    let kind = if @file_call(call, path, about, 0) == 0 { @load_byte(about + 25) / 16 } else { 0 }
    @set(0, mark)
    kind
}

// The names in a directory, in order.
fn file.list(path: string): list<string> fails file.Problem {
    let directory = @file_call(2, path, 589824, 0)
    if directory < 0 { fail file.Problem { path: path, problem: @file_problem(directory) } }
    // MOMENT: @store(@get(46) + 360, directory)
    let mut names: list<string> = []
    let room = @scratch(32768)
    while true {
        // getdents64: for each its number, the next place, its own length in two bytes, its type, and its name up to a 0.
        let size = @syscall(217, directory, room, 32768, 0, 0, 0)
        if size <= 0 {
            @syscall(3, directory, 0, 0, 0, 0, 0)
            // MOMENT: @store(@get(46) + 360, 0)
            if size < 0 { fail file.Problem { path: path, problem: @file_problem(size) } }
            break
        }
        let mut at = 0
        while at < size {
            let entry = room + at
            at += @load_byte(entry + 16) + @load_byte(entry + 17) * 256
            let length = @find_byte(entry + 19, 0, 256)
            let name: string = @value(@copied_text(entry + 19, length))
            if name != "." && name != ".." { names.push(name) }
        }
    }
    names.sorted()
}

// Waits until no other process has the lock on this file, and has it until file.unlock or the end of the program.
//
// It is a lock of Linux on a file beside this one, with `.lock` behind its name, which stays there. So the file itself can be
// missing, written, replaced by another one and deleted. Word 16 of the runtime is where a table of the locks is that this
// process has: their count, and for each 40 bytes: the disk, the number of the file there, that of the open file, the
// async.attempt that took it, or 0, and the request in a server that did, or 0.
fn file.lock(path: string) fails file.Problem {
    let name = path + ".lock"
    @room(16384)
    // Before the file, which nobody would close when there is no memory for the table.
    if @get(16) == 0 { @set(16, @map_memory(2097152)) }
    // open: to read, made when it is not there, and closed when another program starts.
    let opened = @file_call(2, name, 524352, 438)
    if opened < 0 { fail file.Problem { path: name, problem: @file_problem(opened) } }
    let locks = @get(16)
    let about = @scratch(144)
    // fstat. Without its answer nobody could find this lock again, and the next one would wait for it for ever.
    let known = @syscall(5, opened, about, 0, 0, 0, 0)
    if known < 0 {
        @syscall(3, opened, 0, 0, 0, 0, 0)
        fail file.Problem { path: name, problem: @file_problem(known) }
    }
    if @file_lock(about) != 0 {
        @syscall(3, opened, 0, 0, 0, 0, 0)
        @stop(@place(@word("")), @word("This program has the lock on `{path}` already, and would wait for itself. Give it back with `file.unlock` first."))
    }
    // flock
    let mut problem = -4
    while problem == -4 { problem = @syscall(73, opened, 2, 0, 0, 0, 0) }
    let count = @load(locks)
    if problem == 0 && count == 40000 { problem = -24 }
    if problem < 0 {
        @syscall(3, opened, 0, 0, 0, 0, 0)
        fail file.Problem { path: name, problem: @file_problem(problem) }
    }
    let lock = locks + 8 + count * 48
    @copy(lock, about, 16)
    @store(lock + 16, opened)
    // For `file.unlock` when the lock file is gone by then, or cannot be asked about.
    @store(lock + 40, @map_hash(@word(name), 1))
    @store(locks, count + 1)
    // ATTEMPT: @async_holds(lock + 24) // HOLDS: @http_holds(lock + 32)
}

// Gives the lock back. Nothing happens when this program does not have it.
fn file.unlock(path: string) {
    if @get(16) == 0 { return }
    let name = path + ".lock"
    let about = @scratch(144)
    let mut known = -4
    while known == -4 { known = @file_call(4, name, about, 0) }
    let mut lock = if known == 0 { @file_lock(about) } else { 0 }
    if lock == 0 {
        // Somebody removed the lock file, or Linux does not say which file it is: the lock is still this program's, with
        // its open file. By the name it was taken with.
        let hash = @map_hash(@word(name), 1)
        for i in 0..@load(@get(16)) {
            let one = @get(16) + 8 + i * 48
            if lock == 0 && @load(one + 40) == hash { lock = one }
        }
    }
    if lock == 0 { return }
    // ATTEMPT: @async_let_go(lock + 24)
    @file_unlock(lock)
}

fn @file_unlock(lock: int) { // HOLDS: @http_lets_go(lock + 32)
    let opened = @load(lock + 16)
    // Not only closed: a server that was started meanwhile has the same open file.
    @syscall(73, opened, 8, 0, 0, 0, 0)
    @syscall(3, opened, 0, 0, 0, 0, 0)
    // The last one takes its place.
    let count = @load(@get(16)) - 1
    @store(@get(16), count)
    @copy(lock, @get(16) + 8 + count * 48, 48)
}

// The locks of an async.attempt that is over: given back after a mistake.
fn @file_give_back(attempt: int, isRight: bool) {
    if @get(16) == 0 { return }
    let mut i = @load(@get(16)) - 1
    // From the last one on, as that takes the place of one that goes.
    while i >= 0 {
        let lock = @get(16) + 8 + i * 48
        if @load(lock + 24) == attempt {
            // ATTEMPT: if isRight { @async_hand_on(lock + 24) } else { @async_let_go(lock + 24) }
            if !isRight { @file_unlock(lock) }
        }
        i -= 1
    }
}

// The locks of a request that is over, or of what it has left them to: given back, or left to `next`.
fn @file_held_by(owner: int, next: int) {
    if @get(16) == 0 { return }
    let mut i = @load(@get(16)) - 1
    while i >= 0 {
        let lock = @get(16) + 8 + i * 48
        if @load(lock + 32) == owner {
            if next == 0 { @file_unlock(lock) } // HOLDS: if next != 0 { @http_hands_on(lock + 32, next) }
        }
        i -= 1
    }
}

// Where the table has the file that stat tells about, or 0.
fn @file_lock(about: int): int {
    for i in 0..@load(@get(16)) {
        let lock = @get(16) + 8 + i * 48
        if @load(lock) == @load(about) && @load(lock + 8) == @load(about + 8) { return lock }
    }
    0
}

// A system call about a path.
fn @file_call(number: int, path: string, second: int, third: int): int {
    let place = @file_path(path)
    if place == 0 { -2 } else { @syscall(number, place, second, third, 0, 0, 0) }
}

// Linux wants a 0 after a path, so there can be none in it. Then this is 0.
fn @file_path(path: string): int {
    let text = @word(path)
    let length = @load(text + 8)
    if @find_byte(text + 16, 0, length) != length { return 0 }
    let place = @scratch(length + 1)
    @copy(place, text + 16, length)
    @store_byte(place + length, 0)
    place
}

fn @file_put(path: string, text: string, how: int, mode: int): int {
    // 0666, of which the umask takes away what it should, or 0600 until it has the right one.
    let opened = @file_call(2, path, how, if mode < 0 { 438 } else { 384 })
    if opened < 0 { return opened }
    if mode >= 0 {
        // fchmod and ftruncate
        let mut problem = @syscall(91, opened, mode, 0, 0, 0, 0)
        if problem == 0 { problem = @syscall(77, opened, 0, 0, 0, 0, 0) }
        if problem < 0 {
            @syscall(3, opened, 0, 0, 0, 0, 0)
            return problem
        }
    }
    @file_fill(opened, text)
}

// Writes all of the text and closes the file.
fn @file_fill(opened: int, text: string): int {
    let from = @word(text) + 16
    let mut at = 0
    while at < text.len {
        let count = @syscall(1, opened, from + at, text.len - at, 0, 0, 0)
        if count == -4 { continue }
        if count < 0 {
            @syscall(3, opened, 0, 0, 0, 0, 0)
            return count
        }
        at += count
    }
    @syscall(3, opened, 0, 0, 0, 0, 0)
}

fn @file_problem(number: int): string {
    match number {
        -2 -> "there is no such file"
        -13 | -1 -> "this program may not do that"
        -17 -> "something with this name is there already"
        -18 -> "the two places are on different disks"
        -20 -> "something in the path is not a directory"
        -21 -> "it is a directory"
        -27 -> "the file is larger than it may be"
        -28 -> "the disk is full"
        -29 -> "it is no file with an end, but a device or a pipe"
        -30 -> "the disk can only be read"
        -39 -> "the folder is not empty"
        -40 -> "a link in the path leads back to itself, or there are too many"
        -36 -> "the name is too long"
        _ -> "Linux error {-number}"
    }
}

// What is in a file of the project, read when the program is built: the compiler puts the text in place of the call, and this is never run.
fn file.embedded(path: string): string {
    @stop(@place(@word("")), @word("`file.embedded` is called with the path written out, as the file is read when the program is built. It cannot be handed on as a function."))
    path
}
