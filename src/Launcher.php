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
     * Runs it beside this process, for more than one after the other.
     *
     * @param string $program Compiled as for start().
     * @param list<string> $arguments
     * @param \Closure(string): void $line Gets each line that the program prints.
     * @return int Its exit status.
     */
    public static function run(string $program, string $file, array $arguments, \Closure $line): int
    {
        pcntl_signal(SIGPIPE, SIG_DFL);
        pcntl_sigprocmask(SIG_BLOCK, self::ENDING);
        $written = self::write($program, $file);
        $process = $written ? @proc_open([$file, ...$arguments], [1 => ['pipe', 'w']], $pipes) : false;
        pcntl_sigprocmask(SIG_UNBLOCK, self::ENDING);
        while ($process !== false && ($text = fgets($pipes[1])) !== false) {
            $line($text);
        }
        $status = $process === false ? 127 : proc_close($process);
        // It is still there only when the program never started.
        if ($status === 127 && @unlink($file) || !$written) {
            throw new \RuntimeException(self::refused($written, $file));
        }

        return $status;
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
        pcntl_sigprocmask(SIG_BLOCK, self::ENDING);
        $written = self::write($program, $file);
        if ($written) {
            @pcntl_exec($file, $arguments);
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
