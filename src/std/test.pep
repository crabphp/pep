// What `pep test` runs around the tests of a program.
//
// Each test is a process of its own, one after the other. A mistake in one, even
// one that breaks its memory, is not there for the next.
//
// Words of the runtime: 10 how many tests there were, 11 how many passed, 29 a page that all processes of a test share.
// That has 0 whether http.setClient set who asks, 8 the port, 16 the length and 24 the bytes of the address, 64 one more than
// the number of the file with what the servers printed, or 0, 72 how many processes those have and from 80 on which,
// 4088 how many seconds test.setTime and test.forward have moved the clock.

// Such a program can also be the script of its file: test.run starts it once more, with this in the place of its name.
fn @script_name(): string { "the script of a test" }

fn @test_script(code: int) {
    let name = @script_name()
    let from = @load(@get(9) + 8)
    // It does not come back.
    if @load(@get(9)) > 0 && @find_byte(from, 0, name.len + 1) == name.len && @equal(from, @word(name) + 16, name.len) == 1 { @invoke_code(code, 0, 0, 0) }
}

fn @test_run(code: int, name: string) {
    @flush()
    let place = @scratch(8)
    @store(place, 0)
    // prctl: what a test leaves behind becomes a child of this process, to wait for below.
    @syscall(157, 36, 1, 0, 0, 0, 0)
    // BESIDE: @syscall(157, 1, 9, 0, 0, 0, 0)
    let page = @syscall(9, 0, 4096, 3, 33, -1, 0)
    if page < 0 { @no_memory() }
    @set(29, page)
    let runner = @syscall(39, 0, 0, 0, 0, 0, 0)
    // Who started this program may have had some of its own, before it became this one.
    let before = @test_children()
    // fork
    let child = @syscall(57, 0, 0, 0, 0, 0, 0)
    if child == 0 {
        // Linux kills the test with this process, however that ends, and its servers with the test.
        @syscall(157, 1, 9, 0, 0, 0, 0)
        if @syscall(110, 0, 0, 0, 0, 0, 0) != runner { @syscall(231, 1, 0, 0, 0, 0, 0) }
        @guarded(code, 0)
        // Only a mistake comes back here, and has said what it was.
        @test_failed()
    }
    @set(10, @get(10) + 1)
    if child < 0 {
        print("FAILED  {name}: Linux gives no more processes")
        return
    }
    // wait4, again when a signal came in between.
    while @syscall(61, child, place, 0, 0, 0, 0) == -4 { }
    let status = @load(place) % 65536
    // Linux has killed its servers. Only when they are gone, and their ports free, comes the next test.
    for i in 0..@load(page + 72) {
        while @syscall(61, @load(page + 80 + i * 8), 0, 0, 0, 0, 0) == -4 { }
    }
    // Nor may anything else be left that the test has started, or what that has started.
    while true {
        let left = @test_children().find(fn(id) { !before.contains(id) }) ?? break
        @end_now(left.toInt() ?? 0)
    }
    // munmap
    @syscall(11, page, 4096, 0, 0, 0, 0)
    if status == 0 {
        @set(11, @get(11) + 1)
        print("ok      {name}")
    } else {
        print("FAILED  {name}" + if status % 128 != 0 { ": ended by signal {status % 128}" } else { "" })
    }
}

// How many seconds the clock of this test is ahead of the real one. The script that test.run starts has it from its environment.
fn @test_moved(): int {
    if @get(29) != 0 { return @load(@get(29) + 4088) }
    let mark = @get(0)
    let name = @word("PEP_TEST_MOVED=") + 16
    var at = @get(9) + 16 + @load(@get(9)) * 8
    var moved = 0
    while @load(at) != 0 {
        let from = @load(at)
        if @find_byte(from, 0, 15) == 15 && @equal(from, name, 15) == 1 {
            let number = @to_int(@copied_text(from + 15, @find_byte(from + 15, 0, 20)))
            if number != 0 { moved = @load(number) }
        }
        at += 8
    }
    @set(0, mark)
    moved
}

// The numbers of the processes whose parent this one is. None when Linux does not say.
fn @test_children(): list<string> {
    let path = "/proc/thread-self/children"
    let place = @scratch(path.len + 1)
    @copy(place, @word(path) + 16, path.len)
    @store_byte(place + path.len, 0)
    let opened = @syscall(2, place, 524288, 0, 0, 0, 0)
    if opened < 0 { return [] }
    let room = @scratch(65536)
    var length = 0
    while length < 65536 {
        let count = @syscall(0, opened, room + length, 65536 - length, 0, 0, 0)
        if count <= 0 { break }
        length += count
    }
    @syscall(3, opened, 0, 0, 0, 0, 0)
    let text: string = @value(@copied_text(room, length))
    text.split(" ").filter(fn(id) { id != "" })
}

// kill, and wait4 until it is gone.
fn @end_now(id: int) {
    @syscall(62, id, 9, 0, 0, 0, 0)
    while @syscall(61, id, 0, 0, 0, 0, 0) == -4 { }
}

// Shows what the servers of a test that failed have printed, after they wrote all of it.
fn @test_servers() {
    let page = @get(29)
    for i in 0..@load(page + 72) { @end_process(@load(page + 80 + i * 8)) }
    if @load(page + 64) < 1 { return }
    let room = @scratch(65536)
    var from = 0
    while true {
        // pread64
        let count = @syscall(17, @load(page + 64) - 1, room, 65536, from, 0, 0)
        if count < 1 { return }
        if from == 0 { @syscall(1, 2, @word("The server printed:\n") + 16, 20, 0, 0, 0) }
        @syscall(1, 2, room, count, 0, 0, 0)
        from += count
    }
}

// What went wrong, for a test that still has something deferred to run.
fn @test_says(place: int, text: string) {
    // What was printed before comes out before it.
    @flush()
    let where: string = @value(place)
    let line = where + text + "\n"
    @syscall(1, 2, @word(line) + 16, line.len, 0, 0, 0)
}

// The end of a test that failed.
fn @test_failed() {
    @flush()
    @test_servers()
    @syscall(231, 1, 0, 0, 0, 0, 0)
}

// The last step of each test.
fn @test_passed() { // ASYNC: @async_finish()
    @flush()
    @syscall(231, 0, 0, 0, 0, 0, 0)
}

fn @test_end() {
    if @get(10) == 0 {
        print("There are no tests in this file. Write one: test \"adds\" \{ assert 1 + 1 == 2 \}")
    } else {
        print("{@get(11)} of {@get(10)} tests passed")
    }
    // Nothing tested is nothing proven.
    if @get(11) != @get(10) || @get(10) == 0 {
        @flush()
        @syscall(231, 1, 0, 0, 0, 0, 0)
    }
}
