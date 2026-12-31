<?php

declare(strict_types=1);

// file.embedded: what is in a file of the project, read when the program is built.

require __DIR__ . '/../support.php';

$pep = (string) realpath(__DIR__ . '/../../bin/pep');
$bytes = implode('', array_map(chr(...), range(0, 255))) . str_repeat("\xff\x00{x}\"\\\n", 20_000);
$folder = files([
    'app/pep.json' => '{"packages": {"pages": "../pages@HEAD"}}',
    'app/main.pep' => <<<'PEP'
        use "sub/part"
        use "@pages/pages"
        fn page(): string { file.embedded("pages/hello.html") }
        print(page())
        print(part.page())
        print(pages.page())
        let all = file.embedded("bytes.bin")
        print("{all.len} {crypto.sha256(all)} {all.slice(1, 4).bytes()[2]} {all.slice(65, 68)}")
        print(file.embedded("empty.txt").len)
        PEP,
    'app/sub/part.pep' => 'pub fn page(): string { file.embedded("../pages/hello.html").trim() + file.embedded("own.txt") }',
    'app/sub/own.txt' => ' of sub',
    'app/pages/hello.html' => "<h1>Hi {name}</h1> \"quoted\" \\ back\n",
    'app/bytes.bin' => $bytes,
    'app/empty.txt' => '',
    'app/secret.txt' => 'of the app',
    // A package takes along its own files, and none of the project that uses it.
    'pages/pep.json' => '{"name": "pages"}',
    'pages/pages.pep' => 'pub fn page(): string { file.embedded("pages/of-package.html") }',
    'pages/pages/of-package.html' => 'of the package',
    'outside.txt' => 'outside',
]);
$git = ['git', '-C', "{$folder}/pages", '-c', 'user.name=Test', '-c', 'user.email=test@example.com', '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath=/dev/null'];
execute(['git', 'init', '-q', '-b', 'main', "{$folder}/pages"]);
execute([...$git, 'add', '-A']);
execute([...$git, 'commit', '-q', '-m', 'first']);
$at = static fn(string $command, string $where = 'app'): array => execute("cd {$folder}/{$where} && HOME={$folder} {$pep} {$command}");
$at('install');
$expected = "<h1>Hi {name}</h1> \"quoted\" \\ back\n\n<h1>Hi {name}</h1> \"quoted\" \\ back of sub\nof the package\n" . strlen($bytes) . ' ' . hash('sha256', $bytes) . " 3 ABC\n0\n";
same('embedded: files of the project, of a folder below and of a package', [$expected, '', 0], $at('build main.pep -o main && ./main'));
// The program has them in itself: it runs where none of them are.
rename("{$folder}/app/main", "{$folder}/alone");
same('embedded: the program alone', [$expected, '', 0], execute("cd / && {$folder}/alone"));
same('embedded: from another folder', [$expected, '', 0], execute("cd / && HOME={$folder} {$pep} run {$folder}/app/main.pep"));
// What is in the file when the program is built counts.
file_put_contents("{$folder}/app/empty.txt", 'now');
same('embedded: a file that has changed', "3\n", substr($at('run main.pep')[0], -2));

symlink("{$folder}/outside.txt", "{$folder}/app/link.txt");
mkdir("{$folder}/app/folder");
foreach ([
    'a path that is worked out' => ["let p = \"empty.txt\"\nprint(file.embedded(p))", "2:7  The path of `file.embedded` is one text that is written out, as the file is read when the program is built. `file.read` reads one whose path is known only when the program runs.\nWrite: file.embedded(\"page.html\")\n"],
    'two values' => ['print(file.embedded("empty.txt", 1))', "1:7  The path of `file.embedded` is one text that is written out, as the file is read when the program is built. `file.read` reads one whose path is known only when the program runs.\nWrite: file.embedded(\"page.html\")\n"],
    'no such file' => ['print(file.embedded("none.txt"))', "1:7  There is no file `none.txt` in {$folder}/app. `file.embedded` reads it when the program is built, from the folder of the file that names it.\n"],
    'a folder' => ['print(file.embedded("folder"))', "1:7  There is no file `folder` in {$folder}/app. `file.embedded` reads it when the program is built, from the folder of the file that names it.\n"],
    'outside of the project' => ['print(file.embedded("../outside.txt"))', "1:7  `../outside.txt` is outside of the project, which is in {$folder}/app. A program takes along only files from in there.\n"],
    'a link that leads outside' => ['print(file.embedded("link.txt"))', "1:7  `link.txt` is outside of the project, which is in {$folder}/app. A program takes along only files from in there.\n"],
    'a full path' => ['print(file.embedded("/etc/hostname"))', "1:7  `file.embedded` takes the path of a file from the folder of this one, such as `page.html` or `../pages/page.html`, and not `/etc/hostname`.\nWrite: file.embedded(\"page.html\")\n"],
    'no path' => ['print(file.embedded(""))', "1:7  `file.embedded` takes the path of a file from the folder of this one, such as `page.html` or `../pages/page.html`.\nWrite: file.embedded(\"page.html\")\n"],
] as $name => [$source, $problem]) {
    file_put_contents("{$folder}/app/wrong.pep", $source);
    same("embedded: {$name}", ['', "wrong.pep:{$problem}", 1], $at('check wrong.pep'));
}
// A package cannot take along what is the project's.
file_put_contents("{$folder}/app/packages/pages/sly.pep", 'pub fn secret(): string { file.embedded("../../secret.txt") }');
file_put_contents("{$folder}/app/wrong.pep", "use \"@pages/sly\"\nprint(sly.secret())");
[, $errors, $status] = $at('check wrong.pep');
same('embedded: a package that reaches for a file of the project', [true, 1], [str_contains($errors, "`../../secret.txt` is outside of the package `pages`, which is in {$folder}/app/packages/pages."), $status]);
// Handed on as a function, nobody could say which file.
file_put_contents("{$folder}/app/wrong.pep", "let read = file.embedded\nprint(read(\"empty.txt\"))");
[$output, $errors, $status] = $at('run wrong.pep');
same('embedded: as a value', ['', true, true], [$output, str_contains($errors, '`file.embedded` is called with the path written out'), $status !== 0]);
// Too large for it.
$large = fopen("{$folder}/app/large.bin", 'w');
ftruncate($large, 16_777_217);
fclose($large);
file_put_contents("{$folder}/app/wrong.pep", 'print(file.embedded("large.bin").len)');
same('embedded: more than 16 MB', ['', "wrong.pep:1:7  `large.bin` has 16777217 bytes, and a file that a program takes along can have 16 MB. Read a larger one with `file.read` when the program runs.\n", 1], $at('check wrong.pep'));

// The example of the guide, with its file.
preg_match('/^```pep page\n(.*?)^```$/ms', (string) file_get_contents(__DIR__ . '/../../docs/guide.md'), $found);
file_put_contents("{$folder}/app/guide.pep", $found[1] ?? '');
same('embedded: the example of the guide', [strlen("<h1>Hi {name}</h1> \"quoted\" \\ back\n") . "\n", '', 0], $at('run guide.pep'));
