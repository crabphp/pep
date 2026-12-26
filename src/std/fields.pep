// More ways to read JSON. A program gets this file when it names something of it, as most only need json.read.

// What json.readAll found: the value, in which everything that does not fit is what it is when it is left out, or nothing of
// its type, and what is wrong.
struct json.Read<T> { value: T, problems: list<json.Problem> = [] }

// Reads as much as fits. It fails only where nothing can be read: the text is no JSON, all of it is of another type, or 100
// things are wrong.
fn json.readAll<T>(text: string): json.Read<T> fails json.Invalid { @json_read_all(text)? }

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
