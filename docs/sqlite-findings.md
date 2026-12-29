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

## 2. Stability ideas

Working priority during the experiment is to test failure paths first. SQLite's [testing notes](https://sqlite.org/testing.html) describe failing operation N alone, then N and every later operation, until a run reaches no fault. Pep already has small real programs in tests/parts, including competing processes in locks.php. The diagnostic above covers one error at a time, and only the selected kernel calls, not allocations inside a mapped arena.
