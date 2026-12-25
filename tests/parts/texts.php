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
            var routes = [Route { name: 'a' }, Route { path: '/users/{id}', name: "b" }]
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
                var found: map<string, string> = []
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
