<?php

declare(strict_types=1);

namespace Pep;

use Pep\Ast\Assignment;
use Pep\Ast\Assert;
use Pep\Ast\AssertFails;
use Pep\Ast\Binary;
use Pep\Ast\Block;
use Pep\Ast\Boolean;
use Pep\Ast\Call;
use Pep\Ast\CallValue;
use Pep\Ast\CatchArm;
use Pep\Ast\CatchFailures;
use Pep\Ast\Compare;
use Pep\Ast\ConstantDeclaration;
use Pep\Ast\Decimal;
use Pep\Ast\Defer;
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
use Pep\Ast\Range;
use Pep\Ast\ReturnResult;
use Pep\Ast\StructDeclaration;
use Pep\Ast\StructOf;
use Pep\Ast\Test;
use Pep\Ast\Text;
use Pep\Ast\TypeDeclaration;
use Pep\Ast\TypeName;
use Pep\Ast\VariantOf;
use Pep\Ast\WhileLoop;

/** Tokens to a tree. After a mistake it goes on with the next statement. */
final class Parser
{
    private const int MAX_DEPTH = 200;

    private const array OTHER_FILE = ['Another file is named at the top with `use`.', 'use "users"'];

    private const array OF_BITS = [TokenKind::Ampersand, TokenKind::Pipe, TokenKind::Caret, TokenKind::ShiftLeft, TokenKind::ShiftRight];

    private const array METHODS = ['A struct has no methods. A function takes it as a value, and stands at the top level.', 'fn double(point: Point): int {'];

    private const array NO_INTERFACE = ['Pep has no interfaces. What can be one of several is an `enum`, and what something does is a field with a function.', 'struct Route { path: string, handle: fn(Request): Response }'];

    private const array CONSTANT = ['What never changes, and every function sees, is a `const` at the top level of a file.', 'const limit = 100'];

    private const array SPREAD = ['`...` stands only at the start of a struct, and gives it the fields of another one. Two lists are joined with `+`.', 'User { ...user, name: "Dau" }'];

    /** Words before the name of a field in other languages. */
    private const array BEFORE_FIELD = ['pub', 'public', 'private', 'protected', 'readonly', 'static', 'let', 'var', 'const', 'mut', 'final'];

    /** Operators that no line starts with. A `-` can be that of a number. */
    private const array GO_ON = [
        TokenKind::Plus, TokenKind::Star, TokenKind::Slash, TokenKind::Percent, TokenKind::Equal, TokenKind::NotEqual, TokenKind::Less, TokenKind::LessOrEqual, TokenKind::Greater,
        TokenKind::GreaterOrEqual, TokenKind::Ampersand, TokenKind::Pipe, TokenKind::Caret, TokenKind::ShiftLeft, TokenKind::ShiftRight, TokenKind::Assign, TokenKind::Question,
    ];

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
        'async' => ['Pep has no `async` functions. Any function can be a piece of work, which `async.start` runs beside the rest.', 'let task = async.start(fn() { work() })'],
        'await' => ['Pep has no `await`. `async.wait` gives what a piece of work made.', 'async.wait(task)'],
        'static' => self::CONSTANT,
        'final' => self::CONSTANT,
        'switch' => ['Pep has no `switch`.', 'match status {'],
        'elseif' => ['Pep has no `elseif`.', '} else if x > 1 {'],
        'elif' => ['Pep has no `elif`.', '} else if x > 1 {'],
        'impl' => self::METHODS,
        'extend' => self::METHODS,
        'interface' => self::NO_INTERFACE,
        'trait' => self::NO_INTERFACE,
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

    /** How many were open where a condition began, or null outside of one. In it a `{` starts a block. */
    private ?int $condition = null;

    /** How many `(` and `[` are open. A line does not end inside one. */
    private int $open = 0;

    /** @var array<string, true> The variables here that are called like a part of the library, such as `file`, or like a file that is used. */
    private array $hiding = [];

    /** @var \SplObjectStorage<Token, true> The names of what is in another file that turned out to be about a variable, as `users.len`. */
    public \SplObjectStorage $ofVariables;

    /** @var array<string, true> The words of the language that were to be the name of something. */
    private array $wrongNames = [];

    /** What stood in the last `( )`. */
    private ?Expression $grouped = null;

    /** The same for the type of a function. */
    private ?TypeName $groupedType = null;

    /**
     * @param non-empty-list<Token> $tokens
     * @param array<string, string> $own What the functions and types of this file are called in the whole program.
     * @param array<string, int> $files The files that it uses, by the name that each has here.
     * @param ?\Closure(string): ?string $package What to write at the top for a file that the project has in a package with this name.
     */
    public function __construct(
        private array $tokens,
        private readonly array $own = [],
        private readonly array $files = [],
        private readonly ?\Closure $package = null,
    ) {
        $this->ofVariables = new \SplObjectStorage();
    }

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
                $this->condition = null;
                $this->hiding = $hiding;
                if (in_array($this->tokens[$start]->text, ['let', 'var'], true)) {
                    // It is a variable all the same, so what comes after it is not wrong because of this.
                    $this->hide($this->tokens[$start + ($this->isMut($start + 1) ? 2 : 1)]->text);
                }
                $this->open = 0;
                $this->skipStatement($start);
                while (($next = $this->operatorAhead() ?? $this->catchAhead()) !== null) {
                    // More of the same statement.
                    $this->index = $next;
                    $this->skipStatement($next);
                }
            }
        }
    }

    /** To the end of a statement with a mistake in it: the end of its line, or of the brackets that it has opened. */
    private function skipStatement(int $start): void
    {
        $at = $this->index;
        if (!$this->skipBrackets($start, true)) {
            // One is never closed, so only braces count.
            $this->index = $at;
            $this->skipBrackets($start, false);
        }
        if ($this->files !== []) {
            // What is not read could be about any variable with the name of a file.
            array_map(fn(Token $token) => $this->ofVariables[$token] = true, array_slice($this->tokens, $at, max(0, $this->index - $at)));
        }
    }

    /** @param bool $withAll Whether `(` and `[` count too. Gives false when one of those is never closed. */
    private function skipBrackets(int $start, bool $withAll): bool
    {
        $at = $this->index;
        $blocks = $others = 0;
        for ($this->index = $start; !$this->at(TokenKind::End); $this->index++) {
            $kind = $this->current()->kind;
            if ($this->index >= $at && $blocks === 0 && ($kind === TokenKind::Newline || $kind === TokenKind::CloseBlock)) {
                if ($others <= 0) {
                    return true;
                }
                if ($kind === TokenKind::CloseBlock || $this->startsStatement($this->index + 1)) {
                    return false;
                }
            }
            $blocks += match ($kind) { TokenKind::OpenBlock => 1, TokenKind::CloseBlock => -1, default => 0 };
            if ($withAll) {
                $others += match ($kind) { TokenKind::Open, TokenKind::OpenList => 1, TokenKind::Close, TokenKind::CloseList => -1, default => 0 };
            }
        }

        return $others <= 0;
    }

    /** Where an operator is that the next line starts with, if this one ends here and it does. */
    private function operatorAhead(): ?int
    {
        for ($next = $this->index; $this->tokens[$next]->kind === TokenKind::Newline; $next++);

        return $next > $this->index && in_array($this->tokens[$next]->kind, self::GO_ON, true) ? $next : null;
    }

    /** Where the `catch` is that the next line starts with, if this one ends here and it does. Nothing else starts with one, so it goes on with this line. */
    private function catchAhead(): ?int
    {
        for ($next = $this->index; $this->tokens[$next]->kind === TokenKind::Newline; $next++);

        return $next > $this->index && $this->tokens[$next]->kind === TokenKind::Keyword && $this->tokens[$next]->text === 'catch' ? $next : null;
    }

    /** A line that starts with an operator, for who thinks that it goes on with the one before it. */
    private static function goesOn(Token $sign): Problem
    {
        return new Problem($sign->position, "A line goes on when it ends with `{$sign->text}`, and not when the next one starts with it.", "... {$sign->text}");
    }

    /** Whether something starts here that never stands in brackets, but in a block. */
    private function startsStatement(int $index): bool
    {
        $token = $this->tokens[$index] ?? null;

        return $token?->kind === TokenKind::Keyword && in_array($token->text, ['let', 'var', 'struct', 'enum', 'for', 'while', 'return', 'defer'], true)
            && !in_array($this->tokens[$index + 1]->kind, [TokenKind::Colon, TokenKind::Comma], true);
    }

    private function endStatement(): void
    {
        $token = $this->current();
        $operator = $this->operatorAhead();
        if ($operator !== null) {
            $this->index = $operator;
            throw self::goesOn($this->current());
        }
        if (in_array($token->kind, [TokenKind::Newline, TokenKind::End, TokenKind::CloseBlock], true)) {
            return;
        }
        $habit = match (true) {
            $token->text === 'xor' => ['Pep has no `xor`.', 'a != b'],
            $token->text === 'and' => ['Pep writes `&&` for and.', '&&'],
            $token->text === 'or' => ['Pep writes `||` for or.', '||'],
            $token->kind === TokenKind::Assign => ['Only a variable can get a value. To compare, use `==`.', '=='],
            isset(self::HABITS[$token->text]) => self::HABITS[$token->text],
            $token->kind === TokenKind::Spread => self::SPREAD,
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
                    return $this->assert();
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
                    $ends = in_array($this->current()->kind, [TokenKind::Newline, TokenKind::End, TokenKind::CloseBlock, TokenKind::Comma, TokenKind::Close], true);
                    return new ReturnResult($token->position, $ends ? null : $this->expression());
                case 'defer':
                    return $this->defer();
                case 'catch':
                    throw new Problem($token->position, '`catch` goes right after a call.', 'find(1) catch {');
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
            if ($token->text === 'type' && in_array($next->kind, [TokenKind::Name, TokenKind::Keyword], true)) {
                // As with `error`: `type` is a good name for a variable.
                return $this->alone($this->typeDeclaration(...));
            }
            if ($token->text === 'const' && in_array($next->kind, [TokenKind::Name, TokenKind::Keyword], true)) {
                return $this->constant();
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
            if (in_array($token->text, ['export', 'public'], true) && $next->text === 'const') {
                throw new Problem($token->position, self::HABITS[$token->text][0], 'pub const limit = 100');
            }
            // `final class` and `static function` are about something else.
            $isOther = in_array($token->text, ['final', 'static'], true) && ($next->kind === TokenKind::Keyword || isset(self::HABITS[$next->text]));
            // As a name of your own, such as in `class = 1`, the word is fine.
            if (!$isOther && isset(self::HABITS[$token->text]) && in_array($next->kind, [TokenKind::Name, TokenKind::Integer, TokenKind::Decimal, TokenKind::Quote, TokenKind::Keyword], true)) {
                throw new Problem($token->position, ...self::HABITS[$token->text]);
            }
        }
        $expression = $this->expression();
        $changes = $expression instanceof Name || $expression instanceof Field || $expression instanceof Item || $expression instanceof OrElse;

        return $changes && $this->atAssignment() ? $this->assignment($expression) : $expression;
    }

    /** `defer { file.delete(path) catch { _ -> {} } }`. */
    private function defer(): Defer
    {
        $defer = $this->take();
        if ($this->at(TokenKind::OpenBlock)) {
            return new Defer($defer->position, $this->block());
        }
        if ($this->atAssignment()) {
            throw $this->wordOfTheLanguage($defer, true);
        }
        throw new Problem($defer->position, 'What a `defer` does stands in `{ }`.', 'defer { ... }');
    }

    /** `pub fn ...`: other files may use it. */
    private function public(): Node
    {
        $pub = $this->take();
        $token = $this->current();
        if (!in_array($token->text, ['fn', 'struct', 'enum', 'error', 'type', 'const'], true)) {
            throw in_array($token->text, ['let', 'var'], true)
                ? new Problem($pub->position, 'A variable cannot be `pub`. What never changes is a `const`, and a function can give any other value.', 'pub const limit = 100')
                : new Problem($pub->position, '`pub` goes before `fn`, `struct`, `enum`, `error`, `type` or `const`.', 'pub fn add(a: int, b: int): int {');
        }

        return $this->public[] = $this->statement();
    }

    /** `assert total == 3`, or `assert find(9) fails NotFound`. */
    private function assert(): Assert|AssertFails
    {
        $assert = $this->take();
        $value = $this->expression();
        if (!$this->atWord('fails')) {
            return new Assert($assert->position, $value);
        }
        $fails = $this->take();
        if (!$value instanceof Call && !$value instanceof CallValue && !$value instanceof MethodCall) {
            throw new Problem($fails->position, '`fails` goes right after a call' . ($value instanceof Propagate ? ', without a `?` before it.' : '.'), 'assert find(9) fails NotFound');
        }
        if (!$this->at(TokenKind::Name)) {
            return new AssertFails($assert->position, $value, null);
        }
        $name = $this->name('the name of an error');
        if ($this->at(TokenKind::Dot)) {
            throw $this->unknownFile($name, true);
        }
        if ($this->at(TokenKind::OpenBlock) || $this->at(TokenKind::Comma)) {
            throw new Problem($this->current()->position, '`fails` takes the name of one error. To look at what is in it, use `catch`.', "let left = take(9) catch { {$name->text} { left } -> left }");
        }

        return new AssertFails($assert->position, $value, new TypeName($name->position, $this->own($name->text)));
    }

    /** `type Handler = fn(Request): Response`. */
    private function typeDeclaration(): TypeDeclaration
    {
        $this->take();
        $name = $this->newName('a name for the type');
        if (!self::isCapital($name->text)) {
            throw new Problem($name->position, 'The name of a type starts with a capital.', 'type ' . ucfirst($name->text) . ' = ...');
        }
        $types = $this->typeParameters();
        if ($this->at(TokenKind::OpenBlock)) {
            throw new Problem($name->position, 'What has fields is a `struct`. A `type` gives another name to a type.', "struct {$name->text} {");
        }
        if (!$this->at(TokenKind::Assign)) {
            throw new Problem($this->current()->position, "Expected `=`, found {$this->current()->describe()}.", "type {$name->text} = ...");
        }
        $this->takeOperator();
        if ($this->at(TokenKind::OpenBlock)) {
            throw new Problem($name->position, 'What has fields is a `struct`. A `type` gives another name to a type.', "struct {$name->text} {");
        }
        $type = $first = $this->type();
        $errors = [];
        while ($this->at(TokenKind::Pipe)) {
            $pipe = $this->takeOperator();
            $next = $this->type();
            foreach ($errors === [] ? [$first, $next] : [$next] as $one) {
                if (!self::isCapital($one->name) || $one->of !== [] || $one->isMaybe) {
                    throw new Problem($pipe->position, 'A `|` stands only between the names of errors. What can be one of several is an `enum`.', "enum {$name->text} { ... }");
                }
                $errors[] = [$one->position, $one->name];
            }
        }

        if ($errors !== [] && $types !== []) {
            throw new Problem($types[0][0], 'A set of errors takes no types in `< >`, as an error has none.', "type {$name->text} = ...");
        }

        return new TypeDeclaration($name->position, $this->own($name->text), $type, $errors, $types);
    }

    /** `const limit = 100`, or `const rate: float = 0.21`. */
    private function constant(): ConstantDeclaration
    {
        $const = $this->take();
        if ($this->depth > 0) {
            $name = $this->current()->kind === TokenKind::Name ? self::small($this->current()->text) : 'limit';
            throw new Problem($const->position, 'A `const` stands at the top level of a file, where every function sees it. In a block, what never changes is a `let`.', "let {$name} = ...");
        }
        $given = $this->current()->text;
        if ($this->at(TokenKind::Name) && self::isCapital($given)) {
            // Where it is used it would be taken for a type.
            $this->tokens = array_map(fn(Token $token): Token => $token->kind === TokenKind::Name && $token->text === $given && $token !== $this->current() ? new Token($token->kind, self::small($given), $token->position) : $token, $this->tokens);
        }
        $name = $this->ownName('a name for the constant');
        if ($this->at(TokenKind::Less)) {
            throw new Problem($this->current()->position, 'A constant is one value of one type, so it takes no types in `< >`.', "const {$name->text} = ...");
        }
        $type = null;
        if ($this->at(TokenKind::Colon)) {
            $this->take();
            $type = $this->type();
        }
        if (!$this->at(TokenKind::Assign)) {
            throw new Problem($this->current()->position, 'A constant needs its value.', "const {$name->text}" . ($type === null ? '' : ': ' . $type->written()) . ' = ...');
        }
        $this->takeOperator();

        return new ConstantDeclaration($name->position, $this->own($name->text), $type, $this->expression());
    }

    /** Whether this file has a `const` with this name, or another file that is named. */
    private function isConstant(string $name): bool
    {
        return $name[0] === "\x01" || array_any($this->tokens, fn(Token $token, int $at): bool => $token->text === 'const' && $token->kind === TokenKind::Name && $this->tokens[$at + 1]->text === $name);
    }

    /** `maxUsers` for `MAX_USERS`, and `user` for `User`. */
    public static function small(string $name): string
    {
        $small = preg_match('/^[A-Z][A-Z0-9_]*$/', $name) === 1 ? lcfirst(str_replace('_', '', ucwords(strtolower($name), '_'))) : lcfirst($name);

        return in_array($small, Lexer::KEYWORDS, true) ? "{$small}Value" : $small;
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

    /** Whether the `mut` of a `let mut name` stands here. Anywhere else it is a name like any other, as in `let mut = 1`. */
    private function isMut(int $index): bool
    {
        return $this->tokens[$index]->text === 'mut' && $this->tokens[$index]->kind === TokenKind::Name
            && in_array($this->tokens[$index + 1]->kind, [TokenKind::Name, TokenKind::Keyword], true);
    }

    private function declaration(): Declaration
    {
        $word = $this->take();
        $changes = $this->isMut($this->index);
        if ($changes) {
            $this->take();
        }
        $name = $this->ownName('a name for the variable');
        $type = null;
        if ($this->at(TokenKind::Colon)) {
            $this->take();
            $type = $this->type();
        }
        if ($word->text === 'var') {
            throw new Problem($word->position, '`var` is now `let mut`.', "let mut {$name->text}" . ($type === null ? '' : ": {$type->written()}") . ' = ...');
        }
        $start = $changes ? 'let mut' : 'let';
        if (!$this->at(TokenKind::Assign)) {
            $first = match (true) {
                $type === null => '...',
                $type->isMaybe => 'none',
                default => ['int' => '0', 'float' => '0.0', 'bool' => 'false', 'string' => '""', 'list' => '[]', 'map' => '[]'][$type->name] ?? '...',
            };
            throw new Problem($this->current()->position, 'A variable needs a value from the start.', "{$start} {$name->text}" . ($type === null || $first === '...' ? '' : ': ' . $type->written()) . " = {$first}");
        }
        $this->take();
        $this->skipNewlines();
        $value = $this->expression();
        // Only from here on: `let file = file.read(path)?` is right.
        $this->hide($name->text);

        return new Declaration($name->position, $name->text, $changes, $type, $value);
    }

    private function test(): Test
    {
        $this->take();
        $position = $this->current()->position;
        $name = $this->plainText($this->current(), 'The name of a test is a plain text.', 'test "adds two numbers" {');

        return new Test($position, $name, $this->alone($this->block(...)));
    }

    /** A variable that is called like a part of the library, or like another file, is meant from here on, as in `file.name`. */
    private function hide(string $name): void
    {
        if ($name === 'int' || isset($this->files[$name]) || in_array($name, Lexer::MODULES, true)) {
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
        $types = $this->typeParameters();
        $parameters = $this->parameters(true);
        if ($this->at(TokenKind::Arrow)) {
            throw new Problem($this->current()->position, 'The result type of a function comes after `:`.', 'fn add(a: int, b: int): int {');
        }

        return new FunctionDeclaration($name->position, $this->own($name->text), $parameters, $this->result("fn {$name->text}" . ($types === [] ? '' : '<' . implode(', ', array_column($types, 1)) . '>') . self::writtenParameters($parameters), ' {'), $this->fails(), $this->block(), $types);
    }

    /** `fn(a: int): int { a + 1 }`, where the types may be left out. */
    private function functionOf(): FunctionOf
    {
        $fn = $this->take();
        if ($this->at(TokenKind::Less)) {
            throw new Problem($this->current()->position, 'A function without a name takes no types in `< >`. It sees those of the function around it.', 'fn first<T>(items: list<T>): T? {');
        }
        $parameters = $this->parameters(false);
        $result = $this->result('fn' . self::writtenParameters($parameters), ' {');
        $fails = $this->fails();
        if ($this->current()->text === 'use') {
            throw new Problem($this->current()->position, 'A function without a name sees the variables around it by itself. Remove the `use (...)`.', 'fn(x) { x + limit }');
        }
        if (!$this->at(TokenKind::OpenBlock)) {
            throw new Problem($this->current()->position, 'What a function does stands in `{ }`, and its result type after a `:`.', 'fn(x) { x + 1 }');
        }

        return new FunctionOf($fn->position, $parameters, $result, $fails, $this->block());
    }

    /** @param list<Parameter> $parameters */
    private static function writtenParameters(array $parameters): string
    {
        return '(' . implode(', ', array_map(static fn(Parameter $one): string => $one->name . ($one->type === null ? '' : ": {$one->type->written()}") . ($one->default === null ? '' : ' = ...'), $parameters)) . ')';
    }

    /**
     * What a function gives, after the `:`.
     *
     * @param string $before What stands before that, for a message, and $after what comes at the end of the line.
     */
    private function result(string $before, string $after = ''): ?TypeName
    {
        if (!$this->at(TokenKind::Colon)) {
            return null;
        }
        $this->take();
        $result = $this->type();
        if ($result->fails !== [] && !$result->isMaybe && $result !== $this->groupedType) {
            throw new Problem($result->position, 'This `fails` could be of either function. Put the type of the one that is given back in parentheses: with the `fails` if that one can fail, and without it if this function does.', "{$before}: ({$result->written()}){$after}");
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
                throw new Problem($parameter->position, "The parameter `{$parameter->text}` needs a type.", "{$parameter->text}: ...");
            }
            if ($hasType) {
                $this->take();
            }
            $type = $hasType ? $this->type() : null;
            if ($this->at(TokenKind::Assign) && !$needTypes) {
                throw new Problem($this->current()->position, 'A function without a name has no defaults: a call of a value gives all of them. Remove it, or give the function a name at the top level.');
            }
            $default = $this->at(TokenKind::Assign) ? $this->alone($this->default(...)) : null;
            if ($default === null && ($parameters[count($parameters) - 1]->default ?? null) !== null) {
                throw new Problem($parameter->position, "A call leaves values out from the end, so those with a default come last. Give `{$parameter->text}` one too, or move it to the front.", "{$parameter->text}: " . ($type?->written() ?? 'int') . ' = ...');
            }
            $parameters[] = new Parameter($parameter->position, $parameter->text, $type, $default);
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

    /** What a parameter is when it is left out. It sees none of the others. */
    private function default(): Expression
    {
        $this->takeOperator();
        $this->open++;
        $default = $this->expression();
        $this->open--;

        return $default;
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
            if ($this->at(TokenKind::Dot)) {
                throw $this->unknownFile($name, true);
            }
            $fails[] = [$name->position, $this->own($name->text)];
            // A `|` says the same, as in a `type` with several errors.
            $more = $this->at(TokenKind::Pipe) || ($this->at(TokenKind::Comma) && (!$isType || $this->errorFollows()));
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
            throw new Problem($name->position, 'The name of ' . ($isError ? 'an' : 'a') . " {$kind} starts with a capital.", "{$kind} " . ucfirst($name->text) . ($isError ? '' : ' {'));
        }
        if ($isError && $this->at(TokenKind::Less)) {
            throw new Problem($this->current()->position, 'An error takes no types in `< >`, as a `fails` names it alone. Say in its fields what it has.', "error {$name->text} { problem: string }");
        }
        $types = $isError ? [] : $this->typeParameters();
        if ($isError && !$this->at(TokenKind::OpenBlock)) {
            return new StructDeclaration($name->position, $this->own($name->text), [], true);
        }
        return new StructDeclaration($name->position, $this->own($name->text), $this->declaredFields($name->text), $isError, $types);
    }

    /**
     * `<T>` or `<K, V>` behind the name of what is declared.
     *
     * @return list<array{Position, string, bool}>
     */
    private function typeParameters(): array
    {
        if (!$this->at(TokenKind::Less)) {
            return [];
        }
        $this->take();
        $types = [];
        while (true) {
            // In the library an `async.Task<T, E>` is a number, which does not show what its `E` is.
            $isFailures = $this->atWord('fails') && $this->current()->position->isLibrary;
            if ($this->atWord('fails')) {
                $fails = $this->take();
                $isFailures || throw new Problem($fails->position, 'In `< >` stands only the name. It is for failures when it stands after a `fails` further on.', 'fn retry<T, E>(work: fn(): T fails E): T fails E {');
            }
            $name = $this->newName('a name for a type, such as `T`');
            if (!self::isCapital($name->text)) {
                throw new Problem($name->position, 'What stands for any type has a name with a capital.', ucfirst($name->text)[0]);
            }
            if (in_array($name->text, array_column($types, 1), true)) {
                throw new Problem($name->position, "There is already a `{$name->text}` in this `< >`. Choose another name.");
            }
            $types[] = [$name->position, $name->text, $isFailures];
            if ($this->at(TokenKind::Colon)) {
                throw new Problem($this->current()->position, "`{$name->text}` stands for any type, and there is no way to ask for more. What has to be done with one is a function that is handed in.", "less: fn({$name->text}, {$name->text}): bool");
            }
            if ($this->at(TokenKind::Assign)) {
                throw new Problem($this->current()->position, "`{$name->text}` has no default. Which type it is follows from where it is used.");
            }
            if (!$this->at(TokenKind::Comma)) {
                break;
            }
            $this->take();
        }
        $this->closeTypes();

        return $types;
    }

    /** `first<int>(items)`, or `Page<Link> { ... }`: whether types stand here, and not a comparison. */
    private function typesAhead(): bool
    {
        // Only names of types: `f(a < b, c > (d))` has two comparisons.
        $isType = static fn(Token $token): bool => $token->kind === TokenKind::Name
            ? self::isCapital($token->text) || in_array($token->text, ['int', 'float', 'bool', 'string', 'list', 'map'], true)
            : in_array($token->kind, [TokenKind::Comma, TokenKind::Question, TokenKind::Less], true);
        for ($next = $this->index + 1; $isType($this->tokens[$next]); $next++);
        for ($end = $next; in_array($this->tokens[$end]->kind, [TokenKind::Greater, TokenKind::ShiftRight, TokenKind::Question], true); $end++);

        return $end > $next && $next > $this->index + 1 && in_array($this->tokens[$end]->kind, [TokenKind::Open, TokenKind::OpenBlock, TokenKind::Dot], true);
    }

    /** @return list<array{Position, string, TypeName, ?Expression}> */
    private function declaredFields(string $owner): array
    {
        $fields = [];
        $this->each(function () use (&$fields, $owner): void {
            $word = $this->current();
            $next = $this->tokens[$this->index + 1];
            if (in_array($word->text, ['fn', 'function', 'func', 'def'], true) && $next->kind === TokenKind::Name) {
                $of = lcfirst($owner);
                throw new Problem($word->position, 'A struct has only fields. A function that does something with it takes it as a value, and stands at the top level.', "fn {$next->text}({$of}: {$owner}) {");
            }
            if (in_array($word->text, self::BEFORE_FIELD, true) && $next->kind === TokenKind::Name) {
                throw new Problem($word->position, "A field is only its name and its type. Remove the `{$word->text}`.", "{$next->text}: ...");
            }
            $field = $this->ownName('a field');
            if (!$this->at(TokenKind::Colon)) {
                throw new Problem($field->position, "The field `{$field->text}` needs a type.", "{$field->text}: ...");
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
        $types = $this->typeParameters();
        $variants = [];
        $this->each(function () use (&$variants, $name): void {
            if ($this->atWord('fn')) {
                throw new Problem($this->current()->position, 'An enum has only variants. A function that does something with it takes it as a value, and stands at the top level.', "fn show(" . lcfirst($name->text) . ": {$name->text}): string {");
            }
            $variant = $this->newName('a variant');
            if (!self::isCapital($variant->text)) {
                throw new Problem($variant->position, 'The name of a variant starts with a capital.', ucfirst($variant->text));
            }
            $fields = $this->at(TokenKind::OpenBlock) ? $this->declaredFields($name->text) : [];
            $text = null;
            if ($this->at(TokenKind::Assign)) {
                $this->take();
                $text = $this->plainText($this->current(), 'What a variant is as text is a plain text.', "{$variant->text} = \"" . lcfirst($variant->text) . '"');
            }
            $variants[] = [$variant->position, $variant->text, $fields, $text];
        });

        return new EnumDeclaration($name->position, $this->own($name->text), $variants, $types);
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
        $brackets = [$this->open, $this->condition];
        [$this->open, $this->condition] = [0, null];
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
            if (in_array($this->current()->kind, self::GO_ON, true)) {
                throw self::goesOn($this->current());
            }
            $this->nested($one);
            if (!in_array($this->current()->kind, [TokenKind::Newline, TokenKind::Comma, TokenKind::CloseBlock, TokenKind::End], true)) {
                throw new Problem($this->current()->position, "Expected the end of the line, found {$this->current()->describe()}.");
            }
        }
        $this->take();
        [$this->open, $this->condition] = $brackets;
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
        $over = $this->beforeBlock();
        if ($key !== null && $over instanceof Range) {
            throw new Problem($key->position, 'A range has one name for its numbers.', "for {$key->text} in 0..10 {");
        }
        $this->hide($name->text);
        $this->hide($key->text ?? '');

        return $over instanceof Range
            ? new ForRange($name->position, $name->text, $over->from, $over->to, $this->block())
            : new ForItem($name->position, $name->text, $over, $this->block(), $key?->text);
    }

    private function if(): IfElse|IfLet
    {
        $if = $this->take();
        $isLet = $this->atWord('let');
        $name = null;
        if ($isLet) {
            $this->take();
            if ($this->isMut($this->index)) {
                throw new Problem($this->current()->position, 'What an `if let` gives a name to never changes. In the block, a `let mut` can get a copy of it.', "if let {$this->tokens[$this->index + 1]->text} = ... {");
            }
            $name = $this->ownName('a name for the value');
            $this->expect(TokenKind::Assign);
        }
        $condition = $this->condition();
        $then = $this->scoped(function () use ($name): Block {
            $this->hide($name->text ?? '');

            return $this->block();
        });
        if ($this->at(TokenKind::OpenBlock)) {
            // `if shape == Shape.Square { side } {`
            throw new Problem($this->current()->position, 'After a condition a `{` starts the block. A value with fields stands in parentheses there.', 'if shape == (Shape.Square { side }) {');
        }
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
        if ($this->atWord('let')) {
            throw new Problem($this->current()->position, 'Pep has no `while let`. Leave the loop when there is nothing.', 'let item = items.pop() ?? break');
        }
        $condition = $this->beforeBlock();
        if ($this->at(TokenKind::Assign)) {
            throw new Problem($this->current()->position, 'To compare, use `==`.', '==');
        }

        return $condition;
    }

    /** An expression after which a `{` starts a block. */
    private function beforeBlock(): Expression
    {
        $outside = $this->condition;
        $this->condition = $this->open;
        $value = $this->expression();
        $this->condition = $outside;

        return $value;
    }

    private function block(): Block
    {
        $open = $this->expect(TokenKind::OpenBlock);
        // Inside a block lines end again, even when the block is inside brackets.
        $brackets = [$this->open, $this->condition];
        [$this->open, $this->condition] = [0, null];
        $statements = $this->scoped(fn(): array => $this->nested($this->statements(...)));
        [$this->open, $this->condition] = $brackets;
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
        if ($this->at(TokenKind::Spread)) {
            throw new Problem($this->current()->position, 'Here stands a type. In what a message says to write, `...` is for one that only you know.');
        }
        $name = $this->name('a type');
        if ($this->at(TokenKind::Dot)) {
            // A set of errors has a `|` on one side or the other.
            throw $this->unknownFile($name, in_array(TokenKind::Pipe, [($this->tokens[$this->index - 2] ?? null)?->kind, ($this->tokens[$this->index + 2] ?? null)?->kind], true));
        }
        $of = [];
        if ($this->at(TokenKind::Less)) {
            $this->take();
            $of[] = $this->nested($this->typeOrFailures(...));
            while ($this->at(TokenKind::Comma)) {
                $this->take();
                $of[] = $this->nested($this->typeOrFailures(...));
            }
            $this->closeTypes();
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

    /** The `>` behind the types in `< >`. It may be one sign with what follows: two in `list<list<int>>`, and also the `=` in `list<int>=[]`. */
    private function closeTypes(): void
    {
        $rest = match ($this->current()->kind) {
            TokenKind::ShiftRight => TokenKind::Greater,
            TokenKind::GreaterOrEqual => TokenKind::Assign,
            TokenKind::ShiftRightAssign => TokenKind::GreaterOrEqual,
            default => null,
        };
        if ($rest === null) {
            $this->expect(TokenKind::Greater);
            return;
        }
        $at = $this->current()->position;
        $this->tokens[$this->index] = new Token($rest, $rest->value, new Position($at->line, $at->column + 1, $at->file, $at->isLibrary));
    }

    /** What stands in `< >`: a type, or the errors for an `E`, as in `Work<int, NotFound | Closed>`. */
    private function typeOrFailures(): TypeName
    {
        $type = $this->type();
        $all = [$type];
        while ($this->at(TokenKind::Pipe)) {
            $this->takeOperator();
            $all[] = $this->type();
        }

        return count($all) === 1 ? $type : new TypeName($type->position, '|', $all);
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
        $result = $this->nested(fn(): ?TypeName => $this->result('fn(' . implode(', ', array_map(static fn(TypeName $type): string => $type->written(), $of)) . ')'));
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

    /** @param bool $isNew Whether something gets this name here. */
    private function name(string $what, bool $isNew = false): Token
    {
        $token = $this->current();
        if ($token->kind === TokenKind::Keyword) {
            throw $this->wordOfTheLanguage($token, $isNew);
        }
        if ($token->kind === TokenKind::Spread) {
            throw new Problem($token->position, ...self::SPREAD);
        }
        if ($token->kind !== TokenKind::Name) {
            throw new Problem($token->position, "Expected {$what}, found {$token->describe()}.");
        }

        return $this->take();
    }

    /** All places that use such a name are one mistake. */
    private function wordOfTheLanguage(Token $token, bool $isNew): Problem
    {
        $isKnown = !$isNew && isset($this->wrongNames[$token->text]);
        $this->wrongNames[$token->text] = true;

        return new Problem($token->position, "`{$token->text}` is a word of the language. Choose another name.", isFollowUp: $isKnown);
    }

    /** A name that something gets here, so not one of the library: `http.Request` is one name. */
    private function newName(string $what): Token
    {
        $name = $this->name($what, true);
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
            throw new Problem($name->position, 'Only the names of your types start with a capital.', self::small($name->text));
        }

        return $name;
    }

    /**
     * `users.User` without a `use "users"`, or `http.Nothing`. With the `use`, and with a name that is there, that is one name: see Program and Lexer.
     *
     * @param bool $isError Whether only an error can stand there.
     */
    private function unknownFile(Token $name, bool $isError = false): Problem
    {
        $next = $this->tokens[$this->index + 1];
        $wanted = in_array($next->kind, [TokenKind::Name, TokenKind::Keyword], true) ? $next->text : '';
        if (in_array($name->text, Lexer::MODULES, true)) {
            return Library::noType($name->position, $name->text, $wanted, $isError);
        }
        if ($name->text === 'int') {
            return new Problem($name->position, 'The largest `int` is `int.max`, and the smallest `int.min`.', 'int.max');
        }
        $package = $this->package === null ? null : ($this->package)($name->text);
        if ($package !== null) {
            return new Problem($name->position, "There is no file `{$name->text}` here. Name it at the top.", $package);
        }
        $near = Program::nearest($name->text, Lexer::MODULES);
        if ($near !== null && in_array($wanted, Library::types($near, $isError), true)) {
            return new Problem($name->position, "There is no file `{$name->text}` here, and the library has no `{$name->text}` either.", "{$near}.{$wanted}");
        }

        return new Problem($name->position, "There is no file `{$name->text}` here. Name it at the top.", "use \"{$name->text}\"");
    }

    private static function isCapital(string $name): bool
    {
        // Of `http.Request` it is the R that counts.
        $dot = strrpos($name, '.');
        $c = $name[$dot === false ? 0 : $dot + 1];

        return $c >= 'A' && $c <= 'Z';
    }

    private function expression(): Expression
    {
        $from = $this->orElse();
        if ($this->tokens[$this->index]->kind !== TokenKind::Range) {
            return $from;
        }
        $operator = $this->take();
        $this->skipNewlines();

        return new Range($operator->position, $from, $this->orElse());
    }

    private function orElse(): Expression
    {
        $value = $this->or();
        $kind = $this->nextTokenKind();
        if ($kind !== TokenKind::OrElse) {
            return $value;
        }
        $operator = $this->takeOperator();
        if ($this->at(TokenKind::OpenBlock) && !$this->spreads()) {
            return new OrElse($operator->position, $value, $this->block());
        }
        $leaves = $this->current()->kind === TokenKind::Keyword && in_array($this->current()->text, ['return', 'break', 'continue'], true);
        // From the right, so that `a ?? b ?? c` tries one after the other.
        $other = $leaves ? $this->statement() : $this->nested($this->orElse(...));
        $this->refuseMixed($other instanceof Expression ? $other : null, $operator);

        return new OrElse($operator->position, $value, new Block($other->position, [$other]));
    }

    private function or(): Expression
    {
        $left = $this->and();
        while ($this->nextTokenKind() === TokenKind::Or) {
            $operator = $this->takeOperator();
            $left = new Logic($operator->position, false, $left, $this->and());
        }

        return $left;
    }

    private function and(): Expression
    {
        $left = $this->comparison();
        while ($this->nextTokenKind() === TokenKind::And) {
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
        if ($left instanceof Nothing && !$right instanceof Nothing && ($comparison === Comparison::Equal || $comparison === Comparison::NotEqual)) {
            // `none == x` is `x == none`.
            [$left, $right] = [$right, $left];
        }
        $result = new Compare($operator->position, $comparison, $left, $right);
        if ($this->nextComparison() !== null) {
            throw new Problem($this->current()->position, 'Comparisons cannot be chained.', 'a < b && b < c');
        }

        return $result;
    }

    private function nextComparison(): ?Comparison
    {
        if ($this->open > 0 && $this->tokens[$this->index]->kind === TokenKind::Newline) {
            $this->skipNewlines();
        }

        return match ($this->tokens[$this->index]->kind) {
            TokenKind::Equal => Comparison::Equal,
            TokenKind::NotEqual => Comparison::NotEqual,
            TokenKind::Less => Comparison::Less,
            TokenKind::LessOrEqual => Comparison::LessOrEqual,
            TokenKind::Greater => Comparison::Greater,
            TokenKind::GreaterOrEqual => Comparison::GreaterOrEqual,
            default => null,
        };
    }

    /**
     * `a & b`, and more of the same. PHP, C and Python each have an order of their own between these and all
     * others, so nobody reads `a & b == c` the same. Here it takes parentheses.
     */
    private function bits(): Expression
    {
        $left = $this->sum();
        // The end of a line inside of brackets is behind us already.
        $kind = $this->tokens[$this->index]->kind;
        if (
            $kind !== TokenKind::Ampersand && $kind !== TokenKind::Pipe && $kind !== TokenKind::Caret
            && $kind !== TokenKind::ShiftLeft && $kind !== TokenKind::ShiftRight
        ) {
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
        while (true) {
            if ($this->open > 0 && $this->tokens[$this->index]->kind === TokenKind::Newline) {
                $this->skipNewlines();
            }
            $kind = $this->tokens[$this->index]->kind;
            if ($kind !== TokenKind::Plus && $kind !== TokenKind::Minus) {
                return $left;
            }
            $operator = $this->takeOperator();
            $left = new Binary($operator->position, $kind === TokenKind::Plus ? Operator::Add : Operator::Subtract, $left, $this->product());
        }
    }

    private function product(): Expression
    {
        $left = $this->value();
        while (true) {
            if ($this->open > 0 && $this->tokens[$this->index]->kind === TokenKind::Newline) {
                $this->skipNewlines();
            }
            $kind = $this->tokens[$this->index]->kind;
            if ($kind !== TokenKind::Star && $kind !== TokenKind::Slash && $kind !== TokenKind::Percent) {
                return $left;
            }
            $operator = $this->takeOperator();
            $op = match ($kind) { TokenKind::Star => Operator::Multiply, TokenKind::Slash => Operator::Divide, default => Operator::Remainder };
            $left = new Binary($operator->position, $op, $left, $this->value());
        }
    }

    private function value(): Expression
    {
        if (++$this->depth > self::MAX_DEPTH) {
            throw new Problem($this->current()->position, 'This is nested too deeply. Split it up.');
        }
        $token = $this->tokens[$this->index];
        if ($token->kind === TokenKind::Keyword) {
            $result = match ($token->text) {
                'true', 'false' => $this->parts(new Boolean($this->take()->position, $token->text === 'true')),
                'if' => $this->if(),
                'fail' => $this->fail(),
                'match' => $this->match(),
                'none' => new Nothing($this->take()->position),
                // With the variables around it: it cannot see them yet, and will later.
                'fn' => $this->scoped($this->functionOf(...)),
                'defer' => throw $this->tokens[$this->index + 1]->kind !== TokenKind::OpenBlock ? $this->wordOfTheLanguage($token, false) : new Problem($token->position, 'A `defer` gives no value. It stands on a line of its own, before what may leave the block.', 'defer { ... }'),
                default => throw new Problem($token->position, "Expected a value, found `{$token->text}`."),
            };
        } elseif ($this->hiding !== [] && $this->isHidden($token)) {
            $result = $this->parts($this->ofVariable($this->take()));
        } else {
            $result = $this->parts(match ($token->kind) {
                TokenKind::Name => $this->nameOrCall($this->take()),
                TokenKind::Integer => $this->integer($this->take(), $token->text),
                TokenKind::Quote => $this->text($this->take()),
                TokenKind::OpenList => $this->list($this->take()),
                TokenKind::Decimal => new Decimal($this->take()->position, (float) $token->text),
                TokenKind::Minus => $this->negative($this->take()),
                TokenKind::Not => new Not($this->take()->position, $this->value()),
                TokenKind::Tilde => new Invert($this->take()->position, $this->value()),
                TokenKind::Open => $this->group($this->take()),
                TokenKind::Dot => throw $this->startsWithPoint($token),
                TokenKind::Spread => throw new Problem($token->position, ...self::SPREAD),
                TokenKind::OpenBlock => throw $this->withoutName($token),
                TokenKind::Pipe, TokenKind::Or => throw new Problem($token->position, ...Habits::FUNCTION),
                default => throw new Problem($token->position, "Expected a value, found {$token->describe()}."),
            });
        }
        $this->depth--;

        return $result;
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
        $this->ofVariables[$token] = true;
        [$variable, $name] = explode('.', $token->name ?? $token->text);
        $object = new Name($token->position, $variable);
        $at = $token->position;
        $position = new Position($at->line, $at->column + strlen($variable) + 1, $at->file, $at->isLibrary);

        return $this->at(TokenKind::Open) ? new MethodCall($position, $object, $name, $this->arguments()) : new Field($position, $object, $name);
    }

    /** `{ ...user, name: "Dau" }`, as in JavaScript. */
    private function withoutName(Token $open): Problem
    {
        return $this->spreads()
            ? new Problem($open->position, 'Before the `{` stands which struct it is.', self::SPREAD[1])
            : new Problem($open->position, "Expected a value, found {$open->describe()}.");
    }

    /** Whether `...` comes first in the `{` here. */
    private function spreads(): bool
    {
        for ($next = $this->index + 1; $this->tokens[$next]->kind === TokenKind::Newline; $next++);

        return $this->tokens[$next]->kind === TokenKind::Spread;
    }

    /** What comes after a value: `.name`, `.method(...)` and `[index]`, as often as wanted. */
    private function parts(Expression $value): Expression
    {
        while (true) {
            if ($this->open > 0 && $this->tokens[$this->index]->kind === TokenKind::Newline) {
                $this->skipNewlines();
            }
            $token = $this->tokens[$this->index];
            $kind = $token->kind;
            if ($kind === TokenKind::Newline) {
                // A line that starts with a dot goes on with the one before it, and so does one with `catch`.
                $next = $this->index + 1;
                while ($this->tokens[$next]->kind === TokenKind::Newline) {
                    $next++;
                }
                if ($this->tokens[$next]->kind !== TokenKind::Dot && $this->catchAhead() === null) {
                    return $value;
                }
                $this->index = $next;
                $token = $this->tokens[$this->index];
                $kind = $token->kind;
            }
            if ($kind === TokenKind::Dot) {
                $this->index++;
                $after = $this->tokens[$this->index]->kind;
                if ($after === TokenKind::Quote || $after === TokenKind::Integer || $after === TokenKind::Decimal) {
                    throw new Problem($this->tokens[$this->index - 1]->position, 'Pep joins text with `+`, or puts values in it.', '"Hello {name}"');
                }
                $name = $this->name('a name after the dot');
                $value = $this->tokens[$this->index]->kind === TokenKind::Open
                    ? new MethodCall($name->position, $value, $name->text, $this->arguments())
                    : new Field($name->position, $value, $name->text);
            } elseif ($kind === TokenKind::OpenList) {
                $open = $this->take();
                $this->open++;
                $this->skipNewlines();
                $index = $this->expression();
                $this->open--;
                $this->close($open, TokenKind::CloseList);
                $value = new Item($open->position, $value, $index);
            } elseif ($kind === TokenKind::Open) {
                $value = new CallValue($token->position, $value, $this->arguments());
            } elseif ($kind === TokenKind::Question) {
                $value = $this->propagate($value);
            } elseif ($kind === TokenKind::Keyword && $token->text === 'catch') {
                $value = $this->catch($value);
            } elseif ($kind === TokenKind::Name && $token->text === 'as' && isset(Habits::CASTS[$this->tokens[$this->index + 1]->text])) {
                throw new Problem($token->position, 'Pep has no `as` for values.', 'x.' . Habits::CASTS[$this->tokens[$this->index + 1]->text]);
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
            throw new Problem($question->position, '`?` goes right after a call, and passes its failure on. For what may be missing there are `??` and `if let`.', $value instanceof Name ? "{$value->name} ?? ..." : 'find(1)?');
        }

        return new Propagate($question->position, $value);
    }

    private function catch(Expression $value): CatchFailures
    {
        $catch = $this->take();
        if (!$value instanceof Call && !$value instanceof CallValue && !$value instanceof MethodCall) {
            throw $value instanceof Propagate
                ? new Problem($catch->position, '`catch` goes right after a call, without a `?` before it.', Habits::text($value->call) . ' catch {')
                : new Problem($catch->position, '`catch` goes right after a call.', 'find(1) catch {');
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
            throw $this->unknownFile($name, true);
        }
        $fields = $this->at(TokenKind::OpenBlock) ? $this->boundFields($name->text) : [];

        return new CatchArm($name->position, $name->text === '_' ? null : $this->own($name->text), $fields, $this->armBody($fields === [] ? $name->text : "{$name->text} { " . implode(', ', array_column($fields, 1)) . ' }'));
    }

    /** `Fixed { from } if sum >= from -> ...` */
    private function armCondition(): Expression
    {
        $this->take();
        if ($this->atWord('let')) {
            throw new Problem($this->current()->position, 'The condition of an arm is a `bool`. Behind the `->` an `if let` can take out what may be missing.', 'if note != none ->');
        }
        $condition = $this->expression();
        if ($this->at(TokenKind::Assign)) {
            throw new Problem($this->current()->position, 'To compare, use `==`.', '==');
        }

        return $condition;
    }

    /** @param string $pattern What stands before the `->`, for a message. */
    private function armBody(string $pattern): Block
    {
        if ($this->atWord('if')) {
            throw new Problem($this->current()->position, 'Only an arm of a `match` has a condition. In a `catch` put the `if` behind the `->`, with an `else` for the rest.', "{$pattern} -> if ... { ... } else { ... }");
        }
        if ($this->at(TokenKind::Comma)) {
            throw new Problem($this->current()->position, 'Between two patterns for the same arm stands a `|`. In a `catch` each failure has an arm, and `_` is for all others.', '1 | 2 -> ...');
        }
        if (!$this->at(TokenKind::Arrow)) {
            throw new Problem($this->current()->position, "Expected `->`, found {$this->current()->describe()}.", "{$pattern} -> ...");
        }
        $arrow = $this->takeOperator();

        return $this->at(TokenKind::OpenBlock) ? $this->block() : new Block($arrow->position, [$this->statement()]);
    }

    /**
     * `{ left, name: product }`
     *
     * @return list<array{Position, string, string}>
     */
    private function boundFields(string $of): array
    {
        $fields = [];
        $open = $this->take();
        $this->open++;
        $this->skipNewlines();
        while (!$this->at(TokenKind::CloseBlock)) {
            if ($this->at(TokenKind::Range) || $this->at(TokenKind::Spread)) {
                throw new Problem($open->position, 'Only the fields that are used have to be named. Without any there are no braces.', "{$of} -> ...");
            }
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
        if ($this->at(TokenKind::Open) && $this->tokens[$this->afterBrackets()]->kind !== TokenKind::OpenBlock && $this->hasComma()) {
            // A function with this name.
            throw $this->wordOfTheLanguage($match, false);
        }
        $subject = $this->beforeBlock();
        $arms = [];
        $this->each(function () use (&$arms): void {
            $arms[] = $this->scoped(function (): MatchArm {
                $patterns = [$this->pattern(false)];
                while ($this->at(TokenKind::Pipe)) {
                    $this->takeOperator();
                    $patterns[] = $this->pattern(false);
                }

                $condition = $this->atWord('if') ? $this->armCondition() : null;

                return new MatchArm($patterns[0]->position, $patterns, $this->armBody(self::written($patterns)), $condition);
            });
        });

        return new MatchOn($match->position, $subject, $arms);
    }

    /**
     * What stands before the `->` of an arm, for messages.
     *
     * @param list<Pattern> $patterns
     */
    public static function written(array $patterns): string
    {
        $one = $patterns[0];

        return match (true) {
            count($patterns) > 1 => '...',
            $one->variant !== null => $one->variant . ($one->fields === [] ? '' : ' { ' . implode(', ', array_column($one->fields, 1)) . ' }'),
            $one->value !== null => Habits::text($one->value),
            $one->items !== null => '[...]',
            default => '_',
        };
    }

    private function pattern(bool $inList): Pattern
    {
        $token = $this->current();
        if (!$inList && ($token->text === 'else' || $token->text === 'default') && $token->kind !== TokenKind::Chunk) {
            throw new Problem($token->position, 'The arm for all others is `_`.', '_ -> ...');
        }
        if (!$inList && $token->text === 'case' && !in_array($this->tokens[$this->index + 1]->kind, [TokenKind::Arrow, TokenKind::Pipe], true)) {
            throw new Problem($token->position, 'An arm starts with what it is for. Remove the `case`.', '1 -> ...');
        }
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
        if (!$inList && $token->kind === TokenKind::Name && $token->text !== '_' && !self::isCapital($token->text) && !$this->isConstant($token->text) && $this->tokens[$this->index + 1]->text === 'if') {
            // `n if n > 3 -> ...`
            throw new Problem($token->position, 'A pattern gives no name to the whole value. That can be used by the name it has already, so give it one on a line before if it has none.', '_ if ... ->');
        }
        if ($this->isHidden($token)) {
            $this->ofVariables[$token] = true;
            throw self::noPattern($token->position, $token->name ?? $token->text);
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

            return new Pattern($name->position, variant: $name->text, fields: $this->at(TokenKind::OpenBlock) ? $this->boundFields($name->text) : []);
        }
        if (!$inList) {
            // The checker looks at what it is.
            return $this->isConstant($name->text) ? new Pattern($name->position, new Name($name->position, $name->text, $this->own[$name->text] ?? null)) : throw self::noPattern($name->position, $name->text);
        }

        $this->hide($name->text);

        return new Pattern($name->position, name: $name->text);
    }

    public static function noPattern(Position $position, string $name): Problem
    {
        return new Problem($position, "`{$name}` is nothing to compare with. Use a value, a constant, a variant, or `_` for all others.", '_');
    }

    private function fail(): Fail
    {
        $fail = $this->take();
        if (in_array($this->current()->kind, [TokenKind::Newline, TokenKind::End, TokenKind::CloseBlock, TokenKind::Comma, TokenKind::Close], true)) {
            throw new Problem($this->current()->position, "Expected the name of an error, found {$this->current()->describe()}.");
        }
        if ($this->at(TokenKind::Name) && self::isCapital($this->current()->text) && $this->tokens[$this->index + 1]->kind === TokenKind::Open) {
            throw new Problem($this->tokens[$this->index + 1]->position, 'The fields of an error stand in `{ }`.', "fail {$this->current()->text} { ... }");
        }

        return new Fail($fail->position, $this->expression());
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
            $outside = $this->condition;
            $this->condition = null;
            $parts[] = $this->expression();
            $this->condition = $outside;
            if (!$this->at(TokenKind::CloseValue)) {
                throw new Problem($this->current()->position, "Expected `}`, found {$this->current()->describe()}. For a plain brace write `\\{`.");
            }
            $this->take();
        }
        $this->take();

        return new Text($quote->position, $parts, quote: $quote->text[0] === '"' ? $quote->text : null);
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
        if (count($items) === 1 && $items[0] instanceof Range && $items[0] !== $this->grouped) {
            throw new Problem($open->position, 'A range is a list of numbers already, without `[ ]`.', Habits::text($items[0]));
        }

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
            $values[] = $value = $this->expression();
            $this->skipNewlines();
            if ($this->at(TokenKind::Colon) && $value instanceof Name) {
                throw new Problem($value->position, 'A call has only values, in the order of the parameters. Remove the names.');
            }
            // `u->name`, as PHP has it: a name on both sides and no space between.
            $field = $this->tokens[$this->index + 1] ?? null;
            if ($this->at(TokenKind::Arrow) && $value instanceof Name && $field?->kind === TokenKind::Name && $this->current()->position->line === $value->position->line
                && $this->current()->position->column === $value->position->column + strlen($value->name) && $field->position->column === $this->current()->position->column + 2) {
                throw new Problem($this->current()->position, 'A field or a method comes after a `.`.', "{$value->name}.{$field->text}");
            }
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
        $from = null;
        $this->skipNewlines();
        if ($this->at(TokenKind::Spread)) {
            $this->take();
            $from = $this->expression();
            $this->skipNewlines();
            if ($this->at(TokenKind::Comma)) {
                $this->take();
                $this->skipNewlines();
            } elseif (!$this->at(TokenKind::CloseBlock) && $this->tokens[$this->index - 1]->kind !== TokenKind::Newline) {
                throw new Problem($this->current()->position, "Expected `,`, found {$this->current()->describe()}.", "{$name->text} { ..." . Habits::text($from) . ', ... }');
            }
        }
        while (!$this->at(TokenKind::CloseBlock)) {
            if ($this->at(TokenKind::Range)) {
                throw new Problem($this->current()->position, 'The other fields of a struct come from another one with `...`.', "{$name->text} { ...other }");
            }
            if ($this->at(TokenKind::Spread)) {
                throw new Problem($this->current()->position, 'The `...` stands once in a struct, before all of its fields.', "{$name->text} { ...other, " . ($fields[0][1] ?? 'name') . ': ... }');
            }
            $field = $this->name('a field');
            if ($this->at(TokenKind::Colon)) {
                $this->take();
                $this->skipNewlines();
                $value = $this->expression();
            } elseif ($this->at(TokenKind::Comma) || $this->at(TokenKind::Newline) || $this->at(TokenKind::CloseBlock)) {
                // `Count { word }` is `Count { word: word }`.
                $value = new Name($field->position, $field->text, $this->own[$field->text] ?? null);
            } else {
                throw new Problem($this->current()->position, "The field `{$field->text}` needs a value.", "{$field->text}: ...");
            }
            $fields[] = [$field->position, $field->text, $value];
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

        return new StructOf($name->position, $this->own($name->text), $fields, $from);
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
        if ($this->at(TokenKind::Less) && $this->typesAhead()) {
            $isType = self::isCapital($name->text);
            throw new Problem(
                $this->current()->position,
                'No types are written here: they follow from the values, and from the type that is expected. Where both do not tell, write it on the `let`.',
                $isType ? "let value: {$name->text}<...> = {$name->text}..." : "{$name->text}(...)",
                type: $isType ? "{$name->text}<...>" : null,
            );
        }
        if ($this->at(TokenKind::Open)) {
            if ($name->text === 'function' && $this->isWithoutName()) {
                throw new Problem($name->position, ...Habits::FUNCTION);
            }
            return new Call($name->position, $this->own($name->text), $this->arguments(), $name->text);
        }
        if (!self::isCapital($name->text) && $this->at(TokenKind::Dot) && $this->tokens[$this->index + 1]->kind === TokenKind::Name && self::isCapital($this->tokens[$this->index + 1]->text)) {
            throw $this->unknownFile($name, ($this->tokens[$this->index - 2] ?? null)?->text === 'fail');
        }
        if (self::isCapital($name->text) && $this->at(TokenKind::Dot)) {
            $this->take();
            $variant = $this->name('a variant');
            if ($name->text === 'Math' && $this->at(TokenKind::Open)) {
                // The checker says what to write.
                return new Call($name->position, "Math.{$variant->text}", $this->arguments());
            }
            $given = $this->opensFields() ? $this->structOf($variant) : null;
            if ($given?->from !== null) {
                throw new Problem($given->from->position, 'Only a struct is made from another one, as an enum may be another variant. Take the fields out with `match`.', "{$variant->text} { ... } -> {$name->text}.{$variant->text} { ... }");
            }
            $fields = $given->fields ?? [];

            return new VariantOf($name->position, $this->own($name->text), $variant->text, $fields);
        }

        if (self::isCapital($name->text)) {
            return $this->at(TokenKind::OpenBlock) && !$this->startsBlock() ? $this->structOf($name) : new StructOf($name->position, $this->own($name->text), [], isBare: true);
        }

        return new Name($name->position, $name->text, $this->own[$name->text] ?? null);
    }

    /** Whether the `{` after `if problem == NotFound` is that of the block, and not of a struct. */
    private function startsBlock(): bool
    {
        if ($this->condition !== $this->open) {
            return false;
        }
        for ($next = $this->index + 1; $this->tokens[$next]->kind === TokenKind::Newline; $next++);
        $isField = $this->tokens[$next]->kind === TokenKind::Name && in_array($this->tokens[$next + 1]->kind, [TokenKind::Colon, TokenKind::Comma], true);
        if ($isField || $this->tokens[$next]->kind === TokenKind::Spread) {
            return false;
        }
        // Behind `User { name }` the condition goes on, or its block comes.
        for ($next = $this->index, $depth = 0; $this->tokens[$next]->kind !== TokenKind::End; $next++) {
            $depth += match ($this->tokens[$next]->kind) { TokenKind::OpenBlock => 1, TokenKind::CloseBlock => -1, default => 0 };
            if ($depth === 0) {
                $after = $this->tokens[$next + 1];

                return $after->text === 'else' || in_array($after->kind, [TokenKind::Newline, TokenKind::End, TokenKind::CloseBlock, TokenKind::Comma, TokenKind::Close, TokenKind::CloseList, TokenKind::CloseValue], true);
            }
        }

        return true;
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

    /** Whether the `{` after a variant has its fields in it, and does not start a block. */
    private function opensFields(): bool
    {
        if (!$this->at(TokenKind::OpenBlock)) {
            return false;
        }
        for ($next = $this->index + 1; $this->tokens[$next]->kind === TokenKind::Newline; $next++);
        if ($this->tokens[$next]->kind === TokenKind::Spread) {
            return true;
        }
        // No block has a name and a `:` or a comma. After a condition `{ side }` is one.
        return $this->tokens[$next]->kind === TokenKind::Name
            && ($this->condition !== $this->open || in_array($this->tokens[$next + 1]->kind, [TokenKind::Colon, TokenKind::Comma], true));
    }

    /** Whether there is a comma right inside the brackets that start here. */
    private function hasComma(): bool
    {
        for ($at = $this->index, $end = $this->afterBrackets(), $depth = 0; $at < $end; $at++) {
            $kind = $this->tokens[$at]->kind;
            $depth += match ($kind) {
                TokenKind::Open, TokenKind::OpenList, TokenKind::OpenBlock, TokenKind::OpenValue => 1,
                TokenKind::Close, TokenKind::CloseList, TokenKind::CloseBlock, TokenKind::CloseValue => -1,
                default => 0,
            };
            if ($kind === TokenKind::Comma && $depth === 1) {
                return true;
            }
        }

        return false;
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

    /** Fast token kind lookahead for `&&`, `||`, and `??`, which may start a continuation line. */
    private function nextTokenKind(): TokenKind
    {
        if ($this->open > 0 && $this->tokens[$this->index]->kind === TokenKind::Newline) {
            $this->skipNewlines();
        }
        $kind = $this->tokens[$this->index]->kind;
        if ($kind === TokenKind::Newline) {
            $next = $this->index + 1;
            while ($this->tokens[$next]->kind === TokenKind::Newline) {
                $next++;
            }
            $after = $this->tokens[$next]->kind;
            if ($after === TokenKind::And || $after === TokenKind::Or || $after === TokenKind::OrElse) {
                $this->index = $next;
                return $after;
            }
        }

        return $kind;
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
