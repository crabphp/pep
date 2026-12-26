// The clock of a test. A program gets this file when it names something of it.
//
// How many seconds it is ahead of the real one is at 4088 of the page that all processes of a test share: see test.pep. So the
// servers of the test follow it, and the next test starts with the real one. A script that a test starts gets it in PEP_TEST_MOVED.

// From here on time.now() is this moment, and goes on from it.
fn test.setTime(seconds: int) {
    // Up to the end of the year 9999.
    if seconds < 0 || seconds > 253402300799 { @stop(@place(@word("")), @word("`test.setTime` takes a moment like that of `time.now()`, from 0 to 253402300799. This is {seconds}.")) }
    @test_move(seconds - @time_of(0) / 1000, "setTime")
}

// So many seconds pass at once.
fn test.forward(seconds: int) {
    if seconds < 0 || seconds > 253402300799 { @stop(@place(@word("")), @word("`test.forward` takes the seconds that pass, 0 or more. This is {seconds}. `test.setTime` can also go back.")) }
    @test_move(@test_moved() + seconds, "forward")
}

fn @test_move(seconds: int, name: string) {
    if @get(29) == 0 { @stop(@place(@word("")), @word("`test.{name}` works only in a test. Elsewhere the time is what it is.")) }
    if @time_of(0) / 1000 + seconds > 253402300799 { @stop(@place(@word("")), @word("`test.{name}` cannot go beyond the year 9999.")) }
    @store(@get(29) + 4088, seconds)
}
