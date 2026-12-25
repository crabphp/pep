<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

/** `call() catch { ... }`, or with `?` after it, which passes on what no arm is for. */
final readonly class CatchFailures extends Expression
{
    public function __construct(
        Position $position,
        public Call|CallValue|MethodCall $call,
        /** @var list<CatchArm> */
        public array $arms,
        /** Where the `?` is. */
        public ?Position $passesOn,
    ) {
        parent::__construct($position);
    }
}
