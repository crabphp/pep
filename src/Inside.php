<?php

declare(strict_types=1);

namespace Ceb;

use Ceb\Ast\OrElse;

/**
 * A step on the way to something that changes, which may not be there yet: a
 * key of a map, or what is in a `string?`.
 */
final readonly class Inside
{
    public function __construct(
        /** The type of the map, or the one that may be missing. */
        public Type $type,
        /** The value of the key, for a map. */
        public ?int $key = null,
        /** In `(counts[word] ?? 0) += 1`, what it is when it is missing. */
        public ?OrElse $or = null,
    ) {}
}
