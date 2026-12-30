<?php

declare(strict_types=1);

// tools/let-mut.php, which turns the `var` of older programs into `let mut`, and nothing else.

use Pep\Compiler;

require __DIR__ . '/../support.php';

$tool = (string) realpath(__DIR__ . '/../../tools/let-mut.php');
/** @return array{string, string, int} What it prints about these, without the name of the folder. */
$convert = static function (string $folder, string ...$paths) use ($tool): array {
    [$output, $errors, $status] = execute([PHP_BINARY, '-n', $tool, ...array_map(static fn(string $path): string => "{$folder}/{$path}", $paths)]);

    return [str_replace("{$folder}/", '', $output), str_replace("{$folder}/", '', $errors), $status];
};

$old = <<<'PEP'
    // var a = 1
    var a = 1 // var b = 2
    var  variable: list<string> = ["var c = 3", 'var d = "{a}"', "é{if a == 1 { var é1 = "é" }}"]
    	var x = 1; var y = 2
    let text = """
        var e = 5
        {if a == 1 { var f = "var"
        f } else { "" }}
        """
    let raw = '''
        var g = 6 {a}
        '''
    let ü = "ü" + if true { var h = "ü" + if true { var i = "i"
    i } else { "" }
    h } else { "" }
    let avar = var_a + a.var + S { var: 1 }.n
    let other: map<string, int> = [:] $ var j = 1
    var k = @load(8)
    PEP;
// A name has only the letters a to z, so the lexer stops at that one, as behind a `;` and a `$`.
$old = str_replace(['var é1', 'let ü'], ['var e1', 'let u'], $old);
$new = strtr($old, [
    "\nvar a = 1" => "\nlet mut a = 1", 'var  variable' => 'let mut  variable', 'var e1' => 'let mut e1', "\tvar x" => "\tlet mut x", 'var f' => 'let mut f',
    'var h' => 'let mut h', 'var i' => 'let mut i', 'var k' => 'let mut k',
]);
$folder = files([
    'old.pep' => $old,
    'marked.pep' => "\xEF\xBB\xBFvar a = 1\r\nvar b = 2\r\n",
    'new.pep' => "let mut a = 1\nlet mut = 2\nprint(\"var b = 3\")\n",
    'wrong.pep' => "\xFF\nvar a = 1\n",
    'notes.txt' => "var a = 1\n",
    'read.md' => $markdown = <<<'MD'
        A `var a = 1` in the text stays.

        ```pep
        var a = 1
        // var b = 1
        ```
        ```js
        var c = 1
        ```
        ```
        var d = 1
        ```
        - In a list:
          ```pep server
          var e = "é" + if true { var f = "f"
          f } else { "" }
          ```

        ````md
        ```pep
        var g = 1
        ```
        ````
        ~~~pep shop/users.pep
        fn h() { var h = 1
        }
        ~~~
        ```pepper
        var i = 1
        ```
        ```pep
        ```
        ```pep
        var j = 1
        MD,
    'below/a.pep' => "var a = 1\n",
    'below/.hidden/a.pep' => "var a = 1\n",
    'below/b.php' => "var a = 1\n",
    'below/pep.json' => '{}',
    'below/packages/money/a.pep' => "var a = 1\n",
    'below/more/packages/a.pep' => "var a = 1\n",
]);
$read = static fn(string $path): string => (string) file_get_contents("{$folder}/{$path}");
$unread = "old.pep:4: Pep has no semicolons. A statement ends with its line. What comes after it was not read, so look there yourself.\n";

[$output, $errors, $status] = $convert($folder, 'old.pep');
same('says how many', ["old.pep: 8\n", 0], [$output, $status]);
same('says what it did not read', $unread, substr($errors, 0, strlen($unread)));
same('only what is a variable', $new, $read('old.pep'));
same('twice is once', ['', 0, $new], [$convert($folder, 'old.pep')[0], $status, $read('old.pep')]);

same('the mark and the ends of lines stay', ["marked.pep: 2\n", '', 0], $convert($folder, 'marked.pep'));
same('all of it', "\xEF\xBB\xBFlet mut a = 1\r\nlet mut b = 2\r\n", $read('marked.pep'));
same('nothing to do', ['', '', 0], $convert($folder, 'new.pep'));
same('no text', ['', "wrong.pep:1: This file is not valid UTF-8 text. What comes after it was not read, so look there yourself.\n", 0], $convert($folder, 'wrong.pep'));
same('and it stays', "\xFF\nvar a = 1\n", $read('wrong.pep'));

same('Markdown', ["read.md: 5\n", '', 0], $convert($folder, 'read.md'));
same('only the examples in Pep', strtr($markdown, [
    "pep\nvar a" => "pep\nlet mut a", 'var e' => 'let mut e', 'var f' => 'let mut f', 'var h' => 'let mut h', 'var j' => 'let mut j',
]), $read('read.md'));

same('a folder', ["below/a.pep: 1\nbelow/more/packages/a.pep: 1\n", '', 0], $convert($folder, 'below'));
same('without what is hidden, of others or no Pep', array_fill(0, 3, "var a = 1\n"), array_map($read, ['below/.hidden/a.pep', 'below/b.php', 'below/packages/money/a.pep']));
same('another file', ['', "notes.txt is neither a .pep nor a .md file.\n", 1], $convert($folder, 'notes.txt'));
same('a file that is not there', ['', "Cannot read none.pep.\n", 1], $convert($folder, 'none.pep'));
same('nothing', 2, execute([PHP_BINARY, '-n', $tool])[2]);

// What it gives is the same program.
$old = "var a = [1]\nfn f(n: int): int { var b = n\nb += 1\nb }\nfor i in 0..3 { a.push(f(i)) }\nprint(\"{a.len} var \" + if true { var c = a\nc[0].toString() } else { \"\" })\n";
$folder = files(['a.pep' => $old]);
same('refused before', '`var` is now `let mut`.', (new Compiler($old, 'a.pep'))->check()[0]->getMessage());
$convert($folder, 'a.pep');
same('runs after', ["4 var 1\n", '', 0], program((string) file_get_contents("{$folder}/a.pep")));

// A Markdown file with the mark that some editors put before the first byte: its first block was left as it was.
$marked = files(['marked.md' => "\xEF\xBB\xBF```pep\nvar x = 1\n```\n"]);
$convert($marked, 'marked.md');
same('a block right after a byte order mark', "\xEF\xBB\xBF```pep\nlet mut x = 1\n```\n", (string) file_get_contents("{$marked}/marked.md"));

// A block behind `??` that changes what the index or the key was made of, or puts something there itself.
modes('a `??` block that changes the index, the key or the place', <<<'PEP'
    let mut xs: list<int?> = [none, none]
    let mut i = 0
    (xs[i] ?? {
        i = 1
        42
    }) += 1
    let mut m: map<int, list<string>> = []
    m[2] = ["keep" + "!"]
    let mut k = 1
    (m[k] ?? {
        k = 2
        ["new" + "!"]
    }).push("z")
    let mut l: map<string, list<string>> = []
    (l["a"] ?? {
        l["a"] = ["gone" + "!"]
        ["new" + "!"]
    }).push("z")
    let mut m1: map<string, list<int>> = []
    let mut v1 = 10
    (m1["a"] ?? {
        v1 = 99
        [1]
    }).push(v1)
    let mut at1 = 0
    (m1["b"] ?? {
        at1 = 2
        [1, 2, 3]
    }).insert(at1, 99)
    print("{xs[0] ?? -1} {xs[1] ?? -1} {m.has(1)} {(m[2] ?? []).join(",")} {(l["a"] ?? []).join(",")}")
    print("{(m1["a"] ?? []).map(fn(x) { "{x}" }).join(",")} {(m1["b"] ?? []).map(fn(x) { "{x}" }).join(",")}")
    PEP, "43 -1 true keep! new!,z\n1,10 99,1,2,3\n");

// Round 23: the same for a value that is assigned, put under a key or removed, and for the index behind such a place.
modes('a ?? block in the target changes what is assigned', <<<'PEP'
    let mut m1: map<string, int> = []
    let mut v1 = 10
    (m1["a"] ?? {
        v1 = 99
        1
    }) += v1
    let mut m2: map<string, int> = []
    let mut v2 = 10
    (m2["a"] ?? {
        v2 = 99
        1
    }) += v2 + 0

    let mut r1m: map<string, map<int, int>> = []
    let mut k1 = 1
    let r1 = (r1m["a"] ?? {
        k1 = 2
        [1: 10, 2: 20]
    }).remove(k1)
    let mut r2m: map<string, map<int, int>> = []
    let mut k2 = 1
    let r2 = (r2m["a"] ?? {
        k2 = 2
        [1: 10, 2: 20]
    }).remove(k2 + 0)

    let mut l1m: map<int, list<int>> = []
    let mut i1 = 0
    (l1m[1] ?? {
        i1 = 1
        [10, 20]
    })[i1] = 99
    let mut l2m: map<int, list<int>> = []
    let mut i2 = 0
    (l2m[1] ?? {
        i2 = 1
        [10, 20]
    })[i2 + 0] = 99

    print("plus={m1["a"] ?? -1}/{m2["a"] ?? -1} rem={r1 ?? -1}/{r2 ?? -1} idx={(l1m[1] ?? [])[0]},{(l1m[1] ?? [])[1]}/{(l2m[1] ?? [])[0]},{(l2m[1] ?? [])[1]}")
    PEP, "plus=11/11 rem=10/10 idx=99,20/99,20\n");

// Round 23: a function of the library that only calls `@` ones gives back what those took (16 bytes and more a call).
modes('library functions that give a number leave no scratch memory', <<<'PEP'
    fn pages(): int {
        let status = file.read("/proc/self/statm") catch { _ -> "" }
        status.split(" ")[1].toInt() ?? 0
    }
    let before = pages()
    let mut n = 0
    for i in 0..400000 {
        n += time.milliseconds() % 2 + time.microseconds() % 2 + time.now() % 2
        if i % 8 == 0 && file.exists("/tmp") && file.isFolder("/tmp") && !file.isLink("/tmp") { n += crypto.random(0, 1) }
    }
    print(pages() - before < 300)
    PEP, "true\n");
