# Ceb guide

This is all of Ceb that works in this version. Every example runs as written, and `// ->` shows what it prints.

A program runs from top to bottom. A statement ends with its line: no semicolons, no `$`. A line goes on after an operator, a comma, or inside `( )`, and when the next one starts with `.`, `&&` or `||`.

```ceb
print(1 + 2 * 3)     // -> 7
print(7 / 2)         // -> 3
print(-7 % 3)        // -> -1
print(2 > 1)         // -> true
```

## Types

`int` is a whole number, 64-bit. `bool` is `true` or `false`. Nothing is converted: `if 1 {` is refused, write `if x != 0 {`.

`string` is text and `list<int>` is a list of `int`. Your own types are structs.

## Variables

`let` never changes, `var` can. A type may be written, and is not needed.

```ceb
let width = 4
var count: int = 1
count += width
count = count * 2
print(count)         // -> 10
```

Also `-=`, `*=`, `/=` and `%=`. There is no `++`. A name cannot be used again while the first one can still be seen.

## Operators

From the ones that bind tightest: `-x` `!x`, then `*` `/` `%`, then `+` `-`, then `==` `!=` `<` `<=` `>` `>=`, then `&&`, then `||`. Comparisons do not chain: write `a < b && b < c`.

## Text

Text stands in `"`. A value in `{ }` is put in: `int`, `bool` and `string` can be. `+` joins two texts, and never a text and a number. Write `\{` for a brace, and `\n`, `\t`, `\"` and `\\`.

```ceb
let name = "Dau"
var line = "Hello {name}"
line += ", {1 + 1} new"
print(line)                          // -> Hello Dau, 2 new
print(line.len)                      // -> 16
print(name == "Dau")                 // -> true
for word in "a b c".split(" ") {
    print(word)                      // -> a b c
}
```

`.len` counts bytes, so `"é".len` is 2.

## Lists

```ceb
var names = ["Dau", "Bang"]
names.push("Crab")
names[0] = "Ceb"
print(names[0])                      // -> Ceb
print(names.len)                     // -> 3
for name in names {
    print(name)                      // -> Ceb Bang Crab
}
let empty: list<int> = []
print(empty.len)                     // -> 0
```

The first item is `[0]`. A place that is not there stops the program. An empty list needs its type written.

## Structs

Names of types start with a capital, all other names do not. A field with a default may be left out.

```ceb
struct User {
    name: string
    age: int = 18
    tags: list<string> = []
}

var user = User { name: "Dau" }
user.age += 1
user.tags.push("admin")
let before = user
user.name = "Bang"
print("{user.name} {user.age}")      // -> Bang 19
print(before.name)                   // -> Dau
print(before.tags[0])                // -> admin
```

Every value is a copy of its own: changing `user` does not change `before`. Only a `var`, or something in one, can change. Lists and structs cannot be compared or printed as a whole.

## If

No brackets around the condition. `else` goes on the line of the `}`. An `if` has a value when both sides end in one; there is no `? :`.

```ceb
let age = 20
if age < 13 {
    print(1)
} else if age < 20 {
    print(2)
} else {
    print(3)         // -> 3
}
let price = if age < 18 { 5 } else { 10 }
print(price)         // -> 10
```

## Loops

`0..3` is 0, 1 and 2. `break` and `continue` work in both loops.

```ceb
for i in 0..3 {
    print(i)         // -> 0 1 2
}
var n = 100
while true {
    n /= 3
    if n < 5 { break }
}
print(n)             // -> 3
```

## Functions

Parameters and results always have a type. The last expression is the result; `return` leaves early. A function that gives nothing back has no result type.

```ceb
fn fib(n: int): int {
    if n < 2 { return n }
    fib(n - 1) + fib(n - 2)
}

fn show(n: int, twice: bool) {
    print(n)
    if twice { print(n) }
}

print(fib(10))       // -> 55
show(7, true)        // -> 7 7
```

Functions stand at the top level, in any order. A function sees its parameters and other functions, not the variables of the script. Parameters cannot change.

## Failures

Something that can go wrong in normal use is an `error`, with or without data. A function lists what it can fail with after `fails`, and `fail` leaves it.

```ceb
error NotFound
error TooFew { left: int }

fn take(stock: list<int>, place: int, count: int): int fails NotFound, TooFew {
    if place >= stock.len { fail NotFound }
    if stock[place] < count {
        fail TooFew { left: stock[place] }
    }
    stock[place] - count
}

fn takeTwice(stock: list<int>, place: int): int fails NotFound, TooFew {
    let left = take(stock, place, 1)?    // a failure leaves takeTwice too
    left + take(stock, place, 1)?
}

let stock = [5, 0]
for place in 0..3 {
    let left = take(stock, place, 2) catch {
        NotFound -> {
            print("nothing there")
            continue
        }
        TooFew { left: rest } -> rest
    }
    print(left)
}
// -> 3
// -> 0
// -> nothing there
print(takeTwice(stock, 0)?)              // -> 8
print(takeTwice(stock, 7) catch { _ -> 0 })    // -> 0
```

A call that can fail must be followed by one of these:

- `?` passes the failure on. The function around it has to list the error in its own `fails`. In the script itself it ends the program with a message and status 1.
- `catch { ... }` handles it. Each arm gives a value in place of the result, or leaves with `return`, `break`, `continue` or `fail`. `_` is for all others. Every failure needs an arm.
- `catch { ... }?` handles some and passes the rest on.

An arm names the fields it uses, `TooFew { left }`, and can give one another name, `TooFew { left: rest }`. There are no exceptions, no `try` and no `throw`.

## JSON

`json.write` makes JSON of any value, and `json.read` makes a value of JSON. What it reads is the type it is for, so that has to be written. A field with a default may be missing, and fields that the struct does not have are ignored.

```ceb
struct Todo { title: string, done: bool = false, tags: list<string> = [] }

let todo: Todo = json.read("\{\"title\":\"Learn\"\}")?
print(json.write(todo))      // -> {"title":"Learn","done":false,"tags":[]}
let wrong: Todo = json.read("\{\"title\":5\}") catch {
    json.Invalid { field, problem } -> {
        print("{field} {problem}")   // -> title needs a text
        Todo { title: "none" }
    }
}
print(wrong.title)           // -> none
```

`field` says where, such as `items[2].price`.

## A web server

```ceb server
struct Greeting { hello: string }

fn handle(request: http.Request): http.Response {
    if request.path == "/" { return http.text("Hello") }
    if request.path == "/json" { return http.json(json.write(Greeting { hello: request.query })) }
    http.Response { status: 404, body: "There is no {request.path}" }
}

http.serve("127.0.0.1:8080", handle)?
```

`http.serve` calls the function for each request, until Ctrl+C. The function has to give a response, so it cannot fail: it handles failures with `catch`. A mistake in it, such as a place that is not in a list, gives that one request the status 500.

- `http.Request` has `method`, `path`, `query` (what comes after the `?`) and `body`, all text. `http.header(request, "Accept")` gives a header, or `""`.
- `http.Response` has `status` (200), `type` (plain text), `body` and `headers`, a `list<http.Header>` with `name` and `value`.
- `path` and `query` are as they were sent, with `%20` for a space.
- A request can have 64 KB of headers and 1 MB of body. Text that is not UTF-8 is refused.

## MySQL

`mysql.use` says which database, once. A statement has a `?` for each value, and the values come after it.

```ceb server
struct Product { id: int, name: string, price: int }

fn show(id: int): http.Response {
    let product: Product = mysql.one("select id, name, price from products where id = ?", id) catch {
        mysql.NoRow -> return http.Response { status: 404 }
    }
    http.json(json.write(product))
}

fn cheap(most: int): list<Product> {
    mysql.query("select * from products where price <= ? order by price", most)
}

fn add(name: string, price: int): int fails mysql.Duplicate {
    let done = mysql.run("insert into products (name, price) values (?, ?)", name, price)?
    done.id
}

mysql.use("mysql://user:password@127.0.0.1:3306/shop")
print(json.write(cheap(100)))
print(add("crab", 5) catch { mysql.Duplicate { problem } -> 0 })
print(show(1).status)
```

- `mysql.query` gives a list, `mysql.one` the first row or fails with `mysql.NoRow`, and `mysql.run` is for all that gives no rows: it gives `changed`, how many rows, and `id`, the number of a new one. It fails with `mysql.Duplicate` when something may be there only once.
- A row becomes the struct that is written, by the names of its columns. Every field needs a column; other columns are ignored. For one column it can also be an `int`, `string` or `bool`.
- Numbers become `int`, dates and decimals `string`. There is no null yet: use `coalesce`. There is no `float` yet: use `cast(... as char)`.
- A value inside the text of a statement, `"... where id = {id}"`, is refused. That is how strangers get to write statements of their own.
- A wrong statement or a database that is gone is not a failure to handle. It ends the request with the status 500 and says why, with the line.
- For a transaction, `mysql.run("start transaction")` and `mysql.run("commit")`. One that a request does not end is rolled back.

While a request waits for the database, others go on. Each worker opens up to 10 connections. The connection has no TLS, so the network up to the database has to be trusted.

## Processes

One process runs for each processor, and requests share nothing. There is no HTTPS: put a proxy such as Caddy in front.

## Mistakes while running

These are not failures, and cannot be caught. A result that does not fit in an `int`, a division by zero, a place that is not in a list, and calls that go too deep stop the program with the line and exit status 1.
