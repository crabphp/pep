// Many rows in one statement: `insert into customers (name, email) values ?` and a list. A program gets this file when one of its texts has
// `values ?` in it.
//
// The compiler calls @mysql_rows in place of @mysql_list for a list that can be rows, and then @mysql_run_rows. What follows ROWS in a
// comment of a library file is for a program with this file.

// What goes in place of such a list: -2, the list, what is in a row, and the code for each value that is a text in a column, or 0. What is in a
// row is a text: a letter and a name for each field of a struct, or `=` and the letter of the values where a row is a list, or `-` and the letter where
// it is one value. The letter v is for a `mysql.Value`. `about` has that text, the codes and the rest of what @mysql_list gets.
fn @mysql_rows(sql: int, number: int, list: int, about: int): int {
    if @mysql_find_in(sql, number) > -3 { return @mysql_list(sql, number, list, @item(about, 2), @item(about, 3), @item(about, 4)) }
    if list == 0 {
        @mysql_called()
        @mysql_stop(@word("These rows are `none`. Write `?? []` after them, for a list with nothing in it."))
    }
    let rows = @scratch(32)
    @store(rows, -2)
    @store(rows + 8, list)
    @store(rows + 16, @item(about, 0))
    @store(rows + 24, @item(about, 1))
    rows
}

// Like @mysql_run, with rows among the values. They go in statements of up to 1000 rows or about 1 MB. More than one of them is still all
// or nothing: in a transaction with a savepoint, and otherwise in one of their own, which begins again after a deadlock like mysql.transaction.
fn @mysql_run_rows(sql: int, kinds: int, values: int, duplicate: int): int {
    let given = @load(kinds + 8)
    let mut which = 0
    while which < given && (@load_byte(kinds + 16 + which) != 116 || @load(@item(values, which)) != -2) { which += 1 }
    if which == given { return @mysql_run(sql, kinds, values, duplicate) }
    @mysql_called()
    @mysql_find_in(sql, -1)
    if @get(61) != given { @mysql_wrong_count(sql, @get(61), given) }
    let place = -3 - @mysql_find_in(sql, which)
    let list = @load(@item(values, which) + 8)
    let count = @load(list + 8)
    let done = @scratch(16)
    @fill(done, 0, 16)
    // For each column: 0 where its value is in a row, 8 the letter, 16 the code.
    let columns = @mysql_places(sql, place, @item(values, which), list)
    let width = @load(columns)
    if count == 0 {
        @set(6, 0)
        return done
    }
    let mut most = (65536 - given) / width
    if most > 1000 { most = 1000 }
    if most > (60000 - @load(sql + 8)) / (width * 2 + 2) { most = (60000 - @load(sql + 8)) / (width * 2 + 2) }
    if most < 1 { most = 1 }
    // The one that is sent again and again.
    let full = if count > most { @mysql_with_rows(sql, place, width, most) } else { 0 }
    let mut way = 0
    let mut from = 0
    let mut tries = 1
    while from < count {
        let mark = @get(0)
        let room = given - 1 + most * width
        let newKinds = @scratch(16 + room)
        let newValues = @scratch(16 + room * 8)
        for i in 0..which {
            @store_byte(newKinds + 16 + i, @load_byte(kinds + 16 + i))
            @set_item(newValues, i, @item(values, i))
        }
        let mut to = which
        let mut size = 0
        let mut rows = 0
        while rows < most && from + rows < count {
            size += @mysql_put_row(@item(list, from + rows), from + rows, columns, @item(values, which), newKinds, newValues, to)
            if rows > 0 && size > 1048576 { break }
            to += width
            rows += 1
        }
        for i in which + 1..given {
            @store_byte(newKinds + 16 + to, @load_byte(kinds + 16 + i))
            @set_item(newValues, to, @item(values, i))
            to += 1
        }
        @store(newKinds, 0)
        @store(newKinds + 8, to)
        @store(newValues, 0)
        @store(newValues + 8, to)
        if from == 0 && rows < count { way = @mysql_begin_rows() }
        let text = if rows == most && full != 0 { full } else { @mysql_with_rows(sql, place, width, rows) }
        let one = @mysql_try(text, newKinds, newValues, duplicate, if way == 1 && tries < 3 { 0 } else { 1 })
        if one == 0 {
            // All that came before went with it, or goes now.
            @mysql_end_rows(@word("rollback"))
            @fill(done, 0, 16)
            from = 0
            tries += 1
            @release(mark)
            continue
        }
        let problem = @get(6)
        // Every other number of rows is another statement, and few of them come again.
        if rows > 16 && text != full { @mysql_drop(text) }
        if problem != 0 {
            if way != 0 { @mysql_end_rows(if way == 1 { @word("rollback") } else { @word("rollback to savepoint pep_rows") }) }
            @set(6, problem)
            return one
        }
        @store(done, @load(done) + @load(one))
        if from == 0 { @store(done + 8, @load(one + 8)) }
        from += rows
        @release(mark)
    }
    if way == 1 { @mysql_end_rows(@word("commit")) }
    @set(6, 0)
    done
}

// 1 for a transaction of its own, and 2 for a savepoint in the one that is open.
fn @mysql_begin_rows(): int {
    let c = @mysql_connection()
    let isOpen = @load(c + 24) % 2 == 1
    @mysql_command(c, 3, if isOpen { @word("savepoint pep_rows") } else { @word("start transaction") })
    @mysql_done(c)
    if isOpen { 2 } else { 1 }
}

fn @mysql_end_rows(command: int) {
    let c = @mysql_connection()
    @mysql_command(c, 3, command)
    @mysql_done(c)
}

// The statement with so many rows in place of the `?`.
fn @mysql_with_rows(sql: int, place: int, width: int, rows: int): int {
    let size = rows * (width * 2 + 2) - 1
    let text = @scratch(16 + @load(sql + 8) - 1 + size)
    @store(text, 0)
    @store(text + 8, @load(sql + 8) - 1 + size)
    @copy(text + 16, sql + 16, place)
    let mut to = text + 16 + place
    for i in 0..rows {
        for j in 0..width {
            @store_byte(to, if j == 0 { 40 } else { 44 })
            @store_byte(to + 1, 63)
            to += 2
        }
        @store_byte(to, 41)
        // After the last row, what comes next takes its place.
        @store_byte(to + 1, 44)
        to += 2
    }
    @copy(to - 1, sql + 17 + place, @load(sql + 8) - place - 1)
    text
}

// The letters and values of a row, and about how many bytes they are.
fn @mysql_put_row(row: int, number: int, columns: int, about: int, kinds: int, values: int, at: int): int {
    let width = @load(columns)
    let first = @load_byte(@load(about + 16) + 16)
    if first == 61 && @load(row + 8) != width {
        let start = @join(@join(@word("These rows have values for "), @int_text(width)), @word(" columns, and the one at "))
        @mysql_stop(@join(@join(start, @int_text(number)), @join(@join(@word(" for "), @int_text(@load(row + 8))), @word("."))))
    }
    let mut size = 0
    for j in 0..width {
        let column = columns + 8 + j * 24
        let mut kind = @load(column + 8)
        let mut value = if first == 45 { row } else { @load(row + @load(column)) }
        if kind == 118 {
            // A `mysql.Value`, in the order of its variants. A list in it is JSON.
            let one = value
            let variant = if one == 0 { 0 } else { @load(one) }
            kind = if variant == 0 { 84 } else if variant > 4 { 116 } else { @load_byte(@word("ifbt") + 15 + variant) }
            value = if variant == 0 { 0 } else { @load(one + 8) }
            if variant > 4 { value = @mysql_json_of(variant, value) }
        } else if @load(column + 16) != 0 { value = @invoke_code(@load(column + 16), value, 0, 0) }
        if (kind == 116 || kind == 84) && value != 0 { size += @load(value + 8) }
        size += 10
        @store_byte(kinds + 16 + at + j, kind)
        @set_item(values, at + j, value)
    }
    size
}

// How many columns there are, and for each what @mysql_put_row wants to know.
fn @mysql_places(sql: int, place: int, about: int, list: int): int {
    let fields = @load(about + 16)
    let codes = @load(about + 24)
    let first = @load_byte(fields + 16)
    let names = @mysql_columns(sql, place)
    if first == 61 || first == 45 {
        let width = if names != 0 { @load(names + 8) } else if first == 45 { 1 } else if @load(list + 8) == 0 { 1 } else { @load(@item(list, 0) + 8) }
        if width == 0 { @mysql_stop(@word("There is nothing in the first of these rows.")) }
        if first == 45 && width != 1 { @mysql_stop(@join(@join(@word("Each of these rows is one value, and this statement has "), @int_text(width)), @word(" columns. Give a list of structs or of lists."))) }
        let columns = @scratch(8 + width * 24)
        @store(columns, width)
        for j in 0..width {
            @store(columns + 8 + j * 24, 16 + j * 8)
            @store(columns + 16 + j * 24, @load_byte(fields + 17))
            @store(columns + 24 + j * 24, @item(codes, 0))
        }
        return columns
    }
    if names == 0 { @mysql_stop(@word("Which field goes into which column is said by their names, so write the columns: `insert into users (name, email) values ?`.")) }
    let width = @load(names + 8)
    let columns = @scratch(8 + width * 24)
    @store(columns, width)
    for j in 0..width {
        let name = @item(names, j)
        let end = fields + 16 + @load(fields + 8)
        let mut line = fields + 16
        let mut number = 0
        while line < end {
            let size = @find_byte(line, 10, end - line)
            if size - 1 == @load(name + 8) && @equal(line + 1, name + 16, size - 1) == 1 { break }
            line += size + 1
            number += 1
        }
        if line >= end { @mysql_stop(@join(@join(@word("This statement has a column `"), name), @word("`, and the rows have no field with that name."))) }
        @store(columns + 8 + j * 24, number * 8)
        @store(columns + 16 + j * 24, @load_byte(line))
        @store(columns + 24 + j * 24, @item(codes, number))
    }
    columns
}

// The names in the parentheses before the word `values`, as a list, or 0 when there are none.
fn @mysql_columns(sql: int, place: int): int {
    // A copy with spaces for its comments and a `'` for what is in quotes, as @mysql_find_in reads them: where one ends is not seen from behind,
    // and a comma or a `(` in one is no part of the list.
    let text = sql + 16
    let from = @scratch(place + 8)
    let mut at = 0
    while at < place {
        let byte = @load_byte(text + at)
        let next = if at + 1 < place { @load_byte(text + at + 1) } else { 0 }
        let mut after = at + 1
        let mut fill = byte
        if byte == 35 || (byte == 45 && next == 45 && (at + 2 == place || @load_byte(text + at + 2) <= 32)) {
            after = at + @find_byte(text + at, 10, place - at)
            fill = 32
        } else if byte == 47 && next == 42 {
            after = at + 3
            while after < place && !(@load_byte(text + after) == 47 && @load_byte(text + after - 1) == 42) { after += 1 }
            after += 1
            fill = 32
        } else if byte == 34 || byte == 39 {
            while after < place && @load_byte(text + after) != byte { after += if @load_byte(text + after) == 92 { 2 } else { 1 } }
            after += 1
            fill = 39
        } else if byte == 96 {
            while after < place && @load_byte(text + after) != 96 { after += 1 }
            after += 1
            fill = 0
        }
        if after > place || after <= at { after = place }
        for i in at..after { @store_byte(from + i, if fill == 0 { @load_byte(text + i) } else { fill }) }
        at = after
    }
    // The `)` before the `?` that has only the word and spaces after it.
    let mut end = place - 1
    while end >= 0 && (@load_byte(from + end) <= 32 || @mysql_is_letter(@load_byte(from + end))) { end -= 1 }
    if end < 0 || @load_byte(from + end) != 41 { return 0 }
    at = end
    let mut count = 1
    while at >= 0 && @load_byte(from + at) != 40 {
        if @load_byte(from + at) == 44 { count += 1 }
        at -= 1
    }
    // `partition (p0)` names no columns.
    let mut word = at
    while word > 0 && @load_byte(from + word - 1) <= 32 { word -= 1 }
    if word >= 9 && @mysql_is_word(from + word - 9, 9, @word("partition")) && (word == 9 || !@mysql_is_letter(@load_byte(from + word - 10))) { return 0 }
    let names = @scratch(16 + count * 8)
    @store(names, 0)
    @store(names + 8, count)
    at += 1
    for i in 0..count {
        let mut last = at
        while last < end && @load_byte(from + last) != 44 { last += 1 }
        let next = last + 1
        while last > at && (@load_byte(from + last - 1) <= 32 || @load_byte(from + last - 1) == 96) { last -= 1 }
        let mut start = last
        while start > at && @mysql_is_letter(@load_byte(from + start - 1)) { start -= 1 }
        @set_item(names, i, @copied_text(from + start, last - start))
        at = next
    }
    names
}

// Forgets a statement that was prepared just now, here and in MySQL.
fn @mysql_drop(text: int) {
    let c = @load(@get(46) + 168)
    let count = @load(c + 64)
    let last = c + 992 + count * 32
    let length = @load(text + 8)
    if count == 0 || @load(last + 8) != length || @equal(@load(last), text + 16, length) == 0 { return }
    @mysql_begin(c)
    let to = @mysql_output(c)
    @store_byte(to, 25)
    @store(to + 1, @load(last + 16))
    // Without an answer.
    @mysql_send(c, to + 5)
    @store(c + 8, 0)
    @store(c + 64, count - 1)
    @store(c + 72, @load(c + 72) - length)
}

// The JSON of a list in a `mysql.Value`, by the number of its variant.
fn @mysql_json_of(variant: int, list: int): int {
    if variant == 5 { @mysql_ints(list, 0, 0) } else if variant == 6 { @mysql_floats(list, 0, 0) } else if variant == 7 { @mysql_bools(list, 0, 0) } else { @mysql_texts(list, 0, 0) }
}
