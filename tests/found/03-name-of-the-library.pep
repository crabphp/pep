// A function, struct or error of your own with a name of the standard library: the compiler dies.
//
// What happens: "PHP Fatal error: Uncaught LogicException: http.pep:22: There is already a function `http.text`."
// with a trace of PHP, also from `pep check`. What should happen: a mistake with the place of the second one,
// such as "`http.text` belongs to the standard library. Give yours another name."
//
// Run it: php bin/pep check tests/found/03-name-of-the-library.pep
// The same with `struct http.Request { a: int }` and `error file.Problem { a: int }`.
// Found by: php tests/broken.php 2 25000 compiler (its programs have changed since). The branch `leak` has a fix (564d521).
fn http.text(body: string): string { body }

print(http.text("a"))
