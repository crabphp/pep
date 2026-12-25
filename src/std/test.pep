// What `pep test` runs around the tests of a program.
//
// Each test is a process of its own, one after the other. A mistake in one, even
// one that breaks its memory, is not there for the next.
//
// Words of the runtime: 10 how many tests there were, 11 how many passed.

fn @test_run(code: int, name: string) {
    @flush()
    let place = @scratch(8)
    @store(place, 0)
    // fork
    let child = @syscall(57, 0, 0, 0, 0, 0, 0)
    if child == 0 {
        @guarded(code, 0)
        // Only a mistake comes back here, and has said what it was.
        @flush()
        @syscall(231, 1, 0, 0, 0, 0, 0)
    }
    @set(10, @get(10) + 1)
    if child < 0 {
        print("FAILED  {name}: Linux gives no more processes")
        return
    }
    // wait4, again when a signal came in between.
    while @syscall(61, child, place, 0, 0, 0, 0) == -4 { }
    let status = @load(place) % 65536
    if status == 0 {
        @set(11, @get(11) + 1)
        print("ok      {name}")
    } else {
        print("FAILED  {name}" + if status % 128 != 0 { ": ended by signal {status % 128}" } else { "" })
    }
}

// The last step of each test.
fn @test_passed() {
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
