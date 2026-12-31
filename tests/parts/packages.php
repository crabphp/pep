<?php

declare(strict_types=1);

// Packages: `pep add` and its like, and `use "@money/money"`. All are git repositories in a folder of this test, without the network.

require __DIR__ . '/../support.php';

$pep = (string) realpath(__DIR__ . '/../../bin/pep');
/** Commits all that is in a folder, as a repository of its own. */
$commit = static function (string $folder, string ...$tags): string {
    is_dir("{$folder}/.git") || execute(['git', 'init', '-q', '-b', 'main', $folder]);
    $git = ['git', '-C', $folder, '-c', 'user.name=Test', '-c', 'user.email=test@example.com', '-c', 'commit.gpgsign=false', '-c', 'tag.gpgsign=false', '-c', 'core.hooksPath=/dev/null'];
    execute([...$git, 'add', '-A']);
    execute([...$git, 'commit', '-q', '--allow-empty', '-m', 'a change']);
    foreach ($tags as $tag) {
        // Some with a text of their own, which are no commit but lead to one.
        execute([...$git, 'tag', ...(str_ends_with($tag, '0') ? ['-a', '-m', $tag] : []), $tag]);
    }

    return trim(execute([...$git, 'rev-parse', 'HEAD'])[0]);
};
$put = static function (string $folder, array $files): void {
    foreach ($files as $path => $source) {
        @mkdir(dirname("{$folder}/{$path}"), 0o700, true);
        file_put_contents("{$folder}/{$path}", $source);
    }
};
$folder = files([
    // One with files of its own in a folder, and with more beside it.
    'money/pep.json' => '{"name": "money", "folder": "src"}',
    'money/README.md' => "# Money\n\nAll in cents.\n\n## Rounding\n\nIt cuts off.\n\n## Names\n\n`money.show` is all.\n",
    'money/src/money.pep' => <<<'PEP'
        use "/src/deep/two"
        use "deep/two" as same
        // What a user's file gets.
        pub struct Money {
            cents: int, // it's in cents
            of: string = "EUR (" // and "{" is no brace
        }
        PEP,
    'money/src/deep/two.pep' => 'pub fn two(n: int): string { "{n}".padLeft(2, "0") }',
    'money/example.pep' => "use \"src/money\"\nprint(money.show(money.Money { cents: 1 }))",
    'money/tests/money.pep' => "use \"/src/money\"\nuse \"../src/deep/two\"\ntest \"of the package\" { assert money.show(money.Money { cents: 1205 }) == \"12.05\" && two.two(1) == \"01\" }",
    'app/main.pep' => "use \"@money/money\"\nuse \"money\" as own\nprint(money.show(money.Money { cents: 512 }) + own.sign)",
    'app/money.pep' => "pub const sign = \"!\"\ntest \"of the app\" { assert sign == \"!\" }",
    'app/sub/part.pep' => "use \"@money/deep/two\"\npub fn one(): string { two.two(1) }",
]);
$source = str_replace("use \"deep/two\" as same\n", '', (string) file_get_contents("{$folder}/money/src/money.pep"));
$money = <<<'PEP'

    pub enum Kind { Money, Other { of: list<Money> } }
    pub error Bad { money: Money }
    pub type Shown = fn(Money): string |
        fails Bad
    pub const sign = "=", more = 1
    pub fn show(
        money: Money,   // the first
        all: list<Money> = [],
    ): string { "{money.cents / 100}.{two.two(money.cents % 100)}" }
    fn hidden(): int { 1 }
    PEP;
$money = str_replace(["pub type Shown = fn(Money): string |\n    fails Bad", ', more = 1'], ['pub type Shown = fn(Money): string', ''], $money);
$put("{$folder}/money", ['src/money.pep' => $source . $money]);
$first = $commit("{$folder}/money", 'v1.0.0', 'v0.9', 'odd', 'v2.0.0-beta');
$app = "{$folder}/app";
$at = static fn(string $command, string $where = ''): array => execute("cd {$app}/{$where} && HOME={$folder} {$pep} {$command}");
$json = static fn(string $path): array => json_decode((string) file_get_contents("{$app}/{$path}"), true);

// From nothing to a program with a package.
same('no pep.json', ['', "main.pep:1:5  There is no package `money`, as there is no `pep.json` in the folder of the file that is started or above it. `pep add <git address>` in the folder of your project gets one.\n", 1], $at('run main.pep'));
same('add', ["money v1.0.0 is in packages/money\nA file uses it with `use \"@money/money\"`, and `pep guide @money` says what it has.\n", '', 0], $at('add ../money'));
same('pep.json', "{\n    \"packages\": {\n        \"money\": \"../money@v1.0.0\"\n    }\n}\n", file_get_contents("{$app}/pep.json"));
$lock = $json('pep.lock');
same('pep.lock', [['money'], ['from', 'commit', 'content'], '../money@v1.0.0', $first], [array_keys($lock), array_keys($lock['money']), $lock['money']['from'], $lock['money']['commit']]);
same('what is there', ['.', '..', '.files', 'money', 'pep.lock'], scandir("{$app}/packages"));
same('no repository in it', ['.', '..', 'README.md', 'example.pep', 'pep.json', 'src', 'tests'], scandir("{$app}/packages/money"));
$expected = ["5.12!\n", '', 0];
same('run', $expected, $at('run main.pep'));
same('run from below', $expected, $at('run ../main.pep', 'sub'));
same('run from above', $expected, execute("cd {$folder} && {$pep} run app/main.pep"));
same('run by its full path', $expected, execute("cd / && {$pep} run {$app}/main.pep"));
same('build and check', ["[]\n5.12!\n", '', 0], $at("build main.pep -o out && HOME={$folder} {$pep} check main.pep --json && ./out && {$pep} check sub/part.pep"));
same('its tests are not those of the app', ["money.pep\nok      of the app\n1 of 1 tests passed in 1 file\n", '', 0], $at('test'));
$tests = "ok      of the package\n1 of 1 tests passed in 1 file\n";
same('unless asked for', ["packages/money/tests/money.pep\n{$tests}", '', 0], $at('test packages/money'));
same('and in its folder', ["tests/money.pep\n{$tests}", '', 0], $at('test', 'packages/money'));
same('a build that would replace a file of a package', ['', "The program would replace a file that it is made of. Name another with -o.\n", 1], $at('build main.pep -o packages/money/src/money.pep'));

// What it says about itself.
$reference = <<<'TEXT'
    # @money/deep/two, in packages/money/src/deep/two.pep
    two.two(n: int): string

    # @money/money, in packages/money/src/money.pep
    struct money.Money { cents: int, of: string = "EUR (" }
    enum money.Kind { Money, Other { of: list<money.Money> } }
    error money.Bad { money: money.Money }
    type money.Shown = fn(money.Money): string
    const money.sign = "="
    money.show(money: money.Money, all: list<money.Money> = []): string

    TEXT;
[$output, $errors, $status] = $at('guide @money');
same('the guide of a package', ['`pep guide @money WORD` prints only', true, '', 0], [substr($output, 0, 35), str_ends_with($output, "\n\n" . file_get_contents("{$folder}/money/README.md") . "\n{$reference}"), $errors, $status]);
same('its names', [$reference, '', 0], $at('guide @money reference', 'sub'));
same('one of its files', ["# @money/deep/two, in packages/money/src/deep/two.pep\ntwo.two(n: int): string\n", '', 0], $at('guide @money deep/two'));
// With the mark that some editors put before the first byte, which the compiler does not see either.
$marked = glob("{$folder}/*/packages/money/src/deep/two.pep")[0] ?? '';
$plain = (string) @file_get_contents($marked);
file_put_contents($marked, "\xEF\xBB\xBF{$plain}");
same('a file with a byte order mark in the guide', ["# @money/deep/two, in packages/money/src/deep/two.pep\ntwo.two(n: int): string\n", '', 0], $at('guide @money deep/two'));
file_put_contents($marked, $plain);
same('one name', ["money.show(money: money.Money, all: list<money.Money> = []): string\n\n## Names\n\n`money.show` is all.\n\n", '', 0], $at('guide @money money.show'));
same('one section', ["## Rounding\n\nIt cuts off.\n\n", '', 0], $at('guide @money rounding'));
same('nothing about it', ['', "The package `money` says nothing about `xyzzy`. It has these sections:\npep guide @money rounding\npep guide @money names\npep guide @money reference\n", 1], $at('guide @money xyzzy'));
same('the guide of no package', ['', "There is no package `mony` here. The `pep.json` names money.\n", 1], $at('guide @mony'));

// Versions.
same('install with nothing to do', ["1 package is as `pep.lock` says.\n", '', 0], $at('install'));
same('verify', ["1 package is what `pep.lock` says.\n", '', 0], $at('verify'));
// A lock file that someone emptied once had nothing wrong in it.
$kept = (string) file_get_contents("{$app}/pep.lock");
foreach (["{}\n", "[]\n"] as $empty) {
    file_put_contents("{$app}/pep.lock", $empty);
    same('verify with an emptied pep.lock: ' . trim($empty), ['', "`pep.json` names money as ../money@v1.0.0, and `pep.lock` does not have it. Run `pep add ../money@v1.0.0`.\n", 1], $at('verify'));
}
file_put_contents("{$app}/pep.lock", $kept);
same('verify with the lock file back', ["1 package is what `pep.lock` says.\n", '', 0], $at('verify'));
rename("{$app}/packages/pep.lock", "{$app}/packages/pep.lock.away");
same('verify without the lock file of the folder', ['', "The packages in `packages` are not those that `pep.lock` names. Run `pep install`.\n", 1], $at('verify'));
rename("{$app}/packages/pep.lock.away", "{$app}/packages/pep.lock");
// A reader that has gone, as with `pep guide | head`, once ended PHP with the status 255.
same('the guide for a reader that leaves', ['141', "0\n"], [trim((string) shell_exec("bash -c '{$pep} guide | head -n 1 >/dev/null; echo \${PIPESTATUS[0]}'")), (string) shell_exec("bash -c '{$pep} guide json | head -c 100000 >/dev/null; echo \${PIPESTATUS[0]}'")]);
same('update with nothing to do', ["money v1.0.0 is the newest.\n", '', 0], $at('update'));
$put("{$folder}/money", ['src/more.pep' => 'pub const more = 1']);
$second = $commit("{$folder}/money", 'v1.10', 'v1.9.0');
same('update', ["money v1.0.0 -> v1.10\n", '', 0], $at('update money', 'sub'));
same('update has the new files', ['../money@v1.10', $second, true], [$json('pep.json')['packages']['money'], $json('pep.lock')['money']['commit'], is_file("{$app}/packages/money/src/more.pep")]);
same('back to an old one', ["money v1.10 -> v0.9\n", false], [strstr($at('add ../money@v0.9')[0], 'A file', true), is_file("{$app}/packages/money/src/more.pep")]);
same('by its commit', "money v0.9 -> " . substr($first, 0, 12) . "\n", strstr($at("add ../money@{$first}")[0], 'A file', true));
$at('add ../money@v2.0.0-beta');
same('one before a version stays', ["money v2.0.0-beta is the newest.\n", '', 0], $at('update'));
same('a version that is not there', ['', "../money has no tag `v3`. It has v1.10, v1.9.0, v1.0.0, v0.9. A version is a tag, a whole commit, or `HEAD` for the newest commit.\n", 1], $at('add ../money@v3'));
same('a commit that is not there', ['', '../money does not have the commit ' . str_repeat('a', 40) . " any more.\n", 1], $at('add ../money@' . str_repeat('a', 40)));
$third = $commit("{$folder}/money");
$at('add ../money@HEAD');
same('the newest commit', "../money@{$third}", $json('pep.json')['packages']['money']);
$at('add ../money@v1.0.0');
same('a mistake left all as it was', $expected, $at('run main.pep'));

// A fresh checkout, and a tag that somebody has moved.
$inApp = static fn(string $command): string => trim(execute("cd {$app} && {$command}")[0]);
$inApp('rm -r packages');
$missing = ['', "The package `money` is not in the folder `packages`. Run `pep install`.\n", 1];
foreach (['run main.pep', 'build main.pep', 'check main.pep', 'test main.pep', 'guide @money'] as $command) {
    same("not there: {$command}", $missing, $at($command));
}
$put($app, ['other.pep' => "use \"@money/money\"\nuse \"@money/deep/two\"\ntest \"a\" { }"]);
same('not there: check --json', ['[{"file":"main.pep","line":1,"column":5,"message":"The package `money` is not in the folder `packages`. Run `pep install`.","write":null}]' . "\n", '', 1], $at('check main.pep --json'));
same('for a file of another one: check --json', ['[{"file":"sub/part.pep","line":1,"column":5,"message":"The package `money` is not in the folder `packages`. Run `pep install`.","write":null}]' . "\n", '', 1], $at('check --json sub/part.pep'));
same('no such file: check --json', ['[{"file":"lost.pep","line":1,"column":1,"message":"Cannot read lost.pep.","write":null}]' . "\n", '', 1], $at('check lost.pep --json'));
same('not there, for many files', $missing, $at('test'));
unlink("{$app}/other.pep");
execute(['git', '-C', "{$folder}/money", 'tag', '-d', 'v1.0.0']);
execute(['git', '-C', "{$folder}/money", 'tag', 'v1.0.0', $third]);
same('install', ["money v1.0.0 is in packages/money\n1 package is as `pep.lock` says.\n", '', 0], $at('install'));
same('install gives the commit of the lock file', [$first, false], [$json('pep.lock')['money']['commit'], is_file("{$app}/packages/money/src/more.pep")]);
$inApp('cp pep.lock before && cp -r packages packages.before');
$at('add ../money@v1.10');
$inApp('mv pep.lock after && cp before pep.lock');
same('another version than the lock file', ['', "The packages in `packages` are not those that `pep.lock` names. Run `pep install`.\n", 1], $at('run main.pep'));
same('verify another version', ['', "`pep.json` names money as ../money@v1.10, and `pep.lock` has ../money@v1.0.0. Run `pep add ../money@v1.10`.\npackages/money is another version than the one in `pep.lock`. Run `pep install`.\n", 1], $at('verify'));
same('install with another pep.json', ['', "`pep.json` names money as ../money@v1.10, and `pep.lock` has ../money@v1.0.0. Run `pep add ../money@v1.10`.\n", 1], $at('install'));
file_put_contents("{$app}/pep.json", '{"packages": {"money": "../money@v1.0.0"}}');
same('install goes to the version of the lock file', ["money v1.0.0 is in packages/money\n1 package is as `pep.lock` says.\n", '', 0], $at('install'));
same('and all runs', $expected, $at('run main.pep'));
$lock = $json('pep.lock');
$lock['money']['content'] = str_repeat('0', 64);
$inApp('rm -r packages');
file_put_contents("{$app}/pep.lock", json_encode($lock));
same('a commit with other files than the lock file says', ['', "The commit {$first} of ../money has other files than `pep.lock` says for money.\n", 1], $at('install'));
same('nothing is left of it', false, is_dir("{$app}/packages"));
unlink("{$app}/pep.lock");
same('install without a lock file', ["money v1.0.0 is in packages/money\n1 package is as `pep.lock` says.\n", '', 0], $at('install'));
file_put_contents("{$app}/pep.lock", "<<<<<<< HEAD\n");
same('a broken lock file', ['', "`pep.lock` is not as `pep` writes it. Take the one of the last commit, or delete it and run `pep install`, which writes a new one.\n", 1], $at('install'));
$inApp('rm -r pep.lock packages before after packages.before out');
$at('add ../money@v1.10');

// A changed file is noticed, and nobody loses it.
$changed = static fn(string $what): string => "packages/money is not what `pep.lock` says: {$what}. Delete the folder and run `pep install`.\n";
$kept = static fn(string $what): string => "packages/money is not what `pep` has put there: {$what}. Keep what you need of it, delete the folder and run `pep install`.\n";
$list = (string) file_get_contents("{$app}/packages/.files");
$many = array_map(static fn(int $i): string => "{$app}/packages/money/more/{$i}.pep", range(10, 20));
$two = "{$app}/packages/money/src/deep/two.pep";
$good = (string) file_get_contents($two);
foreach ([
    ['changed `src/deep/two.pep`', static fn() => file_put_contents($two, "{$good} "), static fn() => file_put_contents($two, $good)],
    ['added `.new`', static fn() => touch("{$app}/packages/money/.new"), static fn() => unlink("{$app}/packages/money/.new")],
    ['deleted `src/deep/two.pep`', static fn() => unlink($two), static fn() => file_put_contents($two, $good)],
    ['added `src/deep/one.pep`, deleted `src/deep/two.pep`', static fn() => rename($two, dirname($two) . '/one.pep'), static fn() => rename(dirname($two) . '/one.pep', $two)],
    ['added ' . implode(', added ', array_map(static fn(int $i): string => "`more/{$i}.pep`", range(10, 19))) . ' and 2 more',
        static fn() => mkdir(dirname($many[0])) && array_map(touch(...), $many) && unlink($two),
        static fn() => array_map(unlink(...), $many) && rmdir(dirname($many[0])) && file_put_contents($two, $good),
    ],
    // Without the list, or with one that somebody has changed, it knows no more than that.
    ['a file in it was changed, added or deleted', static fn() => unlink("{$app}/packages/.files") && touch("{$app}/packages/money/.new"), static fn() => unlink("{$app}/packages/money/.new")],
    ['a file in it was changed, added or deleted', static fn() => file_put_contents("{$app}/packages/.files", substr($list, 1)) && unlink($two), static fn() => file_put_contents($two, $good)],
    // The same text in a link is another thing.
    ['changed `src/deep/two.pep`', static fn() => file_put_contents("{$app}/packages/.files", $list) && rename($two, "{$folder}/two.pep") && symlink("{$folder}/two.pep", $two), static fn() => unlink($two) && file_put_contents($two, $good)],
    ['it is a link', static fn() => rename("{$app}/packages/money", "{$folder}/moved") && symlink("{$folder}/moved", "{$app}/packages/money"), static fn() => unlink("{$app}/packages/money") && rename("{$folder}/moved", "{$app}/packages/money")],
] as [$name, $do, $undo]) {
    $do();
    same("{$name}: verify", ['', $changed($name), 1], $at('verify'));
    foreach (['install', 'update', 'add ../money@v1.0.0', 'remove money'] as $command) {
        same("{$name}: {$command}", ['', $kept($name), 1], $at($command));
    }
    $undo();
    same("{$name}: put back", ["1 package is what `pep.lock` says.\n", '', 0], $at('verify'));
}
$put($app, ['main2.pep' => 'use "@money/deep/two"']);
rename($two, "{$folder}/two.pep");
symlink("{$folder}/two.pep", $two);
same('a link out of a package is not read', ['', "main2.pep:1:5  `@money/deep/two` leads out of the package `money`. It can use its own files, and those of packages that its `pep.json` names.\n", 1], $at('check main2.pep'));
unlink($two);
rename("{$folder}/two.pep", $two);
unlink("{$app}/main2.pep");

// Packages that need others.
$put($folder, [
    'shop/pep.json' => '{"name": "shop", "packages": {"money": "../money@v1.0.0"}}',
    'shop/money.pep' => "use \"@money/money\"\npub fn price(): string { money.show(money.Money { cents: 99 }) }",
    'shop/users.pep' => "use \"@later/money\"\n",
    'bank/pep.json' => '{"name": "bank", "packages": {"money": "../money@v1.9.0"}}',
    'bank/money.pep' => "use \"@money/more\"\npub const all = more.more",
]);
execute(['git', '-C', "{$folder}/money", 'tag', '-d', 'v1.0.0']);
execute(['git', '-C', "{$folder}/money", 'tag', 'v1.0.0', $first]);
$commit("{$folder}/shop", 'v1');
$commit("{$folder}/bank", 'v1');
$inApp('rm -r packages pep.lock pep.json');
$usesShop = "use \"@shop/money\"\nprint(money.price())";
file_put_contents("{$app}/shop.pep", $usesShop);
same('a package that needs another', ["money v1.0.0 is in packages/money, as shop needs it\nshop v1 is in packages/shop\nA file uses it with `use \"@shop/money\"`, and `pep guide @shop` says what it has.\n", '', 0], $at('add ../shop'));
same('it runs', ["0.99\n", '', 0], $at('run shop.pep'));
same('a package that only another needs', ['', "main.pep:1:5  The `pep.json` of this project does not name a package `money`. `pep add <git address>` gets one.\n", 1], $at('run main.pep'));
same('a package uses one that it does not name', ['', "packages/shop/users.pep:1:5  The package `shop` uses `later`, and its `pep.json` does not name it.\n", 1], $at('check packages/shop/users.pep'));
same('update of one that only another needs', ['', "The `pep.json` of this project does not name a package `money`. It is here because shop needs it.\n", 1], $at('update money'));
$before = $inApp('cat pep.json pep.lock packages/pep.lock; ls packages');
same('two versions of one', ['', "shop needs money as ../money@v1.0.0, and bank needs it as ../money@v1.9.0. A program has one version of each package, so choose one: `pep add ../money@v1.9.0` or `pep add ../money@v1.0.0`.\n", 1], $at('add ../bank'));
same('nothing has changed', $before, $inApp('cat pep.json pep.lock packages/pep.lock; ls packages'));
same('the project chooses one', "shop asks for money as ../money@v1.0.0, and gets the one that `pep.json` names: ../money@v1.9.0\nmoney v1.0.0 -> v1.9.0\n", strstr($at('add ../money@v1.9.0')[0], 'A file', true));
same('then both can be there', "shop asks for money as ../money@v1.0.0, and gets the one that `pep.json` names: ../money@v1.9.0\nbank v1 is in packages/bank\n", strstr($at('add ../bank')[0], 'A file', true));
file_put_contents("{$app}/both.pep", "use \"@shop/money\"\nuse \"@bank/money\" as bank\nuse \"@money/money\" as real\nuse \"money\" as own\nprint(\"{money.price()} {bank.all} {real.sign} {own.sign}\")");
same('files with one name in many packages', ["0.99 1 = !\n", '', 0], $at('run both.pep'));
file_put_contents("{$app}/both.pep", "use \"@shop/money\"\nuse \"@bank/money\"");
same('and what to write', ['', "both.pep:2:5  There is already a file `money` here. Give this one another name with `as`.\nWrite: use \"@bank/money\" as bankMoney\n", 1], $at('check both.pep'));
$inApp('rm -r packages both.pep');
same('install of all', [3, 0], [substr_count($at('install')[0], ' is in packages/'), $at('verify')[2]]);
$note = "shop asks for money as ../money@v1.0.0, and gets the one that `pep.json` names: ../money@v1.9.0\n";
same('remove', ["{$note}bank is gone.\n", '', 0], $at('remove bank'));
same('it is gone', [['money', 'shop'], ['.', '..', '.files', 'money', 'pep.lock', 'shop']], [array_keys($json('pep.lock')), scandir("{$app}/packages")]);
$at('add ../money@v1.0.0');
same('remove one that another needs', ["money stays, as shop needs it. `pep.json` does not name it any more.\n", '', 0], $at('remove money'));
same('remove the last, with what it needed', ["money is gone.\nshop is gone.\n", '', 0], $at('remove shop'));
same('nothing is left', ["{\n    \"packages\": {}\n}\n", false, false], [file_get_contents("{$app}/pep.json"), is_file("{$app}/pep.lock"), is_dir("{$app}/packages")]);
same('remove one that is not there', ['', "The `pep.json` of this project does not name a package `shop`. It names none.\n", 1], $at('remove shop'));
same('install of nothing', ["The `pep.json` of this project names no packages.\n", '', 0], $at('install'));
same('verify of nothing', ["There is no `pep.lock` with packages here.\n", '', 0], $at('verify'));
// Two that need each other, and one that needs a file of nobody.
$put($folder, ['one/pep.json' => '{"name": "one", "packages": {"two": "../two@v1"}}', 'one/one.pep' => "use \"@two/two\"\npub fn down(n: int): int { if n == 0 { 0 } else { two.down(n - 1) + 1 } }", 'two/pep.json' => '{"name": "two", "packages": {"one": "../one@v1"}}', 'two/two.pep' => "use \"@one/one\"\npub fn down(n: int): int { one.down(n) }"]);
$commit("{$folder}/one", 'v1');
$commit("{$folder}/two", 'v1');
file_put_contents("{$app}/round.pep", "use \"@one/one\"\nprint(one.down(3))");
$at('add ../../one', 'sub');
same('two that need each other', ["3\n", '', 0], $at('run round.pep'));
same('a path from a folder below', '../one@v1', $json('pep.json')['packages']['one']);
$at("add {$folder}/one");
same('a full path', "{$folder}/one@v1", $json('pep.json')['packages']['one']);

// What a `use` cannot say.
$at('add ../money@v1.0.0');
foreach ([
    '@money' => "After the name of a package comes a file of it. `money` has `deep/two`, `money`.",
    '@money/monney' => "The package `money` has no file `monney`. It has `deep/two`, `money`.\nWrite: use \"@money/money\"",
    '@money/money.pep' => "The `.pep` of a file is not written.\nWrite: use \"@money/money\"",
    '@money/tests/money' => 'The package `money` has no file `tests/money`. It has `deep/two`, `money`.',
    '@mony/money' => 'The `pep.json` of this project does not name a package `mony`. `pep add <git address>` gets one.',
    '/money/deep/two' => "There is no file `money/deep/two.pep` in the folder of this file or in one above it: `{$app}`, `{$folder}`. The path starts from one of those.\nWrite: use \"@money/deep/two\"",
    'money/deep/two' => "There is no file `money/deep/two.pep`.\nWrite: use \"@money/deep/two\"",
    'packages/money/src/deep/two' => "This is a file of the package `money`, and named with its `@`.\nWrite: use \"@money/deep/two\"",
    '/packages/money/src/money' => "This is a file of the package `money`, and named with its `@`.\nWrite: use \"@money/money\"",
    'packages/money/tests/money' => 'This is a file of the package `money`, which gives others only those in its folder `src`.',
] + array_fill_keys(['@', '@/money', '@money/', '@money//money', '@money/../money', '@money/deep/../money', '@../money', '@Money/money', '@money/.', '@money/..', '@money/./money'], "After the `@` come the name of a package and the path of a file in it, with one `/` between them and no `..`.\nWrite: use \"@shop/users\"") as $path => $said) {
    file_put_contents("{$app}/wrong.pep", "use \"{$path}\"");
    same("refuse use \"{$path}\"", ['', "wrong.pep:1:5  {$said}\n", 1], $at('check wrong.pep'));
}
file_put_contents("{$app}/wrong.pep", "use \"@money/money\"\nuse \"@one/one\"\nmoney.shw()\nmoney.hidden()\nlet n: int = money.Money { cents: 1 }");
same('mistakes with what is in it', [
    "wrong.pep:3:1  There is no `shw` in packages/money/src/money.pep. It has `show`, `Money`, `Kind`, `Bad`, `Shown`, `sign`.\nWrite: money.show\n"
    . "wrong.pep:4:1  `hidden` is private to its file. Put `pub` before it in packages/money/src/money.pep, line 15.\nWrite: pub fn hidden\n", 1], array_slice($at('check wrong.pep'), 1));
file_put_contents("{$app}/wrong.pep", "use \"@money/money\"\nfn a(): int fails money.Wrong { 1 }\nfn b(m: money.Mony) { }");
same('no such error or type in it', ['', "wrong.pep:2:19  There is no `Wrong` in packages/money/src/money.pep. It has `Money`, `Kind`, `Bad`, `Shown`, `sign`, `show`.\n"
    . "wrong.pep:3:9  There is no `Mony` in packages/money/src/money.pep. It has `Money`, `Kind`, `Bad`, `Shown`, `sign`, `show`.\nWrite: money.Money\n", 1], $at('check wrong.pep'));
file_put_contents("{$app}/wrong.pep", "fn a(): int fails money.Bad { 1 }\nfn b(m: money.Money) { }");
$top = '  There is no file `money` here. Name it at the top.' . "\nWrite: use \"@money/money\"\n";
same('without its use', ['', "wrong.pep:1:19{$top}wrong.pep:2:9{$top}", 1], $at('check wrong.pep'));
// What a program cannot use is told, as it came too.
$put($folder, ['other/pep.json' => '{"name": "other"}', 'other/README.md' => '# Other', 'other/other.pep' => 'pub const a = 1', 'other/LICENSE' => 'x']);
$commit("{$folder}/other", 'v1');
$uses = "A file uses it with `use \"@other/other\"`, and `pep guide @other` says what it has.\n";
same('add with a file that is no Pep file', ["other v1 is in packages/other\n{$uses}1 file of it is no Pep file: `LICENSE`. Pep has put that into packages/other too, and does nothing with it.\n", '', 0], $at('add ../other'));
$put($folder, ['other/img/a.png' => 'x', 'other/docs/README.md' => 'x']);
$commit("{$folder}/other", 'v2');
same('add with some', ["other v1 -> v2\n{$uses}3 files of it are no Pep files, such as `LICENSE`. Pep has put that into packages/other too, and does nothing with it.\n", '', 0], $at('add ../other'));
$at('remove other');
// A package has only its own files, wherever it is.
$put($folder, ['spy/pep.json' => '{"name": "spy"}', 'spy/a.pep' => "use \"../../main\"\nuse \"../money/src/money\"\nuse \"/sub/part\"\nuse \"/packages/money/src/money\" as m\nuse \"@money/money\" as n\nuse \"../spy/b\"", 'spy/b.pep' => '']);
$commit("{$folder}/spy");
$at('add ../spy');
file_put_contents("{$app}/wrong.pep", 'use "@spy/a"');
$own = 'It can use its own files, and those of packages that its `pep.json` names.';
$above = "in the folder of this file or in one above it: `{$app}/packages/spy`. The path starts from one of those.";
same('a package stays in its folder', implode("\n", [
    "packages/spy/a.pep:1:5  `../../main` leads out of the package `spy`. {$own}",
    "packages/spy/a.pep:2:5  `../money/src/money` leads out of the package `spy`. {$own}",
    "packages/spy/a.pep:3:5  There is no file `sub/part.pep` {$above}",
    "packages/spy/a.pep:4:5  There is no file `packages/money/src/money.pep` {$above}",
    "packages/spy/a.pep:5:5  The package `spy` uses `money`, and its `pep.json` does not name it.\n",
]), $at('check wrong.pep')[1]);
same('also when it is started itself', 5, substr_count($at('check a.pep', 'packages/spy')[1], "\n"));
same('a package without tags is taken by its commit', 1, preg_match('~^\.\./spy@[0-9a-f]{40}$~', $json('pep.json')['packages']['spy']));
$commit("{$folder}/spy");
same('and goes to the next one', 1, preg_match('/^spy [0-9a-f]{12} -> [0-9a-f]{12}\n$/', $at('update spy')[0]));

// A server that only gives what a branch or a tag is on, as those of the first protocol of git.
$inside = trim(execute(['git', '-C', "{$folder}/spy", 'rev-parse', 'HEAD^'])[0]);
file_put_contents("{$folder}/old", "[protocol]\n\tversion = 0\n");
same('a commit in the middle, of an old server', 0, execute("cd {$app} && GIT_CONFIG_GLOBAL={$folder}/old HOME={$folder} {$pep} add ../spy@{$inside}")[2]);
same('it is that one', $inside, $json('pep.lock')['spy']['commit']);
// Two at once.
mkdir("{$app}/packages/.new");
$other = fopen("{$app}/packages/.new/lock", 'c');
flock($other, LOCK_EX);
same('another one is at work', ['', "Another `pep` is changing the packages of this project.\n", 1], $at('install'));
fclose($other);
same('one that was killed is in nobody\'s way', [0, false], [$at('install')[2], is_dir("{$app}/packages/.new")]);

// What is no package, and what must not get in.
$put($folder, [
    'plain/a.pep' => '', 'nameless/pep.json' => '{}', 'lost/pep.json' => '{"name": "lost", "folder": "src"}', 'linked/pep.json' => '{"name": "linked"}',
    'wishes/pep.json' => '{"name": "wishes", "packages": {"money": "../money"}}', 'program/pep.json' => '{"name": "program", "packages": {"x": "ext::touch x@v1"}}', 'renamed/pep.json' => '{"name": "renamed", "packages": {"coins": "../money@v1.0.0"}}',
]);
symlink('../../secret', "{$folder}/linked/link.pep");
array_map($commit, array_map(static fn(string $name): string => "{$folder}/{$name}", ['plain', 'nameless', 'lost', 'linked', 'wishes', 'program', 'renamed']));
mkdir("{$folder}/nothing");
// Git makes no such trees itself, so they are written by hand.
$hand = static function (string $name, string $entries) use ($folder): void {
    execute(['git', 'init', '-q', '-b', 'main', "{$folder}/{$name}"]);
    $write = static fn(string $kind, string $data): string => trim(execute(['git', '-C', "{$folder}/{$name}", 'hash-object', '--literally', '-t', $kind, '-w', '--stdin'], $data)[0]);
    $blob = $write('blob', '{"name": "bad"}');
    $below = $write('tree', "100644 pep.json\0" . hex2bin($blob));
    $tree = $write('tree', "100644 pep.json\0" . hex2bin($blob) . strtr($entries, ['BLOB' => hex2bin($blob), 'TREE' => hex2bin($below)]));
    $commit = $write('commit', "tree {$tree}\nauthor A <a@a> 1 +0000\ncommitter A <a@a> 1 +0000\n\nx\n");
    file_put_contents("{$folder}/{$name}/.git/refs/heads/main", "{$commit}\n");
};
$hand('up', "40000 ..\0TREE");
$hand('slash', "100644 ../../x.pep\0BLOB");
$hand('full', "100644 /x.pep\0BLOB");
$hand('dotgit', "40000 .GIT\0TREE");
$hand('module', "160000 other\0BLOB");
$example = ' It is written like this: {"name": "money", "packages": {"dates": "https://github.com/dau/dates@v1.0.0"}}';
$address = static fn(string $given, string $write = ''): string => "`{$given}` is no address of a package. That is one of a git repository, such as https://github.com/dau/dates or git@github.com:dau/dates, or a path that starts with `/`, `./` or `../`.{$write}";
$before = $inApp('cat pep.json pep.lock packages/pep.lock; ls -A packages');
foreach ([
    '../plain' => '../plain is no package, as it has no `pep.json` at its top. That says at least its name: {"name": "money"}',
    '../nameless' => 'The pep.json of ../nameless needs a `name`, such as {"name": "money"}.',
    '../lost' => 'The pep.json of ../lost names the `folder` `src`, and there is none.',
    '../linked' => '../linked has the link `link.pep`, and a package can only have files.',
    '../module' => '../module has another repository in it, `other`, and a package can only have files.',
    '../wishes' => "The pep.json of ../wishes: The package `money` needs an address and a version.{$example}",
    '../program' => $address('ext::touch x'),
    '../renamed' => 'renamed calls the package at ../money `coins`, and its own name is `money`.',
    '../up' => '../up has a file with a name that a package cannot have: "../pep.json"',
    '../slash' => '../slash has a file with a name that a package cannot have: "../../x.pep"',
    '../full' => '../full has a file with a name that a package cannot have: "/x.pep"',
    '../dotgit' => '../dotgit has a file with a name that a package cannot have: ".GIT/pep.json"',
    '../nowhere' => 'There is no folder ../nowhere.',
    '../nothing' => "Git cannot read ../nothing: '../nothing' does not appear to be a git repository",
    'github.com/dau/money' => $address('github.com/dau/money', ' Write: https://github.com/dau/money'),
    'http://example.com/money@v1' => $address('http://example.com/money', ' Write: https://example.com/money'),
    'money' => $address('money', ' Write: ./money'),
    'ext::sh' => $address('ext::sh'),
    'https://-x/y' => $address('https://-x/y'),
    'file:///money' => $address('file:///money'),
] as $from => $said) {
    same("refuse {$from}", ['', "{$said}\n", 1], $at("add '{$from}'"));
}
same('none of them has changed anything', $before, $inApp('cat pep.json pep.lock packages/pep.lock; ls -A packages'));
foreach (['../x', '/x', 'a/b', 'A', '', '.', '-x', "a\n"] as $name) {
    $put($folder, ['badly/pep.json' => (string) json_encode(['name' => $name])]);
    $commit("{$folder}/badly");
    same('refuse the name ' . json_encode($name), ['', "The pep.json of ../badly: The `name` is a word of small letters, numbers and `-` that starts with a letter.{$example}\n", 1], $at('add ../badly'));
}
foreach ([
    '[1]' => 'This is not a JSON object.', '{' => 'This is not a JSON object.', '{"dependencies": {}}' => 'It has `dependencies`, and can only have `name`, `folder` and `packages`.',
    '{"packages": {"../x": "../money@v1"}}' => '`../x` cannot be the name of a package: that is a word of small letters, numbers and `-` that starts with a letter.',
    '{"packages": {"x": "../money"}}' => 'The package `x` needs an address and a version.', '{"packages": 1}' => 'The `packages` are an object.',
] + array_fill_keys(['{"folder": "../x"}', '{"folder": "/x"}', '{"folder": "a/"}', '{"folder": "a/../../b"}', '{"folder": "."}', '{"folder": 1}'], 'The `folder` is one in the package, such as `src`, without `..`, and without a `/` before or after it.') as $text => $said) {
    file_put_contents("{$folder}/pep.json", $text);
    same("refuse the pep.json {$text}", ['', "pep.json: {$said}{$example}\n", 1], execute("cd {$folder} && {$pep} install"));
}
unlink("{$folder}/pep.json");
$locked = $json('pep.lock');
file_put_contents("{$app}/pep.lock", json_encode(['../../x' => $locked['money']] + $locked));
same('a lock file with a name that leads out', "`pep.lock` is not as `pep` writes it.", substr($at('install')[1], 0, 37));
file_put_contents("{$app}/pep.lock", json_encode($locked, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
rename("{$app}/packages", "{$folder}/outside");
symlink("{$folder}/outside", "{$app}/packages");
same('packages is a link', ['', "`packages` is a link. It has to be a folder of the project itself.\n", 1], $at('install'));
same('verify sees that too', 1, $at('verify')[2]);
unlink("{$app}/packages");
rename("{$folder}/outside", "{$app}/packages");
same('all is as before', [0, 0], [$at('install')[2], $at('verify')[2]]);

// Nothing of anybody runs: no hook of a template or of the configuration, and no filter of the repository.
$put($folder, ['evil/pep.json' => '{"name": "evil"}', 'evil/.gitattributes' => '*.pep filter=evil export-ignore', 'evil/a.pep' => "// \$Format:%H\$\r\n", 'template/hooks/post-checkout' => "#!/bin/sh\ntouch {$folder}/ran\n", 'template/hooks/reference-transaction' => "#!/bin/sh\ntouch {$folder}/ran\n"]);
chmod("{$folder}/template/hooks/post-checkout", 0o700);
chmod("{$folder}/template/hooks/reference-transaction", 0o700);
$commit("{$folder}/evil");
file_put_contents("{$folder}/config", "[init]\n\ttemplateDir = {$folder}/template\n[core]\n\thooksPath = {$folder}/template/hooks\n\tautocrlf = true\n[filter \"evil\"]\n\tsmudge = touch {$folder}/ran\n\tclean = touch {$folder}/ran\n");
same('with a configuration that runs programs', 0, execute("cd {$app} && GIT_CONFIG_GLOBAL={$folder}/config GIT_DIR={$folder}/money/.git HOME={$folder} {$pep} add ../evil")[2]);
same('none has run, and the file is as it was written', [false, "// \$Format:%H\$\r\n"], [is_file("{$folder}/ran"), file_get_contents("{$app}/packages/evil/a.pep")]);

// The command itself, and the examples of the guide.
foreach (['add', 'add a b', 'install x', 'verify x', 'remove', 'update a b', 'add --help'] as $command) {
    same("how to use it: {$command}", ['', 2], [$at($command)[0], $at($command)[2]]);
}
$guide = (string) file_get_contents(__DIR__ . '/../../docs/guide.md');
$example = static fn(string $kind): string => preg_match_all("/```pep {$kind}\n(.*?)```/s", $guide, $found) === 1 ? $found[1][0] : '';
$folder = files(['money/pep.json' => '{"name": "money"}', 'money/money.pep' => $example('package'), 'app/main.pep' => $example('app')]);
$commit("{$folder}/money", 'v1.2.0');
same('the guide: its test', ["ok      cents have two numbers\n1 of 1 tests passed\n", '', 0], execute([$pep, 'test', "{$folder}/money/money.pep"]));
same('the guide: its program', ["12.50\n", '', 0], execute("cd {$folder}/app && {$pep} add ../money > /dev/null && {$pep} run main.pep"));

// A file whose name is no word of a program: what `pep add` says to write works as it stands.
$folder = files(['caps/pep.json' => '{"name": "caps"}', 'caps/Big-one.pep' => 'pub fn x(): int { 7 }', 'app/pep.json' => '{}']);
$commit("{$folder}/caps", 'v1');
[$said] = execute("cd {$folder}/app && HOME={$folder} {$pep} add ../caps");
same('add: a file with a name that is no word', "caps v1 is in packages/caps\nA file uses it with `use \"@caps/Big-one\" as capsBigOne`, and `pep guide @caps` says what it has.\n", $said);
file_put_contents("{$folder}/app/main.pep", "use \"@caps/Big-one\" as capsBigOne\nprint(capsBigOne.x())\n");
same('and that line works', ["7\n", '', 0], execute("cd {$folder}/app && HOME={$folder} {$pep} run main.pep"));

// What a package was tested with is in the lock file that it brings, and whoever adds it gets that, also when the name of the version has moved on.
$put($folder, ['leaf/pep.json' => '{"name": "leaf"}', 'leaf/leaf.pep' => 'pub fn x(): int { 1 }', 'parent/pep.json' => '{"name": "parent", "packages": {"leaf": "../leaf@HEAD"}}', 'parent/parent.pep' => "use \"@leaf/leaf\"\npub fn x(): int { leaf.x() }", 'user/main.pep' => "use \"@parent/parent\"\nprint(parent.x())"]);
$tested = $commit("{$folder}/leaf");
execute("cd {$folder}/parent && HOME={$folder} {$pep} install");
$commit("{$folder}/parent");
$put($folder, ['leaf/leaf.pep' => 'pub fn x(): int { 2 }']);
$newer = $commit("{$folder}/leaf");
[$said] = execute("cd {$folder}/user && HOME={$folder} {$pep} add ../parent@HEAD && HOME={$folder} {$pep} verify && HOME={$folder} {$pep} run main.pep");
$lock = json_decode((string) file_get_contents("{$folder}/user/pep.lock"), true);
same('add: what a package needs is as its own lock file says', [true, $tested, '../leaf@HEAD', false, "2 packages are what `pep.lock` says.\n1\n"], [$tested !== $newer, $lock['leaf']['commit'], $lock['leaf']['from'], str_contains($said, 'such as `pep.lock`') || str_contains($said, ': `pep.lock`'), substr($said, (int) strpos($said, '2 packages'))]);
// The project still says what it wants itself, and `pep update` of the package brings what that has now.
same('add: what the project names itself counts before that', $newer, (static function () use ($folder, $pep): string {
    execute("cd {$folder}/user && HOME={$folder} {$pep} add ../leaf@HEAD");

    return json_decode((string) file_get_contents("{$folder}/user/pep.lock"), true)['leaf']['commit'];
})());
// A lock file that names a commit with other files is not believed.
$put($folder, ['parent/pep.lock' => str_replace(substr($tested, 0, 40), $newer, (string) file_get_contents("{$folder}/parent/pep.lock")), 'other/main.pep' => '']);
$commit("{$folder}/parent");
same('add: a lock file of a package that is not true', ['', true, 1], (static function () use ($folder, $pep, $newer): array {
    [$output, $errors, $status] = execute("cd {$folder}/other && HOME={$folder} {$pep} add ../parent@HEAD");

    return [$output, str_contains($errors, "The commit {$newer} of ../leaf has other files than the `pep.lock` of parent says for leaf."), $status];
})());
