<?php

declare(strict_types=1);

// A variable called like a file that is used: from where it is declared to the end of its block the name is that
// of the variable, as with one called like a part of the library.

use Pep\Compiler;
use Pep\Problem;

require __DIR__ . '/../support.php';

$links = <<<'PEP'
    pub struct Link { url: string, clicks: int = 0, all: int = 7 }
    pub enum Kind { Short, Long }
    pub error Gone { id: int = 3 }
    pub const limit = 100
    pub fn all(): list<Link> { [Link { url: "/a" }, Link { url: "/b", clicks: 5 }] }
    pub fn find(id: int): Link fails Gone {
        if id > 1 { fail Gone }
        all()[id]
    }
    pub fn gone(): Gone { Gone { id: 9 } }
    pub fn twice(n: int): int { n * 2 }
    fn hidden() { }
    PEP;

modes('variables called like a file', <<<'PEP'
    use "links"
    use "shop/request" as input
    use "/shop/user"
    struct Page<T> { links: list<T>, input: int = 1 }
    enum Shape { Many { links: list<links.Link> }, One }

    // Each parameter, and each function without a name, in its own place.
    fn count(links: list<links.Link>): int { links.len + links.filter(fn(link) { link.clicks > 0 }).len }
    fn other(): int { links.all().len + links.limit }
    fn total(links: int, most: int = links.limit): int { links + most }
    fn wrap<T>(links: list<T>, input: T): Page<T> { Page { links: links.reversed() + [input] } }
    fn first<T>(input: Page<T>): T? { input.links.first() }
    fn show(user: user.User): string { "{user.name} {user.name.len}" }
    fn failing(links: links.Gone): int fails links.Gone { fail links }
    fn never(): int fails links.Gone { fail links.gone() }

    print(links.all().len)
    for links in links.all() { print(links.url) }
    print(links.limit)
    if true {
        let links = links.all()
        print("{links.len} {links[1].clicks} {count(links)}")
        print(links
            .map(fn(link) { link.url })
            .join(","))
        // The types of the file stay what they are.
        let one = links.Link { url: "/c", clicks: links.len }
        let kind = links.Kind.Long
        print("{one.clicks} {kind}")
    }
    print(links.twice(4))
    var input = input.read("a b")
    input.words.push("c")
    input.words += ["d"]
    input.size = -input.words.len
    print("{input.words.join("+")} {input.size} {-input.size}")
    let remembers = fn(): int { input.words.len + links.limit }
    input.words = []
    print(remembers())
    let inner = fn(links: string): string { links.upper() + (fn(): string { links.lower() })() }
    print(inner("Ab"))
    if let links = links.all().get(1) { print(links.all) }
    match Shape.Many { links: links.all() } {
        Many { links } -> print(links.len),
        _ -> print(links.limit),
    }
    match links.all() { [links, _] -> print(links.url), _ -> {} }
    let id = links.find(5) catch { links.Gone { id: links } -> links.Link { url: "gone", clicks: links.max(1) } }
    print(id.clicks)
    print(total(1) + total(1, 1) + other())
    print((first(wrap(["x", "y"], "z")) ?? "none") + "{wrap([1], 2).links.len}")
    print(show(user.User { name: "Dau" }))
    print(failing(links.gone()) catch { links.Gone { id: n } -> n } + never() catch { _ -> 1 })
    match 100 { links.limit -> print("limit"), _ -> print("other") }
    PEP, "2\n/a\n/b\n100\n2 5 3\n/a,/b\n2 Long\n8\na+b+c+d -4 4\n104\nABab\n7\n2\n/a\n3\n205\ny2\nDau 3\n10\nlimit\n", file: files([
        'links.pep' => $links,
        'shop/request.pep' => "pub struct Request { words: list<string>, size: int = 0 }\npub fn read(t: string): Request { Request { words: t.split(\" \") } }\n",
        'shop/user.pep' => 'pub struct User { name: string }',
    ]) . '/main.pep');

// What is said about it, with the line, the column and what to write.
foreach ([
    "let links = links.all()\nlet a = links.find(1)?\nprint(links.limit)" => [
        '3:9 `links` is your variable here, so `links.find` is not that of links.pep. Give the variable another name, or the file with `as`. Write: let other = ...',
        '4:7 `links` is your variable here, so `links.limit` is not that of links.pep. Give the variable another name, or the file with `as`. Write: let other = ...',
    ],
    "fn f(links: links.Link): int { links.find(1) }\nfn g(links: int?): int { links.limit }" => [
        '2:32 `links` is your variable here, so `links.find` is not that of links.pep. Give the variable another name, or the file with `as`. Write: let other = ...',
        '3:26 `links` is your variable here, so `links.limit` is not that of links.pep. Give the variable another name, or the file with `as`. Write: let other = ...',
    ],
    // Only what the file gives to others can be meant.
    "let links = [1]\nprint(links.hidden)\nprint(links.length)" => ['3:13 A `list<int>` has no `hidden`.', '4:13 A `list<int>` has no `length`. Write: len'],
    "print(links.hidden())\nprint(links.nothing)\nlet links = 1\nprint(links.max(5))" => [
        '2:7 `hidden` is private to its file. Put `pub` before it in links.pep, line 12. Write: pub fn hidden',
        '3:7 There is no `nothing` in links.pep. It has `Link`, `Kind`, `Gone`, `limit`, `all`, `find`, `gone`, `twice`.',
    ],
    // One that a block had is gone after it.
    "if true { let links = 1\nprint(links) }\nprint(links)" => ['4:7 `links` is the file `links.pep`. Say what in it, such as `links.find(...)`.'],
    "let links = 1\nlet links = 2" => ['3:5 There is already a variable `links` here. Choose another name.'],
    "let links = 1\nfn f(): int { links + links.limit }" => ['3:15 A function does not see `links`, which is outside it. Pass it as a parameter, or make it a `const`, which every function sees. Write: const links = 1'],
    "const links = 1" => ['2:7 `links` is the file `links.pep` here. Choose another name for the constant, or for the file with `as`.'],
    "let links = 1\nmatch 5 { links.limit -> print(1), _ -> {} }" => ['3:11 `links.limit` is nothing to compare with. Use a value, a constant, a variant, or `_` for all others. Write: _'],
    // What to write is right where it stands.
    "let links = 1\nprint(twice(2))\nprint(limit)\nlet a: Link = 5" => ['3:7 There is no function `twice`.', '4:7 There is nothing called `limit`.', '5:8 There is no type `Link`. Write: links.Link'],
    "print(twice(2))" => ['2:7 There is no function `twice`. Write: links.twice'],
    // A mistake in the line that makes the variable, or before its uses, is one mistake.
    "let links = 1 1\nprint(links.size)" => ['2:15 Expected the end of the line, found `1`.'],
    "fn f(links: list<int>) {\nlet a = links.size links.other\n}" => ['3:20 Expected the end of the line, found `links.other`.'],
] as $source => $expected) {
    $said = array_map(
        static fn(Problem $problem): string => "{$problem->position->line}:{$problem->position->column} {$problem->getMessage()}" . ($problem->write === null ? '' : " Write: {$problem->write}"),
        (new Compiler("use \"links\"\n{$source}", files(['links.pep' => $links]) . '/main.pep'))->check(),
    );
    same("message for {$source}", $expected, array_map(static fn(string $one): string => (string) preg_replace('~/dev/shm/\S+/(?=links\.pep)~', '', $one), $said));
}
