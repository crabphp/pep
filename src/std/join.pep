// The memory of shared.pep for several programs of one machine: shared.join. A program gets this file when it names that.
//
// It is a file in /dev/shm, which is memory, with the number of the user and the name in its own: Linux lets nobody else open it. In front of what
// shared.pep has are 4096 bytes: [number of this layout][size][32 bytes for the two hashes][16 of the chance in the names of waiting.pep].
//
// Each program has a shared lock on the file (flock) from here to its end, which its workers have with it and which Linux gives back however they
// end. So who gets it alone is the first one, and starts with nothing in it, whatever a program that was killed has left. The last one takes
// the file away. As that can happen between opening and locking, the file has to have its name still when the lock is there.
//
// In a test the file is one without a name, which the process that runs the tests has made for this test and gives back after it: see test.pep. So a test never meets
// a server that runs, and nothing is left of it. All names are in the one file then, and each is mixed into the hashes, so that they do not see each other.
//
// Of the page in word 13: 1000 the open file, 1008 the process that has joined, or 0, and from 1024 on the path.
//
// What follows JOIN in a comment of a library file is a line of its own in a program with this file.

// From here on `shared` is that of all programs of this user on this machine that have joined the same name. At the start of the script.
fn shared.join(name: string) { // ASYNC: @async_finish()
    if name.len < 1 || name.len > 100 || !@shared_is_name(name) {
        @stop(@place(@word("")), @word("The name for shared.join has 1 to 100 letters, digits, `-` and `_`, such as `shop`."))
    }
    if @get(46) != @get(45) { @stop(@place(@word("")), @word("shared.join inside a request comes too late, as the workers are there already. Call it before the server starts.")) }
    let page = @get(13)
    if @load_shared(page + 1008) != 0 { @stop(@place(@word("")), @word("This program has joined a name already, and can have only one.")) }
    if @load_shared(page + 136) != 0 { @stop(@place(@word("")), @word("shared.join comes before anything else of `shared`, as what is in there would be gone. Only `shared.reserve` can stand before it.")) }
    // geteuid
    let user = @call(107, 0, 0, 0)
    let mut path = "/dev/shm/pep-shared-{user}-{name}"
    let mut isTest = false
    // TEST: path = @test_shared()
    // TEST: isTest = true
    @copy(page + 1024, @word(path) + 16, path.len)
    @store_byte_shared(page + 1024 + path.len, 0)
    let about = @scratch(144)
    let head = @scratch(64)
    let mut opened = 0
    while true {
        // open: read and write, made when it is not there, no link, closed in programs that this one starts, and only for this user.
        opened = @call(2, page + 1024, if isTest { 524290 } else { 655426 }, 384)
        if opened < 0 {
            @stop(@place(@word("")), @word(if opened == -13 || opened == -40 { "`{path}` belongs to another user of this machine, so shared.join does not use it. Give another name." } else { "shared.join cannot open `{path}`: Linux error {-opened}." }))
        }
        // fstat: how many names it has is at 16, whose it is at 28, its size at 48.
        @call(5, opened, about, 0)
        if @and(@load_shared(about + 28), 4294967295) != user { @stop(@place(@word("")), @word("`{path}` belongs to another user of this machine, so shared.join does not use it. Give another name.")) }
        // flock: alone, without waiting. Then nobody else is there.
        if @call(73, opened, 6, 0) == 0 { @shared_make(page, opened) }
        while @call(73, opened, 1, 0) == -4 { }
        @call(5, opened, about, 0)
        // Whoever was alone for a moment has taken it away, or has made it anew.
        // pread64. Whoever made it may have been killed between giving it its size and writing its first words: then
        // they are 0, the file is nobody's yet, and the next one who is alone makes it.
        @fill(head, 0, 64)
        @syscall(17, opened, head, 64, 0, 0, 0)
        if (isTest || @load_shared(about + 16) > 0) && @load_shared(about + 48) > 0 && @load_shared(head) != 0 { break }
        @call(3, opened, 0, 0)
        // sched_yield: others may be at the same point.
        @call(24, 0, 0, 0)
    }
    if @load_shared(head) != @shared_layout() { @stop(@place(@word("")), @word("The programs that have joined `{name}` were built with another version of Pep. Build all of them with the same one, and stop those first.")) }
    // munmap
    @call(11, @load_shared(page + 40), @load_shared(page + 48), 0)
    let size = @load_shared(head + 8)
    @shared_lay(page, @syscall(9, 0, size, 3, 1, opened, 4096), size)
    @copy(page + 64, head + 16, 32)
    @copy(page + 248, head + 48, 16)
    if isTest {
        // The first half of each pair of numbers.
        let own = @shared_hash(@word(name), head + 16)
        for i in 0..4 { @store_shared(page + 64 + i * 8, @fold(@xor(@load_shared(page + 64 + i * 8), own), 2305843009213693951 - i * 2)) }
    }
    @store_shared(page + 136, 1)
    @store_shared(page + 1000, opened)
    @store_shared(page + 1008, @call(39, 0, 0, 0))
}

fn @shared_is_name(name: string): bool {
    for i in 0..name.len {
        let byte = @load_byte_shared(@word(name) + 16 + i)
        if !((byte >= 97 && byte <= 122) || (byte >= 65 && byte <= 90) || (byte >= 48 && byte <= 57) || byte == 45 || byte == 95) { return false }
    }
    true
}

// Another number when anything in the file lies elsewhere or means something else.
fn @shared_layout(): int { 5783813250318127 }

// Nobody else has the file: as large as shared.reserve has said, with nothing in it.
fn @shared_make(page: int, opened: int) {
    let head = @scratch(64)
    @store_shared(head, @shared_layout())
    @store_shared(head + 8, @load_shared(page + 48))
    @copy(head + 16, page + 64, 32)
    @copy(head + 48, page + 248, 16)
    // ftruncate and pwrite64
    @call(77, opened, 0, 0)
    // Without its size or its first words the file would stay empty, and everybody would wait for the one who fills it.
    let made = @call(77, opened, 4096 + @load_shared(page + 48), 0)
    if made < 0 || @syscall(18, opened, head, 64, 0, 0, 0) != 64 { @stop(@place(@word("")), @word("shared.join cannot make its file of {4096 + @load_shared(page + 48)} bytes" + (if made < 0 { ": Linux error {-made}." } else { "." }))) }
}

// The end of the program. One of its workers is not the one that has joined.
fn @shared_part_with() {
    let page = @get(13)
    // unlink, when nobody else has it.
    if @load_shared(page + 1008) != 0 && @load_shared(page + 1008) == @call(39, 0, 0, 0) && @call(73, @load_shared(page + 1000), 6, 0) == 0 { @call(87, page + 1024, 0, 0) }
    @store_shared(page + 1008, 0)
}
