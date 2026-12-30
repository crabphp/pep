// The rows of a statement one by one, as they come. A program gets this file when it names `mysql.each`.
//
// The connection is busy until the last row was read, so it is taken from the task while the function has a row: what that asks goes over
// another one. A task has the first of those that wait for this at 840, and each the next one at 56. In a transaction there is only one connection,
// and @mysql_connection refuses it. What follows EACH in a comment of a library file is for a program with this file.

// Calls `work` with each row, and gives how many there were. `convert` is the code that makes enums, lists and so on of the texts in a row, or 0. When
// `mayFail` is 1 and the function has failed, it leaves the number of the error in word 6 and gives what the function gave.
fn @mysql_each(sql: int, kinds: int, values: int, fields: int, convert: int, work: int, mayFail: int): int { @mysql_each_try(sql, kinds, values, fields, convert, work, mayFail, 1) }

fn @mysql_each_try(sql: int, kinds: int, values: int, fields: int, convert: int, work: int, mayFail: int, tries: int): int {
    let c = @mysql_connection()
    let packet = @mysql_ask(c, sql, kinds, values)
    if @load_byte(packet) == 255 {
        // AGAIN: @mysql_again(c, packet)
        @store(c + 8, 0)
        if @mysql_stands_alone(c, packet, sql, tries) { return @mysql_each_try(sql, kinds, values, fields, convert, work, mayFail, tries + 1) }
        @mysql_stop(@join(@word("MySQL: "), @mysql_said(c, packet)))
    }
    if @load_byte(packet) == 0 {
        @store(c + 8, 0)
        @mysql_stop(@word("This statement gives no rows. Use mysql.run for it."))
    }
    let columns = @mysql_width(c, packet)
    let isPlain = @load_byte(fields + 16) == 61
    let size = if isPlain { 1 } else { @mysql_lines(fields) }
    // As in @mysql_query.
    let map = @scratch(columns * 64)
    let mut found = 0
    for i in 0..columns { found += @mysql_column(c, map + i * 64, fields, isPlain && i == 0, isPlain) }
    if @load(c + 32) == 1 { @mysql_packet(c) }
    if found < size { @mysql_missing(c, map, columns, fields) }
    // The names, for messages: the rows come to where they are now.
    for i in 0..columns {
        let column = map + i * 64
        @store(column + 40, @copied_text(@load(column + 40), @load(column + 32)) + 16)
    }
    let task = @get(46)
    let isOpen = @load(c + 24) % 2 == 1
    let mut count = 0
    while true {
        @store(c + 144, 0)
        // Not again when the function has had a row.
        let row = @mysql_next(c, sql, if count == 0 { tries } else { 0 })
        if row == 0 { break }
        if row == 1 { return @mysql_each_try(sql, kinds, values, fields, convert, work, mayFail, tries + 1) }
        let mark = @get(0)
        let mut value = @mysql_row(c, row, map, columns, size, isPlain)
        if convert != 0 { value = @invoke_code(convert, value, 0, 0) }
        count += 1
        if !isOpen {
            @store(c + 56, @load(task + 840))
            @store(task + 840, c)
            @store(task + 168, 0)
        } // ATTEMPT AGAIN: if isOpen { @store(c + 136, 1) }
        let given = @invoke(work, value) // ATTEMPT AGAIN: @store(c + 136, 0)
        let problem = if mayFail == 1 { @get(6) } else { 0 }
        if !isOpen {
            if @load(task + 168) != 0 { @mysql_end(@load(task + 168)) }
            @store(task + 840, @load(c + 56))
            @store(task + 168, c)
            @store(task + 112, @code(@mysql_over))
            @store(task + 120, c)
        }
        if problem != 0 {
            @mysql_leave_rows(c, isOpen || task == 17592186044416)
            @set(6, problem)
            return given
        }
        @release(mark)
        // As if the function had made the mistake: in a transaction that goes on, @transaction_put_back reads the rest.
        // ATTEMPT: if @limit_is_over() {
        // ATTEMPT: @mysql_look(c)
        // ATTEMPT AGAIN: @store(c + 136, 1)
        // ATTEMPT: @limit_tell()
        // ATTEMPT: }
        // Others may be waiting, and the rows of a fast database are always there already.
        if count % 256 == 0 { @task_turn() }
    }
    @set(6, 0)
    count
}

// The next row, 0 after the last one, or 1 when the statement is to be sent again: see @mysql_stands_alone. What was read before it is gone then.
fn @mysql_next(c: int, sql: int, tries: int): int {
    let used = @load(c + 40)
    let left = @load(c + 48) - used
    if left == 0 || used > 1048576 {
        @copy(c + 25165824, c + 25165824 + used, left)
        @store(c + 40, 0)
        @store(c + 48, left)
    }
    let row = @mysql_packet(c)
    let mark = @load_byte(row)
    if mark == 255 {
        @store(c + 8, 0)
        // AGAIN: @mysql_again(c, row)
        if @mysql_stands_alone(c, row, sql, tries) { return 1 }
        @mysql_stop(@join(@word("MySQL: "), @mysql_said(c, row)))
    }
    if mark != 254 || @load(c + 80) >= 16777215 { return row }
    @mysql_ended(c, row)
    0
}

// The function wants no more rows, and MySQL sends the rest all the same. A connection with a transaction, or that of a script with all that was
// set there, is still needed, so they are read, but for 30 seconds in all: a database may have rows without end. Then that is a mistake, as what
// comes after would go without the transaction. Any other connection is closed when it would take long.
fn @mysql_leave_rows(c: int, isNeeded: bool) {
    let end = @mysql_seconds(c) + 30
    // For @mysql_wait. No MB gives more time.
    @store(c + 144, end)
    @store(c + 152, 1073741824)
    let mut rest = 0
    let mut count = 0
    while isNeeded || rest < 4194304 {
        if @mysql_next(c, 0, 0) == 0 { return }
        rest += @load(c + 80)
        count += 1
        // They may be there faster than this reads them, so that it never waits.
        if count % 256 == 0 {
            if @mysql_seconds(c) >= end { @mysql_lost(c, @word("The function of `mysql.each` has failed, and for 30 seconds the database still sent rows that nobody wants. Say with a `limit` how many there may be.")) }
            @task_turn()
        }
    }
    @mysql_close(c)
}

// The end of a task, in place of @mysql_end: after a mistake in such a function its connections are still busy.
fn @mysql_over(c: int) {
    let task = @get(46)
    while @load(task + 840) != 0 {
        let busy = @load(task + 840)
        @store(task + 840, @load(busy + 56))
        @mysql_close(busy)
    }
    @mysql_end(c)
}

// In a transaction there is no other connection for what a function asks that has a row.
fn @mysql_refuse_busy(c: int) {
    if @load(c + 8) == 1 { @mysql_stop(@word("The rows of `mysql.each` are still on their way, and a transaction has only one connection. Ask for all of it in one statement, such as with a `join`, or take the rows with `mysql.query`.")) }
}

// Those whose rows a script has when it gets a loop: see @mysql_watch in async.pep.
fn @mysql_watch_busy() {
    let mut c = @load(@get(46) + 840)
    while c != 0 {
        @watch(@load(c))
        c = @load(c + 56)
    }
}
