<?php

declare(strict_types=1);

// Programs of more than one file. (Reading and writing files is in files.php.)

use Pep\Compiler;

require __DIR__ . '/../support.php';

$pep = (string) realpath(__DIR__ . '/../../bin/pep');
$users = <<<'PEP'
    pub struct User { name: string, level: Level = Level.Low, tags: list<string> = [] }
    pub enum Level { High = "high", Low = "low" }
    pub enum Shape { Dot, Square { side: int, by: User } }
    pub error NotFound { id: int }
    pub error Closed

    struct Inner { n: int = 40 }
    fn hidden(): int { Inner { }.n + 2 }

    pub fn find(id: int): User fails NotFound, Closed {
        if id == 0 { fail Closed }
        if id > 5 { fail NotFound { id: id } }
        User { name: "u{id}", tags: ["t" + "{hidden()}"] }
    }
    pub fn area(shape: Shape): int { match shape { Dot -> 0, Square { side, by } -> side * side + by.name.len } }
    PEP;
$problems = static function (array $files, string $main = 'main.pep'): array {
    $folder = files($files);

    return array_map(
        static fn(Pep\Problem $p): string => str_replace("{$folder}/", '', ($p->position->file ?? $main) . ":{$p->position->line}:{$p->position->column} {$p->getMessage()}" . ($p->write === null ? '' : " Write: {$p->write}")),
        (new Compiler($files[$main], "{$folder}/{$main}"))->check(),
    );
};

// Every way to name something of another file, in every mode of memory.
$program = [
    'main.pep' => <<<'PEP'
        use "shop/users"
        use "shop/orders" as sales
        use "math/users" as numbers

        struct User { mine: bool = true }

        fn show(user: users.User): string { user.name + user.tags.join(",") + "{user.level}" }
        fn all(ids: list<int>): list<users.User> fails users.NotFound, users.Closed {
            var found: list<users.User> = []
            for id in ids { found.push(users.find(id)?) }
            found
        }

        let mine = User { }
        print(mine.mine)
        var one = users.find(3)?
        let before = one
        one.level = users.Level.High
        one.tags.push("x")
        print(show(one) + " " + show(before))
        for ids in [[1, 2], [1, 9], [0]] {
            let found = all(ids) catch {
                users.NotFound { id } -> {
                    print("no {id}")
                    continue
                }
                users.Closed -> [users.User { name: "nobody", level: users.Level.High }]
            }
            print("{found.len} {found[0].name}")
        }
        let shape = users.Shape.Square { side: 3, by: one }
        print("{users.area(shape)} {users.area(users.Shape.Dot)}")
        print(match shape { Square { by } -> by.name, _ -> "" })
        print(one.level == users.Level.High)
        print(sales.describe(sales.Order { by: one, more: ["a": [one, before]], left: before }))
        print("{numbers.find(4)} {sales.User { id: 7 }.id}")
        let read: users.User = json.read("\{\"name\":\"j\",\"level\":\"high\"\}")?
        print(json.write([read]))
        PEP,
    'shop/users.pep' => $users,
    'shop/orders.pep' => <<<'PEP'
        // A comment may stand before it.

        use "users"
        use "../math/users" as numbers
        pub struct User { id: int = 1 }
        pub struct Order { by: users.User, own: User = User { }, more: map<string, list<users.User>> = [], left: users.User? = none }
        pub fn describe(order: Order): string {
            var out = "{order.by.name}/{order.own.id}/{(order.more["a"] ?? []).len}"
            if let left = order.left { out += left.name }
            out
        }
        pub fn down(n: int): int { numbers.find(n) }
        fn nobodyCallsThis(): int { 123456789 }
        PEP,
    'math/users.pep' => "use \"../shop/orders\"\npub fn find(n: int): int { if n == 0 { 0 } else { orders.down(n - 1) + 1 } }\n",
];
$expected = <<<'TEXT'
    true
    u3t42,xhigh u3t42low
    2 u1
    no 9
    1 nobody
    11 0
    u3
    true
    u3/1/2u3
    4 7
    [{"name":"j","level":"high","tags":[]}]

    TEXT;
$folder = files($program);
modes('many files', $program['main.pep'], $expected, file: "{$folder}/main.pep");
same('run, from another folder', [$expected, '', 0], execute("cd {$folder}/math && {$pep} run ../main.pep"));
same('build', ['', '', 0], execute("cd {$folder} && {$pep} build main.pep -o out"));
same('the built program', [$expected, '', 0], execute("{$folder}/out"));
same('check', ["[]\n", '', 0], execute("cd {$folder} && {$pep} check main.pep --json"));
same('build over a file it is made of', ['', "The program would replace a file that it is made of. Name another with -o.\n", 1], execute("cd {$folder} && {$pep} build main.pep -o shop/users.pep"));
same('that file is intact', $users, file_get_contents("{$folder}/shop/users.pep"));
$size = static fn(string $source, string $folder): int => strlen((string) (new Compiler($source, "{$folder}/main.pep"))->compile());
$unused = files(['many.pep' => implode("\n", array_map(static fn(int $i): string => "pub fn f{$i}(n: int): int { n * {$i} }", range(1, 200)))]);
same('functions that nobody calls are left out', $size('print(1)', $unused), $size("use \"many\"\nprint(1)", $unused));

// Where a mistake is, while checking and while running.
$folder = files([
    'main.pep' => "use \"shop/users\"\nlet n = 1\nprint(users.at([1], n))",
    'shop/users.pep' => "use \"../deep\"\n\npub fn at(l: list<int>, n: int): int { deep.at(l, n) }",
    'deep.pep' => "pub fn at(l: list<int>, n: int): int { l[n] }",
    'fails.pep' => "use \"shop/other\"\nother.find()?",
    'shop/other.pep' => "pub error Gone { n: int }\npub fn find(): int fails Gone { fail Gone { n: 1 } }",
    'wrong.pep' => "use \"shop/wrong\"\nprint(1 + true)\nlet x = wrong.f(1)",
    'shop/wrong.pep' => "pub fn f(n: int): int {\n    n + \"a\"\n}\nfn g(): int { true }",
]);
same('a mistake while running', ['', "deep.pep:1:41  There is no place 1 in this list, whose `len` is 1.\n", 1], execute("cd {$folder} && {$pep} run main.pep"));
same('and from inside a folder', ['', "../deep.pep:1:41  There is no place 1 in this list, whose `len` is 1.\n", 1], execute("cd {$folder}/shop && {$pep} run ../main.pep"));
same('a failure of another file', ['', "fails.pep:2:13  other.Gone { n: 1 }\n", 1], execute("cd {$folder} && {$pep} run fails.pep"));
$wrong = "wrong.pep:2:11  `+` needs an `int`, and this is a `bool`.\nshop/wrong.pep:2:5  `+` joins two texts, and this is an `int`.\nWrite: \"{n}\"\nshop/wrong.pep:4:15  `g` gives back an `int`, not a `bool`.\n";
foreach (['check', 'run', 'build', 'test'] as $command) {
    same("mistakes in two files: {$command}", ['', $wrong, 1], execute("cd {$folder} && {$pep} {$command} wrong.pep"));
}
same('mistakes as JSON', ['wrong.pep', 'shop/wrong.pep', 'shop/wrong.pep'], array_column(json_decode(execute("cd {$folder} && {$pep} check wrong.pep --json")[0], true), 'file'));

// What is refused.
$one = "pub struct User { name: string }\npub fn find(): User { User { name: \"a\" } }\nfn secret(): int { 1 }\nstruct Own { }\nenum Kind { A }\nerror Bad\npub error Gone\npub enum Level { High, Low }";
foreach ([
    'private function' => [['main.pep' => "use \"users\"\nprint(users.secret())"], ['main.pep:2:7 `secret` is private to its file. Put `pub` before it in users.pep, line 3. Write: pub fn secret']],
    'private types' => [['main.pep' => "use \"users\"\nfn f(a: users.Own, b: users.Kind) fails users.Bad { }"], [
        'main.pep:2:9 `Own` is private to its file. Put `pub` before it in users.pep, line 4. Write: pub struct Own',
        'main.pep:2:23 `Kind` is private to its file. Put `pub` before it in users.pep, line 5. Write: pub enum Kind',
        'main.pep:2:41 `Bad` is private to its file. Put `pub` before it in users.pep, line 6. Write: pub error Bad',
    ]],
    'not there' => [['main.pep' => "use \"users\"\nprint(users.fnd())"], ['main.pep:2:7 There is no `fnd` in users.pep. It has `find`, `User`, `Gone`, `Level`. Write: users.find']],
    'not there, in a file with many' => [['main.pep' => "use \"app\" as my\nmy.jsn(1)\nmy.zzz(1)\nmy.Goen { }\nmy.goen()\nmy.x()", 'app.pep' => "pub error Gone\npub fn gone() { }\npub fn get() { }\npub fn post() { }\npub fn put() { }\npub fn delete() { }\npub fn json(n: int) { }"], [
        'main.pep:2:1 There is no `jsn` in app.pep. It has `json`, `Gone`, `gone`, `get`, `post` and 2 more. Write: my.json',
        'main.pep:3:1 There is no `zzz` in app.pep. It has `Gone`, `gone`, `get`, `post`, `put` and 2 more.',
        'main.pep:4:1 There is no `Goen` in app.pep. It has `Gone`, `gone`, `get`, `post`, `put` and 2 more. Write: my.Gone',
        'main.pep:5:1 There is no `goen` in app.pep. It has `gone`, `Gone`, `get`, `post`, `put` and 2 more. Write: my.gone',
        'main.pep:6:1 There is no `x` in app.pep. It has `Gone`, `gone`, `get`, `post`, `put` and 2 more.',
    ]],
    'a handler of a type that fails with a set' => [['main.pep' => "use \"app\"\nfn a(request: app.Request): string { \"\" }\napp.get(a)\napp.ask(a)", 'app.pep' => "pub struct Request { }\npub error Stop\npub error Other\npub type Problems = Stop | json.Invalid\npub type Handler = fn(Request): int fails Problems\npub fn get(h: Handler) { }\npub fn ask(h: fn(Request) fails Other, Problems) { }"], [
        'main.pep:3:9 `app.get` needs `app.Handler` (`fn(app.Request): int fails app.Stop, json.Invalid`), and this is a `fn(app.Request): string`. Write: fn a(request: app.Request): int fails app.Problems {',
        'main.pep:4:9 `app.ask` needs a `fn(app.Request) fails app.Other, app.Stop, json.Invalid`, and this is a `fn(app.Request): string`. Write: fn a(request: app.Request) fails app.Other, app.Problems {',
    ]],
    'braces in a text with a name that another file has' => [['main.pep' => "use \"app\"\nprint(\"/{id}\")\nprint(\"{id + 1}\")\nprint(id)", 'app.pep' => 'pub fn id(): int { 1 }'], [
        'main.pep:2:10 There is nothing called `id`. If this `{` is meant as it is, write `\{`, or put the text in `\'`. Write: \'/{id}\'',
        'main.pep:3:9 There is nothing called `id`. If this `{` is meant as it is, write `\{`.',
        'main.pep:4:7 There is nothing called `id`. Write: app.id',
    ]],
    'with more behind it' => [['main.pep' => "use \"users\"\nprint(users.findWith(1))\nusers.finder()\nusers.refind()"], [
        'main.pep:2:7 There is no `findWith` in users.pep. It has `find`, `User`, `Gone`, `Level`. Write: users.find',
        'main.pep:3:1 There is no `finder` in users.pep. It has `find`, `User`, `Gone`, `Level`. Write: users.find',
        'main.pep:4:1 There is no `refind` in users.pep. It has `find`, `User`, `Gone`, `Level`. Write: users.find',
    ]],
    'nothing is there' => [['main.pep' => "use \"empty\"\nempty.x()", 'empty.pep' => 'fn a() { }'], ['main.pep:2:1 There is no `x` in empty.pep. Nothing in it is `pub`.']],
    'no use' => [['main.pep' => "print(users.find().name)"], ['main.pep:1:7 There is nothing called `users`. Write: use "users"']],
    'no use, for a type' => [['main.pep' => "fn f(u: users.User) { }"], ['main.pep:1:9 There is no file `users` here. Name it at the top. Write: use "users"']],
    'no use, for a value' => [['main.pep' => "let a = users.User { name: \"a\" }"], ['main.pep:1:9 There is no file `users` here. Name it at the top. Write: use "users"']],
    'no use, for a failure' => [['main.pep' => "fn f() { }\nf() catch { users.Gone -> 1 }"], ['main.pep:2:13 There is no file `users` here. Name it at the top. Write: use "users"']],
    'not in the library' => [['main.pep' => 'fn f(u: json.Wrong) { }'], ['main.pep:1:9 There is no such thing in `json`. It has `read`, `write`, `Problem`, `Invalid`, `valid`, `Read`, `readAll`, `Mode`, `Raw`, `rawOf`, `Field`, `changed`, `isThere`, `valueOf`.']],
    'without the name of the file' => [['main.pep' => "use \"users\"\nlet a = find()"], ['main.pep:2:9 There is no function `find`. Write: users.find']],
    'a type without the name of the file' => [['main.pep' => "use \"users\" as people\nfn f(u: User) { }\nlet a = User { name: \"a\" }\nlet b = Level.High\nfn g() fails Gone { }"], [
        'main.pep:2:9 There is no type `User`. Write: people.User',
        'main.pep:3:9 There is no struct `User`. Write: people.User',
        'main.pep:4:9 There is no enum `Level`. Write: people.Level',
        'main.pep:5:14 There is no error `Gone`. Write: people.Gone',
    ]],
    'the words of each file' => [['main.pep' => "use \"users\" as people\nuse \"middle\"\nlet a: int = people.find()\nlet b: list<int> = middle.all()", 'middle.pep' => "use \"users\"\npub fn all(): list<users.User> { [users.find()] }\nfn x(): Order { users.find() }\nstruct Order { }"], [
        'main.pep:3:14 `a` is an `int`, but this is `people.User`.',
        'main.pep:4:20 `b` is a `list<int>`, but this is a `list<people.User>`.',
        'middle.pep:3:17 `x` gives back `Order`, not `users.User`.',
    ]],
    'a type that comes along' => [['main.pep' => "use \"middle\"\nlet a: int = middle.one()", 'middle.pep' => "use \"users\"\npub fn one(): users.User { users.find() }"], ['main.pep:2:14 `a` is an `int`, but this is `users.User`.']],
    'code in a used file' => [['main.pep' => 'use "code"', 'code.pep' => "fn a() { }\nlet x = 1\nprint(x)"], ['code.pep:2:5 main.pep uses this file, so it cannot run code of its own. A value that never changes is a `const`. Write: const x = 1']],
    'code in the file that is started, when another uses it' => [['main.pep' => "use \"b\"\npub fn a() { }\nprint(1)", 'b.pep' => "use \"main\"\nfn b() { main.a() }"], ['main.pep:3:1 b.pep uses this file, so it cannot run code of its own. Put this in a function. Write: pub fn start() {']],
    'a private type in a pub function' => [['main.pep' => "struct A { }\nenum B { X }\nerror C\npub fn f(a: A, b: list<B?>): map<int, A> fails C { [] }\nfn g(a: A) { }"], [
        'main.pep:4:13 `A` is private to this file, and `f` is `pub`. What a `pub` names has to be `pub` as well. Write: pub struct A',
        'main.pep:4:24 `B` is private to this file, and `f` is `pub`. What a `pub` names has to be `pub` as well. Write: pub enum B',
        'main.pep:4:39 `A` is private to this file, and `f` is `pub`. What a `pub` names has to be `pub` as well. Write: pub struct A',
        'main.pep:4:48 `C` is private to this file, and `f` is `pub`. What a `pub` names has to be `pub` as well. Write: pub error C',
    ]],
    'a private type in other pub things of a used file' => [['main.pep' => 'use "b"', 'b.pep' => "struct A { }\npub struct S { a: A }\npub enum E { X { a: A } }\npub error F { a: A }"], [
        'b.pep:2:19 `A` is private to this file, and `S` is `pub`. What a `pub` names has to be `pub` as well. Write: pub struct A',
        'b.pep:3:21 `A` is private to this file, and `E` is `pub`. What a `pub` names has to be `pub` as well. Write: pub struct A',
        'b.pep:4:18 `A` is private to this file, and `F` is `pub`. What a `pub` names has to be `pub` as well. Write: pub struct A',
    ]],
    'no such file' => [['main.pep' => 'use "shop/nothing"'], ['main.pep:1:5 There is no file `shop/nothing.pep`.']],
    'a path from the wrong folder' => [['main.pep' => 'use "a/b/one"', 'a/b/one.pep' => "use \"a/two\"\nuse \"users\"", 'a/two.pep' => ''], [
        'a/b/one.pep:1:5 There is no file `a/b/a/two.pep`. Write: use "../two"',
        'a/b/one.pep:2:5 There is no file `a/b/users.pep`. Write: use "../../users"',
    ]],
    'with .pep' => [['main.pep' => 'use "users.pep"'], ['main.pep:1:5 The `.pep` of a file is not written. Write: use "users"']],
    'from the root, written wrong' => [['main.pep' => "use \"/\"\nuse \"/../users\"\nuse \"//users\"\nuse \"/shop/\"\nuse \"/users.pep\"\nuse \"/time\"", 'time.pep' => ''], [
        ...array_map(static fn(int $line): string => "main.pep:{$line}:5 After the first `/` come the names of folders and of the file, with one `/` between them and no `..`. Write: use \"/shop/users\"", [1, 2, 3, 4]),
        'main.pep:5:5 The `.pep` of a file is not written. Write: use "/users"',
        'main.pep:6:5 `time` is a part of Pep. Give the file another name with `as`. Write: use "/time" as otherTime',
    ]],
    'a path that would be right from the root' => [['main.pep' => 'use "a/b/one"', 'a/b/one.pep' => 'use "deep/two"', 'a/deep/two.pep' => ''], ['a/b/one.pep:1:5 There is no file `a/b/deep/two.pep`. Write: use "/deep/two"']],
    'one file by two ways' => [['main.pep' => 'use "a/one"', 'a/one.pep' => "use \"../users\"\nuse \"/users\" as people"], ['a/one.pep:2:5 This file is there already, as `users`. Remove this line.']],
    'no quotes' => [['main.pep' => "use users"], ['main.pep:1:5 The file to use stands in `"`. Write: use "users"']],
    'no path' => [['main.pep' => "use \"\"\nuse \"a{(1)}\""], ['main.pep:1:5 After `use` comes the path of a file, as a plain text. Write: use "users"', 'main.pep:2:5 After `use` comes the path of a file, as a plain text. Write: use "users"']],
    'something after it' => [['main.pep' => "use \"users\" for people\nuse \"users\" as\nuse \"users\" as a b"], [
        'main.pep:1:13 Expected `as` or the end of the line, found `for`. Write: use "users" as other',
        'main.pep:2:13 After `as` comes a name for the file. Write: use "users" as other',
        'main.pep:3:18 Expected the end of the line, found `b`.',
    ]],
    'the library' => [['main.pep' => 'use "http"'], ['main.pep:1:5 `http` comes with Pep, and is there without `use`. Remove this line.']],
    'the name of the library' => [['main.pep' => "use \"shop/time\"\nuse \"users\" as json", 'shop/time.pep' => ''], [
        'main.pep:1:5 `time` is a part of Pep. Give the file another name with `as`. Write: use "shop/time" as shopTime',
        'main.pep:2:16 `json` is a part of Pep. Give the file another name with `as`. Write: use "users" as users',
    ]],
    'two with one name' => [['main.pep' => "use \"users\"\nuse \"shop/users\"", 'shop/users.pep' => ''], ['main.pep:2:5 There is already a file `users` here. Give this one another name with `as`. Write: use "shop/users" as shopUsers']],
    'one file twice' => [['main.pep' => "use \"users\"\nuse \"./users\" as people"], ['main.pep:2:5 This file is there already, as `users`. Remove this line.']],
    'itself' => [['main.pep' => 'use "main"'], ['main.pep:1:5 This is the file itself. What is in it needs no `use`. Remove this line.']],
    'itself from the root, with no other above' => [['main.pep' => 'use "a/alone"', 'a/alone.pep' => 'use "/alone"'], ['a/alone.pep:1:5 This is the file itself. What is in it needs no `use`. Remove this line.']],
    'names that cannot be' => [['main.pep' => "use \"my-users\"\nuse \"match\"\nuse \"users\" as Users", 'my-users.pep' => '', 'match.pep' => ''], [
        'main.pep:1:5 `my-users` cannot be the name of a file here: that is a word of your own that starts with a small letter. Give it one with `as`. Write: use "my-users" as myUsers',
        'main.pep:2:5 `match` cannot be the name of a file here: that is a word of your own that starts with a small letter. Give it one with `as`. Write: use "match" as otherMatch',
        'main.pep:3:16 `Users` cannot be the name of a file here: that is a word of your own that starts with a small letter. Give it one with `as`. Write: use "users" as users',
    ]],
    'not at the top' => [['main.pep' => "let a = 1\nuse \"users\""], ['main.pep:2:1 A `use` goes at the top of the file, before all else.']],
    'a file is no value' => [['main.pep' => "use \"users\"\nprint(users)"], ['main.pep:2:7 `users` is the file `users.pep`. Say what in it, such as `users.find(...)`.']],
    'pub before something else' => [['main.pep' => "pub let a = 1\npub test \"a\" { }\npub a = 1"], [
        'main.pep:1:1 A variable cannot be `pub`. What never changes is a `const`, and a function can give any other value. Write: pub const limit = 100',
        'main.pep:2:1 `pub` goes before `fn`, `struct`, `enum`, `error`, `type` or `const`. Write: pub fn add(a: int, b: int): int {',
        'main.pep:3:1 `pub` goes before `fn`, `struct`, `enum`, `error`, `type` or `const`. Write: pub fn add(a: int, b: int): int {',
    ]],
    'habits' => [['main.pep' => "import \"users\"\nrequire \"users\"\nexport fn a() { }\nprivate fn b() { }\nnamespace shop"], [
        'main.pep:1:1 Another file is named at the top with `use`. Write: use "users"',
        'main.pep:2:1 Another file is named at the top with `use`. Write: use "users"',
        'main.pep:3:1 What other files may use has `pub` before it. Write: pub fn add(a: int, b: int): int {',
        'main.pep:4:1 Without `pub` before it, everything is private to its file. Remove `private`.',
        'main.pep:5:1 A file has the names in it for itself. Remove this line.',
    ]],
    'the same name twice in a used file' => [['main.pep' => 'use "b"', 'b.pep' => "fn a() { }\nfn a() { }\nstruct S { }\nstruct S { }\nfn print() { }"], [
        'b.pep:2:4 There is already a function `a`.', 'b.pep:4:8 There is already a struct `S`.', 'b.pep:5:4 There is already a function `print`.',
    ]],
    'a name of the library in a used file' => [['main.pep' => 'use "b"', 'b.pep' => "pub struct http.Request { a: int }\npub fn time.now(): int { 1 }"], [
        'b.pep:1:12 Names that start with `http.` are those of the library. Choose another name. Write: Request',
        'b.pep:2:8 Names that start with `time.` are those of the library. Choose another name. Write: now',
    ]],
    'mistakes in the tokens and in the tree of a used file' => [['main.pep' => "use \"b\"\nprint(", 'b.pep' => "let a = `x`"], ["b.pep:1:9 A text stands in `\"`, and values in it in `{ }`. Write: \"Hello {name}\""]],
    'a used file that is no text' => [['main.pep' => 'use "b"', 'b.pep' => "\xFF"], ['b.pep:1:1 This file is not valid UTF-8 text.']],
    'a test of a used file is checked' => [['main.pep' => 'use "b"', 'b.pep' => 'test "a" { assert 1 }'], ['b.pep:1:19 An `assert` needs a `bool`, and this is an `int`.']],
    'nothing is wrong with these words' => [['main.pep' => "let use = 1\nvar pub = use\npub = 2\nprint(use + pub)\nlet page = Page { users: [1] }\nprint(page.users.len)\nstruct Page { users: list<int> }"], []],
    'a field and a function with the name of a file' => [['main.pep' => "use \"users\"\nstruct Page { users: list<users.User> }\nlet page = Page { users: [users.find()] }\nprint(page.users.len)\nfn users(): int { 1 }\nprint(users())"], []],
    'a script that never ends' => [['main.pep' => "use \"users\"\nwhile true { users.find() }"], []],
    'a script that never ends, with the library' => [['main.pep' => "use \"users\"\nwhile true { users.find()\n let now = time.now() }\nfn own() { }\ntest \"own\" { own() }"], []],
    'code after a script that never ends' => [['main.pep' => "use \"users\"\nwhile true { users.find()\n let now = time.now() }\nfn own() { }\nown()"], ['main.pep:5:1 This is never reached.']],
] as $name => [$files, $expected]) {
    same("refuse {$name}", $expected, $problems($files + ['users.pep' => $one]));
}
$folder = files(['main.pep' => 'use "b"', 'b.pep' => '', 'c.pep' => "use \"link\"\nuse \"b\""]);
chmod("{$folder}/b.pep", 0);
same('a file that may not be read', "main.pep:1:5  Cannot read `b.pep`. Is this user allowed to?\n", execute("cd {$folder} && {$pep} check main.pep")[1]);
chmod("{$folder}/b.pep", 0o600);
symlink('b.pep', "{$folder}/link.pep");
same('a link to a file is that file', "c.pep:2:5  This file is there already, as `link`. Remove this line.\n", execute("cd {$folder} && {$pep} check c.pep")[1]);

// From the root: the first folder above that has the file, however the program is started.
$folder = files([
    'home/project/main.pep' => "use \"shop/deep/orders\"\nprint(orders.all())",
    'home/project/shop/deep/orders.pep' => "use \"/crab/app\"\nuse \"/shop/users\"\nuse \"/near\"\npub fn all(): string { app.name() + users.one() + near.here() }\ntest \"all\" { assert all() == \"crab one deep\" }",
    'home/project/shop/users.pep' => "use \"/crab/app\"\npub fn one(): string { if app.name() == \"crab \" { \"one \" } else { \"\" } }",
    'home/project/crab/app.pep' => "use \"/crab/more\"\npub fn name(): string { more.name }",
    'home/project/crab/more.pep' => "pub const name = \"crab \"",
    'home/project/near.pep' => "pub fn here(): string { \"far\" }",
    'home/project/shop/deep/near.pep' => "pub fn here(): string { \"deep\" }",
    'home/project/shop/missing.pep' => "use \"/crab/nothing\"\nuse \"/outside\"\nuse \"/home/me/project/crab/app\"",
    'outside.pep' => '',
    'elsewhere/part/one.pep' => "use \"/near\"\npub fn one(): string { near.here() }",
    'elsewhere/near.pep' => "pub fn here(): string { \"elsewhere\" }",
    'home/project/linked.pep' => "use \"link/one\"\nprint(one.one())",
]);
symlink("{$folder}/elsewhere/part", "{$folder}/home/project/link");
$root = "{$folder}/home/project";
$at = static fn(string $where, string $command): array => execute("cd {$where} && HOME={$folder}/home {$pep} {$command}");
same('from the root', ["crab one deep\n", '', 0], $at($root, 'run main.pep'));
// `/near` in a file `near.pep` is the one above it, and not itself.
$inside = files(['notes.pep' => 'pub fn all(): string { "notes" }', 'tests/notes.pep' => "use \"/notes\"\ntest \"above\" { assert notes.all() == \"notes\" }"]);
same('from the root, past the file itself', ["ok      above\n1 of 1 tests passed\n", '', 0], $at("{$inside}/tests", 'test notes.pep'));
same('from the root, started in another folder', ["crab one deep\n", '', 0], $at("{$root}/crab", 'run ../main.pep'));
same('from the root, by its full path', ["crab one deep\n", '', 0], $at('/', "run {$root}/main.pep"));
same('from the root, tests of a folder', ["shop/deep/orders.pep\nok      all\n1 of 1 tests passed in 1 file\n", '', 0], $at($root, 'test shop/deep'));
same('from the root, tests from inside', ["orders.pep\nok      all\n1 of 1 tests passed in 1 file\n", '', 0], $at("{$root}/shop/deep", 'test'));
same('from the root, check and build', ['', '', 0], $at("{$root}/shop", "check deep/orders.pep && {$pep} build ../main.pep -o {$folder}/out"));
same('from the root, built', ["crab one deep\n", '', 0], execute("{$folder}/out"));
same('a link does not lead to what is above its end', ["far\n", '', 0], $at($root, 'run linked.pep'));
$looked = "in the folder of this file or in one above it: `{$root}/shop`, `{$root}`, `{$folder}/home`. The path starts from one of those.\n";
same('not there from the root, and not looked for above home', ['', "shop/missing.pep:1:5  There is no file `crab/nothing.pep` {$looked}shop/missing.pep:2:5  There is no file `outside.pep` {$looked}shop/missing.pep:3:5  There is no file `home/me/project/crab/app.pep` {$looked}Write: use \"/crab/app\"\n", 1], $at($root, 'check shop/missing.pep'));
same('outside of home it goes on', ['', "shop/missing.pep:1:5  There is no file `crab/nothing.pep` in the folder of this file or in one above it: `{$root}/shop`, `{$root}`, `{$folder}/home` and " . (substr_count($folder, '/') + 1) . " more. The path starts from one of those.\n", 1], execute("cd {$root} && echo 'use \"/crab/nothing\"' > shop/missing.pep && HOME=/nowhere {$pep} check shop/missing.pep"));

// A function of another file answers requests, and rows become a struct of one.
$web = [
    'web.pep' => <<<'PEP'
        use "users"
        pub fn answer(request: http.Request): http.Response { http.json(json.write(one(request.path.len))) }
        pub fn rows(): list<users.User> { mysql.query("select * from users") }
        fn one(id: int): users.User { users.User { name: "n{id}" } }
        pub fn broken(n: int): http.Response { http.text("{n}") }
        test "answers" { assert answer(http.Request { path: "/x" }).body == "\{\"name\":\"n2\"\}" }
        PEP,
    'users.pep' => 'pub struct User { name: string }',
];
$start = "use \"web\" as site\nfn own(request: http.Request): http.Response { site.answer(request) }\nif program.args().len > 0 { print(site.rows().len) }\n";
same('a handler from another file', [], $problems(['main.pep' => "{$start}http.serve(\"127.0.0.1:1\", site.answer)?"] + $web));
same('a handler of its own', [], $problems(['main.pep' => "{$start}http.serve(\"127.0.0.1:1\", own)?"] + $web));
same('a handler that takes something else', ['main.pep:4:27 `http.serve` needs a `fn(http.Request): http.Response`, and this is a `fn(int): http.Response`. Write: fn site.broken(request: http.Request): http.Response {'], $problems(['main.pep' => "{$start}http.serve(\"127.0.0.1:1\", site.broken)?"] + $web));
same('a function is no value', ['main.pep:4:7 This is a function, and `print` shows what it gives. Call it. Write: site.answer(...)'], $problems(['main.pep' => "{$start}print(site.answer)"] + $web));
$folder = files(['main.pep' => "{$start}http.serve(\"1.2.3:80\", site.answer)?"] + $web);
same('it compiles', ['', "main.pep:4:36  http.CannotListen { address: 1.2.3:80, problem: write it like 127.0.0.1:8080 }\n", 1], execute("cd {$folder} && {$pep} run main.pep"));
same('it answers', ["ok      answers\n1 of 1 tests passed\n", '', 0], execute("cd {$folder} && {$pep} test web.pep"));

// The example.
$shop = realpath(__DIR__ . '/../../examples/shop');
same('examples/shop', ["2 tea: 9.63 EUR\n9 cup: only 3 left\n1 whale: we do not sell that\n3 tea: 14.45 EUR\n", '', 0], execute([$pep, 'run', "{$shop}/main.pep"]));
[$output, $errors, $status] = execute([$pep, 'test', $shop]);
same('the tests of examples/shop', ["5 of 5 tests passed in 3 files\n", '', 0], [strrchr(rtrim($output), "\n") === false ? '' : substr((string) strrchr(rtrim($output), "\n"), 1) . "\n", $errors, $status]);

// Names in messages while running are those of the file that the message is about.
$named = [
    'u.pep' => <<<'PEP'
        pub struct U { a: int }
        pub enum L { High = "high", Low }
        pub enum S { Dot, Square { by: U } }
        pub struct Page<T> { items: list<T> }
        pub error Bad { u: U, level: L, n: int }
        pub fn own(page: Page<U>) { assert page == Page { items: [] } }
        pub fn bad(): U fails Bad { fail Bad { u: U { a: 1 }, level: L.High, n: 3 } }
        PEP,
    'deep/v.pep' => <<<'PEP'
        use "../u" as other
        pub struct V { u: other.U?, all: map<string, other.S>, page: other.Page<other.U> }
        pub fn same(v: V) { assert v == V { ...v, u: none } }
        pub struct W { u: other.U?, level: other.L }
        pub fn read(text: string): other.Page<W> fails json.Invalid { json.read(text)? }
        PEP,
];
$start = "use \"u\"\nuse \"deep/v\"\nlet page = u.Page { items: [u.U { a: 1 }] }\nlet one = v.V { u: u.U { a: 1 }, all: [\"k\": u.S.Square { by: u.U { a: 5 } }, \"d\": u.S.Dot], page }\n";
foreach ([
    'assert u.U { a: 1 } == u.U { a: 2 }' => 'main.pep:5:1  This is not so: u.U { a: 1 } == u.U { a: 2 }',
    'assert one != one' => 'main.pep:5:1  This is not so: ' . implode(' != ', array_fill(0, 2, 'v.V { u: u.U { a: 1 }, all: ["k": u.S.Square { by: u.U { a: 5 } }, "d": u.S.Dot], page: u.Page { items: [u.U { a: 1 }] } }')),
    "assert one == one\nu.own(page)" => 'u.pep:6:29  This is not so: Page { items: [U { a: 1 }] } == Page { items: [] }',
    'v.same(one)' => 'deep/v.pep:3:21  This is not so: V { u: other.U { a: 1 }, all: ["k": other.S.Square { by: other.U { a: 5 } }, "d": other.S.Dot], page: other.Page { items: [other.U { a: 1 }] } }'
        . ' == V { u: none, all: ["k": other.S.Square { by: other.U { a: 5 } }, "d": other.S.Dot], page: other.Page { items: [other.U { a: 1 }] } }',
    'u.bad()?' => 'main.pep:5:8  u.Bad { u: ..., level: high, n: 3 }',
    "fn fine(): u.U fails u.Bad { u.U { a: 4 } }\nassert fine() fails u.Bad" => 'main.pep:6:1  This did not fail, and gave u.U { a: 4 }',
    'let read = v.read("\{\"items\":[\{\"u\":\{\"a\":\"x\"\}\}]\}")?' => 'main.pep:5:63  json.Invalid { field: items[0].u.a, problem: needs a whole number, problems: ... }',
] as $code => $said) {
    $folder = files(['main.pep' => $start . $code] + $named);
    same("names in a message of {$code}", ['', "{$said}\n", 1], execute("cd {$folder} && {$pep} run main.pep"));
}
// No program has one of the names in it that only the compiler knows, whatever it does with the types.
$folder = files(['main.pep' => $start . <<<'PEP'
    fn work(): list<u.L> fails json.Invalid, u.Bad, mysql.NoRow {
        let rows: list<v.W> = mysql.query("select 1")
        let level: u.L = mysql.one("select 'high'")?
        print("{level} {json.write(rows)} {u.bad()?.a}")
        let all: list<u.L> = json.read("[]")?
        all
    }
    assert work()?.contains(u.L.Low)
    assert [one] == [one]
    assert v.read("")?.items == []
    assert work() fails u.Bad
    PEP] + $named);
$built = (new Compiler((string) file_get_contents("{$folder}/main.pep"), "{$folder}/main.pep"))->compile();
same('no name of the compiler is in a program', [true, 0], [is_string($built), is_string($built) ? preg_match('/\x01\d+\.[A-Za-z]/', $built) : $built[0]->getMessage()]);

// Tests: those of one file, and those of a folder.
$folder = files([
    'main.pep' => "use \"shop/users\"\nprint(\"the script\")\nprint(users.two())",
    'shop/users.pep' => "use \"../deep\"\npub fn two(): int { deep.one() + 1 }\ntest \"two\" { assert two() == 2 }\ntest \"prints\" { print(program.args().len) }",
    'deep.pep' => "use \"shop/users\"\npub fn one(): int { 1 }\ntest \"one\" { assert one() == 1 }\ntest \"wrong\" { assert users.two() == 3 }",
    '.hidden/a.pep' => 'let',
    'notes.txt' => 'let',
]);
same('tests of one file', ["ok      two\n1\nok      prints\n2 of 2 tests passed\n", '', 0], execute("cd {$folder} && {$pep} test shop/users.pep x"));
$shown = "deep.pep\nok      one\nFAILED  wrong\nshop/users.pep\nok      two\n0\nok      prints\n3 of 4 tests passed in 2 files\n";
$said = "deep.pep:4:16  This is not so: 2 == 3\n";
same('tests below here', [$shown, $said, 1], execute("cd {$folder} && {$pep} test"));
same('tests below .', [$shown, $said, 1], execute("cd {$folder} && {$pep} test ."));
same('tests of a folder', ["shop/users.pep\nok      two\n0\nok      prints\n2 of 2 tests passed in 1 file\n", '', 0], execute("cd {$folder} && {$pep} test shop/"));
same('tests of a folder with no tests', ["There are no tests below none. Write one: test \"adds\" { assert 1 + 1 == 2 }\n", '', 1], execute("cd {$folder} && mkdir none && {$pep} test none"));
file_put_contents("{$folder}/deep.pep", "pub fn one(): int { true }\ntest \"one\" { assert one() == 1 }");
file_put_contents("{$folder}/good.pep", "test \"good\" { assert 1 == 1 }");
file_put_contents("{$folder}/killed.pep", "test \"good\" { assert 1 == 1 }\ntest \"deep\" { print(deep(1)) }\nfn deep(n: int): int { deep(n + 1) + 1 }");
same('mistakes in a folder are said once', [
    "deep.pep\nFAILED  has mistakes, or uses a file that has\ngood.pep\nok      good\nkilled.pep\nok      good\nFAILED  deep\nmain.pep\nFAILED  has mistakes, or uses a file that has\nshop/users.pep\nFAILED  has mistakes, or uses a file that has\n2 of 3 tests passed in 2 files, and 3 files did not compile\n",
    "deep.pep:1:21  `one` gives back an `int`, not a `bool`.\nkilled.pep:3:4  Too many calls inside each other.\n", 1,
], execute("cd {$folder} && {$pep} test"));
