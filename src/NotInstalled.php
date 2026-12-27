<?php

declare(strict_types=1);

namespace Pep;

/** A package that is not there yet, or another version of it: no mistake in the source, and one message is enough for all files. */
final class NotInstalled extends \RuntimeException
{
    /** @param ?Position $position Where a file names the package. */
    public function __construct(string $message, public readonly ?Position $position)
    {
        parent::__construct($message);
    }
}
