// What TLS makes keys and secrets with: SHA-256, SHA-384 and SHA-512, HMAC and HKDF, and the ciphers AES-GCM
// and ChaCha20-Poly1305.
//
// Nothing here goes another way or to another place in memory because of a secret, so the time that it takes
// tells nothing: there are no tables, and what depends on a secret is chosen with masks. Where a number is said to be
// public, it is about lengths and places.
//
// Numbers wrap around at 64 bits in here, as in all functions with a name that starts with @.

// The hash with this many bytes: 32, 48 or 64.
fn @digest(size: int, from: int, length: int): int {
    if size == 32 { @quick_sha256(from, length) } else { @sha512(size, from, length) }
}

// SHA-512, or SHA-384, which starts with other numbers and gives only 48 bytes. The numbers are the first bits
// after the point of the square roots, and here of the cube roots, of the first primes.
fn @sha512(size: int, from: int, length: int): int {
    let all = (length + 144) / 128 * 128
    let blocks = @scratch(all)
    let whole = length / 128 * 128
    // Only the end needs a copy, with a 1 after it, zeros and the length in bits.
    @fill(blocks, 0, all - whole)
    @copy(blocks, from + whole, length - whole)
    @store_byte(blocks + length - whole, 128)
    @store_eight(blocks + all - whole - 8, length * 8)
    let k = @word([
        0x428a2f98d728ae22, 0x7137449123ef65cd, 0xb5c0fbcfec4d3b2f, 0xe9b5dba58189dbbc, 0x3956c25bf348b538, 0x59f111f1b605d019, 0x923f82a4af194f9b, 0xab1c5ed5da6d8118,
        0xd807aa98a3030242, 0x12835b0145706fbe, 0x243185be4ee4b28c, 0x550c7dc3d5ffb4e2, 0x72be5d74f27b896f, 0x80deb1fe3b1696b1, 0x9bdc06a725c71235, 0xc19bf174cf692694,
        0xe49b69c19ef14ad2, 0xefbe4786384f25e3, 0x0fc19dc68b8cd5b5, 0x240ca1cc77ac9c65, 0x2de92c6f592b0275, 0x4a7484aa6ea6e483, 0x5cb0a9dcbd41fbd4, 0x76f988da831153b5,
        0x983e5152ee66dfab, 0xa831c66d2db43210, 0xb00327c898fb213f, 0xbf597fc7beef0ee4, 0xc6e00bf33da88fc2, 0xd5a79147930aa725, 0x06ca6351e003826f, 0x142929670a0e6e70,
        0x27b70a8546d22ffc, 0x2e1b21385c26c926, 0x4d2c6dfc5ac42aed, 0x53380d139d95b3df, 0x650a73548baf63de, 0x766a0abb3c77b2a8, 0x81c2c92e47edaee6, 0x92722c851482353b,
        0xa2bfe8a14cf10364, 0xa81a664bbc423001, 0xc24b8b70d0f89791, 0xc76c51a30654be30, 0xd192e819d6ef5218, 0xd69906245565a910, 0xf40e35855771202a, 0x106aa07032bbd1b8,
        0x19a4c116b8d2d0c8, 0x1e376c085141ab53, 0x2748774cdf8eeb99, 0x34b0bcb5e19b48a8, 0x391c0cb3c5c95a63, 0x4ed8aa4ae3418acb, 0x5b9cca4f7763e373, 0x682e6ff3d6b2b8a3,
        0x748f82ee5defb2fc, 0x78a5636f43172f60, 0x84c87814a1f0ab72, 0x8cc702081a6439ec, 0x90befffa23631e28, 0xa4506cebde82bde9, 0xbef9a3f7b2c67915, 0xc67178f2e372532b,
        0xca273eceea26619c, 0xd186b8c721c0c207, 0xeada7dd6cde0eb1e, 0xf57d4f7fee6ed178, 0x06f067aa72176fba, 0x0a637dc5a2c898a6, 0x113f9804bef90dae, 0x1b710b35131c471b,
        0x28db77f523047d84, 0x32caab7b40c72493, 0x3c9ebe0a15c9bebc, 0x431d67c49c100d4c, 0x4cc5d4becb3e42b6, 0x597f299cfc657e2a, 0x5fcb6fab3ad6faec, 0x6c44198c4a475817
    ])
    let h = if size == 48 {
        @word([0xcbbb9d5dc1059ed8, 0x629a292a367cd507, 0x9159015a3070dd17, 0x152fecd8f70e5939, 0x67332667ffc00b31, 0x8eb44a8768581511, 0xdb0c2e0d64f98fa7, 0x47b5481dbefa4fa4])
    } else {
        @word([0x6a09e667f3bcc908, 0xbb67ae8584caa73b, 0x3c6ef372fe94f82b, 0xa54ff53a5f1d36f1, 0x510e527fade682d1, 0x9b05688c2b3e6c1f, 0x1f83d9abfb41bd6b, 0x5be0cd19137e2179])
    }
    let w = @scratch(640)
    for block in 0..all / 128 {
        let data = if block * 128 < whole { from + block * 128 } else { blocks + block * 128 - whole }
        for i in 0..16 { @store(w + i * 8, @load_eight(data + i * 8)) }
        for i in 16..80 {
            let at = w + i * 8
            let a = @load(at - 120)
            let b = @load(at - 16)
            let s0 = ((@shift_right(a, 1) | (a << 63)) ^ (@shift_right(a, 8) | (a << 56))) ^ @shift_right(a, 7)
            let s1 = ((@shift_right(b, 19) | (b << 45)) ^ (@shift_right(b, 61) | (b << 3))) ^ @shift_right(b, 6)
            @store(at, @load(at - 128) + s0 + @load(at - 56) + s1)
        }
        let mut a = @item(h, 0)
        let mut b = @item(h, 1)
        let mut c = @item(h, 2)
        let mut d = @item(h, 3)
        let mut e = @item(h, 4)
        let mut f = @item(h, 5)
        let mut g = @item(h, 6)
        let mut last = @item(h, 7)
        for i in 0..80 {
            let s1 = ((@shift_right(e, 14) | (e << 50)) ^ (@shift_right(e, 18) | (e << 46))) ^ (@shift_right(e, 41) | (e << 23))
            let one = last + s1 + (((f ^ g) & e) ^ g) + @item(k, i) + @load(w + i * 8)
            let s0 = ((@shift_right(a, 28) | (a << 36)) ^ (@shift_right(a, 34) | (a << 30))) ^ (@shift_right(a, 39) | (a << 25))
            let two = s0 + ((a & b) | ((a | b) & c))
            last = g
            g = f
            f = e
            e = d + one
            d = c
            c = b
            b = a
            a = one + two
        }
        @set_item(h, 0, @item(h, 0) + a)
        @set_item(h, 1, @item(h, 1) + b)
        @set_item(h, 2, @item(h, 2) + c)
        @set_item(h, 3, @item(h, 3) + d)
        @set_item(h, 4, @item(h, 4) + e)
        @set_item(h, 5, @item(h, 5) + f)
        @set_item(h, 6, @item(h, 6) + g)
        @set_item(h, 7, @item(h, 7) + last)
    }
    let hash = @scratch(64)
    for i in 0..8 { @store_eight(hash + i * 8, @item(h, i)) }
    hash
}

// SHA-256 as in hash.pep, and five times as fast, as a handshake needs it for all that was said, again and again. What is
// above 32 bits is left there until it could come down.
fn @quick_sha256(from: int, length: int): int {
    let all = (length + 72) / 64 * 64
    let blocks = @scratch(128)
    let whole = length / 64 * 64
    @fill(blocks, 0, 128)
    @copy(blocks, from + whole, length - whole)
    @store_byte(blocks + length - whole, 128)
    @store_eight(blocks + all - whole - 8, length * 8)
    let k = @word([
        0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
        0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
        0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
        0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
        0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
        0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
        0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
        0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2
    ])
    let h = @word([0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19])
    let w = @scratch(512)
    for block in 0..all / 64 {
        let data = if block * 64 < whole { from + block * 64 } else { blocks + block * 64 - whole }
        for i in 0..16 { @store(w + i * 8, @load_four(data + i * 4)) }
        for i in 16..64 {
            let at = w + i * 8
            let a = @load(at - 120)
            let b = @load(at - 16)
            // Twice the same number next to itself: moving it down turns the lower one around.
            let aa = a | (a << 32)
            let bb = b | (b << 32)
            let s0 = ((aa >> 7) ^ (aa >> 18)) ^ (a >> 3)
            let s1 = ((bb >> 17) ^ (bb >> 19)) ^ (b >> 10)
            @store(at, (@load(at - 128) + s0 + @load(at - 56) + s1) & 4294967295)
        }
        let mut a = @item(h, 0)
        let mut b = @item(h, 1)
        let mut c = @item(h, 2)
        let mut d = @item(h, 3)
        let mut e = @item(h, 4)
        let mut f = @item(h, 5)
        let mut g = @item(h, 6)
        let mut last = @item(h, 7)
        for i in 0..64 {
            let ee = e | (e << 32)
            let s1 = ((ee >> 6) ^ (ee >> 11)) ^ (ee >> 25)
            let one = last + s1 + (((f ^ g) & e) ^ g) + @item(k, i) + @load(w + i * 8)
            let aa = a | (a << 32)
            let s0 = ((aa >> 2) ^ (aa >> 13)) ^ (aa >> 22)
            let two = s0 + ((a & b) | ((a | b) & c))
            last = g
            g = f
            f = e
            e = (d + one) & 4294967295
            d = c
            c = b
            b = a
            a = (one + two) & 4294967295
        }
        @set_item(h, 0, (@item(h, 0) + a) & 4294967295)
        @set_item(h, 1, (@item(h, 1) + b) & 4294967295)
        @set_item(h, 2, (@item(h, 2) + c) & 4294967295)
        @set_item(h, 3, (@item(h, 3) + d) & 4294967295)
        @set_item(h, 4, (@item(h, 4) + e) & 4294967295)
        @set_item(h, 5, (@item(h, 5) + f) & 4294967295)
        @set_item(h, 6, (@item(h, 6) + g) & 4294967295)
        @set_item(h, 7, (@item(h, 7) + last) & 4294967295)
    }
    let hash = @scratch(32)
    for i in 0..8 { @store_four(hash + i * 4, @item(h, i)) }
    hash
}

// The highest byte first, as all of TLS writes numbers.
fn @load_eight(at: int): int { (@load_four(at) << 32) | @load_four(at + 4) }

fn @store_eight(at: int, value: int) {
    @store_four(at, @shift_right(value, 32))
    @store_four(at + 4, value & 4294967295)
}

// HMAC (RFC 2104) with the hash of this size.
fn @hmac(size: int, key: int, keyLength: int, from: int, length: int): int {
    let block = if size == 32 { 64 } else { 128 }
    let inner = @scratch(block + length)
    let outer = @scratch(block + size)
    @fill(inner, 0, block)
    if keyLength > block { @copy(inner, @digest(size, key, keyLength), size) } else { @copy(inner, key, keyLength) }
    for i in 0..block / 8 {
        let part = @load(inner + i * 8)
        @store(inner + i * 8, part ^ 0x3636363636363636)
        @store(outer + i * 8, part ^ 0x5c5c5c5c5c5c5c5c)
    }
    @copy(inner + block, from, length)
    @copy(outer + block, @digest(size, inner, block + length), size)
    @digest(size, outer, block + size)
}

// HKDF (RFC 5869): a key out of a secret and what it is for. The first step is HMAC itself.
fn @hkdf_expand(size: int, key: int, about: int, aboutLength: int, count: int): int {
    let result = @scratch(count + size)
    let input = @scratch(size + aboutLength + 1)
    let mut done = 0
    let mut round = 1
    while done < count {
        // Each part is made of the one before it.
        let before = if done == 0 { 0 } else { size }
        @copy(input, result + done - before, before)
        @copy(input + before, about, aboutLength)
        @store_byte(input + before + aboutLength, round)
        @copy(result + done, @hmac(size, key, size, input, before + aboutLength + 1), size)
        done += size
        round += 1
    }
    result
}

// Whether these bytes are the same, without stopping at the first that differs.
fn @same_bytes(a: int, b: int, length: int): bool {
    let mut difference = 0
    for i in 0..length { difference |= @load_byte(a + i) ^ @load_byte(b + i) }
    difference == 0
}

// Ciphers
//
// A cipher with its key: 0 how many rounds AES has, or 0 for ChaCha20, 8 the key for GHASH as four numbers and what
// they are together, 64 the key of ChaCha20 as 8 words, or from 128 on those for the rounds of AES, 64 bytes each.

fn @cipher(isAes: bool, key: int, length: int): int {
    let k = @scratch(1088)
    if !isAes {
        @store(k, 0)
        for i in 0..8 { @store(k + 64 + i * 8, @load(key + i * 4) & 4294967295) }
        return k
    }
    @store(k, length / 4 + 6)
    @aes_keys(k, key, length / 4)
    // GHASH multiplies with what AES makes of zeros.
    let zero = @scratch(64)
    @fill(zero, 0, 64)
    @aes_blocks(k, zero)
    let h1 = @load_eight(zero)
    let h0 = @load_eight(zero + 8)
    @store(k + 8, h0)
    @store(k + 16, h1)
    @store(k + 24, @turned(h0))
    @store(k + 32, @turned(h1))
    k
}

// Locks bytes, or opens them, right where they are or to another place, and leaves the 16 bytes that prove them at `tag`.
// To open, the tag has to be compared before anybody looks at the result. The nonce has 12 bytes, and `about` is not
// secret but proven too.
fn @crypt(k: int, isLocking: bool, nonce: int, about: int, aboutLength: int, from: int, length: int, to: int, tag: int) {
    if @load(k) == 0 {
        if !isLocking { @chacha_tag(k, nonce, about, aboutLength, from, length, tag) }
        @chacha(k, nonce, 1, from, length, to)
        if isLocking { @chacha_tag(k, nonce, about, aboutLength, to, length, tag) }
    } else {
        if !isLocking { @gcm_tag(k, nonce, about, aboutLength, from, length, tag) }
        @aes_counted(k, nonce, 2, from, length, to)
        if isLocking { @gcm_tag(k, nonce, about, aboutLength, to, length, tag) }
    }
}

// AES (FIPS 197), four blocks of 16 bytes at a time, as "bit slices": eight numbers, of which the first has the lowest bit of all
// 64 bytes, and so on. Then the table of AES is a row of 113 steps with bits, by Boyar and Peralta, and
// shifting rows is moving bits. The order of the bits is that of `aes_ct64` in BearSSL, by Thomas Pornin.

// Encrypts the 64 bytes at `at`.
fn @aes_blocks(k: int, at: int) {
    @aes_slice(at)
    @aes_rounds(k, at)
    @aes_unslice(at)
}

fn @aes_slice(at: int) {
    for i in 0..4 {
        // Two words come to lie in one, byte by byte. It is written over the block itself, so both are read first.
        let first = @load(at + i * 16)
        let second = @load(at + i * 16 + 8)
        @store(at + i * 16, @aes_spread(first & 4294967295) | (@aes_spread(second & 4294967295) << 8))
        @store(at + i * 16 + 8, @aes_spread(@shift_right(first, 32)) | (@aes_spread(@shift_right(second, 32)) << 8))
    }
    // The first halves of all blocks come before the second ones.
    let a = @load(at + 8)
    let b = @load(at + 24)
    let c = @load(at + 40)
    @store(at + 8, @load(at + 16))
    @store(at + 16, @load(at + 32))
    @store(at + 24, @load(at + 48))
    @store(at + 32, a)
    @store(at + 40, b)
    @store(at + 48, c)
    @aes_turn(at)
}

fn @aes_unslice(at: int) {
    @aes_turn(at)
    let a = @load(at + 32)
    let b = @load(at + 40)
    let c = @load(at + 48)
    @store(at + 48, @load(at + 24))
    @store(at + 32, @load(at + 16))
    @store(at + 16, @load(at + 8))
    @store(at + 8, a)
    @store(at + 24, b)
    @store(at + 40, c)
    for i in 0..4 {
        let first = @load(at + i * 16)
        let second = @load(at + i * 16 + 8)
        @store(at + i * 16, @aes_gathered(first) | (@aes_gathered(second) << 32))
        @store(at + i * 16 + 8, @aes_gathered(@shift_right(first, 8)) | (@aes_gathered(@shift_right(second, 8)) << 32))
    }
}

// The four bytes of a word, each with an empty one after it.
fn @aes_spread(word: int): int {
    let half = (word | (word << 16)) & 0x0000ffff0000ffff
    (half | (half << 8)) & 0x00ff00ff00ff00ff
}

fn @aes_gathered(word: int): int {
    let bytes = word & 0x00ff00ff00ff00ff
    let half = (bytes | (bytes >> 8)) & 0x0000ffff0000ffff
    (half | (half >> 16)) & 4294967295
}

// Eight numbers of eight bytes: bit n of number m changes places with bit m of number n. The same again undoes it.
fn @aes_turn(at: int) {
    for i in 0..4 { @aes_swap(at + i * 16, 8, 1, 0x5555555555555555) }
    for i in 0..4 { @aes_swap(at + i / 2 * 32 + i % 2 * 8, 16, 2, 0x3333333333333333) }
    for i in 0..4 { @aes_swap(at + i * 8, 32, 4, 0x0f0f0f0f0f0f0f0f) }
}

fn @aes_swap(at: int, distance: int, by: int, mask: int) {
    let a = @load(at)
    let b = @load(at + distance)
    @store(at, (a & mask) | ((b & mask) << by))
    @store(at + distance, (@shift_right(a, by) & mask) | (b & ~mask))
}

// The key for each round, as slices of four times the same block.
fn @aes_keys(k: int, key: int, words: int) {
    let count = (@load(k) + 1) * 4
    let w = @scratch(count * 8)
    let block = @scratch(64)
    for i in 0..words { @store(w + i * 8, @load(key + i * 4) & 4294967295) }
    let mut power = 1
    for i in words..count {
        let mut word = @load(w + i * 8 - 8)
        if i % words == 0 {
            word = @aes_word(block, (word >> 8) | ((word & 255) << 24)) ^ power
            power = if power == 128 { 27 } else { power * 2 }
        } else if words > 6 && i % words == 4 {
            word = @aes_word(block, word)
        }
        @store(w + i * 8, word ^ @load(w + (i - words) * 8))
    }
    for round in 0..count / 4 {
        let from = w + round * 32
        for i in 0..4 {
            @store(k + 128 + round * 64 + i * 16, @load(from) | (@load(from + 8) << 32))
            @store(k + 136 + round * 64 + i * 16, @load(from + 16) | (@load(from + 24) << 32))
        }
        @aes_slice(k + 128 + round * 64)
    }
}

// The table of AES for each of the four bytes.
fn @aes_word(block: int, word: int): int {
    @fill(block, 0, 64)
    @store(block, word)
    @aes_turn(block)
    @aes_box(block)
    @aes_turn(block)
    @load(block) & 4294967295
}

fn @aes_rounds(k: int, at: int) {
    @aes_add(at, k + 128)
    let last = @load(k)
    for round in 1..last {
        @aes_box(at)
        @aes_mix(at, k + 128 + round * 64)
    }
    @aes_box(at)
    for i in 0..8 { @store(at + i * 8, @aes_shifted(@load(at + i * 8))) }
    @aes_add(at, k + 128 + last * 64)
}

fn @aes_add(at: int, key: int) {
    for i in 0..8 { @store(at + i * 8, @load(at + i * 8) ^ @load(key + i * 8)) }
}

// Row 1 moves by one byte, row 2 by two and row 3 by three.
fn @aes_shifted(x: int): int {
    (((((((x & 0x000000000000ffff)
        | ((x >> 4) & 0x000000000fff0000))
        | ((x & 0x00000000000f0000) << 12))
        | ((x >> 8) & 0x000000ff00000000))
        | ((x & 0x000000ff00000000) << 8))
        | (@shift_right(x, 12) & 0x000f000000000000))
        | ((x & 0x0fff000000000000) << 4))
}

// Shifts the rows, mixes the columns and adds the key of the round.
fn @aes_mix(at: int, key: int) {
    let q0 = @aes_shifted(@load(at))
    let q1 = @aes_shifted(@load(at + 8))
    let q2 = @aes_shifted(@load(at + 16))
    let q3 = @aes_shifted(@load(at + 24))
    let q4 = @aes_shifted(@load(at + 32))
    let q5 = @aes_shifted(@load(at + 40))
    let q6 = @aes_shifted(@load(at + 48))
    let q7 = @aes_shifted(@load(at + 56))
    // Each with itself one row further.
    let r0 = q0 ^ (@shift_right(q0, 16) | (q0 << 48))
    let r1 = q1 ^ (@shift_right(q1, 16) | (q1 << 48))
    let r2 = q2 ^ (@shift_right(q2, 16) | (q2 << 48))
    let r3 = q3 ^ (@shift_right(q3, 16) | (q3 << 48))
    let r4 = q4 ^ (@shift_right(q4, 16) | (q4 << 48))
    let r5 = q5 ^ (@shift_right(q5, 16) | (q5 << 48))
    let r6 = q6 ^ (@shift_right(q6, 16) | (q6 << 48))
    let r7 = q7 ^ (@shift_right(q7, 16) | (q7 << 48))
    @store(at, (((r7 ^ r0) ^ q0) ^ (@shift_right(r0, 32) | (r0 << 32))) ^ @load(key))
    @store(at + 8, ((((r0 ^ r7) ^ r1) ^ q1) ^ (@shift_right(r1, 32) | (r1 << 32))) ^ @load(key + 8))
    @store(at + 16, (((r1 ^ r2) ^ q2) ^ (@shift_right(r2, 32) | (r2 << 32))) ^ @load(key + 16))
    @store(at + 24, ((((r2 ^ r7) ^ r3) ^ q3) ^ (@shift_right(r3, 32) | (r3 << 32))) ^ @load(key + 24))
    @store(at + 32, ((((r3 ^ r7) ^ r4) ^ q4) ^ (@shift_right(r4, 32) | (r4 << 32))) ^ @load(key + 32))
    @store(at + 40, (((r4 ^ r5) ^ q5) ^ (@shift_right(r5, 32) | (r5 << 32))) ^ @load(key + 40))
    @store(at + 48, (((r5 ^ r6) ^ q6) ^ (@shift_right(r6, 32) | (r6 << 32))) ^ @load(key + 48))
    @store(at + 56, (((r6 ^ r7) ^ q7) ^ (@shift_right(r7, 32) | (r7 << 32))) ^ @load(key + 56))
}

// The table of AES, for 64 bytes at once: "A small depth-16 circuit for the AES S-box", Boyar and Peralta, 2011.
fn @aes_box(at: int) {
    let x0 = @load(at + 56)
    let x1 = @load(at + 48)
    let x2 = @load(at + 40)
    let x3 = @load(at + 32)
    let x4 = @load(at + 24)
    let x5 = @load(at + 16)
    let x6 = @load(at + 8)
    let x7 = @load(at)
    let y14 = x3 ^ x5
    let y13 = x0 ^ x6
    let y9 = x0 ^ x3
    let y8 = x0 ^ x5
    let t0 = x1 ^ x2
    let y1 = t0 ^ x7
    let y4 = y1 ^ x3
    let y12 = y13 ^ y14
    let y2 = y1 ^ x0
    let y5 = y1 ^ x6
    let y3 = y5 ^ y8
    let t1 = x4 ^ y12
    let y15 = t1 ^ x5
    let y20 = t1 ^ x1
    let y6 = y15 ^ x7
    let y10 = y15 ^ t0
    let y11 = y20 ^ y9
    let y7 = x7 ^ y11
    let y17 = y10 ^ y11
    let y19 = y10 ^ y8
    let y16 = t0 ^ y11
    let y21 = y13 ^ y16
    let y18 = x0 ^ y16
    let t2 = y12 & y15
    let t3 = y3 & y6
    let t4 = t3 ^ t2
    let t5 = y4 & x7
    let t6 = t5 ^ t2
    let t7 = y13 & y16
    let t8 = y5 & y1
    let t9 = t8 ^ t7
    let t10 = y2 & y7
    let t11 = t10 ^ t7
    let t12 = y9 & y11
    let t13 = y14 & y17
    let t14 = t13 ^ t12
    let t15 = y8 & y10
    let t16 = t15 ^ t12
    let t17 = t4 ^ t14
    let t18 = t6 ^ t16
    let t19 = t9 ^ t14
    let t20 = t11 ^ t16
    let t21 = t17 ^ y20
    let t22 = t18 ^ y19
    let t23 = t19 ^ y21
    let t24 = t20 ^ y18
    let t25 = t21 ^ t22
    let t26 = t21 & t23
    let t27 = t24 ^ t26
    let t28 = t25 & t27
    let t29 = t28 ^ t22
    let t30 = t23 ^ t24
    let t31 = t22 ^ t26
    let t32 = t31 & t30
    let t33 = t32 ^ t24
    let t34 = t23 ^ t33
    let t35 = t27 ^ t33
    let t36 = t24 & t35
    let t37 = t36 ^ t34
    let t38 = t27 ^ t36
    let t39 = t29 & t38
    let t40 = t25 ^ t39
    let t41 = t40 ^ t37
    let t42 = t29 ^ t33
    let t43 = t29 ^ t40
    let t44 = t33 ^ t37
    let t45 = t42 ^ t41
    let z0 = t44 & y15
    let z1 = t37 & y6
    let z2 = t33 & x7
    let z3 = t43 & y16
    let z4 = t40 & y1
    let z5 = t29 & y7
    let z6 = t42 & y11
    let z7 = t45 & y17
    let z8 = t41 & y10
    let z9 = t44 & y12
    let z10 = t37 & y3
    let z11 = t33 & y4
    let z12 = t43 & y13
    let z13 = t40 & y5
    let z14 = t29 & y2
    let z15 = t42 & y9
    let z16 = t45 & y14
    let z17 = t41 & y8
    let t46 = z15 ^ z16
    let t47 = z10 ^ z11
    let t48 = z5 ^ z13
    let t49 = z9 ^ z10
    let t50 = z2 ^ z12
    let t51 = z2 ^ z5
    let t52 = z7 ^ z8
    let t53 = z0 ^ z3
    let t54 = z6 ^ z7
    let t55 = z16 ^ z17
    let t56 = z12 ^ t48
    let t57 = t50 ^ t53
    let t58 = z4 ^ t46
    let t59 = z3 ^ t54
    let t60 = t46 ^ t57
    let t61 = z14 ^ t57
    let t62 = t52 ^ t58
    let t63 = t49 ^ t58
    let t64 = z4 ^ t59
    let t65 = t61 ^ t62
    let t66 = z1 ^ t63
    let s0 = t59 ^ t63
    let s6 = t56 ^ ~t62
    let s7 = t48 ^ ~t60
    let t67 = t64 ^ t65
    let s3 = t53 ^ t66
    let s4 = t51 ^ t66
    let s5 = t47 ^ t65
    let s1 = t64 ^ ~s3
    let s2 = t55 ^ ~t67
    @store(at + 56, s0)
    @store(at + 48, s1)
    @store(at + 40, s2)
    @store(at + 32, s3)
    @store(at + 24, s4)
    @store(at + 16, s5)
    @store(at + 8, s6)
    @store(at, s7)
}

// AES that counts: what it makes of the nonce and 2, 3 and so on is mixed with the text.
fn @aes_counted(k: int, nonce: int, first: int, from: int, length: int, to: int) {
    let block = @scratch(64)
    let start = @load(nonce)
    let rest = @load(nonce + 4) & 0xffffffff00000000
    let mut at = 0
    let mut count = first
    while at < length {
        for i in 0..4 {
            @store(block + i * 16, start)
            @store(block + i * 16 + 8, @shift_right(rest, 32))
            @store_four(block + i * 16 + 12, count + i)
        }
        count += 4
        @aes_blocks(k, block)
        @mix_in(block, from + at, length - at, to + at)
        at += 64
    }
}

// Up to 64 bytes of a text with those of a cipher.
fn @mix_in(block: int, from: int, left: int, to: int) {
    if left >= 64 {
        for i in 0..8 { @store(to + i * 8, @load(from + i * 8) ^ @load(block + i * 8)) }
        return
    }
    for i in 0..left { @store_byte(to + i, @load_byte(from + i) ^ @load_byte(block + i)) }
}

// The proof of GCM (NIST SP 800-38D): GHASH of all there is, mixed with what AES makes of the nonce and 1.
fn @gcm_tag(k: int, nonce: int, about: int, aboutLength: int, from: int, length: int, tag: int) {
    let y = @scratch(16)
    @store(y, 0)
    @store(y + 8, 0)
    @ghash(k, y, about, aboutLength)
    @ghash(k, y, from, length)
    let lengths = @scratch(16)
    @store_eight(lengths, aboutLength * 8)
    @store_eight(lengths + 8, length * 8)
    @ghash(k, y, lengths, 16)
    @store_eight(lengths, @load(y + 8))
    @store_eight(lengths + 8, @load(y))
    @aes_counted(k, nonce, 1, lengths, 16, tag)
}

// The bytes, with zeros up to a whole block. `y` has the lower half first.
//
// A product of polynomials is one of numbers in which no digit is carried on: with three empty bits after each bit
// a sum of up to 15 has room. That gives the lower half, and the same with all bits turned around the upper one. The idea and
// the steps are those of `ghash_ctmul64` in BearSSL.
fn @ghash(k: int, y: int, from: int, length: int) {
    let last = @scratch(16)
    let h0 = @load(k + 8)
    let h1 = @load(k + 16)
    let t0 = @load(k + 24)
    let t1 = @load(k + 32)
    let mut at = 0
    let mut y0 = @load(y)
    let mut y1 = @load(y + 8)
    while at < length {
        let mut data = from + at
        if length - at < 16 {
            @store(last, 0)
            @store(last + 8, 0)
            @copy(last, data, length - at)
            data = last
        }
        y1 ^= @load_eight(data)
        y0 ^= @load_eight(data + 8)
        let u0 = @turned(y0)
        let u1 = @turned(y1)
        let a = @times_bits(y0, h0)
        let b = @times_bits(y1, h1)
        let c = (@times_bits(y0 ^ y1, h0 ^ h1) ^ a) ^ b
        let d = @times_bits(u0, t0)
        let e = @times_bits(u1, t1)
        let f = (@times_bits(u0 ^ u1, t0 ^ t1) ^ d) ^ e
        // 256 bits, the lowest first, and one place too far down.
        let v0 = a
        let v1 = @shift_right(@turned(d), 1) ^ c
        let v2 = b ^ @shift_right(@turned(f), 1)
        let v3 = @shift_right(@turned(e), 1)
        let w0 = v0 << 1
        let w1 = (v1 << 1) | @shift_right(v0, 63)
        let w2 = (v2 << 1) | @shift_right(v1, 63)
        let w3 = (v3 << 1) | @shift_right(v2, 63)
        // What is above 128 bits comes back below, as x^128 is x^7 + x^2 + x + 1.
        let x2 = w2 ^ (((w0 ^ @shift_right(w0, 1)) ^ @shift_right(w0, 2)) ^ @shift_right(w0, 7))
        let x1 = w1 ^ (((w0 << 63) ^ (w0 << 62)) ^ (w0 << 57))
        y1 = w3 ^ (((x1 ^ @shift_right(x1, 1)) ^ @shift_right(x1, 2)) ^ @shift_right(x1, 7))
        y0 = x2 ^ (((x1 << 63) ^ (x1 << 62)) ^ (x1 << 57))
        at += 16
    }
    @store(y, y0)
    @store(y + 8, y1)
}

fn @times_bits(x: int, y: int): int {
    let x0 = x & 0x1111111111111111
    let x1 = x & 0x2222222222222222
    let x2 = x & 0x4444444444444444
    let x3 = x & 0x8888888888888888
    let y0 = y & 0x1111111111111111
    let y1 = y & 0x2222222222222222
    let y2 = y & 0x4444444444444444
    let y3 = y & 0x8888888888888888
    (((((((x0 * y0) ^ (x1 * y3)) ^ ((x2 * y2) ^ (x3 * y1))) & 0x1111111111111111)
        | ((((x0 * y1) ^ (x1 * y0)) ^ ((x2 * y3) ^ (x3 * y2))) & 0x2222222222222222))
        | ((((x0 * y2) ^ (x1 * y1)) ^ ((x2 * y0) ^ (x3 * y3))) & 0x4444444444444444))
        | ((((x0 * y3) ^ (x1 * y2)) ^ ((x2 * y1) ^ (x3 * y0))) & 0x8888888888888888))
}

// All 64 bits in the other order.
fn @turned(x: int): int {
    let a = ((x & 0x5555555555555555) << 1) | (@shift_right(x, 1) & 0x5555555555555555)
    let b = ((a & 0x3333333333333333) << 2) | (@shift_right(a, 2) & 0x3333333333333333)
    let c = ((b & 0x0f0f0f0f0f0f0f0f) << 4) | (@shift_right(b, 4) & 0x0f0f0f0f0f0f0f0f)
    let d = ((c & 0x00ff00ff00ff00ff) << 8) | (@shift_right(c, 8) & 0x00ff00ff00ff00ff)
    let e = ((d & 0x0000ffff0000ffff) << 16) | (@shift_right(d, 16) & 0x0000ffff0000ffff)
    (e << 32) | @shift_right(e, 32)
}

// ChaCha20 and Poly1305 (RFC 8439)

fn @chacha(k: int, nonce: int, first: int, from: int, length: int, to: int) {
    let block = @scratch(64)
    let mut at = 0
    let mut count = first
    while at < length {
        @chacha_block(k + 64, count, nonce, block)
        @mix_in(block, from + at, length - at, to + at)
        at += 64
        count += 1
    }
}

// Only the lower 32 bits of each number count. What is above them is left there until something moves down.
fn @chacha_block(key: int, count: int, nonce: int, to: int) {
    let mut x0 = 0x61707865
    let mut x1 = 0x3320646e
    let mut x2 = 0x79622d32
    let mut x3 = 0x6b206574
    let mut x4 = @load(key)
    let mut x5 = @load(key + 8)
    let mut x6 = @load(key + 16)
    let mut x7 = @load(key + 24)
    let mut x8 = @load(key + 32)
    let mut x9 = @load(key + 40)
    let mut x10 = @load(key + 48)
    let mut x11 = @load(key + 56)
    let mut x12 = count
    let mut x13 = @load(nonce)
    let mut x14 = @shift_right(x13, 32)
    let mut x15 = @shift_right(@load(nonce + 4), 32)
    for round in 0..10 {
        x0 += x4
        x12 = (x12 ^ x0) & 4294967295
        x12 = (x12 << 16) | (x12 >> 16)
        x8 += x12
        x4 = (x4 ^ x8) & 4294967295
        x4 = (x4 << 12) | (x4 >> 20)
        x0 += x4
        x12 = (x12 ^ x0) & 4294967295
        x12 = (x12 << 8) | (x12 >> 24)
        x8 += x12
        x4 = (x4 ^ x8) & 4294967295
        x4 = (x4 << 7) | (x4 >> 25)
        x1 += x5
        x13 = (x13 ^ x1) & 4294967295
        x13 = (x13 << 16) | (x13 >> 16)
        x9 += x13
        x5 = (x5 ^ x9) & 4294967295
        x5 = (x5 << 12) | (x5 >> 20)
        x1 += x5
        x13 = (x13 ^ x1) & 4294967295
        x13 = (x13 << 8) | (x13 >> 24)
        x9 += x13
        x5 = (x5 ^ x9) & 4294967295
        x5 = (x5 << 7) | (x5 >> 25)
        x2 += x6
        x14 = (x14 ^ x2) & 4294967295
        x14 = (x14 << 16) | (x14 >> 16)
        x10 += x14
        x6 = (x6 ^ x10) & 4294967295
        x6 = (x6 << 12) | (x6 >> 20)
        x2 += x6
        x14 = (x14 ^ x2) & 4294967295
        x14 = (x14 << 8) | (x14 >> 24)
        x10 += x14
        x6 = (x6 ^ x10) & 4294967295
        x6 = (x6 << 7) | (x6 >> 25)
        x3 += x7
        x15 = (x15 ^ x3) & 4294967295
        x15 = (x15 << 16) | (x15 >> 16)
        x11 += x15
        x7 = (x7 ^ x11) & 4294967295
        x7 = (x7 << 12) | (x7 >> 20)
        x3 += x7
        x15 = (x15 ^ x3) & 4294967295
        x15 = (x15 << 8) | (x15 >> 24)
        x11 += x15
        x7 = (x7 ^ x11) & 4294967295
        x7 = (x7 << 7) | (x7 >> 25)
        x0 += x5
        x15 = (x15 ^ x0) & 4294967295
        x15 = (x15 << 16) | (x15 >> 16)
        x10 += x15
        x5 = (x5 ^ x10) & 4294967295
        x5 = (x5 << 12) | (x5 >> 20)
        x0 += x5
        x15 = (x15 ^ x0) & 4294967295
        x15 = (x15 << 8) | (x15 >> 24)
        x10 += x15
        x5 = (x5 ^ x10) & 4294967295
        x5 = (x5 << 7) | (x5 >> 25)
        x1 += x6
        x12 = (x12 ^ x1) & 4294967295
        x12 = (x12 << 16) | (x12 >> 16)
        x11 += x12
        x6 = (x6 ^ x11) & 4294967295
        x6 = (x6 << 12) | (x6 >> 20)
        x1 += x6
        x12 = (x12 ^ x1) & 4294967295
        x12 = (x12 << 8) | (x12 >> 24)
        x11 += x12
        x6 = (x6 ^ x11) & 4294967295
        x6 = (x6 << 7) | (x6 >> 25)
        x2 += x7
        x13 = (x13 ^ x2) & 4294967295
        x13 = (x13 << 16) | (x13 >> 16)
        x8 += x13
        x7 = (x7 ^ x8) & 4294967295
        x7 = (x7 << 12) | (x7 >> 20)
        x2 += x7
        x13 = (x13 ^ x2) & 4294967295
        x13 = (x13 << 8) | (x13 >> 24)
        x8 += x13
        x7 = (x7 ^ x8) & 4294967295
        x7 = (x7 << 7) | (x7 >> 25)
        x3 += x4
        x14 = (x14 ^ x3) & 4294967295
        x14 = (x14 << 16) | (x14 >> 16)
        x9 += x14
        x4 = (x4 ^ x9) & 4294967295
        x4 = (x4 << 12) | (x4 >> 20)
        x3 += x4
        x14 = (x14 ^ x3) & 4294967295
        x14 = (x14 << 8) | (x14 >> 24)
        x9 += x14
        x4 = (x4 ^ x9) & 4294967295
        x4 = (x4 << 7) | (x4 >> 25)
    }
    let n = @load(nonce)
    @store(to, ((x0 + 0x61707865) & 4294967295) | ((x1 + 0x3320646e) << 32))
    @store(to + 8, ((x2 + 0x79622d32) & 4294967295) | ((x3 + 0x6b206574) << 32))
    @store(to + 16, ((x4 + @load(key)) & 4294967295) | ((x5 + @load(key + 8)) << 32))
    @store(to + 24, ((x6 + @load(key + 16)) & 4294967295) | ((x7 + @load(key + 24)) << 32))
    @store(to + 32, ((x8 + @load(key + 32)) & 4294967295) | ((x9 + @load(key + 40)) << 32))
    @store(to + 40, ((x10 + @load(key + 48)) & 4294967295) | ((x11 + @load(key + 56)) << 32))
    @store(to + 48, ((x12 + count) & 4294967295) | ((x13 + n) << 32))
    @store(to + 56, ((x14 + @shift_right(n, 32)) & 4294967295) | ((x15 + @shift_right(@load(nonce + 4), 32)) << 32))
}

fn @chacha_tag(k: int, nonce: int, about: int, aboutLength: int, from: int, length: int, tag: int) {
    // The key for this one proof: 0 to 32 what is multiplied with, 40 to 72 the sum so far, in parts of 26 bits.
    let block = @scratch(64)
    @chacha_block(k + 64, 0, nonce, block)
    let p = @scratch(80)
    @poly_parts(p, @load(block) & 0x0ffffffc0fffffff, @load(block + 8) & 0x0ffffffc0ffffffc)
    @fill(p + 40, 0, 40)
    @poly(p, about, aboutLength)
    @poly(p, from, length)
    let lengths = @scratch(16)
    @store(lengths, aboutLength)
    @store(lengths + 8, length)
    @poly(p, lengths, 16)
    @poly_end(p, block + 16, tag)
}

fn @poly_parts(to: int, low: int, high: int) {
    @store(to, low & 0x3ffffff)
    @store(to + 8, (low >> 26) & 0x3ffffff)
    @store(to + 16, (@shift_right(low, 52) | (high << 12)) & 0x3ffffff)
    @store(to + 24, (high >> 14) & 0x3ffffff)
    @store(to + 32, @shift_right(high, 40))
}

// The bytes, with zeros up to a whole block, as numbers of 129 bits: adds each and multiplies, modulo 2^130 - 5.
// What is above 130 bits comes back below five times.
fn @poly(p: int, from: int, length: int) {
    let last = @scratch(16)
    let r0 = @load(p)
    let r1 = @load(p + 8)
    let r2 = @load(p + 16)
    let r3 = @load(p + 24)
    let r4 = @load(p + 32)
    let s1 = r1 * 5
    let s2 = r2 * 5
    let s3 = r3 * 5
    let s4 = r4 * 5
    let mut h0 = @load(p + 40)
    let mut h1 = @load(p + 48)
    let mut h2 = @load(p + 56)
    let mut h3 = @load(p + 64)
    let mut h4 = @load(p + 72)
    let mut at = 0
    while at < length {
        let mut data = from + at
        if length - at < 16 {
            @store(last, 0)
            @store(last + 8, 0)
            @copy(last, data, length - at)
            data = last
        }
        let low = @load(data)
        let high = @load(data + 8)
        h0 += low & 0x3ffffff
        h1 += (low >> 26) & 0x3ffffff
        h2 += (@shift_right(low, 52) | (high << 12)) & 0x3ffffff
        h3 += (high >> 14) & 0x3ffffff
        h4 += @shift_right(high, 40) + 16777216
        // Sums of five products of 27 and 29 bits.
        let d0 = h0 * r0 + h1 * s4 + h2 * s3 + h3 * s2 + h4 * s1
        let d1 = h0 * r1 + h1 * r0 + h2 * s4 + h3 * s3 + h4 * s2 + (d0 >> 26)
        let d2 = h0 * r2 + h1 * r1 + h2 * r0 + h3 * s4 + h4 * s3 + (d1 >> 26)
        let d3 = h0 * r3 + h1 * r2 + h2 * r1 + h3 * r0 + h4 * s4 + (d2 >> 26)
        let d4 = h0 * r4 + h1 * r3 + h2 * r2 + h3 * r1 + h4 * r0 + (d3 >> 26)
        h0 = (d0 & 0x3ffffff) + (d4 >> 26) * 5
        h1 = (d1 & 0x3ffffff) + (h0 >> 26)
        h0 &= 0x3ffffff
        h2 = d2 & 0x3ffffff
        h3 = d3 & 0x3ffffff
        h4 = d4 & 0x3ffffff
        at += 16
    }
    @store(p + 40, h0)
    @store(p + 48, h1)
    @store(p + 56, h2)
    @store(p + 64, h3)
    @store(p + 72, h4)
}

fn @poly_end(p: int, more: int, tag: int) {
    // Twice, so that every part has 26 bits for sure.
    let mut over = 0
    for i in 0..10 {
        let place = p + 40 + i % 5 * 8
        let part = @load(place) + if i == 5 { over * 5 } else { over }
        @store(place, part & 0x3ffffff)
        over = part >> 26
    }
    @store(p + 40, @load(p + 40) + over * 5)
    // Without 2^130 - 5 when it is not less than that: then 5 more goes beyond 130 bits.
    let other = @scratch(40)
    over = 5
    for i in 0..5 {
        let part = @load(p + 40 + i * 8) + over
        @store(other + i * 8, part & 0x3ffffff)
        over = part >> 26
    }
    let mask = -over
    for i in 0..5 { @store(p + 40 + i * 8, (@load(p + 40 + i * 8) & ~mask) | (@load(other + i * 8) & mask)) }
    let low = (@load(p + 40) | (@load(p + 48) << 26)) | (@load(p + 56) << 52)
    let high = (@shift_right(@load(p + 56), 12) | (@load(p + 64) << 14)) | (@load(p + 72) << 40)
    // Plus the other half of the key, modulo 2^128, in halves as nothing here has a carry.
    let a = (low & 4294967295) + (@load(more) & 4294967295)
    let b = @shift_right(low, 32) + @shift_right(@load(more), 32) + (a >> 32)
    let c = (high & 4294967295) + (@load(more + 8) & 4294967295) + (b >> 32)
    let d = @shift_right(high, 32) + @shift_right(@load(more + 8), 32) + (c >> 32)
    @store(tag, (a & 4294967295) | (b << 32))
    @store(tag + 8, (c & 4294967295) | (d << 32))
}
