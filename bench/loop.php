<?php
$sum = 0;
for ($i = 0; $i < 50000000; $i++) {
    if ($i % 3 === 0) { $sum += $i; } else { $sum -= 1; }
}
echo $sum, "\n";
