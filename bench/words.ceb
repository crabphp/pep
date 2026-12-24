// Counting and grouping words: small texts as keys of maps.
var counts: map<string, int> = []
var groups: map<int, list<string>> = []
for i in 0..600000 {
    let word = "w{i * 7919 % 20011}"
    (counts[word] ?? 0) += 1
    if i % 10 == 0 { (groups[i % 997] ?? []).push(word) }
}
var most = 0
for word, count in counts { if count > most { most = count } }
var size = 0
for key, words in groups { size += words.len * key }
print("{counts.len} {most} {groups.len} {size}")
var squares: map<int, int> = []
for i in 0..500000 { squares[i] = i }
var sum = 0
for i in 0..500000 { sum += squares[i * 3 % 500000] ?? 0 }
for i in 0..400000 { squares.remove(i) }
print("{squares.len} {sum}")
