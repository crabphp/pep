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

```sh
ceb run hello.ceb
```

**Status: design only.** There is no compiler yet, and nothing here runs. Ceb is an experiment.

## What it promises

- **Instant.** Edit the file and run it again. No build step, no build folder.
- **No GC.** Memory is freed at points you can see in the code, never by a collector and never by hand.
- **No unsafe.** No pointers, no null, no way to ask for raw memory.
- **No C.** The compiler writes the machine code and the binary itself, with no C compiler, assembler or linker.
- **Easy for agents.** A small language, one way to do each thing, and errors that say what to write instead.

Ceb is a language, not a web framework. Routes, validation and sessions belong in frameworks written in it.

## Documents

- [Design](docs/design.md): the language, and what is still undecided
- [Memory](docs/memory.md): how it works without a GC
- [Architecture](docs/architecture.md): the compiler and the runtime
- [Plan](docs/plan.md): what gets built, in which order
