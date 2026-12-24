<?php

declare(strict_types=1);

namespace App;

use Crab\Validation\Length;
use Crab\Validation\ListOf;
use Crab\Validation\Range;

final readonly class NewProduct
{
    /** @param list<string> $tags */
    public function __construct(
        #[Length(min: 1, max: 100)]
        public string $name,
        #[Range(min: 1)]
        public int $price,
        #[ListOf('string')]
        public array $tags = [],
    ) {}
}
