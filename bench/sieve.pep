// Numbers in a list: finds the primes below 5,000,000.
let mut composite: list<bool> = []
for i in 0..5000000 { composite.push(false) }
let mut count = 0
for i in 2..5000000 {
    if composite[i] { continue }
    count += 1
    let mut j = i * i
    while j < 5000000 {
        composite[j] = true
        j += i
    }
}
print(count)
