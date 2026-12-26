# Rules

- Pep is a programming language, not a web framework. No routes, controllers or HTTP attributes in the language.
- No GC, no C (compiler, assembler, linker or library), and no unsafe code outside the runtime.
- Built-in types are lowercase: `int`, `float`, `bool`, `string`, `list`, `map`.
- The compiler is PHP 8.4, with no 8.5 features, until it is rewritten in Pep.
- If the memory pass cannot prove a copy is unneeded, it copies.
- An error message says what to write instead.
- Run `php tests/run.php` before every commit. It starts the files in `tests/parts` side by side. It prints its seed; pass it back to repeat a failure, with the name of a part to run only that one.
- `taskset -c 2-3 php tests/http.php` keeps a test to those processors, with its servers too. On a machine that others use, run one test at a time.
- After a change to `src/std/http.pep`, `src/std/shared.pep` or to machine code also run `php tests/http.php`, and with `slow` when it is about time limits. When it is about connections or stopping, or `src/std/watch.pep`, also `php tests/restarts.php`.
- After a change to what reads a request, a form or an answer also run `php tests/fuzz.php 120` and `php tests/fuzz-client.php 60`. They print how to see the bytes of what they find.
- After a change to `client.pep`, `tls.pep`, `certificate.pep`, `keys.pep` or `cipher.pep` in `src/std` run `php tests/client.php`, and with the internet `php tests/online.php`.
- After a change to tasks or to `src/std/async.pep` also run `php tests/async.php`, and after one to tasks or to `src/std/mysql.pep` also `tests/mysql.php`, with a database that may be written to. Its first lines say how.
- After a change to what reads the answers of MySQL also run `php tests/fuzz-mysql.php 120`. It is a database that lies, and needs no real one.
- Between two places where a task may wait, others run. Never leave something half done in memory that tasks share.
- A new feature of the language also goes into the random programs in `tests/parts/random-memory.php`, in the same commit.
- A change to machine code or memory needs more than one run of the tests, with different seeds. Compare speed with `php bench/run.php`, and only when its answers agree.
- `docs/guide.md` describes only what works, and the tests run its examples. `docs/design.md` is what is planned.
- Keep `docs/` true: change the document in the same commit as the behavior, and never state a speed that was not measured.
