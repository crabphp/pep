<?php

declare(strict_types=1);

namespace Pep;

/**
 * Where the packages of a program are: in `packages/` beside the `pep.json` in the folder of the file that is started, or in the first
 * one above it that has one. A file in a package that is started itself belongs to the project around it.
 *
 * Nothing is fetched here. Of the lock file it only looks whether `packages/` was made from it, by the copy in there.
 */
final class Project
{
    public const string PACKAGES = 'packages';
    public const string LOCK = 'pep.lock';

    /** Its full path, or null when there is no `pep.json`. */
    public readonly ?string $folder;

    /** The package that the file which is started is in. */
    public readonly ?string $package;

    /** The way from the folder of that file to the one of the project, such as `../`. */
    private readonly string $up;

    /** @var array<string, Manifest> By the name of the package, and that of the project by an empty one. */
    private array $manifests = [];

    private bool $isInstalled = false;

    /** @param string $main The file that is started. It does not have to be there. */
    public function __construct(private readonly string $main)
    {
        foreach (Uses::folders($main) as $up => $folder) {
            if (!is_file("{$folder}/pep.json")) {
                continue;
            }
            $around = dirname($folder, 2);
            $isPackage = basename(dirname($folder)) === self::PACKAGES && is_file("{$around}/pep.json");
            $this->folder = $isPackage ? $around : $folder;
            $this->package = $isPackage ? basename($folder) : null;
            $this->up = $isPackage ? "{$up}../../" : $up;
            return;
        }
        $this->folder = $this->package = null;
        $this->up = '';
    }

    /** The full path of the folder that a file of this package cannot leave. Null for a file of the project. */
    public function top(?string $package): ?string
    {
        return $package === null ? null : "{$this->folder}/" . self::PACKAGES . "/{$package}";
    }

    /**
     * The file that `@shop/users` means.
     *
     * @param ?string $user The package of the file that names it.
     * @return array{string, string} Its path, and the name of its package.
     */
    public function file(string $path, ?string $user, Position $position): array
    {
        if (preg_match('~^@(' . Manifest::NAME . ')((?:/(?!\.\.?(?:/|$))[^/]+)*)$~D', $path, $found) !== 1) {
            throw new Problem($position, 'After the `@` come the name of a package and the path of a file in it, with one `/` between them and no `..`.', 'use "@shop/users"');
        }
        [, $name, $file] = $found;
        if ($this->folder === null) {
            throw new Problem($position, "There is no package `{$name}`, as there is no `pep.json` in the folder of the file that is started or above it. `pep add <git address>` in the folder of your project gets one.");
        }
        if (!isset($this->manifest($user)->packages[$name])) {
            throw new Problem($position, $user === null
                ? "The `pep.json` of this project does not name a package `{$name}`. `pep add <git address>` gets one."
                : "The package `{$user}` uses `{$name}`, and its `pep.json` does not name it.");
        }
        $this->needInstalled($name, $position);
        $target = $this->target($name, $file);
        if ($file === '' || !is_file($target)) {
            $names = $this->files($name);
            $near = Program::nearest(ltrim($file, '/'), $names) ?? (count($names) === 1 ? $names[0] : null);
            throw new Problem(
                $position,
                ($file === '' ? "After the name of a package comes a file of it. `{$name}` has " : "The package `{$name}` has no file `" . substr($file, 1) . '`. It has ')
                    . ($names === [] ? 'none.' : implode(', ', array_map(static fn(string $one): string => "`{$one}`", array_slice($names, 0, 12))) . (count($names) > 12 ? ' and ' . count($names) - 12 . ' more.' : '.')),
                $near === null ? null : "use \"@{$name}/{$near}\"",
            );
        }

        return [$target, $name];
    }

    /** Refuses a file that is there, where its user must not reach it. */
    public function refuse(string $target, ?string $user, string $path, Position $position): void
    {
        $real = $this->folder === null ? false : realpath($target);
        if ($real === false) {
            return;
        }
        $packages = realpath($this->folder) . '/' . self::PACKAGES . '/';
        if ($user !== null) {
            if (!str_starts_with($real, "{$packages}{$user}/")) {
                throw new Problem($position, "`{$path}` leads out of the package `{$user}`. It can use its own files, and those of packages that its `pep.json` names.");
            }
        } elseif (preg_match('~^' . preg_quote($packages, '~') . '(' . Manifest::NAME . ')/(.+)\.pep$~D', $real, $found) === 1 && is_file("{$packages}{$found[1]}/pep.json")) {
            $folder = $this->manifest($found[1])->folder;
            $file = $folder === '' ? $found[2] : (str_starts_with($found[2], "{$folder}/") ? substr($found[2], strlen($folder) + 1) : null);
            throw new Problem($position, "This is a file of the package `{$found[1]}`" . ($file === null ? ', which gives others only those in its folder `' . $folder . '`.' : ', and named with its `@`.'), $file === null ? null : "use \"@{$found[1]}/{$file}\"");
        }
    }

    /** What to write for `/shop/users`, when `shop` is a package that has this file. */
    public function offered(string $path, ?string $user): ?string
    {
        [$name, $file] = explode('/', ltrim($path, '/'), 2) + [1 => ''];

        return $this->folder !== null && $file !== '' && isset($this->manifest($user)->packages[$name]) && is_file($this->folderOf($name) . '/pep.json') && is_file($this->target($name, "/{$file}")) ? "use \"@{$name}/{$file}\"" : null;
    }

    /** @return list<string> The files that a package has for others, as they are named after it. */
    public function files(string $name): array
    {
        $folder = rtrim($this->folderOf($name) . "/{$this->manifest($name)->folder}", '/') . '/';

        return array_map(static fn(string $path): string => substr($path, strlen($folder), -4), Cli::filesBelow($folder));
    }

    /** Where a package is. */
    public function folderOf(string $name): string
    {
        return "{$this->folder}/" . self::PACKAGES . "/{$name}";
    }

    /** @param ?string $package Null for the project itself. */
    public function manifest(?string $package): Manifest
    {
        $inside = $package === null ? '' : self::PACKAGES . "/{$package}/";

        return $this->manifests[$package ?? ''] ??= Manifest::read("{$this->folder}/{$inside}pep.json", "{$inside}pep.json");
    }

    /** @param ?Position $position Where a file names it. */
    public function needInstalled(string $name, ?Position $position = null): void
    {
        $lock = "{$this->folder}/" . self::LOCK;
        $this->isInstalled = $this->isInstalled || (is_file($lock) && ($text = @file_get_contents($lock)) !== false && $text === @file_get_contents("{$this->folder}/" . self::PACKAGES . '/' . self::LOCK));
        if (!$this->isInstalled) {
            throw new NotInstalled(is_dir($this->folderOf($name))
                ? 'The packages in `packages` are not those that `pep.lock` names. Run `pep install`.'
                : "The package `{$name}` is not in the folder `packages`. Run `pep install`.", $position);
        }
        if (!is_file($this->folderOf($name) . '/pep.json')) {
            throw new NotInstalled("The package `{$name}` is not in the folder `packages`. Run `pep install`.", $position);
        }
    }

    /** As it is shown, from where the program was started. */
    private function target(string $name, string $file): string
    {
        $folder = $this->manifest($name)->folder;

        return Uses::path($this->main, $this->up . self::PACKAGES . "/{$name}" . ($folder === '' ? '' : "/{$folder}") . $file);
    }
}
