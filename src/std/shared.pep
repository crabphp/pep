// Counters and texts that all workers of a server see, as they lie in memory that was mapped before the workers were made.
//
// The region starts with the counters, in sets of 512 bytes: [lock], from 8 on the bits of waiting.pep, and from 32 on 15 rows of
// [hash][another hash][when it ends, or 0][number]. The key itself is not kept: two that are not the same agree in both
// hashes once in 2^120, and nobody outside knows what they are mixed with.
//
// After them come 8 parts for texts, each [lock][end][start], from 64 on an index, and then a ring. The end and the start
// say how many bytes were ever put into the ring and taken out of it, so a place in it is one of those % its size. In it are
// entries of [size][when it ends][length of the key][length of the text][key][text]. The index has sets of 8 rows
// [hash][where its entry is, + 1], and a row means nothing when that is not above the start. posts.pep has entries of its own there.
//
// The row of a counter that is the newest id of a channel of posts.pep has the first bit of its first hash the other way round. So it lies in the same set as a
// counter with that name would, whoever only reads or waits takes either, and shared.add and shared.post see that the name is taken for the other.
//
// What protects it is one lock for each set and part, and the order in which things are written. A process may be killed
// between any two instructions, so each change becomes true with one last store: before it there is what was before, or
// nothing, but never a half. So there is nothing to repair. A lock holds the number of its process, and Linux itself takes
// it away from one that dies (a "robust futex").
//
// While a lock is held no task may wait and nothing may be a mistake, as that would leave it locked. Functions with @ do
// not look at the stack, so what runs then is only those, without @scratch that could fail and without sums that could overflow.
//
// Each process has a page of its own, in word 13: 0 what Linux looks at when the process ends, which is [itself, or a second
// lock: see posts.pep][-32][the lock that it takes or has, + 32], 24 its number, 32 word 59 when it told Linux, 40 the region, 48 its size, 56 how many sets of counters - 1,
// 64 to 95 for the two hashes, 96 the first part for texts, 104 the size of one, 112 how many sets its index has - 1, 120 where
// its ring starts, 128 the size of that, 136 whether it was used, 144 how long to sleep at most, 160 for the time. What comes from 176 on is in waiting.pep, and
// from 1000 on in join.pep.

// The bytes for all of it, instead of 16 MB. Before anything is in it, and before the server starts.
fn shared.reserve(bytes: int) { // ASYNC: @async_finish()
    if bytes < 1048576 || bytes > 68719476736 { @stop(@place(@word("")), @word("shared.reserve takes 1048576 bytes, which is 1 MB, to 68719476736, which is 64 GB. This is {bytes}.")) }
    if @get(46) != @get(45) { @stop(@place(@word("")), @word("shared.reserve inside a request comes too late, as the workers are there already. Call it before the server starts.")) }
    let page = @get(13)
    if @load_shared(page + 136) != 0 { @stop(@place(@word("")), @word("shared.reserve comes before anything else of `shared`, as it starts with nothing in it.")) }
    // munmap
    @call(11, @load_shared(page + 40), @load_shared(page + 48), 0)
    @shared_map(bytes)
}

// Adds to the number of this key, which is 0 at first, and gives what it is then. It is forgotten so many seconds after its first add.
fn shared.add(key: string, amount: int, seconds: int): int {
    @shared_check(seconds)
    @shared_add(@word(key), amount, seconds)
}

fn shared.count(key: string): int { @shared_count(@word(key)) }

// The seconds until the number of this key is forgotten, rounded up, or 0 when there is none.
fn shared.left(key: string): int { @shared_left(@word(key)) }

// Keeps a text for so many seconds, in place of what this key had. `false` when it is too large to be kept.
fn shared.put(key: string, text: string, seconds: int): bool {
    @shared_check(seconds)
    @shared_put(@word(key), @word(text), seconds) == 1
}

fn shared.text(key: string): string? { @value(@shared_text(@word(key))) }

// The number and the text of this key.
fn shared.forget(key: string) {
    @shared_forget_number(@word(key))
    @shared_forget_text(@word(key))
}

fn @shared_check(seconds: int) {
    if seconds < 1 { @stop(@place(@word("")), @word("What is shared is kept for 1 second or more. This is {seconds}. `shared.forget(key)` takes it away.")) }
}

// The compiler calls it at the start of a program that names something of this file, and of each test.
fn @shared_start() {
    let page = @map_memory(4096)
    @set(13, page)
    // getrandom, which cannot fail for so little.
    @call(318, page + 64, 32, 0)
    @store_shared(page + 152, 100000000) // WAIT: @shared_sender(page)
    @shared_register(page)
    @shared_map(16777216)
}

// A quarter is for counters. Each number of sets is a power of two.
fn @shared_map(size: int) {
    let page = @get(13)
    // mmap: read and write; shared with the processes that this one makes, without a file, not counted, all zero.
    @shared_lay(page, @syscall(9, 0, size, 3, 16417, -1, 0), size)
}

fn @shared_lay(page: int, region: int, size: int) {
    if region < 0 { @no_memory() }
    let sets = @double(1, @log2(size / 2048))
    let part = (size - sets * 512) / 512 * 64
    let index = @double(1, @log2(part / 1152))
    @store_shared(page + 40, region)
    @store_shared(page + 48, size)
    @store_shared(page + 56, sets - 1)
    @store_shared(page + 96, region + sets * 512)
    @store_shared(page + 104, part)
    @store_shared(page + 112, index - 1)
    @store_shared(page + 120, 64 + index * 128)
    @store_shared(page + 128, part - 64 - index * 128)
}

// Linux forgets it for a process that is made out of this one, which has another number too. Word 59 tells those apart.
fn @shared_register(page: int) {
    @store_shared(page, page)
    // Where a lock is, seen from what Linux finds here: 32 bytes behind it there is room for the pointer that posts.pep needs.
    @store_shared(page + 8, -32)
    @store_shared(page + 24, @call(39, 0, 0, 0))
    @store_shared(page + 32, @get(59))
    // set_robust_list
    @call(273, page, 24, 0)
}

// Locks. The low 32 bits of the word are what Linux knows: the number of the process, 2^31 when others sleep until it is
// free, and 2^30 when its process has died.

fn @shared_lock(lock: int) {
    let page = @get(13)
    if @load_shared(page + 32) != @get(59) { @shared_register(page) }
    @store_shared(page + 136, 1)
    // First, so that Linux finds it whenever this process dies.
    @store_shared(page + 16, lock + 32)
    if @swap_if(lock, 0, @load_shared(page + 24)) != 0 { @shared_wait(page, lock) }
}

fn @shared_wait(page: int, lock: int) {
    let me = @load_shared(page + 24)
    let mut mine = me
    let mut tries = 0
    while true {
        let now = @load_shared(lock)
        let owner = @and(now, 1073741823)
        // Free, or of one that has died. This process itself never waits for what it has.
        if owner == 0 || owner == me {
            if @swap_if(lock, now, @or(mine, @and(now, 2147483648))) == now { return }
            continue
        }
        tries += 1
        // Mostly it is over much sooner than Linux could put this process to sleep.
        if tries < 200 { continue }
        if now < 2147483648 && @swap_if(lock, now, now + 2147483648) != now { continue }
        // futex: sleep while it is still that, and at most a tenth of a second, should nobody wake this one.
        @syscall(202, lock, 0, @or(now, 2147483648), page + 144, 0, 0)
        // There may be more who sleep, so whoever has slept wakes another one after it.
        mine = me + 2147483648
        tries = 0
    }
}

fn @shared_unlock(lock: int) {
    let page = @get(13)
    let me = @load_shared(page + 24)
    if @swap_if(lock, me, 0) != me {
        @store_shared(lock, 0)
        // futex: wake one.
        @syscall(202, lock, 1, 1, 0, 0, 0)
    }
    @store_shared(page + 16, 0)
}

// Thousandths of a second on a clock that only goes forward and is the same for all processes. It is the coarse one, a few of
// them behind, as Linux needs up to 1 us to read the exact one on some machines. A test can move it, also back, and it stays above 0.
fn @shared_now(page: int): int {
    @call(228, 6, page + 160, 0) // TEST: @store_shared(page + 160, @load_shared(page + 160) + @test_moved() + 4102444800)
    @load_shared(page + 160) * 1000 + @load_shared(page + 168) / 1000000
}

// 100 years are enough, and fit into a sum.
fn @shared_end(now: int, seconds: int): int { now + if seconds > 3153600000 { 3153600000000 } else { seconds * 1000 } }

// As @map_hash in runtime.pep, but with numbers that all workers have.
fn @shared_hash(key: int, secrets: int): int {
    let first = @load_shared(secrets)
    let second = @load_shared(secrets + 8)
    let length = @load(key + 8)
    let end = key + 16 + length
    let mut hash = @xor(second, length)
    if length >= 8 {
        let mut at = key + 16
        while at + 8 < end {
            hash = @fold(@xor(@load(at), first), @xor(hash, second))
            at += 8
        }
        hash = @fold(@xor(@load_shared(end - 8), first), @xor(hash, second))
    } else {
        // There are 16 bytes before every text, and those are shifted out.
        hash = @fold(@xor(if length == 0 { 0 } else { @shift_right(@load_shared(end - 8), 64 - length * 8) }, first), @xor(hash, second))
    }
    @fold(@xor(hash, first), second)
}

// Counters

fn @shared_set(page: int, hash: int): int { @load_shared(page + 40) + @and(hash, @load_shared(page + 56)) * 512 }

// Whether this row is that of the key, be it a counter or a channel.
fn @shared_is(row: int, first: int, second: int): bool { @load_shared(row + 8) == second && @and(@xor(@load_shared(row), first), 9223372036854775807) == 0 }

fn @shared_add(key: int, amount: int, seconds: int): int {
    let page = @get(13)
    let first = @shared_hash(key, page + 64)
    let second = @shared_hash(key, page + 80)
    let set = @shared_set(page, first)
    let now = @shared_now(page)
    let end = @shared_end(now, seconds)
    @shared_lock(set)
    // A row that is free, or else the one whose time is over first.
    let mut place = 0
    let mut soonest = 9223372036854775807
    let mut row = set + 32
    while row < set + 512 {
        let ends = @load_shared(row + 16)
        if ends <= now {
            if soonest != 0 {
                place = row
                soonest = 0
            }
        } else if @load_shared(row) == first && @load_shared(row + 8) == second {
            let before = @load_shared(row + 24)
            if if amount < 0 { before < -9223372036854775807 - 1 - amount } else { before > 9223372036854775807 - amount } {
                @shared_unlock(set)
                @stop(@place(@word("")), @word("A shared number does not fit in an int any more."))
            }
            @store_shared(row + 24, before + amount) // WAIT: @shared_take(set)
            @shared_unlock(set) // WAIT: @shared_tell()
            return before + amount
        } else if @shared_is(row, first, second) {
            @shared_unlock(set)
            @stop(@place(@word("")), @word("This name is a channel of `shared.post`, and its number is the id of the newest post. Give the number of `shared.add` another name."))
        } else if ends < soonest {
            place = row
            soonest = ends
        }
        row += 32
    }
    @store_shared(place + 16, 0)
    @store_shared(place, first)
    @store_shared(place + 8, second)
    @store_shared(place + 24, amount)
    // From here on it is there.
    @store_shared(place + 16, end) // WAIT: @shared_take(set)
    @shared_unlock(set) // WAIT: @shared_tell()
    amount
}

fn @shared_count(key: int): int {
    let page = @get(13)
    let first = @shared_hash(key, page + 64)
    let second = @shared_hash(key, page + 80)
    let set = @shared_set(page, first)
    let now = @shared_now(page)
    let mut number = 0
    @shared_lock(set)
    let mut row = set + 32
    while row < set + 512 {
        if @shared_is(row, first, second) && @load_shared(row + 16) > now {
            number = @load_shared(row + 24)
            break
        }
        row += 32
    }
    @shared_unlock(set)
    number
}

fn @shared_left(key: int): int {
    let page = @get(13)
    let first = @shared_hash(key, page + 64)
    let second = @shared_hash(key, page + 80)
    let set = @shared_set(page, first)
    let now = @shared_now(page)
    let mut end = now
    @shared_lock(set)
    let mut row = set + 32
    while row < set + 512 {
        if @shared_is(row, first, second) && @load_shared(row + 16) > now {
            end = @load_shared(row + 16)
            break
        }
        row += 32
    }
    @shared_unlock(set)
    (end - now + 999) / 1000
}

fn @shared_forget_number(key: int) {
    let page = @get(13)
    let first = @shared_hash(key, page + 64)
    let second = @shared_hash(key, page + 80)
    let set = @shared_set(page, first)
    @shared_lock(set)
    let mut row = set + 32
    while row < set + 512 {
        // Also one whose time is over: another process may have looked at the clock a moment before.
        if @shared_is(row, first, second) { @store_shared(row + 16, 0) }
        row += 32
    }
    // WAIT: @shared_take(set)
    @shared_unlock(set) // WAIT: @shared_tell()
}

// Texts

// Other bits than those for the index.
fn @shared_part(page: int, hash: int): int { @load_shared(page + 96) + @and(@shift_right(hash, 60), 7) * @load_shared(page + 104) }

fn @shared_rows(page: int, part: int, hash: int): int { part + 64 + @and(hash, @load_shared(page + 112)) * 128 }

fn @shared_entry(page: int, part: int, position: int): int { part + @load_shared(page + 120) + position % @load_shared(page + 128) }

// The row of this key, or 0. With the lock.
fn @shared_row(page: int, part: int, hash: int, key: int): int {
    let rows = @shared_rows(page, part, hash)
    let start = @load_shared(part + 16)
    let length = @load(key + 8)
    let mut row = rows
    while row < rows + 128 {
        if @load_shared(row) == hash && @load_shared(row + 8) > start {
            let entry = @shared_entry(page, part, @load_shared(row + 8) - 1)
            if @load_shared(entry + 16) == length && @equal(entry + 32, key + 16, length) == 1 { return row }
        }
        row += 16
    }
    0
}

// Takes the oldest entries out of the ring until it can go on up to here.
fn @shared_make_room(page: int, part: int, end: int) {
    let mut start = @load_shared(part + 16)
    while start + @load_shared(page + 128) < end {
        start += @load_shared(@shared_entry(page, part, start))
        @store_shared(part + 16, start)
    }
}

// Where in the ring a new entry of this size goes, with nothing there any more. With the lock, and the size is not above that of the ring.
fn @shared_space(page: int, part: int, size: int): int {
    let ring = @load_shared(page + 128)
    let mut position = @load_shared(part + 8)
    let left = ring - position % ring
    if left < size {
        // An entry is in one piece, so what is left before the end of the ring is one that no row knows.
        @shared_make_room(page, part, position + left)
        @store_shared(@shared_entry(page, part, position), left)
        position += left
        @store_shared(part + 8, position)
    }
    @shared_make_room(page, part, position + size)
    position
}

// The entry at this place is that of this hash from now on. The row is the one it has already, or 0.
fn @shared_index(page: int, part: int, hash: int, known: int, position: int) {
    if known != 0 {
        @store_shared(known + 8, position + 1)
        return
    }
    // The oldest of the set. One that means nothing any more is older than all others.
    let rows = @shared_rows(page, part, hash)
    let mut row = rows
    for i in 1..8 { if @load_shared(rows + i * 16 + 8) < @load_shared(row + 8) { row = rows + i * 16 } }
    @store_shared(row + 8, 0)
    @store_shared(row, hash)
    @store_shared(row + 8, position + 1)
}

fn @shared_put(key: int, text: int, seconds: int): int {
    let page = @get(13)
    let hash = @shared_hash(key, page + 64)
    let part = @shared_part(page, hash)
    let end = @shared_end(@shared_now(page), seconds)
    let keyLength = @load(key + 8)
    let textLength = @load_shared(text + 8)
    let toText = 32 + (keyLength + 7) / 8 * 8
    let size = (toText + textLength + 15) / 16 * 16
    @shared_lock(part)
    let row = @shared_row(page, part, hash, key)
    if size > @load_shared(page + 128) {
        // What was there before is out of date.
        if row != 0 { @store_shared(row + 8, 0) }
        @shared_unlock(part)
        return 0
    }
    let position = @shared_space(page, part, size)
    let entry = @shared_entry(page, part, position)
    @store_shared(entry, size)
    @store_shared(entry + 8, end)
    @store_shared(entry + 16, keyLength)
    @store_shared(entry + 24, textLength)
    @copy(entry + 32, key + 16, keyLength)
    @copy(entry + toText, text + 16, textLength)
    // Now it is in the ring, and no row knows it yet.
    @store_shared(part + 8, position + size)
    @shared_index(page, part, hash, row, position)
    @shared_unlock(part)
    1
}

// A copy in scratch memory, or 0.
fn @shared_text(key: int): int {
    let page = @get(13)
    let hash = @shared_hash(key, page + 64)
    let part = @shared_part(page, hash)
    let now = @shared_now(page)
    @shared_lock(part)
    let row = @shared_row(page, part, hash, key)
    let entry = if row == 0 { 0 } else { @shared_entry(page, part, @load_shared(row + 8) - 1) }
    if entry == 0 || @load_shared(entry + 8) <= now {
        @shared_unlock(part)
        return 0
    }
    let length = @load_shared(entry + 24)
    if @get(0) + length + 32 > @get(48) {
        // @scratch would say so with the lock.
        @shared_unlock(part)
        @no_memory()
    }
    let text = @scratch(16 + length)
    @store_shared(text, 0)
    @store_shared(text + 8, length)
    @copy(text + 16, entry + 32 + (@load_shared(entry + 16) + 7) / 8 * 8, length)
    @shared_unlock(part)
    text
}

fn @shared_forget_text(key: int) {
    let page = @get(13)
    let hash = @shared_hash(key, page + 64)
    let part = @shared_part(page, hash)
    @shared_lock(part)
    let row = @shared_row(page, part, hash, key)
    if row != 0 { @store_shared(row + 8, 0) }
    @shared_unlock(part)
}
