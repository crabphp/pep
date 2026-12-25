<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

final readonly class TypeName extends Node
{
    public function __construct(
        Position $position,
        public string $name,
        /** @var list<TypeName> What is in `< >`, or in the `( )` of a function. */
        public array $of = [],
        /** Whether there is a `?` after it. */
        public bool $isMaybe = false,
        /** Of `fn(int): string fails A` this is `string`, and `int` is in $of. */
        public ?TypeName $result = null,
        /** @var list<array{Position, string}> */
        public array $fails = [],
    ) {
        parent::__construct($position);
    }
}
