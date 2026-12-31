// The part of every program that manages memory. Only this file can use the
// raw operations (@load, @store, @syscall and so on), and they check nothing.
//
// In memory, a text is [size of its block][length][bytes], a list is
// [size of its block][length][items], and a struct is its fields. A map is told
// about further down. Everything
// but a number is an address, and takes 8 bytes. The size is 0 in scratch.
//
// Owned memory of the script starts at 2^44 and its scratch memory at 2^45,
// both 2^36 bytes long. A task has both of its own, somewhere above that.
// Linux gives them real memory only where they are touched.
//
// Words kept for the whole program: 0 end of scratch, 1 where it is written
// down which owned memory is free, 2 the time zones that were read or 0 (see zones.pep), 3 bytes copied, 4 and 5 for @begin_result, 6
// the error that a function failed with or 0. For tasks: 40 the epoll file, 41
// what each file is for, 42 all tasks and 43 how many, 44 the first free one,
// 45 the one that is the loop, 46 the one that runs, 47 how far down its stack
// may go, 48 and 49 the end and the start of its scratch memory, 50 to 55 for
// JSON, 56 the time in seconds,
// 12 what mysql.pep does once a second or 0, 13 the page of shared.pep or 0, 14 the roots that the client trusts or 0,
// 33 and 34 what the last mistake said, for http.mistake, 35 and 36 for files.pep, 15 the files that are read line by line or 0, 39 those that are written piece by piece or 0, 28 how JSON is read (see fields.pep), 16 the locks on files or 0,
// 7 and 8 what the hashes of this process are mixed with, 57 the first task that can go on, 60 where the program called
// the library (a text), 62 the guard.
//
// TASKS is how many there can be: 4096, or more in a program with streams or net.serve, which may wait for hours.
//
// What follows WRITES in a comment is for a program with writing.pep. CHECKING is 0; or 1 to fill freed memory with junk and not use it again; or
// 2 to fill it and use it again at once.

fn @start() {
    @reserve(PROGRAM)
    @reserve(SCRATCH)
    @task_memory(PROGRAM, PROGRAM_END, SCRATCH, SCRATCH_END)
    let loop = PROGRAM
    @set(45, loop)
    @set(46, loop)
    @set(1, loop + 512)
    @set(0, SCRATCH)
    @set(48, SCRATCH_END - 65536)
    @set(49, SCRATCH)
}

fn @reserve(at: int) {
    // mmap: read and write; private, without a file, not counted, exactly here.
    if @syscall(9, at, ARENA_SIZE, 3, 1064994, -1, 0) != at { @no_memory() }
}

// Scratch memory. @scratch(size) moves its end up and gives where it was.

fn @release(mark: int) {
    let used = @get(0) - mark
    if CHECKING != 0 { @fill(mark, 170, used) }
    // After something large, the memory goes back to Linux.
    if used > 4194304 { @forget(mark, used) }
    @set(0, mark)
}

// madvise. Only pages that are all inside: the rest of the first and the last belongs to the neighbors.
fn @forget(at: int, size: int) {
    let from = (at + 4095) / 4096 * 4096
    let to = (at + size) / 4096 * 4096
    if CHECKING == 0 { @syscall(28, from, to - from, 4, 0, 0, 0) }
}

// A result is built at the end of scratch memory, with addresses as they will
// be once it has moved down to the mark.
fn @begin_result(mark: int): int {
    let start = @get(0)
    @set(4, mark)
    @set(5, start - mark)
    start
}

fn @end_result(mark: int, start: int) {
    let size = @get(0) - start
    @copy(mark, start, size)
    @release(mark + size)
}

// Whether a value can stay where it is: part of the program, or the caller's.
fn @stays(value: int): bool {
    value < PROGRAM || (value >= @get(49) && value < @get(4))
}

// Owned memory: blocks of 32 bytes and its doubles.

fn @size_class(size: int): int {
    if size <= 32 { 0 } else { @log2(size - 1) - 4 }
}

fn @class_size(class: int): int { @double(32, class) }

// Where it is written down: 0 the end of what was used so far, 8 how many blocks
// are in use, 16 the end of all, 24 the start, and from 64 on the free blocks of
// each size.

fn @own(size: int): int {
    let heap = @get(1)
    if CHECKING == 0 && size <= 32 {
        let free = @load(heap + 64)
        if free != 0 {
            @store(heap + 64, @load(free))
            return free
        }
        let at = @load(heap)
        let end = at + 32
        if end > @load(heap + 16) { @no_memory() }
        @store(heap, end)
        return at
    }
    let class = @size_class(size)
    if CHECKING != 0 { @store(heap + 8, @load(heap + 8) + 1) }
    let row = heap + class * 8
    let free = @load(row + 64)
    if free != 0 {
        @store(row + 64, @load(free))
        return free
    }
    let at = @load(heap)
    let end = at + @class_size(class)
    if end > @load(heap + 16) { @no_memory() }
    @store(heap, end)
    at
}

fn @disown(at: int, size: int) {
    let heap = @get(1)
    if CHECKING == 0 && size <= 32 {
        @store(at, @load(heap + 64))
        @store(heap + 64, at)
        return
    }
    let class = @size_class(size)
    if CHECKING != 0 { @store(heap + 8, @load(heap + 8) - 1) }
    if CHECKING != 0 { @fill(at, 170, @class_size(class)) }
    if CHECKING == 1 { return }
    if class > 14 { @forget(at, size) }
    let row = heap + class * 8
    @store(at, @load(row + 64))
    @store(row + 64, at)
}

// A block for a text or list of this size, with the size it really has.
fn @own_growing(size: int): int {
    let heap = @get(1)
    if CHECKING == 0 && size <= 32 {
        let free = @load(heap + 64)
        if free != 0 {
            @store(heap + 64, @load(free))
            @store(free, 32)
            return free
        }
        let at = @load(heap)
        let end = at + 32
        if end > @load(heap + 16) { @no_memory() }
        @store(heap, end)
        @store(at, 32)
        return at
    }
    let class = @size_class(size)
    let block = @class_size(class)
    if CHECKING != 0 { @store(heap + 8, @load(heap + 8) + 1) }
    let row = heap + class * 8
    let free = @load(row + 64)
    if free != 0 {
        @store(row + 64, @load(free))
        @store(free, block)
        return free
    }
    let at = @load(heap)
    let end = at + block
    if end > @load(heap + 16) { @no_memory() }
    @store(heap, end)
    @store(at, block)
    at
}

fn @copy_bytes(to: int, from: int, size: int) {
    if CHECKING != 0 { @set(3, @get(3) + size) }
    @copy(to, from, size)
}

// Text

// A text that is written in the program is there forever and never changes, so it is never copied or freed.
fn @keep_text(text: int): int {
    if text < PROGRAM { return text }
    let length = @load(text + 8)
    if CHECKING == 0 && length <= 16 {
        let heap = @get(1)
        let free = @load(heap + 64)
        let mut new = free
        if free != 0 {
            @store(heap + 64, @load(free))
        } else {
            new = @load(heap)
            let end = new + 32
            if end > @load(heap + 16) { @no_memory() }
            @store(heap, end)
        }
        @store(new, 32)
        @store(new + 8, length)
        if length > 0 { @store(new + 16, @load(text + 16)) }
        if length > 8 { @store(new + 24, @load(text + 24)) }
        return new
    }
    let size = 16 + length
    let new = @own_growing(size)
    @copy_bytes(new + 8, text + 8, size - 8)
    new
}

// A variable whose value has moved elsewhere holds 0, which is below that too.
fn @free_text(text: int) {
    if text < PROGRAM { return }
    let size = @load(text)
    if CHECKING == 0 && size == 32 {
        let heap = @get(1)
        @store(text, @load(heap + 64))
        @store(heap + 64, text)
        return
    }
    @disown(text, size)
}

fn @copy_text(text: int): int {
    if text < PROGRAM { return text }
    let length = @load(text + 8)
    if CHECKING == 0 && length <= 16 {
        let new = @scratch(16 + length)
        @store(new, 0)
        @store(new + 8, length)
        if length > 0 { @store(new + 16, @load(text + 16)) }
        if length > 8 { @store(new + 24, @load(text + 24)) }
        return new
    }
    let size = 16 + length
    let new = @scratch(size)
    @store(new, 0)
    @copy_bytes(new + 8, text + 8, size - 8)
    new
}

fn @save_text(text: int): int {
    if @stays(text) { text } else { @copy_text(text) - @get(5) }
}

// Functions as values, in a program where one of them remembers something. Each is the address of a word
// with that of its code. For one that remembers nothing the word is part of the program, as a fixed text is.
// Else it is the start of a block: [code][a function for the block, see Runtime::care()][what it remembers].

fn @keep_function(value: int): int { if value < PROGRAM { value } else { @invoke_code(@load(value + 8), 0, value, 0) } }

fn @copy_function(value: int): int { if value < PROGRAM { value } else { @invoke_code(@load(value + 8), 1, value, 0) } }

fn @save_function(value: int): int { if @stays(value) { value } else { @invoke_code(@load(value + 8), 2, value, 0) } }

fn @free_function(value: int) { if value >= PROGRAM { @invoke_code(@load(value + 8), 3, value, 0) } }

// The same code, and the same values remembered.
fn @same_function(a: int, b: int): int {
    if @load(a) != @load(b) { return 0 }
    if a < PROGRAM { 1 } else { @invoke_code(@load(a + 8), 4, a, b) }
}

fn @join(a: int, b: int): int {
    let first = @load(a + 8)
    let second = @load(b + 8)
    let new = @scratch(16 + first + second)
    @store(new, 0)
    @store(new + 8, first + second)
    @copy_bytes(new + 16, a + 16, first)
    @copy_bytes(new + 16 + first, b + 16, second)
    new
}

fn @extend(text: int, more: int) {
    let before = @load(text + 8)
    let added = @load(more + 8)
    @set(0, text)
    @scratch(16 + before + added)
    @store(text + 8, before + added)
    @copy_bytes(text + 16 + before, more + 16, added)
}

fn @append(place: int, more: int) {
    let text = @load(place)
    let before = @load(text + 8)
    let added = @load(more + 8)
    let size = 16 + before + added
    if size <= @load(text) {
        @copy_bytes(text + 16 + before, more + 16, added)
        @store(text + 8, before + added)
        return
    }
    let new = @own_growing(size)
    @store(new + 8, before + added)
    @copy_bytes(new + 16, text + 16, before)
    @copy_bytes(new + 16 + before, more + 16, added)
    @store(place, new)
    @free_text(text)
}

fn @same_text(a: int, b: int): int {
    let length = @load(a + 8)
    if length != @load(b + 8) { return 0 }
    @equal(a + 16, b + 16, length)
}

// Below 0 when the first comes before the second, 0 when they are the same, and else above 0.
fn @text_order(a: int, b: int): int {
    let first = @load(a + 8)
    let second = @load(b + 8)
    let both = if first < second { first } else { second }
    let mut at = 0
    while at + 8 <= both && @load(a + 16 + at) == @load(b + 16 + at) { at += 8 }
    while at < both {
        let difference = @load_byte(a + 16 + at) - @load_byte(b + 16 + at)
        if difference != 0 { return difference }
        at += 1
    }
    first - second
}

fn @int_text(number: int): int { @end_json(@write_json_int(@begin_json(), number)) }

fn @part(text: int, from: int, to: int): int {
    let new = @scratch(16 + to - from)
    @store(new, 0)
    @store(new + 8, to - from)
    @copy_bytes(new + 16, text + 16 + from, to - from)
    new
}

fn @find(text: int, wanted: int, from: int): int {
    let length = @load(text + 8)
    let size = @load(wanted + 8)
    if size == 0 || from >= length { return length }
    let first = @load_byte(wanted + 16)
    if size == 1 { return from + @find_byte(text + 16 + from, first, length - from) }
    let mut at = from
    while at + size <= length {
        at += @find_byte(text + 16 + at, first, length - at)
        if at + size > length { break }
        if @equal(text + 16 + at, wanted + 16, size) == 1 { return at }
        at += 1
    }
    length
}

fn @split(text: int, separator: int): int {
    let length = @load(text + 8)
    let size = @load(separator + 8)
    if size == 1 {
        let byte = @load_byte(separator + 16)
        let data = text + 16
        let mut count = 1
        let mut at = @find_byte(data, byte, length)
        while at < length {
            count += 1
            at += 1 + @find_byte(data + at + 1, byte, length - at - 1)
        }
        let list = @scratch(16 + count * 8)
        @store(list, 0)
        @store(list + 8, count)
        let mut from = 0
        for i in 0..count - 1 {
            let len = @find_byte(data + from, byte, length - from)
            let piece = @scratch(16 + len)
            @store(piece, 0)
            @store(piece + 8, len)
            @copy_bytes(piece + 16, data + from, len)
            @set_item(list, i, piece)
            from += len + 1
        }
        let rest = length - from
        let last = @scratch(16 + rest)
        @store(last, 0)
        @store(last + 8, rest)
        @copy_bytes(last + 16, data + from, rest)
        @set_item(list, count - 1, last)
        return list
    }
    let mut count = 1
    let mut at = @find(text, separator, 0)
    while at < length {
        count += 1
        at = @find(text, separator, at + size)
    }
    let list = @scratch(16 + count * 8)
    @store(list, 0)
    @store(list + 8, count)
    let mut from = 0
    for i in 0..count {
        let to = @find(text, separator, from)
        @set_item(list, i, @part(text, from, to))
        from = to + size
    }
    list
}

fn @contains(text: int, wanted: int): int {
    if @load(wanted + 8) == 0 || @find(text, wanted, 0) < @load(text + 8) { 1 } else { 0 }
}

fn @starts_with(text: int, start: int): int {
    let size = @load(start + 8)
    if size > @load(text + 8) { 0 } else { @equal(text + 16, start + 16, size) }
}

fn @ends_with(text: int, end: int): int {
    let size = @load(end + 8)
    let length = @load(text + 8)
    if size > length { 0 } else { @equal(text + 16 + length - size, end + 16, size) }
}

fn @is_blank(byte: int): bool { byte == 32 || (byte >= 9 && byte <= 13) }

fn @trim(text: int): int {
    let mut from = 0
    let mut to = @load(text + 8)
    while from < to && @is_blank(@load_byte(text + 16 + from)) { from += 1 }
    while to > from && @is_blank(@load_byte(text + 15 + to)) { to -= 1 }
    @part(text, from, to)
}

// Of the letters a to z only.
fn @lower(text: int): int { @moved(text, 65, 32) }

fn @upper(text: int): int { @moved(text, 97, -32) }

fn @moved(text: int, first: int, by: int): int {
    let length = @load(text + 8)
    let new = @part(text, 0, length)
    for i in 0..length {
        let byte = @load_byte(new + 16 + i)
        if byte >= first && byte < first + 26 { @store_byte(new + 16 + i, byte + by) }
    }
    new
}

fn @replace(text: int, old: int, by: int): int { if @load(old + 8) == 0 { @part(text, 0, @load(text + 8)) } else { @join_list(@split(text, old), by) } }

fn @join_list(list: int, between: int): int {
    let count = @load(list + 8)
    let gap = @load(between + 8)
    let mut length = 0
    for i in 0..count { length += @load(@item(list, i) + 8) + if i == 0 { 0 } else { gap } }
    let new = @scratch(16 + length)
    @store(new, 0)
    @store(new + 8, length)
    let mut to = new + 16
    for i in 0..count {
        if i != 0 {
            @copy(to, between + 16, gap)
            to += gap
        }
        let item = @item(list, i)
        @copy(to, item + 16, @load(item + 8))
        to += @load(item + 8)
    }
    new
}

// Digits, with a `-` before them or not. Gives where the number is, or 0.
fn @to_int(text: int): int {
    let length = @load(text + 8)
    let isNegative = length > 0 && @load_byte(text + 16) == 45
    let start = if isNegative { 1 } else { 0 }
    if length == start { return 0 }
    let mut value = 0
    for i in start..length {
        let digit = @load_byte(text + 16 + i) - 48
        if digit < 0 || digit > 9 { return 0 }
        if value < -922337203685477580 || (value == -922337203685477580 && digit > 8) { return 0 }
        value = value * 10 - digit
    }
    if !isNegative && value == -9223372036854775808 { return 0 }
    let place = @scratch(8)
    @store(place, if isNegative { value } else { -value })
    place
}

// What a place in a text or list means: below 0 it counts from the end, and what is outside is cut to its ends.
fn @place_in(at: int, length: int): int {
    let place = if at < 0 { at + length } else { at }
    if place < 0 { 0 } else if place > length { length } else { place }
}

fn @slice(text: int, from: int, to: int): int {
    let start = @place_in(from, @load(text + 8))
    let end = @place_in(to, @load(text + 8))
    @part(text, start, if end < start { start } else { end })
}

// A number where it may be missing has a place of its own.
fn @maybe_number(number: int): int {
    let place = @scratch(8)
    @store(place, number)
    place
}

// The same for a place in a text or list, which is missing when it is below 0.
fn @maybe_place(at: int): int { if at < 0 { 0 } else { @maybe_number(at) } }

fn @index_of(text: int, wanted: int): int {
    if @load(wanted + 8) == 0 { return @maybe_place(0) }
    let at = @find(text, wanted, 0)
    @maybe_place(if at == @load(text + 8) { -1 } else { at })
}

fn @last_index_of(text: int, wanted: int): int {
    let size = @load(wanted + 8)
    let mut at = @load(text + 8) - size
    if size == 0 { return @maybe_place(at) }
    let first = @load_byte(wanted + 16)
    while at >= 0 && (@load_byte(text + 16 + at) != first || @equal(text + 16 + at, wanted + 16, size) == 0) { at -= 1 }
    @maybe_place(at)
}

// How many bytes the character at this place has. A byte that is no part of a right one counts as one by itself.
fn @char_size(at: int, end: int): int {
    if @load_byte(at) < 128 { return 1 }
    let size = @utf8_size(at, end)
    if size == 0 { 1 } else { size }
}

fn @char_count(text: int): int {
    let end = text + 16 + @load(text + 8)
    let mut at = text + 16
    let mut count = 0
    while at < end {
        if at + 8 <= end && @and(@load(at), -9187201950435737472) == 0 {
            at += 8
            count += 8
        } else {
            at += @char_size(at, end)
            count += 1
        }
    }
    count
}

fn @chars(text: int): int {
    let count = @char_count(text)
    let end = text + 16 + @load(text + 8)
    let list = @scratch(16 + count * 8)
    @store(list, 0)
    @store(list + 8, count)
    let mut at = text + 16
    for i in 0..count {
        let size = @char_size(at, end)
        @set_item(list, i, @copied_text(at, size))
        at += size
    }
    list
}

fn @reversed_text(text: int): int {
    let length = @load(text + 8)
    let end = text + 16 + length
    let new = @new_text(length)
    let mut at = text + 16
    let mut to = new + 16 + length
    while at < end {
        let size = @char_size(at, end)
        to -= size
        for i in 0..size { @store_byte(to + i, @load_byte(at + i)) }
        at += size
    }
    new
}

fn @new_text(length: int): int {
    let text = @scratch(16 + length)
    @store(text, 0)
    @store(text + 8, length)
    text
}

// The message for a place in a string or a list that is not there. For `list[i]` it is machine code, in Routines.php.
fn @no_place(at: int, length: int, of: string): int {
    let text = @join(@join(@word("There is no place "), @int_text(at)), @join(@word(" in this "), @word(of)))
    @join(text, @join(@word(", whose `len` is "), @join(@int_text(length), @word("."))))
}

// `where` is the line that asked, for a mistake in it.
fn @byte_at(text: int, at: int, where: int): int {
    if at < 0 || at >= @load(text + 8) { @stop(where, @no_place(at, @load(text + 8), "string")) }
    @load_byte(text + 16 + at)
}

// The number in so many bytes from here on, the highest first, as the protocols of the internet have them.
fn @big_endian_at(text: int, at: int, width: int, where: int): int {
    @check_width(width, where)
    let length = @load(text + 8)
    if at < 0 || at > length - width { @stop(where, @join(@join(@word("There is no number of "), @join(@int_text(width), if width == 1 { @word(" byte at place ") } else { @word(" bytes at place ") })), @join(@int_text(at), @join(@word(" in this string, whose `len` is "), @join(@int_text(length), @word(".")))))) }
    let mut number = 0
    for i in 0..width { number = @or(@double(number, 8), @load_byte(text + 16 + at + i)) }
    number
}

// With 8 bytes every int fits, as its bits. With fewer only what is not below 0.
fn @big_endian(number: int, width: int, where: int): int {
    @check_width(width, where)
    if width < 8 && (number < 0 || number >= @double(1, width * 8)) { @stop(where, @join(@join(@int_text(number), @word(" does not fit into ")), @join(@int_text(width), if width == 1 { @word(" byte.") } else { @word(" bytes.") }))) }
    let new = @new_text(width)
    for i in 0..width { @store_byte(new + 16 + i, @and(@shift_right(number, (width - 1 - i) * 8), 255)) }
    new
}

fn @check_width(width: int, where: int) {
    if width < 1 || width > 8 { @stop(where, @join(@word("A number can have 1 to 8 bytes, and not "), @join(@int_text(width), @word(".")))) }
}

fn @xor_texts(a: int, b: int, where: int): int {
    let length = @load(a + 8)
    if @load(b + 8) != length { @stop(where, @join(@join(@word("`xor` needs two strings of the same length, and these have "), @int_text(length)), @join(@word(" and "), @join(@int_text(@load(b + 8)), @word(" bytes."))))) }
    let new = @new_text(length)
    let mut i = 0
    while i + 8 <= length {
        @store(new + 16 + i, @xor(@load(a + 16 + i), @load(b + 16 + i)))
        i += 8
    }
    while i < length {
        @store_byte(new + 16 + i, @xor(@load_byte(a + 16 + i), @load_byte(b + 16 + i)))
        i += 1
    }
    new
}

fn @bytes(text: int): int {
    let length = @load(text + 8)
    let list = @scratch(16 + length * 8)
    @store(list, 0)
    @store(list + 8, length)
    for i in 0..length { @set_item(list, i, @load_byte(text + 16 + i)) }
    list
}

fn @from_bytes(list: int, where: int): int {
    let length = @load(list + 8)
    let new = @new_text(length)
    for i in 0..length {
        let byte = @item(list, i)
        if byte < 0 || byte > 255 { @stop(where, @join(@int_text(byte), @word(" is not a byte. Those go from 0 to 255."))) }
        @store_byte(new + 16 + i, byte)
    }
    new
}

fn @repeat(text: int, count: int, where: int): int {
    if count < 0 { @stop(where, @join(@word("A string cannot be repeated "), @join(@int_text(count), @word(" times.")))) }
    let length = @load(text + 8)
    if length != 0 && count > ARENA_SIZE / length { @no_memory() }
    let size = length * count
    let new = @new_text(size)
    // The first one, and then all there is so far, again and again.
    let mut done = if size == 0 { 0 } else { length }
    @copy(new + 16, text + 16, done)
    while done < size {
        let more = if done < size - done { done } else { size - done }
        @copy(new + 16 + done, new + 16, more)
        done += more
    }
    new
}

// At least as many characters as `width`, with others before or after them.
fn @padded(text: int, width: int, with: int, isLeft: int, where: int): int {
    let size = @char_count(with)
    if size == 0 { @stop(where, @word("There has to be something to fill up with, such as \" \".")) }
    let count = @char_count(text)
    if width <= count { return @part(text, 0, @load(text + 8)) }
    let whole = @repeat(with, (width - count) / size, where)
    let mut end = with + 16
    for i in 0..(width - count) % size { end += @char_size(end, with + 16 + @load(with + 8)) }
    let fill = @join(whole, @part(with, 0, end - with - 16))
    if isLeft == 1 { @join(fill, text) } else { @join(text, fill) }
}

fn @trim_left(text: int): int {
    let length = @load(text + 8)
    let mut from = 0
    while from < length && @is_blank(@load_byte(text + 16 + from)) { from += 1 }
    @part(text, from, length)
}

fn @trim_right(text: int): int {
    let mut to = @load(text + 8)
    while to > 0 && @is_blank(@load_byte(text + 15 + to)) { to -= 1 }
    @part(text, 0, to)
}

// Each ends with \n or \r\n, which the last one may leave out.
fn @lines(text: int): int {
    let from = text + 16
    let length = @load(text + 8)
    let mut count = 0
    let mut at = 0
    while at < length {
        at += @find_byte(from + at, 10, length - at) + 1
        count += 1
    }
    let list = @scratch(16 + count * 8)
    @store(list, 0)
    @store(list + 8, count)
    at = 0
    for i in 0..count {
        let end = at + @find_byte(from + at, 10, length - at)
        let isBoth = end < length && end > at && @load_byte(from + end - 1) == 13
        @set_item(list, i, @part(text, at, if isBoth { end - 1 } else { end }))
        at = end + 1
    }
    list
}

// Bytes as text, for the web

fn @hex_text(from: int, count: int): int {
    let text = @new_text(count * 2)
    @write_hex(text + 16, from, count)
    text
}

fn @write_hex(to: int, from: int, count: int): int {
    let digits = @word("0123456789abcdef") + 16
    for i in 0..count {
        @store_byte(to + i * 2, @load_byte(digits + @load_byte(from + i) / 16))
        @store_byte(to + 1 + i * 2, @load_byte(digits + @load_byte(from + i) % 16))
    }
    to + count * 2
}

fn @hex(text: int): int { @hex_text(text + 16, @load(text + 8)) }

// 0 to 15, or -1.
fn @hex_digit(byte: int): int {
    if byte >= 48 && byte <= 57 { byte - 48 } else if byte >= 65 && byte <= 70 { byte - 55 } else if byte >= 97 && byte <= 102 { byte - 87 } else { -1 }
}

// The byte that two digits at this place are, or -1.
fn @hex_byte(at: int): int {
    let high = @hex_digit(@load_byte(at))
    if high < 0 { return -1 }
    let low = @hex_digit(@load_byte(at + 1))
    if low < 0 { -1 } else { high * 16 + low }
}

fn @from_hex(text: int): int {
    let length = @load(text + 8)
    if length % 2 != 0 { return 0 }
    let new = @new_text(length / 2)
    for i in 0..length / 2 {
        let byte = @hex_byte(text + 16 + i * 2)
        if byte < 0 { return 0 }
        @store_byte(new + 16 + i, byte)
    }
    new
}

// Six bits in each letter, from the front. The end is filled up with `=` to four letters, or left as it is.
fn @base64_letters(from: int, count: int, letters: int, isFilled: int): int {
    let whole = count / 3
    let left = count % 3
    let text = @new_text(if isFilled == 1 { (count + 2) / 3 * 4 } else { (count * 8 + 5) / 6 })
    let mut to = text + 16
    let mut at = from
    for i in 0..whole {
        let bits = @load_byte(at) * 65536 + @load_byte(at + 1) * 256 + @load_byte(at + 2)
        @store_byte(to, @load_byte(letters + 16 + bits / 262144))
        @store_byte(to + 1, @load_byte(letters + 16 + bits / 4096 % 64))
        @store_byte(to + 2, @load_byte(letters + 16 + bits / 64 % 64))
        @store_byte(to + 3, @load_byte(letters + 16 + bits % 64))
        at += 3
        to += 4
    }
    if left == 0 { return text }
    let bits = @load_byte(at) * 65536 + if left == 2 { @load_byte(at + 1) * 256 } else { 0 }
    @store_byte(to, @load_byte(letters + 16 + bits / 262144))
    @store_byte(to + 1, @load_byte(letters + 16 + bits / 4096 % 64))
    if left == 2 { @store_byte(to + 2, @load_byte(letters + 16 + bits / 64 % 64)) }
    if isFilled == 1 {
        @store_byte(to + 3, 61)
        if left == 1 { @store_byte(to + 2, 61) }
    }
    text
}

fn @base64(text: int): int { @base64_letters(text + 16, @load(text + 8), @word("ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/"), 1) }

// 0 to 63, or -1.
fn @base64_value(byte: int): int {
    if byte >= 97 && byte <= 122 { byte - 71 } else if byte >= 65 && byte <= 90 { byte - 65 } else if byte >= 48 && byte <= 57 { byte + 4 } else if byte == 43 { 62 } else if byte == 47 { 63 } else { -1 }
}

// The same rules as base64_decode of PHP when it is strict: new lines and spaces may be in between, and the `=` may be missing.
fn @from_base64(text: int): int {
    let length = @load(text + 8)
    let new = @scratch(16 + length)
    let mut to = new + 16
    let mut bits = 0
    let mut count = 0
    let mut filled = 0
    for i in 0..length {
        let byte = @load_byte(text + 16 + i)
        if byte == 61 {
            filled += 1
            continue
        }
        if byte == 32 || byte == 10 || byte == 13 || byte == 9 { continue }
        let value = @base64_value(byte)
        if value < 0 || filled > 0 { return 0 }
        bits = bits * 64 + value
        count += 1
        if count % 4 == 0 {
            @store_byte(to, bits / 65536)
            @store_byte(to + 1, bits / 256)
            @store_byte(to + 2, bits)
            to += 3
            bits = 0
        }
    }
    let left = count % 4
    if left == 1 || (filled > 0 && (filled > 2 || (left + filled) % 4 != 0)) { return 0 }
    if left > 1 {
        bits *= if left == 2 { 4096 } else { 64 }
        @store_byte(to, bits / 65536)
        @store_byte(to + 1, bits / 256)
        to += left - 1
    }
    // What it did not need goes back.
    @set(0, new)
    @new_text(to - new - 16)
}

fn @is_url_safe(byte: int): bool {
    (byte >= 97 && byte <= 122) || (byte >= 65 && byte <= 90) || (byte >= 48 && byte <= 57) || byte == 45 || byte == 46 || byte == 95 || byte == 126
}

fn @url_encode(text: int): int {
    let length = @load(text + 8)
    let mut size = length
    for i in 0..length { if !@is_url_safe(@load_byte(text + 16 + i)) { size += 2 } }
    let new = @new_text(size)
    let digits = @word("0123456789ABCDEF") + 16
    let mut to = new + 16
    for i in 0..length {
        let byte = @load_byte(text + 16 + i)
        if @is_url_safe(byte) {
            @store_byte(to, byte)
            to += 1
        } else {
            @store_byte(to, 37)
            @store_byte(to + 1, @load_byte(digits + byte / 16))
            @store_byte(to + 2, @load_byte(digits + byte % 16))
            to += 3
        }
    }
    new
}

fn @url_decode(text: int): int { @url_decoded(text + 16, @load(text + 8), 0) }

// `%C3%A9` is two bytes. In a form a `+` is a space, and a `%` without two digits stays; anywhere else that gives 0.
fn @url_decoded(from: int, length: int, isForm: int): int {
    let text = @scratch(16 + length)
    let end = from + length
    let mut to = text + 16
    let mut at = from
    while at < end {
        let byte = @load_byte(at)
        let code = if byte == 37 && at + 2 < end { @hex_byte(at + 1) } else { -1 }
        if code < 0 && byte == 37 && isForm == 0 { return 0 }
        @store_byte(to, if code >= 0 { code } else if byte == 43 && isForm == 1 { 32 } else { byte })
        at += if code >= 0 { 3 } else { 1 }
        to += 1
    }
    @set(0, text)
    @new_text(to - text - 16)
}

// What stands in HTML for a character that means something there, or 0.
fn @html_name(byte: int): int {
    if byte == 60 { @word("&lt;") } else if byte == 62 { @word("&gt;") } else if byte == 38 { @word("&amp;") } else if byte == 34 { @word("&quot;") } else if byte == 39 { @word("&#039;") } else { 0 }
}

fn @escape_html(text: int): int {
    let length = @load(text + 8)
    let mut size = length
    for i in 0..length {
        let byte = @load_byte(text + 16 + i)
        if byte <= 62 {
            let name = @html_name(byte)
            if name != 0 { size += @load(name + 8) - 1 }
        }
    }
    let new = @new_text(size)
    let mut to = new + 16
    for i in 0..length {
        let byte = @load_byte(text + 16 + i)
        let name = if byte <= 62 { @html_name(byte) } else { 0 }
        if name == 0 {
            @store_byte(to, byte)
            to += 1
        } else {
            to = @write_bytes(to, name)
        }
    }
    new
}

// Lists

// An item that may not be there. A number is where it is in the list, as 0 means that there is none.
fn @get_item(list: int, index: int): int { if index < 0 || index >= @load(list + 8) { 0 } else { @item(list, index) } }

fn @get_place(list: int, index: int): int { if index < 0 || index >= @load(list + 8) { 0 } else { list + 16 + index * 8 } }

// The same items in order, in a new list: by merging runs of 1, 2, 4 and so on. `kind` is 1 for texts and 2 for floats.
fn @sorted(list: int, kind: int): int {
    let length = @load(list + 8)
    let size = 16 + length * 8
    let mut from = @scratch(size)
    let mut to = @scratch(size)
    @copy_bytes(from + 16, list + 16, length * 8)
    let mut run = 1
    while run < length {
        let mut start = 0
        while start < length {
            let middle = if start + run < length { start + run } else { length }
            let end = if middle + run < length { middle + run } else { length }
            let mut left = start
            let mut right = middle
            for i in start..end {
                // From the left when they are the same, so that those keep their order.
                let isLeft = left < middle && (right == end || !@comes_first(@item(from, right), @item(from, left), kind))
                @set_item(to, i, @item(from, if isLeft { left } else { right }))
                if isLeft { left += 1 } else { right += 1 }
            }
            start = end
        }
        let other = from
        from = to
        to = other
        run *= 2
    }
    @store(from, 0)
    @store(from + 8, length)
    from
}

fn @comes_first(a: int, b: int, kind: int): bool { if kind == 0 { a < b } else if kind == 1 { @text_order(a, b) < 0 } else { @float_order(a) < @float_order(b) } }

// The functions of the program that these call get and give one word for each value, whatever its type.
// What such a function gives back stays in scratch memory, behind the new list.
fn @mapped(list: int, function: int): int {
    let length = @load(list + 8)
    let new = @scratch(16 + length * 8)
    @store(new, 0)
    @store(new + 8, length)
    for i in 0..length { @set_item(new, i, @invoke(function, @item(list, i))) }
    new
}

fn @filtered(list: int, function: int): int {
    let length = @load(list + 8)
    let new = @scratch(16 + length * 8)
    let mut count = 0
    for i in 0..length {
        let item = @item(list, i)
        if @invoke(function, item) != 0 {
            @set_item(new, count, item)
            count += 1
        }
    }
    @store(new, 0)
    @store(new + 8, count)
    new
}

// The place of the first item for which the function gives this, or -1.
fn @first_that(list: int, function: int, wanted: int): int {
    for i in 0..@load(list + 8) { if @invoke(function, @item(list, i)) == wanted { return i } }
    -1
}

// As @sorted, where the function says whether its first value comes before the second. Whatever it says,
// every item is in the result once. Short runs are sorted by moving each item to its place.
fn @sorted_by(list: int, less: int): int {
    let length = @load(list + 8)
    let size = 16 + length * 8
    let mut from = @scratch(size)
    let mut to = @scratch(size)
    @copy_bytes(from + 16, list + 16, length * 8)
    for i in 1..length {
        if i % 8 != 0 {
            let item = @item(from, i)
            let first = i - i % 8
            let mut at = i
            while at > first && @invoke_both(less, item, @item(from, at - 1)) != 0 {
                @set_item(from, at, @item(from, at - 1))
                at -= 1
            }
            @set_item(from, at, item)
        }
    }
    let mut run = 8
    while run < length {
        let mut start = 0
        while start < length {
            let middle = if start + run < length { start + run } else { length }
            let end = if middle + run < length { middle + run } else { length }
            let mut left = start
            let mut right = middle
            for i in start..end {
                let isLeft = left < middle && (right == end || @invoke_both(less, @item(from, right), @item(from, left)) == 0)
                @set_item(to, i, @item(from, if isLeft { left } else { right }))
                if isLeft { left += 1 } else { right += 1 }
            }
            start = end
        }
        let other = from
        from = to
        to = other
        run *= 2
    }
    @store(from, 0)
    @store(from + 8, length)
    from
}

fn @slice_list(list: int, from: int, to: int): int {
    let start = @place_in(from, @load(list + 8))
    let end = @place_in(to, @load(list + 8))
    @some_items(list, start, if end < start { start } else { end })
}

fn @some_items(list: int, from: int, to: int): int {
    let new = @scratch(16 + (to - from) * 8)
    @store(new, 0)
    @store(new + 8, to - from)
    @copy_bytes(new + 16, list + 16 + from * 8, (to - from) * 8)
    new
}

// `from..to` as a value.
fn @range(from: int, to: int): int {
    // Halves, as the difference may be too large a number.
    if to / 2 - from / 2 > 4294967296 { @no_memory() }
    let length = if to > from { to - from } else { 0 }
    let list = @scratch(16 + length * 8)
    @store(list, 0)
    @store(list + 8, length)
    for i in 0..length { @set_item(list, i, from + i) }
    list
}

fn @reversed_list(list: int): int {
    let length = @load(list + 8)
    let new = @some_items(list, 0, length)
    for i in 0..length { @set_item(new, length - 1 - i, @item(list, i)) }
    new
}

fn @join_lists(a: int, b: int): int {
    let first = @load(a + 8)
    let second = @load(b + 8)
    let new = @scratch(16 + (first + second) * 8)
    @store(new, 0)
    @store(new + 8, first + second)
    @copy_bytes(new + 16, a + 16, first * 8)
    @copy_bytes(new + 16 + first * 8, b + 16, second * 8)
    new
}

// Which item comes first or last, as `sorted` has it, or -1 without any. The first of those that are the same.
fn @first_in_order(list: int, kind: int, isLast: int): int {
    let mut best = if @load(list + 8) == 0 { -1 } else { 0 }
    for i in 1..@load(list + 8) {
        let isBetter = if isLast == 1 { @comes_first(@item(list, best), @item(list, i), kind) } else { @comes_first(@item(list, i), @item(list, best), kind) }
        if isBetter { best = i }
    }
    best
}

// Without those that came before. The keys of a map say which did.
fn @unique(list: int, kind: int): int {
    let length = @load(list + 8)
    let new = @scratch(16 + length * 8)
    let seen = @map_new(@map_room(length))
    let isText = if kind == 1 { 1 } else { 0 }
    let mut count = 0
    for i in 0..length {
        let item = @item(list, i)
        // As with `==`, both zeros are the same float, and nan is not even the same as itself.
        let key = if kind == 2 && item == -9223372036854775808 { 0 } else { item }
        let isNan = kind == 2 && @and(item, 9223372036854775807) > 9218868437227405312
        let hash = if isNan { 0 } else { @map_hash(key, isText) }
        if isNan || @map_entry(seen, hash, key, isText) == 0 {
            if !isNan { @map_add(seen, hash, key, 0) }
            @set_item(new, count, item)
            count += 1
        }
    }
    @set(0, new)
    @scratch(16 + count * 8)
    @store(new, 0)
    @store(new + 8, count)
    new
}

// Adds what is in another list as it is. That may be the list itself.
fn @add_items(place: int, more: int) {
    let list = @load(place)
    let length = @load(list + 8)
    let added = @load(more + 8)
    let size = 16 + (length + added) * 8
    let mut target = list
    if size > @load(list) {
        target = @own_growing(size)
        @copy_bytes(target + 16, list + 16, length * 8)
        @store(place, target)
    }
    @copy_bytes(target + 16 + length * 8, more + 16, added * 8)
    @store(target + 8, length + added)
    if target != list { @disown(list, @load(list)) }
}

// The same with owned items out of an owned list, which is gone then.
fn @take_items(place: int, more: int) {
    @add_items(place, more)
    @disown(more, @load(more))
}

fn @insert(place: int, at: int, value: int, where: int) {
    let length = @load(@load(place) + 8)
    if at < 0 || at > length { @stop(where, @no_place(at, length, "list")) }
    @push(place, value)
    let list = @load(place)
    let mut i = length
    while i > at {
        @set_item(list, i, @item(list, i - 1))
        i -= 1
    }
    @set_item(list, at, value)
}

// Takes one item out of its list. Its memory is the caller's.
fn @close_gap(list: int, at: int) {
    let length = @load(list + 8) - 1
    @store(list + 8, length)
    @copy(list + 16 + at * 8, list + 24 + at * 8, (length - at) * 8)
}

fn @push(place: int, value: int) {
    let list = @load(place)
    let length = @load(list + 8)
    let size = 16 + length * 8
    let mut target = list
    if size + 8 > @load(list) {
        target = @own_growing(size + 8)
        @copy_bytes(target + 8, list + 8, size - 8)
        @store(place, target)
        @disown(list, @load(list))
    }
    @store(target + size, value)
    @store(target + 8, length + 1)
}

// Maps
//
// [size of its block][length][places used][room], then a place of four words
// for each entry: [hash][key][value][the next place of its chain], and then the
// first place of each chain (room * 2 chains, trading 8 * room extra bytes in
// the bucket table for half the average chain length). Places are counted from 1
// on, so that 0 is none, and place n is at map + n * 32. The room is 0 or a
// power of two. What is removed has the hash -1 and stays until the map grows.
//
// `kind` is 1 when the keys are texts, and 0 when they are numbers.

fn @map_size(room: int): int { 32 + room * 48 }

// The smallest room for this many.
fn @map_room(count: int): int { if count == 0 { 0 } else if count <= 4 { 4 } else { @double(2, @log2(count - 1)) } }

fn @map_clear(map: int, room: int) {
    if @get(7) == 0 { @map_secrets() }
    @store(map + 8, 0)
    @store(map + 16, 0)
    @store(map + 24, room)
    if room != 0 { @fill(map + 32 + room * 32, 0, room * 16) }
}

fn @map_new(room: int): int {
    let map = @scratch(@map_size(room))
    @store(map, 0)
    @map_clear(map, room)
    map
}

// Strangers choose the keys, so nobody may know which ones end up in one chain:
// every process mixes them with two numbers of its own.
fn @map_hash_text(key: int): int {
    let first = @get(7)
    let second = @get(8)
    let length = @load(key + 8)
    let end = key + 16 + length
    let mut hash = @xor(second, length)
    if length >= 8 {
        let mut at = key + 16
        while at + 8 < end {
            hash = @fold(@xor(@load(at), first), @xor(hash, second))
            at += 8
        }
        hash = @fold(@xor(@load(end - 8), first), @xor(hash, second))
    } else {
        // There are 16 bytes before every text, and those are shifted out.
        hash = @fold(@xor(if length == 0 { 0 } else { @shift_right(@load(end - 8), 64 - length * 8) }, first), @xor(hash, second))
    }
    @shift_right(@fold(@xor(hash, first), second), 2)
}

fn @map_hash(key: int, kind: int): int {
    if @get(7) == 0 { @map_secrets() }
    if kind == 0 { return @shift_right(@fold(@xor(key, @get(7)), @get(8)), 2) }
    @map_hash_text(key)
}

fn @map_secrets() {
    let place = @scratch(16)
    // getrandom, which cannot fail for so little.
    @syscall(318, place, 16, 0, 0, 0, 0)
    @set(7, @or(@load(place), 1))
    @set(8, @or(@load(place + 8), 1))
}

fn @map_chain(map: int, room: int, hash: int): int { map + 32 + room * 32 + @and(hash, room * 2 - 1) * 8 }

// The place that has this key, or 0.
fn @map_entry(map: int, hash: int, key: int, kind: int): int {
    let room = @load(map + 24)
    if room == 0 { return 0 }
    let mut at = @load(@map_chain(map, room, hash))
    while at != 0 {
        let entry = map + at * 32
        if @load(entry) == hash {
            let other = @load(entry + 8)
            if other == key { return entry }
            if kind == 1 && @same_text(other, key) == 1 { return entry }
        }
        at = @load(entry + 24)
    }
    0
}

// A new key, for which there is room.
fn @map_add(map: int, hash: int, key: int, value: int) {
    let at = @load(map + 16) + 1
    @store(map + 16, at)
    @store(map + 8, @load(map + 8) + 1)
    let entry = map + at * 32
    let chain = @map_chain(map, @load(map + 24), hash)
    @store(entry, hash)
    @store(entry + 8, key)
    @store(entry + 16, value)
    @store(entry + 24, @load(chain))
    @store(chain, at)
}

fn @map_move(from: int, to: int) {
    let room = @load(to + 24)
    let mask = room * 2 - 1
    let chains = to + 32 + room * 32
    let mut at = 0
    for i in 0..@load(from + 16) {
        let entry = from + 32 + i * 32
        let hash = @load(entry)
        if hash >= 0 {
            at += 1
            let dst = to + at * 32
            let chain = chains + @and(hash, mask) * 8
            @store(dst, hash)
            @store(dst + 8, @load(entry + 8))
            @store(dst + 16, @load(entry + 16))
            @store(dst + 24, @load(chain))
            @store(chain, at)
        }
    }
    @store(to + 8, at)
    @store(to + 16, at)
}

// The same room again when half of it was only left by what is gone.
fn @map_next_room(map: int): int {
    let room = @load(map + 24)
    if room == 0 { 4 } else if @load(map + 8) * 2 <= room { room } else { room * 2 }
}

// Specialized fast paths for int and string keys.
fn @map_find_int(map: int, key: int): int {
    let room = @load(map + 24)
    if room == 0 { return 0 }
    let hash = @shift_right(@fold(@xor(key, @get(7)), @get(8)), 2)
    let mut at = @load(map + 32 + room * 32 + @and(hash, room * 2 - 1) * 8)
    while at != 0 {
        let entry = map + at * 32
        if @load(entry + 8) == key { return entry + 16 }
        at = @load(entry + 24)
    }
    0
}

fn @map_get_int(map: int, key: int): int {
    let room = @load(map + 24)
    if room == 0 { return 0 }
    let hash = @shift_right(@fold(@xor(key, @get(7)), @get(8)), 2)
    let mut at = @load(map + 32 + room * 32 + @and(hash, room * 2 - 1) * 8)
    while at != 0 {
        let entry = map + at * 32
        if @load(entry + 8) == key { return @load(entry + 16) }
        at = @load(entry + 24)
    }
    0
}

fn @map_set_int(place: int, key: int, value: int): int {
    let mut map = @load(place)
    let room = @load(map + 24)
    if room == 0 {
        let larger = @own_growing(@map_size(4))
        @map_clear(larger, 4)
        @disown(map, @load(map))
        @store(place, larger)
        let hash = @shift_right(@fold(@xor(key, @get(7)), @get(8)), 2)
        @map_add(larger, hash, key, value)
        return 0
    }
    let hash = @shift_right(@fold(@xor(key, @get(7)), @get(8)), 2)
    let chain = map + 32 + room * 32 + @and(hash, room * 2 - 1) * 8
    let head = @load(chain)
    let mut at = head
    while at != 0 {
        let entry = map + at * 32
        if @load(entry + 8) == key {
            let old = @load(entry + 16)
            @store(entry + 16, value)
            return old
        }
        at = @load(entry + 24)
    }
    let used = @load(map + 16)
    if used < room {
        let nextAt = used + 1
        @store(map + 16, nextAt)
        @store(map + 8, @load(map + 8) + 1)
        let entry = map + nextAt * 32
        @store(entry, hash)
        @store(entry + 8, key)
        @store(entry + 16, value)
        @store(entry + 24, head)
        @store(chain, nextAt)
        return 0
    }
    let next = @map_next_room(map)
    let larger = @own_growing(@map_size(next))
    @map_clear(larger, next)
    @map_move(map, larger)
    @disown(map, @load(map))
    @store(place, larger)
    @map_add(larger, hash, key, value)
    0
}

fn @map_find_text(map: int, key: int): int {
    let room = @load(map + 24)
    if room == 0 { return 0 }
    let hash = @map_hash_text(key)
    let mut at = @load(map + 32 + room * 32 + @and(hash, room * 2 - 1) * 8)
    while at != 0 {
        let entry = map + at * 32
        if @load(entry) == hash {
            let other = @load(entry + 8)
            if other == key || @same_text(other, key) == 1 { return entry + 16 }
        }
        at = @load(entry + 24)
    }
    0
}

fn @map_get_text(map: int, key: int): int {
    let room = @load(map + 24)
    if room == 0 { return 0 }
    let hash = @map_hash_text(key)
    let mut at = @load(map + 32 + room * 32 + @and(hash, room * 2 - 1) * 8)
    while at != 0 {
        let entry = map + at * 32
        if @load(entry) == hash {
            let other = @load(entry + 8)
            if other == key || @same_text(other, key) == 1 { return @load(entry + 16) }
        }
        at = @load(entry + 24)
    }
    0
}

fn @map_set_text(place: int, key: int, value: int): int {
    let mut map = @load(place)
    let room = @load(map + 24)
    if room == 0 {
        let larger = @own_growing(@map_size(4))
        @map_clear(larger, 4)
        @disown(map, @load(map))
        @store(place, larger)
        @map_add(larger, @map_hash_text(key), @keep_text(key), value)
        return 0
    }
    let hash = @map_hash_text(key)
    let chain = map + 32 + room * 32 + @and(hash, room * 2 - 1) * 8
    let head = @load(chain)
    let mut at = head
    while at != 0 {
        let entry = map + at * 32
        if @load(entry) == hash {
            let other = @load(entry + 8)
            if other == key || @same_text(other, key) == 1 {
                let old = @load(entry + 16)
                @store(entry + 16, value)
                return old
            }
        }
        at = @load(entry + 24)
    }
    let own = @keep_text(key)
    let used = @load(map + 16)
    if used < room {
        let nextAt = used + 1
        @store(map + 16, nextAt)
        @store(map + 8, @load(map + 8) + 1)
        let entry = map + nextAt * 32
        @store(entry, hash)
        @store(entry + 8, own)
        @store(entry + 16, value)
        @store(entry + 24, head)
        @store(chain, nextAt)
        return 0
    }
    let next = @map_next_room(map)
    let larger = @own_growing(@map_size(next))
    @map_clear(larger, next)
    @map_move(map, larger)
    @disown(map, @load(map))
    @store(place, larger)
    @map_add(larger, hash, own, value)
    0
}

// Finds and unlinks an entry in one pass, returning its address (with key/value still readable) or 0.
fn @map_take_int(map: int, key: int): int {
    let room = @load(map + 24)
    if room == 0 { return 0 }
    let hash = @shift_right(@fold(@xor(key, @get(7)), @get(8)), 2)
    let mut link = map + 32 + room * 32 + @and(hash, room * 2 - 1) * 8
    let mut at = @load(link)
    while at != 0 {
        let entry = map + at * 32
        if @load(entry + 8) == key {
            @store(link, @load(entry + 24))
            @store(entry, -1)
            let left = @load(map + 8) - 1
            @store(map + 8, left)
            if left == 0 { @store(map + 16, 0) }
            return entry
        }
        link = entry + 24
        at = @load(link)
    }
    0
}

fn @map_take_text(map: int, key: int): int {
    let room = @load(map + 24)
    if room == 0 { return 0 }
    let hash = @map_hash_text(key)
    let mut link = map + 32 + room * 32 + @and(hash, room * 2 - 1) * 8
    let mut at = @load(link)
    while at != 0 {
        let entry = map + at * 32
        if @load(entry) == hash {
            let other = @load(entry + 8)
            if other == key || @same_text(other, key) == 1 {
                @store(link, @load(entry + 24))
                @store(entry, -1)
                let left = @load(map + 8) - 1
                @store(map + 8, left)
                if left == 0 { @store(map + 16, 0) }
                return entry
            }
        }
        link = entry + 24
        at = @load(link)
    }
    0
}

// Puts an owned value in an owned map, and gives what was there before, or 0.
fn @map_set(place: int, key: int, kind: int, value: int): int {
    if kind == 0 { @map_set_int(place, key, value) } else { @map_set_text(place, key, value) }
}

// The same in scratch memory, where a map that grows gets another address.
fn @map_with(map: int, key: int, kind: int, value: int): int {
    let hash = @map_hash(key, kind)
    let entry = @map_entry(map, hash, key, kind)
    if entry != 0 {
        @store(entry + 16, value)
        return map
    }
    let mut target = map
    if @load(map + 16) == @load(map + 24) {
        target = @map_new(@map_next_room(map))
        @map_move(map, target)
    }
    @map_add(target, hash, key, value)
    target
}

// `["a": 1, "b": 2]`, from its keys and values one after the other.
fn @map_of(entries: int, count: int, kind: int): int {
    let mut map = @map_new(@map_room(count))
    for i in 0..count { map = @map_with(map, @load(entries + i * 16), kind, @load(entries + i * 16 + 8)) }
    map
}

// Where the value for this key is, or 0.
fn @map_find(map: int, key: int, kind: int): int {
    if kind == 0 { @map_find_int(map, key) } else { @map_find_text(map, key) }
}

fn @map_get(map: int, key: int, kind: int): int {
    if kind == 0 { @map_get_int(map, key) } else { @map_get_text(map, key) }
}

fn @map_has(map: int, key: int, kind: int): int { if @map_find(map, key, kind) == 0 { 0 } else { 1 } }

fn @map_drop(map: int, entry: int) {
    let number = (entry - map) / 32
    let mut link = @map_chain(map, @load(map + 24), @load(entry))
    while @load(link) != number { link = map + @load(link) * 32 + 24 }
    @store(link, @load(entry + 24))
    @store(entry, -1)
    @store(map + 8, @load(map + 8) - 1)
    // One that is empty again starts again.
    if @load(map + 8) == 0 { @store(map + 16, 0) }
}

// All keys, or all values: which word of each entry.
fn @map_list(map: int, word: int): int {
    let list = @scratch(16 + @load(map + 8) * 8)
    @store(list, 0)
    @store(list + 8, @load(map + 8))
    let mut count = 0
    for i in 0..@load(map + 16) {
        let entry = map + 32 + i * 32
        if @load(entry) >= 0 {
            @set_item(list, count, @load(entry + word))
            count += 1
        }
    }
    list
}

// All that is in the first, and then all that is in the second, whose values count.
fn @merged(map: int, other: int, kind: int): int {
    let new = @map_new(@map_room(@load(map + 8) + @load(other + 8)))
    @map_move(map, new)
    for i in 0..@load(other + 16) {
        let entry = other + 32 + i * 32
        if @load(entry) < 0 { continue }
        let old = @map_entry(new, @load(entry), @load(entry + 8), kind)
        if old != 0 { @store(old + 16, @load(entry + 16)) } else { @map_add(new, @load(entry), @load(entry + 8), @load(entry + 16)) }
    }
    new
}

// Two values of a program, for `==` in lists and structs. Runtime.php has the rest.

fn @same_float(a: int, b: int): int {
    if a == b { return if @and(a, 9223372036854775807) > 9218868437227405312 { 0 } else { 1 } }
    // Both zeros.
    if @and(@or(a, b), 9223372036854775807) == 0 { 1 } else { 0 }
}

// A value as it could stand in a program, for messages. It is written like JSON.

fn @show_int(at: int, number: int): int { @write_json_int(at, number) }

fn @show_bool(at: int, value: int): int { @write_json_bool(at, value) }

fn @show_function(at: int, value: int): int { @write_bytes(at, @word("a function")) }

fn @show_float(at: int, bits: int): int { @write_float(at, bits) }

// Bytes that are no text would only make a mess.
fn @show_text(at: int, text: int): int {
    if @is_text(text) { return @write_json_text(at, text) }
    if at + @load(text + 8) * 2 + 12 > @get(48) { @no_memory() }
    @store_byte(at, 34)
    @write_bytes(@write_hex(at + 1, text + 16, @load(text + 8)), @word("\".fromHex()"))
}

// JSON
//
// It is written straight to the end of scratch memory: @begin_json gives where,
// each @write_json_... gives where the next one goes on, and @end_json makes a
// text of it. In between nothing else may use scratch memory.

fn @begin_json(): int { @get(0) + 16 }

// Whoever opens something of Linux and takes scratch memory before it has given that to its task asks first: a mistake in between would leave it open.
fn @room(bytes: int) { if @get(48) - @get(0) < bytes { @no_memory() } }

// The same place, when it is still before the limit of scratch memory: for who writes numbers there, which do not look.
fn @within(at: int): int {
    if at > @get(48) { @no_memory() }
    at
}

fn @write_str(at: int, text: int): int {
    let length = @load(text + 8)
    if at + length > @get(48) { @no_memory() }
    @copy_bytes(at, text + 16, length)
    at + length
}

fn @end_json(end: int): int {
    let size = end - @get(0)
    let text = @scratch(size)
    @store(text, 0)
    @store(text + 8, size - 16)
    text
}

fn @write_json_int(at: int, number: int): int {
    if number >= 0 && number < 10 {
        @store_byte(at, 48 + number)
        return at + 1
    }
    let pairs = @word("00010203040506070809101112131415161718192021222324252627282930313233343536373839404142434445464748495051525354555657585960616263646566676869707172737475767778798081828384858687888990919293949596979899") + 16
    if number >= 10 && number < 100 {
        @store_byte(at, @load_byte(pairs + number * 2))
        @store_byte(at + 1, @load_byte(pairs + number * 2 + 1))
        return at + 2
    }
    // Counts the digits by comparing, below 0 as the smallest int has no positive counterpart.
    let below = if number < 0 { number } else { -number }
    let mut digits = 1
    let mut limit = -10
    if below <= -100000000 {
        digits = 9
        limit = -1000000000
    } else if below <= -10000 {
        digits = 5
        limit = -100000
    }
    while below <= limit {
        digits += 1
        if digits == 19 { break }
        limit *= 10
    }
    if number < 0 { @store_byte(at, 45) }
    let end = at + digits + if number < 0 { 1 } else { 0 }
    let mut place = end
    let mut rest = below
    while rest <= -100 {
        let next = rest / 100
        let pair = (next * 100 - rest) * 2
        place -= 2
        @store_byte(place, @load_byte(pairs + pair))
        @store_byte(place + 1, @load_byte(pairs + pair + 1))
        rest = next
    }
    if rest <= -10 {
        let pair = -rest * 2
        place -= 2
        @store_byte(place, @load_byte(pairs + pair))
        @store_byte(place + 1, @load_byte(pairs + pair + 1))
    } else {
        @store_byte(place - 1, 48 - rest)
    }
    end
}

fn @write_json_bool(at: int, value: int): int {
    if value != 0 {
        @copy(at, @word("true") + 16, 4)
        return at + 4
    }
    @copy(at, @word("false") + 16, 5)
    at + 5
}

fn @write_json_text(at: int, text: int): int {
    let length = @load(text + 8)
    if text >= PROGRAM {
        // JSON is text, and only what is written in the program always is. Most have no byte above 127, which is
        // quick to see: the last 8 bytes, without those before a short text, and then all others.
        let mut bytes = if length >= 8 { @load(text + 8 + length) } else if length == 0 { 0 } else { @shift_right(@load(text + 8 + length), 64 - length * 8) }
        for i in 0..length / 8 { bytes = @or(bytes, @load(text + 16 + i * 8)) }
        if @and(bytes, -9187201950435737472) != 0 && !@is_text(text) { @stop(@get(60), @word("JSON is UTF-8 text, and this string has other bytes in it. Write it as `.base64()`.")) }
    }
    // At worst every byte becomes six.
    if at + length * 6 > @get(48) { @no_memory() }
    @store_byte(at, 34)
    let mut to = at + 1
    let mut from = text + 16
    let mut left = length
    while true {
        let clean = @find_escape(from, left)
        @copy(to, from, clean)
        to += clean
        if clean == left { break }
        to = @write_escape(to, @load_byte(from + clean))
        from += clean + 1
        left -= clean + 1
    }
    @store_byte(to, 34)
    to + 1
}

fn @write_escape(at: int, byte: int): int {
    @store_byte(at, 92)
    let short = if byte == 34 || byte == 92 { byte } else if byte == 10 { 110 } else if byte == 13 { 114 } else if byte == 9 { 116 } else if byte == 8 { 98 } else if byte == 12 { 102 } else { 0 }
    if short != 0 {
        @store_byte(at + 1, short)
        return at + 2
    }
    @copy(at + 1, @word("u00") + 16, 3)
    @store_byte(at + 4, 48 + byte / 16)
    let low = byte % 16
    @store_byte(at + 5, if low < 10 { 48 + low } else { 87 + low })
    at + 6
}

// Reading. Word 50 is where it is and 51 the end, 52 what is wrong so far or 0, 53 how
// long the names in there are together, 54 how deep it is, 55 where a key is.
//
// What is wrong is a number and, for each up to 100, 24 bytes: 0 its field or 0, 8 what
// it is, and 16 how many lists and objects are around it whose place is not in the
// field yet. Each adds that when it goes on after what was wrong in it, so only the last ones can
// have some left.
//
// A value of another type than its field is written down and passed over. When the text
// is no JSON nobody knows how it goes on: then the end is 0, and everything else stops too.

fn @json_note(field: int, problem: int) {
    let mut all = @get(52)
    if all == 0 {
        all = @scratch(2408)
        @store(all, 0)
        @set(52, all)
    }
    let count = @load(all)
    let note = all + 8 + count * 24
    @store(note, field)
    @store(note + 8, problem)
    @store(note + 16, @get(54))
    @store(all, count + 1)
    if count == 99 { @json_stop() }
}

fn @json_stop() {
    @set(50, 1)
    @set(51, 0)
}

// It is no JSON.
fn @json_fail(problem: int): int {
    if @get(51) != 0 {
        @json_note(0, problem)
        @json_stop()
    }
    0
}

// The value that starts here is JSON, but not what is needed.
fn @json_wrong(problem: int): int {
    if @get(51) != 0 {
        @json_note(0, problem)
        @json_skip()
    }
    0
}

// The next character that is not a space, or -1.
fn @json_next(): int {
    let end = @get(51)
    let mut at = @get(50)
    while at < end {
        let byte = @load_byte(at)
        if byte > 32 || (byte != 32 && byte != 10 && byte != 13 && byte != 9) {
            @set(50, at)
            return byte
        }
        at += 1
    }
    @set(50, at)
    -1
}

fn @json_open(bracket: int, problem: int): int {
    if @json_next() != bracket { return @json_wrong(problem) }
    if @get(54) == 100 { return @json_fail(@word("is nested too deeply")) }
    @set(50, @get(50) + 1)
    @set(54, @get(54) + 1)
    1
}

// Whether there is something before the closing bracket.
fn @json_first(bracket: int): int {
    if @json_next() == bracket { @json_close() } else { 1 }
}

fn @json_close(): int {
    @set(50, @get(50) + 1)
    @set(54, @get(54) - 1)
    0
}

// Whether something comes after a comma.
fn @json_more(bracket: int): int {
    let next = @json_next()
    if next == bracket { return @json_close() }
    if next != 44 {
        @json_fail(@word(if next == -1 { "ends too early" } else { "has something wrong in it, such as a missing comma" }))
        // Out of this one all the same.
        @set(54, @get(54) - 1)
        return 0
    }
    @set(50, @get(50) + 1)
    1
}

// Reads `"name":`, leaves in word 55 where the name is and gives its length.
fn @json_key(): int {
    if @json_next() != 34 { return @json_fail(@word("needs a name in quotes for each field")) }
    let start = @get(50) + 1
    let left = @get(51) - start
    let length = @find_escape(start, left)
    let mut found = length
    if length < left && @load_byte(start + length) == 34 {
        // Also the name of a field that nobody asked for: json.valid and the strict mode say no to it, so this does too.
        if !@is_utf8(start, length) { return @json_fail(@word("is not valid UTF-8")) }
        @set(55, start)
        @set(50, start + length + 1)
    } else {
        let name = @read_json_text()
        if name == 0 { return 0 }
        @set(55, name + 16)
        found = @load(name + 8)
    }
    if @json_next() != 58 { return @json_fail(@word("needs a `:` after the name of a field")) }
    @set(50, @get(50) + 1)
    found
}

// The same for a map, where any name will do and is kept. 0 when there is none.
fn @json_name(): int {
    if @json_next() != 34 { return @json_fail(@word("needs a name in quotes for each field")) }
    let name = @read_json_text()
    if name == 0 { return 0 }
    if @json_next() != 58 { return @json_fail(@word("needs a `:` after the name of a field")) }
    @set(50, @get(50) + 1)
    name
}

// Whether something was wrong in the value that was just read.
fn @json_is_wrong(): bool {
    let all = @get(52)
    all != 0 && @load(all + @load(all) * 24) >= @get(54)
}

// After a field was read: if something was wrong in it, says where.
fn @json_inside(name: int) {
    let all = @get(52)
    if all == 0 { return }
    let depth = @get(54)
    let mut i = @load(all) - 1
    while i >= 0 {
        let note = all + 8 + i * 24
        if @load(note + 16) < depth { return }
        if i > 0 && @get(53) > 1048576 {
            // A stranger chose the names in a map. Many problems below a long one would need much memory, so
            // here the first has to do.
            @store(all, 1)
            @json_stop()
            i = 0
            continue
        }
        let inner = @load(note)
        let mut field = name
        if inner != 0 {
            field = @join(name, @word(if @load_byte(inner + 16) == 91 { "" } else { "." }))
            @extend(field, inner)
            @set(53, @get(53) + @load(field + 8))
        }
        @store(note, field)
        @store(note + 16, depth - 1)
        i -= 1
    }
}

// The same for a key of a map. That can be anything, so one that would not read like a field is a text in brackets.
fn @json_inside_key(key: int) {
    if !@json_is_wrong() { return }
    let length = @load(key + 8)
    let mut isPlain = length > 0
    for i in 0..length {
        let byte = @load_byte(key + 16 + i)
        // A space and what is before it, a `"`, a `.`, a `[` and a `]`.
        if byte < 33 || byte == 34 || byte == 46 || byte == 91 || byte == 93 { isPlain = false }
    }
    if isPlain {
        @json_inside(key)
        return
    }
    let start = @begin_json()
    @store_byte(start, 91)
    let end = @write_json_text(start + 1, key)
    @store_byte(end, 93)
    @json_inside(@end_json(end + 1))
}

fn @json_item(index: int) {
    if !@json_is_wrong() { return }
    let place = @join(@word("["), @int_text(index))
    let whole = @join(place, @word("]"))
    @json_inside(whole)
}

// What is known about it, as the fields of the error `json.Invalid`: the first problem, and a list of all.
fn @json_error(): int {
    let all = @get(52)
    let count = @load(all)
    let list = @scratch(16 + count * 8)
    @store(list, 0)
    @store(list + 8, count)
    for i in 0..count {
        // Its first two words are a `json.Problem`.
        let note = all + 8 + i * 24
        if @load(note) == 0 { @store(note, @word("")) }
        @set_item(list, i, note)
    }
    let error = @scratch(24)
    @store(error, @load(all + 8))
    @store(error + 8, @load(all + 16))
    @store(error + 16, list)
    error
}

// Whether the value that was just read is of another type than is needed, as a whole and not only something in it. That was
// the last thing written down, and has no field yet.
fn @json_is_other(): bool {
    let all = @get(52)
    if all == 0 { return false }
    let note = all + 8 + (@load(all) - 1) * 24
    @load(note) == 0 && @load(note + 16) == @get(54)
}

fn @json_no_items(): int {
    let list = @scratch(16)
    @store(list, 0)
    @store(list + 8, 0)
    list
}

// Reading a query or a form: see form() in Runtime.php. What is wrong is written down as for JSON.
//
// Those that read one value give what the type with a `?` has in memory, and 0 when it does not fit. `index` is the place in
// a list, or -1.

// What comes after the `=`, which may not be there. The name before it is no longer needed.
fn @form_value(mark: int, from: int, part: int, size: int): int {
    @release(mark)
    if part == size { @word("") } else { @url_decoded(from + part + 1, size - part - 1, 1) }
}

// Puts a text into a list, which doubles when it is full, at 8, 16 and so on. 0 is one without any.
fn @form_add(list: int, text: int): int {
    let count = if list == 0 { 0 } else { @load(list + 8) }
    let mut target = list
    if count == 0 || (count >= 8 && @and(count, count - 1) == 0) {
        target = @scratch(16 + (if count == 0 { 8 } else { count * 2 }) * 8)
        @store(target, 0)
        if count != 0 { @copy(target + 16, list + 16, count * 8) }
    }
    @set_item(target, count, text)
    @store(target + 8, count + 1)
    target
}

// After 100 there is no room for more.
fn @form_note(field: int, problem: int) {
    if @get(52) == 0 || @load(@get(52)) < 100 { @json_note(field, problem) }
}

fn @form_wrong(text: int, field: int, index: int, problem: int): int {
    let place = if index < 0 { field } else { @join(@join(@join(field, @word("[")), @int_text(index)), @word("]")) }
    @form_note(place, if @is_utf8(text + 16, @load(text + 8)) { problem } else { @word("is not valid UTF-8") })
    0
}

fn @form_text(text: int, field: int, index: int): int {
    if @is_utf8(text + 16, @load(text + 8)) { text } else { @form_wrong(text, field, index, 0) }
}

fn @form_int(text: int, field: int, index: int): int {
    let place = @to_int(text)
    if place != 0 { return place }
    let length = @load(text + 8)
    let mut from = if @load_byte(text + 16) == 45 { 1 } else { 0 }
    let first = from
    while from < length && @load_byte(text + 16 + from) >= 48 && @load_byte(text + 16 + from) <= 57 { from += 1 }
    @form_wrong(text, field, index, @word(if from == length && from > first { "is too large a number" } else { "needs a whole number" }))
}

fn @form_float(text: int, field: int, index: int): int {
    let place = @to_float(text)
    if place != 0 { return place }
    @form_wrong(text, field, index, @word(if @is_float(text + 16, text + 16 + @load(text + 8)) { "is too large a number" } else { "needs a number" }))
}

// A checkbox of a form sends `on`.
fn @form_bool(text: int, field: int, index: int): int {
    let isTrue = @same_text(text, @word("true")) == 1 || @same_text(text, @word("on")) == 1 || @same_text(text, @word("1")) == 1
    if isTrue || @same_text(text, @word("false")) == 1 || @same_text(text, @word("off")) == 1 || @same_text(text, @word("0")) == 1 { return @maybe_number(if isTrue { 1 } else { 0 }) }
    @form_wrong(text, field, index, @word("needs true or false"))
}

// A value in a row that is not what its field can be. Ends the request, with the place of the statement.
fn @column_stop(name: int, problem: int) {
    let place = @load(@get(46) + 192)
    let column = if @load(name + 8) == 0 { @word("The column") } else { @join(@word("The column `"), name) }
    @stop(if place == 0 { @word("") } else { place }, @join(column, if @load(name + 8) == 0 { @part(problem, 1, @load(problem + 8)) } else { problem }))
}

// From the error `json.Invalid`: "items[2].price" and "needs a text".
fn @column_problem(error: int): int {
    let field = @load(error)
    let where = if @load(field + 8) == 0 { @word("it ") } else { @join(@join(@word("`"), field), @word("` ")) }
    @join(@word("` has JSON that does not fit: "), @join(where, @load(error + 8)))
}

fn @json_start(text: int) {
    @set(50, text + 16)
    @set(51, text + 16 + @load(text + 8))
    @set(52, 0)
    @set(53, 0)
    @set(54, 0)
}

fn @read_json_int(): int {
    let first = @json_next()
    let end = @get(51)
    let mut at = @get(50)
    if first == 45 { at += 1 }
    let start = at
    // Below 0, as there is one more number there.
    let mut value = 0
    while at < end {
        let digit = @load_byte(at) - 48
        if digit < 0 || digit > 9 { break }
        if value < -922337203685477580 || (value == -922337203685477580 && digit > 8) { return @json_wrong(@word("is too large a number")) }
        value = value * 10 - digit
        at += 1
    }
    if at == start || (at > start + 1 && @load_byte(start) == 48) { return @json_wrong(@word("needs a whole number")) }
    if at < end {
        let after = @load_byte(at)
        if after == 46 || after == 101 || after == 69 { return @json_wrong(@word("needs a whole number")) }
    }
    if first != 45 && value == -9223372036854775808 { return @json_wrong(@word("is too large a number")) }
    @set(50, at)
    if first == 45 { value } else { -value }
}

fn @json_word(text: int, length: int): int {
    let at = @get(50)
    if at + length > @get(51) || @equal(at, text + 16, length) == 0 { return 0 }
    @set(50, at + length)
    1
}

fn @read_json_bool(): int {
    let first = @json_next()
    if first == 116 && @json_word(@word("true"), 4) == 1 { return 1 }
    if first == 102 && @json_word(@word("false"), 5) == 1 { return 0 }
    @json_wrong(@word("needs true or false"))
}

fn @read_json_text(): int {
    if @json_next() != 34 { return @json_wrong(@word("needs a text")) }
    let start = @get(50) + 1
    let left = @get(51) - start
    let length = @find_escape(start, left)
    if length == left { return @json_fail(@word("has a text that never ends")) }
    if @load_byte(start + length) != 34 { return @read_json_escaped(start, left) }
    if !@is_utf8(start, length) { return @json_fail(@word("is not valid UTF-8")) }
    @set(50, start + length + 1)
    let text = @scratch(16 + length)
    @store(text, 0)
    @store(text + 8, length)
    @copy(text + 16, start, length)
    text
}

fn @read_json_escaped(start: int, left: int): int {
    // It only gets shorter, and what is too much goes back at the end.
    let text = @scratch(16 + left)
    let mut to = text + 16
    let mut at = start
    let end = start + left
    while true {
        let clean = @find_escape(at, end - at)
        @copy(to, at, clean)
        at += clean
        to += clean
        if at == end { return @json_fail(@word("has a text that never ends")) }
        let byte = @load_byte(at)
        if byte == 34 { break }
        if byte < 32 { return @json_fail(@word("has a text with a new line or another control character in it")) }
        if at + 1 >= end { return @json_fail(@word("has a text that never ends")) }
        let what = @load_byte(at + 1)
        at += 2
        if what == 117 {
            let mut code = @json_hex(at, end)
            at += 4
            if code >= 55296 && code < 56320 && at + 6 <= end && @load_byte(at) == 92 && @load_byte(at + 1) == 117 {
                let second = @json_hex(at + 2, end)
                if second >= 56320 && second < 57344 {
                    code = 65536 + (code - 55296) * 1024 + second - 56320
                    at += 6
                }
            }
            if code < 0 || (code >= 55296 && code < 57344) { return @json_fail(@word("has a wrong `\\u` in a text")) }
            to = @write_utf8(to, code)
        } else {
            let plain = if what == 110 { 10 } else if what == 116 { 9 } else if what == 114 { 13 } else if what == 98 { 8 } else if what == 102 { 12 } else if what == 34 || what == 92 || what == 47 { what } else { -1 }
            if plain < 0 { return @json_fail(@word("has a wrong `\\` in a text")) }
            @store_byte(to, plain)
            to += 1
        }
    }
    let length = to - text - 16
    if !@is_utf8(text + 16, length) { return @json_fail(@word("is not valid UTF-8")) }
    @set(50, at + 1)
    @set(0, text)
    @scratch(16 + length)
    @store(text, 0)
    @store(text + 8, length)
    text
}

// Four digits, or -1.
fn @json_hex(at: int, end: int): int {
    if at + 4 > end { return -1 }
    let mut value = 0
    for i in 0..4 {
        let byte = @load_byte(at + i)
        let digit = @hex_digit(byte)
        if digit < 0 { return -1 }
        value = value * 16 + digit
    }
    value
}

fn @write_utf8(at: int, code: int): int {
    if code < 128 {
        @store_byte(at, code)
        return at + 1
    }
    if code < 2048 {
        @store_byte(at, 192 + code / 64)
        @store_byte(at + 1, 128 + code % 64)
        return at + 2
    }
    if code < 65536 {
        @store_byte(at, 224 + code / 4096)
        @store_byte(at + 1, 128 + code / 64 % 64)
        @store_byte(at + 2, 128 + code % 64)
        return at + 3
    }
    @store_byte(at, 240 + code / 262144)
    @store_byte(at + 1, 128 + code / 4096 % 64)
    @store_byte(at + 2, 128 + code / 64 % 64)
    @store_byte(at + 3, 128 + code % 64)
    at + 4
}

fn @is_text(text: int): bool { @is_utf8(text + 16, @load(text + 8)) }

fn @is_utf8(from: int, length: int): bool {
    let end = from + length
    let mut at = from
    while at < end {
        // Eight bytes at once, as nearly all text has none above 127.
        if at + 8 <= end && @and(@load(at), -9187201950435737472) == 0 {
            at += 8
            continue
        }
        let byte = @load_byte(at)
        if byte < 128 {
            at += 1
            continue
        }
        if byte >= 225 && byte < 237 && at + 2 < end && @load_byte(at + 1) / 64 == 2 && @load_byte(at + 2) / 64 == 2 {
            // Most of those with three bytes, for which nothing else can be wrong.
            at += 3
            continue
        }
        let size = @utf8_size(at, end)
        if size == 0 { return false }
        at += size
    }
    true
}

// How many bytes the character has that starts here with one above 127, or 0 when that is not UTF-8.
fn @utf8_size(at: int, end: int): int {
    let byte = @load_byte(at)
    let more = if byte >= 194 && byte < 224 { 1 } else if byte >= 224 && byte < 240 { 2 } else if byte >= 240 && byte < 245 { 3 } else { 0 }
    if more == 0 || at + more >= end { return 0 }
    let second = @load_byte(at + 1)
    // Not longer than it has to be, no half of a pair, and not above the last character.
    if (byte == 224 && second < 160) || (byte == 237 && second > 159) || (byte == 240 && second < 144) || (byte == 244 && second > 143) { return 0 }
    for i in 1..more + 1 {
        if @load_byte(at + i) / 64 != 2 { return 0 }
    }
    more + 1
}

// A value of any kind that nobody asked for. It has to be right all the same.
fn @json_skip(): int {
    let first = @json_next()
    if first == 34 {
        let before = @get(0)
        @read_json_text()
        if @get(52) == 0 { @set(0, before) }
        return 0
    }
    if first == 123 || first == 91 {
        if @json_open(first, 0) == 0 { return 0 }
        let mut more = @json_first(first + 2)
        while more == 1 {
            if first == 123 { @json_key() }
            @json_skip()
            more = @json_more(first + 2)
        }
        return 0
    }
    if first == 116 && @json_word(@word("true"), 4) == 1 { return 0 }
    if first == 102 && @json_word(@word("false"), 5) == 1 { return 0 }
    if first == 110 && @json_word(@word("null"), 4) == 1 { return 0 }
    if first == 45 || (first >= 48 && first <= 57) { return @json_skip_number() }
    @json_fail(@word(if first == -1 { "ends too early" } else { "has something in it that is not JSON" }))
}

fn @json_digits(): int {
    let end = @get(51)
    let start = @get(50)
    let mut at = start
    while at < end {
        let byte = @load_byte(at)
        if byte < 48 || byte > 57 { break }
        at += 1
    }
    @set(50, at)
    at - start
}

fn @json_here(): int { if @get(50) < @get(51) { @load_byte(@get(50)) } else { -1 } }

fn @json_skip_number(): int {
    if @json_here() == 45 { @set(50, @get(50) + 1) }
    let zero = @json_here() == 48
    let digits = @json_digits()
    let mut right = digits > 0 && !(zero && digits > 1)
    if right && @json_here() == 46 {
        @set(50, @get(50) + 1)
        right = @json_digits() > 0
    }
    if right && (@json_here() == 101 || @json_here() == 69) {
        @set(50, @get(50) + 1)
        if @json_here() == 43 || @json_here() == 45 { @set(50, @get(50) + 1) }
        right = @json_digits() > 0
    }
    if right { 0 } else { @json_fail(@word("has a wrong number in it")) }
}

// A name that the struct has no field for: what stands there is passed over, and written down.
fn @json_unknown(length: int) {
    if @get(51) == 0 { return }
    if !@is_utf8(@get(55), length) {
        @json_fail(@word("is not valid UTF-8"))
        return
    }
    let name = @copied_text(@get(55), length)
    @json_skip()
    if @get(51) == 0 { return }
    @json_note(0, @word("is not known here"))
    @json_inside_key(name)
}

// How a `mysql.Value` starts in JSON, as the number of its variant, or -1. Of a list it is what its first item is, and with a float in it all are.
fn @mysql_kind(first: int): int {
    if first == 110 { return 0 }
    if first == 34 { return 4 }
    if first == 116 || first == 102 { return 3 }
    if first == 45 || (first >= 48 && first <= 57) { return if @mysql_is_float(false) { 2 } else { 1 } }
    if first != 91 { return -1 }
    let start = @get(50)
    @set(50, start + 1)
    let item = @json_next()
    let isFloat = @mysql_is_float(true)
    @set(50, start)
    if item == 34 { 8 } else if item == 116 || item == 102 { 7 } else if isFloat { 6 } else { 5 }
}

// Whether the number here, or one of those up to the end of the list, is written as a float.
fn @mysql_is_float(isList: bool): bool {
    for at in @get(50)..@get(51) {
        let byte = @load_byte(at)
        if byte == 46 || byte == 101 || byte == 69 { return true }
        if (byte < 48 || byte > 57) && byte != 45 && byte != 43 && (!isList || (byte != 44 && byte > 32)) { return false }
    }
    false
}

// Floats
//
// A float is the 64 bits of its number: a sign, 11 for the exponent and 52 for
// the fraction. All of this works on those bits with whole numbers, so that a
// text always means the nearest float, and a float gets the shortest text that
// means it: as in "The Schubfach way to render doubles" by Raffaello Giulietti.
//
// Word 30 is where the powers of ten are, or 0. Word 31 is a second result:
// each function says of what.

// 10^-342 to 10^324. Each is 128 bits without zeros before them, rounded up: first the upper word, then the lower.
fn @powers(): int {
    let known = @get(30)
    if known != 0 { return known }
    let powers = @map_memory(12288)
    // One large number after them, in pieces of 32 bits with the lowest first: 5^n, and then 1 / 5^n.
    let number = powers + 10680
    @store(number + 40, 1)
    let mut top = 5
    for power in 0..325 {
        // Up to 5^55 it fits, and nothing is rounded.
        @powers_keep(powers + (342 + power) * 16, number + top * 8, if power > 55 { 1 } else { 0 })
        let mut over = 0
        for i in 5..top + 1 {
            let product = @load(number + i * 8) * 5 + over
            @store(number + i * 8, @and(product, 4294967295))
            over = @shift_right(product, 32)
        }
        if over != 0 {
            top += 1
            @store(number + top * 8, over)
        }
    }
    @fill(number, 0, 272)
    @store(number + 272, 1)
    top = 34
    for power in 1..343 {
        let mut rest = 0
        for i in 0..top + 1 {
            let place = number + (top - i) * 8
            let whole = @or(@double(rest, 32), @load(place))
            @store(place, whole / 5)
            rest = whole % 5
        }
        if @load(number + top * 8) == 0 { top -= 1 }
        @powers_keep(powers + (342 - power) * 16, number + top * 8, 1)
    }
    @set(30, powers)
    powers
}

// The first 128 bits of the number whose highest piece is at this place.
fn @powers_keep(row: int, at: int, up: int) {
    let shift = 31 - @log2(@load(at))
    let high = @or(@double(@or(@double(@load(at), 32), @load(at - 8)), shift), @shift_right(@load(at - 16), 32 - shift))
    let low = @or(@double(@or(@double(@load(at - 16), 32), @load(at - 24)), shift), @shift_right(@load(at - 32), 32 - shift))
    @store(row, high + if low == -1 { up } else { 0 })
    @store(row + 8, low + up)
}

// The power of two in 10^power, rounded down.
fn @power_of_two(power: int): int { (power * 1741647 + 734003200) / 524288 - 1400 }

// Whether a is less than b when both are read without sign.
fn @is_below(a: int, b: int): bool { @xor(a, -9223372036854775808) < @xor(b, -9223372036854775808) }

// The digits of a float above 0 as one number, without zeros at its end. Leaves in word 31 the power of ten that belongs to it.
fn @float_digits(bits: int): int {
    let field = @shift_right(bits, 52)
    let fraction = @and(bits, 4503599627370495)
    let number = if field == 0 { fraction } else { fraction + 4503599627370496 }
    let two = if field == 0 { -1074 } else { field - 1075 }
    if two <= 0 && two > -53 && @and(number, @double(1, -two) - 1) == 0 { return @without_zeros(@shift_right(number, -two), 0) }
    // Everything between the middles to the floats on both sides means this one. Below a power of two they are closer.
    let odd = number % 2
    let closer = if fraction == 0 && field > 1 { 1 } else { 0 }
    let ten = (two * 1262611 - closer * 524031 + 5872025600) / 4194304 - 1400
    let shift = two + @power_of_two(-ten) + 1
    let row = @powers() + (342 - ten) * 16
    let lowest = @times_power(row, @double(number * 4 - 2 + closer, shift)) + odd
    let value = @times_power(row, @double(number * 4, shift))
    let highest = @times_power(row, @double(number * 4 + 2, shift)) - odd
    let digits = value / 4
    if digits >= 10 {
        // One digit less, if just one of the two next to it is inside.
        let short = digits / 10
        let down = lowest <= short * 40
        let up = short * 40 + 40 <= highest
        if down != up { return @without_zeros(if up { short + 1 } else { short }, ten + 1) }
    }
    let down = lowest <= digits * 4
    let up = digits * 4 + 4 <= highest
    let middle = digits * 4 + 2
    let isUp = if down != up { up } else { value > middle || (value == middle && digits % 2 == 1) }
    @without_zeros(if isUp { digits + 1 } else { digits }, ten)
}

// The upper 64 bits of a product with a power of ten. The lowest of them is also 1 when there is something below.
fn @times_power(row: int, value: int): int {
    let low = @high(@load(row + 8), value)
    let middle = @load(row) * value + low
    let high = @high(@load(row), value) + if @is_below(middle, low) { 1 } else { 0 }
    if middle == 0 || middle == 1 { high } else { @or(high, 1) }
}

fn @without_zeros(number: int, ten: int): int {
    let mut digits = number
    let mut power = ten
    if digits % 100000000 == 0 {
        digits /= 100000000
        power += 8
    }
    while digits % 10 == 0 {
        digits /= 10
        power += 1
    }
    @set(31, power)
    digits
}

fn @float_text(bits: int): int { @end_json(@write_float(@begin_json(), bits)) }

// JSON has no word for these two.
fn @write_json_float(at: int, bits: int): int {
    if @and(bits, 9223372036854775807) >= 9218868437227405312 { @stop(@get(60), @word("JSON has no `nan` and no `inf`. Use a `float?` that is `none` for them.")) }
    @write_float(at, bits)
}

// The same form as PHP: 0.0001, 1.0, 12345.678 and 1.0e+25. Gives where it ends, and uses no scratch memory.
fn @write_float(at: int, bits: int): int {
    let size = @and(bits, 9223372036854775807)
    if size > 9218868437227405312 { return @write_bytes(at, @word("nan")) }
    if bits < 0 { @store_byte(at, 45) }
    let to = if bits < 0 { at + 1 } else { at }
    if size == 9218868437227405312 { return @write_bytes(to, @word("inf")) }
    if size == 0 { return @write_bytes(to, @word("0.0")) }
    let digits = @float_digits(size)
    let mut count = 1
    let mut limit = 10
    while digits >= limit {
        count += 1
        limit *= 10
    }
    // How many of them stand before the point.
    let before = count + @get(31)
    if before > 17 || before < -3 {
        let end = @write_digits(to, digits, count, 1)
        @store_byte(end, 101)
        @store_byte(end + 1, if before > 0 { 43 } else { 45 })
        return @write_json_int(end + 2, if before > 0 { before - 1 } else { 1 - before })
    }
    if before > 0 { return @write_digits(to, digits, count, before) }
    @write_bytes(to, @word("0.000"))
    @write_digits(to + 2 - before, digits, count, 0)
}

fn @write_bytes(at: int, text: int): int {
    @copy(at, text + 16, @load(text + 8))
    at + @load(text + 8)
}

// With a point after so many of them, and zeros up to it and after it where there are too few digits. 0 is for no point.
fn @write_digits(at: int, digits: int, count: int, point: int): int {
    let more = if point > 0 && point < count { 1 } else { 0 }
    let mut rest = digits
    let mut place = count
    while place > 0 {
        if place == point && more == 1 { @store_byte(at + point, 46) }
        place -= 1
        let next = rest / 10
        @store_byte(at + place + if place >= point { more } else { 0 }, 48 + rest - next * 10)
        rest = next
    }
    if point < count { return at + count + more }
    for i in count..point { @store_byte(at + i, 48) }
    @write_bytes(at + point, @word(".0"))
}

// Digits, with a `-` before them or not, and then a point with more digits and an exponent, or not.
fn @is_float(from: int, end: int): bool {
    let mut start = if from < end && @load_byte(from) == 45 { from + 1 } else { from }
    let mut at = @after_digits(start, end)
    if at == start { return false }
    if at < end && @load_byte(at) == 46 {
        start = at + 1
        at = @after_digits(start, end)
        if at == start { return false }
    }
    if at < end && (@load_byte(at) == 101 || @load_byte(at) == 69) {
        start = at + 1
        if start < end && (@load_byte(start) == 43 || @load_byte(start) == 45) { start += 1 }
        at = @after_digits(start, end)
        if at == start { return false }
    }
    at == end
}

fn @after_digits(from: int, end: int): int {
    let mut at = from
    while at < end && @load_byte(at) >= 48 && @load_byte(at) <= 57 { at += 1 }
    at
}

// Gives where the number is, or 0.
fn @to_float(text: int): int {
    let from = text + 16
    let end = from + @load(text + 8)
    if !@is_float(from, end) { return 0 }
    let bits = @read_float(from, end)
    if @and(bits, 9223372036854775807) == 9218868437227405312 { return 0 }
    let place = @scratch(8)
    @store(place, bits)
    place
}

// The float that is nearest to a number that is written as one, as @is_float says. Too large a number is inf.
fn @read_float(from: int, end: int): int {
    let sign = if @load_byte(from) == 45 { -9223372036854775808 } else { 0 }
    // As many digits as always fit, without a sign. What comes after them counts only when it is close.
    let mut digits = 0
    let mut count = 0
    let mut power = 0
    let mut first = 0
    let mut isCut = false
    let mut isAfterPoint = false
    let mut at = if sign == 0 { from } else { from + 1 }
    while at < end {
        let byte = @load_byte(at)
        if byte > 57 { break }
        if byte == 46 {
            isAfterPoint = true
        } else if count == 19 {
            if byte != 48 { isCut = true }
            if !isAfterPoint { power += 1 }
        } else {
            if count > 0 || byte != 48 {
                if count == 0 { first = at }
                digits = digits * 10 + byte - 48
                count += 1
            }
            if isAfterPoint { power -= 1 }
        }
        at += 1
    }
    if count == 0 { return sign }
    if at < end { power += @read_exponent(at + 1, end) }
    if power > 308 { return @or(sign, 9218868437227405312) }
    if power < -342 { return sign }
    let below = @float_near(digits, power)
    let mut up = @get(31)
    if isCut {
        let other = @float_near(digits + 1, power)
        if @get(31) == 2 || other + @get(31) != below + up { up = 2 }
    }
    if up == 2 { up = @float_decide(below, first, end, power + count - 1) }
    @or(sign, below + up)
}

fn @read_exponent(from: int, end: int): int {
    let sign = @load_byte(from)
    let mut at = if sign == 43 || sign == 45 { from + 1 } else { from }
    let mut value = 0
    while at < end {
        // More than any number of digits before it could make good.
        if value < 1000000000000 { value = value * 10 + @load_byte(at) - 48 }
        at += 1
    }
    if sign == 45 { -value } else { value }
}

// digits * 10^power, cut to a float. Leaves in word 31 whether the next one is nearer: 1 or 0, or 2 when that is too close to say.
fn @float_near(digits: int, power: int): int {
    let shift = 63 - @log2(digits)
    let value = @double(digits, shift)
    let row = @powers() + (power + 342) * 16
    // Three words. The true product is less by at most 1 in the middle one, and exactly this when the power is not rounded.
    let low = @load(row + 8) * value
    let carried = @high(@load(row + 8), value)
    let middle = @load(row) * value + carried
    let high = @high(@load(row), value) + if @is_below(middle, carried) { 1 } else { 0 }
    let top = if high < 0 { 63 } else { 62 }
    let exponent = top + 1 + @power_of_two(power) - shift
    if exponent > 1023 {
        @set(31, 0)
        return 9218868437227405312
    }
    // Near 0 there are fewer bits.
    let kept = if exponent < -1022 { exponent + 1075 } else { 53 }
    if kept < 1 {
        @set(31, if kept == 0 { 2 } else { 0 })
        return 0
    }
    let dropped = top + 1 - kept
    let number = @shift_right(high, dropped)
    let rest = high - @double(number, dropped)
    let half = @double(1, dropped - 1)
    let mut up = if rest >= half { 1 } else { 0 }
    if rest == half && middle == 0 {
        // In the middle, and then the even one counts.
        if power < 0 || power > 55 { up = 2 } else if low == 0 { up = number % 2 }
    }
    @set(31, up)
    if exponent < -1022 { number } else { @double(exponent + 1022, 52) + number }
}

// The same digit by digit: compares what is written with the middle between this float and the next one.
// `power` is that of the first digit.
fn @float_decide(bits: int, first: int, end: int, power: int): int {
    let field = @shift_right(bits, 52)
    let fraction = @and(bits, 4503599627370495)
    let mark = @get(0)
    let middle = if field == 0 { @exact_digits(fraction * 2 + 1, -1075) } else { @exact_digits((fraction + 4503599627370496) * 2 + 1, field - 1076) }
    let count = @load(middle + 8)
    let mut order = power - @get(31)
    let mut at = first
    let mut i = 0
    while order == 0 && (at < end || i < count) {
        let mut byte = if at < end { @load_byte(at) } else { 48 }
        if byte > 57 {
            at = end
            byte = 48
        }
        if byte != 46 {
            order = byte - if i < count { @load_byte(middle + 16 + i) } else { 48 }
            i += 1
        }
        at += 1
    }
    @set(0, mark)
    if order == 0 { bits % 2 } else if order > 0 { 1 } else { 0 }
}

// All digits of number * 2^two, as a text in scratch memory. Leaves in word 31 the power of ten of the first one.
fn @exact_digits(number: int, two: int): int {
    // In pieces of nine digits, the lowest first. A negative power of two is one of 5, with the point further left.
    let pieces = @scratch(800)
    @store(pieces, number % 1000000000)
    @store(pieces + 8, number / 1000000000)
    let mut count = 2
    let mut left = if two < 0 { -two } else { two }
    while left > 0 {
        let mut by = 1
        let mut times = 0
        while times < left && times < 12 {
            by *= if two < 0 { 5 } else { 2 }
            times += 1
        }
        left -= times
        let mut over = 0
        for i in 0..count {
            let product = @load(pieces + i * 8) * by + over
            over = product / 1000000000
            @store(pieces + i * 8, product - over * 1000000000)
        }
        if over != 0 {
            @store(pieces + count * 8, over)
            count += 1
        }
    }
    let digits = @scratch(count * 9)
    for i in 0..count {
        let mut rest = @load(pieces + (count - 1 - i) * 8)
        for j in 0..9 {
            @store_byte(digits + i * 9 + 8 - j, 48 + rest % 10)
            rest /= 10
        }
    }
    let mut from = 0
    while @load_byte(digits + from) == 48 { from += 1 }
    let length = count * 9 - from
    @set(31, length - 1 + if two < 0 { two } else { 0 })
    @copied_text(digits + from, length)
}

// To sort floats by: numbers go by their size, and nan comes last.
fn @float_order(bits: int): int {
    let size = @and(bits, 9223372036854775807)
    if size > 9218868437227405312 { 9223372036854775807 } else if bits < 0 { -size } else { size }
}

fn @read_json_float(): int {
    let first = @json_next()
    if first != 45 && (first < 48 || first > 57) { return @json_wrong(@word("needs a number")) }
    let start = @get(50)
    @json_skip_number()
    if @get(51) == 0 { return 0 }
    let bits = @read_float(start, @get(50))
    if @and(bits, 9223372036854775807) == 9218868437227405312 {
        @json_note(0, @word("is too large a number"))
        return 0
    }
    bits
}

// Tasks
//
// A task is a function that can wait. While it does, others go on, all in one
// thread: only @switch goes from one to another, so nothing changes in between
// that a task does not expect. The loop that waits for all of them is a task as
// well, the script itself.
//
// A task has 512 MB of addresses: first its stack, which grows down from 1 MB,
// then this, then its owned memory, and in the second half its scratch memory.
//
// From where its stack begins: 0 to 48 what @switch puts away and brings back,
// in the order of Layout.php; 56 when it was given back, or 0 when it has no memory
// to give to Linux; 64 the function and 72 what it gets, 80 whether a
// mistake ended something, 88 whether it runs (1), waits (2) or is over (3), 96
// until when it waits and 104 why it stopped waiting, 112 and 120 a function
// for the end and what that gets, 128 the next one in a row of them. From 136 on
// is for whoever started it, and from 512 on is about its owned memory.

fn @task_memory(task: int, ownedEnd: int, scratch: int, scratchEnd: int) {
    @store(task + 8, scratch)
    @store(task + 24, task + 512)
    @store(task + 40, scratchEnd - 65536)
    @store(task + 48, scratch)
    @store(task + 512, task + 4096)
    @store(task + 528, ownedEnd)
    @store(task + 536, task + 4096)
}

// One that is free, or a new one, or 0 when there are too many.
fn @task_take(): int {
    let free = @get(44)
    if free != 0 {
        @set(44, @load(free + 128))
        return free
    }
    let count = @get(43)
    if count == TASKS { return 0 }
    let base = @syscall(9, 0, 536870912, 3, 16418, -1, 0)
    if base < 0 { return 0 }
    if base < PROGRAM {
        @syscall(11, base, 536870912, 0, 0, 0, 0)
        return 0
    }
    let task = base + 1048576
    @task_memory(task, base + 268435456, base + 268435456, base + 536870912)
    @store(task + 32, base + 65536)
    @store(@get(42) + count * 8, task)
    @set(43, count + 1)
    task
}

// Everything it had is free again at once, whatever it did.
fn @task_give(task: int) {
    let heap = task + 512
    let start = @load(heap + 24)
    let used = @load(heap) - start
    if CHECKING != 0 && @load(heap + 8) != 0 && @load(task + 80) == 0 { @syscall(1, 2, @word("A task left owned memory behind.\n") + 16, 33, 0, 0, 0) }
    if used != 0 {
        if CHECKING != 0 { @fill(start, 170, used) }
        if used > 4194304 { @forget(start, used) }
        @fill(heap + 64, 0, 256)
        @store(heap, start)
        @store(heap + 8, 0)
    }
    let scratch = @load(task + 48)
    let made = @load(task + 8) - scratch
    if CHECKING != 0 { @fill(scratch, 170, made) }
    if made > 4194304 { @forget(scratch, made) }
    @store(task + 8, scratch)
    @store(task + 56, @get(56))
    @store(task + 80, 0)
    @store(task + 88, 0)
    @store(task + 112, 0)
    @store(task + 128, @get(44))
    @set(44, task)
}

// All memory of a task that is free goes back to Linux, but for the page that says what it is.
// That can be 1 MB of stack and 4 MB of each kind of memory.
fn @task_rest(task: int) {
    @forget(task - 1048576, 1048576)
    @forget(task + 4096, 535818240)
    @store(task + 56, 0)
}

// Runs it until it waits or is over, and says which.
fn @task_begin(task: int, function: int, argument: int): int {
    @store(task + 64, function)
    @store(task + 72, argument)
    // @switch takes six registers from the stack and then where to go on.
    @store(task - 8, @code(@task_main))
    @store(task, task - 56)
    @store(task + 16, 0)
    @task_go(task)
}

fn @task_go(task: int): int {
    @store(task + 88, 1)
    @switch(task)
    // Where that task called the library is nothing about the loop.
    @set(60, 0)
    @load(task + 88)
}

fn @task_main(task: int) {
    @guarded(@load(task + 64), @load(task + 72))
    @task_settle()
    @store(task + 88, 3)
    @switch(@get(45))
}

// What has to happen at the end of a task, such as giving back a connection. It
// may wait, so whoever has started something that others could see does this first.
fn @task_settle() {
    let task = @get(46) // WRITES: if @get(39) != 0 { @guarded(@load(@get(39) + 8), task) }
    let last = @load(task + 112)
    if last == 0 { return }
    @store(task + 112, 0)
    @guarded(last, @load(task + 120))
}

// Waits until @task_ready says so. 1 when it did, 0 when the time is over.
fn @task_wait(seconds: int): int {
    let task = @get(46)
    @store(task + 96, @get(56) + seconds)
    @store(task + 88, 2)
    let place = @get(60)
    @switch(@get(45))
    @set(60, place)
    // LIMITS: @store(task + 1096, 0)
    @load(task + 104)
}

// The loop goes on with it, soon.
fn @task_ready(task: int) {
    // It has what it waited for, so its time cannot run out any more.
    // LIMITS: @store(task + 1096, 0)
    @store(task + 96, @get(56) + 86400)
    @store(task + 128, @get(57))
    @set(57, task)
}

// In the middle of long work: lets the others go on first. The script itself has no others.
fn @task_turn() {
    let task = @get(46)
    if task == @get(45) { return }
    @task_ready(task)
    @task_wait(3600)
}

// Files that tasks wait for. Each has 128 bytes at its number: 0 what it is, 2
// for these, 8 the task that waits for it, 16 whether something came while none
// did, 24 one that waits for room, see net.pep, and 32 the WebSocket of a client that it is, see socketClient.pep.

fn @watch(socket: int) {
    let files = @get(41)
    if files == 0 { return }
    let place = files + socket * 128
    @fill(place, 0, 128)
    @store(place, 2)
    let event = @scratch(16)
    // To read, to write, and when the other side is gone; each time only once.
    @store(event, 2147491845)
    @store(event + 4, socket)
    @syscall(233, @get(40), 1, socket, event, 0, 0)
}

fn @unwatch(socket: int) {
    let files = @get(41)
    if files != 0 { @fill(files + socket * 128, 0, 128) }
}

// Until there is something to read or, if writing is 1, room to write. 0 when the time is over.
// It may say yes when there is not, so ask Linux again and wait again.
fn @wait_for(socket: int, writing: int, seconds: int): int {
    let task = @get(46)
    if task == @get(45) {
        // The script itself has nobody to go on in its place.
        let mark = @get(0)
        let asked = @scratch(8)
        @store(asked, socket + if writing == 1 { 17179869184 } else { 4294967296 })
        let mut count = -4
        while count == -4 { count = @call(7, asked, 1, seconds * 1000) }
        @set(0, mark)
        return if count > 0 { 1 } else { 0 }
    }
    let place = @get(41) + socket * 128
    @store(place + 8, task)
    let result = @task_wait(seconds)
    @store(place + 8, 0)
    result
}

// For the standard library

// For a socket before it listens or connects, with the first number of its address: TCP_MAXSEG, in how large segments both sides send.
//
// Linux sends no part of a segment. When a whole one does not fit into the window that the other side has announced and nothing is
// on its way, it waits for a timer of 0.2 seconds, and the other side only announces more once its window is twice as large. In a
// network a segment is small beside the window. On one machine it has 32 KB and the window 64, so after a small piece the second
// segment did not fit, and each 32 KB took 0.2 seconds. So here two fit into a window of 16 KB, which is what a client has that sets
// SO_RCVBUF to 16384; with 7300 that one waited now and then, and with 8192 often. Smaller ones cost more of the processor. Elsewhere it is no larger than in any
// usual network, which matters to those on this machine that come over an address of a network. Linux still moves 64 KB at once.
fn @in_segments(socket: int, first: int) {
    let size = @scratch(8)
    @store(size, if first == 127 { 5840 } else { 8960 })
    @syscall(54, socket, 6, 2, size, 4, 0)
}

fn @call(number: int, a: int, b: int, c: int): int { @syscall(number, a, b, c, 0, 0, 0) }

// Ends a process that this one started: with TERM, so that it can finish, and after two seconds with KILL.
fn @end_process(id: int) {
    // 0 and -1 are a whole group and all processes of the user, for Linux. A number that somebody wrote by hand could be one.
    // Linux looks at 32 bits of it, so 2^32 would be 0 again. No process has a number above 4194304.
    if id <= 1 || id > 4194304 { return }
    let mark = @get(0)
    let memory = @scratch(16)
    // A millisecond.
    @store(memory, 0)
    @store(memory + 8, 1000000)
    // wait4, without waiting. When it is over already, its number may be that of a stranger by now.
    let mut ended = @syscall(61, id, 0, 1, 0, 0, 0)
    if ended == 0 { @call(62, id, 15, 0) }
    let mut waited = 0
    while ended == 0 || ended == -4 {
        if waited == 2000 { @call(62, id, 9, 0) }
        @call(35, memory, 0, 0)
        waited += 1
        ended = @syscall(61, id, 0, 1, 0, 0, 0)
    }
    @set(0, mark)
}

// Where the program called the library, for a mistake in there, or else the other text.
fn @place(other: int): int {
    let place = @get(60)
    if place == 0 { other } else { place }
}

// Memory of its own, straight from Linux and all zero: not counted before it is touched.
fn @map_memory(size: int): int {
    let at = @syscall(9, 0, size, 3, 16418, -1, 0)
    if at < 0 { @no_memory() }
    at
}

// The same for a file that was just opened and that nobody knows yet: without memory it is closed, or it would stay open for ever.
fn @map_memory_for(size: int, opened: int): int {
    let at = @syscall(9, 0, size, 3, 16418, -1, 0)
    if at < 0 {
        @syscall(3, opened, 0, 0, 0, 0, 0)
        @no_memory()
    }
    at
}

fn @copied_text(from: int, length: int): int {
    let text = @scratch(16 + length)
    @store(text, 0)
    @store(text + 8, length)
    @copy(text + 16, from, length)
    text
}

// Only when checking: what is left at the end, for the tests to read.
fn @report() {
    let blocks = @int_text(@load(@get(1) + 8))
    @syscall(1, 2, blocks + 16, @load(blocks + 8), 0, 0, 0)
    let line = @scratch(8)
    @store_byte(line, 32)
    @syscall(1, 2, line, 1, 0, 0, 0)
    let copied = @int_text(@get(3))
    @syscall(1, 2, copied + 16, @load(copied + 8), 0, 0, 0)
    @store_byte(line, 10)
    @syscall(1, 2, line, 1, 0, 0, 0)
}
