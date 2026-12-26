// More ways to read JSON. A program gets this file when it names something of it, as most only need json.read.

// What json.readAll found: the value, in which everything that does not fit is what it is when it is left out, or nothing of
// its type, and what is wrong.
struct json.Read<T> { value: T, problems: list<json.Problem> = [] }

// Reads as much as fits. It fails only where nothing can be read: the text is no JSON, all of it is of another type, or 100
// things are wrong.
fn json.readAll<T>(text: string // STRICT: , mode: json.Mode = json.Mode.Loose
): json.Read<T> fails json.Invalid { // STRICT: @json_mode(mode)
    @json_read_all(text)? }

// The last value of json.read and json.readAll. With `Strict` a name that a struct does not have is a problem like any other.
enum json.Mode { Loose, Strict }

// What comes after STRICT in a comment is for a program that names `json.Mode`. Word 28 of the runtime has a 1 from here until the reading begins,
// and a 2 while it goes on.
fn @json_mode(mode: json.Mode) { @set(28, @load(@word(mode))) }

// A part of JSON as it is, for what a program passes on without a look at it. Only the library makes one, so `text` is always JSON: json.read of
// a field with this type, or of a whole text, and json.rawOf. The compiler reads and writes it, in Runtime.php.
struct json.Raw { text: string }

// Any value as such a part.
fn json.rawOf<T>(value: T): json.Raw { json.Raw { text: json.write(value) } }

// A field that can also be left out: `note: json.Field<string>` for a PATCH, where `null` is to empty it and one that is not there
// is to stay as it is. The compiler reads and writes it, in Runtime.php, and knows the order of these.
enum json.Field<T> {
    Missing
    Null
    Value { value: T }
}

// What something is after a change: as it was where the field was left out.
fn json.changed<T>(field: json.Field<T>, old: T?): T? {
    match field {
        Missing -> old
        Null -> none
        Value { value } -> value
    }
}

// Whether the field was there, also as `null`.
fn json.isThere<T>(field: json.Field<T>): bool {
    match field {
        Missing -> false
        _ -> true
    }
}

// The value alone, for who has asked json.isThere.
fn json.valueOf<T>(field: json.Field<T>): T? { json.changed(field, none) }

// What is wrong with a text that somebody wrote, an option or a field of CSV, with that text.
fn @text_problem(problem: string, text: string): string {
    if problem == "is not valid UTF-8" { return problem }
    (if problem.startsWith("is none of ") { "needs one of " + problem.slice(11) } else { problem }) + ", and got \"{text}\""
}
