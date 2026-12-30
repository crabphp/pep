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

// What is not there for ARM says so, and not only the machine code of it.
$file = files(['a.pep' => "let one = program.run(\"true\")?\nlet two = program.start(\"true\")?\nprint(program.wait(two)?.status)\n"]) . '/a.pep';
[$output, $errors, $status] = execute([$pep, 'build', '--target', 'arm64', $file]);
same('program.start for ARM', ['', "{$file}:2:11  `program.start` works only on x86-64 so far, and this program is for ARM. `program.run`, which waits for the other program, works on both.\n", 1], [$output, $errors, $status]);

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
