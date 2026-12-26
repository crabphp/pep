<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

/** `"a {b}"` has the parts "a " and b. */
final readonly class Text extends Expression
{
    public function __construct(
        Position $position,
        /** @var list<string|Expression> */
        public array $parts,
        /** Of a constant, whose value this is. */
        public ?string $name = null,
        /** What it starts with, `"` or three of them. Null where a `$` is only that: in a text in `'`, and in what the compiler makes. */
        public ?string $quote = null,
    ) {
        parent::__construct($position);
    }
}
