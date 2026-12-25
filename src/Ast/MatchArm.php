<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

final readonly class MatchArm extends Node
{
    public function __construct(
        Position $position,
        /** @var list<Pattern> Any of these. */
        public array $patterns,
        public Block $body,
    ) {
        parent::__construct($position);
    }
}
