<?php

declare(strict_types=1);

// Modes of files, when one was changed, and one that is replaced whole.

require __DIR__ . '/../support.php';

$pep = (string) realpath(__DIR__ . '/../../bin/pep');
mkdir("{$directory}/modes");
file_put_contents("{$directory}/modes/old", 'old and long');
file_put_contents("{$directory}/modes/linked", 'far');
symlink("{$directory}/modes/linked", "{$directory}/modes/link");
symlink("{$directory}/modes/nowhere", "{$directory}/modes/dead");
mkdir("{$directory}/modes/closed");
file_put_contents("{$directory}/modes/closed/x", 'x');
chmod("{$directory}/modes/closed", 0o500);
modes('modes of files', strtr(<<<'PEP'
    fn say(path: string) { file.replace(path, "new") catch { file.Problem { path: at, problem } -> print(at.replace("DIR/", "") + ": " + problem) } }
    for i in 0..3 {
        file.write("DIR/old", "old and long")?
        file.setMode("DIR/old", "640")?
        print(file.mode("DIR/old")?)
        file.write("DIR/old", "new")?
        print(file.mode("DIR/old")? + file.read("DIR/old")?)
        file.replace("DIR/old", "newer {i}")?
        print(file.mode("DIR/old")? + file.read("DIR/old")?)
        file.write("DIR/old", "n", "0600")?
        print(file.mode("DIR/old")? + file.read("DIR/old")?)
        file.write("DIR/secret", "s", "600")?
        print(file.mode("DIR/secret")? + file.read("DIR/secret")?)
        file.replace("DIR/secret", "t{i}", "444")?
        print(file.mode("DIR/secret")? + file.read("DIR/secret")?)
        file.replace("DIR/public", "p")?
        file.write("DIR/plain", "p")?
        print(file.mode("DIR/public")? == file.mode("DIR/plain")?)
        for name in ["secret", "public", "plain"] { file.delete("DIR/" + name)? }
        file.replace("DIR/link", "through {i}")?
        print("{file.isLink("DIR/link")} " + file.read("DIR/linked")?)
    }
    print((time.now() - file.changed("DIR/old")?).abs() < 60)
    say("DIR/closed")
    say("DIR/closed/x")
    say("DIR/none/x")
    say("/proc/x")
    print(file.list("DIR")?.join(" "))
    print(file.list("DIR/closed")?.join(" "))
    print(file.changed("DIR/none") catch { file.Problem { problem } -> problem.len })
    print(file.mode("DIR/none") catch { file.Problem { problem } -> problem })
    file.setMode("DIR/none", "600") catch { file.Problem { problem } -> print(problem) }
    file.setMode("DIR/closed", "4755")?
    print(file.mode("DIR/closed")?)
    file.setMode("DIR/closed", "500")?
    PEP, ['DIR' => "{$directory}/modes"]), implode('', array_map(static fn(int $i): string => "640\n640new\n640newer {$i}\n600n\n600s\n444t{$i}\ntrue\ntrue through {$i}\n", [0, 1, 2]))
    . "true\nclosed: it is a directory\nclosed/x: this program may not do that\nnone/x: there is no such file\n/proc/x: there is no such file\nclosed dead link linked old\nx\n21\nthere is no such file\nthere is no such file\n4755\n");
chmod("{$directory}/modes/closed", 0o700);
touch("{$directory}/modes/old", 1_000_000_000);
same('when a file was changed', ["1000000000\n", '', 0], program("print(file.changed(\"{$directory}/modes/old\")?)"));
same('a link that leads nowhere', ["false new\n", '', 0], program("file.replace(\"{$directory}/modes/dead\", \"new\")?\nprint(\"{file.isLink(\"{$directory}/modes/dead\")} \" + file.read(\"{$directory}/modes/dead\")?)"));
foreach (['rw', '60', '-600', '680', '06000', ''] as $mode) {
    same("no mode: {$mode}", ['', "test.pep:1:1  `{$mode}` is no mode of a file. Write it like \"600\", which only the owner can read and write, or \"644\", which all can read.\n", 1], program("file.setMode(\"x\", \"{$mode}\")?"));
}
// A disk that is full leaves the old one, and nothing beside it. A small limit for the size of a file stands in for that.
file_put_contents("{$directory}/full.pep", "file.replace(\"{$directory}/modes/old\", \"x\".repeat(300000)) catch { file.Problem { problem } -> print(problem) }\nprint(file.read(\"{$directory}/modes/old\")?)");
execute([$pep, 'build', "{$directory}/full.pep"]);
same('a file that has no room', ["the file is larger than it may be\nn\n", '', 0], execute(['sh', '-c', "trap '' XFSZ; ulimit -f 100; {$directory}/full"]));
same('leaves nothing behind', ['.', '..', 'closed', 'dead', 'link', 'linked', 'old'], scandir("{$directory}/modes"));

// Who reads while it is replaced again and again gets all of one text or of another.
file_put_contents("{$directory}/whole", str_repeat('0', 100_000));
file_put_contents("{$directory}/reads.pep", <<<PEP
    if program.args().len > 0 {
        for i in 0..2000 { file.replace("{$directory}/whole", "{i % 10}".repeat(100000 + i))? }
        program.exit(0)
    }
    for i in 0..2000 {
        let text = file.read("{$directory}/whole")?
        if text.len < 100000 || text != text.slice(0, 1).repeat(text.len) { print("a half: {text.len}") }
    }
    print("done")
    PEP);
execute([$pep, 'build', "{$directory}/reads.pep"]);
same('nobody reads a half', ["done\n", '', 0], execute(['sh', '-c', "{$directory}/reads write & {$directory}/reads; wait"]));
