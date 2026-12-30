"""Lets one call of Linux after another fail in a small Pep program, and looks at what the file functions do then.

For each of ,  through a link,  and  the program runs once to see its
calls, and then once for each call with that one answered by an error (EIO). After each run: the program ended with 0 or
1 and not with a signal or a hang, the file has all of the old text or all of the new one, its mode is still 600, a link is
still a link, and no  file is left. Linux x86-64 or AArch64 and python3 with ptrace; no strace, and the runtime is as it is.
Usage: python3 tests/faults.py   (tests/parts/faults.php runs it)
"""
import ctypes as C
import errno
import json
import os
from pathlib import Path
import signal
import socket
import stat
import subprocess
import tempfile
import time
import warnings

HERE = Path(__file__).resolve().parent
PEP = HERE.parent / 'bin/pep'
CALLS = {0:'read', 1:'write', 2:'open', 3:'close', 4:'stat', 5:'fstat', 6:'lstat',
         9:'mmap', 17:'pread', 18:'pwrite', 32:'dup', 72:'fcntl', 73:'flock',
         74:'fsync', 82:'rename', 87:'unlink', 89:'readlink', 91:'fchmod', 93:'fchown', 318:'getrandom', 437:'openat2'}
libc = C.CDLL(None, use_errno=True)
TRACEME, GETREGS, SETREGS, SYSCALL, SETOPTIONS = 0, 12, 13, 24, 0x4200
SYSGOOD, EXITKILL = 1, 0x100000
ARM = os.uname().machine == "aarch64"
EMULATOR = os.environ.get('PEP_EMULATOR') if not ARM and os.environ.get('PEP_TARGET') == 'arm64' else None
RESULT, NUMBER = (0, 8) if ARM else (10, 15)
Registers = C.c_ulonglong * (34 if ARM else 27)

def fork():
    # Python 3.12 warns about fork after a client thread is started. This test
    # deliberately traces the forked process, so silence only that advisory.
    with warnings.catch_warnings():
        warnings.filterwarnings('ignore', category=DeprecationWarning, message='.*fork.*thread.*')
        return os.fork()

# Keep the test cases in terms of the raw-call interface. On ARM both
# stat and lstat are newfstatat. The last argument distinguishes them.
ARM_CALLS = {63: 0, 64: 1, 56: 2, 57: 3, 79: 4, 80: 5, 222: 9, 67: 17, 68: 18,
             23: 32, 25: 72, 32: 73, 82: 74, 38: 82, 35: 87, 78: 89, 52: 91,
             55: 93, 278: 318, 437: 437, 206: 44}

def start(exe, *args):
    if EMULATOR:
        os.execv(EMULATOR, [EMULATOR, str(exe), *args])
    os.execv(exe, [str(exe), *args])

def call_number(regs):
    if EMULATOR:
        # ptrace sees the x86 Linux calls made by qemu-user. Interpret
        # the *at variants it uses for the guest file operations.
        number = regs[NUMBER]
        if number == 262:
            return 6 if regs[7] & 256 else 4
        return {257: 2, 263: 87, 264: 82, 267: 89}.get(number, number)
    if not ARM:
        return regs[NUMBER]
    if regs[NUMBER] == 79 and regs[3] & 256:
        return 6
    return ARM_CALLS.get(regs[NUMBER], -1)

class Vector(C.Structure):
    _fields_ = [('base', C.c_void_p), ('size', C.c_size_t)]

def registers(op, pid, regs):
    if not ARM:
        return trace(op, pid, C.byref(regs))
    # AArch64 uses GETREGSET/SETREGSET. On syscall entry the kernel
    # has already copied x8 to NT_ARM_SYSTEM_CALL.
    kind = 1  # NT_PRSTATUS
    if op == SETREGS and regs[NUMBER] == 2**64 - 1:
        kind = 0x404
        regs = C.c_int(-1)
    data = Vector(C.addressof(regs), C.sizeof(regs))
    if libc.ptrace(0x4204 if op == GETREGS else 0x4205, pid, kind, C.byref(data)) < 0:
        raise OSError(C.get_errno(), os.strerror(C.get_errno()))

def trace(op, pid, data=0):
    if libc.ptrace(op, pid, None, data) < 0:
        raise OSError(C.get_errno(), os.strerror(C.get_errno()))

def timed_out(*args):
    raise TimeoutError

def run(exe, *args, calls=CALLS, fail=-1, error=errno.EIO, persistent=False):
    """Observe entry/exit pairs, counting just selected calls. Stop on exec."""
    events = []
    regs = Registers()
    with tempfile.TemporaryFile(dir='.') as out:
        pid = fork()
        if not pid:
            os.dup2(out.fileno(), 1)
            os.dup2(out.fileno(), 2)
            trace(TRACEME, 0)
            start(exe, *args)
        previous = signal.signal(signal.SIGALRM, timed_out)
        signal.alarm(2)
        try:
            assert os.waitpid(pid, 0)[1] == (signal.SIGTRAP << 8) | 0x7f
            trace(SETOPTIONS, pid, SYSGOOD | EXITKILL)
            entry = True
            started = not EMULATOR
            while True:
                trace(SYSCALL, pid)
                status = os.waitpid(pid, 0)[1]
                if not os.WIFSTOPPED(status):
                    pid = None
                    code = os.waitstatus_to_exitcode(status)
                    assert code >= 0, (events, code)
                    break
                assert os.WSTOPSIG(status) == signal.SIGTRAP | 128, status
                if entry:
                    registers(GETREGS, pid, regs)
                    number = call_number(regs)
                    inject = False
                    # Ignore the emulator loading itself and the image up to
                    # the first 64 GiB reservation of the Pep runtime (rsi).
                    if not started and number == 9 and regs[13] == 1 << 36:
                        started = True
                    if started and number in calls:
                        events.append(CALLS[number])
                        inject = len(events) == fail or (persistent and len(events) > fail > 0)
                        # On Linux even a close reporting EIO releases the descriptor.
                        if inject and number != 3:
                            regs[NUMBER] = -1
                            registers(SETREGS, pid, regs)
                elif inject:
                    registers(GETREGS, pid, regs)
                    regs[RESULT] = -error
                    registers(SETREGS, pid, regs)
                entry = not entry
        except TimeoutError:
            code = 124
        finally:
            signal.alarm(0)
            signal.signal(signal.SIGALRM, previous)
            if pid:
                os.kill(pid, signal.SIGKILL)
                os.waitpid(pid, 0)
        assert started, "Did not observe the first guest mmap"
        out.seek(0)
        return code, out.read(), events

def files():
    for name, source in {
        'replace': 'file.replace("state", "new")?',
        'link': 'file.replace("alias", "new")?',
        'read': 'let value = file.read("state")?\nif value != "old" { program.exit(2) }',
        'lock': 'file.lock("state")?\nfile.unlock("state")\nfile.lock("state")?',
    }.items():
        Path('probe.pep').write_text(source+'\n')
        subprocess.run(['php', '-n', PEP, 'build', 'probe.pep', '-o', 'probe'], check=True, timeout=60)
        state = Path('state')
        def attempt(n):
            state.write_text('old')
            state.chmod(0o600)
            alias = Path('alias')
            alias.unlink(missing_ok=True)
            alias.symlink_to(state)
            status, output, events = run('./probe', fail=n)
            assert status in [0, 1], (name, n, events[n-1] if n > 0 else '', status, output)
            assert alias.is_symlink(), (name, n, events[n-1], 'the link was replaced by a file')
            expected = 'new' if name in ['replace', 'link'] and status == 0 else 'old'
            assert state.read_text() == expected, (name, n, status, output)
            assert not list(Path('.').glob('.*.tmp')), (name, n)
            mode = stat.S_IMODE(state.stat().st_mode)
            assert mode == 0o600, (name, n, events[n-1] if n > 0 else '', oct(mode))
            return status, events, mode
        status, calls, mode = attempt(-1)
        assert status==0 and mode==0o600
        print(name, 'baseline', *calls)
        for n, call in enumerate(calls,1):
            status, events, mode = attempt(n)
            assert events[:n]==calls[:n]
            print(f'  {n:2} {call:10} exit {status}')

def others():
    """Programs where one call fails with something else than EIO: never a signal or a hang, and what a run prints when it ends well is what it prints without any failure."""
    Path('state').write_text('old\n')
    count = 'fn open(): int { (file.list("/proc/self/fd") catch { _ -> [] }).len }\n'
    # A folder for http.static with links of every kind, for the way with openat2 and the one without.
    os.makedirs('site/deep/er')
    os.makedirs('beside')
    for path, text in {'site/a.txt': 'a', 'site/deep/b.txt': 'b', 'site/deep/er/c.txt': 'c', 'beside/secret.txt': 'secret', 'site/deep/index.html': 'index'}.items():
        Path(path).write_text(text)
    for link, target in {'site/in': 'deep/b.txt', 'site/folder': 'deep', 'site/deep/up': '../a.txt', 'site/deep/er/far': '../../deep/./er//c.txt', 'site/out': '../beside/secret.txt',
                         'site/outfolder': '../beside', 'site/root': '/etc/hostname', 'site/deep/back': '../../site/a.txt', 'site/loop': 'loop', 'site/one': 'two', 'site/two': 'one',
                         'site/chain': 'in', 'site/gone': 'nothing', 'site/deep/twice': 'er/far'}.items():
        os.symlink(target, link)
    os.mkfifo('site/pipe')
    # Round 23: 66 folders deep, which is a usual path for Linux, and a file at byte 8000 of a path, which is too long a
    # one for it: cut there, the walk found the file and gave it as what the end of the whole path said it was.
    os.makedirs('site/' + 'x/' * 66)
    Path('site/' + 'x/' * 66 + 'ok.txt').write_text('ok')
    long = ('p' * 249 + '/') * 31
    here = os.getcwd()
    os.chdir('site')
    for _ in range(31):
        os.mkdir('p' * 249)
        os.chdir('p' * 249)
    Path('q' * 246 + '.txt').write_text('q')
    os.chdir(here)
    paths = ['/a.txt', '/deep/b.txt', '/deep/er/c.txt', '/deep/', '/deep', '/in', '/folder/b.txt', '/folder/er/c.txt', '/folder/', '/deep/up', '/deep/er/far', '/out', '/outfolder/secret.txt',
             '/root', '/deep/back', '/loop', '/one', '/chain', '/gone', '/deep/twice', '/pipe', '/a.txt/x', '/none', '/' + 'n' * 255, '/' + 'n' * 256, '/' + 'd/' * 70 + 'x',
             '/' + 'x/' * 66 + 'ok.txt', '/' + long + 'q' * 246 + '.txt', '/' + long + 'q' * 246 + '.txt/evil.html', '/' + ('p' * 249 + '/') * 16 + 'none']
    static = 'for path in ' + json.dumps(paths) + ' {\n    let answer = http.static(http.Request { path: path }, "site")\n    print(if let found = answer { "{found.status} {found.headers.len}" } else { "none" })\n}\nprint((file.list("/proc/self/fd") catch { _ -> [] }).len)'
    for name, (source, number, error, never) in {
        # Linux has no memory, for each time the program asks for some.
        'attempt': ('let done = async.attempt(fn(): int { 1 })\nprint(match done { Done { value } -> value, Mistake -> 0 })', 9, errno.ENOMEM, ''),
        'reader': (count + 'let before = open()\nlet done = async.attempt(fn(): int {\n    let reader = file.open("state") catch { _ -> return 0 }\n    file.close(reader)\n    1\n})\nprint(open() - before)', 9, errno.ENOMEM, ''),
        'writer': (count + 'let before = open()\nlet done = async.attempt(fn(): int {\n    let writer = file.create("made") catch { _ -> return 0 }\n    file.finish(writer) catch { _ -> return 0 }\n    1\n})\nprint(open() - before)', 9, errno.ENOMEM, ''),
        'locked': (count + 'let before = open()\nlet done = async.attempt(fn(): int {\n    file.lock("state") catch { _ -> return 0 }\n    file.unlock("state")\n    1\n})\nprint(open() - before)', 9, errno.ENOMEM, ''),
        # A file that says "not now" to a piece of work, which nothing would ever wake.
        'piece': ('let piece = async.start(fn(): string {\n    let reader = file.open("state") catch { _ -> return "none" }\n    let line = file.line(reader) ?? "end"\n    file.close(reader)\n    line\n})\nprint(async.wait(piece).len > 0)', 0, errno.EAGAIN, ''),
        # What Linux does not say about a file is not read from memory.
        'sent': ('let answer = http.file("state") catch { file.Problem { problem } -> http.text(problem) }\nprint(answer.body)', 5, errno.EIO, 'device or a pipe'),
        # A file that is there is not "not there" when Linux was interrupted or the disk does not answer.
        'static': ('let answer = http.static(http.Request { path: "/state" }, ".")\nprint(answer != none)', 437, errno.EINTR, ''),
        'asked': ('let answer = http.static(http.Request { path: "/state" }, ".")\nprint(answer != none)', 5, errno.EINTR, ''),
        'unknown': ('let answer = http.static(http.Request { path: "/state" }, ".")\nprint(answer != none)', 5, errno.EIO, 'false'),
        # A filter that knows no openat2 (systemd's RestrictSUIDSGID, some containers): the same answers by the other way.
        'walked': (static, 437, errno.ENOSYS, ''),
        'broken': ('let answer = http.static(http.Request { path: "/state" }, ".")\nprint(answer != none)', 437, errno.EIO, 'false'),
    }.items():
        Path('probe.pep').write_text(source+'\n')
        subprocess.run(['php', '-n', PEP, 'build', 'probe.pep', '-o', 'probe'], check=True, timeout=60)
        status, right, calls = run('./probe', calls={number: CALLS[number]})
        assert status == 0, (name, status, right)
        print(name, 'baseline', len(calls), CALLS[number], right)
        for n in range(1, len(calls) + 1):
            status, output, events = run('./probe', calls={number: CALLS[number]}, fail=n, error=error)
            assert status in [0, 1], (name, n, status, output)
            assert status == 1 or never != '' or output == right, (name, n, output, right)
            assert never == '' or never.encode() not in output, (name, n, output)
            print(f'  {n:2} {CALLS[number]:10} exit {status}')

def asked(port, pids):
    """One request with HTTP/1.0: what came after the head, and whether the connection was reset."""
    body, reset = b'', False
    try:
        for _ in range(250):
            try:
                connection = socket.create_connection(('127.0.0.1', port), timeout=5)
                break
            except OSError:
                time.sleep(0.02)
        with connection:
            connection.sendall(b'GET / HTTP/1.0\r\n\r\n')
            try:
                while piece := connection.recv(65536):
                    body += piece
            except ConnectionResetError:
                reset = True
    finally:
        for pid in list(pids):
            try:
                os.kill(pid, signal.SIGKILL)
            except ProcessLookupError:
                pass
    return body.partition(b'\r\n\r\n')[2], reset

def served(exe, fail):
    """A server and its workers, where the sendto with this number fails. What one client with HTTP/1.0 got."""
    with socket.socket() as free:
        free.bind(('127.0.0.1', 0))
        port = free.getsockname()[1]
    regs = Registers()
    root = fork()
    if not root:
        null = os.open('/dev/null', os.O_WRONLY)
        os.dup2(null, 1)
        os.dup2(null, 2)
        trace(TRACEME, 0)
        start(exe, str(port))
    assert os.waitpid(root, 0)[1] == (signal.SIGTRAP << 8) | 0x7f
    # Also what it forks is traced.
    trace(SETOPTIONS, root, SYSGOOD | EXITKILL | 2 | 4 | 8)
    trace(SYSCALL, root)
    pids, inside, failing, count = {root}, {}, set(), 0
    # The client is a process of its own, and no thread: this one forks again for the next server.
    read, write = os.pipe()
    client = os.fork()
    if not client:
        os.close(read)
        body, reset = asked(port, [])
        os.write(write, bytes([reset]) + len(body).to_bytes(8, 'little'))
        os._exit(0)
    os.close(write)
    previous = signal.signal(signal.SIGALRM, timed_out)
    signal.alarm(30)
    try:
        while pids:
            child, status = os.waitpid(-1, 0x40000000)
            if child == client:
                # It has its answer: the server is over.
                client = 0
                for pid in list(pids):
                    try:
                        os.kill(pid, signal.SIGKILL)
                    except ProcessLookupError:
                        pass
                continue
            if not os.WIFSTOPPED(status):
                pids.discard(child)
                continue
            pids.add(child)
            stopped, passed = os.WSTOPSIG(status), 0
            try:
                if stopped == signal.SIGTRAP | 128:
                    inside[child] = not inside.get(child, False)
                    if inside[child]:
                        registers(GETREGS, child, regs)
                        if call_number(regs) == 44:
                            count += 1
                            if count == fail:
                                regs[NUMBER] = -1
                                registers(SETREGS, child, regs)
                                failing.add(child)
                    elif child in failing:
                        failing.discard(child)
                        registers(GETREGS, child, regs)
                        regs[RESULT] = -errno.EIO
                        registers(SETREGS, child, regs)
                elif status >> 16 == 0 and stopped not in (signal.SIGSTOP, signal.SIGTRAP):
                    passed = stopped
                trace(SYSCALL, child, passed)
            except OSError:
                pass
    finally:
        signal.alarm(0)
        signal.signal(signal.SIGALRM, previous)
        for pid in list(pids):
            os.kill(pid, signal.SIGKILL)
        if client:
            os.kill(client, signal.SIGKILL)
            os.waitpid(client, 0)
    told = os.read(read, 9)
    os.close(read)
    return (int.from_bytes(told[1:], 'little'), told[:1] == b'\x01'), count

def streams():
    """A stream to a client with HTTP/1.0, which takes the end of the connection for the end of the answer: when sending fails in the middle, the connection is reset and does not just end."""
    Path('stream.pep').write_text('let port = (program.args().get(0) ?? "").toInt() ?? 0\nhttp.serve("127.0.0.1:{port}", fn(request: http.Request): http.Response {\n    http.stream(["Content-Type": "text/plain"], fn(send) {\n        send("X".repeat(32768))\n        send("Y".repeat(32768))\n        send("Z".repeat(32768))\n    })\n})?\n')
    subprocess.run(['php', '-n', PEP, 'build', 'stream.pep', '-o', 'stream'], check=True, timeout=60)
    (body, reset), count = served('./stream', 0)
    assert body == 98304 and not reset and count >= 2, (body, reset, count)
    cut = 0
    for n in range(1, count + 1):
        (body, reset), _ = served('./stream', n)
        assert reset or body == 98304, (n, body, reset)
        cut += reset
        print(f'stream {n:2} sendto: {body:6} bytes{", reset" if reset else ""}')
    assert cut >= 2, cut

if __name__=='__main__':
    os.umask(0o022)
    with tempfile.TemporaryDirectory(prefix='peptest-faults-', dir='/dev/shm' if os.path.isdir('/dev/shm') else None) as work:
        os.chdir(work)
        files()
        others()
        streams()
    print('all positions passed')
