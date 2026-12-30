<?php

declare(strict_types=1);

// Files and standard input line by line: file.open, file.line, file.close and program.line.

require __DIR__ . '/../support.php';

$pep = (string) realpath(__DIR__ . '/../../bin/pep');
/** Compiles a program once, to run it with many inputs. */
$build = static function (string $source) use ($pep): string {
    $folder = files(['a.pep' => $source]);
    same('builds', ['', '', 0], execute([$pep, 'build', "{$folder}/a.pep"]));

    return "{$folder}/a";
};

// The same lines as `lines()` gives of all of it, and as PHP finds them.
$program = $build(<<<'PEP'
    let path = program.args()[0]
    let all = file.read(path)?.lines()
    let reader = file.open(path)?
    let mut count = 0
    while true {
        let line = file.line(reader) ?? break
        if line != all[count] { print("line {count} differs") }
        let other = program.line() ?? "nothing"
        if line != other { print("line {count} of the input differs") }
        count += 1
    }
    print("{count == all.len} {file.line(reader) == none} {program.line() == none} {program.input().len}")
    print(crypto.sha256(all.join("|")))
    PEP);
$texts = ['', "\n", "\r\n", "\r", "a", "a\n", "a\r\n", "a\r", "a\n\nb", "a\r\r\nb\n\r", "\0\xFF\n\xFE", str_repeat("x", 65_535) . "\ny", str_repeat("x", 65_536) . "\ny", str_repeat("x", 65_535) . "\r\ny", str_repeat("x", 65_534) . "\r\ny\n", str_repeat("long", 300_000) . "\nshort\n" . str_repeat('z', 200_000)];
for ($i = 0; $i < 40; $i++) {
    $text = '';
    for ($j = mt_rand(0, 60); $j > 0; $j--) {
        $text .= substr(str_repeat(random_bytes_of_seed(97), 1500), 0, [mt_rand(0, 5), mt_rand(0, 200), mt_rand(0, 140_000)][mt_rand(0, 20) === 0 ? 2 : mt_rand(0, 1)]) . ["\n", "\r\n", "\n\n"][mt_rand(0, 2)];
    }
    $texts[] = $text . ['', 'end'][mt_rand(0, 1)];
}
function random_bytes_of_seed(int $count): string
{
    return implode(array_map(static fn(): string => chr(mt_rand(0, 255)), range(1, $count)));
}
foreach ($texts as $number => $text) {
    file_put_contents("{$directory}/text", $text);
    $lines = $text === '' ? [] : preg_split('/\r?\n/', str_ends_with($text, "\n") ? substr($text, 0, -1) : $text);
    if (str_ends_with($text, "\r\n")) {
        $lines[count($lines) - 1] = substr(end($lines), 0, -1);
    }
    same("text {$number}", ["true true true 0\n" . hash('sha256', implode('|', $lines)) . "\n", '', 0], execute([$program, "{$directory}/text"], $text));
}

// Several at once, closed early, closed twice, and closed ones that Linux has used the number of again.
file_put_contents("{$directory}/abc", "a\nb\nc\n");
modes('readers', strtr(<<<'PEP'
    let one = file.open("DIR/abc")?
    let two = file.open("DIR/abc")?
    let mut kept: list<string> = []
    kept.push(file.line(one) ?? "-")
    kept.push(file.line(one) ?? "-")
    kept.push(file.line(two) ?? "-")
    file.close(one)
    file.close(one)
    let three = file.open("DIR/abc")?
    kept.push(file.line(one) ?? "closed")
    kept.push(file.line(three) ?? "-")
    kept.push(file.line(two) ?? "-")
    kept.push(file.line(file.Reader { id: 5 }) ?? "none such")
    kept.push(file.line(file.Reader { id: -1 }) ?? "none such")
    print(kept.join(" "))
    let mut last = ""
    for i in 0..3000 {
        let reader = file.open("DIR/abc")?
        while true { last = file.line(reader) ?? break }
    }
    print(last)
    print((file.open("DIR") catch { file.Problem { problem } -> { print(problem)
        program.exit(0) } }).id)
    PEP, ['DIR' => $directory]), "a b a closed a b none such none such\nc\nit is a directory\n");
same('no such file', ['', "test.pep:1:29  file.Problem { path: nothing, problem: there is no such file }\n", 1], program('let a = file.open("nothing")?'));
same('without standard input', ["a\nb\nc\n", '', 0], execute(['sh', '-c', 'exec "$0" <&-', $build("let r = file.open(\"{$directory}/abc\")?\nwhile true { print(file.line(r) ?? break) }")]));
same('too many', ["too many files are open. Close each with `file.close`\n", '', 0], execute(['sh', '-c', 'ulimit -n 20; exec "$0"', $build("for i in 0..50 { let r = file.open(\"/dev/null\") catch { file.Problem { problem } -> { print(problem)\n program.exit(0) } } }")]));

// The rest of standard input after some lines, and a question that is there before the answer.
$program = $build("print(\"Name?\")\nlet name = program.line() ?? \"nobody\"\nprint(\"Hello {name}\")\nlet rest = program.input()\nprint(\"{rest.len} {rest.slice(-3)}\")\nprint(program.line() == none)");
same('the rest', ["Name?\nHello Dau\n200003 end\ntrue\n", '', 0], execute([$program], "Dau\n" . str_repeat('x', 200_000) . 'end'));
$process = proc_open([$program], [['pipe', 'r'], ['pipe', 'w']], $pipes);
stream_set_timeout($pipes[1], 10);
same('asks first', "Name?\n", fgets($pipes[1]));
fwrite($pipes[0], "Bang\n");
fclose($pipes[0]);
same('and then answers', "Hello Bang\n0 \ntrue\n", stream_get_contents($pipes[1]));
proc_close($process);

// Whoever started the program may have told Linux that reading never waits. That is not the end of what comes in.
foreach (['program.line() ?? "nothing"', 'program.input()'] as $read) {
    $streams = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    stream_set_blocking($streams[0], false);
    $process = proc_open(['timeout', '10', $build("print({$read})")], [$streams[0], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    fclose($streams[0]);
    usleep(100_000);
    fwrite($streams[1], 'late');
    // Not only closed, as the program has this end too.
    stream_socket_shutdown($streams[1], STREAM_SHUT_WR);
    same("{$read} waits", ["late\n", '', 0], [stream_get_contents($pipes[1]), stream_get_contents($pipes[2]), proc_close($process)]);
}

// The memory does not grow with the file: 30 MB with room for less than a tenth of that.
$handle = fopen("{$directory}/large", 'w');
for ($i = 0; $i < 300; $i++) {
    fwrite($handle, str_repeat(str_repeat('l', 99) . "\n", 1000));
}
fclose($handle);
$program = $build("let reader = file.open(program.args()[0])?\nlet mut count = 0\nwhile true {\n let line = file.line(reader) ?? break\n count += line.len\n}\nprint(count)\nlet about = file.read(\"/proc/self/status\")?.lines().find(fn(line) { line.startsWith(\"VmHWM:\") }) ?? \"\"\nprint((about.replace(\"VmHWM:\", \"\").replace(\"kB\", \"\").trim().toInt() ?? 1000000))");
$guest = 0;
[$printed, $errors, $status] = execute([$program, "{$directory}/large"], guest: $guest);
[$size, $memory] = explode("\n", $printed) + ['', ''];
same('a large file in little memory', ['29700000', true, '', 0], [$size, ($guest ?: (int) $memory) > 0 && ($guest ?: (int) $memory) < 3000, $errors, $status]);
