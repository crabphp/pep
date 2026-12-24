<?php
$size = 0;
for ($page = 0; $page < 300; $page++) {
    $html = '<table>';
    for ($row = 0; $row < 1000; $row++) { $html .= "<tr><td>{$row}</td><td>name " . $row * $page . "</td></tr>\n"; }
    $html .= '</table>';
    $size += strlen($html);
}
echo $size, "\n";
