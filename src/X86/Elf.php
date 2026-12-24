<?php

declare(strict_types=1);

namespace Ceb\X86;

/**
 * A program file for Linux: code that cannot be written, data that can only be
 * read, and memory that cannot be run.
 */
final class Elf
{
    public const int MEMORY_ADDRESS = 0x10000000;

    private const int BASE = 0x400000;
    private const int PAGE = 4096;
    private const int HEADERS = 64 + 4 * 56;

    private const int EXECUTE = 1;
    private const int WRITE = 2;
    private const int READ = 4;

    public static function build(Assembler $assembler, int $memorySize): string
    {
        $codeEnd = self::HEADERS + $assembler->codeSize();
        // Linux loads whole pages, so the data is in the file right after the code but in the next page in memory.
        $dataAddress = self::BASE + $codeEnd + self::PAGE;
        ['code' => $code, 'data' => $data] = $assembler->link(self::BASE + self::HEADERS, $dataAddress);
        if ($dataAddress + strlen($data) > self::MEMORY_ADDRESS) {
            throw new \RuntimeException('This program is too large for this version of Ceb.');
        }

        $header = "\x7FELF" . pack('C5x7', 2, 1, 1, 0, 0)
            . pack('vvVPPPVvvvvvv', 2, 62, 1, self::BASE + self::HEADERS, 64, 0, 0, 64, 56, 4, 0, 0, 0);
        $segments = self::segment(1, self::READ | self::EXECUTE, 0, self::BASE, $codeEnd, $codeEnd)
            . self::segment($data === '' ? 0 : 1, self::READ, $codeEnd, $dataAddress, strlen($data), strlen($data))
            . self::segment(1, self::READ | self::WRITE, 0, self::MEMORY_ADDRESS, 0, $memorySize)
            . self::segment(0x6474E551, self::READ | self::WRITE, 0, 0, 0, 0); // the stack cannot be run either

        return $header . $segments . $code . $data;
    }

    private static function segment(int $type, int $flags, int $offset, int $address, int $fileSize, int $memorySize): string
    {
        return pack('VVPPPPPP', $type, $flags, $offset, $address, $address, $fileSize, $memorySize, self::PAGE);
    }
}
