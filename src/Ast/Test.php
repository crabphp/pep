<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

/** `test "adds" { ... }`, which only `ceb test` runs. */
final readonly class Test extends Statement
{
    public function __construct(
        Position $position,
        public string $name,
        public Block $body,
    ) {
        parent::__construct($position);
    }
}
