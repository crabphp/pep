// Time zones, from the files that Linux has of them: TZif of version 2 and later, see RFC 9636. A program gets this file when it
// names something of it.
//
// What is known of a zone is kept until the program ends, in memory of its own: where the next one of its row is (0), how many
// changes the file has (8), the offset before the first of them (16), and at 24, 32 and 40 the rule for all that comes after the
// last one: whether the clocks change every year, the usual offset and the other one. At 48 and at 88 are the days on which the other
// one begins and ends: how the day is written, up to three numbers, and the seconds after its midnight. At 128 is the name as a text,
// and at 136 the changes, each a moment and the offset from then on. An offset is what the clocks are ahead of UTC, in seconds.
//
// Word 2 of the runtime has the 64 rows, or 0. Word 61 is where a rule is read next.

// `problem` says why, such as "there is no such zone in /usr/share/zoneinfo".
error time.NoZone { zone: string, problem: string }

// A date more than 292 billion years from 1970, near which an int ends.
error time.NoMoment { date: time.Date }

// When a clock shows some time. Once is the usual. Twice is when clocks went back in between. Never is when they go forward over it, at `moment`, and `shows` is what they show then.
enum time.Local {
    Once { moment: int }
    Twice { first: int, second: int }
    Never { moment: int, shows: time.Date }
}

// How many seconds the clocks there are ahead of UTC at this moment.
fn time.offset(zone: string, moment: int): int fails time.NoZone { @zone_offset(@zone_find(zone)?, moment) }

// When the clocks there show this.
fn time.local(zone: string, date: time.Date): time.Local fails time.NoZone, time.NoMoment {
    let z = @zone_find(zone)?
    let local = @zone_from(date)
    if local == int.min { fail time.NoMoment { date: date } }
    @zone_local(z, local)
}

// The same for who wants one moment in any case: the first of two, and when there is none the one at which the clocks go forward.
fn time.fromLocal(zone: string, date: time.Date): int fails time.NoZone, time.NoMoment {
    match time.local(zone, date)? {
        Once { moment } -> moment
        Twice { first } -> first
        Never { moment } -> moment
    }
}

// As time.from, for a date that can have come from anybody: int.min when it is too far away, and nothing on the way is too large. Each
// field gives its whole 400 years, which all have the same seconds, and only the rest of it goes through the calendar.
fn @zone_from(date: time.Date): int {
    let eras = date.year / 400 + date.month / 4800 + date.day / 146097 + date.hour / 3506328 + date.minute / 210379680 + date.second / 12622780800
    if eras > 730000010 || eras < -730000010 { return int.min }
    let rest = time.from(time.Date { year: date.year % 400, month: date.month % 4800, day: date.day % 146097, hour: date.hour % 3506328, minute: date.minute % 210379680, second: date.second % 12622780800 })
    let local = eras * 12622780800 + rest
    // 292 billion years. Every sum with it below stays inside of an int.
    if local > 9214629984000000000 || local < -9214629984000000000 { int.min } else { local }
}

// `local` is what the clocks show, as if it was in UTC.
fn @zone_local(z: int, local: int): time.Local {
    // No offset is more than 26 hours. So the moment is in between, and each stretch with one offset is asked for its own.
    let mut from = local - 93600
    let mut offset = @zone_offset(z, from)
    let mut found = 0
    let mut first = 0
    let mut gap = 0
    let mut isGap = false
    while true {
        let next = @zone_next(z, from)
        let moment = local - offset
        if moment >= from && moment < next {
            if found == 1 { return time.Local.Twice { first: first, second: moment } }
            found = 1
            first = moment
        }
        if next > local + 93600 { break }
        let after = @zone_offset(z, next)
        if !isGap && next + offset <= local && local < next + after {
            isGap = true
            gap = next
        }
        from = next
        offset = after
    }
    if found == 1 { return time.Local.Once { moment: first } }
    time.Local.Never { moment: gap, shows: time.date(gap + @zone_offset(z, gap)) }
}

fn @zone_find(zone: string): int fails time.NoZone { @zone_in("/usr/share/zoneinfo", zone)? }

// The tests have a folder of their own.
fn @zone_in(folder: string, zone: string): int fails time.NoZone {
    if @get(2) == 0 { @set(2, @map_memory(512)) }
    let name = @word(zone)
    let row = @get(2) + @and(@map_hash(name, 1), 63) * 8
    let mut z = @load(row)
    while z != 0 {
        let known: string = @value(@load(z + 128))
        if known == zone { return z }
        z = @load(z)
    }
    let problem = @zone_read(folder, zone)
    // Only what is there is kept: names can come from anybody.
    if problem != "" { fail time.NoZone { zone: zone, problem: problem } }
    z = @get(61)
    @store(z, @load(row))
    @store(row, z)
    z
}

// Leaves the zone in word 61, or says what is wrong.
fn @zone_read(folder: string, zone: string): string {
    let name = @word(zone)
    if zone == "UTC" {
        @zone_new(name, 0)
        return ""
    }
    if !@zone_is_name(name) { return "this is no name of a zone, such as Europe/Amsterdam" }
    let path = @word("{folder}/{zone}" + [0].fromBytes())
    // The largest one has 4 KB. Nothing takes memory while the file is open.
    let data = @scratch(65536)
    let size = @zone_bytes(path + 16, data)
    if size >= 0 { return if @zone_parse(name, data, size) { "" } else { "its file in {folder} is broken, or of a kind that is not read" } }
    // No such file, something in the path is no folder, it is a folder itself, the name is too long
    if size != -2 && size != -20 && size != -21 && size != -36 { return "its file in {folder} cannot be read, as Linux says no with the number {-size}" }
    if @zone_is_there(@word(folder + [0].fromBytes()) + 16) { "there is no such zone in {folder}" } else { "there is no {folder} on this machine, which the package tzdata brings" }
}

// The two functions with calls of Linux, whose numbers are those of x86-64. How much was read, or below 0 what went wrong.
fn @zone_bytes(path: int, to: int): int {
    // open: to read, not waiting for a pipe, and closed when another program starts.
    let opened = @syscall(2, path, 526336, 0, 0, 0, 0)
    if opened < 0 { return opened }
    // fstat, whose word at 24 has the kind of the file. Only a usual one is read: of any other nothing is, but a folder is no zone.
    let problem = @syscall(5, opened, to, 0, 0, 0, 0)
    let kind = @and(@load(to + 24), 61440)
    let isFile = problem == 0 && kind == 32768
    let mut size = if problem < 0 { problem } else if kind == 16384 { -21 } else { 0 }
    while isFile && size < 65536 {
        // read
        let count = @syscall(0, opened, to + size, 65536 - size, 0, 0, 0)
        if count == -4 { continue }
        if count < 0 { size = count }
        if count <= 0 { break }
        size += count
    }
    // close
    @syscall(3, opened, 0, 0, 0, 0, 0)
    size
}

// access
fn @zone_is_there(path: int): bool { @syscall(21, path, 0, 0, 0, 0, 0) == 0 }

// Letters, digits, `_`, `-` and `+`, with a `/` only between two of them. `posix` and `right` have all zones again, and those of
// `right` count leap seconds, which a moment in Pep does not.
fn @zone_is_name(name: int): bool {
    let length = @load(name + 8)
    let mut last = 47
    for i in 0..length {
        let byte = @load_byte(name + 16 + i)
        let isPart = (byte >= 97 && byte <= 122) || (byte >= 65 && byte <= 90) || (byte >= 48 && byte <= 57) || byte == 95 || byte == 45 || byte == 43
        if !isPart && (byte != 47 || last == 47) { return false }
        last = byte
    }
    let text: string = @value(name)
    last != 47 && !text.startsWith("posix/") && !text.startsWith("right/")
}

// All zero but for its name, which is UTC.
fn @zone_new(name: int, changes: int): int {
    let length = @load(name + 8)
    let z = @map_memory(136 + changes * 16 + 16 + length)
    let text = z + 136 + changes * 16
    @store(z + 8, changes)
    @store(z + 128, text)
    @store(text + 8, length)
    @copy(text + 16, name + 16, length)
    @set(61, z)
    z
}

// Each number in the file is checked before it is used. The memory for the zone is only taken when all else is right.
fn @zone_parse(name: int, data: int, size: int): bool {
    // The first half is for programs with 4 bytes for a moment. The second has 8.
    let old = @zone_size(data, 0, size, 4)
    if old < 0 { return false }
    let all = @zone_size(data, old, size, 8)
    if all < 0 { return false }
    let head = data + old
    let changes = @zone_number(head + 32)
    let count = @zone_number(head + 36)
    let moments = head + 44
    let kinds = moments + changes * 8
    let types = kinds + changes
    // Leap seconds
    if count == 0 || @zone_number(head + 28) != 0 { return false }
    for i in 0..count {
        let offset = @zone_signed(types + i * 6)
        if offset <= -93600 || offset >= 93600 { return false }
    }
    for i in 0..changes {
        if @load_byte(kinds + i) >= count { return false }
        if i > 0 && @zone_moment(moments + i * 8) <= @zone_moment(moments + i * 8 - 8) { return false }
    }
    // The rule is a line of its own at the end, so a file that was cut off has none.
    let rule = data + all
    let length = data + size - rule
    if length < 2 || @load_byte(rule) != 10 || @find_byte(rule + 1, 10, length - 1) != length - 2 { return false }
    let place = @scratch(136)
    @fill(place, 0, 136)
    if length == 2 {
        // Nothing is said, so it stays as it was.
        @store(place + 32, @zone_signed(types + if changes == 0 { 0 } else { @load_byte(kinds + changes - 1) * 6 }))
    } else {
        @set(61, rule + 1)
        if !@zone_rule(place) || @load_byte(@get(61)) != 10 { return false }
    }
    let z = @zone_new(name, changes)
    @store(z + 16, @zone_signed(types))
    @copy(z + 24, place + 24, 104)
    for i in 0..changes {
        @store(z + 136 + i * 16, @zone_moment(moments + i * 8))
        @store(z + 144 + i * 16, @zone_signed(types + @load_byte(kinds + i) * 6))
    }
    true
}

// Where the half of the file ends that starts at `at`, or -1 when it does not fit.
fn @zone_size(data: int, at: int, size: int, bytes: int): int {
    let head = data + at
    // "TZif", and the version as a digit.
    if at + 44 > size || @zone_number(head) != 1415211366 || @load_byte(head + 4) < 50 { return -1 }
    let changes = @zone_number(head + 32)
    let end = at + 44 + changes * (bytes + 1) + @zone_number(head + 36) * 6 + @zone_number(head + 40) + @zone_number(head + 28) * (bytes + 4) + @zone_number(head + 20) + @zone_number(head + 24)
    if end > size { -1 } else { end }
}

// 4 bytes, the highest first.
fn @zone_number(at: int): int { @load_byte(at) * 16777216 + @load_byte(at + 1) * 65536 + @load_byte(at + 2) * 256 + @load_byte(at + 3) }

fn @zone_signed(at: int): int {
    let number = @zone_number(at)
    if number >= 2147483648 { number - 4294967296 } else { number }
}

fn @zone_moment(at: int): int { @zone_signed(at) * 4294967296 + @zone_number(at + 4) }

// "CET-1CEST,M3.5.0,M10.5.0/3", as in POSIX: west is above 0 there. What reads a part of it leaves word 61 behind that. None goes
// beyond the end of the line, as that is no byte that any of them takes.
fn @zone_rule(z: int): bool {
    if !@zone_letters() { return false }
    let usual = @zone_seconds(24)
    if usual == 1000000 { return false }
    @store(z + 32, -usual)
    if @load_byte(@get(61)) == 10 { return true }
    @store(z + 24, 1)
    if !@zone_letters() { return false }
    let mut other = usual - 3600
    if @load_byte(@get(61)) != 44 { other = @zone_seconds(24) }
    if other == 1000000 { return false }
    @store(z + 40, -other)
    @zone_day(z + 48) && @zone_day(z + 88)
}

// Takes this byte, when it is the next.
fn @zone_takes(byte: int): bool {
    if @load_byte(@get(61)) != byte { return false }
    @set(61, @get(61) + 1)
    true
}

// `CET` or `<+03>`
fn @zone_letters(): bool {
    let isOpen = @zone_takes(60)
    let from = @get(61)
    let mut at = from
    while true {
        let byte = @load_byte(at)
        let isLetter = (byte >= 97 && byte <= 122) || (byte >= 65 && byte <= 90)
        if !isLetter && !(isOpen && ((byte >= 48 && byte <= 57) || byte == 43 || byte == 45)) { break }
        at += 1
    }
    @set(61, at)
    at > from && (!isOpen || @zone_takes(62))
}

// Up to three digits, or -1.
fn @zone_digits(): int {
    let at = @get(61)
    let mut number = 0
    let mut count = 0
    while count < 3 && @load_byte(at + count) >= 48 && @load_byte(at + count) <= 57 {
        number = number * 10 + @load_byte(at + count) - 48
        count += 1
    }
    @set(61, at + count)
    if count == 0 { -1 } else { number }
}

// "-1", "5:30" or "+24:00:00" in seconds, or 1000000.
fn @zone_seconds(most: int): int {
    let isBelow = @zone_takes(45)
    if !isBelow { @zone_takes(43) }
    let hours = @zone_digits()
    if hours < 0 || hours > most { return 1000000 }
    let mut all = hours * 3600
    let mut worth = 60
    while worth > 0 && @zone_takes(58) {
        let number = @zone_digits()
        if number < 0 || number > 59 { return 1000000 }
        all += number * worth
        worth /= 60
    }
    if isBelow { -all } else { all }
}

// ",M10.5.0/3" is the last Sunday of October, where 0 is Sunday and 5 the last week. ",J60" is the first of March in every year, and
// ",59" the day after 59 others. The time is 2 o'clock when none is given.
fn @zone_day(place: int): bool {
    if !@zone_takes(44) { return false }
    if @zone_takes(77) {
        let month = @zone_digits()
        if month < 1 || month > 12 || !@zone_takes(46) { return false }
        let week = @zone_digits()
        if week < 1 || week > 5 || !@zone_takes(46) { return false }
        let weekday = @zone_digits()
        if weekday < 0 || weekday > 6 { return false }
        @store(place + 8, month)
        @store(place + 16, week)
        @store(place + 24, weekday)
    } else {
        let isWithout = @zone_takes(74)
        let day = @zone_digits()
        if day > 365 || day < if isWithout { 1 } else { 0 } { return false }
        @store(place, if isWithout { 1 } else { 2 })
        @store(place + 8, day)
    }
    let seconds = if @zone_takes(47) { @zone_seconds(167) } else { 7200 }
    @store(place + 32, seconds)
    seconds != 1000000
}

// When that is in this year, as if the clocks showed UTC.
fn @zone_begin(place: int, year: int): int {
    let kind = @load(place)
    let first = @load(place + 8)
    let mut day = 0
    if kind == 0 {
        day = time.from(time.Date { year: year, month: first }) / 86400
        let end = time.from(time.Date { year: year, month: first + 1 }) / 86400
        // The first day of 1970 was a Thursday.
        let weekday = ((day + 4) % 7 + 7) % 7
        day += (@load(place + 24) - weekday + 7) % 7 + (@load(place + 16) - 1) * 7
        // There may be no fifth one.
        if day >= end { day -= 7 }
    } else if kind == 1 && first > 59 {
        day = time.from(time.Date { year: year, month: 3, day: first - 59 }) / 86400
    } else {
        day = time.from(time.Date { year: year, day: first + kind - 1 }) / 86400
    }
    day * 86400 + @load(place + 32)
}

// The calendar is the same again after 400 years, so any moment has one near 1970 for which the rule says the same.
fn @zone_near(moment: int): int { moment % 12622780800 }

fn @zone_offset(z: int, moment: int): int {
    let changes = @load(z + 8)
    let from = z + 136
    if changes == 0 || moment >= @load(from + changes * 16 - 16) { return @zone_by_rule(z, @zone_near(moment)) }
    if moment < @load(from) { return @load(z + 16) }
    // The last one that is not after it.
    let mut low = 0
    let mut high = changes - 1
    while high - low > 1 {
        let middle = (low + high) / 2
        if @load(from + middle * 16) <= moment { low = middle } else { high = middle }
    }
    @load(from + low * 16 + 8)
}

fn @zone_by_rule(z: int, moment: int): int {
    let usual = @load(z + 32)
    if @load(z + 24) == 0 { return usual }
    let other = @load(z + 40)
    // The latest change that is not after it. One can be up to 8 days outside of its year, so those of the last year may all be still to
    // come. At the same moment a beginning counts: so it is written when the other offset never ends.
    let year = time.date(moment).year
    let mut last = int.min
    let mut offset = usual
    for y in year - 2..year + 2 {
        let ends = @zone_begin(z + 88, y) - other
        if ends <= moment && ends >= last {
            last = ends
            offset = usual
        }
        let begins = @zone_begin(z + 48, y) - usual
        if begins <= moment && begins >= last {
            last = begins
            offset = other
        }
    }
    offset
}

// The next moment at which there may be another offset, or the last of all.
fn @zone_next(z: int, moment: int): int {
    let changes = @load(z + 8)
    // The first one after it.
    let mut low = 0
    let mut high = changes
    while low < high {
        let middle = (low + high) / 2
        if @load(z + 136 + middle * 16) <= moment { low = middle + 1 } else { high = middle }
    }
    if low < changes { return @load(z + 136 + low * 16) }
    if @load(z + 24) == 0 { return int.max }
    let near = @zone_near(moment)
    let year = time.date(near).year
    let mut next = int.max
    // Those of the next year may all be over already, for the same reason, and those of the year after it never are.
    for y in year - 1..year + 3 {
        let begins = @zone_begin(z + 48, y) - @load(z + 32)
        if begins > near { next = next.min(begins) }
        let ends = @zone_begin(z + 88, y) - @load(z + 40)
        if ends > near { next = next.min(ends) }
    }
    next - near + moment
}
