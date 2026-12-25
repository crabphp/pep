<?php

declare(strict_types=1);

namespace Pep\Ir;

/** Steps that always run together, in order. */
final class Block
{
    /** @var list<Step> */
    public array $steps = [];

    public ?Ending $ending = null;

    public function __construct(
        public readonly int $number,
    ) {}
}
