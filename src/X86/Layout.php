<?php

declare(strict_types=1);

namespace Ceb\X86;

/** Where a program keeps what is its own from the start. All of it is below 2^31, so an instruction can name it. */
final class Layout
{
    public const int MEMORY = 0x10000000;

    /** What is printed waits here. */
    public const int BUFFER = self::MEMORY;
    public const int BUFFER_SIZE = 4096;

    /** Room after the buffer in which a number is written, last digit first. */
    public const int DIGITS_END = self::BUFFER + self::BUFFER_SIZE + 32;

    /** The words that the runtime keeps with @get and @set. */
    public const int WORDS = self::DIGITS_END;

    /** The first of them. */
    public const int SCRATCH_END = self::WORDS;

    /** The stack of a call that a mistake ends, instead of the program; 0 outside of one. */
    public const int GUARD = self::WORDS + 62 * 8;

    /** How many bytes are in the buffer: the last word, which the runtime does not use. */
    public const int BUFFERED = self::WORDS + 63 * 8;

    /**
     * Ceb brings its own stack, so that how deep calls can go does not depend
     * on the shell. Only arguments and the runtime use its last 64 KiB.
     */
    public const int STACK_START = self::WORDS + 64 * 8;
    public const int STACK = 64 * 1024 * 1024;
    public const int STACK_LIMIT = self::STACK_START + 64 * 1024;
    public const int STACK_TOP = self::STACK_START + self::STACK;

    public const int SIZE = self::STACK_TOP - self::MEMORY;

    /** As in runtime.ceb: 2^45 + 2^36 bytes, less 64 KiB. */
    public const int SCRATCH_LIMIT = (1 << 45) + (1 << 36) - 65536;

    /** More than this is given back to Linux when it is released. */
    public const int QUICK_RELEASE = 4 * 1024 * 1024;
}
