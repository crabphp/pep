"""From the worktree root: taskset -c 2-4 timeout 120 python3 experiments/sqlite/check.py"""
from contextlib import closing, contextmanager
import errno
import http.client
import json
import os
from pathlib import Path
import random
import select
import shutil
import socket
import sqlite3
import statistics
import subprocess as sp
import tempfile
import time

import faults

HERE = Path(__file__).resolve().parent
PEP = HERE.parents[1] / 'bin/pep'
RNG = random.Random(1701)
EXPECTED = b'{"id":1,"name":"lime"}'

def run(*args, **kw):
    p = sp.run(args, capture_output=True, timeout=25, **kw)
    assert not p.returncode, (args, p.returncode, p.stdout[-300:], p.stderr[-2000:])
    return p.stdout

@contextmanager
def project():
    start = Path.cwd()
    with tempfile.TemporaryDirectory(dir=HERE) as work:
        # Exercise pep add including binary files, with only a local fixture repository.
        repo = Path(work)/'repo'
        shutil.copytree(HERE/'package', repo, ignore=shutil.ignore_patterns('*.o','image'))
        git = ['git','-C',repo,'-c','core.hooksPath=/dev/null','-c','user.name=Fixture',
               '-c','user.email=fixture@example.org','-c','commit.gpgsign=false']
        run(*git,'init','-q')
        run(*git,'add','-A')
        run(*git,'commit','-qm','sqlite')
        app = Path(work)/'app'
        app.mkdir()
        os.chdir(app)
        try:
            run(PEP,'add','../repo@HEAD')
            run(PEP,'verify')
            for path in HERE.glob('*.pep'):
                shutil.copy(path,'.')
            yield app
        finally:
            os.chdir(start)

def build(name):
    start = time.monotonic()
    run(PEP,'build',name+'.pep','-o',name)
    return round(1000*(time.monotonic()-start),1)

def compiler():
    image = Path('packages/sqlite/native/sqlite.bin')
    original = image.read_bytes()
    image.write_bytes(bytes([original[0]^1])+original[1:])
    bad = sp.run([PEP,'build','example.pep','-o','bad'],capture_output=True, timeout=10)
    assert bad.returncode == 1 and b'SHA-256' in bad.stderr, bad
    Path('unused.pep').write_text('use "@sqlite/sqlite"\nprint("unused")\n')
    build('unused')
    assert Path('unused').stat().st_size < 20000
    image.write_bytes(original)
    for sql in ['program.input()', '"delete from item where name={program.input()}"']:
        Path('unsafe.pep').write_text('use "@sqlite/sqlite"\nlet db = sqlite.open("a")?\nsqlite.exec(db, '+sql+')?\n')
        p = sp.run([PEP,'check','unsafe.pep'],capture_output=True,timeout=10)
        assert p.returncode==1 and b'statement' in p.stderr, p
    Path('tiny.pep').write_text('struct Item { id: int, name: string }\nprint(json.write(Item { id: 1, name: "lime" }))\n')
    for name in ['tiny','example']:
        times = [build(name) for i in range(5)]
        assert run('./'+name).strip()==EXPECTED
        print(name, Path(name).stat().st_size, 'bytes, build ms', times, 'median', statistics.median(times))
    assert original in Path('example').read_bytes()
    assert b'INTERP' not in run('readelf','-l','example')
    print('local package, tamper, unused, safe SQL, static ELF passed')

def integrity(db):
    assert db.execute('pragma integrity_check').fetchall()==[('ok',)]

def interop():
    assert run('./driver','write','both.db').splitlines()==[
        b'{"changed":1,"id":1}', b'duplicate', b'fk 787', b'42', b'mistake']
    with closing(sqlite3.connect('both.db',isolation_level=None)) as db:
        assert db.execute('pragma journal_mode').fetchone()==('wal',)
        assert db.execute('select * from product').fetchall()==[(1,"O'Brien ?; --",-.25,1,bytes([0,1,127,128,255]),None)]
        db.execute('insert into product values (?,?,?,?,?,?)',(2,'Kiwi 🥝',1.125,0,b'\xff\x00',''))
        assert Path('both.db-shm').exists()
        data = run('./driver','read','both.db')
        assert [json.loads(s) for s in data.splitlines()[:2]]==[dict(id=1,name="O'Brien ?; --"),dict(id=2,name='Kiwi 🥝')]
        assert int(data.splitlines()[2])==-(2**63)
        integrity(db)
    print('two-way, typed rows, duplicate, foreign keys, rollback on cancel and mistake passed')

def modes():
    run('php','-n','-d','memory_limit=1G',HERE/'modes.php')
    for i in range(6):
        for op in ('read','stream'):
            p = sp.run([f'./mode{i}',op,'both.db'],capture_output=True,timeout=10)
            assert p.returncode==0 and p.stdout==run('./driver',op,'both.db'), (i,op,p)
            assert p.stderr.startswith(b'0 ') if i>=3 else not p.stderr, (i,op,p.stderr)
    print('six compiler modes, consistent typed rows and zero outstanding owned blocks')

def differential():
    ops = [dict(kind=RNG.randrange(4),id=RNG.randrange(60),delta=RNG.randint(-10000,10000)) for _ in range(1000)]
    result = run('./driver','random','random.db',input=json.dumps(ops).encode()).splitlines()
    with closing(sqlite3.connect(':memory:')) as judge, closing(sqlite3.connect('random.db')) as db:
        judge.execute('create table tally(id integer primary key,value integer)')
        for i, op in enumerate(ops):
            k,x,v = op.values()
            sql, args = [
                ('insert or replace into tally values(?,?)',(x,v)),
                ('update tally set value=value+? where id<=?',(v,x)),
                ('delete from tally where id=?',(x,)),
                ('insert into tally values(?,?) on conflict(id) do update set value=value-excluded.value',(x,v))
            ][k]
            judge.execute(sql,args)
            n,total = judge.execute('select count(*),coalesce(sum(value),0) from tally where id>=?',(x,)).fetchone()
            assert json.loads(result[i])==dict(n=n,total=total), (i,op)
        query = 'select * from tally order by id'
        assert judge.execute(query).fetchall()==db.execute(query).fetchall()
        integrity(db)
    print(len(ops),'random DML + aggregate pairs passed, seed 1701')

def line(pipe, seconds=5):
    assert select.select([pipe],[],[],seconds)[0], 'timeout waiting for child'
    return pipe.readline().strip()

def kill_tests():
    with closing(sqlite3.connect('kill.db',isolation_level=None)) as db:
        db.executescript('pragma journal_mode=wal; create table ledger(id integer primary key,note text); create table spill(id integer primary key,b blob);')
    largest = 0
    for n in range(1,51):
        p = sp.Popen(['./driver','kill','kill.db',str(n)],stderr=sp.PIPE,bufsize=0)
        try:
            assert line(p.stderr)==f'ack {n}'.encode()
            assert line(p.stderr)==b'inside'
            if n % 5 == 0:
                assert line(p.stderr)==b"spill"
            time.sleep(RNG.choice([0.0, .001, .004, .009, .018]))
            largest = max(largest,Path('kill.db-wal').stat().st_size)
        finally:
            p.kill()
            p.wait(timeout=3)
        assert p.returncode==-9
        with closing(sqlite3.connect('kill.db')) as db:
            integrity(db)
            assert db.execute('select * from ledger order by id').fetchall()==[(i,'committed') for i in range(1,n+1)]
            assert not db.execute('select 1 from spill').fetchall()
    assert largest > 2000000
    print('50 SIGKILLs inside write transactions, every ack retained, no partial rows. Largest WAL',largest)

def concurrency():
    with closing(sqlite3.connect('kill.db',isolation_level=None)) as db:
        db.execute('begin immediate')
        start = time.monotonic()
        assert run('./driver','busy','kill.db','999')==b'error 5\n'
        elapsed = time.monotonic()-start
        assert .06 < elapsed < 2, elapsed
        db.rollback()
        children = [sp.Popen(['./driver','writer','kill.db',str(n)]) for n in [1000,2000]]
        try:
            for i in range(100):
                db.execute('insert into ledger values(?,?)',(3000+i,'python'))
            for p in children:
                assert p.wait(timeout=10)==0
        finally:
            for p in children:
                if p.poll() is None:
                    p.kill()
                    p.wait(timeout=2)
        assert db.execute('select note,count(*) from ledger group by note order by note').fetchall()==[
            ('committed',50),('pep',200),('python',100)]
        integrity(db)
        print('two Pep writers and Python, busy timeout observed ms',round(elapsed*1000))

def io_errors():
    for num, err in [(18,errno.ENOSPC),(74,errno.EIO)]:
        with closing(sqlite3.connect('io.db',isolation_level=None)) as db:
            db.executescript('pragma journal_mode=wal; create table if not exists ledger(id integer primary key,note text); delete from ledger;')
            # Keep the WAL open. Force the next write or sync to fail.
            status,out,events = faults.run('./driver','fault','io.db',str(num),calls={num},fail=1,error=err)
            assert status==0 and events and out.startswith(b'error '), (status,out,events)
            assert int(out.split()[1])%256 in [10,13]
            integrity(db)
            print('injected',errno.errorcode[err],events[0],out.decode().strip())

def sample():
    p = sp.Popen(['./driver','speed','speed.db'],stdin=sp.PIPE,stdout=sp.PIPE,stderr=sp.PIPE,bufsize=0)
    samples=[]
    try:
        for _ in range(3):
            msg = line(p.stderr)
            assert msg.startswith(b'sample '), msg
            stats = json.loads(msg[7:])
            rss = next(int(s.split()[1]) for s in Path(f'/proc/{p.pid}/status').read_text().splitlines() if s.startswith('VmRSS:'))
            samples.append((stats['used'],stats['peak'],rss))
            p.stdin.write(b'go\n')
        batch,alone,reads,total = map(int,line(p.stdout).split())
        assert total==500050000 and p.wait(timeout=10)==0
    finally:
        if p.poll() is None:
            p.kill()
            p.wait(timeout=2)
    assert len({s[0] for s in samples})==1 and samples[-1][2]<=samples[0][2]+512, samples
    with closing(sqlite3.connect('speed.db')) as db:
        assert db.execute('select count(*) from item').fetchone()==(10200,)
        integrity(db)
    print('SQLite live/peak bytes and RSS KiB at 1k, 99k and 100k reads',samples)
    print('inserts/s batched',round(10000e6/batch),'alone',round(200e6/alone),'key reads/s',round(100000e6/reads))

def port():
    with socket.socket() as s:
        s.bind(('127.0.0.1',0))
        return s.getsockname()[1]

@contextmanager
def server(binary,*args):
    address = '127.0.0.1:'+str(port())
    p = sp.Popen(['./'+binary,address,*args])
    try:
        for _ in range(100):
            assert p.poll() is None
            try:
                c = http.client.HTTPConnection(address,timeout=3)
                c.connect()
                c.close()
                break
            except ConnectionRefusedError:
                time.sleep(.02)
        yield address
    finally:
        p.terminate()
        try:
            p.wait(timeout=6)
        except sp.TimeoutExpired:
            p.kill()
            p.wait(timeout=2)
            raise

def request(c,path='/'):
    c.request('GET',path)
    r = c.getresponse()
    return r.status,r.read()

def endpoint():
    build('endpoint')
    with closing(sqlite3.connect('endpoint.db',isolation_level=None)) as db:
        db.executescript("pragma journal_mode=wal; create table item(id integer primary key,name text); insert into item values(1,'lime'); create table hits(worker integer);")
        with server('endpoint') as address:
            workers=set()
            for i in range(30):
                with closing(http.client.HTTPConnection(address,timeout=3)) as c:
                    status,worker=request(c,'/write')
                    assert status==200
                    workers.add(int(worker))
                    assert request(c)==(200,EXPECTED)
            assert len(workers)>=2 and db.execute('select count(*) from hits').fetchone()==(30,)
            db.execute('begin immediate')
            with closing(http.client.HTTPConnection(address,timeout=3)) as c:
                start=time.monotonic()
                assert request(c,'/write')[0]==503
                elapsed=time.monotonic()-start
                assert request(c)==(200,EXPECTED)
            db.rollback()
            print(len(workers),'HTTP workers wrote and read same file. Contended write ms',round(elapsed*1000))
        integrity(db)
        # Two warm sockets on one worker. A lock wait on one stalls the other.
        cpus = os.sched_getaffinity(0)
        try:
            os.sched_setaffinity(0,{min(cpus)})
            with server('endpoint') as address:
                with closing(http.client.HTTPConnection(address,timeout=3)) as a, closing(http.client.HTTPConnection(address,timeout=3)) as b:
                    assert request(a)==request(b)==(200,EXPECTED)
                    db.execute('begin immediate')
                    a.request('GET','/write')
                    time.sleep(.015)
                    start=time.monotonic()
                    assert request(b)==(200,EXPECTED)
                    elapsed=time.monotonic()-start
                    assert a.getresponse().status==503
                    db.rollback()
                    print('one worker, separate read behind contended writer ms',round(elapsed*1000))
        finally:
            os.sched_setaffinity(0,cpus)

if __name__=='__main__':
    print('independent SQLite',sqlite3.sqlite_version)
    with project():
        compiler()
        build('driver')
        interop()
        assert run('./driver','stream','both.db')==b'20000\n7\n1\n'
        print('20 MiB streamed, early stop and reuse passed')
        modes()
        differential()
        kill_tests()
        concurrency()
        io_errors()
        sample()
        endpoint()
