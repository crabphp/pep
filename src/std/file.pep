// Files. What is read and written are bytes, whatever they mean: `isUtf8` says whether they are text.

// `problem` says why, such as "there is no such file".
error file.Problem { path: string, problem: string }

fn file.read(path: string): string fails file.Problem {
    // open: to read, and closed when another program starts.
    let opened = @file_call(2, path, 524288, 0)
    if opened < 0 { fail file.Problem { path: path, problem: @file_problem(opened) } }
    let text = @scratch(16)
    var length = 0
    var step = 65536
    var problem = 0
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
    if problem < 0 { fail file.Problem { path: path, problem: @file_problem(problem) } }
    @store(text, 0)
    @store(text + 8, length)
    @value(text)
}

// All of the file is the text after this.
fn file.write(path: string, text: string) fails file.Problem {
    // open: to write, made when it is not there, and emptied.
    let problem = @file_put(path, text, 524865)
    if problem < 0 { fail file.Problem { path: path, problem: @file_problem(problem) } }
}

fn file.append(path: string, text: string) fails file.Problem {
    let problem = @file_put(path, text, 525377)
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
    var problem = if path == "" { -2 } else { 0 }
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

fn file.exists(path: string): bool { @file_call(21, path, 0, 0) == 0 }

// Whether there is a folder, or a link to one.
fn file.isFolder(path: string): bool { @file_kind(4, path) == 4 }

// Whether it is a link, whatever that leads to.
fn file.isLink(path: string): bool { @file_kind(6, path) == 10 }

// How many bytes a file has.
fn file.size(path: string): int fails file.Problem {
    let about = @scratch(144)
    var problem = @file_call(4, path, about, 0)
    if problem == 0 && @load_byte(about + 25) / 16 == 4 { problem = -21 }
    if problem < 0 { fail file.Problem { path: path, problem: @file_problem(problem) } }
    @load(about + 48)
}

// What Linux says it is, with stat (4) or, for a link itself, lstat (6): 4 is a folder, 8 a file and 10 a link. 0 when nothing is there.
fn @file_kind(call: int, path: string): int {
    let about = @scratch(144)
    if @file_call(call, path, about, 0) == 0 { @load_byte(about + 25) / 16 } else { 0 }
}

// The names in a directory, in order.
fn file.list(path: string): list<string> fails file.Problem {
    let directory = @file_call(2, path, 589824, 0)
    if directory < 0 { fail file.Problem { path: path, problem: @file_problem(directory) } }
    var names: list<string> = []
    let room = @scratch(32768)
    while true {
        // getdents64: for each its number, the next place, its own length in two bytes, its type, and its name up to a 0.
        let size = @syscall(217, directory, room, 32768, 0, 0, 0)
        if size <= 0 {
            @syscall(3, directory, 0, 0, 0, 0, 0)
            if size < 0 { fail file.Problem { path: path, problem: @file_problem(size) } }
            break
        }
        var at = 0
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

fn @file_put(path: string, text: string, how: int): int {
    // 0666, of which the umask takes away what it should.
    let opened = @file_call(2, path, how, 438)
    if opened < 0 { return opened }
    let from = @word(text) + 16
    var at = 0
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
        -28 -> "the disk is full"
        -30 -> "the disk can only be read"
        -39 -> "the folder is not empty"
        -40 -> "a link in the path leads back to itself, or there are too many"
        -36 -> "the name is too long"
        _ -> "Linux error {-number}"
    }
}
