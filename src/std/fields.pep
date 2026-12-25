// More ways to read JSON. A program gets this file when it names something of it, as most only need json.read.

// What json.readAll found: the value, in which everything that does not fit is what it is when it is left out, or nothing of
// its type, and what is wrong.
struct json.Read<T> { value: T, problems: list<json.Problem> = [] }

// Reads as much as fits. It fails only where nothing can be read: the text is no JSON, all of it is of another type, or 100
// things are wrong.
fn json.readAll<T>(text: string): json.Read<T> fails json.Invalid { @json_read_all(text)? }
