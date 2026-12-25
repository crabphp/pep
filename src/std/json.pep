// json.write(value) and json.read(text). The compiler writes the code for each
// type they are used with, in Runtime.php, so here is only what can go wrong, and
// what has no type.

// `field` is where, such as `items[2].price` or `notes["a.b"]`, and empty for the text as a whole.
struct json.Problem { field: string, problem: string }

// The first problem, and all of them, that one included. After 100, and where the text is no JSON at all, it reads no further.
error json.Invalid { field: string, problem: string, problems: list<json.Problem> = [] }

// Whether it is JSON at all, whatever is in it, by the rules of json.read.
fn json.valid(text: string): bool {
    // The compiler does not see what the raw operations here use, so it is given back by hand.
    let mark = @get(0)
    @json_start(@word(text))
    @json_skip()
    if @json_next() != -1 { @json_fail(@word("")) }
    // The name of a field that nobody asked for is passed over without a look at its bytes.
    let isRight = @get(52) == 0 && text.isUtf8()
    @set(0, mark)
    isRight
}
