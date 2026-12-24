# Plan

## v0.1: a language you can write small programs in

1. **A real program (done).** `print(1 + 2 * 3)` goes through every stage and runs. Errors show the line and column.
2. **Logic (done).** Variables, `if`, loops, functions, `int` and `bool`.
3. **Memory proof (done).** `string`, `struct` and `list`, with the memory pass, a runtime written in Ceb, and the checking mode. The rules held. Text is slower than in PHP; see [the numbers](architecture.md#goals-to-measure).

   Before or after step 4, two pieces of speed work that this showed: storing without copying when the old value is not used again, and not compiling the runtime anew on every run.
4. **Failures.** `error`, `fails`, `?` and `catch`, with their ways out of a scope.
5. **The rest of the language.** `T?`, `map` with `int` and `string` keys, `enum`, `match` and `test`.
6. **Files.** Reading and writing them, and program arguments.

Errors that teach start in step 1, and `ceb guide` in step 2.

Not in v0.1: `float`, `ceb fmt`, more than one file, and functions as values.

v0.1 is done when:

- the example in the README runs;
- the memory tests in [memory](memory.md) pass;
- build and run times are measured against PHP and written down;
- an agent has tried the fixed set of tasks, with the result written down.

## Later, in this order

1. Sockets, waiting on many connections, and an HTTP library
2. JSON
3. MySQL
4. The compiler rewritten in Ceb

A web framework, such as a Crab written in Ceb, is a separate project.

## Not planned

Operating systems, embedded devices, games and heavy numeric work.
