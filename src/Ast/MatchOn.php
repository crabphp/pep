<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

final readonly class MatchOn extends Expression
{
    public function __construct(
        Position $position,
        public Expression $subject,
        /** @var list<MatchArm> */
        public array $arms,
    ) {
        parent::__construct($position);
    }
}
