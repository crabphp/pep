<?php

declare(strict_types=1);

namespace Ceb;

use Ceb\Ast\Binary;
use Ceb\Ast\Call;
use Ceb\Ast\Expression;
use Ceb\Ast\Integer;
use Ceb\Ast\Name;
use Ceb\Ast\Negate;

/** Tokens to a list of statements. After a mistake it goes on with the next line. */
final class Parser
{
    private const int MAX_DEPTH = 200;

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

    /** @return list<Expression> */
    public function statements(): array
    {
        $statements = [];
        while (true) {
            $this->skipNewlines();
            if ($this->at(TokenKind::End)) {
                return $statements;
            }
            try {
                $this->depth = 0;
                $this->open = 0;
                $statements[] = $this->statement();
            } catch (Problem $problem) {
                $this->problems[] = $problem;
                while (!$this->at(TokenKind::Newline) && !$this->at(TokenKind::End)) {
                    $this->index++;
                }
            }
        }
    }

    private function statement(): Expression
    {
        $token = $this->current();
        if ($token->kind === TokenKind::Name && $token->text === 'echo') {
            throw new Problem($token->position, 'Ceb has no `echo`.', 'print(1 + 2)');
        }

        $expression = $this->sum();
        $after = $this->current();
        if ($after->kind !== TokenKind::Newline && $after->kind !== TokenKind::End) {
            throw new Problem($after->position, "Expected the end of the line, found {$after->describe()}.");
        }

        return $expression;
    }

    private function sum(): Expression
    {
        $left = $this->product();
        while ($this->continues(TokenKind::Plus, TokenKind::Minus)) {
            $operator = $this->take();
            $this->skipNewlines();
            $left = new Binary($operator->position, Operator::from($operator->text), $left, $this->product());
        }

        return $left;
    }

    private function product(): Expression
    {
        $left = $this->value();
        while ($this->continues(TokenKind::Star, TokenKind::Slash, TokenKind::Percent)) {
            $operator = $this->take();
            $this->skipNewlines();
            $left = new Binary($operator->position, Operator::from($operator->text), $left, $this->value());
        }

        return $left;
    }

    private function value(): Expression
    {
        $token = $this->take();
        if (++$this->depth > self::MAX_DEPTH) {
            throw new Problem($token->position, 'This expression is nested too deeply. Split it up.');
        }

        $value = match ($token->kind) {
            TokenKind::Integer => $this->integer($token, $token->text),
            TokenKind::Minus => $this->negative($token),
            TokenKind::Open => $this->group($token),
            TokenKind::Name => $this->at(TokenKind::Open) ? $this->call($token) : new Name($token->position, $token->text),
            default => throw $this->missingValue($token),
        };
        $this->depth--;

        return $value;
    }

    private function missingValue(Token $token): Problem
    {
        // Stay on the end of the line, so that recovery does not skip the next one.
        $this->index--;

        return new Problem($token->position, "Expected a value, found {$token->describe()}.");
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

    private function continues(TokenKind ...$kinds): bool
    {
        if ($this->open > 0) {
            $this->skipNewlines();
        }

        return in_array($this->current()->kind, $kinds, true);
    }

    private function group(Token $open): Expression
    {
        $this->open++;
        $this->skipNewlines();
        $expression = $this->sum();
        $this->close($open);

        return $expression;
    }

    private function call(Token $name): Call
    {
        $open = $this->take();
        $this->open++;
        $arguments = [];
        $this->skipNewlines();
        while (!$this->at(TokenKind::Close)) {
            $arguments[] = $this->sum();
            $this->skipNewlines();
            if (!$this->at(TokenKind::Comma)) {
                break;
            }
            $this->take();
            $this->skipNewlines();
        }
        $this->close($open);

        return new Call($name->position, $name->text, $arguments);
    }

    private function close(Token $open): void
    {
        $this->skipNewlines();
        $token = $this->current();
        if ($token->kind === TokenKind::End) {
            throw new Problem($open->position, 'This `(` is never closed.');
        }
        if ($token->kind !== TokenKind::Close) {
            throw new Problem($token->position, "Expected `)`, found {$token->describe()}.");
        }
        $this->open--;
        $this->index++;
    }

    private function current(): Token
    {
        return $this->tokens[$this->index];
    }

    private function at(TokenKind $kind): bool
    {
        return $this->current()->kind === $kind;
    }

    private function take(): Token
    {
        return $this->tokens[$this->index++];
    }

    private function skipNewlines(): void
    {
        while ($this->at(TokenKind::Newline)) {
            $this->index++;
        }
    }
}
