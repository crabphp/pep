# Linux on AArch64

Pep has one front end and one IR. The boundary takes the optimized routines
(script first), source name, optional file to unlink on entry and memory
checking mode. It returns a static ELF. The PHP process chooses its host
by default. Cross builds select a target explicitly. Only running a foreign
program needs an emulator.

## What belongs below the boundary

The two targets share 64-bit little-endian words, object headers, runtime
word numbers and a reserved stack. Move that layout and the linear scan
out of X86. Keep instruction selection, calling sequences and hand-written
routines separate. Keep the existing x86 instruction order, register
preferences and ELF layout. Compare entire executables against a git
revision, including programs generated while running tests.

Runtime and library sources contain a second interface. Their raw system
calls use Linux x86 numbers and argument order, including calls through
variables. Translate these at the ARM boundary. Handle older calls in
terms of their newer relatives, convert file flags and stat and epoll
records, check the signal stack and restorer, and adapt the initial frame
of a suspended task. Inspect AT_PAGESZ and AT_HWCAP at startup. Segment
alignment must work up to 64 KiB. Regions given back to Linux must contain
only whole pages. Check shared file offsets separately.

## Private calling convention

Arguments in x0 through x7, then words on the caller's stack. Return the
word in x0, including the bits of a float. Pass a closure in x8. Reserve
x16 and x17 for addressing and long jumps, avoid x18, keep x19 through
x23 across calls, and keep the runtime word base in x28. Save x30 before
calling. Keep sp aligned to 16 bytes, including at task switches and
guarded calls. Use d0 and d1 for scalar arithmetic. Linux takes x8 as
system call number and x0 through x5 as arguments.

Generate checked integer and floating conversions explicitly. Test both
signs of zero, unordered comparisons, out-of-range shifts and signed
division overflow. Use plain unaligned loads for bytes in protocol records.
Use acquire and release for synchronization, including the paths that
publish a value without a successful compare and swap. Start with scalar
byte operations and portable crypto, then measure optimized forms. Only
use optional instructions after checking capabilities.

## Verification

Compare instruction words and edge immediates with an independent assembler.
Exercise numbers and control flow first, then object lifetimes, diagnostics,
Linux and tasks, workers and events, and finally clients. Run the main suite
with different seeds and HTTP both natively and under qemu-aarch64-static.
Compare benchmark answers before timings. Emulation on x86 can hide ordering
errors and change timers, process accounting and exec behavior. Repeat on
Ampere with native PHP, especially concurrent shared updates and worker
shutdown. Record kernel page size, CPU, checks, seeds and timings separately.

## Current verification

The static AArch64 images have been run with Fedora's `qemu-aarch64-static`
user emulator. The independent oracle assembled 227 regular, fixed and
crypto instruction forms with Zig and all words agreed. The portable cipher
checks passed 4,882 cases, key checks 718 cases, and the lying-database
checks 74 cases. The target ELF checks passed 38 cases. The x86 comparison
script generated 31 images byte for byte equal to revision `68ae047`.

On this x86 host, the benchmark answers agree under QEMU. Its median times
are useful only as a translation hint. `fib` took 682 ms, `loop` 756 ms,
`sieve` 396 ms, `requests` 1,536 ms, `page` 153 ms, `split` 719 ms,
`share` 155 ms, `words` 427 ms, `float` 1,009 ms, `calls` 322 ms and
`remember` 1,644 ms. Native x86 Pep in the same run took 55, 93, 150, 112,
11, 59, 18, 179, 59, 57 and 136 ms respectively.

QEMU user emulation cannot test weak memory ordering, signal frames or guest
ptrace register injection. A real ARM run is required before this backend is
called complete. On an Ampere host, install PHP 8.4 and run
`php tests/run.php 21908`, `taskset -c 0-1 php tests/http.php`, and
`PEP_TARGET=arm64 php tests/client.php 21916`. Repeat with two other seeds,
record `uname -a`, `getconf PAGESIZE`, CPU model and wall times, and run the
shared-worker and stopping parts for at least 10 minutes. Build and run with
`php bin/pep build --target arm64 examples/fib.pep -o /tmp/fib` and
`PEP_TARGET=arm64 php bin/pep test examples/shop`.

## SQLite on ARM

The package `sqlite` has a second image, `native/sqlite-arm64.bin`, from v0.22.0 on. Zig 0.17.0 builds it with the
package's `native/build.sh arm64`, which refuses unresolved symbols and sections that the layout does not name. It is
739,152 bytes with SHA-256 `335dbd2c99e1c262353bf412d7d89c74faf1b2d62d8b2eab40850764ba0a4b65`. `Arm64\Elf::image()`
knows it by that, as `X86\Elf` knows the others. An older version of the package is refused for ARM with a message that
says which one to take.

| Address | What |
| --- | --- |
| `0x20000000` | code and constants, with the entry at the first byte |
| `0x200b0000` to `0x24000000` | what it writes, with its heap of 32 MiB and its reply of 16 MiB |
| `0x28000000` to `0x28800000` | its stack |

All of it is aligned to 64 KiB and below the arenas of Pep. `sqliteBridge.pep` is the same for both targets. The entry
follows AAPCS64: the request in x0, a stack aligned to 16 bytes, x19 and x30 put away. It also takes the page size of
the kernel from x26, where `Arm64\Linux::start` puts it, because SQLite maps the `-shm` file in whole pages. The
package's `native/README.md` says what else its image for ARM has of its own, among that a memory barrier that SQLite
leaves out in this build.

Tested on 2026-12-31 with the package's `tests/arm.py`: the example, two-way reading with Python's SQLite, 20 MiB read
row by row, two processes that write at once, and all 76 lines of `findings` and `findings2`. It passed in
`qemu-aarch64-static` and on Ampere (Linux 7.0.0, 4 KiB pages). A program with two tasks that write passed on both too.
The example, that program and `findings2` also passed with `qemu-aarch64-static -R 0x8000000000`. With 64 KiB pages only
the `-shm` mapping was looked at, by changing x26 in the emulator. Not run on ARM: kills in the middle of a write, disk
errors, 1,000 random statements, long runs and `http.serve` with the package.

An earlier prototype, which is lost, failed in `findings2` on Ampere with `attempt to write a readonly database`, when
the file could be written again. That was most likely not ARM: the image of package v0.19.0 stops on x86-64 at the same
write with the same message. Its adapter opened the new connection before it closed the one that could only read, and the
two share what they know of the `-shm` file. v0.20.0 closes the old one first. With today's sources the case passes on
Ampere.

## Ampere verification update

An earlier isolated Ampere unit reported Linux 7.0.0 on AArch64 with 4 KiB
pages and two seccomp filters. `openat2` returned `ENOSYS` and the fault
injector could not complete guest ptrace register injection there. Those were
runner limits. The unrestricted runner described below is the current result.

The ARM benchmark run on two constrained cores measured Pep versus PHP in
milliseconds. Pep and PHP were `fib` 59/849, `loop` 190/955, `sieve`
188/782, `requests` 486/323, `page` 38/78, `split` 136/180, `share` 28/31,
`words` 290/165, `float` 184/1372, `calls` 92/657 and `remember` 273/2027.
Pep is slower for requests and words, which need further profiling on an
unconstrained machine.

A repeat on the current merged branch measured `requests` at 487 ms for Pep
and 332 ms for PHP, and `words` at 304 ms for Pep and 171 ms for PHP. The
answers agreed. These runs confirm the two hot cases remain slower on ARM.

| Part | Seeds and result |
| --- | --- |
| shared | 21909, 21910, 21911, 44 checks each passed |
| stopping | 21909, 21910, 21911, 18 checks each passed |
| async | 21909, 21910, 21911, 109 checks each passed |
| streams | 21909, 21910, 21911, 27 checks each passed |
| random-more | 21909 46, 21910 45, 21911 32 passed |
| random-changes | 21909 204, 21910 180, 21911 192 passed |
| messages | 437 checks passed for all three seeds |
| modes | 21909, 21910, 21911, all green on the unrestricted runner |
| faults | all positions correct on the unrestricted runner. Python's fork warning is silenced narrowly in the test. |
| keys | 21909, 21910, 21911, 718 checks each passed without GMP |
| numbers | 21909, 21910, 21911, 185 checks each passed without GMP |
| tls | 21909, 21910, 21911, 1,542 checks each passed with OpenSSL 3-compatible certificate creation |
| library | all checks green on the unrestricted runner |
| HTTP | 1,889 of 1,890 checks passed. The one miss sampled open files 50 ms into a request. Three repeats passed 3 of 3, with the correct final state, so this is timing on the slow host rather than an ARM result. |

The unrestricted Ampere runner has Linux 7.0.0, 4 KiB pages and no seccomp
filter. Its HTTP run included all 20 worker-kill checks. The earlier filtered
unit's `openat2` and ptrace failures do not apply to this result. The complete
main suite was also attempted locally with seed 21909, but its random-memory
workers exceeded the 580 second limit under the overloaded host. The targeted
ARM-portable parts above completed independently.

## Programs beside this one

`program.start` works on ARM. The calls 128 (`rt_sigtimedwait`, 137 on ARM),
424 and 436 were the ones without a translation. All others of `run.pep` and
`processes.pep` were compared with the AArch64 numbers and structs: `sigaction`
has the same four words, as this kernel has a restorer too, and `siginfo`, the
signal numbers and the flags of `pipe2`, `memfd_create` and `fcntl` are equal.
SIGCHLD is set back with a `sigaction` of zeros, so no signal frame is involved,
and the guard holds back all signals and never gets one.

The guard unmaps everything it does not need. On ARM it takes the page size
from AT_PAGESZ (`@process_page`), and rounds its own stack, the table and the
end of the program outwards to that. The end of all addresses depends on the
kernel (2^39, 2^42, 2^47 or 2^48), which refuses a range that goes beyond, so
`@process_unmap` halves from 2^48 until it is taken. On x86-64 both are the
numbers that they were, and the images are the same bytes.

Under `qemu-aarch64-static` give the program addresses of its own, with
`-R 0x8000000000`. Without that it shares those of the emulator, and the guard
unmaps the emulator as well: everything works but the end of a program that
does not listen to TERM. Pages of 64 KiB were only tried with a build that
believed in them, on 4 KiB pages.

## Review guide

Review the IR-to-target boundary in `src/Target.php`, then the AArch64
assembler, register file, generator, ELF writer and Linux adapters under
`src/Arm64`. Check stack alignment at every call and task switch, checked
division and shifts, float conversion edge cases, literal and branch ranges,
and the acquire/release paths in `src/Arm64/Routines.php`. The highest risks
are syscall argument and structure translations, signal frames, weak memory
ordering, and optional crypto instructions. Compare x86 images with
`tests/x86.sh main files` before accepting any shared-runtime change.

The ARM branch is merged with current `main` at `299dec3`. The x86 comparison
still reports 32 identical images, including the shared-memory case. The full local main suite hit the 580-second
limit in random-memory on this overloaded host, so its final all-parts status
needs a quieter machine.

### Linux review follow-up

ARM now translates `openat` and `readlinkat`, including the different ARM
values for `O_DIRECT`, `O_DIRECTORY` and `O_NOFOLLOW`. The static-file walker
therefore keeps working when `openat2` is unavailable. A source check in
`tests/arm-linux.php` lists every literal call in `runtime.pep` and `src/std`
whose number has no ARM translation, with its file and line. The compiler also
rejects a known unsupported literal call while generating an ARM image.

ARM builds use two 32 GiB arenas at `2^35` and `2^36`, below the 39-bit
stack range. The list-of-1,000-texts check in
`tests/arm-generator/addresses.php` passes under
`qemu-aarch64-static -R 0x8000000000` and on the 4 KiB Raspberry Pi berry.
With 39 bits a process has 512 GB of addresses, and about 416 GB of them are above
the arenas. A task takes 512 MB, so there is room for about 800 in a worker:
requests at work, WebSockets, streams, connections of `net.serve` and pieces of
work together. This is computed, not measured on such a kernel. Beyond it
`@task_take` gives 0: a request is answered with 503, a new connection of
`net.serve` waits until the next second, and one more piece of work is a mistake
of who starts it. Tasks with less would need a size of their own in `@task_take`,
`@task_rest` and `@async_close` and a row of free ones for each size, as requests
and connections share the one there is, and a limit for a function's memory that
is lower than that of a request. The user's constants near 2^44 and 2^45 remain unchanged. x86 keeps its original
addresses. Its bytes are the same for programs without tasks; a program with
tasks is 61 bytes larger, as `@task_take` now refuses memory that Linux gives
below the program on both targets. The answers are the same.

Burrow built for AArch64 and its `check`, `data`, `people`, `running` and
`sound` suites ran on Ampere. The `beyond` suite passed history, search, bin,
counting, webhooks, agents and killed-server checks. Its `own` subtest could
not create a commit because the temporary Git repository contained no files.

The 50-SIGKILL WAL test of the SQLite package passed on Ampere with the lost prototype of its ARM image, retaining every
committed acknowledgment and leaving an intact database. It has not been repeated with the image of today: see
[SQLite on ARM](#sqlite-on-arm).

The Linux review fixes are in commits `2b09221` and `3e9eb94`. On the ARM
server, a unit with `RestrictSUIDSGID=yes` ran `tests/faults.py` to completion,
including all 26 `walked` cases with `openat2` refused. The static walker found
the same files through the openat/readlinkat fallback, and no fault position
failed. The local x86 comparison reports 32 identical images.

Ordinary loads and stores no longer carry ARM barriers. Shared-memory paths
use separate IR operations with acquire and release barriers, while x86 maps
those operations to its existing instructions. On Ampere, three-run medians
for the benchmark were `requests` Pep 179 ms versus PHP 322 ms and `words`
Pep 213 ms versus PHP 165 ms. A later three-run Ampere check measured
`requests` at 170 ms Pep versus 300--310 ms PHP with identical output. The previous ARM `requests` result was about
487 ms, so this removes most of the barrier overhead. The shared part passed
44 checks on seed 21908 on the same machine.

### Follow-up verification

ARM arena addresses are named target constants. A user value of
`17592186044417` or `35184372088833` is unchanged, and a list of 1,000 texts
runs with `qemu-aarch64-static -R 0x8000000000`. When Linux returns a task
mapping below the ARM program arena, the runtime unmaps it and reports no
capacity instead of treating it as program memory. `tests/parts/arm-generator.php`
runs the address, flag, matrix, branch-range, contract, leaf and IR-fuzz checks
when `PEP_ARM_GENERATOR=1`, and otherwise reports a skip.

The certificate tests select the local OpenSSL capability. The x86 client suite
passed 1,155 checks with seed 21916. The same 1,155 checks passed on Ampere
through `pep-arm-run` with OpenSSL 3.0.
