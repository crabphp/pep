<?php

declare(strict_types=1);

namespace Pep;

/** The machine code that comes with the SQLite package, which each target knows by its bytes. */
final class NativeImage
{
    /**
     * @param array<string, int> $known Where what it writes begins, by the SHA-256 of each image that this compiler knows.
     * @return array{string, int} The image, and where what it writes begins.
     */
    public static function read(string $path, array $known): array
    {
        // Only a plain file: a pipe in its place would be waited for.
        $image = is_file($path) ? @file_get_contents($path, length: 1048576) : false;
        $rw = $image === false ? null : $known[hash('sha256', $image)] ?? null;
        if ($rw !== null) {
            return [$image, $rw];
        }
        $name = 'native/' . basename($path);
        throw new \RuntimeException(match (true) {
            $image !== false => "This compiler does not know the `{$name}` of the package `sqlite`: its SHA-256 is none of those it was built with, so the file is damaged or of a version made after this Pep. Install the package again, or use a newer Pep.",
            // A version from before there was one for ARM.
            $name === 'native/sqlite-arm64.bin' && is_file(dirname($path) . '/sqlite.bin') => "This program is for ARM, and this version of the package `sqlite` works only on x86-64: it has no `{$name}`. Take one from v0.22.0 on with `pep add`.",
            default => "The package `sqlite` has no `{$name}`. Install it again: pep install",
        });
    }
}
