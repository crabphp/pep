<?php

declare(strict_types=1);

namespace Pep;

/** Text to tokens. Habits from other languages are answered here, where they are easiest to see. */
final class Lexer
{
    public const array KEYWORDS = [
        'let', 'var', 'fn', 'struct', 'enum', 'match', 'assert', 'none', 'fail', 'fails', 'catch', 'return', 'defer', 'if', 'else', 'while', 'for', 'in', 'break', 'continue', 'true', 'false',
    ];

    /** @var array<string, true> */
    private const array KEYWORD_SET = [
        'let' => true, 'var' => true, 'fn' => true, 'struct' => true, 'enum' => true, 'match' => true, 'assert' => true, 'none' => true, 'fail' => true, 'fails' => true, 'catch' => true, 'return' => true, 'defer' => true, 'if' => true, 'else' => true, 'while' => true, 'for' => true, 'in' => true, 'break' => true, 'continue' => true, 'true' => true, 'false' => true,
    ];

    /** @var array<string, true> */
    private const array MODULE_SET = [
        'async' => true, 'crypto' => true, 'csv' => true, 'file' => true, 'http' => true, 'json' => true, 'math' => true, 'mysql' => true, 'net' => true, 'program' => true, 'shared' => true, 'test' => true, 'time' => true, 'url' => true,
    ];

    private const string DIGITS = '0123456789';
    private const string IDENT = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_';
    private const string RUNTIME_TAIL = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_:,<>?\x01";

    /** @var list<Problem> */
    public array $problems = [];

    private int $offset = 0;
    private int $length = 0;
    private bool $isAscii = false;
    private int $line = 1;
    private int $column = 1;

    /** Where $column was counted up to. */
    private int $counted = 0;

    /** @var list<OpenText> The texts around this place, innermost last. */
    private array $texts = [];

    /** @var list<Token> */
    private array $tokens = [];

    /** Whether there is a text over several lines, whose lines are tokens of their own at first. */
    private bool $hasLines = false;

    /** @var list<Token> What was read along with the last token, and comes next. */
    private array $ready = [];

    /** Where the `}` of a value may be missing, until it is found. */
    private ?Doubt $doubt = null;

    /** The parts of the standard library. `http.serve` is one name. */
    public const array MODULES = ['async', 'crypto', 'csv', 'file', 'http', 'json', 'math', 'mysql', 'net', 'program', 'shared', 'test', 'time', 'url'];

    private const string OVER_LINES = ' over several lines stands between `"""` at the end of a line, and `"""` on a line of its own.';

    private const string OVER_RAW_LINES = " over several lines stands between `'''` at the end of a line, and `'''` on a line of its own.";

    /** Letters that other languages have before a text. */
    private const array BEFORE_TEXT = [
        'f' => ['Nothing stands before a text. Any text in `"` can have values in `{ }`.', '"Hello {name}"'],
        'r' => ['Nothing stands before a text. One in `\'` is raw: a `\` and a brace in it are only that.', "'\\d{3}'"],
        'b' => ['Nothing stands before a text. Any text can have any bytes in it.', '"..."'],
        'u' => ['Nothing stands before a text.', '"..."'],
    ];

    /** Values that are written as a name. The bits of the largest and the smallest int are exact, and those of the others the nearest. */
    private const array VALUES = ['int.max' => '9223372036854775807', 'int.min' => '-9223372036854775808', 'math.pi' => '3.141592653589793', 'math.e' => '2.718281828459045'];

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
        private string $source,
        private readonly bool $runtime = false,
        private readonly ?string $file = null,
    ) {
        // The mark that some editors put before the first byte of a file is no part of the program, and nobody sees it.
        if (str_starts_with($this->source, "\xEF\xBB\xBF")) {
            $this->source = substr($this->source, 3);
        }
    }

    /** @return list<Token> */
    public function tokens(): array
    {
        $this->length = strlen($this->source);
        $this->isAscii = preg_match('/[\x80-\xFF]/', $this->source) !== 1;
        if (!$this->isAscii && preg_match('//u', $this->source) !== 1) {
            $this->problems[] = new Problem($this->position(), 'This file is not valid UTF-8 text.');
            return [];
        }

        while (true) {
            try {
                if ($this->offset >= $this->length && $this->ready === []) {
                    if ($this->texts === []) {
                        break;
                    }
                    throw $this->neverClosed($this->position());
                }
                $token = $this->next();
            } catch (Problem $problem) {
                $this->problems[] = $this->doubt === null ? $problem : $this->goBack($this->doubt);
                $this->leave();
                continue;
            }
            if ($token !== null) {
                $this->tokens[] = $token;
            }
        }
        $this->tokens[] = new Token(TokenKind::End, '', $this->position());
        if ($this->hasLines) {
            $this->joinLines();
        }

        return $this->tokens;
    }

    /** To where a text ended whose `{` has no `}`, as reading on as if another one started there came to nothing. */
    private function goBack(Doubt $doubt): Problem
    {
        [$this->offset, $this->line, $this->column, $this->counted, $this->texts] = [$doubt->offset, $doubt->line, 1, $doubt->offset, $doubt->texts];
        array_splice($this->tokens, $doubt->tokens);
        [$this->ready, $this->doubt] = [[], null];

        return $doubt->problem;
    }

    /** One message per line, and per text over several lines, is enough: the rest of it is likely the same mistake. */
    private function leave(): void
    {
        $long = array_find($this->texts, static fn(OpenText $text): bool => $text->isLong());
        $this->texts = [];
        while ($long !== null && $this->offset < strlen($this->source) && !($this->source[$this->offset - 1] === "\n" && $this->endsHere($long) !== null)) {
            $this->offset += strcspn($this->source, "\n", $this->offset);
            if ($this->offset < strlen($this->source)) {
                $this->offset++;
                $this->newLine();
            }
        }
        $this->offset += strcspn($this->source, "\n", $this->offset);
    }

    /** What the last quotes of this text are indented with, if they are what this line starts with. */
    private function endsHere(OpenText $text): ?string
    {
        $space = substr($this->source, $this->offset, strspn($this->source, " \t", $this->offset));

        return substr($this->source, $this->offset + strlen($space), 3) === $text->quote ? $space : null;
    }

    /** For after the end of a line. */
    private function newLine(): void
    {
        $this->line++;
        $this->column = 1;
        $this->counted = $this->offset;
    }

    private function next(): ?Token
    {
        if ($this->ready !== []) {
            return array_shift($this->ready);
        }
        $around = $this->texts[count($this->texts) - 1] ?? null;
        if ($around !== null && $around->braces === null) {
            return $around->isLong() ? $this->line($around) : $this->text($this->position());
        }
        while ($this->offset < $this->length) {
            $rest = strspn($this->source, " \t\r", $this->offset);
            if ($rest > 0) {
                $this->offset += $rest;
                continue;
            }
            if ($this->source[$this->offset] === '/' && ($this->source[$this->offset + 1] ?? '') === '/') {
                $this->offset += strcspn($this->source, "\n", $this->offset);
                continue;
            }
            break;
        }
        if ($this->offset >= $this->length) {
            return null;
        }

        $position = $this->position();
        $character = $this->source[$this->offset];
        if ($character === "\n") {
            if ($around?->isLong() === false) {
                throw $this->neverClosed($position);
            }
            $this->offset++;
            $this->newLine();
            if ($around !== null) {
                // Quotes no further to the right than the line with the `{` are likely the end of its text, and the `}` is missing.
                // They can also start a text in the value, and do if the value ends further down.
                $indent = $this->endsHere($around);
                if ($this->doubt === null && $indent !== null && strlen($indent) <= strlen($around->lines[count($around->lines) - 1][1])) {
                    $this->doubt = new Doubt($this->neverClosed($position), $around, $this->offset, $this->line, count($this->tokens), $this->texts);
                }
            }
            // A value in a text goes on, as inside of brackets. In a block in it lines end again.
            return $around?->braces === 0 ? null : new Token(TokenKind::Newline, "\n", $position);
        }

        // Fast dispatch by first character.
        $ord = ord($character);
        if ($ord >= 48 && $ord <= 57) {
            if ($character === '0') {
                $second = $this->source[$this->offset + 1] ?? '';
                if ($second === 'x' || $second === 'X' || $second === 'b' || $second === 'B' || $second === 'o' || $second === 'O') {
                    preg_match('/\G0[xXbBoO][0-9A-Za-z_]*/', $this->source, $match, 0, $this->offset);
                    return $this->inOtherBase($match[0], $position);
                }
            }
            $digits = strspn($this->source, self::DIGITS, $this->offset);
            $after = $this->source[$this->offset + $digits] ?? '';
            if (
                ($digits === 1 || $character !== '0')
                && $after !== '.' && $after !== '_'
                && !(($after >= 'a' && $after <= 'z') || ($after >= 'A' && $after <= 'Z'))
            ) {
                $text = substr($this->source, $this->offset, $digits);
                $this->offset += $digits;
                return new Token(TokenKind::Integer, $text, $position);
            }
            preg_match('/\G[0-9][0-9_]*(?:\.[0-9][0-9_]*)?(?:[eE][+-]?[0-9][0-9_]*)?[0-9A-Za-z_]*/', $this->source, $match, 0, $this->offset);
            return $this->number($match[0], $position);
        }

        if (($ord >= 97 && $ord <= 122) || ($ord >= 65 && $ord <= 90) || $character === '_') {
            $wordLen = strspn($this->source, self::IDENT, $this->offset);
            $word = substr($this->source, $this->offset, $wordLen);
            $after = $this->source[$this->offset + $wordLen] ?? '';
            if ($after === '.' && !$this->isPart()) {
                if ($word === 'int' || $word === 'math') {
                    $memberLen = strspn($this->source, self::IDENT, $this->offset + $wordLen + 1);
                    if ($memberLen > 0) {
                        $full = substr($this->source, $this->offset, $wordLen + 1 + $memberLen);
                        if (isset(self::VALUES[$full]) && ($this->source[$this->offset + $wordLen + 1 + $memberLen] ?? '') !== '(') {
                            $this->offset += strlen($full);
                            return new Token($character === 'i' ? TokenKind::Integer : TokenKind::Decimal, self::VALUES[$full], $position, $full);
                        }
                    }
                }
                if (isset(self::MODULE_SET[$word])) {
                    $memberStart = $this->offset + $wordLen + 1;
                    $firstMember = $this->source[$memberStart] ?? '';
                    if (($firstMember >= 'a' && $firstMember <= 'z') || ($firstMember >= 'A' && $firstMember <= 'Z') || $firstMember === '_') {
                        $memberLen = strspn($this->source, self::IDENT, $memberStart);
                        $member = substr($this->source, $memberStart, $memberLen);
                        if ($this->runtime || isset(Library::nameSet($word)[$member])) {
                            $full = "{$word}.{$member}";
                            $this->offset += strlen($full);
                            return new Token(TokenKind::Name, $full, $position);
                        }
                    }
                }
            }
            if ($wordLen === 1 && isset(self::BEFORE_TEXT[$word]) && ($after === '"' || $after === "'")) {
                throw new Problem($position, ...self::BEFORE_TEXT[$word]);
            }
            $this->offset += $wordLen;
            return new Token(isset(self::KEYWORD_SET[$word]) ? TokenKind::Keyword : TokenKind::Name, $word, $position);
        }

        if ($character === '@' && $this->runtime) {
            $first = $this->source[$this->offset + 1] ?? '';
            if (($first >= 'a' && $first <= 'z') || ($first >= 'A' && $first <= 'Z') || $first === '_') {
                $len = 1 + strspn($this->source, self::IDENT, $this->offset + 1);
                if (($this->source[$this->offset + $len] ?? '') === ':') {
                    $tail = strspn($this->source, self::RUNTIME_TAIL, $this->offset + $len + 1);
                    if ($tail > 0) {
                        $len += 1 + $tail;
                    }
                }
                $text = substr($this->source, $this->offset, $len);
                $this->offset += $len;
                return new Token(TokenKind::Name, $text, $position);
            }
        }

        if ($character === '"') {
            if (($this->source[$this->offset + 1] ?? '') === '"' && ($this->source[$this->offset + 2] ?? '') === '"') {
                return $this->longText('"""', $position);
            }
            $this->texts[] = new OpenText('"', $this->offset, $position);
            $this->offset++;
            return new Token(TokenKind::Quote, '"', $position);
        }
        if ($character === "'") {
            if (($this->source[$this->offset + 1] ?? '') === "'" && ($this->source[$this->offset + 2] ?? '') === "'") {
                return $this->longText("'''", $position);
            }
            return $this->rawText($position);
        }

        // Unambiguous single-character tokens.
        $single = match ($character) {
            '(' => TokenKind::Open,
            ')' => TokenKind::Close,
            '[' => TokenKind::OpenList,
            ']' => TokenKind::CloseList,
            ',' => TokenKind::Comma,
            ':' => TokenKind::Colon,
            '~' => TokenKind::Tilde,
            default => null,
        };
        if ($single !== null) {
            $this->offset++;
            return new Token($single, $character, $position);
        }
        if ($character === '{' || $character === '}') {
            if ($around !== null) {
                if ($character === '}' && $around->braces === 0) {
                    $around->braces = null;
                    $this->doubt = $this->doubt?->text === $around ? null : $this->doubt;
                    $this->offset++;
                    return new Token(TokenKind::CloseValue, '}', $position);
                }
                $around->braces += $character === '{' ? 1 : -1;
            }
            $this->offset++;
            return new Token($character === '{' ? TokenKind::OpenBlock : TokenKind::CloseBlock, $character, $position);
        }

        $this->refuseHabit($position, $character);

        $next = $this->source[$this->offset + 1] ?? '';
        $op = match ($character) {
            '=' => $next === '=' ? '==' : '=',
            '!' => $next === '=' ? '!=' : '!',
            '+' => $next === '=' ? '+=' : '+',
            '-' => match ($next) { '>' => '->', '=' => '-=', default => '-' },
            '*' => $next === '=' ? '*=' : '*',
            '/' => $next === '=' ? '/=' : '/',
            '%' => $next === '=' ? '%=' : '%',
            '<' => $next === '<' ? (($this->source[$this->offset + 2] ?? '') === '=' ? '<<=' : '<<') : ($next === '=' ? '<=' : '<'),
            '>' => $next === '>' ? (($this->source[$this->offset + 2] ?? '') === '=' ? '>>=' : '>>') : ($next === '=' ? '>=' : '>'),
            '&' => match ($next) { '&' => '&&', '=' => '&=', default => '&' },
            '|' => match ($next) { '|' => '||', '=' => '|=', default => '|' },
            '^' => $next === '=' ? '^=' : '^',
            '?' => $next === '?' ? '??' : '?',
            '.' => $next === '.' ? (($this->source[$this->offset + 2] ?? '') === '.' ? '...' : '..') : '.',
            default => null,
        };
        if ($op !== null) {
            $this->offset += strlen($op);
            return new Token(TokenKind::from($op), $op, $position);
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
        if ($character === '{' && !$this->isTwoBraces()) {
            return $this->openValue($position);
        }
        if ($character === "\n") {
            throw $this->neverClosed($position);
        }

        $text = '';
        while ($this->offset < strlen($this->source)) {
            $length = strcspn($this->source, "\\\"{\n", $this->offset);
            $text .= substr($this->source, $this->offset, $length);
            $this->offset += $length;
            if ($this->isTwoBraces()) {
                $text .= '{}';
                $this->offset += 2;
                continue;
            }
            if (($this->source[$this->offset] ?? '') !== '\\') {
                break;
            }
            $text .= $this->escaped();
        }

        return new Token(TokenKind::Chunk, $text, $position);
    }

    /** `{}` in a text, as for an empty object in JSON. No value is nothing, so these are the two braces. */
    private function isTwoBraces(): bool
    {
        return substr($this->source, $this->offset, 2) === '{}';
    }

    private function openValue(Position $position): Token
    {
        $this->refuseDollar($position);
        $this->refuseBrace($position);
        $text = $this->texts[count($this->texts) - 1];
        $text->braces = 0;
        $text->value = $position;

        return $this->token(TokenKind::OpenValue, '{', $position);
    }

    /** What a `\` and the character after it stand for. */
    private function escaped(): string
    {
        $escaped = $this->source[$this->offset + 1] ?? '';
        $character = match ($escaped) {
            'n' => "\n",
            't' => "\t",
            'r' => "\r",
            '\\', '"', '{', '}' => $escaped,
            default => throw $this->unknownEscape($this->position()),
        };
        $this->offset += 2;

        return $character;
    }

    /** The start of a text over several lines, `"""` or `'''`. */
    private function longText(string $quote, Position $position): Token
    {
        $text = new OpenText($quote, $this->offset, $position);
        if (preg_match('/\G...[ \t\r]*(?:(\n)|([^\n]+))?/', $this->source, $match, 0, $this->offset) === 1 && ($match[2] ?? '') !== '') {
            $this->offset += 3;
            $end = strpos($match[2], $quote);
            $line = $end === false ? '' : substr($match[2], 0, $end);
            if ($end === false) {
                // What follows is the text, up to its end.
                $this->texts[] = $text;
            }
            throw new Problem(
                $position,
                "After `{$quote}` the line ends, and the text starts on the next one." . ($end === false ? '' : " One on a single line stands in `{$quote[0]}`."),
                $end === false || strpbrk($line, "{$quote[0]}\\") !== false ? $quote : "{$quote[0]}{$line}{$quote[0]}",
            );
        }
        $this->texts[] = $text;
        $this->hasLines = true;
        $this->offset += strlen($match[0]);
        if (($match[1] ?? '') !== '') {
            $this->newLine();
        }

        return new Token(TokenKind::Quote, $quote, $position);
    }

    /** The next piece inside a text over several lines, which ends with its line at the latest. */
    private function line(OpenText $text): Token
    {
        $piece = '';
        $isFirst = $this->source[$this->offset - 1] === "\n" && $text->line !== $this->offset;
        if ($isFirst) {
            $indent = $this->endsHere($text);
            if ($indent !== null) {
                return $this->endOfLines($text, $indent);
            }
            $text->line = $this->offset;
            $piece = substr($this->source, $this->offset, strspn($this->source, " \t", $this->offset));
            $this->offset += strlen($piece);
            $isEmpty = preg_match('/\G\r?\n/', $this->source, $match, 0, $this->offset) === 1;
            $text->lines[] = [count($this->tokens), $piece, $isEmpty, $this->position()];
        }
        $position = $this->position();
        $isRaw = $text->quote === "'''";
        while ($this->offset < strlen($this->source)) {
            $length = strcspn($this->source, $isRaw ? "'\n" : "\"\\{\n", $this->offset);
            $piece .= substr($this->source, $this->offset, $length);
            $this->offset += $length;
            $character = $this->source[$this->offset] ?? '';
            if ($character === $text->quote[0]) {
                if (substr($this->source, $this->offset, 3) === $text->quote) {
                    throw new Problem($this->position(), "The closing `{$text->quote}` stands on a line of its own. " . ($isRaw ? "A text with `'''` in it stands between `\"\"\"`." : 'In a text it is `\"""`.'), $text->quote);
                }
                $piece .= $character;
                $this->offset++;
            } elseif ($character === '\\') {
                $piece .= $this->escaped();
            } elseif (!$isRaw && $this->isTwoBraces()) {
                $piece .= '{}';
                $this->offset += 2;
            } elseif ($character === "\n") {
                // The same text, however the file ends its lines.
                $piece = $this->source[$this->offset - 1] === "\r" ? substr($piece, 0, -1) : $piece;
                $this->offset++;
                $this->newLine();
                return new Token(TokenKind::Chunk, "{$piece}\n", $position);
            } else {
                break;
            }
        }

        return $piece === '' && !$isFirst && $this->offset < strlen($this->source) ? $this->openValue($position) : new Token(TokenKind::Chunk, $piece, $position);
    }

    /** Takes the indentation of the last quotes away from every line, and the end from the last line. */
    private function endOfLines(OpenText $text, string $indent): Token
    {
        array_pop($this->texts);
        $this->offset += strlen($indent);
        $quote = $this->token(TokenKind::Quote, $text->quote, $this->position());
        foreach ($text->lines as [$at, $space, $isEmpty, $position]) {
            if (!str_starts_with($space, $indent) && !$isEmpty) {
                throw new Problem($position, str_starts_with($indent, $space)
                    ? "This line starts further to the left than the closing `{$text->quote}`, whose indentation is taken away from every line. Move them to the left, or this line to the right."
                    : "The spaces and tabs before this line are others than those before the closing `{$text->quote}`, which are taken away from every line. Use the same.");
            }
            $token = $this->tokens[$at];
            $this->tokens[$at] = new Token(TokenKind::Chunk, substr($token->text, str_starts_with($space, $indent) ? strlen($indent) : strlen($space)), $token->position);
        }
        if ($text->lines !== []) {
            $last = count($this->tokens) - 1;
            $this->tokens[$last] = new Token(TokenKind::Chunk, substr($this->tokens[$last]->text, 0, -1), $this->tokens[$last]->position);
        }

        return $quote;
    }

    /** All lines between two values become one piece, once and not for each text in another. */
    private function joinLines(): void
    {
        $tokens = $chunks = [];
        foreach ($this->tokens as $token) {
            if ($token->kind === TokenKind::Chunk) {
                $chunks[] = $token;
                continue;
            }
            $text = implode('', array_column($chunks, 'text'));
            if ($text !== '') {
                $tokens[] = new Token(TokenKind::Chunk, $text, $chunks[0]->position);
            }
            $chunks = [];
            $tokens[] = $token;
        }
        $this->tokens = $tokens;
    }

    /** `'...'`: nothing in it means anything but `\'` and `\\`, as in PHP. */
    private function rawText(Position $position): Token
    {
        $text = '';
        for ($at = $this->offset + 1; ($length = strcspn($this->source, "'\\\n", $at)) >= 0; $at++) {
            $text .= substr($this->source, $at, $length);
            $at += $length;
            if (($this->source[$at] ?? '') !== '\\') {
                break;
            }
            $next = $this->source[$at + 1] ?? '';
            $isEscape = $next === "'" || $next === '\\';
            $text .= $isEscape ? $next : '\\';
            $at += (int) $isEscape;
        }
        if (($this->source[$at] ?? '') !== "'") {
            $goesOn = $this->goesOn("'", $at);
            if ($goesOn) {
                $this->leapTo("'", $at);
            }
            throw match (true) {
                $goesOn => new Problem($position, "A text in `'` ends on the line where it starts. One" . self::OVER_RAW_LINES, "'''"),
                preg_match('/\\\\\'[)\],}\s]*$/', substr($this->source, $this->offset, $at - $this->offset)) === 1 => new Problem($position, 'This text is never closed: with a `\` before it, a `\'` is a part of the text. A `\` at the end of a text is written twice.', "\\\\'"),
                default => new Problem($position, 'This text is never closed.', "'"),
            };
        }
        $quote = $this->token(TokenKind::Quote, "'", $position);
        $chunk = $text === '' ? [] : [new Token(TokenKind::Chunk, $text, $this->position())];
        $this->offset = $at;
        $end = $this->position();
        if (preg_match('/\G\'[\p{L}\p{N}_]/u', $this->source, $match, 0, $at) === 1) {
            throw new Problem($end, "This `'` ends the text. One that is a part of it is written `\\'`.", "\\'");
        }
        $this->ready = [...$chunk, $this->token(TokenKind::Quote, "'", $end)];

        return $quote;
    }

    /** A text without its last `"` on the line where it starts, or a value in one without its `}`. */
    private function neverClosed(Position $position): Problem
    {
        $text = $this->texts[count($this->texts) - 1];
        if ($text->isLong()) {
            // A text that starts in a value is likely the end of the one around it.
            $open = array_find($this->texts, static fn(OpenText $text): bool => $text->isLong() && $text->braces !== null);

            return $open !== null
                ? new Problem($open->value, 'The `{` in this text has no `}`. For a plain brace write `\{`.', '\{')
                : new Problem($text->position, "This text is never closed. It ends with `{$text->quote}` on a line of its own.", $text->quote);
        }
        $isInValue = $text->braces !== null;
        $goesOn = $this->goesOn('"', $this->offset);
        if ($goesOn) {
            $this->leapTo('"', $this->offset);
        }

        return match (true) {
            $isInValue => new Problem($position, 'The `{` in this text has no `}` on its line. For a plain brace write `\{`, and put a long value in a variable first.', '\{'),
            $goesOn => new Problem($position, 'A text in `"` ends on the line where it starts. One' . self::OVER_LINES, '"""'),
            default => new Problem($position, 'This text is never closed.', '"'),
        };
    }

    /** Whether the text was meant to end further down: the next line that has such a quote has an odd number of them. */
    private function goesOn(string $quote, int $from): bool
    {
        return preg_match("/\\G[^{$quote}]*\\n([^{$quote}\\n]*{$quote}[^\\n]*)/", $this->source, $match, 0, $from) === 1
            && substr_count(str_replace(['\\\\', "\\{$quote}"], '', $match[1]), $quote) % 2 === 1;
    }

    /** Goes to where a text over several lines ends, so that it is only one mistake. */
    private function leapTo(string $end, int $from): void
    {
        if (preg_match('/\G(?:[^\\\\]|\\\\.)*?' . preg_quote($end, '/') . '/s', $this->source, $match, 0, $from) !== 1) {
            return;
        }
        $at = $from + strlen($match[0]) - strlen($end);
        $lines = substr_count($this->source, "\n", $this->offset, $at - $this->offset);
        if ($lines > 0) {
            $this->line += $lines;
            $this->column = 1;
            $this->counted = 1 + (int) strrpos(substr($this->source, 0, $at), "\n");
        }
        $this->offset = $at;
    }

    /** `"${name}"` and `"{$name}"`, as PHP writes them. A price such as `"${price.format(2)}"` is right. */
    private function refuseDollar(Position $position): void
    {
        $quote = $this->texts[count($this->texts) - 1]->isLong() ? '' : '"';
        if ($this->source[$this->offset - 1] === '$' && preg_match('/\G\{([A-Za-z_]\w*)\}/', $this->source, $match, 0, $this->offset) === 1 && !in_array($match[1], self::KEYWORDS, true)) {
            throw new Problem($position, "A value in a text is only in `{ }`, and the `$` before it would be shown. For a plain `$` before a value join two texts: `\"$\" + \"{{$match[1]}}\"`.", "{$quote}{{$match[1]}}{$quote}");
        }
        if (preg_match('/\G\{[ \t]*(\$[A-Za-z_][^{}"\n]*)\}/', $this->source, $match, 0, $this->offset) === 1) {
            $value = rtrim(strtr($match[1], ['$' => '', '->' => '.', "'" => '"']));
            throw new Problem($position, 'A value in a text stands in `{ }` without a `$`.', "{$quote}{{$value}}{$quote}");
        }
    }

    /** What stands after a `{` in a text and is no value: the brace was meant as it is. */
    private function refuseBrace(Position $position): void
    {
        [$plain, $raw] = $this->plainBrace();
        preg_match('/\G\{[ \t]*([A-Za-z_][A-Za-z0-9_]*|.?)/su', $this->source, $match, 0, $this->offset);
        $first = $match[1] ?? '';
        if ($first === '}') {
            throw new Problem($position, 'There are only spaces between these braces, and no value. Without them `{}` is the two braces.' . $plain, $raw ?? '{}');
        }
        if ($first === '' || $first === "\n" || $first === "\r") {
            if (!$this->texts[count($this->texts) - 1]->isLong() && $this->goesOn('"', $this->offset)) {
                $this->leapTo('"', $this->offset);
            }
            throw new Problem($position, 'A `{` in a text puts a value there, and the line ends before one.' . $plain, '\{');
        }
        if (preg_match('/\G\{[ \t]*(-?[0-9][0-9_]*(?:\.[0-9]+)?|true|false|none)[ \t]*\}/', $this->source, $match, 0, $this->offset) === 1) {
            // As in "[0-9]{3}": the text would be another one, without a word.
            throw new Problem($position, "These braces only put a `{$match[1]}` there, and are not in the text themselves." . $plain, $raw ?? "\\{{$match[1]}}");
        }
        $startsNone = in_array($first, self::KEYWORDS, true)
            ? !in_array($first, ['true', 'false', 'none', 'if', 'match', 'fn', 'fail'], true)
            : preg_match('/^[A-Za-z0-9_(\[!~$@-]/', $first) !== 1;
        // A method of a text, as in `{"-".repeat(5)}`, cannot come from a brace that was meant as it is: what follows
        // the next `"` in `text.startsWith("{") && text.endsWith("}")` is no point and a name.
        if ($startsNone && !(($first === '"' || $first === "'") && preg_match('/\G\{[ \t]*(["\'])(?:\{\}|(?!\1)[^\\\\{\n]|\\\\.)*\1\.[a-z]\w*\(/', $this->source, $match, 0, $this->offset) === 1)) {
            throw new Problem($position, "A value in a text does not start with `{$first}`." . $plain, $raw ?? '\{');
        }
        if (preg_match('/\G\{[ \t]*[A-Za-z_][A-Za-z0-9_.]*[ \t]*:([.0-9]?)/', $this->source, $match, 0, $this->offset) === 1) {
            throw new Problem($position, 'A value in a text has no `:` after it.' . $plain . ' How many digits a float shows is said by `format`, as in `{price.format(2)}`.', $match[1] === '' ? $raw ?? '\{' : '\{');
        }
    }

    /** @return array{string, ?string} How to write a brace that is only one, and the text as a raw one if nothing is put into it. */
    private function plainBrace(): array
    {
        $escape = ' For a plain brace write `\{`';
        if ($this->texts[count($this->texts) - 1]->isLong()) {
            return ["{$escape}, or put the text between `'''`, which takes no values.", null];
        }
        $start = $this->texts[count($this->texts) - 1]->start;
        if (
            preg_match('/\G"((?:[^"\\\\\n]|\\\\.)*)"/', $this->source, $match, 0, $start) !== 1
            || preg_match('/\\\\[^\\\\"{}]/', str_replace('\\\\', '', $match[1])) === 1
            || preg_match('/(?<!\\\\)\{[ \t]*(?!(?:true|false|none)\b)[A-Za-z_]\w*(?:[.(\[][^{}]*)?[ \t]*\}/', $match[1]) === 1
        ) {
            return ["{$escape}.", null];
        }
        $text = strtr($match[1], ['\\\\' => '\\', '\"' => '"', '\{' => '{', '\}' => '}']);
        // Behind `"{"` in `"{"id": 5}"` the text was to go on.
        $isWhole = preg_match('/\G\w/', $this->source, $next, 0, $start + strlen($match[0])) !== 1;

        return ["{$escape}, or put the text in `'`, which takes no values.", $isWhole && strlen($text) < 60 ? "'" . strtr($text, ['\\' => '\\\\', "'" => "\\'"]) . "'" : null];
    }

    /** `\x89` and the like: a text is UTF-8 as it stands, and any other byte comes from its number. */
    private function unknownEscape(Position $position): Problem
    {
        $known = 'After a `\` in a text comes n, t, r, `\`, `"`, `{` or `}`.';
        $rest = substr($this->source, $this->offset, 200);
        if (preg_match('/^(?:\\\\x[0-9a-fA-F]{2})+/', $rest, $match) === 1) {
            $bytes = implode(', ', array_map(static fn(string $byte): string => "0x{$byte}", explode('\x', substr($match[0], 2))));

            return new Problem($position, "{$known} A byte is made of its number, and joined with `+`.", "[{$bytes}].fromBytes()");
        }
        if (preg_match('/^\\\\u(?:\{([0-9a-fA-F]{1,6})\}|([0-9a-fA-F]{4}))/', $rest, $match) === 1) {
            $code = hexdec($match[1] !== '' ? $match[1] : $match[2]);
            $character = $code < 32 || $code === 127 || $code > 0x10FFFF || ($code >= 0xD800 && $code < 0xE000) ? null : html_entity_decode("&#{$code};", ENT_QUOTES | ENT_HTML5, 'UTF-8');

            return new Problem($position, "{$known} Any other character is written as it is.", $character);
        }
        $escaped = preg_match('/^\\\\(.)/u', $rest, $match) === 1 ? $match[1] : '';
        $number = ['0' => 0, 'a' => 7, 'b' => 8, 'v' => 11, 'f' => 12, 'e' => 27][$escaped] ?? null;

        return match (true) {
            $number !== null => new Problem($position, "{$known} A byte is made of its number, and joined with `+`.", "[{$number}].fromBytes()"),
            in_array($escaped, ["'", '$', '/', '`'], true) => new Problem($position, "{$known} A `{$escaped}` needs none.", $escaped),
            $escaped === '' => new Problem($position, $known, '\\\\'),
            default => new Problem($position, "{$known} For the `\\` itself write two.", "\\\\{$escaped}"),
        };
    }

    private function number(string $text, Position $position): Token
    {
        $written = $text;
        if (str_contains($text, '_') && preg_match('/^[0-9_.eE+-]+$/D', $text) === 1) {
            $text = (string) preg_replace('/(?<=[0-9])_(?=[0-9])/', '', $text);
            if (str_contains($text, '_')) {
                throw new Problem($position, 'A `_` in a number stands between two digits.', str_replace('_', '', $text));
            }
        }
        if (preg_match('/^[0-9]+(\.[0-9]+)?([eE][+-]?[0-9]+)?$/D', $text) !== 1) {
            throw new Problem($position, "`{$text}` is not a number. Use only the digits 0 to 9.");
        }
        if (preg_match('/^0[0-9]/', $text) === 1) {
            throw new Problem($position, 'A number does not start with 0.', preg_replace('/^0+(?=[0-9])/', '', $text));
        }
        $isWhole = strspn($text, '0123456789') === strlen($text);
        // `1.toFloat()` and `1..5` are right.
        if ($isWhole && preg_match('/\G\.(?![.A-Za-z_])/', $this->source, $match, 0, $this->offset + strlen($written)) === 1) {
            throw new Problem($position, 'A float has a digit after its point.', "{$text}.0");
        }
        if ($isWhole) {
            $this->offset += strlen($written);
            return new Token(TokenKind::Integer, $text, $position);
        }
        if (is_infinite((float) $text)) {
            throw new Problem($position, 'This number does not fit in a float. The largest one is 1.7976931348623157e308.');
        }

        $this->offset += strlen($written);

        return new Token(TokenKind::Decimal, $text, $position);
    }

    /** `0xff` and `0b101`. The token has the number in its usual digits. */
    private function inOtherBase(string $text, Position $position): Token
    {
        $kind = strtolower($text[1]);
        $digits = substr($text, 2);
        if ($kind === 'o') {
            throw new Problem($position, 'Pep has no octal numbers.', preg_match('/^[0-7]{1,20}$/D', $digits) === 1 ? (string) octdec($digits) : null);
        }
        [$allowed, $bits, $say] = $kind === 'x' ? ['0-9a-fA-F', 4, 'After `0x` come the digits 0 to 9 and a to f.'] : ['01', 1, 'After `0b` come the digits 0 and 1.'];
        if ($text[1] !== $kind) {
            throw new Problem($position, "This starts with a small `{$kind}`.", "0{$kind}{$digits}");
        }
        if (preg_match("/^[{$allowed}_]*[{$allowed}][{$allowed}_]*$/D", $digits) !== 1) {
            throw new Problem($position, "`{$text}` is not a number. {$say}");
        }
        if (preg_match("/^[{$allowed}]+(?:_[{$allowed}]+)*$/D", $digits) !== 1) {
            throw new Problem($position, 'A `_` in a number stands between two digits.', "0{$kind}" . str_replace('_', '', $digits));
        }
        if (preg_match('/\G\.[0-9]/', $this->source, $match, 0, $this->offset + strlen($text)) === 1) {
            throw new Problem($position, "A number that starts with `0{$kind}` is an `int`, and has no point.");
        }
        $digits = ltrim(str_replace('_', '', $digits), '0');
        $value = 0;
        foreach (str_split($digits) as $digit) {
            $value = ($value << $bits) | hexdec($digit);
        }
        $size = $digits === '' ? 0 : strlen(decbin((int) hexdec($digits[0]))) + $bits * (strlen($digits) - 1);
        if ($size > 63 && !($size === 64 && ($this->runtime || $value === PHP_INT_MIN))) {
            // The runtime writes all 64 bits like this. A program says what they mean.
            throw new Problem($position, 'This number does not fit in an int, as its highest bit is the sign.' . ($size === 64 ? ' The int with these bits is below 0.' : ''), $size === 64 ? (string) $value : null);
        }
        $this->offset += strlen($text);

        // The one that only fits with a `-` before it: see Parser::integer().
        return new Token(TokenKind::Integer, $size === 64 && !$this->runtime ? substr((string) $value, 1) : (string) $value, $position);
    }

    private function refuseHabit(Position $position, string $character): void
    {
        $next = $this->source[$this->offset + 1] ?? '';
        // Fast reject: almost all operator tokens are not habits from other languages.
        $maybe = match ($character) {
            '.' => $next === '.',
            '<' => $next === '?' || $next === '<',
            '=' => $next === '=' || $next === '>',
            '!' => $next === '=',
            '+' => $next === '+',
            '-' => $next === '-',
            '*' => $next === '*',
            '/' => $next === '*',
            '$', ';', '#', '`' => true,
            default => false,
        };
        if (!$maybe) {
            return;
        }
        $rest = substr($this->source, $this->offset, 80);
        $problem = match (true) {
            str_starts_with($rest, '..=') => ['A range ends before its second number.', '0..4'],
            str_starts_with($rest, '...') && preg_match('/[0-9)]$/', substr($this->source, 0, $this->offset)) === 1 => ['A range has two points, and ends before its second number.', '0..10'],
            str_starts_with($rest, '<?') => ['A Pep file has no opening tag. Remove it.', null],
            preg_match('/^\$([A-Za-z_][A-Za-z0-9_]*)/', $rest, $match) === 1 => ['Pep has no `$` on variables.', $match[1]],
            $rest[0] === ';' => ['Pep has no semicolons. A statement ends with its line.', null],
            $rest[0] === '#', str_starts_with($rest, '/*') => ['A comment starts with `//`.', '// a comment'],
            str_starts_with($rest, '**') => ['Pep has no `**` operator.', 'x.pow(y)'],
            str_starts_with($rest, '===') => ['Pep compares with `==`. It never converts types.', '=='],
            str_starts_with($rest, '!==') => ['Pep compares with `!=`. It never converts types.', '!='],
            str_starts_with($rest, '++') => ['Pep has no `++`.', 'i += 1'],
            preg_match('/^--\s*(?:$|[\n})])/', $rest) === 1 => ['Pep has no `--` after a variable.', 'i -= 1'],
            str_starts_with($rest, '=>') && preg_match('/\(\s*\w+\s*$|[(,]\s*\([\w\s,]*\)\s*$|\bfn\s*\([^()]*\)[^(){}\n]*$/', substr($this->source, max(0, $this->offset - 80), min(80, $this->offset))) === 1 => Habits::FUNCTION,
            // The word says more than the sign in it.
            str_starts_with($rest, '=>') && preg_match('/(?:^|\n)\s*foreach\b[^\n]*$/', substr($this->source, 0, $this->offset)) === 1 => ['Pep has no `foreach`.', 'for key, value in items {'],
            str_starts_with($rest, '=>') && preg_match('/\[\s*(?:"[^"\n]*"|\'[^\'\n]*\'|\w+)\s*$|\[[^\[\]\n{}]*,\s*(?:"[^"\n]*"|\'[^\'\n]*\'|\w+)\s*$/', substr($this->source, max(0, $this->offset - 200), min(200, $this->offset))) === 1 => ['A map has a `:` between a key and its value.', '["a": 1]'],
            str_starts_with($rest, '=>') => ['Pep writes `->`.', '->'],
            default => null,
        };
        if ($problem !== null) {
            throw new Problem($position, $problem[0], $problem[1]);
        }
        if ($rest[0] === '`') {
            $end = strpos($this->source, '`', $this->offset + 1);
            if ($end !== false && str_contains(substr($this->source, $this->offset, $end - $this->offset), "\n")) {
                $this->leapTo('`', $this->offset + 1);
                throw new Problem($position, 'A text' . self::OVER_LINES . ' Values in it stand in `{ }`.', '"""');
            }
            throw new Problem($position, 'A text stands in `"`, and values in it in `{ }`.', '"Hello {name}"');
        }
        if (preg_match('/^<<<[-~]?["\']?([A-Za-z_]+)/', $rest, $match) === 1 && preg_match('/\n[ \t]*' . $match[1] . '\b/', $this->source, $found, PREG_OFFSET_CAPTURE, $this->offset) === 1) {
            $isRaw = str_contains($match[0], "'");
            $this->leapTo($found[0][0], $this->offset);
            throw new Problem($position, 'Pep has no `<<<`. A text' . ($isRaw ? self::OVER_RAW_LINES : self::OVER_LINES . ' Values in it stand in `{ }`.'), $isRaw ? "'''" : '"""');
        }
    }

    /** Whether the name that starts here belongs to what is before it: `a.file`, but not `...file.read(path)?`. */
    private function isPart(): bool
    {
        if ($this->offset === 0) {
            return false;
        }
        $prev = $this->source[$this->offset - 1];
        if ($prev === '@') {
            return true;
        }
        if ($prev !== '.') {
            return false;
        }

        // After two dots, of a range `0..int.max`, or three, a new name starts.
        return $this->offset < 2 || $this->source[$this->offset - 2] !== '.';
    }

    private function token(TokenKind $kind, string $text, Position $position): Token
    {
        $this->offset += strlen($text);

        return new Token($kind, $text, $position);
    }

    private function position(): Position
    {
        if ($this->isAscii) {
            $this->column += $this->offset - $this->counted;
            $this->counted = $this->offset;
        } else {
            // A character is one byte that is not a continuation byte, and any of those after it.
            for (; $this->counted < $this->offset; $this->counted++) {
                if ((ord($this->source[$this->counted]) & 0xC0) !== 0x80) {
                    $this->column++;
                }
            }
        }

        return new Position($this->line, $this->column, $this->file, $this->runtime);
    }
}
