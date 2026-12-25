<?php

declare(strict_types=1);

namespace Pep;

/** Text to tokens. Habits from other languages are answered here, where they are easiest to see. */
final class Lexer
{
    public const array KEYWORDS = [
        'let', 'var', 'fn', 'struct', 'enum', 'match', 'assert', 'none', 'fail', 'fails', 'catch', 'return', 'if', 'else', 'while', 'for', 'in', 'break', 'continue', 'true', 'false',
    ];

    /** @var list<Problem> */
    public array $problems = [];

    private int $offset = 0;
    private int $line = 1;
    private int $column = 1;

    /** Where $column was counted up to. */
    private int $counted = 0;

    /**
     * How many blocks are open in each value inside a text; null inside the text itself.
     *
     * @var list<?int>
     */
    private array $texts = [];

    /** The parts of the standard library. `http.serve` is one name. */
    public const array MODULES = ['crypto', 'file', 'http', 'json', 'mysql', 'program', 'time'];

    /**
     * A name of the runtime. One that the compiler makes for a type has that type after a `:`, as in
     * `@copy:list<User>?`. No name in a program can have a `:`, so none can be the same: see Runtime::name().
     */
    public const string RUNTIME_NAME = '@[A-Za-z_][A-Za-z0-9_]*(?::[A-Za-z0-9_:,<>?\x01]+)?';

    /**
     * @param bool $runtime Whether names may start with `@`, as those of the runtime do.
     * @param ?string $file The file, when it is not the one that is started.
     */
    public function __construct(
        private readonly string $source,
        private readonly bool $runtime = false,
        private readonly ?string $file = null,
    ) {}

    /** @return list<Token> */
    public function tokens(): array
    {
        if (preg_match('//u', $this->source) !== 1) {
            $this->problems[] = new Problem($this->position(), 'This file is not valid UTF-8 text.');
            return [];
        }

        $tokens = [];
        $length = strlen($this->source);
        while ($this->offset < $length) {
            try {
                $token = $this->next();
            } catch (Problem $problem) {
                $this->problems[] = $problem;
                // One message per line is enough: the rest of it is likely the same mistake.
                $this->texts = [];
                $this->offset += strcspn($this->source, "\n", $this->offset);
                continue;
            }
            if ($token !== null) {
                $tokens[] = $token;
            }
        }
        if ($this->texts !== []) {
            $this->problems[] = new Problem($this->position(), 'This text is never closed.', '"');
        }
        $tokens[] = new Token(TokenKind::End, '', $this->position());

        return $tokens;
    }

    private function next(): ?Token
    {
        $position = $this->position();
        $inside = count($this->texts) - 1;
        if ($inside >= 0 && $this->texts[$inside] === null) {
            return $this->text($position);
        }
        $rest = strspn($this->source, " \t\r", $this->offset);
        if ($rest > 0) {
            $this->offset += $rest;
            return null;
        }
        if (substr_compare($this->source, '//', $this->offset, 2) === 0) {
            $this->offset += strcspn($this->source, "\n", $this->offset);
            return null;
        }

        $character = $this->source[$this->offset];
        if ($character === "\n") {
            if ($this->texts !== []) {
                throw new Problem($position, 'This text is never closed.', '"');
            }
            $this->offset++;
            $this->line++;
            $this->column = 1;
            $this->counted = $this->offset;
            return new Token(TokenKind::Newline, "\n", $position);
        }
        if (preg_match('/\G[0-9][0-9_]*(?:\.[0-9][0-9_]*)?(?:[eE][+-]?[0-9][0-9_]*)?[0-9A-Za-z_]*/', $this->source, $match, 0, $this->offset) === 1) {
            return $this->number($match[0], $position);
        }
        // Only the names that are there, so that `file.name` can be the field of a variable.
        if (
            preg_match('/\G(' . implode('|', self::MODULES) . ')\.([A-Za-z_][A-Za-z0-9_]*)/', $this->source, $match, 0, $this->offset) === 1
            && !in_array($this->source[$this->offset - 1] ?? '', ['.', '@'], true)
            && ($this->runtime || in_array($match[2], Library::names($match[1]), true))
        ) {
            return $this->token(TokenKind::Name, $match[0], $position);
        }
        if (preg_match($this->runtime ? '/\G(?:' . self::RUNTIME_NAME . '|[A-Za-z_][A-Za-z0-9_]*)/' : '/\G[A-Za-z_][A-Za-z0-9_]*/', $this->source, $match, 0, $this->offset) === 1) {
            $keyword = in_array($match[0], self::KEYWORDS, true);
            return $this->token($keyword ? TokenKind::Keyword : TokenKind::Name, $match[0], $position);
        }
        if ($character === '"') {
            $this->texts[] = null;
            return $this->token(TokenKind::Quote, '"', $position);
        }
        $this->refuseHabit($position);

        if ($inside >= 0 && ($character === '{' || $character === '}')) {
            if ($character === '}' && $this->texts[$inside] === 0) {
                array_pop($this->texts);
                return $this->token(TokenKind::CloseValue, '}', $position);
            }
            $this->texts[$inside] += $character === '{' ? 1 : -1;
        }
        if (preg_match('/\G(?:\.\.|->|\?\?|&&|\|\||[=!<>+\-*\/%]=|[-+*\/%=<>!:(){}\[\],.?|])/', $this->source, $match, 0, $this->offset) === 1) {
            return $this->token(TokenKind::from($match[0]), $match[0], $position);
        }
        preg_match('/\G./us', $this->source, $match, 0, $this->offset);
        throw new Problem($position, "Pep does not know `{$match[0]}`.");
    }

    /** The next piece inside a text. */
    private function text(Position $position): Token
    {
        $character = $this->source[$this->offset];
        if ($character === '"') {
            array_pop($this->texts);
            return $this->token(TokenKind::Quote, '"', $position);
        }
        if ($character === '{') {
            $this->texts[] = 0;
            return $this->token(TokenKind::OpenValue, '{', $position);
        }
        if ($character === "\n") {
            throw new Problem($position, 'This text is never closed.', '"');
        }

        $text = '';
        while ($this->offset < strlen($this->source)) {
            $length = strcspn($this->source, "\\\"{\n", $this->offset);
            $text .= substr($this->source, $this->offset, $length);
            $this->offset += $length;
            if (($this->source[$this->offset] ?? '') !== '\\') {
                break;
            }
            $escaped = $this->source[$this->offset + 1] ?? '';
            $text .= match ($escaped) {
                'n' => "\n",
                't' => "\t",
                'r' => "\r",
                '\\', '"', '{', '}' => $escaped,
                default => throw new Problem($this->position(), 'After a `\` in a text comes n, t, r, `\`, `"`, `{` or `}`.', '\\\\'),
            };
            $this->offset += 2;
        }

        return new Token(TokenKind::Chunk, $text, $position);
    }

    private function number(string $text, Position $position): Token
    {
        if (preg_match('/^[0-9]+(\.[0-9]+)?([eE][+-]?[0-9]+)?$/D', $text) !== 1) {
            throw new Problem($position, "`{$text}` is not a number. Use only the digits 0 to 9.");
        }
        if (preg_match('/^0[0-9]/', $text) === 1) {
            throw new Problem($position, 'A number does not start with 0.', preg_replace('/^0+(?=[0-9])/', '', $text));
        }
        $isWhole = strspn($text, '0123456789') === strlen($text);
        // `1.toFloat()` and `1..5` are right.
        if ($isWhole && preg_match('/\G\.(?![.A-Za-z_])/', $this->source, $match, 0, $this->offset + strlen($text)) === 1) {
            throw new Problem($position, 'A float has a digit after its point.', "{$text}.0");
        }
        if ($isWhole) {
            return $this->token(TokenKind::Integer, $text, $position);
        }
        if (is_infinite((float) $text)) {
            throw new Problem($position, 'This number does not fit in a float. The largest one is 1.7976931348623157e308.');
        }

        return $this->token(TokenKind::Decimal, $text, $position);
    }

    private function refuseHabit(Position $position): void
    {
        $rest = substr($this->source, $this->offset, 80);
        $problem = match (true) {
            str_starts_with($rest, '<?') => ['A Pep file has no opening tag. Remove it.', null],
            preg_match('/^\$([A-Za-z_][A-Za-z0-9_]*)/', $rest, $match) === 1 => ['Pep has no `$` on variables.', $match[1]],
            $rest[0] === ';' => ['Pep has no semicolons. A statement ends with its line.', null],
            $rest[0] === '#', str_starts_with($rest, '/*') => ['A comment starts with `//`.', '// a comment'],
            str_starts_with($rest, '**') => ['Pep has no `**` operator.', null],
            str_starts_with($rest, '===') => ['Pep compares with `==`. It never converts types.', '=='],
            str_starts_with($rest, '!==') => ['Pep compares with `!=`. It never converts types.', '!='],
            str_starts_with($rest, '++') => ['Pep has no `++`.', 'i += 1'],
            preg_match('/^--\s*(?:$|[\n})])/', $rest) === 1 => ['Pep has no `--` after a variable.', 'i -= 1'],
            str_starts_with($rest, '=>') && preg_match('/\(\s*\w+\s*$|[(,]\s*\([\w\s,]*\)\s*$/', substr($this->source, max(0, $this->offset - 80), min(80, $this->offset))) === 1 => [Habits::NO_FUNCTIONS, 'for item in items {'],
            str_starts_with($rest, '=>') => ['Pep writes `->`.', '->'],
            $rest[0] === "'" => ['A text stands in `"`.', '"hello"'],
            default => null,
        };
        if ($problem !== null) {
            throw new Problem($position, $problem[0], $problem[1]);
        }
    }

    private function token(TokenKind $kind, string $text, Position $position): Token
    {
        $this->offset += strlen($text);

        return new Token($kind, $text, $position);
    }

    private function position(): Position
    {
        // A character is one byte that is not a continuation byte, and any of those after it.
        for (; $this->counted < $this->offset; $this->counted++) {
            if ((ord($this->source[$this->counted]) & 0xC0) !== 0x80) {
                $this->column++;
            }
        }

        return new Position($this->line, $this->column, $this->file, $this->runtime);
    }
}
