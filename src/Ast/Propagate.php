<?php

declare(strict_types=1);

namespace Ceb\Ast;

use Ceb\Position;

/** `call()?`: a failure leaves this function as well. Its position is that of the `?`. */
final readonly class Propagate extends Expression
{
    public function __construct(
        Position $position,
        public Call $call,
    ) {
        parent::__construct($position);
    }
}
