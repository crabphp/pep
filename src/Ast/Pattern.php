<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

/** What a value can look like: one of these, and `_` when all are empty. */
final readonly class Pattern extends Node
{
    public function __construct(
        Position $position,
        /** A number, text, true or false. */
        public ?Expression $value = null,
        /** The name of a variant. */
        public ?string $variant = null,
        /** @var list<array{Position, string, string}> Its fields, and the name each gets here. */
        public array $fields = [],
        /** @var ?list<Pattern> A list of just this many. */
        public ?array $items = null,
        /** In a list: the name that this item gets. */
        public ?string $name = null,
    ) {
        parent::__construct($position);
    }
}
