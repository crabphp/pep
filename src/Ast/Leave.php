<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

/** `break` when $loop, else `continue`. */
final readonly class Leave extends Statement
{
    public function __construct(
        Position $position,
        public bool $loop,
    ) {
        parent::__construct($position);
    }
}
