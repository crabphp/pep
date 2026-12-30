# SQLite as a package, experiment 17

**Since 2026-12-30** the package, its native sources and its tests are a repository of their own (`pep-sqlite`, beside this one: `tests/check.py` there). The links to `experiments/sqlite` below are to what is `tests/` and `native/` in that repository now. The image this compiler knows is that of version 0.3.0 (`Pep SQLite ABI 2`), after review round 18: `reviews/opus-round-18.md`.

## Choice before building

| Way | What arrives on a Linux server | What Pep would have to trust and maintain |
| --- | --- | --- |
| A. Freestanding SQLite | One ELF with upstream SQLite, a Linux adapter and a typed entry | A C build **by the package maintainer**, SQLite and the adapter inside the runtime trust boundary. No libc, linker or compiler on the consumer's machine beyond Pep itself. |
| B. SQLite via Wasm | One ELF if we also supply translation or an interpreter | Bounds checks could confine the engine. We would still need a host interface for files, locks and mappings plus a correct Wasm implementation, including traps and memory growth. |
| C. Pep format implementation | One native Pep program | A reader could be useful. A writer would own recovery, journal and WAL compatibility, locking, B-trees and eventually SQL semantics. It would fail the requirement to ship real SQLite. |
| D. A process | An IPC client and an engine, possibly the same executable started twice | Good isolation and a way to avoid blocking a worker. Needs framing, supervision, back pressure and transaction ownership. A system sqlite3 dependency would lose the deployment goal. |

Try A on this branch only. Keep **SQLite's own unix VFS** over our system calls in place of a new SQLITE_OS_OTHER implementation. This keeps the upstream rules for deferred close, shared memory, locking, short writes, sync and checkpointing together. A tiny VFS that implements only the happy path could appear to pass thousands of kills. Use one thread, fixed heap, local files and WAL with FULL sync. Verify with an independently built SQLite.

A general object loader lets a package execute arbitrary instructions in every request. A package lock pins the author's choice of bytes and grants no reason to trust them. Instead let the compiler recognize exactly one prelinked image by its own digest, with fixed segments and one calling convention. Keep raw access in a compiler-owned adapter. The package should contain ordinary Pep, the image and its reproducible inputs. Never run an install script, parse native relocations or let the package supply an address or signature. This buys a review point for every update. It cannot make a flaw in trusted machine code safe. Accepting even that exception to Pep's no-C rule is an owner decision.

## Verdict after building

**Yes, if the owner allows one reviewed native runtime component.** Keep the Pep API in a package. Keep the right to run native bytes with the compiler maintainers. If “no C” includes even reviewed objects compiled off-site, this approach is out. I would keep this branch experimental and leave production data on the current path.

The [package](../experiments/sqlite/package/) is installable from a local git repository. [check.py](../experiments/sqlite/check.py) creates that repository from this folder in a temporary test project, runs `pep add ../repo@HEAD`, `pep verify` and `pep build`. No registry, service, driver, C toolchain, runtime library or helpers are needed to run the resulting program. Starting a process does not unpack anything. SQLite creates the database and its normal side files.

```pep
use "@sqlite/sqlite"

struct Item { id: int, name: string }
let db = sqlite.open("example.db")?
sqlite.exec(db, "create table if not exists item(id integer primary key, name text)")?
let done = sqlite.run(db, "insert into item(name) values(?)", ["lime"])?
let item: Item = sqlite.one(db, "select name,id from item where id=?", [done.id])?
print(json.write(item))
sqlite.close(db)?
```

[driver.pep](../experiments/sqlite/driver.pep) exercises the rest. For example, a failure in the work of `sqlite.transaction` causes a rollback attempt. Use its `tx` for every operation inside the callback.

```pep
let id = sqlite.transaction(db, fn(tx) {
    let made = sqlite.run(tx, "insert into item(name) values(?)", ["pear"])?
    made.id
})?
let items: list<Item> = sqlite.query(db, "select * from item where id>=?", [id])?
let count = sqlite.each(db, "select * from item", [], fn(row: Item) { print(row.name) })?
```

* Statements have the existing `mysql.Sql` type. A request string and interpolation both fail compilation. As elsewhere, `mysql.raw` explicitly opts out. Keep it away from input. The syntax here takes one list of `mysql.Value` and one prepared statement. NULL, int64, double, bool as 0/1, text and blobs are bound separately. `sqlite.bytes(data)` uses the singleton Texts variant as a blob tag. There are no list parameters. A distinct blob variant would be clearer.
* Rows use field names and the generated text readers for scalars, including optional fields. Text and blob both become a byte-preserving Pep string. The bridge handles strings separately because the form reader insists on UTF-8. This is conversion through text, including 17 significant digits for doubles. It accepts some coercions a strict storage-class check would refuse. No nested structs. A missing or ambiguous column is a programming mistake. A wrong scalar value can give Problem. See [findings](sqlite-findings.md).
* `one` returns the first row or NoRow. `query` buffers rows up to the 16 MiB native result area including cell overhead, plus Pep copies. `each` streams a read-only statement one row per call and returns a count. The cursor owns its bindings and reserves the connection until the visitor ends. The test reads 20 MiB and also stops a visitor early. The package handles normal failures with defer and uses async.attempt for mistakes in the callback.
* `run` returns SQLite's change count and last insert rowid. The latter can be an earlier row for a non-insert. Duplicate covers unique, primary key and rowid conflicts. Problem exposes SQLite's extended result code and message. Manual begin uses BEGIN IMMEDIATE. Nested transactions and SQL transaction control are refused. A failed sync can leave the outcome uncertain. Reconcile by a durable application id before retrying.

## The exception in the compiler

Four PHP files change. Program recognizes the `sqlite` package's `sqlite.pep` with the ABI 1 marker. Library adds [sqliteBridge.pep](../src/std/sqliteBridge.pep) from the compiler, **never** from a package. Compiler checks which library routines are reachable after lowering. Elf reads the image once, verifies those bytes against a compiler constant and appends them with three load headers. This supports the owned result variant too. No new syntax, FFI, instruction selector, linker, package build hook or general object parser.

The image is a prelinked flat binary. RX starts at 0x20000000, RW at offset 0x8c000 with zero-filled space to 0x24000000. A separate 8 MiB non-executable stack ends at 0x28800000. The existing internal @invoke_code passes one request pointer in rdi. The entry switches stacks and restores the original stack and preserved register. The bridge copies results before another call can use the shared reply. The compiler trusts the C code and the ABI, including the layout of mysql.Value, strings, lists and struct words. A bad length, pointer, field mapping or compiler layout change here can corrupt the process.

The marker selects a typed adapter and confers no raw operations. Any package can supply the same public bytes or call the typed functions when loaded. An untrusted package cannot choose code, an entry address or a prototype. The deliberately corrupted image test fails before producing the program. Handles are checked generation numbers, never dereferenced addresses. They are guessable and grant no security separation between components of one application. A digest verifies identity only. An engine or adapter bug runs with the whole process's rights. Before allowing this, require source review, independent reproducible builds, a process for revoking old pins and ABI tests in every compiler release. Keep the old no-C policy for all ordinary packages.

## Durability and concurrency

[Upstream SQLite 3.55.0](../experiments/sqlite/package/native/README.md) is unchanged. [build.sh](../experiments/sqlite/package/native/build.sh) builds the actual unix VFS with SQLITE_THREADSAFE=0, no loadable extensions, memory temp storage, no database mmap and no localtime. SQLITE_CONFIG_HEAP gives memsys5 a fixed 32 MiB arena. The fallback allocator always fails. There is no libc. [linux.c](../experiments/sqlite/package/native/linux.c) supplies Linux x86-64 system calls, errno, memory and string primitives. See [VFS](https://sqlite.org/vfs.html), [locking](https://sqlite.org/lockingv3.html), [WAL](https://sqlite.org/wal.html), [WAL format](https://sqlite.org/walformat.html) and [how to corrupt a database](https://sqlite.org/howtocorrupt.html).

* On open require WAL, synchronous FULL and foreign keys. Disable trusted schema and enable defensive mode. SQLite controls fsync order, recovery and checkpoints. unixSync propagates file sync failures. It also attempts directory sync when UNIXFILE_DIRSYNC is set and ignores some directory errors, as upstream does. The Linux shim passes through the actual fsync and pwrite results.
* unixLock and unixUnlock use POSIX fcntl byte ranges. unixShmMap maps the shared -shm index. unixShmSystemLock coordinates readers, writers, checkpoints and recovery at the standard offsets. The index is disposable. Uncheckpointed commits live in -wal. Never remove or copy individual side files while open. Keep a single canonical pathname on a local filesystem. Avoid aliases, renames, network filesystems and direct file operations on these files. Closing **any** descriptor for the same inode in this process can silently cancel POSIX locks.
* One connection per process, opened after fork. Close a script connection before http.serve. The adapter refuses inherited handles. Opening the same file again reuses the worker's connection. A transaction or cursor has an exclusive generation number. Other uses return busy. Do not hold it across a wait. A manually abandoned transaction can strand the worker's connection. Since v0.2.5 the task of the piece that began one knows its number, and the end of that piece takes it back however it ends (`@sqlite_over` in `src/std/sqliteBridge.pep`). The same words of the task make the handle of the database mean the open transaction there.
* SQLite blocks the whole worker during a query, disk I/O and lock sleeps. async.start cannot hide that stall. Set a short busy timeout (default 100 ms), return a retryable response on busy, index lookups and batch short writes. Keep reports, long transactions and checkpoints off latency-sensitive workers. For frequent writers or unpredictable queries use a separate service or the existing asynchronous MySQL client. A busy timeout cannot bound execution time or fsync.

## Evidence

The independent judge was Python's sqlite3 module linked to SQLite 3.51.2. The sqlite3 executable was unavailable. The Pep image embeds SQLite 3.55.0. Tests run with timeouts from the worktree root.

```sh
taskset -c 2-4 timeout 120 python3 -B experiments/sqlite/check.py
taskset -c 2-4 timeout 120 python3 -B experiments/sqlite/bench.py
taskset -c 2-4 timeout 90 sh experiments/sqlite/compare.sh
taskset -c 2 timeout 35 python3 -B experiments/sqlite/faults.py
```

The first two use local git and throwaway directories. The second also uses the installed mysqld, mysql and ApacheBench. It initializes a private database with the local root account locked and a random read-only test user. The last command diagnoses Pep file bugs separately and requires Linux permission to trace one's own subprocess.

* Python read Pep's row including non-UTF-8 bytes and wrote another row while keeping its connection open. Pep read both, distinguishing empty text from NULL. A foreign key violation returned 787. Duplicate, NoRow, wrong statement provenance, explicit rollback, callback failure and a mistake were exercised. Six compiler modes agreed on typed reads and streaming. Checking builds reported zero outstanding owned blocks.
* Seed 1701 ran 1,000 randomized insert/replace, update, delete and upsert operations. A separate in-memory database ran the corresponding SQL. Counts and sums after every operation and all final ordered rows matched. This exercises the adapter against a second SQLite build, with a small SQL vocabulary.
* **50 SIGKILLs**. Each process committed and acknowledged one row, began another transaction and signalled after its first insert. The parent killed it after varying delays. Every fifth time it waited for 1,400 more writes, long enough for uncommitted pages to spill. Largest observed WAL 7,498,432 bytes. After every kill Python reopened the file, checked the entire acknowledged set, found no partial rows and got `ok` from integrity_check.
* Two Pep writers plus the independent Python connection inserted 100 rows each. The final 300 additions matched. A 75 ms busy timeout returned SQLITE_BUSY after 77 ms. With a WAL held open, injecting ENOSPC on the first pwrite returned SQLITE_FULL (13). Injecting EIO on the first fsync returned SQLITE_IOERR_FSYNC (1034). Both processes exited normally after handling the error. Integrity checks passed.
* Three http.serve workers wrote the same table and read the same key. A writer holding a lock externally made the endpoint return 503 after 102 ms. On one worker a read on a second warm socket, sent 15 ms into that wait, took **86 ms**. A fast lookup still waits behind a blocked worker.
* Rebuilding the image with the recorded toolchain gave identical bytes. The image has no undefined symbols. The finished ELF has no interpreter. With a damaged image an unused import still built without the engine and a live call was rejected. [compare.sh](../experiments/sqlite/compare.sh) used the compiler from 7ffbda4 and `cmp` on all 9 top-level examples and 11 benchmark programs. **All 20 were byte identical.** For other programs without the bridge the header count, addresses and bytes appended are unchanged by construction.

### Costs measured on this machine

Fedora 44, Linux x86-64, i5-9400F, local Btrfs on NVMe. At most three CPUs, including load generation and MySQL. Short runs on a shared host. Build times are wall time including starting the compiler. The small programs print identical JSON. One constructs an Item, the other creates a table, inserts and looks up the Item. This is an end-to-end comparison. The pinned native image alone is 586,264 bytes.

| Program | ELF bytes | Build ms |
| --- | ---: | ---: |
| JSON only | 4,371 | 48.2 |
| SQLite example | 614,936 | 193.1 |
| SQLite HTTP | 664,088 | 360.8 |
| MySQL HTTP | 94,333 | 357.7 |

The first two are medians of five builds. Endpoints were built once each.

| Operation | Measured per second |
| --- | ---: |
| 10,000 inserts in one transaction | 164,050 |
| 200 individual commits, WAL FULL | 242 |
| 100,000 warm primary-key lookups into structs | 174,566 |

Every lookup prepared and finalized a statement. The id sum was 500,050,000. The read run includes two pauses for memory sampling. SQLite live and peak allocations both read 233,856 bytes at 1,000, 99,000 and 100,000 reads. Process RSS was 1,080, 1,084 and 1,084 KiB respectively. This is a warm small-table workload. Each worker also reserves virtual space for the engine, result area and stack. Resident use can grow as pages are touched.

| HTTP JSON response, keep-alive | SQLite requests/s | MySQL requests/s |
| --- | ---: | ---: |
| 1 client | 23,755 | 11,525 |
| 12 clients | 76,351 | 33,226 |

Median of three 5,000-request runs after 500 warm-up requests per setting. Both endpoints selected id and name for id 1 from a one-row table. Checked status and exact JSON before timing, plus lengths and failure count during the runs. MySQL 8.4.9 ran over loopback TCP with a warm pool. SQLite ran in-process. The SQLite endpoint also checks for the write path used in the worker test. These measurements say little about large working sets or sustained mixed traffic.

## Before trusting data

**No power cut was tested.** SIGKILL leaves the kernel alive. These kills cover open transactions, not every commit and checkpoint boundary. Crash recovery, write ordering and locking are trusted to upstream SQLite's design, the adapter's syscall fidelity and the filesystem and device honouring sync. No claim of upstream test coverage applies to this custom build.

My estimate for one engineer is **four to seven weeks plus independent review** before a limited production trial, assuming the owner accepts the runtime exception.

1. One to two weeks to review the x86-64 ABI, Linux wrappers, arena exhaustion and error paths. Pin a reproducible build environment, automate symbol, segment and digest checks and plan updates when SQLite changes.
2. Two to three weeks for upstream-compatible tests, malformed files, forced allocation and I/O errors at every position, short writes, multiple filesystems, recovery during checkpoint, and simulated lost or reordered writes. Include backup and restore drills and a power-loss test on disposable storage.
3. One to two weeks for automatic task and request cleanup, reliable reporting of rollback failures, stricter column handling, a dedicated blob binding, statement limits, tracing and contention tests under real service load. A non-blocking helper or a separate process pool would be a separate project.

Even if the branch stops here, keep the [three Pep bug reproducers and ranked testing ideas](sqlite-findings.md).
