<?php
$text = '';
for ($i = 0; $i < 100000; $i++) { $text .= "{$i},name {$i}," . $i * 7 . ",some more text\n"; }
$found = 0;
for ($round = 0; $round < 5; $round++) {
    foreach (explode("\n", $text) as $line) {
        $cells = explode(',', $line);
        if (count($cells) === 4 && $cells[3] === 'some more text') { $found += strlen($cells[1]); }
    }
}
echo $found, "\n";
