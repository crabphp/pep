# Architecture

```
source -> tokens -> tree -> types -> IR -> memory -> machine code -> ELF
```

| Stage | Takes | Gives |
| --- | --- | --- |
| Lexer | text | tokens, each with its line and column |
| Parser | tokens | a syntax tree |
| Type checker | tree | the tree with a type on every expression, or errors |
| Lowering | typed tree | IR: simple steps, in blocks, per function |
| Memory pass | IR | the IR with every copy and free in it |
| Code generator | IR | x86-64 machine code |
| ELF writer | machine code | a program Linux can run |

Each stage only knows the one before it. The memory pass works on the IR because every way out of a scope is visible there, including the hidden ones in `?`. The IR is the border: everything above it is the same for every CPU, and everything below knows nothing about Ceb's syntax. ARM is a second code generator, not a second compiler.

The memory pass is a stage of its own so that it can be read, tested and switched to "copy everything" alone.

## The IR

It is made of blocks. Each ends by going to another block, returning, failing or stopping. A step names its type and its place in the source. Copies, frees and scratch boundaries are steps of their own, and so are the checks for overflow and division by zero: x86-64 stops by itself on a bad division, ARM does not. Sizes and offsets stay out of it.

## The compiler is written in PHP 8.4, at first

A language needs another language to start with. Once Ceb can express its own compiler, it is rewritten in Ceb and PHP is gone. No PHP is needed to run a finished Ceb program at any point.

## Running a program

`ceb build` writes one static ELF file. No assembler, linker or libc is involved.

`ceb run` does the same into a private directory in `/dev/shm`, which Linux keeps in memory. PHP cannot jump into machine code by itself, so the program needs a file name. The program then takes the place of PHP, and the first thing it does is remove that file. Nothing is written to the disk, unless Linux runs short of memory and swaps, and no PHP stays behind: signals and the exit status are the program's own.

`bin/ceb` starts PHP with `-n`, without php.ini and the extensions that it loads. Ceb needs none of them. On the development machine that takes PHP from 39 ms to 9 ms, and keeps settings such as the JIT, which slows down a program that runs once, away from the compiler.

## The runtime

The runtime is the code every program carries: memory, strings, lists, maps, printing and files. It calls the Linux kernel directly.

The part that manages memory, text and lists is written in Ceb, in `src/runtime.ceb`. It uses a few raw operations, such as system calls and reading memory, whose names start with `@`. Only that file can write such a name; anywhere else the compiler refuses it. The code that copies and frees each struct and list is written by the compiler, also in Ceb. Printing and stopping are still machine code by hand.

This is the only unsafe code in the system, so it stays small. A bug in the compiler can still break a safe program; see how [memory](memory.md) is tested.

## Platforms

Linux on x86-64 first, then Linux on ARM. macOS comes later: Apple supports system calls only through its own library, which needs dynamic linking.

## Consequences of having no C

- **Speed.** The first code generator is simple: every value lives on the stack. Better register use comes later, guided by measurements.
- **TLS.** OpenSSL is out, and writing our own cryptography is dangerous. Incoming HTTPS can go through a proxy. Calling HTTPS services is unsolved.
- **SQLite** is a C library, so it is out. MySQL and PostgreSQL speak protocols that can be written in Ceb.

## Goals to measure

1. Saving and running again feels as quick as PHP.
2. Running is much faster than PHP.
3. Later, servers come close to Go.

Measured on 2026-12-25 on the development machine, as the median of 60 runs of `print(1 + 2 * 3)`:

| | Time |
| --- | --- |
| `php hello.php` | 31.4 ms |
| `ceb run hello.ceb`, compiling included | 39.4 ms |
| the built program (883 bytes) | 0.2 ms |

Most of `ceb run` is PHP starting. Compiling costs about 60 µs per line of arithmetic, so 20,000 lines take 1.3 seconds.

On 2026-12-25, against PHP 8.4 without its JIT. This is CPU time, the median of 5 runs, on a machine that was busy with other work:

| | PHP | built program |
| --- | --- | --- |
| `fib(35)`, mostly calls | 580 ms | 101 ms |
| 50 million loop rounds with `% 3` | 1098 ms | 179 ms |
| 500,000 rounds of splitting text, structs and lists | **257 ms** | 755 ms |

Ceb is about 6 times faster with numbers and 3 times slower with text and lists. PHP shares a text between variables where Ceb copies it.

`ceb run`, compiling included, against starting PHP the usual way, in CPU time:

| | Time |
| --- | --- |
| an empty PHP script | 39 ms |
| `ceb run` of `hello.ceb` | 16 ms |
| `ceb run` of `users.ceb`, with text and structs | 20 ms |
