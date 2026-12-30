<?php

declare(strict_types=1);

namespace Pep;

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
     * @param bool $isTested Whether it is a script that a test runs.
     */
    public function __construct(
        private readonly string $source,
        private readonly string $file,
        private readonly int $checking = 0,
        private readonly bool $copyAll = false,
        private readonly bool $tests = false,
        private readonly bool $isBeside = false,
        private readonly bool $isTested = false,
        private readonly bool $optimize = true,
        private readonly ?Target $target = null,
    ) {}

    /**
     * @param bool $tests As above.
     * @param bool $isBeside Whether the program is to end with the process that starts it.
     */
    public static function ofFile(string $file, bool $tests = false, bool $isBeside = false, ?Target $target = null): self
    {
        $source = is_file($file) ? @file_get_contents($file) : false;
        if ($source === false) {
            throw new \RuntimeException("Cannot read {$file}.");
        }

        return new self($source, $file, tests: $tests, isBeside: $isBeside, target: $target);
    }

    /** Reads what the program is made of, so that this and other programs of this process and its copies need not. */
    public function prepare(): void
    {
        Library::load(new Program($this->source, $this->file)->tokens(), $this->tests, $this->isBeside);
    }

    /** The same program under other rules for memory or optimization, without reading it again. */
    public function with(int $checking, bool $copyAll, ?bool $optimize = null): self
    {
        $other = new self($this->source, $this->file, $checking, $copyAll, $this->tests, $this->isBeside, $this->isTested, $optimize ?? $this->optimize, $this->target);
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
        }
        $optimize = $this->optimize && !in_array(getenv('PEP_NO_OPTIMIZE'), ['1', 'true'], true);
        array_push($routines, ...Runtime::routines($routines, $checked, $this->checking, !$optimize));
        if (($this->target ?? Target::chosen()) === Target::Arm64) {
            self::lowerArmAddresses($routines);
        }
        if ($optimize) {
            Optimize::all($routines);
        }
        return ($this->target ?? Target::chosen())->image($routines, $this->file, $place, $this->checking !== 0);
    }

    /** Keep the runtime's two 64 GiB arenas below the 39-bit ARM address limit. */
    private static function lowerArmAddresses(array &$routines): void
    {
        foreach ($routines as $routine) {
            if (!$routine->position->isLibrary && !str_starts_with($routine->name, '@')) {
                continue;
            }
            foreach ($routine->blocks as $block) {
                foreach ($block->steps as $index => $step) {
                    if (!$step instanceof Ir\Constant) {
                        continue;
                    }
                    $value = match (true) {
                        $step->value >= 17592186044416 && $step->value < 17660905521152
                            => 68719476736 + ($step->value - 17592186044416),
                        $step->value >= 35184372088832 && $step->value < 35253091565568
                            => 137438953472 + ($step->value - 35184372088832),
                        default => $step->value,
                    };
                    if ($value !== $step->value) {
                        $block->steps[$index] = new Ir\Constant($step->result, $value);
                    }
                }
            }
        }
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
        $library = Library::load($tokens, $this->tests, $this->isBeside, $this->isTested);
        $isGeneric = array_any([...$script->statements, ...$library], static fn(Ast\Node $node): bool => ($node->types ?? []) !== []);
        $checker = new ($isGeneric ? GenericChecker::class : Checker::class)($library === [] ? [] : Runtime::signatures(), $this->program);
        $checked = $checker->check($library === [] ? $script : new Ast\Block($script->position, [...$script->statements, ...$library]));
        foreach ($checker->problems as $problem) {
            if ($problem->position->isLibrary) {
                throw new \LogicException("{$problem->position->file}:{$problem->position->line}: {$problem->getMessage()}");
            }
        }

        if ($checker->problems === [] && $checked->scripts !== null) {
            $problems = $this->scripts($checked->scripts);

            return [$problems === [] ? $checked : null, $problems];
        }

        return [$checker->problems === [] ? $checked : null, $this->program?->inOrder($checker->problems) ?? $checker->problems];
    }

    /**
     * Other scripts that the tests run become a part of this program: behind the name of each, and a byte 0, stands the program that
     * it is. See @test_program in std/run.pep.
     *
     * @param \SplObjectStorage<Ast\Expression, ?string> $scripts
     * @return list<Problem>
     */
    private function scripts(\SplObjectStorage $scripts): array
    {
        $problems = $programs = [];
        $types = [Type::$given, Type::$failing];
        foreach (iterator_to_array($scripts, false) as $node) {
            /** @var Ast\Text $node */
            $name = implode($node->parts);
            $path = Uses::script($node->position->file ?? $this->file, $name);
            if ($path === null) {
                $problems[] = new Problem($node->position, "There is no script `{$name}`. It is looked for in the folder of this file and in those above it.");
            } elseif ($this->tests) {
                $programs[$path] ??= new self((string) @file_get_contents($path), $path, isTested: true, target: $this->target)->compile();
                if (is_string($programs[$path])) {
                    $scripts[$node] = "{$path}\0{$programs[$path]}";
                } else {
                    array_push($problems, ...array_map(static fn(Problem $problem): Problem => new Problem(new Position($problem->position->line, $problem->position->column, $problem->position->file ?? $path), $problem->getMessage(), $problem->write), $programs[$path]));
                    $programs[$path] = [];
                }
            }
        }
        [Type::$given, Type::$failing] = $types;

        return $problems;
    }
}
