# Architecture

```
source -> tokens -> tree -> types -> IR -> memory -> machine code -> ELF
```

| Stage | Takes | Gives |
| --- | --- | --- |
| Lexer | text | tokens, each with its line and column |
| Parser | tokens | a syntax tree |
| Type checker | tree | the tree with a type on every expression, or errors |
| Lowering | typed tree | IR: simple steps, in blocks, per function |
| Memory pass | IR | the IR with every copy and free in it |
| Code generator | IR | x86-64 machine code |
| ELF writer | machine code | a program Linux can run |

A program of more than one file becomes one tree. `Program` reads each file once, finds what it declares from the tokens, and gives everything a name that no other file has: `User` in the third file is `2.User`, and so is `users.User` where another file uses it. The stages after the parser know nothing of files. Messages turn those names back into the words of the file they are about. A program of one file skips all of this.

Constants are gone before the checker looks at the program: `Constants` works out the value of each `const` and puts it into the tree where its name stands, as a number, a text or a `bool` that is written there. A text with such a value in it becomes one text.

**Something with a `T`** is gone after the checker. `GenericChecker`, which only a program with one loads, looks at each once with a `T` that is like no other type. For each use `Generics::solve` works out the types, and the checker goes through a copy of the tree with them, as each expression has one type. The copy is called after its types: `first<list<int>>` for a function, `Page<2.User>` for a struct. No name in a source has a `<` and no two types have the same name, so no two copies have, nor what the runtime writes for them. The stages after that see more functions and structs, and nothing new. A copy exists when something that is checked uses it, and like all functions it is only in the program when something reaches it.

An `E` after `fails` goes the same way: `Type::failures` makes one object for each set of errors, which takes the place of the `E` in the copy. A function without a name that is given for a `fails E` is checked with the error `?` in the type that is wanted, and what it lets out is collected in `Checker::$found`. Where the set is empty the copy still has a `?` or a `catch` in its tree. The checker lets it pass there, as it has looked at the function for any `E` before, and the lowering makes a plain call of it, since a function that cannot fail may leave nothing in the word for failures.

A program with one struct and two functions, each for five types, is 8,790 bytes, and 9,125 with everything written out by hand. `pep build` took 47.9 ms for it, and 46.3 written out.

Each stage only knows the one before it. The memory pass works on the IR because every way out of a scope is visible there, including the hidden ones in `?`. The IR is the border: everything above it is the same for every CPU, and everything below knows nothing about Pep's syntax. ARM is a second code generator, not a second compiler.

The memory pass is a stage of its own so that it can be read, tested and switched to "copy everything" alone.

## The IR

It is made of blocks. Each ends by going to another block, returning, failing or stopping, or with a call of `program.exit`, after which there is nothing. A step names its type and its place in the source. Copies, frees and scratch boundaries are steps of their own, and so are the checks for overflow and division by zero: x86-64 stops by itself on a bad division, ARM does not. Sizes and offsets stay out of it.

## The standard library

It is Pep, in `src/std`, and a program gets the parts whose names it uses, such as `http`. Like the runtime it may use the raw operations; functions that do have names with `@`. Names like `http.serve` are one name to the compiler.

**JSON** is written by the compiler for each type that a program uses, in `Runtime`: one function that writes a struct straight into a text, and one that reads it. Nothing looks at types while running. `json.readAll` has a reader of its own for each type, which puts something in the place of what does not fit; it is in `fields.pep` and only comes along when a program names it. In a program with `json.Mode` the readers of structs also ask, for a name that they do not know, whether this text is read strictly. A `json.Raw` is a copy of the bytes between where a value starts and where it ends.

**Options and CSV.** `program.options` is in `options.pep`, and `csv.read` in `csv.pep`. The compiler gives them the fields of the struct as a text, `@fields_of`, and `@read_texts` makes the struct out of a text, or a list of them, for each field. That is the second half of what reads a query, so all of them have the same types, defaults and messages.

**HTTP.** One process watches over the workers, one for each processor, which share the listening socket, the numbers of their connections and, in a program that names it, the memory of `shared`. A worker waits for all its connections with epoll, answers every complete request it has read, and goes on. A connection has memory of its own only while a request or an answer is incomplete.

New connections are shared evenly, as a proxy keeps its own open for hours, and each stays with its worker. The workers wait for the listener in a row and Linux wakes the first that is not busy; one that got a connection goes to the end of the row. Of many connections at the same moment, those awake first would still take most, so a worker with a quarter more than the average leaves the next to the others for a millisecond, and then takes what is still there. With 6 workers, 120 connections one after the other came out as 18 to 21 for each, and 600 at once as 43 to 129. With one listening socket for each worker (`SO_REUSEPORT`) Linux deals them out by chance, 12 to 31 and 78 to 124, also to a worker that is busy, and a second server could take the same port without a word.

Answers leave whole and in the order of their requests, whatever the client sends at once and however slowly it reads. There is one way out for all of them: what does not fit into the socket is kept, and everything that comes later, from a task that has waited, a refusal or `100 Continue`, is put after it. The next request of a connection starts when the task of the last one is over. A connection that ends while its client has sent more is closed in two steps, as Linux would otherwise throw away what is still on its way.

**Stopping.** When the last process closes a socket that listens, Linux throws away the connections that wait there, and it has no way to only take no more. So each worker first gives the socket a filter (`SO_ATTACH_FILTER`) that drops the packets which begin a connection. The client sends such a packet again after a second, and is refused then or gets the next server. For 0.2 seconds the worker goes on: connections that had begun come through, and each answer says `Connection: close`. Then it takes all that still wait, closes the socket, and says to idle connections that it sends nothing more. A request that crosses that gets no answer, not even an error of the connection. Half a second later it closes those, and also connections that have never asked anything. It ends when all connections and all tasks are over, or with the `stopLimit`. A worker that never gets to look is killed three seconds after that. `http.start` leaves out the waiting, as on one machine no packet is on its way.

**A new version.** The process that watches is in `watch.pep`. At USR2 it starts the file that it was started from, a path that Linux keeps behind the environment, with the listening socket and its number in `PEP_LISTENER`. When the new program is in `http.serve` and has its workers, it sends USR1 to the first one, and that tells the old workers to leave. They first stop waiting for the socket and then take what is there, or a connection for which Linux has just woken one of them would wait for the next. As the socket is never closed, nothing can be lost at it. The first process stays, with the memory of its script, and watches over the new program like over a worker, so systemd, a container or a shell see one process with one number. When the new program ends by itself, the first one ends with its status. With a socket for each version (`SO_REUSEPORT`) the old one would have to empty its own, and a server started twice by mistake would take half of the connections without a word.

The workers and the new program take orders only from the process above them, USR1 to leave and USR2 to stop. Ctrl+C and systemd may send a signal to all, and a worker that stopped alone would close the door for the others, as they share the filter. When the process above them dies, Linux sends them a TERM, and they stop.

`tests/restarts.php` does all this under load, and knows of each request whether the server has begun it and what the client got.

**Tasks.** Each request is a task with a stack, owned memory and scratch memory of its own, 512 MB of addresses of which it touches a few pages. When it has to wait, `@switch` puts six registers and six words away and goes on with the loop. All tasks of a worker run in one thread and only change where one waits, so nothing needs a lock. At the end all memory of the task is free at once. A mistake jumps back to before the call of the handler, and what it had goes the same way: thousands of mistakes leave nothing behind.

The loop looks at the clock for its time limits once a second. `time.sleep` is more exact than that: in a server it waits for a timer of Linux (`timerfd`), which is a file like any connection, so the loop knows nothing of it. Without files left it sleeps in whole seconds.

What tasks share must not be touched while one waits. The answer goes into a place that all share, so everything that may wait, such as giving up a transaction, happens before the first byte of it is written.

**Work that runs at once.** `async.start` and `async.map` are in `async.pep`, and only a program that names them has anything of this. A piece is a task like a request, from the same pool, and knows its starter. `async.start` switches to it at once: for so long the starter takes the place of the loop in word 45, so the piece comes back there when it waits for the first time or is over. From then on the loop goes on with it. A piece that never waits costs two switches and no call of Linux.

The end of a piece: its function gives a value or fails, and the value, or the fields of the error, are copied into the owned memory of the starter. The place for the result has the number of the error too, so `async.wait` leaves both behind as any function that fails does, and its caller cannot tell the difference. Only the compiler knows the types: `@kept(work, problem, value)` in `async.pep` becomes the copy for each error that `work` can fail with. Then it gives back its connection to the database, with a `rollback` when a transaction is open, waits for its own pieces, and wakes whoever waits for it. `async.wait` copies the result into the scratch memory of whoever asks. The result has a place in a table, with a number that is never used again, so a piece of a starter that is over is noticed. Nobody but `async.start` makes an `async.Task`: the checker refuses it, also in JSON, as a wrong number could mean a value of another type.

The end of a starter: `@async_settle` waits until none of its pieces runs. In a server that is after the handler and before the first byte of the answer, as it may wait, and a mistake in a piece still makes it a 500. So no piece ever runs when the memory of its starter is gone, and a server that stops waits for them like for any request. A mistake ends only the piece, at its own `@guarded`, and leaves a mark at its starter. That ends in the same way when it next waits for a piece, or at its end. Nothing is stopped in the middle.

A piece of `async.start` that fails also leaves its failure as a text, made by the code that the compiler writes for `@told(work, problem, value)`, and each place knows the line of its `async.start` and whether somebody has waited for it. When a starter comes to its end without a mistake or a failure of its own, `@async_lost` looks for one that failed and that nobody waited for, and makes a mistake of it. A transaction looks before its `commit`. A task remembers the number of the last piece that there was when it heard of a failure. Those up to it do not count, as the program has mostly left then before it came to the next `async.wait`.

`async.attempt` is one piece whose starter does nothing but wait. It uses the [scratch memory of its starter](memory.md#pieces-of-work), so its result is not copied from one task to the other. The place for its result is there too, with room for what a mistake says, and `@async_piece` leaves no mark at the starter. The machine code that ends a mistake puts its words where they are for the whole process, so the piece copies them before anything else can run, and the first one of an attempt counts. In a program with an attempt that code first looks whether the task is in one, and then writes nothing to standard error. Each task knows the attempt that it is in, however deep. `file.open` and `file.lock` write that into their tables, and the attempt counts them, so one that opened nothing has nothing to look for. After a mistake they are closed, else they go to the attempt around it. While the library itself has a file or a socket open and makes values, as `file.read` and a call to a service do, the task knows its number too. Its connection is closed and not given to others, as MySQL then forgets all that belonged to it. A `defer` does not run, as its code only stands at the ways out that the program has. On an i5-9400F `async.attempt(fn() { 1 })` in a loop took 0.10 us, of which 0.02 are for the loop, the function and the `match`. What it gives costs a copy more, as with any function: an `http.Response` made and given back in one took 0.29 us, and 0.08 without. An attempt with a mistake took 1.4. Ten million, of which 9,000 made ten kinds of mistakes, went from 376 KB of memory to 384, with the same 8 files and 2 connections.

A script and a test have no loop. The first piece makes one: `@async_open` starts a task that waits with epoll, and the script is a task like others from then on, so `time.sleep`, calls and queries step aside there too. `@async_finish` waits for all pieces and takes the loop away, at the end and before `http.serve` and `http.start`, whose workers are copies of the process. A worker still has the results that were there, so a handler can remember a piece of the script.

While a task waits for pieces, its connection to the database is free for others, unless a transaction is open. Without that, 10 requests that have asked something and wait for pieces would hold all connections that those need.

A piece takes 12 KB, measured with 500 that sleep: a page for its stack, one for what it is, and one of scratch memory. Tasks are used again, the last one first. On an i5-9400F starting and waiting for an empty piece took 0.11 us, an item of `async.map` 0.2, and letting others go first with `time.sleep(0)` 1.1, for the call of Linux in the loop. Ten calls to a server on the same machine that answers after 50 ms took 503 ms one after another, and 51 ms with `async.map`.

**Being told to stop.** Only a program that names `program.stopping` has `stopping.pep`. At the start of the script it gives Linux a function for TERM, INT and HUP, which runs on a stack of its own, as the one of a task has values below its end. It sets a word, puts the signals back to what they do in any program, so that the next one ends it, and writes to an `eventfd`. That is what wakes `time.sleep`: a script without a loop waits for it in place of only waiting, and the loop of a script has it among its files, so a signal that comes just before is not missed. A task has a mark from the moment that it asked and heard no. Only with that does its sleep end early, and the mark is gone then. Nothing else is woken, and system calls that Linux can go on with do so (`SA_RESTART`). A server holds these signals back for a file of its own, as it always did, and its workers set the same word when they begin to stop.

**Shared memory.** Only a program that names `shared` has it. The compiler then calls `@shared_start` at the start of the script, and of each test: it maps the region before there are workers, so all have it at the same address. [Memory](memory.md#what-workers-share) says how it is laid out. Each of its parts has a lock, a word that `lock cmpxchg` takes when it is 0 (`@swap_if`, the one operation of the processor for this). Who finds it taken looks 200 times more and then sleeps in a futex. What runs with a lock never waits for anything else, so no other task of the worker comes in between, and it cannot make a mistake: memory, sums and lifetimes are checked before or after.

A worker can still be killed there. The lock has its number, and each process has told Linux where the lock is that it has or is about to take: a robust futex, which Linux marks and hands on when the process ends for any reason. The next one takes it, with nothing to repair, as every change becomes true with one last store. Of 300 processes killed with `kill -9` in a tight loop, 182 had a lock at that moment, and the next `add` or `put` went on at once. A process that is only stopped, as with `kill -STOP`, keeps its lock and lets the others wait.

On a busy machine with 6 processors (i5-9400F, with the mitigations of its kernel) `shared.add` took 550 ns and `shared.text` of 100 bytes 620, of which 510 are the one system call for the time. With 6 processes at once on one key it was 1.1 to 1.4 us, and 1.0 to 1.3 on keys of their own. A server that says hello used 6.5 us of its processors for a request, and 6.6 with an `add` in each, which is less than the runs differ.

**MySQL.** The compiler turns a query into a call with the types of the values and the fields of the row as text, so one function reads rows for every struct. Each worker has up to 10 connections. A task keeps the one of its first query until it is over or waits for pieces of work; when all are busy, others wait in a row. Statements are prepared once for each connection. A list for `in (?)` becomes as many `?` as it has items, or a few more with the last one again, so that lists of up to 400 items need about 60 statements and not 400. Whether a `?` stands in an `in` is found out while running, in the statement as it is then. `mysql.Value` is an enum in `values.pep`, which only comes along when a program names it. The compiler makes one of a value where it is wanted, without copying what is in it, and a statement with a list of them is taken apart while running: into the same letters and values that it otherwise has from the compiler. `mysql.each` is in `each.pep`: it takes the connection away from the task while the function has a row, so what that asks takes another one, and a task that ends in the middle closes both. What was read is moved to the start of its room after each MB. 5 million rows of two numbers took 3.1 seconds and 1.2 MB of memory at the most, where a program that reads ten rows has 0.1 MB. Rows for `values ?` are in `rows.pep`, which a program gets when one of its texts has these words. They become `(?,?),(?,?)` in the same way, for up to 1000 rows at a time, which stays prepared. A last statement with fewer rows is closed after its use, as each number of rows is another one. 200,000 rows of 5 columns took 1.7 to 2.4 seconds, as long as with such statements put together by hand, and 10.2 one by one in a transaction. A statement is a `mysql.Sql`, which only the checker tells from a `string`: once a program has no mistakes, every such type is replaced by `string`, so what comes after has never heard of it. Nothing that comes is believed: each length has to be inside of its packet, and what is not in the protocol closes the connection with a mistake. Passwords are hashed with SHA-1 or SHA-256, and for a server that has not seen one yet it is locked with RSA: these are written in Pep and used for nothing else.

**A transaction as a function** is in `transaction.pep`: one piece, like `async.attempt`, on the connection of whoever calls. That goes to the piece at its start and comes back at its end, so the function begins with nothing of its own and what was set on the connection stays. When MySQL refuses a statement with 1213 or 1205, the piece is marked and left as after a mistake, only without a word. So its memory is gone and nothing in the function has to know of it. The connection is rolled back, and the next piece starts. A statement for which the state said that no transaction is open is only sent again, at once, on the same connection: `@mysql_stands_alone`. One inside another is no piece: it is called where it is, between a `savepoint` and, when it fails, a `rollback to savepoint`, so a deadlock in it leaves the piece of the outer one. The state that MySQL sends after each statement says whether the transaction is still open, and one that a statement has ended is a mistake at once: beginning again would do what was kept a second time. A `select for update` and an `update` in one used 44.7 us of the processor for a request, and 56.0 written with `start transaction`, `commit` and a `defer`: MySQL does not prepare the first, so each time it is asked in vain, and the `rollback` after a `commit` is a question more.

An answer that the server makes itself, for a request that it refuses or after a mistake in the handler, can come from a function of the program. That may wait and may make a mistake, so it runs in a task like a handler. One task is kept back for it, for when the answer is that there are no others. The checks of a head stop at the line for which a request is refused, so the lines are looked at again before that function can ask for them with `http.asked()`: it gets those up to the first that is wrong or too much. The server does nothing of what they say, and closes the connection.

What two programs could read differently in a request is refused: two lengths, a length with chunks, wrong ends of lines, spaces before a colon. `tests/http.php` has the list.

A body is collected in memory that belongs to its connection, and is copied into that of the task once it is complete. Chunks are put together where they are, as they come in. Linux gives memory only for what has arrived, and gets back all of a large body at the end of its request. Uploads are found in the body when the handler asks for them, and long work there lets others go on after every few megabytes.

**Bodies that go to files** are in `bodies.pep`, for a program that names `http.Folder`. When the head of a request is there and its body is a form, in chunks or large, the connection gets a memory of its own for it (a few pages of it are touched), and the loop reads up to 1 MB at a time from it: `@http_chunks` takes the lines between chunks out, as for any body, and of a form the marks between its parts are looked for. What could be the start of one waits for the next bytes. Then it is written, which holds up the worker like all that goes to a disk. So the limits are known to be passed as soon as they are.

What the request becomes is its head with a small body: the same form with all its text fields, and each file without what was in it. `http.fields` and `http.uploads` read that like any other. Its first line is a word made by chance for this one request. When `http.uploads` finds it, the files of the request belong to those of the form, in the same order. So nothing that a client writes can name a file, and a copy of the request is as good.

A file has the name `.pep-` and 32 letters by chance, the rights 600, and a `flock` as long as its request runs. At the end of that its name is deleted, which does nothing when the handler has given it another one. Linux takes the lock of a process that was killed, so each worker deletes at its start all with such a name that it can lock. The one that makes a file looks whether it still has a name once it has the lock, as somebody could have been faster.

On an i5-9400F with one processor for the server, 10 uploads of 200 MB at the same time took 2.5 seconds as plain bodies and 4.1 as forms, onto a disk that has a cache in memory. The worker had at most 1.3 MB of memory and used 1.4 and 2.7 seconds of its processor. Another request waited 4 to 13 ms in the middle and 121 at most, as writing holds it up.

**A server beside a program.** `http.start` is in `beside.pep`. It opens the socket itself and then starts the workers, without a process that watches over them, so a call that comes at once waits in the socket. Each worker asks Linux to kill it when the process that started it ends (`PR_SET_PDEATHSIG`), however that happens, and then looks whether it has ended already. In a test the chain goes on: `pep test` starts the program, that starts each test, and the test its workers. The program inherits the workers of a test that is over (`PR_SET_CHILD_SUBREAPER`) and goes on only when all of them are gone. What they print goes to a file without a name in memory, which a test that fails shows.

**Only in tests.** A line of the library can have `// TEST: ` in it. What follows is a line of its own in a program that runs tests, and a comment in all others: so passwords are hashed cheaply only there, `http.client` looks for the one that `http.setClient` gave, and `time.now` and `shared` add what `test.setTime` and `test.forward` have moved the clock by. That is one number in the memory that all processes of a test share; a script that a test starts gets it in its environment, as `PEP_TEST_MOVED`, at which no other program looks. `// LINES: ` is the same for programs that have `lines.pep`, so that `program.input` costs others nothing for what `program.line` has read before it, and `// ASYNC: ` for those that have `async.pep`. Most stand at the end of a line, so that all others keep even the numbers of their lines.

**Lines.** A `file.Reader` is only a number. What was read, and how far, is in a table of the process, at the number that Linux gives to the file. The number of a reader is never used twice, so one that is closed, or that a program made up, is not in the table and gives nothing. Nothing happens when a value goes away, so the file is closed after its last line, by `file.close`, or by Linux at the end.

**Pieces.** A `file.Writer` is such a number too, with a table of its own in `writing.pep`, where each has 64 KB of room and the request or the script that it belongs to. `@task_settle`, but for one between a handler and the function of its stream, the end of a script and `program.exit` write what is left of them, in lines of the runtime that only a program with that file has.

**Locks.** `file.lock` is a `flock` on a file of its own, as the real one is often replaced by another with the same name, which would leave the lock behind. Linux gives it back when the process is gone. A table of the locks that this process has finds the second one on the same file, which would wait for ever. That table and the one of `file.open` also know the request, and a request counts what it has. When its answer is done all of that is closed, and after a mistake also the file or socket that the library had open at that moment. With nothing to count this is one comparison for each request. A large file is sent long after its request, so what that had goes to the file then, and is closed with it.

**Other programs.** `program.run` is in `run.pep`: `fork` and `execve`, with a pipe for each stream and one more that closes when the program has started, or says why not. All three streams are served at the same time with `poll`, so neither side waits for the other. In a server the task watches them with epoll, and others go on. When the program has closed them and still runs, the task waits for a `pidfd` in the same way. Linux ends the program with the one that started it, with TERM, and in a test with KILL.

**The script in a test.** A program that runs tests has its script only when it has `run.pep`, as one more function. `test.run` starts the same file again, `/proc/self/exe`, with a certain name in the place of the first argument. The program looks at that first, and then it runs the script and no tests. So the script has memory, arguments and an environment as it always has. Another script of the project is compiled as a program of its own and stands in this one, as a text behind its name. To run it, that goes into a file without a name in memory. A script that `test.start` runs beside the test writes into two such files, so nobody has to read while it runs. Linux keeps the status of a process until it is asked for it for good, which happens only after the test: so its number cannot become that of another process, and a signal reaches nobody else. After each test the first process ends all that are its children by then: as it inherits them, those are also what a program has left running.

**Calling others.** `http.get` and those like it are in `client.pep`, which only comes along when a program names one of them, with `tls.pep`, `certificate.pep`, `keys.pep` and `cipher.pep`. A call finds the host in `/etc/hosts` or asks the DNS servers of `/etc/resolv.conf`, addresses of four numbers first, opens a connection of its own and closes it at the end. What waits goes through `@wait_for`, so it steps aside in a server and simply waits in a script. All it needs is scratch memory of the task. What goes wrong is written down in the connection and becomes a failure only once that is closed, so no file stays open.

TLS is version 1.3 with X25519 or P-256, and ChaCha20-Poly1305 or AES-GCM. ChaCha20 is offered first, as it is more than twice as fast here: 93 MB/s in records of 16 KB, against 39 for AES-128 and 32 for AES-256. Nothing chooses a place in memory or a way through the code by a secret: AES is a row of steps with bits for 64 bytes at once, and points of a curve are added and doubled for every bit of a secret. Large numbers are parts of 28 bits with Montgomery's multiplication, one piece of code for all curves and RSA. X25519 takes 0.65 ms, checking a signature 0.9 ms with P-256, 2.3 ms with P-384 and 0.2 ms with RSA of 2048 bits. A whole call to a server on the same machine, with a certificate of P-256 signed by its root, took 7.5 ms, and 2.2 ms with PHP and its OpenSSL. Two X25519 and two signatures are 3.2 ms of that.

A certificate has to lead to a root of this machine through any of those that the server sent, in any order, as real servers send too many or in the wrong one. The [guide](guide.md#calling-other-services) says what TLS does not protect against. `tests/client.php` has servers that break the rules, one by one and at random, and `tests/online.php` compares with curl on real ones. Programs that never call anybody are the same to the byte as before. One that does is 126 KB and takes 0.5 seconds to compile.

**Answers of others, piece by piece** are in `open.pep`. `http.open` goes the way of `http.send` up to the head of the answer. What the connection needs after that, with the keys of its TLS, would go with the scratch memory of the call. So it has a memory of its own, 32 MB of addresses of which a few pages are touched. While something is done for it, that takes the place of the scratch memory of the task: `@open_inside` changes three words and puts them back, also after a mistake. So all of `client.pep` and `tls.pep` runs in there as it is. `http.read` looks for the next piece in there, which stands where it was read, and copies it to who asks.

A handler that returns such an answer has a response with its number. To the server that is a stream whose function reads the next piece and sends it, without a copy in between. As `send` waits for the client, the next piece is read only then, and TCP holds up the other server. When the client leaves while the task waits for a piece, `@open_give_up` sets the end of its time to now and wakes it. `Connection` and those headers that it names are gone from the answer, and a `Content-Length` is passed on, so a client sees when the other server broke off.

On an i5-9400F, 512 MB in chunks through a gateway came out at 1.5 GB/s with the client, the gateway and the other server on two processors, and none of them had more than 512 KB of memory.

**Files as answers** are in `files.pep`. In a server such a response has no body but the number of an open file. The head goes out as always, and then `sendfile` moves the file from Linux to the socket, half a megabyte in each round of the loop, so others have their turn. The connection knows only which file it is and how far it got. Up to 64 KB is read right behind the head instead, which saves a packet. Whether the client wants only a part is looked at when the head is written, `@files_range`, after all that the program does with its response, so `http.file` need not know the request. A task has a row of the files that it opened, and at its end all are closed but the one that is its answer. While 20 clients took a file of 500 MB at the same time, the worker had at most 148 KB of memory and used 0.53 seconds of its processor for the 10.5 GB. Another request waited 1.2 ms in the middle, and 9 at most.

`http.static` leaves the question whether a file is inside of the folder to Linux, with `openat2`, so it needs Linux 5.6. Reading and writing files, also for an answer, does not wait like a query: the worker stands still until the disk has answered.

**Answers made piece by piece** are in `streams.pep`. `http.stream` gives a response with a number and keeps its function in the owned memory of the request. After the handler, and once its pieces of work are over, `@http_answer` calls that function in the same task instead of writing an answer. `send` is a function of the library. It puts the text into one place of 64 KB that all streams of a worker share, as only one task runs at a time. That goes out as one chunk when it is full, when another stream has something, or when the loop comes around, which is what happens as soon as the function waits. The first piece goes at once, in one packet with the head. What does not fit into the socket goes the way of all answers, `@http_keep`, and the next `send` waits until the loop says that it is gone. A text longer than 64 KB is cut into parts, and a mark says that somebody is in the middle of one, so a piece of work that sends as well waits. After 256 KB without a wait others have their turn.

The loop never ends a stream. When a connection closes, the stream is marked, and the task leaves its function at its next `send` like after a mistake, without a word. When sending fails, only `shutdown` is called, so the socket stays until the loop closes it, and its number is nobody else's meanwhile. What the request has open is closed when the function is over, however that ended.

For a program with `ended` in its settings the task waits, once the function is over, until all that did not fit into the socket is gone, as the client can still leave until then. Then it calls that function, which may do what a handler may.

An answer that broke off ends without its last chunk. HTTP/1.0 has no chunks, and there the end of the connection is the end of the answer. So such a socket is told at the start that closing it is an error (`SO_LINGER` with 0), and only when all is sent that is taken back. So it is right too when the process is killed in the middle.

On an i5-9400F with one processor for the server and one for the client, 20 clients took 500 MB each, generated in pieces of 1 MB, at 1.5 GB/s in all. The worker had at most 22 MB, of which 20 were those pieces, and used 2.7 seconds of its processor for the 10.5 GB, where `http.file` would use 1. Another request waited 0.5 ms at most. A text of 27 KB that each round builds out of 500 lines came out at 630 MB/s, and lines of 50 bytes, each with a `send` of its own, at about 1.1 GB/s. 5,000 connections with an event each second used 7% of one processor.

## Machine code

A mistake while running says where it is. That is fixed text next to the code that finds it, so it costs nothing until then. For a place that is not in a list, that code also gets the place and the length out of their registers and puts them in the message; a program without such an access does not have it. In the library it would name a line that nobody who uses it can change, so the program writes down the place of each call into the library, in word 60, and such a mistake says that one. A task takes its place along when it waits.

In a program that names `http.mistake` or `async.attempt`, that code also copies what it says, up to 4 KB, to a fixed place of the worker, and the server copies it from there into the memory of the task before anything else can run.

A function that can fail leaves the number of the error in a fixed word of memory, or 0, and gives back its result or the data of the error. The caller looks at the number first. A function that cannot fail leaves nothing there, which nobody looks at. If one of its type is ever used where a function may fail, all of its type write the 0 as well.

A function as a value is its address, and calling it differs from any other call in one instruction. 500 million calls through a variable took 0.9 seconds and direct ones 1.2, so other things around the call count for more. In a program where a function [remembers variables](memory.md#functions-that-remember), a value is the address of a word with that address, for all functions, and a call reads one word more. 500 million calls of a function that adds a number it remembers took 1.03 seconds, and as many direct ones of one that adds a fixed number 0.64. The compiler decides this once for the whole program, so all other programs are the same as without it. Only functions that something calls or has as a value are in the program. `map`, `filter` and the others are one function each in the runtime for all types, as an item is one word whatever it is. A function whose result can also go straight into owned memory is there twice, and a value is always the usual form: so it is one address, and a `var` gets a copy of what it gives.

`Registers` decides which values live in a register, by linear scan: every value has one stretch of the code from its first use to its last, the ones used most in loops go first, and what does not fit lives on the stack. A fixed number has no place at all; it becomes a part of the instructions. Dividing by one becomes a multiplication.

A float is an ordinary word with the 64 bits of its number, so memory, lists and calls know nothing about it. It goes to one of two SSE registers for a calculation and comes back after it. That costs a few moves that a compiler with registers for floats would not need.

There is nothing beyond that yet: no inlining of functions, no moving of work out of loops, and every calculation checks for overflow.

## The compiler is written in PHP 8.4, at first

A language needs another language to start with. Once Pep can express its own compiler, it is rewritten in Pep and PHP is gone. No PHP is needed to run a finished Pep program at any point.

## Running a program

`pep build` writes one static ELF file. No assembler, linker or libc is involved.

`pep run` does the same into `/dev/shm`, which Linux keeps in memory. PHP cannot jump into machine code by itself, so the program needs a file name. The program then takes the place of PHP, and the first thing it does is remove that file. Signals wait until it has, so stopping it early leaves nothing behind either. Nothing is written to the disk, unless Linux runs short of memory and swaps, and no PHP stays behind: signals and the exit status are the program's own.

`pep test` of a folder is one process that reads and starts copies of itself that compile, one for each processor. Every file and every part of the library is read once, in the first process, and the copies have it from there. Each program is still checked as a whole, with all that it uses, as the names in it depend on which files it is made of. The programs of a folder ask Linux to be killed with that first process, as it cannot give them its place.

`bin/pep` starts PHP with `-n`, without php.ini and the extensions that it loads. Pep needs none of them. On the development machine that takes PHP from 39 ms to 9 ms, and keeps settings such as the JIT, which slows down a program that runs once, away from the compiler.

## The runtime

The runtime is the code every program carries: memory, strings, lists, maps, printing and files. It calls the Linux kernel directly.

The part that manages memory, text and lists is written in Pep, in `src/runtime.pep`. It uses a few raw operations, such as system calls and reading memory, whose names start with `@`. Only the runtime and the standard library can write such a name; anywhere else the compiler refuses it. The code that copies and frees each struct and list is written by the compiler, also in Pep. So is the code that compares two of them and shows them in an `assert`, for the programs that do so. Such a function is named after its type, as in `@copy:list<User>`, and no name in a program can have a `:`. Printing and stopping are still machine code by hand.

Floats become text, and texts floats, in Pep too, with whole numbers only. Writing finds the shortest text with the Schubfach method. Reading multiplies the first 19 digits with a power of ten of 128 bits, and knows how far that can be off: only when that does not decide, which is close to the middle between two floats, it compares digit by digit. The 667 powers are worked out when a program needs the first one. The tests compare both directions with PHP.

Powers, logarithms and angles are Pep as well, in `src/numbers.pep` and with whole numbers: the processor's own instructions for them are less exact for large angles, and not there on ARM. Each function brings its number close to 0, where a short series is enough, and calculates with 64 bits; a power needs a logarithm with 128, and a large angle the right 192 of the first 1154 bits of 2 / pi. Only the last step rounds to a float. Over 2 million random numbers for each, `exp`, `log`, `log2`, `sin`, `cos`, `tan`, `atan`, `atan2` and `pow` are the float that PHP gives or, at most once in 200, the one next to it. `log10` is up to two away, as PHP is up to 1.6 away from the exact number there; Pep stays within 0.51. The one other exception known is the float closest to a multiple of pi / 2, where the last digit of PHP is wrong.

This is the only unsafe code in the system, so it stays small. A bug in the compiler can still break a safe program; see how [memory](memory.md) is tested.

## Platforms

Linux on x86-64 first, then Linux on ARM. macOS comes later: Apple supports system calls only through its own library, which needs dynamic linking.

## Consequences of having no C

- **Speed.** All optimization has to be written here. See [machine code](#machine-code) for what there is.
- **TLS.** OpenSSL is out, so the [client](#the-standard-library) has a TLS 1.3 of its own. Writing cryptography is dangerous, and this one has only been tested, not reviewed by anybody else. Incoming HTTPS can go through a proxy.
- **SQLite** is a C library, so it is out. MySQL and PostgreSQL speak protocols that can be written in Pep.

## Goals to measure

1. Saving and running again feels as quick as PHP.
2. Running is much faster than PHP.
3. Later, servers come close to Go.

Measured on 2026-12-25 on the development machine, which was busy with other work, so this is CPU time.

**Goal 1 is met** for small programs. `pep run`, compiling included:

| | Time |
| --- | --- |
| an empty PHP script, started the usual way | 39 ms |
| `pep run` of `hello.pep` | 16 ms |
| `pep run` of `users.pep`, with text and structs | 20 ms |

**Goal 2 is met for numbers, and not yet for text.** `php bench/run.php`, against PHP 8.4 without its JIT, as the median of 5 runs. Every pair gives the same answer:

| Program | PHP | Pep | |
| --- | --- | --- | --- |
| `fib`: calls | 546 ms | 54 ms | 10 times as fast |
| `loop`: 50 million rounds with `%` | 1072 ms | 107 ms | 10 times as fast |
| `sieve`: a list of 5 million | 489 ms | 125 ms | 3.9 times as fast |
| `page`: building long texts | 67 ms | 21 ms | 3.2 times as fast |
| `share`: storing long texts again and again | 34 ms | 15 ms | 2.2 times as fast |
| `requests`: many small texts, structs and lists | 244 ms | 248 ms | the same |
| `split`: splitting long texts | 143 ms | 137 ms | the same |
| `words`: 600,000 changes in maps, and one of 500,000 numbers | 132 ms | 144 ms | 0.9 times as fast |
| `float`: the Mandelbrot set, and planets that pull at each other | 620 ms | 156 ms | 4.0 times as fast |
| `calls`: a list of structs filtered, sorted by a field and changed | 510 ms | 54 ms | 9.4 times as fast |
| `remember`: 3.2 million functions that remember something, made, called and dropped, and a million numbers filtered with one | 1614 ms | 193 ms | 8.4 times as fast |
