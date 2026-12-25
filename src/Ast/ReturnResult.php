<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

final readonly class ReturnResult extends Statement
{
    public function __construct(
        Position $position,
        public ?Expression $value,
    ) {
        parent::__construct($position);
    }
}
