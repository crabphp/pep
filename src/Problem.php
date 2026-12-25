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
        /** Whether it only comes from another mistake, which is told as well. */
        public readonly bool $isFollowUp = false,
    ) {
        parent::__construct($message);
    }

    /**
     * What is told: not what goes away with another mistake.
     *
     * @param list<self> $problems
     * @return list<self>
     */
    public static function told(array $problems): array
    {
        return array_values(array_filter($problems, static fn(self $problem): bool => !$problem->isFollowUp)) ?: $problems;
    }
}
