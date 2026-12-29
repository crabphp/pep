// Passing around long texts without changing them, where PHP only counts and Pep copies.
struct Post { title: string, body: string }
let mut body = ""
for i in 0..500 { body += "some words of a post " }
let mut posts: list<Post> = []
for i in 0..100 { posts.push(Post { title: "post {i}", body: body }) }
let mut size = 0
for round in 0..2000 {
    let mut page: list<Post> = []
    for i in 0..20 { page.push(posts[(round + i) % posts.len]) }
    for post in page { size += post.body.len }
}
print(size)
