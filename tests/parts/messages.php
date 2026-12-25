<?php

declare(strict_types=1);

// Every message about a habit or a slip, word for word: tests/messages.txt has programs and what is said about each.
// Many are what an agent wrote that had only the guide.

use Pep\Compiler;
use Pep\Problem;

require __DIR__ . '/../support.php';

foreach (explode("\n====\n", rtrim((string) file_get_contents(__DIR__ . '/../messages.txt'))) as $case) {
    [$source, $expected] = explode("\n----\n", "{$case}\n", 2);
    // What a group is about.
    $source = (string) preg_replace('/^(?:# [^\n]*\n)+/', '', $source);
    $said = array_map(
        static fn(Problem $problem): string => "{$problem->position->line}:{$problem->position->column} {$problem->getMessage()}\n" . ($problem->write === null ? '' : "Write: {$problem->write}\n"),
        (new Compiler($source, 'test.pep'))->check(),
    );
    same('message for ' . substr($source, 0, 80), $expected, implode('', $said));
}

// What a message says to write is right.
foreach ([
    '"{"-".repeat(3)}{ "a".upper() }"' => '---A',
    '"\{"' => '{',
    '"\{}"' => '{}',
    '"[0-9]\{3}"' => '[0-9]{3}',
    '"one\n" +' . "\n" . '"two"' => "one\ntwo",
    '[0x89].fromBytes() + "PNG"' => "\x89PNG",
    '[0xff, 0xd8, 0xff].fromBytes()' => "\xff\xd8\xff",
    '[0].fromBytes()' => "\0",
    '"\\\\d"' => '\d',
    '"$"' => '$',
    '"n: " + "b".len.toString()' => 'n: 1',
    '"7".padLeft(3, " ")' => '  7',
] as $source => $expected) {
    same("write {$source}", ["{$expected}\n", '', 0], program("print({$source})"));
}
