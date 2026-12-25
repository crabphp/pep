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
    public const array MODULES = ['crypto', 'file', 'http', 'json', 'math', 'mysql', 'program', 'time'];

    private const array ONE_LINE = ['A text ends on the line where it starts. Write `\n` for a new line, and a `+` at the end of a line to go on with another text.', '"one\n" +'];

    /** Letters that other languages have before a text. */
    private const array BEFORE_TEXT = [
        'f' => ['Nothing stands before the `"` of a text. Any text can have values in `{ }`.', '"Hello {name}"'],
        'r' => ['Nothing stands before the `"` of a text. Write `\\\\` for a `\`, and `\{` for a brace.', '"\\\\d\{3}"'],
        'b' => ['Nothing stands before the `"` of a text. Any text can have any bytes in it.', '"..."'],
        'u' => ['Nothing stands before the `"` of a text.', '"..."'],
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
            $this->problems[] = $this->neverClosed($this->position());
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
                throw $this->neverClosed($position);
            }
            $this->offset++;
            $this->line++;
            $this->column = 1;
            $this->counted = $this->offset;
            return new Token(TokenKind::Newline, "\n", $position);
        }
        if ($character === '0' && preg_match('/\G0[xXbBoO][0-9A-Za-z_]*/', $this->source, $match, 0, $this->offset) === 1) {
            return $this->inOtherBase($match[0], $position);
        }
        if (preg_match('/\G[0-9][0-9_]*(?:\.[0-9][0-9_]*)?(?:[eE][+-]?[0-9][0-9_]*)?[0-9A-Za-z_]*/', $this->source, $match, 0, $this->offset) === 1) {
            return $this->number($match[0], $position);
        }
        if (
            ($character === 'i' || $character === 'm')
            && preg_match('/\G(?:int\.(?:max|min)|math\.(?:pi|e))\b(?!\()/', $this->source, $match, 0, $this->offset) === 1
            && !in_array($this->source[$this->offset - 1] ?? '', ['.', '@'], true)
        ) {
            $this->offset += strlen($match[0]);
            return new Token($character === 'i' ? TokenKind::Integer : TokenKind::Decimal, self::VALUES[$match[0]], $position, $match[0]);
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
            if (isset(self::BEFORE_TEXT[$match[0]]) && ($this->source[$this->offset + strlen($match[0])] ?? '') === '"') {
                throw new Problem($position, ...self::BEFORE_TEXT[$match[0]]);
            }
            $keyword = in_array($match[0], self::KEYWORDS, true);
            return $this->token($keyword ? TokenKind::Keyword : TokenKind::Name, $match[0], $position);
        }
        if ($character === '"') {
            if (substr_compare($this->source, '"""', $this->offset, 3) === 0) {
                // After an empty text no other can follow, so this is always the habit.
                $this->leapTo('"""', $this->offset + 3);
                throw new Problem($position, 'Pep has no `"""`. ' . self::ONE_LINE[0], self::ONE_LINE[1]);
            }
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
        if (preg_match('/\G(?:\.\.|->|\?\?|&&|\|\||(?:<<|>>)=?|[=!<>+\-*\/%&|^]=|[-+*\/%=<>!:(){}\[\],.?|&^~])/', $this->source, $match, 0, $this->offset) === 1) {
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
            $this->refuseBrace($position);
            $this->texts[] = 0;
            return $this->token(TokenKind::OpenValue, '{', $position);
        }
        if ($character === "\n") {
            throw $this->neverClosed($position);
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
                default => throw $this->unknownEscape($this->position()),
            };
            $this->offset += 2;
        }

        return new Token(TokenKind::Chunk, $text, $position);
    }

    /** A text without its last `"` on the line where it starts, or a value in one without its `}`. */
    private function neverClosed(Position $position): Problem
    {
        $isInValue = is_int(end($this->texts));
        $goesOn = $this->goesOn();
        if ($goesOn) {
            $this->leapTo('"', $this->offset);
        }

        return match (true) {
            $isInValue => new Problem($position, 'The `{` in this text has no `}` on its line. For a plain brace write `\{`, and put a long value in a variable first.', '\{'),
            $goesOn => new Problem($position, ...self::ONE_LINE),
            default => new Problem($position, 'This text is never closed.', '"'),
        };
    }

    /** Whether the text was meant to end further down: the next line that has a `"` has an odd number of them. */
    private function goesOn(): bool
    {
        return preg_match('/\G[^"]*\n([^"\n]*"[^\n]*)/', $this->source, $match, 0, $this->offset) === 1
            && substr_count(str_replace(['\\\\', '\"'], '', $match[1]), '"') % 2 === 1;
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

    /** What stands after a `{` in a text and is no value: the brace was meant as it is. */
    private function refuseBrace(Position $position): void
    {
        $plain = ' For a plain brace write `\{`.';
        preg_match('/\G\{[ \t]*([A-Za-z_][A-Za-z0-9_]*|.?)/su', $this->source, $match, 0, $this->offset);
        $first = $match[1] ?? '';
        if ($first === '}') {
            throw new Problem($position, 'There is nothing between these braces.' . $plain, '\{}');
        }
        if ($first === '' || $first === "\n" || $first === "\r") {
            if ($this->goesOn()) {
                $this->leapTo('"', $this->offset);
            }
            throw new Problem($position, 'A `{` in a text puts a value there, and the line ends before one.' . $plain, '\{');
        }
        if (preg_match('/\G\{[ \t]*(-?[0-9][0-9_]*(?:\.[0-9]+)?|true|false|none)[ \t]*\}/', $this->source, $match, 0, $this->offset) === 1) {
            // As in "[0-9]{3}": the text would be another one, without a word.
            throw new Problem($position, "These braces only put a `{$match[1]}` there, and are not in the text themselves." . $plain, "\\{{$match[1]}}");
        }
        $startsNone = in_array($first, self::KEYWORDS, true)
            ? !in_array($first, ['true', 'false', 'none', 'if', 'match', 'fn', 'fail'], true)
            : preg_match('/^[A-Za-z0-9_(\[!~$@-]/', $first) !== 1;
        // A method of a text, as in `{"-".repeat(5)}`, cannot come from a brace that was meant as it is: what follows
        // the next `"` in `text.startsWith("{") && text.endsWith("}")` is no point and a name.
        if ($startsNone && !($first === '"' && preg_match('/\G\{[ \t]*"(?:[^"\\\\{\n]|\\\\.)*"\.[a-z]\w*\(/', $this->source, $match, 0, $this->offset) === 1)) {
            throw new Problem($position, "A value in a text does not start with `{$first}`." . $plain, '\{');
        }
        if (preg_match('/\G\{[ \t]*[A-Za-z_][A-Za-z0-9_.]*[ \t]*:/', $this->source, $match, 0, $this->offset) === 1) {
            throw new Problem($position, 'A value in a text has no `:` after it.' . $plain . ' How many digits a float shows is said by `format`, as in `{price.format(2)}`.', '\{');
        }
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

    private function refuseHabit(Position $position): void
    {
        $rest = substr($this->source, $this->offset, 80);
        $problem = match (true) {
            str_starts_with($rest, '..=') => ['A range ends before its second number.', '0..4'],
            str_starts_with($rest, '...') && preg_match('/[0-9)]$/', substr($this->source, 0, $this->offset)) === 1 => ['A range has two points, and ends before its second number.', '0..10'],
            str_starts_with($rest, '...') => ['Pep has no `...`. Two lists are joined with `+`, and a struct with other values is a copy of it in a `var`, changed.', 'a + b'],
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
            str_starts_with($rest, '=>') => ['Pep writes `->`.', '->'],
            $rest[0] === "'" => ['A text stands in `"`.', '"hello"'],
            default => null,
        };
        if ($problem !== null) {
            throw new Problem($position, $problem[0], $problem[1]);
        }
        if ($rest[0] === '`') {
            $end = strpos($this->source, '`', $this->offset + 1);
            if ($end !== false && str_contains(substr($this->source, $this->offset, $end - $this->offset), "\n")) {
                $this->leapTo('`', $this->offset + 1);
                throw new Problem($position, 'A text stands in `"`. ' . self::ONE_LINE[0], self::ONE_LINE[1]);
            }
            throw new Problem($position, 'A text stands in `"`, and values in it in `{ }`.', '"Hello {name}"');
        }
        if (preg_match('/^<<<[-~]?["\']?([A-Za-z_]+)/', $rest, $match) === 1 && preg_match('/\n[ \t]*' . $match[1] . '\b/', $this->source, $found, PREG_OFFSET_CAPTURE, $this->offset) === 1) {
            $this->leapTo($found[0][0], $this->offset);
            throw new Problem($position, 'Pep has no `<<<`. ' . self::ONE_LINE[0], self::ONE_LINE[1]);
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
