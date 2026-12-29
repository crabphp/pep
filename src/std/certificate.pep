// Certificates (X.509, RFC 5280): whether the server is the one that its name says.
//
// They are written in DER: one byte for the kind of a thing, its length, and then what it is, with other things in it. All of it
// comes from a stranger, so nothing is read outside of what is there, and everything that has two readings is refused.
//
// A certificate that has been read is 30 words: 0 where it is and 8 how long, 16 and 24 the part of it that is signed, 32 and
// 40 who has signed it, 48 and 56 whose it is, 64 and 72 from when and until when it counts, in digits, 80 the kind of its key: 1
// RSA, 2 P-256, 3 P-384 or 0 for others, 88 and 96 the key, 104 and 112 the other number of an RSA key, 120 how it is signed: 1
// RSA, 2 RSA with PSS, 3 ECDSA, 4 with a hash that is no longer safe or 0, 128 how many bytes the hash has, 136 and 144 the
// signature, 152 whether it may sign others: 1, 0 or -1 when it does not say, 160 how many may come between it and the
// last one, or -1, 168 what its key is for, in bits, or -1, 176 whether it is for servers, 184 and 192 the names it is for, 200
// and 208 the names it may sign for, 216 whether it has a rule that nobody here knows, 224 its version.

// Reading DER

// Where what is in the thing at `at` starts, or 0 when it is not right. Its end is in word 61.
fn @der(at: int, end: int): int {
    if at + 2 > end || (@load_byte(at) & 31) == 31 { return 0 }
    let first = @load_byte(at + 1)
    let mut from = at + 2
    let mut length = first
    if first > 127 {
        let count = first - 128
        if count < 1 || count > 3 || from + count > end { return 0 }
        length = 0
        for i in 0..count { length = length * 256 + @load_byte(from + i) }
        from += count
        // There is one way to write a length: the shortest.
        if length < 128 || (count > 1 && length < @double(1, (count - 1) * 8)) { return 0 }
    }
    if length > end - from { return 0 }
    @set(61, from + length)
    from
}

// The same for a thing that has to be of this kind.
fn @der_of(kind: int, at: int, end: int): int { if at < end && @load_byte(at) == kind { @der(at, end) } else { 0 } }

// Whether the bytes are these, which are written in hexadecimal.
fn @is_hex(from: int, end: int, text: string): bool {
    if end - from != text.len / 2 { return false }
    for i in 0..end - from { if @load_byte(from + i) != @hex_two(@word(text) + 16 + i * 2) { return false } }
    true
}

fn @same_part(a: int, aLength: int, b: int, bLength: int): bool { aLength == bLength && @equal(a, b, aLength) == 1 }

// A whole number that is not below zero, without the zero before it. 0 when it is not right, and its end is in word 61.
fn @der_number(at: int, end: int): int {
    let from = @der_of(2, at, end)
    if from == 0 { return 0 }
    let last = @get(61)
    if last == from || @load_byte(from) > 127 { return 0 }
    if @load_byte(from) != 0 || last == from + 1 { return from }
    if @load_byte(from + 1) < 128 { 0 } else { from + 1 }
}

// The certificate at this place, or 0 when it cannot be read.
fn @certificate(at: int, length: int): int {
    let x = @scratch(240)
    let all = @der_of(48, at, at + length)
    if all == 0 || @get(61) != at + length { return 0 }
    let end = at + length
    let signed = @der_of(48, all, end)
    if signed == 0 { return 0 }
    let signedEnd = @get(61)
    @store(x, at)
    @store(x + 8, length)
    @store(x + 16, all)
    @store(x + 24, signedEnd - all)
    // How it is signed is said twice.
    let way = @der_of(48, signedEnd, end)
    if way == 0 { return 0 }
    let wayEnd = @get(61)
    let bits = @der_of(3, wayEnd, end)
    if bits == 0 || @get(61) != end || end - bits < 2 || @load_byte(bits) != 0 { return 0 }
    @store(x + 136, bits + 1)
    @store(x + 144, end - bits - 1)
    @certificate_way(x, way, wayEnd)
    let mut from = signed
    @store(x + 224, 1)
    let version = @der_of(160, from, signedEnd)
    if version != 0 {
        from = @get(61)
        let number = @der_number(version, from)
        if number == 0 || @get(61) != from || from != number + 1 || @load_byte(number) < 1 || @load_byte(number) > 2 { return 0 }
        @store(x + 224, @load_byte(number) + 1)
    }
    // Its number, which is at most 20 bytes, and for old roots also below zero.
    if @der_of(2, from, signedEnd) == 0 { return 0 }
    from = @get(61)
    let again = @der_of(48, from, signedEnd)
    if again == 0 || !@same_part(from, @get(61) - from, signedEnd, wayEnd - signedEnd) { return 0 }
    from = @get(61)
    if @der_of(48, from, signedEnd) == 0 { return 0 }
    @store(x + 32, from)
    @store(x + 40, @get(61) - from)
    from = @get(61)
    let dates = @der_of(48, from, signedEnd)
    if dates == 0 { return 0 }
    from = @get(61)
    let start = @certificate_time(dates, from)
    if start == 0 { return 0 }
    let stop = @certificate_time(@get(61), from)
    if stop == 0 || @get(61) != from { return 0 }
    @store(x + 64, start)
    @store(x + 72, stop)
    if @der_of(48, from, signedEnd) == 0 { return 0 }
    @store(x + 48, from)
    @store(x + 56, @get(61) - from)
    from = @get(61)
    let key = @der_of(48, from, signedEnd)
    if key == 0 { return 0 }
    from = @get(61)
    if !@certificate_key(x, key, from) { return 0 }
    @store(x + 152, -1)
    @store(x + 160, -1)
    @store(x + 168, -1)
    @store(x + 176, 1)
    @store(x + 184, 0)
    @store(x + 192, 0)
    @store(x + 200, 0)
    @store(x + 208, 0)
    @store(x + 216, 0)
    // Two more numbers that nobody uses.
    if @der_of(129, from, signedEnd) != 0 { from = @get(61) }
    if @der_of(130, from, signedEnd) != 0 { from = @get(61) }
    let more = @der_of(163, from, signedEnd)
    if more != 0 {
        if @get(61) != signedEnd || @load(x + 224) != 3 || !@certificate_rules(x, more, signedEnd) { return 0 }
        from = signedEnd
    }
    if from == signedEnd { x } else { 0 }
}

// How it is signed, from the name of that.
fn @certificate_way(x: int, from: int, end: int) {
    @store(x + 120, 0)
    @store(x + 128, 0)
    let name = @der_of(6, from, end)
    if name == 0 { return }
    let nameEnd = @get(61)
    let hasNothing = nameEnd == end || @is_hex(nameEnd, end, "0500")
    if hasNothing && (@is_hex(name, nameEnd, "2a864886f70d01010b") || @is_hex(name, nameEnd, "2a864886f70d01010c") || @is_hex(name, nameEnd, "2a864886f70d01010d")) {
        @store(x + 120, 1)
        @store(x + 128, (@load_byte(nameEnd - 1) - 9) * 16)
    } else if nameEnd == end && (@is_hex(name, nameEnd, "2a8648ce3d040302") || @is_hex(name, nameEnd, "2a8648ce3d040303") || @is_hex(name, nameEnd, "2a8648ce3d040304")) {
        @store(x + 120, 3)
        @store(x + 128, @load_byte(nameEnd - 1) * 16)
    } else if @is_hex(name, nameEnd, "2a864886f70d01010a") {
        let size = @certificate_pss(nameEnd, end)
        if size > 0 { @store(x + 120, 2) }
        @store(x + 128, size)
    } else if @is_hex(name, nameEnd, "2a864886f70d010104") || @is_hex(name, nameEnd, "2a864886f70d010105") || @is_hex(name, nameEnd, "2a8648ce3d0401") {
        // MD5 and SHA-1.
        @store(x + 120, 4)
    }
}

// Which hash PSS is used with: the same for all, and with as much salt. 0 for anything else.
fn @certificate_pss(at: int, end: int): int {
    let from = @der_of(48, at, end)
    if from == 0 || @get(61) != end { return 0 }
    let first = @der_of(160, from, end)
    if first == 0 { return 0 }
    let firstEnd = @get(61)
    let size = @certificate_hash(first, firstEnd)
    let second = @der_of(161, firstEnd, end)
    if size == 0 || second == 0 { return 0 }
    let secondEnd = @get(61)
    let mask = @der_of(48, second, secondEnd)
    if mask == 0 || @get(61) != secondEnd { return 0 }
    let name = @der_of(6, mask, secondEnd)
    if name == 0 || !@is_hex(name, @get(61), "2a864886f70d010108") || @certificate_hash(@get(61), secondEnd) != size { return 0 }
    let third = @der_of(162, secondEnd, end)
    if third == 0 || !@is_hex(third, @get(61), if size == 32 { "020120" } else if size == 48 { "020130" } else { "020140" }) { return 0 }
    // What comes after it can only say what counts anyway.
    if @get(61) == end || @is_hex(@get(61), end, "a303020101") { size } else { 0 }
}

fn @certificate_hash(at: int, end: int): int {
    let from = @der_of(48, at, end)
    if from == 0 || @get(61) != end { return 0 }
    let name = @der_of(6, from, end)
    if name == 0 || (@get(61) != end && !@is_hex(@get(61), end, "0500")) { return 0 }
    let nameEnd = @get(61)
    if @is_hex(name, nameEnd, "608648016503040201") { 32 } else if @is_hex(name, nameEnd, "608648016503040202") { 48 } else if @is_hex(name, nameEnd, "608648016503040203") { 64 } else { 0 }
}

// A time as 14 digits, 20261225050607, which are compared as a number. 0 when it is none, and its end is in word 61.
fn @certificate_time(at: int, end: int): int {
    let isShort = at < end && @load_byte(at) == 23
    let from = @der_of(if isShort { 23 } else { 24 }, at, end)
    if from == 0 { return 0 }
    let count = if isShort { 12 } else { 14 }
    if @get(61) != from + count + 1 || @load_byte(from + count) != 90 { return 0 }
    let number = @http_number(from, count)
    if number < 0 { return 0 }
    // Two digits are a year from 1950 to 2049.
    let time = if !isShort { number } else if number >= 500000000000 { number + 19000000000000 } else { number + 20000000000000 }
    let month = time / 100000000 % 100
    let day = time / 1000000 % 100
    if month < 1 || month > 12 || day < 1 || day > 31 || time / 10000 % 100 > 23 || time / 100 % 100 > 59 || time % 100 > 59 { 0 } else { time }
}

// The key in it. One of a kind that nobody here knows is no mistake yet, as it may never be needed.
fn @certificate_key(x: int, from: int, end: int): bool {
    @store(x + 80, 0)
    let kind = @der_of(48, from, end)
    if kind == 0 { return false }
    let kindEnd = @get(61)
    let bits = @der_of(3, kindEnd, end)
    if bits == 0 || @get(61) != end || end - bits < 2 { return false }
    let name = @der_of(6, kind, kindEnd)
    if name == 0 { return false }
    let nameEnd = @get(61)
    let key = bits + 1
    if @load_byte(bits) != 0 { return true }
    if @is_hex(name, nameEnd, "2a8648ce3d0201") {
        let curve = if @is_hex(nameEnd, kindEnd, "06082a8648ce3d030107") { 2 } else if @is_hex(nameEnd, kindEnd, "06052b81040022") { 3 } else { 0 }
        @store(x + 80, curve)
        @store(x + 88, key)
        @store(x + 96, end - key)
    } else if @is_hex(name, nameEnd, "2a864886f70d010101") && @is_hex(nameEnd, kindEnd, "0500") {
        let both = @der_of(48, key, end)
        if both == 0 || @get(61) != end { return false }
        let number = @der_number(both, end)
        if number == 0 { return false }
        let numberEnd = @get(61)
        let power = @der_number(numberEnd, end)
        if power == 0 || @get(61) != end { return false }
        // A huge one would only take long, and an even one is no key.
        if end - power > 4 || @load_byte(end - 1) % 2 == 0 || (end - power == 1 && @load_byte(power) == 1) || @load_byte(numberEnd - 1) % 2 == 0 { return true }
        @store(x + 80, 1)
        @store(x + 88, number)
        @store(x + 96, numberEnd - number)
        @store(x + 104, power)
        @store(x + 112, end - power)
    }
    true
}

// What else it says. False when that is not right.
fn @certificate_rules(x: int, at: int, end: int): bool {
    let start = @der_of(48, at, end)
    if start == 0 || @get(61) != end { return false }
    let mut from = start
    let mut count = 0
    while from < end {
        let rule = @der_of(48, from, end)
        if rule == 0 { return false }
        let ruleEnd = @get(61)
        let name = @der_of(6, rule, ruleEnd)
        if name == 0 { return false }
        let nameEnd = @get(61)
        let mut place = nameEnd
        // Whether one that does not know this rule has to refuse all of it.
        let mut isNeeded = false
        if @der_of(1, place, ruleEnd) != 0 {
            if !@is_hex(place, @get(61), "0101ff") { return false }
            isNeeded = true
            place += 3
        }
        let value = @der_of(4, place, ruleEnd)
        if value == 0 || @get(61) != ruleEnd { return false }
        count += 1
        if count > 100 { return false }
        // None may be there twice.
        let mut other = start
        while other < from {
            let otherRule = @der_of(48, other, end)
            other = @get(61)
            let otherName = @der_of(6, otherRule, other)
            if @same_part(otherName, @get(61) - otherName, name, nameEnd - name) { return false }
        }
        if @is_hex(name, nameEnd, "551d13") {
            if !@certificate_basics(x, value, ruleEnd) { return false }
        } else if @is_hex(name, nameEnd, "551d0f") {
            let bits = @der_of(3, value, ruleEnd)
            if bits == 0 || @get(61) != ruleEnd || ruleEnd - bits < 2 || @load_byte(bits) > 7 { return false }
            @store(x + 168, @load_byte(bits + 1))
        } else if @is_hex(name, nameEnd, "551d25") {
            if !@certificate_uses(x, value, ruleEnd) { return false }
        } else if @is_hex(name, nameEnd, "551d11") {
            let names = @der_of(48, value, ruleEnd)
            if names == 0 || @get(61) != ruleEnd || !@der_fits(names, ruleEnd) { return false }
            @store(x + 184, names)
            @store(x + 192, ruleEnd - names)
        } else if @is_hex(name, nameEnd, "551d1e") {
            let names = @der_of(48, value, ruleEnd)
            if names == 0 || @get(61) != ruleEnd { return false }
            @store(x + 200, names)
            @store(x + 208, ruleEnd - names)
        } else if isNeeded && !@is_hex(name, nameEnd, "551d20") {
            // What the policies of a certificate are only counts for one who asks for some. All others are unknown here.
            @store(x + 216, 1)
        }
        from = ruleEnd
    }
    count > 0
}

// Whether these are whole things, one after the other.
fn @der_fits(from: int, end: int): bool {
    let mut at = from
    while at < end {
        if @der(at, end) == 0 { return false }
        at = @get(61)
    }
    true
}

fn @certificate_basics(x: int, at: int, end: int): bool {
    let from = @der_of(48, at, end)
    if from == 0 || @get(61) != end { return false }
    @store(x + 152, 0)
    if from == end { return true }
    let mut place = from
    if @load_byte(from) == 1 {
        if @der_of(1, from, end) == 0 || !@is_hex(from, @get(61), "0101ff") { return false }
        @store(x + 152, 1)
        place = from + 3
    }
    if place == end { return true }
    let number = @der_number(place, end)
    if number == 0 || @get(61) != end { return false }
    @store(x + 160, if end - number > 1 { 255 } else { @load_byte(number) })
    true
}

fn @certificate_uses(x: int, at: int, end: int): bool {
    let from = @der_of(48, at, end)
    if from == 0 || @get(61) != end || !@der_fits(from, end) { return false }
    @store(x + 176, 0)
    let mut place = from
    while place < end {
        let name = @der(place, end)
        place = @get(61)
        // For servers, or for anything.
        if @is_hex(name, place, "2b06010505070301") || @is_hex(name, place, "551d2500") { @store(x + 176, 1) }
    }
    true
}

// Signatures

// Whether the key of `x` made this signature of this hash. `way` is as in word 120.
fn @certificate_signature(x: int, way: int, size: int, hash: int, from: int, length: int): bool {
    let kind = @load(x + 80)
    let key = @load(x + 88)
    let keyLength = @load(x + 96)
    if way == 3 {
        if kind != 2 && kind != 3 { return false }
        let end = from + length
        let both = @der_of(48, from, end)
        if both == 0 || @get(61) != end { return false }
        let r = @der_number(both, end)
        if r == 0 { return false }
        let middle = @get(61)
        let s = @der_number(middle, end)
        if s == 0 || @get(61) != end { return false }
        return @ecdsa(if kind == 2 { 32 } else { 48 }, key, keyLength, hash, size, r, middle - r, s, end - s)
    }
    if kind != 1 { return false }
    if way == 1 { return @rsa_plain(key, keyLength, @load(x + 104), @load(x + 112), hash, size, from, length) }
    way == 2 && @rsa_pss(key, keyLength, @load(x + 104), @load(x + 112), hash, size, from, length)
}

// The roots
//
// A list of them has 0 how many there are and 8 where they are: 32 bytes for each, 0 and 8 whose it is, and 16 and 24 the
// certificate. Then in word 16 when the file was last changed and in 24 when somebody last looked.

fn @read_into(path: int, to: int, room: int): int {
    let name = @copied_text(path + 16, @load(path + 8) + 1)
    @store_byte(name + 16 + @load(path + 8), 0)
    // open: to read, and closed in programs that this one starts.
    let file = @call(2, name + 16, 524288, 0)
    if file < 0 { return file }
    let mut length = 0
    while length < room {
        let count = @call(0, file, to + length, room - length)
        if count == -4 { continue }
        if count < 1 { break }
        length += count
    }
    @call(3, file, 0, 0)
    length
}

// The certificates in a file of lines, as a list at `to`, which has twice as much room as the file and 4096 bytes.
fn @roots_of(from: int, length: int, to: int) {
    let start = @word("-----BEGIN CERTIFICATE-----")
    let entries = to + 64
    let mut bytes = entries + length / 2 + 1024
    let end = from + length
    let mut at = from
    let mut count = 0
    while at < end {
        let line = @find_byte(at, 10, end - at)
        if line < 27 || @equal(at, start + 16, 27) == 0 {
            at += line + 1
            continue
        }
        at += line + 1
        let first = bytes
        let mut letters = 0
        let mut bits = 0
        while at < end && @load_byte(at) != 45 {
            let letter = @load_byte(at)
            let value = if letter >= 97 && letter <= 122 { letter - 71 } else if letter >= 65 && letter <= 90 { letter - 65 } else if letter >= 48 && letter <= 57 { letter + 4 } else if letter == 43 { 62 } else if letter == 47 { 63 } else { -1 }
            at += 1
            if value < 0 { continue }
            letters = ((letters << 6) | value) & 0xffffff
            bits += 6
            if bits >= 8 {
                bits -= 8
                @store_byte(bytes, letters >> bits)
                bytes += 1
            }
        }
        // Only whose it is. The rest is read when somebody needs it.
        let all = @der_of(48, first, bytes)
        let signed = if all == 0 { 0 } else { @der_of(48, all, bytes) }
        if signed != 0 {
            let last = @get(61)
            let mut place = signed
            if @der_of(160, place, last) != 0 { place = @get(61) }
            let mut isRight = true
            for i in 0..4 { if @der(place, last) == 0 { isRight = false } else { place = @get(61) } }
            if isRight && @der_of(48, place, last) != 0 && count < 1000 && count * 32 + 32 < length / 2 {
                let entry = entries + count * 32
                @store(entry, place)
                @store(entry + 8, @get(61) - place)
                @store(entry + 16, first)
                @store(entry + 24, bytes - first)
                count += 1
            }
        }
    }
    @store(to, count)
    @store(to + 8, entries)
}

// Those that this machine trusts, or 0. They are read once for each process, and again when the file has changed: that is looked at
// once in an hour. The old list stays, as others may be in the middle of using it, and that is not worth more.
fn @roots(): int {
    let known = @get(14)
    let about = @scratch(144)
    @call(228, 6, about, 0)
    let now = @load(about)
    if known != 0 && @load(known + 24) + 3600 > now { return known }
    // Debian and those like it, Fedora and Red Hat, SUSE, and Alpine.
    for path in ["/etc/ssl/certs/ca-certificates.crt", "/etc/pki/tls/certs/ca-bundle.crt", "/etc/ssl/ca-bundle.pem", "/etc/ssl/cert.pem"] {
        // stat: its size at 48 and when it changed at 88.
        let name = @word(path + "\n") + 16
        @store_byte(name + path.len, 0)
        if @call(4, name, about, 0) < 0 { continue }
        let changed = @load(about + 88)
        if known != 0 && @load(known + 16) == changed {
            @store(known + 24, now)
            return known
        }
        let size = @load(about + 48)
        if size < 1 || size > 16777216 { continue }
        let text = @map_memory(size)
        let length = @read_into(@word(path), text, size)
        if length > 0 {
            let list = @map_memory(size * 2 + 4096)
            @roots_of(text, length, list)
            @store(list + 16, changed)
            @store(list + 24, now)
            @call(11, text, size, 0)
            if @load(list) > 0 {
                @set(14, list)
                return list
            }
        } else {
            @call(11, text, size, 0)
        }
    }
    known
}

// Checking
//
// What the search for a chain knows, `v`: 0 the connection, 8 the name of the server, 16 its own certificate, 24 how many it has
// sent and 32 where they are, 40 and 48 the two lists of roots or 0, 56 how many signatures may still be looked at, 64 what
// was wrong with the best chain so far, 72 the time as 14 digits, 80 which certificates are in the chain already.

fn @certificate_wrong(c: int, alert: int, host: int, problem: int): int {
    @store(c + 232, alert)
    @link_wrong(c, 5, @join(@join(@word("The certificate of "), host), @join(@word(" is not trusted: "), problem)))
    0
}

// Looks at the certificates in this message of the server. Gives its own one, or 0 when it is not to be trusted.
fn @certificate_check(c: int, message: int, host: int, isVerified: bool, trust: int): int {
    let end = message + 4 + @tls_length(message)
    let mut at = message + 8
    if at > end || @load_byte(message + 4) != 0 || (@load_four(message + 4) & 16777215) != end - at { return @tls_nothing(c, 50, @tls_rules()) }
    let v = @scratch(88)
    let list = @scratch(16 * 8)
    let mut count = 0
    while at < end {
        if end - at < 5 { return @tls_nothing(c, 50, @tls_rules()) }
        let length = @load_byte(at) * 65536 + @load_two(at + 1)
        if length < 1 || length > end - at - 5 { return @tls_nothing(c, 50, @tls_rules()) }
        let more = @load_two(at + 3 + length)
        if more > end - at - 5 - length { return @tls_nothing(c, 50, @tls_rules()) }
        if count == 16 { return @certificate_wrong(c, 42, host, @word("the server sent more than 16 of them.")) }
        let x = @certificate(at + 3, length)
        if x == 0 && (count == 0 || isVerified) { return @certificate_wrong(c, 42, host, @word(if count == 0 { "it cannot be read." } else { "one of those that came with it cannot be read." })) }
        if x != 0 {
            @store(list + count * 8, x)
            count += 1
        }
        at += 5 + length + more
    }
    if count == 0 { return @tls_nothing(c, 50, @tls_rules()) }
    let leaf = @load(list)
    if !isVerified { return leaf }
    let used = @scratch(128)
    @fill(used, 0, 128)
    @store(v, c)
    @store(v + 8, host)
    @store(v + 16, leaf)
    @store(v + 24, count)
    @store(v + 32, list)
    @store(v + 40, @roots())
    @store(v + 48, 0)
    @store(v + 56, 24)
    @store(v + 64, 0)
    @store(v + 72, @certificate_now())
    @store(v + 80, used)
    if @load(trust + 8) > 0 {
        let text = @scratch(1048576)
        let length = @read_into(trust, text, 1048576)
        let more = @scratch(if length > 0 { length * 2 + 4096 } else { 64 })
        @store(more, 0)
        if length > 0 { @roots_of(text, length, more) }
        if @load(more) == 0 {
            @link_wrong(c, 1, @join(@join(@word("There is no certificate in the file `"), trust), @word("` that `trust` names.")))
            return 0
        }
        @store(v + 48, more)
    }
    if @load(v + 40) == 0 && @load(v + 48) == 0 { return @certificate_wrong(c, 48, host, @word("this machine has no list of roots that it trusts. Install the package `ca-certificates`.")) }
    // First what is about the server alone, as that takes no time.
    let problem = @certificate_problem(v, leaf)
    if problem != 0 { return @certificate_wrong(c, if @load(v + 72) > @load(leaf + 72) { 45 } else { 42 }, host, problem) }
    if !@certificate_is_for(leaf, host) { return @certificate_wrong(c, 42, host, @certificate_names(leaf)) }
    if @load(leaf + 168) != -1 && (@load(leaf + 168) & 128) == 0 { return @certificate_wrong(c, 43, host, @word("its key is not for signing, as TLS does it.")) }
    if !@is_root(v, leaf) && !@chain(v, leaf, 0) { return @certificate_wrong(c, 48, host, @load(v + 64)) }
    leaf
}

// Now, as 20261225050607.
fn @certificate_now(): int {
    let text = @scratch(32)
    @call(228, 0, text, 0)
    let time = @load(text)
    let date = @scratch(32)
    // `Fri, 25 Dec 2026 05:06:07 GMT`
    let month = @http_date(date, time) + 1
    let day = @http_number(date + 5, 2)
    ((((@http_number(date + 12, 4) * 100 + month) * 100 + day) * 100 + time / 3600 % 24) * 100 + time / 60 % 60) * 100 + time % 60
}

// A day as 2026-12-25.
fn @certificate_day(time: int): int {
    let text = @copied_text(@word("0000-00-00") + 16, 10)
    @http_two(text + 16, time / 1000000000000)
    @http_two(text + 18, time / 10000000000 % 100)
    @http_two(text + 21, time / 100000000 % 100)
    @http_two(text + 24, time / 1000000 % 100)
    text
}

// What is wrong with a certificate by itself, or 0.
fn @certificate_problem(v: int, x: int): int {
    let now = @load(v + 72)
    let who = if x == @load(v + 16) { @word("it") } else { @join(@word("that of "), @certificate_whose(x + 48)) }
    if @load(x + 64) > now { return @join(@join(who, @word(" counts only from ")), @join(@certificate_day(@load(x + 64)), @word(" on. Is the clock of this machine right?"))) }
    if @load(x + 72) < now { return @join(@join(who, @word(" ended on ")), @join(@certificate_day(@load(x + 72)), @word("."))) }
    if @load(x + 216) == 1 { return @join(who, @word(" has a rule that Pep does not know, and that says it must not be ignored.")) }
    if @load(x + 176) == 0 { return @join(who, @word(" is not for servers.")) }
    let kind = @load(x + 80)
    if kind == 0 { return @join(who, @word(" has a key of a kind that Pep does not know.")) }
    // The first byte counts too: 256 bytes that start with less than 128 are 2047 bits at most.
    if kind == 1 && @load(x + 96) == 256 && @load_byte(@load(x + 88)) < 128 { return @join(who, @word(" has an RSA key of less than 2048 bits, which is not safe.")) }
    if kind == 1 && @load(x + 96) < 256 { return @join(@join(who, @word(" has an RSA key of ")), @join(@int_text(@load(x + 96) * 8), @word(" bits, and less than 2048 is not safe."))) }
    if kind == 1 && @load(x + 96) > 1024 { return @join(who, @word(" has an RSA key of more than 8192 bits.")) }
    if @load(x + 224) != 3 && x == @load(v + 16) { return @join(who, @word(" is of an old version.")) }
    0
}

// Whether this one itself is on a list, as it is with a certificate of one's own.
fn @is_root(v: int, x: int): bool {
    for i in 0..2 {
        let list = @load(v + 40 + i * 8)
        let count = if list == 0 { 0 } else { @load(list) }
        for j in 0..count {
            let entry = @load(list + 8) + j * 32
            if @same_part(@load(entry + 16), @load(entry + 24), @load(x), @load(x + 8)) { return true }
        }
    }
    false
}

// Looks for the one that has signed `x`: first among the roots, and else among those that the server sent, in
// any order and for any number of them, whose own signer is looked for in turn. `between` is how many are between that one and the server.
fn @chain(v: int, x: int, between: int): bool {
    for i in 0..2 {
        let list = @load(v + 40 + i * 8)
        let count = if list == 0 { 0 } else { @load(list) }
        for j in 0..count {
            let entry = @load(list + 8) + j * 32
            if @same_part(@load(entry), @load(entry + 8), @load(x + 32), @load(x + 40)) {
                let root = @certificate(@load(entry + 16), @load(entry + 24))
                if root != 0 && @chain_goes_on(v, root, x, between, true) { return true }
            }
        }
    }
    let used = @load(v + 80)
    for i in 1..@load(v + 24) {
        let next = @item(@load(v + 32) - 16, i)
        if @load(used + i * 8) == 1 || !@same_part(@load(next + 48), @load(next + 56), @load(x + 32), @load(x + 40)) || @same_part(@load(next), @load(next + 8), @load(x), @load(x + 8)) { continue }
        // A root that the server sent along is nothing that this machine trusts.
        let isOwn = @same_part(@load(next + 48), @load(next + 56), @load(next + 32), @load(next + 40))
        if isOwn && !@is_root(v, next) { continue }
        @store(used + i * 8, 1)
        if @chain_goes_on(v, next, x, between, false) && @chain(v, next, between + if isOwn { 0 } else { 1 }) { return true }
        @store(used + i * 8, 0)
    }
    if @load(v + 64) == 0 {
        let isOwn = @same_part(@load(x + 48), @load(x + 56), @load(x + 32), @load(x + 40))
        @chain_problem(v, if isOwn { @word("it is signed by itself. If it is yours, name its file with `trust`.") } else { @join(@join(@word("it is signed by "), @certificate_whose(x + 32)), @word(", which this machine does not know, or the server did not send all the certificates in between.")) })
    }
    false
}

// The first thing that was wrong is what is shown.
fn @chain_problem(v: int, problem: int): bool {
    if @load(v + 64) == 0 { @store(v + 64, problem) }
    false
}

// Whether `signer` may sign `x`, and has.
fn @chain_goes_on(v: int, signer: int, x: int, between: int, isRoot: bool): bool {
    let left = @load(v + 56)
    if left == 0 { return @chain_problem(v, @word("the server sent too many certificates that lead nowhere.")) }
    @store(v + 56, left - 1)
    let who = @certificate_whose(signer + 48)
    let problem = @certificate_problem(v, signer)
    if problem != 0 { return @chain_problem(v, problem) }
    // A root from before there were such rules cannot say it.
    let maySign = @load(signer + 152)
    if maySign != 1 && !(isRoot && maySign == -1 && @load(signer + 224) == 1) { return @chain_problem(v, @join(@join(@word("it is signed by "), who), @word(", which may not sign others."))) }
    if @load(signer + 168) != -1 && (@load(signer + 168) & 4) == 0 { return @chain_problem(v, @join(@join(@word("it is signed by "), who), @word(", whose key is not for signing others."))) }
    if @load(signer + 160) != -1 && @load(signer + 160) < between { return @chain_problem(v, @join(who, @word(" may not have so many others between it and the server."))) }
    let way = @load(x + 120)
    if way == 0 { return @chain_problem(v, @word("it is signed in a way that Pep does not know.")) }
    if way == 4 { return @chain_problem(v, @word("it is signed with SHA-1 or MD5, which is not safe.")) }
    let isRight = @certificate_signature(signer, way, @load(x + 128), @digest(@load(x + 128), @load(x + 16), @load(x + 24)), @load(x + 136), @load(x + 144))
    // That took up to a few milliseconds: then others have their turn.
    @task_turn()
    if !isRight { return @chain_problem(v, @join(@join(@word("the signature of "), who), @word(" is wrong."))) }
    if @load(signer + 200) != 0 && !@certificate_may_name(signer, v) { return @chain_problem(v, @join(who, @word(" may not sign for this name, or has rules about names that Pep does not know."))) }
    true
}

// Names

// The name of a person or company in a certificate, for a message: the last of the usual kinds that is there. `place` has where
// it is and how long. What comes from a stranger only has letters that do nothing to a terminal.
fn @certificate_whose(place: int): int {
    let end = @load(place) + @load(place + 8)
    let mut from = @der(@load(place), end)
    let mut found = @word("somebody without a name")
    let mut isBest = false
    while from != 0 && from < end {
        let set = @der_of(49, from, end)
        if set == 0 { break }
        from = @get(61)
        let pair = @der_of(48, set, from)
        if pair == 0 { break }
        let pairEnd = @get(61)
        let name = @der_of(6, pair, pairEnd)
        if name == 0 { break }
        let nameEnd = @get(61)
        let text = @der(nameEnd, pairEnd)
        if text == 0 { break }
        let isCommon = @is_hex(name, nameEnd, "550403")
        if isCommon || (!isBest && @is_hex(name, nameEnd, "55040a")) {
            isBest = isCommon
            found = @certificate_shown(text, @get(61) - text)
        }
    }
    found
}

fn @certificate_shown(from: int, length: int): int {
    let text = @copied_text(from, if length > 100 { 100 } else { length })
    for i in 0..@load(text + 8) {
        let byte = @load_byte(text + 16 + i)
        if byte < 32 || byte > 126 { @store_byte(text + 16 + i, 63) }
    }
    @join(@join(@word("`"), text), @word("`"))
}

// For whom it is, when that is not the one that was asked for.
fn @certificate_names(x: int): int {
    let end = @load(x + 184) + @load(x + 192)
    let mut at = @load(x + 184)
    let mut shown = 0
    let mut count = 0
    while at < end {
        let kind = @load_byte(at)
        let from = @der(at, end)
        at = @get(61)
        if kind == 130 {
            count += 1
            if count < 4 { shown = if shown == 0 { @certificate_shown(from, at - from) } else { @join(@join(shown, @word(", ")), @certificate_shown(from, at - from)) } }
        }
    }
    if shown == 0 { return @word("it is not for this name.") }
    @join(@join(@word("it is for "), shown), @word(if count > 3 { " and others." } else { "." }))
}

// Whether one of its names is this one. The name of a person in it does not count, whatever it looks like.
fn @certificate_is_for(x: int, host: int): bool {
    let ip = @client_ip(host)
    let end = @load(x + 184) + @load(x + 192)
    let mut at = @load(x + 184)
    while at < end {
        let kind = @load_byte(at)
        let from = @der(at, end)
        at = @get(61)
        if ip != 0 {
            if kind == 135 && @same_part(from, at - from, ip + 8, if @load(ip) == 2 { 4 } else { 16 }) { return true }
        } else if kind == 130 && @certificate_covers(from, at - from, host + 16, @load(host + 8)) {
            return true
        }
    }
    false
}

// `*.example.com` is for one name before the first dot, and there have to be two after it. The second is in small letters.
fn @certificate_covers(name: int, length: int, host: int, hostLength: int): bool {
    if length == hostLength && @is_small(name, host, length) { return true }
    if length < 5 || @load_byte(name) != 42 || @load_byte(name + 1) != 46 { return false }
    let dot = @find_byte(host, 46, hostLength)
    if dot == 0 || hostLength - dot != length - 1 || @find_byte(name + 2, 46, length - 2) >= length - 3 { return false }
    @is_small(name + 1, host + dot, length - 1)
}

fn @is_small(from: int, small: int, length: int): bool {
    for i in 0..length {
        let byte = @load_byte(from + i)
        if (if byte >= 65 && byte <= 90 { byte + 32 } else { byte }) != @load_byte(small + i) { return false }
    }
    true
}

// Whether the rules of a signer about names allow the one that was asked for and all in the certificate of the server.
fn @certificate_may_name(signer: int, v: int): bool {
    let from = @load(signer + 200)
    let end = from + @load(signer + 208)
    let mut at = from
    if at == end { return false }
    while at < end {
        // 160 is what is allowed, and 161 what is not.
        let kind = @load_byte(at)
        let list = @der(at, end)
        if list == 0 || (kind != 160 && kind != 161) { return false }
        at = @get(61)
        if !@certificate_names_fit(list, at, kind == 160, v) { return false }
    }
    true
}

fn @certificate_names_fit(list: int, listEnd: int, isAllowed: bool, v: int): bool {
    let leaf = @load(v + 16)
    let host = @load(v + 8)
    let ip = @client_ip(host)
    if !(if ip == 0 { @certificate_name_fits(list, listEnd, isAllowed, 130, host + 16, @load(host + 8)) } else { @certificate_name_fits(list, listEnd, isAllowed, 135, ip + 8, if @load(ip) == 2 { 4 } else { 16 }) }) { return false }
    if !@certificate_name_fits(list, listEnd, isAllowed, 164, @load(leaf + 48), @load(leaf + 56)) { return false }
    let end = @load(leaf + 184) + @load(leaf + 192)
    let mut at = @load(leaf + 184)
    while at < end {
        let kind = @load_byte(at)
        let from = @der(at, end)
        at = @get(61)
        if !@certificate_name_fits(list, listEnd, isAllowed, kind, from, at - from) { return false }
    }
    true
}

// One name against all rules of one kind. Rules for another kind of name do not count for it, and if there are none, all is well.
fn @certificate_name_fits(list: int, listEnd: int, isAllowed: bool, kind: int, name: int, length: int): bool {
    let mut at = list
    let mut isThere = false
    // Whoever has no name at all breaks no rule about it.
    if kind == 164 && length == 2 { return true }
    while at < listEnd {
        let rule = @der_of(48, at, listEnd)
        if rule == 0 { return false }
        let ruleEnd = @get(61)
        let from = @der(rule, ruleEnd)
        // After the name could stand two numbers, which nobody may use.
        if from == 0 || @get(61) != ruleEnd { return false }
        at = ruleEnd
        if @load_byte(rule) != kind { continue }
        isThere = true
        let size = ruleEnd - from
        if kind == 130 {
            if @certificate_is_below(name, length, from, size) { return isAllowed }
        } else if kind == 135 {
            if size != 8 && size != 32 { return false }
            let mut isInside = length * 2 == size
            if isInside { for i in 0..length { if ((@load_byte(name + i) ^ @load_byte(from + i)) & @load_byte(from + length + i)) != 0 { isInside = false } } }
            if isInside { return isAllowed }
        } else if kind == 164 && isAllowed {
            // The name of a company: it has to start with the parts of the rule, byte for byte.
            let whole = @der(name, name + length)
            let wanted = @der_of(48, from, ruleEnd)
            if whole == 0 || wanted == 0 { return false }
            if name + length - whole >= ruleEnd - wanted && @equal(whole, wanted, ruleEnd - wanted) == 1 { return true }
        } else {
            return false
        }
    }
    !(isThere && isAllowed)
}

// `example.com` is for itself and all below it, and `.example.com` only for those.
fn @certificate_is_below(name: int, length: int, rule: int, size: int): bool {
    if size == 0 { return true }
    if size > length { return false }
    for i in 0..size {
        let a = @load_byte(name + length - size + i)
        let b = @load_byte(rule + i)
        if (if a >= 65 && a <= 90 { a + 32 } else { a }) != (if b >= 65 && b <= 90 { b + 32 } else { b }) { return false }
    }
    size == length || @load_byte(rule) == 46 || @load_byte(name + length - size - 1) == 46
}
