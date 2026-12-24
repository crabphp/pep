# Memory

Ceb has no garbage collector, no reference counting and no `free`. The compiler decides when memory is released, by rules simple enough to see in the code. This is the riskiest part of the design and has not been proven yet.

## What you see

```
var name = "Dau"
name = "Bang"                // "Dau" is freed here

for line in lines {
    let words = line.split(" ")
    print(words[0])
}                            // words is freed at the end of each round
```

- A variable that gets a new value frees the old one.
- What a loop round makes is freed when the round ends.
- What a function makes is freed at the latest when the work that called it ends.

A value cannot point at another value, so there are no cycles. Trees and graphs use lists and ids.

## Two kinds of memory

**Temporary** memory belongs to a scope: the program, or one round of a loop. Making a value only moves a position forward, and the whole scope is released at once. A function puts its result in its caller's scope, so returning costs nothing.

**Owned** memory belongs to one `var`. It is released when the `var` gets a new value or goes out of scope. This is what keeps a long loop flat: `total = total + line` a million times leaves one string, not a million.

## When a copy is made

Values behave like copies, but copying each time would be slow, so reading borrows where that cannot be noticed. The compiler copies when:

1. a value is stored in a `var`, or inside one, such as with `push`;
2. a value made in a loop round leaves that round;
3. a value read from a `var` is still in use when that `var` may change;
4. a value read from a `var` outlives that `var`.

**If the compiler cannot tell, it copies.** A missed optimization is slow; a missed copy is a memory bug.

## Known costs

- A function that makes many temporary values without a loop keeps them until its caller's scope ends.
- Deep recursion keeps every level's temporary values.
- Storing a large value copies it. Moving it instead, when it is not used again, is a later optimization.

## How it is tested

- A checking mode gives freed memory junk contents and never reuses it, so a use after free shows at once.
- Random programs run twice, with every copy made and with copies skipped. The output must match.
- At exit, checking mode reports owned memory that was not released.
- Long loops must keep memory flat, measured from outside the process.
