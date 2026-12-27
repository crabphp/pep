<?php

declare(strict_types=1);

namespace Pep;

/** One file of a program: see Program. */
final class SourceFile
{
    /** @var array<string, int> The files that it uses, by the name that each has here. */
    public array $uses = [];

    /** @var array<string, array{string, bool, Position}> What stands in it: `fn`, `struct`, `enum`, `error`, `type` or `const`, whether it is `pub`, and where. */
    public array $declared = [];

    /**
     * @param string $path As it is shown in messages.
     * @param list<Token> $tokens
     */
    public function __construct(
        public readonly int $number,
        public readonly string $path,
        public array $tokens,
        /** The package that it is in, or null for a file of the project itself. */
        public readonly ?string $package = null,
    ) {}

    /** Finds what it declares, before anything is parsed: files may use each other. */
    public function look(): void
    {
        foreach ($this->tokens as $index => $token) {
            $before = $this->tokens[$index - 1] ?? null;
            $isPublic = $before?->kind === TokenKind::Name && $before->text === 'pub';
            $starts = $token->kind === TokenKind::Keyword
                ? in_array($token->text, ['fn', 'struct', 'enum'], true)
                : $token->kind === TokenKind::Name && in_array($token->text, ['error', 'type', 'const'], true) && ($isPublic || $before === null || $before->kind === TokenKind::Newline);
            $name = $this->tokens[$index + 1] ?? null;
            if ($starts && $name?->kind === TokenKind::Name) {
                $this->declared[$name->text] ??= [$token->text, $isPublic, $name->position];
            }
        }
    }

    /** @return array<string, true> The names that others may use. */
    public function public(): array
    {
        return array_map(static fn(array $one): bool => true, array_filter($this->declared, static fn(array $one): bool => $one[1]));
    }
}
