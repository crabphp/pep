<?php

declare(strict_types=1);

namespace Pep\Arm64;

use Pep\Layout;
use Pep\NativeImage;

/**
 * A program file for Linux: code that cannot be written, data that can only be
 * read, and memory that cannot be run.
 */
final class Elf
{
    private const int BASE = 0x400000;
    private const int PAGE = 65536;
    private const int HEADERS = 64 + 4 * 56;

    private const int EXECUTE = 1;
    private const int WRITE = 2;
    private const int READ = 4;

    /**
     * The native image of the SQLite package and where what it writes begins, as in X86\Elf.
     *
     * @return array{string, int}
     */
    public static function image(string $sqlite): array
    {
        return NativeImage::read($sqlite, [
            '335dbd2c99e1c262353bf412d7d89c74faf1b2d62d8b2eab40850764ba0a4b65' => 0xb0000, // package 0.22.0
        ]);
    }

    public static function build(Assembler $assembler, ?string $sqlite = null): string
    {
        $extra = $sqlite === null ? 0 : 3;
        $headers = self::HEADERS + 56 * $extra;
        [$code, $data] = $assembler->link(self::BASE + $headers, self::PAGE);
        $codeEnd = $headers + strlen($code);
        // Linux loads whole pages, so the data is in the file right after the code but in the next page in memory.
        $dataAddress = self::BASE + $codeEnd + self::PAGE;
        if ($dataAddress + strlen($data) > Layout::MEMORY) {
            throw new \RuntimeException('This program is too large for this version of Pep.');
        }

        $header = "\x7FELF" . pack('C5x7', 2, 1, 1, 0, 0)
            . pack('vvVPPPVvvvvvv', 2, 183, 1, self::BASE + $headers, 64, 0, 0, 64, 56, 4 + $extra, 0, 0, 0);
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
