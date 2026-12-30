# Memory

Pep has no garbage collector, no reference counting and no `free`. The compiler decides when memory is released, by rules simple enough to see in the code. This was the riskiest part of the design. It works for text, lists and structs; see [the results](#results).

## What you see

```
let mut name = "Dau"
name = "Bang"                // "Dau" is freed here

for line in lines {
    let words = line.split(" ")
    print(words[0])
}                            // words is freed at the end of each round
```

- A variable that gets a new value frees the old one.
- What a loop round makes is freed when the round ends.
- What a function makes is freed when it returns, except its result.

A value cannot point at another value, so there are no cycles. Trees and graphs use lists and ids. A function that [remembers variables](#functions-that-remember) has copies of them.

## Two kinds of memory

**Scratch** memory belongs to one function call or one round of a loop. Making a value only moves a position forward, and all of it is released at once. A block larger than usual goes back to the system instead of being kept.

**Owned** memory belongs to one `let mut`, a variable that can change. It is released when the variable gets a new value or goes out of scope. This keeps a long loop flat: a variable replaced a million times holds one value, not a million.

The two never mix. A scratch value never holds owned memory that it would have to free, and an owned value never points into scratch. "Copy" and "free" below always mean the whole value, with everything inside it: a list of structs with strings is copied, or freed, down to the last string.

## Results

The caller says where a result goes, and that place is outside the function's own scratch. A failure's data goes there too, and is stored like a result: `fail problem` does with a variable what `return problem` does. An error that is a value is a struct in all of this. A result is stored there first, and only then is the function's memory released. That is one copy, and the same one whether a function ends in `return all`, in `all`, or in an `if` or `match` with `all` in an arm.

Most results need not even that, and one more function around a call costs only the call. A result stays where it is, and the function gives back no scratch memory, when two things are known for all ways to this end of the function:

- Nothing in the result is in a `let mut` of the function. Then it is in what the function was given, a part of the program, or new. What the function was given belongs to a caller, who sees the result as coming from there: see [below](#when-a-value-is-copied). A part that is read from a `let mut` only for this result, as `headers` in `http.Response { ...response, headers }`, is copied where it is read, and the rest stays.
- What the function has made in scratch memory is the result, but for at most 128 bytes, such as a struct that was only an argument. So `fn title(n: int): string { page(n).title }` still copies the title: the page would stay until the caller ends. Memory of a loop is given back by each round, so it does not count.

A list from `mysql.query` stays too: its rows are copied out of the memory of the connection as they come, and beside it are only the shorter lists that it had while it grew. With 100 rows of four columns, `fn all(): list<Row> { mysql.query("select ...") }` through one more function took 9 us of the program's own time and 86 in all, and 12 and 90 when it was copied. What `mysql.one` gives is copied, as there may have been more rows than the first, and so are rows with an enum, a list or a struct in them, whose texts are left behind.

Where several ways meet at the end, as after the arms of a `catch`, each is looked at by itself. `Leaving.php` does this after the copies of the next section are decided, and leaves out all functions of the library that make addresses out of numbers.

Measured on 2026-12-27 on an i5-9400F, for each call that makes an `http.Response` out of a text it was given, or a struct with a new map of two texts:

| | Copied | Stays |
| --- | --- | --- |
| the response | 30 ns | 5 ns |
| through one more function | 56 ns | 6 ns |
| through three more | 111 ns | 8 ns |
| the struct with a map | 135 ns | 56 ns |
| through two more | 295 ns | 57 ns |

When the caller stores the result in a `let mut`, or in something inside one, that place is owned memory: `let mut l = make()`, `l = make()?`, `all.push(make())`. The compiler then makes a second form of the function, whose result is owned from the start, or only that one when nobody calls the other. If the function ends in a `let mut` of its own, the memory changes hands and nothing is copied. A failure's data goes into scratch memory as always.

## Every way out

A scope can end by reaching its end, or by `return`, `?`, `fail`, `break` or `continue`. All of them do the same, in this order:

1. run what was deferred in the scopes being left, the newest first. The value that leaves is worked out by then, and all variables are still there;
2. store the value that leaves, if there is one, in its destination;
3. free each `let mut` of every scope being left, exactly once, innermost first;
4. release the scratch of those scopes.

What a [`defer`](guide.md#cleaning-up) does is put in at each way out, so for the rules below it is code like any other: when it changes a `let mut` that the value on its way comes from, that value is a copy. A result that goes into owned memory is stored there before step 1.

A value can also be on its way: in `(m[k] ?? f()?).push(x)` a copy of `x` is ready before `f` runs, and `f` may fail. Until it is stored, such a value belongs to the scope like a `let mut`, and step 3 frees it.

## When a value is copied

Values behave like copies, but copying each time would be slow, so reading borrows where that cannot be noticed. A value *comes from* a `let mut` if it was read from it, from anything inside it, or returned by a function that was given it. A new list or map with the items of another, as `slice`, `reversed`, `unique`, `merged` and `a + b` make it, comes from all of those: only the list is new, and its items are still the old ones. So it is with `filter`, `sorted` and `find`. `map` is as if its function were called with the list: what that gives back may be the item itself, or a part of it.

The compiler copies when:

1. a value is stored in a `let mut`, or in something inside one, as `push`, `insert` and `+=` do;
2. a value leaves the call or loop round whose scratch it is in;
3. a value that comes from a `let mut` is used after that `let mut` may have changed;
4. a value that comes from a `let mut` outlives it.

A text that is written in the program is never copied: it is there as long as the program and never changes.

The first needs no copy in four cases. A `let mut` that is not used again gives its memory away, as in `all.push(user)` at the end of a round, or where a side of an `if` ends in one: `let mut l = if a { let mut all = ... all } else { [] }`. A struct or list that is only made to be stored is made in owned memory to begin with. And so is the result of a function, as [above](#results). Last, `R { ...r, n: 1 }` that is stored takes its fields out of the variable `r` when that is not used again, also in `r = R { ...r, n: 1 }`. They hold 0 from then on, so that freeing `r` frees only what is left in it. This is only for all of a `let mut`: from a `let`, or from something inside a `let mut` such as `list[0]`, the fields are copied. Not yet when it is a part of something new: `let mut s = S { items: make() }` still copies it.

A `for` loop uses its list until the last round, so changing that list in the loop makes the loop run over a copy. In an assignment, the new value is complete before the old one is freed; so `xs.push(xs[0])` and `xs = [xs[1]]` are safe.

**If the compiler cannot tell, it copies.** A missed optimization is slow; a missed copy is a memory bug.

## Functions that remember

In a program where no function remembers a variable, a [function as a value](guide.md#functions-as-values) is the address of its code: one word, like an `int`, that nothing copies or frees.

If one does, a function as a value is the address of a word with the address of its code. For a function that remembers nothing, that word is a part of the program, like a fixed text: below 2^44, never copied and never freed. One that remembers something is a block:

| Bytes | |
| --- | --- |
| 0 | the address of its code |
| 8 | the address of a function that the compiler writes for this block |
| 16, 24, ... | what it remembers, one word for each variable |

The function at 8 keeps, copies, saves, frees and compares such a block with all that is in it. The type of a function does not say what it remembers, so whoever copies one asks the block itself.

To the memory pass, making one is making a struct of those values, with no rules of its own:

- it borrows from each `let mut` that it remembers, so `list.filter(fn(x) { x > limit })` copies nothing;
- when such a `let mut` changes while the function is still needed, the function gets its copies when it is made;
- stored in a `let mut`, or in something inside one, it owns what it remembers. A `let mut` that is not used again gives its memory away;
- what a call gives back may be a part of what the function remembers, so it comes from the function as well as from what the call was given.

A call puts the address of the block into `rcx`, which no parameter uses, and the code reads what it remembers at its start. For the code those are like parameters: they belong to somebody else, who keeps them as long as the call lasts, and it cannot change them. So the handler of a server can be one block for all requests of a worker. No task changes or frees it, and what a task takes out of it for longer is copied into its own memory.

## What a server keeps

Each request that runs next to others has memory of its own. What it had is free at its end, all at once, and the next request uses the same pages again, as asking Linux for new ones costs time. More than 4 MB of one kind goes back to Linux at once. The rest goes back when nobody has used it for 3 seconds:

- the stack, owned memory and scratch memory of each place for a request. The place that was free last is used first, so under a steady load the same few stay in use and keep their pages, and those that only a peak needed come to rest;
- the room that a worker reads into and writes answers to, when more than 256 KB of it was used, or any of it for a body that goes to a file;
- what a connection to the database has sent and received.

A worker looks for this once a second, and gives back one place in each round of its loop, so that nobody waits for more than one. Measured with one worker and 200 requests at the same time that each hold 1.9 MB of text: 204 KB before, 583 MB at the peak, 980 KB 7 seconds later. What stays is one page for each place, up to 4096 of them, or 32,768 in a program with `http.stream`.

## An answer that is made piece by piece

A stream can send more than there is memory, and it has no rules of its own for that. Its function runs in the task of its request, and it is a function like any other: what a round of a loop makes is scratch memory of that round and is free at its end, and a `let mut` that gets a new value frees the old one. This works because `send` keeps nothing. It copies the text to where the worker collects what is to be sent, or waits until there is room, and has let go of it when it comes back.

What is there for one stream, besides what its function holds:

| | |
| --- | --- |
| the request, with its body, and the response with its headers | scratch memory of the task, until the end |
| the function with what it remembers | owned memory of the task |
| up to 64 KB that are collected | one place for the whole worker |
| up to 64 KB that did not fit into the socket | from Linux, and given back when they are sent |

So a stream that waits has only its task: a page each for its stack, what it is, its scratch and its owned memory. That is 16 KB, and Linux needs another 10 KB for the tables of their addresses, measured with 5,000 open connections that get an event each second. After 3 seconds without use all but one page of each goes back.

An answer from [`http.open`](guide.md#large-answers-and-files) has a memory of its own, from Linux, until it is closed or its request is over: up to 192 KB that were read, and what the TLS of its connection needs. A piece that `http.read` gives is a copy in the scratch memory of who asks, so a loop over the pieces stays small like any other.

The other way, [a body that goes to a file](guide.md#large-bodies) is never in the memory of a request. What the loop has of it is one place for the whole worker that it reads into, 1 MB, and for each connection what cannot be told apart yet, up to 16 KB, and the text fields of a form.

2 GB in pieces of 10 MB, to one client, added less than 13 MB to a worker.

## Pieces of work

A [piece](guide.md#work-that-runs-at-once) has a stack, owned memory and scratch memory of its own, like a request. Between two of them only copies go:

- **In:** the function that it runs is copied into its scratch memory, with all that it remembers, before `async.start` comes back. From then on the starter may change or lose what it had. The functions of `async.map` are not copied, as the call that has them waits until all are over.
- **Out:** the result, or what is known about the failure, is copied into the owned memory of the starter, whoever that is: word 1 of the runtime, which says where owned memory is, is that of the starter for this one copy. Nobody else uses it at that moment, as tasks only change where one waits, and the starter is there, as it waits for all of its pieces before it ends.
- **To whoever waits:** `async.wait` copies it once more, like any function that gives back something from a `let mut`. `async.map` makes its list of the results themselves, or takes the first failure, copies that to the caller and frees all that the pieces have given.

The piece of an `async.attempt` has a stack and owned memory of its own, and goes on in the scratch memory of the caller, which does nothing but wait. So its result is where that of any function would be, and stays there: `async.attempt` gives back no scratch memory, and what it has to know about the attempt is in owned memory of the caller. After a mistake the end of the scratch memory goes back to where it was before, and all else that the piece had is gone with its task. It gets at most the 256 MB that any task has, also from a script, which has more, and in a request what that has not used.

What `async.start` has kept is not freed one by one. It goes with all memory of the starter, so for a script it stays until the end.

## What workers share

[`shared`](guide.md#what-all-workers-share) is the one memory that is not of a single process. It is one region of a fixed size, 16 MB if the program does not say another, and never grows. Nothing in it comes from scratch or owned memory or goes back there: `put` copies a text in, and `text` copies it out into the scratch memory of the call. No address into it leaves `src/std/shared.pep`.

| Part | |
| --- | --- |
| A quarter: numbers | sets of 512 bytes, each a lock and 15 rows of `[hash][another hash][when it ends][number]` |
| The rest: texts, in 8 parts | each a lock, how many bytes were ever put in and taken out, an index and a ring |

A key belongs to one set. Its number is in any row there, so all others are only looked at when they are in the same one. Not the key is kept but two hashes of 64 bits, mixed with numbers that Linux gives to each start, so nobody can look for two keys that agree. A new number takes a row whose time is over, or else the one that ends first.

An entry of a ring is `[size][when it ends][length of the key][length of the text][key][text]`, in one piece; what is left before the end of the ring becomes an entry that nobody knows. A new one is written after the last, once the oldest ones there are taken out. A row of the index is `[hash][where]`, and means nothing once that place is taken out, so taking out is one store. Here the key is compared, byte by byte.

The order of the stores is what makes it safe to be killed. Everything new is written where nothing points to it, and one store makes it true: the end of its time for a number, and the row of the index for a text. Adding to a number is one store by itself. So after a `kill -9` there is what was before, what comes after, or, when it was about to be replaced, nothing.

## What a process keeps

The texts of [`program.keep`](guide.md#what-the-whole-program-needs) are in neither of the two kinds: they have 1 MB of addresses of their own, of which Linux gives what was used. `keep` copies a text in and `kept` copies it out into the scratch memory of the call. It could not lend its text: a request that waits may still have it when another one keeps a new text under the same name. No address into it leaves `src/std/program.pep`.

## Growing a value

`s += "x"`, `s = s + "x"` and `xs.push(x)` add to the `let mut` in place, and so do `xs += more` and `xs = xs + more`: the items that are added are owned first, all of them, so a list can be added to itself. Its space at least doubles when it is full, so adding a million times does not copy everything a million times.

## Known costs

- Recursion keeps each active call's scratch until that call returns, and its depth is limited.
- Storing a value that is still used afterwards copies it, where PHP only counts one more user of it.
- So a value that holds the one before several times, as in `held = Node { of: [held, held, held] }`, is that many times as large after each round of a loop. PHP keeps one of each. A few rounds more and a program ends with `There is not enough memory.`, in a task after 256 MB.
- An owned block is 32 bytes or a double of that, so up to half of it can be unused.

## How it is tested

- Every program in the tests runs twice, with every copy made and with copies skipped. The output must match, and match what was expected.
- Random programs do the same, but for those with a value that grows like that: with every copy made it reaches the end of the memory sooner.
- Checking mode gives freed memory junk contents, and also reuses it at once in a separate run, since junk alone can miss a stale read.
- At exit, checking mode reports owned memory that was not released.
- Loops over data of a fixed size must reach a steady memory use, measured from outside the process in normal mode.
- Bytes copied are counted, so a rule that copies too much is noticed.

## Results

Measured on 2026-12-25, with 10 to 20 times the work in the last column. The number is the most memory the process ever used:

| Program | Less work | More work |
| --- | --- | --- |
| Split a line, build a struct, call a function, replace the last one | 200,000 rounds: 64 KB | 2,000,000 rounds: 64 KB |
| Replace every item of a list of 1,000 texts again and again | 300,000 rounds: 156 KB | 6,000,000 rounds: 156 KB |
| Recursion that makes a text in each call | 262,000 calls: 40 KB | 4,200,000 calls: 44 KB |
| Grow a text by 1,000 pieces, then drop it | 200 rounds: 52 KB | 4,000 rounds: 48 KB |

The attacks from both design reviews are in the tests, and none broke the rules. Random programs found one hole: in `f([v])` the new list borrows from `v`, and the first version of the pass forgot that `f` may give that list back. The rule above was right, and the code did not follow it.

A benchmark found the other: freeing a block of 1 MiB or more gave back to Linux one page too many, and with it the start of the next block. No test had used so much memory. Now some do.

Three more came to light with step 4, all in work that was already done. Two were found by random programs, once those also ended functions with `return` and failed often. The third came from asking what else the second could mean, and now the random programs can find it too:

- after a `return` at the very end of a function, its variables were freed a second time;
- a list that is made in owned memory is made later than it is written, and by then a place on the stack that it needed could hold something else;
- for the same reason it could get the new value of a number that had changed in between.

Another came later, also from a random program: a value on its way into a `let mut`, as above, was never freed when the block after the `??` left. That only wasted memory.

The lesson is about the tests: a random program only finds what it can say. When the language grows, the generator has to grow with it, before the feature counts as done.

This is testing, not proof. The memory of a function that stops the program is not given back piece by piece either; the program ends.
