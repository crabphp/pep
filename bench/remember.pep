// Functions that remember variables: made, called and dropped, and given to a large list.
fn adder(by: int, name: string): fn(int): int { fn(x) { x + by + name.len } }

fn both(first: fn(int): int, second: fn(int): int): fn(int): int { fn(x) { second(first(x)) } }

var total = 0
for i in 0..2000000 {
    let f = adder(i, "add")
    total = (total + f(i)) % 1000003
}
for i in 0..300000 {
    var f = both(adder(i, "one"), adder(1, "three"))
    f = both(f, f)
    total = (total + f(i)) % 1000003
}
print(total)

var numbers: list<int> = []
for i in 0..1000000 { numbers.push(i * 7919 % 1000003) }
for round in 0..10 {
    let limit = round * 100000
    let some = numbers.filter(fn(x) { x > limit }).map(fn(x) { x - limit })
    total = (total + some.len + some[round]) % 1000003
}
print(total)
