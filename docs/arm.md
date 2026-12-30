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
