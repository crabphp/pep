<?php

declare(strict_types=1);

namespace Ceb;

use Ceb\Ast\Block;
use Ceb\Ast\Expression;

/** A program without mistakes, and what the checker learned about it. */
final readonly class Checked
{
    /**
     * @param \SplObjectStorage<Expression, Type> $types
     * @param array<string, Signature> $functions
     * @param array<string, Type> $errors
     * @param ?\SplObjectStorage<Expression, Type> $wrapped The values that become one that may be missing, and that type.
     */
    public function __construct(
        public Block $script,
        public \SplObjectStorage $types,
        public array $functions,
        public array $errors = [],
        public ?\SplObjectStorage $wrapped = null,
    ) {}
}
