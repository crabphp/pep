<?php
$composite = [];
for ($i = 0; $i < 5000000; $i++) { $composite[] = false; }
$count = 0;
for ($i = 2; $i < 5000000; $i++) {
    if ($composite[$i]) { continue; }
    $count++;
    for ($j = $i * $i; $j < 5000000; $j += $i) { $composite[$j] = true; }
}
echo $count, "\n";
