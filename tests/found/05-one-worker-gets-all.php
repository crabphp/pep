<?php

declare(strict_types=1);

// One worker gets nearly all connections, and the other processors have nothing to do.
//
// All workers wait for the same listening socket with EPOLLEXCLUSIVE, and Linux wakes the same one again and
// again as long as it is quick enough. A connection stays with its worker for as long as it lives, and a proxy
// such as Caddy keeps its connections. So the whole application can end up on one processor. No answer is wrong.
// What could happen instead: a listening socket for each worker with SO_REUSEPORT, or a worker with more
// connections than others lets them go first.
//
// php tests/found/05-one-worker-gets-all.php     shows how 120 connections are shared

use Pep\Compiler;

require __DIR__ . '/../../src/autoload.php';
require __DIR__ . '/../ports.php';

$file = '/dev/shm/peptest-stability-05-' . bin2hex(random_bytes(6));
file_put_contents($file, (new Compiler("fn handle(request: http.Request): http.Response { http.text(\"Hello\") }\nhttp.serve(program.args()[0], handle)?\n", '05.pep'))->compile());
chmod($file, 0o700);
$port = free_port();
$server = proc_open([$file, "127.0.0.1:{$port}"], [1 => ['file', '/dev/null', 'w']], $pipes);
usleep(400_000);
unlink($file);
$parent = proc_get_status($server)['pid'];
$workers = array_filter(explode(' ', trim((string) file_get_contents("/proc/{$parent}/task/{$parent}/children"))));
$files = static fn(): array => array_map(static fn(string $worker): int => count(scandir("/proc/{$worker}/fd") ?: []), $workers);
$before = $files();
$sockets = [];
for ($i = 0; $i < 120; $i++) {
    $sockets[] = $socket = stream_socket_client("tcp://127.0.0.1:{$port}");
    fwrite($socket, "GET / HTTP/1.1\r\nHost: x\r\n\r\n");
    fread($socket, 1000);
}
$shares = array_map(static fn(int $now, int $then): int => $now - $then, $files(), $before);
echo '120 connections, one after the other: ', implode(' ', $shares), "\n";
proc_terminate($server);
proc_close($server);
exit(max($shares) > 60 && count($workers) > 2 ? 1 : 0);
