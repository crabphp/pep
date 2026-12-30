// The options of a command as a struct. A program gets this file when it names something of it.
//
// A field `dryRun` is the option `--dry-run`, and one of a single letter, such as `n`, is `-n`. The compiler gives the fields of the
// struct as text, `@fields_of`, and makes the struct out of the texts for each, `@read_texts`: see fieldsAsText() in Runtime.php.

// `words` is what stands without a name, `problems` what is wrong, a sentence for each, and `usage` how to write the command.
// `help` says that somebody asked for that, with `--help` or `-h`.
struct program.Options<T> { value: T, words: list<string> = [], problems: list<string> = [], usage: string = "", help: bool = false }

// Reads the options, and ends the program when there is something wrong, with all of it and the usage on standard error and the
// status 2. With `--help` it prints the usage and ends with 0. `use` is the start of the usage: the command and its words, which
// also says how many there may be.
fn program.options<T>(args: list<string>, use: string): program.Options<T> {
    // Only for its type.
    let nothing: T? = none
    let given: program.Options<T> = @options_read(args, use, @fields_of(nothing))
    if given.help {
        print(@usage_text(given.usage))
        program.exit(0)
    }
    if given.problems.len > 0 { program.wrongUse(given.problems.join("\n"), given.usage) }
    given
}

// The same without an end. What does not fit is what it is when it is left out, or nothing of its type.
fn program.readOptions<T>(args: list<string>, use: string = ""): program.Options<T> {
    let nothing: T? = none
    @options_read(args, use, @fields_of(nothing))
}

fn @options_read<T>(args: list<string>, use: string, about: string): program.Options<T> {
    let fields = @option_fields(about)
    let names = fields.map(fn(field) { @option_name(field[0]) })
    // What was given for each field, and for which something was wrong already.
    let mut texts: list<list<string>> = []
    for name in names { texts.push([]) }
    let mut known: list<int> = []
    let mut words: list<string> = []
    let mut problems: list<string> = []
    let mut help = false
    // What stands after an option that nobody knows may be its value, and no word.
    let mut isSure = true
    let mut at = 0
    while at < args.len {
        let word = args[at]
        at += 1
        if word == "--" {
            words += args.slice(at)
            break
        }
        // `-` alone is standard input for many commands, and `-5` a number.
        if word.len < 2 || word.byteAt(0) != 45 || (word.byteAt(1) >= 48 && word.byteAt(1) <= 57) || word.byteAt(1) == 46 {
            words.push(word)
            continue
        }
        let equals = word.indexOf("=")
        let name = word.slice(0, equals ?? word.len)
        let isNot = name.startsWith("--no-") && !names.contains(name)
        // An option of one letter has one `-`, and `--no-v` belongs to `-v`.
        let i = names.indexOf(if isNot { (if name.len == 6 { "-" } else { "--" }) + name.slice(5) } else { name }) ?? -1
        if i < 0 || (isNot && !fields[i][1].startsWith("b")) {
            if name == "--help" || name == "-h" {
                if equals == none { help = true } else { problems.push("{name} takes no value.") }
                continue
            }
            problems.push("There is no {name}." + @option_near(name, names))
            isSure = false
            continue
        }
        let kind = fields[i][1]
        if kind.startsWith("b") {
            // With a value it is said wrongly, and is what it is when left out.
            if equals != none {
                problems.push("{name} takes no value.")
                texts[i] = []
            } else {
                texts[i].push(if isNot { "false" } else { "true" })
            }
            continue
        }
        let mut text = ""
        if let end = equals {
            text = word.slice(end + 1)
        } else if at == args.len || args[at].startsWith("--") {
            problems.push("{name} needs a value.")
            known.push(i)
            // What came before for it does not count either.
            if !kind.contains("l") { texts[i] = [] }
            continue
        } else {
            text = args[at]
            at += 1
        }
        if text == "" && !kind.startsWith("t") {
            problems.push("{name} {@option_needs(fields[i])}, and got \"\".")
            known.push(i)
            if !kind.contains("l") { texts[i] = [] }
            continue
        }
        texts[i].push(text)
    }
    for i, field in fields {
        // A `bool` is there or not.
        if field[1].startsWith("bn") && texts[i].len == 0 { texts[i].push("false") }
    }
    let read: json.Read<T> = @read_texts(@option_texts(@word(fields), @word(texts)))
    for wrong in read.problems {
        let parts = wrong.field.split("[")
        let i = fields.map(fn(field) { field[0] }).indexOf(parts[0]) ?? 0
        if wrong.problem == "is missing" {
            if !known.contains(i) { problems.push("{names[i]} is missing.") }
            continue
        }
        let place = if parts.len > 1 { parts[1].slice(0, -1).toInt() ?? 0 } else { texts[i].len - 1 }
        problems.push("{names[i]} " + @text_problem(wrong.problem, texts[i][place]) + ".")
    }
    if isSure { if let problem = @words_problem(use, words) { problems.push(problem) } }
    let mut usage = [use].filter(fn(one) { one != "" })
    for i, field in fields { usage.push(@option_usage(names[i], field)) }
    program.Options { value: read.value, words, problems, usage: usage.join(" "), help }
}

// Whether there are as many words as in `notes add TEXT`: `ID...` is one or more, and one in `[ ]` may be left out. Where anything
// else stands behind the command, such as `count|sum`, only the program knows.
fn @words_problem(use: string, words: list<string>): string? {
    let parts = use.split(" ").filter(fn(part) { part != "" })
    let isGiven = fn(part: string): bool { part.lower() != part }
    if use.contains("|") { return none }
    let first = parts.indexOf(parts.find(isGiven) ?? "") ?? parts.len
    let given = parts.slice(first)
    if parts.len == 0 || !given.all(isGiven) { return none }
    let needed = given.filter(fn(part) { !part.startsWith("[") })
    if words.len < needed.len { return needed[words.len].replace(".", "") + " is missing." }
    if words.len > given.len && !given.any(fn(part) { part.endsWith("...") }) { return "There is no place for \"{words[given.len]}\"." }
    none
}

// The name, the letters and the texts of an enum, for each field.
fn @option_fields(about: string): list<list<string>> { about.lines().map(fn(line) { line.split("\t") }) }

fn @option_name(field: string): string {
    if field.len == 1 { return "-" + field }
    let mut name = "--"
    for letter in field.chars() {
        name += if letter == "_" { "-" } else if letter >= "A" && letter <= "Z" { "-" + letter.lower() } else { letter }
    }
    name
}

fn @option_needs(field: list<string>): string {
    if field[1].startsWith("i") { "needs a whole number" } else if field[1].startsWith("f") { "needs a number" } else { "needs one of " + field[2].replace("|", ", ") }
}

fn @option_usage(name: string, field: list<string>): string {
    let kind = field[1]
    if kind.startsWith("b") { return if kind.endsWith("y") { "[--no-" + name.slice(if name.len == 2 { 1 } else { 2 }) + "]" } else { "[{name}]" } }
    let all = name + " " + if kind.startsWith("t") { "TEXT" } else if kind.startsWith("e") { field[2] } else { "NUMBER" }
    if kind.contains("n") { return all }
    "[{all}]" + if kind.contains("l") { "..." } else { "" }
}

// For each field its text, or a list of them, or 0. Of an option that is there twice the last one counts.
fn @option_texts(fields: int, texts: int): int {
    let count = @load(fields + 8)
    let all = @scratch(count * 8 + 8)
    for i in 0..count {
        let given = @item(texts, i)
        let length = @load(given + 8)
        let kind = @item(@item(fields, i), 1)
        let mut value = 0
        if length > 0 && @find_byte(kind + 16, 108, @load(kind + 8)) < @load(kind + 8) {
            // Its items become the values, in their place.
            value = @scratch(16 + length * 8)
            @copy(value, given, 16 + length * 8)
        } else if length > 0 {
            value = @item(given, length - 1)
        }
        @store(all + i * 8, value)
    }
    all
}

// The option that was likely meant: one with few other letters, or one that starts like it, as `--tag` for a `-t`.
fn @option_near(name: string, names: list<string>): string {
    let isShort = name.len == 2
    let wanted = if isShort { "-" + name } else { name.lower() }
    let mut least = 1.max((wanted.len - 2) / 3) + 1
    let mut near = ""
    for one in names {
        let steps = if one.startsWith(wanted) { 0 } else if isShort { 9 } else if one.chars().sorted() == wanted.chars().sorted() { 1 } else { @text_distance(wanted, one) }
        if steps < least {
            least = steps
            near = one
        }
    }
    if near == "" { "" } else { " Did you mean {near}?" }
}

// How many letters have to be put in, taken out or changed.
fn @text_distance(a: string, b: string): int {
    if (a.len - b.len).abs() > 8 { return 9 }
    let mut row: list<int> = []
    for i in 0..b.len + 1 { row.push(i) }
    for i in 0..a.len {
        let mut before = row[0]
        row[0] = i + 1
        for j in 0..b.len {
            let above = row[j + 1]
            row[j + 1] = (before + if a.byteAt(i) == b.byteAt(j) { 0 } else { 1 }).min(above + 1).min(row[j] + 1)
            before = above
        }
    }
    row[b.len]
}
