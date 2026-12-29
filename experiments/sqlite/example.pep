use "@sqlite/sqlite"

struct Item { id: int, name: string }
let db = sqlite.open("example.db")?
sqlite.exec(db, "create table if not exists item(id integer primary key, name text)")?
let done = sqlite.run(db, "insert into item(name) values(?)", ["lime"])?
let item: Item = sqlite.one(db, "select name,id from item where id=?", [done.id])?
print(json.write(item))
sqlite.close(db)?
