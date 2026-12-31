# Pep

A small, typed programming language that feels like PHP, starts instantly and compiles to machine code.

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

**Status: v0.3.4, see the [changes](CHANGELOG.md) and the [plan](docs/plan.md).** Pep is an experiment. The program above runs, and memory without a GC [works](docs/memory.md#results). Failures, JSON, a web server and MySQL work too, and in [a comparison](bench/web/README.md) with Go, Bun, Rust and PHP it answered the most requests. Three applications with their own tests, [todos](examples/todos.pep), [a login](examples/login.pep) and [pictures](examples/pictures.pep), show how it fits together. The [guide](docs/guide.md) shows all that works today.

```sh
bin/pep run examples/users.pep
bin/pep run examples/server.pep           # a small API on http://127.0.0.1:8080
bin/pep build examples/fib.pep -o fib     # one small file that needs nothing else
bin/pep build --target arm64 examples/fib.pep -o fib-arm64
bin/pep check examples/fib.pep --json
bin/pep test examples/todos.pep           # run the tests in a file, here with a MySQL database
bin/pep test examples/shop                # run the tests of all files in a folder
bin/pep guide
bin/pep guide http.file                   # only what is about that
bin/pep guide reference                   # every name of the library, one line each
bin/pep add ../money                      # get a package from a git repository, and see what it has: bin/pep guide @money
php tests/run.php
php tests/http.php
php tests/client.php
PEP_TEST_MYSQL='mysql://root:secret@127.0.0.1:3306/test' php tests/mysql.php
php bench/run.php     # against PHP
```

The compiler needs Linux, PHP 8.4 with `pcntl` and `git` to fetch [packages](docs/guide.md#packages).
Builds default to the host CPU. Choose `--target x86-64` or `--target arm64` before the file to cross-compile.
The [ARM backend](docs/arm.md) is new in v0.2: its suite passes on a real ARM server.
A certain version: `git clone --branch v0.3.4 --depth 1 https://github.com/crabphp/pep`, and `bin/pep --version` says which it is.
To run or test under QEMU, set `PEP_TARGET=arm64` and `PEP_EMULATOR` to the full path of `qemu-aarch64-static`.

## What it promises

- **Instant.** Edit the file and run it again. No build step, no build folder.
- **No GC.** Memory is freed at points you can see in the code, never by a collector and never by hand.
- **No unsafe.** No pointers, no null, no way to ask for raw memory.
- **No C.** The compiler writes the machine code and the binary itself, with no C compiler, assembler or linker.
- **Easy for agents.** A small language, one way to do each thing, and errors that say what to write instead.

Pep is a language, not a web framework. Routes, validation and sessions belong in frameworks written in it.

## Documents

- [Guide](docs/guide.md): what works today
- [Design](docs/design.md): the language as planned, and what is still undecided
- [Memory](docs/memory.md): how it works without a GC
- [Architecture](docs/architecture.md): the compiler and the runtime
- [Plan](docs/plan.md): what gets built, in which order

## Licence

[MIT](LICENSE).
