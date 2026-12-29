<?php

declare(strict_types=1);

namespace Pep;

/**
 * What `pep add`, `pep install` and `pep update` need from `git`. It fetches a commit into an empty repository, and Pep writes the files
 * itself, one by one. So there is no checkout, and no hook, filter or submodule of anybody runs or is even looked at.
 */
final class Git
{
    /** Those that say which repository a command is about, as in a hook of one, where `pep` may have been started. */
    private const array ELSEWHERE = ['GIT_DIR', 'GIT_WORK_TREE', 'GIT_INDEX_FILE', 'GIT_OBJECT_DIRECTORY', 'GIT_ALTERNATE_OBJECT_DIRECTORIES', 'GIT_COMMON_DIR', 'GIT_NAMESPACE', 'GIT_PREFIX', 'GIT_TEMPLATE_DIR'];

    /** @param string $folder From where the addresses that are paths start. */
    public function __construct(private readonly string $folder) {}

    /** @return array{string, ?string} The address, and the version behind its last `@`: a tag, or a whole commit. */
    public static function parts(string $from): array
    {
        return preg_match('~^(.+)@([\w.+-]+)$~Ds', $from, $found) === 1 ? [$found[1], $found[2]] : [$from, null];
    }

    public static function isPath(string $address): bool
    {
        return preg_match('~^\.{0,2}(?:/|$)~', $address) === 1;
    }

    public static function isCommit(string $version): bool
    {
        return preg_match('/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/D', $version) === 1;
    }

    /** Refuses what is no address, before `git` sees it: it has forms that start a program, and options. */
    public static function check(string $address): void
    {
        if (self::isPath($address) || preg_match('~^(?:(?:https|ssh)://[^\s/-]\S*/\S+|\w[\w.-]*@\w[\w.-]*:[^\s-]\S*)$~D', $address) === 1) {
            return;
        }
        $write = match (true) {
            preg_match('~^(?:http|git)://(\S+)$~D', $address, $found) === 1, preg_match('~^(\w[\w-]*(?:\.[\w-]+)+/\S+)$~D', $address, $found) === 1 => " Write: https://{$found[1]}",
            preg_match('~^[\w-][\w./-]*$~D', $address) === 1 => " Write: ./{$address}",
            default => '',
        };
        throw new \RuntimeException("`{$address}` is no address of a package. That is one of a git repository, such as https://github.com/dau/dates or git@github.com:dau/dates, or a path that starts with `/`, `./` or `../`.{$write}");
    }

    /** For git: a path from the folder of the project, as git itself would start at the top of a repository that is around it. */
    private function target(string $address): string
    {
        return self::isPath($address) && $address[0] !== '/' ? "{$this->folder}/{$address}" : $address;
    }

    /** @return array{?string, array<string, string>} The newest commit, and that of each tag. */
    public function versions(string $address): array
    {
        self::check($address);
        $commits = [];
        foreach (array_filter(explode("\n", $this->run(['ls-remote', '--', $this->target($address), 'HEAD', 'refs/tags/*'], $address))) as $line) {
            [$commit, $name] = explode("\t", $line, 2) + [1 => ''];
            // A tag with a text of its own has a second line, with the commit that it is on.
            $commits[preg_replace('/\^\{\}$/', '', $name)] = $commit;
        }
        $tags = [];
        foreach ($commits as $name => $commit) {
            str_starts_with((string) $name, 'refs/tags/') && $tags[substr((string) $name, 10)] = $commit;
        }

        return [$commits['HEAD'] ?? null, $tags];
    }

    /**
     * Writes the files of a commit into a new folder.
     *
     * @param string $workspace A folder that is not there yet, for the repository.
     */
    public function fetch(string $address, string $commit, string $workspace, string $into): void
    {
        self::check($address);
        $this->run(['init', '-q', '--bare', '--template=', '--object-format=' . (strlen($commit) === 64 ? 'sha256' : 'sha1'), '--', $workspace], $address);
        $fetch = ["--git-dir={$workspace}", 'fetch', '-q', '--no-tags', '--no-recurse-submodules'];
        try {
            $this->run([...$fetch, '--depth=1', '--', $this->target($address), $commit], $address);
        } catch (\RuntimeException) {
            // Some servers only give what a branch or a tag is on, with all that was before it.
            $this->run([...$fetch, '--', $this->target($address), '+refs/heads/*:refs/heads/*', '+refs/tags/*:refs/tags/*'], $address);
        }
        try {
            $list = $this->run(["--git-dir={$workspace}", 'ls-tree', '-r', '-z', '--full-tree', $commit], $address);
        } catch (\RuntimeException) {
            throw new \RuntimeException("{$address} does not have the commit {$commit} any more.");
        }
        $files = [];
        foreach (array_filter(explode("\0", $list)) as $line) {
            [$about, $path] = explode("\t", $line, 2);
            [$mode, , $id] = explode(' ', $about);
            if (!in_array($mode, ['100644', '100755', '100664'], true)) {
                throw new \RuntimeException("{$address} has " . ($mode === '120000' ? "the link `{$path}`" : "another repository in it, `{$path}`") . ', and a package can only have files.');
            }
            // Git would not make some of these itself, but whoever writes a repository by hand can.
            if (preg_match('~^(?!/)(?:(?:^|/)(?!\.\.?(?:/|$)|\.git(?:/|$))[^/\x00-\x1f\x7f]+)+$~Di', $path) !== 1) {
                throw new \RuntimeException("{$address} has a file with a name that a package cannot have: " . json_encode($path, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
            }
            $files[$path] = $id;
        }
        $this->write($workspace, $files, $into, $address);
    }

    /** @param array<string, string> $files The number of the content of each, by its path. */
    private function write(string $workspace, array $files, string $into, string $address): void
    {
        $asked = "{$workspace}/asked";
        file_put_contents($asked, implode('', array_map(static fn(string $id): string => "{$id}\n", $files)));
        [$process, $contents] = $this->start(["--git-dir={$workspace}", 'cat-file', '--batch'], ['file', $asked, 'r'], ['file', '/dev/null', 'w']);
        if (!@mkdir($into, 0o777, true)) {
            throw new \RuntimeException("Cannot make the folder {$into}.");
        }
        foreach (array_keys($files) as $path) {
            $size = preg_match('/^\w+ blob (\d+)$/', (string) fgets($contents), $found) === 1 ? (int) $found[1] : throw new \RuntimeException("{$address} is not whole: `{$path}` is missing.");
            $target = "{$into}/{$path}";
            is_dir(dirname($target)) || @mkdir(dirname($target), 0o777, true);
            $file = @fopen($target, 'x');
            if ($file === false || ($size > 0 && stream_copy_to_stream($contents, $file, $size) !== $size) || !fclose($file)) {
                throw new \RuntimeException("Cannot write {$target}.");
            }
            fgetc($contents);
        }
        fclose($contents);
        proc_close($process);
    }

    /**
     * @param list<string> $arguments
     * @return string What it prints.
     */
    private function run(array $arguments, string $address): string
    {
        $errors = tmpfile() ?: throw new \RuntimeException('There is no room for a temporary file.');
        [$process, $output] = $this->start($arguments, ['file', '/dev/null', 'r'], $errors);
        $text = (string) stream_get_contents($output);
        $status = proc_close($process);
        if ($status !== 0) {
            rewind($errors);
            $said = (string) stream_get_contents($errors);
            // The first line that says why.
            $why = preg_match('/^(?:fatal|error|ERROR): (.*)$/m', $said, $found) === 1 ? $found[1] : trim((string) strtok($said, "\n"));
            // As the address was written, not as git got it.
            $why = str_replace($this->target($address), $address, $why);
            throw new \RuntimeException(self::isPath($address) && !is_dir($address[0] === '/' ? $address : "{$this->folder}/{$address}") ? "There is no folder {$address}." : "Git cannot read {$address}: {$why}");
        }

        return $text;
    }

    /**
     * @param list<string> $arguments
     * @return array{resource, resource} The process, and what it prints.
     */
    private function start(array $arguments, mixed $input, mixed $errors): array
    {
        $environment = [
            'LC_ALL' => 'C',
            // Nobody may be there to answer.
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_ALLOW_PROTOCOL' => 'https:ssh:file',
        ] + array_diff_key(getenv(), array_flip(self::ELSEWHERE));
        // Nothing goes on in the background, in a repository that is gone soon.
        $process = @proc_open(['git', '--no-replace-objects', '-c', 'core.hooksPath=/dev/null', '-c', 'gc.auto=0', '-c', 'maintenance.auto=false', ...$arguments], [$input, ['pipe', 'w'], $errors], $pipes, $this->folder, $environment);
        if ($process === false) {
            throw new \RuntimeException('Packages are fetched with `git`, and it is not installed.');
        }

        return [$process, $pipes[1]];
    }
}
