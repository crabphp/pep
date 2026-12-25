<?php

declare(strict_types=1);

namespace Pep;

use Pep\Ast\Assignment;
use Pep\Ast\Assert;
use Pep\Ast\Binary;
use Pep\Ast\Block;
use Pep\Ast\Boolean;
use Pep\Ast\Call;
use Pep\Ast\CallValue;
use Pep\Ast\CatchArm;
use Pep\Ast\CatchFailures;
use Pep\Ast\Compare;
use Pep\Ast\Decimal;
use Pep\Ast\Declaration;
use Pep\Ast\EnumDeclaration;
use Pep\Ast\Expression;
use Pep\Ast\Fail;
use Pep\Ast\Field;
use Pep\Ast\ForItem;
use Pep\Ast\ForRange;
use Pep\Ast\FunctionDeclaration;
use Pep\Ast\FunctionOf;
use Pep\Ast\IfElse;
use Pep\Ast\IfLet;
use Pep\Ast\Integer;
use Pep\Ast\Invert;
use Pep\Ast\Item;
use Pep\Ast\Leave;
use Pep\Ast\ListOf;
use Pep\Ast\MapOf;
use Pep\Ast\Logic;
use Pep\Ast\MatchArm;
use Pep\Ast\MatchOn;
use Pep\Ast\MethodCall;
use Pep\Ast\Name;
use Pep\Ast\Negate;
use Pep\Ast\Node;
use Pep\Ast\Not;
use Pep\Ast\Nothing;
use Pep\Ast\OrElse;
use Pep\Ast\Parameter;
use Pep\Ast\Pattern;
use Pep\Ast\Propagate;
use Pep\Ast\ReturnResult;
use Pep\Ast\StructDeclaration;
use Pep\Ast\StructOf;
use Pep\Ast\Test;
use Pep\Ast\Text;
use Pep\Ast\TypeName;
use Pep\Ast\VariantOf;
use Pep\Ast\WhileLoop;

/** Tokens to a tree. After a mistake it goes on with the next statement. */
final class Parser
{
    private const int MAX_DEPTH = 200;

    private const array OTHER_FILE = ['Another file is named at the top with `use`.', 'use "users"'];

    private const array OF_BITS = [TokenKind::Ampersand, TokenKind::Pipe, TokenKind::Caret, TokenKind::ShiftLeft, TokenKind::ShiftRight];

    /** First words of statements in other languages. */
    private const array HABITS = [
        'echo' => ['Pep has no `echo`.', 'print(1 + 2)'],
        'function' => ['A function starts with `fn`.', 'fn add(a: int, b: int): int {'],
        'func' => ['A function starts with `fn`.', 'fn add(a: int, b: int): int {'],
        'def' => ['A function starts with `fn`.', 'fn add(a: int, b: int): int {'],
        'foreach' => ['Pep has no `foreach`.', 'for item in items {'],
        'class' => ['Pep has no classes.', 'struct User {'],
        'throw' => ['Pep has no exceptions.', 'fail NotFound'],
        'try' => ['Pep has no `try`. Handle a failure right after the call.', 'find(1) catch {'],
        'const' => ['A value that never changes is a `let`.', 'let x = 1'],
        'switch' => ['Pep has no `switch`.', 'match status {'],
        'elseif' => ['Pep has no `elseif`.', '} else if x > 1 {'],
        'elif' => ['Pep has no `elif`.', '} else if x > 1 {'],
        'import' => self::OTHER_FILE,
        'require' => self::OTHER_FILE,
        'include' => self::OTHER_FILE,
        'export' => ['What other files may use has `pub` before it.', 'pub fn add(a: int, b: int): int {'],
        'public' => ['What other files may use has `pub` before it.', 'pub fn add(a: int, b: int): int {'],
        'private' => ['Without `pub` before it, everything is private to its file. Remove `private`.', null],
        'namespace' => ['A file has the names in it for itself. Remove this line.', null],
    ];

    /** @var list<Problem> */
    public array $problems = [];

    /** @var list<Node> The declarations with a `pub`. */
    public array $public = [];

    private int $index = 0;
    private int $depth = 0;

    /** How many `(` and `[` are open. A line does not end inside one. */
    private int $open = 0;

    /** @var array<string, true> The variables here that are called like a part of the library, such as `file`. */
    private array $hiding = [];

    /** What stood in the last `( )`. */
    private ?Expression $grouped = null;

    /** The same for the type of a function. */
    private ?TypeName $groupedType = null;

    /**
     * @param non-empty-list<Token> $tokens
     * @param array<string, string> $own What the functions and types of this file are called in the whole program.
     */
    public function __construct(
        private array $tokens,
        private readonly array $own = [],
    ) {}

    public function script(): Block
    {
        $statements = [];
        while (true) {
            array_push($statements, ...$this->statements());
            if ($this->at(TokenKind::End)) {
                return new Block(new Position(1, 1), $statements);
            }
            $this->problems[] = new Problem($this->take()->position, 'This `}` closes nothing.');
        }
    }

    /**
     * Up to a `}` or the end of the file.
     *
     * @return list<Node>
     */
    private function statements(): array
    {
        $depth = $this->depth;
        $statements = [];
        while (true) {
            $this->skipNewlines();
            if ($this->at(TokenKind::End) || $this->at(TokenKind::CloseBlock)) {
                return $statements;
            }
            $start = $this->index;
            $hiding = $this->hiding;
            try {
                $statements[] = $this->statement();
                $this->endStatement();
            } catch (Problem $problem) {
                $this->problems[] = $problem;
                $this->depth = $depth;
                $this->hiding = $hiding;
                $this->open = 0;
                $this->skipStatement($start);
            }
        }
    }

    /** To the end of a statement with a mistake in it: the end of its line, or of the braces that it has opened. */
    private function skipStatement(int $start): void
    {
        $blocks = 0;
        for ($index = $start; $index < $this->index; $index++) {
            $blocks += match ($this->tokens[$index]->kind) {
                TokenKind::OpenBlock => 1,
                TokenKind::CloseBlock => -1,
                default => 0,
            };
        }
        while (!$this->at(TokenKind::End)) {
            if ($blocks === 0 && ($this->at(TokenKind::Newline) || $this->at(TokenKind::CloseBlock))) {
                return;
            }
            $blocks += match ($this->take()->kind) {
                TokenKind::OpenBlock => 1,
                TokenKind::CloseBlock => -1,
                default => 0,
            };
        }
    }

    private function endStatement(): void
    {
        $token = $this->current();
        if (in_array($token->kind, [TokenKind::Newline, TokenKind::End, TokenKind::CloseBlock], true)) {
            return;
        }
        $habit = match (true) {
            $token->text === 'xor' => ['Pep has no `xor`.', 'a != b'],
            $token->text === 'and' => ['Pep writes `&&` for and.', '&&'],
            $token->text === 'or' => ['Pep writes `||` for or.', '||'],
            $token->kind === TokenKind::Assign => ['Only a variable can get a value. To compare, use `==`.', '=='],
            isset(self::HABITS[$token->text]) => self::HABITS[$token->text],
            default => ["Expected the end of the line, found {$token->describe()}.", null],
        };
        throw new Problem($token->position, $habit[0], $habit[1]);
    }

    private function statement(): Node
    {
        $token = $this->current();
        if ($token->kind === TokenKind::Keyword) {
            switch ($token->text) {
                case 'let':
                case 'var':
                    return $this->declaration();
                case 'fn':
                    if ($this->tokens[$this->index + 1]->kind === TokenKind::Open) {
                        // One without a name is a value.
                        break;
                    }
                    return $this->alone($this->function(...));
                case 'struct':
                    return $this->alone($this->struct(...));
                case 'enum':
                    return $this->alone($this->enum(...));
                case 'assert':
                    $this->take();
                    return new Assert($token->position, $this->expression());
                case 'while':
                    $this->take();
                    return new WhileLoop($token->position, $this->condition(), $this->block());
                case 'for':
                    return $this->scoped($this->for(...));
                case 'break':
                case 'continue':
                    $this->take();
                    return new Leave($token->position, $token->text === 'break');
                case 'return':
                    $this->take();
                    $ends = $this->at(TokenKind::Newline) || $this->at(TokenKind::End) || $this->at(TokenKind::CloseBlock);
                    return new ReturnResult($token->position, $ends ? null : $this->expression());
                case 'else':
                    throw new Problem($token->position, 'An `else` goes on the line of the `}` before it.', '} else {');
            }
        }
        if ($token->kind === TokenKind::Name) {
            $next = $this->tokens[$this->index + 1];
            if ($token->text === 'error' && in_array($next->kind, [TokenKind::Name, TokenKind::Keyword], true)) {
                // Only here: `let error = ...` is far too useful to refuse.
                return $this->alone($this->struct(...));
            }
            if ($token->text === 'test' && $next->kind === TokenKind::Quote) {
                return $this->test();
            }
            if ($token->text === 'pub' && in_array($next->kind, [TokenKind::Name, TokenKind::Keyword], true)) {
                return $this->public();
            }
            if ($token->text === 'use' && in_array($next->kind, [TokenKind::Name, TokenKind::Keyword, TokenKind::Quote], true)) {
                throw new Problem($token->position, 'A `use` goes at the top of the file, before all else.');
            }
            // As a name of your own, such as in `class = 1`, the word is fine.
            if (isset(self::HABITS[$token->text]) && in_array($next->kind, [TokenKind::Name, TokenKind::Integer, TokenKind::Decimal, TokenKind::Quote, TokenKind::Keyword], true)) {
                throw new Problem($token->position, ...self::HABITS[$token->text]);
            }
        }
        $expression = $this->expression();
        $changes = $expression instanceof Name || $expression instanceof Field || $expression instanceof Item || $expression instanceof OrElse;

        return $changes && $this->atAssignment() ? $this->assignment($expression) : $expression;
    }

    /** `pub fn ...`: other files may use it. */
    private function public(): Node
    {
        $pub = $this->take();
        $token = $this->current();
        if (!in_array($token->text, ['fn', 'struct', 'enum', 'error'], true)) {
            throw in_array($token->text, ['let', 'var'], true)
                ? new Problem($pub->position, 'A variable cannot be `pub`. Let a function give it.', 'pub fn limit(): int { 100 }')
                : new Problem($pub->position, '`pub` goes before `fn`, `struct`, `enum` or `error`.', 'pub fn add(a: int, b: int): int {');
        }

        return $this->public[] = $this->statement();
    }

    /** What this file calls `User` may have another name in a program of many files. */
    private function own(string $name): string
    {
        return $this->own[$name] ?? $name;
    }

    private function atAssignment(): bool
    {
        $sign = $this->current()->kind->value;

        return str_ends_with($sign, '=') && Comparison::tryFrom($sign) === null;
    }

    private function declaration(): Declaration
    {
        $word = $this->take();
        $name = $this->ownName('a name for the variable');
        $type = null;
        if ($this->at(TokenKind::Colon)) {
            $this->take();
            $type = $this->type();
        }
        if (!$this->at(TokenKind::Assign)) {
            throw new Problem($this->current()->position, 'A variable needs a value from the start.', "{$word->text} {$name->text} = 0");
        }
        $this->take();
        $this->skipNewlines();
        $value = $this->expression();
        // Only from here on: `let file = file.read(path)?` is right.
        $this->hide($name->text);

        return new Declaration($name->position, $name->text, $word->text === 'var', $type, $value);
    }

    private function test(): Test
    {
        $this->take();
        $position = $this->current()->position;
        $name = $this->plainText($this->current(), 'The name of a test is a plain text.', 'test "adds two numbers" {');

        return new Test($position, $name, $this->alone($this->block(...)));
    }

    /** A variable that is called like a part of the library is meant from here on, as in `file.name`. */
    private function hide(string $name): void
    {
        if ($name === 'int' || in_array($name, Lexer::MODULES, true)) {
            $this->hiding[$name] = true;
        }
    }

    /**
     * What declares variables that end with it.
     *
     * @template T
     * @param \Closure(): T $parse
     * @return T
     */
    private function scoped(\Closure $parse): mixed
    {
        $outside = $this->hiding;
        $result = $parse();
        $this->hiding = $outside;

        return $result;
    }

    /**
     * What does not see the variables around it.
     *
     * @template T
     * @param \Closure(): T $parse
     * @return T
     */
    private function alone(\Closure $parse): mixed
    {
        return $this->scoped(function () use ($parse): mixed {
            $this->hiding = [];

            return $parse();
        });
    }

    /** A text without values in it. */
    private function plainText(Token $quote, string $problem, string $write): string
    {
        $parts = $quote->kind === TokenKind::Quote ? $this->text($this->take())->parts : [];
        if (count($parts) !== 1 || !is_string($parts[0])) {
            throw new Problem($quote->position, $problem, $write);
        }

        return $parts[0];
    }

    private function assignment(Expression $target): Assignment
    {
        $sign = $this->take();
        $this->skipNewlines();
        $operator = $sign->kind === TokenKind::Assign ? null : Operator::from(substr($sign->text, 0, -1));

        return new Assignment($target->position, $target, $operator, $this->expression());
    }

    private function function(): FunctionDeclaration
    {
        $this->take();
        $name = $this->ownName('a name for the function');
        $parameters = $this->parameters(true);
        if ($this->at(TokenKind::Arrow)) {
            throw new Problem($this->current()->position, 'The result type of a function comes after `:`.', 'fn add(a: int, b: int): int {');
        }

        return new FunctionDeclaration($name->position, $this->own($name->text), $parameters, $this->result(), $this->fails(), $this->block());
    }

    /** `fn(a: int): int { a + 1 }`, where the types may be left out. */
    private function functionOf(): FunctionOf
    {
        $fn = $this->take();
        $parameters = $this->parameters(false);
        $result = $this->result();
        $fails = $this->fails();
        if ($this->current()->text === 'use') {
            throw new Problem($this->current()->position, 'A function without a name sees the variables around it by itself. Remove the `use (...)`.', 'fn(x) { x + limit }');
        }
        if (!$this->at(TokenKind::OpenBlock)) {
            throw new Problem($this->current()->position, 'What a function does stands in `{ }`, and its result type after a `:`.', 'fn(x) { x + 1 }');
        }

        return new FunctionOf($fn->position, $parameters, $result, $fails, $this->block());
    }

    /** What a function gives, after the `:`. */
    private function result(): ?TypeName
    {
        if (!$this->at(TokenKind::Colon)) {
            return null;
        }
        $this->take();
        $result = $this->type();
        if ($result->fails !== [] && !$result->isMaybe && $result !== $this->groupedType) {
            throw new Problem($result->position, 'This `fails` could be of either function. Put the type of the inner one in parentheses.', '(fn(int): int) fails NotFound');
        }

        return $result;
    }

    /** @return list<Parameter> */
    private function parameters(bool $needTypes): array
    {
        $open = $this->expect(TokenKind::Open);
        $this->skipNewlines();
        $parameters = [];
        while (!$this->at(TokenKind::Close)) {
            $parameter = $this->ownName('a parameter');
            $hasType = $this->at(TokenKind::Colon);
            if (!$hasType && $needTypes) {
                throw new Problem($parameter->position, "The parameter `{$parameter->text}` needs a type.", "{$parameter->text}: int");
            }
            if ($hasType) {
                $this->take();
            }
            $parameters[] = new Parameter($parameter->position, $parameter->text, $hasType ? $this->type() : null);
            $this->hide($parameter->text);
            $this->skipNewlines();
            if (!$this->at(TokenKind::Comma)) {
                break;
            }
            $this->take();
            $this->skipNewlines();
        }
        $this->close($open);

        return $parameters;
    }

    /**
     * @param bool $isType Whether it is that of a type, after which a comma can also go on with something else.
     * @return list<array{Position, string}>
     */
    private function fails(bool $isType = false): array
    {
        $next = $this->index;
        while ($this->tokens[$next]->kind === TokenKind::Newline) {
            $next++;
        }
        if ($this->tokens[$next]->kind !== TokenKind::Keyword || $this->tokens[$next]->text !== 'fails') {
            return [];
        }
        // It may stand on a line of its own.
        $this->index = $next + 1;
        $fails = [];
        do {
            $name = $this->name('the name of an error');
            $fails[] = [$name->position, $this->own($name->text)];
            $more = $this->at(TokenKind::Comma) && (!$isType || $this->errorFollows());
            if ($more) {
                $this->takeOperator();
            }
        } while ($more);

        return $fails;
    }

    /** Whether the name of a type is behind this comma, and not that of a field or a parameter. */
    private function errorFollows(): bool
    {
        for ($next = $this->index + 1; $this->tokens[$next]->kind === TokenKind::Newline; $next++);

        return $this->tokens[$next]->kind === TokenKind::Name && self::isCapital($this->tokens[$next]->text);
    }

    /** `struct User { ... }`, `error NotFound` or `error OutOfStock { ... }`. */
    private function struct(): StructDeclaration
    {
        $kind = $this->take()->text;
        $isError = $kind === 'error';
        $name = $this->newName("a name for the {$kind}");
        if (!self::isCapital($name->text)) {
            throw new Problem($name->position, "The name of a {$kind} starts with a capital.", "{$kind} " . ucfirst($name->text) . ($isError ? '' : ' {'));
        }
        if ($isError && !$this->at(TokenKind::OpenBlock)) {
            return new StructDeclaration($name->position, $this->own($name->text), [], true);
        }
        return new StructDeclaration($name->position, $this->own($name->text), $this->declaredFields(), $isError);
    }

    /** @return list<array{Position, string, TypeName, ?Expression}> */
    private function declaredFields(): array
    {
        $fields = [];
        $this->each(function () use (&$fields): void {
            $field = $this->ownName('a field');
            if (!$this->at(TokenKind::Colon)) {
                throw new Problem($field->position, "The field `{$field->text}` needs a type.", "{$field->text}: string");
            }
            $this->take();
            $type = $this->type();
            $default = null;
            if ($this->at(TokenKind::Assign)) {
                $this->take();
                $default = $this->expression();
            }
            $fields[] = [$field->position, $field->text, $type, $default];
        });

        return $fields;
    }

    private function enum(): EnumDeclaration
    {
        $this->take();
        $name = $this->newName('a name for the enum');
        if (!self::isCapital($name->text)) {
            throw new Problem($name->position, 'The name of an enum starts with a capital.', 'enum ' . ucfirst($name->text) . ' {');
        }
        $variants = [];
        $this->each(function () use (&$variants): void {
            $variant = $this->newName('a variant');
            if (!self::isCapital($variant->text)) {
                throw new Problem($variant->position, 'The name of a variant starts with a capital.', ucfirst($variant->text));
            }
            $fields = $this->at(TokenKind::OpenBlock) ? $this->declaredFields() : [];
            $text = null;
            if ($this->at(TokenKind::Assign)) {
                $this->take();
                $text = $this->plainText($this->current(), 'What a variant is as text is a plain text.', "{$variant->text} = \"" . lcfirst($variant->text) . '"');
            }
            $variants[] = [$variant->position, $variant->text, $fields, $text];
        });

        return new EnumDeclaration($name->position, $this->own($name->text), $variants);
    }

    /**
     * What stands in `{ }` on lines of its own, or with commas between.
     *
     * @param \Closure(): void $one
     */
    private function each(\Closure $one): void
    {
        $open = $this->expect(TokenKind::OpenBlock);
        // Lines end again, even when this is inside brackets.
        $brackets = $this->open;
        $this->open = 0;
        while (true) {
            while ($this->at(TokenKind::Newline) || $this->at(TokenKind::Comma)) {
                $this->index++;
            }
            if ($this->at(TokenKind::End)) {
                throw new Problem($open->position, 'This `{` is never closed.');
            }
            if ($this->at(TokenKind::CloseBlock)) {
                break;
            }
            $this->nested($one);
            if (!in_array($this->current()->kind, [TokenKind::Newline, TokenKind::Comma, TokenKind::CloseBlock, TokenKind::End], true)) {
                throw new Problem($this->current()->position, "Expected the end of the line, found {$this->current()->describe()}.");
            }
        }
        $this->take();
        $this->open = $brackets;
    }

    private function for(): ForRange|ForItem
    {
        $this->take();
        if ($this->at(TokenKind::Open)) {
            throw new Problem($this->current()->position, 'A `for` goes over a range or a list, without brackets.', 'for i in 0..10 {');
        }
        $name = $this->ownName('a name for each item');
        $key = null;
        if ($this->at(TokenKind::Comma)) {
            $this->take();
            $key = $name;
            $name = $this->ownName('a name for each value');
        }
        if (!$this->atWord('in')) {
            throw new Problem($this->current()->position, "Expected `in`, found {$this->current()->describe()}.", "for {$name->text} in 0..10 {");
        }
        $this->take();
        $from = $this->expression();
        if (!$this->at(TokenKind::Range)) {
            $this->hide($name->text);
            $this->hide($key->text ?? '');

            return new ForItem($name->position, $name->text, $from, $this->block(), $key?->text);
        }
        if ($key !== null) {
            throw new Problem($key->position, 'A range has one name for its numbers.', "for {$key->text} in 0..10 {");
        }
        $this->take();
        $this->skipNewlines();

        $to = $this->expression();
        $this->hide($name->text);

        return new ForRange($name->position, $name->text, $from, $to, $this->block());
    }

    private function if(): IfElse|IfLet
    {
        $if = $this->take();
        $isLet = $this->atWord('let');
        $name = null;
        if ($isLet) {
            $this->take();
            $name = $this->ownName('a name for the value');
            $this->expect(TokenKind::Assign);
        }
        $condition = $this->condition();
        $then = $this->scoped(function () use ($name): Block {
            $this->hide($name->text ?? '');

            return $this->block();
        });
        $else = null;
        if ($this->atWord('else')) {
            $word = $this->take();
            // `else if` is an else with only an if in it.
            $else = $this->atWord('if') ? new Block($word->position, [$this->nested($this->if(...))]) : $this->block();
        }

        return $isLet ? new IfLet($name->position, $name->text, $condition, $then, $else) : new IfElse($if->position, $condition, $then, $else);
    }

    private function condition(): Expression
    {
        $condition = $this->expression();
        if ($this->at(TokenKind::Assign)) {
            throw new Problem($this->current()->position, 'To compare, use `==`.', '==');
        }

        return $condition;
    }

    private function block(): Block
    {
        $open = $this->expect(TokenKind::OpenBlock);
        // Inside a block lines end again, even when the block is inside brackets.
        $brackets = $this->open;
        $this->open = 0;
        $statements = $this->scoped(fn(): array => $this->nested($this->statements(...)));
        $this->open = $brackets;
        if ($this->at(TokenKind::End)) {
            throw new Problem($open->position, 'This `{` is never closed.');
        }
        $this->take();

        return new Block($open->position, $statements);
    }

    private function type(): TypeName
    {
        if ($this->atWord('fn')) {
            return $this->functionType();
        }
        if ($this->at(TokenKind::Open)) {
            return $this->typeInBrackets($this->take());
        }
        $name = $this->name('a type');
        if ($this->at(TokenKind::Dot)) {
            throw self::unknownFile($name);
        }
        $of = [];
        if ($this->at(TokenKind::Less)) {
            $this->take();
            $of[] = $this->nested($this->type(...));
            if ($this->at(TokenKind::Comma)) {
                $this->take();
                $of[] = $this->nested($this->type(...));
            }
            if ($this->at(TokenKind::ShiftRight)) {
                // The end of two types at once, as in `list<list<int>>`.
                $this->tokens[$this->index] = new Token(TokenKind::Greater, '>', $this->current()->position);
            } else {
                $this->expect(TokenKind::Greater);
            }
        }
        if ($this->at(TokenKind::OrElse)) {
            throw new Problem($this->current()->position, 'One `?` is enough: a value is there or not.', '?');
        }
        $isMaybe = $this->at(TokenKind::Question);
        if ($isMaybe) {
            $this->take();
        }

        return new TypeName($name->position, self::isCapital($name->text) ? $this->own($name->text) : $name->text, $of, $isMaybe);
    }

    /** `fn(int, string): bool fails NotFound`: like a declaration, but without names. */
    private function functionType(): TypeName
    {
        $fn = $this->take();
        if (!$this->at(TokenKind::Open)) {
            throw new Problem($fn->position, 'The type of a function says in `( )` what it takes, and then what it gives.', 'fn(int): string');
        }
        $open = $this->take();
        $this->open++;
        $of = [];
        $this->skipNewlines();
        while (!$this->at(TokenKind::Close)) {
            if ($this->at(TokenKind::Name) && $this->tokens[$this->index + 1]->kind === TokenKind::Colon) {
                throw new Problem($this->current()->position, 'The type of a function has only types in its `( )`, and no names.', 'fn(int): string');
            }
            $of[] = $this->nested($this->type(...));
            $this->skipNewlines();
            if (!$this->at(TokenKind::Comma)) {
                break;
            }
            $this->takeOperator();
        }
        $this->open--;
        $this->close($open);
        if ($this->at(TokenKind::Arrow)) {
            throw new Problem($this->current()->position, 'The result type of a function comes after `:`.', 'fn(int): string');
        }
        $result = $this->nested($this->result(...));
        $fails = $this->fails(true);
        if ($this->at(TokenKind::Question)) {
            throw new Problem($this->current()->position, 'For a function that may be missing, its type stands in parentheses.', '(fn(int): string)?');
        }

        return new TypeName($fn->position, 'fn', $of, false, $result, $fails);
    }

    /** `(fn(int): string)?`, as without the brackets the `?` would be about the `string`. */
    private function typeInBrackets(Token $open): TypeName
    {
        $type = $this->nested($this->type(...));
        if ($type->name !== 'fn' || $type->isMaybe) {
            throw new Problem($open->position, 'Only the type of a function can stand in parentheses.');
        }
        $this->close($open);
        if ($this->at(TokenKind::Question)) {
            $this->take();

            return new TypeName($type->position, 'fn', $type->of, true, $type->result, $type->fails);
        }

        return $this->groupedType = $type;
    }

    private function name(string $what): Token
    {
        $token = $this->current();
        if ($token->kind === TokenKind::Keyword) {
            throw new Problem($token->position, "`{$token->text}` is a word of the language. Choose another name.");
        }
        if ($token->kind !== TokenKind::Name) {
            throw new Problem($token->position, "Expected {$what}, found {$token->describe()}.");
        }

        return $this->take();
    }

    /** A name that something gets here, so not one of the library: `http.Request` is one name. */
    private function newName(string $what): Token
    {
        $name = $this->name($what);
        $module = strstr($name->text, '.', true);
        if (!$name->position->isLibrary && in_array($module, Lexer::MODULES, true)) {
            throw new Problem($name->position, "Names that start with `{$module}.` are those of the library. Choose another name.", substr($name->text, strlen($module) + 1));
        }

        return $name;
    }

    /** A name for anything but a type. That is how `if a {` and `A { }` are told apart. */
    private function ownName(string $what): Token
    {
        $name = $this->newName($what);
        if (self::isCapital($name->text)) {
            throw new Problem($name->position, 'Only the names of your types start with a capital.', lcfirst($name->text));
        }

        return $name;
    }

    /** `users.User` without a `use "users"`. With it that is one name: see Program. */
    private static function unknownFile(Token $name): Problem
    {
        if (in_array($name->text, Lexer::MODULES, true)) {
            $names = implode(', ', array_map(static fn(string $one): string => "`{$one}`", Library::names($name->text)));

            return new Problem($name->position, "There is no such thing in `{$name->text}`. It has {$names}.");
        }

        if ($name->text === 'int') {
            return new Problem($name->position, 'The largest `int` is `int.max`, and the smallest `int.min`.', 'int.max');
        }

        return new Problem($name->position, "There is no file `{$name->text}` here. Name it at the top.", "use \"{$name->text}\"");
    }

    private static function isCapital(string $name): bool
    {
        // Of `http.Request` it is the R that counts.
        $name = substr($name, (int) strrpos(".{$name}", '.'));
        return $name[0] >= 'A' && $name[0] <= 'Z';
    }

    private function expression(): Expression
    {
        $value = $this->or();
        if (!$this->continues(TokenKind::OrElse)) {
            return $value;
        }
        $operator = $this->takeOperator();
        $leaves = $this->current()->kind === TokenKind::Keyword && in_array($this->current()->text, ['return', 'break', 'continue'], true);
        // From the right, so that `a ?? b ?? c` tries one after the other.
        $other = $leaves ? $this->statement() : $this->nested($this->expression(...));
        $this->refuseMixed($other instanceof Expression ? $other : null, $operator);

        return new OrElse($operator->position, $value, new Block($other->position, [$other]));
    }

    private function or(): Expression
    {
        $left = $this->and();
        while ($this->continues(TokenKind::Or)) {
            $operator = $this->takeOperator();
            $left = new Logic($operator->position, false, $left, $this->and());
        }

        return $left;
    }

    private function and(): Expression
    {
        $left = $this->comparison();
        while ($this->continues(TokenKind::And)) {
            $operator = $this->takeOperator();
            $left = new Logic($operator->position, true, $left, $this->comparison());
        }

        return $left;
    }

    private function comparison(): Expression
    {
        $left = $this->bits();
        $comparison = $this->nextComparison();
        if ($comparison === null) {
            return $left;
        }
        $operator = $this->takeOperator();
        $this->refuseMixed($left, $operator);
        $right = $this->bits();
        $this->refuseMixed($right, $operator);
        $result = new Compare($operator->position, $comparison, $left, $right);
        if ($this->nextComparison() !== null) {
            throw new Problem($this->current()->position, 'Comparisons cannot be chained.', 'a < b && b < c');
        }

        return $result;
    }

    private function nextComparison(): ?Comparison
    {
        $this->endOfLineInBrackets();

        return Comparison::tryFrom($this->current()->kind->value);
    }

    /**
     * `a & b`, and more of the same. PHP, C and Python each have an order of their own between these and all
     * others, so nobody reads `a & b == c` the same. Here it takes parentheses.
     */
    private function bits(): Expression
    {
        $left = $this->sum();
        // The end of a line inside of brackets is behind us already.
        if (!in_array($this->current()->kind, self::OF_BITS, true)) {
            return $left;
        }
        $first = $this->current();
        if ($left instanceof Binary && $left !== $this->grouped) {
            throw self::mixed($left->operator->value, $first->text, $first->position, true);
        }
        while ($this->continues(...self::OF_BITS)) {
            $operator = $this->takeOperator();
            if ($operator->kind !== $first->kind) {
                throw self::mixed($first->text, $operator->text, $operator->position, true);
            }
            $left = new Binary($operator->position, Operator::from($operator->text), $left, $this->value());
            if ($this->continues(TokenKind::Plus, TokenKind::Minus, TokenKind::Star, TokenKind::Slash, TokenKind::Percent)) {
                throw self::mixed($first->text, $this->current()->text, $this->current()->position, false);
            }
        }

        return $left;
    }

    /** For an operator that is next to one of bits without parentheses around that. */
    private function refuseMixed(?Expression $side, Token $operator): void
    {
        if ($side instanceof Binary && $side->operator->isOfBits() && $side !== $this->grouped) {
            $isLeft = [$side->position->line, $side->position->column] < [$operator->position->line, $operator->position->column];
            throw $isLeft ? self::mixed($side->operator->value, $operator->text, $operator->position, true) : self::mixed($operator->text, $side->operator->value, $side->position, false);
        }
    }

    /** @param bool $isFirst Whether what comes first is likely meant to be first. */
    private static function mixed(string $first, string $second, Position $position, bool $isFirst): Problem
    {
        return new Problem($position, "`{$first}` and `{$second}` together need parentheses, as languages differ in which goes first.", $isFirst ? "(a {$first} b) {$second} c" : "a {$first} (b {$second} c)");
    }

    private function sum(): Expression
    {
        $left = $this->product();
        while ($this->continues(TokenKind::Plus, TokenKind::Minus)) {
            $operator = $this->takeOperator();
            $left = new Binary($operator->position, Operator::from($operator->text), $left, $this->product());
        }

        return $left;
    }

    private function product(): Expression
    {
        $left = $this->value();
        while ($this->continues(TokenKind::Star, TokenKind::Slash, TokenKind::Percent)) {
            $operator = $this->takeOperator();
            $left = new Binary($operator->position, Operator::from($operator->text), $left, $this->value());
        }

        return $left;
    }

    private function value(): Expression
    {
        return $this->nested(function (): Expression {
            $token = $this->current();
            if ($token->kind === TokenKind::Keyword) {
                return match ($token->text) {
                    'true', 'false' => $this->parts(new Boolean($this->take()->position, $token->text === 'true')),
                    'if' => $this->if(),
                    'fail' => $this->fail(),
                    'match' => $this->match(),
                    'none' => new Nothing($this->take()->position),
                    // With the variables around it: it cannot see them yet, and will later.
                    'fn' => $this->scoped($this->functionOf(...)),
                    default => throw new Problem($token->position, "Expected a value, found `{$token->text}`."),
                };
            }

            if ($this->isHidden($token)) {
                return $this->parts($this->ofVariable($this->take()));
            }

            return $this->parts(match ($token->kind) {
                TokenKind::Quote => $this->text($this->take()),
                TokenKind::OpenList => $this->list($this->take()),
                TokenKind::Integer => $this->integer($this->take(), $token->text),
                TokenKind::Decimal => new Decimal($this->take()->position, (float) $token->text),
                TokenKind::Minus => $this->negative($this->take()),
                TokenKind::Not => new Not($this->take()->position, $this->value()),
                TokenKind::Tilde => new Invert($this->take()->position, $this->value()),
                TokenKind::Open => $this->group($this->take()),
                TokenKind::Name => $this->nameOrCall($this->take()),
                TokenKind::Dot => throw $this->startsWithPoint($token),
                TokenKind::Pipe, TokenKind::Or => throw new Problem($token->position, ...Habits::FUNCTION),
                default => throw new Problem($token->position, "Expected a value, found {$token->describe()}."),
            });
        });
    }

    /** Whether `file.name`, or `math.e`, is about a variable here and not the library. Types start with a capital, and no field does. */
    private function isHidden(Token $token): bool
    {
        $name = $token->name ?? ($token->kind === TokenKind::Name ? $token->text : '');

        return $this->hiding !== [] && str_contains($name, '.') && isset($this->hiding[strstr($name, '.', true)]) && !self::isCapital($name);
    }

    /** `file.name` where `file` is a variable: a field of it, or a method. */
    private function ofVariable(Token $token): Expression
    {
        [$variable, $name] = explode('.', $token->name ?? $token->text);
        $object = new Name($token->position, $variable);
        $at = $token->position;
        $position = new Position($at->line, $at->column + strlen($variable) + 1, $at->file, $at->isLibrary);

        return $this->at(TokenKind::Open) ? new MethodCall($position, $object, $name, $this->arguments()) : new Field($position, $object, $name);
    }

    /** What comes after a value: `.name`, `.method(...)` and `[index]`, as often as wanted. */
    private function parts(Expression $value): Expression
    {
        while (true) {
            $this->endOfLineInBrackets();
            if ($this->at(TokenKind::Newline)) {
                // A line that starts with a dot goes on with the one before it.
                $next = $this->index;
                while ($this->tokens[$next]->kind === TokenKind::Newline) {
                    $next++;
                }
                if ($this->tokens[$next]->kind !== TokenKind::Dot) {
                    return $value;
                }
                $this->index = $next;
            }
            if ($this->at(TokenKind::OpenList)) {
                $open = $this->take();
                $this->open++;
                $this->skipNewlines();
                $index = $this->expression();
                $this->open--;
                $this->close($open, TokenKind::CloseList);
                $value = new Item($open->position, $value, $index);
            } elseif ($this->at(TokenKind::Dot)) {
                $this->take();
                if ($this->at(TokenKind::Quote) || $this->at(TokenKind::Integer) || $this->at(TokenKind::Decimal)) {
                    throw new Problem($this->tokens[$this->index - 1]->position, 'Pep joins text with `+`, or puts values in it.', '"Hello {name}"');
                }
                $name = $this->name('a name after the dot');
                $value = $this->at(TokenKind::Open)
                    ? new MethodCall($name->position, $value, $name->text, $this->arguments())
                    : new Field($name->position, $value, $name->text);
            } elseif ($this->at(TokenKind::Open)) {
                $value = new CallValue($this->current()->position, $value, $this->arguments());
            } elseif ($this->at(TokenKind::Question)) {
                $value = $this->propagate($value);
            } elseif ($this->atWord('catch')) {
                $value = $this->catch($value);
            } elseif ($this->current()->text === 'as' && isset(Habits::CASTS[$this->tokens[$this->index + 1]->text])) {
                throw new Problem($this->current()->position, 'Pep has no `as` for values.', 'x.' . Habits::CASTS[$this->tokens[$this->index + 1]->text]);
            } else {
                return $value;
            }
        }
    }

    private function propagate(Expression $value): Propagate
    {
        $question = $this->take();
        $after = $this->current();
        $startsValue = in_array($after->kind, [TokenKind::Integer, TokenKind::Decimal, TokenKind::Quote, TokenKind::Name, TokenKind::Open, TokenKind::Minus], true)
            || ($after->kind === TokenKind::Keyword && in_array($after->text, ['true', 'false', 'if'], true));
        if ($after->kind === TokenKind::Open && !$value instanceof Name && $this->tokens[$this->afterBrackets()]->kind !== TokenKind::Colon) {
            // `make()?(1)` calls what came out of it.
            $startsValue = false;
        }
        // `a? - 1` goes on after the failure; `a ? -1 : 1` is a habit.
        if ($startsValue && $after->kind !== TokenKind::Minus) {
            throw new Problem($question->position, 'Pep has no `? :`. An `if` has a value.', 'let x = if a { 1 } else { 2 }');
        }
        if (!$value instanceof Call && !$value instanceof CallValue && !$value instanceof MethodCall) {
            throw new Problem($question->position, '`?` goes right after a call, and passes its failure on.', 'find(1)?');
        }

        return new Propagate($question->position, $value);
    }

    private function catch(Expression $value): CatchFailures
    {
        $catch = $this->take();
        if (!$value instanceof Call && !$value instanceof CallValue && !$value instanceof MethodCall) {
            throw new Problem($catch->position, '`catch` goes right after a call' . ($value instanceof Propagate ? ', without a `?` before it.' : '.'), 'find(1) catch {');
        }
        $arms = [];
        $this->each(function () use (&$arms): void {
            $arms[] = $this->scoped($this->arm(...));
        });
        $passesOn = $this->at(TokenKind::Question) ? $this->take()->position : null;

        return new CatchFailures($catch->position, $value, $arms, $passesOn);
    }

    private function arm(): CatchArm
    {
        $name = $this->name('the name of an error');
        if ($this->at(TokenKind::Dot)) {
            throw self::unknownFile($name);
        }
        $fields = $this->at(TokenKind::OpenBlock) ? $this->boundFields() : [];

        return new CatchArm($name->position, $name->text === '_' ? null : $this->own($name->text), $fields, $this->armBody("{$name->text} -> ..."));
    }

    private function armBody(string $write): Block
    {
        if (!$this->at(TokenKind::Arrow)) {
            throw new Problem($this->current()->position, "Expected `->`, found {$this->current()->describe()}.", $write);
        }
        $arrow = $this->takeOperator();

        return $this->at(TokenKind::OpenBlock) ? $this->block() : new Block($arrow->position, [$this->statement()]);
    }

    /**
     * `{ left, name: product }`
     *
     * @return list<array{Position, string, string}>
     */
    private function boundFields(): array
    {
        $fields = [];
        $open = $this->take();
        $this->open++;
        $this->skipNewlines();
        while (!$this->at(TokenKind::CloseBlock)) {
            $field = $this->ownName('the name of a field');
            $given = $field;
            if ($this->at(TokenKind::Colon)) {
                $this->take();
                $given = $this->ownName('another name for it');
            }
            $fields[] = [$given->position, $field->text, $given->text];
            $this->hide($given->text);
            $this->skipNewlines();
            if (!$this->at(TokenKind::Comma)) {
                break;
            }
            $this->take();
            $this->skipNewlines();
        }
        $this->open--;
        $this->close($open, TokenKind::CloseBlock);

        return $fields;
    }

    private function match(): MatchOn
    {
        $match = $this->take();
        $subject = $this->expression();
        $arms = [];
        $this->each(function () use (&$arms): void {
            $arms[] = $this->scoped(function (): MatchArm {
                $patterns = [$this->pattern(false)];
                while ($this->at(TokenKind::Pipe)) {
                    $this->takeOperator();
                    $patterns[] = $this->pattern(false);
                }

                return new MatchArm($patterns[0]->position, $patterns, $this->armBody('_ -> ...'));
            });
        });

        return new MatchOn($match->position, $subject, $arms);
    }

    private function pattern(bool $inList): Pattern
    {
        $token = $this->current();
        if ($token->kind === TokenKind::Decimal || ($token->kind === TokenKind::Minus && $this->tokens[$this->index + 1]->kind === TokenKind::Decimal)) {
            throw new Problem($token->position, 'A float is no pattern, as two that look the same can differ a little. Compare it with an `if`.', 'if x < 1.5 {');
        }
        if ($token->kind === TokenKind::Integer || $token->kind === TokenKind::Minus) {
            $this->take();
            if ($token->kind === TokenKind::Minus && !$this->at(TokenKind::Integer)) {
                throw new Problem($token->position, 'Expected a number after `-`.');
            }

            return new Pattern($token->position, $token->kind === TokenKind::Minus ? $this->negative($token) : $this->integer($token, $token->text));
        }
        if ($token->kind === TokenKind::Quote) {
            return new Pattern($token->position, $this->text($this->take()));
        }
        if ($token->kind === TokenKind::Keyword && in_array($token->text, ['true', 'false'], true)) {
            return new Pattern($token->position, new Boolean($this->take()->position, $token->text === 'true'));
        }
        if ($token->kind === TokenKind::Keyword && $token->text === 'none') {
            throw new Problem($token->position, 'For a value that may be missing use `if let` or `??`.', 'if let value = ... {');
        }
        if ($token->kind === TokenKind::OpenList && !$inList) {
            $open = $this->take();
            $this->open++;
            $items = [];
            $this->skipNewlines();
            while (!$this->at(TokenKind::CloseList)) {
                $items[] = $this->pattern(true);
                $this->skipNewlines();
                if (!$this->at(TokenKind::Comma)) {
                    break;
                }
                $this->take();
                $this->skipNewlines();
            }
            $this->open--;
            $this->close($open, TokenKind::CloseList);

            return new Pattern($open->position, items: $items);
        }
        $name = $this->name('something to compare with');
        if ($name->text === '_') {
            return new Pattern($name->position);
        }
        if (self::isCapital($name->text) && !$inList) {
            if ($this->at(TokenKind::Dot)) {
                // `Shape.Square` in full is a habit from other languages. Here the enum is known.
                throw new Problem($name->position, 'Only the name of the variant is needed here.', $this->tokens[$this->index + 1]->text);
            }

            return new Pattern($name->position, variant: $name->text, fields: $this->at(TokenKind::OpenBlock) ? $this->boundFields() : []);
        }
        if (!$inList) {
            throw new Problem($name->position, "`{$name->text}` is nothing to compare with. Use a value, a variant, or `_` for all others.", '_');
        }

        $this->hide($name->text);

        return new Pattern($name->position, name: $name->text);
    }

    private function fail(): Fail
    {
        $fail = $this->take();
        $name = $this->name('the name of an error');
        $error = $this->at(TokenKind::OpenBlock) ? $this->structOf($name) : new StructOf($name->position, $this->own($name->text), []);

        return new Fail($fail->position, $error);
    }

    private function text(Token $quote): Text
    {
        $parts = [];
        while (!$this->at(TokenKind::Quote)) {
            $token = $this->take();
            if ($token->kind === TokenKind::Chunk) {
                $parts[] = $token->text;
                continue;
            }
            if ($this->at(TokenKind::CloseValue)) {
                throw new Problem($token->position, 'There is nothing between these braces. For a plain brace write `\{`.', '\{');
            }
            $parts[] = $this->expression();
            if (!$this->at(TokenKind::CloseValue)) {
                throw new Problem($this->current()->position, "Expected `}`, found {$this->current()->describe()}.");
            }
            $this->take();
        }
        $this->take();

        return new Text($quote->position, $parts);
    }

    private function list(Token $open): ListOf|MapOf
    {
        $entries = $items = [];
        $this->open++;
        $this->skipNewlines();
        while (!$this->at(TokenKind::CloseList)) {
            $item = $this->expression();
            if ($this->at(TokenKind::Colon) && $items === []) {
                $this->take();
                $this->skipNewlines();
                $entries[] = [$item, $this->expression()];
            } elseif ($this->at(TokenKind::Colon)) {
                throw new Problem($items[0]->position, 'Each value of a map needs a key.', '... : ...');
            } elseif ($entries !== []) {
                throw new Problem($item->position, 'Each key of a map needs a value.', '... : ...');
            } else {
                $items[] = $item;
            }
            $this->skipNewlines();
            if (!$this->at(TokenKind::Comma)) {
                break;
            }
            $this->take();
            $this->skipNewlines();
        }
        $this->open--;
        $this->close($open, TokenKind::CloseList);

        return $entries === [] ? new ListOf($open->position, $items) : new MapOf($open->position, $entries);
    }

    /**
     * Expressions with commas between them, up to the closing bracket.
     *
     * @return list<Expression>
     */
    private function values(Token $open, TokenKind $close): array
    {
        $this->open++;
        $values = [];
        $this->skipNewlines();
        while (!$this->at($close)) {
            $values[] = $this->expression();
            $this->skipNewlines();
            if ($this->at(TokenKind::Arrow) && $this->current()->position->line === $open->position->line) {
                throw new Problem($this->current()->position, ...Habits::FUNCTION);
            }
            if (!$this->at(TokenKind::Comma)) {
                break;
            }
            $this->take();
            $this->skipNewlines();
        }
        $this->open--;
        $this->close($open, $close);

        return $values;
    }

    /** @return list<Expression> */
    private function arguments(): array
    {
        return $this->values($this->take(), TokenKind::Close);
    }

    private function structOf(Token $name): StructOf
    {
        $open = $this->take();
        $this->open++;
        $fields = [];
        $this->skipNewlines();
        while (!$this->at(TokenKind::CloseBlock)) {
            $field = $this->name('a field');
            if (!$this->at(TokenKind::Colon)) {
                throw new Problem($this->current()->position, "The field `{$field->text}` needs a value.", "{$field->text}: ...");
            }
            $this->take();
            $this->skipNewlines();
            $fields[] = [$field->position, $field->text, $this->expression()];
            // Between two fields stands a comma or a new line, as where the struct is declared.
            $this->skipNewlines();
            $isNewLine = $this->tokens[$this->index - 1]->kind === TokenKind::Newline;
            if ($this->at(TokenKind::Comma)) {
                $this->take();
                $this->skipNewlines();
            } elseif (!$isNewLine) {
                break;
            }
        }
        $this->open--;
        $this->close($open, TokenKind::CloseBlock);

        return new StructOf($name->position, $this->own($name->text), $fields);
    }

    /**
     * @template T
     * @param \Closure(): T $parse
     * @return T
     */
    private function nested(\Closure $parse): mixed
    {
        if (++$this->depth > self::MAX_DEPTH) {
            throw new Problem($this->current()->position, 'This is nested too deeply. Split it up.');
        }
        $result = $parse();
        $this->depth--;

        return $result;
    }

    /** The smallest int has no positive counterpart, so a minus belongs to the digits after it. */
    private function negative(Token $minus): Expression
    {
        if ($this->isHidden($this->current())) {
            return new Negate($minus->position, $this->value());
        }
        if ($this->at(TokenKind::Integer)) {
            return $this->integer($minus, '-' . $this->take()->text);
        }
        if ($this->at(TokenKind::Decimal)) {
            return new Decimal($minus->position, -(float) $this->take()->text);
        }

        return new Negate($minus->position, $this->value());
    }

    private function startsWithPoint(Token $dot): Problem
    {
        $next = $this->tokens[$this->index + 1];

        return $next->kind === TokenKind::Integer || $next->kind === TokenKind::Decimal
            ? new Problem($dot->position, 'A float has a digit before its point.', "0.{$next->text}")
            : new Problem($dot->position, "Expected a value, found {$dot->describe()}.");
    }

    private function integer(Token $token, string $text): Integer
    {
        // PHP turns a number that does not fit into its nearest int, so compare the text.
        $value = (int) $text;
        if ((string) $value !== $text && $text !== '-0') {
            throw new Problem(
                $token->position,
                'This number does not fit in an int. An int goes from ' . PHP_INT_MIN . ' to ' . PHP_INT_MAX . '.',
            );
        }

        return new Integer($token->position, $value);
    }

    private function group(Token $open): Expression
    {
        $this->open++;
        $this->skipNewlines();
        $expression = $this->expression();
        $this->open--;
        $this->close($open);
        if (
            $expression instanceof Name && (isset(Habits::CASTS[$expression->name]) || $expression->name === 'bool')
            && in_array($this->current()->kind, [TokenKind::Name, TokenKind::Integer, TokenKind::Decimal, TokenKind::Quote, TokenKind::Open], true)
        ) {
            $next = $this->current();
            $text = $next->kind === TokenKind::Name || $next->kind === TokenKind::Integer || $next->kind === TokenKind::Decimal ? $next->text : ($next->kind === TokenKind::Quote ? '"..."' : '(...)');
            throw new Problem($open->position, "Pep has no `({$expression->name})` before a value.", $expression->name === 'bool' ? "{$text} != 0" : "{$text}." . Habits::CASTS[$expression->name]);
        }
        $this->grouped = $expression;

        return $expression;
    }

    private function nameOrCall(Token $name): Expression
    {
        if ($this->at(TokenKind::Open)) {
            if ($name->text === 'function' && $this->isWithoutName()) {
                throw new Problem($name->position, ...Habits::FUNCTION);
            }
            return new Call($name->position, $this->own($name->text), $this->arguments(), $name->text);
        }
        if (!self::isCapital($name->text) && $this->at(TokenKind::Dot) && $this->tokens[$this->index + 1]->kind === TokenKind::Name && self::isCapital($this->tokens[$this->index + 1]->text)) {
            throw self::unknownFile($name);
        }
        if (self::isCapital($name->text) && $this->at(TokenKind::Dot)) {
            $this->take();
            $variant = $this->name('a variant');
            if ($name->text === 'Math' && $this->at(TokenKind::Open)) {
                // The checker says what to write.
                return new Call($name->position, "Math.{$variant->text}", $this->arguments());
            }
            // In `if status == Status.Open {` a block starts, and no block starts with a name and `:`.
            $fields = $this->opensFields() ? $this->structOf($variant)->fields : [];

            return new VariantOf($name->position, $this->own($name->text), $variant->text, $fields);
        }

        return self::isCapital($name->text) && $this->at(TokenKind::OpenBlock)
            ? $this->structOf($name)
            : new Name($name->position, $name->text, $this->own[$name->text] ?? null);
    }

    /** Whether a block comes after the brackets that start here, inside of others or after a `=`: `map(function(x) { ... })`. */
    private function isWithoutName(): bool
    {
        if (!in_array($this->tokens[$this->index - 2]->kind ?? null, [TokenKind::Open, TokenKind::Comma, TokenKind::Assign, TokenKind::Colon], true)) {
            return false;
        }

        return $this->tokens[$this->afterBrackets()]->kind === TokenKind::OpenBlock;
    }

    /** The token behind the `( )` that start here, or the last one of all. */
    private function afterBrackets(): int
    {
        for ($next = $this->index, $depth = 0; $this->tokens[$next]->kind !== TokenKind::End; $next++) {
            $depth += match ($this->tokens[$next]->kind) { TokenKind::Open => 1, TokenKind::Close => -1, default => 0 };
            if ($depth === 0) {
                return $next + 1;
            }
        }

        return $next;
    }

    private function opensFields(): bool
    {
        if (!$this->at(TokenKind::OpenBlock)) {
            return false;
        }
        $next = $this->index + 1;
        while ($this->tokens[$next]->kind === TokenKind::Newline) {
            $next++;
        }

        return $this->tokens[$next]->kind === TokenKind::Name && $this->tokens[$next + 1]->kind === TokenKind::Colon;
    }

    private function close(Token $open, TokenKind $close = TokenKind::Close): void
    {
        $this->skipNewlines();
        if ($this->at(TokenKind::End)) {
            throw new Problem($open->position, "This `{$open->text}` is never closed.");
        }
        $this->expect($close);
    }

    private function expect(TokenKind $kind): Token
    {
        if (!$this->at($kind)) {
            throw new Problem($this->current()->position, "Expected `{$kind->value}`, found {$this->current()->describe()}.");
        }

        return $this->take();
    }

    private function current(): Token
    {
        return $this->tokens[$this->index];
    }

    private function at(TokenKind $kind): bool
    {
        return $this->tokens[$this->index]->kind === $kind;
    }

    private function atWord(string $keyword): bool
    {
        return $this->at(TokenKind::Keyword) && $this->current()->text === $keyword;
    }

    private function continues(TokenKind ...$kinds): bool
    {
        $this->endOfLineInBrackets();
        if ($this->at(TokenKind::Newline)) {
            // Nothing else can start with `&&`, `||` or `??`, so such a line goes on with the one before it.
            $next = $this->index;
            while ($this->tokens[$next]->kind === TokenKind::Newline) {
                $next++;
            }
            if (in_array($this->tokens[$next]->kind, [TokenKind::And, TokenKind::Or, TokenKind::OrElse], true)) {
                $this->index = $next;
            }
        }

        return in_array($this->current()->kind, $kinds, true);
    }

    private function endOfLineInBrackets(): void
    {
        if ($this->open > 0) {
            $this->skipNewlines();
        }
    }

    private function take(): Token
    {
        return $this->tokens[$this->index++];
    }

    /** A line that ends in an operator goes on. */
    private function takeOperator(): Token
    {
        $operator = $this->take();
        $this->skipNewlines();

        return $operator;
    }

    private function skipNewlines(): void
    {
        while ($this->at(TokenKind::Newline)) {
            $this->index++;
        }
    }
}
