// What numbers can do besides + - * /. A part of the runtime of its own, which is only read when a program needs
// one of these functions: see Runtime::needed(). No name in here may be in runtime.pep too.

// Methods of an int

// The number times itself so many times. All products are read without sign, and only the last one gets it back.
fn @int_pow(number: int, power: int, place: int): int {
    if power < 0 { @stop(place, @word("The power of an `int` is not below 0. A fraction needs a `float`: write `x.toFloat().pow(y)`.")) }
    let mut result = 1
    let mut square = if number < 0 { -number } else { number }
    let mut left = power
    let mut isTooLarge = false
    while left > 0 {
        if (left & 1) == 1 {
            if @high(result, square) != 0 { isTooLarge = true }
            result *= square
        }
        left >>= 1
        if left > 0 && @high(square, square) != 0 {
            // Unless it is all over, as with 0 and 1, whose squares stay small.
            isTooLarge = true
            break
        }
        square *= square
    }
    let isBelow = number < 0 && (power & 1) == 1
    // The smallest int has no counterpart above 0.
    if isTooLarge || (result < 0 && !(isBelow && result == 0x8000000000000000)) { @stop(place, @word("This result does not fit in an int.")) }
    if isBelow { -result } else { result }
}

fn @check_base(base: int, place: int) {
    if base < 2 || base > 36 { @stop(place, @word("A base goes from 2 to 36.")) }
}

// With the digits 0 to 9 and a to z.
fn @int_in_base(number: int, base: int, place: int): int {
    @check_base(base, place)
    let end = @scratch(72) + 72
    let mut at = end
    // Below 0, as the smallest int has no counterpart above it.
    let mut rest = if number < 0 { number } else { -number }
    while true {
        at -= 1
        let digit = -(rest % base)
        @store_byte(at, digit + if digit > 9 { 87 } else { 48 })
        rest /= base
        if rest == 0 { break }
    }
    if number < 0 {
        at -= 1
        @store_byte(at, 45)
    }
    @copied_text(at, end - at)
}

// Gives where the number is, or 0, as @to_int does.
fn @to_int_in_base(text: int, base: int, place: int): int {
    @check_base(base, place)
    let end = text + 16 + @load(text + 8)
    let mut at = text + 16
    let isNegative = at < end && @load_byte(at) == 45
    if isNegative { at += 1 }
    if at == end { return 0 }
    let smallest = 0x8000000000000000
    let most = smallest / base
    let mut value = 0
    while at < end {
        // A large letter is a small one without this bit, and no digit is.
        let byte = @load_byte(at)
        let digit = if byte < 58 { byte - 48 } else { (byte | 32) - 87 }
        if digit < 0 || digit >= base || (byte > 57 && digit < 10) { return 0 }
        if value < most || (value == most && digit > most * base - smallest) { return 0 }
        value = value * base - digit
        at += 1
    }
    if !isNegative && value == smallest { return 0 }
    let new = @scratch(8)
    @store(new, if isNegative { value } else { -value })
    new
}

// Powers, logarithms and angles
//
// These calculate with whole numbers, so that every processor gives the same. Most work on a wide number: 64 bits of
// which the highest is 1, and an exponent, for number * 2^(exponent - 63). That is eleven bits more than a float has,
// and only the last step, @narrow, rounds. A fraction below 1 is mostly given by its first 64 bits, so that @high is
// the product of two of them. The sums are the plain series of e^x, sin x and so on, cut where the rest no longer
// counts. That takes few terms, as each function first brings its number close to 0.
//
// Word 31 is a second result here too. tests/parts/numbers.php compares all of them with PHP.

// The wide number for a float above 0. Leaves its exponent in word 31.
fn @wide(size: int): int {
    let field = size >> 52
    if field != 0 {
        @set(31, field - 1023)
        return (size << 11) | 0x8000000000000000
    }
    let shift = 63 - @log2(size)
    @set(31, -1011 - shift)
    size << shift
}

// The float nearest to number * 2^(power - 63), where the number may start with zeros. The sign is 0 or the highest bit.
fn @narrow(sign: int, number: int, power: int): int {
    let zeros = 63 - @log2(number)
    let wide = number << zeros
    let exponent = power - zeros
    if exponent > 1023 { return sign | 0x7ff0000000000000 }
    // Near 0 there are fewer bits.
    let dropped = if exponent < -1022 { -1011 - exponent } else { 11 }
    if dropped > 63 { return sign | if dropped == 64 && wide != 0x8000000000000000 { 1 } else { 0 } }
    let kept = @shift_right(wide, dropped)
    // Of what is dropped the highest bit is a half. That alone is right in the middle, and then the even one counts.
    let rest = wide << (64 - dropped)
    let up = if rest >= 0 { 0 } else if rest != 0x8000000000000000 { 1 } else { kept & 1 }
    sign | (kept + up + if exponent < -1022 { 0 } else { (exponent + 1022) << 52 })
}

// The upper word of (high, low) * 2^by, for by from -63 to 63. Leaves in word 31 what came out at the top.
fn @shifted(high: int, low: int, by: int): int {
    if by > 0 {
        @set(31, @shift_right(high, 64 - by))
        return (high << by) | @shift_right(low, 64 - by)
    }
    @set(31, 0)
    @shift_right(high, -by)
}

// The upper half of a product of two numbers of 128 bits. Leaves its lower word in word 31. It is at most 3 too small.
fn @long_product(high: int, low: int, otherHigh: int, otherLow: int): int {
    let first = @high(high, otherLow)
    let second = @high(low, otherHigh)
    let some = high * otherHigh + first
    let all = some + second
    @set(31, all)
    @high(high, otherHigh) + if @is_below(some, first) { 1 } else { 0 } + if @is_below(all, second) { 1 } else { 0 }
}

// 2^fraction, times 2^63. It is e^z, with z the fraction times the logarithm of 2.
fn @two_to(fraction: int): int {
    let z = @high(fraction, 0xb17217f7d1cf79ab)
    0x8000000000000000 + @high(z, 0x8000000000000000 + @high(z, 0x4000000000000000 + @high(z, 0x1555555555555555 + @high(z,
        0x555555555555555 + @high(z, 0x111111111111111 + @high(z, 0x2d82d82d82d82d + @high(z, 0x6806806806806 + @high(z,
        0xd00d00d00d00 + @high(z, 0x171de3a556c7 + @high(z, 0x24fc9f6ef13 + @high(z, 0x35cc8acfea + @high(z,
        0x47bb63bfe + @high(z, 0x5849184e + @high(z, 0x64e5d2a + @high(z, 0x6b9fcf + @high(z,
        0x6b9fc + @high(z, 0x654b + @high(z, 0x5a0))))))))))))))))))
}

// 2^p or 2^-p, for p = (high, low) * 2^(exponent - 126).
fn @power_of_two_at(sign: int, isBelow: bool, high: int, low: int, exponent: int): int {
    if exponent > 10 { return sign | if isBelow { 0 } else { 0x7ff0000000000000 } }
    if exponent < -60 { return sign | 0x3ff0000000000000 }
    let fraction = @shifted(high, low, exponent + 2)
    let whole = @get(31)
    if !isBelow { return @narrow(sign, @two_to(fraction), whole) }
    // 2^-2.3 is 2^-3 * 2^0.7.
    @narrow(sign, @two_to(-fraction), if fraction == 0 { -whole } else { -whole - 1 })
}

fn @float_exp(bits: int): int {
    let size = bits & 0x7fffffffffffffff
    if size > 0x7ff0000000000000 { return bits }
    if size == 0 { return 0x3ff0000000000000 }
    let number = @wide(size)
    let exponent = @get(31)
    // e^x is 2^(x / ln 2), and these are the 128 bits of 1 / ln 2.
    let carried = @high(number, 0xbe87fed0691d3e88)
    let low = number * 0xb8aa3b295c17f0bb + carried
    let high = @high(number, 0xb8aa3b295c17f0bb) + if @is_below(low, carried) { 1 } else { 0 }
    @power_of_two_at(0, bits < 0, high, low, exponent)
}

// The logarithms of 2 and of e that belong to each, times 2^63.
fn @float_log(bits: int): int { @logarithm(bits, 0x58b90bfbe8e7bcd5, 0x8000000000000000) }

fn @float_log2(bits: int): int { @logarithm(bits, 0x8000000000000000, 0xb8aa3b295c17f0bb) }

fn @float_log10(bits: int): int { @logarithm(bits, 0x268826a13ef3fde6, 0x3796f62a4dca1c65) }

// All logarithms take x as m * 2^two, with m on both sides of 1: from 0.707 to 1.414. Then ln m is
// 2 * (s + s^3 / 3 + s^5 / 5 + ...) for s = (m - 1) / (m + 1), which is at most 0.172.
fn @logarithm(bits: int, ofTwo: int, ofE: int): int {
    let size = bits & 0x7fffffffffffffff
    if size == 0 { return 0xfff0000000000000 }
    if size > 0x7ff0000000000000 || bits == 0x7ff0000000000000 { return bits }
    if bits < 0 { return 0x7ff8000000000000 }
    let number = @wide(size)
    let isBelow = @is_below_one(number)
    let two = @get(31) + if isBelow { 1 } else { 0 }
    let sign = if two < 0 || (two == 0 && isBelow) { 0x8000000000000000 } else { 0 }
    let times = if two < 0 { -two } else { two }
    // In units of 2^-63.
    let mut high = @high(times, ofTwo)
    let mut low = times * ofTwo
    let over = @from_one(number, isBelow)
    if over != 0 {
        let by = @get(31)
        // s * 2^(64 + by)
        let s = @divide(over, 0, @and_one(number, isBelow))
        let z = if by > 31 { 0 } else { @shift_right(@high(s, s), by * 2) }
        let half = @shift_right(s, 1)
        let sum = half + @high(half, @high(z, 0x5555555555555555 + @high(z, 0x3333333333333333 + @high(z, 0x2492492492492492 + @high(z, 0x1c71c71c71c71c71 + @high(z,
        0x1745d1745d1745d1 + @high(z, 0x13b13b13b13b13b1 + @high(z, 0x1111111111111111 + @high(z, 0xf0f0f0f0f0f0f0f + @high(z,
        0xd79435e50d79435 + @high(z, 0xc30c30c30c30c30 + @high(z, 0xb21642c8590b216 + @high(z, 0xa3d70a3d70a3d70 + @high(z,
        0x97b425ed097b425))))))))))))))
        let zeros = 63 - @log2(sum)
        // The logarithm of m, times 2^(61 + zeros + by).
        let part = @high(sum << zeros, ofE)
        if two == 0 { return @narrow(sign, part, 2 - zeros - by) }
        let less = zeros + by - 2
        let more = if less > 63 { 0 } else { @shift_right(part, less) }
        if isBelow == (two > 0) {
            if @is_below(low, more) { high -= 1 }
            low -= more
        } else {
            low += more
            if @is_below(low, more) { high += 1 }
        }
    }
    if high == 0 { return if low == 0 { 0 } else { @narrow(sign, low, 0) } }
    let up = 63 - @log2(high)
    @narrow(sign, @shifted(high, low, up), 64 - up)
}

// Whether m is the wide number / 2^64, which is below 1, and not the number / 2^63: from the root of 2 on.
fn @is_below_one(number: int): bool { @is_below(0xb504f333f9de6484, number) }

// The distance from m to 1, moved up to 63 bits, or 0. Leaves in word 31 how far, so that this / @and_one is s * 2^by.
fn @from_one(number: int, isBelow: bool): int {
    let distance = @shift_right(if isBelow { -number } else { number - 0x8000000000000000 }, 1)
    if distance == 0 { return 0 }
    let by = 62 - @log2(distance)
    @set(31, by)
    distance << by
}

fn @and_one(number: int, isBelow: bool): int { @shift_right(number, 1) + if isBelow { 0x8000000000000000 } else { 0x4000000000000000 } }

fn @float_pow(x: int, y: int): int {
    let one = 0x3ff0000000000000
    let inf = 0x7ff0000000000000
    let size = x & 0x7fffffffffffffff
    let power = y & 0x7fffffffffffffff
    if power == 0 || x == one { return one }
    if size > inf || power > inf { return 0x7ff8000000000000 }
    if power == inf { return if size == one { one } else if (size > one) == (y > 0) { inf } else { 0 } }
    // A number below 0 has only whole powers, and the odd ones are below 0 as well.
    let times = @wide(power)
    let powerAt = @get(31)
    let isWhole = powerAt > 62 || (powerAt >= 0 && (times << (powerAt + 1)) == 0)
    let isOdd = isWhole && powerAt < 63 && (@shift_right(times, 63 - powerAt) & 1) == 1
    let sign = if x < 0 && isOdd { 0x8000000000000000 } else { 0 }
    if size == 0 || size == inf { return sign | if (size == 0) == (y < 0) { inf } else { 0 } }
    if x < 0 && !isWhole { return 0x7ff8000000000000 }
    if size == one { return sign | one }
    // x^y is 2^(y * log2 x). The product can be up to 1075, so the logarithm needs more than 64 bits: it is (high, low) * 2^(at - 127).
    let number = @wide(size)
    let isBelow = @is_below_one(number)
    let two = @get(31) + if isBelow { 1 } else { 0 }
    let high = @long_log2(number, isBelow, if two < 0 { -two } else { two }, isBelow == (two > 0))
    let low = @get(32)
    let at = @get(31)
    let carried = @high(low, times)
    let middle = high * times + carried
    let top = @high(high, times) + if @is_below(middle, carried) { 1 } else { 0 }
    @power_of_two_at(sign, (two < 0 || (two == 0 && isBelow)) != (y < 0), top, middle, at + powerAt)
}

// `two` plus or minus the logarithm of m, as in @logarithm but with 128 bits. Leaves the second word in word 32, and the exponent in word 31.
fn @long_log2(number: int, isBelow: bool, two: int, isLess: bool): int {
    let over = @from_one(number, isBelow)
    if over == 0 {
        let zeros = 63 - @log2(two)
        @set(32, 0)
        @set(31, 63 - zeros)
        return two << zeros
    }
    let by = @get(31)
    let under = @and_one(number, isBelow)
    let s = @divide(over, 0, under)
    let sLow = @divide(-(s * under), 0, under)
    // s^2 / 3 with all bits, and then the rest of the sum, which is 200 times smaller.
    let square = @long_product(s, sLow, s, sLow)
    let mut third = @divide(0, square, 3)
    let mut thirdLow = @divide(square - third * 3, @get(31), 3)
    let mut sum = 0
    let mut sumLow = 0
    if by < 32 {
        let z = @shift_right(square, by * 2)
        let rest = @high(@high(square, square), 0x3333333333333333 + @high(z, 0x2492492492492492 + @high(z, 0x1c71c71c71c71c71 + @high(z, 0x1745d1745d1745d1 + @high(z,
        0x13b13b13b13b13b1 + @high(z, 0x1111111111111111 + @high(z, 0xf0f0f0f0f0f0f0f + @high(z, 0xd79435e50d79435 + @high(z,
        0xc30c30c30c30c30 + @high(z, 0xb21642c8590b216 + @high(z, 0xa3d70a3d70a3d70 + @high(z, 0x97b425ed097b425))))))))))))
        let restLow = rest << (64 - by * 2)
        thirdLow += restLow
        third += @shift_right(rest, by * 2) + if @is_below(thirdLow, restLow) { 1 } else { 0 }
        sum = @shift_right(third, by * 2)
        sumLow = (third << (64 - by * 2)) | @shift_right(thirdLow, by * 2)
    } else {
        sumLow = @shift_right(third, by * 2 - 64)
    }
    let half = @shift_right(s, 1)
    let halfLow = (s << 63) | @shift_right(sLow, 1)
    let more = @long_product(half, halfLow, sum, sumLow)
    let allLow = halfLow + @get(31)
    let all = half + more + if @is_below(allLow, halfLow) { 1 } else { 0 }
    // From the logarithm to base e to that to base 2.
    let mut high = @long_product(all, allLow, 0xb8aa3b295c17f0bb, 0xbe87fed0691d3e88)
    let mut low = @get(31)
    let mut at = 2 - by
    if two != 0 {
        let less = by + 8
        low = (high << (64 - less)) | @shift_right(low, less)
        high = @shift_right(high, less)
        if isLess {
            high = (two << 53) - high - if low == 0 { 0 } else { 1 }
            low = -low
        } else {
            high += two << 53
        }
        at = 10
    }
    let zeros = 63 - @log2(high)
    let result = @shifted(high, low, zeros)
    @set(32, low << zeros)
    @set(31, at - zeros)
    result
}

// An angle of any size as what it is from the nearest quarter of a circle, at most pi / 4: that as a wide number. Leaves
// in word 31 three things: the lowest bit says whether it is below that quarter, two say which one, and the rest is the exponent.
fn @from_quarter(size: int): int {
    let number = @wide(size)
    let exponent = @get(31)
    if size < 0x3fe921fb54442d18 {
        @set(31, exponent << 3)
        return number
    }
    // Times 2 / pi, of which only the bits count that are not multiples of a whole circle.
    let isLarge = exponent > 62
    let first = if isLarge { @bits_of_angle(exponent - 61) } else { 0xa2f9836e4e441529 }
    let second = if isLarge { @bits_of_angle(exponent + 3) } else { 0xfc2757d1f534ddc0 }
    let third = if isLarge { @bits_of_angle(exponent + 67) } else { 0xdb6295993c439041 }
    let carried = @high(number, third)
    let low = number * second + carried
    let more = @high(number, second) + if @is_below(low, carried) { 1 } else { 0 }
    let middle = number * first + more
    let high = @high(number, first) + if @is_below(middle, more) { 1 } else { 0 }
    let mut part = if isLarge { @shifted(middle, low, 2) } else { @shifted(high, middle, exponent + 1) }
    let mut quarters = @get(31)
    let mut partLow = if isLarge { low << 2 } else { @shifted(middle, low, exponent + 1) }
    let isOver = part < 0
    if isOver {
        quarters += 1
        partLow = -partLow
        part = -part - if partLow == 0 { 0 } else { 1 }
    }
    // No float is so close to a quarter that the first word would be 0.
    let zeros = 63 - @log2(part)
    let angle = @high(@shifted(part, partLow, zeros), 0xc90fdaa22168c234)
    let isShort = angle > 0
    @set(31, ((-zeros - if isShort { 1 } else { 0 }) << 3) | ((quarters & 3) << 1) | if isOver { 1 } else { 0 })
    if isShort { angle << 1 } else { angle }
}

// 64 of the bits of 2 / pi, from this one on. In front are four zeros. The largest float needs 1154 of them.
fn @bits_of_angle(from: int): int {
    let digits = @word("0a2f9836e4e441529fc2757d1f534ddc0db6295993c439041fe5163abdebbc561b7246e3a424dd2e006492eea09d1921cfe1deb1cb129a73ee88235f52ebb4484e99c7026b45f7e413991d639835339f49c845f8bbdf9283b1ff897ffde05980fef2f118b5a0a6d1f6d367ecf27cb09b74f463f669e5fea2d7527bac7ebe5f17b3d0739f78a5292ea6bfb5fb11f8d5d0856033046fc7b6babf0c") + 16 + (from >> 2)
    let mut bits = 0
    for i in 0..16 { bits = (bits << 4) | @angle_digit(@load_byte(digits + i)) }
    let more = from & 3
    if more == 0 { bits } else { (bits << more) | (@angle_digit(@load_byte(digits + 16)) >> (4 - more)) }
}

fn @angle_digit(byte: int): int { if byte < 58 { byte - 48 } else { byte - 87 } }

// The square of a wide number below 1, times 2^64.
fn @square(number: int, exponent: int): int {
    let by = -2 * exponent - 2
    if by > 63 { 0 } else { @shift_right(@high(number, number), by) }
}

// With the exponent that the angle has.
fn @sine(number: int, exponent: int): int {
    let z = @square(number, exponent)
    number - @high(number, @high(z, 0x2aaaaaaaaaaaaaaa - @high(z, 0x222222222222222 - @high(z, 0xd00d00d00d00d - @high(z, 0x2e3bc74aad8e - @high(z,
        0x6b99159fd5 - @high(z, 0xb092309d - @high(z, 0xd73f9f - @high(z, 0xca96 - @high(z,
        0x97))))))))))
}

// Leaves its exponent in word 31.
fn @cosine(number: int, exponent: int): int {
    let z = @square(number, exponent)
    let less = @high(z, 0x8000000000000000 - @high(z, 0xaaaaaaaaaaaaaaa - @high(z, 0x5b05b05b05b05b - @high(z, 0x1a01a01a01a01 - @high(z,
        0x49f93edde27 - @high(z, 0x8f76c77fc - @high(z, 0xc9cba54 - @high(z, 0xd73f9 - @high(z,
        0xb41 - @high(z, 0x7))))))))))
    @set(31, if less == 0 { 0 } else { -1 })
    if less == 0 { 0x8000000000000000 } else { -less }
}

fn @float_sin(bits: int): int {
    if (bits & 0x7fffffffffffffff) == 0 { bits } else { @on_circle(bits & 0x7fffffffffffffff, 0, bits & 0x8000000000000000) }
}

// It is the sine a quarter further on.
fn @float_cos(bits: int): int {
    if (bits & 0x7fffffffffffffff) == 0 { 0x3ff0000000000000 } else { @on_circle(bits & 0x7fffffffffffffff, 1, 0) }
}

fn @on_circle(size: int, further: int, sign: int): int {
    if size >= 0x7ff0000000000000 { return 0x7ff8000000000000 }
    let number = @from_quarter(size)
    let found = @get(31)
    let quarters = (found >> 1) + further
    // The other half of the circle is below 0.
    let half = (quarters << 62) & 0x8000000000000000
    if (quarters & 1) == 1 {
        let cosine = @cosine(number, found >> 3)
        return @narrow(sign ^ half, cosine, @get(31))
    }
    @narrow(sign ^ half ^ (found << 63), @sine(number, found >> 3), found >> 3)
}

fn @float_tan(bits: int): int {
    let size = bits & 0x7fffffffffffffff
    if size == 0 { return bits }
    if size >= 0x7ff0000000000000 { return 0x7ff8000000000000 }
    let number = @from_quarter(size)
    let found = @get(31)
    let sign = (bits & 0x8000000000000000) ^ (found << 63)
    let cosine = @cosine(number, found >> 3)
    let cosineAt = @get(31)
    let mut sine = @sine(number, found >> 3)
    let mut sineAt = found >> 3
    if sine > 0 {
        sine <<= 1
        sineAt -= 1
    }
    // A quarter further on it is -1 / tan.
    if (found & 2) == 0 {
        @narrow(sign, @divide(@shift_right(sine, 1), 0, cosine), sineAt - cosineAt)
    } else {
        @narrow(sign ^ 0x8000000000000000, @divide(@shift_right(cosine, 1), 0, sine), cosineAt - sineAt)
    }
}

fn @float_atan(bits: int): int { @float_atan2(bits, 0x3ff0000000000000) }

// The angle of the point (x, y), from -pi to pi. That is the angle a of the smaller by the larger of the two, or
// pi / 2 - a, or pi less that. In turn a is one of the angles for 0, 1/2 and 1, and a little more or less.
fn @float_atan2(y: int, x: int): int {
    let inf = 0x7ff0000000000000
    let up = y & 0x7fffffffffffffff
    let side = x & 0x7fffffffffffffff
    if up > inf || side > inf { return 0x7ff8000000000000 }
    let sign = y & 0x8000000000000000
    if up == 0 || (side == inf && up != inf) { return sign | if x < 0 { 0x400921fb54442d18 } else { 0 } }
    if side == 0 || (up == inf && side != inf) { return sign | 0x3ff921fb54442d18 }
    if up == inf { return sign | if x < 0 { 0x4002d97c7f3321d2 } else { 0x3fe921fb54442d18 } }
    let isSteep = up > side
    let large = @wide(if isSteep { up } else { side })
    let mut at = @get(31)
    let mut small = @wide(if isSteep { side } else { up })
    at = @get(31) - at
    let mut under = large
    // Times 2^62, as all angles that are added up here.
    let mut angle = 0
    let mut isLess = false
    if at > -3 {
        // Not a bit is lost: the last eleven are always 0.
        let a = @shift_right(small, 4 - at)
        let b = @shift_right(large, 4)
        if a * 4 >= b {
            // From tan(a - c) = (tan a - tan c) / (1 + tan a * tan c).
            let isHalf = a * 4 < b * 3
            angle = if isHalf { 0x1dac670561bb4f68 } else { 0x3243f6a8885a308d }
            small = if isHalf { a * 2 - b } else { a - b }
            under = if isHalf { b * 2 + a } else { a + b }
            isLess = small < 0
            if isLess { small = -small }
            if small != 0 {
                let zeros = 63 - @log2(small)
                let underZeros = 63 - @log2(under)
                small <<= zeros
                under <<= underZeros
                at = underZeros - zeros
            }
        }
    }
    let mut more = 0
    if small != 0 {
        let ratio = @divide(@shift_right(small, 1), 0, under)
        let z = @square(ratio, at)
        more = ratio - @high(ratio, @high(z, 0x5555555555555555 - @high(z, 0x3333333333333333 - @high(z, 0x2492492492492492 - @high(z, 0x1c71c71c71c71c71 - @high(z,
        0x1745d1745d1745d1 - @high(z, 0x13b13b13b13b13b1 - @high(z, 0x1111111111111111 - @high(z, 0xf0f0f0f0f0f0f0f - @high(z,
        0xd79435e50d79435 - @high(z, 0xc30c30c30c30c30 - @high(z, 0xb21642c8590b216 - @high(z, 0xa3d70a3d70a3d70 - @high(z,
        0x97b425ed097b425 - @high(z, 0x8d3dcb08d3dcb08 - @high(z, 0x842108421084210))))))))))))))))
    }
    if angle == 0 && !isSteep && x > 0 { return @narrow(sign, more, at) }
    more = if at < -62 { 0 } else { @shift_right(more, 1 - at) }
    angle += if isLess { -more } else { more }
    if isSteep { angle = 0x6487ed5110b4611a - angle }
    if x < 0 { angle = 0xc90fdaa22168c234 - angle }
    @narrow(sign, angle, 1)
}

// What is left of x after taking y out of it as often as it fits. Nothing is rounded.
fn @float_remainder(x: int, y: int, place: int): int {
    let size = x & 0x7fffffffffffffff
    let by = y & 0x7fffffffffffffff
    if by == 0 { @stop(place, @word("Division by zero.")) }
    if size >= 0x7ff0000000000000 || by > 0x7ff0000000000000 { return 0x7ff8000000000000 }
    if size < by { return x }
    let sign = x & 0x8000000000000000
    let divisor = @wide(by)
    let at = @get(31)
    let mut rest = @wide(size)
    let mut left = @get(31) - at
    if !@is_below(rest, divisor) { rest -= divisor }
    while left > 0 && rest != 0 {
        let step = if left > 63 { 63 } else { left }
        let low = rest << step
        rest = low - @divide(@shift_right(rest, 64 - step), low, divisor) * divisor
        left -= step
    }
    if rest == 0 { sign } else { @narrow(sign, rest, at) }
}

// Exactly so many digits after the point, as number_format of PHP gives them: 1.005 is meant to be in the middle
// between 1.00 and 1.01, although the float is a little less.
fn @float_format(bits: int, digits: int, place: int): int {
    if digits < 0 || digits > 100 { @stop(place, @word("A float is shown with 0 to 100 digits after its point.")) }
    let size = bits & 0x7fffffffffffffff
    if size >= 0x7ff0000000000000 { return @float_text(bits) }
    let number = @float_rounded(@value(size), digits)
    let isBelow = bits < 0 && number != 0
    // From 10^15 on it has no digits to spare, and all of them have to be looked at.
    let whole = if digits < 23 { @get(32) } else { 1000000000000000 }
    let shown = if whole < 1000000000000000 { @int_text(whole) } else { @float_digits_to(number, digits) }
    // Zeros before it, so that there is a digit before the point.
    let count = @load(shown + 8)
    let zeros = if count > digits { 0 } else { digits + 1 - count }
    let new = @scratch(16 + 2 + zeros + count)
    @store(new, 0)
    let mut to = new + 16
    if isBelow {
        @store_byte(to, 45)
        to += 1
    }
    @fill(to, 48, zeros)
    @copy(to + zeros, shown + 16, count)
    to += zeros + count
    if digits > 0 {
        for i in 0..digits { @store_byte(to - i, @load_byte(to - i - 1)) }
        @store_byte(to - digits, 46)
        to += 1
    }
    @store(new + 8, to - new - 16)
    new
}

// To the nearest float with so many digits after its point. Leaves that number without its point in word 32, or a
// large one when there are no such digits in it.
fn @float_rounded(value: float, digits: int): int {
    @set(32, 1000000000000000)
    // Up to 10^22 each is exact.
    let mut ten = 1.0
    if digits < 23 {
        for i in 0..digits { ten *= 10.0 }
    } else {
        // 10^23 is nearly in the middle between two floats, and PHP has the other one.
        ten = @value(@float_near(1, digits) + @get(31) + if digits == 23 { 1 } else { 0 })
    }
    // Cutting can give one too few, as the product is rounded. Then the way back shows it.
    let mut whole = (value * ten).floor()
    if digits == 0 && whole == value {
        if whole < 1e15 { @set(32, whole.toInt()) }
        return @word(value)
    }
    if (whole + 1.0) / ten == value { whole += 1.0 }
    // From 2^52 on a float has no half, and `whole + 0.5` would be `whole` again.
    if !(whole < 4503599627370496.0) { return @word(value) }
    if value >= (whole + 0.5) / ten { whole += 1.0 }
    let number = whole.toInt()
    @set(32, number)
    if digits < 23 { return @word(whole / ten) }
    let text = @scratch(32)
    let end = @write_bytes(@write_json_int(text, number), @word("e-"))
    @read_float(text, @write_json_int(end, digits))
}

// A float above 0 times 10^digits, as a text of all its digits before the point. In the middle the even one counts.
fn @float_digits_to(bits: int, digits: int): int {
    if bits == 0 { return @word("0") }
    let field = bits >> 52
    let fraction = bits & 0xfffffffffffff
    let all = if field == 0 { @exact_digits(fraction, -1074) } else { @exact_digits(fraction | 0x10000000000000, field - 1075) }
    let count = @load(all + 8)
    let kept = @get(31) + 1 + digits
    if kept < 0 { return @word("0") }
    // With a zero before them, for what may carry over.
    let new = @scratch(17 + kept)
    @store(new, 0)
    @store(new + 8, 1 + kept)
    @fill(new + 16, 48, 1 + kept)
    @copy(new + 17, all + 16, if kept < count { kept } else { count })
    if kept < count {
        let next = @load_byte(all + 16 + kept)
        let mut isMore = next > 53 || (next == 53 && (@load_byte(new + 16 + kept) & 1) == 1)
        if next == 53 {
            for i in kept + 1..count { if @load_byte(all + 16 + i) != 48 { isMore = true } }
        }
        let mut at = new + 16 + kept
        while isMore {
            let digit = @load_byte(at)
            isMore = digit == 57
            @store_byte(at, if isMore { 48 } else { digit + 1 })
            at -= 1
        }
    }
    if kept == 0 || @load_byte(new + 16) != 48 { return new }
    @part(new, 1, 1 + kept)
}
