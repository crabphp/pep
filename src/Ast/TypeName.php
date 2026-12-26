<?php

declare(strict_types=1);

namespace Pep\Ast;

use Pep\Position;

final readonly class TypeName extends Node
{
    public function __construct(
        Position $position,
        public string $name,
        /** @var list<TypeName> What is in `< >`, or in the `( )` of a function. With the name `|` they are errors, for an `E`. */
        public array $of = [],
        /** Whether there is a `?` after it. */
        public bool $isMaybe = false,
        /** Of `fn(int): string fails A` this is `string`, and `int` is in $of. */
        public ?TypeName $result = null,
        /** @var list<array{Position, string}> */
        public array $fails = [],
    ) {
        parent::__construct($position);
    }

    /** As it stands in the source, for a message. */
    public function written(): string
    {
        $of = implode(', ', array_map(static fn(self $type): string => $type->written(), $this->of));
        if ($this->name === '|') {
            return str_replace(', ', ' | ', $of);
        }
        if ($this->name !== 'fn') {
            return $this->name . ($of === '' ? '' : "<{$of}>") . ($this->isMaybe ? '?' : '');
        }
        $text = "fn({$of})" . ($this->result === null ? '' : ': ' . $this->result->written()) . ($this->fails === [] ? '' : ' fails ' . implode(', ', array_column($this->fails, 1)));

        return $this->isMaybe ? "({$text})?" : $text;
    }
}
