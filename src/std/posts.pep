// Texts for many, across all workers: shared.post, shared.posts and shared.posted. A program gets this file when it names one of them.
//
// The posts of a channel are entries in one ring of shared.pep, the one that the hash of its name says, beside the texts of shared.put and other channels. There
// they are [size][id][another hash of the channel][length][where the post before it is, + 1, or 0][text], and the index has a row for the newest one. So a post writes
// one entry, and whoever reads goes back from the newest and looks at no others. As a ring loses its oldest entries first, what is left of a channel is always its
// newest posts without a hole.
//
// The newest id is a counter of shared.pep, see there, so shared.wait and http.receive know of it, also in a program without this file. A post is there from the moment
// when that has its id: an entry with a higher one belongs to a process that was killed just before it, or was, to one who read the counter earlier, not there yet. The
// next post has the same id then, and leaves that one out of the chain.
//
// So a post needs two locks, that of the part and, within it, that of the set. Nobody takes them in the other order. Linux has to find both when the process dies:
// the inner one as any other, and the outer one in the list that starts with word 0 of the page. An entry of that list is 32 bytes behind the lock and has the address of the next, or
// here of the page itself.

struct shared.Post { id: int, text: string }

// Adds a text to this channel and wakes all who wait for it. Gives its id: 1, 2, 3 and so on. So many seconds after its last post the channel is forgotten.
fn shared.post(channel: string, text: string, seconds: int = 86400): int {
    @shared_check(seconds)
    if text.len > 65536 { @stop(@place(@word("")), @word("shared.post takes up to 65536 bytes, which is 64 KB. This text has {text.len}. Keep it in the database, a file or `shared.put`, and post where it is.")) }
    @shared_post(@word(channel), @word(text), seconds)
}

// All posts of this channel that are still there and have a higher id, the oldest first.
fn shared.posts(channel: string, after: int): list<shared.Post> {
    let mut all: list<shared.Post> = []
    let found = @shared_posts(@word(channel), after)
    if found != 0 {
        let mut at = found + 16
        for _ in 0..@load(found) {
            all.push(shared.Post { id: @load(at + 8), text: @value(at + 16) })
            at += @load(at)
        }
    }
    all
}

// The id of the newest post, or 0 when there is none.
fn shared.posted(channel: string): int { @shared_posted(@word(channel)) }

// The hash of a channel, out of that for a counter with its name.
fn @shared_channel(hash: int): int { @xor(hash, -9223372036854775807 - 1) }

// As @shared_count, but a counter with this name is none.
fn @shared_posted(key: int): int {
    let page = @get(13)
    let first = @shared_channel(@shared_hash(key, page + 64))
    let second = @shared_hash(key, page + 80)
    let set = @shared_set(page, first)
    let now = @shared_now(page)
    let mut number = 0
    @shared_lock(set)
    let mut row = set + 32
    while row < set + 512 {
        if @load_shared(row) == first && @load_shared(row + 8) == second && @load_shared(row + 16) > now {
            number = @load_shared(row + 24)
            break
        }
        row += 32
    }
    @shared_unlock(set)
    number
}

// The row in the index for the newest post, or 0. With the lock of the part.
fn @shared_newest(page: int, part: int, first: int, second: int): int {
    let rows = @shared_rows(page, part, first)
    let start = @load_shared(part + 16)
    let mut row = rows
    while row < rows + 128 {
        if @load_shared(row) == first && @load_shared(row + 8) > start && @load_shared(@shared_entry(page, part, @load_shared(row + 8) - 1) + 16) == second { return row }
        row += 16
    }
    0
}

fn @shared_post(key: int, text: int, seconds: int): int {
    let page = @get(13)
    let first = @shared_channel(@shared_hash(key, page + 64))
    let second = @shared_hash(key, page + 80)
    let part = @shared_part(page, first)
    let set = @shared_set(page, first)
    let length = @load_shared(text + 8)
    let size = (40 + length + 15) / 16 * 16
    let now = @shared_now(page)
    @shared_lock(part)
    let position = @shared_space(page, part, size)
    let entry = @shared_entry(page, part, position)
    @store_shared(entry, size)
    @store_shared(entry + 16, second)
    @store_shared(entry + 24, length)
    @copy(entry + 40, text + 16, length)
    let known = @shared_newest(page, part, first, second)
    // From here on Linux finds this lock in the list, and has room for the other one.
    @store_shared(part + 32, page)
    @store_shared(page, part + 32)
    @shared_lock(set)
    // The row of this channel, one that is free, or else the one whose time is over first.
    let mut place = 0
    let mut soonest = 9223372036854775807
    let mut newest = 0
    let mut taken = false
    let mut row = set + 32
    while row < set + 512 {
        let ends = @load_shared(row + 16)
        if ends <= now {
            if soonest > 0 {
                place = row
                soonest = 0
            }
        } else if @shared_is(row, first, second) {
            taken = @load_shared(row) != first
            newest = @load_shared(row + 24)
            place = row
            break
        } else if ends < soonest {
            place = row
            soonest = ends
        }
        row += 32
    }
    if !taken {
        let mut before = 0
        if newest != 0 && known != 0 {
            before = @load_shared(known + 8)
            let last = @shared_entry(page, part, before - 1)
            // One that was never there.
            if @load_shared(last + 8) != newest { before = @load_shared(last + 32) }
        }
        @store_shared(entry + 8, newest + 1)
        @store_shared(entry + 32, before)
        @store_shared(part + 8, position + size)
        @shared_index(page, part, first, known, position)
        if newest == 0 {
            @store_shared(place + 16, 0)
            @store_shared(place, first)
            @store_shared(place + 8, second)
            @store_shared(place + 24, 1)
            // From here on it is there.
            @store_shared(place + 16, @shared_end(now, seconds))
        } else {
            @store_shared(place + 16, @shared_end(now, seconds))
            // From here on it is there.
            @store_shared(place + 24, newest + 1)
        }
        // WAIT: @shared_take(set)
    }
    @shared_unlock(set)
    @store_shared(page + 16, part + 32)
    @store_shared(page, page)
    @shared_unlock(part)
    if taken { @stop(@place(@word("")), @word("This name has a number of `shared.add`, and `shared.wait` could not tell that from the id of the newest post. Give the channel another name.")) }
    // WAIT: @shared_tell()
    newest + 1
}

// Copies in scratch memory: [how many][] and for each, from the oldest on, [size][id][0][length][text]. Or 0.
fn @shared_posts(key: int, after: int): int {
    let newest = @shared_posted(key)
    // An id that this channel does not have yet is from before it was forgotten, so all are new.
    let from = if after > newest { 0 } else { after }
    if from == newest { return 0 }
    let page = @get(13)
    let first = @shared_channel(@shared_hash(key, page + 64))
    let part = @shared_part(page, first)
    @shared_lock(part)
    let start = @load_shared(part + 16)
    let row = @shared_newest(page, part, first, @shared_hash(key, page + 80))
    let last = if row == 0 { 0 } else { @load_shared(row + 8) }
    let mut count = 0
    let mut bytes = 16
    let mut place = last
    while place > start {
        let entry = @shared_entry(page, part, place - 1)
        let id = @load_shared(entry + 8)
        if id <= from { break }
        if id <= newest {
            count += 1
            bytes += 32 + (@load_shared(entry + 24) + 15) / 16 * 16
        }
        place = @load_shared(entry + 32)
    }
    if count == 0 {
        @shared_unlock(part)
        return 0
    }
    if @get(0) + bytes + 32 > @get(48) {
        // @scratch would say so with the lock.
        @shared_unlock(part)
        @no_memory()
    }
    let found = @scratch(bytes)
    @store_shared(found, count)
    let mut at = found + bytes
    place = last
    while at > found + 16 {
        let entry = @shared_entry(page, part, place - 1)
        if @load_shared(entry + 8) <= newest {
            let length = @load_shared(entry + 24)
            let size = 32 + (length + 15) / 16 * 16
            at -= size
            @store_shared(at, size)
            @store_shared(at + 8, @load_shared(entry + 8))
            @store_shared(at + 16, 0)
            @store_shared(at + 24, length)
            @copy(at + 32, entry + 40, length)
        }
        place = @load_shared(entry + 32)
    }
    @shared_unlock(part)
    found
}
