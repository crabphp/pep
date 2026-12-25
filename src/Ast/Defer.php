<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

/** `defer { ... }`: runs when the block around it is left, however that happens. */
final readonly class Defer extends Statement
{
    public function __construct(
        Position $position,
        public Block $body,
    ) {
        parent::__construct($position);
    }
}
