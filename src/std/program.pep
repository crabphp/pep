// The program itself: what it was started with, and its end.
//
// Word 9 of the runtime is where Linux put all that: how many arguments, the
// place of each, a 0, and the place of each variable of the environment, and a 0.

// What stands after the name of the file: `pep run hello.pep Dau`.
fn program.args(): list<string> {
    let start = @get(9)
    var all: list<string> = []
    for i in 1..@load(start) {
        let from = @load(start + 8 + i * 8)
        let length = @find_byte(from, 0, 1048576)
        if !@is_utf8(from, length) { @stop(@word(""), @word("Argument {i} of the program is not UTF-8 text.")) }
        let argument: string = @value(@copied_text(from, length))
        all.push(argument)
    }
    all
}

// A variable of the environment, such as `DATABASE_URL`.
fn program.env(name: string): string? {
    let wanted = @word(name + "=")
    var at = @get(9) + 16 + @load(@get(9)) * 8
    while @load(at) != 0 {
        let from = @load(at)
        let length = @find_byte(from, 0, 1048576)
        if length > name.len && @equal(from, wanted + 16, name.len + 1) == 1 {
            let value = from + name.len + 1
            if !@is_utf8(value, length - name.len - 1) { return none }
            return @value(@copied_text(value, length - name.len - 1))
        }
        at += 8
    }
    none
}

// All that comes in on standard input, up to its end.
fn program.input(): string {
    let text = @scratch(16)
    var length = 0
    while true {
        let to = @scratch(65536)
        let count = @syscall(0, 0, text + 16 + length, 65536, 0, 0, 0)
        if count > 0 { length += count }
        @set(0, text + 16 + length)
        if count <= 0 && count != -4 { break }
    }
    @store(text, 0)
    @store(text + 8, length)
    if !@is_utf8(text + 16, length) { @stop(@word(""), @word("What came in is not UTF-8 text.")) }
    @value(text)
}

// Ends the program. 0 says that all went well.
fn program.exit(status: int) {
    @flush()
    @syscall(231, status, 0, 0, 0, 0, 0)
}
