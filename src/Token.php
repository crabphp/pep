<?php

declare(strict_types=1);

namespace Pep;

final readonly class Token
{
    public function __construct(
        public TokenKind $kind,
        public string $text,
        public Position $position,
        /** What stands in the source for a number that has a name, such as `math.pi`. */
        public ?string $name = null,
    ) {}

    public function describe(): string
    {
        return match ($this->kind) {
            TokenKind::Newline, TokenKind::End => $this->kind->value,
            default => "`{$this->text}`",
        };
    }
}
