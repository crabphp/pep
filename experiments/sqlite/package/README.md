# SQLite for Pep, branch experiment

Requires the compiler from experiment 17. Linux x86-64, local writable files, one open file per process. Review the limitations in docs/sqlite.md before using it. Use disposable data.

```pep
use "@sqlite/sqlite"

struct Item { id: int, name: string }
let db = sqlite.open("shop.db", 50)?
sqlite.exec(db, "create table if not exists item(id integer primary key, name text)")?
let done = sqlite.run(db, "insert into item(name) values(?)", ["lime"])?
let item: Item = sqlite.one(db, "select id,name from item where id=?", [done.id])?
print(json.write(item))
sqlite.close(db)?
```

Statements use Pep's mysql.Sql type. Bind values with a list. Use sqlite.bytes for blobs, including the empty blob, and none for NULL. Never give client text to mysql.raw. Supply one SQL statement at a time.

* open takes the busy timeout in milliseconds (default 100). In a server open inside the handler. It reuses the worker's connection for the same path. Close any connection before starting a server.
* exec discards the count. run returns changed and id, SQLite's connection-local last insert rowid. Read id only after a successful rowid insert. one gives the first row or fails with NoRow. query returns a list. Each field of the chosen struct needs a column with the same name.
* each takes the values list and a visitor, then returns the number of rows. While visiting, that connection is busy. Do not call SQLite again or wait in the callback.
* transaction passes a transaction handle to a function. Use that handle for every statement inside it. On success it commits and gives the function's result. On failure it attempts rollback. With manual begin, finish with commit or rollback yourself.
* Duplicate means a unique, primary key or rowid conflict. Problem carries a SQLite result code and a message. A write that failed during sync may need reconciliation before retry.
* Keep operations short. A lock wait or slow disk blocks the entire worker. Use a single canonical path and leave the live database and its side files exclusively to SQLite.
