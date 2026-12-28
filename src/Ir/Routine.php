<?php

declare(strict_types=1);

namespace Pep\Ir;

use Pep\Position;
use Pep\Type;

/** A function, or the script itself. Its parameters are values 0, 1, 2 and so on. */
final class Routine
{
    /** @var list<Block> The first one is the start. */
    public array $blocks = [];

    public int $parameters = 0;

    /** The value that was called, for a function that remembers something: that is behind this address. */
    public ?int $itself = null;

    /** @var list<Type> The type of each value. */
    public array $types = [];

    /** @var array<int, true> The variables with owned memory. */
    public array $owners = [];

    /** @var list<array{int, int, int}> For each loop its mark, its first block and the block after its last. */
    public array $loops = [];

    /** Whether it uses what only the library can: words that become addresses. Nobody knows then where a value is. */
    public bool $isRaw = false;

    /** @var array<int, true> Maps that are written with keys of which no two can be the same, so all that they are given is in them. */
    public array $distinctMaps = [];

    /** The mark of the whole function; null for the script, which ends with everything. */
    public ?int $mark = null;

    /** A new value. Its number is its own: where it lives is decided last, in Registers. */
    public function add(Type $type): int
    {
        $this->types[] = $type;

        return count($this->types) - 1;
    }

    public function __construct(
        public readonly string $name,
        public readonly Position $position,
    ) {}
}
