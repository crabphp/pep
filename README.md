# Ceb

A small, typed programming language that feels like PHP, starts instantly and compiles to machine code. Say it "keb".

```
struct User {
    name: string
    age: int = 18
}

fn greet(user: User): string {
    "Hello {user.name}"
}

let users = [User { name: "Dau" }, User { name: "Bang", age: 30 }]

for user in users {
    print(greet(user))
}
```

**Status: all steps of v0.1 in the [plan](docs/plan.md).** Ceb is an experiment. The program above runs, and memory without a GC [works](docs/memory.md#results). Failures, JSON, a web server and MySQL work too, and in [a comparison](bench/web/README.md) with Go, Bun, Rust and PHP it answered the most requests. Two applications with their own tests, [todos](examples/todos.ceb) and [a login](examples/login.ceb), show how it fits together. The [guide](docs/guide.md) shows all that works today.

```sh
bin/ceb run examples/users.ceb
bin/ceb run examples/server.ceb           # a small API on http://127.0.0.1:8080
bin/ceb build examples/fib.ceb -o fib     # one small file that needs nothing else
bin/ceb check examples/fib.ceb --json
bin/ceb test examples/todos.ceb           # run the tests in a file, here with a MySQL database
bin/ceb guide
php tests/run.php
php tests/http.php
CEB_TEST_MYSQL='mysql://root:secret@127.0.0.1:3306/test' php tests/mysql.php
php bench/run.php     # against PHP
```

It needs Linux on x86-64 and PHP 8.4 with `pcntl`.

## What it promises

- **Instant.** Edit the file and run it again. No build step, no build folder.
- **No GC.** Memory is freed at points you can see in the code, never by a collector and never by hand.
- **No unsafe.** No pointers, no null, no way to ask for raw memory.
- **No C.** The compiler writes the machine code and the binary itself, with no C compiler, assembler or linker.
- **Easy for agents.** A small language, one way to do each thing, and errors that say what to write instead.

Ceb is a language, not a web framework. Routes, validation and sessions belong in frameworks written in it.

## Documents

- [Guide](docs/guide.md): what works today
- [Design](docs/design.md): the language as planned, and what is still undecided
- [Memory](docs/memory.md): how it works without a GC
- [Architecture](docs/architecture.md): the compiler and the runtime
- [Plan](docs/plan.md): what gets built, in which order
