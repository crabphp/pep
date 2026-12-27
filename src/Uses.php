<?php

declare(strict_types=1);

namespace Pep;

/** What a `use` means: which file, and what it is called. */
final class Uses
{
    /**
     * @param non-empty-list<Token> $line What stands after the `use`: `"shop/users"`, or `"shop/users" as buyers`.
     * @param array<string, int> $numbers Of the files that are read already, by where they really are.
     * @param string $main The file that is started.
     * @return array{string, string, string, ?int, ?string} What it is called here, its path, what is in it, its number if it has one, and the package that it is in.
     */
    public static function read(SourceFile $file, array $line, array $numbers, string $main, Project $project): array
    {
        $position = $line[0]->position;
        if ($line[0]->kind !== TokenKind::Quote) {
            throw new Problem($position, 'The file to use stands in `"`.', "use \"{$line[0]->text}\"");
        }
        if (($line[1]->kind ?? null) !== TokenKind::Chunk || ($line[2]->kind ?? null) !== TokenKind::Quote) {
            throw new Problem($position, 'After `use` comes the path of a file, as a plain text.', 'use "users"');
        }
        $path = $line[1]->text;
        $as = $line[3] ?? null;
        if ($as !== null && $as->text !== 'as') {
            throw new Problem($as->position, "Expected `as` or the end of the line, found {$as->describe()}.", "use \"{$path}\" as other");
        }
        if ($as !== null && !isset($line[4])) {
            throw new Problem($as->position, 'After `as` comes a name for the file.', "use \"{$path}\" as other");
        }
        if (isset($line[5])) {
            throw new Problem($line[5]->position, "Expected the end of the line, found {$line[5]->describe()}.");
        }
        $write = str_ends_with($path, '.pep') ? substr($path, 0, -4) : $path;
        if ($write !== $path) {
            throw new Problem($position, 'The `.pep` of a file is not written.', "use \"{$write}\"");
        }
        $isFromRoot = $path[0] === '/';
        if ($isFromRoot && preg_match('~^(?:/(?!\.\.?(?:/|$))[^/]+)+$~D', $path) !== 1) {
            throw new Problem($position, 'After the first `/` come the names of folders and of the file, with one `/` between them and no `..`.', 'use "/shop/users"');
        }

        $package = $file->package;
        $top = $project->top($package);
        if ($path[0] === '@') {
            [$target, $package] = $project->file($path, $package, $position);
        } else {
            $target = $isFromRoot ? self::above($file->path, $path, $top) ?? throw self::notAbove($file, $path, $position, $top, $project->offered($path, $package)) : self::path($file->path, $path);
        }
        $base = basename($path);
        if (!is_file($target)) {
            if ($path === $base && in_array($base, Lexer::MODULES, true)) {
                throw new Problem($position, "`{$base}` comes with Pep, and is there without `use`. Remove this line.");
            }
            throw new Problem($position, "There is no file `{$target}`.", ($package === null ? self::fromStart($file, $path, $main) : null)
                ?? (!str_contains("/{$path}/", '/../') && self::above($file->path, $path, $top) !== null ? "use \"/{$path}\"" : $project->offered($path, $package)));
        }
        $project->refuse($target, $path[0] === '@' ? $package : $file->package, $path, $position);
        $name = self::nameFor($file, $line[4] ?? null, $path, $position);
        $source = @file_get_contents($target);
        if ($source === false) {
            throw new Problem($position, "Cannot read `{$target}`. Is this user allowed to?");
        }
        $number = $numbers[realpath($target) ?: $target] ?? null;
        if ($number === $file->number) {
            throw new Problem($position, 'This is the file itself. What is in it needs no `use`. Remove this line.');
        }
        $known = array_search($number, $file->uses, true);
        if ($number !== null && $known !== false) {
            throw new Problem($position, "This file is there already, as `{$known}`. Remove this line.");
        }
        if (isset($file->uses[$name])) {
            throw new Problem($position, "There is already a file `{$name}` here. Give this one another name with `as`.", "use \"{$path}\" as " . self::otherName($file, $path));
        }

        return [$name, $target, $source, $number, $package];
    }

    /**
     * The script that a test in this file names: `worker.pep` is in the folder of the file or the next one above it, and `../worker.pep`
     * counts from that folder. Null when there is none.
     */
    public static function script(string $file, string $name): ?string
    {
        $name = str_ends_with($name, '.pep') ? substr($name, 0, -4) : $name;
        $path = preg_match('~(?:^|/)\.\.?/~', $name) === 1 ? self::path($file, ltrim($name, '/')) : self::above($file, $name);

        return $path !== null && is_file($path) ? $path : null;
    }

    /** What a file is called in the one that uses it. */
    private static function nameFor(SourceFile $file, ?Token $given, string $path, Position $position): string
    {
        $name = $given === null ? basename($path) : $given->text;
        $write = "use \"{$path}\" as " . self::otherName($file, $path);
        if (in_array($name, Lexer::MODULES, true)) {
            throw new Problem($given->position ?? $position, "`{$name}` is a part of Pep. Give the file another name with `as`.", $write);
        }
        if (preg_match('/^[a-z_][A-Za-z0-9_]*$/', $name) !== 1 || in_array($name, Lexer::KEYWORDS, true)) {
            throw new Problem($given->position ?? $position, "`{$name}` cannot be the name of a file here: that is a word of your own that starts with a small letter. Give it one with `as`.", $write);
        }

        return $name;
    }

    /** `shop/users` could be `shopUsers`. */
    private static function otherName(SourceFile $file, string $path): string
    {
        $parts = array_slice(preg_split('/[^A-Za-z0-9]+/', $path, -1, PREG_SPLIT_NO_EMPTY) ?: [], -2);
        $name = lcfirst(implode('', array_map(ucfirst(...), $parts)));
        $isFree = static fn(string $name): bool => preg_match('/^[a-z]/', $name) === 1 && !isset($file->uses[$name]) && !in_array($name, [...Lexer::MODULES, ...Lexer::KEYWORDS], true);

        return $isFree($name) ? $name : 'other' . ucfirst($name);
    }

    /** The file that a path means, with every `..` taken out. */
    public static function path(string $file, string $path): string
    {
        $parts = [];
        foreach (explode('/', dirname($file) . "/{$path}.pep") as $index => $part) {
            if ($part === '..' && $parts !== [] && end($parts) !== '..' && $parts !== ['']) {
                array_pop($parts);
            } elseif ($part !== '.' && ($part !== '' || $index === 0)) {
                $parts[] = $part;
            }
        }

        return implode('/', $parts);
    }

    /**
     * What is looked for from the folder of a file upwards, as `/shop/users`: in the first folder that has it.
     * The file itself is only meant when there is no other: `/notes` in `tests/notes.pep` is the one above.
     *
     * @param ?string $top The folder that ends this, for a file of a package.
     */
    private static function above(string $file, string $path, ?string $top = null): ?string
    {
        $own = realpath($file);
        $itself = null;
        foreach (array_keys(self::folders($file, $top)) as $up) {
            $target = self::path($file, $up . ltrim($path, '/'));
            if (!is_file($target)) {
                continue;
            }
            if ($own === false || realpath($target) !== $own) {
                return $target;
            }
            $itself ??= $target;
        }

        return $itself;
    }

    /**
     * The folder of a file and those above it, up to the home folder of the user if it is in there, or up to $top. They are those
     * of its path as it was named, so a link to a folder somewhere else does not lead to what is above that one.
     *
     * @return array<string, string> The full path of each, by the way up to it, such as `../../`.
     */
    public static function folders(string $file, ?string $top = null): array
    {
        // Without any `..` in it.
        $folder = dirname(self::path('/', ltrim(($file[0] ?? '') === '/' ? $file : getcwd() . "/{$file}", '/')));
        $home = realpath(getenv('HOME') ?: '/');
        $folders = [];
        for ($up = ''; ; $up .= '../') {
            $folders[$up] = $folder;
            if ($folder === $top || $folder === dirname($folder) || ($home !== false && realpath($folder) === $home)) {
                return $folders;
            }
            $folder = dirname($folder);
        }
    }

    private static function notAbove(SourceFile $file, string $path, Position $position, ?string $top, ?string $write): Problem
    {
        $folders = array_values(self::folders($file->path, $top));
        $shown = implode(', ', array_map(static fn(string $folder): string => "`{$folder}`", array_slice($folders, 0, 3)));
        $more = count($folders) - 3;
        foreach ($folders as $folder) {
            // `/home/dau/project/shop/users` in full is `/shop/users`.
            for ($rest = $path; $rest !== '' && $write === null; $rest = (string) strstr(substr($rest, 1), '/')) {
                $write = is_file("{$folder}{$rest}.pep") ? "use \"{$rest}\"" : null;
            }
        }

        return new Problem($position, 'There is no file `' . substr($path, 1) . ".pep` in the folder of this file or in one above it: {$shown}" . ($more > 0 ? " and {$more} more" : '') . '. The path starts from one of those.', $write);
    }

    /** Someone may have written the path from the folder of the file that is started. */
    private static function fromStart(SourceFile $file, string $path, string $main): ?string
    {
        $meant = self::path($main, $path);
        if (!is_file($meant)) {
            return null;
        }
        $to = explode('/', substr($meant, 0, -4));
        $from = explode('/', $file->path);
        while (count($to) > 1 && count($from) > 1 && $to[0] === $from[0]) {
            array_shift($to);
            array_shift($from);
        }

        return 'use "' . str_repeat('../', count($from) - 1) . implode('/', $to) . '"';
    }
}
