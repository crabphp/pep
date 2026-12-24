<?php

declare(strict_types=1);

namespace Ceb;

use Ceb\Ast\Expression;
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
        [$statements, $problems] = $this->front();
        if ($problems !== []) {
            return $problems;
        }
        $program = (new Lowering())->lower($statements);
        $assembler = (new Generator($this->file))->generate($program, Elf::MEMORY_ADDRESS);

        return Elf::build($assembler, Generator::MEMORY);
    }

    /** @return array{list<Expression>, list<Problem>} */
    private function front(): array
    {
        $lexer = new Lexer($this->source);
        $tokens = $lexer->tokens();
        if ($lexer->problems !== []) {
            return [[], $lexer->problems];
        }
        $parser = new Parser($tokens);
        $statements = $parser->statements();
        if ($parser->problems !== []) {
            return [[], $parser->problems];
        }
        $checker = new Checker();
        $checker->check($statements);

        return [$statements, $checker->problems];
    }
}
