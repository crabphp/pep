<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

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
