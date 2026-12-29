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
