<?php

declare(strict_types=1);

namespace Pep;

/** `pep guide`: all of docs/guide.md, the parts of it that a word names, or a line for each name of the library. */
final class Guide
{
    private const string FIRST = <<<'TEXT'
        `pep guide WORD` prints only what is about that: a heading or a name, such as `pep guide mysql`, `pep guide http.readValues` or `pep guide defer`.
        `pep guide reference` prints all names of the library with what they take and give, one line each, and `pep guide reference http` those of one part.
        `pep guide @NAME` prints what a package of this project says about itself, with the names that it has for others.


        TEXT;

    /** What the compiler makes itself and no file of the library has, or not in this form. */
    private const array MADE = [
        'async' => ['async.wait<T, E>(task: async.Task<T, E>, seconds: float): T? fails E'],
        'json' => ['json.read(text: string, mode: json.Mode = json.Mode.Loose): T fails json.Invalid', 'json.write(value: T): string'],
        'math' => ['math.pi: float', 'math.e: float'],
        'mysql' => [
            'mysql.query(statement: mysql.Sql, value, value ...): list<T>', 'mysql.one(statement: mysql.Sql, value, value ...): T fails mysql.NoRow',
            'mysql.run(statement: mysql.Sql, value, value ...): mysql.Done fails mysql.Duplicate', 'mysql.each(statement: mysql.Sql, value, value ..., work: fn(T) fails E): int fails E', 'mysql.Sql, the type of a statement',
        ],
    ];

    /** With more sections than this, only their names are told. */
    private const int MOST = 3;

    /** @var list<array{level: int, title: string, text: string}> Each with the text up to the next heading. */
    private array $sections = [];

    /**
     * @param string $text The guide.
     * @param string $command What prints it.
     */
    public function __construct(private readonly string $text, private readonly string $command = 'pep guide')
    {
        $isCode = false;
        foreach (explode("\n", $text) as $line) {
            $isCode = str_starts_with($line, '```') ? !$isCode : $isCode;
            if (!$isCode && preg_match('/^(#{1,3}) (.*)$/', $line, $found) === 1) {
                $this->sections[] = ['level' => strlen($found[1]), 'title' => $found[2], 'text' => ''];
            } elseif ($this->sections === []) {
                $this->sections[] = ['level' => 1, 'title' => '', 'text' => ''];
            }
            $this->sections[count($this->sections) - 1]['text'] .= "{$line}\n";
        }
    }

    public function all(): string
    {
        return self::FIRST . $this->text;
    }

    /** What is about this word, or null when nothing is. */
    public function about(string $word): ?string
    {
        $word = (string) preg_replace('/\(\)$/', '', trim($word));
        if (preg_match('/^reference(?: (\w+))?$/i', $word, $found) === 1) {
            return self::reference(strtolower($found[1] ?? ''));
        }
        $signatures = implode('', array_map(static fn(string $line): string => "{$line}\n", self::signatures($word)));
        $signatures .= $signatures === '' ? '' : "\n";
        $part = in_array(strtolower($word), Lexer::MODULES, true) ? self::reference(strtolower($word)) . "\n" : '';

        return $this->sectionsAbout($word, $signatures, $part);
    }

    /**
     * @param string $signatures What comes before them.
     * @param string $part The names of a part of the library, when the word is one.
     */
    private function sectionsAbout(string $word, string $signatures, string $part = ''): ?string
    {
        // Its own heading, with all below it.
        foreach ($this->sections as $index => $section) {
            if ($section['level'] > 1 && self::place($section['title']) === self::place($word)) {
                return $signatures . $this->withAllBelow($index);
            }
        }
        $signatures .= $part;
        $found = $part !== '' ? $this->ofPart(strtolower($word)) : ($this->inIndex($word) ?: $this->withTitle($word) ?: $this->withName($word));
        if ($found !== [] && count($found) <= self::MOST) {
            return $signatures . implode('', array_map(fn(int $index): string => $this->sections[$index]['text'], $found));
        }

        return $found === [] ? null : "{$signatures}`{$word}` is in these sections:\n" . $this->commands($found);
    }

    /** What is said when nothing is about it. */
    public function nothing(string $word): string
    {
        $names = array_merge(...array_map(static fn(string $module): array => array_map(static fn(string $name): string => "{$module}.{$name}", Library::names($module)), Lexer::MODULES));
        $near = Program::nearest($word, [...$names, ...array_column($this->sections, 'title')]);

        return "The guide has nothing about `{$word}`." . ($near === null ? '' : " There is `{$near}`.") . " It has these sections:\n"
            . $this->commands(array_keys(array_filter($this->sections, static fn(array $section): bool => $section['level'] > 1)))
            . "pep guide reference\n";
    }

    /** @param string $module Empty for all. */
    public static function reference(string $module = ''): ?string
    {
        if ($module !== '' && !in_array($module, Lexer::MODULES, true)) {
            return null;
        }
        $text = '';
        $head = $module === '' ? '# Pep ' . Cli::VERSION . ": every name of the library\n\n" : '';
        foreach ($module === '' ? Lexer::MODULES : [$module] as $one) {
            $text .= $text === '' ? $head : "\n";
            $text .= isset(self::MADE[$one]) ? "# {$one}, made by the compiler\n" . implode("\n", self::MADE[$one]) . "\n" : '';
            foreach (Library::files($one) as $file) {
                $lines = self::linesOf($file, $one);
                $text .= $lines === [] ? '' : "# {$one}, in src/std/{$file}.pep\n" . implode("\n", $lines) . "\n";
            }
        }

        return $text;
    }

    /** What a package says about itself: its README.md, and a line for each `pub` of its files. With a word only what is about that. */
    public static function ofPackage(string $name, string $word): string
    {
        $project = new Project(getcwd() . '/pep.json');
        if ($project->folder === null) {
            throw new \RuntimeException('There is no `pep.json` in this folder or above it, so there are no packages.');
        }
        if (preg_match('/^' . Manifest::NAME . '$/D', $name) !== 1 || (!is_dir($project->folderOf($name)) && !isset($project->manifest(null)->packages[$name]))) {
            $names = array_keys($project->manifest(null)->packages);
            throw new \RuntimeException("There is no package `{$name}` here. " . ($names === [] ? 'The `pep.json` names none.' : 'The `pep.json` names ' . implode(', ', $names) . '.'));
        }
        $project->needInstalled($name);
        $parts = [];
        foreach ($project->files($name) as $file) {
            $path = ltrim("{$project->manifest($name)->folder}/{$file}.pep", '/');
            $lines = self::publicOf((string) file_get_contents("{$project->folderOf($name)}/{$path}"), basename($file));
            $lines === [] || $parts[$file] = "# @{$name}/{$file}, in packages/{$name}/{$path}\n" . implode("\n", $lines) . "\n";
        }
        $reference = implode("\n", $parts);
        $guide = new self(rtrim((string) @file_get_contents("{$project->folderOf($name)}/README.md")) . "\n", "pep guide @{$name}");
        $word = (string) preg_replace('/\(\)$/', '', trim($word));
        if ($word === '') {
            return "`pep guide @{$name} WORD` prints only what is about that, and `pep guide @{$name} reference` only the names it has for others, which are at the end of this too.\n\n{$guide->text}\n{$reference}";
        }
        if ($word === 'reference') {
            return $reference;
        }
        if (isset($parts[$word])) {
            return $parts[$word];
        }
        $isIt = '/^(?:(?:struct|enum|error|type|const) )?(?:\w+\.)?' . preg_quote($word, '/') . '\b(?!\.)/';
        $lines = preg_grep($isIt, explode("\n", $reference)) ?: preg_grep("{$isIt}i", explode("\n", $reference)) ?: [];
        $signatures = implode('', array_map(static fn(string $line): string => "{$line}\n", $lines));
        $text = $guide->sectionsAbout($word, $signatures . ($signatures === '' ? '' : "\n")) ?? $signatures;
        if ($text === '') {
            throw new \RuntimeException("The package `{$name}` says nothing about `{$word}`. It has these sections:\n"
                . $guide->commands(array_keys(array_filter($guide->sections, static fn(array $section): bool => $section['level'] > 1))) . "pep guide @{$name} reference");
        }

        return $text;
    }

    /**
     * What a file of a package has for others, with the names as a user of it writes them.
     *
     * @return list<string>
     */
    private static function publicOf(string $source, string $file): array
    {
        // The mark that some editors put before the first byte, which the compiler does not see either.
        $source = str_starts_with($source, "\xEF\xBB\xBF") ? substr($source, 3) : $source;
        $lines = self::declarations($source, '/^pub (fn|struct|error|enum|type|const) \w+/m');
        $types = array_filter(preg_replace('/^(?:(?:struct|error|enum|type) (\w+))?.*$/s', '$1', $lines));
        $text = '"(?:\\\\.|[^"\\\\])*"(*SKIP)(*FAIL)|';
        $own = '(?:' . implode('|', $types ?: ['(*FAIL)']) . ')(?![\w:])';

        return array_map(static fn(string $line): string => (string) match (1) {
            // What an enum can be may be called like a type, but is not after a `:`.
            preg_match('/^enum /', $line) => preg_replace(["/{$text}(?<=: |<){$own}/", '/^enum /'], ["{$file}.$0", "enum {$file}."], $line),
            preg_match('/^(?:struct|error|type) /', $line) => preg_replace("/{$text}(?<![\\w.]){$own}/", "{$file}.$0", $line),
            preg_match('/^const /', $line) => "const {$file}." . preg_replace("/{$text}(?<![\\w.]){$own}/", "{$file}.$0", substr($line, 6)),
            default => "{$file}." . preg_replace("/{$text}(?<![\\w.]){$own}/", "{$file}.$0", $line),
        }, $lines);
    }

    /** @return list<string> The line for each of these that is a name of the library, whatever its capitals. */
    private static function signatures(string $name): array
    {
        $module = strtolower(explode('.', $name)[0]);
        if (!str_contains($name, '.') || !in_array($module, Lexer::MODULES, true)) {
            return [];
        }

        $lines = explode("\n", (string) self::reference($module));
        // `http.header` and `http.Header` are two names.
        $isIt = '/^(?:\w+ )?' . preg_quote($name, '/') . '\b(?!\.)/';

        return array_values(preg_grep($isIt, $lines) ?: preg_grep("{$isIt}i", $lines) ?: []);
    }

    /**
     * What a file of the library has for others, as a user of it writes the names and types.
     *
     * @return list<string>
     */
    private static function linesOf(string $file, string $module): array
    {
        // Some fields are only in programs that name what they are for, and belong into the reference all the same.
        $source = str_replace(['// BODIES: ', '// OPEN: file:', '// STRICT: '], ["\n", "\nfile:", ''], (string) file_get_contents(__DIR__ . "/std/{$file}.pep"));

        return self::declarations($source, "/^(fn|struct|error|enum) {$module}\\.\\w+/m");
    }

    /**
     * @param string $pattern Finds where one starts, and what kind it is.
     * @return list<string> Each without its body, in one line.
     */
    private static function declarations(string $source, string $pattern): array
    {
        // Without what stands in comments, and to find the ends also without what stands in texts.
        $blank = static fn(array $found): string => (string) preg_replace('/[^\n]/', ' ', $found[0]);
        $source = (string) preg_replace_callback('~("""[\s\S]*?"""|"(?:\\\\.|[^"\\\\\n])*+"|\'(?:\\\\.|[^\'\\\\\n])*\')|//[^\n]*~', static fn(array $found): string => isset($found[1]) ? $found[0] : $blank($found), $source) . "\n";
        $plain = (string) preg_replace_callback('~"""[\s\S]*?"""|"(?:\\\\.|[^"\\\\\n])*+"|\'(?:\\\\.|[^\'\\\\\n])*\'~', static fn(array $found): string => str_repeat('x', strlen($found[0])), $source);
        preg_match_all($pattern, $plain, $found, PREG_OFFSET_CAPTURE);
        $lines = [];
        foreach ($found[0] as $index => [$start, $at]) {
            $kind = $found[1][$index][0];
            // A function up to its body, which is the first `{` outside of all parentheses, and all others up to the `}` of their first one.
            $depth = 0;
            $end = $at + strlen($start);
            while ($plain[$end] !== "\n" || $depth > 0 || in_array(substr(rtrim(substr($plain, $at, $end - $at)), -1), ['=', '|'], true)) {
                if ($kind === 'fn' && $depth === 0 && $plain[$end] === '{') {
                    break;
                }
                $depth += str_contains('({[', $plain[$end]) ? 1 : (str_contains(')}]', $plain[$end]) ? -1 : 0);
                $end++;
            }
            $text = (string) preg_replace(['/^pub /', '/([=|])\s*\n\s*/', '/\s*,?\s*\n\s*/', '/([{(\[]), /', '/, ([})\]])/', '/\{ ?(?=[^\s}])/', '/(?<=[^ {])\}$/'], ['', '$1 ', ', ', '$1', '$1', '{ ', ' }'], substr($source, $at, $end - $at));
            $lines[] = trim($kind === 'fn' ? substr($text, 3) : $text);
        }

        return $lines;
    }

    private static function place(string $title): string
    {
        return str_replace(' ', '-', (string) preg_replace('/[^a-z0-9 -]/', '', strtolower($title)));
    }

    /** A section and those below it. */
    private function withAllBelow(int $index): string
    {
        $text = $this->sections[$index]['text'];
        for ($next = $index + 1; ($this->sections[$next]['level'] ?? 0) > $this->sections[$index]['level']; $next++) {
            $text .= $this->sections[$next]['text'];
        }

        return $text;
    }

    /** @param list<int> $sections */
    private function commands(array $sections): string
    {
        return implode('', array_map(fn(int $index): string => "{$this->command} " . strtolower((string) preg_replace('/[^\w <>?-]/', '', $this->sections[$index]['title'])) . "\n", $sections));
    }

    /** @return list<string> The groups of the index: some sections, and what is in them. */
    private function groups(): array
    {
        $index = array_find($this->sections, static fn(array $section): bool => $section['title'] === 'Where to find what')['text'] ?? '';

        return preg_split('/; |\n/', $index) ?: [];
    }

    /** @return list<int> The sections that a group of the index leads to. */
    private function linked(string $group): array
    {
        preg_match_all('/\]\(#([^)]*)\)/', $group, $found);

        return array_keys(array_filter($this->sections, static fn(array $section): bool => in_array(self::place($section['title']), $found[1], true)));
    }

    /** @return list<int> Where the index sends who looks for this name. */
    private function inIndex(string $name): array
    {
        $quoted = preg_quote("`{$name}`", '/');
        foreach ($this->groups() as $group) {
            // The name of a link itself, as in [`mysql.Value`](#values-that-are-chosen).
            if (preg_match("/\\[[^\\]]*{$quoted}[^\\]]*\\]\\(#[^)]*\\)/i", $group, $link) === 1) {
                return $this->linked($link[0]);
            }
            if (preg_match("/{$quoted}/i", $group) !== 1) {
                continue;
            }
            $linked = $this->linked($group);
            $own = array_values(array_filter($linked, fn(int $index): bool => $this->names($index, $name)));
            if ($own !== []) {
                return $own;
            }
            // Only below one of them.
            $below = [];
            foreach ($linked as $index) {
                for ($next = $index + 1; ($this->sections[$next]['level'] ?? 0) > $this->sections[$index]['level']; $next++) {
                    $below = $this->names($next, $name) ? [...$below, $next] : $below;
                }
            }

            return $below ?: $linked;
        }

        return [];
    }

    /** Whether a section has this name in its text or in an example. */
    private function names(int $section, string $name): bool
    {
        return preg_match('/(?<![\w])' . preg_quote($name, '/') . '(?!\w)/i', $this->sections[$section]['text']) === 1;
    }

    /** @return list<int> Those with the word in their heading. */
    private function withTitle(string $word): array
    {
        return $word === '' ? [] : array_keys(array_filter($this->sections, static fn(array $section): bool => $section['level'] > 1 && preg_match('/\b' . preg_quote($word, '/') . '/i', $section['title']) === 1));
    }

    /** @return list<int> Those that write it as code. */
    private function withName(string $word): array
    {
        $quoted = preg_quote($word, '/');

        return $word === '' ? [] : array_keys(array_filter($this->sections, static fn(array $section): bool => $section['level'] > 1 && $section['title'] !== 'Where to find what' && preg_match("/`(?:[^`\\n]*\\W)?{$quoted}(?:\\W[^`\\n]*)?`/i", $section['text']) === 1));
    }

    /** @return list<int> The sections for the names of one part of the library. */
    private function ofPart(string $module): array
    {
        $all = array_merge(...array_map($this->linked(...), preg_grep("/`{$module}\\./", $this->groups()) ?: []));

        return array_values(array_unique($all));
    }
}
