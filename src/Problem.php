<?php

declare(strict_types=1);

namespace Pep;

/** A mistake in a Pep program, and what to write instead when that is known. */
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
