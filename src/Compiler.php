<?php

declare(strict_types=1);

namespace Ceb;

use Ceb\X86\Elf;
use Ceb\X86\Generator;

/** Every stage in order. */
final class Compiler
{
    /** @var ?array{?Checked, list<Problem>} What reading and checking the source gave. */
    private ?array $front = null;

    /**
     * @param string $file The name to use in messages.
     * @param int $checking 1 or 2 to fill freed memory with junk and report what is left; see runtime.ceb.
     * @param bool $copyAll Copy also where it is not needed, to compare with.
     * @param bool $tests Make a program that runs the tests, instead of the script.
     */
    public function __construct(
        private readonly string $source,
        private readonly string $file,
        private readonly int $checking = 0,
        private readonly bool $copyAll = false,
        private readonly bool $tests = false,
    ) {}

    /** The same program under other rules for memory, without reading it again. */
    public function with(int $checking, bool $copyAll): self
    {
        $other = new self($this->source, $this->file, $checking, $copyAll, $this->tests);
        $other->front = $this->front();

        return $other;
    }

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
        $routines = (new Lowering($checked))->lower($this->tests);
        foreach ($routines as $routine) {
            Memory::manage($routine, $this->copyAll);
            Runtime::foldOffsets($routine);
        }
        array_push($routines, ...Runtime::routines($routines, $checked, $this->checking));
        $assembler = (new Generator($this->file, $place, $this->checking !== 0))->generate($routines);

        return Elf::build($assembler);
    }

    /** @return array{?Checked, list<Problem>} */
    private function front(): array
    {
        return $this->front ??= $this->read();
    }

    /** @return array{?Checked, list<Problem>} */
    private function read(): array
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
        $library = Library::load($tokens, $this->tests);
        $checker = new Checker($library === [] ? [] : Runtime::signatures());
        $checked = $checker->check($library === [] ? $script : new Ast\Block($script->position, [...$script->statements, ...$library]));
        foreach ($checker->problems as $problem) {
            if ($problem->position->file !== null) {
                throw new \LogicException("{$problem->position->file}:{$problem->position->line}: {$problem->getMessage()}");
            }
        }

        return [$checker->problems === [] ? $checked : null, $checker->problems];
    }
}
