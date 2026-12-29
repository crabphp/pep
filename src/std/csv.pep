// Comma-separated values, one record in each line. Nothing here reads a file: the line comes from `file.line`, `program.line`
// or anywhere else, so a file of any size needs no memory.

// `problem` says what is wrong with the line, and `record` is the number that the call gave for it.
error csv.Invalid { problem: string, record: int = 0 }

// The fields of a line. A field may stand in quotes, and has to when a comma or a quote is in it, which is then doubled.
fn csv.fields(line: string, record: int = 0): list<string> fails csv.Invalid {
    let from = @word(line) + 16
    // Some programs start a file with three bytes that say it is UTF-8.
    let start = if line.len > 2 && @load_byte(from) == 239 && @load_byte(from + 1) == 187 && @load_byte(from + 2) == 191 { 3 } else { 0 }
    let end = if line.len > start && @load_byte(from + line.len - 1) == 13 { line.len - 1 } else { line.len }
    if @find_byte(from, 34, line.len) == line.len { return if start == 0 && end == line.len { line.split(",") } else { line.slice(start, end).split(",") } }
    let place = @scratch(8)
    let all = @csv_fields(from + start, from + end, place)
    if all == 0 {
        // Which field, and why.
        let number = @load(place) / 4
        let why = match @load(place) % 4 {
            1 -> "has a quote that is not closed on this line"
            2 -> "goes on after its last quote. A quote in a field is written twice"
            _ -> "has a quote in it, and does not stand in quotes"
        }
        fail csv.Invalid { problem: "field {number} {why}", record }
    }
    @value(all)
}

// A list of texts, or 0, and then the number of the field times 4 and what is wrong are at `place`.
fn @csv_fields(from: int, end: int, place: int): int {
    let mut count = 1
    let mut at = from
    while at < end {
        at += @find_byte(at, 44, end - at) + 1
        if at <= end { count += 1 }
    }
    // Commas in quotes make some of these places too many.
    let list = @scratch(16 + count * 8)
    @store(list, 0)
    count = 0
    at = from
    while true {
        let mut field = 0
        if at < end && @load_byte(at) == 34 {
            field = @scratch(16)
            let to = field + 16
            // It gets no longer, and nothing else takes scratch memory meanwhile.
            @scratch(end - at)
            let mut length = 0
            at += 1
            while true {
                let size = @find_byte(at, 34, end - at)
                if at + size >= end {
                    @store(place, (count + 1) * 4 + 1)
                    return 0
                }
                @copy(to + length, at, size)
                length += size
                at += size + 1
                if at == end || @load_byte(at) != 34 { break }
                @store_byte(to + length, 34)
                length += 1
                at += 1
            }
            if at < end && @load_byte(at) != 44 {
                @store(place, (count + 1) * 4 + 2)
                return 0
            }
            @store(field, 0)
            @store(field + 8, length)
            @set(0, field + 16 + (length + 7) / 8 * 8)
        } else {
            let size = @find_byte(at, 44, end - at)
            if @find_byte(at, 34, size) < size {
                @store(place, (count + 1) * 4 + 3)
                return 0
            }
            field = @copied_text(at, size)
            at += size
        }
        @set_item(list, count, field)
        count += 1
        if at == end { break }
        at += 1
    }
    @store(list + 8, count)
    list
}

// A line as a struct, whose fields get the columns with their names. `header` is the list of all columns.
fn csv.read<T>(line: string, header: list<string>, record: int = 0): T fails csv.Invalid {
    let nothing: T? = none
    let row = csv.fields(line, record)?
    if row.len != header.len { fail csv.Invalid { problem: "has {row.len} field{if row.len == 1 { "" } else { "s" }}, and the header {header.len}", record } }
    let read: json.Read<T> = @read_texts(@csv_texts(@word(row), @word(header), @word(@fields_of(nothing))))
    if read.problems.len > 0 {
        let all = read.problems.map(fn(wrong) {
            let column = header.indexOf(wrong.field)
            if let at = column { "{wrong.field} " + if wrong.problem == "is missing" { wrong.problem } else { @text_problem(wrong.problem, row[at]) } } else { "there is no column {wrong.field}" }
        })
        fail csv.Invalid { problem: all.join("; "), record }
    }
    read.value
}

// The text of each field of the struct, or 0 where no column has its name. `about` has a line for each, which starts with that.
fn @csv_texts(row: int, header: int, about: int): int {
    let count = @load(header + 8)
    // No field has a line of less than four bytes.
    let texts = @scratch(@load(about + 8) * 2 + 8)
    let mut to = texts
    let mut at = about + 16
    let end = at + @load(about + 8)
    while at < end {
        let length = @find_byte(at, 9, end - at)
        let mut text = 0
        for i in 0..count {
            let name = @item(header, i)
            if @load(name + 8) == length && @equal(name + 16, at, length) == 1 {
                text = @item(row, i)
                // `to`: a `string?`, for which an empty field is none, as in most files.
                if @load(text + 8) == 0 && @load_byte(at + length + 1) == 116 && @load_byte(at + length + 2) == 111 { text = 0 }
                break
            }
        }
        @store(to, text)
        to += 8
        at += @find_byte(at, 10, end - at) + 1
    }
    texts
}

// A line for these values, without its end. Only what needs it stands in quotes.
fn csv.line(values: list<string>): string {
    // One field with nothing in it would be an empty line, which many programs pass over.
    if values.len == 1 && values[0] == "" { return "\"\"" }
    values.map(fn(value) { if value.contains(",") || value.contains("\"") || value.contains("\n") || value.contains("\r") { "\"" + value.replace("\"", "\"\"") + "\"" } else { value } }).join(",")
}

// The value for a file that people open in a spreadsheet, which takes what starts with one of these signs for a formula and works it out. With a `'`
// before it, it is a text there. Whoever reads the file gets that sign too, so it is only for what strangers have written, and not for numbers.
fn csv.asText(value: string): string {
    if ["=", "+", "-", "@", "\t", "\r", "\n"].any(fn(sign) { value.startsWith(sign) }) { "'" + value } else { value }
}
