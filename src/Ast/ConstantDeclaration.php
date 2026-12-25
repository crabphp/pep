<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

/** `const limit = 100`. Its value is put in where its name stands, so nothing is left of it: see Constants. */
final readonly class ConstantDeclaration extends Statement
{
    public function __construct(
        Position $position,
        public string $name,
        public ?TypeName $type,
        public Expression $value,
    ) {
        parent::__construct($position);
    }
}
