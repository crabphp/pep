// A list of structs, sorted by a field, filtered and changed, again and again.
struct User { name: string, age: int, score: int }

fn isAdult(user: User): bool { user.age >= 18 }

fn best(users: list<User>): list<string> {
    users
        .filter(isAdult)
        .sorted(fn(a, b) { a.score > b.score })
        .map(fn(user) { user.name + "!" })
}

let mut users: list<User> = []
let mut seed = 42
for i in 0..20000 {
    seed = (seed * 1103515245 + 12345) % 2147483648
    users.push(User { name: "user {i}", age: seed / 65536 % 60, score: seed / 256 % 100000 })
}
let mut total = 0
for i in 0..20 {
    let names = best(users)
    total += names.len + names[i].len
    print(names[i])
    users[i].score = i * 5000
}
print(total)
