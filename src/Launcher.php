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
     * Starts it beside this process, which goes on.
     *
     * @param string $program Compiled as for start().
     * @param list<string> $arguments
     * @param bool $isTogether Whether what it writes to standard error comes in the same stream, and nothing goes in.
     * @return array{resource, resource} The process, and what it prints. Its exit status is for ended().
     */
    public static function beside(string $program, string $file, array $arguments, bool $isTogether): array
    {
        $command = Target::command($file, $arguments);
        pcntl_sigprocmask(SIG_BLOCK, self::ENDING);
        $written = self::write($program, $file);
        $streams = [1 => ['pipe', 'w']] + ($isTogether ? [0 => ['file', '/dev/null', 'r'], 2 => ['redirect', 1]] : []);
        $process = $written ? @proc_open($command, $streams, $pipes) : false;
        pcntl_sigprocmask(SIG_UNBLOCK, self::ENDING);
        if ($process === false) {
            @unlink($file);
            throw new \RuntimeException(self::refused($written, $file));
        }

        return [$process, $pipes[1]];
    }

    /** Whether it ever started shows only at its end: then it is still there. */
    public static function ended(int $status, string $file): void
    {
        if ($status === 127 && @unlink($file)) {
            throw new \RuntimeException(self::refused(true, $file));
        }
    }

    private static function write(string $program, string $file): bool
    {
        $umask = umask(0o077);
        $handle = @fopen($file, 'x');
        $isWritten = $handle !== false && @fwrite($handle, $program) === strlen($program) && fclose($handle) && chmod($file, 0o700);
        // Files that the program makes are for the user to decide about.
        umask($umask);

        return $isWritten;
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
        $command = Target::command($file, $arguments);
        pcntl_sigprocmask(SIG_BLOCK, self::ENDING);
        $written = self::write($program, $file);
        if ($written) {
            $path = array_shift($command);
            @pcntl_exec($path, $command);
        }
        @unlink($file);
        pcntl_sigprocmask(SIG_UNBLOCK, self::ENDING);

        throw new \RuntimeException(self::refused($written, $file));
    }

    private static function refused(bool $isWritten, string $file): string
    {
        return $isWritten
            ? "Linux refused to run {$file}. Is its directory mounted with noexec?"
            : "Cannot write the program to {$file}.";
    }
}
