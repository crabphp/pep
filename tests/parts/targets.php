<?php

declare(strict_types=1);

use Pep\Arm64\Assembler;
use Pep\Compiler;
use Pep\Target;

require __DIR__ . '/../support.php';

$pep = realpath(__DIR__ . '/../../bin/pep');
$file = __DIR__ . '/../../examples/hello.pep';
same('unknown target suggests both choices', ['', "Use --target arm64 or --target x86-64.\n", 1],
    execute([$pep, 'build', '--target', 'other', $file, '-o', "$directory/other"]));
foreach ([Target::Arm64, Target::X86] as $target) {
    $arm = $target === Target::Arm64;
    $page = $arm ? 65536 : 4096;
    $path = "$directory/$target->value";
    same("build for $target->value", ['', '', 0], execute([$pep, 'build', '--target', $target->value, $file, '-o', $path]));
    $elf = file_get_contents($path);
    same('machine type', $arm ? 183 : 62, unpack('v', $elf, 18)[1]);
    same('ELF entry', 0x400000 + 64 + 4 * 56, unpack('P', $elf, 24)[1]);
    foreach ([5, 4, 6, 6] as $i => $flags) {
        $p = unpack('Vtype/Vflags/Poffset/Paddress/Pphysical/Pfile/Pmemory/Palign', $elf, 64 + $i * 56);
        same("segment $i type and permissions", [$i === 3 ? 0x6474e551 : 1, $flags], [$p['type'], $p['flags']]);
        same("segment $i aligned", [$page, 0], [$p['align'], ($p['address'] - $p['offset']) % $page]);
        same("segment $i fits", true, $p['offset'] + $p['file'] <= strlen($elf) && $p['memory'] >= $p['file']);
    }
    $compiler = Compiler::ofFile($file, target: $target);
    same('target retained across compilation modes', $arm ? 183 : 62, unpack('v', $compiler->with(1, true)->compile(), 18)[1]);
    if ($target === Target::chosen()) {
        same('implicit choice', $elf, Compiler::ofFile($file)->compile());
    }
}

// The SQLite package has an image for each target. Its own tests/arm.py builds and runs a program with it.
$folder = files(['other' => '']);
$image = static function (Target $target) use ($folder): string {
    try {
        return $target->sqlite($folder);
    } catch (RuntimeException $problem) {
        return $problem->getMessage();
    }
};
same('no image at all', 'The package `sqlite` has no `native/sqlite-arm64.bin`. Install it again: pep install', $image(Target::Arm64));
file_put_contents("{$folder}/sqlite.bin", 'x86');
same('a version from before ARM', 'This program is for ARM, and this version of the package `sqlite` works only on x86-64: it has no `native/sqlite-arm64.bin`. Take one from v0.22.0 on with `pep add`.', $image(Target::Arm64));
file_put_contents("{$folder}/sqlite-arm64.bin", 'arm');
same('another image for x86-64', true, str_starts_with($image(Target::X86), 'This compiler does not know the `native/sqlite.bin`'));
same('another image for arm64', true, str_starts_with($image(Target::Arm64), 'This compiler does not know the `native/sqlite-arm64.bin`'));

// And its first line says which functions of std/sqliteBridge.pep it calls. The next thing looked at is the image, which is not one here.
$said = static function (int $version): string {
    $folder = files(['pep.json' => '{"name": "app"}', 'packages/sqlite/pep.json' => '{"name": "sqlite"}', 'packages/sqlite/sqlite.pep' => "// Pep SQLite ABI {$version}\npub fn one(): int { 1 }\n"]);
    try {
        Compiler::ofFile("{$folder}/packages/sqlite/sqlite.pep")->compile();
    } catch (RuntimeException $problem) {
        return $problem->getMessage();
    }

    return 'compiled';
};
foreach ([2, 3] as $version) {
    same("version {$version} of what the package calls", true, str_contains($said($version), 'native/sqlite'));
}
same('a version that this compiler does not have', 'This version of the package `sqlite` needs another version of Pep: it says `Pep SQLite ABI 4`, and this compiler has `Pep SQLite ABI 3`. Take the version of the package that goes with it.', $said(4));

// Both conditional branches just out of range, with a function value and
// embedded address after them. All three fixups must include the added bytes.
$a = new Assembler();
$a->label('first');
$a->b('last', 'eq');
for ($i = 0; $i < 262144; $i++) {
    $a->ret();
}
$a->b('first', 'ne');
$a->label('last');
$a->function(0, 'last', true);
$a->text(1, "a\0b");
[$code, $data] = $a->link(0x400120, 65536);
same('expanded forward branch', [0x54000041, 0x14040003], array_values(unpack('V2', $code)));
same('expanded backward branch', [0x54000040, 0x17fbfffd], array_values(unpack('V2', $code, 1048584)));
same('address after branch expansion', 0x400120 + 1048592, unpack('P', $data)[1]);
same('embedded zero', "a\0b", substr($data, 8));
