# Pep guide

This is all of Pep that works in this version. Every example runs as written, and `// ->` shows what it prints.

A program runs from top to bottom. A statement ends with its line: no semicolons, no `$`. A line goes on after an operator, a comma, or inside `( )` and `[ ]`, and when the next one starts with `.`, `&&`, `||`, `??` or `catch`. No line starts with a `+`: put it at the end of the one before.

```pep
print(1 + 2 * 3)     // -> 7
print(7 / 2)         // -> 3
print(-7 % 3)        // -> -1
print(2 > 1)         // -> true
```

**Your first web app:** read [text](#text), [structs](#structs), [missing values](#missing-values), [functions as values](#functions-as-values) and [failures](#failures), then [a web server](#a-web-server) with its [settings](#settings) and [forms](#forms-and-uploads), [MySQL](#mysql), [transactions](#transactions) and [passwords](#passwords-and-tokens), then [tests](#tests) and [testing a handler](#testing-a-handler), and at last [running it for real](#running-it-for-real). Look up the rest when you need it.

## Where to find what

- [Types](#types), [variables](#variables), [operators](#operators): `const`, `==`, `&&`, `??`; [locked and changing values](#locked-and-changing-values): `let`, `let mut`
- [Whole numbers](#whole-numbers) and [floats](#floats): `int`, `float`, `%`, `&`, `<<`, `round`, `format`, `toInt`, `toFloat`, `math.pi`, `math.e`
- [Text](#text): `split`, `trim`, `slice`, `indexOf`, `replace`, `lines`, `padLeft`; as [bytes](#bytes-and-the-web): `base64`, `hex`, `urlEncode`, `escapeHtml`, `isUtf8`, and numbers in protocols: `bigEndianAt`, `bigEndian`, `xor`
- [Lists](#lists) and [maps](#maps): `0..5`, `push`, `get`, `sorted`, `map`, `filter`, `find`, `has`, `merged`, `keys`
- [Structs](#structs), [missing values](#missing-values), [enums](#enums): `...`, `?`, `none`, `if let`
- [Match](#match), [if](#if), [loops](#loops): `match`, `for`, `while`, `break`, `continue`
- [Functions](#functions): defaults, [as values](#functions-as-values), [`type`](#names-for-types), [`<T>`](#types-for-any-type), [that remember](#functions-that-remember), [`never`](#functions-that-do-not-come-back)
- [Failures](#failures): `error`, `fail`, `fails`, `catch`, `?`; [passed on](#passing-on-the-failures-of-a-function) with `fails E`; [cleaning up](#cleaning-up): `defer`
- [Tests](#tests): `test`, `assert`, `pep test`; [of commands](#testing-a-command): `test.run`, `test.start`, `test.output`, `test.wait`, `test.stop`, `test.kill`, `test.Process`; [waiting](#waiting-in-a-test): `test.until`; [the time](#the-time-in-a-test): `test.setTime`, `test.forward`
- [More than one file](#more-than-one-file): `use`, `pub`
- [Packages](#packages), files of other projects: `pep add`, `pep install`, `pep update`, `pep remove`, `pep verify`, `pep guide @money`, `pep.json`, `pep.lock`; [making one](#making-a-package)
- [Files](#reading-and-writing-files): `file.read`, `file.part`, `file.write`, `file.append`, `file.exists`, `file.list`, `file.size`, `file.rename`, `file.delete`, `file.makeFolder`, `file.deleteFolder`, `file.isFolder`, `file.isLink`, `file.Problem`; [taken along](#files-that-the-program-takes-along): `file.embedded`; [`file.replace`](#private-files-and-whole-ones), `file.changed`, `file.mode`, `file.setMode`; [line by line](#line-by-line): `file.open`, `file.line`, `file.close`, `file.Reader`; [piece by piece](#piece-by-piece): `file.create`, `file.put`, `file.finish`, `file.Writer`; `file.lock`, `file.unlock`
- [CSV](#csv): `csv.fields`, `csv.read`, `csv.line`, `csv.asText`, `csv.Invalid`
- [Time](#time): `time.now`, `time.sleep`, `time.date`, `time.from`, `time.Date`, `time.text`, `time.iso`, `time.read`, `time.milliseconds`, `time.microseconds`; [time zones](#time-zones): `time.offset`, `time.local`, `time.Local`, `time.fromLocal`, `time.NoZone`, `time.NoMoment`
- [Passwords and tokens](#passwords-and-tokens): `crypto.hashPassword`, `crypto.checkPassword`, `crypto.token`, `crypto.code`, `crypto.random`, `crypto.sha256`, `crypto.sign`, `crypto.same`; [for old protocols](#for-old-protocols): `crypto.oldMd5`, `crypto.oldHmacSha1`, `crypto.crc32`
- [The program itself](#the-program-itself): `program.args`, `program.env`, `program.processId`, `program.input`, `program.line`, `program.warn`, `program.exit`; [what the whole program needs](#what-the-whole-program-needs): `program.keep`, `program.kept`; [stopping](#a-script-that-runs-until-it-is-told-to-stop): `program.stopping`; [options](#options-of-a-command): `program.options`, `program.readOptions`, `program.Options`, `program.wrongUse`; [other programs](#other-programs): `program.run`, `program.Result`, `program.Problem`; [that run beside this one](#a-program-that-runs-beside-this-one): `program.start`, `program.nextLine`, `program.output`, `program.errors`, `program.signal`, `program.wait`, `program.stop`, `program.kill`, `program.Process`
- [JSON](#json): `json.write`, `json.read`, `json.Invalid`, `json.Problem`, `json.readAll`, `json.Read`, `json.valid`, `json.Field`, `json.changed`, `json.isThere`, `json.valueOf`; [strict](#names-that-nobody-knows): `json.Mode`; [parts as they are](#parts-that-stay-as-they-are): `json.Raw`, `json.rawOf`
- [A web server](#a-web-server): `http.serve`, `http.CannotListen`, `http.Request`, `http.Response`, `http.Header`, `http.text`, `http.json`, `http.redirect`, `http.header`, `http.headers`, `http.cookie`, `http.setCookie`, `http.client`, `http.Client`, `http.values`, `http.allValues`
- [Testing a handler](#testing-a-handler): `http.makeRequest`, `http.makeHead`, `http.start`, `http.stop`, `http.Server`, `http.setClient`
- [Settings](#settings) of a server: `http.Settings`, `http.asked`, `http.askedAt`, `http.mistake`, `http.Mistake`
- [Forms and uploads](#forms-and-uploads): `http.readValues`, `http.fields`, `http.uploads`, `http.Upload`; [large bodies](#large-bodies): `http.Folder`, `http.saveUpload`, `http.saveBody`, `http.part`; [files](#files) for browsers: `http.file`, `http.static`; [answers piece by piece](#answers-piece-by-piece): `http.stream`, `http.pieces`, `http.Piece`, `http.isStream`; [events](#events-for-a-browser): `http.event`, `http.eventRetry`, `http.eventComment`; [WebSockets](#websockets): `http.socket`, `http.receive`, `http.sendText`, `http.sendBytes`, `http.closeSocket`, `http.Socket`, `http.SocketSettings`, `http.Message`; [as a client](#websockets-of-others): `http.openSocket`; [when an answer has ended](#when-an-answer-has-ended): `http.ended`, `http.End`
- [What all workers share](#what-all-workers-share): `shared.add`, `shared.count`, `shared.left`, `shared.wait`, `shared.put`, `shared.text`, `shared.forget`, `shared.reserve`, `shared.join`; [messages for many](#messages-for-many): `shared.post`, `shared.posts`, `shared.posted`, `shared.Post`
- [Running it for real](#running-it-for-real): stopping, a new version, systemd, the log, how many workers; [what the server writes by itself](#what-the-server-writes-by-itself); [several listeners](#several-listeners) in one program: `program.serve`, `http.listener`, `net.listener`, `net.datagramListener`, `program.Listener`, `program.Serving`
- [Calling other services](#calling-other-services): `http.get`, `http.post`, `http.postForm`, `http.send`, `http.Call`, `http.isOk`, `http.headerOf`, `http.cookiesOf`, `http.Failed`, `http.Reason`; [large answers and files](#large-answers-and-files): `http.open`, `http.read`, `http.close`, `http.download`; [a gateway](#a-gateway): `http.passOn`; a [WebSocket](#websockets-of-others)
- [A connection of your own](#a-connection-of-your-own), for mail, Redis and all that is not HTTP: `net.connect`, `net.write`, `net.readLine`, `net.read`, `net.secure`, `net.finish`, `net.peer`, `net.Peer`, `net.close`, `net.Connection`, `net.Failed`, `net.Reason`; [a server of your own](#a-server-of-your-own): `net.serve`, `net.Settings`
- [Datagrams](#datagrams) of UDP: `net.bind`, `net.sendTo`, `net.receive`, `net.Socket`, `net.Datagram`, `net.local`, `net.closeSocket`, `net.addressBytes`, `net.addressText`; [a server for datagrams](#a-server-for-datagrams): `net.serveDatagrams`, `net.DatagramSettings`; [sockets that a worker opens](#sockets-that-a-worker-opens): `net.startDatagrams`, `net.named`, `net.names`, `net.keepFor`, `net.End`, `net.hearUndelivered`, `net.Undelivered`
- [Addresses](#addresses): `url.parse`, `url.Parts`, `url.Invalid`, `url.origin`, `url.sameOrigin`, `url.text`, `url.query`
- [Work that runs at once](#work-that-runs-at-once): `async.start`, `async.wait`, `async.map`, `async.Task`; [when a mistake must not end the rest](#work-that-may-make-a-mistake): `async.attempt`, `async.passOn`, `async.Outcome`, `async.Cause`; [a time limit](#a-time-limit-for-work): `async.Cause.TimeOver`
- [MySQL](#mysql): `mysql.use`, `mysql.query`, `mysql.one`, `mysql.run`, `mysql.Done`, `mysql.NoRow`, `mysql.Duplicate`, [a database that is not there](#a-database-that-is-not-there), [how many connections](#connections): `mysql.connections`, `mysql.Connections`, [many rows](#many-rows): `values ?`, [large results](#large-results): `mysql.each`, [transactions](#transactions): `mysql.transaction`, `mysql.inTransaction`, `mysql.Level`, [`mysql.Sql`](#statements-in-parts), `mysql.raw`, [`mysql.Value`](#values-that-are-chosen)
- [Processes](#processes), [mistakes while running](#mistakes-while-running) and [your own](#mistakes-of-your-own): `program.mistake`, and what [Pep does not have](#pep-does-not-have)

## Types

`int` is a whole number, 64-bit, and `float` one with a fraction: see [whole numbers](#whole-numbers) and [floats](#floats). `bool` is `true` or `false`. Nothing is converted but an `int` next to a `float`: `if 1 {` is refused, write `if x != 0 {`.

`string` is text or any other bytes, `list<int>` is a list of `int`, and `map<string, int>` has an `int` for each `string`. `string?` is a text or nothing: see [missing values](#missing-values). Your own types are structs and enums.

## Variables

A variable made with `let` never changes. One made with `let mut` can. A type may be written, and is not needed.

```pep
let width = 4
let mut count: int = 1
count += width
count = count * 2
print(count)         // -> 10
```

Also `-=`, `*=`, `/=` and `%=`, and `&=`, `|=`, `^=`, `<<=` and `>>=` for [bits](#whole-numbers). There is no `++`. A name cannot be used again while the first one can still be seen.

### Locked and changing values

`let` locks a value: the variable stays what it is, and so does all that is in it. `let mut` makes a variable that can change.

```pep
struct User { name: string, tags: list<string> = [] }

let user = User { name: "Dau" }      // locked
let mut names = ["Dau", "Bang"]      // can change
names.push("Crab")
names[0] = user.name.upper()
print(names.join(" "))               // -> DAU Bang Crab

let mut changed = user               // a copy, which can change
changed.name = "Pep"
changed.tags.push("admin")
print("{changed.name} {changed.tags.len}") // -> Pep 1
print("{user.name} {user.tags.len}") // -> Dau 0
```

- **A `let` is locked inside too.** For the `user` above, `user = changed`, `user.name = "Pep"` and `user.tags.push("admin")` are all refused. So it is with a list or a map: nothing can be put into it, taken out or replaced.
- **Every value is a copy of its own.** To change what is locked, copy it into a `let mut`, as `changed` above. The first one stays as it was. A `let` made from a `let mut` also keeps what was in it at that moment.
- **What gets its name in another way is locked as well:** a parameter, what a `for` goes over, and what an `if let` finds. `let mut rest = items` in a function gives a copy that can change, and whoever called it sees nothing of that.
- **If you know JavaScript:** there a `let` can change. In Pep it cannot, and what can is a `let mut`.

Take `let`, and `let mut` only for what has to change. If you forget the `mut`, the compiler says where it is missing.

### Names that are not needed

`_` throws a value away instead of giving it a name. It can stand anywhere a variable or parameter name does, and more than once in the same place, as in `fn(_, x, _) { x }` or `let _ = ...`. It cannot be read.

### Constants

A function sees no variable of the script. What never changes and all of them need is a `const`:

```pep
const hour = 60 * 60
const maxUsers = 100
const rate: float = 0.21
const greeting = "At most {maxUsers} users"

fn hours(seconds: int): float { seconds / hour.toFloat() }

print(hours(5400))                   // -> 1.5
print("{greeting}, {rate}")          // -> At most 100 users, 0.21
print(match 100 { maxUsers -> "full", _ -> "free" }) // -> full
```

It stands at the top level of a file, before or after what uses it, and is an `int`, a `float`, a `bool` or a `string`. Its value can have numbers, texts, `true`, `false`, operators and other constants in it. The compiler works it out and puts it in where the name stands, so it costs nothing while running. Nothing can be called in it, and no variable can have its name. What is only known when the program runs, such as an address from the environment, goes into [`program.keep`](#what-the-whole-program-needs). For a list, a map, a struct, or anything that is calculated by a function, write a function: `fn kinds(): list<string> { ["png", "jpg"] }`.

Other files see it with a `pub` before it: see [more than one file](#more-than-one-file).

### Names of variables

The words of the language cannot be names: `let`, `var`, `fn`, `struct`, `enum`, `match`, `assert`, `none`, `fail`, `fails`, `catch`, `return`, `defer`, `if`, `else`, `while`, `for`, `in`, `break`, `continue`, `true` and `false`. `var` was once the word for `let mut`, and the compiler says so. `mut` is not one of these words: it means something only between `let` and a name, so `let mut = 1` is a variable called `mut`.

A variable may be called like a part of Pep, such as `file` or `time`. Where it can be seen, `file.name` is about the variable: after `let file = file.read(path)?` there is no `file.write`. So it is with a [file of your own](#more-than-one-file) that is used.

## Operators

From the ones that bind tightest: `-x` `!x` `~x`, then `*` `/` `%`, then `+` `-`, then `==` `!=` `<` `<=` `>` `>=`, then `&&`, then `||`, then `??`. Comparisons do not chain: write `a < b && b < c`.

`&`, `|`, `^`, `<<` and `>>` work on the bits of an `int`. They have no place in that order: next to any other operator they need parentheses, as in `(flags & 4) != 0`.

## Whole numbers

```pep
print(1_000_000 + 0xff + 0b101)      // -> 1000260
print((-5).abs())                    // -> 5
print(12.min(10))                    // -> 10
print(2.pow(10))                     // -> 1024
print(255.toString(16))              // -> ff
print("ff".toInt(16) ?? 0)           // -> 255
print((6 & 3) | (1 << 4))            // -> 18
print(int.max)                       // -> 9223372036854775807
```

- `abs()`, `min(other)`, `max(other)` and `pow(n)` give an `int`. `0.max(x).min(100)` keeps x from 0 to 100.
- `toString()` gives a text, and `toString(base)` one with another base, from 2 to 36. In a text `"{x}"` does the same.
- A result below `int.min` or above `int.max` is a mistake and stops the program, and so is a power below 0. Nothing wraps around, and nothing becomes a `float`.
- `~x` turns every bit around. `<<` drops the bits that go out at the top, `>>` keeps the sign, and a shift is from 0 to 63.
- A `bool` has `toString()` as well. It is no number: write `if b { 1 } else { 0 }`.

## Floats

A `float` has digits on both sides of its point, as `0.5`, or an exponent, as `1e9`. It is always shown with a point, and with the fewest digits that mean the same float.

```pep
let price = 19.99
let count = 3
print(price * count)                 // -> 59.97
print(7 / 2.0)                       // -> 3.5
print(0.1 + 0.2)                     // -> 0.30000000000000004
print(1e25)                          // -> 1.0e+25
let mut total: float = 0
total += count
print(total)                         // -> 3.0
print(count.toFloat() / 2)           // -> 1.5
print(2.7.toInt())                   // -> 2
print("2.50".toFloat() ?? 0)         // -> 2.5
print((price * 10).round() / 10)     // -> 20.0
print((price * count).format(1))     // -> 60.0
print(7.5 % 2)                       // -> 1.5
print(2.0.pow(0.5))                  // -> 1.4142135623730951
print((math.pi / 6).sin().format(3)) // -> 0.500
```

An `int` next to a `float` becomes one, and so does a whole number that is written where a float is wanted. For any other `int` write `.toFloat()`. A `float` becomes an `int` only with `.toInt()`, which cuts off what is behind the point.

- `format(digits)` gives a text with exactly so many digits after the point, to show a price: `1.005.format(2)` is `1.01`, and `3.0.format(0)` is `3`. `toString()` gives all digits.
- `round()`, `floor()`, `ceil()`, `abs()`, `sqrt()`, `min(other)`, `max(other)` and `pow(y)` give a `float`. `round` goes away from zero at a half: `2.5.round()` is `3.0`.
- `/` of two `int`s is an `int`, also in `1 / 2 * price`. Write `price / 2` or `1.0 / 2`.
- `exp()`, `log()` with the base e, `log10()` and `log2()`, and `sin()`, `cos()`, `tan()`, `atan()` and `y.atan2(x)` with angles in radians. `math.pi` and `math.e` are values. They round as well as the last digit allows, or one step beside it.
- `%` gives what is left, exactly, with the sign of the left side.
- A float is no key of a map and nothing for `match`.
- Many fractions have no exact float, so compare with a distance: `(a - b).abs() < 0.001`. For money count cents in an `int`.
- What is too large becomes `inf`, and what has no answer, such as `(-1.0).sqrt()`, is `nan`, which equals nothing, not even itself. `isFinite()` is false for both, and `isNan()` finds a `nan`.

## Text

Text stands in `"`. A value in `{ }` is put in: `int`, `float`, `bool` and `string` can be. `+` joins two texts, and never a text and a number.

**Every `{` in it starts a value.** It is `"{name}"`, and neither `"$name"` nor `"${name}"` nor `"{$name}"`. For a dollar before a variable write `"$" + "{price}"`. A plain `{` is `\{`, and a plain `}` needs nothing. Only `{}`, with nothing in it, is the two braces: `"{}"` is an empty object in JSON. The value in the braces cannot start with a text of its own, but for a method of one, as in `{"-".repeat(5)}`.

**In `'` a text is raw**, as in PHP: nothing is put in, and only `\'` and `\\` mean something else than what is there. So it is right for a route, for JSON, for HTML, and for a brace alone.

```pep
let id = 5
print('/users/{id}' + " is /users/{id}")  // -> /users/{id} is /users/5
print('{"title": "x"}')              // -> {"title": "x"}
print('<a href="/">')                // -> <a href="/">
print("{id}".startsWith('{'))        // -> false
print('it\'s \d')                    // -> it's \d
```

In `"`, after a `\` comes `n` (new line), `r`, `t`, `"`, `\`, `{` or `}`, and nothing else. All other characters are written as they are, and any byte is made of its number, as in `[0x89].fromBytes() + "PNG"`.

```pep
let name = "Dau"
let mut line = "Hello {name}"
line += ", {1 + 1} new"
print(line)                          // -> Hello Dau, 2 new
print(line.len)                      // -> 16
print(name == "Dau")                 // -> true
print("a" < "b")                     // -> true
for word in "a b c".split(" ") {
    print(word)                      // -> a b c
}
```

```pep
let id = 5
print("\{\"id\":{id}}")               // -> {"id":5}
print("{}")                          // -> {}
```

**Over several lines** a text stands between `"""`, with values in `{ }`, or between `'''`, where nothing at all has a meaning of its own, also no `\`. It starts on the line after the first quotes. The last ones stand on a line of their own, and their indentation is taken away from every line. Quotes in it need no `\`.

```pep
let table = "users"
let page = """
    <a href="/{table}">
      All of them
    </a>
    """
print(page)                          // -> <a href="/users">   All of them </a>
print('''
    { color: "red" }
    ''')                             // -> { color: "red" }
```

That is how to write SQL. There is no new line at its end, unless an empty line stands before the last quotes.

```pep server
struct User { id: int, name: string }

fn members(team: int): list<User> {
    mysql.query("""
        select id, name from users
        where team = ? and active
        order by name
        """, team)
}
```

A value in such a text can go over several lines too, with blocks and with other texts in it. One between `"""` has its own last quotes and its own indentation.

```pep
let names = ["crab", "shrimp"]
print("""
    <ul>
    {names.map(fn(name) {
        """
        <li>{name}</li>
        """
    }).join("\n")}
    </ul>
    """)                             // -> <ul> <li>crab</li> <li>shrimp</li> </ul>
```

`.len` counts bytes, so `"é".len` is 2. `.charLen` counts characters.

```pep
let line = " Buy milk, Buy bread "
print(line.trim())                   // -> Buy milk, Buy bread
print(line.contains("milk"))         // -> true
print(line.trim().startsWith("Buy")) // -> true
print(line.trim().endsWith("Buy"))   // -> false
print(line.trim().replace("Buy", "Get")) // -> Get milk, Get bread
print("Dau".lower() + "Dau".upper()) // -> dauDAU
print(["a", "b"].join(", "))         // -> a, b
print("42".toInt() ?? 0)             // -> 42
print("4 2".toInt() ?? 0)            // -> 0
```

`split("")` does not split: it gives a list with all of the text, and `chars()` one with each character. `lower` and `upper` change only the letters `a` to `z`. `toInt` gives an `int?`: a number is digits with or without a `-` before them, and nothing else. `toInt(16)` reads them with another base, without a `0x`. `toFloat` gives a `float?` and also takes a point with digits after it and an exponent. What is too large is `none` for both.

```pep
let path = "photos/crab.jpg"
print(path.slice(7))                 // -> crab.jpg
print(path.slice(7, 11))             // -> crab
print(path.slice(-3))                // -> jpg
print(path.indexOf("/") ?? -1)       // -> 6
print(path.lastIndexOf("x") ?? -1)   // -> -1
print("é1".chars().join(" "))        // -> é 1
print("é1".reversed())               // -> 1é
print("7".padLeft(3, "0"))           // -> 007
print("crab".padRight(6, ".") + "5") // -> crab..5
print("-".repeat(5))                 // -> -----
for line in "one\r\ntwo\n".lines() {
    print(line)                      // -> one two
}
```

`slice(from, to)` takes the bytes from one place up to, and without, another. The first is 0, one below 0 counts from the end, and one that is outside is cut to the ends. `indexOf` and `lastIndexOf` count bytes as well, so they fit together. `chars`, `reversed`, `padLeft` and `padRight` go by characters. There are also `trimLeft` and `trimRight`.

### Bytes and the web

A string can hold any bytes, such as those of a picture. Nothing looks at them but JSON, which is text, and `isUtf8()`, which says whether they are.

```pep
let bytes = "é".bytes()
print("{bytes[0]} {bytes.len}")               // -> 195 2
print([72, 105].fromBytes())                  // -> Hi
print("Hi".byteAt(0))                         // -> 72
print([255].fromBytes().isUtf8())             // -> false
print("Hi!".base64())                         // -> SGkh
print("SGkh".fromBase64() ?? "wrong")         // -> Hi!
print("Hi".hex())                             // -> 4869
print("4869".fromHex() ?? "wrong")            // -> Hi
print("a b&c".urlEncode())                    // -> a%20b%26c
print("a%20b%26c".urlDecode() ?? "wrong")     // -> a b&c
print("<b>\"Dau\"</b>".escapeHtml())          // -> &lt;b&gt;&quot;Dau&quot;&lt;/b&gt;
```

Protocols write a number in one to eight bytes, the highest first. `bigEndianAt(place, width)` reads one, `bigEndian(width)` writes one, and `xor` mixes two strings of the same length:

```pep
let head = "\r\n".repeat(2) + 3478.bigEndian(2) + 0x2112A442.bigEndian(4)
print("{head.len} {head.bigEndianAt(4, 2)} {head.bigEndianAt(6, 4) == 0x2112A442}") // -> 10 3478 true
print("abc".xor("   "))                       // -> ABC
print((-2).bigEndian(8).hex())                // -> fffffffffffffffe
```

A place that is not there, a number that does not fit into so many bytes and strings of different lengths are [mistakes](#mistakes-while-running), as with `byteAt`: so look at `len` first when the bytes come from others. With 1 to 7 bytes a number is never below 0. With 8 all bits are used, and one above `int.max` comes out below 0.

What reads can find something wrong, and is `none` then. `escapeHtml` makes any text safe to put into HTML, also into an attribute in quotes. `urlEncode` is for one value in an address. For all that comes after a `?` there is [`http.values`](#a-web-server), where a `+` is a space, and for a whole address [`url.parse`](#addresses).

## Lists

```pep
let mut names = ["Dau", "Bang"]
names.push("Crab")
names[0] = "Pep"
print(names[0])                      // -> Pep
print(names.len)                     // -> 3
for name in names {
    print(name)                      // -> Pep Bang Crab
}
let empty: list<int> = []
print(empty.len)                     // -> 0
```

The first item is `[0]`. A place that is not there stops the program. An empty list needs its type written, but where the other side of an `if` or another arm of a `match` says it: `if isNew { [] } else { names }`.

```pep
let mut prices = [5, 3, 9, 3]
prices += [7]
prices.insert(0, 1)
print(prices.remove(1) ?? 0)         // -> 5
print(json.write(prices))            // -> [1,3,9,3,7]
print(json.write(prices.sorted()))   // -> [1,3,3,7,9]
print(json.write(prices.unique() + prices.slice(-2))) // -> [1,3,9,7,3,7]
print("{prices.sum()} {prices.min() ?? 0} {prices.max() ?? 0}") // -> 23 1 9
print(prices.contains(9))            // -> true
print(prices.indexOf(3) ?? -1)       // -> 1
```

- `push`, `insert(at, item)`, `pop`, `remove(at)`, `clear` and `+=` change the list. All others leave it as it is and give something new.
- `+`, `slice` (as for a string), `reversed`, `contains` and `indexOf` work on lists of anything. `sorted`, `unique`, `min` and `max` are for `int`, `float` and `string`, and `sum` is for numbers. `sorted` puts anything in order when it gets a [function](#functions-as-values), and `map`, `filter`, `find`, `any` and `all` need one.
- `0..5` is the list `[0, 1, 2, 3, 4]`, wherever a value can stand, with any `int` on both sides. Before a point it takes parentheses: `(1..n + 1).map(fn(i) { "row {i}" })`. It is empty when the second number is not the larger one. To do something five times at once write [`async.map(0..5, fn(i) { ... })`](#work-that-runs-at-once).
- `insert` can also put an item right after the last one: `insert(list.len, item)`. Any other place that is not there stops the program.

When it is not sure that there is one, `get`, `first`, `last`, `min` and `max` give an item, and `pop` and `remove` take one out. All may give nothing, so they give a `string?` here:

```pep
let mut names = ["Dau", "Bang"]
print(names.get(5) ?? "nobody")      // -> nobody
print(names.first() ?? "nobody")     // -> Dau
print(names.pop() ?? "nobody")       // -> Bang
print(names.len)                     // -> 1
```

## Maps

A map has a value for each key, in the order in which they were added. A key is a `string` or an `int`.

```pep
let mut stock = ["crab": 3, "squid": 5]
stock["crab"] = 4
stock["shrimp"] = 1
print(stock["crab"] ?? 0)            // -> 4
print(stock["whale"] ?? 0)           // -> 0
print(stock.has("whale"))            // -> false
stock.remove("squid")
for name, count in stock {
    print("{name} {count}")          // -> crab 4 shrimp 1
}
print(stock.len)                     // -> 2
let empty: map<int, string> = []
print(empty.len)                     // -> 0
```

Any key may not be there, so `stock["crab"]` is an `int?`: see [missing values](#missing-values). `remove` gives what was there, `clear()` takes out everything, and `keys()` and `values()` give lists. `a.merged(b)` is a new map with all of both, in which the values of `b` count.

To change something in a map, say with `??` what it starts from. That is also how to count and to group:

```pep
let mut counts: map<string, int> = []
let mut byLength: map<int, list<string>> = []
for word in "the quick brown fox jumps over the lazy dog".split(" ") {
    (counts[word] ?? 0) += 1
    (byLength[word.len] ?? []).push(word)
}
print(counts["the"] ?? 0)            // -> 2
for length, words in byLength {
    print("{length}: " + words.join(" ")) // -> 3: the fox the dog 5: quick brown jumps 4: over lazy
}
```

After the `??` can also stand `return`, `continue`, `break` or `fail`: `(users[id] ?? return).name = "Dau"` changes a user only if there is one. The same works for a field or a variable that may be missing.

A list can give the place as well: `for i, name in names {`.

## Structs

Names of types start with a capital, all other names do not. A field with a default may be left out; the default sees no variables, calls no function and cannot fail. Fields stand on their own lines or have commas between them.

```pep
struct User {
    name: string
    age: int = 18
    tags: list<string> = []
}

let mut user = User { name: "Dau" }
user.age += 1
user.tags.push("admin")
let before = user
user.name = "Bang"
print("{user.name} {user.age}")      // -> Bang 19
print(before.name)                   // -> Dau
print(before.tags[0])                // -> admin
```

Where a variable has the name of the field, the name alone is enough: `User { name, age: 20 }`.

`...` makes a struct from another one of the same type, with some fields changed. It stands first, and once:

```pep
struct Request { path: string, body: string = "", user: string? = none }

let request = Request { path: "/orders", body: "tea" }
let user = "Dau"
let next = Request { ...request, user }
print("{next.path} {next.body} {next.user ?? "nobody"}") // -> /orders tea Dau
print(request.user ?? "nobody")                         // -> nobody
```

This copies no more than writing all fields would: nothing in a `let` or for a call, and nothing when a `let mut` is made from another `let mut` that is not used again, as in `request = Request { ...request, user }`. If both go on, the new one gets copies of the fields it takes over.

Every value is a copy of its own: changing `user` does not change `before`. Only a [`let mut`](#locked-and-changing-values), or something in one, can change. Lists, maps and structs cannot be printed as a whole; `json.write` makes a text of them.

`==` compares values, and all that is in them. It works on two of any type:

```pep
struct User { name: string, tags: list<string> = [] }
let users = [User { name: "Dau", tags: ["admin"] }, User { name: "Bang" }]
print(users[1] == User { name: "Bang" })               // -> true
print(users.contains(User { name: "Dau" }))            // -> false
print(users.indexOf(User { name: "Bang" }) ?? -1)      // -> 1
print(["a": 1, "b": 2] == ["b": 2, "a": 1])            // -> true
```

Two maps are the same when they have the same keys with the same values, in any order.

## Missing values

There is no null. A value that may be missing has a type with `?`, and is `none` when it is. It cannot be used before the program says what counts when it is missing:

```pep
struct Todo { title: string, note: string? = none }

fn find(todos: list<Todo>, title: string): Todo? {
    for todo in todos {
        if todo.title == title { return todo }
    }
    none
}

let todos = [Todo { title: "milk", note: "two" }, Todo { title: "bread" }]
for title in ["milk", "bread", "tea"] {
    let todo = find(todos, title) ?? continue
    if let note = todo.note {
        print("{title}: {note}")     // -> milk: two
    } else {
        print("{title}: no note")    // -> bread: no note
    }
}
print(find(todos, "tea") == none)    // -> true
```

- `a ?? b` is `a` when it is there, and else `b`. In place of `b` can stand `return`, `break`, `continue`, `fail` or a block, and only then `b` is worked out.
- `if let name = a { ... } else { ... }` gives it a name where it is there.
- `== none` and `!= none` ask only whether it is there. `todo.note == "two"` is false when there is no note.

A block after `??` is like an arm of a [match](#match): its last value counts, or it leaves.

```pep
fn greet(name: string?): string {
    let known = name ?? {
        print("Nobody is there.")
        return "Bye"
    }
    "Hello {known}"
}
print(greet("Dau"))                  // -> Hello Dau
print(greet(none))                   // -> Nobody is there. Bye
```

`??` is not for failures: "not there" and "could not look" are different things.

## Enums

An enum is one of several things, each with or without data.

```pep
enum Status { Open, Done }

enum Shape {
    Rectangle { width: int, height: int }
    Square { side: int }
    Empty
}

fn area(shape: Shape): int {
    match shape {
        Rectangle { width, height } -> width * height
        Square { side } -> side * side
        Empty -> 0
    }
}

print(area(Shape.Square { side: 3 }))          // -> 9
print(area(Shape.Rectangle { width: 2, height: 4 })) // -> 8
let status = Status.Open
print(status)                                  // -> Open
print(status == Status.Done)                   // -> false
```

After the condition of an `if` a `{` starts its block, so a variant with fields stands in parentheses there: `if shape == (Shape.Square { side }) {`.

An enum without any data can be printed and compared, and is its name in JSON and in a database. A variant can have a text of its own for all of that:

```pep
enum Status { Open = "open", InProgress = "in-progress" }
print(Status.InProgress)             // -> in-progress
let read: Status = json.read('"open"')?
print(read == Status.Open)           // -> true
```

## Match

`match` takes the first arm that fits. It has to cover everything, and `_` is for all the rest. An arm is one expression or a block. A `match` can be a value, like an `if`.

```pep
fn size(n: int): string {
    match n {
        0 -> "none"
        1 | 2 | 3 -> "few"
        _ -> "many"
    }
}
print(size(2))                                 // -> few

for path in ["/", "/todos/5", "/a/b/c"] {
    let answer = match path.split("/") {
        ["", ""] -> "home"
        ["", "todos", id] -> "todo {id}"
        _ -> "not found"
    }
    print(answer)                              // -> home todo 5 not found
}
```

It looks at an enum, an `int`, a `string`, a `bool` or a list. In a list a name stands for any item, and the length has to be the same. The fields of a variant can get another name: `Square { side: s }`.

An arm can have a condition behind an `if`, which sees what the pattern names. When it is not so, the arms below are asked:

```pep
fn answer(method: string, path: string): string {
    match path.split("/") {
        ["", "links"] if method == "GET" -> "all links"
        ["", "links"] if method == "POST" -> "a new link"
        ["", "links", id] if method == "GET" && id.toInt() != none -> "link {id}"
        _ if method == "DELETE" -> "nothing is deleted here"
        _ -> "not found"
    }
}
print(answer("POST", "/links"))                // -> a new link
print(answer("GET", "/links/7"))               // -> link 7
print(answer("GET", "/links/new"))             // -> not found
```

- An arm with a condition does not count for "it has to cover everything", so a variant needs one without as well, or `_`.
- With several patterns, `1 | 2 if isOpen`, it is for all of them. A pattern gives no name to the whole value: `_ if n > 3` uses the one it has.
- An arm of a [`catch`](#failures) has none. Put an `if` behind its `->`.

## If

No brackets around the condition. `else` goes on the line of the `}`. An `if` has a value when both sides end in one; there is no `? :`.

```pep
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

`0..3` is 0, 1 and 2. In a `for` it only counts, and makes no [list](#lists). `break` and `continue` work in both loops.

```pep
for i in 0..3 {
    print(i)         // -> 0 1 2
}
let mut n = 100
while true {
    n /= 3
    if n < 5 { break }
}
print(n)             // -> 3
```

## Functions

Parameters and results always have a type. The last expression is the result; `return` leaves early. A function that gives nothing back has no result type.

What a function of yours gives may be left unused. A line that is only `names.sorted()` or `http.text("no")` changes nothing at all, so it is refused: write `names = names.sorted()` or `return http.text("no")`.

```pep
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

Functions stand at the top level, in any order. A function sees its parameters and other functions, not the variables of the script. Parameters cannot change; one that is not used can be called `_`, more than once.

A parameter can have a default, for a call that leaves it out:

```pep
fn problem(status: int, message: string = "no reason", fields: list<string> = []): string {
    "{status}: {message}, {fields.len} fields"
}

print(problem(404))                     // -> 404: no reason, 0 fields
print(problem(422, "wrong", ["name"]))  // -> 422: wrong, 1 fields
```

- Those with a default come last, and a call leaves out as many as it wants from the end. Values have no names in a call. For many settings take a struct, whose fields can have defaults.
- The default is worked out anew by each call that needs it. It can be any value, also a call or a function, as in `show: fn(int): string = fn(n) { "{n}" }`, but it cannot use the other parameters, and it cannot fail. For one that depends on another parameter write `size: int? = none`, and `size ?? names.len` in the function.
- As [a value](#functions-as-values) a function takes all of its parameters, so write `fn(status) { problem(status) }` for less.

### Functions as values

The name of a function without `( )` is a value, as a number is. It can be in a variable, a field, a list or a map, and go into a function or come out of one. Its type is written like its first line, without names: `fn(int, string): bool`, or `fn(int)` for one that gives nothing back.

```pep
fn double(x: int): int { x * 2 }

fn twice(change: fn(int): int, x: int): int { change(change(x)) }

let f = double
print(f(4))                          // -> 8
print(twice(double, 3))              // -> 12
print(twice(fn(x) { x - 1 }, 3))     // -> 1
let square = fn(x: int): int { x * x }
print(square(5))                     // -> 25
```

`fn(x) { ... }` is a function without a name. Its types can be left out where the place it is for says them, and have to be written elsewhere. It can use the [variables around it](#functions-that-remember), which a function with a name cannot.

Lists take a function in `map`, `filter`, `find`, `any`, `all` and `sorted`:

```pep
struct User { name: string, age: int }

let users = [User { name: "Dau", age: 30 }, User { name: "Bang", age: 17 }, User { name: "Crab", age: 25 }]
let adults = users.filter(fn(user) { user.age >= 18 })
for user in adults.sorted(fn(a, b) { a.age < b.age }) {
    print(user.name)                 // -> Crab Dau
}
print(users.map(fn(user) { user.name }).join(", ")) // -> Dau, Bang, Crab
if let user = users.find(fn(user) { user.age < 18 }) {
    print(user.name)                 // -> Bang
}
print(users.any(fn(user) { user.age > 40 }))  // -> false
print(users.all(fn(user) { user.age > 10 }))  // -> true
```

- `return` leaves the function without a name, and not the one around it. What it gives need not be written, also not with a `return`: it is what the last line gives, or else the first `return`, and all of them have to give the same type. With a `return none` it is one with a `?`.
- `map` gives a list of what the function gives. `find` gives the first item for which it is `true`, or `none`.
- The function for `sorted` says whether its first value comes before the second. Items of which neither does keep their order.
- These functions cannot fail: handle a failure in them with `catch`, or write a `for`. To add up a list or to only do something with each item there is `for` as well, and so there is for maps.

A list or a map of functions is all that a router needs:

```pep
struct Request { method: string, path: string }
struct Route { method: string, path: string, handle: fn(Request): string }

fn home(request: Request): string { "Welcome" }
fn addUser(request: Request): string { "Added by {request.method}" }
fn missing(request: Request): string { "There is no {request.path}" }

let routes = [
    Route { method: "GET", path: "/", handle: home },
    Route { method: "POST", path: "/users", handle: addUser },
    Route { method: "GET", path: "/hello", handle: fn(request) { "Hello from {request.path}" } },
]

fn answer(routes: list<Route>, request: Request): string {
    for route in routes {
        if route.method == request.method && route.path == request.path { return route.handle(request) }
    }
    missing(request)
}

print(answer(routes, Request { method: "POST", path: "/users" }))   // -> Added by POST
print(answer(routes, Request { method: "GET", path: "/hello" }))    // -> Hello from /hello
print(answer(routes, Request { method: "GET", path: "/nothing" }))  // -> There is no /nothing

let byPath: map<string, fn(Request): string> = ["/": home, "/users": addUser]
let request = Request { method: "GET", path: "/" }
print((byPath[request.path] ?? missing)(request))                   // -> Welcome
```

- A function that can [fail](#failures) says so in its type, `fn(int): string fails NotFound`, and is called with `?` or `catch`. One that fails with less can be where one that fails with more is wanted. To take one that fails with anything, [write `fails E`](#passing-on-the-failures-of-a-function).
- One that may be missing is `(fn(int): string)?`, in parentheses, as `fn(int): string?` gives a `string?`. They are also needed around the type of a function that another one gives back, when one of them has a `fails`: see below.
- What comes out of a call or a map is called at once: `make()(1)`, `(routes[path] ?? missing)(request)`. In a field it looks like a method: `route.handle(request)`.
- `==` says whether two are the same function, and remember the same. A function cannot be printed, be JSON, be stored in a database or be the key of a map.
- Those of another file are values too, `users.find`, and so are those of Pep, such as `time.iso`. `print`, `json.write` and the like take more than one type, and the methods of a value belong to it: write a function that calls them.

A function that gives a handler and can fail itself has the type of the handler in parentheses, and its own `fails` after them:

```pep
struct Request { path: string }
error NoRoute

fn home(request: Request): string { "Welcome to {request.path}" }

fn route(path: string): (fn(Request): string) fails NoRoute {
    if path != "/" { fail NoRoute }
    home
}

let handle = route("/")?
print(handle(Request { path: "/" }))        // -> Welcome to /
```

When it is the handler that can fail, the `fails` stands in the parentheses: `fn route(path: string): (fn(Request): string fails NoRoute)`.

### Names for types

`type` gives a type a name, for one that is long and comes again and again:

```pep
struct Request { path: string }
struct Response { status: int = 200, body: string }

type Handler = fn(Request): Response
type Middleware = fn(Handler): Handler

fn home(request: Request): Response { Response { body: "Welcome" } }
fn closed(next: Handler): Handler { fn(request) { Response { status: 503, body: "Come back later" } } }

fn wrapped(handle: Handler, around: list<Middleware>): Handler {
    let mut all = handle
    for one in around { all = one(all) }
    all
}

print(wrapped(home, [])(Request { path: "/" }).status)        // -> 200
print(wrapped(home, [closed])(Request { path: "/" }).status)  // -> 503
```

It is only another name: a `Handler` and an `fn(Request): Response` are the same type. It can stand for any type, `type Tags = list<string>`, and be used wherever a type is. [Errors](#failures) can have a name together in the same way. It cannot have itself in it, which only a struct or an enum can.

### Types for any type

A struct, an enum, a function and a name for a type can take types in `< >`, as `list<T>` does. A `T` in it stands for any type:

```pep
struct Link { url: string, clicks: int = 0 }

struct Page<T> { items: list<T>, total: int, page: int = 1 }
enum Loaded<T> { Missing, Found { value: T } }

fn first<T>(items: list<T>): T? { items.get(0) }

fn find<T>(items: list<T>, isIt: fn(T): bool): Loaded<T> {
    for item in items { if isIt(item) { return Loaded.Found { value: item } } }
    Loaded.Missing
}

fn read<T>(text: string): T fails json.Invalid { json.read(text)? }

let links = [Link { url: "/a" }, Link { url: "/b", clicks: 5 }]
let page = Page { items: links, total: 12 }                     // a Page<Link>
print(json.write(page).len > 50)                                // -> true
print(first(["a", "b"]) ?? "nothing")                           // -> a
match find(links, fn(link) { link.clicks > 0 }) {
    Found { value } -> print(value.url)                         // -> /b
    Missing -> print("nowhere")
}

let again: Page<Link> = read(json.write(page))?
print(again == page)                                            // -> true
let empty: Loaded<int> = Loaded.Missing
print(empty == Loaded.Found { value: 1 })                       // -> false
```

- In a type the types are written, `Page<Link>`, and with a value or a call never: `Page { ... }` and `first(names)`. What each `T` is follows from the values and from the type that is expected. A type that one function in the call says for its parameter counts for the functions before it too. When both do not tell, as with `read` above, write the type on the `let`. It also counts on the left of a `??`, and without one there what stands on the right does: with `fn setting<T>(name: string): T?`, both `let limit: int = setting("limit") ?? 10` and `let limit = setting("limit") ?? 10` say that `T` is `int`.
- Nothing is known of a `T`. It can be stored, passed on, given back and compared with `==`, and it can go into a text, `json.write`, `json.read` and MySQL. For all else take a function, as `find` does, or `less: fn(T, T): bool`.
- Some types cannot do what a function does with its `T`, such as a function in `json.write` or a `bool` as the key of a `map<K, int>`. The message names the line that chose the type, and the line that it does not work in.
- A function like this is a value where the type says which one: `let f: fn(list<int>): int? = first`.
- `Page { ...page, total: 5 }` gives a page of the same type as `page`.
- `T?` is the `T` itself when that is a type like `string?`, as nothing can be missing twice.
- Each use with other types is compiled as if you had written it out, so it is as fast.
- Not there: asking for more of a `T`, types that are left out, and an `error` or a `const` with a `T`. What needs itself with a larger type each time, such as a `Page<T>` with a `Page<list<T>>` in it, is refused.

### Functions that remember

A function without a name can use the variables around it. It gets a copy of each when it is made, as with `use ($x)` in PHP, and keeps that as long as it exists itself:

```pep
let mut limit = 18
let isAdult = fn(age: int): bool { age >= limit }
limit = 21
print(isAdult(20))                   // -> true
print([15, 20, 25].filter(fn(age) { age >= limit }).len) // -> 1

fn adder(by: int): fn(int): int { fn(x) { x + by } }

let addFive = adder(5)
print(addFive(1))                    // -> 6

let mut all: list<fn(): string> = []
for name in ["a", "b"] { all.push(fn() { "I am {name}" }) }
print(all[0]())                      // -> I am a
```

- It remembers values of any type, also other functions, and what it uses of a function around it. In a loop each round makes a function with the values of that round.
- What it remembers never changes. `limit += 1` or `names.push(x)` in the function is refused, as nobody outside would see that. Give the new value back, or put a copy in a `let mut` of the function: `let mut mine = names`.
- Its parameters and variables need other names than those around it.
- It cannot call itself, as the variable for it is not there yet when it is made. That takes a function with a name.
- Its type says nothing about what it remembers, so both kinds fit in one list. Two are equal when they are the same `fn` in the program and all that they remember is equal.
- A function with a name, and a test, still see nothing of the script. Pass them what they need.

So a function can put something around another one. This is all that middleware is:

```pep
struct Request { path: string, token: string }
struct Response { status: int = 200, body: string }

fn auth(next: fn(Request): Response, token: string): fn(Request): Response {
    fn(request) {
        if request.token != token { return Response { status: 401, body: "Who are you?" } }
        next(request)
    }
}

fn home(request: Request): Response { Response { body: "Welcome to {request.path}" } }

let handle = auth(home, "secret")
print(handle(Request { path: "/", token: "secret" }).body) // -> Welcome to /
print(handle(Request { path: "/", token: "guess" }).status) // -> 401
```

### Functions that do not come back

A function that ends the program says `never` in the place of its result. It can stand wherever a value is wanted, as nothing goes on after it:

```pep
fn usage(problem: string): never {
    program.warn("{problem}\nUsage: resize FILE [small|large]")
    program.exit(2)
}

fn width(size: string): int {
    match size {
        "small" -> 200
        "large" -> 1200
        _ -> usage("There is no size {size}")
    }
}

let file = program.args().get(0) ?? "a.jpg"
let size = program.args().get(1) ?? "small"
if program.args().len > 2 { usage("Too much") }
print("{file}: {width(size)}")                 // -> a.jpg: 200
```

- So it can be behind a `??`, `let name = program.args().first() ?? usage("Which file?")`, an arm of a `match` or of a `catch`, one side of an `if`, and the end of a function with a result.
- Its own last line does not come back either: it is `program.exit`, another function that is `never`, or a `while true` without a `break`. An `if` or a `match` there needs that on every side. It has no `return`.
- It cannot fail, as a failure does come back. A function that makes an error gives it, and `fail` stands where it is called: `?? fail notFound(id)`.
- No variable, field or parameter is a `never`, but a function in one can be: `stop: fn(string): never`.

## Failures

Something that can go wrong in normal use is an `error`, with or without data. A function lists what it can fail with after `fails`, and `fail` leaves it.

```pep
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

A failure that does not matter is handled with an arm that does nothing: `file.delete(path) catch { _ -> {} }`.

The script itself and a test are no functions. The script is left with `program.exit(1)`, which counts as leaving wherever `return` does, and a test with `return`:

```pep
let name = program.args().first() ?? "Dau"
let text = file.read("/there/is/no/{name}") catch {
    file.Problem { problem } -> {
        print("cannot read it: {problem}")  // -> cannot read it: there is no such file
        program.exit(0)
    }
}
print(text)
```

A `type` gives a name to errors that come together again and again, with a `|` between them:

```pep
error NotFound
error TooFew { left: int }
error Closed

type Problems = NotFound | TooFew

fn take(stock: int, count: int): int fails Problems {
    if stock == 0 { fail NotFound }
    if count > stock { fail TooFew { left: stock } }
    stock - count
}

fn order(isOpen: bool, count: int): int fails Problems, Closed {
    if !isOpen { fail Closed }
    take(3, count)?
}

print(order(true, 5) catch { TooFew { left } -> left, _ -> 0 })  // -> 3
```

It stands only after `fails`, also in the type of a function, in another such `type`, or next to other errors. It means the same as writing them all, so `fail`, `catch` and messages name the errors themselves. After `fails` itself a comma and a `|` between two errors mean the same.

An arm names the fields it uses, `TooFew { left }`, and can give one another name, `TooFew { left: rest }`. There are no exceptions, no `try` and no `throw`.

What nobody who calls the function could do anything about, as something is wrong in the program or in how it is set up, is no failure but a [mistake](#mistakes-of-your-own).

### Passing on the failures of a function

A function that is handed another one can fail with whatever that one fails with. A name in the `< >` that stands after a `fails` is for this:

```pep
error Busy { by: string }
error Closed

fn retry<T, E>(times: int, work: fn(int): T fails E): T fails E {
    for i in 1..times { return work(i) catch { _ -> continue } }
    work(times)?
}

fn whenOpen<T, E>(isOpen: bool, work: fn(): T fails E): T fails E | Closed {
    if !isOpen { fail Closed }
    work()?
}

fn save(i: int): string fails Busy {
    if i < 3 { fail Busy { by: "round {i}" } }
    "saved in round {i}"
}

print(retry(5, save)?)                                          // -> saved in round 3
print(retry(2, save) catch { Busy { by } -> by })               // -> round 2
print(retry(2, fn(i) { i * 10 }))                               // -> 10
print(whenOpen(true, fn() { save(1)? }) catch { Busy -> "busy", Closed -> "closed" })  // -> busy
print(whenOpen(false, fn() { 1 }) catch { Closed -> 0 })        // -> 0
```

- What `E` is follows from the function that is given: all that a `?` or a `fail` in it lets out. For one that cannot fail it is nothing, and then the call takes no `?`, as in the third line. When two functions have the same `E` it is what any of them fails with.
- Nothing is known of an `E`. A `?` passes it on, and in a `catch` it has the arm `_`. An error that is named next to it, `fails E | Closed`, can have an arm of its own.
- A `type`, a struct and an enum can have one, after all other names in the `< >`: `type Work<T, E> = fn(T) fails E`. Who writes that type names the errors, `Work<int, Busy | Closed>`, or leaves them out when there are none, `Work<int>`.
- It costs nothing while running, as with a `T`.

### Errors as values

An error is a value too, like a struct with the same fields: in a variable, a parameter, a result, a field or a list. It is made as after `fail`, and one without fields to give is only its name. So `fail` takes any value that is an error, and a function can make the ones that come again and again:

```pep
error Stop { status: int = 500, message: string = "" }

fn notFound(what: string): Stop { Stop { status: 404, message: "There is no {what}" } }

fn find(id: int): string fails Stop {
    if id == 0 { fail notFound("link") }
    let broken = Stop
    if id > 100 { fail Stop { ...broken, message: "Too far" } }
    "link {id}"
}

for id in [5, 0, 101] {
    print(find(id) catch { Stop { status, message } -> "{status} {message}" })
}
// -> link 5
// -> 404 There is no link
// -> 500 Too far
print(notFound("a") == notFound("b"))    // -> false
```

Making one does nothing else: only `fail` leaves the function, which still lists the error after its `fails`. The value of a `fail` is always one error, as no value can be one of several: for that there is an `enum`.

A function can also fail with the errors of the library: `fail json.Invalid { field: "name", problem: "is taken", problems: [] }` in one that `fails json.Invalid`.

### Cleaning up

`defer { ... }` says what has to happen when the block it stands in is left, however that happens: at its end, with `return`, `fail` or a `?`, and out of a loop with `break` or `continue`.

```pep
fn count(path: string): int fails file.Problem {
    file.write(path, "milk\nbread\n")?
    defer {
        file.delete(path) catch { _ -> {} }
        print("cleaned up")
    }
    let lines = file.read(path)?.lines()
    if lines.len > 5 { return 5 }
    lines.len
}

print(count("/tmp/pep-guide-defer.txt")?)         // -> cleaned up 2
print(file.exists("/tmp/pep-guide-defer.txt"))    // -> false
```

So a transaction without [`mysql.transaction`](#transactions) is rolled back on every way out but the last:

```pep server
error Short

fn move(from: int, to: int, amount: int) fails Short, mysql.Duplicate {
    mysql.run("start transaction")
    defer { mysql.run("rollback") }          // after a commit this does nothing
    let has: int = mysql.one("select amount from accounts where id = ? for update", from) catch { mysql.NoRow -> 0 }
    if has < amount { fail Short }
    mysql.run("update accounts set amount = amount - ? where id = ?", amount, from)?
    mysql.run("update accounts set amount = amount + ? where id = ?", amount, to)?
    mysql.run("commit")
}
```

- It belongs to the block it is written in, also to an `if`, a round of a loop or the script, and not to the whole function. Several run in the opposite order. One that was not reached, as there was a `return` before it, does not run.
- What the block gives is worked out before, and a `defer` cannot change it. It sees the variables above it as they are when it runs, and can change a `let mut`.
- It cannot leave: no `return`, `fail` or `?`, no `break` or `continue` for a loop around it, and no other `defer` in it. A call that can fail is handled there with `catch`.
- In a [test](#tests) it also runs when an `assert` in that test is not so, after the message.
- It does not run when the program or the request is stopped: by a [mistake](#mistakes-while-running), `program.exit`, a signal, or a failure that nothing in the script handles. A transaction that a request left open is rolled back by the server.

## Tests

`pep test <file>` runs the tests in a file and not the script, and `pep run` leaves them out. A test that does not end within two minutes is ended and has failed; `PEP_TEST_SECONDS=600 pep test` gives each one more.

```pep
fn add(a: int, b: int): int { a + b }

test "adds" {
    assert add(1, 2) == 3
    assert add(-1, 1) == 0
}
```

`assert` can also say that a call fails, and with which error:

```pep
error NotFound
error TooFew { left: int }

fn take(stock: int, count: int): int fails NotFound, TooFew {
    if stock == 0 { fail NotFound }
    if count > stock { fail TooFew { left: stock } }
    stock - count
}

test "takes only what is there" {
    assert take(0, 1) fails NotFound
    assert take(2, 5) fails
    let left = take(2, 5) catch { TooFew { left } -> left, _ -> -1 }
    assert left == 2
}
```

There is no `?` after such a call. Without a name any failure will do. When it does not fail, or with another error, the message says what happened instead. What is in a failure is looked at with `catch`. `return` ends a test early, as passed.

An `assert` that is not so ends its test and shows both sides, as in `This is not so: 4 == 3`, also of lists and structs. A failure that a `?` passes on ends it too. Each test is a process of its own, so nothing is left for the next one. A test sees functions, constants and types, but not the variables of the script.

### Testing a command

`test.run(arguments, input, env, script)` runs the script of the file, in a process of its own as `pep run` would, and gives a `program.Result` with its `status`, `output` and `errors`, as [`program.run`](#other-programs) does. All of these can be left out.

```pep
let name = program.args().first() ?? {
    program.warn("Usage: greet NAME")
    program.exit(2)
}
print("{program.env("GREETING") ?? "Hello"} {name}")

test "greets" {
    assert test.run(["Dau"]).output == "Hello Dau\n"
    assert test.run(["Dau"], "", ["GREETING": "Ciao"]).output == "Ciao Dau\n"
}

test "wrong use says how" {
    let result = test.run()
    assert result.status == 2
    assert result.output == ""
    assert result.errors == "Usage: greet NAME\n"
}
```

It runs in the same folder as the test, with the same environment and what `env` adds. It works only in a test, and waits until the script is over, so for a server take [`http.start`](#testing-a-handler). When a test ends, everything that it has started is ended too.

`script` is another script of the project, so tests can have a file of their own. This is `greet.pep`:

```pep greet.pep
let name = program.args().first() ?? program.exit(2)
print("Hello {name}")
while program.args().contains("--forever") { time.sleep(0.01) }
```

And this could be `tests/greet.pep`. `test.start(script, arguments, env, input)` starts a script beside the test and goes on, for a worker that is stopped or killed in the middle:

```pep
test "greets" {
    assert test.run(["Dau"], "", [], "greet.pep").output == "Hello Dau\n"
}

test "a worker that is stopped" {
    let worker = test.start("greet.pep", ["Dau", "--forever"], ["GREETING": "Ciao"])
    test.until(fn() { test.output(worker).contains("Hello") })
    let result = test.stop(worker)
    assert result.status == 143
    assert result.output == "Hello Dau\n"
}
```

- The script is looked for in the folder of the file with the test, and then in those above it. Another file comes before the file itself, so in `tests/greet.pep` the name `greet.pep` is the one above. `../greet.pep` counts from the folder of the test. `""` is the script of the file itself.
- It is compiled along with the test, as `pep run` would, only with [cheap hashes](#passwords-and-tokens). So its name stands in the call, as a text or a [`const`](#constants), and its mistakes are told by `pep test`.
- `test.start` gives a `test.Process`, whose `id` is its number in Linux. `test.output(process)` is what it has printed so far.
- `test.stop(process)` sends a TERM signal and `test.kill(process)` a KILL signal, which ends it in the middle of whatever it does. `test.wait(process)` waits until it ends by itself. All three wait for its end and give its `program.Result`, also a second time. After a signal the status is 128 and its number: 143 for TERM, 137 for KILL.
- What does not end within 10 seconds lets the test fail. `test.wait(process, 60)` and `test.stop(process, 60)` wait longer.
- What still runs when the test ends, however it ends, is killed.
- When the test fails, what each of these scripts has printed stands below the line that says why, as does what a server from [`http.start`](#testing-a-handler) has printed.

### Waiting in a test

What happens beside the test takes a moment. `test.until(question)` asks again and again until the answer is `true`, and lets the test fail with its line when that was not so within 10 seconds, or as many as the second value says:

```pep
test "the worker writes its file" {
    let path = "/tmp/pep-guide-done.txt"
    let work = async.start(fn() {
        time.sleep(0.05)
        file.write(path, "done")?
        true
    })
    test.until(fn() { file.exists(path) }, 5)
    async.wait(work)?
    file.delete(path)?
}
```

The question can fail, such as with a `?` after `mysql.one` or `http.get`. That ends the waiting, and `test.until` fails with the same. So a second `?` stands behind `test.until`:

```pep
test "the third answer" {
    let server = http.start(fn(_) { http.text("{shared.add("asked", 1, 60)}") })
    test.until(fn() { http.get(server.address)?.body == "3" })?
}
```

### The time in a test

What expires is tested without waiting. `test.forward(seconds)` lets so many seconds pass at once, and `test.setTime(moment)` makes it another moment, also an earlier one:

```pep
fn isOver(ends: int): bool { ends <= time.now() }

test "a session ends after 30 minutes" {
    let ends = time.now() + 30 * 60
    shared.put("session", "Dau", 30 * 60)
    test.forward(29 * 60)
    assert !isOver(ends)
    assert shared.text("session") == "Dau"
    test.forward(2 * 60)
    assert isOver(ends)
    assert shared.text("session") == none
}

test "at the end of the year" {
    test.setTime(time.read("2026-12-31T23:59:50Z") ?? 0)
    assert time.text(time.now()).startsWith("2026-12-31")
    test.forward(10)
    assert time.date(time.now()).year == 2027
}
```

- The clock goes on from there. It is that of `time.now()`, of all that [`shared`](#what-all-workers-share) keeps for a time, and of a date in a [`Retry-After`](#calling-other-services). The servers that the test started with `http.start` follow it at once. A script that `test.run` or `test.start` starts has the time that the test has at that moment, and goes on from there by itself.
- All others stay as they are: `time.milliseconds()`, `time.microseconds()` and `http.askedAt()`, the time limits of a server, of a call and of [work](#a-time-limit-for-work), the log and the `Date` of an answer, the dates of certificates, and `file.changed`. A `time.sleep` still sleeps, for the real time.
- MySQL has its own clock: `now()` in a statement does not follow. So give it the time as a value: `where ends > ?` with `time.now()`.
- The next test starts with the real time. Outside of a test both are a mistake.

### Many files

`pep test` alone runs the tests of every `.pep` file below this folder, and `pep test shop` of those below `shop`. It ends with one line for all of them, and with status 1 when anything failed. The files are compiled at the same time, on all processors, and run one after the other, as tests of two files may use the same table or folder. Where they do not, `pep test --side-by-side` runs them at the same time as well. The output stays in the order of the files, and there what is written to standard error comes with the rest on standard output.

## More than one file

A file gives others what has `pub` before it: a `fn`, a `struct`, an `enum`, an `error`, a `type` or a `const`. This is `shop/users.pep`:

```pep shop/users.pep
pub struct User { name: string, level: Level = Level.Low }
pub enum Level { High, Low }
pub error NotFound
pub const limit = 100

pub fn find(id: int): User fails NotFound {
    if id != 5 { fail NotFound }
    User { name: clean(" Dau ") }
}

// Without `pub` it is private to this file.
fn clean(name: string): string { name.trim() }

test "names are clean" { assert clean(" a ") == "a" }
```

Another file names it at its top with `use`, and then writes the name of the file before all that comes from there:

```pep
use "shop/users"

fn greet(user: users.User): string { "Hello {user.name}" }

print(greet(users.find(5)?))                      // -> Hello Dau
print(greet(users.User { name: "Bang", level: users.Level.High })) // -> Hello Bang
let user = users.find(1) catch {
    users.NotFound -> users.User { name: "nobody" }
}
print(user.name)                                  // -> nobody
print(user.level == users.Level.Low)              // -> true
print(users.limit)                                // -> 100
```

- The path starts from the folder of the file with the `use`, and has no `.pep`: `use "../users"` is one folder up.
- A path that starts with `/` is looked for from that folder upwards, and the first one with such a file counts: in all files of a project `use "/shop/users"` is the same `shop/users.pep`. A file does not find itself this way: `/notes` in `tests/notes.pep` is the `notes.pep` above. It is not looked for above your home folder.
- `use "shop/users" as buyers` gives it another name, for when two files or a file and a part of Pep, such as `time`, have the same one.
- A variable or a parameter may be called like a file that is used. From there to the end of its block `users.len` is about the variable, so after `let users = users.all()` there is no `users.find`. `users.User` is still the type of that file.
- Only the file that is started runs code. One that another file uses has declarations and tests and nothing else, so put code in a function that others call.
- A variable cannot be `pub`. What never changes is a [`const`](#constants), and any other value comes from a function.
- What a `pub` names, such as the types of a function and its `fails`, has to be `pub` as well.
- Two files may use each other. A `use` is only for the file it stands in.
- `pep test shop/users.pep` runs the tests of that file, and not of those it uses. `pep check`, `run` and `build` take the file that is started, and find the others.

[examples/shop](../examples/shop/main.pep) is a small program of four files.

## Packages

A package is a git repository of Pep files that other projects use. It is compiled together with yours, from its source, into the one program. This gets one:

```sh
pep add https://github.com/dau/money          # the newest version
pep add https://github.com/dau/money@v1.2.0   # this one
pep guide @money                              # its README.md, and every name it has for others
```

A file of it is named with an `@`, the name of the package and the path of the file. After that it is like any other file:

```pep app
use "@money/money"

print(money.show(1250))     // -> 12.50
```

What the project uses is in its `pep.json`, which `pep add` writes:

```json
{
    "packages": {
        "money": "https://github.com/dau/money@v1.2.0"
    }
}
```

| Command | What it does |
| --- | --- |
| `pep add ADDRESS@VERSION` | gets a package, or another version of one that is there. The version is a tag, a whole commit, or `HEAD` for the newest commit. Without one it is the newest tag that is a number, such as `v1.2.0`, and the newest commit where there is none |
| `pep install` | gets what `pep.lock` says: for a new checkout, on a server, and after somebody else has changed the packages |
| `pep update`, `pep update NAME` | goes to the newest version of all packages in `pep.json`, or of one |
| `pep remove NAME` | takes a package away, with those that only it needed |
| `pep verify` | looks whether the files of all packages are those of `pep.lock`, without the network, and names up to ten that are others now. Ends with status 1 when not |
| `pep guide @NAME`, `pep guide @NAME WORD` | what a package says about itself, or only what is about a word such as `money.show`; `pep guide @NAME reference` has one line for each name |

- The address is one that `git` knows, with `https://` or `ssh://` or like `git@github.com:dau/money`, or the path of a repository on this machine that starts with `/`, `./` or `../`. For a private one `git` needs its key or password beforehand, as it cannot ask.
- The files are in `packages/NAME`, in the folder of your `pep.json`. That folder belongs to these commands. Commit `pep.json` and `pep.lock`. Leave `packages` out with a line `/packages/` in `.gitignore`, or commit it as well for a build that needs no network.
- **`pep.lock`** has the exact commit of each package and a checksum of its files. So everybody gets the same files, also when a tag has moved. Do not change what is in `packages`: `pep verify` and `pep install` notice it, and no command writes over it.
- A package that needs others brings its own `pep.lock`, when whoever wrote it has committed that. `pep add` and `pep install` then take what it needs at the commits in there, so you get what the package was tested with, also when a tag or `HEAD` has moved since. What your own `pep.json` names counts before that, and once your `pep.lock` has a package, that one says. Commit the `pep.lock` of a package that you write.
- All files of the repository are fetched. `pep add` counts the files besides Pep source. They have no effect in ordinary packages. The [SQLite experiment](sqlite.md) on this branch recognizes one specific binary by its SHA-256.
- Only `add`, `install`, `update` and `remove` use the network. `pep build`, `run`, `check` and `test` say `Run pep install` when a package is not there, or is not the version of `pep.lock`.
- `pep test` runs your tests, and not those of the packages. `pep test packages/money` runs those.
- Two packages may both have a file `users`, and so may you: give one another name with `as`, as in `use "@shop/users" as buyers`.
- **A program has one version of each package.** When two packages need different versions of a third, nothing changes, and the message says who wants which. Choose one with `pep add`. What your own `pep.json` names always counts, and the command says so when a package has asked for another. What does not fit then is a mistake that `pep check` finds, as in any of your files.
- Nothing of a package runs while it is fetched. In your program it can do all that your own code can, so look at what you add.

### Making a package

A `pep.json` at the top of a git repository makes it one, with the name that others write after the `@`: small letters, numbers and `-`.

```json
{
    "name": "money",
    "packages": {
        "dates": "https://github.com/dau/dates@v1.0.0"
    }
}
```

Its files are like all others, and `pub` says what is for others. This is `money.pep`, beside the `pep.json`:

```pep package
pub fn show(cents: int): string { "{cents / 100}.{two(cents % 100)}" }

fn two(n: int): string { "{n}".padLeft(2, "0") }

test "cents have two numbers" { assert show(1205) == "12.05" }
```

- `packages` are those that it needs itself, always with a version, and a file can only name a package that its own `pep.json` has. `pep add` and `pep test` work in the repository of a package as in any project.
- **`"folder": "src"`** says that the files for others are in that folder. Then `use "@money/rates"` is `src/rates.pep`, and what is beside it, such as examples and tests, cannot be named. Without it that is every file of the repository.
- In the package itself all stays as it is: `use "rates"` and `use "/src/rates"` find its own files, wherever it is. No path leads out of it.
- `README.md` is what `pep guide @money` prints, before the line that it makes of each `pub`. Write headings, as `pep guide @money rounding` prints the section with that word.
- A version is a tag: `git tag v1.0.0 && git push --tags`. Never move one, make the next.
- A package has files and nothing else: one with a link or with another repository in it is refused.
- To work on a package beside a project, add it by its path. `pep add ../money@HEAD` takes its newest commit, each time you call it. What is not committed is not seen.

## Reading and writing files

```pep
let path = "/tmp/pep-guide.txt"
file.write(path, "milk\n")?
file.append(path, "bread\n")?
print(file.read(path)?.trim().split("\n").len)    // -> 2
file.delete(path)?
print(file.exists(path))                          // -> false
let text = file.read(path) catch {
    file.Problem { problem } -> problem
}
print(text)                                       // -> there is no such file
```

These can fail with `file.Problem`, which has the `path` and the `problem`. Only `file.exists`, `file.isFolder` and `file.isLink` cannot. `file.write` replaces what was there. `file.list(path)` gives the names in a directory, in order. `file.makeFolder(path)` makes a folder with those above it, and is fine with one that is there. `file.deleteFolder(path)` deletes one with nothing in it. `file.rename(from, to)` also moves, and replaces a file that has the name already. `file.size(path)` is how many bytes a file has. `file.part(path, from, length)` gives at most `length` bytes from the byte `from` on, where the first is 0, less at the end of the file and `""` behind it. It reads only those, so the start of a file of many GB costs nothing: `file.part(path, 0, 12)`. What is read and written can be any bytes.

`file.isFolder(path)` is also true for a link to a folder. Such a link can lead back up, so a program that goes through all folders below one leaves out what `file.isLink(path)` says is a link.

### Private files and whole ones

```pep
let path = "/tmp/pep-guide-settings.json"
file.write(path, '{}', "600")?                     // only its owner can read it
file.replace(path, '{"token":"secret"}')?
print(file.mode(path)? + " " + file.read(path)?)  // -> 600 {"token":"secret"}
print(time.now() - file.changed(path)? < 60)      // -> true
file.setMode(path, "644")?
print(file.mode(path)?)                           // -> 644
file.delete(path)?
```

- A mode is a text, as for `chmod`: `"600"` is for the owner alone, `"644"` for all to read and the owner to write, `"755"` for a program. `file.write` and `file.replace` take one as their last value, and the file has it before the first byte is in it. Without one a new file can mostly be read by all, and one that is there keeps its mode. What cannot be a mode is a mistake.
- `file.replace(path, text)` is for a file that others may read at the same moment, or that must not be lost: they get all of the old one or all of the new one. It writes a file beside it, with a name like `.5f0c.tmp`, waits until that is on the disk, gives it the name, and has the folder written too, so that the new file is still the one after a power cut. When Linux cannot say what is at the path now, for another reason than that nothing is there, it fails and changes nothing. When something goes wrong, the old one is still there and the new one deleted. Only a program that is killed in the middle leaves it. A link stays a link, and the file it leads to is replaced.
- `file.replace` does not stop two programs from replacing what the other one wrote: for that there is a [lock](#one-at-a-time).
- `file.changed(path)` is when the file was last written, as [`time.now()`](#time) gives it, in whole seconds. A file that was written twice in one second looks the same.

### Line by line

`file.read` has all of a file in memory. A large one is read line by line, which needs only a small part of it at a time:

```pep
let path = "/tmp/pep-guide-log.txt"
file.write(path, "GET /\nPOST /todos\r\nGET /todos")?
let log = file.open(path)?
let mut count = 0
while true {
    let line = file.line(log) ?? break
    if line.startsWith("GET ") { count += 1 }
}
print(count)                                      // -> 2
file.delete(path)?
```

- `file.open(path)` gives a `file.Reader` and can fail with `file.Problem`. `file.line(log)` gives the next line without its end, `\n` or `\r\n`, as `lines()` does, and `none` after the last. Lines can have any length and any bytes.
- The file is closed after its last line. Who leaves the loop earlier writes `file.close(log)`, or it stays open until the end of the program, or in a server until its [request is over](#a-web-server). A closed one gives no more lines.
- `program.line()` is the same for standard input: `let line = program.line() ?? break`.

### Piece by piece

A large file is written the same way. `file.put` collects small pieces, so a line at a time is fast:

```pep
let path = "/tmp/pep-guide-numbers.csv"
let out = file.create(path, "600")?
file.put(out, "number,square\n")?
for i in 1..1001 { file.put(out, "{i},{i * i}\n")? }
file.finish(out)?
print(file.read(path)?.lines().len)               // -> 1001
file.delete(path)?
```

- `file.create(path)` makes the file, or empties the one that is there, and gives a `file.Writer`. The second value is a [mode](#private-files-and-whole-ones), as for `file.write`.
- What was put is in the file when `file.finish(out)` comes back, and before that whenever 64 KB are together. All three can fail with `file.Problem`, such as when the disk is full. After a `file.put` that failed the file is closed.
- One that nobody has finished is written to its end and closed when its request, the test or the script is over, and after a mistake in [`async.attempt`](#work-that-may-make-a-mistake). A script that ends with a mistake loses what was not written yet. Only `file.finish` tells you whether all went well.
- Others can read the file while it grows. One that must appear as a whole gets another name first, and then its own with `file.rename`.

### One at a time

Two runs of a command that read a file, change it and write it can lose what the other one did. With a lock on the file the second one waits:

```pep
let path = "/tmp/pep-guide-count.txt"
file.lock(path)?
let count = if file.exists(path) { file.read(path)?.toInt() ?? 0 } else { 0 }
file.replace(path, "{count + 1}")?
file.unlock(path)
print(file.read(path)?)                           // -> 1
file.delete(path)?
```

- `file.lock(path)` waits until no other program has this lock. `file.unlock(path)` gives it back, and so does the end of the program, however it ends.
- It only keeps out those who ask for the lock as well. Lock before you read, not only before you write.
- The file does not have to be there, and may be replaced or deleted. The lock is on a file beside it with `.lock` behind its name, `count.txt.lock`, which is made and stays there.
- To lock a file twice without giving it back is a mistake.
- It is for commands and for short moments. In a [server](#a-web-server) the whole worker waits meanwhile, with all its requests, until `file.unlock` or the [end of the request](#a-web-server) that has the lock. There use the database or [`shared`](#what-all-workers-share).

### Files that the program takes along

A page, a script for the browser or a statement of SQL is easier to write in a file of its own. `file.embedded` puts what is in such a file into the program when it is built, so the program is still one file on the server:

```pep page
fn page(): string { file.embedded("pages/hello.html") }

print(page().len)
```

- The path is from the folder of the file that says it, as with `use`, and is one text that is written out: the compiler reads the file, and says at this line when it is not there. For a path that is only known while the program runs there is `file.read`.
- It gives a `string` with the bytes as they are, so a picture works too. Nothing in it is a `{value}`.
- What is in the file when the program is built counts. After a change, build again.
- A program takes along only files of its own project, and a package only files of that package, also when a link leads elsewhere. One file can have 16 MB.
- A constant cannot be made of it, as of no call. A function that gives it costs nothing: the text is in the program once and is not copied.
## CSV

`csv.fields` takes a line of comma-separated values apart, and `csv.read` makes a struct of it, by the names of the columns. Both work on one line, so with `file.line` or `program.line` a file of any size needs only little memory:

```pep
struct Order { product: string, price: float, paid: bool = false }

let path = "/tmp/pep-guide-orders.csv"
file.write(path, '''
    day,product,price,paid
    2026-12-25,"Tea, green",2.50,true
    2026-12-25,Cup,cheap,
    2026-12-26,"12"" ruler",3,
    ''')?
let orders = file.open(path)?
let header = csv.fields(file.line(orders) ?? "")?
let mut record = 0
while true {
    let line = file.line(orders) ?? break
    record += 1
    let order: Order = csv.read(line, header, record) catch {
        csv.Invalid { problem } -> {
            print("record {record}: {problem}")
            continue
        }
    }
    print("{order.product} {order.price} {order.paid}")
}
file.delete(path)?
// -> Tea, green 2.5 true
// -> record 2: price needs a number, and got "cheap"
// -> 12" ruler 3.0 false
```

- A wrong line is a failure of its own, `csv.Invalid`, with all that is wrong in its `problem`. The third value is a number that comes back as its `record`, for who passes the failure on.
- A field in quotes can have commas in it, and quotes that are doubled. What is wrong with quotes is a failure and never guessed. A field that goes over several lines is refused too, so a quote too much never takes the lines after it along.
- A field of the struct is a `string`, an `int`, a `float`, a `bool`, an enum without data, or one of these with a `?`. What is empty counts as not there, but for a `string`. A line needs as many fields as the header. Columns that the struct does not have are ignored.
- `header` is only a list of names. A file without one gets `["day", "product"]`, and one with other names than your fields can be changed first.
- `csv.line(values)` makes a line of a `list<string>`, without its end, and puts in quotes only what needs it.

```pep
print(csv.line(["Tea, green", "2.50", "12\" ruler"]))    // -> "Tea, green",2.50,"12"" ruler"
```

**A file that people open in a spreadsheet** can do something there: a cell that starts with `=`, `+`, `-`, `@`, a tab or the end of a line is a formula. `csv.asText(value)` puts a `'` before such a value, and leaves all others as they are. Use it for what strangers have written, such as a name, and not for your own numbers. `csv.line` does not do it by itself, as a program that reads the file gets the `'` too:

```pep
print(csv.line([csv.asText("=1+1"), csv.asText("Ada"), "-5"]))    // -> '=1+1,Ada,-5
```

## Time

A moment is an `int`: the seconds since the start of 1970, in UTC. So a difference is a plain `-`, and tomorrow is `+ 86400`.

```pep
let start = time.read("2026-12-25T05:06:07+07:00") ?? 0
print(start)                                      // -> 1798149967
print(time.text(start))                           // -> 2026-12-24 22:06:07
print(time.iso(start + 86400))                    // -> 2026-12-25T22:06:07Z
let date = time.date(start)
print("{date.year} {date.month} {date.weekday}")  // -> 2026 12 4
let next = time.from(time.Date { year: date.year, month: date.month + 1 })
print(time.text(next))                            // -> 2027-01-01 00:00:00
```

- `time.now()` is this moment. `time.milliseconds()` and `time.microseconds()` are only for how long something took.
- `time.sleep(0.2)` goes on after so many seconds, 0 to 86400, and never too early, but when the program [is told to stop](#a-script-that-runs-until-it-is-told-to-stop) and asks for that. What was printed before is shown first. A request of a server sleeps alone: others go on meanwhile. If it has asked MySQL before, it keeps its connection until it is over, or waits for [pieces of work](#work-that-runs-at-once), and a worker has [10](#connections). For an `int` write `time.sleep(pause.toFloat())`.
- `time.read` takes what `time.text` and `time.iso` give, also without a time of day or with a zone, and gives an `int?`.
- `weekday` is 1 for Monday to 7 for Sunday.
- What clocks show somewhere is the next section. Adding a fixed number of hours is wrong for half of the year in most of Europe and America.

### Time zones

`time.offset(zone, moment)` is how many seconds the clocks of a place are ahead of UTC at that moment. Added to the moment it gives what they show, for `time.text` and `time.date`:

```pep
let zone = "Europe/Amsterdam"
let winter = time.read("2026-01-15 12:00:00") ?? 0
let summer = time.read("2026-07-15 12:00:00") ?? 0
print(time.offset(zone, winter)?)                               // -> 3600
print(time.text(summer + time.offset(zone, summer)?))           // -> 2026-07-15 14:00:00

// Every night at 3: the next one after this moment, today or tomorrow.
fn nextNight(zone: string, moment: int): int fails time.NoZone, time.NoMoment {
    let now = time.date(moment + time.offset(zone, moment)?)
    // By the moment and not by the hour: where clocks go back over 3, that hour comes twice.
    let today = time.fromLocal(zone, time.Date { ...now, hour: 3, minute: 0, second: 0 })?
    if today > moment { return today }
    time.fromLocal(zone, time.Date { ...now, day: now.day + 1, hour: 3, minute: 0, second: 0 })?
}
print(time.iso(nextNight(zone, summer)?))                       // -> 2026-07-16T01:00:00Z
print(time.iso(nextNight(zone, summer + 11 * 3600)?))           // -> 2026-07-16T01:00:00Z
```

The other way, from what the clocks show to the moment, has no single answer twice a year. `time.local` tells which of the three it is:

```pep
fn when(day: int, month: int): string fails time.NoZone, time.NoMoment {
    match time.local("Europe/Amsterdam", time.Date { year: 2026, month, day, hour: 2, minute: 30 })? {
        Once { moment } -> time.iso(moment)
        Twice { first, second } -> "{time.iso(first)} and {time.iso(second)}"
        Never { moment, shows } -> "never: at {time.iso(moment)} the clocks go on to {shows.hour}:00"
    }
}
print(when(15, 1)?)       // -> 2026-01-15T01:30:00Z
print(when(25, 10)?)      // -> 2026-10-25T00:30:00Z and 2026-10-25T01:30:00Z
print(when(29, 3)?)       // -> never: at 2026-03-29T01:00:00Z the clocks go on to 3:00

let offset = time.offset("Europe/Amsterdm", 0) catch {
    time.NoZone { zone, problem } -> {
        print("{zone}: {problem}")   // -> Europe/Amsterdm: there is no such zone in /usr/share/zoneinfo
        0
    }
}
```

- `Once` is any usual time. `Twice` is one in the hour that comes again when the clocks go back, with the earlier moment first. `Never` is one in the hour that is left out when they go forward: `moment` is when they do, and `shows` the `time.Date` that they show then.
- `time.fromLocal(zone, date)` is for who wants one moment in any case: the first of two, and for a time that is never there the moment at which the clocks go forward.
- In a `time.Date` what is too much goes on in the next, as for `time.from`: the 32nd of a month, or hour 24.
- A date more than 292 billion years from 1970 has no moment, as an `int` ends there. For such a one `time.local` and `time.fromLocal` fail with `time.NoMoment { date }`, whatever is in its fields, so a date that somebody has sent never stops the program.
- Zones have the names of the [tz database](https://www.iana.org/time-zones), such as `Asia/Ho_Chi_Minh`, with their capitals. They come from the files of the system in `/usr/share/zoneinfo`, which are the package `tzdata`. A small container may not have it: then only `"UTC"` is there, which needs no file.
- For any other name, also one that a user has sent, it is a `time.NoZone { zone, problem }`, and `problem` says why. A name cannot lead out of that folder, only a link that the system has put there.
- To keep something that happens at a place in the future, such as an appointment, keep its local time and its zone. Countries change their rules, and then the moment is another one.
- The file of a zone is read when it is asked for the first time, and then kept until the program ends, by each worker of a server. So new rules of the system count after a restart, or after [a new version](#running-it-for-real) has taken over.

## Passwords and tokens

- `crypto.hashPassword(password)` gives the hash to keep, and `crypto.checkPassword(password, hash)` says whether a password is right. The hashes are bcrypt, so those of PHP's `password_hash` work and the other way around. Only the first 72 bytes of a password count. Each takes about 0.4 seconds on purpose, in which a server goes on with other requests.
- `crypto.hashPassword(password, 13)` has a cost of your own, from 10 to 20. Without one it is 12, and each one more takes twice as long. `checkPassword` reads the cost from the hash.
- Under `pep test` all hashes are made with the cost 4, the lowest there is, so that a login in a test takes almost no time. That is decided when a program is compiled: one that `pep run` or `pep build` makes has no such code in it. A hash that stands in the source, or that the application stored, takes as long to check as ever. A cheap one that a test leaves in a database stays cheap, so give tests a database of their own.
- A login that is quick for a name that does not exist tells which names do. So do the same work there and throw the result away: `crypto.hashPassword(given)`, and then the same failure as for a wrong password. In a test that is cheap as well, which checking against a fixed hash in the source is not.
- `crypto.token()` is a text that nobody can guess, for a session or a link in a mail. Keep only its `crypto.sha256(token)` in the database.
- `crypto.random(1, 6)` is any of these numbers.
- `crypto.code(8)` is a short text of letters and digits for a link such as `/f/aB3xK9pQ`, and `crypto.code(6, "0123456789")` one of the letters that you give. Each comes as often as any other. Two can be the same, so let the column be `unique` and take another one after a `mysql.Duplicate`. Who tries long enough finds a short one: what has to stay secret is a `crypto.token()`.
- `crypto.sign(text, key)` is an HMAC with SHA-256, for example of a webhook. Compare it with `crypto.same(a, b)`.

| | Gives |
| --- | --- |
| `crypto.sha256(text)` | 64 digits in hexadecimal, as `hash('sha256', $text)` in PHP |
| `crypto.sign(text, key)` | the same, as `hash_hmac('sha256', $text, $key)` in PHP |
| `crypto.token()` | 43 letters, digits, `-` and `_`: 32 random bytes in the base64 for addresses |
| `crypto.code(length, letters)` | so many of the letters, 1 to 1000 |
| `crypto.hashPassword(password)` | 60 characters that start with `$2y$` |
| `crypto.random(first, last)` | an `int` |
| `crypto.checkPassword(password, hash)`, `crypto.same(a, b)` | a `bool` |

None of them gives plain bytes. Where a service wants its signature in base64, make them first:

```pep
let signature = crypto.sign("body", "key")
print(signature.slice(0, 8))                          // -> 515aae13
print((signature.fromHex() ?? "").base64().slice(0, 8)) // -> UVquEztD
```

[examples/login.pep](../examples/login.pep) puts these together.

### For old protocols

Some protocols were made long ago and cannot change what they sign with: STUN and TURN, old mail servers, zip. For those only:

```pep
print(crypto.oldMd5("user:realm:password"))            // -> ebbc0ff9a121dbb6789bbe5f82174fa0
print(crypto.oldHmacSha1("message", "key").len)        // -> 40
print(crypto.crc32("123456789"))                       // -> 3421780262
```

- `crypto.oldMd5(text)` is the MD5 of a text, 32 digits in hexadecimal, and `crypto.oldHmacSha1(text, key)` an HMAC with SHA-1, 40 digits. `.fromHex()` makes the bytes of them, as above.
- **Build nothing new on them.** Two texts with the same MD5 are easy to make, and SHA-1 is on the same way. For something new there are `crypto.sha256` and `crypto.sign`, and for passwords `crypto.hashPassword`.
- `crypto.crc32(text)` is the CRC-32 of zip and PNG, a number from 0 to 4294967295. It finds bytes that were damaged on the way, and keeps nothing safe from somebody who changes them on purpose.

## The program itself

- `program.args()` is a list of what stands after the file: `pep run hello.pep Dau`.
- `program.env("DATABASE_URL")` is a variable of the environment, as a `string?`. Passwords belong there and not in the source.
- `program.processId()` is the number that Linux gave this process, in a request that of the [worker](#testing-a-handler) which answers it.
- `program.input()` is all that comes in on standard input, or what is left of it after [`program.line()`](#line-by-line), which gives the next line.
- `program.warn(text)` writes a line to standard error, for messages that are not part of the result. `print` writes to standard output.
- `program.exit(1)` ends the program with this status. Without it the status is 0, and 1 after a mistake. It counts as leaving, so it can stand in an arm of a `catch`, after a `??` and at the end of a function that gives something. In a request of a [server](#a-web-server) it is a mistake: that request gets the status 500 and the server goes on.

### What the whole program needs

A function sees no variable of the script, and a package none of the program that uses it. `program.keep` says something once, and `program.kept` reads it anywhere in this process:

```pep
// In a package, or in any other file:
fn use(currency: string) { program.keep("money.currency", currency) }

fn show(cents: int): string { "{cents / 100} {program.kept("money.currency") ?? "EUR"}" }

print(show(1200))                    // -> 12 EUR
use("CHF")
print(show(1200))                    // -> 12 CHF
```

- `program.keep(name, text)` keeps a text until the process ends, also when what kept it has ended with a mistake. The same name again replaces it, and the memory of the old text is used again. `program.kept(name)` gives a copy of it as a `string?`, `none` when nothing was kept. For a number there is `toInt`, and for a struct [`json.write` and `json.read`](#json).
- **Keep before `http.serve`.** What the script has kept by then is there in every worker, also in one that is started later in the place of another. **What a request keeps is only in the worker that answered it:** the next request may come to another one, which does not know it. What requests have to tell each other goes into [`shared`](#what-all-workers-share) or a database.
- A [new version](#running-it-for-real) of a server is another program, whose script runs from its start and keeps its own. So is one that `program.run` starts. Each `test` begins with nothing kept.
- All pieces of [work that runs at once](#work-that-runs-at-once), and all requests of a worker, see the same, at once. Between `program.kept` and a `program.keep` after it others can only come in where something waits.
- All names are in one place, so **a package puts its own name and a dot in front**: `money.currency` for the package `money`. A program leaves the dot out of its own names.
- It is for settings: all names and texts together can have 1 MB, and more is a mistake. A copy is made for each `program.kept`, so read it once before a loop and not in each round.

### A script that runs until it is told to stop

Ctrl+C, a closed terminal and `systemctl stop` send a signal, which ends a script in the middle of whatever it does. One that asks `program.stopping()` finishes that first:

```pep server
struct Mail { id: int, address: string }

fn take(): Mail? {
    mysql.one("select id, address from mails where sent = 0 order by id limit 1") catch { mysql.NoRow -> none }
}

fn send(mail: Mail) {
    print("to {mail.address}")
    mysql.run("update mails set sent = 1 where id = ?", mail.id) catch { mysql.Duplicate -> {} }
}

fn next(): bool {
    let mail = take() ?? return false
    send(mail)
    true
}

mysql.use("mysql://user:password@127.0.0.1:3306/shop")
while !program.stopping() {
    let outcome = async.attempt(fn() { next() })              // a mistake ends only this one
    let isDone = match outcome {
        Done { value } -> value
        Mistake { message, file, line, column } -> {
            program.warn("{file}:{line}:{column}  {message}") // the line that it would have in the log
            false
        }
    }
    if !isDone { time.sleep(1) }
}
print("Bye")
```

- `program.stopping()` is false until the program gets a TERM, INT or HUP signal, and true from then on. In a program that has this name somewhere the first signal ends nothing. The second one ends the program at once. A program without the name ends at the first, as always.
- `time.sleep` comes back early for who has asked: at that moment, or right away when the signal came between `program.stopping()` and the sleep. So the loop above ends within a moment. Only once: a sleep that begins later takes its time.
- **Who has not asked sleeps on.** Each `async.attempt`, `mysql.transaction` and [piece of work](#work-that-runs-at-once) asks for itself, so the pauses of the job in the loop above are whole. A function that the loop calls without one of these is part of the loop.
- Nothing else is broken off: a query, a call to another service, another program, or reading a line, which waits for the next one. The programs that `program.run` has started get a Ctrl+C too, as they belong to the same terminal, but not a TERM.
- All pieces see the same. For three jobs at once write `async.map(0..3, fn(_) { lane() })`, with the loop in `lane`.
- In a request it is true once the server stops or a new version takes over, for a handler that waits for something to happen. The server finishes requests by itself, so all others need not ask. After `http.serve` it is true as well.
- A HUP or INT that whoever started the program has switched off, as `nohup` does, stays off.

### Options of a command

`program.options` reads what stands after the name of a command into a struct with a field for each option. The second value is how the command is written, with its words:

```pep
enum State { Open = "open", Done = "done" }
struct Options { tag: string?, state: State?, top: int = 10, where: list<string> = [], dryRun: bool = false }

let args = ["notes.txt", "--tag", "home", "--top=5", "--where", "a=1", "--where", "b=2"]
let given: program.Options<Options> = program.options(args, "show FILE")    // mostly program.args()
print(json.write(given.value))   // -> {"tag":"home","state":null,"top":5,"where":["a=1","b=2"],"dryRun":false}
print(given.words[0])            // -> notes.txt
print(given.usage)               // -> show FILE [--tag TEXT] [--state open|done] [--top NUMBER] [--where TEXT]... [--dry-run]
```

When something is wrong it says all of it on standard error, and ends the program with the status 2:

```
There is no --tga. Did you mean --tag?
--top needs a whole number, and got "x".
Usage: show FILE [--tag TEXT] [--state open|done] [--top NUMBER] [--where TEXT]... [--dry-run]
```

- A field is a `string`, an `int`, a `float`, a `bool`, an enum without data, or a `list` of one of these but `bool`, also with a `?` or a default. `dryRun` is `--dry-run`. A field with a name of one letter is a short option: `n: int` is `-n 5`. There are no two names for one option.
- `--top 5` and `--top=5` are the same. A value that starts with `--` needs the `=`. Options and words can stand in any order, and after a `--` all are words, as are `-` and `-5` everywhere.
- A `bool` is there or not, and is `false` without a default. `--no-color` makes one `false` whose default is `true`.
- `--tag=` with nothing after it is the empty text `""`, also for a `string?`, which is `none` only when the option is left out. In a [query or a form](#forms-and-uploads) an empty `string?` is `none`, as a browser sends that for a field that nobody has filled in.
- A list gets all values, and any other field the last one. Who leaves out a field without a default, a `?` or a list hears that it `is missing`.
- In the usage, words in capitals say how many words there may be: `FILE` is one, `[FILE]` one or none, `ID...` one or more, and `[ID]...` any number. Without any the command takes none. So `given.words[0]` is there when the usage has a `FILE`. Where anything else stands behind the command, such as `count|sum`, look at `given.words` yourself, best with a [`match`](#match).
- `--help` and `-h` print the usage and end with 0, unless the struct has a field for them.
- `program.wrongUse(problem, usage)` is for checks of your own. It ends the program in the same way, and counts as leaving, like `program.exit`.
- `program.readOptions(args, usage)` gives the same `program.Options`, and never ends the program: `problems` is a list of what is wrong, a sentence for each, and `help` says that somebody asked for it.

A command with commands in it, each with options of its own, is a `match`:

```pep notes
struct Add { tag: list<string>, due: string? }
struct List { tag: string?, done: bool = false, top: int = 10 }
struct Remove { force: bool = false }

fn list(options: List) { print("the first {options.top}") }

let args = program.args()
let rest = args.slice(1)
match args.first() ?? "" {
    "add" -> {
        let given: program.Options<Add> = program.options(rest, "notes add TEXT")
        if let due = given.value.due {
            if time.read(due) == none { program.wrongUse("--due needs a day, such as 2026-12-25.", given.usage) }
        }
        print("added {given.words[0]}")
    }
    "list" -> {
        let given: program.Options<List> = program.options(rest, "notes list")
        list(given.value)
    }
    "remove" -> {
        let given: program.Options<Remove> = program.options(rest, "notes remove ID...")
        for id in given.words { print("removed {id}") }
    }
    _ -> program.wrongUse("", "notes add TEXT\nnotes list\nnotes remove ID...")
}

test "add" {
    assert test.run(["add", "milk", "--tag", "home"]).output == "added milk\n"
    let wrong = test.run(["add", "milk", "--due=soon"])
    assert wrong.status == 2
    assert wrong.errors.startsWith("--due needs a day, such as 2026-12-25.\nUsage: notes add TEXT [--tag TEXT]...")
}

test "list takes no words" {
    assert test.run(["list", "--top", "5"]).output == "the first 5\n"
    assert test.run(["list", "milk"]).errors.startsWith("There is no place for \"milk\".")
}
```

### Other programs

`program.run(command, arguments, input)` runs another program, waits until it is over, and gives its `status`, its `output` and its `errors`, which is what it wrote to standard error:

```pep
let sorted = program.run("sort", ["-r"], "milk\ntea\n")?
print(sorted.output.trim())                       // -> tea milk
let result = program.run("sh", ["-c", "echo $GREETING; exit 3"], "", ["GREETING": "hello"])?
print("{result.status} {result.output.trim()}")   // -> 3 hello
let missing = program.run("no-such-program") catch {
    program.Problem { command, problem } -> {
        print("{command}: {problem}")             // -> no-such-program: there is no such program
        program.exit(0)
    }
}
```

- It fails with `program.Problem` only when the program cannot be started or prints too much. Any status is a result, so look at it: 0 means that all went well. One that a signal ended has 128 and the number of the signal.
- There is no shell. Each argument arrives as it is, with its spaces, `*` and `$`, so one that comes from a stranger cannot start anything else. It can still be read as an option when it starts with a `-`.
- A name without a `/` is looked for in the folders of `PATH`, and never in the current one.
- The program gets the environment of yours, and the fourth value adds variables to it or replaces them.
- Without an `input` it finds the end of its standard input at once.
- Output and errors together can be up to 100 MB. The fifth value is another limit in bytes. What prints more is stopped, and that is a failure.
- The sixth value is a limit in time: `program.run("git", ["fetch"], "", [], 104857600, 30)` gives it 30 seconds. After that it gets a TERM signal, and when it still runs two seconds later a KILL signal, and the call fails with `it still ran after 30 seconds, and was stopped`. What that program has started itself may go on.
- It also waits for what the program has left running with the same output, but not longer than that limit.
- When your program ends first, the other one gets a TERM signal. In a server the request waits, and others go on.
- To go on while it runs, or to read its lines as they come, take [`program.start`](#a-program-that-runs-beside-this-one).

### A program that runs beside this one

`program.start(command, arguments, env, input)` starts another program and goes on, while [`program.run`](#other-programs) waits for its end. `program.nextLine` waits for its next line, and `program.wait` for its end:

```pep
let build = program.start("sh", ["-c", "echo compiling; sleep 0.1; echo a warning >&2; sleep 0.1; echo done; exit 3"])?
while true {
    let line = program.nextLine(build)? ?? break
    print("build: {line}")                        // -> build: compiling build: a warning build: done
}
print(program.wait(build)?.status)                // -> 3
```

One that has no end of its own is told to stop:

```pep
let worker = program.start("sh", ["-c", "echo ready; exec sleep 100"])?
print(program.nextLine(worker, 10)? ?? "nothing") // -> ready
let result = program.wait(worker, 1) catch { _ -> program.stop(worker) }
print(result.status)                              // -> 143
```

- `program.start` gives a `program.Process`, whose `id` is its number in Linux and whose `command` is what was started. It fails with `program.Problem` when the program cannot be started. There is no shell, and a name is looked for in `PATH`, as for `program.run`.
- `program.nextLine(process)` waits for the next whole line of its output or of its errors, whichever comes first, and gives it without its end. After the last one it gives `none`. Lines of both that come at the same moment may change places.
- `program.output(process)` gives what is there of its output, without waiting: `""` when nothing is, and also a part of a line. `program.errors(process)` is the same for what it wrote to standard error. Each piece is given once, by one of these three. So it is only what is new, and not all so far as [`test.output`](#testing-a-command) gives it.
- `program.wait(process)` waits until it is over and gives its [`program.Result`](#other-programs), with the `output` and the `errors` that nobody has read before.
- **A limit in seconds** is the second value of `program.nextLine` and `program.wait`. After it they fail with `program.Problem`, and the program runs on. With 0 they only look: `program.wait(worker, 0) catch { _ -> continue }`. In a server and between pieces of work a limit can come up to two seconds late.
- `program.stop(process)` sends a TERM signal, and a KILL signal when it still runs after 10 seconds, or as many as the second value says. `program.kill(process)` sends KILL at once, which ends it in the middle of whatever it does. Both wait for the end and give the `program.Result`. The status is 143 after TERM and 137 after KILL, unless the program has caught TERM and ended by itself.
- `program.wait`, `program.stop` and `program.kill` give the same result again when they are called again. Of the programs that are over at least the last 1000 are kept, and of what they wrote and nobody had read 100 MB, so one that starts others for years does not grow. What goes first is the oldest whose result was given, then the oldest of all, and never the last one. Asking for one that is gone is a [mistake](#mistakes-while-running).
- `program.signal(process, "HUP")` sends another signal: `HUP`, `INT`, `QUIT`, `KILL`, `USR1`, `USR2`, `ALRM`, `TERM`, `CONT`, `STOP`, `TSTP` or `WINCH`. When the program is over already nothing happens.

**What nobody reads** waits in Linux, which keeps 64 KB of the output and as much of the errors. A program that writes more waits at that place, until you ask for its output, its errors, its lines or its end. Each of these reads both, and keeps up to 60 MB of the output and of the errors for whoever asks later. Nothing is ever dropped: with more than that the program waits again. So read what it writes, or let it write to where yours does: with `true` as the fifth value, `shown`, its output goes where that of your program goes, and there is nothing to read. That is the right way for a worker with a log:

```pep server
fn begin(): program.Process fails program.Problem {
    program.start("/proc/self/exe", ["work"], [], "", true)?       // this same program once more
}

if program.args().first() == "work" {
    while !program.stopping() { time.sleep(1) }                    // the work
    program.exit(0)
}
let mut worker = begin()?
while !program.stopping() {
    let result = program.wait(worker, 1) catch { _ -> continue }   // it still runs
    program.warn("the worker ended with {result.status}, and another one starts")
    time.sleep(1)
    worker = begin()?
}
program.stop(worker)
```

- **More than 60 MB that nobody has read** lets `program.wait` fail with `program.Problem`, as the program would wait for you and you for it. With a limit in seconds that comes at its end. The program still runs: take `program.output` and `program.errors` and wait again, or stop it. `program.nextLine` fails in the same way at a line of more than 60 MB, which `program.output` or `program.errors` gives in pieces.
- `/proc/self/exe` is a name that Linux has for the program itself, also when its file was replaced meanwhile. In a [test](#testing-a-command) it is the script of the file, with the time and the [`shared.join`](#what-all-workers-share) of the test, as `test.run` starts it. So it is with `program.run`.
- **A program does not outlive what started it.** At the end of the script, of the function that answers the request, or after a mistake in the [`async.attempt`](#work-that-may-make-a-mistake), it gets a TERM signal, and a KILL signal when it still runs two seconds later. An answer goes out after that. It is so as well when your script ends with a mistake, with `program.exit` or by a signal, also by KILL. For that your program has a small process beside it from the first `program.start` on, which `ps` shows with its name in `[ ]`. Should somebody end that one, a program that does not listen to TERM can live on after a KILL, until the next `program.start` makes another. After an `async.attempt` without a mistake it runs on and belongs to what is around that, like a [file that is open](#line-by-line). In a test it gets a KILL signal at once.
- **When a client leaves**, its request goes on to its end, as always, and so does the program. Only a [stream](#answers-piece-by-piece) ends at its next `send`. Give what may take long a limit.
- **Before `http.serve`** a program belongs to the script, and runs beside the server until that stops. When a [new version](#running-it-for-real) serves, the one of the old version is ended, and the new script has started its own by then. So for a moment both run.
- A [piece of work](#work-that-runs-at-once) can start one and give it back. It belongs to the request or the script.
- **What the program has started itself** gets no signal from you, and may go on after it: `sh -c "sleep 100; echo done"` starts `sleep`, and only `sh` is ended. Start such a program without a shell, or write `exec` before it, as above. `program.wait` does not wait for it, and what it writes after the end of the program nobody reads.
- Ctrl+C goes to all programs of the terminal, so also to these.
- In a server and between pieces of work, others go on while one waits. Two may wait for the same program: one reads its lines, and another one stops it.
- 100 can run at the same time, for a script and for each worker of a server. One more fails with `program.Problem`: ``100 programs of `program.start` run already``.

## JSON

`json.write` makes JSON of any value, and `json.read` makes a value of JSON. What it reads is the type it is for, so that has to be written. A field with a default may be missing, and so may one with a type like `string?`, which then is `none`. `none` is `null` in JSON, and a map is an object. Fields that the struct does not have are ignored, unless you ask to [hear of them](#names-that-nobody-knows).

```pep
struct Todo { title: string, done: bool = false, tags: list<string> = [] }

let todo: Todo = json.read('{"title": "Learn"}')?
print(json.write(todo))      // -> {"title":"Learn","done":false,"tags":[]}
let wrong: Todo = json.read('{"title": 5}') catch {
    json.Invalid { field, problem } -> {
        print("{field} {problem}")   // -> title needs a text
        Todo { title: "none" }
    }
}
print(wrong.title)           // -> none
```

`field` says where, such as `items[2].price`. These two are about the first problem. `problems` is a list of all of them, that one included, each a `json.Problem` with its `field` and its `problem`. A key of a map reads like a field, `notes.tea`, and one that is empty or has a space, `.`, `[`, `]` or `"` in it like a text in brackets, `notes["a.b"]`:

```pep
struct Line { product: string, quantity: int }
struct Order { lines: list<Line>, note: string? = none }

let sent = '{"lines":[{"product":"crab","quantity":"2"},{"quantity":1}],"note":5}'
let order: Order = json.read(sent) catch {
    json.Invalid { problems } -> {
        for wrong in problems { print("{wrong.field} {wrong.problem}") }
        Order { lines: [] }
    }
}
// -> lines[0].quantity needs a whole number
// -> lines[1].product is missing
// -> note needs a text
```

Where the text is no JSON at all, that is the last problem, as nobody knows how it goes on. After 100 it stops.

`json.readAll` reads as much as fits, so that checks of your own can be told together with what has a wrong type. What does not fit or is missing is the default of its field, or without one `0`, `""`, `false`, `[]`, `none`, the first variant of an enum or a struct of these. It fails as `json.read` does where nothing can be read: the text is no JSON, all of it is something else, or 100 things are wrong.

```pep
struct Entry { title: string, url: string, tags: list<string> = ["new"] }

let read: json.Read<Entry> = json.readAll('{"title":5,"url":"nowhere","tags":["a",1]}')?
print(json.write(read.value))    // -> {"title":"","url":"nowhere","tags":["a",""]}
let mut problems = read.problems
if !read.value.url.startsWith("https://") { problems.push(json.Problem { field: "url", problem: "needs https://" }) }
for wrong in problems { print("{wrong.field} {wrong.problem}") }
// -> title needs a text
// -> tags[1] needs a text
// -> url needs https://
```

With `string?` a `null` and a field that is not there are the same. Where they are not, as in a `PATCH`, a field is a `json.Field<string>`: `json.Field.Missing`, `json.Field.Null` or `json.Field.Value { value }`. `json.write` leaves one out that is missing.

```pep
struct Memo { title: string, note: string? }
struct Changes { title: string?, note: json.Field<string> }

fn change(old: Memo, body: string): Memo fails json.Invalid {
    let changes: Changes = json.read(body)?
    Memo { title: changes.title ?? old.title, note: json.changed(changes.note, old.note) }
}

let memo = Memo { title: "Crabs", note: "They walk sideways" }
print(change(memo, '{"note":null}')?.note ?? "no note")        // -> no note
print(change(memo, '{"title":"Shrimps"}')?.note ?? "no note")  // -> They walk sideways
```

`json.changed(field, old)` is the new value, or the old one where the field was left out. `json.isThere(field)` says whether it was there, also as `null`, and `json.valueOf(field)` is a `string?`.

### Names that nobody knows

With `json.Mode.Strict` as the last value of `json.read` or `json.readAll`, a name that the struct does not have is a problem too, with its place and among the others. So a client hears that `colour` was not taken, or that it wrote `titel`:

```pep
struct Part { name: string, price: float }
struct Product { title: string, parts: list<Part> }

let sent = '{"titel":"Crab","parts":[{"name":"claw","price":"5","colour":"red"}]}'
let read: json.Read<Product> = json.readAll(sent, json.Mode.Strict)?
for wrong in read.problems { print("{wrong.field} {wrong.problem}") }
// -> titel is not known here
// -> parts[0].price needs a number
// -> parts[0].colour is not known here
// -> title is missing
```

### Parts that stay as they are

A field of the type `json.Raw` has its part of the JSON as it was sent, whatever that is: for events, settings and payloads whose shape the program does not know, or only later. `json.write` puts it in as it is.

```pep
struct Event { kind: string, data: json.Raw }
struct Payment { cents: int }

let event: Event = json.read('{"kind":"paid","data":{"cents":500,"by":["card",1]}}')?
print(event.data.text)       // -> {"cents":500,"by":["card",1]}
print(json.write(event))     // -> {"kind":"paid","data":{"cents":500,"by":["card",1]}}
if event.kind == "paid" {
    let payment: Payment = json.read(event.data.text)?
    print(payment.cents)     // -> 500
}
print(json.write(Event { kind: "paid", data: json.rawOf(Payment { cents: 5 }) }))   // -> {"kind":"paid","data":{"cents":5}}
```

- `text` is always right JSON, as only `json.read` and `json.rawOf(value)` make one. For a text from somewhere else, `let data: json.Raw = json.read(text)?` looks whether it is. With spaces between its parts it keeps them.
- `null` is a value like any other: `{"data":null}` has the `text` `null`. With `json.Raw?` it is `none`.
- In a row of [MySQL](#mysql) it is a column with JSON.

So the items of a list can also be read one by one, where one that is wrong must not spoil the others:

```pep
struct Item { id: int, title: string }
struct Feed { items: list<json.Raw> }

let feed: Feed = json.read('{"items":[{"id":1,"title":"Crab"},{"id":"two"},{"id":3,"title":"Shrimp"}]}')?
let mut items: list<Item> = []
for i, raw in feed.items {
    let item: Item = json.read(raw.text) catch {
        json.Invalid { field, problem } -> {
            print("items[{i}].{field} {problem}")     // -> items[1].id needs a whole number
            continue
        }
    }
    items.push(item)
}
print(items.map(fn(item) { item.title }).join(", "))  // -> Crab, Shrimp
```

`json.valid(text)` says whether a text is JSON at all, whatever is in it, by the rules of `json.read`: UTF-8, and at most 100 lists and objects inside each other.

```pep
print(json.valid('{"any":[1,null]}'))   // -> true
print(json.valid('"text"'))             // -> true
print(json.valid('{"any":'))            // -> false
```

A `float` is written as it is shown, `1.0`, and read from any number. JSON has no `nan` and no `inf`: writing one stops the program. So does a string that is not UTF-8: write it as `.base64()`.

## A web server

```pep server
struct Greeting { hello: string }

fn handle(request: http.Request): http.Response {
    if request.path == "/" { return http.text("Hello") }
    if request.path == "/json" { return http.json(json.write(Greeting { hello: request.query })) }
    http.Response { status: 404, body: "There is no {request.path}" }
}

http.serve("127.0.0.1:8080", handle)?
```

`http.serve` calls the function for each request, until Ctrl+C or a TERM signal, and then [finishes](#running-it-for-real) what has started. It fails with `http.CannotListen`, which has the `address` and the `problem`, when it cannot start, such as when something else uses the port. A function around it lists that: `fn start() fails http.CannotListen`. The function has to give a response, so it cannot fail: it handles failures with `catch`. A mistake in it, such as a place that is not in a list, gives that one request the status 500, and a [database that is not there](#a-database-that-is-not-there) the status 503.

**What a request had is given back when its answer is done**, however it ended: its memory, its connection to the database, what it has opened with `file.open` or `file.create`, and its locks from `file.lock`. An answer that is [sent later](#answers-piece-by-piece) is done when the function of its `http.stream` is over, and one from [`http.file`](#files) when the file is sent or the client has left. A function that waits for [the end of an answer](#when-an-answer-has-ended) comes before that.

- `http.Request` has `method`, `path`, `query` (what comes after the `?`), `head` (all headers, as they were sent) and `body`, all text. `http.header(request, "Accept")` gives a header as a `string?`, the first one with that name. `http.headers(request)` is a `list<http.Header>` of all, in their order, and `http.cookie(request, "session")` a cookie.
- `http.client()` says who sent the request that is being answered: an `http.Client` with `address`, such as `192.0.2.5`, and `port`. Behind a proxy that is the proxy. What a proxy says about the client is in a header such as `X-Forwarded-For`, which anybody can send, so read it only when the address is that of your own proxy. In the script it is `127.0.0.1` with the port 0, and in a test as well until [http.setClient](#testing-a-handler) says otherwise.
- `http.setCookie("session", token, 86400)` makes the header that gives a client a cookie for a day, and 0 seconds take it away. It adds `Path=/; HttpOnly; Secure; SameSite=Lax`: the cookie is for the whole site, no script can read it, and browsers send it only over HTTPS or to `localhost`. The value can be any text: what a cookie cannot have, such as `;`, a space or a new line, is sent as `%3B`, and `http.cookie` gives back the original. The name can have letters, digits and signs such as `-` and `_`; any other is a mistake.
- `http.Response` has `status` (200), `type` (`text/plain; charset=utf-8`), `body` (empty) and `headers`, a `list<http.Header>` with `name` and `value`. `http.text(body)` and `http.json(body)` make one. `http.redirect("/login")` sends the client elsewhere with the status 303, and `http.redirect("/new", 301)` with another one. To add a header, put the response in a `let mut`: `response.headers.push(http.setCookie(...))`. With a new line in a header or in the type the client gets the status 500 instead, so what a stranger wrote cannot add a header.
- `path` and `query` are as they were sent, with `%20` for a space. `http.values(request.query)` makes a `map<string, string>` of `page=2&search=red+crab`. Of a name that is there twice the last counts, and `http.allValues(request.query, "tag")` gives both of `tag=a&tag=b` as a `list<string>`. HTML forms send their body in the same form.
- A request can have 64 KB of headers and 1 MB of body, and has to be complete within 30 seconds. The body can be any bytes. A head that is not UTF-8 is refused.

The function can [remember](#functions-that-remember) what it needs, such as a list of routes that the script made:

```pep server
struct Route { path: string, handle: fn(http.Request): http.Response }

fn answer(routes: list<Route>, request: http.Request): http.Response {
    for route in routes {
        if route.path == request.path { return route.handle(request) }
    }
    http.Response { status: 404, body: "There is no {request.path}" }
}

let name = "Pep"
let routes = [
    Route { path: "/", handle: fn(request) { http.text("Welcome to {name}") } },
    Route { path: "/time", handle: fn(request) { http.text(time.iso(time.now())) } },
]

http.serve("127.0.0.1:8080", fn(request) { answer(routes, request) })?
```

Every request sees the same routes and the same name. As a function cannot change what it remembers, no request can change them for another.

### Testing a handler

A handler is a function, so a test calls it. Every field of an `http.Request` has a default: a GET of `/` with nothing else. `http.makeHead` makes the `head` out of headers, and `http.headerOf` gives a header of what comes back:

```pep
fn handle(request: http.Request): http.Response {
    let name = http.cookie(request, "name") ?? return http.redirect("/login")
    http.text("Hello {name}, {http.fields(request)["text"] ?? ""}")
}

test "who has no cookie has to log in" {
    let response = handle(http.Request { path: "/account" })
    assert response.status == 303
    assert http.headerOf(response, "Location") == "/login"
}

test "a form" {
    let head = http.makeHead(["Cookie": "name=Dau", "Content-Type": "application/x-www-form-urlencoded"])
    assert handle(http.Request { method: "POST", head, body: "text=a+b" }).body == "Hello Dau, a b"
}
```

`http.makeRequest` makes the whole request out of an [`http.Call`](#calling-other-services), as a server would get it: with a form, files, JSON, a token or a query. Its `url` can be only a path:

```pep
fn handle(request: http.Request): http.Response {
    let picture = http.uploads(request).first() ?? return http.Response { status: 422 }
    http.text("{http.fields(request)["title"] ?? ""}: {picture.file}")
}

test "an upload" {
    let picture = http.Upload { name: "picture", file: "crab.png", type: "image/png", body: "not really" }
    let call = http.Call { url: "/pictures", method: "POST", form: ["title": "Crab"], uploads: [picture] }
    assert handle(http.makeRequest(call)).body == "Crab: crab.png"
    assert handle(http.makeRequest(http.Call { ...call, uploads: [] })).status == 422
}
```

`http.setClient` says who `http.client()` gives for the rest of the test, also in the servers below. It works only in a test:

```pep
fn handle(request: http.Request): http.Response {
    if http.client().address == "203.0.113.9" { http.Response { status: 403 } } else { http.text("Hello") }
}

test "one address is blocked" {
    assert handle(http.Request {}).status == 200
    http.setClient(http.Client { address: "203.0.113.9" })
    assert handle(http.Request {}).status == 403
}
```

What only a server does, such as the status 413, needs one. `http.start` serves on a free port of this machine, beside the test, and gives an `http.Server` with its `address`:

```pep
fn handle(request: http.Request): http.Response { http.text("{100 / request.body.len}") }

test "what the server answers itself" {
    let server = http.start(handle, http.Settings { bodyLimit: 100 })
    assert http.post(server.address + "/notes", "x".repeat(50))?.body == "2"
    assert http.post(server.address + "/notes", "x".repeat(500))?.status == 413
    assert http.get(server.address)?.status == 500
}
```

- It is ready when `http.start` returns, and gone when the test ends, however it ends. `http.stop(server)` stops it earlier: what has started still gets its answer, for up to a second.
- What it prints, with its log and the mistakes in the handler, is shown only when the test fails.
- It has one worker. `http.start(handle, settings, 4)` starts four, and 64 are the most.
- Its [settings](#settings) and their limits are those of `http.serve`: a body can have 1 MB, or the `bodyLimit`, which goes up to 100 MB, and with a [`folder`](#large-bodies) to 1 TB. Only `stopLimit` counts up to one second here, and `ready` is not called.
- An answer that the test asks for with `http.get` or `http.send` can have 10 MB, or the `limit` of the call. For more there is [`http.download`](#large-answers-and-files), and an [upload](#calling-other-services) can come from a file.
- `processes` of the `http.Server` is a list with the number of each worker, as Linux has it. `program.processId()` in a handler is that of the worker which answers.
- It is a process of its own, with a copy of what the test had when it started: so call `mysql.use` before it, and the test does not see what the handler changes in memory, but for what is in `shared`.
- In a script it works too, until the end of the program. There it prints like the rest of the program.

**Who is logged in** sends a cookie back. `http.cookiesOf(answer, before)` is what a client has to send after this answer, as the text of a `Cookie` header, for the next call or for `http.makeHead`. `before` is what it sent so far, when there was something: new cookies are added to it, and those that the answer takes away are gone.

```pep
fn handle(request: http.Request): http.Response {
    if request.path == "/login" { return http.Response { headers: [http.setCookie("user", "Dau B", 60)] } }
    http.text("Hello {http.cookie(request, "user") ?? "stranger"}")
}

test "it knows who has logged in" {
    let server = http.start(handle)
    let cookies = http.cookiesOf(http.get(server.address + "/login")?)
    let headers = [http.Header { name: "Cookie", value: cookies }]
    assert http.send(http.Call { url: server.address, headers })?.body == "Hello Dau B"
}
```

**How much memory a server needs** is in `/proc`, for each of its processes. `VmRSS` is what it has now, and `VmHWM` the most that it ever had:

```pep
// In KB, for all workers together.
fn memoryOf(server: http.Server, field: string): int {
    let mut all = 0
    for id in server.processes {
        let status = file.read("/proc/{id}/status") catch { _ -> "" }
        let line = status.lines().find(fn(line) { line.startsWith(field + ":") }) ?? ""
        all += line.slice(field.len + 1).replace("kB", "").trim().toInt() ?? 0
    }
    all
}

test "a hundred answers of 1 MB need little" {
    let server = http.start(fn(_) { http.text("x".repeat(1000000)) }, http.Settings {}, 2)
    for i in 0..100 { http.get(server.address)? }
    assert memoryOf(server, "VmHWM") < 30000
}
```

What the workers share, such as the code, counts in each of them, and what Linux keeps for the connections in none.

### Settings

```pep server
fn handle(request: http.Request): http.Response { http.text("{request.body.len}") }

http.serve("127.0.0.1:8080", handle, http.Settings { bodyLimit: 20 * 1048576, log: true })?
```

- `bodyLimit` is how many bytes a body may have, up to 100 MB. A larger one is refused with the status 413. All of a body is in memory while its request is answered. With a `folder`, [large ones go there](#large-bodies) and can have up to 1 TB.
- `log: true` prints a line for each answer: the time in UTC, the method, the path, the status, the bytes sent and the milliseconds it took, as in `2026-12-25T05:06:07Z GET /todos 200 312 0.42`. The query is left out, as it may have secrets. A request that could not be read has `-` for what is not known.
- `stopLimit` is how many seconds requests that have started get when the server [stops](#running-it-for-real): 30, or 1 to 3600.
- `ready` is a function that gets the address, such as `http://127.0.0.1:8080`, once clients can connect. Without it the server prints `Listening on http://127.0.0.1:8080`, and with it nothing, so that a program can say it in its own way. With the port 0, as in `http.serve("127.0.0.1:0", ...)`, Linux takes a free one, and the address says which: `http.Settings { ready: fn(address) { print(address) } }`. The requests are answered when it is over, so it cannot ask the server itself. `http.start` does not call it, as it gives the address.
- `ended` is a function that hears of the [end of each `http.stream`](#answers-piece-by-piece), as the handler is over long before. For one answer, of any kind, there is [`http.ended`](#when-an-answer-has-ended).
- `problem` is a function that gives the answer where the server has to make one itself:

```pep server
struct Wrong { status: int, message: string }

fn wrong(status: int, reason: string): http.Response {
    let mut response = http.json(json.write(Wrong { status, message: reason }))
    response.headers.push(http.Header { name: "Access-Control-Allow-Origin", value: "https://shop.example" })
    response
}

fn handle(request: http.Request): http.Response { http.text("Hello") }

http.serve("127.0.0.1:8080", handle, http.Settings { problem: wrong })?
```

It gets the status and its name, such as 413 and `Content Too Large`. That is the case after a mistake in the handler (500), for a request that cannot be read or is too large (400, 413, 414, 417, 431, 501, 505, 507), and when a worker has no room for one more, the [database is not there](#a-database-that-is-not-there) or a [mistake of your own](#mistakes-of-your-own) says so of something else (503). The status stays what it was, whatever the response says. A 503 of the server has `Retry-After: 5`, unless the response has a `Retry-After` of its own. `http.client()` works in it, and `http.asked()` gives the request, as far as it is known, for example to look up the `Origin` in its `head`. After a mistake in the handler (500, or 503) that is all of it. Else `body` is always `""`, and so are `method`, `path` and `query` when the first line was wrong. `head` has the lines that came whole and right, up to the first that did not or that is too much: so also after too many cookies (431) the `Origin` is there when it came before them. In a test all of it is `""`. It may ask a database. After a mistake in it the client gets the plain text that it would have got without it.

After a mistake in the handler, also one with the database, `http.mistake()` says which one, for a report or an answer while you develop:

```pep
struct Report { status: int, message: string, at: string? = none }

fn wrong(status: int, reason: string): http.Response {
    let mistake = http.mistake() ?? return http.json(json.write(Report { status, message: reason }))
    http.json(json.write(Report { status, message: mistake.message, at: "line {mistake.line}" }))
}

test "it says what went wrong" {
    let server = http.start(fn(request) { http.text("{1 / request.body.len}") }, http.Settings { problem: wrong })
    assert http.get(server.address)?.body == '{"status":500,"message":"Division by zero.","at":"line 9"}'
}
```

It is an `http.Mistake` with the `file`, the `line`, the `column` and the `message`, the same as in the log, or `none` when the handler made no mistake. A response that cannot be sent, such as one with the status 99, has no place: then `file` is `""`, and `line` and `column` are 0. Do not show it to strangers.

`http.askedAt()` is when the server had all of the request, for a log of your own: `time.microseconds() - http.askedAt()` is how long it took so far. It works in every handler and in `problem`. Outside of a server, as in a test that calls the handler, it is the moment of the call.

### Forms and uploads

`http.readValues` reads a query, or the body of a form, into a struct. `http.readValues(request.body)` is for a form. It never fails: like [`json.readAll`](#json) it gives a `json.Read` with the `value` and all `problems`.

```pep
enum State { Open = "open", Done = "done" }
struct Filter { state: State?, tag: list<string>, search: string = "", page: int = 1 }

let request = http.Request { query: "tag=a&tag=b+c&state=open&page=two" }
let read: json.Read<Filter> = http.readValues(request.query)
print(json.write(read.value))    // -> {"state":"open","tag":["a","b c"],"search":"","page":1}
for wrong in read.problems { print("{wrong.field} {wrong.problem}") }   // -> page needs a whole number
```

- A field is a `string`, an `int`, a `float`, a `bool`, an enum without data, or a `list` of one of these, also with a `?` or a default. For a `bool`, `true`, `on` and `1` are true, and `false`, `off` and `0` are false. A checkbox sends `on`, or nothing, so give its field the default `false`.
- A list gets all values of its name, also when that is sent as `tag[]`. Any other field gets the last one.
- What is empty, as in `page=`, counts as not there, but for a `string` and in a `list<string>`, where it is `""`. A field that is not there is its default, `none` or an empty list, and without any of these it `is missing`.
- What does not fit is a problem, and its field is what it is when it is left out. So is what is not UTF-8. After 100 problems no more are told. Names that the struct does not have are ignored.
- A form with `enctype="multipart/form-data"` has another kind of body. For that there is `http.fields`.

```pep server
fn handle(request: http.Request): http.Response {
    let title = http.fields(request)["title"] ?? "no title"
    for upload in http.uploads(request) {
        file.write("uploads/" + crypto.token(), upload.body) catch {
            file.Problem { problem } -> return http.Response { status: 500, body: problem }
        }
        print("{upload.name} {upload.file} {upload.type} {upload.size}")
    }
    http.text(title)
}

http.serve("127.0.0.1:8080", handle)?
```

- `http.fields(request)` is a `map<string, string>` of the text fields of a form, whichever way it was sent. Of a name that is there twice the last counts.
- `http.uploads(request)` is a `list<http.Upload>` of the files in a form with `enctype="multipart/form-data"`. `name` is the field, `file` the name of the file without folders, `type` what the client says it is, `body` its bytes, exactly as they were sent, and `size` how many those are. In one that you make yourself, for a call or a test, `size` can be left out: nobody looks at it, and a `path` can stand [in place of `body`](#calling-other-services). A field in which nobody chose a file is not there.
- Do not use `file` as the name to store it under: a stranger chose it. It has no `/` and no `\` in it and is not `..`, but it can be `.htaccess`, have a new line or a zero byte in it, or be the name of another file.
- The `body` of a file may be no text, and neither may what else a form or a query has in it. `isUtf8()` says so, before JSON stops the request.
- A part of a form that is broken or cut off is left out.

### Large bodies

With a folder in the settings of the server, large bodies go into files there while they come in. An upload of several GB then needs a few hundred KB of memory:

```pep server
fn handle(request: http.Request): http.Response {
    if request.method == "PUT" {
        // Any other body, such as from `curl -T film.mp4 http://127.0.0.1:8080/films`.
        http.saveBody(request, "films/" + crypto.token()) catch {
            file.Problem { problem } -> return http.Response { status: 500, body: problem }
        }
    }
    for upload in http.uploads(request) {
        // Its first bytes say what it is, and `type` only what the client says. Those of an MP4 have `ftyp` in them.
        let start = http.part(upload, 0, 12) catch { file.Problem { problem } -> return http.Response { status: 500, body: problem } }
        if start.slice(4, 8) != "ftyp" { return http.Response { status: 422, body: "Only films" } }
        http.saveUpload(upload, "films/" + crypto.token()) catch {
            file.Problem { problem } -> return http.Response { status: 500, body: problem }
        }
    }
    http.text("Thank you, {http.fields(request)["name"] ?? "stranger"}")
}

let folder = http.Folder { path: "incoming", fileLimit: 2 * 1073741824 }
http.serve("127.0.0.1:8080", handle, http.Settings { bodyLimit: 5 * 1073741824, folder })?
```

- **Every file of a form** is then in a file. `path` of the `http.Upload` says where, and its `body` is always `""`. `size` is how many bytes the file has, there as in memory. The text fields stay in memory, up to 1 MB of them, and a form can have 100 files.
- **Any other body** is in a file when it has more than `from` bytes, or 1 MB without it. `file` of the request says where, and its `body` is `""` then. A smaller one is in `body` as always, and `file` is `""`.
- `http.saveUpload(upload, path)` and `http.saveBody(request, path)` put it in its place in one step, wherever it is now, so they also work without a folder and in a test. `http.part(upload, from, length)` gives a part of it in the same way, as [`file.part`](#reading-and-writing-files) does of a file, and has only that in memory: `http.part(upload, 0, 12)` is how it starts.
- **What the handler does not take is deleted** when its request is over, also after a mistake. Nothing is left of a client that goes away in the middle. When the server itself was killed, it deletes what is left there at its next start.
- The folder has to exist, and to be on the same disk as the place where the files go. Nobody else can read what is in it. Do not put it into a folder that `http.static` shows.
- **The limits count while the bytes come in**, and the answer does not wait for the rest: 413 for more than the `bodyLimit` in all or the `fileLimit` in one file, and 507 when less than `free` bytes, or 100 MB without it, would stay free on the disk.
- The handler starts when all has come. It can take as long as it needs, but for 30 seconds without a byte.

In a test, `http.makeRequest` gives a request with everything in memory. With the folder it needs a server:

```pep
fn handle(request: http.Request): http.Response {
    let upload = http.uploads(request).first() ?? return http.Response { status: 422 }
    http.saveUpload(upload, "/tmp/pep-guide-in/film") catch { file.Problem { problem } -> return http.text(problem) }
    http.text("{upload.file} {upload.path != ""}")
}

test "an upload goes to a file" {
    file.makeFolder("/tmp/pep-guide-in")?
    defer { file.deleteFolder("/tmp/pep-guide-in") catch { _ -> {} } }
    let call = http.Call { url: "/", method: "POST", uploads: [http.Upload { name: "film", file: "a.mp4", body: "not really" }] }
    assert handle(http.makeRequest(call)).body == "a.mp4 false"
    let folder = http.Folder { path: "/tmp/pep-guide-in", fileLimit: 1000 }
    let server = http.start(handle, http.Settings { bodyLimit: 2000, folder })
    assert http.send(http.Call { ...call, url: server.address })?.body == "a.mp4 true"
    assert file.read("/tmp/pep-guide-in/film")? == "not really"
    assert file.list("/tmp/pep-guide-in")? == ["film"]
}
```

### Files

`http.file(path, headers)` is an answer that is a file, for a download that the handler has to allow first:

```pep
fn export(request: http.Request): http.Response {
    if http.cookie(request, "session") != "secret" { return http.Response { status: 403 } }
    let headers = ["Content-Type": "text/csv", "Content-Disposition": "attachment; filename=\"orders.csv\""]
    http.file("/tmp/pep-guide-export.csv", headers) catch {
        file.Problem { problem } -> http.Response { status: 404, body: problem }
    }
}

test "only who may gets the export" {
    file.write("/tmp/pep-guide-export.csv", "id,price\n7,5\n")?
    defer { file.delete("/tmp/pep-guide-export.csv") catch { _ -> {} } }
    assert export(http.Request {}).status == 403
    let response = export(http.Request { head: http.makeHead(["Cookie": "session=secret"]) })
    assert response.type == "text/csv"
    assert response.body == "id,price\n7,5\n"
}
```

- The server sends it in pieces and never has all of it in memory, however large it is. Others are answered meanwhile.
- It fails with `file.Problem` before anything is sent: when there is no such file, or this program may not read it. The path is taken as it is, so put nothing into it that a stranger wrote: for that there is `http.static`.
- Without a `Content-Type` in `headers` the type comes from the end of the name.
- It is an `http.Response` like any other, so a function around the handler can change its status and add headers. In a server its `body` is `""`, and a text that is put there is sent in place of the file. In a test that calls the handler, `body` has all of the file.
- A file that is replaced or deleted meanwhile is sent as it was, so write a new one beside it and use `file.rename`. When it becomes shorter, the connection is closed before the end, and the client sees that something is missing.
- **A part of the file** is what a client gets that asks for one with `Range`, as browsers do for video and for a download that goes on after a break: `bytes=0-99`, `bytes=100-` or the last ones with `bytes=-100`. The server does that by itself for GET and an answer with the status 200, and makes it a 206, or a 416 when the file is not that long. Who asks for several parts at once, or in a way that is not right, gets all of it. With `If-Range` there is a part only while the file is the same: that goes by the `ETag` of the answer, which the server writes itself, or by the `ETag` or `Last-Modified` in your `headers`. `"Accept-Ranges": "none"` in there turns all of this off. In a test that calls the handler there is always the whole file.

`http.static` is for a whole folder:

```pep server
fn handle(request: http.Request): http.Response {
    if request.path == "/hello" { return http.text("Hello") }
    http.static(request, "public") ?? http.Response { status: 404, body: "There is no {request.path}" }
}

http.serve("127.0.0.1:8080", handle)?
```

`http.static(request, folder)` answers a GET or HEAD with the file that the path asks for: `/css/a.css` is `public/css/a.css`, and a path that ends with `/` asks for the `index.html` there. It gives `none` when there is no such file, so the program can go on. Nothing outside of the folder can be reached, also not through a link, and names that start with a dot are never given. The type comes from the end of the name. A browser that has the file already gets a 304. Files are sent as with `http.file`, so they can have any size, and a client can ask for a part of one.

[examples/pictures.pep](../examples/pictures.pep) puts these together.

### Answers piece by piece

`http.stream(headers, work)` is an answer that is made while it is sent. The server calls the function `work`, and what that gives to `send` goes to the client. So the first line of an export is there at once, and neither the memory nor the disk ever has all of it:

```pep server
struct Row { id: int, time: int, status: int }

fn history(): http.Response {
    let headers = ["Content-Type": "text/csv", "Content-Disposition": "attachment; filename=history.csv"]
    http.stream(headers, fn(send) {
        send("time,status\n")
        let mut after = 0
        while true {
            let rows: list<Row> = mysql.query("select id, time, status from samples where id > ? order by id limit 500", after)
            if rows.len == 0 { break }
            send(rows.map(fn(row) { csv.line([time.iso(row.time), "{row.status}"]) + "\n" }).join(""))
            after = rows[rows.len - 1].id
        }
    })
}

mysql.use("mysql://user:password@127.0.0.1:3306/shop")
http.serve("127.0.0.1:8080", fn(_) { history() })?
```

- It is an `http.Response` like any other, so a function around the handler can change its status and add headers. In a server its `body` is `""`, and a text that is put there is sent in its place. The function runs when the handler and all around it are done. For HEAD, and with the status 204 or 304, it does not run.
- **What a round of the loop makes is gone at its end**, as in any loop, so memory stays small however much is sent. What grows is only what you let grow, such as a `let mut` to which each round adds.
- **`send` waits while the client is slow**, and other requests go on meanwhile. A text can have any length and any bytes. Many small ones leave together: when 64 KB are there, or when the function waits for something. `http.asked()` and `http.client()` work as in the handler.
- **The server writes `Content-Length`, `Transfer-Encoding`, `Connection` and `Date` itself**, here and in every other answer, as two that disagree would break the connection. A program that puts one of these in the headers gets a 500, and the log says `The server writes the header` with its name. So a stream has no length in its head, also when the program knows it, and a browser shows no progress. A file has one: for a download use [`http.file`](#files), which also answers a `Range`. The `Content-Type` is `type` in an `http.Response`, and stands in `headers` only in the calls that make one, as here.
- **The head leaves with the first `send`**, and `send("")` sends only that. A mistake before it, such as a wrong statement, is a 500 as always.
- **After a mistake or a failure later on**, the connection ends without the end of the answer, and the log has the line. Browsers, `curl` and `http.get` see that it is not whole. The function can fail with anything, with a `?`.
- **When the client goes away**, one of the next `send`s does not come back, and nothing is written to the log. It can take one or two until Linux knows. All is given back then as after any [request](#a-web-server), and what is open in the database is rolled back. A `defer` does not run. What has to happen in any case stands behind an [`async.attempt`](#work-that-may-make-a-mistake) in the function, which has the `send`s in it.
- Between two `send`s or in `time.sleep` it does not keep its connection to the database, as only 10 streams could run otherwise. In a transaction it does.
- [Pieces of work](#work-that-runs-at-once) that it starts can `send` too. What one gives to `send` is never mixed with that of another.
- A client on the same machine that gives itself very little room to receive, such as an `SO_RCVBUF` of 4096, gets all of a large answer, but Linux may pause for 0.2 seconds in between, for any kind of answer. With 16384 or more, or when it sets nothing, as is usual, there are no such pauses.
- A client that takes nothing for 30 seconds is left, and so is a stream that sends nothing for an hour.

**How a stream ended** is what `ended` in the [settings](#settings) gets, with the status that it had, once for each. `http.End.Whole` is one whose last byte Linux has taken to send it, with `Left` the client went away before that, and with `Broken` a mistake or a failure broke it off:

```pep
fn line(status: int, end: http.End): string {
    let request = http.asked()
    let took = (time.microseconds() - http.askedAt()) / 1000000
    "{request.method} {request.path} {status} {end} after {took} s"
}

// For a server: http.Settings { ended: fn(status, end) { print(line(status, end)) } }

test "the log has the end of a stream" {
    let settings = http.Settings { ended: fn(status, end) { shared.put("log", line(status, end), 60) } }
    let server = http.start(fn(_) { http.stream([], fn(send) { send("all of it") }) }, settings)
    assert http.get(server.address)?.body == "all of it"
    test.until(fn() { shared.text("log") == "GET / 200 Whole after 0 s" })
}
```

`http.asked()`, `http.askedAt()`, `http.client()` and, after a mistake, `http.mistake()` work in it, and it may ask a database. Only the next request of the same client waits for it. **`Whole` does not say that the client has all of it**, as [below](#when-an-answer-has-ended), so the time is that of the server. A mistake before the first `send` is a 500, of which `problem` hears. What the server breaks off when it stops, as the `stopLimit` is over, is not told.

`http.isStream(response)` says whether an answer is made while it is sent, by `http.stream` or as one of [`http.open`](#calling-other-services) that is passed on. So a function around the handlers can leave its line for the log to `ended`:

```pep
fn logged(request: http.Request, next: fn(http.Request): http.Response): http.Response {
    let response = next(request)
    if !http.isStream(response) { print("{request.method} {request.path} {response.status}") }
    response
}

test "a stream has its line later" {
    assert http.isStream(logged(http.Request {}, fn(_) { http.stream([], fn(send) { send("a") }) }))
    assert !http.isStream(logged(http.Request {}, fn(_) { http.text("a") }))
}
```

In a server `http.isStream` is `false` for HEAD, for the status 204 or 304 and when the `body` was replaced, as the function does not run then and `ended` hears nothing. When the function makes a mistake before its first `send`, `problem` hears of it and `ended` does not.

In a test that calls the handler, the function runs at once and `body` has all of it. So one that never ends needs a server there. `http.pieces(response)` gives each text that `send` got, as an `http.Piece` with its `text`, and with `after`, how many milliseconds after the start it came:

```pep
fn count(): http.Response {
    http.stream(["Content-Type": "text/plain"], fn(send) {
        for i in 1..4 {
            send("{i}\n")
            time.sleep(0.02)
        }
    })
}

test "it counts, one after the other" {
    let response = count()
    assert response.body == "1\n2\n3\n"
    let pieces = http.pieces(response)
    assert pieces.map(fn(piece) { piece.text }) == ["1\n", "2\n", "3\n"]
    assert pieces[2].after >= 40
    let server = http.start(fn(_) { count() })
    assert http.get(server.address)?.body == "1\n2\n3\n"
}
```

### Events for a browser

Events are an [`http.stream`](#answers-piece-by-piece) that never ends. In the page, `new EventSource("/events")` gets them, and asks again when the connection ends. [`shared.wait`](#what-all-workers-share) waits until something has changed, whichever worker did it:

```pep server
struct Message { id: int, text: string }

fn events(request: http.Request): http.Response {
    http.stream(["Content-Type": "text/event-stream", "Cache-Control": "no-store"], fn(send) {
        send(http.eventRetry(2000))
        // What the page had last, when it asks again.
        let mut last = (http.header(request, "Last-Event-ID") ?? "").toInt() ?? 0
        while !program.stopping() {
            // Before the query, so nothing that comes after that is missed.
            let seen = shared.count("messages")
            let new: list<Message> = mysql.query("select id, text from messages where id > ? order by id", last)
            for message in new {
                send(http.event(json.write(message), "{message.id}"))
                last = message.id
            }
            if shared.wait("messages", seen, 20) == seen { send(http.eventComment()) }
        }
    })
}

fn handle(request: http.Request): http.Response {
    if request.path == "/events" { return events(request) }
    mysql.run("insert into messages (text) values (?)", http.fields(request)["text"] ?? "") catch { _ -> return http.Response { status: 500 } }
    // Once the row is there for others: in a transaction that is after it.
    shared.add("messages", 1, 86400)
    http.redirect("/")
}

mysql.use("mysql://user:password@127.0.0.1:3306/shop")
http.serve("127.0.0.1:8080", handle)?
```

```html
<ul id="list"></ul>
<script>
const source = new EventSource('/events')
source.onmessage = event => {
    const item = document.createElement('li')
    item.textContent = JSON.parse(event.data).text
    document.getElementById('list').append(item)
}
</script>
```

- `http.event(data, id, name)` is the text of one event. `data` can be any text: each of its lines goes in a line of its own, and the page gets them as one again, with a `\n` between them. `id` and `name` can be left out. A new line in one of these is a mistake, as what a stranger wrote could be an event of its own there.
- **With an `id` nothing is lost** while the page is away: the browser sends the last one that it got as `Last-Event-ID` when it asks again, and the handler goes on from there. So what is sent has to be somewhere that lasts, such as the database. Where only the newest state counts, send that at the start, and leave out the `id`.
- With a `name` the page hears it with `source.addEventListener("closed", ...)` and not in `onmessage`.
- `http.eventRetry(milliseconds)` says when the browser asks again after the connection has ended. Else it waits for some seconds, as it likes. As the first thing that is sent it also opens the connection at once.
- `http.eventComment(text)` is nothing for the page. Send one every 20 seconds or so when nothing happens: a proxy may close a connection that is silent for longer, and only by sending does the server learn that a client has left.
- [`program.stopping`](#a-script-that-runs-until-it-is-told-to-stop) ends the loop when the server stops or a new version comes, and `shared.wait` comes back at once then. The page asks again and gets the new version. Without it the server waits for the `stopLimit` and then breaks it off.
- **A worker can have 32,000 of these open**, with about 26 KB of memory for each: 16 in the program, and 10 in Linux. Each needs a file for its connection, and one more while it is in `time.sleep`, but not in `shared.wait`. So give the server enough of them, as with `LimitNOFILE=100000` in its [unit](#running-it-for-real).
- A proxy in front must not collect the answer: Caddy does not for this type, and nginx leaves it with the header `X-Accel-Buffering: no`.

A test asks a server, and reads what comes with [`http.open`](#large-answers-and-files):

```pep
fn events(): http.Response {
    http.stream(["Content-Type": "text/event-stream"], fn(send) {
        let mut seen = shared.count("visits")
        send(http.event("{seen}"))
        while !program.stopping() {
            seen = shared.wait("visits", seen, 20)
            send(http.event("{seen}"))
        }
    })
}

test "each visit is told" {
    let server = http.start(fn(_) { events() }, http.Settings {}, 2)
    let page = http.open(http.Call { url: server.address })?
    assert http.read(page)? == "data: 0\n\n"
    shared.add("visits", 1, 60)
    assert http.read(page)? == "data: 1\n\n"
}
```

### WebSockets

`http.socket(request, work, settings)` makes a WebSocket of a request, on which both sides talk whenever they like. `work` is called with the socket once the browser has its answer, and other requests go on while it waits. When only the server has something to tell, [events](#events-for-a-browser) are simpler, and the browser connects again on its own.

This is a small chat. What one says goes to all, in every worker, and who comes later sees what was said before:

```pep server
fn chat(request: http.Request): http.Response {
    http.socket(request, fn(socket) {
        // The last post that this page has. With 0 it first gets all that are still there.
        let mut seen = 0
        while !program.stopping() {
            match http.receive(socket, 30, "chat", seen) {
                // Every socket in every worker goes on now, this one too.
                Text { text } -> shared.post("chat", text)
                Changed { count } -> {
                    let new = shared.posts("chat", seen)
                    seen = count
                    for post in new {
                        http.sendText(socket, post.text)
                        seen = post.id
                    }
                }
                Bytes -> http.closeSocket(socket, 1003, "Only text, please.")
                Nothing -> {}
                Closed -> break
            }
        }
    }, http.SocketSettings { most: 10000, origins: ["https://shop.example"] })
}

http.serve("127.0.0.1:8080", chat)?
```

```html
<ul id="list"></ul>
<input id="text">
<script>
const list = document.getElementById('list')
let socket
function connect() {
    socket = new WebSocket(`wss://${location.host}/chat`)
    // The server sends all of it anew.
    socket.onopen = () => list.replaceChildren()
    socket.onmessage = event => {
        const item = document.createElement('li')
        item.textContent = event.data
        list.append(item)
    }
    // A browser never does this by itself.
    socket.onclose = () => setTimeout(connect, 1000 + Math.random() * 2000)
}
connect()
document.getElementById('text').onchange = event => socket.send(event.target.value)
</script>
```

[`shared.post`](#messages-for-many) keeps the newest posts only, and none when the server is started again. A chat that must last writes each message into the database before it posts it, and reads from there when a page connects.

`http.receive(socket, seconds)` gives an `http.Message`, as soon as there is one:

- `Text { text }` and `Bytes { bytes }` are what the client has sent, always whole. `text` is right UTF-8, and `bytes` a `string` with any bytes.
- `Changed { count }` comes only with a `key` and what was `seen`, as in the example: the number of this key in [`shared`](#what-all-workers-share), or the newest id of this [channel](#messages-for-many), is another one now, whichever worker changed it. **That is how one reaches many:** there is no list of sockets, and none can be given to another request. Each looks for what is new, with `shared.posts` or in the database. When messages and changes come at the same time, they take turns.
- `Nothing`: the `seconds` are over, 0 to 86400, or the server has begun to stop. The time can be up to a second longer.
- `Closed { code, reason }`: the socket is over, and nothing comes after it, so leave the loop. To call `http.receive` once more is a mistake. The code is that of the client, 1005 when it gave none, 1006 when it is gone without a word, or the one with which the server had to close, as below.

`http.sendText(socket, text)` and `http.sendBytes(socket, bytes)` send one message of any length. **They wait while the client has not taken what was sent before**, and 30 seconds in which it takes nothing close the socket. They give `false` once it is closed, and do nothing then. So a function that never calls `http.receive` has to look at that, or it goes on for nobody: `if !http.sendText(socket, text) { break }`. A text that is not UTF-8 is a mistake.

`http.closeSocket(socket, code, reason)` says goodbye, with 1000 and no reason when they are left out. Codes of your own are 3000 to 4999, and a reason has up to 123 bytes. After it nothing more is sent, and `http.receive` gives `Closed` when the client has answered, or after 5 seconds.

- **When the function ends, the socket is closed** with 1000. After a mistake or a failure in it the code is 1011, and the log has the line. When the server stops it is 1001. The client has 2 seconds to answer.
- **Stopping.** When the server stops or [a new version comes](#running-it-for-real), `http.receive` comes back at once with `Nothing`, and [`program.stopping()`](#a-script-that-runs-until-it-is-told-to-stop) is `true`. A function that goes on all the same still gets what has come already, and then `Closed` with 1001. So sockets do not hold up a new version, but their pages have to connect again, all at once: let them wait for a random time, as above.
- **The library does the rest of the protocol itself.** It answers pings, puts together what comes in parts, and closes with 1002 when a client breaks the rules, 1007 when a text is not UTF-8, and 1009 when a message has more than `most` bytes. That is 1 MB unless you say so, and up to 100 MB. Take only what you need, as each client can make the server keep so much.
- After `ping` seconds without anything from the client, 20 unless you say so, the server asks whether it is there, and `ping` seconds later the socket is closed with 1006. A client that still takes a large message has as long as it needs for that. Only `http.receive` does this and all other reading, so do not stay away from it for long.
- **`origins` are the pages that may connect**, such as `https://shop.example`. Browsers let any page of the web open a WebSocket to your server, and can send your cookies with it: without `origins` a stranger's page can talk as the user who looks at it. So give them whenever a cookie says who somebody is. A program that is no browser can send any `Origin`. Who may talk at all is up to the handler: look at the session before you call `http.socket`, and give any other response.
- A request that is none for a WebSocket gets the status 426 or 400, and one from another origin 403.
- **[Pieces of work](#work-that-runs-at-once) can send too**, and one message is never mixed with another. Only one of them can be in `http.receive`. The function waits for all of them at its end.
- **A socket needs one file and about 26 KB**: 16 in the program, measured with 50 that wait, and 10 in Linux, as for an [event stream](#events-for-a-browser). What a large message took goes back while it waits. A worker can have 32,000 of them.
- Behind Caddy there is nothing to set. nginx needs `proxy_http_version 1.1`, `proxy_set_header Upgrade $http_upgrade` and `proxy_set_header Connection "upgrade"`, and closes what is silent for 60 seconds, which the pings prevent. The page writes `wss://` for HTTPS and `ws://` without.
- There is no compression. `Sec-WebSocket-Protocol` is not looked at: for a page that asks for a protocol, add this header with the one that you speak to the `headers` of the response, or browsers close the socket.
- [`ended`](#answers-piece-by-piece) of the settings and [`http.ended`](#when-an-answer-has-ended) hear of its end, with the status 101, and the line in the log comes then too.

In a test that calls the handler, the answer has the status 101 and the function does not run, as nobody is there to talk to:

```pep
fn chat(request: http.Request): http.Response { http.socket(request, fn(socket) { http.sendText(socket, "hello") }) }

test "only for a WebSocket" {
    let headers = ["Connection": "Upgrade", "Upgrade": "websocket", "Sec-WebSocket-Version": "13", "Sec-WebSocket-Key": "dGhlIHNhbXBsZSBub25jZQ=="]
    assert chat(http.Request { head: http.makeHead(headers) }).status == 101
    assert chat(http.Request {}).status == 426
}
```

A test with a server of its own can talk to it, with the client that comes next.

### WebSockets of others

`http.openSocket(call, ping)` opens a WebSocket to a server. It gives an `http.Socket` like the one that `http.socket` gives to its function, so `http.sendText`, `http.sendBytes`, `http.receive` and `http.closeSocket` do the same with it. This is also how a test talks to a server of your own:

```pep
fn handle(request: http.Request): http.Response {
    http.socket(request, fn(socket) {
        while !program.stopping() {
            match http.receive(socket, 30) {
                Text { text } -> http.sendText(socket, "you said " + text)
                Closed -> break
                _ -> {}
            }
        }
    })
}

test "it answers" {
    let server = http.start(handle)
    let socket = http.openSocket(http.Call { url: server.address })?
    http.sendText(socket, "hello")
    match http.receive(socket, 5) {
        Text { text } -> assert text == "you said hello"
        _ -> assert false
    }
    http.closeSocket(socket)
    match http.receive(socket, 5) {
        Closed { code } -> assert code == 1000
        _ -> assert false
    }
}
```

- The `url` starts with `wss://`, which goes over TLS, or `ws://`. `https://` and `http://` mean the same, so the address of `http.start` will do. The call can also have a `query`, `headers`, a `token` or a `user`, `verify` and `trust` as in [any other](#calling-other-services), `connectSeconds`, and `seconds` for all until the server has agreed. A method, a body, `retries` or `follow` are a mistake: a redirect is not followed.
- **`limit` is how many bytes a message of the server can have**, 10 MB unless you say so. For a larger one the socket is closed with 1009. `ping` is the second value of `http.openSocket`, and 20 seconds as in a server.
- **It fails with `http.Failed`** when there is no server, no right certificate or no WebSocket. When the server answers with another status, such as 401, the `reason` is `http.Reason.Answer`, and the `problem` has the status and the first line of what the server says.
- To ask for a protocol, put the header `Sec-WebSocket-Protocol` into the `headers`. `socket.protocol` is the one that the server has chosen, or `""`.
- **`http.closeSocket` waits for the answer of the server here**, for up to 5 seconds in all, and throws away what still comes before it. What the server has not taken by then is lost: after something large, wait for a word from it first. Then the connection is closed, and `http.receive` gives `Closed` once more, with the code of the server. When another piece of work is in `http.receive`, that hears it and nobody waits.
- **It belongs to who has opened it**, as a [`net.Connection`](#a-connection-of-your-own) does: to the request, the connection of `net.serve` or the script, and not to others. What a request leaves open is closed after it: what was sent goes out, and the server hears 1001, for up to two seconds and without holding up the answer. A script that ends just ends, and so does an `async.attempt` with a mistake for what it has opened, so call `http.closeSocket` there.
- **When the server has left**, `http.sendText` gives `false`. `http.receive` still gives all that came before, and then `Closed` with the code of the server. So call that, or `http.closeSocket`, and do not only stop.
- One piece of work can send while another one receives, also over TLS. `http.receive` with a `key` of [`shared`](#what-all-workers-share) comes back for a change as in a server.
- When the program is told to stop, `http.receive` gives `Nothing` once, if the program asks `program.stopping()` somewhere. The socket stays open: to end it is up to you.
- It does not connect again by itself. Do that in a loop with a `time.sleep` that grows, and not at once.
- One that waits needs a file and about 12 KB of memory in the program, and 160 KB over TLS, both measured with 50.
- There is no compression, and no way through a proxy for clients.

### When an answer has ended

`http.ended(response, work)` calls `work` once when this answer is over, with how it ended and how many bytes of its body went out. It gives back the response, which can be of any kind: a file, a part of one, a stream, one of [`http.open`](#large-answers-and-files) that is passed on, or a text. So a download can be written down from its start to its end:

```pep server
struct Item { id: int, name: string, key: string }

fn download(item: Item): http.Response fails file.Problem {
    let row = mysql.run("insert into downloads (item, end) values (?, 'started')", item.id) catch { _ -> return http.Response { status: 500 } }
    let response = http.file("files/" + item.key, ["Content-Disposition": "attachment; filename*=UTF-8''{item.name.urlEncode()}"])?
    http.ended(response, fn(end, sent) {
        mysql.run("update downloads set end = ?, bytes = ? where id = ?", "{end}", sent, row.id)?
    })
}

fn handle(request: http.Request): http.Response {
    let item: Item = mysql.one("select id, name, `key` from items where code = ?", request.path.slice(1)) catch { _ -> return http.Response { status: 404 } }
    download(item) catch { file.Problem { problem } -> http.Response { status: 500, body: problem } }
}

mysql.use("mysql://user:password@127.0.0.1:3306/shop")
http.serve("127.0.0.1:8080", handle)?
```

- The function [remembers](#functions-that-remember) what it needs, here the `id` of the row. It is a part of the request: `http.asked()`, `http.askedAt()` and `http.client()` work in it, it can ask the database, and the files that the handler has open to read and its locks are given back after it. Only the next request of the same client waits for it.
- **`sent` is how many bytes of the body Linux has taken to send them.** The head does not count, and neither does what is around the pieces of a stream. For a client that asked for a part with `Range` it is the bytes of that part, and for HEAD, a 204 and a 304 it is 0.
- **`http.End.Whole` is an answer whose last byte Linux has taken**, for a `Range` the last one of the part. With `http.End.Left` the client went away before that, or took nothing for 30 seconds. With `http.End.Broken` it broke off here: the function of a stream made a mistake or failed, or the file became shorter.
- **Neither says what the client has.** Linux keeps what the client has not taken yet, usually up to 4 MB, and sends it on its own. So a small file is `Whole` at once, also when the client goes away right then, and of one that has `Left`, up to so much of `sent` may never have arrived. Behind a proxy the client is the proxy. What must have arrived needs an answer from who got it, such as a request that says so.
- **It is called once for each `http.ended`, whatever happens.** When the answer is never sent, as the handler made a mistake after it or gave another one, that is `Broken` with 0 bytes. So what was taken in advance can always be given back in it. Only the end of the process comes without it: when that is killed, or when the `stopLimit` is over.
- The answer can be changed and copied afterwards like any other, and can have several of these. The last one is called first, and `ended` of the settings after them.
- A mistake in the function, or a failure, is written to the log and harms nothing else.

In a test that calls the handler, the function is called at once, inside of `http.ended`, with `Whole` and the length of the body. With a server it is as for others:

```pep
fn handle(request: http.Request): http.Response {
    http.ended(http.text("Hello"), fn(end, sent) { shared.put("end", "{end} {sent}", 60) })
}

test "the end is written down" {
    let server = http.start(handle)
    assert http.get(server.address)?.body == "Hello"
    test.until(fn() { shared.text("end") == "Whole 5" })
}
```

### What all workers share

A server is [several processes](#processes), and what one of them has in a variable the others never see. What is put into `shared` they all see, and so does the script that started them. It works the same without a server.

```pep
let visits = shared.add("visits", 1, 86400)
print(visits)                        // -> 1
print(shared.add("visits", 2, 86400)) // -> 3
print(shared.count("visits"))        // -> 3
print(shared.count("others"))        // -> 0
print(shared.left("visits"))         // -> 86400

shared.put("page", "<h1>Crabs</h1>", 60)
print(shared.text("page") ?? "none") // -> <h1>Crabs</h1>
shared.forget("page")
print(shared.text("page") ?? "none") // -> none
```

- `shared.add(key, amount, seconds)` adds to the number of this key and gives the new one. The number is forgotten so many seconds after its *first* `add`; later ones do not change that. `shared.count(key)` only reads it, and is 0 when there is none. `shared.left(key)` is how many seconds it has left, rounded up, and 0 when there is none.
- `shared.wait(key, seen, seconds)` waits until the number of this key, or the newest id of this [channel](#messages-for-many), is another one than `seen`, and gives the new one: at once when it is another one already, and when so many seconds are over the same one. So start with what `shared.count` gave, and go on with what this gave. Whichever process changes the number, all that wait for it go on within a millisecond or so, and until then they cost nothing: with 5,000 that waited for 10 seconds the server used 0.01 seconds of the processor, where a loop with `shared.count` and `time.sleep(0.15)` used 3. Several changes that come together can be one for who waits. A number that is forgotten has changed to 0. In a server the time can be up to a second longer than `seconds`, which can be 0 to 86400. In a program that asks [`program.stopping()`](#a-script-that-runs-until-it-is-told-to-stop) somewhere it comes back at once when that is told to stop: once for each request or piece of work, whether that has asked yet or not. One that begins later takes its time, so ask after it.
- `shared.put(key, text, seconds)` keeps a text, in place of what the key had, and `shared.text(key)` gives a copy of it as a `string?`. A text can be any bytes, and `json.write` makes one of any value.
- `shared.forget(key)` takes away the number and the text of this key. The two know nothing of each other.

So a limit is a few lines, and a slow query runs once a minute for all workers together:

```pep server
fn numbers(): string {
    if let known = shared.text("numbers") { return known }
    let count: int = mysql.one("select count(*) from orders") catch { mysql.NoRow -> 0 }
    let made = "\{\"orders\":{count}}"
    shared.put("numbers", made, 60)
    made
}

fn handle(request: http.Request): http.Response {
    let key = "from " + http.client().address
    if shared.add(key, 1, 60) > 100 {
        let wait = http.Header { name: "Retry-After", value: "{shared.left(key)}" }
        return http.Response { status: 429, headers: [wait] }
    }
    http.json(numbers())
}

http.serve("127.0.0.1:8080", handle)?
```

When a text is no longer there, several requests may find that out at the same moment, and each makes it again.

All of it has a fixed size, 16 MB, of which Linux gives only what was used. `shared.reserve(64 * 1048576)` at the start of the script, before anything else of `shared`, makes it 64 MB. A quarter is for numbers, about 120,000 of them in 16 MB, and the rest for texts. When it is full, new texts push out the oldest ones, and a new number one of those that would be forgotten soonest. So a text can be gone before its time, and with very many keys a number too: what must not be lost belongs into the database. A text of more than about a twelfth of the size (1.4 MB of 16) is not kept, and `shared.put` gives `false`.

It is gone when the server stops, a [new version](#running-it-for-real) starts with nothing in it, and so does each `test`.

**Several programs**, such as a server and a script that does the slow work, have one `shared` together when each calls `shared.join` with the same name at its start, before anything else of `shared` but `shared.reserve`. So what the script changes wakes the pages that the server keeps open:

```pep server
shared.join("shop")

fn handle(request: http.Request): http.Response {
    let seen = request.query.toInt() ?? 0
    http.text("{shared.wait("orders", seen, 20)}")
}

http.serve("127.0.0.1:8080", handle)?
```

```pep server
shared.join("shop")

// ... the work, and then:
shared.add("orders", 1, 86400)
```

- All of `shared` works between them as between workers: numbers, texts and `shared.wait`, which came back 0.05 milliseconds after the `shared.add` of another program.
- It lasts as long as one of the programs runs, so a new version of the server, or one that was started again while the script ran, goes on with what is there. When the last one has ended, however it did, the next one starts with nothing in it.
- The name has 1 to 100 letters, digits, `-` and `_`. It is one for all programs of this user on this machine, and no other user can join it. Two copies of an application need two names, such as `shop` and `shop-staging`.
- The first program says with `shared.reserve` how large it is, and the others take that.
- Build all of them with the same version of Pep. When a program finds that another one has laid it out in another way, it says so and ends.
- In a `test` nothing outside is there: the test has it together with the scripts that it starts with `test.run` and `test.start`, and it is empty again for the next test.
- It is the file `/dev/shm/pep-shared-`, the number of the user, `-` and the name, which is in memory and takes as much of it as was used. The last program takes it away when it ends by itself. After a mistake or a signal that ends it at once, the file stays until the next program joins or the machine starts again. In containers the programs need the same `/dev/shm`, the same processes and the same network.

### Messages for many

`shared.post(channel, text)` adds a text to a channel, and every request, socket and script in every worker can read it from there. So a chat, a game or a page that shows how a job goes on needs no database for each message:

```pep
shared.post("room 5", "Hello!")
let id = shared.post("room 5", "Is anybody there?")
print(id)                          // -> 2
print(shared.posted("room 5"))     // -> 2

for post in shared.posts("room 5", 1) { print("{post.id}: {post.text}") } // -> 2: Is anybody there?

// Work in one place, and who waits for it in another.
let work = async.start(fn() {
    time.sleep(0.01)
    shared.post("room 5", "Yes.")
})
let mut seen = shared.posted("room 5")
if shared.wait("room 5", seen, 10) != seen {
    for post in shared.posts("room 5", seen) {
        print(post.text)           // -> Yes.
        seen = post.id
    }
}
async.wait(work)
```

- `shared.post(channel, text, seconds)` gives the id of the post in its channel: 1, 2, 3 and so on, whichever worker it comes from. A text has up to 65,536 bytes, of any kind, and a longer one is a mistake. `json.write` makes one of any value.
- `shared.posts(channel, after)` gives the posts with an id above `after` that are still there, the oldest first, as a `list<shared.Post>` with `id` and `text`. `shared.posts(channel, 0)` are all, and `shared.posts(channel, shared.posted(channel) - 50)` the last 50.
- `shared.posted(channel)` is the id of the newest post, and 0 when there is none. **It is the number of this name**, so [`shared.wait`](#what-all-workers-share) and [`http.receive`](#websockets) wait for a post as they do for a `shared.add`, and `shared.count`, `shared.left` and `shared.forget` work too. That is why a name is either a channel or a number: `shared.add` on a channel is a mistake, and `shared.post` to a number as well.
- **Go on from the id of the last post that you have read**, as in the example, and not from what `shared.wait` gave: another post can come between the two, and would be read twice.
- **Who is too slow finds a gap.** The place is limited, and new posts push out the oldest ones. What is left of a channel is always its newest posts, without a hole between them. So when the first post that you get is not `seen + 1`, or the number has changed and there is no post, some are lost: then send the whole state anew, from the database or from where the program keeps it, and go on from the newest id.
- **A channel is forgotten a day after its last post**, or after the `seconds` that this post gave. Its number is 0 then, and the next post has the id 1. After that, or when the server was started again, somebody may still ask for what comes after 57 where the newest is 3, and gets all that is there. But once there are 60 again nobody can tell, so a page that connects again is best sent the whole state.
- A post that is there is whole, and the ids have no hole, also when a worker is killed while it posts.

**How much there is room for:** a post takes its bytes and 40 more, rounded up to 16. The three quarters of the memory of `shared` that are for texts are in eight parts, and a channel lies in one of them, with other channels and texts of `shared.put`. In 16 MB a part has 1.4 MB, which are about 10,000 posts of 100 bytes, or 21 of the largest. `shared.reserve` makes it more. The newest id is one of the 120,000 numbers, and with very many names those that end soonest are forgotten first. With tens of thousands of channels the posts of the quietest are gone earlier too.

It costs what is new, however much is there: 20,000 posts of 80 bytes took 13 milliseconds in one process that nobody waited for, and 20,000 times reading one that is new took 14. A post also wakes each worker in which somebody waits for it, once.

Nothing of it is on a disk. What must last goes into the database first, and then `shared.post` tells the others.

### Running it for real

Build the program with `pep build shop.pep`, and run the file that comes out. It needs nothing else on the server.

By default `pep build` chooses the CPU running the compiler. Use `pep build --target arm64 shop.pep` for Linux on AArch64 or `pep build --target x86-64 shop.pep` for Linux on x86-64. To run or test a foreign program, set `PEP_TARGET` to the target name and `PEP_EMULATOR` to the full path of the emulator.

**Stopping.** After a TERM signal or Ctrl+C the server takes no new connections. Those that Linux already has for it are still served, and requests that have started are finished: also one that waits in `time.sleep`, for the database or for the rest of its body, and one whose client has left. An idle connection is closed, never in the middle of an answer. This takes from 0.2 to about 0.7 seconds, and as long as the requests need, but no longer than the `stopLimit` of the [settings](#settings), 30 seconds. What is not finished then is broken off. A second signal ends the server at once. Then the script goes on after `http.serve`.

**A new version.** Put the new file in the place of the old one, and send the USR2 signal to the server:

```sh
pep build shop.pep -o shop.new
mv shop.new shop
kill -USR2 $(cat shop.pid)     # with systemd: systemctl reload shop
```

The server starts the program once more, and hands it the socket on which it listens. When the new version serves, the old one finishes its requests and goes. No connection is refused, and none is lost. The number of the process stays the same: the one that was started first watches over the others.

- Use `mv`, or `install`: Linux does not let `cp` write into a program that runs. `pep run` has no file, so it cannot do this.
- What the script of the old version has started with [`program.start`](#a-program-that-runs-beside-this-one) ends when the new one serves.
- When the new version ends before it reaches `http.serve`, such as with a mistake in its script, the old one goes on and the log says so. So look there, or ask the server for its version.
- For [datagrams](#a-server-for-datagrams) it has as many sockets as the first one had workers. When there are more workers now, some get none of them until the server is stopped and started again.
- The new version has the arguments, the environment and the folder of the first one. To change those, or the address, stop the server and start it again. A client that comes in between waits for a second and tries again, or is refused.
- For a moment both versions answer, so the database has to fit both. Each has a `shared` of its own: the new one starts with nothing in it, so limits count from 0 again, and it cannot see what the old one still puts there. With [`shared.join`](#what-all-workers-share) both have the same.
- What stands after `http.serve` runs when the server stops, in the version that is there then. When the first one was replaced before, it ends without that.

**With systemd**, in `/etc/systemd/system/shop.service`:

```ini
[Unit]
Description=Shop
After=network.target

[Service]
ExecStart=/srv/shop/shop
ExecReload=/bin/kill -USR2 $MAINPID
WorkingDirectory=/srv/shop
User=shop
Environment=DATABASE_URL=mysql://shop:secret@127.0.0.1:3306/shop
KillMode=mixed
TimeoutStopSec=45
Restart=on-failure

[Install]
WantedBy=multi-user.target
```

The usual settings that close a service in work with a Pep server: `ProtectSystem=strict`, `PrivateTmp=yes`, `NoNewPrivileges=yes`, `RestrictSUIDSGID=yes`, `SystemCallFilter=@system-service`, `MemoryDenyWriteExecute=yes` and `DynamicUser=yes`. With `ProtectSystem=strict` the folders that it writes to stand in `ReadWritePaths=`.

`systemctl enable --now shop` starts it, `systemctl reload shop` puts a new version in its place, and `systemctl restart shop` waits until the old one has stopped. `KillMode=mixed` sends the signal only to the server, and not also to programs that a request has started. `TimeoutStopSec` has to be longer than the `stopLimit`.

**The log.** `print`, and the line for each answer with `log: true`, go to standard output, and mistakes and `program.warn` to standard error. The server writes no files. With systemd both are in `journalctl -u shop`. When whoever reads the log does not read, as a collector that hangs, the pipe gets full and the server waits for it, and answers nothing meanwhile. When the reader has ended, the lines are lost and the server answers on. [What the server writes by itself](#what-the-server-writes-by-itself) has every line that is not yours.

**Workers.** There is one for each processor that the program may use, and no setting: `taskset -c 0,1 ./shop`, or `CPUAffinity=0 1` in the unit, gives two. One that dies is replaced.

**In front.** The server has no HTTPS. Let it listen on `127.0.0.1` and put a proxy such as Caddy there, which has the certificate and closes slow clients. `http.client()` is then the proxy.

**What strangers can hold on to.** The server refuses what it cannot read or what two programs could read differently, such as a request with a length and chunks. These limits are generous, so make them smaller where you can, mostly in the proxy:

- A connection has 30 seconds to send a request, from its first byte on, and up to the `bodyLimit` of memory meanwhile. A thousand clients that each send 1 MB slowly need 1 GB. So keep the `bodyLimit` small, limit in the proxy how many connections one address can have, and let it collect a body before it passes it on, as nginx does.
- With an [`http.Folder`](#large-bodies) there is no limit for all of a body, only for 30 seconds in which nothing comes. Who sends a byte now and then keeps a connection and its files for days: a proxy with a limit for the whole request ends that. All that is on its way at one moment has to fit on the disk, of which `free` bytes are never used.
- Each connection is an open file, and so is each file of a form that comes into a folder, up to 100 of them. `LimitNOFILE=100000` in the unit is enough for most. When none are left, new clients wait, and what the handler opens fails.
- A client that takes its answer slowly keeps all of it in memory until then, but for files and [streams](#answers-piece-by-piece). It is left when it takes nothing for 30 seconds.
- Nothing ends a handler that works for long. One that counts for a second, without waiting for anything, holds up all other requests of its worker for as long.
- Headers such as `X-Forwarded-For` come from whoever sends them. Let the proxy replace them, and not add to them.
- A client that sends more behind a request with `Connection: close`, or behind one in HTTP/1.0, can lose the end of the answer.
- With `retries` a call can take `seconds` and up to `pauseLimit` again for each try, as the other server likes, and the request waits as long.

### What the server writes by itself

For a log in which every line is JSON, or another form that a program reads, these are all the lines that do not come from your own `print` and `program.warn`.

To standard output:

| The line | When | To switch it off |
|---|---|---|
| `Listening on http://127.0.0.1:8080` | once clients can connect, for each [listener](#several-listeners) | give that one a [`ready`](#settings) function |
| `2026-12-25T05:06:07Z GET /todos 200 312 0.42` | for each answer with `log: true` | leave `log` out, and write a line of your own in the handler, with [`http.askedAt`](#settings) and [`http.ended`](#when-an-answer-has-ended) |
| `A worker ended by itself, and another takes its place.` and `Linux gives no process for another worker, so the server goes on with one less.` | when a worker was killed | no |
| `A worker cannot start: Linux gives it no file to wait with. Too many files may be open.` | when Linux has none left | no |
| `The new version ended before it served anything, so the old one goes on.`, `Too many old versions still work, so no new one starts.` and `Linux does not start PATH, with error 2.` | after USR2 | no |
| `The time to stop is over, and not all requests were finished.`, or `... not all requests and connections were finished.` | after the `stopLimit` | no |
| What is wrong with a response that cannot be sent, such as `The status 99 is not one of 200 to 599.` | the client gets a 500 | no. `http.mistake()` in `problem` has the same text |
| `A file became shorter while it was sent, so its answer was broken off.` | with [files](#files) as answers | no |
| `The body of a request could not be written: ...` | with a [folder](#large-bodies), when the disk is full | no |

To standard error goes one line for each [mistake](#mistakes-while-running), and nothing else: `shop.pep:12:5  Division by zero.`, which is the file, the line, the column, two spaces and the message. Without a place, as when memory is used up, only the file and two spaces stand before the message, or nothing. No setting changes this form, but a function that runs its work in [`async.attempt`](#work-that-may-make-a-mistake) gets the mistake as a value, and nothing is written. So it can write the line itself. A handler that does this makes its own answer with the status 500.

So whoever reads the log has to take a line that is no JSON for a message of the server, most simply by looking whether it starts with a brace. Programs that yours starts with `program.run` give their output to you, and not to the log.

### Several listeners

One program can listen in several places, for requests, for [connections of your own](#a-server-of-your-own) and for [datagrams](#a-server-for-datagrams). `http.listener`, `net.listener` and `net.datagramListener` take what `http.serve`, `net.serve` and `net.serveDatagrams` take, and `program.serve` serves all of them:

```pep server
fn page(request: http.Request): http.Response {
    http.text("{shared.post("orders", request.body)}")
}

fn screen(client: net.Connection) {
    let mut seen = shared.posted("orders")
    while !program.stopping() {
        shared.wait("orders", seen, 20)
        for post in shared.posts("orders", seen) {
            seen = post.id
            net.write(client, post.text + "\r\n") catch { _ -> return }
        }
        // Finds out that a client has left.
        net.write(client, "\r\n") catch { _ -> return }
    }
}

program.serve([
    http.listener("127.0.0.1:8080", page, http.Settings { log: true }),
    net.listener("0.0.0.0:7000", screen, net.Settings { connections: 100 }),
], program.Serving { stopLimit: 20 })?
```

- **They have the same workers**, and so the same `shared`, connections to the database and `program.keep`. Each worker takes from all listeners, and shares them with the others one by one.
- **One stop and one new version is for all.** What is said [above](#running-it-for-real) holds for each: a signal goes to the one process that was started, none of the sockets is closed when a new version comes, and what stands behind `program.serve` runs at the end.
- **What is about the whole program is in `program.Serving`**, which is the `stopLimit` and can be left out. In the settings of a listener it is a mistake. All else there is about that listener: `log`, `bodyLimit` and `problem` of one do not touch another, and `ready` is called for each once all of them listen. Those without one print the line with their address.
- It fails with `http.CannotListen` when one of them cannot listen, and then none does. There can be 64.
- A new version has to listen at the same addresses, in any order. To add or take away one, stop the server and start it again. From several listeners to `http.serve` alone is such a change too, and is refused at any address, but not from `http.serve` to `program.serve` with that one.
- `http.serve` and `net.serve` are for one alone, and the program waits in there. `http.listener` has addresses with four numbers, as `http.serve`.

## Calling other services

```pep client
struct User { id: int, name: string }

let answer = http.get("https://api.example.com/users/5")?
print(answer.status)                                       // -> 200
let user: User = json.read(answer.body)?
print(user.name)                                           // -> Dau
let made = http.post("https://api.example.com/users", json.write(User { id: 6, name: "Bang" }))?
print(http.isOk(made))                                     // -> true
print(http.headerOf(made, "Location") ?? "nowhere")        // -> /users/6

let gone = http.get("https://api.example.com/users/7") catch {
    http.Failed { reason, problem } -> {
        print("{reason}: {problem}")
        http.Response { status: 502 }
    }
}
print("{gone.status} {gone.body}")                         // -> 404 no such user
```

- `http.get(url)`, `http.post(url, body)`, which says that the body is JSON, and `http.postForm(url, ["name": "Dau"])` give an `http.Response`, the same struct as a server gives, also for a status like 404 or 500. `http.isOk(answer)` is true for 200 to 299. `type` is the Content-Type, and `http.headerOf(answer, name)` gives any other header, the first one with that name. All are in `answer.headers`. `answer.tries` is how often it was asked for, which is more than 1 only with `retries`. A handler can return the answer as it is.
- They fail with `http.Failed` when there is no complete answer. `problem` says why, for people, and `reason`, an `http.Reason`, for programs: `Call` when it cannot be sent, `Host` when there is no such host, `Connection`, `Time`, `Certificate`, `Answer` when that is broken, and `Size`. `tries` is as above, and 0 with `Call`.
- In a server the request waits, as for a database, and others go on. Each call has a connection of its own.
- Hosts are found with `/etc/hosts` and the DNS servers of `/etc/resolv.conf`. A `search` in there is ignored, so write whole names.

`http.send` takes an `http.Call` with everything else there is to say:

```pep client
let answer = http.send(http.Call {
    url: "https://api.example.com/search",
    query: ["text": "red crab", "page": "2"],
    headers: [http.Header { name: "Accept", value: "application/json" }],
    token: "secret",
    seconds: 5,
    retries: 2,
})?
print(answer.body)                                         // -> [2]
```

| Field | Without it | |
| --- | --- | --- |
| `url` | | with `https://` or `http://` |
| `method` | `GET` | |
| `query` | | goes behind the `?` of the address, with the signs that need it as `%20` |
| `headers` | | `Host`, `Connection` and the length are written by Pep |
| `body`, `type` | `""`, `application/json` | |
| `form` | | in place of a `body`: as an HTML form sends it |
| `uploads` | | files that go along with the `form`, or alone, as `multipart/form-data`: see below |
| `token` | | for `Authorization: Bearer` |
| `user`, `password` | | for `Authorization: Basic` |
| `connectSeconds` | 10 | until the server is there, with its certificate |
| `seconds` | 30 | for all of it |
| `retries`, `pause` | 0, 1 | asks again so many times, with so many seconds in between, when the host cannot be found or reached, the time is over, or the status is 429 or from 500 on. Without `retries` nothing is asked twice, and with it also a `POST`, so the service has to be fine with getting it twice. `tries` of the answer or the failure says how often it asked. To do something between two tries, write the loop yourself, with [`time.sleep`](#time) |
| `pauseLimit` | 60 | a 429 or 503 with a `Retry-After`, in seconds or as a date, sets the pause itself. When that would be longer than so many seconds, the call does not wait and gives you that answer |
| `follow` | `false` | goes where a redirect leads, up to 5 times. Never from `https` to `http`, and headers, token and password are not for another host |
| `limit` | 10 MB | how large the body of the answer may be, up to 100 MB |
| `file` | | in place of a `body`: the path of a file whose bytes are sent. See [large answers and files](#large-answers-and-files) |
| `trust` | | a file with certificates to trust besides those of the machine, such as one of your own |
| `verify` | `true` | `false` takes any certificate. Then anybody on the way can read and change everything, so it is only for tests |

A file is an `http.Upload`, the same struct that [`http.uploads`](#forms-and-uploads) gives. Without a `type` it is `application/octet-stream`:

```pep
fn handle(request: http.Request): http.Response {
    let picture = http.uploads(request).first() ?? return http.Response { status: 422 }
    http.text("{http.fields(request)["title"] ?? ""}: {picture.file}, {picture.body.len} bytes")
}

let server = http.start(handle)
let answer = http.send(http.Call {
    url: server.address + "/pictures",
    method: "POST",
    form: ["title": "Crab"],
    uploads: [http.Upload { name: "picture", file: "crab.png", type: "image/png", body: "not really" }],
})?
print(answer.body)                                         // -> Crab: crab.png, 10 bytes
```

With a `path` in place of the `body`, the file is sent from the disk, with 64 KB of it in memory at a time. So a test can send a film to a server that has a [folder](#large-bodies) for it:

```pep
test "a large film" {
    file.write("/tmp/pep-guide-film", "0123456789".repeat(300000))?
    file.makeFolder("/tmp/pep-guide-films")?
    defer {
        file.delete("/tmp/pep-guide-film") catch { _ -> {} }
        file.deleteFolder("/tmp/pep-guide-films") catch { _ -> {} }
    }
    let settings = http.Settings { bodyLimit: 500 * 1048576, folder: http.Folder { path: "/tmp/pep-guide-films" } }
    let server = http.start(fn(request) { http.text("{http.uploads(request)[0].size} bytes") }, settings)
    let film = http.Upload { name: "film", file: "film.mp4", path: "/tmp/pep-guide-film" }
    assert http.send(http.Call { url: server.address, method: "POST", uploads: [film] })?.body == "3000000 bytes"
}
```

A file that cannot be read, or an upload with both, fails with `http.Reason.Call` before anything is sent. `seconds` of the call is for all of it, so give a large file more. `http.makeRequest` reads the file into the `body`, as its request has all in memory, and one that cannot be read is a mistake with the same words. A body that is one file and no form is sent with `file`, see below.

An address from a stranger can lead to services inside of your own network. Check its host first, with [`url.parse`](#addresses).

**HTTPS.** Pep speaks TLS 1.3 only: a server that knows nothing newer than 1.2 is refused, and says so. The certificate has to lead to a root that this machine trusts, count today and be for this host. TLS is written in Pep itself, is new, and nobody else has checked it. It keeps secrets from those who read or change what goes over the network. It does not look at whether a certificate was revoked, and does not protect against programs on the same machine that measure its time and memory, although its ciphers and keys take the same steps for every secret. Where much depends on it, call through a proxy with a TLS that others have checked.

[examples/prices.pep](../examples/prices.pep) puts these together.

### Large answers and files

`http.send` has all of an answer in memory. `http.download(call, path)` puts it into a file, however large it is, and `file` in an `http.Call` sends one:

```pep
let server = http.start(fn(request) {
    if request.method == "PUT" { http.text("{request.body.len} bytes") } else { http.text("a film") }
})
let answer = http.download(http.Call { url: server.address, seconds: 60 }, "/tmp/pep-guide-film")?
print("{answer.status} {file.read("/tmp/pep-guide-film")?}")      // -> 200 a film
let sent = http.send(http.Call { url: server.address, method: "PUT", file: "/tmp/pep-guide-film" })?
print(sent.body)                                                  // -> 6 bytes
file.delete("/tmp/pep-guide-film")?
```

- The file has its name only once all of it is there, and a file with that name is replaced. After a failure it is as before.
- An answer whose status is not one of 200 to 299 makes no file. It has its `body` as always, to say what is wrong.
- A download can have 1 GB. A third value says another limit: `http.download(call, path, 10 * 1073741824)`. The `limit` of the call is not for this.
- It fails with `http.Failed`, or with `file.Problem` when the file cannot be written.
- A `file` that is sent has the type `application/octet-stream`, or the `type` of the call when you set another one. `seconds` is for all of it.

`http.open(call)` comes back when the head of the answer is there, and `http.read(answer)` gives the next piece of its body, or `none` after the last:

```pep
let server = http.start(fn(_) {
    http.stream([], fn(send) {
        for name in ["crab", "shrimp"] {
            send(name)
            time.sleep(0.05)
        }
    })
})
let answer = http.open(http.Call { url: server.address })?
print("{answer.status} {answer.body.len}")     // -> 200 0
while true {
    let piece = http.read(answer)? ?? break
    print(piece)                               // -> crab shrimp
}
```

- A piece is what has arrived by then, up to 192 KB. The network cuts and joins as it likes, so look for the ends of lines yourself.
- `seconds` is the time until the head is there, and then again for each piece. There is no limit for all of it, neither in time nor in bytes, so stop with `http.close(answer)` when a server that you do not know sends too much. `http.download` has a limit for the bytes, and none for the time.
- `http.read` fails with `http.Failed` when the answer breaks off, so one that ends with `none` is whole.
- The connection is closed after the last piece, by `http.close(answer)`, and at the end of the request. A script that opens many and does not read them to their end closes them itself. Only one piece of work can read an answer at a time.

### A gateway

A handler can return an answer from `http.open`. It is passed on while it comes in, also one that is very large or never ends, and the server is asked for more only as fast as the client takes it:

```pep
fn passed(request: http.Request, to: string): http.Response {
    let target = request.path + if request.query == "" { "" } else { "?" + request.query }
    let client = http.Header { name: "X-Forwarded-For", value: http.client().address }
    let call = http.Call {
        url: to + target,
        method: request.method,
        headers: http.passOn(http.headers(request)).filter(fn(header) { header.name.lower() != "x-forwarded-for" }) + [client],
        body: request.body,
        seconds: 10,
    }
    http.open(call) catch {
        http.Failed { reason, problem } -> {
            program.warn("{request.method} {request.path}: {problem}")
            http.Response { status: if reason == http.Reason.Time { 504 } else { 502 } }
        }
    }
}

test "a request and its answer go through" {
    let shop = http.start(fn(request) {
        let kind = http.header(request, "X-Kind") ?? "none"
        let headers = [http.Header { name: "X-Shop", value: "1" }]
        http.Response { status: 201, headers, body: "{request.method} {request.path} {request.query} {kind} {request.body}" }
    })
    let gateway = http.start(fn(request) { passed(request, shop.address) })
    let headers = [http.Header { name: "X-Kind", value: "red" }, http.Header { name: "Connection", value: "X-Secret" }]
    let call = http.Call { url: gateway.address + "/crabs?page=2", method: "PATCH", body: "text", headers: headers.slice(0, 1) }
    let answer = http.send(call)?
    assert answer.status == 201 && http.headerOf(answer, "X-Shop") == "1"
    assert answer.body == "PATCH /crabs page=2 red text"
    assert http.passOn(headers).len == 1
    http.stop(shop)
    assert http.send(call)?.status == 502
}
```

- `http.passOn(headers)` leaves out what is about one connection only: `Connection` and all that it names, `Keep-Alive`, `Proxy-Connection`, `Proxy-Authenticate`, `Proxy-Authorization`, `TE`, `Trailer`, `Transfer-Encoding` and `Upgrade`. Also `Host`, `Content-Length` and `Expect`, which Pep writes itself. All others stay in their order, also those that are there twice. The `headers` of an answer have been through it already. One header stays in an answer to a call with the method `HEAD`: its `Content-Length`, which says how long the body would be (`http.headerOf(answer, "Content-Length")`), as that is what such a call asks. A handler that gives this answer on sends its headers through `http.passOn` first.
- What was a `Content-Length` stays one, and anything else goes on in chunks. When the other server breaks off in the middle, the client sees that too, and the log says so.
- When the client leaves, the call is closed at once, also when it waits. A client that closes only its own side and still listens counts as one that has left.
- After the head, `seconds` is how long the other server may be silent. For [events](#events-for-a-browser) give it more, such as 3600.
- The body of the request is there as a whole before the handler starts. With an [`http.Folder`](#large-bodies) in the settings a large one is in a file: add `file: request.file` to the call, and it goes on from there.
- WebSockets do not go through.

## A connection of your own

What does not speak HTTP, such as a mail server, Redis or IMAP, is spoken to over a connection that the program opens itself. This sends a mail:

```pep mail
error Refused { answer: string }

// An answer of SMTP can have several lines, all but the last with a `-` after its number.
fn ask(server: net.Connection, line: string, wanted: string): string fails net.Failed, Refused {
    if line != "" { net.write(server, line + "\r\n")? }
    let mut last = ""
    while true {
        last = net.readLine(server, 2000)? ?? fail Refused { answer: "The server has closed the connection." }
        if last.slice(3, 4) != "-" { break }
    }
    if !last.startsWith(wanted) { fail Refused { answer: last } }
    last
}

fn send(from: string, to: string, text: string): string fails net.Failed, Refused {
    let server = net.connect("smtp.example.com", 587, 10)?
    defer { net.close(server) }
    ask(server, "", "220")?
    ask(server, "EHLO shop.example.com", "250")?
    ask(server, "STARTTLS", "220")?
    net.secure(server, "smtp.example.com")?
    ask(server, "EHLO shop.example.com", "250")?
    ask(server, "AUTH PLAIN " + ([0].fromBytes() + "shop" + [0].fromBytes() + "secret").base64(), "235")?
    ask(server, "MAIL FROM:<{from}>", "250")?
    ask(server, "RCPT TO:<{to}>", "250")?
    ask(server, "DATA", "354")?
    // A line that begins with a dot gets one more, as a dot alone is the end.
    let lines = text.lines().map(fn(line) { if line.startsWith(".") { "." + line } else { line } })
    let answer = ask(server, lines.join("\r\n") + "\r\n.", "250")?
    ask(server, "QUIT", "221")?
    answer
}

print(send("shop@example.com", "dau@example.com", "Subject: Your order\n\nIt is on its way.")?)     // -> 250 queued as 7
```

- `net.connect(host, port, seconds)` opens a connection and gives a `net.Connection`. `seconds`, 30 when left out, is how long this may take, and each later call for the connection too.
- `net.write(connection, text)` sends all of the text as it is. That it is sent does not say that the server has read it.
- `net.readLine(connection, limit, seconds)` gives the next line without its `\r\n` or `\n`, and `none` when the server has said all. `limit` is the most bytes that a line may have, 65536 when left out and at most 1 MB. A longer one fails with the reason `Size`, and stays there.
- `net.read(connection, most, seconds)` gives what comes next as soon as there is something, at most `most` bytes of it, and `none` at the end. For so many bytes exactly, call it until they are there.
- `net.secure(connection, host)` goes on over TLS, as after `STARTTLS`. The certificate must be for `host` and from an authority that the machine trusts, as with `http.send`. `net.secure(connection, host, false)` does not look at it, and `net.secure(connection, host, true, "ca.pem")` trusts the authorities in that file. For a port that speaks TLS from the first byte, such as 465, call it right after `net.connect`.
- When `net.secure` fails, the connection is closed, so nothing goes on without TLS. It also fails when the server has sent more than was read before: anybody on the way could have put that behind the answer to `STARTTLS`.
- `net.close(connection)` closes it. Closing twice does nothing.
- All but `net.close` fail with `net.Failed`. `problem` says why, for people, and `reason`, a `net.Reason`, for programs: `Call`, `Host`, `Connection`, `Time`, `Certificate`, `Answer` and `Size`, as with `http.Failed`. After `Time` in `net.readLine` and `net.read` nothing is lost, and the next call reads on. Every other failure is for good: the connection is closed, and each later call fails the same way.
- In a server the request waits, and others go on, as with `http.send`. The time of an [`async.attempt`](#a-time-limit-for-work) ends a call too.
- A connection belongs to the request that opened it, and is closed when that is over, however it ended. One that the script opened before `http.serve` is not for the requests. So nothing is kept from one request to the next, and each mail of a request is a connection.
- One piece of [work that runs at once](#work-that-runs-at-once) can read from a connection while another one writes to it. Two that read or two that write are a mistake, and so are any two once the connection goes over TLS.
- `net.finish(connection)` says that nothing more comes from this side. The other one sees the end once it has read all, and what it still sends can be read. It is not for a connection that goes over TLS.
- `net.peer(connection)` is who is at the other end, a `net.Peer` with the `address` and the `port`.
- TLS is 1.3 and nothing older. For UDP there are [datagrams](#datagrams).

### A server of your own

`net.serve(address, work, settings)` takes connections and calls `work` with each. What speaks no HTTP is served like that: devices, games, a mail server, a proxy. This keeps texts under names, for programs that speak as they do to Redis:

```pep store
// What a client asks for: `*2`, and then for each of the two words its length, as in `$3`, and the word itself.
fn asked(client: net.Connection): list<string>? fails net.Failed {
    let line = net.readLine(client)? ?? return none
    // Somebody types it.
    if !line.startsWith("*") { return line.split(" ") }
    let mut words: list<string> = []
    for _ in 0..(line.slice(1).toInt() ?? 0).min(100) {
        let head = net.readLine(client)? ?? return none
        let size = (head.slice(1).toInt() ?? 0).max(0).min(65536)
        let mut word = ""
        while word.len < size + 2 { word += net.read(client, size + 2 - word.len)? ?? return none }
        words.push(word.slice(0, size))
    }
    words
}

fn answer(words: list<string>): string {
    match (words.get(0) ?? "").upper() {
        "PING" -> "+PONG\r\n"
        "SET" if words.len == 3 -> if shared.put(words[1], words[2], 86400) { "+OK\r\n" } else { "-ERR too large\r\n" }
        "GET" if words.len == 2 -> {
            let text = shared.text(words[1]) ?? return "$-1\r\n"
            "${text.len}\r\n{text}\r\n"
        }
        _ -> "-ERR unknown command\r\n"
    }
}

fn talk(client: net.Connection) {
    while !program.stopping() {
        let words = asked(client) catch { _ -> break } ?? break
        net.write(client, answer(words)) catch { _ -> break }
    }
}

net.serve("127.0.0.1:7000", talk, net.Settings { seconds: 300 })?
```

- The connection is a `net.Connection` like one from `net.connect`: `net.readLine`, `net.read`, `net.write`, `net.finish`, `net.peer` and `net.close` work on it, wait, and fail in the same way. While one waits, the others go on.
- **It belongs to its function, and is closed when that is over**, however it ends. A failure has to be handled in the function, mostly with a `break` or a `return`: that a client leaves is nothing special. After a mistake the log has the line, only this connection ends, and the worker goes on. The function waits for all [pieces of work](#work-that-runs-at-once) that it has started.
- An address is `127.0.0.1:7000` for this machine, `0.0.0.0:7000` for all, or `[::1]:7000` and `[::]:7000` with IPv6. The last one takes clients with IPv4 as well, and `net.peer` shows their address as always, such as `203.0.113.9`. With the port 0 Linux takes a free one. One that is taken is an `http.CannotListen`, as with `http.serve`.
- It has no TLS, so do not send secrets over a network with it. A proxy such as HAProxy or nginx (`stream`) can put that in front, and is then what `net.peer` shows.

`net.Settings` has:

- `seconds`, 30 unless you say so: how long a call for a connection may take that does not say another number. **A client that says nothing** makes `net.readLine` and `net.read` fail with the reason `Time`, and one that does not read makes `net.write` wait, and then fail with `Time`, which closes the connection. After a `Time` in reading the function can read on, so it decides how long a client may be silent.
- **Only after `Time` in reading may a loop go on.** After any other failure, and after `none`, each later call says the same at once, or the line that is too long is still there: leave with `break`. A loop that goes on all the same, as with `catch { _ -> continue }`, holds up nobody, as others have their turn before each such call. From the tenth on each takes about a second, and the connection stays until the function ends.
- `connections`, 1,000 unless you say so and at most 30,000: how many **each worker** has at the same time. More are not taken: they wait in Linux until one is closed or another worker has room, as a client that waits a moment is better off than one that is sent away. For more than the 1,000 look at these numbers, which are for each worker too:
  - **Files.** Each connection is one, and one more when its function opens a connection of its own. No new ones are taken while three quarters of the files that the process may have are open, so that requests, the database and the functions have the rest. Linux often allows 1,024, and then that is at about 750 connections, whatever `connections` says, or half of that for a proxy. `LimitNOFILE=100000` in the [unit](#running-it-for-real) is enough for all.
  - **Pieces of work.** A worker has [3,000 at once](#work-that-runs-at-once), and one more is a mistake that ends its connection. With one piece for each connection, as in the two examples below, `connections` can be 3,000 at most, and with two 1,500.
  - **Connections, requests and pieces together** are at most 32,768. When there is no room, new connections wait and requests get the status 503.
  - **Addresses.** Each connection, request and piece takes 512 MB of addresses, of which only the few pages that it uses are real memory. x86-64 has room for all of them. On ARM64 it depends on how Linux was built: with 48 bits as well, but with 39, as on some small machines, for about 800 together.
- `stopLimit` and `ready`, as in the [settings](#settings) of a web server. `ready` gets the address, such as `127.0.0.1:7000`, and then no line is printed for it.

A line has at most the `limit` of `net.readLine`, 65536 bytes unless you say so, and a longer one fails with `Size`. For all that a client can make the function collect, as the words above, set a limit too.

**What a connection costs** while it waits: 20 KB of memory in the program and 18 KB for the tables with which Linux finds that, measured with 50 connections, and what Linux needs for any socket. So 1,000 are some 40 MB. When more than 64 KB came or went, what that took goes back while it waits for the next. What the function has in its own variables stays.

**When the server stops** or a [new version](#running-it-for-real) comes, `program.stopping()` is `true`, and a `net.readLine` or `net.read` that waits for its client comes back at once: it fails with `Time` and `The server stops.`, one time for each connection. So a loop that ends at a failure, or asks `program.stopping()` before each call, ends then. What has come already is still read, and a client that has connected in the last half second can say what it wants. A function that goes on all the same is broken off after the `stopLimit`.

**Both ways at once** goes with two pieces of work, one that reads and one that writes. This passes on all that comes, so it is a proxy:

```pep server
fn pass(from: net.Connection, to: net.Connection): bool {
    while true {
        let some = net.read(from, 65536, 3600) catch { _ -> break } ?? break
        net.write(to, some) catch { _ -> break }
    }
    // The other side hears that this is all, and says what it still has to.
    net.finish(to)
    true
}

net.serve("0.0.0.0:7000", fn(client) {
    let server = net.connect("127.0.0.1", 6379) catch { _ -> return }
    let back = async.start(fn() { pass(server, client) })
    pass(client, server)
    async.wait(back)
})?
```

**What others have to say** comes over [`shared`](#messages-for-many), as a connection cannot be given to another one or to a request: one piece reads, and the function waits for posts.

```pep server
fn talk(client: net.Connection) {
    let hears = async.start(fn() {
        while true { shared.post("chat", net.readLine(client, 1000, 3600) catch { _ -> break } ?? break) }
        // Wakes the loop below, which finds that this is over.
        shared.post("chat", "somebody has left")
        true
    })
    let mut seen = shared.posted("chat")
    while !program.stopping() && async.wait(hears, 0) == none {
        shared.wait("chat", seen, 30)
        for post in shared.posts("chat", seen) {
            seen = post.id
            net.write(client, post.text + "\r\n") catch { _ -> return }
        }
    }
}

net.serve("127.0.0.1:7000", talk)?
```

`http.client`, `http.asked` and all that is about a request is not for these functions: `net.peer` says who it is.
## Datagrams

UDP sends single datagrams: up to 65,507 bytes that arrive whole, or not at all, in any order, sometimes twice, and nobody is told. That is for sound and pictures as they happen, games, DNS and measuring, where what comes late is worth nothing.

```pep
let one = net.bind("127.0.0.1:0")?                          // the port 0: Linux takes a free one
let two = net.bind("127.0.0.1:0")?

net.sendTo(one, "127.0.0.1", net.local(two).port, "ping")?
if let datagram = net.receive(two, 5)? {
    print("{datagram.address} {datagram.bytes}")            // -> 127.0.0.1 ping
    net.sendTo(two, datagram.address, datagram.port, "pong")?
}
if let datagram = net.receive(one, 5)? { print(datagram.bytes) } // -> pong
```

- `net.bind(address)` opens a `net.Socket` at an address of this machine: `0.0.0.0:0` for a client, `[::]:0` for one that also reaches IPv6. `net.local(socket)` is the address and port that it has, as a `net.Peer`.
- `net.sendTo(socket, address, port, bytes)` sends one datagram. The address is written as `203.0.113.9` or `2001:db8::1`, and never the name of a host. When Linux has no room it waits, up to 30 seconds. That is rare, and says nothing about the way to the other side.
- **On a machine with several addresses** an answer has to leave from the one that was asked, or the other side throws it away. A socket at `0.0.0.0` or `[::]` does that by itself for whoever has sent the last datagram that `net.receive` gave, or the one that a [function](#a-server-for-datagrams) works on. For all else Linux chooses, unless `net.sendTo` gets the address of this machine as a last value: `net.sendTo(socket, address, port, bytes, datagram.to)`. `to` of a `net.Datagram` is where it was sent to.
- **In one piece or not at all:** `net.sendTo(socket, address, port, bytes, "", true)`. Linux and the routers cut a datagram in parts when it is too large for a network on the way. With `true` as the last value they may not (DON'T FRAGMENT). One that is larger than Linux knows to fit fails with `Size`. What a network further on lets through Linux only learns when a datagram is lost there and somebody says so, so the first one can be lost and the next one fails. That is how a program finds the largest size.
- `net.receive(socket, seconds)` gives the next `net.Datagram` with the `address` and `port` of who has sent it and its `bytes`, or `none` when the time is over, after 30 seconds unless you say so. `0` only takes what is there. While it waits [others go on](#work-that-runs-at-once). One piece of work can wait for a socket, and any can send meanwhile. In a server that asks [`program.stopping()`](#a-script-that-runs-until-it-is-told-to-stop) somewhere it gives `none` early, once, when that stops.
- They fail with [`net.Failed`](#a-connection-of-your-own): `Size` for more than 65,507 bytes, `Call` for what is no address or port, and `Connection` when there is no way or the socket is closed. **After a failure the socket works as before.** That nobody listens at the other end is no failure: you just hear nothing.
- A socket belongs to the request, the connection or the script that opened it, and is closed with it, as [a connection](#a-connection-of-your-own) is. `net.closeSocket(socket)` does it earlier.
- **Most networks lose what is larger than about 1,200 bytes** on the way more often, as they cut it in parts. A datagram that comes is never cut off: there is room for the largest.
- **Anybody can write any address on a datagram.** So what has only sent one is not yet who it says, and an answer much larger than the question can be used to flood others. Protocols let the client send back something first that only the right one can have got.
- `net.addressBytes("203.0.113.9")` gives the 4 or 16 bytes of an address, as protocols have them, and `net.addressText(bytes)` the other way. Both are `none` for what is no address.

### A server for datagrams

`net.serveDatagrams(address, work, settings)` calls `work` with each datagram that comes. This is a whole STUN server (RFC 5389), which tells browsers under which address others see them, the first step of each WebRTC call:

```pep stun
const cookie = 0x2112A442

// The answer to a binding request, or `none` for all else that comes to this port.
fn stun(datagram: net.Datagram): string? {
    let request = datagram.bytes
    // 0 the type, 2 how long the attributes are, 4 the cookie, and 8 the 12 bytes by which the client knows its answer.
    if request.len < 20 || request.bigEndianAt(0, 2) != 1 || request.bigEndianAt(4, 4) != cookie { return none }
    if request.bigEndianAt(2, 2) != request.len - 20 { return none }
    let address = net.addressBytes(datagram.address) ?? return none
    let family = if address.len == 4 { 1 } else { 2 }
    // XOR-MAPPED-ADDRESS: hidden with the cookie and those 12 bytes, as some routers change every address that they see.
    let hidden = address.xor(request.slice(4, 4 + address.len))
    let value = family.bigEndian(2) + (datagram.port ^ (cookie >> 16)).bigEndian(2) + hidden
    let attribute = 0x0020.bigEndian(2) + value.len.bigEndian(2) + value
    0x0101.bigEndian(2) + attribute.len.bigEndian(2) + request.slice(4, 20) + attribute
}

net.serveDatagrams("0.0.0.0:3478", fn(socket, datagram) {
    let answer = stun(datagram) ?? return
    net.sendTo(socket, datagram.address, datagram.port, answer) catch { _ -> {} }
})?
```

- The socket is for answers, also later and to others: everything that is said [above](#datagrams) about `net.sendTo` holds. A function that fails or makes a mistake ends alone, and the log has the line.
- **Each datagram is on its own**, as a request is, and all of its memory goes back at its end. While one function waits others run, so two datagrams of one client can be answered in another order. `atOnce` of `net.DatagramSettings` is how many a worker works on at the same time, 1,000 unless you say so and at most 3,000. The next ones wait in Linux, which has room for some hundred and throws away the rest.
- **Each worker has a socket of its own** at the same address, and Linux chooses the worker by the address and port of the sender. So all datagrams of one client come to the same worker, until a [new version](#running-it-for-real) takes over. That version has the same sockets. When it has more workers than the first one had, as after a change of `CPUAffinity`, the additional ones get no datagrams until the server is stopped and started again.
- `net.datagramListener(address, work, settings)` is the same as [one of several listeners](#several-listeners), beside `http.listener` and `net.listener`: a TCP and a UDP listener can have the same port. Datagrams and WebSockets of one program reach each other over [`shared.post`](#messages-for-many).
- **Stopping and a new version** go as for [requests](#running-it-for-real). The sockets go on to the new version with all that waits in them, and each datagram is read by one of the two. Functions that have started come to their end, for up to the `stopLimit`.
- `ready` and `stopLimit` are as in [`net.Settings`](#a-server-of-your-own).

**How fast:** on an i5-9400F one worker answered 50,000 binding requests to the program above in 1.0 seconds, from a client on the same processor that had 64 on their way at a time. The server used 0.39 seconds of that, more than four fifths of it in Linux, and 0.28 when it listened on one address in place of `0.0.0.0`. It had 224 KB of memory before and after.

### Sockets that a worker opens

A server that passes on datagrams for others, as TURN does, needs a socket for each of them that lives longer than one datagram. `net.startDatagrams(address, work, name, seconds)` opens one in this worker and goes on, and its datagrams go to `work` until it is closed. Here `open` gives a client a port of its own for ten minutes, `keep` makes that ten more from now, and `let` says who may send to it:

```pep server
fn relay(socket: net.Socket, datagram: net.Datagram): string fails net.Failed {
    let client = "{datagram.address} {datagram.port}"
    let words = datagram.bytes.split(" ")
    if words[0] == "open" {
        // It may have asked already, and not got the answer.
        if let there = net.named(client) { return "port {net.local(there).port}" }
        // Anybody can send this, also under many ports.
        if shared.add("opened by {datagram.address}", 1, 600) > 10 { return "too many" }
        let opened = net.startDatagrams("0.0.0.0:0", fn(_, peer) {
            if shared.text("{client} lets {peer.address}") == none { return }
            net.sendTo(socket, datagram.address, datagram.port, peer.bytes, datagram.to) catch { _ -> {} }
        }, client, 600)?
        return "port {net.local(opened).port}"
    }
    let own = net.named(client) ?? return "open first"
    match words[0] {
        "keep" -> net.keepFor(own, 600)
        "let" if words.len == 2 -> shared.put("{client} lets {words[1]}", "", 300)
        "send" if words.len == 4 -> net.sendTo(own, words[1], words[2].toInt() ?? 0, words[3])?
        _ -> { return "what?" }
    }
    "ok"
}

net.serveDatagrams("0.0.0.0:3478", fn(socket, datagram) {
    let said = relay(socket, datagram) catch { net.Failed { problem } -> problem }
    net.sendTo(socket, datagram.address, datagram.port, said) catch { _ -> {} }
})?
```

- **It belongs to the worker**, not to the datagram or request that has opened it, and works with every kind of server. Its function has [copies](#functions-that-remember) of the variables that it uses, such as whom to send to.
- **`seconds` is its time**: when that is over, it is closed. `net.keepFor(socket, seconds)` gives it so many from now, and is `false` when it was closed already. Without `seconds` it lives until `net.closeSocket`, and all are closed when the server stops or a new version comes.
- **`net.named(name)` finds it again**, in this worker only. As all datagrams of one client come to the same worker, its address and port are a good name. A second socket with a name that is there is a mistake.
- What has to be known from one datagram to the next, and is a text or a number, goes into [`shared`](#what-all-workers-share) with its own time, as who may send above. Other variables end with the function.
- **A stranger decides how many there are**, so there are limits. `net.startDatagrams` fails when the worker has 1,000 of them, or as many as its last value says, up to 30,000: `net.startDatagrams(address, work, name, seconds, 5000)`. It also fails when three quarters of the files that the worker may have are open, as with [`connections`](#a-server-of-your-own), so that requests and the database have the rest. Above, `relay(...) catch` says that to the client. Count for each address too, as above, so that one cannot take all, but know that an address on a datagram can be a wrong one.
- **`net.names()`** gives the names of all that are there in this worker, for a look at whether what you have written down is still right.
- **A function for its end** is the last value: `net.startDatagrams(address, work, name, seconds, most, fn(name, end) { ... })`. It is called once the socket is closed, with its name and a `net.End`: `Time` when its seconds were over, `Closed` after `net.closeSocket`, and `Stop` when the server stops or makes room for a new version. So what was counted for it is given back in one place, as below. It runs by itself, as the function of a datagram does, and may do the same: use `shared`, wait, or open another socket. Functions for datagrams that came before can still run then, and a new socket can have the same name already. When the server stops, all of these functions have together the time of the `stopLimit`. A worker runs at most 100 of these functions at a time, and the others after them. Let them be quick: at a stop they all share the `stopLimit`, and one that has not started when that is over is not called.
- **A worker that is killed calls nothing**, with `kill -9` or when the machine has no memory left. Linux closes its sockets, and the worker that comes in its place knows none of them: `net.names()` is empty there. So what stands in `shared` about a socket needs a time of its own that is not longer than that of the socket, and that is made longer together with it. Then the function for the end is what gives it back at once in all usual cases, and the time does it after the worst one:

```pep server
fn open(socket: net.Socket, datagram: net.Datagram): bool {
    let client = "{datagram.address} {datagram.port}"
    if net.named(client) != none { return true }
    let opened = net.startDatagrams("0.0.0.0:0", fn(_, peer) {
        net.sendTo(socket, datagram.address, datagram.port, peer.bytes, datagram.to) catch { _ -> {} }
    }, client, 600, 1000, fn(name, _) { shared.forget("port of {name}") }) catch { _ -> return false }
    shared.put("port of {client}", "{net.local(opened).port}", 600)
}

fn keep(client: string): bool {
    let socket = net.named(client) ?? return false
    // Gone for the others as well when this worker is killed: then nobody makes it longer.
    shared.put("port of {client}", "{net.local(socket).port}", 600)
    net.keepFor(socket, 600)
}

net.serveDatagrams("0.0.0.0:3478", fn(socket, datagram) {
    let isRight = if datagram.bytes == "keep" { keep("{datagram.address} {datagram.port}") } else { open(socket, datagram) }
    net.sendTo(socket, datagram.address, datagram.port, if isRight { "yes" } else { "no" }) catch { _ -> {} }
})?
```

- **What did not arrive:** `net.hearUndelivered(socket, fn(one) { ... })` calls the function for each datagram of this socket of which a machine or a router says that it did not arrive (ICMP). It gets a `net.Undelivered` with the `address` and `port` that it was sent to, the `problem` in words, the `type` and `code` of the message as numbers, and the `mtu` when it was too large for a network. Most that are lost are lost without a word, many firewalls swallow these messages, and a stranger can make up a wrong one: so take it for a hint, and never as the only reason to end something. It is `false` when the socket is closed already. The socket goes on as before.
- To use a socket that is closed is a failure and no mistake, as its time can be over at any moment.
- Each needs a file and some 4 KB, and Linux has some 28,000 free ports for one address. For many, raise `LimitNOFILE`.

## Addresses

`url.parse` takes an address of the web apart:

```pep
let link = url.parse("https://Example.com/orders/5?tag=red+crab&page=2#total")?
print("{link.scheme} {link.host} {link.port}")       // -> https example.com 443
print("{link.path} {link.query} {link.fragment}")    // -> /orders/5 tag=red+crab&page=2 total
print(http.values(link.query)["tag"] ?? "")          // -> red crab
print(url.origin(link))                              // -> https://example.com

let next = url.Parts { ...link, query: url.query(["tag": "a&b", "page": "3"]), fragment: "" }
print(url.text(next))                                // -> https://example.com/orders/5?tag=a%26b&page=3
print(url.sameOrigin("https://example.com:443/x", url.text(link)))    // -> true
print(url.sameOrigin("https://example.com@evil.example/", url.text(link))) // -> false
let wrong = url.parse("example.com") catch {
    url.Invalid { problem } -> {
        print("The address {problem}")               // -> The address does not start like https://
        url.Parts { host: "example.com" }
    }
}
print(url.text(wrong))                               // -> https://example.com/
```

- A `url.Parts` has `scheme`, `user`, `password`, `host`, `port`, `path`, `query` and `fragment`. What is not there is `""`, but for the path, which is `/`, and the port, which is the usual one of `https`, `http`, `wss` and `ws`, and 0 for any other scheme.
- `url.origin(parts)` is the scheme, the host and the port, where that is not the usual one. `url.sameOrigin(a, b)` takes two texts and is `false` when one of them is no whole address. So ask it before a token goes along or a redirect is followed.
- Any scheme with `://` is read, so say which you want: `link.scheme == "https"`. A path alone, `/login`, is no address.
- Scheme and host get small letters. `user` and `password` are decoded. `path`, `query` and `fragment` stay as they are, also with a `..` in them, but letters such as `é` and signs such as `"` become `%C3%A9` and `%22`, so the parts can go into a header.
- An IPv6 address is in brackets, in its shortest form: `[::1]`. An IPv4 address is four plain numbers. `http://2130706433` and `http://127.1`, which many programs take for `127.0.0.1`, are refused.
- Refused is also what programs read differently: a space, a new line or a `\` anywhere, a second `@` before the path, a dot at the end of the host, a `%` without two digits, and a host with letters such as `é`, which DNS has under a name with `xn--`.
- `url.text(parts)` makes an address, and encodes in path, query and fragment what cannot stand there. `url.query(values)` makes a query of a map. A host or a port that cannot be one is a mistake, so let what a stranger sent go through `url.parse` first.

It says nothing about where a host leads: a name can stand for `127.0.0.1` as well.

## Work that runs at once

A request that asks the database and two other services asks them one after another. In pieces of work it asks all of them at the same time, and takes as long as the slowest:

```pep server
struct Order { id: int, total: int }
struct Weather { text: string }
struct Page { orders: list<Order>, weather: Weather? }

fn openOrders(): list<Order> { mysql.query("select id, total from orders where state = 'open'") }

fn weather(): Weather fails http.Failed, json.Invalid {
    json.read(http.get("https://api.example.com/weather")?.body)?
}

fn dashboard(): http.Response {
    let orders = async.start(fn() { openOrders() })                    // async.Task<list<Order>>
    let today = async.start(fn() { weather()? })                       // async.Task<Weather, http.Failed | json.Invalid>
    let page = Page { orders: async.wait(orders), weather: async.wait(today) catch { _ -> none } }
    http.json(json.write(page))
}

mysql.use("mysql://user:password@127.0.0.1:3306/shop")
http.serve("127.0.0.1:8080", fn(_) { dashboard() })?
```

`async.map` does the same with each item of a list, for so many at a time, and gives the results in the order of the items:

```pep
fn deliver(hook: string): int {
    time.sleep(0.01)
    if hook == "/gone" { 404 } else { 200 }
}

let hooks = ["/a", "/gone", "/b", "/c"]
let statuses = async.map(hooks, fn(hook) { deliver(hook) }, 2)    // at most 2 at once, or 10 without a number
print(json.write(statuses))                                       // -> [200,404,200,200]
let one = async.start(fn() { deliver("/d") })
print(async.wait(one) + async.wait(one))                          // -> 400
```

What a piece fails with goes to who waits for it, as if it had been called there:

```pep
error Gone { hook: string }

fn deliver(hook: string): string fails Gone {
    time.sleep(0.01)
    if hook == "/gone" { fail Gone { hook } }
    "sent to {hook}"
}

let one = async.start(fn() { deliver("/gone")? })
let two = async.start(fn() { deliver("/a")? })
print(async.wait(one) catch { Gone { hook } -> "no {hook}" })     // -> no /gone
print(async.wait(two)?)                                           // -> sent to /a
let all = async.map(["/b", "/gone", "/c"], fn(hook) { deliver(hook)? }) catch { Gone { hook } -> [hook] }
print(json.write(all))                                            // -> ["/gone"]
```

- `async.start` runs the function until it waits for the first time, and then the line after it. `async.wait` gives the result, waiting if it is not there yet, and gives the same again when it is asked twice.
- **Only waiting is shared**: for the database, another service, `time.sleep`, another program. Pieces take turns on one processor, so calculating is not faster in them, and one that calculates for long holds up all others, as do files, `file.lock` and reading standard input.
- **A failure waits for `async.wait`.** That takes a `?` or a `catch` when the piece can fail, and only then, and fails in the same way when it is asked twice.
- **A failure that nobody waited for is a mistake**, at the end of who started the piece and with the line of its `async.start`: the request has the status 500, a script ends with status 1 and a test fails. So an `async.start` of a piece that can fail may not stand alone in a line. It is no mistake when another failure came out of an `async.wait` or `async.map` after the piece was started: with `async.wait(a)? + async.wait(b)?` the first one leaves, and is the one that is told. Whoever leaves for another reason, with a `return` before the `async.wait`, starts the piece after that, or handles its failures in the piece.
- When an item of `async.map` fails, it starts no more, waits for those that run, and fails like the first of them in the order of the items. To go on with the others, handle it in the function with `catch`.
- A piece has to give something: `true` when it only does something.
- **It has copies** of the variables that it uses, as every function without a name, so nothing that changes is shared. What it finds out is what it gives back.
- **Nothing outlives its starter.** A request waits for all of its pieces before its answer is sent, also for those that nobody asked, and so do a script and a test at their end. `program.exit` ends all at once. A piece that starts others waits for them in the same way, and only it and its pieces can ask for their results.
- **A mistake in a piece**, such as a division by zero, is one of the whole request: the log has the line of the piece, the other pieces are finished, `async.map` starts no more, and the answer has the status 500. A script ends with status 1. In [`async.attempt`](#work-that-may-make-a-mistake) it ends only that.
- Each piece has a connection to MySQL of its own, and a worker has [10](#connections). More pieces wait for their turn, up to 10 seconds. Whoever waits for pieces lends its own connection to others meanwhile, so what belongs to a connection, such as a temporary table, may be gone after it.
- **A [transaction](#transactions) belongs to who began it.** A piece that is started in one is not in it, and does not see what it has changed. Do not wait inside a transaction for pieces that use the database: it keeps its connection, and enough such requests wait for each other until the 10 seconds are over. What a piece leaves open is rolled back at its end.
- A request or a script can have 1000 pieces at once, and all requests of a worker together 3000. More is a mistake. `async.map` with a small number is the way through a long list.
- What `async.start` gave is kept until its starter is over. A script that runs for days takes `async.map`, which keeps nothing.

Not there: stopping a piece from outside, and the first of several to finish. What has to be over in time gets [a time limit](#a-time-limit-for-work).

### Work that may make a mistake

A [mistake](#mistakes-while-running) ends the program or the request. A program that works for others, one job after the other, has to go on after it. `async.attempt` runs a function and waits for it, and a mistake in there is a value:

```pep
error NoJob { id: int }

fn perHead(id: int, heads: int): int fails NoJob {
    if id == 3 { fail NoJob { id } }
    100 / heads
}

fn attempted(id: int, heads: int): string {
    let outcome = async.attempt(fn() { perHead(id, heads)? }) catch {
        NoJob { id: missing } -> return "there is no job {missing}"
    }
    match outcome {
        Done { value } -> "{value} for each"
        Mistake { message, line } -> "line {line}: {message}"
    }
}

print(attempted(1, 4))                           // -> 25 for each
print(attempted(2, 0))                           // -> line 5: Division by zero.
print(attempted(3, 1))                           // -> there is no job 3
```

- It gives an `async.Outcome`: `Done` with the `value`, or `Mistake` with the `message`, the `file`, the `line` and the `column`, the same as in the log. Without a place, as when memory is used up, `line` and `column` are 0. After a wrong statement `message` has the words of MySQL.
- Its `cause` is an `async.Cause`: `Unavailable` when the [database is not there](#a-database-that-is-not-there), or [a program says that something else is not](#mistakes-of-your-own), so that trying again later makes sense, `TimeOver` when the [time limit](#a-time-limit-for-work) of the attempt has ended it, and `Wrong` for all else.
- **Who wants only some mistakes passes the others on**: `async.passOn(outcome)` makes the same one again, with its message, file, line, column and `cause`, as if there had been no attempt. So a request gets the status that it would have had, and the log the line where it was. It does not come back, like `program.exit`:

```pep
fn asked(work: fn(): int): int? {
    let outcome = async.attempt(work)
    match outcome {
        Done { value } -> value
        Mistake { cause } -> if cause == async.Cause.Unavailable { none } else { async.passOn(outcome) }
    }
}

print(asked(fn() { 7 }) ?? 0)                    // -> 7
```

- What the function fails with is no mistake. It comes out as always, with a `?` or a `catch`.
- It works in a script, a test and a request, which then goes on. A function that gives nothing gives `true` here, and leaves early with a bare `return`.
- Nothing is written to standard error, as the `Mistake` says it all. So an `async.attempt` alone on a line is refused: take the outcome, and look at it with `match`. Who really wants nothing of it says so with `let _ = async.attempt(...)`. A program that wants the line in its log writes it, as others have it there: `Mistake { message, file, line, column } -> program.warn("{file}:{line}:{column}  {message}")`. When several pieces of the same attempt make a mistake, the first one is told.
- Any mistake is meant: a place that is not in a list, a wrong statement, a database that is gone, calls that go too deep, `program.exit` where it is not allowed. Also using up the memory: the function can have 256 MB for its `let mut` variables, and as much for its values, together with those of the request around it.
- The function is a [piece of work](#work-that-runs-at-once) and all that is said there holds: it has copies of its variables, and pieces that it has started are waited for, also after a mistake. When one of those makes a mistake it is one of the whole attempt.
- **In the function of a [`mysql.transaction`](#transactions) it is a part of that**, on the same connection: it sees what was changed there, and without a mistake its own changes are kept or taken back with all others. After a mistake only what it did itself is taken back, and the transaction goes on. Anywhere else, also after a `start transaction` alone, it has a connection of its own, which is not in the transaction of the caller.

**What is given back after a mistake**, however often that happens: all of its memory; its connection to the database, which is rolled back and closed, so nothing that was set there is left, no temporary table and no `get_lock` (in a `mysql.transaction` it is rolled back to where the attempt began, and closed when the request is over); the files that it has opened with `file.open`, the locks from `file.lock` and the programs from `program.start`. What it has done elsewhere stays: rows that were committed, files that were written, [`shared`](#what-all-workers-share), a request that was sent. A [`defer`](#cleaning-up) in it does not run, as after any mistake: it could count on values that were never finished, or need the memory that is not there. So what has to happen after a mistake stands behind the `async.attempt`.

When the function comes to its end or fails, nothing is closed for it: a `file.Reader` can be its result, and a file that it has forgotten stays open.

**What it has found out before a mistake** is gone with its memory. What has to be known then, such as how far it came, goes into [`shared`](#what-all-workers-share) on the way, under a name that no other request uses at the same time:

```pep
let zero = 0
let outcome = async.attempt(fn() {
    for step in ["read", "count", "send"] {
        shared.put("job 7", step, 60)
        if step == "count" { print(1 / zero) }
    }
})
match outcome {
    Done -> print("done")
    Mistake { message } -> print("{shared.text("job 7") ?? "start"}: {message}")   // -> count: Division by zero.
}
shared.forget("job 7")
```

It is for the one place around work that others wrote. What you expect to go wrong is an `error`.

### A time limit for work

There are two, and both take seconds as a second value, such as `5` or `0.2`. **`async.wait` with seconds only waits no longer.** It gives `none` when the piece is not done by then. The piece goes on, and a later `async.wait` still gets its value:

```pep
let report = async.start(fn() {
    time.sleep(0.1)
    "12 orders"
})
print(async.wait(report, 0.01) ?? "still at work")               // -> still at work
print(async.wait(report))                                        // -> 12 orders
```

- With `0` it asks whether the piece is done, and lets the others go on once before it answers.
- It fails with what the piece fails with, so with a piece that can fail it is `async.wait(piece, 5)? ?? ...`. A failure that comes after the `none` waits for the next `async.wait`, like any other.
- A piece whose own value may be missing gives `none` for that too, as nothing can be missing twice. Where the difference matters, let the piece give an enum.
- The piece still belongs to who started it, and that waits for it at its end. So this alone makes no request shorter.

**`async.attempt` with seconds ends the work.** When the time is over, the work makes a mistake at the place where it waits, and the `cause` of that is `async.Cause.TimeOver`:

```pep
fn report(seconds: float): string {
    match async.attempt(fn() {
        time.sleep(seconds)
        "12 orders"
    }, 0.05) {
        Done { value } -> value
        Mistake { message, line, cause } -> if cause == async.Cause.TimeOver { "too late in line {line}" } else { message }
    }
}

print(report(0.001))                                             // -> 12 orders
print(report(3600))                                              // -> too late in line 3
```

- It is a mistake like any other, so [all that is said above](#work-that-may-make-a-mistake) holds: all that the work held is given back, no `defer` in it runs, and what it has done elsewhere stays. A statement or a call that was sent just before may still have been done over there.
- **Work is ended at these places, and nowhere else**:
  - while it waits, in `time.sleep`, `async.wait`, `shared.wait`, a call to another service or its pause before the next try, `http.read` and `http.download`, `program.run`, `program.nextLine`, `program.wait` and `program.stop`, for the database or for a free connection to it, and in the `send` of an `http.stream` whose client is slow;
  - before a statement goes to the database, before the `commit` of a [`mysql.transaction`](#transactions) and before `program.run` or `program.start` starts the program. When the time is over by then, nothing is sent or started;
  - between two rows of `mysql.each`;
  - behind an `async.attempt` in it that has ended with a mistake.
- **Everything else goes on**: work that calculates, and all that holds up the others, which is files, `file.lock` and reading standard input. When it comes to its end before one of these places, it is `Done`, however late.
- All pieces that the work has started have the same limit, and each ends at such a place. `async.attempt` comes back when the last one is over.
- What has to come to an end does: a `commit` that has begun, and a `rollback`. A text for `http.stream` of which a part is sent reaches the client whole. A program from `program.run`, and one that `program.start` has started in the attempt, gets a TERM and has 2 seconds to finish. One that was started before the attempt runs on.
- When the database has not answered yet, its connection is closed, and MySQL takes back a transaction that was open there. Only when the transaction began outside of the attempt is the answer waited for, up to 30 seconds, as the transaction goes on after the attempt. That is also so for what `mysql.transaction` and `async.attempt` ask by themselves, such as a `savepoint`.
- An answer from [`http.open`](#large-answers-and-files) that was opened before the attempt stays open, and can be read on after it. Nothing of it is lost. One that was opened in the attempt is closed.
- An attempt in another one has at most the time that is left there. When that of the outer one is over, both end, and the inner one does not come back: its caller is ended too.
- With `0` the work ends at the first of these places. Without a second value there is no limit. Both functions take up to 86400 seconds, which is a day.
- The time is the real one: `test.forward` and `test.setTime` do not change it.

A call and a program have limits of their own, the [`seconds` of an `http.Call`](#calling-other-services) and those of [`program.run`](#other-programs), `program.nextLine` and `program.wait`. When these are over first, it is a failure as always, and no mistake. That is also so for a program that is given its 2 seconds then, and for the seconds of `shared.wait` and `async.wait`, which then give what they always give.

## MySQL

`mysql.use` says which database, once. A statement has a `?` for each value, and the values come after it.

```pep server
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

- `mysql.query` gives a list, `mysql.one` the first row or fails with `mysql.NoRow`, and `mysql.run` is for all that gives no rows: it gives a `mysql.Done` with `changed`, how many rows it changed, and `id`, the number of a new one. An `update` to what a row has already does not count, so `changed` is no way to ask whether there is such a row.
- `mysql.run` fails with `mysql.Duplicate` when something may be there only once, so an `insert` and an `update` need a `?` or a `catch`. So does a statement that is not written there as a text, such as one from a variable or with a `+`.
- A `delete`, `create`, `start transaction` and all else that stores nothing twice needs neither: `mysql.run("delete from products where id = ?", id)`.
- A row becomes the struct that is written, by the names of its columns. Every field needs a column; other columns are ignored. For one column it can also be an `int`, `float`, `string`, `bool` or an enum.
- A field that is an enum takes its text. A list, a map or a struct in a field is JSON in the column. Values after the statement go in the same way, so `mysql.run("update todos set tags = ?", ["home"])` is right.
- In `in (?)` and `not in (?)` a list is its items: `mysql.query("select * from products where id in (?)", [1, 5])`. It can be a list of `int`, `float`, `string`, `bool` or an enum. With an empty list `in` finds nothing and `not in` everything. The `?` has to be alone in there: `in (?, ?)` with a list is a mistake, as is a list that is `none`. MySQL takes at most 65,535 values in one statement.
- Whole numbers become `int`, or `float` when the field is one. `FLOAT` and `DOUBLE` become `float`, and a `DECIMAL` a `float` or, with every digit, a `string`. Dates are a `string`: see `time.read`. So is a `BLOB`, with its bytes as they are. A column that can be null needs a type like `string?`, and `none` as a value is written as null.
- A value inside the text of a statement, `"... where id = {id}"`, is refused. That is how strangers get to write statements of their own.
- A statement is a [`mysql.Sql`](#statements-in-parts) and no `string`, also in a variable or as the parameter of a function. When it is put together while running, the number of `?` is only checked then.
- MySQL has 30 seconds for the first row, and then for each one. After that the connection is closed with a mistake.
- A wrong statement is not a failure to handle. It ends the request with the status 500 and says why, with the line. In [`async.attempt`](#work-that-may-make-a-mistake) the `message` has what MySQL said.
- A field cannot start with a capital, and a column can. Give it another name in the statement: `select Name as name from countries`. What `show ...` gives has names that cannot be changed, so ask `information_schema` for the same.
- A `?` that goes into a function of MySQL that wants JSON, as in `json_valid(?)`, is made JSON before the function sees it. So a broken text is a mistake of the statement, with the status 500. Write `json_valid(cast(? as char))`, or ask [`json.valid`](#json) without the database.

### A database that is not there

A database that cannot be reached, closes the connection, does not answer in time or has no room for one more is no failure to handle either, and so is one whose connections all stay busy for 10 seconds. But nothing is wrong with the program, so the client gets the status 503 with `Retry-After: 5`, and not 500. The log says why, with the line. A wrong password, a user or a database that does not exist, and an address where something else answers are mistakes of who has set it up: they get a 500, as a wrong statement does.

Who wants to say something else handles it once, around the work, or in the `problem` of the [settings](#settings), which gets the 503 as well. In `async.attempt` the `cause` tells the two apart:

```pep server
fn work(request: http.Request): http.Response {
    let count: int = mysql.one("select count(*) from products") catch { mysql.NoRow -> 0 }
    http.text("{count} products")
}

fn handle(request: http.Request): http.Response {
    match async.attempt(fn() { work(request) }) {
        Done { value } -> value
        Mistake { cause, message, line } -> {
            program.warn("line {line}: {message}")
            if cause == async.Cause.Unavailable {
                http.Response { status: 503, body: "We are back in a minute." }
            } else {
                http.Response { status: 500, body: "Something is broken here." }
            }
        }
    }
}

mysql.use("mysql://user:password@127.0.0.1:3306/shop")
http.serve("127.0.0.1:8080", handle)?
```

An `insert` that got no answer may have happened all the same.

### Connections

While a request waits for the database, others go on. Each worker opens up to 10 connections, when it needs them, and keeps them. The second value of `mysql.use` is another number, from 1 to 1000:

```pep server
mysql.use("mysql://user:password@127.0.0.1:3306/shop", 4)
let all = mysql.connections()
print("{all.busy} of {all.open} are busy, and there can be {all.most}")
```

- MySQL has to have room for as many as all workers together can open, 151 if you have not set its `max_connections`. When a [new version](#running-it-for-real) takes over, there are twice as many workers for a moment.
- When all are busy, a request waits for the next one, up to 10 seconds. One that asks in the function of a [`mysql.each`](#large-results) needs two, so with 1 it would wait in vain.
- `mysql.connections()` tells what this worker has now: `open`, `busy`, which are those that a request or a piece of work has, and `most`. Others have their own.
- A connection goes from one request to the next, and nothing that a request set on it goes along: after a `set`, a temporary table, a `get_lock`, a `use`, a `call` or anything else that can leave something there, the connection is closed at the end of the request, and an open transaction is rolled back. The next request opens a new one, which takes a moment, so keep such things out of requests that have to be fast. Until its end the request keeps that connection, also while it waits for pieces.
- A connection has no TLS, so the network up to the database has to be trusted.

### Many rows

A list of rows goes in with one statement. Its `?` stands right behind `values`, without parentheses:

```pep server
struct Customer { id: int = 0, name: string, email: string, tags: list<string> = [] }

fn save(customers: list<Customer>): int fails mysql.Duplicate {
    let done = mysql.run("insert into customers (name, email, tags) values ?", customers)?
    done.changed
}

fn count(words: list<string>, now: int) {
    mysql.run("""
        insert into words (word, seen, times) values ? as new
        on duplicate key update times = words.times + new.times, seen = ?
        """, words.map(fn(word): list<mysql.Value> { [word, now, 1] }), now) catch { mysql.Duplicate -> {} }
}

mysql.use("mysql://user:password@127.0.0.1:3306/shop")
print(save([Customer { name: "Ada", email: "ada@example.org" }, Customer { name: "Bob", email: "bob@example.org" }])?)
```

- With a list of structs each column gets the field with its name. So the columns are written, each needs a field, and a field without a column, as `id` here, is not stored. The compiler says when a column has none.
- A row can also be a list, with a value for each column in their order: a `list<list<string>>`, a `list<list<mysql.Value>>`, or right there as in `[["Ada", 5], ["Bob", 7]]`. With a single column a `list<string>` will do.
- `replace into` and `insert ignore` work as well, and so does what stands behind the rows, with values of its own.
- The list can have any length, and an empty one does nothing. More than 1000 rows, or more than about 1 MB, go in several statements, which are still all or nothing: after a `mysql.Duplicate` none of the rows is there. In a transaction that is open only they are taken back. Without one they get one of their own.
- `changed` counts all rows as MySQL does, where one that `on duplicate key update` has changed is 2. `id` is the number of the first new row.
- What a row gets from MySQL itself, as with `now()`, cannot stand in `values ?`. Give the value, or let the column have a default.

### Large results

`mysql.query` has all rows in memory. `mysql.each` reads them one by one as they come, and calls a function with each. So a result of any size needs the memory of one row:

```pep server
struct Check { id: int, time: int, status: int }
error Enough

fn export(service: int, path: string): int fails file.Problem {
    let out = file.create(path)?
    let count = mysql.each("select id, time, status from checks where service = ? order by id", service, fn(row: Check) {
        file.put(out, csv.line([time.iso(row.time), "{row.status}"]) + "\n")?
    })?
    file.finish(out)?
    count
}

fn history(service: int): http.Response {
    http.stream(["Content-Type": "text/csv"], fn(send) {
        send("time,status\n")
        mysql.each("select id, time, status from checks where service = ? order by id", service, fn(row: Check) {
            send(csv.line([time.iso(row.time), "{row.status}"]) + "\n")
        })
    })
}

fn firstBad(service: int) {
    mysql.each("select id, time, status from checks where service = ? order by id", service, fn(row: Check) {
        if row.status >= 500 {
            print(time.text(row.time))
            fail Enough
        }
    }) catch { Enough -> {} }
}

mysql.use("mysql://user:password@127.0.0.1:3306/shop")
print(export(5, "/tmp/checks.csv")?)
firstBad(5)
```

- The function comes last, after the values. What a row becomes stands at its parameter: a struct or one value, as for `mysql.query`. The call gives how many rows there were.
- In [`http.stream`](#answers-piece-by-piece) the rows go to the client as they come, as in `history`. While that is slow, so is the reading, and the connection is not free for others: a worker can have as many of these at the same time as it has [connections](#connections), which is 10. The way with a `limit` for each page, as shown there, keeps none.
- **It ends early when the function fails**, and fails with the same. For who only wants no more rows that is an error of its own, as `Enough` here. The function gives nothing back. As it has [copies](#functions-that-remember) of its variables, a sum is better made by MySQL: `select sum(...)`.
- **The connection is busy** until the last row was read. What the function asks goes over another connection of the worker, so it does not see what was set on this one, and each such request needs two of the 10. What a transaction there has not committed at the end of the function is rolled back.
- **In a transaction** `mysql.each` works, and sees what that has changed. But there is only one connection, so a statement in the function is a mistake. Put it into the first one with a `join`, or read the rows with `mysql.query`.
- MySQL waits as long as the function works with a row, and ends the connection when nothing was read for 60 seconds (`net_write_timeout`). Then it is a mistake.
- After a failure in a script or a transaction all other rows are still read, and thrown away, as the connection stays. When that takes 30 seconds, it is a mistake. So give a `limit` where you know one.

### Transactions

What is done in `mysql.transaction` happens as a whole or not at all. When its function comes to its end, that is kept. When it fails, all is taken back, and the failure goes on to whoever called:

```pep server
error OutOfStock { left: int }

fn order(product: int, count: int): int fails OutOfStock, mysql.NoRow, mysql.Duplicate {
    mysql.transaction(fn() {
        let stock: int = mysql.one("select stock from products where id = ? for update", product)?
        if stock < count { fail OutOfStock { left: stock } }
        mysql.run("update products set stock = stock - ? where id = ?", count, product)?
        mysql.run("insert into orders (product, amount) values (?, ?)", product, count)?.id
    })?
}

fn answer(product: int, count: int): http.Response {
    let id = order(product, count) catch {
        OutOfStock { left } -> return http.Response { status: 409, body: "Only {left} left" }
        mysql.NoRow -> return http.Response { status: 404, body: "There is no such product" }
        mysql.Duplicate -> return http.Response { status: 409, body: "This order is there already" }
    }
    http.Response { status: 201, body: "{id}" }
}

mysql.use("mysql://user:password@127.0.0.1:3306/shop")
print(answer(5, 2).status)
```

- `for update` makes other requests wait for this row until the end, so that no two of them sell the last one.
- **After a deadlock it begins again.** When two transactions wait for each other, MySQL ends one of them. Then all of that one is taken back and the function runs once more, from its first line, after a few milliseconds. So it does when a row was not free in time (`innodb_lock_wait_timeout`, 50 seconds if you have not set it). It is begun three times at most, or as often as the second value says: `mysql.transaction(fn() { ... }, 10)`. After the last one it is a mistake: the status 500, with the line of the statement. What the database did is taken back, and nothing else: a `defer` does not run when the function begins again, so a file that it opened stays open until the request is over, and a `file.lock` that it took is still held, which makes the second `file.lock` a mistake. Take a lock and open files before the transaction.
- **A statement alone, outside of any transaction,** is sent again for the same two reasons, three times at most, as MySQL has taken back all of it. So is a long list for `values ?` as a whole. Not a `call`, as a procedure may have kept its first half, and `mysql.each` only while its function has had no row.
- The third value is how much it sees of what others do meanwhile, for each time that it is begun: `mysql.transaction(fn() { ... }, 3, mysql.Level.ReadCommitted)`. There are `ReadUncommitted`, `ReadCommitted`, `RepeatableRead` and `Serializable`. Without it counts what the connection has, which is `RepeatableRead` unless somebody has changed that. A `set transaction isolation level ...` before it is only for the first time.
- **So everything in the function can happen more than once**, and only what it does in this database is taken back. Do nothing else in there: no mail, no call to a service, no file, no `shared.add`. Give back what is needed for that, and do it after the transaction.
- It gives what the function gives, or `true` when that is nothing. A `return` in it leaves only the function, and what was done so far is kept. A mistake in the function takes all back, and is one of the request as always.
- The function is a [piece of work](#work-that-runs-at-once), on the connection of the caller: what was set there before counts in it too. It has copies of its variables, so what it finds out is what it gives back. Pieces that it starts itself, with `async.start` or `async.map`, have connections of their own and are not in the transaction.
- `commit`, `rollback` and `start transaction` in it are mistakes, and so are statements with which MySQL ends a transaction, such as `create table`. `savepoint` works.

**One inside another is a part of it.** So a function that has to store two things together says so with `mysql.transaction`, and does not have to know whether whoever calls it has begun one:

```pep server
error Full

fn note(text: string) fails mysql.Duplicate {
    mysql.run("insert into notes (text) values (?)", text)?
}

fn book(seat: int, name: string) fails Full, mysql.Duplicate {
    mysql.transaction(fn() {
        note("{name} wants {seat}")?
        let left: int = mysql.one("select count(*) from seats where id = ? and name is null for update", seat) catch { _ -> 0 }
        if left == 0 { fail Full }
        mysql.run("update seats set name = ? where id = ?", name, seat)?
    })?
}

fn bookBoth(name: string): string fails mysql.Duplicate {
    mysql.transaction(fn() {
        note("{name} is here")?
        book(1, name) catch { Full -> return "nothing", mysql.Duplicate -> return "nothing" }
        book(2, name) catch { Full -> return "only one", mysql.Duplicate -> return "only one" }
        "both"
    })?
}

mysql.use("mysql://user:password@127.0.0.1:3306/shop")
print(bookBoth("Ada")?)
```

- When the inner one fails, what it did itself is taken back, with a `savepoint`, and the failure goes on. Who catches that goes on with the outer one, and all else that was done stays: in the example the note that Ada is here, and the first seat. Who passes it on lets the outer one fail, which takes back everything.
- Nothing is kept for good before the end of the outer one.
- After a deadlock the outer one begins again, from its first line. The `tries` of an inner one mean nothing, and another level than that of the outer one is a mistake.
- After a `start transaction` it is a part of that in the same way. There a deadlock is a mistake, as nobody can begin it again.
- `mysql.inTransaction()` says whether one is open. In a piece of `async.start` it is `false`, as that has a connection of its own.

**An [`async.attempt`](#work-that-may-make-a-mistake) in it is a part of it too**, and a mistake takes back what the attempt did, as a failure does with an inner `mysql.transaction`:

```pep server
fn count(day: string) { mysql.run("insert into days (day, visits) values (?, 1) on duplicate key update visits = visits + 1", day) catch { _ -> {} } }

mysql.use("mysql://user:password@127.0.0.1:3306/shop")
mysql.transaction(fn() {
    count("2026-12-27")
    let outcome = async.attempt(fn() {
        count("all")
        print(1 / [0][0])
    })
    match outcome { Done -> {}, Mistake { message } -> count("wrong") }
})
// "2026-12-27" and "wrong" are counted, and "all" is not.
```

A failure that comes out of the attempt takes back nothing by itself, as that of any other function. Who wants that puts a `mysql.transaction` in it. After a deadlock in the attempt all begins again, from the first line of the outer one. When the attempt has ended the transaction, as with `create table` or a lost connection, that is a mistake of the outer one as well, which cannot go on.

Without the function, `mysql.run("start transaction")` begins one and `mysql.run("commit")` keeps what it did, with a [`defer`](#cleaning-up) for all other ways out. A deadlock is a mistake there. What a request does not end is rolled back when it is over, also after a mistake. A script and a test have one connection for all they do, so there a forgotten `rollback` takes what comes next into the same transaction.

### Statements in parts

A statement has the type `mysql.Sql`, and only what the source says can be one: a text that is written, or parts that are a `mysql.Sql` themselves, with `+`, `+=`, in the braces of a text, or with `join`. A `string` never becomes one, whatever functions it goes through. So say the type where a part gets its first text, as `let mut where = "id > ?"` is a `string`:

```pep server
fn find(sort: string, most: int?): list<string> {
    let mut where: mysql.Sql = "id > 0"
    let mut values: list<mysql.Value> = []
    if let price = most {
        where += " and price <= ?"
        values.push(price)
    }
    let order: mysql.Sql = match sort { "new" -> "id desc", _ -> "name" }
    mysql.query("select name from products where {where} order by {order}", values)
}

mysql.use("mysql://user:password@127.0.0.1:3306/shop")
print(find("new", 100).len)
```

- `match` is how a client chooses what cannot be a `?`, such as the column to sort by: it picks one of your texts.
- A `mysql.Sql` can be all that other values can: a parameter with a default, a result, a field, an item of a `list<mysql.Sql>`. With `conditions.join(" and ")` such a list is a `mysql.Sql` again. A `const` with a text can go into a statement too.
- `print(where)` and `"{where}"` give its text. It has no methods of its own, and it is not for JSON, a column or a `mysql.Value`.
- `mysql.raw(text)` makes a `mysql.Sql` of any `string`, for a statement from a file or the name of a table from a setting. Pep checks nothing of it: whoever writes `mysql.raw` answers for what is in the text, so never give it what a client sent.

### Values that are chosen

A `mysql.Value` is made by itself of an `int`, a `float`, a `bool`, a `string`, an enum, one of these that may be missing, or a list of these. A `list<mysql.Value>` after a statement stands for all that is in it, also between other values:

```pep server
struct Paged<T> { items: list<T>, total: int }

// The values are those of the `?` in `sql`, in the same order.
fn paged<T>(sql: mysql.Sql, values: list<mysql.Value>, size: int, offset: int): Paged<T> fails mysql.NoRow {
    let total: int = mysql.one("select count(*) from (" + sql + ") as counted", values)?
    Paged { items: mysql.query(sql + " limit ? offset ?", values, size, offset), total }
}

fn search(most: int?, names: list<string>): Paged<string> fails mysql.NoRow {
    let mut where: mysql.Sql = "id > ?"
    let mut values: list<mysql.Value> = [0]
    if let price = most {
        where += " and price <= ?"
        values.push(price)
    }
    if names.len > 0 {
        where += " and name in (?)"
        values.push(names)
    }
    paged("select name from products where " + where, values, 20, 0)?
}

mysql.use("mysql://user:password@127.0.0.1:3306/shop")
print(search(100, ["crab", "shrimp"])?.total)
```

In JSON such a value is the value itself, so a `list<mysql.Value>` can be a part of a struct that is written and read again, such as the place where a page ended or what a job needs:

```pep
struct Cursor { sort: string, after: list<mysql.Value> }

let text = json.write(Cursor { sort: "price", after: [9.0, "crab", 5, none] })
print(text)                                     // -> {"sort":"price","after":[9.0,"crab",5,null]}
let cursor: Cursor = json.read(text)?
print(cursor.after == [9.0, "crab", 5, none])   // -> true
```

A number with a point or an exponent is a `float` there, and any other an `int`. Only an empty list has nothing that says its type, and becomes one of `int`, which is the same for MySQL.

**Look at what a client sent before it goes into a statement.** `[[1, 2]]` is read as well, as a value that is a list, `Ints`, `Floats`, `Bools` or `Texts`. That is right for `in (?)`, and a mistake for `id > ?`. So where one value is wanted, ask first:

```pep
fn isOne(value: mysql.Value): bool {
    match value { Ints | Floats | Bools | Texts -> false, _ -> true }
}

let sent: list<mysql.Value> = json.read("[5, [1, 2]]")?
print(sent.map(fn(value) { "{isOne(value)}" }).join(" "))     // -> true false
```

A struct or a map goes in with `json.write`, and a `list<int>` becomes a list of values, each for a `?` of its own, with `ids.map(fn(id): mysql.Value { id })`. For `in (?)` push the plain list, as above.

## Processes

One process runs for each processor that the program may use, and requests share nothing but the database and [`shared`](#what-all-workers-share). How to say another number, and what to put in front, is under [running it for real](#running-it-for-real).

## Mistakes while running

These are not failures, and there is no `catch` for them. A result that does not fit in an `int`, a division by zero, also by `0.0`, a shift by more than 63, a place that is not in a list, calls that go too deep, and values with hundreds of thousands of others inside each other stop the program with the line and exit status 1. In a request they stop only that, and in [`async.attempt`](#work-that-may-make-a-mistake) only the work, and are a value.

So does what a function of the library cannot do, such as `crypto.random(6, 1)`. The line is then that of your call.

### Mistakes of your own

`program.mistake` makes one with your own words. It is for what nobody who calls the function could handle: a setting that cannot be right, a table that is not there, a service that every request needs. What a caller may want to answer for, such as a wrong password, is an [`error`](#failures).

```pep
fn connect(address: string): string {
    if !address.startsWith("queue://") { program.mistake("`{address}` is no address of a queue. Write it like queue://127.0.0.1:4000") }
    if address.endsWith(":0") { program.mistake("The queue at {address} does not answer.", async.Cause.Unavailable) }
    "connected"
}

for address in ["queue://a:4000", "http://a", "queue://a:0"] {
    match async.attempt(fn() { connect(address) }) {
        Done { value } -> print(value)
        Mistake { message, line, cause } -> print("line {line}, {cause}: {message}")
    }
}
// -> connected
// -> line 2, Wrong: `http://a` is no address of a queue. Write it like queue://127.0.0.1:4000
// -> line 3, Unavailable: The queue at queue://a:0 does not answer.
```

- It does all that any other mistake does: it ends a script with the message on standard error and the status 1, a test, a request, or [the work of an `async.attempt`](#work-that-may-make-a-mistake), and `async.passOn` hands it on. No `defer` runs.
- It [does not come back](#functions-that-do-not-come-back), so it can stand after a `??`, in an arm of a `match` or a `catch`, and at the end of a function that gives something.
- **The line is that of the `program.mistake`**, also when that is in a package. So say in the message what helps who reads it: what the function was given, and what to write instead.
- The second value is the cause, and `async.Cause.Wrong` when it is left out: a request gets the status 500. With **`async.Cause.Unavailable`**, for what is only not there now, it gets the 503 with `Retry-After: 5` that a [database that is not there](#a-database-that-is-not-there) gives. The client never sees the message, which is in the log and in `http.mistake()`.
- `async.Cause.TimeOver` is refused: it says that the time of an `async.attempt` was over, and only that can know it.
- `http.mistake()` and `async.attempt` have the first 4 KB of a long message.

## Pep does not have

What people reach for who know other languages, and what to write instead:

- **Methods on your own types.** A function takes the value: `fn total(cart: Cart): int`, and `total(cart)`. Also no classes, no inheritance and no interfaces: use an `enum`, or a field with a function in it.
- **Asking for more of a `T`**, as with traits and `where`. Take [a function](#types-for-any-type) that does what is needed.
- **Names for the values of a call.** Take a struct, whose fields have names and can have defaults.
- **A pattern for a struct or for what may be missing, or that names the whole value**, such as `n if n > 3 ->`. Use the fields, `if let` or `??`, and `_ if n > 3 ->`.
- **Two values from one function.** Give a struct, or a list.
- **Variables that all functions see.** What never changes is a [`const`](#constants), and what the program says once while it runs goes into [`program.keep`](#what-the-whole-program-needs).
- **`null`, exceptions, `try`, `finally` and `throw`.** See [missing values](#missing-values), [failures](#failures), [mistakes of your own](#mistakes-of-your-own) and [`defer`](#cleaning-up).
- **`? :`, `++`, `;`, `/* */`, `while let` and `0..=3`.** Write an `if` with a value, `i += 1`, nothing, `//`, `?? break` and `0..4`.
- **`...` anywhere but in a struct.** Lists are joined with `+` and maps with `merged`. An enum is not made from another one.
- **`async` and `await` before a function or a call, and threads.** Any function can wait, and other requests go on meanwhile. For two things at once in one request there is [`async.start`](#work-that-runs-at-once). It has no way to stop a piece, to take the first of several or to give one a time limit.
- **Timers and work after the answer.** `time.sleep` waits in the middle of a request. What has to happen every minute or later is another program, started by cron or with a [loop](#a-script-that-runs-until-it-is-told-to-stop) and `time.sleep` in it, that finds in the database what there is to do.
- **A TURN server for browsers.** [Sockets that a worker opens](#sockets-that-a-worker-opens) do the relaying, but `crypto` has no HMAC-SHA1, MD5 and CRC-32, with which a browser signs its messages. STUN needs none of them.
- **HTTP/2 and HTTPS in the server.** A proxy in front speaks them.
- **A handler that starts before the body of its request is there.** A large one is [in a file](#large-bodies) by then, and what is too much is refused while it comes in.
- **JSON without a type.** `json.valid` says whether a text is any. To look into it, write a struct with the fields that you need, or a `map`. What is only passed on is a [`json.Raw`](#parts-that-stay-as-they-are).
- **Pictures**, such as their size. Pep has only their bytes: `byteAt` and `slice`.
- **Regular expressions.** Use `split`, `indexOf`, `slice` and `match` on a list.
- **An ORM and migrations.** Write the SQL.
- **A `catch` for a lost database.** It ends the request with the [status 503](#a-database-that-is-not-there), so whoever asks has to ask again. A script goes on with [`async.attempt`](#work-that-may-make-a-mistake). After a deadlock [`mysql.transaction`](#transactions) begins again.
