# Plan

## v0.1: a language you can write small programs in

1. **A real program.** `print(1 + 2 * 3)` goes through every stage and runs. Errors show the line and column.
2. **Logic.** Variables, `if`, loops, functions, `int` and `bool`.
3. **Data.** Strings, structs, lists, maps, `T?` and the memory rules.
4. **Choices and failures.** `enum`, `match`, `error`, `fails`, `catch` and `test`.
5. **Files.** Reading and writing them, and program arguments.

Step 3 is the hardest and gets the most testing. Errors that teach start in step 1, and `ceb guide` in step 2.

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
