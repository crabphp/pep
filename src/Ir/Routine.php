<?php

declare(strict_types=1);

namespace Ceb\Ir;

use Ceb\Position;
use Ceb\Type;

/** A function, or the script itself. Its parameters are values 0, 1, 2 and so on. */
final class Routine
{
    /** @var list<Block> The first one is the start. */
    public array $blocks = [];

    public int $parameters = 0;

    /** @var list<Type> The type of each value. */
    public array $types = [];

    /**
     * The place of each value on the stack. Values that are not needed at the
     * same time share one.
     *
     * @var list<int>
     */
    public array $places = [];

    /** How many places there are. */
    public int $size = 0;

    /** @var array<int, true> The variables with owned memory. */
    public array $owners = [];

    /** @var list<array{int, int, int}> For each loop its mark, its first block and the block after its last. */
    public array $loops = [];

    /** The mark of the whole function; null for the script, which ends with everything. */
    public ?int $mark = null;

    /** A new value with a place of its own. */
    public function add(Type $type): int
    {
        $this->types[] = $type;
        $this->places[] = $this->size++;

        return count($this->types) - 1;
    }

    public function __construct(
        public readonly string $name,
        public readonly Position $position,
    ) {}
}
