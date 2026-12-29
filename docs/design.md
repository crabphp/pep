# Language design

## Principles

1. **Feels like PHP.** Code runs from top to bottom, with no `main`. Edit, run, see the result.
2. **Wrong code is refused before it runs.** Types, missing values and errors are checked first.
3. **One way to do each thing.** Fewer choices for people, fewer wrong guesses for agents.
4. **Small.** The whole language must fit in one guide that is read in one sitting. A feature needs a strong reason to get in.

When two of these conflict, the smaller language wins.

## Values and variables

```
let name = "Dau"      // never changes
let mut count = 0     // can change
count += 1
```

A `let` is locked with all that is in it: nothing can be pushed to its list, and no field of its struct can be set. What can change says so where it is made. `mut` is no word of the language anywhere else, so it can be a name. What is `let mut` now was a `var` at first; `tools/let-mut.php` converts older programs.

`const day = 24 * 60 * 60` at the top level of a file is for what never changes and all functions need. It is a number, a text or a `bool`, and the compiler puts it in where its name stands. So there is no order in which files start, nothing runs because of it, and it is free. A list or a struct is refused, as it would be made anew at each use, and a function that gives it says so. Nothing else around a function with a name can be seen in it.

There is no `$` and there are no semicolons: a statement ends with its line. A line continues while a `(` or `[` is open, after an operator or comma, or when the next line starts with `.`, `??`, `&&`, `||` or `catch`. `else` goes on the line of the closing `}` before it.

Types are inferred for variables, and may be written where there is nothing to infer from: `let names: list<string> = []`. They are always written for function parameters, results and struct fields.

## Types

| Type | Meaning |
| --- | --- |
| `int` | whole number, 64-bit |
| `float` | number with a fraction, 64-bit IEEE 754 |
| `bool` | `true` or `false` |
| `string` | text, UTF-8, or any other bytes |
| `list<T>` | values in order |
| `map<K, V>` | keys and values, in the order they were added |
| `T?` | a `T`, or `none` |

Built-in types are lowercase; your own are capitalized. There are no implicit conversions between types, except that a text that is written becomes a `mysql.Sql` where one is expected or next to one, that a `T` is accepted where a `T?` is expected, that a simple value becomes a `mysql.Value` where one is expected, and that an `int` next to a `float` in a calculation or a comparison becomes a `float`. A whole number that is written, such as `1`, is also accepted where a `float` is expected. An `int` in a variable is not: that takes `.toFloat()`, so that nobody loses a fraction, or the last digits of an id, without seeing it.

Dividing two `int`s gives an `int`, rounded towards zero: `7 / 2` is `3`. `%` gives what is left, also of `float`s.

What a number can do is a method on it: `x.min(y)`, not `min(x, y)`. So there is one place to look, and nothing to import. `math.pi`, `math.e`, `int.max` and `int.min` are values with a fixed name, and cost nothing: the compiler reads them as the number.

`&`, `|`, `^`, `<<` and `>>` need parentheses next to any other operator. In C and PHP `a & b == c` is `a & (b == c)`, in Python and Rust it is `(a & b) == c`: whoever writes it without knowing gets a message and not a wrong answer.

A `float` calculates as IEEE 754 says, with `inf` and `nan`, but for a division by zero: that is a mistake, as with an `int`. It is shown with the fewest digits that read back as the same float, as PHP does, and always with a point. Powers, logarithms and angles come from Pep's own code, as [exact as a float allows](architecture.md#the-runtime) and the same on every processor. `format` rounds a half of what people read and not of the bits, as PHP does: `1.005.format(2)` is `1.01`.

Every value behaves like a copy, as PHP arrays do: after `let b = a`, changing one never changes the other. So `==` compares what is in two values, however deep, and never whether they are the same place in memory. A map is the same as another with its entries in any order.

What a value can do is a method of it. One that gives a new value is named after what that is, as `sorted()` and `merged(other)`; one that changes it is an order, as `push(x)` and `clear()`.

## Text

`"Hello {user.name}"` puts a value in a string. `\{` writes a plain brace. `'/users/{id}'` is raw, with PHP's rule: only `\'` and `\\` are not what is there. Both make the same `string`. Over several lines there are `"""` and `'''`, as in Java and Swift: the indentation of the last quotes is taken away from every line, so that a text can stand where the code around it stands. A line that starts further to the left is refused, and so is anything behind the first quotes: there is one way to write each text. How the file ends its lines makes no difference to a text.

Who forgets the `\` must not get another program without a word, so a value cannot start with a text, but for a method of one, and cannot be only a number: `"{"` followed by anything, `"[0-9]{3}"` and JSON in a text are refused, with the way to write a plain brace, or the raw text when nothing in it is a value.

A string holds any bytes, as in PHP, so there is no second type for them. Bytes pass through everywhere; only what demands text looks at them, such as JSON and the head of a request. Places in a string count bytes, and what is about characters says so by its name or in the guide.

## Structs and enums

```
struct Todo {
    title: string
    done: bool = false
    note: string? = none
}

enum Shape {
    Rectangle { width: int, height: int }
    Square { side: int }
}

let todo = Todo { title: "Learn Pep" }
let shape = Shape.Square { side: 3 }
```

A field may be left out only if it has a default. `Todo { title }` takes the variable of that name, as a pattern does. After a condition, where a `{` starts a block, a variant with fields stands in parentheses.

`Todo { ...todo, done: true }` is `todo` with another `done`. The `...` stands first and once, takes the same type, and must be a struct or an error: an enum may be another variant. The name of the struct is always there, as everywhere else. It means the same as writing all other fields, and costs the same, but a field that is added later is not forgotten.

There are no classes and no inheritance.

## Functions

```
fn add(a: int, b: int): int {
    a + b
}
```

The last expression of a block is its value. `return` leaves early. `if` and `match` are expressions too; an `if` used as a value needs its `else`. A function that gives nothing back has no result type.

Parameters cannot be changed. A function with a name sees its parameters, constants and other functions, not the variables of the script around it.

The last parameters can have a default, `fn problem(status: int, message: string = "", fields: list<Field> = [])`:

- A call leaves out any number of them from the end. There are no names in a call: what has so many settings that they need names is a struct.
- It means the same as writing the default in the call, and costs the same. So a list is a new one each time, and a call in it runs each time. Unlike there, it sees only what the function itself would see without its parameters.
- It cannot use other parameters, which would need an order to work them out in, and it cannot fail, as the call says nothing about that.
- The type of a function does not have them. A value of the type `fn(int): string` is called with one `int`, whatever is behind it.

A function is a value. Its type is written like a declaration without names, and `fails` is a part of it:

```
struct Route { path: string, handle: fn(Request): Response }

fn retry(work: fn(int): string fails Timeout): string fails Timeout { ... }

users.filter(fn(user) { user.age > 18 }).sorted(fn(a, b) { a.name < b.name })
```

- A type can have a name, `type Handler = fn(Request): Response`. That is another way to write it and no new type, so nothing is ever converted between the two. It cannot have itself in it. Messages use the name of a function's type, next to what it stands for.
- It is stored and passed on like any value. A framework keeps its handlers in lists, maps and structs, with nothing in the language that knows about routes.
- There is one way to write one without a name, `fn(x) { ... }`, with a body like that of any other. The types may be left out where the place it is for says them.
- A function that fails with less fits where one may fail with more. No other type of a function stands for another one.
- `map`, `filter`, `find`, `any`, `all` and `sorted(less)` are all that lists have. There is no `each` and no `reduce`, as a `for` says the same, and nothing of this for maps.
- What these get cannot fail, as a `for` says better where a loop is left in the middle. A function of your own can [take one that does](#generics).

**A function without a name remembers the variables around it that it uses**, as they are at that moment:

```
fn auth(next: fn(Request): Response, token: string): fn(Request): Response {
    fn(request) { if request.token == token { next(request) } else { denied() } }
}
```

- It gets copies, like every other value that is stored. There are no references, so no cycles, and nothing that lives longer than the function around it. This is what makes it safe without a garbage collector.
- It cannot change its copies. In PHP a change to a variable from `use ($x)` is lost without a word, and in JavaScript it is seen by everyone. Here it is refused, and the message says what to do.
- The type is the same whether a function remembers something or not. Who takes a function cannot tell, and does not need to.
- Two functions are equal when they are the same code and remember equal values, however deep. So `==` means the same as for a struct, and structs with a function in them can be compared.
- It cannot use the name of a variable around it for one of its own, as no block can.
- It cannot call itself. The variable for it is only there once it is made, and a copy of itself would have no end.

## Generics

```
struct Page<T> { items: list<T>, total: int, page: int }
enum Loaded<T> { Missing, Found { value: T } }
fn first<T>(items: list<T>): T? { items.get(0) }
```

The first web framework had a struct for each list with pages, and could not read a body into the type that a handler wants. This is the least that solves it.

- Structs, enums, functions and names for types take types, and nothing else does.
- A `T` can be stored, passed on, compared, and given to what works by the type, such as `json.read`. There is nothing to ask for more, so there are no traits: what else is to be done with one is a function that is handed in, as with `sorted(less)`.
- Which types are meant is worked out, from the values and from what is expected, and never written at a call. `first<int>(x)` could also be two comparisons, and `let x: int = ...` says the same.
- Each use with other types is a copy of its own, so nothing is looked at while running, and a `T` costs nothing.
- Everything with a `T` is checked once for a type like no other. So a mistake for every type is told where it is, also when nothing uses the function. What only some types cannot do is told where the type was chosen, with both lines.
- Refused: what needs itself with ever larger types, which would be copies without end, a `T` that nothing has, and one that is called like a type.

**A name that stands after `fails` is a set of failures**, so that a function can fail with what the one that it gets fails with:

```
fn retry<T, E>(times: int, work: fn(): T fails E): T fails E { ... }
fn transaction<T, E>(work: fn(): T fails E): T fails E | mysql.Duplicate { ... }
```

`async.start`, a retry, a transaction and a middleware all needed it.

- Nothing marks it in the `< >`: where it stands says what it is. It cannot be the type of a value as well.
- It is found from the functions that are given, and is what any of them fails with. A function without a name says it by what it does, so nobody writes a list for `fn() { read(path)? }`. When nothing can fail the set is empty, and then a call takes no `?`.
- In the function nothing is known of it: `?` passes it on, and `_` handles all of it.
- In a type it comes last and can be left out, so that `async.Task<string>` stays the type of a piece that cannot fail.
- It is a part of each copy, so that one for work which cannot fail looks at no failure.

## Control flow

```
if count > 10 { print("many") } else { print("few") }

for user in users { print(user.name) }
for i in 0..10 { print(i) }          // 0 to 9
while count > 0 { count -= 1 }

let area = match shape {
    Rectangle { width, height } -> width * height
    Square { side } -> side * side
}
```

A `match` must cover every case; `_` covers the rest. An arm can have a condition, `Fixed { from } if sum >= from -> ...`, that sees what the pattern names. The arms are asked in order, and one with a condition covers nothing, as only the running program knows whether it is so. An `if` behind the `->` cannot go on to the arms below, which is what method and path of a request need. A pattern still names no whole value: that has a name already. `break` and `continue` work in both loops.

## Missing values

There is no null. A value that may be missing has the type `T?`, and must be handled before use:

```
let note = todo.note ?? "no note"
```

`stock["crab"]` on a map gives a `T?`, since a missing key is normal, and `(stock["crab"] ?? 0) += 1` changes it. `users[5]` on a list gives a `T` and stops the program if there is no such item; `users.get(5)` gives a `T?`.

## Errors

An expected failure is part of the function's signature:

```
error NotFound
error OutOfStock { left: int }

fn take(stock: map<string, int>, name: string, count: int): int fails NotFound, OutOfStock {
    let left = stock[name] ?? fail NotFound

    if left < count {
        fail OutOfStock { left: left }
    }

    left - count
}
```

The caller has to choose:

```
let a = take(stock, "crab", 2)?        // pass the failure on
let b = take(stock, "crab", 2) catch { // handle each one
    NotFound -> 0
    OutOfStock { left } -> left
}
```

`catch` must cover every failure; `_ -> 0` covers the rest, and a `?` after the closing `}` passes the rest on. `??` does not catch failures, because "not there" and "could not look" are different things. A call that has both reads `find(1)? ?? "none"`.

Errors can have a name together, `type Problems = NotFound | OutOfStock`, that stands only after `fails`. The compiler puts the errors in its place, so it is no type, no value and nothing in the running program. In a `catch` each error still has its own arm. Two sets may share an error. For values a `|` is refused, as an `enum` does that.

An error is a value as well, and then the same as a struct with its fields, in memory too. `fail` takes any expression that is one error, so a framework can give its users `fail app.notFound("link")`:

- Its type is the name of the error. The name alone makes one without fields to give, `fail NotFound`, and so it does everywhere. For a struct the `{ }` stay, as a name alone is more likely a mistake there.
- Which error a `fail` raises follows from the type, so the `fails` of a function is checked as before. A set of errors is still no type: a value that is one of several would need a `match` for errors next to `catch`.
- After a condition a `{` starts the block, as in `if problem == NotFound { ... }`, unless what is in it can only be fields.

Every function lists what it `fails` with. A failure that reaches the top of the script is printed, and the program ends with status 1.

An arm or a `??` can leave with `return`, `break`, `continue`, `fail` or `program.exit(1)`. The last is a call, but the compiler knows that nothing comes after it. A function of your own says the same with `never` as its result, and the compiler checks it: such a function must end in what does not come back, and has no `return` and no `fails`. `never` with a failure would be a second way to write `fail notFound(id)`. What stands after such a call is let through, as it can only be there for a compiler that did not know. In the script, which gives nothing back, a `return` would be a second way to say `program.exit(0)`, so it is refused. In a test it ends the test.

`defer { ... }` is what has to happen on every way out of a block:

```
mysql.run("start transaction")
defer { mysql.run("rollback") }
```

- It belongs to the block, as in Swift and Zig, and not to the function, as in Go. So in a loop it runs in each round, and nothing has to be kept for later: the compiler puts its code in at each way out. It costs what writing it there would.
- It has no way out itself. It would be a second one, on the way out, and one of the two would be lost without a word.
- What the block gives is worked out first, and stays as it is.
- A mistake, `program.exit` and a signal do not run it, as they stop the program or the request wherever it is. A failure at the top of the script stops the program too. For what must hold even then there is what the system does: MySQL rolls back, and Linux gives locks and memory back.
- In a test a failed `assert` runs what the test has deferred, since cleaning up is what it is for there. The message is written first. An `assert` in a function that the test calls is a mistake of that function, and stops the test at once.

A mistake in the program is not a failure and is never listed: a list index out of range, an `int` that overflows, a division by zero. It stops the program with a message and the line. When Pep gets servers, it will end only the request it happened in.

## Files

One file is one module. What stands in it is private, unless it has `pub` before it.

```
use "shop/users"
use "admin/users" as admins

let user = users.find(5)?
```

- The path starts from the folder of the file, without `.pep`, so a folder can move as a whole.
- `use "/crab/app"` goes up from there until a folder has `crab/app.pep`, as Node looks for `node_modules`. So nothing has to say where the root of a project is, and a file can move without a change. It stops at the home folder, and goes by the path that led to the file: a link to a folder elsewhere does not lead to what is above that one.
- What comes from another file always has the name of that file before it, as with `http.text`. So a reader sees where it comes from, and two files may both have a `find`.
- Only the file that is started runs code. In a file that another uses, code outside functions is refused, and constants are no code: nothing happens because of a `use`, and the order of files means nothing.
- Files may use each other, and each is read once.
- What a `pub` names has to be `pub` as well: who calls a function can write down what it takes, gives and fails with.
- A variable may have the name of a file that is used, and hides it to the end of its block, as with the parts of the library: files are called `request`, `links` and `user`, and so are variables. Types start with a capital, so `links.Link` never is about a variable. Who meant the file is told why it is not.
- Not there: private fields, giving on what another file has, and naming single functions in a `use`.

## Tests

```
test "adds" {
    assert add(1, 2) == 3
    assert find(9) fails NotFound
}
```

`fails` is the word that a function lists its errors with, and says the same here. It takes one error or none, and no fields: those are looked at with `catch`.

## Made for agents

No model has seen Pep, so the tools have to teach it:

- **Errors that teach.** The compiler recognizes habits from PHP, JavaScript and Rust, and answers with the Pep way. A `Write:` line is only there when it is right where it stands; else the message says what there is to choose from. What only comes from another mistake is not told, and one mistake is one message.
- `pep guide` prints the language guide for the installed version, `pep guide mysql` only the sections about that, and `pep guide reference` a line for each name of the library, which is made from its source.
- `pep check --json` prints errors in a form tools can read.
- `pep fmt` has one style and no settings.

```
hello.pep:3:1  Pep has no `$` on variables.
Write: let name = "Dau"
```

This is to be measured, not assumed: give an agent the guide and a fixed set of tasks, and count how many it solves and in how many tries.

## Left out on purpose

Pointers, manual memory, null, exceptions, classes, inheritance, macros, build scripts, `async` as a word of the language, and anything about HTTP routes.

## Decided for later

- **More for generics:** asking what a `T` can do. Not until real libraries need it.

## Undecided

- **Services.** Shared state for servers, and whether functions state what they use (`needs`). Waits until there are servers.
