# SQLite as a package, experiment 17

## Choice before building

| Way | What arrives on a Linux server | What Pep would have to trust and maintain |
| --- | --- | --- |
| A. Freestanding SQLite | One ELF with upstream SQLite, a Linux adapter and a typed entry | A C build **by the package maintainer**, SQLite and the adapter inside the runtime trust boundary. No libc, linker or compiler on the consumer's machine beyond Pep itself. |
| B. SQLite via Wasm | One ELF if we also supply translation or an interpreter | Bounds checks could confine the engine. We would still need a host interface for files, locks and mappings plus a correct Wasm implementation, including traps and memory growth. |
| C. Pep format implementation | One native Pep program | A reader could be useful. A writer would own recovery, journal and WAL compatibility, locking, B-trees and eventually SQL semantics. It would fail the requirement to ship real SQLite. |
| D. A process | An IPC client and an engine, possibly the same executable started twice | Good isolation and a way to avoid blocking a worker. Needs framing, supervision, back pressure and transaction ownership. A system sqlite3 dependency would lose the deployment goal. |

Try A on this branch only. Keep **SQLite's own unix VFS** over our system calls in place of a new SQLITE_OS_OTHER implementation. This keeps the upstream rules for deferred close, shared memory, locking, short writes, sync and checkpointing together. A tiny VFS that implements only the happy path could appear to pass thousands of kills. Use one thread, fixed heap, local files and WAL with FULL sync. Verify with an independently built SQLite.

A general object loader lets a package execute arbitrary instructions in every request. A package lock pins the author's choice of bytes and grants no reason to trust them. Instead let the compiler recognize exactly one prelinked image by its own digest, with fixed segments and one calling convention. Keep raw access in a compiler-owned adapter. The package should contain ordinary Pep, the image and its reproducible inputs. Never run an install script, parse native relocations or let the package supply an address or signature. This buys a review point for every update. It cannot make a flaw in trusted machine code safe. Accepting even that exception to Pep's no-C rule is an owner decision.
