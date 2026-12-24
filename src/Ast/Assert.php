<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

/** `assert total == 3`: a mistake in the program if it is not so. */
final readonly class Assert extends Statement
{
    public function __construct(
        Position $position,
        public Expression $value,
    ) {
        parent::__construct($position);
    }
}
