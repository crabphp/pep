<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

/** `for user in users`, or `for name, count in stock` */
final readonly class ForItem extends Statement
{
    public function __construct(
        Position $position,
        public string $name,
        public Expression $list,
        public Block $body,
        /** Of a map the name for the key, of a list for the place. */
        public ?string $key = null,
    ) {
        parent::__construct($position);
    }
}
