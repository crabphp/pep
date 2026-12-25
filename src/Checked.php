<?php

declare(strict_types=1);

namespace Pep;

use Pep\Ast\Block;
use Pep\Ast\Expression;

/** A program without mistakes, and what the checker learned about it. */
final readonly class Checked
{
    /**
     * @param \SplObjectStorage<Expression, Type> $types
     * @param array<string, Signature> $functions
     * @param array<string, Type> $errors
     * @param ?\SplObjectStorage<Expression, Type> $wrapped The values that become one that may be missing, and that type.
     * @param ?Program $program The files it came from. The runtime has none.
     */
    public function __construct(
        public Block $script,
        public \SplObjectStorage $types,
        public array $functions,
        public array $errors = [],
        public ?\SplObjectStorage $wrapped = null,
        public ?Program $program = null,
    ) {}
}
