<?php

declare(strict_types=1);

namespace Pep\X86;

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

    /** The task that runs. */
    public const int TASK = self::WORDS + 46 * 8;

    /** How far down its stack may go, but for arguments and the runtime. */
    public const int STACK_END = self::WORDS + 47 * 8;

    public const int SCRATCH_LIMIT = self::WORDS + 48 * 8;

    /** What a task has for itself, in the order in which it is put away. The first is where its stack is. */
    public const array OF_TASK = [1 => self::SCRATCH_END, 2 => self::GUARD, 3 => self::WORDS + 8, 4 => self::STACK_END, 5 => self::SCRATCH_LIMIT, 6 => self::WORDS + 49 * 8];

    /** Where the program called the library, as a text for messages, or 0: see Lowering::sayCaller(). */
    public const int CALLER = self::WORDS + 60 * 8;

    /** Where the last mistake is kept as it was told, or 0, and how long that is: see http.mistake. */
    public const int MISTAKE = self::WORDS + 33 * 8;
    public const int MISTAKE_LENGTH = self::WORDS + 34 * 8;

    /** How much of it. */
    public const int MISTAKE_SIZE = 4096;

    /** The stack of a call that a mistake ends, instead of the program; 0 outside of one. */
    public const int GUARD = self::WORDS + 62 * 8;

    /** How many bytes are in the buffer: the last word, which the runtime does not use. */
    public const int BUFFERED = self::WORDS + 63 * 8;

    /**
     * Pep brings its own stack, so that how deep calls can go does not depend
     * on the shell. Only arguments and the runtime use its last 64 KiB.
     */
    public const int STACK_START = self::WORDS + 64 * 8;
    public const int STACK = 64 * 1024 * 1024;
    public const int STACK_LIMIT = self::STACK_START + 64 * 1024;
    public const int STACK_TOP = self::STACK_START + self::STACK;

    public const int SIZE = self::STACK_TOP - self::MEMORY;

    /** More than this is given back to Linux when it is released. */
    public const int QUICK_RELEASE = 4 * 1024 * 1024;
}
