# What Pep can take from SQLite

## 1. Pep bugs and gaps

### Reproduced bugs in existing file operations

Run `taskset -c 2 timeout 35 python3 experiments/sqlite/faults.py` on Linux x86-64. It builds four tiny scripts, traces only its own child from exec and returns EIO for one system call at a time. It repeats from fresh file contents for each position in the successful trace, including the initial memory mappings. A close still closes the descriptor. Each child gets two seconds. See the marked lines in the output. This diagnostic allows the known failures to print the whole matrix. No runtime code was changed.

1. **A private file becomes public.** With umask 022 and an existing 0600 file containing `old`, run

   ```pep
   file.replace("state", "new")?
   ```

   Fail stat (call 4 in the trace). Expected a `file.Problem` and the old file, or success with mode 0600 as in the guide. Observed exit 0, new contents and **0644**. In src/std/file.pep any stat failure means the file is absent. Only ENOENT can mean this. Refuse other errors before creating the temporary file.

2. **A lock can deadlock its owner.**

   ```pep
   file.lock("state")?
   file.unlock("state")
   file.lock("state")?
   ```

   Fail the first fstat. Expected the first lock to fail and close the descriptor. The call ignores fstat, records an invalid device/inode pair, then unlock cannot find it. The second flock blocks on the first. The test kills the stalled child by PID (124 in the report). Failure of stat in unlock also leaves a lock behind, this time detected as a duplicate on the next lock. Check fstat before recording any identity and define how unlock should report an inaccessible name.

3. **A replacement can remove the symlink itself.** With `alias -> state` and a valid target, run

   ```pep
   file.replace("alias", "new")?
   ```

   Fail lstat, the first open (O_PATH), or readlink. Expected failure with both files unchanged, or the link intact and the target replaced. Observed success, a regular file at alias, and the old target. Both file.isLink and @file_real lose the distinction between an absent link and failed inspection. A mutating operation needs the error.

### Gaps

**Durable replacement.** In the first program with no injected failure, expect atomic replacement and, for use as a durable commit, the new name to survive a crash. The trace shows fsync before rename and no sync of the parent directory. Atomic visibility is the documented feature. Persistence of the directory entry is separate. No power failure was simulated.

**Typed rows belong to two layers.** With this experimental package try

```pep
use "@sqlite/sqlite"
struct Part { data: string }
let db = sqlite.open("demo.db")?
let part: Part = sqlite.one(db, "select x'ff00' as data")?
print(part.data.byteAt(0))
```

Expected 255. The first bridge used the existing generated text reader. It failed with code 20, `data is not valid UTF-8`. Pep strings allow arbitrary bytes but @form_text validates UTF-8 for forms. The bridge now supplies string fields separately. A future reusable row reader should have an explicit binary column policy, with tests for empty bytes, NULL and invalid UTF-8.

**The diagnostic for another library names options.** Replace Part above with `struct Part { data: mysql.Sql }`. The statement type must be refused as a result field. The checker does refuse it, but says “an option is only a text” via Checker::needTexts. Let each caller identify its input, as CSV does. This is a diagnostic gap in the experiment, not a type check bypass.

## 2. Stability ideas, in priority order

These estimates are for a first useful change by one engineer. The first choice even if SQLite stays out is to keep the failure test and fix the metadata errors above.

### 1. Fail one I/O operation at a time, then fail all later ones too

[SQLite testing §3](https://sqlite.org/testing.html) covers both isolated and persistent faults. The amalgamation has sqlite3FaultSim hooks, SimulateIOError and separate paths for short writes and sync errors in unixWrite and unixSync. Pep has real file operations, locks and killed contenders in tests/parts/files.php and locks.php. A successful run cannot tell us which missing metadata came from EIO. The test above covers **49 call positions** in four successful traces, including the two memory reservations. It found three bugs immediately. Write, fsync and rename failures in the plain replacement all returned errors and preserved the old bytes.

First step delivered in faults.py. Promote the expected outcomes to regression assertions after fixes. Add paired failures during cleanup, short writes and EINTR, with a deadline and descriptor count. Allow two to four days. The harness needs permission to trace its own child. Keep it optional where that is unavailable.

### 2. Check every allocation failure and the next request

SQLite installs a test allocator and counts down to a failed allocation, trying the same input again at the next position. In the source see sqlite3BeginBenignMalloc and the allocation checks around pager and statement preparation. A cache allocation can be optional. A result allocation cannot.

Pep already poisons and reuses freed blocks, compares copy modes and reports outstanding owned blocks (tests/support.php, src/runtime.pep @report). Its initial mmap failures returned errors in the probe. That misses individual @own, @own_growing and @scratch allocations inside the arenas. First try a test-only compiler build with a smaller scratch limit at successive boundaries, in async.attempt and an HTTP handler holding a file. Require a controlled mistake, a usable next request and stable descriptor counts. Then count each allocation in a checking build. Estimate three to five days. No production allocator change is needed for the proposal.

### 3. Test crash states, directory entries and process locks together

SQLite's [crash simulator](https://sqlite.org/testing.html) can lose, reorder and damage unsynced writes. A process kill leaves the kernel cache alive. The [Unix locking rules](https://sqlite.org/lockingv3.html) and [corruption notes](https://sqlite.org/howtocorrupt.html) explain why another close on the same inode can release POSIX locks. unixSync attempts a directory sync where requested. unixShmMap writes a byte per new shared page before mapping to reduce SIGBUS risk.

Pep uses flock on a separate .lock file so replacement does not change the locked inode. tests/parts/locks.php stresses real competitors. tests/restarts.php exercises server replacement. Packages::working also locks and Project::needInstalled checks the two lock files. These are good places to check crash invariants. First kill the replacing process at each boundary of the trace above and read through a second process. Verify whole old or new contents, link and mode, and immediate lock reacquisition. Repeat around Packages::writeLock so a mixed tree never builds. Two to four days. For a durable replacement contract propose parent fsync and an explicit outcome when rename succeeded but sync failed. A disposable filesystem or VM testing lost writes is a separate one to two week project.

### 4. Put boundary cases in the random generators and keep independent judges

SQLite's SQL Logic Test compares different engines. Its [boundary tests](https://sqlite.org/testing.html) exercise both sides of limits. The adapter test here uses different SQLite builds, so it can expose binding and VFS errors but both engines can share a semantic bug.

Pep already compares random programs in random-memory.php, random-more.php and random-changes.php, tests integer extremes in numbers.php and checks a real MySQL against PDO in tests/mysql.php. docs/memory.md records an off-by-one release of a large block. Seed the generators with lengths one below, at and one above 32 bytes, a page, a size class, and Layout::QUICK_RELEASE. Force a retained neighbour and a failure exit in each case. Compare optimized, unoptimized and copy-all outputs, then save the smallest failing source with the seed. One or two days for a focused matrix, about a week for a general reducer.

### 5. Mark invariants and measure branches that protect data

SQLite distinguishes [assert, ALWAYS, NEVER and testcase](https://sqlite.org/assert.html). See the definitions beside SQLITE_COVERAGE_TEST and uses in the pager. An invariant, a defensive fallback, and a rare but reachable boundary deserve different tests. Branch coverage records each direction, even when both paths run the same line afterwards.

Pep throws LogicException on duplicate or missing assembler labels and checks arena limits, but tests/run.php counts checks, not directions taken. First add a test-side IR walk which verifies that jump targets exist, every reachable block ends and every release has a valid mark. Then collect both outcomes of selected Memory decisions or generated IR branches in checking builds. Include the failure paths of defer, an early return and an optional value. Expect to find missing cases in the generators. Two to three days for the walk, roughly one week for the first branch report. A percentage across the whole compiler would be premature.

### 6. Track memory budgets, including reusable pages

[SQLite memory management](https://sqlite.org/malloc.html) separates short-lived small allocations, page cache and general allocation. memsys5MallocUnsafe splits blocks and memsys5FreeUnsafe merges free buddies. pcache1FetchStage2 can reuse an unpinned page. sqlite3_memory_used and sqlite3_memory_highwater made it possible here to separate cache warm-up from ongoing leaks.

Pep already uses per-task scratch, size classes, free lists and release of large mappings. tests/parts/memory.php and tests/http.php check copy costs and memory after peaks. First record live, peak and retained pages per class for a burst of alternating small and large requests, in a test build. Compare this to RSS after idle. This would expose fragmentation and retained pages. Two to four days. Only consider a different allocator after evidence of a problem. There is no reason for a general-purpose runtime to add a database page cache.

### 7. Freeze compatibility at the boundary people actually store

The [SQLite file format](https://sqlite.org/fileformat2.html) specifies byte order, reserved bytes, read and write versions and a schema format number. The WAL index can be rebuilt and has a different portability contract. See sqlite3BtreeSetVersion and the header checks in the amalgamation.

Pep emits a Linux ELF, has no persistent general IR format, and does persist pep.lock and packages/.files. Packages::lock checks exact keys and Project compares lock copies. tests/parts/packages.php exercises current commands together. Keep a small fixture from each released lock format, verify installation and rebuild from a local repository and reject an unknown future version before modification. Document which data can be regenerated. This would catch changes to key order and content hashing. One to two days. Avoid promising stability for runtime memory layouts or the transient SQLite adapter ABI.
