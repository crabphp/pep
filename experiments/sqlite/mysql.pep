struct Item { id: int, name: string }
fn handle(request: http.Request): http.Response {
    let item: Item = mysql.one("select id,name from item where id=?", 1) catch {
        _ -> return http.Response { status: 503 }
    }
    http.json(json.write(item))
}
mysql.use(program.args()[1])
http.serve(program.args()[0], handle)?
