<?php

declare(strict_types=1);

// The raw operations, which only the runtime and the standard library can use.

use Pep\Checker;
use Pep\Lexer;
use Pep\Lowering;
use Pep\Memory;
use Pep\Parser;
use Pep\Runtime;
use Pep\X86\Elf;
use Pep\X86\Generator;

require __DIR__ . '/../support.php';

/** Runs a program that may use the raw operations. */
function raw(string $source): array
{
    global $directory;
    $script = (new Parser((new Lexer($source, true))->tokens()))->script();
    $checker = new Checker(Runtime::signatures());
    $checked = $checker->check($script);
    if ($checker->problems !== []) {
        return ['', $checker->problems[0]->getMessage(), -1];
    }
    $routines = (new Lowering($checked))->lower();
    foreach ($routines as $routine) {
        Memory::manage($routine, false);
    }
    array_push($routines, ...Runtime::routines($routines, $checked, 0));
    file_put_contents("{$directory}/program", Elf::build((new Generator('raw.pep'))->generate($routines)));
    chmod("{$directory}/program", 0o700);

    return execute(['timeout', '10', "{$directory}/program"]);
}

// Every length by every distance, inside one place. Up over itself is the one thing that @copy cannot do.
same('copy bytes over themselves', ["wrong: 0\n", '', 0], raw(<<<'PEP'
    fn byte(at: int): int { (at * 31 + at / 256) % 251 }
    let place = @scratch(512)
    var wrong = 0
    for length in 0..201 {
        for distance in -70..71 {
            if distance > 0 && distance < length { continue }
            for at in 0..400 { @store_byte(place + at, byte(at)) }
            let to = 100 + distance
            @copy(place + to, place + 100, length)
            var ok = true
            for at in 0..400 {
                let from = if at >= to && at < to + length { at - distance } else { at }
                if @load_byte(place + at) != byte(from) { ok = false }
            }
            if !ok {
                wrong += 1
                if wrong < 4 { print("{length} bytes by {distance}") }
            }
        }
    }
    print("wrong: {wrong}")
    PEP));
