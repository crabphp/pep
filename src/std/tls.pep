// TLS 1.3 (RFC 8446), for a client: the handshake, and records after it. What it makes keys with is in cipher.pep and
// keys.pep, and whom it trusts in certificate.pep. There is no other version, nothing is taken up again from an
// earlier connection, and the client has no certificate of its own.
//
// The connection `c` is that of client.pep. Of its words these are for TLS:
//
// 64 the cipher for what comes in, 72 the 12 bytes that its nonces start from, 80 how many records it has opened, and 88,
// 96 and 104 the same for what goes out. A cipher is 0 as long as nothing is locked.
// 112 how many bytes the hash has, 120 whether the cipher is AES and 128 how long its key is.
// 136 all messages of the handshake, one after the other, 144 how much of them there is and 152 how much of that is read.
// 160 the secret for what comes in, 168 that for what goes out, and 176 the one that everything else comes from.
// 184 bytes from the socket, 192 where the next record starts in them and 200 where they end.
// 208 room for a record to send, 216 how long the last record was, 224 whether the handshake is over, 232 what the other side is
// told when something is wrong, 240 whether the server has asked for a certificate, and after the handshake how many records without data have come in a row.
//
// Whoever wrote the bytes that come in may want to do harm, so each length is compared with what is really there
// before it is used.

// Every message: one byte for its kind, three for its length. Every record: one for its kind, two for a version, two for its length.

// Remembers what went wrong, if nothing has before, with the alert for the other side. Always gives -1.
fn @tls_wrong(c: int, alert: int, problem: int): int {
    if @load(c + 24) == 0 { @store(c + 232, alert) }
    @link_wrong(c, 3, problem)
}

// The same for functions that give a bool, or a place.
fn @tls_stops(c: int, alert: int, problem: int): bool {
    @tls_wrong(c, alert, problem)
    false
}

fn @tls_nothing(c: int, alert: int, problem: int): int {
    @tls_wrong(c, alert, problem)
    0
}

fn @tls_rules(): int { @word("The server broke the rules of TLS.") }

// The handshake. False when it failed, and then the connection says why.
fn @tls_open(c: int, host: int, isVerified: bool, trust: int): bool {
    @store(c + 136, @scratch(327680))
    @store(c + 184, @scratch(66560))
    @store(c + 208, @scratch(16640))
    // 32 bytes of chance for the hello, 32 for the number of the session, and the secret.
    let chance = @scratch(96)
    @chance(chance, 96)
    let size = @tls_hello(c, @load(c + 136), host, chance, 0, 0, 0)
    @store(c + 144, size)
    @store(c + 152, size)
    // Old machines on the way expect 1.0 here, and nobody else looks at it.
    if !@tls_record(c, 22, 769, @load(c + 136), size) { return false }
    if !@tls_agree(c, host, chance) { return false }
    let certificates = @tls_certificates(c)
    if certificates == 0 { return false }
    let leaf = @certificate_check(c, certificates, host, isVerified, trust)
    if leaf == 0 { return false }
    @task_turn()
    if !@tls_proof(c, leaf) { return false }
    @tls_finish(c)
}

fn @chance(to: int, count: int) {
    // getrandom: it cannot fail for so little, and gives all of it.
    @syscall(318, to, count, 0, 0, 0, 0)
}

// Writing numbers

fn @put_two(at: int, value: int): int {
    @store_byte(at, value >> 8)
    @store_byte(at + 1, value)
    at + 2
}

fn @load_two(at: int): int { @load_byte(at) * 256 + @load_byte(at + 1) }

// Puts the length of what came since `start` into the two bytes there.
fn @put_length(start: int, end: int) { @put_two(start, end - start - 2) }

// The first message, or the second first one, with a cookie and a key for P-256 if the server wants those. Gives its length.
fn @tls_hello(c: int, to: int, host: int, chance: int, share: int, cookie: int, cookieLength: int): int {
    @store_byte(to, 1)
    @store_byte(to + 1, 0)
    let mut at = @put_two(to + 4, 771)
    @copy(at, chance, 32)
    // The number of a session means nothing in 1.3, but it makes old machines on the way think that this is 1.2.
    @store_byte(at + 32, 32)
    @copy(at + 33, chance + 32, 32)
    at += 65
    // ChaCha20 is more than twice as fast here as AES.
    at = @put_hex(at, "0006130313011302")
    // No compression.
    at = @put_hex(at, "0100")
    let extensions = at
    at += 2
    if @client_ip(host) == 0 {
        // Its name, so that a server with several knows which certificate to show.
        let length = @load(host + 8)
        at = @put_two(at, 0)
        at = @put_two(at, length + 5)
        at = @put_two(at, length + 3)
        @store_byte(at, 0)
        at = @put_two(at + 1, length)
        @copy(at, host + 16, length)
        at += length
    }
    // X25519 and P-256.
    at = @put_hex(at, "000a00060004001d0017")
    // ECDSA with P-256 and P-384, RSA with PSS, and for certificates only also RSA without it; each with SHA-256 and more.
    at = @put_hex(at, "000d0012001004030503080408050806040105010601")
    // http/1.1
    at = @put_hex(at, "0010000b000908687474702f312e31")
    // A connection of net.pep speaks something else, and some servers refuse who says that it is HTTP.
    // NET: if @load(c + 248) == 1 { at -= 15 }
    // TLS 1.3 and nothing else.
    at = @put_hex(at, "002b0003020304")
    if cookie != 0 {
        at = @put_two(at, 44)
        at = @put_two(at, cookieLength + 2)
        at = @put_two(at, cookieLength)
        @copy(at, cookie, cookieLength)
        at += cookieLength
    }
    at = @put_two(at, 51)
    if share == 0 {
        at = @put_hex(at, "00260024001d0020")
        let nine = @scratch(32)
        @fill(nine, 0, 32)
        @store_byte(nine, 9)
        @copy(at, @x25519(chance + 64, nine), 32)
        at += 32
    } else {
        at = @put_hex(at, "0047004500170041")
        @copy(at, share, 65)
        at += 65
    }
    @put_length(extensions, at)
    @put_two(to + 2, at - to - 4)
    at - to
}

fn @put_hex(at: int, text: string): int {
    let bytes = @from_hex(@word(text))
    @copy(at, bytes + 16, @load(bytes + 8))
    at + @load(bytes + 8)
}

// The answer to the hello: which cipher, and the key of the server. After it everything is locked.
fn @tls_agree(c: int, host: int, chance: int): bool {
    let mut isAgain = false
    let mut suite = 0
    let mut share = 0
    let mut secret = chance + 64
    while true {
        let from = @load(c + 152)
        let message = @tls_message(c)
        if message == 0 { return false }
        let length = @tls_length(message)
        let end = message + 4 + length
        if @load_byte(message) != 2 || length < 38 { return @tls_stops(c, 50, @tls_rules()) }
        let sessionLength = @load_byte(message + 38)
        // Up to where the extensions start.
        if sessionLength > 32 || length < 38 + sessionLength { return @tls_stops(c, 50, @tls_rules()) }
        let rest = message + 39 + sessionLength
        let hasMore = end > rest + 3
        if hasMore && !@tls_extensions_fit(rest + 3, end) { return @tls_stops(c, 50, @tls_rules()) }
        // The usual words say 1.2, and an extension the truth.
        let version = if hasMore { @tls_extension(rest + 3, end, 43) } else { 0 }
        if version == 0 { return @tls_stops(c, 70, @word("The server only speaks TLS 1.2 or older, which Pep does not: it needs TLS 1.3.")) }
        if @load_two(version - 2) != 2 || @load_two(version) != 772 || @load_two(message + 4) != 771 { return @tls_stops(c, 50, @tls_rules()) }
        if sessionLength != 32 || !@same_bytes(message + 39, chance + 32, 32) || @load_byte(rest + 2) != 0 { return @tls_stops(c, 50, @tls_rules()) }
        let chosen = @load_two(rest)
        if chosen < 4865 || chosen > 4867 || (isAgain && chosen != suite) { return @tls_stops(c, 50, @tls_rules()) }
        suite = chosen
        @store(c + 112, if suite == 4866 { 48 } else { 32 })
        @store(c + 120, if suite == 4867 { 0 } else { 1 })
        @store(c + 128, if suite == 4865 { 16 } else { 32 })
        // Nothing may come right after it in the same record, as that would not be locked.
        if @load(c + 144) != @load(c + 152) { return @tls_stops(c, 50, @tls_rules()) }
        let key = @tls_extension(rest + 3, end, 51)
        // SHA-256 of "HelloRetryRequest" instead of chance: the server wants another hello.
        let again = @from_hex(@word("cf21ad74e59a6111be1d8c021e65b891c2a211167abb8c5e079e09e2c8a8339c")) + 16
        if !@same_bytes(message + 6, again, 32) {
            if !@tls_only(rest + 3, end, 43, 51, 51) || key == 0 { return @tls_stops(c, 50, @tls_rules()) }
            let shared = @tls_shared(c, key, secret, share != 0)
            if shared == 0 { return false }
            @tls_handshake_keys(c, shared)
            return true
        }
        let cookie = @tls_extension(rest + 3, end, 44)
        if isAgain || !@tls_only(rest + 3, end, 43, 51, 44) || (key == 0 && cookie == 0) { return @tls_stops(c, 50, @tls_rules()) }
        isAgain = true
        if key != 0 {
            // It has a key for X25519 already, so only P-256 makes sense.
            if @load_two(key - 2) != 2 || @load_two(key) != 23 { return @tls_stops(c, 50, @tls_rules()) }
            let curve = @curve(32)
            secret = @scratch(32)
            @chance(secret, 32)
            share = @curve_bytes(curve, @curve_times(curve, secret, @load(curve + 32)), true)
            if share == 0 { return @tls_stops(c, 50, @tls_rules()) }
            @task_turn()
        }
        let mut cookieLength = 0
        if cookie != 0 {
            cookieLength = @load_two(cookie - 2) - 2
            if cookieLength < 1 || cookieLength > 8192 || @load_two(cookie) != cookieLength { return @tls_stops(c, 50, @tls_rules()) }
        }
        // From here on the first hello only counts as its hash.
        let all = @load(c + 136)
        let hashSize = @load(c + 112)
        let hash = @digest(hashSize, all, from)
        let kept = @scratch(length + 4)
        @copy(kept, message, length + 4)
        @store_four(all, 0xfe000000 + hashSize)
        @copy(all + 4, hash, hashSize)
        @copy(all + 4 + hashSize, kept, length + 4)
        let start = 8 + hashSize + length
        let size = @tls_hello(c, all + start, host, chance, share, if cookie == 0 { 0 } else { kept + (cookie - message) + 2 }, cookieLength)
        @store(c + 144, start + size)
        @store(c + 152, start + size)
        if !@tls_record(c, 22, 771, all + start, size) { return false }
    }
}

// The secret that both sides know now, or 0.
fn @tls_shared(c: int, key: int, secret: int, isCurve: bool): int {
    let length = @load_two(key - 2)
    let size = if isCurve { 65 } else { 32 }
    if length != size + 4 || @load_two(key) != (if isCurve { 23 } else { 29 }) || @load_two(key + 2) != size { return @tls_nothing(c, 50, @tls_rules()) }
    if isCurve {
        let curve = @curve(32)
        let point = @curve_point(curve, key + 4, 65)
        let shared = if point == 0 { 0 } else { @curve_bytes(curve, @curve_times(curve, secret, point), false) }
        return if shared == 0 { @tls_nothing(c, 50, @tls_rules()) } else { shared }
    }
    let shared = @x25519(secret, key + 4)
    // All zeros: the key of the server was one that gives this for every secret.
    let mut all = 0
    for i in 0..32 { all |= @load_byte(shared + i) }
    if all == 0 { @tls_nothing(c, 50, @tls_rules()) } else { shared }
}

// Extensions: two bytes for the kind, two for the length. These functions get the place of the two bytes that say how long all are.

fn @tls_extensions_fit(from: int, end: int): bool {
    if end - from < 2 || @load_two(from) != end - from - 2 { return false }
    let mut at = from + 2
    while at < end {
        if end - at < 4 || end - at - 4 < @load_two(at + 2) { return false }
        let kind = @load_two(at)
        // No kind may be there twice.
        let mut other = from + 2
        while other < at {
            if @load_two(other) == kind { return false }
            other += 4 + @load_two(other + 2)
        }
        at += 4 + @load_two(at + 2)
    }
    true
}

// Where what this kind says starts, or 0. Its length is in the two bytes before that. One that is too short for two bytes
// is as if it were not there: nothing here needs less.
fn @tls_extension(from: int, end: int, kind: int): int {
    let mut at = from + 2
    while at < end {
        if @load_two(at) == kind && @load_two(at + 2) >= 2 { return at + 4 }
        at += 4 + @load_two(at + 2)
    }
    0
}

// Whether there are only these kinds.
fn @tls_only(from: int, end: int, a: int, b: int, d: int): bool {
    let mut at = from + 2
    while at < end {
        let kind = @load_two(at)
        if kind != a && kind != b && kind != d { return false }
        at += 4 + @load_two(at + 2)
    }
    true
}

// Secrets and keys (RFC 8446, 7)

// Something new out of a secret: for what, and after which messages.
fn @tls_derive(size: int, secret: int, label: string, about: int, aboutLength: int, count: int): int {
    let name = "tls13 " + label
    let text = @scratch(name.len + aboutLength + 4)
    @put_two(text, count)
    @store_byte(text + 2, name.len)
    @copy(text + 3, @word(name) + 16, name.len)
    @store_byte(text + 3 + name.len, aboutLength)
    @copy(text + 4 + name.len, about, aboutLength)
    @hkdf_expand(size, secret, text, name.len + aboutLength + 4, count)
}

// The hash of all messages so far.
fn @tls_hash(c: int): int { @digest(@load(c + 112), @load(c + 136), @load(c + 152)) }

fn @tls_handshake_keys(c: int, shared: int) {
    let size = @load(c + 112)
    let zeros = @scratch(64)
    @fill(zeros, 0, 64)
    let nothing = @digest(size, zeros, 0)
    let early = @hmac(size, zeros, size, zeros, size)
    let secret = @hmac(size, @tls_derive(size, early, "derived", nothing, size, size), size, shared, 32)
    let hash = @tls_hash(c)
    @store(c + 168, @tls_derive(size, secret, "c hs traffic", hash, size, size))
    @store(c + 160, @tls_derive(size, secret, "s hs traffic", hash, size, size))
    @store(c + 176, @hmac(size, @tls_derive(size, secret, "derived", nothing, size, size), size, zeros, size))
    @tls_keys(c, 0)
    @tls_keys(c, 24)
}

// The cipher for one way, out of its secret: with 0 for what comes in, with 24 for what goes out.
fn @tls_keys(c: int, way: int) {
    let secret = @load(c + if way == 0 { 160 } else { 168 })
    let size = @load(c + 112)
    let length = @load(c + 128)
    @store(c + 64 + way, @cipher(@load(c + 120) == 1, @tls_derive(size, secret, "key", 0, 0, length), length))
    @store(c + 72 + way, @tls_derive(size, secret, "iv", 0, 0, 12))
    @store(c + 80 + way, 0)
}

// The rest of the handshake

// The certificates of the server: where the list of them is in the message, or 0.
fn @tls_certificates(c: int): int {
    let message = @tls_message(c)
    if message == 0 { return 0 }
    let end = message + 4 + @tls_length(message)
    // EncryptedExtensions: only answers to what the hello asked for.
    if @load_byte(message) != 8 || !@tls_extensions_fit(message + 4, end) || !@tls_only(message + 4, end, 0, 10, 16) { return @tls_nothing(c, 50, @tls_rules()) }
    let protocol = @tls_extension(message + 4, end, 16)
    if protocol != 0 && (@load_two(protocol - 2) != 11 || @equal(protocol, @from_hex(@word("000908687474702f312e31")) + 16, 11) == 0) { return @tls_nothing(c, 50, @tls_rules()) }
    let mut next = @tls_message(c)
    if next == 0 { return 0 }
    @store(c + 240, 0)
    if @load_byte(next) == 13 {
        // It would like one from this side, and gets an empty list. What it calls its question comes back with that, and is empty here.
        if @tls_length(next) < 3 || @load_byte(next + 4) != 0 || !@tls_extensions_fit(next + 5, next + 4 + @tls_length(next)) { return @tls_nothing(c, 50, @tls_rules()) }
        @store(c + 240, 1)
        next = @tls_message(c)
        if next == 0 { return 0 }
    }
    if @load_byte(next) != 11 { return @tls_nothing(c, 50, @tls_rules()) }
    next
}

// That the server has the secret of the key in its certificate: a signature of all that was said.
fn @tls_proof(c: int, leaf: int): bool {
    let size = @load(c + 112)
    let hash = @tls_hash(c)
    let message = @tls_message(c)
    if message == 0 { return false }
    let length = @tls_length(message)
    if @load_byte(message) != 15 || length < 4 || @load_two(message + 6) != length - 4 { return @tls_stops(c, 50, @tls_rules()) }
    let kind = @load_two(message + 4)
    let text = @scratch(98 + size)
    @fill(text, 32, 64)
    @copy(text + 64, @word("TLS 1.3, server CertificateVerify") + 16, 33)
    @store_byte(text + 97, 0)
    @copy(text + 98, hash, size)
    // Each of these is for one kind of key.
    let hashSize = if kind == 1027 || kind == 2052 { 32 } else if kind == 1283 || kind == 2053 { 48 } else if kind == 2054 { 64 } else { 0 }
    let way = if kind == 1027 || kind == 1283 { 3 } else { 2 }
    let wanted = if kind == 1027 { 2 } else if kind == 1283 { 3 } else { 1 }
    if hashSize == 0 || @load(leaf + 80) != wanted { return @tls_stops(c, 50, @tls_rules()) }
    if !@certificate_signature(leaf, way, hashSize, @digest(hashSize, text, 98 + size), message + 8, length - 4) {
        return @tls_stops(c, 51, @word("The server could not prove that the certificate is its own."))
    }
    true
}

// Both sides prove that they know the secrets and heard the same.
fn @tls_finish(c: int): bool {
    let size = @load(c + 112)
    let wanted = @tls_finished(c, @load(c + 160))
    let message = @tls_message(c)
    if message == 0 { return false }
    if @load_byte(message) != 20 || @tls_length(message) != size || !@same_bytes(message + 4, wanted, size) {
        return @tls_stops(c, 51, @word("Somebody has changed what the server and Pep said to each other."))
    }
    if @load(c + 144) != @load(c + 152) { return @tls_stops(c, 50, @tls_rules()) }
    let hash = @tls_hash(c)
    let master = @load(c + 176)
    let incoming = @tls_derive(size, master, "s ap traffic", hash, size, size)
    let outgoing = @tls_derive(size, master, "c ap traffic", hash, size, size)
    // For old machines on the way, which wait for this. It means nothing.
    let mark = @scratch(8)
    @store(mark, 1)
    let cipher = @load(c + 88)
    @store(c + 88, 0)
    if !@tls_record(c, 20, 771, mark, 1) { return false }
    @store(c + 88, cipher)
    let all = @load(c + 136)
    let mut end = @load(c + 144)
    if @load(c + 240) == 1 {
        let empty = @from_hex(@word("0b00000400000000")) + 16
        @copy(all + end, empty, 8)
        end += 8
        @store(c + 152, end)
        if !@tls_record(c, 22, 771, empty, 8) { return false }
    }
    let answer = @scratch(4 + size)
    @store_four(answer, 0x14000000 + size)
    @copy(answer + 4, @tls_finished(c, @load(c + 168)), size)
    if !@tls_record(c, 22, 771, answer, 4 + size) { return false }
    @store(c + 160, incoming)
    @store(c + 168, outgoing)
    @tls_keys(c, 0)
    @tls_keys(c, 24)
    // From now on this place is for the few messages that come later.
    @store(c + 144, 0)
    @store(c + 152, 0)
    @store(c + 224, 1)
    true
}

fn @tls_finished(c: int, secret: int): int {
    let size = @load(c + 112)
    @hmac(size, @tls_derive(size, secret, "finished", 0, 0, size), size, @tls_hash(c), size)
}

fn @tls_length(message: int): int { @load_four(message) & 16777215 }

// The next message of the handshake, or 0 when something went wrong. It may come in several records, and several in one.
fn @tls_message(c: int): int {
    let all = @load(c + 136)
    while true {
        let from = @load(c + 152)
        let there = @load(c + 144) - from
        if there >= 4 {
            let length = @tls_length(all + from)
            if length > 131072 { return @tls_nothing(c, 50, @word("The server sent a message that is too long.")) }
            if there >= 4 + length {
                @store(c + 152, from + 4 + length)
                return all + from
            }
        }
        // Room for one more record. A chain of certificates never needs so much.
        if @load(c + 144) > 262144 { return @tls_nothing(c, 50, @word("The server sent a message that is too long.")) }
        let kind = @tls_read(c, all + @load(c + 144))
        if kind < 0 { return 0 }
        if kind == 0 { return @tls_nothing(c, -1, @word("The server closed the connection in the middle of the TLS handshake.")) }
        if kind == 21 {
            if @tls_alert(c, all + @load(c + 144)) != 0 { return 0 }
            continue
        }
        if kind != 22 || @load(c + 216) == 0 { return @tls_nothing(c, 10, @tls_rules()) }
        @store(c + 144, @load(c + 144) + @load(c + 216))
    }
}

// Records

// Sends one, locked if there is a cipher for that. At most 16384 bytes.
fn @tls_record(c: int, kind: int, version: int, from: int, length: int): bool {
    let to = @load(c + 208)
    let cipher = @load(c + 88)
    let size = if cipher == 0 { length } else { length + 17 }
    @store_byte(to, if cipher == 0 { kind } else { 23 })
    @put_two(to + 1, version)
    @put_two(to + 3, size)
    @copy(to + 5, from, length)
    if cipher != 0 {
        // Its real kind is locked too.
        @store_byte(to + 5 + length, kind)
        @crypt(cipher, true, @tls_nonce(c, 24), to, 5, to + 5, length + 1, to + 5, to + 6 + length)
    }
    @link_write(c, to, size + 5)
}

// No nonce may come twice: the number of the record is mixed into it.
fn @tls_nonce(c: int, way: int): int {
    let nonce = @scratch(16)
    let number = @load(c + 80 + way)
    @store(c + 80 + way, number + 1)
    @copy(nonce, @load(c + 72 + way), 12)
    @store_eight(nonce + 4, @load_eight(nonce + 4) ^ number)
    nonce
}

// Reads the next record and opens it at `to`, where 16640 bytes have to fit. Gives its kind, 0 when the connection ended before
// it, or -1. Its length is in the connection.
fn @tls_read(c: int, to: int): int {
    while true {
        let there = @tls_fill(c, 5)
        if there < 1 { return there }
        let record = @load(c + 184) + @load(c + 192)
        let kind = @load_byte(record)
        let length = @load_two(record + 3)
        if kind < 20 || kind > 23 || @load_byte(record + 1) != 3 { return @tls_wrong(c, 10, @word("What answers there does not speak TLS.")) }
        let cipher = @load(c + 64)
        if length > (if cipher == 0 { 16384 } else { 16640 }) { return @tls_wrong(c, 22, @word("The server sent a record that is too long.")) }
        let all = @tls_fill(c, 5 + length)
        if all < 0 { return -1 }
        if all == 0 { return @link_wrong(c, 3, @word("The connection was cut off in the middle.")) }
        // It may lie elsewhere now.
        let data = @load(c + 184) + @load(c + 192) + 5
        @store(c + 192, @load(c + 192) + 5 + length)
        if kind == 20 {
            // For old machines on the way. Only during the handshake, and only this one byte.
            if @load(c + 224) == 1 || length != 1 || @load_byte(data) != 1 { return @tls_wrong(c, 10, @tls_rules()) }
            continue
        }
        if cipher == 0 {
            if kind == 23 { return @tls_wrong(c, 10, @tls_rules()) }
            @copy(to, data, length)
            @store(c + 216, length)
            return kind
        }
        if kind == 21 && length == 2 {
            // Not locked, from a server that could not make keys. Anybody could have sent it, but then too the connection is of no use.
            return @tls_said(c, @load_byte(data + 1))
        }
        if kind != 23 { return @tls_wrong(c, 10, @tls_rules()) }
        if length < 17 { return @tls_wrong(c, 20, @word("The server sent something that was damaged on its way.")) }
        let mark = @get(0)
        let tag = @scratch(16)
        @crypt(cipher, false, @tls_nonce(c, 0), data - 5, 5, data, length - 16, to, tag)
        let isRight = @same_bytes(tag, data + length - 16, 16)
        @set(0, mark)
        if !isRight { return @tls_wrong(c, 20, @word("The server sent something that was damaged on its way.")) }
        // After the last byte that is not zero there is nothing, and that one is the kind.
        let mut end = length - 17
        while end >= 0 && @load_byte(to + end) == 0 { end -= 1 }
        if end > 16384 { return @tls_wrong(c, 22, @word("The server sent a record that is too long.")) }
        if end < 0 { return @tls_wrong(c, 10, @tls_rules()) }
        let inside = @load_byte(to + end)
        if inside < 21 || inside > 23 { return @tls_wrong(c, 10, @tls_rules()) }
        @store(c + 216, end)
        return inside
    }
}

// Waits until there are so many bytes. 1, or 0 when the connection ended and there is nothing at all, or -1.
fn @tls_fill(c: int, count: int): int {
    let buffer = @load(c + 184)
    // Also when all is there: a server that never stops talking must not go on for ever.
    if @link_is_late(c) { return -1 }
    while @load(c + 200) - @load(c + 192) < count {
        let there = @load(c + 200) - @load(c + 192)
        if @load(c + 192) + count > 66560 || there == 0 {
            @http_move_down(buffer, buffer + @load(c + 192), there)
            @store(c + 192, 0)
            @store(c + 200, there)
        }
        let more = @link_read(c, buffer + @load(c + 200), 66560 - @load(c + 200))
        if more < 0 { return -1 }
        if more == 0 {
            if there == 0 { return 0 }
            return @link_wrong(c, 3, @word("The connection was cut off in the middle."))
        }
        @store(c + 200, @load(c + 200) + more)
    }
    1
}

// What the other side says went wrong. 0 when that is nothing, 1 when it is the end, or -1.
fn @tls_alert(c: int, at: int): int {
    if @load(c + 216) != 2 { return @tls_wrong(c, 50, @tls_rules()) }
    let what = @load_byte(at + 1)
    if what == 90 { return 0 }
    if what == 0 && @load(c + 224) == 1 { return 1 }
    @tls_said(c, what)
}

fn @tls_said(c: int, what: int): int {
    // Nothing is told to one that is gone.
    @store(c + 232, -1)
    @link_wrong(c, 3, @word(@tls_meaning(what)))
}

fn @tls_meaning(what: int): string {
    match what {
        0 -> "The server closed the connection in the middle of the TLS handshake."
        40 -> "The server and Pep know no cipher, key or signature in common, or it does not speak TLS 1.3 (TLS alert 40)."
        70 -> "The server only speaks TLS 1.2 or older, which Pep does not: it needs TLS 1.3 (TLS alert 70)."
        112 -> "The server does not know a host with this name (TLS alert 112)."
        116 -> "The server wants a certificate from its clients, and Pep has none (TLS alert 116)."
        _ -> "The server ended the connection (TLS alert {what})."
    }
}

// After the handshake

fn @tls_send(c: int, from: int, length: int): bool {
    let mut at = 0
    while at < length {
        let mark = @get(0)
        let count = if length - at < 16384 { length - at } else { 16384 }
        let isSent = @tls_record(c, 23, 771, from + at, count)
        @set(0, mark)
        if !isSent { return false }
        at += count
    }
    true
}

// More of the answer, where 16640 bytes have to fit. How many, 0 when the server says that this is all, or -1.
fn @tls_receive(c: int, to: int): int {
    while true {
        let kind = @tls_read(c, to)
        if kind < 0 { return -1 }
        // Anybody can end a connection of TCP. Only what the server itself has said is the end.
        if kind == 0 { return @link_wrong(c, 6, @word("The connection was cut off before the answer was complete.")) }
        if kind == 23 {
            // Not in the middle of a message of another kind.
            if @load(c + 144) != @load(c + 152) { return @tls_wrong(c, 10, @tls_rules()) }
            if @load(c + 216) > 0 {
                @store(c + 240, 0)
                return @load(c + 216)
            }
        } else if kind == 21 {
            let end = @tls_alert(c, to)
            if end == 1 { return 0 }
            if end < 0 { return -1 }
        } else if !@tls_later(c, to) {
            return -1
        }
        // A few of them are usual, such as tickets. One that sends nothing else would keep this process from all others.
        @store(c + 240, @load(c + 240) + 1)
        if @load(c + 240) > 32 { return @tls_wrong(c, 10, @word("The server sends messages of TLS without end, and no data.")) }
    }
}

// A message after the handshake: tickets, which nobody needs here, and new keys.
fn @tls_later(c: int, from: int): bool {
    let all = @load(c + 136)
    let length = @load(c + 216)
    let end = @load(c + 144)
    if length == 0 || end > 262144 { return @tls_stops(c, 10, @tls_rules()) }
    @copy(all + end, from, length)
    @store(c + 144, end + length)
    while @load(c + 144) - @load(c + 152) >= 4 {
        let message = all + @load(c + 152)
        let size = @tls_length(message)
        if size > 131072 { return @tls_stops(c, 50, @tls_rules()) }
        if @load(c + 144) - @load(c + 152) < 4 + size { return true }
        @store(c + 152, @load(c + 152) + 4 + size)
        let kind = @load_byte(message)
        if kind == 24 {
            // The next record is locked with the new key, so nothing may come after this one here.
            let isAsked = @load_byte(message + 4)
            if size != 1 || isAsked > 1 || @load(c + 144) != @load(c + 152) { return @tls_stops(c, 50, @tls_rules()) }
            @tls_renew(c, 0)
            if isAsked == 1 {
                // CLIENTS: if @load(c + 248) == 3 && @socket_owes(c) { continue }
                if !@tls_answer(c) { return false }
            }
        } else if kind != 4 {
            return @tls_stops(c, 10, @tls_rules())
        }
    }
    if @load(c + 144) == @load(c + 152) {
        @store(c + 144, 0)
        @store(c + 152, 0)
    }
    true
}

// New keys for what goes out, as the server has asked for.
fn @tls_answer(c: int): bool {
    let mark = @get(0)
    let isSent = @tls_record(c, 22, 771, @from_hex(@word("1800000100")) + 16, 5)
    @set(0, mark)
    if !isSent {
        // Nothing can come after a half of it.
        @store(c + 232, -1)
        return false
    }
    @tls_renew(c, 24)
    true
}

fn @tls_renew(c: int, way: int) {
    let place = c + if way == 0 { 160 } else { 168 }
    let size = @load(c + 112)
    // Right where the old one is, so that a server which does this again and again uses no more memory.
    let mark = @get(0)
    let secret = @tls_derive(size, @load(place), "traffic upd", 0, 0, size)
    @copy(@load(place), secret, size)
    @set(0, mark)
    let kept = @load(c + 64 + way)
    let start = @load(c + 72 + way)
    @tls_keys(c, way)
    @copy(kept, @load(c + 64 + way), 1088)
    @copy(start, @load(c + 72 + way), 12)
    @store(c + 64 + way, kept)
    @store(c + 72 + way, start)
    @set(0, mark)
}

// Says goodbye, or what was wrong, and forgets all secrets.
fn @tls_close(c: int) {
    let alert = @load(c + 232)
    if @load(c + 24) == 0 || (alert > 0 && @load(c + 136) != 0) {
        let text = @scratch(8)
        let problem = @load(c + 24)
        let reason = @load(c + 32)
        let until = @load(c + 8)
        @store(text, if problem == 0 { 1 } else { 2 + alert * 256 })
        // Whether it arrives does not matter any more, so this never waits, and changes nothing about the result.
        @store(c + 8, 0)
        @tls_record(c, 21, 771, text, 2)
        @store(c + 24, problem)
        @store(c + 32, reason)
        @store(c + 8, until)
    }
    for i in 0..2 {
        if @load(c + 64 + i * 24) != 0 { @fill(@load(c + 64 + i * 24), 0, 1088) }
        if @load(c + 160 + i * 8) != 0 { @fill(@load(c + 160 + i * 8), 0, 64) }
    }
    if @load(c + 176) != 0 { @fill(@load(c + 176), 0, 64) }
}
