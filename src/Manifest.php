<?php

declare(strict_types=1);

namespace Pep;

/** What a `pep.json` says: the packages that a project uses, and of a package also its name and where its files are. */
final readonly class Manifest
{
    /** What a package may be called. That it is a name of one folder keeps it where the packages are. */
    public const string NAME = '[a-z][a-z0-9-]*';

    private const string EXAMPLE = '{"name": "money", "packages": {"dates": "https://github.com/dau/dates@v1.0.0"}}';

    /**
     * @param string $folder Where the files are that others use, empty for the top.
     * @param array<string, string> $packages The address and the version of each by its name, as `https://github.com/dau/dates@v1.0.0`.
     */
    private function __construct(
        public ?string $name,
        public string $folder,
        public array $packages,
    ) {}

    /** @param string $shown What the file is called in messages. */
    public static function read(string $path, string $shown): self
    {
        $text = @file_get_contents($path);
        $all = $text === false ? null : json_decode($text, true);
        $refuse = static fn(string $problem): \RuntimeException => new \RuntimeException("{$shown}: {$problem} It is written like this: " . self::EXAMPLE);
        if (!is_array($all) || ($all !== [] && array_is_list($all)) || ltrim($text)[0] !== '{') {
            throw $refuse($text === false ? 'It cannot be read.' : 'This is not a JSON object.');
        }
        $other = array_key_first(array_diff_key($all, ['name' => 0, 'folder' => 0, 'packages' => 0]));
        if ($other !== null) {
            throw $refuse("It has `{$other}`, and can only have `name`, `folder` and `packages`.");
        }
        $name = $all['name'] ?? null;
        if ($name !== null && !self::isName($name)) {
            throw $refuse('The `name` is a word of small letters, numbers and `-` that starts with a letter.');
        }
        $folder = $all['folder'] ?? '';
        if (!is_string($folder) || preg_match('~^(?:(?!\.\.?(?:/|$))[^/\x00-\x1f]+(?:/(?!$)|$))*$~D', $folder) !== 1) {
            throw $refuse('The `folder` is one in the package, such as `src`, without `..`, and without a `/` before or after it.');
        }
        $packages = $all['packages'] ?? [];
        if (!is_array($packages)) {
            throw $refuse('The `packages` are an object.');
        }
        foreach ($packages as $called => $from) {
            if (!self::isName($called)) {
                throw $refuse("`{$called}` cannot be the name of a package: that is a word of small letters, numbers and `-` that starts with a letter.");
            }
            if (!is_string($from) || Git::parts($from)[1] === null) {
                throw $refuse("The package `{$called}` needs an address and a version.");
            }
        }

        return new self($name, $folder, $packages);
    }

    /**
     * Writes these packages into a file, and leaves the rest of it as it is.
     *
     * @param array<string, string> $packages
     */
    public static function write(string $path, array $packages): void
    {
        ksort($packages);
        $all = is_file($path) ? (array) json_decode((string) @file_get_contents($path), true) : [];
        self::put($path, ['packages' => (object) $packages] + $all, array_keys($all));
    }

    /**
     * @param array<string, mixed> $all
     * @param list<string|int> $order The names that come first.
     */
    public static function put(string $path, array $all, array $order = []): void
    {
        $all = array_replace(array_intersect_key(array_flip($order), $all), $all);
        $text = json_encode($all, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        // Renamed into place, so that a failed write never leaves half a file.
        if (@file_put_contents("{$path}.new", $text) !== strlen($text) || !@rename("{$path}.new", $path)) {
            @unlink("{$path}.new");
            throw new \RuntimeException("Cannot write {$path}.");
        }
    }

    private static function isName(mixed $name): bool
    {
        return is_string($name) && preg_match('/^' . self::NAME . '$/D', $name) === 1;
    }
}
