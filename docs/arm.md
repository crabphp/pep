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

The SQLite x86 package uses a freestanding GCC and linker script. An ARM
package needs an AArch64 freestanding compiler and binutils, an AAPCS64
entry point with x0 and a 16-byte aligned stack, ARM syscall and page-size
adapters, and a 64 KiB-safe linker layout. Its build script must still
reject unresolved symbols and verify the resulting `.rx` and `.rw` image
hashes.

## Ampere verification update

The isolated Ampere runner reports Linux 7.0.0 on AArch64 with 4 KiB pages.
Its unit has two seccomp filters. `openat2` therefore returns `ENOSYS` even
though the kernel supports it. This makes every `http.static` request become
the intended Linux-version error in the unit. The fault injector also cannot
complete guest ptrace register injection there. These are runner limits, not
observations from an unrestricted host.

The ARM benchmark run on two constrained cores measured Pep versus PHP in
milliseconds. Pep and PHP were `fib` 59/849, `loop` 190/955, `sieve`
188/782, `requests` 486/323, `page` 38/78, `split` 136/180, `share` 28/31,
`words` 290/165, `float` 184/1372, `calls` 92/657 and `remember` 273/2027.
Pep is slower for requests and words, which need further profiling on an
unconstrained machine.

| Part | Seeds and result |
| --- | --- |
| shared | 21909, 21910, 21911, 44 checks each passed |
| stopping | 21909, 21910, 21911, 18 checks each passed |
| async | 21909, 21910, 21911, 109 checks each passed |
| streams | 21909, 21910, 21911, 27 checks each passed |
| random-more | 21909 46, 21910 45, 21911 32 passed |
| random-changes | 21909 204, 21910 180, 21911 192 passed |
| messages | 437 checks passed for all three seeds |
| modes | one failure in the repeated replacement case on all three seeds |
| faults | blocked at the unit's seccomp or ptrace boundary |
| keys, numbers, tls | unavailable because the ARM unit lacks GMP or uses incompatible OpenSSL CLI options |
| HTTP | static-file failures are caused by seccomp-filtered `openat2` |
