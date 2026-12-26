<?php

declare(strict_types=1);

// A part of http.php: the last answer of a connection.

// A client that sends more behind a request which was its last. Linux forgets the end of an answer when something comes to a socket
// that is closed already.
$letters = "0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ-\n";
$right = 0;
for ($i = 0; $i < 60; $i++) {
    $socket = connect();
    fwrite($socket, $get($i % 2 === 0 ? '/big?3000' : '/big?1', "Connection: close\r\n") . $get('/more'));
    for ($j = 0; $j < 40; $j++) {
        usleep(50);
        @fwrite($socket, $get('/more'));
    }
    $right += (response($socket)[2] ?? '') === str_repeat($letters, $i % 2 === 0 ? 3000 : 1) ? 1 : 0;
}
same('all of the last answer, whatever comes after its request', 60, $right);
// The same after an answer that had to wait.
$right = 0;
for ($i = 0; $i < 20; $i++) {
    $socket = connect();
    fwrite($socket, $get('/sleep?0.01', "Connection: close\r\n") . $get('/more'));
    for ($j = 0; $j < 40; $j++) {
        usleep(500);
        @fwrite($socket, $get('/more'));
    }
    $right += (response($socket)[0] ?? null) === 200 ? 1 : 0;
}
same('and of one that had to wait', 20, $right);
