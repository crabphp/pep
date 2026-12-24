<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

final readonly class ForRange extends Statement
{
    public function __construct(
        Position $position,
        public string $name,
        public Expression $from,
        public Expression $to,
        public Block $body,
    ) {
        parent::__construct($position);
    }
}
