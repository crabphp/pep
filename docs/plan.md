# Plan

## v0.1: a language you can write small programs in

1. **A real program (done).** `print(1 + 2 * 3)` goes through every stage and runs. Errors show the line and column.
2. **Logic (done).** Variables, `if`, loops, functions, `int` and `bool`.
3. **Memory proof (done).** `string`, `struct` and `list`, with the memory pass, a runtime written in Ceb, and the checking mode. [The rules held](memory.md#results). After it came a first round of [speed work](architecture.md#goals-to-measure).
4. **Failures (done).** `error`, `fails`, `?` and `catch`, with their ways out of a scope.
5. **The rest of the language (done).** `T?`, `enum`, `match`, `map` with `int` and `string` keys, `test`, and the usual functions for text and lists.
6. **Files (done).** Reading and writing them, program arguments, the environment and standard input.

Errors that teach start in step 1, and `ceb guide` in step 2.

Not in v0.1: `float`, `ceb fmt`, more than one file, and functions as values.

v0.1 is done when:

- the example in the README runs;
- the memory tests in [memory](memory.md) pass;
- build and run times are measured against PHP and written down;
- an agent has tried the fixed set of tasks, with the result written down.

## The goal: the fastest language for the web

Simple code, written by a normal developer or an agent, answers requests faster than the same simple code in other languages. To know early whether that can work, a web server, JSON, tasks that wait and MySQL came before the rest of v0.1. **The [comparison](../bench/web/README.md) says it can**, also with a query in each request.

The language has caught up with its server. A first [application](../examples/todos.ceb), a todo API with its tests, showed what comes next:

1. An `enum`, or a value that is JSON in its column, as a field of a MySQL row
2. Dates and the time
3. What a login needs: password hashes and random tokens
4. More than one file for a program
5. `float`

## Later

1. HTTPS, to call other services and without a proxy
2. The compiler rewritten in Ceb

A web framework, such as a Crab written in Ceb, is a separate project.

## Not planned

Operating systems, embedded devices, games and heavy numeric work.
