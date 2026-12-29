// Long texts: splits 100,000 lines of a table, 5 times.
let mut text = ""
for i in 0..100000 { text += "{i},name {i},{i * 7},some more text\n" }
let mut found = 0
for round in 0..5 {
    for line in text.split("\n") {
        let cells = line.split(",")
        if cells.len == 4 && cells[3] == "some more text" { found += cells[1].len }
    }
}
print(found)
