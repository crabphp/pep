<?php

declare(strict_types=1);

function isAdult(array $user): bool
{
    return $user['age'] >= 18;
}

function best(array $users): array
{
    $adults = array_values(array_filter($users, isAdult(...)));
    usort($adults, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);

    return array_map(static fn(array $user): string => $user['name'] . '!', $adults);
}

$users = [];
$seed = 42;
for ($i = 0; $i < 20000; $i++) {
    $seed = ($seed * 1103515245 + 12345) % 2147483648;
    $users[] = ['name' => "user {$i}", 'age' => intdiv($seed, 65536) % 60, 'score' => intdiv($seed, 256) % 100000];
}
$total = 0;
for ($i = 0; $i < 20; $i++) {
    $names = best($users);
    $total += count($names) + strlen($names[$i]);
    echo $names[$i], "\n";
    $users[$i]['score'] = $i * 5000;
}
echo $total, "\n";
