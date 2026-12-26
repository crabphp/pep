// A query or a form as a struct. A program gets this file when it names something of it, as many are fine with http.values.

// Reads what comes after the `?`, or the body of a form in the same form, into a struct with a field for each name. It never
// fails: what does not fit is what it is when it is left out, or nothing of its type, and stands in `problems`. The compiler
// writes the code for each struct, in Runtime.php.
fn http.readValues<T>(text: string): json.Read<T> { @http_read_values(text) }
