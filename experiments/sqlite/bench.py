"""Short loopback comparison, including a disposable MySQL server in the test folder.
taskset -c 2-4 timeout 120 python3 -B experiments/sqlite/bench.py
"""
from contextlib import closing, contextmanager
import http.client
import os
from pathlib import Path
import re
import secrets
import sqlite3
import statistics
import subprocess as sp
import time
from check import project, run, build, port, server, request, EXPECTED

@contextmanager
def mysql(app):
    data = app/'db'
    data.mkdir(mode=0o700)
    password = secrets.token_hex(16)
    init = app/'setup.sql'
    init.write_text(f"""ALTER USER 'root'@'localhost' ACCOUNT LOCK;
CREATE DATABASE pep;
CREATE TABLE pep.item(id BIGINT PRIMARY KEY, name VARCHAR(128));
INSERT INTO pep.item VALUES (1,'lime');
CREATE USER 'reader'@'127.0.0.1' IDENTIFIED BY '{password}';
GRANT SELECT ON pep.item TO 'reader'@'127.0.0.1';
""")
    cmd = ['mysqld','--no-defaults',f'--datadir={data}',f'--tmpdir={app}','--secure-file-priv=NULL',
           '--mysqlx=OFF','--innodb-buffer-pool-size=32M','--innodb-redo-log-capacity=16M',
           '--skip-log-bin','--socket=pep.sock','--pid-file=pep.pid','--skip-name-resolve']
    run(*cmd,'--initialize-insecure',f'--init-file={init}')
    init.unlink()
    pnum = port()
    p = sp.Popen([*cmd,'--bind-address=127.0.0.1',f'--port={pnum}'],stderr=open('mysql.log','w'))
    try:
        for _ in range(150):
            assert p.poll() is None, Path('mysql.log').read_text()
            if 'ready for connections' in Path('mysql.log').read_text():
                break
            time.sleep(.1)
        assert run('mysql','--no-defaults','--protocol=TCP','-h127.0.0.1','-P'+str(pnum),
                   '-ureader','--get-server-public-key','-Nse','select name from pep.item',
                   env={**os.environ,'MYSQL_PWD':password}).strip()==b'lime'
        yield f'mysql://reader:{password}@127.0.0.1:{pnum}/pep'
    finally:
        p.terminate()
        try:
            p.wait(timeout=12)
        except sp.TimeoutExpired:
            p.kill()
            p.wait(timeout=3)
            raise

def measure(binary,*args):
    print(binary, 'build ms',build(binary),'bytes',Path(binary).stat().st_size)
    with server(binary,*args) as address:
        with closing(http.client.HTTPConnection(address,timeout=3)) as c:
            assert request(c)==(200,EXPECTED)
        for clients in (1,12):
            samples=[]
            for i in range(4):
                out=run('ab','-n','500' if i==0 else '5000','-c',str(clients),'-k','-s','5','http://'+address+'/').decode()
                assert re.search(r'Failed requests:\s+0\b',out) and 'Non-2xx responses' not in out, out
                assert re.search(r'Document Length:\s+'+str(len(EXPECTED))+r' bytes',out),out
                if i:
                    samples.append(float(re.search(r'Requests per second:\s+([0-9.]+)',out)[1]))
            print(binary,clients,'clients req/s',samples,'median',statistics.median(samples))

if __name__=='__main__':
    with project() as app:
        with closing(sqlite3.connect('endpoint.db',isolation_level=None)) as db:
            db.executescript("pragma journal_mode=wal; create table item(id integer primary key,name text); insert into item values(1,'lime');")
        measure('endpoint')
        with mysql(app) as url:
            measure('mysql',url)
