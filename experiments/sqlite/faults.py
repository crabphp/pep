"""Inject a single error at successive Linux calls in our own child.
Linux x86-64, python3, no strace or change to the Pep runtime.
"""
import ctypes as C
import errno
import os
from pathlib import Path
import signal
import stat
import subprocess
import tempfile

HERE = Path(__file__).resolve().parent
PEP = HERE.parents[1] / 'bin/pep'
CALLS = {0:'read', 1:'write', 2:'open', 3:'close', 4:'stat', 5:'fstat', 6:'lstat',
         9:'mmap', 17:'pread', 18:'pwrite', 32:'dup', 72:'fcntl', 73:'flock',
         74:'fsync', 82:'rename', 87:'unlink', 89:'readlink', 91:'fchmod', 93:'fchown', 318:'getrandom'}
libc = C.CDLL(None, use_errno=True)
TRACEME, GETREGS, SETREGS, SYSCALL, SETOPTIONS = 0, 12, 13, 24, 0x4200
SYSGOOD, EXITKILL = 1, 0x100000
RAX, ORIG_RAX = 10, 15   # sys/user.h user_regs_struct

def trace(op, pid, data=0):
    if libc.ptrace(op, pid, None, data) < 0:
        raise OSError(C.get_errno(), os.strerror(C.get_errno()))

def timed_out(*args):
    raise TimeoutError

def run(exe, *args, calls=CALLS, fail=-1, error=errno.EIO, persistent=False):
    """Observe entry/exit pairs, counting just selected calls. Stop on exec."""
    events = []
    regs = (C.c_ulonglong * 27)()
    with tempfile.TemporaryFile(dir='.') as out:
        pid = os.fork()
        if not pid:
            os.dup2(out.fileno(), 1)
            os.dup2(out.fileno(), 2)
            trace(TRACEME, 0)
            os.execv(exe, [str(exe), *args])
        previous = signal.signal(signal.SIGALRM, timed_out)
        signal.alarm(2)
        try:
            assert os.waitpid(pid, 0)[1] == (signal.SIGTRAP << 8) | 0x7f
            trace(SETOPTIONS, pid, SYSGOOD | EXITKILL)
            entry = True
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
                    trace(GETREGS, pid, C.byref(regs))
                    number = regs[ORIG_RAX]
                    inject = False
                    if number in calls:
                        events.append(CALLS[number])
                        inject = len(events) == fail or (persistent and len(events) > fail > 0)
                        # On Linux even a close reporting EIO releases the descriptor.
                        if inject and number != 3:
                            regs[ORIG_RAX] = -1
                            trace(SETREGS, pid, C.byref(regs))
                elif inject:
                    trace(GETREGS, pid, C.byref(regs))
                    regs[RAX] = -error
                    trace(SETREGS, pid, C.byref(regs))
                entry = not entry
        except TimeoutError:
            code = 124
        finally:
            signal.alarm(0)
            signal.signal(signal.SIGALRM, previous)
            if pid:
                os.kill(pid, signal.SIGKILL)
                os.waitpid(pid, 0)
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
        subprocess.run([PEP,'build','probe.pep','-o','probe'], check=True, timeout=10)
        state = Path('state')
        def attempt(n):
            state.write_text('old')
            state.chmod(0o600)
            alias = Path('alias')
            alias.unlink(missing_ok=True)
            alias.symlink_to(state)
            status, output, events = run('./probe', fail=n)
            assert status in [0,1] or (status==124 and name=='lock' and events[n-1]=='fstat'), (name, n, status, output)
            expected = 'new' if (name=='replace' or (name=='link' and alias.is_symlink())) and status==0 else 'old'
            if name=='link' and not alias.is_symlink():
                assert alias.read_text()=='new' and status==0
                print('  SYMLINK REPLACED on', events[n-1])
            assert state.read_text()==expected, (name, n, status, output)
            assert not list(Path('.').glob('.*.tmp')), (name,n)
            return status, events, stat.S_IMODE(state.stat().st_mode)
        status, calls, mode = attempt(-1)
        assert status==0 and mode==0o600
        print(name, 'baseline', *calls)
        for n, call in enumerate(calls,1):
            status, events, mode = attempt(n)
            assert events[:n]==calls[:n]
            print(f'  {n:2} {call:10} exit {status} mode {mode:o}',
                  'MODE CHANGED' if mode!=0o600 else 'SELF DEADLOCK' if status==124 else '')

if __name__=='__main__':
    os.umask(0o022)
    with tempfile.TemporaryDirectory(dir=HERE) as work:
        os.chdir(work)
        files()
