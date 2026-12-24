# Ceb guide

This is all of Ceb that works in this version. Every example runs as written, and `// ->` shows what it prints.

A program runs from top to bottom. A statement ends with its line: no semicolons, no `$`. A line goes on after an operator, a comma, or inside `( )`.

```ceb
print(1 + 2 * 3)     // -> 7
print(7 / 2)         // -> 3
print(-7 % 3)        // -> -1
print(2 > 1)         // -> true
```

## Types

`int` is a whole number, 64-bit. `bool` is `true` or `false`. Nothing is converted: `if 1 {` is refused, write `if x != 0 {`.

Text, lists and structs do not exist yet.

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

## Mistakes while running

A result that does not fit in an `int`, a division by zero, and calls that go too deep stop the program with the line and exit status 1.
