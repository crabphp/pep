// A transaction as a function, which begins again after a deadlock.
//
// The work is a piece, as in async.pep, on the connection of whoever calls: that goes to the piece and comes back. When MySQL
// ends a statement of it because of a deadlock or a lock that was not free in time, the piece is left without a word, and with it all
// that it had in memory. Then the next one starts. On the last try it is a mistake like any other.
//
// A task that is such a piece has a 1 at 384, and a 2 while it is in one that is a part of a `start transaction`. In what async.pep says about the place of the caller, 24 is whether to begin again
// here, 32 how many tries are left, and 40 the text of the level, or 0. An async.attempt in one has a 3: see @transaction_lends. What follows AGAIN in a comment of a library file is for a program with this file.

// How much a transaction sees of what others do at the same time. See the manual of MySQL.
enum mysql.Level { ReadUncommitted = "read uncommitted", ReadCommitted = "read committed", RepeatableRead = "repeatable read", Serializable = "serializable" }

// Commits what `work` did when it comes to its end, and rolls back when it fails. `tries` is how often it is begun at most, each
// time with this `level`, or that of the connection.
// Inside of another one, or after a `start transaction`, it is a part of that, and only what it did itself is taken back when it fails.
fn mysql.transaction<T, E>(work: fn(): T fails E, tries: int = 3, level: mysql.Level? = none): T fails E {
    if @transaction_joins(tries, if let set = level { @word("set transaction isolation level {set}") } else { 0 }) { return @transaction_joined(work)? }
    let done = @transaction(@word(fn(_: int) {
        @transaction_begin()
        let call: fn(): int = @value(@word(work))
        let value = call()
        let problem = @failure(work)
        @transaction_end(problem == 0)
        let before = @async_to_starter()
        @async_done(@kept(work, problem, value), problem, before)
    }), tries, if let set = level { @word("set transaction isolation level {set}") } else { 0 })
    // It runs when the copy is made that this gives.
    defer { @freed(work, @async_problem(done + 48), @load(done + 48)) }
    let copied = fn(): T fails E {
        let outcome: fn(int): T fails E = @value(@word(@async_outcome))
        outcome(done + 48)?
    }
    copied()?
}

// Whether one is open already.
fn @transaction_joins(tries: int, level: int): bool {
    @mysql_called()
    if tries < 1 || tries > 100 { @mysql_stop(@word("The `tries` of `mysql.transaction` can be 1 to 100. This is {tries}.")) }
    if !mysql.inTransaction() { return false }
    // An async.attempt takes it now, if it has not.
    @mysql_connection()
    let root = @transaction_root(@get(46))
    let open = if @load(root + 384) == 1 { @load(@load(root + 336) + 40) } else { 0 }
    if level != 0 && (open == 0 || @same_text(level, open) == 0) { @mysql_stop(@word("This is a part of a transaction that is open already, and the level of that cannot change any more. Give the level where it begins.")) }
    true
}

fn @transaction_joined<T, E>(work: fn(): T fails E): T fails E {
    let point = @transaction_point()
    let mut isRight = false
    defer { @transaction_leave(point, isRight) }
    let value = work()?
    isRight = true
    value
}

// A place in the transaction to come back to. Those inside of each other have the numbers 1, 2 and so on, and the next one with a number
// takes the place of the last. The connection knows the last one at 120. Gives twice the number, and one more when the transaction was begun by hand.
fn @transaction_point(): int {
    let task = @get(46)
    let c = @mysql_connection()
    let number = @load(c + 120) + 1
    @store(c + 120, number)
    @mysql_command(c, 3, @join(@word("savepoint pep_"), @int_text(number)))
    @mysql_done(c)
    if @load(task + 384) != 0 { return number * 2 }
    @store(task + 384, 2)
    number * 2 + 1
}

fn @transaction_leave(point: int, isRight: bool) {
    let task = @get(46)
    @store(task + 192, @word("At the end of a transaction: "))
    let c = @mysql_connection()
    if !isRight {
        @mysql_command(c, 3, @join(@word("rollback to savepoint pep_"), @int_text(point / 2)))
        @mysql_done(c)
    }
    @store(c + 120, point / 2 - 1)
    if point % 2 == 1 { @store(task + 384, 0) }
}

// An async.attempt in a transaction works in that, on the connection of its caller, who does nothing but wait. Most ask the database nothing,
// so the piece takes the connection with its first question, and makes a `savepoint` first. That goes back at its end: after a mistake
// what it did is rolled back to there. When that cannot be, as MySQL has ended the transaction or the connection is gone, the caller
// may not go on as if there were one, so it is a mistake of the caller too.
//
// In what async.pep says about the attempt, 4184 is 0 outside of a transaction, 1 inside of one, 2 once it has the connection,
// 3 when the transaction is lost, 4 when it begins again, and 5 when all went well. 4192 is the number of the savepoint, and 4200 what the caller had at 112.

// Whether this task is one that can have the connection of its caller, and has not taken it.
fn @transaction_lends(task: int): bool {
    let attempt = @load(task + 336)
    attempt != 0 && @load(task + 288) == attempt + 48 && @load(attempt + 16) == 1 && @load(attempt + 4184) == 1
}

// The task whose transaction this one works in: the piece of a `mysql.transaction`, or who has begun it by hand.
fn @transaction_root(task: int): int {
    let mut root = task
    while @load(root + 384) == 3 { root = @load(root + 296) }
    root
}

fn @transaction_take(task: int): int {
    let mut from = @load(task + 296)
    while @transaction_lends(from) { from = @load(from + 296) }
    if @load(from + 168) == 0 { @mysql_unavailable()
    @mysql_stop(@word("The transaction around this `async.attempt` is over, as its connection to the database is gone.")) } // EACH: @mysql_refuse_busy(@load(from + 168))
    @transaction_taken(task)
}

// Each async.attempt around this one takes it first.
fn @transaction_taken(task: int): int {
    let attempt = @load(task + 336)
    let caller = @load(task + 296)
    let isFirst = @transaction_lends(caller)
    @store(attempt + 4184, 2)
    // Before anything is sent, as from here on it works in the transaction of others: see @mysql_limit.
    @store(task + 384, 3)
    let c = if isFirst { @transaction_taken(caller) } else { @load(caller + 168) }
    @store(attempt + 4200, if isFirst { 0 } else { @load(caller + 112) })
    @store(caller + 168, 0)
    @store(caller + 112, 0)
    // It is with the one that runs from now on, also when something goes wrong with it.
    @store(@get(46) + 168, c)
    let number = @load(c + 120) + 1
    @store(attempt + 4192, number)
    @store(c + 120, number)
    @mysql_command(c, 3, @join(@word("savepoint pep_"), @int_text(number)))
    @mysql_done(c)
    c
}

// The end of the piece of an async.attempt that has the connection. Its own pieces are over.
fn @transaction_return(attempt: int, isRight: bool) {
    let task = @get(46)
    let caller = @load(task + 296)
    // What the questions here make is behind the result, in the scratch memory of the caller.
    let mark = @get(0)
    if @load(attempt + 4184) != 4 {
        @store(attempt + 4184, 3)
        if @load(task + 168) != 0 { @guarded(@code(@transaction_put_back), if isRight { 1 } else { 0 }) }
    }
    @release(mark)
    let c = @load(task + 168)
    @store(caller + 168, c)
    @store(caller + 112, @load(attempt + 4200))
    if c != 0 { @store(c + 120, @load(attempt + 4192) - 1) }
    // Also when the connection was lost only while it was given back.
    if @load(task + 160) == 1 && @load(attempt + 80) == 0 { @store(attempt + 4208, 1) }
    @store(task + 168, 0)
    @store(task + 112, 0)
    @store(task + 384, 0)
}

fn @transaction_put_back(isRight: int) {
    let task = @get(46)
    let attempt = @load(task + 336)
    let c = @load(task + 168)
    @store(task + 192, @word("At the end of an async.attempt: "))
    // EACH: if @load(c + 136) == 1 { @store(c + 136, 0)
    // EACH: @mysql_leave_rows(c, true) }
    if @load(c + 8) == 1 {
        // Nobody knows what is still on its way.
        @mysql_close(c)
        return
    }
    if @load(c + 24) % 2 == 0 { return }
    if isRight == 0 {
        @mysql_command(c, 3, @join(@word("rollback to savepoint pep_"), @int_text(@load(attempt + 4192))))
        let packet = @mysql_packet(c)
        @store(c + 8, 0)
        if @load_byte(packet) != 0 { return }
    }
    @store(attempt + 4184, 5)
}

// Back in the caller, who cannot go on when the transaction is over. The attempt is what has told nobody why.
fn @transaction_goes_on(attempt: int) {
    if @load(attempt + 4184) == 4 { @leave() }
    if @load(attempt + 4184) != 3 { return }
    // When the time of one around this is over too, that is why.
    // ATTEMPT: @limit_look()
    let why = "MySQL has ended the transaction around this `async.attempt`, or its connection is gone, so nothing after it could be a part of it"
    let said = if @load(attempt + 80) == 0 { "" } else { @said_parts(@value(attempt + 72))[3] }
    if @load(attempt + 4208) == 1 { @mysql_unavailable() }
    // An attempt around that one says it only once.
    @async_stop(@word(if said == "" { why + "." } else if said.startsWith(why) { said } else { "{why}: {said}" }))
}

fn @transaction(work: int, tries: int, level: int): int {
    let place = @get(60)
    let group = @scratch(72)
    let mut left = tries
    while true {
        @fill(group, 0, 72)
        left -= 1
        @store(group + 16, 2)
        @store(group + 32, left)
        @store(group + 40, level)
        @set(60, place)
        // Here, as the piece would wait for one in a place for work, of which there are fewer than of requests.
        @mysql_connection()
        @async_alone(work, group)
        if @load(group + 24) == 0 { return group }
        // Those that were in each other's way should not meet again: a few milliseconds, and more each time.
        let random = @scratch(8)
        @call(318, random, 8, 0)
        // This is no pause of the program, which a signal cuts short.
        // STOPPING: let asked = @load(@get(46) + 368)
        // STOPPING: @store(@get(46) + 368, 0)
        time.sleep((1 + (@load(random) & 65535) % (20 * (tries - left))).toFloat() / 1000)
        // STOPPING: @store(@get(46) + 368, asked)
    }
}

fn @transaction_begin() {
    let task = @get(46)
    let starter = @load(task + 296)
    let c = @load(starter + 168)
    @transaction_give(c, starter, task, @code(@transaction_over))
    @store(task + 384, 1)
    @store(c + 120, 0)
    @mysql_called()
    // It is for the next one only, so each try says it.
    let level = @load(@load(task + 336) + 40)
    if level != 0 {
        @mysql_command(c, 3, level)
        @mysql_done(c)
    }
    @mysql_command(c, 3, @word("start transaction"))
    @mysql_done(c)
}

// A connection goes from one task to another, with what has to happen to it at the end of that.
fn @transaction_give(c: int, from: int, to: int, last: int) {
    @store(from + 168, 0)
    @store(from + 112, 0) // EACH: if @load(from + 840) != 0 { @store(from + 112, @code(@mysql_over)) }
    @store(to + 168, c)
    @store(to + 112, last) // EACH: if @load(to + 840) != 0 { @store(to + 112, @code(@mysql_over)) }
    @store(to + 120, c)
}

// The work has come to its end, or has failed.
fn @transaction_end(isRight: bool) {
    let task = @get(46)
    // What its own pieces find out counts too.
    while @load(task + 264) != 0 { @async_rest(task) }
    if @load(task + 280) == 1 { @leave() }
    let lost = if isRight { @async_lost(task) } else { 0 }
    if lost != 0 { @async_tell(lost) }
    // From here on it is not ended: nobody would know whether the `commit` was done.
    // ATTEMPT: if isRight && @limit_is_over() {
    // ATTEMPT: @set(60, @word("At the end of a transaction: "))
    // ATTEMPT: @limit_tell()
    // ATTEMPT: }
    // ATTEMPT: @store(task + 1056, 0)
    @store(task + 192, @word("At the end of a transaction: "))
    let c = @load(task + 168)
    if isRight {
        @mysql_command(c, 3, @word("commit"))
        let packet = @mysql_packet(c)
        @store(c + 8, 0)
        if @load_byte(packet) == 255 {
            @mysql_again(c, packet)
            @mysql_stop(@join(@word("MySQL: "), @mysql_said(c, packet)))
        }
        if @load_byte(packet) != 0 { @mysql_wrong(c) }
        @store(c + 24, 0)
        @transaction_give(c, task, @load(task + 296), @code(@mysql_end))
    } else { @transaction_back(c) }
    @store(task + 384, 0)
}

// Also after a deadlock, as after a lock that was not free in time only the statement is undone.
fn @transaction_back(c: int) {
    let task = @get(46)
    @mysql_command(c, 3, @word("rollback"))
    if @load_byte(@mysql_packet(c)) != 0 {
        @mysql_close(c)
        return
    }
    @store(c + 8, 0)
    @store(c + 24, 0)
    @transaction_give(c, task, @load(task + 296), @code(@mysql_end))
}

// The piece is over, and has not come to its end.
fn @transaction_over(c: int) {
    let task = @get(46)
    @store(task + 384, 0)
    if @load(task + 168) == c && @load(@load(task + 336) + 24) == 1 { @transaction_back(c) } else { @mysql_end(c) }
}

// MySQL has refused a statement. When that was because of others, and a try is left, this does not come back.
fn @mysql_again(c: int, packet: int) {
    let mut task = @get(46)
    let root = @transaction_root(task)
    if @load(root + 384) != 1 { return }
    let code = @mysql_code(packet)
    let group = @load(root + 336)
    if (code != 1213 && code != 1205) || @load(group + 32) == 0 { return }
    @store(c + 8, 0)
    // Each async.attempt on the way there is left too, one after the other.
    while task != root {
        @store(@load(task + 336) + 4184, 4)
        task = @load(task + 296)
    }
    @store(group + 24, 1)
    @leave()
}

// Statements that begin or end a transaction would end this one without a word.
fn @transaction_allows(sql: int) {
    if @load(@get(46) + 384) == 0 { return }
    let end = sql + 16 + @load(sql + 8)
    let mut from = sql + 16
    while from < end && @is_blank(@load_byte(from)) { from += 1 }
    let mut to = from
    while to < end && @mysql_is_letter(@load_byte(to)) { to += 1 }
    let isRollback = @mysql_is_word(from, to - from, @word("rollback"))
    if !isRollback && !@mysql_is_word(from, to - from, @word("commit")) && !@mysql_is_word(from, to - from, @word("start")) && !@mysql_is_word(from, to - from, @word("begin")) { return }
    // Back to a place in it is fine.
    if isRollback && @contains(@lower(sql), @word(" to ")) == 1 { return }
    @mysql_stop(@join(@word("`mysql.transaction` begins, commits and rolls back by itself. To roll back, let its function fail. Take this out: "), @mysql_start_of(sql)))
}

// Others do so too, such as `create table`. Then what came before would stay, and be done again after a deadlock.
fn @transaction_still(c: int, sql: int) {
    if @load(@get(46) + 384) != 0 && @load(c + 24) % 2 == 0 {
        @mysql_stop(@join(@word("This statement has ended the transaction and kept what it did so far, as MySQL does for some. Do it outside of `mysql.transaction`: "), @mysql_start_of(sql)))
    }
}
