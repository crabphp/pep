<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

/** `test "adds" { ... }`, which only `pep test` runs. */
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
