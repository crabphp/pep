<?php

declare(strict_types=1);

namespace Pep;

/**
 * The tests of many files. Copies of this process compile them side by side, one for each processor. What this one has
 * read before, each file and each part of the library once, all of them have. The programs run one after the other, as
 * the tests of two files may use the same table or folder, or side by side for who asks for that.
 */
final class TestRun
{
    /** @var array<int, TestedFile> Those that are being worked on, or wait for their turn to be told about, by their number. */
    private array $open = [];

    private int $passed = 0;
    private int $all = 0;
    private int $files = 0;
    private int $wrong = 0;

    /** How many of those that are wrong could not be compiled. */
    private int $refused = 0;

    /** @var array<string, true> The places of mistakes that were told: those in a file that many use are told once. */
    private array $said = [];

    /**
     * @param list<string> $arguments For the programs.
     * @param \Closure(string, list<Problem>): int $report Says what is wrong in a file.
     */
    public function __construct(
        private readonly array $arguments,
        private readonly bool $isSideBySide,
        private readonly \Closure $report,
    ) {}

    /**
     * @param list<string> $files
     * @return int The exit status.
     */
    public function run(string $folder, array $files): int
    {
        // Otherwise PHP goes on when nobody reads any more, and the programs inherit that.
        pcntl_signal(SIGPIPE, SIG_DFL);
        $cores = max(1, (int) @shell_exec('nproc 2>/dev/null'));
        $next = 0;
        for ($shown = 0; $shown < count($files); $shown++) {
            $current = null;
            while ($current === null || !$current->isOver) {
                // Not all at once, as each that waits has its program in memory.
                while ($next < count($files) && $next < $shown + 4 * $cores && $this->count(static fn(TestedFile $one): bool => $one->isCompiling()) < $cores) {
                    $this->open[$next] = new TestedFile($files[$next]);
                    $next++;
                }
                $current = $this->open[$shown];
                foreach ($this->isSideBySide ? $this->open : [$current] as $one) {
                    if ($one->program !== null && $this->count(static fn(TestedFile $other): bool => $other->isRunning()) < $cores) {
                        $one->start($this->arguments, $this->isSideBySide);
                        echo $this->isSideBySide ? '' : "{$one->path}\n";
                    }
                }
                if (!$this->isSideBySide && $current->isRunning()) {
                    echo $current->shown();
                }
                if (!$current->isOver) {
                    TestedFile::read($this->open);
                }
            }
            $this->tell($current);
            unset($this->open[$shown]);
        }
        if ($this->files === 0) {
            echo "There are no tests below {$folder}. Write one: test \"adds\" { assert 1 + 1 == 2 }\n";
            return 1;
        }
        $files = static fn(int $count): string => $count . ($count === 1 ? ' file' : ' files');
        // Those that ran, and apart from them what never got to its tests.
        $ran = $this->files - $this->refused;
        echo implode(', and ', array_filter([
            $ran === 0 ? '' : "{$this->passed} of {$this->all} tests passed in {$files($ran)}",
            $this->wrong === $this->refused ? '' : $files($this->wrong - $this->refused) . ' did not get to the end',
            $this->refused === 0 ? '' : $files($this->refused) . ' did not compile',
        ])), "\n";

        return $this->wrong === 0 && $this->passed === $this->all ? 0 : 1;
    }

    /** @param \Closure(TestedFile): bool $is */
    private function count(\Closure $is): int
    {
        return count(array_filter($this->open, $is));
    }

    /** What is left to say about a file that is over. */
    private function tell(TestedFile $file): void
    {
        if ($file->problems !== []) {
            $this->files++;
            $this->wrong++;
            $this->refused++;
            echo "{$file->path}\nFAILED  has mistakes, or uses a file that has\n";
            ($this->report)($file->path, array_values(array_filter($file->problems, function (Problem $problem) use ($file): bool {
                $key = ($problem->position->file ?? $file->path) . ":{$problem->position->line}:{$problem->position->column}";
                $isNew = !isset($this->said[$key]);
                $this->said[$key] = true;

                return $isNew;
            })));
        } elseif ($file->hasTests) {
            $this->files++;
            echo $this->isSideBySide ? "{$file->path}\n" : '', $file->shown();
            // The last line is how many passed, which comes once for all files.
            if (preg_match('/^(\d+) of (\d+) tests passed$/', $file->text, $found) !== 1) {
                $this->wrong++;
                echo $file->text, "FAILED  did not get to its end\n";
                return;
            }
            $this->passed += (int) $found[1];
            $this->all += (int) $found[2];
        }
    }
}
