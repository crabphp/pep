<?php

declare(strict_types=1);

namespace Ceb;

use Ceb\X86\Elf;
use Ceb\X86\Generator;

/** Every stage in order. */
final readonly class Compiler
{
    /**
     * @param string $file The name to use in messages.
     * @param int $checking 1 or 2 to fill freed memory with junk and report what is left; see runtime.ceb.
     * @param bool $copyAll Copy also where it is not needed, to compare with.
     */
    public function __construct(
        private string $source,
        private string $file,
        private int $checking = 0,
        private bool $copyAll = false,
    ) {}

    /** @return list<Problem> */
    public function check(): array
    {
        return $this->front()[1];
    }

    /**
     * @param ?string $place Where the program will run from, if it should remove itself from there.
     * @return string|list<Problem> The program file, or what is wrong.
     */
    public function compile(?string $place = null): string|array
    {
        [$checked, $problems] = $this->front();
        if ($checked === null) {
            return $problems;
        }
        $routines = (new Lowering($checked))->lower();
        foreach ($routines as $routine) {
            Memory::manage($routine, $this->copyAll);
        }
        array_push($routines, ...Runtime::routines($routines, $this->checking));
        $assembler = (new Generator($this->file, $place))->generate($routines, Elf::MEMORY_ADDRESS);

        return Elf::build($assembler, Generator::MEMORY);
    }

    /** @return array{?Checked, list<Problem>} */
    private function front(): array
    {
        $lexer = new Lexer($this->source);
        $tokens = $lexer->tokens();
        if ($lexer->problems !== []) {
            return [null, $lexer->problems];
        }
        $parser = new Parser($tokens);
        $script = $parser->script();
        if ($parser->problems !== []) {
            return [null, $parser->problems];
        }
        $checker = new Checker();
        $checked = $checker->check($script);

        return [$checker->problems === [] ? $checked : null, $checker->problems];
    }
}
