<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

/** `assert find(9) fails NotFound`: a mistake in the program if it works, or fails with another error. */
final readonly class AssertFails extends Statement
{
    public function __construct(
        Position $position,
        public Call|CallValue|MethodCall $call,
        /** The error, or null for any. */
        public ?TypeName $error,
    ) {
        parent::__construct($position);
    }
}
