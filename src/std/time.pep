// Time is an `int`: the seconds since the start of 1970, in UTC. Differences are
// then plain sums, and only what people read needs a date.

// `weekday` is 1 for Monday to 7 for Sunday. time.from does not look at it.
struct time.Date { year: int, month: int = 1, day: int = 1, hour: int = 0, minute: int = 0, second: int = 0, weekday: int = 0 }

// A test can move it: see clock.pep.
fn time.now(): int {
    // TEST: if @test_moved() != 0 { return @time_of(0) / 1000 + @test_moved() }
    @time_of(0) / 1000
}

// For how long something took: it only goes forward, and starts anywhere.
fn time.milliseconds(): int { @time_of(1) }

// The same in thousandths of that, for what is over in less.
fn time.microseconds(): int { @time_nanoseconds(1) / 1000 }

// Goes on after so many seconds, never before, but for a task that has asked whether the program should stop: see stopping.pep. In a server the other requests go on meanwhile.
fn time.sleep(seconds: float) {
    // `nan` is not in between either.
    if !(seconds >= 0 && seconds <= 86400) { @stop(@place(@word("")), @word("time.sleep takes 0 to 86400 seconds, which is a day. This was {seconds}.")) }
    let nanoseconds = (seconds * 1000000000).toInt() // STOPPING: if @stopping_is_new() { return }
    let mark = @get(0)
    let time = @scratch(32)
    @fill(time, 0, 16)
    @store(time + 16, nanoseconds / 1000000000)
    @store(time + 24, nanoseconds % 1000000000)
    if @get(46) == @get(45) {
        // What was printed is there meanwhile.
        @flush() // STOPPING: if @stopping_sleep(time + 16) { @fill(time + 16, 0, 16) }
        // nanosleep, which writes what is left when a signal comes in between.
        while @call(35, time + 16, time + 16, 0) == -4 { }
    } else if nanoseconds == 0 {
        // A timer with 0 would never end.
        @task_turn()
    } else {
        @time_wait(time, nanoseconds)
    }
    @set(0, mark) // ATTEMPT: @limit_look()
}

// The loop of the server looks at the clock once a second. What is more exact is a file of Linux that can be read
// when the time is over.
fn @time_wait(time: int, nanoseconds: int) {
    // timerfd_create: the clock that only goes forward, not blocking, closed in programs that this one starts.
    let timer = @call(283, 1, 526336, 0)
    if timer < 0 || timer > 65535 {
        if timer > 0 { @call(3, timer, 0, 0) }
        // No files left: then up to two seconds too long. // ATTEMPT: @limit_here()
        @task_wait((nanoseconds + 999999999) / 1000000000)
        return
    }
    @watch(timer)
    // timerfd_settime, and then read. That works only when it is over, and not when something woke this task for nothing.
    @syscall(286, timer, 0, time, 0, 0, 0) // STREAM MYSQL: @stream_lend()
    // Whoever has not asked about stopping is woken too, and sleeps on.
    // STOPPING: @store(@get(46) + 376, 1)
    while @call(0, timer, time, 8) != 8 { // STOPPING: if @stopping_is_new() { break } // ATTEMPT: if @limit_is_over() { break }
        // ATTEMPT: @limit_here()
        @wait_for(timer, 0, 86400)
    }
    // STOPPING: @store(@get(46) + 376, 0)
    @unwatch(timer)
    @call(3, timer, 0, 0)
}

fn @time_of(clock: int): int { @time_nanoseconds(clock) / 1000000 }

fn @time_nanoseconds(clock: int): int {
    // Who asks for a number has no mark of its own (Memory::removeMarks), so the place goes back here.
    let mark = @get(0)
    let place = @scratch(16)
    // clock_gettime
    @syscall(228, clock, place, 0, 0, 0, 0)
    let now = @load(place) * 1000000000 + @load(place + 8)
    @set(0, mark)
    now
}

fn time.date(seconds: int): time.Date {
    // Rounded down, also before 1970.
    let second = (seconds % 86400 + 86400) % 86400
    // Not `(seconds - second) / 86400`, which the earliest second of all does not fit in.
    let days = seconds / 86400 - if seconds % 86400 < 0 { 1 } else { 0 }
    // In years that start in March, so that the day that comes and goes is the last one. 400 of them have 146097 days.
    let all = days + 719468
    let inEra = (all % 146097 + 146097) % 146097
    let era = (all - inEra) / 146097
    let year = (inEra - inEra / 1460 + inEra / 36524 - inEra / 146096) / 365
    let inYear = inEra - (365 * year + year / 4 - year / 100)
    let month = (5 * inYear + 2) / 153
    time.Date {
        year: year + era * 400 + if month >= 10 { 1 } else { 0 }
        month: if month < 10 { month + 3 } else { month - 9 }
        day: inYear - (153 * month + 2) / 5 + 1
        hour: second / 3600
        minute: second / 60 % 60
        second: second % 60
        weekday: ((days + 3) % 7 + 7) % 7 + 1
    }
}

// What is too much goes on in the next: the 32nd of a month, or month 13.
fn time.from(date: time.Date): int {
    let months = date.year * 12 + date.month - 1
    let month = (months % 12 + 12) % 12
    let year = (months - month) / 12 - if month < 2 { 1 } else { 0 }
    let inEra = (year % 400 + 400) % 400
    let era = (year - inEra) / 400
    let inYear = (153 * ((month + 10) % 12) + 2) / 5
    let days = era * 146097 + inEra * 365 + inEra / 4 - inEra / 100 + inYear - 719468 + date.day - 1
    days * 86400 + date.hour * 3600 + date.minute * 60 + date.second
}

// "2026-12-25 05:06:07", as a `datetime` in MySQL.
fn time.text(seconds: int): string { @time_text(seconds, " ", "") }

// "2026-12-25T05:06:07Z", as in most JSON.
fn time.iso(seconds: int): string { @time_text(seconds, "T", "Z") }

fn @time_text(seconds: int, between: string, end: string): string {
    let date = time.date(seconds)
    let year = if date.year < 0 { "{date.year}" } else { @time_digits(date.year / 100) + @time_digits(date.year % 100) }
    let day = year + "-" + @time_digits(date.month) + "-" + @time_digits(date.day)
    day + between + @time_digits(date.hour) + ":" + @time_digits(date.minute) + ":" + @time_digits(date.second) + end
}

fn @time_digits(number: int): string { if number < 10 { "0{number}" } else { "{number}" } }

// Both of those, also without seconds or without a time of day, with parts of a
// second (which are left out), and with a zone such as `+07:00`. `none` when it
// is something else, or a day that does not exist.
fn time.read(text: string): int? {
    let from = @word(text) + 16
    let size = text.len
    if size < 10 || @load_byte(from + 4) != 45 || @load_byte(from + 7) != 45 { return none }
    let year = @time_number(from, 4)
    let month = @time_number(from + 5, 2)
    let day = @time_number(from + 8, 2)
    if year < 0 || month < 1 || month > 12 || day < 1 { return none }
    let start = time.from(time.Date { year: year, month: month, day: day })
    if time.date(start).day != day || day > 31 { return none }
    if size == 10 { return start }
    if size < 16 || (@load_byte(from + 10) != 32 && @load_byte(from + 10) != 84) || @load_byte(from + 13) != 58 { return none }
    let hour = @time_number(from + 11, 2)
    let minute = @time_number(from + 14, 2)
    if hour < 0 || hour > 23 || minute < 0 || minute > 59 { return none }
    let mut second = 0
    let mut at = 16
    if at < size && @load_byte(from + at) == 58 {
        if size < 19 { return none }
        second = @time_number(from + 17, 2)
        if second < 0 || second > 59 { return none }
        at = 19
        if at < size && @load_byte(from + at) == 46 {
            at += 1
            let first = at
            while at < size && @load_byte(from + at) >= 48 && @load_byte(from + at) <= 57 { at += 1 }
            if at == first { return none }
        }
    }
    let result = start + hour * 3600 + minute * 60 + second
    if at == size || (at + 1 == size && @load_byte(from + at) == 90) { return result }
    let sign = @load_byte(from + at)
    if size != at + 6 || (sign != 43 && sign != 45) || @load_byte(from + at + 3) != 58 { return none }
    let hours = @time_number(from + at + 1, 2)
    let minutes = @time_number(from + at + 4, 2)
    if hours < 0 || hours > 23 || minutes < 0 || minutes > 59 { return none }
    let away = hours * 3600 + minutes * 60
    if sign == 43 { result - away } else { result + away }
}

// -1 when one of them is no digit.
fn @time_number(from: int, count: int): int {
    let mut number = 0
    for i in 0..count {
        let digit = @load_byte(from + i) - 48
        if digit < 0 || digit > 9 { return -1 }
        number = number * 10 + digit
    }
    number
}
