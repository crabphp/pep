<?php

declare(strict_types=1);

namespace Ceb\Ir;

use Ceb\Position;

/** The address of a variable, or of something in it. It is used at once, before anything can move. */
final readonly class AddressOf extends Step
{
    public function __construct(
        public int $result,
        public int $variable,
        /** @var list<int|array{int, Position}> The number of a field, or the value of an index and where it is. */
        public array $path,
    ) {}

    public function reads(): array
    {
        return [$this->variable, ...array_column(array_filter($this->path, is_array(...)), 0)];
    }

    public function writes(): int
    {
        return $this->result;
    }
}
