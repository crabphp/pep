<?php

declare(strict_types=1);

// An answer over TLS that is read in attempts with a time limit, which runs out in the middle of records: tests/client.php has the servers.

$program = build(<<<'PEP'
    fn whole(url: string, trust: string, seconds: float): string {
        let answer = http.open(http.Call { url, trust }) catch { http.Failed { problem } -> return problem }
        let mut text = ""
        let mut late = 0
        while true {
            match async.attempt(fn() { http.read(answer) catch { http.Failed { problem } -> return "({problem})" } }, seconds) {
                Done { value } -> text += value ?? break
                Mistake { message, cause } -> { if cause != async.Cause.TimeOver { return message }
                    late += 1 }
            }
        }
        "{late > 2} {text}"
    }
    let args = program.args()
    for url in args.slice(1) {
        for seconds in [0.002, 0.003, 0.0071] { print(whole(url, args[0], seconds)) }
    }
    PEP, 'limits.pep');
foreach (['new keys', 'new keys for both', 'filling and nothing'] as $how) {
    $process = proc_open(['timeout', '60', $program, $trust, "https://localhost:{$ports["in parts: {$how}"]}/"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $lines = explode("\n", trim((string) stream_get_contents($pipes[1])));
    $errors = stream_get_contents($pipes[2]);
    $body = substr($answer, (int) strpos($answer, "\r\n\r\n") + 4);
    same("a limit in the middle of what TLS sends, {$how}", [array_fill(0, 3, "true {$body}"), '', 0], [$lines, $errors, proc_close($process)]);
}
