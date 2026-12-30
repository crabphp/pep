// Runtime side of the pinned image. No program supplies a pointer, including
// a package named sqlite. The result buffer belongs to the image until the
// next call. Copy it before any code that can wait or enter SQLite again.
struct SqliteReply {
    code: int, changed: int, id: int, problem: string
    rows: list<list<string?>>
}

fn sqliteRequest(op: int, key: int, timeout: int, path: string, sql: mysql.Sql, values: list<mysql.Value>): SqliteReply {
    let request = @scratch(48)
    @store(request, op)
    @store(request + 8, key)
    @store(request + 16, timeout)
    @store(request + 24, @word(path))
    @store(request + 32, @word(sql))
    @store(request + 40, @word(values))
    let reply = @invoke_code(536870912, request, 0, 0)
    let count = @load(reply + 32)
    let columns = @load(reply + 24)
    let all = @scratch(16 + count * 8)
    @store(all, 0)
    @store(all + 8, count)
    let mut cell = @load(reply + 40)
    for i in 0..count {
        let row = @scratch(16 + columns * 8)
        @set_item(all, i, row)
        @store(row, 0)
        @store(row + 8, columns)
        for j in 0..columns {
            let n = @load(cell + 8)
            @set_item(row, j, if n < 0 { 0 } else { @copied_text(cell + 16, n) })
            cell = @load(cell)
        }
    }
    SqliteReply {
        code: @load(reply), changed: @load(reply + 8), id: @load(reply + 16)
        problem: @value(@copied_text(reply + 48, @find_byte(reply + 48, 0, 512)))
        rows: @value(all)
    }
}

// What a piece of work has begun
//
// In the package a transaction, a part, a read and an `each` are an async.attempt each. The task of that piece knows at 848 the number that it
// begins them with, or 0, at 856 the handle that counts in it, or 0, as in an `each`, at 864 the handle of the database that means
// this one there, and has at 872 the 48 bytes of a request. All that is one word is a number that SQLite gave: never an address.

// From here on what this piece begins with the number that this gives is taken back when it is over and has not said sqliteEnded().
fn sqliteBegins(): int {
    let from = sqliteRequest(13, 0, 0, "", "", []).id
    @store(@get(46) + 848, from)
    from
}

// It has begun a transaction, a part of one or a read. From here on the handle of the database, `of`, means `key` in it.
fn sqliteBegan(key: int, of: int, isReading: bool) {
    let task = @get(46)
    @store(task + 856, key * 2 + if isReading { 1 } else { 0 })
    @store(task + 864, of)
}

fn sqliteEnded() { @fill(@get(46) + 848, 0, 24) }

// At the end of a piece whose own pieces are over. A mistake runs no `defer`, and when the time of an async.attempt around the caller is over
// or another piece of the caller has made a mistake, the caller does not go on either. So it happens here and not in the package. It takes no
// scratch memory, as there may be none left.
fn @sqlite_over(task: int) {
    let request = task + 872
    @fill(request, 0, 48)
    @store(request, 14)
    @store(request + 8, @load(task + 848))
    @fill(task + 848, 0, 24)
    @invoke_code(536870912, request, 0, 0)
}

// The task whose transaction, part or read this one works in, or 0. As with MySQL that is the function of an async.attempt or a transaction in it too,
// for which its caller does nothing but wait, and no piece of async.start or async.map.
fn @sqlite_inside(): int {
    let mut task = @get(46)
    while @load(task + 856) == 0 {
        let group = @load(task + 336)
        if group == 0 || @load(task + 288) != group + 48 { return 0 }
        task = @load(task + 296)
    }
    task
}

// What this handle means here: the transaction, part or read that this piece is in for that of the database, and else itself.
fn sqliteMeans(key: int): int {
    let task = @sqlite_inside()
    if task != 0 && @load(task + 864) == key { @load(task + 856) / 2 } else { key }
}

// 0 outside of any, 1 in a transaction and 2 in a read.
fn sqliteInside(): int {
    let task = @sqlite_inside()
    if task == 0 { 0 } else { 1 + @load(task + 856) % 2 }
}

// The handle of the database in what this piece is in, or 0.
fn sqliteOf(): int {
    let task = @sqlite_inside()
    if task == 0 { 0 } else { @load(task + 864) }
}

// A row, whose first problem is what it fails with.
fn sqliteRow<T>(names: list<string?>, row: list<string?>): T fails json.Invalid {
    let nothing: T? = none
    let about = @columns_of(nothing)
    // No field has a line of less than three bytes.
    let texts = @scratch(about.len * 3 + 8)
    let mut at = @word(about) + 16
    let end = at + about.len
    let mut to = texts
    while at < end {
        let length = @find_byte(at, 9, end - at)
        let mut found = if length == 0 { 0 } else { -1 }
        for i in 0..if length == 0 { 0 } else { names.len } {
            let name = @item(@word(names), i)
            if name != 0 && @load(name + 8) == length && @equal(name + 16, at, length) == 1 {
                if found >= 0 { fail json.Invalid { field: @value(@copied_text(at, length)), problem: "is the name of two columns of this result. Give each a name of its own with AS." } }
                found = i
            }
        }
        if found < 0 || found >= row.len { fail json.Invalid { field: @value(@copied_text(at, length)), problem: "is a field of the struct, and the result has no column with that name. Names are compared as they are written, also large and small letters." } }
        let cell = @item(@word(row), found)
        // For a form an empty text is a field that was not filled in. Here it is a value that is there, and no number:
        // a byte that no number, bool or name has makes the reader say so.
        @store(to, if cell != 0 && @load(cell + 8) == 0 && @load_byte(at + length + 1) == 118 { @word("?") } else { cell })
        to += 8
        at += length + 3
    }
    let read: json.Read<T> = @read_columns(texts)
    if let first = read.problems.get(0) { fail json.Invalid { field: first.field, problem: first.problem, problems: read.problems } }
    read.value
}

// Packages before v0.23.0 call this in place of sqliteRow.
// Same generated field readers as CSV. Unlike CSV an empty text and NULL differ.
fn sqliteDecode<T>(names: list<string?>, row: list<string?>): json.Read<T> {
    let nothing: T? = none
    let fields = @fields_of(nothing)
    let texts = @scratch(fields.len * 2 + 8)
    // @read_texts validates UTF-8. For string fields pass a placeholder
    // and install the original bytes at the corresponding word afterwards.
    let bytes = @scratch(fields.len * 2 + 8)
    let mut at = @word(fields) + 16
    let end = at + fields.len
    let mut to = texts
    while at < end {
        let n = @find_byte(at, 9, end - at)
        let name: string = @value(@copied_text(at, n))
        if @load_byte(at + n + 2) == 108 { @stop(@place(@word("")), @word("Read one value per SQLite column, without a list.")) }
        let mut found = -1
        for i in 0..names.len {
            if (names[i] ?? "") == name {
                if found >= 0 { @stop(@place(@word("")), @word("Two columns of this result are called `{name}`. Give each a name of its own with AS.")) }
                found = i
            }
        }
        if found < 0 || found >= row.len { @stop(@place(@word("")), @word("The struct has a field `{name}`, and the result has no column with that name. Names are compared as they are written, also large and small letters.")) }
        let cell = @word(row[found])
        let binary = @load_byte(at + n + 1) == 116 && cell != 0
        @store(bytes + (to - texts), if binary { cell } else { 0 })
        // For a form an empty text is a field that was not filled in. Here it is a value that is there, and no number:
        // a byte that no number, bool or name has makes the reader say so.
        let isEmpty = !binary && cell != 0 && @load(cell + 8) == 0
        @store(to, if binary { @word("") } else if isEmpty { @word("?") } else { cell })
        to += 8
        at += @find_byte(at, 10, end - at) + 1
    }
    let read: json.Read<T> = @read_texts(texts)
    let record = @word(read.value)
    for i in 0..((to - texts) / 8) {
        let cell = @load(bytes + i * 8)
        if cell != 0 { @store(record + i * 8, cell) }
    }
    read
}
