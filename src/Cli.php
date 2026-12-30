<?php

declare(strict_types=1);

namespace Pep;

final class Cli
{
    /** The version of this compiler and its library. `-dev` until the tag of that version is made. */
    public const string VERSION = '0.2.0-dev';

    private const string USAGE = <<<'TEXT'
        pep run <file>               run a program
        pep test <file>              run its tests
        pep test [folder]            run the tests of every file below it
        pep test --side-by-side      the same with files at the same time
        pep build [--target arm64|x86-64] <file> [-o <out>]  write a program Linux can run without Pep
        pep check <file> [--json]    look for mistakes only
        pep guide                    the whole language, on one page
        pep guide <word>             what is about that, such as mysql, http.text or defer
        pep guide reference          every name of the library, one line each
        pep guide @<package> [word]  the same about a package
        pep add <address>[@version]  get a package from a git repository, or another version of it
        pep install                  get the packages that pep.lock names
        pep update [package]         take the newest version
        pep remove <package>         take it away
        pep verify                   look whether packages are as pep.lock says
        pep --version                which Pep this is

        TEXT;

    private const string SIDE_BY_SIDE = '--side-by-side';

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
                'guide' => $this->guide(implode(' ', $arguments)),
                'add', 'install', 'update', 'remove', 'verify' => $this->packages($command, $arguments),
                'version', '--version', '-V' => $this->version(),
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
        // Before the folder or after it. What follows is for the programs.
        $at = $tests ? array_search(self::SIDE_BY_SIDE, array_slice($arguments, 0, 2), true) : false;
        if ($at !== false) {
            array_splice($arguments, $at, 1);
        }
        $file = array_shift($arguments) ?? ($tests ? '.' : null);
        if ($file === null) {
            return $this->usage(STDERR, 2);
        }
        if (!function_exists('pcntl_exec') && !(function_exists('dl') && @dl('pcntl'))) {
            throw new \RuntimeException('`pep run` and `pep test` need PHP with pcntl. `pep build` works without it.');
        }
        if ($tests && is_dir($file)) {
            return (new TestRun($arguments, $at !== false, $this->report(...)))->run($file, self::filesBelow($file === '.' ? '' : rtrim($file, '/') . '/'));
        }
        $place = Launcher::place();
        $program = Compiler::ofFile($file, $tests)->compile($place);
        if (is_string($program)) {
            Launcher::start($program, $place, $arguments);
        }

        return $this->report($file, $program);
    }

    /**
     * @param string $folder Empty, or with a `/` at its end.
     * @return list<string> In order, without what is hidden, and without the packages of a project.
     */
    public static function filesBelow(string $folder): array
    {
        $files = [];
        // A folder that cannot be read may have tests that fail.
        $names = @scandir($folder === '' ? '.' : $folder);
        if ($names === false) {
            throw new \RuntimeException('Cannot read ' . ($folder === '' ? '.' : rtrim($folder, '/')) . '.');
        }
        foreach ($names as $name) {
            $path = $folder . $name;
            if ($name[0] === '.' || ($name === Project::PACKAGES && is_file("{$folder}pep.json"))) {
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
        $target = null;
        if (($arguments[0] ?? null) === '--target') {
            $target = Target::chosen($arguments[1] ?? '');
            $arguments = array_slice($arguments, 2);
        }
        $file = $arguments[0] ?? null;
        $given = count($arguments) === 3 && $arguments[1] === '-o' && $arguments[2] !== '' ? $arguments[2] : null;
        if ($file === null || (count($arguments) !== 1 && $given === null)) {
            return $this->usage(STDERR, 2);
        }
        if (!is_file($file) || !is_readable($file)) {
            throw new \RuntimeException("Cannot read {$file}.");
        }
        $output = $given ?? preg_replace('/\.pep$/D', '', $file);
        if ($output === $file || (file_exists($output) && realpath($output) === realpath($file))) {
            throw new \RuntimeException('The program would replace its own source. Name another file with -o.');
        }
        if (is_dir($output)) {
            throw new \RuntimeException("{$output} is a directory. Name a file with -o.");
        }
        $compiler = Compiler::ofFile($file, target: $target);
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
            || !@chmod($temporary, 0o777 & ~umask())
            || !@rename($temporary, $output)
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
        try {
            $problems = Compiler::ofFile($files[0])->check();
        } catch (\RuntimeException $error) {
            // Whoever reads JSON gets it also when the program could not be looked at.
            $problems = $json ? [new Problem($error instanceof NotInstalled && $error->position !== null ? $error->position : new Position(1, 1), $error->getMessage())] : throw $error;
        }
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
        self::say(STDOUT, json_encode($list, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

        return $problems === [] ? 0 : 1;
    }

    /** @param list<string> $arguments */
    private function packages(string $command, array $arguments): int
    {
        // How many names each takes, at least and at most.
        [$least, $most] = ['add' => [1, 1], 'update' => [0, 1], 'remove' => [1, 1]][$command] ?? [0, 0];
        if (count($arguments) < $least || count($arguments) > $most || str_starts_with($arguments[0] ?? '', '-')) {
            return $this->usage(STDERR, 2);
        }
        $packages = new Packages();
        self::say(STDOUT, match ($command) {
            'add' => $packages->add($arguments[0]),
            'install' => $packages->install(),
            'update' => $packages->update($arguments[0] ?? null),
            'remove' => $packages->remove($arguments[0]),
            'verify' => $packages->verify(),
        });

        return 0;
    }

    private function version(): int
    {
        self::say(STDOUT, 'pep ' . self::VERSION . "\n");

        return 0;
    }

    private function guide(string $word): int
    {
        if (str_starts_with($word, '@')) {
            [$name, $about] = explode(' ', substr($word, 1), 2) + [1 => ''];
            self::say(STDOUT, Guide::ofPackage($name, $about));

            return 0;
        }
        $guide = new Guide((string) file_get_contents(__DIR__ . '/../docs/guide.md'));
        $text = $word === '' ? $guide->all() : $guide->about($word);
        self::say($text === null ? STDERR : STDOUT, $text ?? $guide->nothing($word));

        return $text === null ? 1 : 0;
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
        self::say($stream, self::USAGE);

        return $status;
    }

    /**
     * When the reader has gone, as with `pep guide | head`, PHP would end with the status 255. This is the status of a program that
     * the signal for a closed pipe has ended, and 1 is for an output that is not there at all.
     *
     * @param resource $stream
     */
    private static function say($stream, string $text): void
    {
        if ($text !== '' && @fwrite($stream, $text) !== strlen($text) && $stream === STDOUT) {
            exit(str_contains(error_get_last()['message'] ?? '', 'errno=9') ? 1 : 141);
        }
    }
}
