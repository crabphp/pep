<?php

declare(strict_types=1);

namespace Ceb;

/** A mistake in a Ceb program, and what to write instead when that is known. */
final class Problem extends \Exception
{
    public function __construct(
        public readonly Position $position,
        string $message,
        public readonly ?string $write = null,
    ) {
        parent::__construct($message);
    }
}
