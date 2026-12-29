// Addresses of the web and their parts. It refuses what two programs could read differently, so that who looks at the host of
// an address looks at the one where a browser or a client would go.

// `host` is in small letters, and an IPv6 address stands in `[ ]`. `port` is the usual one of the scheme where the address has
// none, and 0 where that is not known. `path`, `query` and `fragment` are as they stand there, with a `%20` for a space.
struct url.Parts {
    scheme: string = "https"
    user: string = ""
    password: string = ""
    host: string
    port: int = 0
    path: string = "/"
    query: string = ""
    fragment: string = ""
}

error url.Invalid { problem: string }

fn url.parse(text: string): url.Parts fails url.Invalid {
    if !text.isUtf8() { fail url.Invalid { problem: "is no text" } }
    for byte in text.bytes() {
        if byte <= 32 || byte == 127 { fail url.Invalid { problem: "has a space or something else that nobody sees in it. A space is %20" } }
        // Browsers read it as a `/`, and others do not.
        if byte == 92 { fail url.Invalid { problem: "has a \\ in it" } }
    }
    let at = text.indexOf("://") ?? fail url.Invalid { problem: "does not start like https://" }
    let scheme = text.slice(0, at).lower()
    if !@url_is_scheme(scheme) { fail url.Invalid { problem: "does not start like https://" } }
    let rest = text.slice(at + 3)
    let end = @url_first(rest, "/?#")
    let who = rest.slice(0, end)
    let more = rest.slice(end)
    let hash = more.indexOf("#") ?? more.len
    let place = more.slice(0, hash)
    let question = place.indexOf("?") ?? place.len
    let path = place.slice(0, question)

    let sides = who.split("@")
    if sides.len > 2 { fail url.Invalid { problem: "has more than one @ before its path" } }
    let names = if sides.len == 2 { sides[0] } else { "" }
    let colon = names.indexOf(":") ?? names.len
    let wrong = url.Invalid { problem: "has a % without two digits of a hexadecimal number behind it" }
    let user = names.slice(0, colon).urlDecode() ?? fail wrong
    let password = names.slice(colon + 1).urlDecode() ?? fail wrong

    let target = sides[sides.len - 1]
    // Of `[::1]:80` the last colon, but none in the brackets.
    let bracket = target.lastIndexOf("]") ?? -1
    let before = target.indexOf(":") ?? target.len
    let split = if bracket < 0 { before } else { bracket + 1 }
    if bracket < 0 && target.slice(split + 1).contains(":") { fail url.Invalid { problem: "has more than one : in its host. An IPv6 address stands in [ ]" } }
    if bracket >= 0 && split < target.len && target.byteAt(split) != 58 { fail url.Invalid { problem: "has something between its host and its path" } }
    let mut port = @url_port(scheme)
    if split < target.len {
        let digits = target.slice(split + 1)
        port = if digits.startsWith("-") || digits.len > 5 { 0 } else { digits.toInt() ?? 0 }
        if port < 1 || port > 65535 { fail url.Invalid { problem: "has a port that is not from 1 to 65535" } }
    }
    let host = @url_host(target.slice(0, split))?
    if [path, place, more].any(fn(part) { part.urlDecode() == none }) { fail wrong }
    url.Parts {
        scheme, user, password, host, port
        path: if path == "" { "/" } else { @url_safe(path, "") }
        query: @url_safe(place.slice(question + 1), "?[]")
        fragment: @url_safe(more.slice(hash + 1), "?")
    }
}

// The address again, or a new one. What cannot stand in its path, query or fragment is encoded, and nothing twice. A host, a
// scheme or a port that cannot be one is a mistake.
fn url.text(parts: url.Parts): string {
    let origin = @url_origin(parts)
    let who = if parts.user == "" && parts.password == "" { "" } else { parts.user.urlEncode() + (if parts.password == "" { "" } else { ":" + parts.password.urlEncode() }) + "@" }
    let start = parts.scheme.lower().len + 3
    let path = (if parts.path.startsWith("/") { "" } else { "/" }) + @url_safe(parts.path, "")
    let query = if parts.query == "" { "" } else { "?" + @url_safe(parts.query, "?[]") }
    let fragment = if parts.fragment == "" { "" } else { "#" + @url_safe(parts.fragment, "?") }
    origin.slice(0, start) + who + origin.slice(start) + path + query + fragment
}

// Names and values as they stand behind the `?`. `http.values` reads them.
fn url.query(values: map<string, string>): string {
    let mut all: list<string> = []
    for name, value in values { all.push(name.urlEncode() + "=" + value.urlEncode()) }
    all.join("&")
}

// Scheme, host and port, `https://example.com`: who is behind an address. The usual port is left out.
fn url.origin(parts: url.Parts): string { @url_origin(parts) }

// Whether both are addresses, and of the same origin.
fn url.sameOrigin(a: string, b: string): bool {
    let one = url.parse(a) catch { _ -> return false }
    let other = url.parse(b) catch { _ -> return false }
    one.scheme == other.scheme && one.host == other.host && one.port == other.port
}

fn @url_origin(parts: url.Parts): string {
    let scheme = parts.scheme.lower()
    if !@url_is_scheme(scheme) { @stop(@place(@word("")), @word("`{parts.scheme}` is no scheme of an address, such as https.")) }
    if parts.port < 0 || parts.port > 65535 { @stop(@place(@word("")), @word("The port of an address is 1 to 65535, or 0 for the usual one. This one is {parts.port}.")) }
    let host = @url_host(parts.host) catch {
        url.Invalid { problem } -> {
            @stop(@place(@word("")), @word("`{parts.host}` is no host: the address {problem}."))
            ""
        }
    }
    scheme + "://" + host + if parts.port == 0 || parts.port == @url_port(scheme) { "" } else { ":{parts.port}" }
}

fn @url_port(scheme: string): int {
    match scheme { "https" | "wss" -> 443, "http" | "ws" -> 80, _ -> 0 }
}

fn @url_is_scheme(scheme: string): bool {
    if scheme == "" || scheme.byteAt(0) < 97 || scheme.byteAt(0) > 122 { return false }
    scheme.bytes().all(fn(byte) { (byte >= 97 && byte <= 122) || (byte >= 48 && byte <= 57) || byte == 43 || byte == 45 || byte == 46 })
}

// Where the first of these stands, or the length.
fn @url_first(text: string, signs: string): int {
    let mut first = text.len
    for sign in signs.chars() { first = first.min(text.indexOf(sign) ?? text.len) }
    first
}

// What has a meaning in all of these stays, and so does a `%41`. All else becomes one: other letters than those of ASCII, quotes,
// brackets, and what would end this part.
fn @url_safe(text: string, more: string): string {
    let allowed = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~!$&'()*+,;=:@/" + more
    let mut safe = ""
    for i, byte in text.bytes() {
        let one = [byte].fromBytes()
        safe += if (byte == 37 && text.slice(i, i + 3).len == 3 && text.slice(i, i + 3).urlDecode() != none) || (byte < 128 && allowed.contains(one)) { one } else { one.urlEncode() }
    }
    safe
}

fn @url_host(given: string): string fails url.Invalid {
    let host = given.lower()
    if host == "" { fail url.Invalid { problem: "has no host" } }
    if host.startsWith("[") {
        let groups: list<int>? = if host.endsWith("]") { @url_ipv6(host.slice(1, -1)) } else { none }
        return "[" + @url_ipv6_text(groups ?? fail url.Invalid { problem: "has no right IPv6 address in the [ ]" }) + "]"
    }
    if host.bytes().any(fn(byte) { byte > 127 }) { fail url.Invalid { problem: "has a host with other letters than a to z. Write the name that DNS has for it, which starts with xn--" } }
    if host.endsWith(".") { fail url.Invalid { problem: "has a dot at the end of its host" } }
    let parts = host.split(".")
    for part in parts {
        let isRight = part.bytes().all(fn(byte) { (byte >= 97 && byte <= 122) || (byte >= 48 && byte <= 57) || byte == 45 || byte == 95 })
        if part == "" || part.len > 63 || host.len > 253 || part.startsWith("-") || part.endsWith("-") || !isRight { fail url.Invalid { problem: "has a host that cannot be one" } }
    }
    // `127.1`, `0177.0.0.1`, `0x7f000001` and `2130706433` are all 127.0.0.1 for some programs.
    let last = parts[parts.len - 1]
    if last.bytes().all(fn(byte) { byte >= 48 && byte <= 57 }) || last.startsWith("0x") {
        if parts.len != 4 || parts.any(fn(part) { @url_byte(part) < 0 }) { fail url.Invalid { problem: "has a number as its host that is not written like 127.0.0.1" } }
    }
    host
}

// One of the four numbers of an IPv4 address, or -1.
fn @url_byte(part: string): int {
    let number = part.toInt() ?? -1
    if number > 255 || "{number}" != part { -1 } else { number }
}

// Its eight numbers.
fn @url_ipv6(text: string): list<int>? {
    let halves = text.split("::")
    if halves.len > 2 { return none }
    let mut sides: list<list<int>> = []
    for i, half in halves {
        let mut groups: list<int> = []
        let parts: list<string> = if half == "" { [] } else { half.split(":") }
        for j, part in parts {
            if part.contains(".") && i == halves.len - 1 && j == parts.len - 1 {
                let bytes = part.split(".").map(@url_byte)
                if bytes.len != 4 || bytes.contains(-1) { return none }
                groups += [bytes[0] * 256 + bytes[1], bytes[2] * 256 + bytes[3]]
                continue
            }
            if part.len < 1 || part.len > 4 || part.startsWith("-") { return none }
            groups.push(part.toInt(16) ?? return none)
        }
        sides.push(groups)
    }
    if sides.len == 1 { return if sides[0].len == 8 { sides[0] } else { none } }
    let missing = 8 - sides[0].len - sides[1].len
    if missing < 1 { return none }
    let mut all = sides[0]
    for _ in 0..missing { all.push(0) }
    all + sides[1]
}

// The one way to write it: the longest row of zeros, and of two the first, is `::`.
fn @url_ipv6_text(groups: list<int>): string {
    let mut start = 0
    let mut most = 0
    for i in 0..8 {
        let mut count = 0
        while i + count < 8 && groups[i + count] == 0 { count += 1 }
        if count > most {
            most = count
            start = i
        }
    }
    let written = fn(some: list<int>): string { some.map(fn(group) { group.toString(16) }).join(":") }
    if most < 2 { return written(groups) }
    written(groups.slice(0, start)) + "::" + written(groups.slice(start + most))
}
