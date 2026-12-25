// json.write(value) and json.read(text). The compiler writes the code for each
// type they are used with, in Runtime.php, so here is only what can go wrong.

// `field` is where, such as "items[2].price", and empty for the text as a whole.
error json.Invalid { field: string, problem: string }
