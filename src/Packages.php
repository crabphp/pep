<?php

declare(strict_types=1);

namespace Pep;

/**
 * `pep add`, `install`, `update`, `remove` and `verify`: what is in `packages/`, `pep.lock` and the `packages` of `pep.json`.
 *
 * All that a command needs is fetched beside the packages first. Only when nothing is wrong with any of it do the files of the project
 * change, `packages/pep.lock` as the last: while that is not the same as `pep.lock`, nothing is built, and `pep install` puts it right.
 */
final class Packages
{
    /** What is in each file of the packages, in lines as `sha256sum` writes them. It is only for saying which file is another one now. */
    private const string FILES = Project::PACKAGES . '/.files';

    /** How many of those a message names. */
    private const int SHOWN = 10;

    private readonly string $folder;
    private readonly string $packages;
    private readonly string $workspace;
    private readonly Git $git;

    /** The way from the folder of the project to where the command was given. */
    private readonly string $here;

    /** @var array<string, array{from: string, commit: string, content: string}> What `pep.lock` says, by the name of the package. */
    private array $locked;

    /** @var array<string, array{from: string, commit: string, content: string}> What was put into `packages`. */
    private array $installed;

    /** @var array<string, array{string, Manifest, string}> The folder of each commit that was fetched, its pep.json and its content. */
    private array $fetched = [];

    /** @var array<string, array{?string, array<string, string>}> By address, see Git::versions(). */
    private array $versions = [];

    /** @var list<string> */
    private array $notes = [];

    public function __construct()
    {
        $here = (string) getcwd();
        $this->folder = new Project("{$here}/pep.json")->folder ?? $here;
        $this->here = $here === $this->folder ? '.' : './' . substr($here, strlen(rtrim($this->folder, '/')) + 1);
        $this->packages = "{$this->folder}/" . Project::PACKAGES;
        $this->workspace = "{$this->packages}/.new";
        $this->git = new Git($this->folder);
        $this->locked = $this->lock(Project::LOCK);
        $this->installed = $this->lock(Project::PACKAGES . '/' . Project::LOCK);
    }

    /** The `as` for a file whose name cannot stand in a program as it is. */
    private static function called(string $file, string $package): string
    {
        if (in_array($file, Lexer::MODULES, true)) {
            return " as {$file}Of" . ucfirst($package);
        }
        if (preg_match('/^[a-z_][A-Za-z0-9_]*$/', $file) === 1 && !in_array($file, Lexer::KEYWORDS, true)) {
            return '';
        }
        $words = preg_split('/[^A-Za-z0-9]+/', "{$package} {$file}", -1, PREG_SPLIT_NO_EMPTY);
        $name = lcfirst(implode('', array_map(ucfirst(...), $words)));

        return ' as ' . (preg_match('/^[a-z]/', $name) === 1 ? $name : "file{$name}");
    }

    public function add(string $from): string
    {
        [$address, $version] = Git::parts($from);
        Git::check($address);
        $address = Git::isPath($address) ? self::under($this->here, $address) : $address;
        $wishes = $this->wishes();

        return $this->working(function () use ($address, $version, $wishes): string {
            [$version, $commit] = $this->version($address, $version);
            $name = $this->fetch($address, $commit)[1]->name;
            $wishes[$name] = "{$address}@{$version}";
            $lines = $this->put($this->resolve($wishes), $wishes);
            $files = new Project("{$this->folder}/pep.json")->files($name);
            $lines[] = $files === []
                ? "It has no file that others can use."
                : 'A file uses it with `use "@' . $name . '/' . ($file = in_array($name, $files, true) ? $name : $files[0]) . '"' . self::called(basename($file), $name) . '`, and `pep guide @' . $name . '` says what it has.';
            $others = array_values(array_filter(array_keys(self::sums("{$this->packages}/{$name}")), static fn(int|string $path): bool => !str_ends_with((string) $path, '.pep') && $path !== 'pep.json' && $path !== Project::LOCK && $path !== 'README.md'));
            if ($others !== []) {
                $lines[] = (count($others) === 1 ? "1 file of it is no Pep file: `{$others[0]}`." : count($others) . " files of it are no Pep files, such as `{$others[0]}`.") . " Pep has put that into packages/{$name} too, and does nothing with it.";
            }

            return self::text($lines);
        });
    }

    public function install(): string
    {
        $wishes = $this->wishes();
        if ($this->locked === [] && $wishes === []) {
            return "The `pep.json` of this project names no packages.\n";
        }
        foreach ($this->locked === [] ? [] : $wishes as $name => $from) {
            $locked = $this->locked[$name]['from'] ?? null;
            if ($locked === null || !self::isSame($locked, $from)) {
                throw new \RuntimeException("`pep.json` names {$name} as {$from}, and `pep.lock` " . ($locked === null ? 'does not have it' : "has {$locked}") . ". Run `pep add {$from}`.");
            }
        }

        return $this->working(function () use ($wishes): string {
            $lock = $this->resolve($wishes);
            if ($this->locked !== [] && $lock !== $this->locked) {
                throw new \RuntimeException('`pep.lock` does not have the packages that `pep.json` and they themselves ask for. Delete `pep.lock` and run `pep install`, which writes a new one.');
            }
            $lines = $this->put($lock, $wishes);
            $count = count($lock);
            $lines[] = $count === 1 ? '1 package is as `pep.lock` says.' : "{$count} packages are as `pep.lock` says.";

            return self::text($lines);
        });
    }

    /** @param ?string $only The name of one, or null for all. */
    public function update(?string $only): string
    {
        $wishes = $this->wishes();
        $only === null || $this->needNamed($wishes, $only);

        return $this->working(function () use ($wishes, $only): string {
            $before = $wishes;
            foreach ($only === null ? $wishes : [$only => $wishes[$only]] as $name => $from) {
                [$address, $version] = Git::parts($from);
                [$newest] = $this->version($address, null);
                // One before a version, such as v2.0.0-beta, is newer than the last whole one.
                if (Git::isCommit((string) $version) || Git::isCommit($newest) || version_compare(ltrim($newest, 'v'), ltrim((string) $version, 'v'), '>')) {
                    $wishes[$name] = "{$address}@{$newest}";
                }
            }
            $lines = $this->put($this->resolve($wishes), $wishes);
            foreach ($only === null ? $wishes : [$only => $wishes[$only]] as $name => $from) {
                $from === $before[$name] && $lines[] = "{$name} " . self::shown($from) . ' is the newest.';
            }

            return self::text($lines) ?: "The `pep.json` of this project names no packages.\n";
        });
    }

    public function remove(string $name): string
    {
        $wishes = $this->wishes();
        $this->needNamed($wishes, $name);
        unset($wishes[$name]);

        return $this->working(function () use ($wishes, $name): string {
            $lock = $this->resolve($wishes);
            $lines = $this->put($lock, $wishes);
            if (isset($lock[$name])) {
                $lines[] = "{$name} stays, as " . $this->user($name, $lock) . ' needs it. `pep.json` does not name it any more.';
            }

            return self::text($lines);
        });
    }

    /** Looks whether each package is what the lock file says, without the network. */
    public function verify(): string
    {
        $wrong = [];
        // A lock file that someone emptied, or took a package out of, would have nothing wrong in it.
        foreach ($this->wishes() as $name => $from) {
            $locked = $this->locked[$name]['from'] ?? null;
            if ($locked === null || !self::isSame($locked, $from)) {
                $wrong[] = "`pep.json` names {$name} as {$from}, and `pep.lock` " . ($locked === null ? 'does not have it' : "has {$locked}") . ". Run `pep add {$from}`.";
            }
        }
        foreach ($this->locked as $name => $one) {
            $content = is_dir("{$this->packages}/{$name}") ? $this->content($name) : null;
            if ($content !== $one['content']) {
                $wrong[] = $content === null ? "packages/{$name} is missing. Run `pep install`."
                    : ($content === ($this->installed[$name]['content'] ?? null) ? "packages/{$name} is another version than the one in `pep.lock`. Run `pep install`."
                    : "packages/{$name} is not what `pep.lock` says{$this->differences($name)} Delete the folder and run `pep install`.");
            }
        }
        if ($wrong === [] && $this->installed !== $this->locked) {
            // Each folder is right, and still a program would not be built.
            $wrong[] = 'The packages in `packages` are not those that `pep.lock` names. Run `pep install`.';
        }
        if ($wrong !== []) {
            throw new \RuntimeException(implode("\n", $wrong));
        }
        $count = count($this->locked);

        return $count === 0 ? "There is no `pep.lock` with packages here.\n" : ($count === 1 ? "1 package is what `pep.lock` says.\n" : "{$count} packages are what `pep.lock` says.\n");
    }

    /**
     * What is in a folder, as one number: the SHA-256 of a line for each file, with its path and the SHA-256 of what is in it. A link has
     * a line that no package has.
     */
    public static function contentOf(string $folder): string
    {
        return self::contentOfAll(self::sums($folder));
    }

    /** @param array<string, string> $sums */
    private static function contentOfAll(array $sums): string
    {
        $lines = array_map(static fn(int|string $path, string $sum): string => "{$path}\0{$sum}\n", array_keys($sums), $sums);
        sort($lines, SORT_STRING);

        return hash('sha256', implode('', $lines));
    }

    /** @return array<string, string> The SHA-256 of each file below a folder, by its path. */
    private static function sums(string $folder): array
    {
        $sums = [];
        $look = static function (string $below) use (&$look, &$sums, $folder): void {
            foreach (@scandir("{$folder}/{$below}") ?: [] as $name) {
                $path = "{$below}{$name}";
                if ($name === '.' || $name === '..') {
                    continue;
                }
                if (is_link("{$folder}/{$path}")) {
                    $sums[$path] = 'link';
                } elseif (is_dir("{$folder}/{$path}")) {
                    $look("{$path}/");
                } else {
                    $sums[$path] = @hash_file('sha256', "{$folder}/{$path}") ?: 'unreadable';
                }
            }
        };
        $look('');
        ksort($sums, SORT_STRING);

        return $sums;
    }

    /** What is not as it was put there, as the middle of a message: `: changed `a.pep`, added `b.pep`.` */
    private function differences(string $name): string
    {
        $folder = "{$this->packages}/{$name}";
        if (is_link($this->packages) || is_link($folder)) {
            return ': it is a link.';
        }
        preg_match_all('~^([0-9a-f]{64})  ' . $name . '/(.+)$~m', (string) @file_get_contents("{$this->folder}/" . self::FILES), $found);
        $before = array_combine($found[2], $found[1]);
        // One that somebody has changed, or of another version of `pep`, says nothing.
        if (self::contentOfAll($before) !== ($this->installed[$name]['content'] ?? null)) {
            return ': a file in it was changed, added or deleted.';
        }
        $now = self::sums($folder);
        $all = [];
        foreach ($before + $now as $path => $_) {
            if (($before[$path] ?? null) !== ($now[$path] ?? null)) {
                $all[$path] = (!isset($before[$path]) ? 'added' : (isset($now[$path]) ? 'changed' : 'deleted')) . " `{$path}`";
            }
        }
        ksort($all, SORT_STRING);
        $more = count($all) - self::SHOWN;

        return ': ' . implode(', ', array_slice($all, 0, self::SHOWN)) . ($more > 0 ? " and {$more} more." : '.');
    }

    /** @return array<string, string> */
    private function wishes(): array
    {
        $path = "{$this->folder}/pep.json";

        return is_file($path) ? Manifest::read($path, 'pep.json')->packages : [];
    }

    /** @param array<string, string> $wishes */
    private function needNamed(array $wishes, string $name): void
    {
        if (!isset($wishes[$name])) {
            throw new \RuntimeException("The `pep.json` of this project does not name a package `{$name}`. " . match (true) {
                isset($this->locked[$name]) => "It is here because {$this->user($name, $this->locked)} needs it.",
                $wishes === [] => 'It names none.',
                default => 'It has ' . implode(', ', array_map(static fn(string $one): string => "`{$one}`", array_keys($wishes))) . '.',
            });
        }
    }

    /**
     * All packages that these need, with one version of each. What the project names itself counts, and among
     * the packages nobody is right: then the project has to say.
     *
     * @param array<string, string> $wishes
     * @return array<string, array{from: string, commit: string, content: string}>
     */
    private function resolve(array $wishes): array
    {
        $this->notes = [];
        $lock = $by = [];
        $open = array_map(static fn(string $name): array => [$name, $wishes[$name], null, []], array_keys($wishes));
        while ($open !== []) {
            [$name, $from, $user, $tested] = array_shift($open);
            if (isset($lock[$name])) {
                if (!self::isSame($lock[$name]['from'], $from)) {
                    if (!isset($wishes[$name])) {
                        throw new \RuntimeException("{$by[$name]} needs {$name} as {$lock[$name]['from']}, and {$user} needs it as {$from}. A program has one version of each package, so choose one: `pep add {$from}` or `pep add {$lock[$name]['from']}`.");
                    }
                    $this->notes[] = "{$user} asks for {$name} as {$from}, and gets the one that `pep.json` names: {$lock[$name]['from']}";
                }
                continue;
            }
            $with = isset($tested[$name]) && self::isSame($tested[$name]['from'], $from) ? $tested[$name] : null;
            [$lock[$name], $manifest] = $this->get($name, $from, $user, $with);
            $by[$name] = $user;
            [$address] = Git::parts($from);
            // What the package that the project names was tested with counts before what those that it needs say.
            $tested += $this->shipped($name, $lock[$name], $address);
            foreach ($manifest->packages as $needed => $needs) {
                [$path, $version] = Git::parts($needs);
                if (Git::isPath($path)) {
                    if (!Git::isPath($address)) {
                        throw new \RuntimeException("{$name} needs {$needed} from `{$path}`, a folder of whoever wrote it. Its `pep.json` has to name an address that others can reach.");
                    }
                    $path = self::under($address, $path);
                }
                $open[] = [$needed, "{$path}@{$version}", $name, $tested];
            }
        }
        ksort($lock);

        return $lock;
    }

    /**
     * One package, as the lock file says when that has it. It is only fetched when it is not in `packages` already.
     *
     * @return array{array{from: string, commit: string, content: string}, Manifest}
     */
    private function get(string $name, string $from, ?string $user, ?array $tested = null): array
    {
        $locked = $this->locked[$name] ?? null;
        // The lock file of the project first. Without it, the one that came with the package that needs this one: what that was tested with.
        $locked = $locked !== null && self::isSame($locked['from'], $from) ? $locked : ($tested === null ? null : ['from' => $from] + $tested);
        $from = $locked['from'] ?? $from;
        $folder = "{$this->packages}/{$name}";
        if (is_link($folder) || file_exists($folder)) {
            $content = $this->content($name);
            if ($locked !== null && $content === $locked['content']) {
                return [$locked, Manifest::read("{$folder}/pep.json", "packages/{$name}/pep.json")];
            }
            $this->refuseChanged($name, $content);
        }
        [$address, $version] = Git::parts($from);
        [, $manifest, $content] = $this->fetch($address, $commit = $locked['commit'] ?? $this->version($address, $version)[1]);
        if ($manifest->name !== $name) {
            throw new \RuntimeException(($user === null ? '`pep.json`' : $user) . " calls the package at {$address} `{$name}`, and its own name is `{$manifest->name}`.");
        }
        if ($locked !== null && $content !== $locked['content']) {
            throw new \RuntimeException("The commit {$commit} of {$address} has other files than " . (isset($this->locked[$name]) && $tested === null || $user === null ? '`pep.lock`' : "the `pep.lock` of {$user}") . " says for {$name}.");
        }

        return [['from' => $from, 'commit' => $commit, 'content' => $content], $manifest];
    }

    /**
     * The lock file that came with a package, with each address as it is from here. One that is not as `pep` writes it says nothing.
     *
     * @param array{from: string, commit: string, content: string} $one
     * @return array<string, array{from: string, commit: string, content: string}>
     */
    private function shipped(string $name, array $one, string $address): array
    {
        $folder = $this->fetched["{$address} {$one['commit']}"][0] ?? "{$this->packages}/{$name}";
        $all = json_decode((string) @file_get_contents("{$folder}/" . Project::LOCK), true);
        $tested = [];
        foreach (is_array($all) ? $all : [] as $needed => $locked) {
            if (preg_match('/^' . Manifest::NAME . '$/D', (string) $needed) !== 1 || !is_array($locked) || array_keys($locked) !== ['from', 'commit', 'content'] || $locked !== array_filter($locked, is_string(...)) || !Git::isCommit($locked['commit'])) {
                return [];
            }
            [$path, $version] = Git::parts($locked['from']);
            if ($version === null || (Git::isPath($path) && !Git::isPath($address))) {
                continue;
            }
            $tested[(string) $needed] = ['from' => (Git::isPath($path) ? self::under($address, $path) : $path) . "@{$version}"] + $locked;
        }

        return $tested;
    }

    /** Nobody loses what they have written into a package. */
    private function refuseChanged(string $name, ?string $content = null): void
    {
        if (($content ?? $this->content($name)) !== ($this->installed[$name]['content'] ?? null)) {
            throw new \RuntimeException("packages/{$name} is not what `pep` has put there{$this->differences($name)} Keep what you need of it, delete the folder and run `pep install`.");
        }
    }

    private function content(string $name): string
    {
        // Otherwise a folder somewhere else would pass for it.
        return is_link($this->packages) || is_link("{$this->packages}/{$name}") ? 'link' : self::contentOf("{$this->packages}/{$name}");
    }

    /**
     * The commit of a version, and without one the newest: the last tag, or where there is none the last commit.
     *
     * @return array{string, string}
     */
    private function version(string $address, ?string $version): array
    {
        if ($version !== null && Git::isCommit($version)) {
            return [$version, $version];
        }
        [$head, $tags] = $this->versions[$address] ??= $this->git->versions($address);
        if ($version !== null && isset($tags[$version])) {
            return [$version, $tags[$version]];
        }
        $numbered = array_filter(array_keys($tags), static fn(string|int $tag): bool => preg_match('/^v?\d+(?:\.\d+)*$/D', (string) $tag) === 1);
        usort($numbered, static fn(string|int $a, string|int $b): int => version_compare(ltrim((string) $b, 'v'), ltrim((string) $a, 'v')));
        if ($version === null && $numbered !== []) {
            return [(string) $numbered[0], $tags[$numbered[0]]];
        }
        if ($version !== null && $version !== 'HEAD') {
            $has = array_slice($numbered ?: array_keys($tags), 0, 5);
            throw new \RuntimeException("{$address} has no tag `{$version}`. " . ($has === [] ? 'It has no tags.' : 'It has ' . implode(', ', $has) . '.') . ' A version is a tag, a whole commit, or `HEAD` for the newest commit.');
        }

        return $head === null ? throw new \RuntimeException("{$address} has no commits.") : [$head, $head];
    }

    /** @return array{string, Manifest, string} */
    private function fetch(string $address, string $commit): array
    {
        return $this->fetched["{$address} {$commit}"] ??= (function () use ($address, $commit): array {
            $into = "{$this->workspace}/" . count($this->fetched);
            $this->git->fetch($address, $commit, "{$into}.git", $into);
            if (!is_file("{$into}/pep.json")) {
                throw new \RuntimeException("{$address} is no package, as it has no `pep.json` at its top. That says at least its name: {\"name\": \"money\"}");
            }
            $manifest = Manifest::read("{$into}/pep.json", "The pep.json of {$address}");
            if ($manifest->name === null) {
                throw new \RuntimeException("The pep.json of {$address} needs a `name`, such as {\"name\": \"money\"}.");
            }
            if (!is_dir("{$into}/{$manifest->folder}")) {
                throw new \RuntimeException("The pep.json of {$address} names the `folder` `{$manifest->folder}`, and there is none.");
            }

            return [$into, $manifest, self::contentOf($into)];
        })();
    }

    /**
     * Makes the project what the new lock says.
     *
     * @param array<string, array{from: string, commit: string, content: string}> $lock
     * @param array<string, string> $wishes
     * @return list<string> What has changed.
     */
    private function put(array $lock, array $wishes): array
    {
        $gone = array_filter(array_keys(array_diff_key($this->installed, $lock)), fn(string $name): bool => is_dir("{$this->packages}/{$name}"));
        foreach ($gone as $name) {
            $this->refuseChanged($name);
        }
        $lines = $this->notes;
        foreach ($lock as $name => $one) {
            $before = $this->locked[$name]['from'] ?? null;
            $isFetched = isset($this->fetched[Git::parts($one['from'])[0] . " {$one['commit']}"]);
            if ($before !== null && $before !== $one['from']) {
                $lines[] = "{$name} " . self::shown($before) . ' -> ' . self::shown($one['from']);
            } elseif ($before === null || $isFetched) {
                $lines[] = "{$name} " . self::shown($one['from']) . ' is in packages/' . $name . (isset($wishes[$name]) ? '' : ", as {$this->user($name, $lock)} needs it");
            }
        }
        foreach (array_keys(array_diff_key($this->locked, $lock)) as $name) {
            $lines[] = "{$name} is gone.";
        }

        $wishes === $this->wishes() || Manifest::write("{$this->folder}/pep.json", $wishes);
        $this->writeLock(Project::LOCK, $lock);
        foreach ([...$gone, ...array_keys($lock)] as $name) {
            $new = isset($lock[$name]) ? $this->fetched[Git::parts($lock[$name]['from'])[0] . " {$lock[$name]['commit']}"][0] ?? null : null;
            $folder = "{$this->packages}/{$name}";
            if (is_dir($folder) && ($new !== null || !isset($lock[$name]))) {
                $this->move($folder, "{$this->workspace}/{$name}.old");
            }
            if ($new !== null) {
                $this->move($new, $folder);
            }
        }
        $this->writeFiles(array_keys($lock));
        $this->writeLock(Project::PACKAGES . '/' . Project::LOCK, $lock);

        return $lines;
    }

    private function move(string $from, string $to): void
    {
        if (!@rename($from, $to)) {
            throw new \RuntimeException("Cannot move {$from} to {$to}. Run `pep install` when that is possible.");
        }
    }

    /** @param list<string> $names */
    private function writeFiles(array $names): void
    {
        $path = "{$this->folder}/" . self::FILES;
        $text = '';
        foreach ($names as $name) {
            foreach (self::sums("{$this->packages}/{$name}") as $file => $sum) {
                $text .= "{$sum}  {$name}/{$file}\n";
            }
        }
        // The packages are right without it.
        $text === '' ? @unlink($path) : @file_put_contents($path, $text);
    }

    /** @param array<string, array{from: string, commit: string, content: string}> $lock */
    private function writeLock(string $path, array $lock): void
    {
        $path = "{$this->folder}/{$path}";
        if ($lock !== []) {
            Manifest::put($path, $lock);
        } elseif (is_file($path)) {
            unlink($path);
        }
    }

    /** @return array<string, array{from: string, commit: string, content: string}> */
    private function lock(string $path): array
    {
        if (!is_file("{$this->folder}/{$path}")) {
            return [];
        }
        $text = @file_get_contents("{$this->folder}/{$path}");
        if ($text === false) {
            throw new \RuntimeException("`{$path}` cannot be read. Does this user have the right to?");
        }
        $all = json_decode($text, true);
        $isRight = is_array($all);
        foreach ($isRight ? $all : [] as $name => $one) {
            $isRight = $isRight && preg_match('/^' . Manifest::NAME . '$/D', (string) $name) === 1 && is_array($one) && array_keys($one) === ['from', 'commit', 'content']
                && $one === array_filter($one, is_string(...)) && Git::parts($one['from'])[1] !== null && Git::isCommit($one['commit']);
        }
        if (!$isRight) {
            throw new \RuntimeException("`{$path}` is not as `pep` writes it. Take the one of the last commit, or delete it and run `pep install`, which writes a new one.");
        }

        ksort($all);

        return $all;
    }

    /** @param array<string, array{from: string, commit: string, content: string}> $lock */
    private function user(string $name, array $lock): string
    {
        foreach (array_keys($lock) as $user) {
            $folder = $this->fetched[Git::parts($lock[$user]['from'])[0] . " {$lock[$user]['commit']}"][0] ?? "{$this->packages}/{$user}";
            if (is_file("{$folder}/pep.json") && isset(Manifest::read("{$folder}/pep.json", "packages/{$user}/pep.json")->packages[$name])) {
                return $user;
            }
        }

        return 'another package';
    }

    /**
     * Gives work a place for what it fetches, and leaves nothing of that.
     *
     * @param \Closure(): string $work
     */
    private function working(\Closure $work): string
    {
        if (is_link($this->packages)) {
            throw new \RuntimeException('`packages` is a link. It has to be a folder of the project itself.');
        }
        if (!is_dir($this->workspace) && !@mkdir($this->workspace, 0o777, true)) {
            throw new \RuntimeException("Cannot make the folder {$this->workspace}.");
        }
        // Two at once would take each other's files away. Linux lets go of this when the process ends.
        $lock = fopen($this->workspace . '/lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new \RuntimeException('Another `pep` is changing the packages of this project.');
        }
        try {
            self::clear($this->workspace, 'lock');

            return $work();
        } finally {
            self::clear($this->workspace);
            rmdir($this->workspace);
            // Only when it is empty.
            @rmdir($this->packages);
        }
    }

    /** Deletes what is in a folder, and follows no link. */
    private static function clear(string $folder, string $but = ''): void
    {
        foreach (array_diff(scandir($folder) ?: [], ['.', '..', $but]) as $name) {
            $path = "{$folder}/{$name}";
            if (is_dir($path) && !is_link($path)) {
                self::clear($path);
                rmdir($path);
            } else {
                unlink($path);
            }
        }
    }

    /** `../dates` from `../money` is `../dates`: a path as it is from the folder of the project. */
    private static function under(string $folder, string $path): string
    {
        $path = substr(Uses::path(($path[0] ?? '') === '/' ? '/x' : "{$folder}/x", "{$path}/"), 0, -5);

        return preg_match('~^(?:/|\.\.(?:/|$))~', $path) === 1 ? $path : ($path === '' ? '.' : "./{$path}");
    }

    private static function isSame(string $a, string $b): bool
    {
        $plain = static fn(string $from): array => array_replace(Git::parts($from), [(string) preg_replace('~/*(?:\.git)?/*$~D', '', Git::parts($from)[0])]);

        return $plain($a) === $plain($b);
    }

    /** The version, as short as it can be told. */
    private static function shown(string $from): string
    {
        $version = (string) Git::parts($from)[1];

        return Git::isCommit($version) ? substr($version, 0, 12) : $version;
    }

    /** @param list<string> $lines */
    private static function text(array $lines): string
    {
        return implode('', array_map(static fn(string $line): string => "{$line}\n", $lines));
    }
}
