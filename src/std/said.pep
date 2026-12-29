// What a mistake said, for http.mistake and async.attempt.
//
// The machine code that ends a mistake puts it at the place in word 33 of the runtime too, if there is one, and its length in word
// 34. That is for the whole process, so whoever needs it takes a copy at once.

// Copies it behind the first 16 bytes of `kept`, which become a text.
fn @said_keep(kept: int) {
    let length = @get(34)
    @copy(kept + 16, @get(33), length)
    @store(kept + 8, length)
    // Cut off, or with bytes of others in it. It is likely to become JSON.
    if !@is_utf8(kept + 16, length) { for i in 0..length { if @load_byte(kept + 16 + i) > 126 { @store_byte(kept + 16 + i, 63) } } }
}

// The file, the line, the column and the message: `shop.pep:3:9  Division by zero.`, or without the last number, or without both.
fn @said_parts(said: string): list<string> {
    let all = if said.endsWith("\n") { said.slice(0, -1) } else { said }
    let end = all.indexOf("  ") ?? 0
    let mut place = all.slice(0, end).split(":")
    if place.len == 1 && place[0].endsWith(".pep") { return [place[0], "0", "0", all.slice(end + 2)] }
    let mut line = place.pop() ?? ""
    if line.toInt() == none { return ["", "0", "0", all] }
    let mut column = "0"
    if place.len > 1 && (place.last() ?? "").toInt() != none {
        column = line
        line = place.pop() ?? ""
    }
    [place.join(":"), line, column, all.slice(end + 2)]
}
