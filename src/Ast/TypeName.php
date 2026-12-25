<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

final readonly class TypeName extends Node
{
    public function __construct(
        Position $position,
        public string $name,
        /** @var list<TypeName> What is in `< >`. */
        public array $of = [],
        /** Whether there is a `?` after it. */
        public bool $isMaybe = false,
    ) {
        parent::__construct($position);
    }
}
