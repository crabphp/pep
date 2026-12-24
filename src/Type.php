<?php

declare(strict_types=1);

namespace Ceb;

enum Type: string
{
    case Integer = 'int';
    case Boolean = 'bool';

    /** No value. */
    case Nothing = 'nothing';

    /** The code after it does not run, as with `return`. */
    case Never = 'never';

    public function hasValue(): bool
    {
        return $this === self::Integer || $this === self::Boolean;
    }
}
