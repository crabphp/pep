// json.write(value) and json.read(text). The compiler writes the code for each
// type they are used with, in Runtime.php, so here is only what can go wrong.

// `field` is where, such as `items[2].price` or `notes["a.b"]`, and empty for the text as a whole.
struct json.Problem { field: string, problem: string }

// The first problem, and all of them, that one included. After 100, and where the text is no JSON at all, it reads no further.
error json.Invalid { field: string, problem: string, problems: list<json.Problem> = [] }
