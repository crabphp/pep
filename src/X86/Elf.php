<?php

declare(strict_types=1);

namespace Pep\X86;

use Pep\Layout;

/**
 * A program file for Linux: code that cannot be written, data that can only be
 * read, and memory that cannot be run.
 */
final class Elf
{
    private const int BASE = 0x400000;
    private const int PAGE = 4096;
    private const int HEADERS = 64 + 4 * 56;

    private const int EXECUTE = 1;
    private const int WRITE = 2;
    private const int READ = 4;

    /**
     * The native image of the SQLite package and where what it writes begins. Read once: the package can choose
     * neither the digest nor the layout.
     *
     * @return array{string, int}
     */
    public static function image(string $sqlite): array
    {
        // Only a plain file: a pipe in its place would be waited for.
        $image = is_file($sqlite) ? @file_get_contents($sqlite, length: 1048576) : false;
        // The images this compiler knows, each with where what it writes begins: the VMA of `.rw` that native/build.sh
        // prints, less 0x20000000. An older one stays while projects have it; all speak ABI 2.
        $known = [
            '07131f9ef35bb7e706d1d665b2094e03a2fe75a7dbd7af64c91902e62e2a1007' => 0x8c000, // package 0.3.0
            'a9a16e085a58ae3c0dd359f036dffea3486469eeabf15c241d5cf22d2c568fc0' => 0x8d000, // package 0.4.0
            'af4b799864792875bba7a8134741801cb728bea235bff0ce19b5199330ca64b1' => 0x8d000, // package 0.5.0
            '92916e21778cab8c54a494f2084e9341902099f793ad7a068e9c0296e4df3c5c' => 0x8d000, // package 0.6.0
            '92764be55f86085c75376bbd0f95a2165453a5e5bc956fc9014f3bf8226421f3' => 0x8d000, // package 0.8.0
            '0f6b9882ad0386c2e03ad0880719834d2bd3d212f8287907c81d06194cfb9676' => 0x8e000, // package 0.9.0
            '6e873654656b26c802b76913a4146e26b0120a71f2803c4a1b8e9e81bc49bd8c' => 0x8e000, // package 0.10.0
            'de68a973d64651ce234608e3f740c02791b06cadf354ca0a9aeab99f7eff1b11' => 0x8e000, // package 0.11.0
            'bd9a2f013963726c8a62429ad5568244e2ccadfec58e6ff2b86b4fbb0ed7ce8c' => 0x8e000, // package 0.12.0
            '8cdf002ea3875ff0e9ce4fe1dda99cf5f6b581a36fb194cc6e74f35ad6fd5c9d' => 0x8e000, // package 0.13.0
            'f2e6b51f9ac1a252ad13eae817ad7b009663ee24997daa32513793acc3759a8e' => 0x8e000, // package 0.14.0
            '521a42144cb405096c9ce26f24c4b267079be7d366dd05296249c62f0134966a' => 0x8e000, // package 0.15.0
            'a89e74b578ad8c79c9941cdce51d78eecf67874147a1dd79336624e05bb7b2a8' => 0x8e000, // package 0.16.0
            'cc7652c1ca54d2aab166f0b56bc8b306363f3594493fd820cd026e871a6444b2' => 0x8e000, // package 0.17.0
            '7a0b8222d222a281384da0768f8aaa883d4db1fc165833216ea7a49e19c7bfd1' => 0x8e000, // package 0.18.0
            'a1209525396b8937934f9e9a3b9c3893b0539cc181b5caa49dffecf96d8d5751' => 0x8e000, // package 0.19.0
            '7f9bfcdcebbf45a29e205db8fb66d842b5293c199f1b26f70dea6effd13f942b' => 0x8e000, // package 0.20.0
            '0950e61c39c5f1a693684a72bf66aa06e891c442a91ea8642d5cc5989f6f6ccc' => 0x8e000, // package 0.21.0
        ];
        $rw = $image === false ? null : $known[hash('sha256', $image)] ?? null;
        if ($rw === null) {
            throw new \RuntimeException($image === false
                ? 'The package `sqlite` has no `native/sqlite.bin`. Install it again: pep install'
                : 'This compiler does not know the `native/sqlite.bin` of the package `sqlite`: its SHA-256 is none of those it was built with, so the file is damaged or of a version made after this Pep. Install the package again, or use a newer Pep.');
        }

        return [$image, $rw];
    }

    public static function build(Assembler $assembler, ?string $sqlite = null): string
    {
        $extra = $sqlite === null ? 0 : 3;
        $headers = self::HEADERS + 56 * $extra;
        $codeEnd = $headers + $assembler->codeSize();
        // Linux loads whole pages, so the data is in the file right after the code but in the next page in memory.
        $dataAddress = self::BASE + $codeEnd + self::PAGE;
        ['code' => $code, 'data' => $data] = $assembler->link(self::BASE + $headers, $dataAddress);
        if ($dataAddress + strlen($data) > Layout::MEMORY) {
            throw new \RuntimeException('This program is too large for this version of Pep.');
        }

        $header = "\x7FELF" . pack('C5x7', 2, 1, 1, 0, 0)
            . pack('vvVPPPVvvvvvv', 2, 62, 1, self::BASE + $headers, 64, 0, 0, 64, 56, 4 + $extra, 0, 0, 0);
        $segments = self::segment(1, self::READ | self::EXECUTE, 0, self::BASE, $codeEnd, $codeEnd)
            . self::segment($data === '' ? 0 : 1, self::READ, $codeEnd, $dataAddress, strlen($data), strlen($data))
            . self::segment(1, self::READ | self::WRITE, 0, Layout::MEMORY, 0, Layout::SIZE)
            . self::segment(0x6474E551, self::READ | self::WRITE, 0, 0, 0, 0); // the stack cannot be run either

        if ($sqlite !== null) {
            [$image, $rw] = self::image($sqlite);
            $padding = (-$codeEnd - strlen($data)) & (self::PAGE - 1);
            $offset = $codeEnd + strlen($data) + $padding;
            $segments .= self::segment(1, self::READ | self::EXECUTE, $offset, 0x20000000, $rw, $rw)
                . self::segment(1, self::READ | self::WRITE, $offset + $rw, 0x20000000 + $rw, strlen($image) - $rw, 0x4000000 - $rw)
                . self::segment(1, self::READ | self::WRITE, 0, 0x28000000, 0, 0x800000);
            $data .= str_repeat("\0", $padding) . $image;
        }

        return $header . $segments . $code . $data;
    }

    private static function segment(int $type, int $flags, int $offset, int $address, int $fileSize, int $memorySize): string
    {
        return pack('VVPPPPPP', $type, $flags, $offset, $address, $address, $fileSize, $memorySize, self::PAGE);
    }
}
