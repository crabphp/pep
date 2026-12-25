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
// down which owned memory is free, 3 bytes copied, 4 and 5 for @begin_result, 6
// the error that a function failed with or 0. For tasks: 40 the epoll file, 41
// what each file is for, 42 all tasks and 43 how many, 44 the first free one,
// 45 the one that is the loop, 46 the one that runs, 47 how far down its stack
// may go, 48 and 49 the end and the start of its scratch memory, 50 to 55 for
// JSON, 56 the time in seconds,
// 7 and 8 what the hashes of this process are mixed with, 57 the first task that can go on, 62 the guard.
//
// CHECKING is 0; or 1 to fill freed memory with junk and not use it again; or
// 2 to fill it and use it again at once.

fn @start() {
    @reserve(17592186044416)
    @reserve(35184372088832)
    @task_memory(17592186044416, 17660905521152, 35184372088832, 35253091565568)
    let loop = 17592186044416
    @set(45, loop)
    @set(46, loop)
    @set(1, loop + 512)
    @set(0, 35184372088832)
    @set(48, 35253091500032)
    @set(49, 35184372088832)
}

fn @reserve(at: int) {
    // mmap: read and write; private, without a file, not counted, exactly here.
    if @syscall(9, at, 68719476736, 3, 1064994, -1, 0) != at { @no_memory() }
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
    value < 17592186044416 || (value >= @get(49) && value < @get(4))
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
    let class = @size_class(size)
    let heap = @get(1)
    @store(heap + 8, @load(heap + 8) + 1)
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
    let class = @size_class(size)
    let heap = @get(1)
    @store(heap + 8, @load(heap + 8) - 1)
    if CHECKING != 0 { @fill(at, 170, @class_size(class)) }
    if CHECKING == 1 { return }
    if class > 14 { @forget(at, size) }
    let row = heap + class * 8
    @store(at, @load(row + 64))
    @store(row + 64, at)
}

// A block for a text or list of this size, with the size it really has.
fn @own_growing(size: int): int {
    let at = @own(size)
    @store(at, @class_size(@size_class(size)))
    at
}

fn @copy_bytes(to: int, from: int, size: int) {
    @set(3, @get(3) + size)
    @copy(to, from, size)
}

// Text

// A text that is written in the program is there forever and never changes, so it is never copied or freed.
fn @keep_text(text: int): int {
    if text < 17592186044416 { return text }
    let size = 16 + @load(text + 8)
    let new = @own_growing(size)
    @copy_bytes(new + 8, text + 8, size - 8)
    new
}

// A variable whose value has moved elsewhere holds 0, which is below that too.
fn @free_text(text: int) {
    if text >= 17592186044416 { @disown(text, @load(text)) }
}

fn @copy_text(text: int): int {
    if text < 17592186044416 { return text }
    let size = 16 + @load(text + 8)
    let new = @scratch(size)
    @store(new, 0)
    @copy_bytes(new + 8, text + 8, size - 8)
    new
}

fn @save_text(text: int): int {
    if @stays(text) { text } else { @copy_text(text) - @get(5) }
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
    var at = 0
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
    if size == 0 { return length }
    let first = @load_byte(wanted + 16)
    var at = from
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
    var count = 1
    var at = @find(text, separator, 0)
    while at < length {
        count += 1
        at = @find(text, separator, at + size)
    }
    let list = @scratch(16 + count * 8)
    @store(list, 0)
    @store(list + 8, count)
    var from = 0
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
    var from = 0
    var to = @load(text + 8)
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

fn @replace(text: int, old: int, by: int): int { if @load(old + 8) == 0 { text } else { @join_list(@split(text, old), by) } }

fn @join_list(list: int, between: int): int {
    let count = @load(list + 8)
    let gap = @load(between + 8)
    var length = 0
    for i in 0..count { length += @load(@item(list, i) + 8) + if i == 0 { 0 } else { gap } }
    let new = @scratch(16 + length)
    @store(new, 0)
    @store(new + 8, length)
    var to = new + 16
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
    var value = 0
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

// Lists

// An item that may not be there. A number is where it is in the list, as 0 means that there is none.
fn @get_item(list: int, index: int): int { if index < 0 || index >= @load(list + 8) { 0 } else { @item(list, index) } }

fn @get_place(list: int, index: int): int { if index < 0 || index >= @load(list + 8) { 0 } else { list + 16 + index * 8 } }

// The same items in order, in a new list: by merging runs of 1, 2, 4 and so on. `kind` is 1 for texts and 2 for floats.
fn @sorted(list: int, kind: int): int {
    let length = @load(list + 8)
    let size = 16 + length * 8
    var from = @scratch(size)
    var to = @scratch(size)
    @copy_bytes(from + 16, list + 16, length * 8)
    var run = 1
    while run < length {
        var start = 0
        while start < length {
            let middle = if start + run < length { start + run } else { length }
            let end = if middle + run < length { middle + run } else { length }
            var left = start
            var right = middle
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

fn @push(place: int, value: int) {
    let list = @load(place)
    let length = @load(list + 8)
    let size = 16 + length * 8
    var target = list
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
// first place of each chain. Places are counted from 1 on, so that 0 is none,
// and place n is at map + n * 32. The room is 0 or a power of two, and there are
// as many chains. What is removed has the hash -1 and stays until the map grows.
//
// `kind` is 1 when the keys are texts, and 0 when they are numbers.

fn @map_size(room: int): int { 32 + room * 40 }

// The smallest room for this many.
fn @map_room(count: int): int { if count == 0 { 0 } else if count <= 4 { 4 } else { @double(2, @log2(count - 1)) } }

fn @map_clear(map: int, room: int) {
    @store(map + 8, 0)
    @store(map + 16, 0)
    @store(map + 24, room)
    if room != 0 { @fill(map + 32 + room * 32, 0, room * 8) }
}

fn @map_new(room: int): int {
    let map = @scratch(@map_size(room))
    @store(map, 0)
    @map_clear(map, room)
    map
}

// Strangers choose the keys, so nobody may know which ones end up in one chain:
// every process mixes them with two numbers of its own.
fn @map_hash(key: int, kind: int): int {
    if @get(7) == 0 { @map_secrets() }
    let first = @get(7)
    let second = @get(8)
    if kind == 0 { return @shift_right(@fold(@xor(key, first), second), 2) }
    let length = @load(key + 8)
    let end = key + 16 + length
    var hash = @xor(second, length)
    if length >= 8 {
        var at = key + 16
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

fn @map_secrets() {
    let place = @scratch(16)
    // getrandom, which cannot fail for so little.
    @syscall(318, place, 16, 0, 0, 0, 0)
    @set(7, @or(@load(place), 1))
    @set(8, @or(@load(place + 8), 1))
}

fn @map_chain(map: int, room: int, hash: int): int { map + 32 + room * 32 + @and(hash, room - 1) * 8 }

// The place that has this key, or 0.
fn @map_entry(map: int, hash: int, key: int, kind: int): int {
    let room = @load(map + 24)
    if room == 0 { return 0 }
    var at = @load(@map_chain(map, room, hash))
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
    for i in 0..@load(from + 16) {
        let entry = from + 32 + i * 32
        if @load(entry) >= 0 { @map_add(to, @load(entry), @load(entry + 8), @load(entry + 16)) }
    }
}

// The same room again when half of it was only left by what is gone.
fn @map_next_room(map: int): int {
    let room = @load(map + 24)
    if room == 0 { 4 } else if @load(map + 8) * 2 <= room { room } else { room * 2 }
}

// Puts an owned value in an owned map, and gives what was there before, or 0.
fn @map_set(place: int, key: int, kind: int, value: int): int {
    var map = @load(place)
    let hash = @map_hash(key, kind)
    let entry = @map_entry(map, hash, key, kind)
    if entry != 0 {
        let old = @load(entry + 16)
        @store(entry + 16, value)
        return old
    }
    let own = if kind == 1 { @keep_text(key) } else { key }
    if @load(map + 16) == @load(map + 24) {
        let room = @map_next_room(map)
        let larger = @own_growing(@map_size(room))
        @map_clear(larger, room)
        @map_move(map, larger)
        @disown(map, @load(map))
        @store(place, larger)
        map = larger
    }
    @map_add(map, hash, own, value)
    0
}

// The same in scratch memory, where a map that grows gets another address.
fn @map_with(map: int, key: int, kind: int, value: int): int {
    let hash = @map_hash(key, kind)
    let entry = @map_entry(map, hash, key, kind)
    if entry != 0 {
        @store(entry + 16, value)
        return map
    }
    var target = map
    if @load(map + 16) == @load(map + 24) {
        target = @map_new(@map_next_room(map))
        @map_move(map, target)
    }
    @map_add(target, hash, key, value)
    target
}

// `["a": 1, "b": 2]`, from its keys and values one after the other.
fn @map_of(entries: int, count: int, kind: int): int {
    var map = @map_new(@map_room(count))
    for i in 0..count { map = @map_with(map, @load(entries + i * 16), kind, @load(entries + i * 16 + 8)) }
    map
}

// Where the value for this key is, or 0.
fn @map_find(map: int, key: int, kind: int): int {
    let entry = @map_entry(map, @map_hash(key, kind), key, kind)
    if entry == 0 { 0 } else { entry + 16 }
}

fn @map_get(map: int, key: int, kind: int): int {
    let entry = @map_entry(map, @map_hash(key, kind), key, kind)
    if entry == 0 { 0 } else { @load(entry + 16) }
}

fn @map_has(map: int, key: int, kind: int): int { if @map_find(map, key, kind) == 0 { 0 } else { 1 } }

fn @map_drop(map: int, entry: int) {
    let number = (entry - map) / 32
    var link = @map_chain(map, @load(map + 24), @load(entry))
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
    var count = 0
    for i in 0..@load(map + 16) {
        let entry = map + 32 + i * 32
        if @load(entry) >= 0 {
            @set_item(list, count, @load(entry + word))
            count += 1
        }
    }
    list
}

// JSON
//
// It is written straight to the end of scratch memory: @begin_json gives where,
// each @write_json_... gives where the next one goes on, and @end_json makes a
// text of it. In between nothing else may use scratch memory.

fn @begin_json(): int { @get(0) + 16 }

fn @end_json(end: int): int {
    let size = end - @get(0)
    let text = @scratch(size)
    @store(text, 0)
    @store(text + 8, size - 16)
    text
}

fn @write_json_int(at: int, number: int): int {
    // Counts the digits by comparing, below 0 as the smallest int has no positive counterpart.
    let below = if number < 0 { number } else { -number }
    var digits = 1
    var limit = -10
    while below <= limit {
        digits += 1
        if digits == 19 { break }
        limit *= 10
    }
    if number < 0 { @store_byte(at, 45) }
    let end = at + digits + if number < 0 { 1 } else { 0 }
    var place = end
    var rest = below
    for i in 0..digits {
        place -= 1
        let next = rest / 10
        @store_byte(place, 48 + next * 10 - rest)
        rest = next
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
    // At worst every byte becomes six.
    if at + length * 6 > @get(48) { @no_memory() }
    @store_byte(at, 34)
    var to = at + 1
    var from = text + 16
    var left = length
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
    let short = if byte == 34 || byte == 92 { byte } else if byte == 10 { 110 } else if byte == 13 { 114 } else if byte == 9 { 116 } else { 0 }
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

// Reading. Word 50 is where it is and 51 the end, 52 what is wrong or 0, 53
// the field that it is wrong in or 0, 54 how deep it is, 55 where a key is.
// After a mistake it goes to the end at once, where everything else stops too.

fn @json_fail(problem: int): int {
    if @get(52) == 0 { @set(52, problem) }
    @set(50, @get(51))
    0
}

// The next character that is not a space, or -1.
fn @json_next(): int {
    let end = @get(51)
    var at = @get(50)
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
    if @json_next() != bracket { return @json_fail(problem) }
    @set(50, @get(50) + 1)
    let depth = @get(54) + 1
    @set(54, depth)
    if depth > 100 { return @json_fail(@word("is nested too deeply")) }
    1
}

// Whether there is something before the closing bracket.
fn @json_first(bracket: int): int {
    if @json_next() != bracket { return if @get(52) == 0 { 1 } else { 0 } }
    @json_close()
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
    if next != 44 { return @json_fail(@word(if next == -1 { "ends too early" } else { "has something wrong in it, such as a missing comma" })) }
    @set(50, @get(50) + 1)
    1
}

// Reads `"name":`, leaves in word 55 where the name is and gives its length.
fn @json_key(): int {
    if @json_next() != 34 { return @json_fail(@word("needs a name in quotes for each field")) }
    let start = @get(50) + 1
    let left = @get(51) - start
    let length = @find_escape(start, left)
    var found = length
    if length < left && @load_byte(start + length) == 34 {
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

// The same for a map, where any name will do and is kept.
fn @json_name(): int {
    if @json_next() != 34 { return @json_fail(@word("needs a name in quotes for each field")) }
    let name = @read_json_text()
    if @get(52) != 0 { return 0 }
    if @json_next() != 58 { return @json_fail(@word("needs a `:` after the name of a field")) }
    @set(50, @get(50) + 1)
    name
}

// After a field was read: if it was wrong, says where.
fn @json_inside(name: int) {
    if @get(52) == 0 { return }
    let inner = @get(53)
    if inner == 0 {
        @set(53, name)
        return
    }
    let path = @join(name, @word(if @load_byte(inner + 16) == 91 { "" } else { "." }))
    @extend(path, inner)
    @set(53, path)
}

fn @json_item(index: int) {
    let place = @join(@word("["), @int_text(index))
    let whole = @join(place, @word("]"))
    @json_inside(whole)
}

fn @json_missing(name: int): int {
    if @get(52) == 0 {
        @set(53, name)
        @json_fail(@word("is missing"))
    }
    0
}

// What is known about it, as the fields of the error `json.Invalid`.
fn @json_error(): int {
    let error = @scratch(16)
    @store(error, if @get(53) == 0 { @word("") } else { @get(53) })
    @store(error + 8, @get(52))
    error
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
    var at = @get(50)
    if first == 45 { at += 1 }
    let start = at
    // Below 0, as there is one more number there.
    var value = 0
    while at < end {
        let digit = @load_byte(at) - 48
        if digit < 0 || digit > 9 { break }
        if value < -922337203685477580 || (value == -922337203685477580 && digit > 8) { return @json_fail(@word("is too large a number")) }
        value = value * 10 - digit
        at += 1
    }
    if at == start || (at > start + 1 && @load_byte(start) == 48) { return @json_fail(@word("needs a whole number")) }
    if at < end {
        let after = @load_byte(at)
        if after == 46 || after == 101 || after == 69 { return @json_fail(@word("needs a whole number")) }
    }
    if first != 45 && value == -9223372036854775808 { return @json_fail(@word("is too large a number")) }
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
    @json_fail(@word("needs true or false"))
}

fn @read_json_text(): int {
    if @json_next() != 34 { return @json_fail(@word("needs a text")) }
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
    var to = text + 16
    var at = start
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
            var code = @json_hex(at, end)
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
    var value = 0
    for i in 0..4 {
        let byte = @load_byte(at + i)
        let digit = if byte >= 48 && byte <= 57 { byte - 48 } else if byte >= 97 && byte <= 102 { byte - 87 } else if byte >= 65 && byte <= 70 { byte - 55 } else { -1 }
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

fn @is_utf8(from: int, length: int): bool {
    let end = from + length
    var at = from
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
        let more = if byte >= 194 && byte < 224 { 1 } else if byte >= 224 && byte < 240 { 2 } else if byte >= 240 && byte < 245 { 3 } else { 0 }
        if more == 0 || at + more >= end { return false }
        let second = @load_byte(at + 1)
        // Not longer than it has to be, no half of a pair, and not above the last character.
        if (byte == 224 && second < 160) || (byte == 237 && second > 159) || (byte == 240 && second < 144) || (byte == 244 && second > 143) { return false }
        for i in 1..more + 1 {
            if @load_byte(at + i) / 64 != 2 { return false }
        }
        at += more + 1
    }
    true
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
        var more = @json_first(first + 2)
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
    var at = start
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
    var right = digits > 0 && !(zero && digits > 1)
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
    var top = 5
    for power in 0..325 {
        // Up to 5^55 it fits, and nothing is rounded.
        @powers_keep(powers + (342 + power) * 16, number + top * 8, if power > 55 { 1 } else { 0 })
        var over = 0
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
        var rest = 0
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
    var digits = number
    var power = ten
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
    var count = 1
    var limit = 10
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
    var rest = digits
    var place = count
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
    var start = if from < end && @load_byte(from) == 45 { from + 1 } else { from }
    var at = @after_digits(start, end)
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
    var at = from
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
    var digits = 0
    var count = 0
    var power = 0
    var first = 0
    var isCut = false
    var isAfterPoint = false
    var at = if sign == 0 { from } else { from + 1 }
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
    var up = @get(31)
    if isCut {
        let other = @float_near(digits + 1, power)
        if @get(31) == 2 || other + @get(31) != below + up { up = 2 }
    }
    if up == 2 { up = @float_decide(below, first, end, power + count - 1) }
    @or(sign, below + up)
}

fn @read_exponent(from: int, end: int): int {
    let sign = @load_byte(from)
    var at = if sign == 43 || sign == 45 { from + 1 } else { from }
    var value = 0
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
    var up = if rest >= half { 1 } else { 0 }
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
    var order = power - @get(31)
    var at = first
    var i = 0
    while order == 0 && (at < end || i < count) {
        var byte = if at < end { @load_byte(at) } else { 48 }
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
    var count = 2
    var left = if two < 0 { -two } else { two }
    while left > 0 {
        var by = 1
        var times = 0
        while times < left && times < 12 {
            by *= if two < 0 { 5 } else { 2 }
            times += 1
        }
        left -= times
        var over = 0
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
        var rest = @load(pieces + (count - 1 - i) * 8)
        for j in 0..9 {
            @store_byte(digits + i * 9 + 8 - j, 48 + rest % 10)
            rest /= 10
        }
    }
    var from = 0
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
    if first != 45 && (first < 48 || first > 57) { return @json_fail(@word("needs a number")) }
    let start = @get(50)
    @json_skip_number()
    if @get(52) != 0 { return 0 }
    let bits = @read_float(start, @get(50))
    if @and(bits, 9223372036854775807) == 9218868437227405312 { return @json_fail(@word("is too large a number")) }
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
// in the order of Layout.php; 64 the function and 72 what it gets, 80 whether a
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
    if count == 4096 { return 0 }
    let base = @syscall(9, 0, 536870912, 3, 16418, -1, 0)
    if base < 0 { return 0 }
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
    @store(task + 80, 0)
    @store(task + 88, 0)
    @store(task + 112, 0)
    @store(task + 128, @get(44))
    @set(44, task)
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
    let task = @get(46)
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
    @switch(@get(45))
    @load(task + 104)
}

// The loop goes on with it, soon.
fn @task_ready(task: int) {
    // It has what it waited for, so its time cannot run out any more.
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
// did.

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
        var count = -4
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

fn @call(number: int, a: int, b: int, c: int): int { @syscall(number, a, b, c, 0, 0, 0) }

// Memory of its own, straight from Linux and all zero: not counted before it is touched.
fn @map_memory(size: int): int {
    let at = @syscall(9, 0, size, 3, 16418, -1, 0)
    if at < 0 { @no_memory() }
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
