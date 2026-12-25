<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

final readonly class Declaration extends Statement
{
    public function __construct(
        Position $position,
        public string $name,
        public bool $changes,
        public ?TypeName $type,
        public Expression $value,
    ) {
        parent::__construct($position);
    }
}
