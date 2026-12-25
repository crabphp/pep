// Building pages of text: 300 times a table of 1,000 rows.
var size = 0
for page in 0..300 {
    var html = "<table>"
    for row in 0..1000 { html += "<tr><td>{row}</td><td>name {row * page}</td></tr>\n" }
    html += "</table>"
    size += html.len
}
print(size)
