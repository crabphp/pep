<?php
declare(strict_types=1);
require __DIR__ . '/../../src/autoload.php';
use Pep\Compiler;
use Pep\Target;
$qemu = getenv('PEP_EMULATOR') ?: (getenv('HOME') . '/.local/opt/qemu/aarch64/usr/bin/qemu-aarch64-static');
if (!is_executable($qemu)) { fwrite(STDOUT, "ARM generator checks skipped: set PEP_EMULATOR\n"); exit(0); }
$dir = sys_get_temp_dir() . '/pep-arm-address-' . getmypid(); mkdir($dir);
register_shutdown_function(static fn() => array_map('unlink', glob($dir . '/*') ?: []) && rmdir($dir));
$programs = [
    'constant' => "struct Row { at: int = 17592186044417, b: int = 35184372088833 }\nlet s: Row = json.read(\"{}\")?\nprint(\"{s.at} {s.b}\")\n",
    'list' => "let mut list: list<string> = []\nfor i in 0..1000 { list.push(\"item {i}\") }\nprint(list.len)\n",
];
$bad = 0;
foreach ($programs as $name => $source) {
    $file = "$dir/$name.pep"; file_put_contents($file, $source);
    $image = "$dir/$name.arm"; file_put_contents($image, (new Compiler($source, $file, target: Target::Arm64))->compile()); chmod($image, 0700);
    $command = $name === 'list' ? escapeshellarg($qemu) . ' -R 0x8000000000 ' . escapeshellarg($image) : escapeshellarg($qemu) . ' ' . escapeshellarg($image);
    $output = []; $status = 0; exec('timeout 30 ' . $command . ' 2>&1', $output, $status);
    $actual = implode("\n", $output); $expected = $name === 'list' ? '1000' : '17592186044417 35184372088833';
    if ($status !== 0 || $actual !== $expected) { ++$bad; echo "$name: expected $expected, got $actual (status $status)\n"; } else echo "$name: $actual\n";
}
exit($bad === 0 ? 0 : 1);
