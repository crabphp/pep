<?php

declare(strict_types=1);

namespace Pep;

use Pep\X86\Elf;
use Pep\X86\Generator;

/** Every stage in order. */
final class Compiler
{
    /** Only when there is more than one file, or a mistake. */
    private ?Program $program = null;

    /** @var ?array{?Checked, list<Problem>} What reading and checking the source gave. */
    private ?array $front = null;

    /**
     * @param string $file The name to use in messages.
     * @param int $checking 1 or 2 to fill freed memory with junk and report what is left; see runtime.pep.
     * @param bool $copyAll Copy also where it is not needed, to compare with.
     * @param bool $tests Make a program that runs the tests, instead of the script.
     * @param bool $isBeside Whether that is to end with the process that starts it.
     */
    public function __construct(
        private readonly string $source,
        private readonly string $file,
        private readonly int $checking = 0,
        private readonly bool $copyAll = false,
        private readonly bool $tests = false,
        private readonly bool $isBeside = false,
    ) {}

    /**
     * @param bool $tests As above.
     * @param bool $isBeside Whether the program is to end with the process that starts it.
     */
    public static function ofFile(string $file, bool $tests = false, bool $isBeside = false): self
    {
        $source = is_file($file) ? @file_get_contents($file) : false;
        if ($source === false) {
            throw new \RuntimeException("Cannot read {$file}.");
        }

        return new self($source, $file, tests: $tests, isBeside: $isBeside);
    }

    /** Reads what the program is made of, so that this and other programs of this process and its copies need not. */
    public function prepare(): void
    {
        Library::load(new Program($this->source, $this->file)->tokens(), $this->tests, $this->isBeside);
    }

    /** The same program under other rules for memory, without reading it again. */
    public function with(int $checking, bool $copyAll): self
    {
        $other = new self($this->source, $this->file, $checking, $copyAll, $this->tests, $this->isBeside);
        $other->front = $this->front();
        $other->program = $this->program;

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
        Type::$canRemember = $checked->remembering !== [];
        $routines = (new Lowering($checked))->lower($this->tests);
        foreach ($routines as $routine) {
            Memory::manage($routine, $this->copyAll);
            Runtime::foldOffsets($routine);
        }
        array_push($routines, ...Runtime::routines($routines, $checked, $this->checking));
        $assembler = (new Generator($this->file, $place, $this->checking !== 0))->generate($routines);

        return Elf::build($assembler);
    }

    /** @return list<string> The files that the program is made of, the one that is started first. */
    public function files(): array
    {
        $this->front();

        return $this->program?->paths() ?? [$this->file];
    }

    /** Whether there are tests in the file itself. */
    public function hasTests(): bool
    {
        return array_any($this->front()[0]->script->statements ?? [], static fn(Ast\Node $node): bool => $node instanceof Ast\Test && $node->position->file === null);
    }

    /** @return array{?Checked, list<Problem>} */
    private function front(): array
    {
        return $this->front ??= $this->read();
    }

    /** @return array{?Checked, list<Problem>} */
    private function read(): array
    {
        // Most programs are one file without mistakes, and start sooner without what they do not need.
        if (preg_match('/^\s*(?:use|pub)\b/m', $this->source) !== 1) {
            $lexer = new Lexer($this->source);
            $tokens = $lexer->tokens();
            $parser = $lexer->problems === [] ? new Parser($tokens) : null;
            $script = $parser?->script();
            $read = $parser?->problems === [] ? $this->checked($script, $tokens) : null;
            if ($read !== null && $read[1] === []) {
                return $read;
            }
        }
        $this->program = new Program($this->source, $this->file);
        $script = $this->program->script();

        return $script === null ? [null, $this->program->problems] : $this->checked($script, $this->program->tokens());
    }

    /**
     * @param list<Token> $tokens
     * @return array{?Checked, list<Problem>}
     */
    private function checked(Ast\Block $script, array $tokens): array
    {
        $library = Library::load($tokens, $this->tests, $this->isBeside);
        $isGeneric = array_any([...$script->statements, ...$library], static fn(Ast\Node $node): bool => ($node->types ?? []) !== []);
        $checker = new ($isGeneric ? GenericChecker::class : Checker::class)($library === [] ? [] : Runtime::signatures(), $this->program);
        $checked = $checker->check($library === [] ? $script : new Ast\Block($script->position, [...$script->statements, ...$library]));
        foreach ($checker->problems as $problem) {
            if ($problem->position->isLibrary) {
                throw new \LogicException("{$problem->position->file}:{$problem->position->line}: {$problem->getMessage()}");
            }
        }

        return [$checker->problems === [] ? $checked : null, $this->program?->inOrder($checker->problems) ?? $checker->problems];
    }
}
