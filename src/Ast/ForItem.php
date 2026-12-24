<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

/** `for user in users` */
final readonly class ForItem extends Statement
{
    public function __construct(
        Position $position,
        public string $name,
        public Expression $list,
        public Block $body,
    ) {
        parent::__construct($position);
    }
}
