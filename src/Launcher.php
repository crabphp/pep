<?php

declare(strict_types=1);

namespace Pep;

/** Runs a program from memory, in the place of this process, and leaves nothing behind. */
final class Launcher
{
    /** Signals that would end this process between writing the program and its removing itself. */
    private const array ENDING = [SIGHUP, SIGINT, SIGQUIT, SIGTERM];

    /** Where to run a program from. Nothing is there yet. */
    public static function place(): string
    {
        foreach (['/dev/shm', sys_get_temp_dir()] as $directory) {
            if (is_dir($directory) && is_writable($directory)) {
                return $directory . '/pep-' . bin2hex(random_bytes(8));
            }
        }

        throw new \RuntimeException('Found no place in memory to run the program from.');
    }

    /**
     * Never returns: signals, the exit status and the terminal are the program's own from here on.
     *
     * @param string $program Compiled to remove $file when it starts, and to let signals through then.
     * @param list<string> $arguments
     */
    public static function start(string $program, string $file, array $arguments): never
    {
        // PHP ignores this one, and the program would inherit that.
        pcntl_signal(SIGPIPE, SIG_DFL);
        pcntl_sigprocmask(SIG_BLOCK, self::ENDING);
        $umask = umask(0o077);
        $handle = @fopen($file, 'x');
        $written = $handle !== false && @fwrite($handle, $program) === strlen($program) && fclose($handle);
        if ($written && chmod($file, 0o700)) {
            // Files that the program makes are for the user to decide about.
            umask($umask);
            @pcntl_exec($file, $arguments);
        }
        @unlink($file);
        pcntl_sigprocmask(SIG_UNBLOCK, self::ENDING);

        throw new \RuntimeException($written
            ? "Linux refused to run {$file}. Is its directory mounted with noexec?"
            : "Cannot write the program to {$file}.");
    }
}
