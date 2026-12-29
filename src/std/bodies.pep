// Bodies that go to files while they come in: http.Folder.
//
// With a folder in its settings, a server puts a large body into a file there and keeps only its head, and of a form the text
// fields. The loop does all of it, in pieces of up to a megabyte: takes chunks apart, looks for the marks of a form, writes, and
// checks how much it is. The handler starts when all is there, as always. When its request is over, what is left of the files is deleted.
//
// Of a form that has come in this way, what the rest of the library sees is a small one: the same fields, and each file
// without what was in it. Before the first part stands a word that nobody outside can know, so http.uploads knows that the
// files of this request belong to it, in the same order.
//
// Each file is locked (flock) as long as its request runs. A worker that was killed leaves its files behind, and Linux takes its
// locks away. So who starts deletes all in the folder that have such a name and no lock.
//
// What follows BODIES in a comment of a library file is a line of its own in a program with this file: see Library.php.
//
// Word 27 of the runtime is a table with a word for each connection: the body that is on its way there, or 0. Of the worker, 2400 is the
// folder, as a text, or 0, 2408 the most bytes of one file, 2416 up to how many a body that is no form stays in memory, 2424 how many have to
// stay free on the disk, 2440 whether the request that was just looked at has such a body, 2448 one more than the length
// of the body that is ready, or 0, and 2456 its files.
//
// A body on its way has memory of its own: 0 whether it is one of a known length (1) or in chunks (2), 8 how much of it is still to come,
// 16 to 72 how far its chunks are, as in http.pep, 72 how much there was, 80 the mark between the parts of a form, or 0, 88 where in a form it is: 0 in the
// lines at the start of a part, 1 in what is in it, 2 after the last mark, 96 how many bytes wait for more to be looked at, 104 how long the head is, 112 how
// much of the body is in memory, 120 its files, or 0, 128 the one that is written now, or 0, 144 the status with which it is refused, or 0, 152 whether all is
// there, 160 how many bytes of the next request came behind it, 168 how much of a line between chunks is here, 200 how much was written since the disk was looked
// at, 208 what happens to what is in this part: 0 nothing, 1 it stays in memory, 2 it goes to the file, and 216 how long the part of the body before this one is.
// At 1024 is the mark, at 4096 the line, at 32768 the bytes that wait and at 131072 the head, with all that is in memory behind it.
//
// Its files: 0 how many, 8 the word for http.uploads, as a text, and from 64 on 64 bytes for each: 0 the open file, 8 its size, 16 its name of 32 letters.

// A folder for bodies that are too large for memory. All files of a form go there, each with at most `fileLimit` bytes, or the `bodyLimit` with 0, and any
// other body with more than `from`. When less than `free` bytes would be left on the disk, they are refused. It has to be on the same disk as where the files go later.
struct http.Folder { path: string, fileLimit: int = 0, from: int = 1048576, free: int = 104857600 }

// Puts a file that a form sent at its place, whether it is in memory or in a file already. One that is there with this name is replaced, and
// who reads that at this moment gets the old one or the new one.
fn http.saveUpload(upload: http.Upload, path: string) fails file.Problem { @bodies_save(upload.path, upload.body, path)? }

// The same with the whole body of a request.
fn http.saveBody(request: http.Request, path: string) fails file.Problem { @bodies_save(request.file, request.body, path)? }

// At most `length` bytes of a file that a form sent, from the byte `from` on, whether it is in memory or in a file. As file.part gives them.
fn http.part(upload: http.Upload, from: int, length: int): string fails file.Problem {
    if from < 0 { @stop(@place(@word("")), @word("`http.part` counts from the start of the file, where the first byte is 0, and got {from}. For the last 12 bytes write `http.part(upload, upload.size - 12, 12)`.")) }
    if length < 0 { @stop(@place(@word("")), @word("`http.part` gives so many bytes, 0 or more, and got {length}. Write it like `http.part(upload, 0, 12)`.")) }
    if upload.path != "" { return file.part(upload.path, from, length)? }
    let start = from.min(upload.body.len)
    upload.body.slice(start, start + length.min(upload.body.len - start))
}

fn @bodies_save(from: string, body: string, path: string) fails file.Problem {
    if from == "" {
        // Two requests can save to the same place at once, in two workers, and somebody may read there. So it gets its name when all is
        // written, as one that is in a file already.
        let chance = @scratch(16)
        @call(318, chance, 16, 0)
        let beside: string = @value(@join(@word(path + ".part-"), @hex_text(chance, 16)))
        file.write(beside, body) catch {
            file.Problem { problem } -> {
                file.delete(beside) catch { _ -> {} }
                fail file.Problem { path, problem }
            }
        }
        file.rename(beside, path) catch {
            file.Problem { problem } -> {
                file.delete(beside) catch { _ -> {} }
                fail file.Problem { path, problem }
            }
        }
        return
    }
    // As file.write makes a new one: umask, which can only be asked by setting it, and chmod.
    let mask = @call(95, 18, 0, 0)
    @call(95, mask, 0, 0)
    @file_call(90, from, 438 - @and(438, mask), 0)
    file.rename(from, path)?
}

// Before the server starts

fn @bodies_check(settings: http.Settings) {
    let folder = settings.folder ?? return
    if !file.isFolder(folder.path) { @stop(@place(@word("")), @word("There is no folder `{folder.path}` for the bodies of requests. Make it first, for example with `file.makeFolder`.")) }
    // access: to write in it and to go through it.
    if @file_call(21, folder.path, 3, 0) < 0 { @stop(@place(@word("")), @word("This program may not write in the folder `{folder.path}` for the bodies of requests.")) }
    if folder.fileLimit < 0 || folder.free < 0 || folder.free > 1125899906842624 || folder.from < 0 || folder.from > 104857600 {
        @stop(@place(@word("")), @word("The `fileLimit` and `free` of an http.Folder cannot be below 0, `free` is at most a petabyte, and `from` can be 0 to 104857600 bytes, which is 100 MB."))
    }
}

// Whether a bodyLimit above 100 MB is fine.
fn @bodies_fit(settings: http.Settings): bool { settings.folder != none && settings.bodyLimit > 0 && settings.bodyLimit <= 1099511627776 }

// A worker starts.
fn @bodies_start(s: int, settings: http.Settings) {
    @set(27, @map_memory(524288))
    let folder = settings.folder ?? return
    let path = @map_memory(8192)
    let name = @word(if folder.path.endsWith("/") { folder.path } else { folder.path + "/" })
    if @load(name + 8) > 4000 { @stop(@place(@word("")), @word("The path of the http.Folder is too long.")) }
    @copy(path, name, 16 + @load(name + 8))
    @store(path, 0)
    @store(s + 2400, path)
    @store(s + 2408, if folder.fileLimit == 0 { settings.bodyLimit } else { folder.fileLimit })
    @store(s + 2416, folder.from)
    @store(s + 2424, folder.free)
    @store(s + 136, folder.from.min(settings.bodyLimit).max(1048576) + 131072)
    @bodies_sweep(folder.path)
}

// Deletes the files of workers that were killed.
fn @bodies_sweep(folder: string) {
    let names = file.list(folder) catch { _ -> return }
    for name in names {
        if name.len != 37 || !name.startsWith(".pep-") { continue }
        let path = "{folder}/{name}"
        // open: to read, never through a link, without waiting, and closed when another program starts.
        let opened = @file_call(2, path, 657408, 0)
        if opened < 0 { continue }
        // flock: only when nobody else has it.
        if @call(73, opened, 6, 0) == 0 { @file_call(87, path, 0, 0) }
        @call(3, opened, 0, 0)
    }
}

// The start of a body

// Whether this request has a body that is looked at while it comes in: a form, one in chunks, or a large one.
fn @bodies_takes(s: int, data: int, head: int): bool {
    if @load(s + 232) == 0 && @load(s + 360) == 0 { return false }
    // The server refuses these two.
    if @load(s + 360) == 1 && (@load(s + 256) == 0 || @load(s + 272) == 1) { return false }
    if @load(s + 360) == 1 || @load(s + 232) > @load(s + 2416) { return true }
    let mark = @get(0)
    let type = @http_header(@copied_text(data, head), @word("content-type"))
    let isForm = type != 0 && @http_mark(type) != 0
    @release(mark)
    isForm
}

// What came so far starts with a head and a part of its body.
fn @bodies_begin(s: int, c: int, socket: int, data: int, total: int) {
    let scratch = @get(0)
    @store(s + 2440, 0)
    @store(s + 296, @load(s + 72))
    let head = @load(s + 224)
    let b = @map_memory(131072 + 65536 + @load(s + 136) + 2097152)
    @store(@get(27) + socket * 8, b)
    @copy(b + 131072, data, head)
    @store(b, if @load(s + 360) == 1 { 2 } else { 1 })
    @store(b + 8, @load(s + 232))
    @store(b + 40, 1)
    @store(b + 104, head)
    let type = @http_header(@copied_text(data, head), @word("content-type"))
    let mark = if type == 0 { 0 } else { @http_mark(type) }
    if mark != 0 {
        if @load(mark + 8) > 300 {
            // RFC 2046 has at most 70 letters for it.
            @store(b + 144, 400)
        } else {
            @copy(b + 1024, mark, 16 + @load(mark + 8))
            @store(b + 80, b + 1024)
        }
        // As if a new line stood before the first mark, and in a part that nobody wants.
        @store(b + 88, 1)
        @store(b + 96, 2)
        @store_byte(b + 32768, 13)
        @store_byte(b + 32769, 10)
        @bodies_files(b)
        let word = @load(b + 120) + 8
        @copy(b + 131072 + head, word + 16, 36)
        @store(b + 112, 36)
        @bodies_keep(b, @word("\r\n") + 16, 2)
    } else if @load(b) == 1 {
        @bodies_open(s, b)
    }
    if @load(b) == 1 && @load(b + 144) == 0 && !@bodies_have_room(s, @load(b + 8)) { @store(b + 144, 507) }
    if @load(s + 248) == 1 && total == head && @load(b + 144) == 0 {
        // It goes out with the answers that are to be sent before it.
        @store(s + 48, @http_put(@load(s + 40) + @load(s + 48), @word("HTTP/1.1 100 Continue\r\n\r\n")) - @load(s + 40))
    }
    @bodies_feed(s, b, data + head, total - head)
    @release(scratch)
}

fn @bodies_files(b: int) {
    let files = @map_memory(8192)
    @store(b + 120, files)
    // Its word: 16 bytes by chance, as letters, behind `pep-`.
    let chance = @scratch(16)
    @call(318, chance, 16, 0)
    @store(files + 8, 0)
    @store(files + 16, 36)
    @copy(files + 24, @word("pep-") + 16, 4)
    @write_hex(files + 28, chance, 16)
}

fn @bodies_of(socket: int): int { @load(@get(27) + socket * 8) }

fn @bodies_is_coming(c: int): bool { @bodies_of((c - @get(41)) / 128) != 0 }

// While it comes in

fn @bodies_read(s: int, c: int, socket: int, b: int) {
    // Room before it for what waits, and first what is left of a line between chunks.
    let base = @load(s + 32) + 131072
    let left = @load(b + 168)
    @copy(base, b + 4096, left)
    let count = @call(0, socket, base + left, 983040 - left)
    if count == -11 || count == -4 { return }
    if count < 1 {
        @http_close(s, socket)
        return
    }
    // All of this place goes back to Linux when nothing large came for a while, also what smaller pieces have touched.
    @store(s + 296, @load(s + 72))
    // There is no limit for all of it, only for how long nothing comes.
    @store(c + 48, @load(s + 72) + 30)
    let scratch = @get(0)
    @store(b + 168, 0)
    @bodies_feed(s, b, base, left + count)
    @release(scratch)
    @bodies_go_on(s, c, socket)
}

// Bytes from the connection, right behind each other. What comes after the body is kept for the next request.
fn @bodies_feed(s: int, b: int, from: int, size: int) {
    if @load(b + 144) != 0 { return }
    let mut after = size
    if @load(b) == 1 {
        let count = size.min(@load(b + 8))
        @bodies_take(s, b, from, count)
        @store(b + 8, @load(b + 8) - count)
        if @load(b + 8) != 0 { return }
        after = count
    } else {
        let chunks = b + 16
        @store(chunks, 0)
        @store(chunks + 8, 0)
        // As if all that was there before stood in front of it, for the limit.
        @store(chunks + 48, -@load(b + 72))
        @http_chunks(s, chunks, from, size)
        let next = @load(chunks + 24)
        let count = @load(chunks + 8)
        after = @load(chunks)
        @store(b + 72, @load(b + 72) + count)
        @bodies_take(s, b, from, count)
        if next < 0 {
            if @load(b + 144) == 0 { @store(b + 144, -next) }
            return
        }
        if next < 5 {
            @store(b + 168, @load(chunks + 40) - after)
            @copy(b + 4096, from + after, @load(b + 168))
            return
        }
    }
    if @load(b + 144) != 0 { return }
    if @load(b + 80) != 0 { @bodies_end_form(b) }
    @store(b + 152, 1)
    @store(b + 160, size - after)
    @copy(b + 131072 + @load(b + 104) + @load(b + 112), from + after, size - after)
}

// Bytes of the body itself.
fn @bodies_take(s: int, b: int, from: int, size: int) {
    if @load(b + 144) != 0 || size == 0 { return }
    if @load(b + 80) != 0 {
        @bodies_parts(s, b, from, size)
        return
    }
    if @load(b + 128) == 0 {
        if @load(b + 112) + size <= @load(s + 2416) {
            @bodies_keep(b, from, size)
            return
        }
        // Larger than anybody could know.
        @bodies_open(s, b)
        let before = @load(b + 112)
        @store(b + 112, 0)
        @bodies_write(s, b, b + 131072 + @load(b + 104), before)
        @forget(b + 131072 + @load(b + 104), before)
    }
    @bodies_write(s, b, from, size)
}

fn @bodies_keep(b: int, from: int, size: int) {
    @copy(b + 131072 + @load(b + 104) + @load(b + 112), from, size)
    @store(b + 112, @load(b + 112) + size)
}

// The parts of a form. What cannot be told apart yet, such as the start of a mark, waits for the next bytes. There is room for it before these.
fn @bodies_parts(s: int, b: int, given: int, size: int) {
    let mark = @load(b + 80)
    let markSize = @load(mark + 8)
    let from = given - @load(b + 96)
    @copy(from, b + 32768, @load(b + 96))
    // As a text, for those that read forms. Nothing before it is needed any more.
    let text = from - 16
    let length = size + @load(b + 96)
    @store(text, 0)
    @store(text + 8, length)
    let mut at = 0
    // Where to look for the next mark, which can be after one that was none.
    let mut next = 0
    while @load(b + 144) == 0 {
        if @load(b + 88) == 2 {
            // Behind the last mark is nothing that counts.
            at = length
            break
        }
        if @load(b + 88) == 0 {
            // From the new line behind the mark on, as there can be no lines at all. First the next mark, and no further than
            // the lines of a part may go: there can be a mark every few bytes, and an empty line nowhere.
            @store(text + 8, length.min(at + 20000))
            let found = @bodies_mark(text, mark, at + 2)
            @store(text + 8, found)
            let end = @find(text, @word("\r\n\r\n"), at)
            @store(text + 8, length)
            // Never more of them in one part, however they come in. What waits here has only so much room.
            if end - at > 16384 + if end == length { markSize } else { 0 } {
                @store(b + 144, 431)
                break
            }
            if end == found {
                // The mark is the end of this part, which has no more to it then.
                let after = @http_after_spaces(text, found + markSize)
                if found == length || after + 2 > length { break }
                @store(b + 88, if @load_byte(from + found + markSize) == 45 { 2 } else { 0 })
                at = after
                continue
            }
            // The empty line can be the start of a mark that is not all here.
            let rest = length - end - 2
            if rest < markSize && @equal(from + end + 2, mark + 16, rest) == 1 { break }
            @bodies_part(s, b, from + at + 2, end + 2 - at)
            at = end + 4
            next = at
            @store(b + 88, 1)
            continue
        }
        let found = @find(text, mark, next)
        if found == length {
            let safe = (length - markSize + 1).max(at)
            @bodies_give(s, b, from + at, safe - at)
            at = safe
            break
        }
        @bodies_give(s, b, from + at, found - at)
        at = found
        let after = @http_after_spaces(text, found + markSize)
        if after + 2 > length && after - found < 1000 { break }
        if !@http_mark_ends(text, found + markSize) || after - found >= 1000 {
            // The start of something longer.
            next = found + 2
            continue
        }
        if @load(b + 208) != 0 { @bodies_keep(b, @word("\r\n") + 16, 2) }
        @store(b + 208, 0)
        @store(b + 128, 0)
        @store(b + 216, @load(b + 112))
        @store(b + 88, if @load_byte(from + found + markSize) == 45 { 2 } else { 0 })
        at = after
        next = at
    }
    @store(b + 96, length - at)
    if @load(b + 144) == 0 { @copy(b + 32768, from + at, length - at) }
}

// The next mark from here on that is one, or of which nobody can say it yet. Or else the length of the text. One with a
// thousand spaces behind it is none, as those would have to wait too.
fn @bodies_mark(text: int, mark: int, from: int): int {
    let length = @load(text + 8)
    let size = @load(mark + 8)
    let mut at = @find(text, mark, from)
    while at < length {
        let after = @http_after_spaces(text, at + size)
        if after - at < 1000 && (after + 2 > length || @http_mark_ends(text, at + size)) { return at }
        at = @find(text, mark, at + 2)
    }
    length
}

// The lines at the start of a part, up to the empty one. They say what becomes of it.
fn @bodies_part(s: int, b: int, from: int, size: int) {
    let scratch = @get(0)
    let part = @http_part(from, size)
    if part != 0 && (@load(part + 8) == 0 || @load(@load(part + 8) + 8) != 0) {
        let mark = @load(b + 80)
        if @bodies_fits(b, size + @load(mark + 8) + 8) {
            // Without the new line before it, as each part ends with one.
            @bodies_keep(b, mark + 18, @load(mark + 8) - 2)
            @bodies_keep(b, @word("\r\n") + 16, 2)
            @bodies_keep(b, from, size)
            if @load(part + 8) == 0 {
                @store(b + 208, 1)
            } else {
                @store(b + 208, 2)
                @bodies_open(s, b)
            }
        }
    }
    @release(scratch)
}

// All that stays in memory of a form can have a megabyte.
fn @bodies_fits(b: int, more: int): bool {
    if @load(b + 112) + more <= 1048576 { return true }
    @store(b + 144, 413)
    false
}

fn @bodies_give(s: int, b: int, from: int, size: int) {
    if size == 0 { return }
    let where = @load(b + 208)
    if where == 1 {
        if @bodies_fits(b, size + 8) { @bodies_keep(b, from, size) }
    } else if where == 2 { @bodies_write(s, b, from, size) }
}

// The end of the last part. One that was cut off is left out.
fn @bodies_end_form(b: int) {
    if @load(b + 88) != 2 {
        // Up to the last mark there was, or else up to the word at the start.
        @store(b + 112, @load(b + 216).max(38))
    }
    let mark = @load(b + 80)
    @bodies_keep(b, mark + 18, @load(mark + 8) - 2)
    @bodies_keep(b, @word("--\r\n") + 16, 4)
}

// Files

// Makes a file of its own for what comes, and has a lock on it.
fn @bodies_open(s: int, b: int) {
    if @load(b + 120) == 0 { @bodies_files(b) }
    let files = @load(b + 120)
    let count = @load(files)
    if count == 100 {
        @store(b + 144, 413)
        return
    }
    let one = files + 64 + count * 64
    let chance = @scratch(16)
    for i in 0..10 {
        @call(318, chance, 16, 0)
        @write_hex(one + 16, chance, 16)
        let path = @bodies_path(s, one)
        // open: to write, new, never through a link, closed when another program starts, for nobody else.
        let opened = @call(2, path + 16, 655553, 384)
        if opened < 0 {
            @bodies_broken(b, opened)
            return
        }
        // fstat: how many names it has is at 16. Somebody who has just started may have been faster with the lock, and has deleted it.
        let about = @scratch(144)
        let mut locked = -4
        while locked == -4 { locked = @call(73, opened, 6, 0) }
        let known = if locked == 0 { @call(5, opened, about, 0) } else { -1 }
        if known == 0 && @load(about + 16) > 0 {
            @store(one, opened)
            @store(one + 8, 0)
            @store(files, count + 1)
            @store(b + 128, one)
            return
        }
        // Linux did not say that somebody else took it away, so it is still there under its name, and would stay. unlink
        if known != 0 { @call(87, path + 16, 0, 0) }
        @call(3, opened, 0, 0)
    }
    @store(b + 144, 500)
}

// Its path, with a 0 behind it for Linux.
fn @bodies_path(s: int, one: int): int {
    let folder = @load(s + 2400)
    let length = @load(folder + 8)
    let path = @scratch(16 + length + 38)
    @store(path, 0)
    @store(path + 8, length + 37)
    @copy(path + 16, folder + 16, length)
    @copy(path + 16 + length, @word(".pep-") + 16, 5)
    @copy(path + 21 + length, one + 16, 32)
    @store_byte(path + 53 + length, 0)
    path
}

fn @bodies_write(s: int, b: int, from: int, size: int) {
    let one = @load(b + 128)
    if @load(b + 144) != 0 || one == 0 || size == 0 { return }
    if @load(one + 8) + size > @load(s + 2408) {
        @store(b + 144, 413)
        return
    }
    @store(b + 200, @load(b + 200) + size)
    if @load(b + 200) > 16777216 {
        @store(b + 200, 0)
        if !@bodies_have_room(s, 0) {
            @store(b + 144, 507)
            return
        }
    }
    let mut at = 0
    while at < size {
        let count = @call(1, @load(one), from + at, size - at)
        if count == -4 { continue }
        if count <= 0 {
            @bodies_broken(b, count)
            return
        }
        at += count
    }
    @store(one + 8, @load(one + 8) + size)
}

// Linux has refused something about a file. A full disk is one, and so is who may have no more on it.
fn @bodies_broken(b: int, error: int) {
    @store(b + 144, if error == -28 || error == -122 { 507 } else if error == -24 || error == -23 { 503 } else { 500 })
    print("The body of a request could not be written: {@file_problem(error)}.")
}

// Whether the disk can take so many bytes more.
fn @bodies_have_room(s: int, more: int): bool {
    let mark = @get(0)
    let about = @scratch(120)
    @fill(about, 0, 120)
    // statfs: the size of a block at 8, and how many are free for this user at 32.
    let isKnown = @call(137, @load(s + 2400) + 16, about, 0) == 0
    let free = @load(about + 32).min(4398046511104) * (@load(about + 8).min(1048576) / 512) / 2
    @set(0, mark)
    !isKnown || free >= (more + @load(s + 2424)) / 1024
}

// The end of a body

// When a body is there, or is refused, and nothing else is left to be answered before it. In rounds, as another one can be behind it.
fn @bodies_go_on(s: int, c: int, socket: int) {
    while @load(c) == 1 {
        let b = @bodies_of(socket)
        if b == 0 || (@load(b + 144) == 0 && @load(b + 152) == 0) { return }
        if @load(c + 24) != 0 || @load(c + 64) != 0 || @load(c + 56) != 0 || @load(c + 96) != 0 { return }
        @store(@get(27) + socket * 8, 0)
        let data = b + 131072
        let head = @load(b + 104)
        if @load(b + 144) != 0 {
            // For what is told about it, the first line is looked at again.
            @store(s + 2448, 1)
            @http_parse(s, data, head)
            @http_refuse(s, c, socket, @load(b + 144), data + head)
            @store(c + 56, 2)
            let sent = @http_send(s, c, socket)
            if sent < 0 { @http_close(s, socket) } else if sent == 1 && @load(c + 64) == 0 { @http_sent(s, c, socket) }
            @bodies_drop(s, @load(b + 120))
        } else {
            @store(s + 2448, @load(b + 112) + 1)
            @store(s + 2456, @load(b + 120))
            @http_process(s, c, socket, data, head + @load(b + 112) + @load(b + 160))
            // There may have been no task for it.
            @bodies_drop(s, @load(s + 2456))
            @store(s + 2456, 0)
        }
        @bodies_unmap(s, b)
    }
}

fn @bodies_unmap(s: int, b: int) { @call(11, b, 131072 + 65536 + @load(s + 136) + 2097152, 0) }

// A connection has ended while its body was on its way.
fn @bodies_left(s: int, socket: int) {
    let b = @bodies_of(socket)
    if b == 0 { return }
    @store(@get(27) + socket * 8, 0)
    @bodies_drop(s, @load(b + 120))
    @bodies_unmap(s, b)
}

// The worker ends. When the time to stop ran out, bodies are still on their way and requests still at work, and nobody else would delete their files.
fn @bodies_stop(s: int) {
    if @get(27) == 0 { return }
    for socket in 0..@load(s + 80) + 1 { @bodies_left(s, socket) }
    for i in 0..@get(43) {
        let task = @load(@get(42) + i * 8)
        if @load(task + 88) == 0 || @load(task + 440) == 0 || @load(task + 464) != s { continue }
        @bodies_drop(s, @load(task + 440))
        @store(task + 440, 0)
    }
}

// Deletes the files that are still there under their names, and closes all.
fn @bodies_drop(s: int, files: int) {
    if files == 0 { return }
    let mark = @get(0)
    for i in 0..@load(files) {
        let one = files + 64 + i * 64
        // unlink
        @call(87, @bodies_path(s, one) + 16, 0, 0)
        @call(3, @load(one), 0, 0)
    }
    @release(mark)
    @call(11, files, 8192, 0)
}

// In the handler

// The path of the file with the body, when that is one and no form.
fn @bodies_file(s: int): string {
    let files = @load(@get(46) + 440)
    if @load(files) == 0 || @load(s + 232) != 0 { return "" }
    @value(@bodies_path(s, files + 64))
}

// Which of the files of the request this one of a form is, or 0: `number` counts those that have a name. The body is that of the request that the server is about to answer, or of a copy
// of it, when it starts with the word that belongs to its files.
fn @bodies_upload(body: int, number: int): int {
    let mut task = @get(46) // BODIES ASYNC: if @load(task + 344) != 0 { task = @load(task + 344) }
    if @get(27) == 0 { return 0 }
    let files = @load(task + 440)
    if files == 0 || number >= @load(files) || @load(body + 8) < 36 || @equal(body + 16, files + 24, 36) == 0 { return 0 }
    files + 64 + number * 64
}

fn @bodies_upload_path(one: int): string {
    if one == 0 { return "" }
    let mut task = @get(46) // BODIES ASYNC: if @load(task + 344) != 0 { task = @load(task + 344) }
    @value(@bodies_path(@load(task + 464), one))
}
