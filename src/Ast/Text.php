<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

/** `"a {b}"` has the parts "a " and b. */
final readonly class Text extends Expression
{
    public function __construct(
        Position $position,
        /** @var list<string|Expression> */
        public array $parts,
    ) {
        parent::__construct($position);
    }
}
