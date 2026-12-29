let mut sum = 0
for i in 0..50000000 {
    if i % 3 == 0 { sum += i } else { sum -= 1 }
}
print(sum)
