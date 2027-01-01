# Changes

Versions are tags of this repository. To use one: `git clone --branch v0.2.4 --depth 1 https://github.com/crabphp/pep`, and `bin/pep --version` says which it is. Fixes come as v0.2.1, v0.2.2 and so on.

## v0.3.7, not yet released

### What a program has to change

- **`http.serve`, `net.serve` and all other servers print no `Listening on ...` any more when they have a `ready` function.** That gets the address, and prints what it likes. Without `ready` the line is as before.

### New

- **The end of a socket from `net.startDatagrams`** is told to a function, the last value of it, with the name and why: its time was over, it was closed or the server stops. So what was counted for a socket is given back in one place. `net.names()` lists those that a worker has.
- **A datagram that nobody may cut in parts**: `net.sendTo(socket, address, port, bytes, "", true)` fails with `Size` when it is too large for the way.
- **What did not arrive**: `net.hearUndelivered(socket, work)` hears what the network says about the datagrams of a socket from `net.startDatagrams`.
- The guide lists [every line that a server writes by itself](docs/guide.md#what-the-server-writes-by-itself), and how to switch it off.

## v0.3.6, 2027-01-01

### New

- **A program can open a WebSocket**: `http.openSocket(http.Call { url: "wss://..." })` gives an `http.Socket`, on which `http.sendText`, `http.sendBytes`, `http.receive` and `http.closeSocket` work as in a server. So a test talks to a WebSocket of its own server with `http.start`. It goes over TLS with the same look at the certificate as `http.send`, and belongs to the request or script that opened it.

### Fixed

- **What a WebSocket client had said before it left was lost** when `http.socket` was just sending, or did not receive at that moment. `http.receive` gives it now, in its order, and then `Closed` with the code of the client.
- **A server that sends messages of TLS without end, and no data**, fails the call after 32 of them in a row, in `http.send`, `http.open` and `net.secure` too. It could keep the worker from all others until the time of the call was over, or until its memory was full.

## v0.3.5, 2027-01-01

### New

- **`crypto.oldMd5(text)`, `crypto.oldHmacSha1(text, key)` and `crypto.crc32(text)`** for protocols that cannot change, such as STUN and TURN: the key of a user, MESSAGE-INTEGRITY and FINGERPRINT. Nothing new should be built on MD5 or SHA-1, which is why they are called old.

## v0.3.4, 2027-01-01

### New

- **Datagrams of UDP**: `net.bind`, `net.sendTo` and `net.receive`, with IPv4 and IPv6, up to the largest there can be, waiting as all else does. An answer leaves from the address of this machine that was asked.
- **A server for datagrams**: `net.serveDatagrams(address, work)` calls `work` with each, with a socket for each worker, and `net.datagramListener` is the same as one of the listeners of `program.serve`. The guide has a whole STUN server.
- **Sockets that live as long as the worker**: `net.startDatagrams` opens one whose datagrams go to a function, for a relay such as TURN. It has a time that `net.keepFor` makes longer, and `net.named` finds it again. How many a worker has is limited.
- **Numbers in protocols**: `text.bigEndianAt(place, width)`, `number.bigEndian(width)` and `text.xor(other)`. `net.addressBytes` and `net.addressText` do the same for addresses.

### Fixed

- A program that names `net.serve` and also runs `http.serve` or `http.start` could write beyond a table when more than 4,096 requests waited in one worker.

## v0.3.3, 2027-01-01

### New

- **A server for any protocol over TCP**: `net.serve(address, work, settings)` takes connections and calls `work` with each. It is a `net.Connection`, so `net.readLine`, `net.read` and `net.write` work on it as on one from `net.connect`, and others go on while one waits. `net.Settings` has the time for each call and the most connections of a worker, addresses can be IPv6, and stopping, new versions and killed workers go as with `http.serve`.
- **Several listeners in one program**: `program.serve([http.listener(...), net.listener(...)])` serves all of them with the same workers, one reload and one stop. What is about the whole program is in `program.Serving`.
- **One piece of work can read from a `net.Connection` while another one writes to it**, unless it goes over TLS. Before, that was a mistake.
- `net.finish(connection)` says that nothing more comes from this side, and `net.peer(connection)` who is at the other end.

### Fixed

- **A loop that calls `net.connect`, or goes on after a connection has broken**, no longer keeps all others of its worker waiting.

## v0.3.2, 2027-01-01

### New

- **`file.embedded("pages/hello.html")`** is what is in a file of the project, read when the program is built: a page, a script for the browser, SQL. The path is from the folder of the file that says it, also in a package, which can take along only its own files. So a program with its pages is still one file.

## v0.3.1, 2027-01-01

### New

- **Messages for many, across all workers**: `shared.post(channel, text)` adds a text to a channel and gives its id, and `shared.posts(channel, after)` gives what came after an id. `shared.wait` and `http.receive` wake for a channel as for a number, so a chat or a game needs no database for each message. The newest posts stay as long as there is room in `shared`, and `shared.posted(channel)` is the id of the newest one.

### Fixed

- **A slow WebSocket client was closed with 1006 although it was there**, when the last of a large message had reached it just before the time to answer a ping or a close was over. It gets that time anew now whenever it has taken more of what was sent before the ping.
- **A process that is killed right after it has changed a number in `shared`** no longer keeps the next change from waking those who wait for it.

## v0.3.0, 2027-01-01

### New

- **WebSockets in the server**: `http.socket(request, work, settings)` makes one of a request, and in its function `http.receive`, `http.sendText`, `http.sendBytes` and `http.closeSocket` talk to the client. `http.receive` also comes back when a number in `shared` has changed, in any worker, so one message reaches all sockets. Pings, parts, limits, a slow client and the close are done by the library, and a server that stops or gets a new version closes them with 1001.

## v0.2.8, 2026-12-31

### Fixed

- **`pep add` and `pep install` take what a package needs at the commits of the `pep.lock` that the package brings**, and no longer whatever its tag or `HEAD` leads to today. So an app gets what the package was tested with. What the `pep.json` of the app names itself still counts first, and a lock file of a package that names a commit with other files is refused.

## v0.2.7, 2026-12-31

### Fixed

- **A server that ends at TLS 1.2 is told in the same clear words** by `http.send` and `net.secure`, whether it answers with an alert or with a hello of TLS 1.2: "The server only speaks TLS 1.2 or older, which Pep does not: it needs TLS 1.3".

## v0.2.6, 2026-12-31

### New

- **`net`: a connection of TCP that the program speaks on itself**, for mail servers, Redis and all that is not HTTP: `net.connect(host, port)`, `net.write`, `net.readLine`, `net.read`, `net.close`, and `net.secure(connection, host)` for TLS, from the start or after `STARTTLS`. It waits as `http.send` does, with the same TLS and the same look at the certificate. A connection belongs to the request that opened it and is closed with it.

## v0.2.5, 2026-12-31

### What a program has to change

- Nothing in one without the package `sqlite`, and versions of that up to v0.22.0 work as before. With `sqlite` v0.23.0, which needs this version:
  - `sqlite.transaction(db, ...)` inside of another one, with the handle of the database, is a part of that. It was `Busy`.
  - A struct with a field that the result has no column for is a `sqlite.Problem` with the code 20, where it was a mistake without a line. So a `catch` that takes every failure takes this one too.

### New

- **`program.keep(name, text)` and `program.kept(name)`**: what a program says once and any function of any file reads later, also one of a package. Kept before `http.serve` it is in every worker, kept in a request only in the worker that answered it.
- **`program.mistake(message, cause)`** makes a mistake with words of one's own, for programs and packages. With `async.Cause.Unavailable` a server answers 503 with `Retry-After: 5`, as it does when the database is not there.
- **Inside of `sqlite.transaction` the handle of the database means the transaction**, for the piece of work that has begun it and for nobody else, as with `mysql.transaction`. So a function that stores something no longer has to be handed `tx`. `sqlite.inTransaction(db)` says whether one is open.
- **`sqlite.one` and `sqlite.query` read an `int`, a `float`, a `string`, a `bool` and an enum** too, also with a `?`, and lists, maps, structs and `json.Raw` in a row from JSON. What a row cannot become is refused with the line of the call, in words about SQLite.

### Fixed

- **A transaction of SQLite stayed open for good** when the time of an `async.attempt` around it was over while it waited, or when another piece of its caller made a mistake: every later statement of that worker was `Busy`. The end of the piece takes it back now. (With `sqlite` v0.23.0.)

## v0.2.4, 2026-12-31

### What a program has to change

- **Rows with `values` and `?` in two different texts are refused** by the compiler (`head + " ?"`): MySQL got the `?` itself and answered with a syntax error. Write `values ?` in one piece, also in a statement that is put together while the program runs.

### New

- **An answer to a call with the method `HEAD` keeps its `Content-Length`** in `headers`, so the size of a file in an object store can be read without fetching it.

## v0.2.3, 2026-12-31

### New

- **`program.start` on ARM**, with all that belongs to it, as on x86-64.

## v0.2.2, 2026-12-31

### New

- **The door for the SQLite package** is in the compiler: a program that uses the package `sqlite` gets SQLite inside its one file, with no library to install. On ARM it needs the package from v0.22.0 on; a build with an older one says so.

## v0.2.1, 2026-12-31

### What a program has to change

- **A `match` on `async.Cause` needs an arm for `TimeOver`**, or a `_`. The message says so.

### New

- **A time limit for work:** `async.wait(piece, seconds)` goes on without the piece when it is not done by then, and gives `none`. `async.attempt(work, seconds)` ends the work where it waits when the time is over: a `Mistake` whose `cause` is `async.Cause.TimeOver`, and all that the work held is given back.
- **A program beside this one:** `program.start` starts it, `program.nextLine`, `program.output` and `program.errors` read what it writes while it runs, `program.signal`, `program.stop` and `program.kill` end it, `program.wait` waits with a limit. No child is left behind when the script or the server ends. At most 100 run at once for each script and each worker. On x86-64 only so far: `pep build --target arm64` refuses a program that uses it.
- **ARM:** kernels with 39 address bits (Raspberry Pi) run Pep programs; memory barriers only where memory is shared, which made the request benchmark on an ARM server about three times as fast.

### Not in it yet

- `program.start` on ARM (it comes with v0.2.3).
- The SQLite package (its door comes with v0.2.2).

## v0.2.0, 2026-12-30

A language a real service can run on. Licence: MIT.

### What a program has to change

- **`var` is `let mut`.** `var` is refused with what to write. `php tools/let-mut.php <folder>` rewrites older programs.
- **`time.local` and the functions on it can fail with `time.NoMoment`**, which a `fails` or a `catch` beside `time.NoZone` has to name.
- **A flag with a value is not set.** `--verbose=false` for a `bool` was a problem and set the flag all the same. Now it is a problem, and the flag is what it is when left out.
- **A line of CSV into `Order?` is refused** by the compiler (it stopped with an error of its own before). Read an `Order` and give `none` in the `catch`.
- **`float.format` rounds numbers from 2^52 on as they are**, where it gave a wrong last digit before.
- `http.static` answers a path of 4096 bytes or more with nothing, also where Linux has no `openat2`.

### New

- **Linux on ARM (aarch64):** `pep build --target arm64`. The whole suite passes on a real machine; see [docs/arm.md](docs/arm.md) for what is left.
- **Time zones** from the zone files of the system: `time.offset`, `time.local`, `time.fromLocal`, with the doubled and the missing hour told as `Twice` and `Never`.
- **`pep --version`**, and the reference (`pep guide reference`) says which Pep it is of.
- **`http.static` under the hardening of systemd** (`RestrictSUIDSGID` and filters that know no `openat2`): the path is walked part by part, with the same answers.
- Packages from git repositories (`pep add`, `install`, `update`, `remove`, `verify`), tests side by side, `shared` memory between workers, `file.lock` and `file.replace`.

### Reliability

23 review rounds on the compiler, the memory rules, files, the server and the MySQL client since v0.1, each fix with a test that fails without it. Among them: wrong answers of the optimizer, a `??` block that changes what its statement reads, memory that library functions kept for each call, connections to the database that had ended, a shared file whose maker was killed, and locks of files after their file was gone.

## v0.1

The language, failures, JSON, a web server, tasks that wait, MySQL, and `pep test`. See [docs/plan.md](docs/plan.md).
