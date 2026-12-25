<?php

declare(strict_types=1);

namespace Pep\Ir;

/** One simple step. Values are numbered, and only variables and the results of an `if` or a `catch` are written more than once. */
abstract readonly class Step
{
    /** @return list<int> The values it uses. */
    abstract public function reads(): array;

    /** The value it gives. */
    public function writes(): ?int
    {
        return null;
    }

    /**
     * The values its result may point into.
     *
     * @return list<int>
     */
    public function origins(): array
    {
        return [];
    }

    /** The variable whose memory it changes or frees. */
    public function changes(): ?int
    {
        return null;
    }
}
