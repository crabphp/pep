# Plan

## v0.1: a language you can write small programs in

1. **A real program (done).** `print(1 + 2 * 3)` goes through every stage and runs. Errors show the line and column.
2. **Logic (done).** Variables, `if`, loops, functions, `int` and `bool`.
3. **Memory proof (done).** `string`, `struct` and `list`, with the memory pass, a runtime written in Ceb, and the checking mode. [The rules held](memory.md#results). After it came a first round of [speed work](architecture.md#goals-to-measure).
4. **Failures (done).** `error`, `fails`, `?` and `catch`, with their ways out of a scope.
5. **The rest of the language.** `T?`, `map` with `int` and `string` keys, `enum`, `match` and `test`.
6. **Files.** Reading and writing them, and program arguments.

Errors that teach start in step 1, and `ceb guide` in step 2.

Not in v0.1: `float`, `ceb fmt`, more than one file, and functions as values.

v0.1 is done when:

- the example in the README runs;
- the memory tests in [memory](memory.md) pass;
- build and run times are measured against PHP and written down;
- an agent has tried the fixed set of tasks, with the result written down.

## The goal: the fastest language for the web

Simple code, written by a normal developer or an agent, answers requests faster than the same simple code in other languages. To know early whether that can work, a web server and JSON came before the rest of v0.1. **The [first comparison](../bench/web/README.md) says it can**, for requests that wait for nothing.

What decides it comes next, before steps 5 and 6:

1. Tasks that can wait, so that a request can ask a database while others go on.
2. MySQL, and the comparison again with a query in each request.

## Later

1. `match`, `map`, `T?`, `enum`, `test` and files: steps 5 and 6
2. HTTPS, to call other services and without a proxy
3. The compiler rewritten in Ceb

A web framework, such as a Crab written in Ceb, is a separate project.

## Not planned

Operating systems, embedded devices, games and heavy numeric work.
