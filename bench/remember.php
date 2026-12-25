<?php

declare(strict_types=1);

function adder(int $by, string $name): Closure
{
    return static fn(int $x): int => $x + $by + strlen($name);
}

function both(Closure $first, Closure $second): Closure
{
    return static fn(int $x): int => $second($first($x));
}

$total = 0;
for ($i = 0; $i < 2000000; $i++) {
    $f = adder($i, 'add');
    $total = ($total + $f($i)) % 1000003;
}
for ($i = 0; $i < 300000; $i++) {
    $f = both(adder($i, 'one'), adder(1, 'three'));
    $f = both($f, $f);
    $total = ($total + $f($i)) % 1000003;
}
echo $total, "\n";

$numbers = [];
for ($i = 0; $i < 1000000; $i++) {
    $numbers[] = $i * 7919 % 1000003;
}
for ($round = 0; $round < 10; $round++) {
    $limit = $round * 100000;
    $some = array_map(static fn(int $x): int => $x - $limit, array_values(array_filter($numbers, static fn(int $x): bool => $x > $limit)));
    $total = ($total + count($some) + $some[$round]) % 1000003;
}
echo $total, "\n";
