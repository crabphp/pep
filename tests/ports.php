<?php

declare(strict_types=1);

/** A port that nobody uses, so that several runs can go on at once, also from other copies of this repository. */
function free_port(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0') ?: throw new RuntimeException('Linux gives no port.');

    return (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
}

/**
 * Processors for `taskset -c`, out of those that the test itself may use. So one that is started with `taskset -c 2-3` leaves
 * the others alone, with its servers too. When it has fewer than were asked for, all of them.
 */
function processors(int $count = 1): string
{
    preg_match('/^Cpus_allowed_list:\s+(\S+)/m', (string) file_get_contents('/proc/self/status'), $found);
    $all = [];
    foreach (explode(',', $found[1]) as $part) {
        [$first, $last] = [...explode('-', $part), $part];
        array_push($all, ...range((int) $first, (int) $last));
    }

    return implode(',', array_slice($all, 0, $count));
}
