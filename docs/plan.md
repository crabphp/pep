# Plan

## v0.1: a language you can write small programs in

1. **A real program (done).** `print(1 + 2 * 3)` goes through every stage and runs. Errors show the line and column.
2. **Logic (done).** Variables, `if`, loops, functions, `int` and `bool`.
3. **Memory proof (done).** `string`, `struct` and `list`, with the memory pass, a runtime written in Pep, and the checking mode. [The rules held](memory.md#results). After it came a first round of [speed work](architecture.md#goals-to-measure).
4. **Failures (done).** `error`, `fails`, `?` and `catch`, with their ways out of a scope.
5. **The rest of the language (done).** `T?`, `enum`, `match`, `map` with `int` and `string` keys, `test`, and the usual functions for text and lists.
6. **Files (done).** Reading and writing them, program arguments, the environment and standard input.

Errors that teach start in step 1, and `pep guide` in step 2.

Not in v0.1: `pep fmt`, more than one file, and functions as values.

v0.1 is done when:

- the example in the README runs;
- the memory tests in [memory](memory.md) pass;
- build and run times are measured against PHP and written down;
- an agent has tried the fixed set of tasks, with the result written down.

An agent that had only `pep guide` solved ten such tasks on 2026-12-25, with 78 lines of messages on the way, and wrote down where it stumbled. What it stumbled over is gone or has a better message, and its first attempts are among the [tests](../tests/messages.txt). To be repeated with an agent that has not seen them.

## v0.2: a language a real service can run on

Decided by the owner on 2026-12-30. Licence: [MIT](../LICENSE).

**What is in it**

1. `let mut` (done).
2. The reliability work: review rounds on the compiler, the memory, the files and the server, each fix with a test.
3. The SQLite package, with its door in the compiler. It goes into `main` when a review round on it is clean and the owner says so.
4. Linux on ARM (aarch64), if it is ready in time. Else it is v0.3.
5. Three features, each small and in the style of the library: guide first, then code, each with tests and a review of its own.
   - **A program beside this one (done):** start it, read its output while it runs, send it a signal, wait with a limit, and no child left behind.
   - **A time limit for a piece of work:** `async.wait` with seconds, and a way to end the piece so that everything it holds is given back. If ending a piece is not safe with Pep's memory, only the limit for waiting comes, and the guide says why.
   - **Time zones** from the zone files of the system: the offset of a zone at a moment and the moment of a local time, with the doubled and the missing hour told clearly.

**What a release needs**

- `pep --version`, and the version in the built reference
- `CHANGELOG.md` from v0.1 to v0.2, with what a program has to change
- a tag, and a way to install a certain version from GitHub

**A release is done when** (owner, 2026-12-30, in place of gates by time or by a number of review rounds)

- the merge check is green on the release commit, on x86-64 with the ARM checks;
- no serious finding that is known is open.

Releases are small and often. Review goes on after a release, one pass on each change before it is merged, and what it finds comes as v0.2.1, v0.2.2 and so on. No test, soak or load run takes longer than 10 minutes, 30 at the very most and with a reason.

**v0.2.0** is what was green on 2026-12-30: `let mut`, the reliability work, Linux on ARM, time zones, MIT. `program.start`, the time limit and the SQLite package (which waits for the owner's word) come in the releases after it.

## The goal: the fastest language for the web

Simple code, written by a normal developer or an agent, answers requests faster than the same simple code in other languages. To know early whether that can work, a web server, JSON, tasks that wait and MySQL came before the rest of v0.1. **The [comparison](../bench/web/README.md) says it can**, also with a query in each request.

The language has caught up with its server. Two applications with their tests, [todos](../examples/todos.pep) and one with a [login](../examples/login.pep), showed what was missing. Enums and JSON in MySQL rows, time, password hashes, tokens and cookies are done, and so are [programs of more than one file](guide.md#more-than-one-file) with `use`, `pub` and `pep test` for a folder, [uploads and files](../examples/pictures.pep), a log of the requests, and `float`. All that [whole numbers](guide.md#whole-numbers) and [floats](guide.md#floats) need is there: bits, powers, angles, and texts with a fixed number of digits. So is all that strings, lists and maps need, for [any bytes](guide.md#bytes-and-the-web) too, and `==` for whole values. [Functions are values](guide.md#functions-as-values), which can be stored, and lists take them to filter, change and sort their items. Those without a name [remember the variables around them](guide.md#functions-that-remember), as copies, and a long type can have [a name](guide.md#names-for-types). Structs, enums and functions can [take types](guide.md#types-for-any-type), which the first web framework in Pep missed most. Text can be [raw and go over several lines](guide.md#text), and all functions see [constants](guide.md#constants). Programs can [call other services](guide.md#calling-other-services) over HTTPS, with TLS 1.3 written in Pep, and do [several things at once](guide.md#work-that-runs-at-once) in one request. What comes next is a web framework written in Pep, to see what the language still needs for one.

## Direction

Decided by the owner on 2026-12-29. Whoever works on Pep, a person or an AI, goes by this.

- **Order:** first correctness and stability, then a real service in production as a trial, then v1.0.
- **Platform:** Linux servers only, as web apps run there: x86-64, and ARM with v0.2 or v0.3. macOS maybe, after Pep is stable. Windows: no.
- **Databases:** MySQL now. SQLite as a package with v0.2. PostgreSQL maybe later.
- **HTTPS in the server: not planned**, and neither are HTTP/2 and compression. A reverse proxy such as Caddy always stands in front. Calls to other services over HTTPS stay as they are.
- **Tools for developers** (a formatter, an installer, editor support): not now, since AI writes the code. What helps an AI counts instead: clear messages with what to write, a complete guide and reference, `check --json`.
- **The compiler rewritten in Pep:** wanted, but only once the language is stable.

## Later

1. The compiler rewritten in Pep, once the language is stable
2. macOS or PostgreSQL, maybe

The web framework is a separate project.

## Not planned

HTTPS, HTTP/2 and compression in the server. Windows. Operating systems, embedded devices, games and heavy numeric work.
