use "@sqlite/sqlite"

struct Item { id: int, name: string }
fn handle(request: http.Request): http.Response {
    // Each worker opens once, after fork. Subsequent opens reuse its handle.
    let db = sqlite.open("endpoint.db", 100) catch { _ -> return http.Response { status: 503 } }
    if request.path == "/write" {
        sqlite.exec(db, "insert into hits(worker) values(?)", [program.processId()]) catch {
            _ -> return http.Response { status: 503 }
        }
        return http.text("{program.processId()}")
    }
    let item: Item = sqlite.one(db, "select id,name from item where id=?", [1]) catch {
        _ -> return http.Response { status: 503 }
    }
    http.json(json.write(item))
}
http.serve(program.args()[0], handle)?
