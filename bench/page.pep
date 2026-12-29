// Building pages of text: 300 times a table of 1,000 rows.
let mut size = 0
for page in 0..300 {
    let mut html = "<table>"
    for row in 0..1000 { html += "<tr><td>{row}</td><td>name {row * page}</td></tr>\n" }
    html += "</table>"
    size += html.len
}
print(size)
