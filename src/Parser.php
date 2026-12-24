<?php

declare(strict_types=1);

namespace Ceb;

use Ceb\Ast\Assignment;
use Ceb\Ast\Binary;
use Ceb\Ast\Block;
use Ceb\Ast\Boolean;
use Ceb\Ast\Call;
use Ceb\Ast\Compare;
use Ceb\Ast\Declaration;
use Ceb\Ast\Expression;
use Ceb\Ast\ForRange;
use Ceb\Ast\FunctionDeclaration;
use Ceb\Ast\IfElse;
use Ceb\Ast\Integer;
use Ceb\Ast\Leave;
use Ceb\Ast\Logic;
use Ceb\Ast\Name;
use Ceb\Ast\Negate;
use Ceb\Ast\Node;
use Ceb\Ast\Not;
use Ceb\Ast\Parameter;
use Ceb\Ast\ReturnResult;
use Ceb\Ast\TypeName;
use Ceb\Ast\WhileLoop;

/** Tokens to a tree. After a mistake it goes on with the next statement. */
final class Parser
{
    private const int MAX_DEPTH = 200;

    /** First words of statements in other languages. */
    private const array HABITS = [
        'echo' => ['Ceb has no `echo`.', 'print(1 + 2)'],
        'function' => ['A function starts with `fn`.', 'fn add(a: int, b: int): int {'],
        'func' => ['A function starts with `fn`.', 'fn add(a: int, b: int): int {'],
        'def' => ['A function starts with `fn`.', 'fn add(a: int, b: int): int {'],
        'foreach' => ['Ceb has no `foreach`.', 'for i in 0..10 {'],
        'const' => ['A value that never changes is a `let`.', 'let x = 1'],
        'elseif' => ['Ceb has no `elseif`.', '} else if x > 1 {'],
        'elif' => ['Ceb has no `elif`.', '} else if x > 1 {'],
    ];

    /** @var list<Problem> */
    public array $problems = [];

    private int $index = 0;
    private int $depth = 0;

    /** How many `(` are open. A line does not end inside one. */
    private int $open = 0;

    /** @param non-empty-list<Token> $tokens */
    public function __construct(
        private readonly array $tokens,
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
            try {
                $statements[] = $this->statement();
                $this->endStatement();
            } catch (Problem $problem) {
                $this->problems[] = $problem;
                $this->depth = $depth;
                $this->open = 0;
                $this->skipStatement();
            }
        }
    }

    /** To the end of the line, or of a block that starts on it. */
    private function skipStatement(): void
    {
        $blocks = 0;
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
            $token->text === 'and' => ['Ceb writes `&&` for and.', '&&'],
            $token->text === 'or' => ['Ceb writes `||` for or.', '||'],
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
                    return $this->function();
                case 'while':
                    $this->take();
                    return new WhileLoop($token->position, $this->condition(), $this->block());
                case 'for':
                    return $this->for();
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
            if (isset(self::HABITS[$token->text]) && !in_array($next->kind, [TokenKind::Assign, TokenKind::Open], true)) {
                throw new Problem($token->position, ...self::HABITS[$token->text]);
            }
            if (str_ends_with($next->kind->value, '=') && Comparison::tryFrom($next->kind->value) === null) {
                return $this->assignment();
            }
        }

        return $this->expression();
    }

    private function declaration(): Declaration
    {
        $word = $this->take();
        $name = $this->name('a name for the variable');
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

        return new Declaration($name->position, $name->text, $word->text === 'var', $type, $this->expression());
    }

    private function assignment(): Assignment
    {
        $name = $this->take();
        $sign = $this->take();
        $this->skipNewlines();
        $operator = $sign->kind === TokenKind::Assign ? null : Operator::from($sign->text[0]);

        return new Assignment($name->position, $name->text, $operator, $this->expression());
    }

    private function function(): FunctionDeclaration
    {
        $this->take();
        $name = $this->name('a name for the function');
        $open = $this->expect(TokenKind::Open);
        $this->skipNewlines();
        $parameters = [];
        while (!$this->at(TokenKind::Close)) {
            $parameter = $this->name('a parameter');
            if (!$this->at(TokenKind::Colon)) {
                throw new Problem($parameter->position, "The parameter `{$parameter->text}` needs a type.", "{$parameter->text}: int");
            }
            $this->take();
            $parameters[] = new Parameter($parameter->position, $parameter->text, $this->type());
            $this->skipNewlines();
            if (!$this->at(TokenKind::Comma)) {
                break;
            }
            $this->take();
            $this->skipNewlines();
        }
        $this->close($open);
        $result = null;
        if ($this->at(TokenKind::Colon)) {
            $this->take();
            $result = $this->type();
        }

        return new FunctionDeclaration($name->position, $name->text, $parameters, $result, $this->block());
    }

    private function for(): ForRange
    {
        $for = $this->take();
        if ($this->at(TokenKind::Open)) {
            throw new Problem($this->current()->position, 'A `for` goes over a range.', 'for i in 0..10 {');
        }
        $name = $this->name('a name for the counter');
        if (!$this->atWord('in')) {
            throw new Problem($this->current()->position, "Expected `in`, found {$this->current()->describe()}.", "for {$name->text} in 0..10 {");
        }
        $this->take();
        $from = $this->expression();
        if (!$this->at(TokenKind::Range)) {
            throw new Problem($this->current()->position, "Expected `..`, found {$this->current()->describe()}.", "for {$name->text} in 0..10 {");
        }
        $this->take();
        $this->skipNewlines();

        return new ForRange($for->position, $name->text, $from, $this->expression(), $this->block());
    }

    private function if(): IfElse
    {
        $if = $this->take();
        $condition = $this->condition();
        $then = $this->block();
        $else = null;
        if ($this->atWord('else')) {
            $word = $this->take();
            // `else if` is an else with only an if in it.
            $else = $this->atWord('if') ? new Block($word->position, [$this->nested($this->if(...))]) : $this->block();
        }

        return new IfElse($if->position, $condition, $then, $else);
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
        $statements = $this->nested($this->statements(...));
        $this->open = $brackets;
        if ($this->at(TokenKind::End)) {
            throw new Problem($open->position, 'This `{` is never closed.');
        }
        $this->take();

        return new Block($open->position, $statements);
    }

    private function type(): TypeName
    {
        $name = $this->name('a type');

        return new TypeName($name->position, $name->text);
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

    private function expression(): Expression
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
        $left = $this->sum();
        $comparison = $this->nextComparison();
        if ($comparison === null) {
            return $left;
        }
        $operator = $this->takeOperator();
        $result = new Compare($operator->position, $comparison, $left, $this->sum());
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
                    'true', 'false' => new Boolean($this->take()->position, $token->text === 'true'),
                    'if' => $this->if(),
                    default => throw new Problem($token->position, "Expected a value, found `{$token->text}`."),
                };
            }

            return match ($token->kind) {
                TokenKind::Integer => $this->integer($this->take(), $token->text),
                TokenKind::Minus => $this->negative($this->take()),
                TokenKind::Not => new Not($this->take()->position, $this->value()),
                TokenKind::Open => $this->group($this->take()),
                TokenKind::Name => $this->nameOrCall($this->take()),
                default => throw new Problem($token->position, "Expected a value, found {$token->describe()}."),
            };
        });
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
        if ($this->at(TokenKind::Integer)) {
            return $this->integer($minus, '-' . $this->take()->text);
        }

        return new Negate($minus->position, $this->value());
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

        return $expression;
    }

    private function nameOrCall(Token $name): Expression
    {
        if (!$this->at(TokenKind::Open)) {
            return new Name($name->position, $name->text);
        }
        $open = $this->take();
        $this->open++;
        $arguments = [];
        $this->skipNewlines();
        while (!$this->at(TokenKind::Close)) {
            $arguments[] = $this->expression();
            $this->skipNewlines();
            if (!$this->at(TokenKind::Comma)) {
                break;
            }
            $this->take();
            $this->skipNewlines();
        }
        $this->open--;
        $this->close($open);

        return new Call($name->position, $name->text, $arguments);
    }

    private function close(Token $open): void
    {
        $this->skipNewlines();
        if ($this->at(TokenKind::End)) {
            throw new Problem($open->position, 'This `(` is never closed.');
        }
        $this->expect(TokenKind::Close);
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
