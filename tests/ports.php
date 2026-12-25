<?php

declare(strict_types=1);

/** A port that nobody uses, so that several runs can go on at once, also from other copies of this repository. */
function free_port(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0') ?: throw new RuntimeException('Linux gives no port.');

    return (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
}
