<?php

declare(strict_types=1);

namespace Pep;

/** A file whose tests are run beside those of others: first a process compiles it, and then it is one. See TestRun. */
final class TestedFile
{
    /** The program, from when it is compiled until it runs. */
    public ?string $program = null;

    /** @var list<Problem> */
    public array $problems = [];

    public bool $hasTests = false;
    public bool $isOver = false;

    /** What came from the process and was not used yet. */
    public string $text = '';

    /** The process that compiles it, if one does. */
    private ?int $compiler = null;

    /** @var ?resource The program, while it runs. */
    private $process = null;

    /** @var ?resource What the process says. */
    private $stream = null;

    /** Where the program runs from. It removes itself from there. */
    private string $place = '';

    /** Starts to compile it. */
    public function __construct(public readonly string $path)
    {
        $compiler = Compiler::ofFile($path, true, true);
        $compiler->prepare();
        $this->place = Launcher::place();
        [$this->stream, $other] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0) ?: throw new \RuntimeException('Linux gives no more sockets.');
        $this->compiler = pcntl_fork();
        if ($this->compiler === 0) {
            fwrite($other, self::compiled($compiler, $this->place));
            exit(0);
        }
        if ($this->compiler < 0) {
            throw new \RuntimeException('Linux gives no more processes.');
        }
        fclose($other);
    }

    public function isCompiling(): bool
    {
        return $this->compiler !== null;
    }

    public function isRunning(): bool
    {
        return $this->process !== null;
    }

    /**
     * @param list<string> $arguments
     * @param bool $isTogether Whether what it writes to standard error is to come with the rest, in the order in which it does.
     */
    public function start(array $arguments, bool $isTogether): void
    {
        [$this->process, $this->stream] = Launcher::beside($this->program ?? '', $this->place, $arguments, $isTogether);
        $this->program = null;
    }

    /** Takes what can be shown: all but the last line, which may be the one about all of its tests. */
    public function shown(): string
    {
        $end = strrpos(substr($this->text, 0, -1), "\n");
        $shown = $end === false ? '' : substr($this->text, 0, $end + 1);
        $this->text = substr($this->text, strlen($shown));

        return $shown;
    }

    /**
     * Waits until one of them has something to say, and takes it.
     *
     * @param array<int, self> $files
     */
    public static function read(array $files): void
    {
        $streams = array_filter(array_map(static fn(self $file) => $file->stream, $files));
        $none = null;
        if (@stream_select($streams, $none, $none, null) === false) {
            return;
        }
        foreach (array_keys($streams) as $number) {
            $file = $files[$number];
            $text = (string) fread($file->stream, 1 << 20);
            $file->text .= $text;
            if ($text === '' && feof($file->stream)) {
                $file->end();
            }
        }
    }

    /** The process has said all. */
    private function end(): void
    {
        fclose($this->stream);
        $this->stream = null;
        if ($this->process !== null) {
            Launcher::ended(proc_close($this->process), $this->place);
            $this->process = null;
            $this->isOver = true;
            return;
        }
        pcntl_waitpid($this->compiler, $status);
        $this->compiler = null;
        $result = @unserialize($this->text, ['allowed_classes' => false]);
        $this->text = '';
        if (!is_array($result)) {
            throw new \RuntimeException("{$this->path} could not be compiled, as the compiler broke off.");
        }
        if (isset($result['refused'])) {
            throw new \RuntimeException($result['refused']);
        }
        $this->program = $result['program'];
        $this->problems = array_map(static fn(array $one): Problem => new Problem(new Position($one[0], $one[1], $one[2]), $one[3], $one[4]), $result['problems']);
        $this->hasTests = $this->program !== null;
        $this->isOver = !$this->hasTests;
    }

    /** What the compiling process says: the program if there are tests, or the mistakes. */
    private static function compiled(Compiler $compiler, string $place): string
    {
        try {
            $problems = $compiler->check();
            $program = $problems === [] && $compiler->hasTests() ? $compiler->compile($place) : null;
        } catch (\RuntimeException $error) {
            return serialize(['refused' => $error->getMessage()]);
        }

        return serialize([
            'program' => is_string($program) ? $program : null,
            'problems' => array_map(static fn(Problem $one): array => [$one->position->line, $one->position->column, $one->position->file, $one->getMessage(), $one->write], $problems),
        ]);
    }
}
