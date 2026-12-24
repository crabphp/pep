<?php

declare(strict_types=1);

namespace Ceb;

final class Cli
{
    private const string USAGE = <<<'TEXT'
        ceb run <file>               run a program
        ceb test <file>              run its tests
        ceb build <file> [-o <out>]  write a program Linux can run without Ceb
        ceb check <file> [--json]    look for mistakes only
        ceb guide                    the whole language, on one page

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
        $file = array_shift($arguments);
        if ($file === null) {
            return $this->usage(STDERR, 2);
        }
        if (!function_exists('pcntl_exec') && !(function_exists('dl') && @dl('pcntl'))) {
            throw new \RuntimeException('`ceb run` and `ceb test` need PHP with pcntl. `ceb build` works without it.');
        }
        $place = Launcher::place();
        $program = $this->compiler($file, $tests)->compile($place);
        if (is_string($program)) {
            Launcher::start($program, $place, $arguments);
        }

        return $this->report($file, $program);
    }

    /** @param list<string> $arguments */
    private function build(array $arguments): int
    {
        $file = $arguments[0] ?? null;
        $given = count($arguments) === 3 && $arguments[1] === '-o' ? $arguments[2] : null;
        if ($file === null || (count($arguments) !== 1 && $given === null)) {
            return $this->usage(STDERR, 2);
        }
        $output = $given ?? preg_replace('/\.ceb$/', '', $file);
        if ($output === $file || (file_exists($output) && realpath($output) === realpath($file))) {
            throw new \RuntimeException('The program would replace its own source. Name another file with -o.');
        }
        if (is_dir($output)) {
            throw new \RuntimeException("{$output} is a directory. Name a file with -o.");
        }
        $program = $this->compiler($file)->compile();
        if (is_array($program)) {
            return $this->report($file, $program);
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
            'file' => $files[0],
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
            fwrite(STDERR, "{$file}:{$problem->position->line}:{$problem->position->column}  {$problem->getMessage()}\n");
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
