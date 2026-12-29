// What TLS does with keys: agreeing on a secret with X25519 (RFC 7748) or P-256, and checking signatures of RSA (RFC 8017) and
// of ECDSA (FIPS 186-5) with P-256 and P-384. All of it is arithmetic with large numbers.
//
// A large number is a row of parts of 28 bits, the lowest first, each in a word of its own. So a product of two parts
// has 56 bits, and 64 of them can be added up before anything has to be carried on.
//
// What is done with the secret of this side, @x25519 and @curve_times, takes the same steps for every secret and
// chooses with masks. Checking a signature only knows what everybody may know, and takes shorter ways.

// Numbers modulo another one
//
// About that other one, `m`: 0 how many parts it has, 8 its lowest part turned into what Montgomery's way needs, 16 where it
// is, 24 the square of R, 32 R, which is what 1 looks like, 40 and 48 room to calculate in, 56 how many bytes it has. R is 2 to the 28 times
// the parts. A number x is kept as x * R, and then a product needs no division: P. L. Montgomery, "Modular
// multiplication without trial division", 1985. It has to be odd.

fn @modulus(from: int, length: int): int {
    let mut bits = length * 8
    let mut skipped = 0
    while @load_byte(from + skipped) == 0 { skipped += 1 }
    bits -= skipped * 8 + 7 - @log2(@load_byte(from + skipped))
    // With at least one bit more than it needs, for sums.
    let k = bits / 28 + 1
    let m = @scratch(64)
    let n = @scratch(k * 8)
    @number(n, k, from, length)
    @store(m, k)
    @store(m + 16, n)
    @store(m + 24, @scratch(k * 8))
    @store(m + 32, @scratch(k * 8))
    @store(m + 40, @scratch(k * 8 + 8))
    @store(m + 48, @scratch(k * 8))
    @store(m + 56, length)
    // One divided by the lowest part, modulo 2^28: each round doubles how many bits are right.
    let low = @load(n)
    let mut inverse = low
    for i in 0..5 { inverse = inverse * (2 - low * inverse) }
    @store(m + 8, (-inverse) & 268435455)
    // R: from the largest power of two below the modulus, doubled.
    let one = @load(m + 32)
    for i in 0..k { @store(one + i * 8, 0) }
    @store(one + (bits - 1) / 28 * 8, @double(1, (bits - 1) % 28))
    for i in bits - 1..k * 28 { @sum(m, one, one, one) }
    // The square of R is what R itself looks like, and that is a power of two: by squares and doubles.
    let square = @load(m + 24)
    @copy(square, one, k * 8)
    let power = k * 28
    for i in 0..@log2(power) + 1 {
        @product(m, square, square, square)
        if (power >> (@log2(power) - i)) % 2 == 1 { @sum(m, square, square, square) }
    }
    m
}

// Bytes, the highest first, as parts. False when it is too large for so many.
fn @number(to: int, k: int, from: int, length: int): bool {
    let mut part = 0
    let mut bits = 0
    let mut at = 0
    let mut lost = 0
    for i in 0..length {
        part |= @load_byte(from + length - 1 - i) << bits
        bits += 8
        if bits >= 28 {
            if at < k { @store(to + at * 8, part & 268435455) } else { lost |= part & 268435455 }
            at += 1
            part = part >> 28
            bits -= 28
        }
    }
    while at < k {
        @store(to + at * 8, part)
        part = 0
        at += 1
    }
    (lost | part) == 0
}

fn @number_bytes(to: int, length: int, from: int, k: int) {
    let mut part = 0
    let mut bits = 0
    let mut at = 0
    for i in 0..length {
        if bits < 8 && at < k {
            part |= @load(from + at * 8) << bits
            bits += 28
            at += 1
        }
        @store_byte(to + length - 1 - i, part & 255)
        part = part >> 8
        bits -= 8
    }
}

// to = a * b / R. Row by row: a part of a times all of b, and as often the modulus as makes the lowest part zero, which
// then falls away. The first number may be as large as R, the second has to be less than the modulus.
fn @product(m: int, to: int, a: int, b: int) {
    let k = @load(m)
    let turned = @load(m + 8)
    // An item of a list comes after 16 other bytes.
    let n = @load(m + 16) - 16
    let t = @load(m + 40) - 16
    let other = b - 16
    for j in 0..k { @set_item(t, j, 0) }
    for i in 0..k {
        let x = @load(a + i * 8)
        let low = @load(t + 16) + x * @load(b)
        let q = (low * turned) & 268435455
        let over = (low + q * @load(n + 16)) >> 28
        for j in 1..k { @set_item(t, j - 1, @item(t, j) + x * @item(other, j) + q * @item(n, j)) }
        @store(t + 16, @load(t + 16) + over)
        @set_item(t, k - 1, 0)
        if (i & 31) == 31 { @carry(t, k - 1) }
    }
    @carry(t, k - 1)
    @reduce(m, to)
}

// Leaves 28 bits in each part, and all the rest in the last.
fn @carry(t: int, last: int) {
    let mut over = 0
    for j in 0..last {
        let part = @item(t, j) + over
        @set_item(t, j, part & 268435455)
        over = part >> 28
    }
    @set_item(t, last, @item(t, last) + over)
}

// What is in the room, less than twice the modulus, without it if that is possible. The same steps either way.
fn @reduce(m: int, to: int) {
    let k = @load(m)
    let n = @load(m + 16) - 16
    let t = @load(m + 40) - 16
    let less = @load(m + 48) - 16
    let mut over = 0
    for i in 0..k {
        let part = @item(t, i) - @item(n, i) + over
        @set_item(less, i, part & 268435455)
        over = part >> 28
    }
    // -1 when it was less than the modulus already, or else 0.
    let result = to - 16
    for i in 0..k {
        let part = @item(less, i)
        @set_item(result, i, part ^ ((part ^ @item(t, i)) & over))
    }
}

fn @sum(m: int, to: int, a: int, b: int) {
    let k = @load(m)
    let t = @load(m + 40) - 16
    let mut over = 0
    for i in 0..k {
        let part = @load(a + i * 8) + @load(b + i * 8) + over
        @set_item(t, i, part & 268435455)
        over = part >> 28
    }
    @reduce(m, to)
}

fn @difference(m: int, to: int, a: int, b: int) {
    let k = @load(m)
    let n = @load(m + 16)
    let t = @load(m + 40) - 16
    let mut over = 0
    for i in 0..k {
        let part = @load(a + i * 8) - @load(b + i * 8) + over
        @set_item(t, i, part & 268435455)
        over = part >> 28
    }
    // Below zero: once the modulus more.
    let mask = over
    over = 0
    for i in 0..k {
        let part = @item(t, i) + (@load(n + i * 8) & mask) + over
        @store(to + i * 8, part & 268435455)
        over = part >> 28
    }
}

// to = a to the power of these bytes, which are no secret.
fn @power(m: int, to: int, a: int, power: int, length: int) {
    let size = @load(m) * 8
    let base = @scratch(size)
    @copy(base, a, size)
    @copy(to, @load(m + 32), size)
    let mut isFirst = true
    for i in 0..length * 8 {
        if !isFirst { @product(m, to, to, to) }
        if (@load_byte(power + i / 8) >> (7 - i % 8)) % 2 == 1 {
            @product(m, to, to, base)
            isFirst = false
        }
    }
}

// 1 / a, as a to the power of the modulus minus 2. The modulus has to be a prime.
fn @inverse(m: int, to: int, a: int) {
    let k = @load(m)
    let length = @load(m + 56)
    let less = @scratch(k * 8)
    @copy(less, @load(m + 16), k * 8)
    // The lowest part of each prime here is more than 2.
    @store(less, @load(less) - 2)
    let power = @scratch(length)
    @number_bytes(power, length, less, k)
    @power(m, to, a, power, length)
}

// Bytes as a number times R, or 0 when it is not less than the modulus.
fn @residue(m: int, from: int, length: int): int {
    let k = @load(m)
    let x = @scratch(k * 8)
    if !@number(x, k, from, length) || !@is_less(x, @load(m + 16), k) { return 0 }
    @product(m, x, x, @load(m + 24))
    x
}

// And back: the number itself, as bytes.
fn @residue_bytes(m: int, to: int, x: int) {
    let k = @load(m)
    let one = @scratch(k * 8)
    for i in 0..k { @store(one + i * 8, 0) }
    @store(one, 1)
    let plain = @scratch(k * 8)
    @product(m, plain, x, one)
    @number_bytes(to, @load(m + 56), plain, k)
}

// For what is no secret.
fn @is_less(a: int, b: int, k: int): bool {
    for i in 0..k {
        let place = (k - 1 - i) * 8
        let difference = @load(a + place) - @load(b + place)
        if difference != 0 { return difference < 0 }
    }
    false
}

fn @is_zero(a: int, k: int): bool {
    let mut all = 0
    for i in 0..k { all |= @load(a + i * 8) }
    all == 0
}

// Two numbers change places when the mask is -1, and with 0 they do not.
fn @exchange(a: int, b: int, k: int, mask: int) {
    for i in 0..k {
        let both = (@load(a + i * 8) ^ @load(b + i * 8)) & mask
        @store(a + i * 8, @load(a + i * 8) ^ both)
        @store(b + i * 8, @load(b + i * 8) ^ both)
    }
}

// X25519 (RFC 7748): 32 bytes out of a secret and a point, which is 9 to start with.
fn @x25519(secret: int, point: int): int {
    let prime = @scratch(32)
    @fill(prime, 255, 32)
    @store_byte(prime, 127)
    @store_byte(prime + 31, 237)
    let m = @modulus(prime, 32)
    let k = @load(m)
    let size = k * 8
    // Everything here has the lowest byte first.
    let bytes = @scratch(32)
    for i in 0..32 { @store_byte(bytes + i, @load_byte(point + 31 - i)) }
    @store_byte(bytes, @load_byte(bytes) & 127)
    let room = @scratch(size * 11)
    let x1 = room
    let x2 = room + size
    let z2 = room + size * 2
    let x3 = room + size * 3
    let z3 = room + size * 4
    let a = room + size * 5
    let b = room + size * 6
    let c = room + size * 7
    let d = room + size * 8
    let e = room + size * 9
    let factor = room + size * 10
    @number(x1, k, bytes, 32)
    @product(m, x1, x1, @load(m + 24))
    @copy(x2, @load(m + 32), size)
    @fill(z2, 0, size)
    @copy(x3, x1, size)
    @copy(z3, x2, size)
    @fill(factor, 0, size)
    @store(factor, 121665)
    @product(m, factor, factor, @load(m + 24))
    let mut before = 0
    for i in 0..255 {
        let place = 254 - i
        // The secret as the RFC wants it: bit 254 is there, and the lowest three and the highest are not.
        let byte = @load_byte(secret + place / 8)
        let bit = if place == 254 { 1 } else if place < 3 { 0 } else { (byte >> (place % 8)) & 1 }
        @exchange(x2, x3, k, -(before ^ bit))
        @exchange(z2, z3, k, -(before ^ bit))
        before = bit
        @sum(m, a, x2, z2)
        @difference(m, b, x2, z2)
        @sum(m, c, x3, z3)
        @difference(m, d, x3, z3)
        @product(m, d, d, a)
        @product(m, c, c, b)
        @product(m, a, a, a)
        @product(m, b, b, b)
        @sum(m, x3, d, c)
        @product(m, x3, x3, x3)
        @difference(m, z3, d, c)
        @product(m, z3, z3, z3)
        @product(m, z3, z3, x1)
        @product(m, x2, a, b)
        @difference(m, e, a, b)
        @product(m, z2, factor, e)
        @sum(m, z2, z2, a)
        @product(m, z2, z2, e)
    }
    @exchange(x2, x3, k, -before)
    @exchange(z2, z3, k, -before)
    @inverse(m, z2, z2)
    @product(m, x2, x2, z2)
    @residue_bytes(m, bytes, x2)
    let result = @scratch(32)
    for i in 0..32 { @store_byte(result + i, @load_byte(bytes + 31 - i)) }
    result
}

// P-256 and P-384
//
// A curve `c`: 0 its field, 8 its order, both as above, 16 how many bytes a number has, 24 b, 32 the point that all start from,
// 40 room to calculate in. A point is three numbers one after the other, x, y and z, and stands for x / z and y / z. Adding and
// doubling have no exceptions, also not for the point that is zero: J. Renes, C. Costello and L. Batina, "Complete
// addition formulas for prime order elliptic curves", 2016, algorithms 4 and 6.

fn @curve(size: int): int {
    let text = if size == 32 {
        @word("ffffffff00000001000000000000000000000000ffffffffffffffffffffffffffffffff00000000ffffffffffffffffbce6faada7179e84f3b9cac2fc6325515ac635d8aa3a93e7b3ebbd55769886bc651d06b0cc53b0f63bce3c3e27d2604b6b17d1f2e12c4247f8bce6e563a440f277037d812deb33a0f4a13945d898c2964fe342e2fe1a7f9b8ee7eb4a7c0f9e162bce33576b315ececbb6406837bf51f5")
    } else {
        @word("fffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffeffffffff0000000000000000ffffffffffffffffffffffffffffffffffffffffffffffffffffffffc7634d81f4372ddf581a0db248b0a77aecec196accc52973b3312fa7e23ee7e4988e056be3f82d19181d9c6efe8141120314088f5013875ac656398d8a2ed19d2a85c8edd3ec2aefaa87ca22be8b05378eb1c71ef320ad746e1d3b628ba79b9859f741e082542a385502f25dbf55296c3a545e3872760ab73617de4a96262c6f5d9e98bf9292dc29f8f41dbd289a147ce9da3113b5f0b8c00a60b1ce1d7e819d7a431d7c90ea0e5f")
    }
    let all = @from_hex(text) + 16
    let c = @scratch(48)
    let m = @modulus(all, size)
    let bytes = @load(m) * 8
    @store(c, m)
    @store(c + 8, @modulus(all + size, size))
    @store(c + 16, size)
    @store(c + 24, @residue(m, all + size * 2, size))
    let point = @scratch(bytes * 3)
    @copy(point, @residue(m, all + size * 3, size), bytes)
    @copy(point + bytes, @residue(m, all + size * 4, size), bytes)
    @copy(point + bytes * 2, @load(m + 32), bytes)
    @store(c + 32, point)
    @store(c + 40, @scratch(bytes * 8))
    c
}

// The point that somebody sent: 4 and then x and y. Gives 0 when that is no point of the curve.
fn @curve_point(c: int, from: int, length: int): int {
    let size = @load(c + 16)
    if length != size * 2 + 1 || @load_byte(from) != 4 { return 0 }
    let m = @load(c)
    let bytes = @load(m) * 8
    let x = @residue(m, from + 1, size)
    let y = @residue(m, from + 1 + size, size)
    if x == 0 || y == 0 { return 0 }
    // y * y = x * x * x - 3 * x + b
    let left = @scratch(bytes)
    let right = @scratch(bytes)
    @product(m, left, y, y)
    @product(m, right, x, x)
    for i in 0..3 { @difference(m, right, right, @load(m + 32)) }
    @product(m, right, right, x)
    @sum(m, right, right, @load(c + 24))
    @difference(m, left, left, right)
    if !@is_zero(left, @load(m)) { return 0 }
    let point = @scratch(bytes * 3)
    @copy(point, x, bytes)
    @copy(point + bytes, y, bytes)
    @copy(point + bytes * 2, @load(m + 32), bytes)
    point
}

fn @curve_add(c: int, to: int, a: int, b: int) {
    let m = @load(c)
    let size = @load(m) * 8
    let factor = @load(c + 24)
    let t0 = @load(c + 40)
    let t1 = t0 + size
    let t2 = t0 + size * 2
    let t3 = t0 + size * 3
    let t4 = t0 + size * 4
    let x = t0 + size * 5
    let y = t0 + size * 6
    let z = t0 + size * 7
    @product(m, t0, a, b)
    @product(m, t1, a + size, b + size)
    @product(m, t2, a + size * 2, b + size * 2)
    @sum(m, t3, a, a + size)
    @sum(m, t4, b, b + size)
    @product(m, t3, t3, t4)
    @sum(m, t4, t0, t1)
    @difference(m, t3, t3, t4)
    @sum(m, t4, a + size, a + size * 2)
    @sum(m, x, b + size, b + size * 2)
    @product(m, t4, t4, x)
    @sum(m, x, t1, t2)
    @difference(m, t4, t4, x)
    @sum(m, x, a, a + size * 2)
    @sum(m, y, b, b + size * 2)
    @product(m, x, x, y)
    @sum(m, y, t0, t2)
    @difference(m, y, x, y)
    @product(m, z, factor, t2)
    @difference(m, x, y, z)
    @sum(m, z, x, x)
    @sum(m, x, x, z)
    @difference(m, z, t1, x)
    @sum(m, x, t1, x)
    @product(m, y, factor, y)
    @sum(m, t1, t2, t2)
    @sum(m, t2, t1, t2)
    @difference(m, y, y, t2)
    @difference(m, y, y, t0)
    @sum(m, t1, y, y)
    @sum(m, y, t1, y)
    @sum(m, t1, t0, t0)
    @sum(m, t0, t1, t0)
    @difference(m, t0, t0, t2)
    @product(m, t1, t4, y)
    @product(m, t2, t0, y)
    @product(m, y, x, z)
    @sum(m, y, y, t2)
    @product(m, x, t3, x)
    @difference(m, x, x, t1)
    @product(m, z, t4, z)
    @product(m, t1, t3, t0)
    @sum(m, z, z, t1)
    @copy(to, x, size * 3)
}

fn @curve_double(c: int, to: int, a: int) {
    let m = @load(c)
    let size = @load(m) * 8
    let factor = @load(c + 24)
    let t0 = @load(c + 40)
    let t1 = t0 + size
    let t2 = t0 + size * 2
    let t3 = t0 + size * 3
    let x = t0 + size * 5
    let y = t0 + size * 6
    let z = t0 + size * 7
    @product(m, t0, a, a)
    @product(m, t1, a + size, a + size)
    @product(m, t2, a + size * 2, a + size * 2)
    @product(m, t3, a, a + size)
    @sum(m, t3, t3, t3)
    @product(m, z, a, a + size * 2)
    @sum(m, z, z, z)
    @product(m, y, factor, t2)
    @difference(m, y, y, z)
    @sum(m, x, y, y)
    @sum(m, y, x, y)
    @difference(m, x, t1, y)
    @sum(m, y, t1, y)
    @product(m, y, x, y)
    @product(m, x, x, t3)
    @sum(m, t3, t2, t2)
    @sum(m, t2, t2, t3)
    @product(m, z, factor, z)
    @difference(m, z, z, t2)
    @difference(m, z, z, t0)
    @sum(m, t3, z, z)
    @sum(m, z, z, t3)
    @sum(m, t3, t0, t0)
    @sum(m, t0, t3, t0)
    @difference(m, t0, t0, t2)
    @product(m, t0, t0, z)
    @sum(m, y, y, t0)
    @product(m, t0, a + size, a + size * 2)
    @sum(m, t0, t0, t0)
    @product(m, z, t0, z)
    @difference(m, x, x, z)
    @product(m, z, t0, t1)
    @sum(m, z, z, z)
    @sum(m, z, z, z)
    @copy(to, x, size * 3)
}

// The point that is zero.
fn @curve_nothing(c: int): int {
    let m = @load(c)
    let size = @load(m) * 8
    let point = @scratch(size * 3)
    @fill(point, 0, size * 3)
    @copy(point + size, @load(m + 32), size)
    point
}

// A point times a secret of as many bytes as the curve has. For each bit it doubles and adds, and keeps the sum or not.
fn @curve_times(c: int, secret: int, point: int): int {
    let k = @load(@load(c))
    let result = @curve_nothing(c)
    let more = @scratch(k * 24)
    for i in 0..@load(c + 16) * 8 {
        @curve_double(c, result, result)
        @curve_add(c, more, result, point)
        @exchange(result, more, k * 3, -((@load_byte(secret + i / 8) >> (7 - i % 8)) & 1))
    }
    result
}

// x as bytes, or with `isBoth` a 4 and then x and y. 0 for the point that is zero.
fn @curve_bytes(c: int, point: int, isBoth: bool): int {
    let m = @load(c)
    let k = @load(m)
    let size = @load(c + 16)
    if @is_zero(point + k * 16, k) { return 0 }
    let inverse = @scratch(k * 8)
    let number = @scratch(k * 8)
    @inverse(m, inverse, point + k * 16)
    let bytes = @scratch(size * 2 + 1)
    @product(m, number, point, inverse)
    if !isBoth {
        @residue_bytes(m, bytes, number)
        return bytes
    }
    @store_byte(bytes, 4)
    @residue_bytes(m, bytes + 1, number)
    @product(m, number, point + k * 8, inverse)
    @residue_bytes(m, bytes + 1 + size, number)
    bytes
}

// Whether this is a signature by the key, which is a point as bytes. r and s are numbers of any length.
fn @ecdsa(size: int, key: int, keyLength: int, hash: int, hashLength: int, r: int, rLength: int, s: int, sLength: int): bool {
    let c = @curve(size)
    let point = @curve_point(c, key, keyLength)
    if point == 0 { return false }
    let n = @load(c + 8)
    let k = @load(n)
    let r1 = @signature_number(n, size, r, rLength)
    let s1 = @signature_number(n, size, s, sLength)
    if r1 == 0 || s1 == 0 { return false }
    // As many bytes of the hash as the curve has. It may be more than the order, but never twice as much.
    let bytes = @scratch(size)
    @fill(bytes, 0, size)
    if hashLength < size { @copy(bytes + size - hashLength, hash, hashLength) } else { @copy(bytes, hash, size) }
    let e = @scratch(k * 8)
    @number(e, k, bytes, size)
    @product(n, e, e, @load(n + 24))
    let w = @scratch(k * 8)
    @inverse(n, w, s1)
    @product(n, e, e, w)
    @product(n, w, r1, w)
    let first = @scratch(size)
    let second = @scratch(size)
    @residue_bytes(n, first, e)
    @residue_bytes(n, second, w)
    // The first times the start and the second times the key, both at the same time.
    let start = @load(c + 32)
    let both = @scratch(k * 24)
    @curve_add(c, both, start, point)
    let result = @curve_nothing(c)
    for i in 0..size * 8 {
        @curve_double(c, result, result)
        let one = (@load_byte(first + i / 8) >> (7 - i % 8)) & 1
        let two = (@load_byte(second + i / 8) >> (7 - i % 8)) & 1
        if one == 1 && two == 1 { @curve_add(c, result, result, both) } else if one == 1 { @curve_add(c, result, result, start) } else if two == 1 { @curve_add(c, result, result, point) }
    }
    let x = @curve_bytes(c, result, false)
    if x == 0 { return false }
    // The x of the point can be more than the order, and counts modulo that.
    let found = @scratch(k * 8)
    @number(found, k, x, size)
    @product(n, found, found, @load(n + 24))
    @difference(n, found, found, r1)
    @is_zero(found, k)
}

// r or s: not zero and less than the order, or 0.
fn @signature_number(n: int, size: int, from: int, length: int): int {
    let mut start = 0
    while start < length && @load_byte(from + start) == 0 { start += 1 }
    if start == length || length - start > size { return 0 }
    @residue(n, from + start, length - start)
}

// RSA: what the key makes of a signature, as many bytes as the key has, or 0. That is the hash with something around it.
// The other number of the key has at most four bytes: see @certificate_key.
fn @rsa(key: int, keyLength: int, power: int, powerLength: int, from: int, length: int): int {
    // Smaller than any that is still in use, and larger than what is around a hash.
    if length != keyLength || keyLength < 128 || keyLength > 1024 || @load_byte(key) == 0 || @load_byte(key + keyLength - 1) % 2 == 0 { return 0 }
    let m = @modulus(key, keyLength)
    let x = @residue(m, from, length)
    if x == 0 { return 0 }
    @power(m, x, x, power, powerLength)
    let bytes = @scratch(keyLength)
    @residue_bytes(m, bytes, x)
    bytes
}

// RSASSA-PKCS1-v1_5: the whole block is made here and compared, so there is nothing in it to be read in two ways.
fn @rsa_plain(key: int, keyLength: int, power: int, powerLength: int, hash: int, size: int, from: int, length: int): bool {
    let block = @rsa(key, keyLength, power, powerLength, from, length)
    if block == 0 { return false }
    // The names of SHA-256, SHA-384 and SHA-512 with the length of the hash.
    let start = @from_hex(@word("3031300d060960864801650304020105000420")) + 16
    @store_byte(start + 1, size + 17)
    @store_byte(start + 14, if size == 32 { 1 } else if size == 48 { 2 } else { 3 })
    @store_byte(start + 18, size)
    let wanted = @scratch(keyLength)
    @fill(wanted, 255, keyLength)
    @store_byte(wanted, 0)
    @store_byte(wanted + 1, 1)
    @store_byte(wanted + keyLength - size - 20, 0)
    @copy(wanted + keyLength - size - 19, start, 19)
    @copy(wanted + keyLength - size, hash, size)
    @same_bytes(block, wanted, keyLength)
}

// RSASSA-PSS, with as much salt as the hash has bytes, as TLS wants it.
fn @rsa_pss(key: int, keyLength: int, power: int, powerLength: int, hash: int, size: int, from: int, length: int): bool {
    let block = @rsa(key, keyLength, power, powerLength, from, length)
    if block == 0 { return false }
    // One bit less than the key has. Keys here have at least 2048 bits, so there is room.
    let bits = keyLength * 8 - 8 + @log2(@load_byte(key))
    let count = (bits + 7) / 8
    if count < keyLength && @load_byte(block) != 0 { return false }
    let data = block + keyLength - count
    let dataLength = count - size - 1
    if @load_byte(data + count - 1) != 188 { return false }
    let unused = count * 8 - bits
    if (@load_byte(data) >> (8 - unused)) != 0 { return false }
    // The mask is made of the hash that is in there.
    let seed = data + dataLength
    let input = @scratch(size + 4)
    @copy(input, seed, size)
    let mut at = 0
    while at < dataLength {
        @store_four(input + size, at / size)
        let mask = @digest(size, input, size + 4)
        for i in 0..size { if at + i < dataLength { @store_byte(data + at + i, @load_byte(data + at + i) ^ @load_byte(mask + i)) } }
        at += size
    }
    @store_byte(data, @load_byte(data) & (255 >> unused))
    // Zeros, a 1 and the salt.
    let zeros = dataLength - size - 1
    if zeros < 0 { return false }
    let mut isRight = @load_byte(data + zeros) == 1
    for i in 0..zeros { if @load_byte(data + i) != 0 { isRight = false } }
    if !isRight { return false }
    let last = @scratch(8 + size * 2)
    @fill(last, 0, 8)
    @copy(last + 8, hash, size)
    @copy(last + 8 + size, data + zeros + 1, size)
    @same_bytes(@digest(size, last, 8 + size * 2), seed, size)
}
