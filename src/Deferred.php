<?php

declare(strict_types=1);

namespace Pep;

/** A `defer` that was reached, for the lowering: its block is put in at every way out of the block around it. */
final class Deferred
{
    /** Where a test goes when it fails with this as the next to run. */
    public ?Ir\Block $failing = null;

    /**
     * @param array<string, int> $variables Those that it sees, by name. After it others may get the names that are used in it.
     * @param list<int|self|null> $outside What there was to free and to run before it.
     */
    public function __construct(
        public readonly Ast\Block $body,
        public readonly array $variables,
        public readonly array $outside,
    ) {}
}
