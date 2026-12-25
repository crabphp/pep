<?php

declare(strict_types=1);

// The client for 01-pipelined-answers.pep, which says what this is about. Exits with 1 while the bug is there.

use Pep\Compiler;

require __DIR__ . '/../../src/autoload.php';
require __DIR__ . '/../ports.php';

$file = '/dev/shm/peptest-stability-01-' . bin2hex(random_bytes(6));
file_put_contents($file, (new Compiler((string) file_get_contents(__DIR__ . '/01-pipelined-answers.pep'), '01.pep'))->compile());
chmod($file, 0o700);
$port = free_port();
$server = proc_open([$file, "127.0.0.1:{$port}"], [1 => ['file', '/dev/null', 'w']], $pipes);
usleep(300_000);
unlink($file);
$get = static fn(string $target): string => "GET {$target} HTTP/1.1\r\nHost: x\r\n\r\n";
$wrong = 0;
// How much Linux keeps is not the same everywhere, so several amounts are tried.
for ($count = 8; $count < 26; $count++) {
    $socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
    socket_set_option($socket, SOL_SOCKET, SO_RCVBUF, 4096);
    socket_set_option($socket, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 3, 'usec' => 0]);
    socket_connect($socket, '127.0.0.1', $port);
    socket_write($socket, str_repeat($get('/'), $count) . $get('/hash'));
    usleep(900_000);
    $all = '';
    while (($more = @socket_read($socket, 1 << 20)) !== false && $more !== '') {
        $all .= $more;
        if (preg_match('/\$2y\$12\$.{53}$/', $all) === 1) {
            break;
        }
    }
    socket_close($socket);
    $at = 0;
    $right = 0;
    while (preg_match('~\GHTTP/1\.1 200 OK\r\n(?:[^\r]+\r\n)*?Content-Length: (\d+)\r\n\r\n~', $all, $found, 0, $at) === 1) {
        $body = substr($all, $at + strlen($found[0]), (int) $found[1]);
        if (strlen($body) !== (int) $found[1] || str_contains($body, 'HTTP/1.1')) {
            break;
        }
        $at += strlen($found[0]) + strlen($body);
        $right++;
    }
    if ($right !== $count + 1) {
        $wrong++;
        $inside = strpos($all, 'HTTP/1.1', $at + 1);
        echo "{$count} answers of 192000 bytes and a hash: {$right} came right, then ", $inside === false ? 'the rest is missing' : 'another answer starts after ' . $inside - $at . ' bytes of the next', ', ', strlen($all), " bytes in all\n";
    }
}
proc_terminate($server);
proc_close($server);
echo $wrong === 0 ? "all answers were right\n" : "{$wrong} of 18 tries went wrong\n";
exit($wrong === 0 ? 0 : 1);
