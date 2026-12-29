<?php

declare(strict_types=1);

// Constants: the compiler works out what the running program would, and puts it in. Their mistakes are in tests/messages.txt.

use Pep\Compiler;

require __DIR__ . '/../support.php';

$compiled = static function (string $source): string {
    $program = (new Compiler($source, 'test.pep'))->compile();

    return is_string($program) ? $program : "line {$program[0]->position->line}: {$program[0]->getMessage()}";
};

modes('constants', <<<'PEP'
    struct Settings { limit: int = maxUsers, name: string = greeting, rate: float = rate, on: bool = isOn }
    enum Kind { A { size: int = maxUsers }, B }
    type Percent = float
    const isOn = maxUsers > 10 && !false
    const greeting = "Hi {name}, {maxUsers} at {rate} is {isOn}"
    const maxUsers = 24 * hour - 1
    const hour = 0x3c
    const name = 'D"{a}"u'
    const rate: Percent = 2
    const half = 1 / 2.0
    const page = """
        <a href="{path}">
          {name}
        </a>
        """
    const path = '/users/{id}'
    const table = "users"
    const empty = ''
    const lowest = int.min
    const angle = math.pi / 2
    const mask = (1 << 4) | 3
    const missing = -1

    fn over(n: int): bool { n > maxUsers }
    fn label(n: int): string {
        match n { hour -> "an hour", maxUsers | missing -> "the most", _ -> greeting + empty }
    }
    fn word(t: string): string { match t { path -> "path", table -> "table", _ -> "none" } }
    print("{over(1439)} {over(1440)} {label(60)} {label(-1)} {label(1439)} {label(5)}")
    print(word(path) + word("users") + word(empty))
    let id = 5
    print("{rate} {half} {lowest} {angle.format(3)} {mask} {isOn} [{empty}]")
    print(page)
    let settings = Settings { limit: 3 }
    print("{settings.limit} {settings.name} {settings.rate} {settings.on} {Settings { }.limit}")
    print(match Kind.A { A { size } -> size, B -> 0 })
    let add = fn(n: int): int { n + maxUsers }
    print(add(1))
    print([hour, 2].map(fn(n) { "{n + hour}{name.len}" }).join(table))
    let mut all = [table, path]
    all.push(name)
    all[0] += name
    print(all.join("|") + table)
    let mut changes = table
    changes += "!"
    print(changes + table)
    let whole: float = hour
    print(whole + maxUsers * 0.5)
    print(if isOn { table } else { path })
    for i in missing..mask / 9 { print(i) }
    print(maxUsers.toString(16) + name.upper() + "{hour.max(maxUsers)}{-hour}{~hour}")
    print(["{table}": hour][table] ?? missing)
    print("{table}" == 'users' && page.contains(path))
    fn hours(hours: int): int { hours * hour }
    print(hours(hour))
    PEP, <<<'TEXT'
    false true an hour the most the most Hi D"{a}"u, 1439 at 2.0 is true
    pathtablenone
    2.0 0.5 -9223372036854775808 1.571 19 true []
    <a href="/users/{id}">
      D"{a}"u
    </a>
    3 Hi D"{a}"u, 1439 at 2.0 is true 2.0 true 1439
    1439
    1440
    1207users627
    usersD"{a}"u|/users/{id}|D"{a}"uusers
    users!users
    779.5
    users
    -1
    0
    1
    59fD"{A}"U1439-60-61
    60
    true
    3600

    TEXT);

// Nothing is left of a constant: the program is the one with its value written there.
same('a constant costs nothing', $compiled(<<<'PEP'



    fn f(n: int): bool { n > 100 || n / 7 == 3 }
    print("/users is {f(5)}, 100 at 0.5")
    for item in ["/users", "x"] { print(item == "/users") }
    PEP), $compiled(<<<'PEP'
    const limit = 100
    const path = '/users'
    const rate = 1 / 2.0
    fn f(n: int): bool { n > limit || n / 7 == 3 }
    print("{path} is {f(5)}, {limit} at {rate}")
    for item in [path, "x"] { print(item == path) }
    PEP));
same('nor of one that nothing uses', $compiled("\nprint(1)"), $compiled("const page = 'a long text'\nprint(1)"));

/** Values of one type out of numbers, texts and operators, with mistakes in some of them. */
final class RandomValue
{
    /** @var array<string, list<string>> The constants that are there already, by type. */
    public array $names = ['int' => [], 'float' => [], 'bool' => [], 'string' => []];

    public function make(string $type, int $depth): string
    {
        if ($this->names[$type] !== [] && mt_rand(0, 3) === 0) {
            return $this->names[$type][array_rand($this->names[$type])];
        }
        if ($depth === 0) {
            return match ($type) {
                'int' => ['0', '1', '-1', '7', (string) mt_rand(-999, 999), 'int.max', 'int.min', '0xff', '63'][mt_rand(0, 8)],
                'float' => ['0.5', '-1.5', '0.1', 'math.pi', '1e20', '-0.0', '3.0', '1e300', '1e-7'][mt_rand(0, 8)],
                'bool' => ['true', 'false'][mt_rand(0, 1)],
                'string' => ['""', '"a"', "'{b}\"'", "'it\\'s'", '"é\\n"', "\"\"\"\n  a\n\n  \"\"\"", "'''\n{ }\n'''"][mt_rand(0, 6)],
            };
        }
        $of = fn(string $type): string => $this->make($type, $depth - 1);
        [$number, $other] = mt_rand(0, 1) ? ['int', 'float'] : ['float', ['int', 'float'][mt_rand(0, 1)]];
        $any = ['int', 'float', 'string'][mt_rand(0, 2)];

        return match ($type) {
            'int' => mt_rand(0, 3) === 0
                ? ["(~({$of('int')}))", "(-({$of('int')}))"][mt_rand(0, 1)]
                : "(({$of('int')}) " . ['+', '-', '*', '/', '%', '&', '|', '^', '<<', '>>'][mt_rand(0, 9)] . " ({$of('int')}))",
            'float' => mt_rand(0, 4) === 0 ? "(-({$of('float')}))" : "(({$of($number)}) " . ['+', '-', '*', '/', '%'][mt_rand(0, 4)] . " ({$of($other)}))",
            'bool' => mt_rand(0, 2) === 0
                ? ["(!({$of('bool')}))", "(({$of('bool')}) && ({$of('bool')}))", "(({$of('bool')}) || ({$of('bool')}))", "(({$of('bool')}) == ({$of('bool')}))"][mt_rand(0, 3)]
                : "(({$of($any)}) " . ['==', '!=', '<', '<=', '>', '>='][mt_rand(0, 5)] . " ({$of($any)}))",
            'string' => mt_rand(0, 1) ? "(({$of('string')}) + ({$of('string')}))" : "\"<{ ({$of(['int', 'float', 'bool', 'string'][mt_rand(0, 3)])}) }>{ ({$of('string')}) }\"",
        };
    }
}

// Every value is what the running program makes of it, and every mistake is the same at the same place.
$constants = $variables = $shown = '';
$random = new RandomValue();
$wrong = 0;
for ($i = 0; $i < 400; $i++) {
    $type = array_rand($random->names);
    $value = $random->make($type, mt_rand(0, 3));
    $written = mt_rand(0, 1) ? ": {$type}" : '';
    $one = "const c{$i}{$written} = {$value}\n";
    $problems = (new Compiler($constants . $one, 'test.pep'))->check();
    if ($problems !== []) {
        $wrong++;
        [$problem, $line] = [$problems[0], substr_count($constants, "\n") + 1];
        // Written as `let`, all is two places further to the left on the first line.
        $column = $problem->position->column - ($problem->position->line === $line ? 2 : 0);
        if (!str_contains($problem->getMessage(), 'does not fit in a float')) {
            same("the mistake in {$value}", ['', "test.pep:{$problem->position->line}:{$column}  {$problem->getMessage()}\n", 1], program($variables . 'let' . substr($one, 5)));
        }
        continue;
    }
    $constants .= $one;
    $variables .= 'let' . substr($one, 5);
    $shown .= "print(c{$i})\nprint(\"<{c{$i}}>\")\n";
    $random->names[$type][] = "c{$i}";
}
same('there were mistakes', true, $wrong > 10);
// In a function, which gets the one as they are and the other as parameters.
$expected = program($variables . $shown);
same('the variables have values', ['', 0], array_slice($expected, 1));
same('constants are what variables would be', $expected, program("fn all() {\n{$shown}}\n{$constants}all()"));

// Of several files.
$files = [
    'main.pep' => <<<'PEP'
        use "shop/users"
        use "limits" as most
        const limit = users.limit * 2
        const own = "{users.table}:{limit}"
        fn f(n: int): string { match n { users.limit -> "users", limit -> "own", most.limit -> "most", _ -> "none" } }
        struct Page { size: int = users.limit, of: string = users.table }
        print("{limit} {users.limit} {most.limit} {own} {users.own()} {most.rate}")
        print(f(50) + f(100) + f(7) + f(8))
        print("{Page { }.size} {Page { }.of}")
        print([users.table, own].map(fn(name) { name + users.table }).join(" "))
        test "constants" { assert users.limit == limit / 2 }
        PEP,
    'shop/users.pep' => <<<'PEP'
        use "../limits"
        pub fn own(): string { "{limit}{secret}{limits.limit}" }
        pub const limit: int = limits.limit * 7 + secret
        const secret = 1
        pub const table = 'users'
        PEP,
    'limits.pep' => <<<'PEP'
        use "shop/users"
        // Before it is declared, and from a file that uses this one.
        pub const limit = seven
        const seven = 7
        pub const rate = users.limit * 0.5
        PEP,
];
$folder = files($files);
modes('constants of other files', $files['main.pep'], "100 50 7 users:100 50" . "17 25.0\nusersownmostnone\n50 users\nusersusers users:100users\n", file: "{$folder}/main.pep");
[$output, $errors, $status] = execute([(string) realpath(__DIR__ . '/../../bin/pep'), 'test', "{$folder}/main.pep"]);
same('tests see constants', ['', 0], [$errors, $status]);

foreach ([
    'private' => [['main.pep' => "use \"a\"\nprint(a.limit)", 'a.pep' => 'const limit = 5'], ['main.pep:2:7 `limit` is private to its file. Put `pub` before it in a.pep, line 1. Write: pub const limit']],
    'only in the other file' => [['main.pep' => "use \"a\"\nprint(limit)", 'a.pep' => 'pub const limit = 5'], ['main.pep:2:7 There is nothing called `limit`. Write: a.limit']],
    'not there' => [['main.pep' => "use \"a\"\nprint(a.size)", 'a.pep' => "pub const limit = 5\npub const rate = 0.5"], ['main.pep:2:7 There is no `size` in a.pep. It has `limit`, `rate`.']],
    'in a circle' => [['main.pep' => "use \"a\"\npub const x = a.limit\nprint(x)", 'a.pep' => "use \"b\"\npub const limit = b.size + 1", 'b.pep' => "use \"a\"\npub const size = a.limit"], ['a.pep:2:11 `limit` has itself in its value, by way of `b.size`. One of them has to be a value of its own.']],
    'a variable with its name in another file' => [['main.pep' => "use \"a\"\nlet limit = a.limit\nprint(limit)", 'a.pep' => "pub const limit = 5\nfn f(limit: int): int { limit }"], ['a.pep:2:6 There is already a constant `limit` in this file, which every function sees. Choose another name.']],
    'changed from outside' => [['main.pep' => "use \"a\"\na.limit = 6\na.limit()", 'a.pep' => 'pub const limit = 5'], ['main.pep:2:1 `a.limit` is a constant, and never changes. Only a `let mut` can. Write: let mut other = a.limit', 'main.pep:3:1 `a.limit` is a constant, and only a function is called. Remove the `( )`. Write: a.limit']],
    'a mistake in the value' => [['main.pep' => "use \"a\"\nprint(a.limit + a.other)\nconst b = a.other", 'a.pep' => "pub const limit = 5 / (3 - 3)\npub const other = limit"], ['a.pep:1:21 Division by zero.']],
    'the name of a file' => [['main.pep' => "use \"a\"\nconst a = 5\nprint(1)", 'a.pep' => 'pub const limit = 5'], ['main.pep:2:7 `a` is the file `a.pep` here. Choose another name for the constant, or for the file with `as`.']],
    'a variable of a file that is used' => [['main.pep' => "use \"a\"\nprint(1)", 'a.pep' => "let limit = 24 * 60\nlet all = [1]"], ['a.pep:1:5 main.pep uses this file, so it cannot run code of its own. A value that never changes is a `const`. Write: const limit = 24 * 60']],
    'with a type and a value of others' => [['main.pep' => "use \"a\"\nconst x: a.Size = a.big\nconst y: string = a.big\nprint(x)", 'a.pep' => "pub type Size = int\npub const big: Size = 5\ntype Own = int\npub const wrong: Own = 5"], ['a.pep:4:18 `Own` is private to this file, and `wrong` is `pub`. What a `pub` names has to be `pub` as well. Write: pub type Own']],
    'without `pub` and with a capital' => [['main.pep' => "use \"a\"\nif 1 > a.MAX_USERS { print(1) }", 'a.pep' => 'pub const MAX_USERS = 5'], ['a.pep:1:11 Only the names of your types start with a capital. Write: maxUsers']],
] as $name => [$sources, $expected]) {
    $folder = files($sources);
    same("refuse {$name}", $expected, array_map(
        static fn(Pep\Problem $p): string => str_replace("{$folder}/", '', ($p->position->file ?? 'main.pep') . ":{$p->position->line}:{$p->position->column} {$p->getMessage()}" . ($p->write === null ? '' : " Write: {$p->write}")),
        (new Compiler($sources['main.pep'], "{$folder}/main.pep"))->check(),
    ));
}

// The names of a constant inside the library, and as a field, a method and a key, are something else.
modes('names that only look the same', <<<'PEP'
    const path = "p"
    const body = "b"
    const status = 1
    const text = "t"
    const len = 9
    const value = "v"
    struct Page { path: string, len: int = 2, status: int = status }
    let page = Page { path, len }
    print("{page.path}{page.len}{page.status}{("abc").len}{len}")
    let response = http.text(text)
    print("{response.body}{response.status}{json.write(page)}{["path": 1][path] ?? 0}")
    PEP, "p9139\nt200{\"path\":\"p\",\"len\":9,\"status\":1}0\n");

// Texts that would grow without end, and many that need each other.
$double = "const a0 = 'aaaaaaaaaa'\n" . implode('', array_map(static fn(int $i): string => "const a{$i} = \"{a" . ($i - 1) . '}{a' . ($i - 1) . "}\"\n", range(1, 60)));
same('a text that doubles', 'line 18: The text of a constant has at most 1000000 bytes. Let a function give this one, or read it from a file.', $compiled("{$double}print(a60.len)"));
$chain = implode('', array_map(static fn(int $i): string => "const a{$i} = a" . ($i + 1) . " + 1\n", range(1, 3000))) . "const a3001 = 0\nprint(a1)";
same('many that need the next one', ["3000\n", '', 0], program($chain));

// A constant in a statement is no value from outside.
same('a constant in a statement', [], (new Compiler(<<<'PEP'
    struct User { id: int, name: string }
    const columns = "id, name"
    const page = 50
    const byName = """
        select {columns} from users
        where name = ?
        limit {page}
        """
    let some: list<User> = mysql.query("select {columns} from users where id > ? limit {page}", 5)
    let more: list<User> = mysql.query(byName, "Dau")
    print(some.len + more.len)
    PEP, 'test.pep'))->check());
