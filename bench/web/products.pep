struct Message { message: string }
struct Product { id: int, name: string, price: int, tags: list<string> }
struct NewProduct { name: string, price: int, tags: list<string> = [] }

fn products(): list<Product> {
    let mut all: list<Product> = []
    for i in 1..21 {
        all.push(Product { id: i, name: "Product number {i}", price: i * 199, tags: ["new", "category {i % 5}"] })
    }
    all
}

struct Stored { id: int, name: string, price: int, stock: int }

fn show(id: string): http.Response {
    let number: int = json.read(id) catch { _ -> return http.Response { status: 404, body: "not found" } }
    let product: Stored = mysql.one("select id, name, price, stock from products where id = ?", number) catch {
        mysql.NoRow -> return http.Response { status: 404, body: "not found" }
    }
    http.json(json.write(product))
}

fn page(category: string): http.Response {
    let number: int = json.read(category) catch { _ -> return http.Response { status: 404, body: "not found" } }
    let products: list<Stored> = mysql.query("select id, name, price, stock from products where category = ? order by id limit 20", number)
    http.json(json.write(products))
}

fn create(request: http.Request): http.Response {
    let input: NewProduct = json.read(request.body) catch {
        json.Invalid { field, problem } -> return http.Response { status: 422, body: "{field} {problem}" }
    }
    if input.name.len < 1 || input.name.len > 100 { return http.Response { status: 422, body: "name is empty or too long" } }
    if input.price < 1 { return http.Response { status: 422, body: "price is too low" } }
    let product = Product { id: 21, name: input.name, price: input.price, tags: input.tags }
    http.Response { status: 201, type: "application/json", body: json.write(product) }
}

fn handle(request: http.Request): http.Response {
    if request.method == "GET" && request.path == "/hello" { return http.json(json.write(Message { message: "Hello, world" })) }
    if request.method == "GET" && request.path == "/products" { return http.json(json.write(products())) }
    if request.method == "POST" && request.path == "/products" { return create(request) }
    let parts = request.path.split("/")
    if request.method == "GET" && parts.len == 3 {
        if parts[1] == "products" { return show(parts[2]) }
        if parts[1] == "categories" { return page(parts[2]) }
    }
    http.Response { status: 404, body: "not found" }
}

mysql.use("mysql://bench:bench@127.0.0.1:13306/bench")
http.serve("127.0.0.1:18401", handle)?
