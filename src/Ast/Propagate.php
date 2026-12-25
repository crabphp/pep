<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

/** `call()?`: a failure leaves this function as well. Its position is that of the `?`. */
final readonly class Propagate extends Expression
{
    public function __construct(
        Position $position,
        public Call|CallValue|MethodCall $call,
    ) {
        parent::__construct($position);
    }
}
