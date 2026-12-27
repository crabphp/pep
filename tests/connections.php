<?php

declare(strict_types=1);

// The third part of http.php, which starts it: the order of answers, how connections are shared, and what a worker
// keeps after a peak.

/** A connection for which Linux keeps little on both sides: the small packets that it asks for make the server's side small too. */
function narrow(int $port): Socket
{
    $socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
    socket_set_option($socket, SOL_SOCKET, SO_RCVBUF, 4096);
    // TCP_MAXSEG
    socket_set_option($socket, SOL_TCP, 2, 536);
    socket_set_option($socket, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 5, 'usec' => 0]);
    socket_connect($socket, '127.0.0.1', $port);

    return $socket;
}

/** Reads up to so many bytes, or less when nothing more comes. */
function take(Socket $socket, int $length): string
{
    $all = '';
    while (strlen($all) < $length && ($more = @socket_read($socket, min(65536, $length - strlen($all)))) !== false && $more !== '') {
        $all .= $more;
    }

    return $all;
}

/** @return list<array{int, string}> The status and the body of each answer, and what is no answer as the status 0. */
function answers(string $bytes): array
{
    $all = [];
    $at = 0;
    while ($at < strlen($bytes)) {
        if (preg_match('~\GHTTP/1\.1 (\d+) [^\r]*\r\n(?:[^\r]+\r\n)*?(?:Content-Length: (\d+)\r\n(?:[^\r]+\r\n)*)?\r\n~', $bytes, $found, 0, $at) !== 1) {
            $all[] = [0, substr($bytes, $at, 60)];
            break;
        }
        $at += strlen($found[0]);
        $all[] = [(int) $found[1], substr($bytes, $at, (int) ($found[2] ?? 0))];
        $at += (int) ($found[2] ?? 0);
    }

    return $all;
}

/** What to compare: a hash is another one each time, and a long body is shown by its length and its sum. */
$short = static fn(array $answers): array => array_map(static fn(array $answer): string => $answer[0] . ' '
    . (preg_match('/^\$2y\$12\$.{53}$/', $answer[1]) === 1 ? 'hash' : (strlen($answer[1]) > 200 ? strlen($answer[1]) . ' ' . md5($answer[1]) : $answer[1])), $answers);
$letters = "0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ-\n";
$bigOf = static fn(int $lines): string => '200 ' . $lines * 64 . ' ' . md5(str_repeat($letters, $lines));
$seen = static fn(string $path): string => '200 ' . json_encode(['method' => 'GET', 'path' => $path, 'query' => '', 'agent' => null, 'missing' => null, 'length' => 0, 'body' => ''], JSON_UNESCAPED_SLASHES);
$close = "Connection: close\r\n";

[$port, $process] = $start('', "{$directory}/order");

// The first answer does not fit into what Linux keeps, and the last request waits for its turn meanwhile. Whether the
// client reads nothing before that is done, or some of it: all answers come whole and in order.
foreach (['nothing' => 0, 'some' => 100_000] as $name => $first) {
    $socket = narrow($port);
    socket_write($socket, $get('/big?14000') . $get('/hash?1') . $get('/after') . $get('/hash?2', $close));
    $read = take($socket, $first);
    usleep(1_200_000);
    same("answers in order when the client reads {$name} at first", [$bigOf(14000), '200 hash', $seen('/after'), '200 hash'], $short(answers($read . take($socket, 10_000_000))));
}
$socket = narrow($port);
socket_write($socket, $get('/big?14000') . $get('/hash?1') . "nonsense\r\n\r\n");
usleep(700_000);
same('a refusal comes after them', [$bigOf(14000), '200 hash', '400 Bad Request' . "\n"], $short(answers(take($socket, 10_000_000))));
$socket = narrow($port);
socket_write($socket, $get('/big?14000') . "POST /echo HTTP/1.1\r\nHost: x\r\nContent-Length: 3\r\nExpect: 100-continue\r\n{$close}\r\n");
usleep(100_000);
$read = take($socket, 14000 * 64 + 1);
while (!str_ends_with($read, " 100 Continue\r\n\r\n") && ($more = take($socket, 1)) !== '') {
    $read .= $more;
}
socket_write($socket, 'abc');
same('and so does the go for the next one, once', [$bigOf(14000), '100 ', '200 abc'], $short(answers($read . take($socket, 10_000))));
// What comes after the last request is not read. Closing then would lose what is still on its way.
$socket = narrow($port);
socket_write($socket, $get('/big?14000', $close));
usleep(100_000);
socket_set_nonblock($socket);
@socket_write($socket, str_repeat('more', 1000));
socket_set_block($socket);
same('the last answer comes whole when the client has sent more', [$bigOf(14000)], $short(answers(take($socket, 10_000_000))));

// Any mix, from clients that read as they like.
mt_srand($seed = random_int(1, 1_000_000));
$clients = [];
for ($i = 0; $i < 24; $i++) {
    $text = '';
    $wanted = [];
    for ($j = mt_rand(2, 9); $j > 0; $j--) {
        [$target, $wanted[]] = match (mt_rand(0, 3)) {
            0 => ['/turns', '200 turned'],
            1 => ['/big?' . $lines = mt_rand(1000, 16_000), $bigOf($lines)],
            2 => ['/big?' . $lines = mt_rand(1000, 5_000), $bigOf($lines)],
            3 => ["/{$i}", $seen("/{$i}")],
        };
        $text .= $get($target, $j === 1 ? $close : '');
    }
    $clients[$i] = [narrow($port), $wanted, ''];
    socket_write($clients[$i][0], $text);
}
for ($open = $clients; $open !== [];) {
    $i = array_rand($open);
    $more = @socket_read($clients[$i][0], mt_rand(1, 100_000));
    if ($more === false || $more === '') {
        unset($open[$i]);
        same("any mix of answers (seed {$seed}, client {$i})", $clients[$i][1], $short(answers($clients[$i][2])));
    } else {
        $clients[$i][2] .= $more;
    }
    if (mt_rand(0, 20) === 0) {
        usleep(mt_rand(0, 3_000));
    }
}
$clients = [];

// Stopping while an answer is on its way waits for that, and for nothing more.
$socket = narrow($port);
socket_write($socket, $get('/big?14000'));
usleep(200_000);
proc_terminate($process);
usleep(100_000);
same('the rest of an answer comes while the server stops', [$bigOf(14000)], $short(answers(take($socket, 10_000_000))));
for ($try = 0; $try < 150 && ($now = proc_get_status($process))['running']; $try++) {
    usleep(20_000);
}
same('and then it ends', false, $now['running']);
proc_terminate($process, SIGKILL);
proc_close($process);

// Connections are shared evenly between the workers, one after the other as well as many at once.
[$port, $process] = $start('', "{$directory}/shared");
$workersOf = static fn($process): array => array_values(array_filter(explode(' ', trim((string) @file_get_contents('/proc/' . ($p = proc_get_status($process)['pid']) . "/task/{$p}/children")))));
// All of them have started by then.
usleep(200_000);
$all = $workersOf($process);
$open = static fn(): array => array_map(static fn(string $worker): int => count(scandir("/proc/{$worker}/fd") ?: []), $all);
$before = $open();
foreach ([120 => 'one after the other', 600 => 'at once'] as $number => $how) {
    $sockets = [];
    for ($i = 0; $i < $number; $i++) {
        $sockets[] = $socket = stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 5, $number === 120 ? STREAM_CLIENT_CONNECT : STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
        if ($number === 120) {
            fwrite($socket, $get('/'));
            response($socket);
        }
    }
    if ($number === 600) {
        foreach ($sockets as $socket) {
            fwrite($socket, $get('/'));
        }
        foreach ($sockets as $socket) {
            response($socket);
        }
    }
    $shares = array_map(static fn(int $now, int $then): int => $now - $then, $open(), $before);
    echo "{$number} connections {$how}: ", implode(' ', $shares), "\n";
    // One after the other within a half of an equal share; at once no more than that above it, and nobody left out.
    $equal = $number / count($all);
    same("{$number} connections {$how} are shared evenly", [$number, true, true], [array_sum($shares), max($shares) <= $equal * 1.5 + 1, min($shares) >= $equal / ($number === 120 ? 2 : 6) - 1]);
    $sockets = [];
    usleep(200_000);
}
// Each of these keeps another worker busy for some time, but for one.
if (count($all) > 1) {
    $busy = [];
    for ($i = 1; $i < count($all); $i++) {
        $busy[] = $socket = connect($port);
        fwrite($socket, $get('/spend?28'));
        usleep(5_000);
    }
    $began = microtime(true);
    for ($i = 0; $i < 20; $i++) {
        ask($get('/'), $port);
    }
    $took = microtime(true) - $began;
    response($busy[0]);
    same('new connections go past workers that are busy', true, $took < (microtime(true) - $began) * 0.7);
    $busy = [];
}
proc_terminate($process);
proc_close($process);

// What a peak needed goes back to Linux: 200 requests at the same time, 120 of them with 1.9 MB of text each while they wait, and the others with a
// tenth of that. While it grows such a text takes 2.9 MB, so with 200 of them the worker had 570 MB.
$isLarge = static fn(int $i): bool => $i % 5 < 3;
[$port, $process] = $start('', "{$directory}/peak", ['taskset', '-c', processors()]);
$sockets = [];
for ($i = 0; $i < 200; $i++) {
    $sockets[] = connect($port);
}
fwrite($sockets[0], $get('/peak?10'));
response($sockets[0]);
$atFirst = $memoryOf($process);
foreach ($sockets as $i => $socket) {
    fwrite($socket, $get($isLarge($i) ? '/peak?30000' : '/peak?3000'));
}
$right = $atPeak = 0;
foreach ($sockets as $i => $socket) {
    $right += (response($socket)[2] ?? '') === ($isLarge($i) ? 'turned 1920000' : 'turned 192000') ? 1 : 0;
    if ($i % 20 === 0) {
        $atPeak = max($atPeak, $memoryOf($process));
    }
}
$atPeak = max($atPeak, $memoryOf($process));
usleep(7_000_000);
$after = $memoryOf($process);
echo "memory of the worker: {$atFirst} KB before a peak, {$atPeak} KB at it, {$after} KB 7 seconds later\n";
same('a peak leaves no memory behind', [200, true, true], [$right, $atPeak > 50_000, $after - $atFirst < 1_500]);
fwrite($sockets[7], $get('/peak?30000'));
same('and what has rested works again', 'turned 1920000', response($sockets[7])[2]);
// One request after the other uses the same memory again: it is given back once at the end, and not in between.
$sizes = [];
for ($until = microtime(true) + 6; microtime(true) < $until;) {
    fwrite($sockets[0], $get('/peak?30000'));
    response($sockets[0]);
    $sizes[] = $memoryOf($process);
}
same('and under a steady load it stays', true, min($sizes) > max($sizes) / 2);
$sockets = [];
proc_terminate($process);
proc_close($process);
