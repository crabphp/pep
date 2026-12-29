fn fib(n: int): int {
    if n < 2 { return n }
    fib(n - 1) + fib(n - 2)
}

let mut i = 0
while i < 10 {
    print(fib(i))
    i += 1
}
