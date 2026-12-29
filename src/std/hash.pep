// SHA-1 and SHA-256, for mysql.pep and crypto.pep. Both give where the bytes are.

fn @rotate(value: int, by: int): int { @and(@or(@double(value, 32 - by), @shift_right(value, by)), 4294967295) }

fn @load_four(at: int): int { @load_byte(at) * 16777216 + @load_byte(at + 1) * 65536 + @load_byte(at + 2) * 256 + @load_byte(at + 3) }

fn @store_four(at: int, value: int) {
    for i in 0..4 { @store_byte(at + i, @shift_right(value, 24 - i * 8) % 256) }
}

// The bytes, a 1, zeros and the length in bits: a whole number of blocks of 64 bytes. Its length is in word 61.
fn @sha_blocks(from: int, length: int): int {
    let size = (length + 72) / 64 * 64
    let blocks = @scratch(size)
    @fill(blocks, 0, size)
    @copy(blocks, from, length)
    @store_byte(blocks + length, 128)
    @store_four(blocks + size - 4, length * 8)
    @set(61, size)
    blocks
}

fn @sha1(from: int, length: int): int {
    let blocks = @sha_blocks(from, length)
    let size = @get(61)
    let w = @scratch(640)
    let mut h0 = 1732584193
    let mut h1 = 4023233417
    let mut h2 = 2562383102
    let mut h3 = 271733878
    let mut h4 = 3285377520
    for block in 0..size / 64 {
        for i in 0..16 { @store(w + i * 8, @load_four(blocks + block * 64 + i * 4)) }
        for i in 16..80 { @store(w + i * 8, @rotate(@xor(@xor(@load(w + i * 8 - 24), @load(w + i * 8 - 64)), @xor(@load(w + i * 8 - 112), @load(w + i * 8 - 128))), 31)) }
        let mut a = h0
        let mut b = h1
        let mut c = h2
        let mut d = h3
        let mut e = h4
        for i in 0..80 {
            let f = if i < 20 { @or(@and(b, c), @and(4294967295 - b, d)) } else if i < 40 { @xor(@xor(b, c), d) } else if i < 60 { @or(@or(@and(b, c), @and(b, d)), @and(c, d)) } else { @xor(@xor(b, c), d) }
            let k = if i < 20 { 1518500249 } else if i < 40 { 1859775393 } else if i < 60 { 2400959708 } else { 3395469782 }
            let next = @and(@rotate(a, 27) + f + e + k + @load(w + i * 8), 4294967295)
            e = d
            d = c
            c = @rotate(b, 2)
            b = a
            a = next
        }
        h0 = @and(h0 + a, 4294967295)
        h1 = @and(h1 + b, 4294967295)
        h2 = @and(h2 + c, 4294967295)
        h3 = @and(h3 + d, 4294967295)
        h4 = @and(h4 + e, 4294967295)
    }
    let hash = @scratch(24)
    @store_four(hash, h0)
    @store_four(hash + 4, h1)
    @store_four(hash + 8, h2)
    @store_four(hash + 12, h3)
    @store_four(hash + 16, h4)
    hash
}

// The first 32 bits after the point of the square roots, or cube roots, of the first primes.
fn @sha256(from: int, length: int): int {
    let blocks = @sha_blocks(from, length)
    let size = @get(61)
    let k = @word("428a2f9871374491b5c0fbcfe9b5dba53956c25b59f111f1923f82a4ab1c5ed5d807aa9812835b01243185be550c7dc372be5d7480deb1fe9bdc06a7c19bf174e49b69c1efbe47860fc19dc6240ca1cc2de92c6f4a7484aa5cb0a9dc76f988da983e5152a831c66db00327c8bf597fc7c6e00bf3d5a7914706ca63511429296727b70a852e1b21384d2c6dfc53380d13650a7354766a0abb81c2c92e92722c85a2bfe8a1a81a664bc24b8b70c76c51a3d192e819d6990624f40e3585106aa07019a4c1161e376c082748774c34b0bcb5391c0cb34ed8aa4a5b9cca4f682e6ff3748f82ee78a5636f84c878148cc7020890befffaa4506cebbef9a3f7c67178f2") + 16
    let state = @word("6a09e667bb67ae853c6ef372a54ff53a510e527f9b05688c1f83d9ab5be0cd19") + 16
    let w = @scratch(512)
    let h = @scratch(64)
    let v = @scratch(64)
    for i in 0..8 { @store(h + i * 8, @hex_four(state + i * 8)) }
    for block in 0..size / 64 {
        for i in 0..16 { @store(w + i * 8, @load_four(blocks + block * 64 + i * 4)) }
        for i in 16..64 {
            let a = @load(w + i * 8 - 120)
            let b = @load(w + i * 8 - 16)
            let s0 = @xor(@xor(@rotate(a, 7), @rotate(a, 18)), @shift_right(a, 3))
            let s1 = @xor(@xor(@rotate(b, 17), @rotate(b, 19)), @shift_right(b, 10))
            @store(w + i * 8, @and(@load(w + i * 8 - 128) + s0 + @load(w + i * 8 - 56) + s1, 4294967295))
        }
        @copy(v, h, 64)
        for i in 0..64 {
            let e = @load(v + 32)
            let a = @load(v)
            let s1 = @xor(@xor(@rotate(e, 6), @rotate(e, 11)), @rotate(e, 25))
            let choice = @xor(@and(e, @load(v + 40)), @and(4294967295 - e, @load(v + 48)))
            let one = @load(v + 56) + s1 + choice + @hex_four(k + i * 8) + @load(w + i * 8)
            let s0 = @xor(@xor(@rotate(a, 2), @rotate(a, 13)), @rotate(a, 22))
            let most = @xor(@xor(@and(a, @load(v + 8)), @and(a, @load(v + 16))), @and(@load(v + 8), @load(v + 16)))
            for j in 0..7 { @store(v + 56 - j * 8, @load(v + 48 - j * 8)) }
            @store(v + 32, @and(@load(v + 32) + one, 4294967295))
            @store(v, @and(one + s0 + most, 4294967295))
        }
        for i in 0..8 { @store(h + i * 8, @and(@load(h + i * 8) + @load(v + i * 8), 4294967295)) }
    }
    let hash = @scratch(32)
    for i in 0..8 { @store_four(hash + i * 4, @load(h + i * 8)) }
    hash
}

fn @hex_four(at: int): int {
    let mut value = 0
    for i in 0..4 { value = value * 256 + @hex_two(at + i * 2) }
    value
}

fn @hex_two(at: int): int {
    let mut value = 0
    for i in 0..2 {
        let byte = @load_byte(at + i)
        value = value * 16 + if byte >= 97 { byte - 87 } else if byte >= 65 { byte - 55 } else { byte - 48 }
    }
    if value < 0 || value > 255 { 63 } else { value }
}
