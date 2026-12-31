<?php

declare(strict_types=1);

namespace Pep;

use Pep\Ast\Block;
use Pep\Ast\ConstantDeclaration;
use Pep\Ast\Declaration;
use Pep\Ast\EnumDeclaration;
use Pep\Ast\FunctionDeclaration;
use Pep\Ast\Node;
use Pep\Ast\StructDeclaration;
use Pep\Ast\Test;
use Pep\Ast\TypeDeclaration;
use Pep\Ast\TypeName;

/**
 * The files of a program, as one tree.
 *
 * Two files may both have a `User`. In a program of more than one file, what
 * stands in file 2 is `2.User` from here on, with a byte before it that no
 * source has in a name, and `users.User` in another file is turned into that as
 * well. Only messages turn it back: see inWordsOf().
 */
final class Program
{
    /** What every name of a program with more than one file starts with, so that messages can find them. */
    private const string MARK = "\x01";

    /** How many names of a file a message lists at most, and one more when that is the last. */
    private const int SHOWN = 5;

    /** @var list<Problem> */
    public array $problems = [];

    /** @var list<SourceFile> The one that is started first. */
    private array $files = [];

    /** @var array<string, int> The number of each file, by where it really is. */
    private array $numbers = [];

    /** @var array<string, int> And by its path in messages. */
    private array $shown = [];

    /** @var array<string, array{list<Token>, list<Problem>}> What every file that was read is made of, for the next program of this process. */
    private static array $read = [];

    private readonly Project $project;

    /** Only the experimental package requests the compiler-owned bridge. */
    public private(set) ?string $sqlite = null;

    /** @param string $path Of the file that is started. It does not have to be there. */
    public function __construct(string $source, string $path, private readonly Target $target)
    {
        $this->project = new Project($path);
        $this->add($source, $path, null, $this->project->package);
        // It grows while it goes on.
        for ($number = 0; $number < count($this->files); $number++) {
            $this->takeUses($this->files[$number]);
        }
    }

    /** @var array<string, string> What is in the files that the program takes along, by their full paths. */
    private array $embedded = [];

    /** The most that one file which a program takes along can have: 16 MB. */
    private const int EMBEDDED = 16777216;

    /**
     * What is in a file that `file.embedded` names, from the folder of the file that says so. It cannot leave the project, and one of a
     * package not that package.
     */
    public function embedded(Position $position, string $path): string
    {
        $file = $this->at($position);
        $example = 'file.embedded("page.html")';
        if ($file === null) {
            throw new Problem($position, '`file.embedded` is for the files of a program.', $example);
        }
        if ($path === '' || $path[0] === '/' || str_contains($path, "\0")) {
            throw new Problem($position, '`file.embedded` takes the path of a file from the folder of this one, such as `page.html` or `../pages/page.html`' . ($path === '' ? '.' : ", and not `{$path}`."), $example);
        }
        $from = dirname(realpath($file->path) ?: $file->path);
        $full = realpath("{$from}/{$path}");
        if ($full === false || !is_file($full)) {
            throw new Problem($position, "There is no file `{$path}` in {$from}. `file.embedded` reads it when the program is built, from the folder of the file that names it.");
        }
        $top = $this->project->top($file->package) ?? $this->project->folder ?? dirname(realpath($this->files[0]->path) ?: $this->files[0]->path);
        $top = realpath($top) ?: $top;
        if (!str_starts_with($full, rtrim($top, '/') . '/')) {
            throw new Problem($position, "`{$path}` is outside of " . ($file->package === null ? 'the project' : "the package `{$file->package}`") . ", which is in {$top}. A program takes along only files from in there.");
        }
        if (!isset($this->embedded[$full])) {
            $size = filesize($full);
            if ($size > self::EMBEDDED) {
                throw new Problem($position, "`{$path}` has {$size} bytes, and a file that a program takes along can have 16 MB. Read a larger one with `file.read` when the program runs.");
            }
            $text = @file_get_contents($full);
            if ($text === false) {
                throw new Problem($position, "`{$path}` cannot be read. Does this user have the right to?");
            }
            $this->embedded[$full] = $text;
        }

        return $this->embedded[$full];
    }

    /** @return list<string> */
    public function paths(): array
    {
        return array_column($this->files, 'path');
    }

    /** @return list<Token> Of all files. */
    public function tokens(): array
    {
        return count($this->files) === 1 ? $this->files[0]->tokens : array_merge(...array_column($this->files, 'tokens'));
    }

    /** What all files declare, and then the script. Null when something is wrong. */
    public function script(): ?Block
    {
        if ($this->problems !== []) {
            return null;
        }
        $isOne = count($this->files) === 1;
        if (!$isOne) {
            array_walk($this->files, static fn(SourceFile $file) => $file->look());
        }
        $statements = [];
        foreach ($this->files as $file) {
            $own = [];
            foreach ($isOne ? [] : $file->declared as $name => $declared) {
                // Nobody can declare a `print`, which the checker says.
                $own[$name] = $name === 'print' ? $name : self::MARK . "{$file->number}.{$name}";
            }
            $wrong = new \SplObjectStorage();
            $parser = new Parser($isOne ? $file->tokens : $this->joined($file, $wrong), $own, $file->uses, fn(string $name): ?string => $this->project->offered("/{$name}/{$name}", $file->package));
            $script = $parser->script();
            foreach ($wrong as $token) {
                // It is about a variable, or stands in what the parser could not read.
                isset($parser->ofVariables[$token]) || $this->problems[] = $wrong[$token];
            }
            array_push($this->problems, ...$parser->problems);
            if ($parser->problems === []) {
                $this->refuseCode($file, $script);
                $this->refusePrivate($file, $parser->public);
            }
            $statements[] = $script->statements;
        }
        $this->problems = $this->inOrder(Problem::told($this->problems));
        // The script comes last, after all that it uses.
        $statements[] = array_shift($statements);

        return $this->problems === [] ? new Block(new Position(1, 1), array_merge(...$statements)) : null;
    }

    /**
     * @param list<Problem> $problems
     * @return list<Problem> By file and by place, in the words of the file each is in.
     */
    public function inOrder(array $problems): array
    {
        if (count($this->files) === 1) {
            return $problems;
        }
        $problems = array_map(fn(Problem $problem): Problem => new Problem(
            $problem->position,
            $this->inWordsOf($problem->position, $problem->getMessage()),
            $problem->write === null ? null : $this->inWordsOf($problem->position, $problem->write),
            $problem->isFollowUp,
        ), $problems);
        usort($problems, fn(Problem $a, Problem $b): int =>
            [$this->at($a->position)?->number, $a->position->line, $a->position->column] <=> [$this->at($b->position)?->number, $b->position->line, $b->position->column]);

        return $problems;
    }

    /** `2.User` as it is called in the file of this position: `User`, `users.User`, or what comes after its `as`. */
    public function inWordsOf(Position $position, string $text): string
    {
        return $position->isLibrary ? $text : $this->inWordsOfFile($this->numberAt($position), $text);
    }

    /** The number of the file that this position is in, for inWordsOfFile(). */
    public function numberAt(Position $position): int
    {
        return $this->at($position)->number ?? 0;
    }

    public function inWordsOfFile(int $number, string $text): string
    {
        if (count($this->files) === 1) {
            return $text;
        }
        $file = $this->files[$number];

        return (string) preg_replace_callback('/' . self::MARK . '(\d+)\.(\w+)/', function (array $found) use ($file): string {
            $number = (int) $found[1];
            // One that comes along in the type of something else has no name here.
            $of = array_search($number, $file->uses, true) ?: basename($this->files[$number]->path, '.pep');

            return $number === $file->number ? $found[2] : "{$of}.{$found[2]}";
        }, $text);
    }

    /** What something that is declared in the file of this position is called in all of the program. */
    public function own(string $name, Position $position): string
    {
        $file = $this->at($position);

        return $file === null || count($this->files) === 1 ? $name : self::MARK . "{$file->number}.{$name}";
    }

    /** The path of the file that has this name at this place, if one has. */
    public function fileCalled(string $name, Position $position): ?string
    {
        $number = $this->at($position)->uses[$name] ?? null;

        return $number === null ? null : $this->files[$number]->path;
    }

    /** The path of that file, if it also gives something with this name to others. */
    public function fileWith(string $file, string $name, Position $position): ?string
    {
        $number = $this->at($position)->uses[$file] ?? null;

        return $number !== null && ($this->files[$number]->declared[$name][1] ?? false) ? $this->files[$number]->path : null;
    }

    /** `users.find` for a `find` that is not in this file, but in one that it uses. */
    public function elsewhere(string $name, Position $position): ?string
    {
        foreach ($this->at($position)->uses ?? [] as $file => $number) {
            if ($this->files[$number]->declared[$name][1] ?? false) {
                return "{$file}.{$name}";
            }
        }

        return null;
    }

    /** @return list<string> What a function with this name would be called in all of the program: one of this file, and those of files that it uses. */
    public function functionsCalled(string $name, Position $position): array
    {
        $file = $this->at($position);
        if ($file === null || count($this->files) === 1) {
            return [$name];
        }
        $numbers = [$file->number, ...array_values(array_filter($file->uses, fn(int $number): bool => $this->files[$number]->declared[$name][1] ?? false))];

        return array_map(static fn(int $number): string => self::MARK . "{$number}.{$name}", $numbers);
    }

    /** What to write at the top, when there is such a file. */
    public function fileToUse(string $name, Position $position): ?string
    {
        $file = $this->at($position);

        return $file !== null && !isset($file->uses[$name]) && is_file(Uses::path($file->path, $name)) ? "use \"{$name}\"" : null;
    }

    private function at(Position $position): ?SourceFile
    {
        return $position->isLibrary ? null : $this->files[$position->file === null ? 0 : $this->shown[$position->file]];
    }

    private function add(string $source, string $path, ?string $shown, ?string $package): int
    {
        [$tokens, $problems] = self::$read["{$shown}\n{$source}"] ??= self::read($source, $shown);
        if ($package === 'sqlite' && basename($path) === 'sqlite.pep' && str_starts_with($source, '// Pep SQLite ABI ')) {
            // The whole line. What version 2 calls is still there, and 3 needs what came with it: see std/sqliteBridge.pep.
            if (!in_array(strtok($source, "\n"), ['// Pep SQLite ABI 2', '// Pep SQLite ABI 3'], true)) {
                throw new \RuntimeException('This version of the package `sqlite` needs another version of Pep: it says `' . substr((string) strtok($source, "\n"), 3) . '`, and this compiler has `Pep SQLite ABI 3`. Take the version of the package that goes with it.');
            }
            // What is wrong with it is said at `pep check` already, not first by the build.
            $this->sqlite = $this->target->sqlite($this->project->top($package) . '/native');
        }
        $number = count($this->files);
        $this->files[] = new SourceFile($number, $path, $tokens, $package);
        $this->numbers[realpath($path) ?: $path] = $number;
        $this->shown[$path] = $number;
        array_push($this->problems, ...$problems);

        return $number;
    }

    /** @return array{list<Token>, list<Problem>} */
    private static function read(string $source, ?string $shown): array
    {
        $lexer = new Lexer($source, file: $shown);

        return [$lexer->tokens(), $lexer->problems];
    }

    /** Reads the lines with `use`, takes them away, and adds the files they name. */
    private function takeUses(SourceFile $file): void
    {
        $tokens = $file->tokens;
        $start = $index = 0;
        while ($tokens !== []) {
            while ($tokens[$index]->kind === TokenKind::Newline) {
                $index++;
            }
            if (
                $tokens[$index]->kind !== TokenKind::Name || $tokens[$index]->text !== 'use'
                || !in_array($tokens[$index + 1]->kind, [TokenKind::Quote, TokenKind::Name, TokenKind::Keyword], true)
            ) {
                break;
            }
            $start = ++$index;
            while (!in_array($tokens[$index]->kind, [TokenKind::Newline, TokenKind::End], true)) {
                $index++;
            }
            try {
                [$name, $target, $source, $number, $package] = Uses::read($file, array_slice($tokens, $start, $index - $start), $this->numbers, $this->files[0]->path, $this->project);
                $file->uses[$name] = $number ?? $this->add($source, $target, $target, $package);
            } catch (Problem $problem) {
                $this->problems[] = $problem;
            }
        }
        if ($start > 0) {
            $file->tokens = array_slice($tokens, $index);
        }
    }

    /**
     * `users.find` becomes one name, as names of the standard library are from the start.
     * Where a variable has the name of the file, the parser takes it apart again.
     *
     * @param \SplObjectStorage<Token, Problem> $wrong Gets those that the other file does not have, or not for all.
     * @return list<Token>
     */
    private function joined(SourceFile $file, \SplObjectStorage $wrong): array
    {
        $tokens = [];
        $count = count($file->tokens);
        for ($index = 0; $index < $count; $index++) {
            $token = $file->tokens[$index];
            $number = $token->kind === TokenKind::Name ? $file->uses[$token->text] ?? null : null;
            $name = $file->tokens[$index + 2] ?? null;
            if (
                $number === null || $file->tokens[$index + 1]->kind !== TokenKind::Dot || $name?->kind !== TokenKind::Name
                || ($index > 0 && $file->tokens[$index - 1]->kind === TokenKind::Dot)
            ) {
                $tokens[] = $token;
                continue;
            }
            $problem = $this->notPublic($this->files[$number], $token->text, $name->text, $token->position);
            // One with a capital is wrong where it is declared, and would only be taken for a type here.
            $isConstant = ($this->files[$number]->declared[$name->text][0] ?? '') === 'const';
            $tokens[] = $both = new Token(TokenKind::Name, self::MARK . "{$number}." . ($isConstant ? Parser::small($name->text) : $name->text), $token->position, "{$token->text}.{$name->text}");
            if ($problem !== null) {
                $wrong[$both] = $problem;
            }
            $index += 2;
        }

        return $tokens;
    }

    /** @param string $file What the file is called where the name stands. */
    private function notPublic(SourceFile $of, string $file, string $name, Position $position): ?Problem
    {
        [$kind, $isPublic, $place] = $of->declared[$name] ?? [null, false, null];
        if ($isPublic) {
            return null;
        }
        if ($kind !== null) {
            return new Problem($position, "`{$name}` is private to its file. Put `pub` before it in {$of->path}, line {$place->line}.", "pub {$kind} {$name}");
        }
        $names = array_keys($of->public());
        $near = self::nearest($name, $names);
        if ($near !== null) {
            $names = [$near, ...array_diff($names, [$near])];
        }
        $more = count($names) - self::SHOWN;
        $shown = implode(', ', array_map(static fn(string $name): string => "`{$name}`", array_slice($names, 0, $more > 1 ? self::SHOWN : null)));

        return new Problem(
            $position,
            "There is no `{$name}` in {$of->path}. " . ($names === [] ? 'Nothing in it is `pub`.' : "It has {$shown}" . ($more > 1 ? " and {$more} more." : '.')),
            $near === null ? null : "{$file}.{$near}",
        );
    }

    /**
     * The name that was likely meant: with other capitals, or with a letter or a few that are wrong, missing or too many.
     * Else one that it starts with, as `serve` for `serveWith`.
     *
     * @param list<string> $names
     */
    public static function nearest(string $wanted, array $names): ?string
    {
        // One wrong in three letters.
        $near = null;
        $least = [max(1, intdiv(strlen($wanted), 3)) + 1, 0];
        foreach (strlen($wanted) > 1 ? $names : [] as $name) {
            [$a, $b] = [strtolower($wanted), strtolower($name)];
            // Two letters in the wrong order are one mistake. Of `Gone` and `gone` it is the one with the same capitals.
            $distance = [count_chars($a) === count_chars($b) ? min(1, levenshtein($a, $b)) : levenshtein($a, $b), levenshtein($wanted, $name)];
            if ($distance < $least) {
                [$near, $least] = [$name, $distance];
            }
        }
        if ($near === null) {
            $starts = array_filter($names, static fn(string $name): bool => strlen($name) > 2 && preg_match('~^' . preg_quote($name, '~') . '[A-Z0-9_]~', $wanted) === 1);
            usort($starts, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        }

        return $near ?? $starts[0] ?? null;
    }

    /** Only the file that is started runs code, and only when no other uses it. */
    private function refuseCode(SourceFile $file, Block $script): void
    {
        $user = array_find($this->files, static fn(SourceFile $other): bool => in_array($file->number, $other->uses, true));
        $code = array_find($script->statements, static fn(Node $node): bool =>
            !$node instanceof FunctionDeclaration && !$node instanceof StructDeclaration && !$node instanceof EnumDeclaration && !$node instanceof TypeDeclaration && !$node instanceof ConstantDeclaration && !$node instanceof Test);
        if ($user !== null && $code !== null) {
            $constant = $code instanceof Declaration ? Constants::written($code) : null;
            $this->problems[] = $constant === null
                ? new Problem($code->position, "{$user->path} uses this file, so it cannot run code of its own. Put this in a function.", 'pub fn start() {')
                : new Problem($code->position, "{$user->path} uses this file, so it cannot run code of its own. A value that never changes is a `const`.", $constant);
        }
    }

    /**
     * Who may use a function has to be able to name what it takes and gives.
     *
     * @param list<Node> $public
     */
    private function refusePrivate(SourceFile $file, array $public): void
    {
        if ($public === []) {
            return;
        }
        if ($file->declared === []) {
            $file->look();
        }
        foreach ($public as $node) {
            /** @var list<array{Position, string}> $names */
            $names = [];
            $types = match (true) {
                $node instanceof FunctionDeclaration => [...array_column($node->parameters, 'type'), ...array_filter([$node->result])],
                $node instanceof StructDeclaration => array_column($node->fields, 2),
                $node instanceof TypeDeclaration => [$node->type],
                $node instanceof ConstantDeclaration => array_filter([$node->type]),
                $node instanceof EnumDeclaration => array_column(array_merge(...array_column($node->variants, 2)), 2),
                default => [],
            };
            while ($types !== []) {
                /** @var TypeName $type */
                $type = array_shift($types);
                $names[] = [$type->position, $type->name];
                array_unshift($types, ...$type->of, ...array_filter([$type->result]));
                array_push($names, ...$type->fails);
            }
            array_push($names, ...($node instanceof FunctionDeclaration ? $node->fails : []), ...($node instanceof TypeDeclaration ? array_slice($node->errors, 1) : []));
            foreach ($names as [$position, $name]) {
                $own = self::MARK . "{$file->number}.";
                $name = str_starts_with($name, $own) ? substr($name, strlen($own)) : $name;
                [$kind, $isPublic] = $file->declared[$name] ?? [null, true];
                if (!$isPublic && $kind !== 'fn' && $kind !== 'const') {
                    $this->problems[] = new Problem($position, "`{$name}` is private to this file, and `{$node->name}` is `pub`. What a `pub` names has to be `pub` as well.", "pub {$kind} {$name}");
                }
            }
        }
    }
}
