// Small texts, structs and lists: like handling 500,000 short requests.
struct Request { path: string, parts: list<string> = [] }
fn describe(request: Request): string { "hello {request.path} {request.parts.len}" }
let mut total = 0
let mut last = Request { path: "none" }
for i in 0..500000 {
    let parts = "GET /users/{i} HTTP".split(" ")
    let mut request = Request { path: parts[1], parts: parts }
    request.parts.push("x{i}")
    let before = last
    last = request
    total += describe(request).len + before.path.len
}
print(total)
