<?php

declare(strict_types=1);

namespace Pep;

use Pep\Ast\Block;
use Pep\Ast\Call;
use Pep\Ast\Expression;
use Pep\Ast\FunctionDeclaration;

/** A program without mistakes, and what the checker learned about it. */
final readonly class Checked
{
    /**
     * @param \SplObjectStorage<Expression, Type> $types
     * @param array<string, Signature> $functions
     * @param array<string, Type> $errors
     * @param ?\SplObjectStorage<Expression, Type> $wrapped The values that become one that may be missing, and that type.
     * @param ?\SplObjectStorage<Expression, string> $names The functions that stand for themselves as a value, and what each is called.
     * @param ?\SplObjectStorage<Expression, Expression> $callees For a call of a value, the expression that gives the function.
     * @param list<FunctionDeclaration> $unnamed The functions without a name, each with one that no other has.
     * @param array<string, true> $loose The types of functions that cannot fail and are also used where one may.
     * @param array<string, true> $ofLibrary The types, without what they fail with, of functions of the library that are values.
     * @param array<string, array<string, Type>> $remembering The variables around it that a function without a name uses, by the name of the function.
     * @param ?\SplObjectStorage<Expression, string> $chosen For a call of a function with a `T`, the name of the copy that is meant.
     * @param ?\SplObjectStorage<Expression, ?string> $scripts The names of scripts that tests run. Compiler puts the program behind each.
     * @param ?Program $program The files it came from. The runtime has none.
     */
    public function __construct(
        public Block $script,
        public \SplObjectStorage $types,
        public array $functions,
        public array $errors = [],
        public ?\SplObjectStorage $wrapped = null,
        public ?Program $program = null,
        public ?\SplObjectStorage $names = null,
        public ?\SplObjectStorage $callees = null,
        public array $unnamed = [],
        public array $loose = [],
        public array $ofLibrary = [],
        public array $remembering = [],
        public ?\SplObjectStorage $chosen = null,
        public ?\SplObjectStorage $scripts = null,
    ) {}

    /** The function that this calls, if it is one by name. */
    public function called(Call $node): string
    {
        return $this->chosen[$node] ?? $node->function;
    }
}
