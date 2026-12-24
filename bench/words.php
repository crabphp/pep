<?php

$counts = [];
$groups = [];
for ($i = 0; $i < 600000; $i++) {
    $word = 'w' . $i * 7919 % 20011;
    $counts[$word] = ($counts[$word] ?? 0) + 1;
    if ($i % 10 === 0) {
        $groups[$i % 997][] = $word;
    }
}
$most = 0;
foreach ($counts as $word => $count) {
    if ($count > $most) {
        $most = $count;
    }
}
$size = 0;
foreach ($groups as $key => $words) {
    $size += count($words) * $key;
}
echo count($counts), " {$most} ", count($groups), " {$size}\n";
$squares = [];
for ($i = 0; $i < 500000; $i++) {
    $squares[$i] = $i;
}
$sum = 0;
for ($i = 0; $i < 500000; $i++) {
    $sum += $squares[$i * 3 % 500000] ?? 0;
}
for ($i = 0; $i < 400000; $i++) {
    unset($squares[$i]);
}
echo count($squares), " {$sum}\n";
