<?php

declare(strict_types=1);

namespace Ceb;

final readonly class Token
{
    public function __construct(
        public TokenKind $kind,
        public string $text,
        public Position $position,
    ) {}

    public function describe(): string
    {
        return match ($this->kind) {
            TokenKind::Newline, TokenKind::End => $this->kind->value,
            default => "`{$this->text}`",
        };
    }
}
