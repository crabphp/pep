<?php

declare(strict_types=1);

// Every way to write a text: raw ones, and those over several lines. Their mistakes are in tests/messages.txt.

use Pep\Compiler;

require __DIR__ . '/../support.php';

// Raw ones are what they are in PHP, whatever is in them.
$pieces = ['a', ' ', '{', '}', '{id}', '"', "\\'", '\\\\', '\\n', '\\d', '\\{', '\\"', '$x', '//', '#', 'é', "\u{1F980}", "\t", '`', '"""', '?', '%s', '\\u{e9}'];
$source = $expected = '';
for ($i = 0; $i < 300; $i++) {
    $raw = "'";
    for ($j = mt_rand(0, 8); $j > 0; $j--) {
        $raw .= $pieces[array_rand($pieces)];
    }
    $raw .= "'";
    $text = eval("return {$raw};");
    $source .= "print({$raw}.hex())\nprint(\"<{ ({$raw}) + {$raw}.reversed().reversed() }>\".len)\n";
    $expected .= bin2hex($text) . "\n" . (2 * strlen($text) + 2) . "\n";
}
same('raw texts', [$expected, '', 0], program($source));

foreach ([
    'a raw text is like any other' => [
        <<<'PEP'
            struct Route { path: string = '/{any}', name: string }
            enum Kind { Small = 'the {small} one', Large }
            fn one(path: string): string { if path == '' { return '{}' }
             path + '!' }
            let mut routes = [Route { name: 'a' }, Route { path: '/users/{id}', name: "b" }]
            for route in routes { print(route.path + ' ' + route.name) }
            routes[0].path += '{more}'
            print(routes[0].path)
            print(match routes[1].path { '/users/{id}' -> 'yes', _ -> 'no' })
            print(one('') + one("a") + one('it\'s'))
            print(['{': '}']['{'] ?? 'none')
            print("{'-'.repeat(3)}{ one('"') }")
            print("{Kind.Small}")
            print('a' + "b" + 'c' == 'abc')
            print('\\ \' \n "\{'.len)
            print('/a/b'.split('/').join('|'))
            let read: map<string, int> = json.read('{"title": 5}')?
            print(read['title'] ?? 0)
            print('last')
            PEP,
        "/{any} a\n/users/{id} b\n/{any}{more}\nyes\n{}a!it's!\n}\n---\"!\nthe {small} one\ntrue\n10\n|a|b\n5\nlast\n",
    ],
    // What an agent wrote first, before it knew of the `\{`.
    'routes with braces' => [
        <<<'PEP'
            fn matching(pattern: string, path: string): map<string, string>? {
                let parts = path.split("/")
                let mut found: map<string, string> = []
                if parts.len != pattern.split("/").len { return none }
                for i, part in pattern.split("/") {
                    if part.startsWith('{') && part.endsWith('}') {
                        found[part.slice(1, -1)] = parts[i]
                    } else if part != parts[i] {
                        return none
                    }
                }
                found
            }
            for path in ["/users/5", "/users/5/posts/7", "/posts"] {
                for pattern in ['/users/{id}', '/users/{id}/posts/{post}'] {
                    if let found = matching(pattern, path) { print(json.write(found)) }
                }
            }
            PEP,
        "{\"id\":\"5\"}\n{\"id\":\"5\",\"post\":\"7\"}\n",
    ],
] as $name => [$source, $expected]) {
    modes($name, $source, $expected);
}

// Over several lines they are what PHP makes of a heredoc and a nowdoc: the indentation of the last line goes away.
$pieces = ['a', 'b c', ' ', '  ', "\t", '{', '}', '"', '""', "'", "''", '\\', '\\n', '$', 'é', '//', '#', '%'];
$source = $expected = '';
for ($i = 0; $i < 300; $i++) {
    $indent = ["", "  ", "    ", "\t"][mt_rand(0, 3)];
    $php = '';
    for ($j = mt_rand(0, 5); $j > 0; $j--) {
        $line = '';
        for ($k = mt_rand(0, 4); $k > 0; $k--) {
            $line .= $pieces[array_rand($pieces)];
        }
        // Three quotes in a row would be the end, and an empty line needs no indentation.
        $line = str_replace(["'''", '"""'], '-', $line);
        $php .= (trim($line, " \t") === '' && mt_rand(0, 1) ? '' : $indent . $line) . "\n";
    }
    $text = eval("return <<<'TEXT'\n{$php}{$indent}TEXT;\n");
    $escaped = strtr($php, ['\\' => '\\\\', '{' => '\\{']);
    $source .= "print('''\n{$php}{$indent}'''.hex() + \"\"\"\n{$escaped}{$indent}\"\"\".hex() + \"\"\"\n{$escaped}{$indent}\"\"\"\n    .len.toString())\n";
    $expected .= str_repeat(bin2hex($text), 2) . strlen($text) . "\n";
}
same('texts over several lines', [$expected, '', 0], program($source));

$program = <<<'PEP'
    struct Page { title: string, body: string = """
        <p>
          "none"
        </p>
        """, end: string }
    enum Kind { A, B }
    fn body(name: string, kind: Kind): string {
        if name == '' { return """
            nobody
            """ }
        match kind {
            A -> """
                <a href="/{name}">
                    {name}
                </a>
                """
            B -> '''
                {name}
                '''
        }
    }
    let page = Page {
        title: """
            One
            """,
        end: '''
            '''
    }
    print("{page.title}|{page.body}|{page.end}")
    for kind in [Kind.A, Kind.B] { print(body("crab", kind)) }
    print(body("", Kind.A))
    let items = [1, 2]
    let list = """
        <ul>
        {items.map(fn(item) {
            let shown = "{item}!"
            """
              <li>{shown}</li>
            """
        }).join("\n")}
        </ul>
        \"""{('"') + '}' + "{'}'.trim()}" + '''
            """
            '''}\{\t.
        {items
            .len}{ (items[0] +
                items[1]) * 10 }{ [
            "a", // a comment }
            "b"
        ].join("-") }

        """
    print(list)
    print("{("""
        a
        """ + """
    b
    """).len}")
    print("""
        """ + '''

        ''' == "")
    let last = '''
     x
      y
    '''
    print(last)
    PEP;
$shown = "One|<p>\n  \"none\"\n</p>|\n<a href=\"/crab\">\n    crab\n</a>\n{name}\nnobody\n<ul>\n  <li>1!</li>\n  <li>2!</li>\n</ul>\n\"\"\"\"}}\"\"\"{\t.\n230a-b\n\n2\ntrue\n x\n  y\n";
modes('texts over several lines everywhere', $program, $shown);
modes('and with the line ends of Windows', str_replace("\n", "\r\n", $program), $shown);

// A text in a value can stand further to the left than the line with the `{`, on a line of its own and in blocks, also one in another.
$program = <<<'PEP'
    fn work(run: fn(): string): string { run() }
    let name = "crab"
    print("""
      <{ (if name.len == 4 {
    let inner = work(fn(): string { if name == "" { return """
    none
    """ }
    """
    \{{name}\}
      <b> } "quoted"
    """ })
    inner + "{name.len}" + '}'
    } else { "no" }) }>
      \{
      a{ [1, 2].map(fn(n) {
    """
    {n}
    """
    }).join(",") +
    """
    b
    """
    + '\\' }.
      """)
    print("""
        {name}
        """)
    PEP;
$shown = "<{crab}\n  <b> } \"quoted\"4}>\n{\na1,2b\\.\ncrab\n";
modes('a text in a value starts further to the left', $program, $shown);
modes('and there with the line ends of Windows', str_replace("\n", "\r\n", $program), $shown);

// Lines after one, and in one, are still those of the file.
foreach ([
    "let l = [1]\nprint(\"\"\"\n    a\n    b {l[0]} {l[\n        4]}\n    \"\"\")" => "4:16  There is no place 4 in this list, whose `len` is 1.\n",
    "let l = [1]\nlet t = '''\n    a\n\n    '''\nprint(l[3])" => "6:8  There is no place 3 in this list, whose `len` is 1.\n",
    "let l = [1]\nlet t = \"\"\"\r\n    {l[0]}\r\n    \"\"\" + \"{l[2]}\"" => "4:14  There is no place 2 in this list, whose `len` is 1.\n",
    "test \"a\" { }\nassert \"\"\"\n    a\n    \"\"\" == 'b'" => "2:1  This is not so: \"a\" == \"b\"\n",
] as $source => $mistake) {
    same('a mistake below ' . substr($source, 0, 30), ['', "test.pep:{$mistake}", 1], program($source));
}
foreach (["print('''\n  {a}\n  ''')", "print(\"\"\"\n  \\{a}\n  \"\"\")"] as $source) {
    same('the last thing in a file, without a line end', ["{a}\n", '', 0], program($source));
}
same('the last thing in a file is a text', ['', '', 0], program("let a = \"\"\"\n  a\n  \"\"\""));

// Braces with nothing between them are what they are, also next to values and to braces with a `\`.
$pieces = ['{}' => '{}', '{id}' => '5', '\{' => '{', '}' => '}', 'a' => 'a', ' ' => ' ', '\"' => '"', '\\\\' => '\\', '{"{}".repeat(2)}' => '{}{}', '{ id }' => '5'];
$short = $long = $expected = '';
for ($i = 0; $i < 300; $i++) {
    $some = array_rand($pieces, mt_rand(2, count($pieces)));
    shuffle($some);
    $text = implode('', $some);
    $short .= "print(\"{$text}{}\")\n";
    $long .= "  {$text}{}\n";
    $expected .= strtr($text, $pieces) . "{}\n";
}
same('two braces', [$expected, '', 0], program("let id = 5\n{$short}"));
same('two braces in a long text', [$expected, '', 0], program("let id = 5\nprint(\"\"\"\n{$long}  \"\"\")"));

// What an agent wrote first, for its table and its queries.
same('a long statement', [], (new Compiler(<<<'PEP'
    struct User { id: int, name: string, tags: list<string> }
    fn setUp() {
        mysql.run("""
            create table if not exists trial_todos (
                id int primary key auto_increment, -- what it is called?
                title varchar(200) not null
            )
            """)
    }
    fn users(team: int): list<User> {
        mysql.query("""
            select id, name, tags from users
            where team = ? and active -- or not?
              and name <> '?' # or this?
              and id > ?
            order by name
            """, team, 5)
    }
    setUp()
    print(users(1).len)
    PEP, 'test.pep'))->check());
