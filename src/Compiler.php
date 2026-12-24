<?php

declare(strict_types=1);

namespace Ceb;

use Ceb\X86\Elf;
use Ceb\X86\Generator;

/** Every stage in order. */
final readonly class Compiler
{
    /** @param string $file The name to use in messages. */
    public function __construct(
        private string $source,
        private string $file,
    ) {}

    /** @return list<Problem> */
    public function check(): array
    {
        return $this->front()[1];
    }

    /**
     * @return string|list<Problem> The program file, or what is wrong.
     */
    public function compile(): string|array
    {
        [$checked, $problems] = $this->front();
        if ($checked === null) {
            return $problems;
        }
        $routines = (new Lowering($checked))->lower();
        $assembler = (new Generator($this->file))->generate($routines, Elf::MEMORY_ADDRESS);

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
