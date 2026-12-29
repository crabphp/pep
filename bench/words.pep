// Counting and grouping words: small texts as keys of maps.
let mut counts: map<string, int> = []
let mut groups: map<int, list<string>> = []
for i in 0..600000 {
    let word = "w{i * 7919 % 20011}"
    (counts[word] ?? 0) += 1
    if i % 10 == 0 { (groups[i % 997] ?? []).push(word) }
}
let mut most = 0
for word, count in counts { if count > most { most = count } }
let mut size = 0
for key, words in groups { size += words.len * key }
print("{counts.len} {most} {groups.len} {size}")
let mut squares: map<int, int> = []
for i in 0..500000 { squares[i] = i }
let mut sum = 0
for i in 0..500000 { sum += squares[i * 3 % 500000] ?? 0 }
for i in 0..400000 { squares.remove(i) }
print("{squares.len} {sum}")
