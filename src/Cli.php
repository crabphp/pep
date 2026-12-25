<?php

declare(strict_types=1);

namespace Pep;

final class Cli
{
    private const string USAGE = <<<'TEXT'
        pep run <file>               run a program
        pep test <file>              run its tests
        pep test [folder]            run the tests of every file below it
        pep build <file> [-o <out>]  write a program Linux can run without Pep
        pep check <file> [--json]    look for mistakes only
        pep guide                    the whole language, on one page

        TEXT;

    /** @param list<string> $arguments */
    public function run(array $arguments): int
    {
        $command = array_shift($arguments);
        try {
            return match ($command) {
                'run' => $this->start($arguments, false),
                'test' => $this->start($arguments, true),
                'build' => $this->build($arguments),
                'check' => $this->check($arguments),
                'guide' => $this->guide(),
                null, 'help', '--help', '-h' => $this->usage(STDOUT, 0),
                default => $this->usage(STDERR, 2),
            };
        } catch (\RuntimeException $error) {
            fwrite(STDERR, $error->getMessage() . "\n");
            return 1;
        }
    }

    /** @param list<string> $arguments */
    private function start(array $arguments, bool $tests): int
    {
        $file = array_shift($arguments) ?? ($tests ? '.' : null);
        if ($file === null) {
            return $this->usage(STDERR, 2);
        }
        if (!function_exists('pcntl_exec') && !(function_exists('dl') && @dl('pcntl'))) {
            throw new \RuntimeException('`pep run` and `pep test` need PHP with pcntl. `pep build` works without it.');
        }
        if ($tests && is_dir($file)) {
            return $this->testAll($file, $arguments);
        }
        $place = Launcher::place();
        $program = $this->compiler($file, $tests)->compile($place);
        if (is_string($program)) {
            Launcher::start($program, $place, $arguments);
        }

        return $this->report($file, $program);
    }

    /** @param list<string> $arguments */
    private function testAll(string $folder, array $arguments): int
    {
        $passed = $all = $files = $wrong = 0;
        $said = [];
        foreach (self::filesBelow($folder === '.' ? '' : rtrim($folder, '/') . '/') as $file) {
            $compiler = $this->compiler($file, true);
            $problems = $compiler->check();
            if ($problems === [] && !$compiler->hasTests()) {
                continue;
            }
            $files++;
            echo "{$file}\n";
            if ($problems !== []) {
                $wrong++;
                echo "FAILED  has mistakes, or uses a file that has\n";
                // Those in a file that many use are said once.
                $this->report($file, array_filter($problems, static function (Problem $problem) use ($file, &$said): bool {
                    $key = ($problem->position->file ?? $file) . ":{$problem->position->line}:{$problem->position->column}";
                    $isNew = !isset($said[$key]);
                    $said[$key] = true;

                    return $isNew;
                }));
                continue;
            }
            $place = Launcher::place();
            $program = $compiler->compile($place);
            $last = '';
            // The last line is how many passed, which comes once for all files.
            Launcher::run(is_string($program) ? $program : throw new \LogicException(), $place, $arguments, static function (string $line) use (&$last): void {
                echo $last;
                $last = $line;
            });
            if (preg_match('/^(\d+) of (\d+) tests passed$/', $last, $found) !== 1) {
                $wrong++;
                echo $last, "FAILED  did not get to its end\n";
                continue;
            }
            $passed += (int) $found[1];
            $all += (int) $found[2];
        }
        if ($files === 0) {
            echo "There are no tests below {$folder}. Write one: test \"adds\" { assert 1 + 1 == 2 }\n";
            return 1;
        }
        echo "{$passed} of {$all} tests passed in {$files} ", $files === 1 ? 'file' : 'files', $wrong === 0 ? '' : ", and {$wrong} could not be tested", "\n";

        return $wrong === 0 && $passed === $all ? 0 : 1;
    }

    /**
     * @param string $folder Empty, or with a `/` at its end.
     * @return list<string> In order, without what is hidden.
     */
    private static function filesBelow(string $folder): array
    {
        $files = [];
        foreach (@scandir($folder === '' ? '.' : $folder) ?: [] as $name) {
            $path = $folder . $name;
            if ($name[0] === '.') {
                continue;
            }
            if (is_dir($path) && !is_link($path)) {
                array_push($files, ...self::filesBelow("{$path}/"));
            } elseif (is_file($path) && str_ends_with($name, '.pep')) {
                $files[] = $path;
            }
        }

        return $files;
    }

    /** @param list<string> $arguments */
    private function build(array $arguments): int
    {
        $file = $arguments[0] ?? null;
        $given = count($arguments) === 3 && $arguments[1] === '-o' ? $arguments[2] : null;
        if ($file === null || (count($arguments) !== 1 && $given === null)) {
            return $this->usage(STDERR, 2);
        }
        $output = $given ?? preg_replace('/\.pep$/', '', $file);
        if ($output === $file || (file_exists($output) && realpath($output) === realpath($file))) {
            throw new \RuntimeException('The program would replace its own source. Name another file with -o.');
        }
        if (is_dir($output)) {
            throw new \RuntimeException("{$output} is a directory. Name a file with -o.");
        }
        $compiler = $this->compiler($file);
        $program = $compiler->compile();
        if (is_array($program)) {
            return $this->report($file, $program);
        }
        if (file_exists($output) && in_array(realpath($output), array_map(realpath(...), $compiler->files()), true)) {
            throw new \RuntimeException('The program would replace a file that it is made of. Name another with -o.');
        }

        // Renamed into place, so that a failed write never leaves half a program.
        $temporary = $output . '.' . bin2hex(random_bytes(4));
        if (
            @file_put_contents($temporary, $program) !== strlen($program)
            || !chmod($temporary, 0o777 & ~umask())
            || !rename($temporary, $output)
        ) {
            @unlink($temporary);
            throw new \RuntimeException("Cannot write {$output}.");
        }

        return 0;
    }

    /** @param list<string> $arguments */
    private function check(array $arguments): int
    {
        $json = in_array('--json', $arguments, true);
        $files = array_values(array_diff($arguments, ['--json']));
        if (count($files) !== 1) {
            return $this->usage(STDERR, 2);
        }
        $problems = $this->compiler($files[0])->check();
        if (!$json) {
            return $problems === [] ? 0 : $this->report($files[0], $problems);
        }
        $list = array_map(static fn(Problem $problem): array => [
            'file' => $problem->position->file ?? $files[0],
            'line' => $problem->position->line,
            'column' => $problem->position->column,
            'message' => $problem->getMessage(),
            'write' => $problem->write,
        ], $problems);
        echo json_encode($list, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";

        return $problems === [] ? 0 : 1;
    }

    private function guide(): int
    {
        readfile(__DIR__ . '/../docs/guide.md');

        return 0;
    }

    private function compiler(string $file, bool $tests = false): Compiler
    {
        $source = is_file($file) ? @file_get_contents($file) : false;
        if ($source === false) {
            throw new \RuntimeException("Cannot read {$file}.");
        }

        return new Compiler($source, $file, tests: $tests);
    }

    /** @param list<Problem> $problems */
    private function report(string $file, array $problems): int
    {
        foreach ($problems as $problem) {
            fwrite(STDERR, ($problem->position->file ?? $file) . ":{$problem->position->line}:{$problem->position->column}  {$problem->getMessage()}\n");
            if ($problem->write !== null) {
                fwrite(STDERR, "Write: {$problem->write}\n");
            }
        }

        return 1;
    }

    /** @param resource $stream */
    private function usage($stream, int $status): int
    {
        fwrite($stream, self::USAGE);

        return $status;
    }
}
