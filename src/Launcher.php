<?php

declare(strict_types=1);

namespace Ceb;

/** Runs a program from memory, in the place of this process, and leaves nothing behind. */
final class Launcher
{
    /** Makes a private place for a program, and gives its file name. The file does not exist yet. */
    public static function place(): string
    {
        foreach (['/dev/shm', sys_get_temp_dir()] as $parent) {
            $directory = $parent . '/ceb-' . bin2hex(random_bytes(8));
            if (is_writable($parent) && @mkdir($directory, 0o700)) {
                return "{$directory}/program";
            }
        }

        throw new \RuntimeException('Found no place in memory to run the program from.');
    }

    /**
     * Never returns: signals, the exit status and the terminal are the program's own from here on.
     *
     * @param string $program Compiled to remove $file and its directory when it starts.
     * @param list<string> $arguments
     */
    public static function start(string $program, string $file, array $arguments): never
    {
        if (!function_exists('pcntl_exec') && !(function_exists('dl') && @dl('pcntl'))) {
            throw new \RuntimeException('`ceb run` needs PHP with pcntl. `ceb build` works without it.');
        }
        if (@file_put_contents($file, $program) !== strlen($program) || !chmod($file, 0o700)) {
            throw new \RuntimeException("Cannot write the program to {$file}.");
        }
        // PHP ignores this one, and the program would inherit that.
        pcntl_signal(SIGPIPE, SIG_DFL);
        @pcntl_exec($file, $arguments);

        throw new \RuntimeException("Linux refused to run {$file}. Is its directory mounted with noexec?");
    }

    /** For when the program never started. */
    public static function remove(string $file): void
    {
        @unlink($file);
        @rmdir(dirname($file));
    }
}
