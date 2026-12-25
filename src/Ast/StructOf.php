<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

/** `User { name: "Dau" }`, or `User { ...user, name: "Dau" }` */
final readonly class StructOf extends Expression
{
    public function __construct(
        Position $position,
        public string $struct,
        /** @var list<array{Position, string, Expression}> */
        public array $fields,
        /** What the other fields come from, behind a `...`. */
        public ?Expression $from = null,
        /** Whether there is no `{ }`, which only an error can leave out: `fail NotFound`. */
        public bool $isBare = false,
    ) {
        parent::__construct($position);
    }
}
