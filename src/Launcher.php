<?php

declare(strict_types=1);

namespace Ceb;

/** Runs a program from memory and leaves nothing behind. */
final class Launcher
{
    /**
     * @param list<string> $arguments
     * @return int Its exit status; 128 and the signal's number when a signal ended it, as shells do.
     */
    public static function run(string $program, array $arguments): int
    {
        $directory = self::directory();
        $file = "{$directory}/program";
        try {
            if (file_put_contents($file, $program) !== strlen($program) || !chmod($file, 0o700)) {
                throw new \RuntimeException("Cannot write the program to {$directory}.");
            }

            return self::start($file, $arguments);
        } finally {
            @unlink($file);
            @rmdir($directory);
        }
    }

    private static function directory(): string
    {
        foreach (['/dev/shm', sys_get_temp_dir()] as $parent) {
            $directory = $parent . '/ceb-' . bin2hex(random_bytes(8));
            if (is_writable($parent) && @mkdir($directory, 0o700)) {
                return $directory;
            }
        }

        throw new \RuntimeException('Found no place in memory to run the program from.');
    }

    /** @param list<string> $arguments */
    private static function start(string $file, array $arguments): int
    {
        $child = pcntl_fork();
        if ($child === -1) {
            throw new \RuntimeException('Linux could not start another process.');
        }
        if ($child === 0) {
            @pcntl_exec($file, $arguments);
            fwrite(STDERR, "Linux refused to run {$file}. Is /dev/shm mounted with noexec?\n");
            // Not exit(): the files belong to the parent, which is still in run().
            posix_kill(posix_getpid(), SIGKILL);
        }

        // Outlive the program, so that its file is removed. The terminal sends Ctrl+C to both.
        pcntl_async_signals(true);
        pcntl_signal(SIGINT, static function (): void {}, false);
        pcntl_signal(SIGTERM, static fn() => posix_kill($child, SIGTERM), false);
        do {
            $done = pcntl_waitpid($child, $status);
        } while ($done === -1 && pcntl_get_last_error() === PCNTL_EINTR);

        return pcntl_wifsignaled($status) ? 128 + pcntl_wtermsig($status) : pcntl_wexitstatus($status);
    }
}
