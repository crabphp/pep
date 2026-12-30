// A client for MySQL.
//
// mysql.query, mysql.one and mysql.run are written by the compiler for the type
// that they give, in Lowering.php: they end in @mysql_query, @mysql_one and
// @mysql_run here, with the places and names of the fields as text.
//
// Every statement is prepared once for each connection and then only named, and
// values always travel apart from it. A task keeps the connection of its first
// query until it is over, so a transaction is a matter of `start transaction`.
//
// A database that is gone or a statement that is wrong is no failure to handle:
// it ends the request, as a mistake does, and says why to whoever runs it. Which of the two it was is in the task at 160: 1 when the database could
// not be reached, did not answer in time or was too busy, and 0 for all else. A server answers with 503 then: see @http_answer. When the first
// mistake was another one, there is a 2, and nothing changes it any more. program.mistake sets it in the same way, so all that looks at it stands
// behind CAUSE in a comment: that is for a program with either of the two.

// What mysql.run did: how many rows it changed, and the number of a new one.
struct mysql.Done { changed: int, id: int }

// mysql.one found nothing.
error mysql.NoRow

// mysql.run wanted to store something that may be there only once.
error mysql.Duplicate { problem: string }

// mysql://user:password@127.0.0.1:3306/shop, for all queries from here on.
// Each worker of a server opens up to so many connections, when it needs them.
fn mysql.use(address: string, connections: int = 10) {
    @mysql_called()
    if connections < 1 || connections > 1000 { @mysql_stop(@word("The connections of `mysql.use` are how many each worker opens at most, and can be 1 to 1000. This is {connections}.")) }
    @mysql_use(@word(address), connections)
}

// The connections of this worker now: how many are `open`, how many of these a request or a piece of work has, and how many there can be.
struct mysql.Connections { open: int, busy: int, most: int }

fn mysql.connections(): mysql.Connections {
    let d = @get(58)
    if d == 0 { return mysql.Connections { open: 0, busy: 0, most: 0 } }
    // Those of the process that this one was made from belong to that one.
    if @load(d + 56) != @get(59) { return mysql.Connections { open: 0, busy: 0, most: @load(d + 64) } }
    let mut free = 0
    let mut c = @load(d + 40)
    while c != 0 {
        free += 1
        c = @load(c + 56)
    }
    mysql.Connections { open: @load(d + 32), busy: @load(d + 32) - free, most: @load(d + 64) }
}

// A statement from a file, or with a name in it that is a setting. Whoever calls this answers for what is in the text:
// it is the only way to make a `mysql.Sql` of a `string`, and the checker allows it only in this file.
fn mysql.raw(text: string): mysql.Sql { text }

// The place of the call is in the task: others may call while this one waits.
fn @mysql_stop(problem: int) {
    let place = @load(@get(46) + 192)
    @stop(if place == 0 { @word("") } else { place }, problem)
}

fn @mysql_unavailable() { if @load(@get(46) + 160) == 0 { @store(@get(46) + 160, 1) } }

fn @mysql_called() { @store(@get(46) + 192, @get(60)) }

// About the database, in memory of its own: 0 the address as one number, 8 the
// user, 16 the password, 24 the name, 32 how many connections there are, 40 the
// first free one, 48 the first task that waits for one, 56 the process, 64 how many connections there can be.
fn @mysql_use(address: int, connections: int) {
    let from = address + 16
    let end = from + @load(address + 8)
    if end - from < 9 || @equal(from, @word("mysql://") + 16, 8) == 0 || end - from > 2000 { @mysql_wrong_address() }
    let slash = @find_byte(from + 8, 47, end - from - 8) + from + 8
    // The last @, as a password may have one.
    let mut at = slash
    while at > from + 8 && @load_byte(at - 1) != 64 { at -= 1 }
    if slash == end || at == from + 8 { @mysql_wrong_address() }
    let userEnd = @find_byte(from + 8, 58, at - from - 9) + from + 8
    let d = @map_memory(8192)
    let mut host = @copied_text(at, slash - at)
    if @find_byte(at, 58, slash - at) == slash - at { host = @join(host, @word(":3306")) }
    let place = @mysql_place(host)
    if place < 0 { @mysql_wrong_address() }
    @store(d, place)
    @store(d + 8, @mysql_part(d + 1024, from + 8, userEnd))
    @store(d + 16, @mysql_part(d + 3072, if userEnd == at - 1 { userEnd } else { userEnd + 1 }, at - 1))
    @store(d + 24, @mysql_part(d + 5120, slash + 1, end))
    @store(d + 56, @get(59))
    @store(d + 64, connections)
    @set(58, d)
}

fn @mysql_wrong_address() { @mysql_stop(@word("mysql.use needs an address like mysql://user:password@127.0.0.1:3306/shop")) }

// A text of its own, with %40 and the like as what they stand for.
fn @mysql_part(to: int, from: int, end: int): int {
    let mut at = from
    let mut length = 0
    while at < end {
        let mut byte = @load_byte(at)
        if byte == 37 && at + 2 < end + 0 {
            byte = @hex_two(at + 1)
            at += 2
        }
        @store_byte(to + 16 + length, byte)
        length += 1
        at += 1
    }
    @store(to + 8, length)
    to
}

// 127.0.0.1:3306 as one number, or -1.
fn @mysql_place(text: int): int {
    let from = text + 16
    let length = @load(text + 8)
    let colon = @find_byte(from, 58, length)
    let port = @mysql_number(from + colon + 1, length - colon - 1)
    if port < 1 || port > 65535 { return -1 }
    if colon == 9 && @equal(from, @word("localhost") + 16, 9) == 1 { return 2130706433 * 65536 + port }
    let mut ip = 0
    let mut at = 0
    for i in 0..4 {
        // Too few parts.
        if at > colon { return -1 }
        let part = if i == 3 { colon - at } else { @find_byte(from + at, 46, colon - at) }
        let number = @mysql_number(from + at, part)
        if number < 0 || number > 255 { return -1 }
        ip = ip * 256 + number
        at += part + 1
    }
    if at != colon + 1 { return -1 }
    ip * 65536 + port
}

fn @mysql_number(from: int, length: int): int {
    if length < 1 || length > 15 { return -1 }
    let mut number = 0
    for i in 0..length {
        let digit = @load_byte(from + i) - 48
        if digit < 0 || digit > 9 { return -1 }
        number = number * 10 + digit
    }
    number
}

// Connections
//
// A connection has memory of its own: 0 its file, 8 whether an answer is still
// on its way, 16 the number of the next packet, 24 what the server said about
// its state, 32 whether results end in an old way, 40 and 48 what of the input
// is not used yet, 56 the next free one, 64 how many statements it has and 72
// how much room they take, 80 the length of the last packet, 88 the database, 96
// nothing any more, 104 when a task gave it back, or
// 0 when it has no memory to give to Linux, 112 whether it is closed when its task is over: see async.pep, 120 what
// transaction.pep has open, 128 where the last packet ends, 136 see each.pep, 144 until when the rest of what is read now has to come, or 0 when
// nobody has waited for it yet, 152 the end of what came with which there is more time, 160 two words for the clock.
// Nothing that comes is believed: a length may be wrong, by a mistake of a proxy or because somebody else answers. What has one is looked at
// with @mysql_size, and after what has a fixed size comes a look whether the packet was that long. A few bytes behind its end belong to the
// connection in any case.
// From 1024 on are the statements, 32 bytes each: 0 the text, 8 its length, 16
// its number, 24 how many values it takes. From 12 KB on is what @mysql_read knows of the columns. From 64 KB on are texts that are not
// part of the program, from 1 MB on what is to be sent, and from 24 MB on what came.

fn @mysql_connection(): int {
    @mysql_called()
    // ATTEMPT: @limit_look()
    let task = @get(46)
    let own = @load(task + 168) // EACH: if own != 0 { @mysql_refuse_busy(own) }
    if own != 0 { return own }
    // ATTEMPT AGAIN: if @transaction_lends(task) {
    // ATTEMPT AGAIN: let taken = @transaction_take(task)
    // ATTEMPT AGAIN: @limit_look()
    // ATTEMPT AGAIN: return taken
    // ATTEMPT AGAIN: }
    let d = @get(58)
    if d == 0 { @mysql_stop(@word("There is no database yet. Say which one with mysql.use(\"mysql://user:password@127.0.0.1:3306/shop\")")) }
    if @load(d + 56) != @get(59) {
        // Those of the process that this one was made from belong to that one.
        @store(d + 56, @get(59))
        @store(d + 32, 0)
        @store(d + 40, 0)
        @store(d + 48, 0)
    }
    let mut c = 0
    while c == 0 {
        c = @load(d + 40)
        if c != 0 {
            @store(d + 40, @load(c + 56))
            if !@mysql_is_there(c) {
                @mysql_close(c)
                c = 0
            }
        } else if @load(d + 32) < @load(d + 64) || task == @get(45) {
            let mark = @get(0)
            c = @mysql_open(d)
            @release(mark)
        } else {
            c = @mysql_wait_for_one(d, task)
        }
    }
    @store(task + 168, c)
    @store(task + 112, @code(@mysql_end)) // EACH: @store(task + 112, @code(@mysql_over))
    @store(task + 120, c)
    // Getting it may have taken all the time, and then nothing is sent.
    // ATTEMPT: @limit_look()
    c
}

// A server closes a connection that did nothing for long, or when it starts again.
fn @mysql_is_there(c: int): bool {
    // recvfrom: looks without taking, and without waiting. Always: Linux may have said the end together with the last answer, to a task that then read only the answer.
    @syscall(45, @load(c), c + 25165824, 1, 66, 0, 0) == -11
}

fn @mysql_wait_for_one(d: int, task: int): int {
    // At the end of the row.
    let mut last = d + 48
    while @load(last) != 0 { last = @load(last) + 176 }
    @store(task + 176, 0)
    @store(last, task)
    // ATTEMPT: @limit_here()
    if @task_wait(10) == 1 { return @load(task + 184) }
    let mut before = d + 48
    while @load(before) != 0 && @load(before) != task { before = @load(before) + 176 }
    if @load(before) == task { @store(before, @load(task + 176)) }
    // ATTEMPT: @limit_look()
    @mysql_unavailable()
    let most = @load(d + 64)
    let busy = if most == 1 { "The only one of this worker is busy." } else { "All {most} of this worker are busy." }
    @mysql_stop(@word("No connection to the database was free for 10 seconds. {busy}"))
    0
}

// At the end of a task, also when a mistake ended it.
fn @mysql_end(c: int) {
    let task = @get(46) // AGAIN: @store(task + 384, 0)
    if @load(task + 168) != c { return }
    @store(task + 168, 0)
    if @load(c + 8) == 1 {
        @mysql_close(c)
        return
    }
    if @load(c + 216) == 1 {
        // Something may be left on it, or autocommit is off. Closing takes all of it away, also another database after a `use`.
        @mysql_close(c)
        return
    }
    if @load(c + 24) % 2 == 1 {
        // A transaction that nobody ended.
        @store(task + 192, @word("At the end of a request: "))
        @mysql_command(c, 3, @word("rollback"))
        // It may say that it has gone, as after a long time without a question. Then the transaction has gone too.
        if @load_byte(@mysql_packet(c)) != 0 {
            @mysql_close(c)
            return
        }
        @store(c + 24, 0)
        @store(c + 8, 0)
    }
    // ATTEMPT: if @load(c + 112) == 1 {
    // ATTEMPT: @mysql_close(c)
    // ATTEMPT: return
    // ATTEMPT: }
    let d = @load(c + 88) // AGAIN: @store(c + 120, 0)
    let next = @load(d + 48)
    if next == 0 {
        @store(c + 104, @get(56))
        @set(12, @code(@mysql_rest))
        @store(c + 56, @load(d + 40))
        @store(d + 40, c)
    } else {
        @store(d + 48, @load(next + 176))
        @store(next + 184, c)
        @task_ready(next)
    }
}

// A free connection that nobody has used for 3 seconds: what was sent and what came goes back to Linux.
// The server calls this once a second.
fn @mysql_rest(now: int) {
    let d = @get(58)
    if d == 0 || @load(d + 56) != @get(59) { return }
    let mut c = @load(d + 40)
    while c != 0 {
        if @load(c + 104) != 0 && @load(c + 104) + 3 < now {
            @forget(c + 1048576, 66060288)
            @store(c + 104, 0)
        }
        c = @load(c + 56)
    }
}

fn @mysql_close(c: int) {
    let d = @load(c + 88)
    let task = @get(46)
    if @load(task + 168) == c { @store(task + 168, 0) }
    @unwatch(@load(c))
    @call(3, @load(c), 0, 0)
    @call(11, c, 67108864, 0)
    @store(d + 32, @load(d + 32) - 1)
    // Its place is free for one that waits, which then opens its own.
    let next = @load(d + 48)
    if next != 0 {
        @store(d + 48, @load(next + 176))
        @store(next + 184, 0)
        @task_ready(next)
    }
}

// Not to be used again: nobody knows what is still on its way.
fn @mysql_lost(c: int, problem: int) {
    @mysql_close(c)
    @mysql_stop(problem)
}

// The same, when it is not there or too busy.
fn @mysql_away(c: int, problem: int) {
    // ATTEMPT: @mysql_look(c)
    @mysql_unavailable()
    @mysql_lost(c, problem)
}

// Until when this task may wait for an answer, or 0. The connection of a transaction that goes on after the async.attempt is still needed then,
// so that is until the time of the one whose transaction it is.
fn @mysql_limit(): int {
    // The work of this task is over, and what comes now, such as a `rollback to savepoint`, has to come to its end.
    if @load(@get(46) + 1056) == 0 { return 0 }
    let mut whose = @get(46) // ATTEMPT AGAIN: whose = @transaction_root(whose)
    @load(whose + 1056)
}

// Before it waits for the database: that ends with this time, and @mysql_look says so.
fn @mysql_here() {
    // ATTEMPT: @limit_arm(@mysql_limit())
}

// Nobody knows what is still on its way, so the connection is closed.
fn @mysql_look(c: int) {
    // ATTEMPT: if @mysql_limit() != 0 && @limit_clock() >= @mysql_limit() {
    // ATTEMPT: @mysql_close(c)
    // ATTEMPT: @limit_tell()
    // ATTEMPT: }
}

fn @mysql_open(d: int): int {
    // Until the task knows the connection, nothing may run out of memory: its place among those of the worker would be taken for ever.
    @room(16384)
    let c = @map_memory(67108864)
    @store(d + 32, @load(d + 32) + 1)
    @store(c + 88, d)
    let socket = @call(41, 2, 526337, 0)
    let place = @load(d)
    let ip = place / 65536
    let port = place % 65536
    let address = @scratch(16)
    @store(address, 2)
    @store_byte(address + 2, port / 256)
    @store_byte(address + 3, port % 256)
    for i in 0..4 { @store_byte(address + 7 - i, @shift_right(ip, i * 8) % 256) }
    @store(address + 8, 0)
    @store(c, socket)
    if socket < 0 {
        @call(11, c, 67108864, 0)
        @store(d + 32, @load(d + 32) - 1)
        @mysql_unavailable()
        @mysql_stop(@word("Linux gives no more files for connections to the database."))
    }
    // A mistake from here on closes it.
    let task = @get(46)
    @store(c + 8, 1)
    @store(task + 168, c)
    @store(task + 112, @code(@mysql_end)) // EACH: @store(task + 112, @code(@mysql_over))
    @store(task + 120, c)
    @watch(socket)
    @in_segments(socket, ip / 16777216)
    let started = @call(42, socket, address, 16)
    if started != 0 && started != -115 { @mysql_away(c, @word("The database cannot be reached.")) }
    if started == -115 {
        @mysql_here()
        if @wait_for(socket, 1, 5) == 0 { @mysql_away(c, @word("The database did not answer within 5 seconds.")) }
        // SO_ERROR: whether it worked.
        @store(address, 0)
        @store(address + 8, 4)
        @syscall(55, socket, 1, 4, address, address + 8, 0)
        if @and(@load(address), 4294967295) != 0 { @mysql_away(c, @word("The database cannot be reached. Does it run, and at this address?")) }
    }
    @store(address, 1)
    @syscall(54, socket, 6, 1, address, 4, 0)
    @mysql_login(c, d)
    @store(c + 8, 0)
    c
}

// Packets: three bytes of length, one that counts, and then what it is about.

// Room for a packet to send. Its first four bytes are for the head.
fn @mysql_output(c: int): int { c + 1048580 }

fn @mysql_send(c: int, end: int) {
    let from = c + 1048576
    let size = end - from
    let length = size - 4
    if length > 16000000 { @mysql_lost(c, @word("This is too much for one statement: more than 16 MB.")) }
    @store_byte(from, length % 256)
    @store_byte(from + 1, length / 256 % 256)
    @store_byte(from + 2, length / 65536)
    @store_byte(from + 3, @load(c + 16) % 256)
    @store(c + 16, @load(c + 16) + 1)
    let mut at = 0
    while at < size {
        let count = @syscall(44, @load(c), from + at, size - at, 16384, 0, 0)
        if count == -11 {
            @mysql_here()
            if @wait_for(@load(c), 1, 30) == 0 { @mysql_away(c, @word("The database took nothing for 30 seconds.")) }
        } else if count > 0 {
            at += count
        } else if count != -4 {
            @mysql_away(c, @word("The database closed the connection."))
        }
    }
    if size > 4194304 { @forget(from, size) }
}

// The next packet: gives where it is, and leaves its length in the connection.
// It stays there until the next command.
fn @mysql_packet(c: int): int {
    @mysql_need(c, 4)
    let head = c + 25165824 + @load(c + 40)
    let length = @load_byte(head) + @load_byte(head + 1) * 256 + @load_byte(head + 2) * 65536
    @store(c + 16, @load_byte(head + 3) + 1)
    if length == 0 { @mysql_wrong(c) }
    if length > 16000000 { @mysql_lost(c, @word("The database sent more than 16 MB in one row.")) }
    @mysql_need(c, 4 + length)
    @store(c + 40, @load(c + 40) + 4 + length)
    @store(c + 80, length)
    @store(c + 128, head + 4 + length)
    // An error has a number of two bytes: who asks for it reads them.
    if length < 3 && @load_byte(head + 4) == 255 { @mysql_wrong(c) }
    head + 4
}

fn @mysql_wrong(c: int) { @mysql_lost(c, @word("The database sent something that is not in the protocol of MySQL.")) }

// Whether the last packet goes at least up to here.
fn @mysql_reaches(c: int, end: int) { if end > @load(c + 128) { @mysql_wrong(c) } }

// Each single byte that comes ends a wait, so a limit for that alone is none. In 30 seconds there has to come all up to the first row, a whole
// row, or a MB of it: who reads rows sets 144 to 0 before each. Only who has to wait looks at the clock.
fn @mysql_wait(c: int, end: int) {
    let now = @mysql_seconds(c)
    let isFirst = @load(c + 144) == 0
    if isFirst || end >= @load(c + 152) {
        @store(c + 144, now + 30)
        @store(c + 152, end + 1048576)
    }
    let left = @load(c + 144) - now
    if left > 0 { @mysql_here() }
    if left > 0 && @wait_for(@load(c), 0, left) == 1 { return }
    @mysql_away(c, if isFirst { @word("The database did not answer within 30 seconds.") } else { @word("The database sends too slowly: a part of its answer came, and the rest not within 30 seconds.") })
}

// Of the clock that only goes forward, as it is now and not as the loop saw it last.
fn @mysql_seconds(c: int): int {
    @call(228, 1, c + 160, 0)
    @load(c + 160)
}

fn @mysql_need(c: int, size: int) {
    while @load(c + 48) - @load(c + 40) < size {
        let end = @load(c + 48)
        // Without the last bytes, so that what is read behind the end of a packet is still there.
        let room = 41938944 - end
        if room < 1 { @mysql_lost(c, @word("This result is too large: more than 40 MB. Ask for fewer rows with `limit`.")) }
        // Always a look first, also just after a question: Linux says only once that something came, and that may have been
        // before the question, or together with the end of the answer before. Who waits without having heard that nothing is there waits for nothing.
        let mut count = @call(0, @load(c), c + 25165824 + end, room)
        if count == -11 {
            @mysql_wait(c, end)
            count = @call(0, @load(c), c + 25165824 + end, room)
        }
        if count > 0 {
            @store(c + 48, end + count)
        } else if count != -11 && count != -4 {
            @mysql_away(c, @word("The database closed the connection."))
        }
    }
}

// Sends a command with a text after it.
fn @mysql_command(c: int, command: int, text: int) {
    @mysql_begin(c)
    let to = @mysql_output(c)
    let length = @load(text + 8)
    if length > 16000000 { @mysql_lost(c, @word("This statement is longer than 16 MB.")) }
    @store_byte(to, command)
    @copy(to + 1, text + 16, length)
    @mysql_send(c, to + 1 + length)
}

fn @mysql_begin(c: int) {
    if @load(c + 48) > 4194304 { @forget(c + 25165824, @load(c + 48)) }
    @store(c + 40, 0)
    @store(c + 48, 0)
    @store(c + 144, 0)
    @store(c + 16, 0)
    @store(c + 8, 1)
}

// How long something is, which has to be in the packet. Leaves where it starts in word 61.
fn @mysql_size(c: int, at: int): int {
    let length = @mysql_count(at)
    if length < 0 || length > @load(c + 128) - @get(61) { @mysql_wrong(c) }
    length
}

// A number as MySQL writes it: one byte, or a sign and two, three or eight. Leaves where it ends in word 61. -1 for what is no number.
fn @mysql_count(at: int): int {
    let first = @load_byte(at)
    if first < 251 {
        @set(61, at + 1)
        return first
    }
    if first == 252 {
        @set(61, at + 3)
        return @load_byte(at + 1) + @load_byte(at + 2) * 256
    }
    if first == 253 {
        @set(61, at + 4)
        return @load_byte(at + 1) + @load_byte(at + 2) * 256 + @load_byte(at + 3) * 65536
    }
    @set(61, at + 9)
    if first == 254 { @load(at + 1) } else { -1 }
}

fn @mysql_put_count(to: int, count: int): int {
    if count < 251 {
        @store_byte(to, count)
        return to + 1
    }
    if count < 65536 {
        @store_byte(to, 252)
        @store_byte(to + 1, count % 256)
        @store_byte(to + 2, count / 256)
        return to + 3
    }
    @store_byte(to, 253)
    @store_byte(to + 1, count % 256)
    @store_byte(to + 2, count / 256 % 256)
    @store_byte(to + 3, count / 65536)
    to + 4
}

fn @mysql_put(to: int, text: int): int {
    @copy(to, text + 16, @load(text + 8))
    to + @load(text + 8)
}

// Its words, such as "Unknown column 'x' in 'field list'".
fn @mysql_said(c: int, packet: int): int {
    if @mysql_is_leaving(@mysql_code(packet)) { @mysql_unavailable() }
    // Before them is `#` and a state of five letters, but not yet in the first packet of all.
    let from = if @load(c + 80) > 8 && @load_byte(packet + 3) == 35 { 9 } else { 3 }
    let length = @load(c + 80) - from
    if length < 1 { @word("an error without a word") } else { @copied_text(packet + from, length) }
}

// Whether it says that it has no room for one more (1040, 1203, 1226), stops or serves nobody now (1053, 3032), or has ended this connection (1927, 3169,
// 4031). A wrong password, a database or a user that is not there is a mistake of who has set this up, as a wrong statement is.
fn @mysql_is_leaving(code: int): bool {
    code == 1040 || code == 1203 || code == 1226 || code == 1053 || code == 3032 || code == 1927 || code == 3169 || code == 4031
}

fn @mysql_code(packet: int): int { @load_byte(packet + 1) + @load_byte(packet + 2) * 256 }

// Reads the answer to something that gives no rows, and what it changed.
fn @mysql_done(c: int): int {
    let packet = @mysql_packet(c)
    @store(c + 8, 0)
    if @load_byte(packet) == 255 { @mysql_stop(@join(@word("MySQL: "), @mysql_said(c, packet))) }
    if @load_byte(packet) != 0 { @mysql_wrong(c) }
    @mysql_right(c, packet)
}

// What an answer says that is right: how much was changed, the new number, and the state.
fn @mysql_right(c: int, packet: int): int {
    let done = @scratch(16)
    @store(done, @mysql_count(packet + 1))
    @store(done + 8, @mysql_count(@get(61)))
    @mysql_state(c, @get(61))
    done
}

fn @mysql_state(c: int, at: int) {
    @mysql_reaches(c, at + 2)
    let state = @load_byte(at) + @load_byte(at + 1) * 256
    @store(c + 24, state)
    // Without autocommit the next request would lose what it writes, so this connection is made new at its end.
    if @and(state, 2) == 0 { @store(c + 216, 1) }
}

// The packet after the last row. In the old way the state comes after the warnings, in the new one after two numbers.
fn @mysql_ended(c: int, packet: int) {
    let mut state = packet + 3
    if @load(c + 32) == 0 {
        @mysql_count(packet + 1)
        @mysql_count(@get(61))
        state = @get(61)
    }
    @mysql_state(c, state)
    @store(c + 8, 0)
}

// How many columns the rows have that come now. MySQL has at most 4096.
fn @mysql_width(c: int, packet: int): int {
    let count = @mysql_count(packet)
    @mysql_reaches(c, @get(61))
    if count < 1 || count > 4096 { @mysql_wrong(c) }
    count
}

// Logging in

fn @mysql_login(c: int, d: int) {
    let hello = @mysql_packet(c)
    if @load_byte(hello) == 255 { @mysql_lost(c, @join(@word("MySQL: "), @mysql_said(c, hello))) }
    if @load_byte(hello) != 10 { @mysql_lost(c, @word("What answers at this address is not MySQL.")) }
    let version = hello + 1
    let at = version + @find_byte(version, 0, 100) + 5
    if at + 40 > @load(c + 128) { @mysql_lost(c, @word("What answers at this address is not MySQL.")) }
    let isMaria = @find_byte(version, 77, at - version - 5) != at - version - 5
    let salt = @scratch(20)
    @copy(salt, at, 8)
    @copy(salt + 8, at + 27, 12)
    let high = @load_byte(at + 14 + 0) + @load_byte(at + 15) * 256
    let isNew = @and(high, 256) != 0
    @store(c + 32, if isNew { 0 } else { 1 })
    let left = @load(c + 128) - at - 40
    let mut plugin = @copied_text(at + 40, @find_byte(at + 40, 0, if left < 40 { left } else { 40 }))
    let to = @mysql_output(c)
    // What this client can: transactions, passwords that are hashed, the names of ways to do that, and new ends of results.
    let able = 566797 + if isNew { 16777216 } else { 0 }
    @store(to, able + 16777216 * 4294967296)
    // utf8mb4, with the rules of MySQL 8 where it has them.
    @store_byte(to + 8, if isMaria || @load_byte(version) < 56 { 45 } else { 255 })
    @fill(to + 9, 0, 23)
    let mut end = @mysql_put(to + 32, @load(d + 8))
    @store_byte(end, 0)
    let proof = @mysql_proof(plugin, @load(d + 16), salt)
    @store_byte(end + 1, @load(proof + 8))
    end = @mysql_put(end + 2, proof)
    end = @mysql_put(end, @load(d + 24))
    @store_byte(end, 0)
    end = @mysql_put(end + 1, plugin)
    @store_byte(end, 0)
    @mysql_send(c, end + 1)
    let mut rounds = 0
    while true {
        let answer = @mysql_packet(c)
        // The longest way is another plugin and then the whole password.
        rounds += 1
        if rounds > 8 { @mysql_wrong(c) }
        let what = @load_byte(answer)
        if what == 0 { return }
        if what == 255 { @mysql_lost(c, @join(@word("MySQL: "), @mysql_said(c, answer))) }
        if what == 254 {
            // It wants another way than the usual one.
            let length = @find_byte(answer + 1, 0, @load(c + 80) - 1)
            @mysql_reaches(c, answer + length + 22)
            plugin = @copied_text(answer + 1, length)
            @copy(salt, answer + length + 2, 20)
            @mysql_send(c, @mysql_put(@mysql_output(c), @mysql_proof(plugin, @load(d + 16), salt)))
        } else if what == 1 && @load_byte(answer + 1) == 4 {
            // The server has not seen this password since it started, and wants all of it, locked with its key.
            @store_byte(@mysql_output(c), 2)
            @mysql_send(c, @mysql_output(c) + 1)
            let key = @mysql_packet(c)
            let locked = @mysql_lock(@load(d + 16), salt, key + 1, @load(c + 80) - 1)
            if locked == 0 { @mysql_lost(c, @word("The key of the database is not one of 2048 bits, which is all that Pep knows.")) }
            @copy(@mysql_output(c), locked, 256)
            @mysql_send(c, @mysql_output(c) + 256)
        } else if what != 1 { @mysql_wrong(c) }
    }
}

// That the client knows the password, without saying it.
fn @mysql_proof(plugin: int, password: int, salt: int): int {
    let length = @load(password + 8)
    if length == 0 { return @word("") }
    if @load(plugin + 8) == 21 && @equal(plugin + 16, @word("mysql_native_password") + 16, 21) == 1 {
        // SHA1(password) xor SHA1(salt + SHA1(SHA1(password)))
        let first = @sha1(password + 16, length)
        let both = @scratch(40)
        @copy(both, salt, 20)
        @copy(both + 20, @sha1(first, 20), 20)
        return @mysql_mixed(first, @sha1(both, 40), 20)
    }
    if @load(plugin + 8) == 21 && @equal(plugin + 16, @word("caching_sha2_password") + 16, 21) == 1 {
        // SHA256(password) xor SHA256(SHA256(SHA256(password)) + salt)
        let first = @sha256(password + 16, length)
        let both = @scratch(56)
        @copy(both, @sha256(first, 32), 32)
        @copy(both + 32, salt, 20)
        return @mysql_mixed(first, @sha256(both, 52), 32)
    }
    @mysql_stop(@join(@word("Pep cannot log in to this database in the way it wants: "), plugin))
    0
}

fn @mysql_mixed(a: int, b: int, length: int): int {
    let text = @scratch(16 + length)
    @store(text, 0)
    @store(text + 8, length)
    for i in 0..length { @store_byte(text + 16 + i, @xor(@load_byte(a + i), @load_byte(b + i))) }
    text
}

// RSA with OAEP, as the server wants it: only to lock with a public key, which
// takes no secret but the password itself. Without TLS nobody can tell whose key
// it is, so the network up to the database has to be trusted.
fn @mysql_lock(password: int, salt: int, key: int, keyLength: int): int {
    // The key is text: lines of base64 between two others.
    let first = @find_byte(key, 10, keyLength)
    let read = @from_base64(@copied_text(key + first, @find_byte(key + first, 45, keyLength - first)))
    if read == 0 { return 0 }
    let bytes = read + 16
    let size = @load(read + 8)
    // In it are the number, of 2048 bits after a zero, and 65537.
    let mut start = 0
    for i in 0..size - 262 {
        if @load_byte(bytes + i) == 2 && @load_byte(bytes + i + 1) == 130 && @load_byte(bytes + i + 2) == 1 && @load_byte(bytes + i + 3) == 1 && @load_byte(bytes + i + 4) == 0 && start == 0 { start = i + 5 }
    }
    if start == 0 || size < start + 261 || @load_byte(bytes + start + 258) != 1 || @load_byte(bytes + start + 259) != 0 || @load_byte(bytes + start + 260) != 1 { return 0 }
    // The password and a zero at its end, mixed with the salt.
    let length = @load(password + 8) + 1
    if length > 214 { return 0 }
    let block = @scratch(256)
    @fill(block, 0, 256)
    // 0, a seed of 20 bytes, and 235: the hash of nothing, zeros, a 1 and the message.
    let seed = block + 1
    let data = block + 21
    @call(318, seed, 20, 0)
    @copy(data, @sha1(block, 0), 20)
    @store_byte(data + 235 - length - 1, 1)
    for i in 0..length {
        let byte = if i == length - 1 { 0 } else { @load_byte(password + 16 + i) }
        @store_byte(data + 235 - length + i, @xor(byte, @load_byte(salt + i % 20)))
    }
    @mysql_mask(data, 235, seed, 20)
    @mysql_mask(seed, 20, data, 235)
    // To the power of 65537: squared 16 times, and once more by itself.
    let n = @scratch(520)
    let message = @scratch(520)
    let result = @scratch(520)
    for i in 0..64 {
        @store(n + i * 8, @load_four(bytes + start + 252 - i * 4))
        @store(message + i * 8, @load_four(block + 252 - i * 4))
    }
    @store(n + 512, 0)
    @store(message + 512, 0)
    @copy(result, message, 520)
    for i in 0..16 { @multiply_modulo(result, result, n) }
    @multiply_modulo(result, message, n)
    for i in 0..64 { @store_four(block + 252 - i * 4, @load(result + i * 8)) }
    block
}

// Mixes the data with hashes of the seed and a number.
fn @mysql_mask(data: int, length: int, seed: int, seedLength: int) {
    let input = @scratch(seedLength + 4)
    @copy(input, seed, seedLength)
    let mut at = 0
    let mut round = 0
    while at < length {
        @store_four(input + seedLength, round)
        let hash = @sha1(input, seedLength + 4)
        for i in 0..20 {
            if at < length { @store_byte(data + at, @xor(@load_byte(data + at), @load_byte(hash + i))) }
            at += 1
        }
        round += 1
    }
}

// a = a * b modulo n, of 64 numbers of 32 bits and one for what is over, the
// lowest first. Doubles and adds for each bit, which is slow and easy to see through.
fn @multiply_modulo(a: int, b: int, n: int) {
    let result = @scratch(520)
    let factor = @scratch(520)
    @copy(factor, b, 520)
    @fill(result, 0, 520)
    for bit in 0..2048 {
        @add_modulo(result, result, n)
        let word = 63 - bit / 32
        if @shift_right(@load(factor + word * 8), 31 - bit % 32) % 2 == 1 { @add_modulo(result, a, n) }
    }
    @copy(a, result, 520)
}

fn @add_modulo(a: int, b: int, n: int) {
    let mut over = 0
    for i in 0..65 {
        let sum = @load(a + i * 8) + @load(b + i * 8) + over
        @store(a + i * 8, sum % 4294967296)
        over = sum / 4294967296
    }
    for i in 0..65 {
        let place = 512 - i * 8
        let difference = @load(a + place) - @load(n + place)
        if difference < 0 { return }
        if difference > 0 { break }
    }
    let mut less = 0
    for i in 0..65 {
        let rest = @load(a + i * 8) - @load(n + i * 8) - less
        less = if rest < 0 { 1 } else { 0 }
        @store(a + i * 8, rest + less * 4294967296)
    }
}

// Statements

// The place of the statement in the connection, prepared now if it was not yet. 0 when it cannot be.
fn @mysql_statement(c: int, sql: int): int {
    let count = @load(c + 64)
    let length = @load(sql + 8)
    // A text of the program is always at the same place, so mostly the first look is enough.
    for i in 0..count {
        if @load(c + 1024 + i * 32) == sql + 16 { return c + 1024 + i * 32 }
    }
    for i in 0..count {
        let known = c + 1024 + i * 32
        if @load(known + 8) == length && @equal(@load(known), sql + 16, length) == 1 { return known }
    }
    if @mysql_leaves(sql) { @store(c + 216, 1) }
    let isOfProgram = sql < PROGRAM
    if count == 256 || (!isOfProgram && @load(c + 72) + length > 983040) { @mysql_forget_statements(c) }
    @mysql_command(c, 22, sql)
    let packet = @mysql_packet(c)
    if @load_byte(packet) == 255 {
        @store(c + 8, 0)
        // Some commands cannot be prepared, such as `start transaction`.
        if @mysql_code(packet) == 1295 { return 0 }
        // AGAIN: @mysql_again(c, packet)
        @mysql_stop(@join(@word("MySQL: "), @mysql_said(c, packet)))
    }
    @mysql_reaches(c, packet + 9)
    if @load_byte(packet) != 0 { @mysql_wrong(c) }
    let columns = @load_byte(packet + 5) + @load_byte(packet + 6) * 256
    let values = @load_byte(packet + 7) + @load_byte(packet + 8) * 256
    let statement = c + 1024 + @load(c + 64) * 32
    @store(statement + 16, @and(@load(packet + 1), 4294967295))
    @store(statement + 24, values)
    // About its values and columns, which every result says again.
    let old = @load(c + 32)
    for i in 0..values + if values > 0 { old } else { 0 } { @mysql_packet(c) }
    for i in 0..columns + if columns > 0 { old } else { 0 } { @mysql_packet(c) }
    @store(c + 8, 0)
    let mut text = sql + 16
    if !isOfProgram {
        if length > 65536 {
            // Too long to remember: it gets its place and is found by nobody.
            text = 0
        } else {
            text = c + 65536 + @load(c + 72)
            @copy(text, sql + 16, length)
            @store(c + 72, @load(c + 72) + length)
        }
    }
    @store(statement, text)
    @store(statement + 8, if text == 0 { -1 } else { length })
    @store(c + 64, @load(c + 64) + 1)
    statement
}

fn @mysql_forget_statements(c: int) {
    for i in 0..@load(c + 64) {
        @mysql_begin(c)
        let to = @mysql_output(c)
        @store_byte(to, 25)
        @store(to + 1, @load(c + 1024 + i * 32 + 16))
        // This is the one command without an answer.
        @mysql_send(c, to + 5)
        @store(c + 8, 0)
    }
    @store(c + 64, 0)
    @store(c + 72, 0)
}

// Asks, and gives the first packet of the answer. `kinds` has one letter for each value: i, f, t or b,
// or I, F, T or B when it may be missing, as in a `string?`. In memory that is 0 or where it is.
fn @mysql_ask(c: int, sql: int, kinds: int, values: int): int {
    // AGAIN: @transaction_allows(sql)
    let statement = @mysql_statement(c, sql)
    let count = @load(kinds + 8)
    if statement == 0 {
        if count > 0 { @mysql_stop(@word("This command takes no values.")) }
        @mysql_command(c, 3, sql)
        let answer = @mysql_packet(c)
        // Rows would come in another form than those of prepared statements.
        if @load_byte(answer) != 0 && @load_byte(answer) != 255 { @mysql_lost(c, @word("The rows of this command cannot be read.")) }
        return answer
    }
    if @load(statement + 24) != count { @mysql_wrong_count(sql, @load(statement + 24), count) }
    @mysql_begin(c)
    let start = @mysql_output(c)
    @store_byte(start, 23)
    @store(start + 1, @load(statement + 16))
    // No cursor, and once.
    @store_byte(start + 5, 0)
    @store(start + 6, 1)
    let mut to = start + 10
    if count > 0 {
        let nulls = (count + 7) / 8
        @fill(to, 0, nulls)
        to += nulls
        @store_byte(to, 1)
        to += 1
        for i in 0..count {
            let kind = @load_byte(kinds + 16 + i)
            @store_byte(to, if kind == 116 || kind == 84 { 253 } else if kind == 102 || kind == 70 { 5 } else { 8 })
            if kind < 97 && @item(values, i) == 0 {
                let place = start + 10 + i / 8
                @store_byte(place, @load_byte(place) + @double(1, i % 8))
            }
            @store_byte(to + 1, 0)
            to += 2
        }
        for i in 0..count {
            let value = @item(values, i)
            let kind = @load_byte(kinds + 16 + i)
            if kind < 97 && value == 0 {
                // Null, which has no more than its bit.
            } else if kind == 116 || kind == 84 {
                if to - start + @load(value + 8) > 16000000 { @mysql_lost(c, @word("This is too much for one statement: more than 16 MB.")) }
                to = @mysql_put_count(to, @load(value + 8))
                to = @mysql_put(to, value)
            } else {
                let number = if kind < 97 { @load(value) } else { value }
                if (kind == 102 || kind == 70) && @and(number, 9223372036854775807) >= 9218868437227405312 { @mysql_nan(c) }
                @store(to, number)
                to += 8
            }
        }
    }
    @mysql_send(c, to)
    @mysql_packet(c)
}

// Lists
//
// A list is JSON, as in a column. Only for a `?` that stands alone in `in (?)` it is its items: such a statement gets as many
// `?` as there are items, and each goes to MySQL as a value of its own. The compiler calls @mysql_list for each list and then
// @mysql_spread, and neither when no value is a list.

// What goes in place of a list: a text with JSON, or -1, the place of the `?`, the items and their letter. `letter` is 0 for items
// that MySQL does not know. `json` is the code that writes JSON, and `name` that for the name of an item when it is an enum, or 0.
fn @mysql_list(sql: int, number: int, list: int, letter: int, json: int, name: int): int {
    let at = @mysql_find_in(sql, number)
    if at == -1 { return @invoke_code(json, list, 0, 0) }
    @mysql_called()
    if at == -2 { @mysql_stop(@word("A list in `in (...)` has to be alone there. Write `in (?)`, and put the other values into the list.")) }
    if letter == 0 { @mysql_stop(@word("`in (?)` takes a list of int, float, string, bool or an enum without data. Make one with `map`.")) }
    if list == 0 { @mysql_stop(@word("This list for `in (?)` is `none`. Write `?? []` after it, for a list with nothing in it.")) }
    let mut items = list
    if name != 0 {
        let count = @load(list + 8)
        items = @scratch(16 + count * 8)
        @store(items, 0)
        @store(items + 8, count)
        for i in 0..count { @set_item(items, i, @invoke_code(name, @item(list, i), 0, 0)) }
    }
    let spread = @scratch(32)
    @store(spread, -1)
    @store(spread + 8, at)
    @store(spread + 16, items)
    @store(spread + 24, letter)
    spread
}

// Where the `?` with this number is when it stands alone in `in (?)`. -2 when there are others with it, and -1 when it is anywhere
// else, or not there. Then word 61 has how many there are. Those in quotes and comments do not count. With rows.pep it is -3 less its place for the one in `values ?`.
fn @mysql_find_in(sql: int, number: int): int {
    let from = sql + 16
    let length = @load(sql + 8)
    let mut at = 0
    let mut count = 0
    // Of each `(` that is open, whether it is that of an `in`: the last one is the lowest bit.
    let mut open = 0
    // What came before: 1 the word `in`, 2 the `(` after it, 3 another `(` or a comma, 0 all else.
    let mut before = 0
    let mut found = -1
    let mut isAlone = false
    while at < length {
        let byte = @load_byte(from + at)
        let next = if at + 1 < length { @load_byte(from + at + 1) } else { 0 }
        if byte <= 32 {
            at += 1
            continue
        }
        if byte == 35 || (byte == 45 && next == 45 && (at + 2 == length || @load_byte(from + at + 2) <= 32)) {
            at += @find_byte(from + at, 10, length - at)
            continue
        }
        if byte == 47 && next == 42 {
            // From the third sign on: the `*` of the start is not that of the end, as in `/*/`.
            at += 3
            while at < length && !(@load_byte(from + at) == 47 && @load_byte(from + at - 1) == 42) { at += 1 }
            at += 1
            continue
        }
        if found >= 0 {
            // What comes after it decides.
            if byte == 41 && isAlone { return found }
            return if byte == 41 || byte == 44 { -2 } else { -1 }
        }
        if byte == 34 || byte == 39 || byte == 96 {
            at += 1
            while at < length && @load_byte(from + at) != byte { at += if byte != 96 && @load_byte(from + at) == 92 { 2 } else { 1 } }
            at += 1
            before = 0
        } else if @mysql_is_letter(byte) {
            let start = from + at
            while at < length && @mysql_is_letter(@load_byte(from + at)) { at += 1 }
            let size = from + at - start
            before = if @mysql_is_word(start, size, @word("in")) { 1 } else { 0 } // ROWS: if @mysql_is_word(start, size, @word("values")) || @mysql_is_word(start, size, @word("value")) { before = 4 }
            // A question of its own, which gives the values.
            if @mysql_is_word(start, size, @word("select")) || @mysql_is_word(start, size, @word("with")) { open = open - open % 2 }
        } else {
            let isOfIn = before == 1 || (before > 1 && open % 2 == 1)
            if byte == 63 { // ROWS: if count == number && before == 4 { return -3 - at }
                if count == number && before > 1 && open % 2 == 1 {
                    found = at
                    isAlone = before == 2
                }
                count += 1
                before = 0
            } else if byte == 40 {
                open = @double(@and(open, 4611686018427387903), 1) + if isOfIn { 1 } else { 0 }
                before = if before == 1 { 2 } else { 3 }
            } else {
                if byte == 41 { open /= 2 }
                before = if byte == 44 { 3 } else { 0 }
            }
            at += 1
        }
    }
    @set(61, count)
    -1
}

fn @mysql_is_letter(byte: int): bool { byte >= 128 || byte == 95 || byte == 36 || (byte >= 48 && byte <= 57) || (byte >= 65 && byte <= 90) || (byte >= 97 && byte <= 122) }

// The word is in small letters.
fn @mysql_is_word(from: int, length: int, word: int): bool {
    if length != @load(word + 8) { return false }
    for i in 0..length {
        // Only letters have a small one: a `_` with that bit would be another sign.
        let byte = @load_byte(from + i)
        if (if byte >= 65 && byte <= 90 { byte + 32 } else { byte }) != @load_byte(word + 16 + i) { return false }
    }
    true
}

// Whether a statement can leave something on its connection that the next request would meet: a variable, a temporary table,
// a lock, another database. What begins with an unknown word can, and so can all that MySQL reads inside a comment with `/*!`.
// A text with such words in it counts too, which costs only time. This is asked once for a statement, when it is prepared.
fn @mysql_leaves(sql: int): bool {
    let end = sql + 16 + @load(sql + 8)
    let mut at = sql + 16
    while at + 2 < end {
        if @load_byte(at) == 47 && @load_byte(at + 1) == 42 && @load_byte(at + 2) == 33 { return true }
        at += 1
    }
    let mut from = @mysql_gap(sql + 16, end)
    while from < end && @load_byte(from) == 40 { from = @mysql_gap(from + 1, end) }
    if from >= end { return false }
    let mut to = from
    while to < end && @mysql_is_letter(@load_byte(to)) { to += 1 }
    let next = @mysql_gap(to, end)
    let mut after = next
    while after < end && @mysql_is_letter(@load_byte(after)) { after += 1 }
    let size = to - from
    if @mysql_is_word(from, size, @word("create")) && @mysql_is_word(next, after - next, @word("temporary")) { return true }
    let mut isKnown = false
    for word in ["select", "insert", "update", "delete", "replace", "with", "start", "begin", "commit", "rollback", "savepoint", "release", "show", "explain", "describe", "desc", "create", "alter", "drop", "truncate", "rename", "analyze", "optimize", "table", "values"] {
        if @mysql_is_word(from, size, @word(word)) { isKnown = true }
    }
    if !isKnown { return true }
    // `@a := 1`, `into @a` and `get_lock(`, with whatever MySQL allows in between.
    at = to
    while at + 1 < end {
        if @load_byte(at) == 58 && @load_byte(at + 1) == 61 { return true }
        if at + 4 <= end && !@mysql_is_letter(@load_byte(at - 1)) && @mysql_is_word(at, 4, @word("into")) {
            let then = @mysql_gap(at + 4, end)
            if then < end && @load_byte(then) == 64 { return true }
        }
        // Not a table that is called `block` or `clock`.
        if at + 8 <= end && (!@mysql_is_letter(@load_byte(at - 1)) || @load_byte(at - 1) == 96) && @mysql_is_word(at, 8, @word("get_lock")) {
            // A name may stand in backticks.
            let then = @mysql_gap(if at + 8 < end && @load_byte(at + 8) == 96 { at + 9 } else { at + 8 }, end)
            if then < end && @load_byte(then) == 40 { return true }
        }
        at += 1
    }
    false
}

// The next place that is no blank and in no comment.
fn @mysql_gap(start: int, end: int): int {
    let mut from = start
    while from < end {
        let byte = @load_byte(from)
        if byte == 47 && from + 1 < end && @load_byte(from + 1) == 42 {
            from += 2
            while from + 1 < end && (@load_byte(from) != 42 || @load_byte(from + 1) != 47) { from += 1 }
            from += 2
        } else if byte == 35 || (byte == 45 && from + 1 < end && @load_byte(from + 1) == 45) {
            while from < end && @load_byte(from) != 10 { from += 1 }
        } else if @is_blank(byte) {
            from += 1
        } else {
            return from
        }
    }
    end
}

// The statement, the letters and the values for MySQL, as a list of three.
fn @mysql_spread(sql: int, kinds: int, values: int): int {
    let given = @load(kinds + 8)
    let mut spreads = 0
    let mut count = 0
    for i in 0..given {
        if @mysql_is_spread(kinds, values, i) {
            spreads += 1
            count += @mysql_room(@load(@load(@item(values, i) + 16) + 8))
        } else {
            count += 1
        }
    }
    let all = @scratch(40)
    @set_item(all, 0, sql)
    @set_item(all, 1, kinds)
    @set_item(all, 2, values)
    if spreads == 0 { return all }
    @mysql_called()
    // Before the numbers are other ones than those of the program.
    @mysql_find_in(sql, -1)
    if @get(61) != given { @mysql_wrong_count(sql, @get(61), given) }
    if count > 65535 { @mysql_stop(@join(@word("MySQL takes at most 65535 values in one statement, and here are "), @int_text(count))) }
    let nothing = @word("select null from dual where false")
    let newSql = @scratch(16 + @load(sql + 8) + count * 2 + spreads * @load(nothing + 8))
    let newKinds = @scratch(16 + count)
    let newValues = @scratch(16 + count * 8)
    let mut to = newSql + 16
    let mut copied = 0
    let mut number = 0
    for i in 0..given {
        let value = @item(values, i)
        if !@mysql_is_spread(kinds, values, i) {
            @store_byte(newKinds + 16 + number, @load_byte(kinds + 16 + i))
            @set_item(newValues, number, value)
            number += 1
            continue
        }
        let place = @load(value + 8)
        let items = @load(value + 16)
        let length = @load(items + 8)
        @copy(to, sql + 16 + copied, place - copied)
        to += place - copied
        copied = place + 1
        // Nothing is in what this gives, and everything is not in it, also a null.
        if length == 0 { to = @mysql_put(to, nothing) }
        for j in 0..@mysql_room(length) {
            if j > 0 {
                @store_byte(to, 44)
                to += 1
            }
            @store_byte(to, 63)
            to += 1
            @store_byte(newKinds + 16 + number, @load(value + 24))
            // Once more the last one changes nothing.
            @set_item(newValues, number, @item(items, if j < length { j } else { length - 1 }))
            number += 1
        }
    }
    @copy(to, sql + 16 + copied, @load(sql + 8) - copied)
    @store(newSql, 0)
    @store(newSql + 8, to + @load(sql + 8) - copied - newSql - 16)
    @store(newKinds, 0)
    @store(newKinds + 8, count)
    @store(newValues, 0)
    @store(newValues + 8, count)
    @set_item(all, 0, newSql)
    @set_item(all, 1, newKinds)
    @set_item(all, 2, newValues)
    all
}

// The first word of a text is the size of its block, and never -1.
fn @mysql_is_spread(kinds: int, values: int, i: int): bool {
    let kind = @load_byte(kinds + 16 + i)
    (kind == 116 || kind == 84) && @item(values, i) != 0 && @load(@item(values, i)) == -1
}

// With how many `?` a list goes. Every other number is a statement that has to be prepared, so above 16 there are only 8 for
// each double.
fn @mysql_room(count: int): int {
    let mut step = 1
    while step * 16 < count { step *= 2 }
    let room = (count + step - 1) / step * step
    // The most that MySQL takes. What is closer to that goes as it is.
    if room > 65535 { count } else { room }
}

fn @mysql_wrong_count(sql: int, wanted: int, given: int) {
    let counts = @join(@join(@word("This statement takes "), @int_text(wanted)), @join(@word(if wanted == 1 { " value, and got " } else { " values, and got " }), @int_text(given)))
    @mysql_stop(@join(@join(counts, @word(": ")), @mysql_start_of(sql)))
}

// The first line of what a message says about a statement: it may have been put together far from the call.
fn @mysql_start_of(sql: int): int {
    let size = @load(sql + 8)
    let mut length = size
    if size > 100 {
        length = 100
        // Not in the middle of a character.
        while length > 0 && @load_byte(sql + 16 + length) / 64 == 2 { length -= 1 }
    }
    let start = @copied_text(sql + 16, length)
    for i in 0..length { if @load_byte(start + 16 + i) < 32 { @store_byte(start + 16 + i, 32) } }
    if length < size { @join(start, @word("...")) } else { start }
}

fn @mysql_nan(c: int) {
    @store(c + 8, 0)
    @mysql_stop(@word("A database has no `nan` and no `inf`. Use a `float?` that is `none` for them."))
}

fn @mysql_run(sql: int, kinds: int, values: int, duplicate: int): int { @mysql_try(sql, kinds, values, duplicate, 1) }

// `tries` is which one this is. With a 0 it is the caller who begins again: then this gives 0 when that is what helps.
fn @mysql_try(sql: int, kinds: int, values: int, duplicate: int, tries: int): int {
    let c = @mysql_connection()
    let packet = @mysql_ask(c, sql, kinds, values)
    let first = @load_byte(packet)
    if first == 255 {
        @store(c + 8, 0)
        // AGAIN: @mysql_again(c, packet)
        if tries == 0 && @mysql_was_in_the_way(packet) { return 0 }
        if @mysql_stands_alone(c, packet, sql, tries) { return @mysql_try(sql, kinds, values, duplicate, tries + 1) }
        let said = @mysql_said(c, packet)
        if @mysql_code(packet) == 1062 {
            let problem = @scratch(8)
            @store(problem, said)
            @set(6, duplicate)
            return problem
        }
        @mysql_stop(@join(@word("MySQL: "), said))
    }
    if first != 0 { @mysql_lost(c, @word("This statement gives rows. Read them with mysql.query or mysql.one.")) }
    let done = @mysql_right(c, packet)
    @store(c + 8, 0)
    // AGAIN: @transaction_still(c, sql)
    @set(6, 0)
    done
}

// A deadlock, or a lock that was not free in time.
fn @mysql_was_in_the_way(packet: int): bool { @mysql_code(packet) == 1213 || @mysql_code(packet) == 1205 }

// Whether MySQL has refused this statement because of others, and it is sent again, at most three times in all as by mysql.transaction. MySQL has taken all of it
// back then. Not in a transaction, where more than this statement may be gone, and not a procedure, whose first half may have been kept. It is sent
// at once: what was in its way has all that it wanted, and MySQL lets this one wait until that is over.
fn @mysql_stands_alone(c: int, packet: int, sql: int, tries: int): bool {
    if tries < 1 || tries > 2 || !@mysql_was_in_the_way(packet) || @load(c + 24) % 2 == 1 { return false }
    let end = sql + 16 + @load(sql + 8)
    let mut from = sql + 16
    while from < end && @is_blank(@load_byte(from)) { from += 1 }
    // Behind a comment may be anything.
    end - from > 4 && (@mysql_is_letter(@load_byte(from)) || @load_byte(from) == 40) && !@mysql_is_word(from, 4, @word("call"))
}

fn @mysql_one(sql: int, kinds: int, values: int, fields: int, noRow: int): int {
    let rows = @mysql_query(sql, kinds, values, fields)
    if @load(rows + 8) == 0 {
        @set(6, noRow)
        return 0
    }
    @set(6, 0)
    @item(rows, 0)
}

// `fields` has a line for each field of the struct: a letter for its type and
// its name. For a list of numbers or texts it is only `=` and the letter.
fn @mysql_query(sql: int, kinds: int, values: int, fields: int): int { @mysql_read(sql, kinds, values, fields, 1) }

fn @mysql_read(sql: int, kinds: int, values: int, fields: int, tries: int): int {
    let c = @mysql_connection()
    let packet = @mysql_ask(c, sql, kinds, values)
    let first = @load_byte(packet)
    if first == 255 {
        // AGAIN: @mysql_again(c, packet)
        @store(c + 8, 0)
        if @mysql_stands_alone(c, packet, sql, tries) { return @mysql_read(sql, kinds, values, fields, tries + 1) }
        @mysql_stop(@join(@word("MySQL: "), @mysql_said(c, packet)))
    }
    if first == 0 {
        @store(c + 8, 0)
        @mysql_stop(@word("This statement gives no rows. Use mysql.run for it."))
    }
    let columns = @mysql_width(c, packet)
    let isPlain = @load_byte(fields + 16) == 61
    let size = if isPlain { 1 } else { @mysql_lines(fields) }
    // For each column: 0 the field it is for or -1, 8 the letter, 16 its type, 24 whether it is without sign, 32 how long its name is, 40 that, 48 how many digits come after the point, 56 whether the field may be missing.
    // Not in scratch memory, where it would stay behind beside the rows: see Leaving.php. A table with more columns is rare.
    let map = if columns > 800 { @scratch(columns * 64) } else { c + 12288 }
    let mut found = 0
    for i in 0..columns { found += @mysql_column(c, map + i * 64, fields, isPlain && i == 0, isPlain) }
    if @load(c + 32) == 1 { @mysql_packet(c) }
    if found < size { @mysql_missing(c, map, columns, fields) }
    let mut room = 8
    let mut list = @scratch(80)
    let mut count = 0
    while true {
        @store(c + 144, 0)
        let row = @mysql_packet(c)
        let mark = @load_byte(row)
        if mark == 254 && @load(c + 80) < 16777215 {
            @mysql_ended(c, row)
            break
        }
        if mark == 255 {
            // AGAIN: @mysql_again(c, row)
            @store(c + 8, 0)
            if @mysql_stands_alone(c, row, sql, tries) { return @mysql_read(sql, kinds, values, fields, tries + 1) }
            @mysql_stop(@join(@word("MySQL: "), @mysql_said(c, row)))
        }
        if count == room {
            room *= 2
            let larger = @scratch(16 + room * 8)
            @copy(larger + 16, list + 16, count * 8)
            list = larger
        }
        @set_item(list, count, @mysql_row(c, row, map, columns, size, isPlain))
        count += 1
    }
    @store(list, 0)
    @store(list + 8, count)
    list
}

fn @mysql_lines(text: int): int {
    let mut count = 0
    for i in 0..@load(text + 8) {
        if @load_byte(text + 16 + i) == 10 { count += 1 }
    }
    count
}

// What a column is for. Gives 1 when it is for a field that had none yet.
fn @mysql_column(c: int, column: int, fields: int, isFirst: bool, isPlain: bool): int {
    let packet = @mysql_packet(c)
    // The names of the catalog, the database, the table twice, and the column twice.
    let mut at = packet
    for i in 0..4 { at = @mysql_size(c, at) + @get(61) }
    let length = @mysql_size(c, at)
    let name = @get(61)
    at = name + length
    at = @mysql_size(c, at) + @get(61)
    @mysql_reaches(c, at + 11)
    // 12, the character set, the length, the type, what is special, and the digits after the point.
    @store(column, -1)
    @store(column + 8, 0)
    @store(column + 56, 0)
    @store(column + 16, @load_byte(at + 7))
    @store(column + 24, @load_byte(at + 8) / 32 % 2)
    @store(column + 32, length)
    @store(column + 40, name)
    @store(column + 48, @load_byte(at + 10))
    if isPlain {
        if !isFirst { return 0 }
        @store(column, 0)
        @mysql_letter(column, @load_byte(fields + 17))
        return 1
    }
    let end = fields + 16 + @load(fields + 8)
    let mut line = fields + 16
    let mut number = 0
    while line < end {
        let size = @find_byte(line, 10, end - line)
        if size - 1 == length && @equal(line + 1, name, length) == 1 {
            @store(column, number)
            @mysql_letter(column, @load_byte(line))
            return 1
        }
        line += size + 1
        number += 1
    }
    0
}

fn @mysql_letter(column: int, letter: int) {
    @store(column + 8, if letter < 97 { letter + 32 } else { letter })
    @store(column + 56, if letter < 97 { 1 } else { 0 })
}

fn @mysql_missing(c: int, map: int, columns: int, fields: int) {
    let end = fields + 16 + @load(fields + 8)
    let mut line = fields + 16
    let mut number = 0
    let mut missing = @word("")
    while line < end {
        let size = @find_byte(line, 10, end - line)
        let mut isThere = false
        for i in 0..columns {
            if @load(map + i * 64) == number { isThere = true }
        }
        if !isThere && @load(missing + 8) == 0 { missing = @copied_text(line + 1, size - 1) }
        line += size + 1
        number += 1
    }
    @mysql_lost(c, if @load(missing + 8) == 0 { @word("Two columns of this statement have the same name.") } else { @join(@join(@word("This statement gives no column `"), missing), @word("`, which the struct has.")) })
}

fn @mysql_row(c: int, row: int, map: int, columns: int, size: int, isPlain: bool): int {
    if @load_byte(row) != 0 { @mysql_wrong(c) }
    let new = if isPlain { 0 } else { @scratch(size * 8) }
    let mut at = row + 1 + (columns + 9) / 8
    @mysql_reaches(c, at)
    let mut only = 0
    for i in 0..columns {
        let column = map + i * 64
        let field = @load(column)
        let isNull = @shift_right(@load_byte(row + 1 + (i + 2) / 8), (i + 2) % 8) % 2 == 1
        if isNull {
            if field >= 0 {
                if @load(column + 56) == 0 { @mysql_wrong_column(c, column, @word("` is null in a row. Let it be missing with a type like `string?`, or give it a value with `coalesce`.")) }
                if !isPlain { @store(new + field * 8, 0) }
            }
        } else {
            // Before it is read: a value has at least a byte, and one of a fixed size no more than 13. Longer ones say their length, and
            // are looked at where that is read.
            @mysql_reaches(c, at + 1)
            let mut value = @mysql_value(c, column, at)
            @mysql_reaches(c, @get(61))
            if @load(column + 56) == 1 && @load(column + 8) != 116 {
                let place = @scratch(8)
                @store(place, value)
                value = place
            }
            at = @get(61)
            if isPlain {
                if field == 0 { only = value }
            } else if field >= 0 {
                @store(new + field * 8, value)
            }
        }
    }
    @mysql_reaches(c, at)
    if isPlain { only } else { new }
}

fn @mysql_wrong_column(c: int, column: int, problem: int) {
    @mysql_lost(c, @join(@join(@word("The column `"), @copied_text(@load(column + 40), @load(column + 32))), problem))
}

// The value at this place, and leaves where it ends in word 61.
fn @mysql_value(c: int, column: int, at: int): int {
    let kind = @load(column + 8)
    let type = @load(column + 16)
    let size = if type == 1 { 1 } else if type == 2 || type == 13 { 2 } else if type == 3 || type == 9 || type == 4 { 4 } else if type == 8 || type == 5 { 8 } else { 0 }
    if size > 0 {
        @set(61, at + size)
        if kind == 0 { return 0 }
        if kind == 116 { @mysql_wrong_column(c, column, @word("` is a number, and the field is a text.")) }
        if type == 4 || type == 5 {
            if kind != 102 { @mysql_wrong_column(c, column, @word("` is a float, and the field is not. Give the field the type `float`.")) }
            return if type == 5 { @load(at) } else { @mysql_single(@and(@load(at), 4294967295), @load(column + 48)) }
        }
        let isUnsigned = @load(column + 24) == 1
        let mut number = 0
        if size == 8 {
            number = @load(at)
            // Half of it as a float, and then twice that.
            if isUnsigned && number < 0 && kind == 102 { return @float_of(@or(@shift_right(number, 1), @and(number, 1))) + 4503599627370496 }
            if isUnsigned && number < 0 { @mysql_wrong_column(c, column, @word("` has a number that is too large for an int.")) }
        } else {
            for i in 0..size { number += @double(@load_byte(at + i), i * 8) }
            let half = @double(1, size * 8 - 1)
            if !isUnsigned && number >= half { number -= half * 2 }
        }
        return if kind == 98 { if number == 0 { 0 } else { 1 } } else if kind == 102 { @float_of(number) } else { number }
    }
    if type == 7 || type == 10 || type == 12 || type == 11 {
        let length = @load_byte(at)
        @set(61, at + 1 + length)
        @mysql_reaches(c, at + 1 + length)
        // Nothing, a day, the seconds, and parts of them.
        let isWhole = if type == 11 { length == 8 || length == 12 } else { length == 4 || length == 7 || length == 11 }
        if length != 0 && !isWhole { @mysql_wrong(c) }
        if kind == 0 { return 0 }
        if kind != 116 { @mysql_wrong_column(c, column, @word("` is a time, and the field is not a string.")) }
        let digits = @load(column + 48)
        return if type == 11 { @mysql_duration(at + 1, length, digits) } else { @mysql_time(at + 1, length, type == 10, digits) }
    }
    let length = @mysql_size(c, at)
    let from = @get(61)
    @set(61, from + length)
    // Before any of it is read: the length is what the server says.
    if length < 0 { @mysql_wrong(c) }
    @mysql_reaches(c, from + length)
    if kind == 0 { return 0 }
    // Those of a BLOB can be any bytes.
    if kind == 116 { return @copied_text(from, length) }
    if kind == 102 && (type == 246 || type == 0) { return @read_float(from, from + length) }
    // A sum is a decimal, also of whole numbers.
    let parsed = if (type == 246 || type == 0) && length > 0 && length < 21 && @load_byte(from) != 43 { @to_int(@copied_text(from, length)) } else { 0 }
    @set(61, from + length)
    if parsed == 0 { @mysql_wrong_column(c, column, if type == 246 || type == 0 { @word("` is a decimal that is no whole number, or too large.") } else { @word("` is not a number, and the field is.") }) }
    let number = @load(parsed)
    if kind == 98 { if number == 0 { 0 } else { 1 } } else { number }
}

// A FLOAT, which has half the bits. What counts is what MySQL shows for it: 0.1 and not 0.10000000149011612.
// So it is rounded to 6 digits, or to those after the point that the column has. 31 is for one that does not say.
fn @mysql_single(bits: int, places: int): int {
    let field = @and(@shift_right(bits, 23), 255)
    let fraction = @and(bits, 8388607)
    let sign = if bits >= 2147483648 { -9223372036854775808 } else { 0 }
    if field == 0 && fraction == 0 { return sign }
    let mark = @get(0)
    let digits = if field == 0 { @exact_digits(fraction, -149) } else { @exact_digits(fraction + 8388608, field - 150) }
    let power = @get(31)
    let count = @load(digits + 8)
    let wanted = if places > 30 { 6 } else { power + 1 + places }
    if wanted < 0 {
        @set(0, mark)
        return sign
    }
    let kept = if wanted < count { wanted } else { count }
    // A zero before them, for when all are 9 and it is rounded up; and the exponent after them.
    let text = @scratch(kept + 32)
    @store_byte(text, 48)
    @copy(text + 1, digits + 16, kept)
    let mut isUp = false
    if kept < count {
        let next = @load_byte(digits + 16 + kept)
        isUp = next > 53 || (next == 53 && @load_byte(text + kept) % 2 == 1)
        if next == 53 {
            for i in kept + 1..count { if @load_byte(digits + 16 + i) != 48 { isUp = true } }
        }
    }
    let mut place = text + kept
    while isUp {
        isUp = @load_byte(place) == 57
        @store_byte(place, if isUp { 48 } else { @load_byte(place) + 1 })
        place -= 1
    }
    @store_byte(text + kept + 1, 101)
    let size = @read_float(text, @write_json_int(text + kept + 2, power + 1 - kept))
    @set(0, mark)
    @or(sign, size)
}

// 2026-01-02 03:04:05
fn @mysql_time(at: int, length: int, isDate: bool, digits: int): int {
    let text = @scratch(48)
    let year = if length == 0 { 0 } else { @load_byte(at) + @load_byte(at + 1) * 256 }
    @store(text, 0)
    @mysql_two(text + 16, year / 100)
    @mysql_two(text + 18, year % 100)
    @store_byte(text + 20, 45)
    @mysql_two(text + 21, if length == 0 { 0 } else { @load_byte(at + 2) })
    @store_byte(text + 23, 45)
    @mysql_two(text + 24, if length == 0 { 0 } else { @load_byte(at + 3) })
    @store(text + 8, 10)
    if isDate { return text }
    @store_byte(text + 26, 32)
    @mysql_clock(text + 27, at + 4, length > 4)
    @store(text + 8, 19)
    @mysql_fraction(text, if length > 7 { at + 7 } else { 0 }, digits)
    text
}

fn @mysql_clock(to: int, at: int, isThere: bool) {
    for i in 0..3 {
        @mysql_two(to + i * 3, if isThere { @load_byte(at + i) } else { 0 })
        if i < 2 { @store_byte(to + i * 3 + 2, 58) }
    }
}

// As many digits after the point as the column has. 31 is for one that does not say.
fn @mysql_fraction(text: int, at: int, digits: int) {
    if digits < 1 || digits > 6 { return }
    let mut rest = if at == 0 { 0 } else { @and(@load(at), 4294967295) }
    for i in digits..6 { rest /= 10 }
    let end = text + 16 + @load(text + 8)
    @store_byte(end, 46)
    for i in 0..digits {
        @store_byte(end + digits - i, 48 + rest % 10)
        rest /= 10
    }
    @store(text + 8, @load(text + 8) + digits + 1)
}

// A time that is not of a day, such as -26:00:00.
fn @mysql_duration(at: int, length: int, digits: int): int {
    let isNegative = length > 0 && @load_byte(at) == 1
    let days = if length == 0 { 0 } else { @and(@load(at + 1), 4294967295) }
    let hours = days * 24 + if length == 0 { 0 } else { @load_byte(at + 5) }
    let text = @scratch(56)
    let mark = @get(0)
    let start = @join(@word(if isNegative { "-" } else { "" }), @join(@word(if hours < 10 { "0" } else { "" }), @int_text(hours)))
    @store(text, 0)
    @store(text + 8, @load(start + 8) + 6)
    @copy(text + 16, start + 16, @load(start + 8))
    @set(0, mark)
    let to = text + 16 + @load(start + 8)
    @store_byte(to, 58)
    @mysql_two(to + 1, if length == 0 { 0 } else { @load_byte(at + 6) })
    @store_byte(to + 3, 58)
    @mysql_two(to + 4, if length == 0 { 0 } else { @load_byte(at + 7) })
    @mysql_fraction(text, if length > 8 { at + 8 } else { 0 }, digits)
    text
}

fn @mysql_two(to: int, number: int) {
    @store_byte(to, 48 + number / 10)
    @store_byte(to + 1, 48 + number % 10)
}

// A statement that the compiler has seen, and that cannot store anything twice, such as a `delete`. If it did after all, by way
// of a trigger or with a new key for rows that are there, that is a mistake.
fn @mysql_sure(sql: int, kinds: int, values: int, duplicate: int): int {
    let done = @mysql_run(sql, kinds, values, duplicate)
    if @get(6) != 0 { @mysql_stop(@join(@word("MySQL: "), @load(done))) }
    done
}

// Whether a transaction is open here: in the function of `mysql.transaction`, and after a `start transaction`.
fn mysql.inTransaction(): bool {
    // A script that has asked nothing yet has no task.
    if @get(46) == 0 { return false }
    let c = @load(@get(46) + 168)
    // ATTEMPT AGAIN: if @transaction_lends(@get(46)) { return true }
    c != 0 && @load(c + 24) % 2 == 1
}
