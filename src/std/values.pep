// Values for a statement of MySQL that are chosen while the program runs. A program gets this file when it names `mysql.Value`.
//
// Where one is wanted, the compiler makes it of an int, a float, a bool, a text, an enum, `none` or a list, in
// Lowering.php, which knows the order of the variants.

// In JSON it is the value itself. A number with a point or an exponent is a float there, and `[]` is a list of int. See Runtime.php.
enum mysql.Value {
    Null
    Int { value: int }
    Float { value: float }
    Bool { value: bool }
    Text { value: string }
    Ints { values: list<int> }
    Floats { values: list<float> }
    Bools { values: list<bool> }
    Texts { values: list<string> }
}

// Of what may be missing. In memory that is 0, the value itself or, for a number, where it is.
fn @mysql_maybe(value: int, number: int, isInMemory: int): int {
    // The variant without data is a part of the program: the 0 of an empty text.
    if value == 0 { return @word("") + 8 }
    let new = @scratch(16)
    @store(new, number)
    @store(new + 8, if isInMemory == 1 { value } else { @load(value) })
    new
}

// The texts of a list of an enum. `name` is the code that gives that of one.
fn @mysql_names(list: int, name: int): int {
    let count = @load(list + 8)
    let names = @scratch(16 + count * 8)
    @store(names, 0)
    @store(names + 8, count)
    for i in 0..count { @set_item(names, i, @invoke_code(name, @item(list, i), 0, 0)) }
    names
}

// The statement, the letters and the values, as @mysql_spread gives them, from a `list<mysql.Value>`.
fn @mysql_given(sql: int, all: int): int {
    let count = @load(all + 8)
    let kinds = @scratch(16 + count)
    let values = @scratch(16 + count * 8)
    @store(kinds, 0)
    @store(kinds + 8, count)
    @store(values, 0)
    @store(values + 8, count)
    for i in 0..count {
        let one = @item(all, i)
        let number = @load(one)
        let isList = number > 4
        let kind = if number == 0 { 84 } else { @load_byte(@word("ifbtifbt") + 15 + number) }
        var value = if number == 0 { 0 } else { @load(one + 8) }
        if isList {
            let json = if number == 5 { @code(@mysql_ints) } else if number == 6 { @code(@mysql_floats) } else if number == 7 { @code(@mysql_bools) } else { @code(@mysql_texts) }
            value = @mysql_list(sql, i, value, kind, json, 0)
        }
        @store_byte(kinds + 16 + i, if isList { 116 } else { kind })
        @set_item(values, i, value)
    }
    @mysql_spread(sql, kinds, values)
}

// Anywhere but in `in (?)` a list is JSON. All of them are called by their address, with three words.
fn @mysql_ints(list: int, _: int, _2: int): int {
    let values: list<int> = @value(list)
    @word(json.write(values))
}

fn @mysql_floats(list: int, _: int, _2: int): int {
    let values: list<float> = @value(list)
    @word(json.write(values))
}

fn @mysql_bools(list: int, _: int, _2: int): int {
    let values: list<bool> = @value(list)
    @word(json.write(values))
}

fn @mysql_texts(list: int, _: int, _2: int): int {
    let values: list<string> = @value(list)
    @word(json.write(values))
}
