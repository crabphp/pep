<?php

declare(strict_types=1);

namespace Pep;

use Pep\Ast\Expression;
use Pep\Ast\Name;
use Pep\Ast\Node;

/** The standard library: Pep files in src/std that come with the compiler. A program gets those that it names. */
final class Library
{
    /** What a part needs from others. Those that are not in Lexer::MODULES are only for them. */
    private const array NEEDS = ['mysql' => ['json', 'hash'], 'crypto' => ['hash'], 'client' => ['tls', 'certificate', 'keys', 'cipher', 'hash']];

    /** A part in two files, as most programs with a server ask nobody else anything: names in the second one bring it along. */
    private const array SECOND = ['http' => 'client', 'json' => 'fields', 'mysql' => 'values'];

    /** What the compiler makes itself: see Checker and Runtime. */
    private const array MADE = ['json' => ['read', 'write'], 'math' => ['pi', 'e'], 'mysql' => ['query', 'one', 'run']];

    /** Parts without a file: all in them is a value that the lexer knows. */
    private const array ONLY_VALUES = ['math'];

    /**
     * What only gives something, so that a line with nothing but a call of it is a mistake. The two about
     * passwords are not here: a login takes as long for a name that is not there when it calls one for nothing.
     */
    public const array ONLY_GIVE = [
        'crypto.random', 'crypto.same', 'crypto.sha256', 'crypto.sign', 'crypto.token', 'file.exists', 'file.isFolder', 'file.isLink',
        'http.allValues', 'http.asked', 'http.client', 'http.cookie', 'http.fields', 'http.header', 'http.headerOf', 'http.isOk', 'http.json', 'http.makeHead', 'http.redirect', 'http.redirectWith', 'http.setCookie', 'http.static', 'http.text', 'http.uploads', 'http.values',
        'json.changed', 'json.isThere', 'json.valueOf', 'json.write', 'program.args', 'program.env', 'shared.count', 'shared.text', 'time.date', 'time.from', 'time.iso', 'time.microseconds', 'time.milliseconds', 'time.now', 'time.read', 'time.text',
    ];

    /** @var array<string, list<string>> */
    private static array $names = [];

    /** @return list<string> What can stand after `file.` and so on. */
    public static function names(string $module): array
    {
        if (!isset(self::$names[$module])) {
            $names = in_array($module, self::ONLY_VALUES, true) ? [] : self::namesIn($module, $module);
            $second = isset(self::SECOND[$module]) ? self::namesIn(self::SECOND[$module], $module) : [];
            self::$names[$module] = [...self::MADE[$module] ?? [], ...$names, ...$second];
        }

        return self::$names[$module];
    }

    /** @return list<string> */
    private static function namesIn(string $file, string $module): array
    {
        preg_match_all("/^(?:fn|struct|error|enum) {$module}\.(\w+)/m", (string) file_get_contents(__DIR__ . "/std/{$file}.pep"), $found);

        return $found[1];
    }

    /** `file.read(...)` below a `let file` is about that variable. Who meant the library has to hear why it is not. */
    public static function refuseHidden(Expression $object, string $name): void
    {
        if (!$object instanceof Name || !in_array($object->name, [...Lexer::MODULES, 'int'], true)) {
            return;
        }
        if (in_array($name, $object->name === 'int' ? ['max', 'min'] : self::names($object->name), true)) {
            throw new Problem($object->position, "`{$object->name}` is your variable here, so `{$object->name}.{$name}` is not that of Pep. Give the variable another name.", 'let other = ...');
        }
    }

    /**
     * @param list<Token> $tokens Of the program.
     * @param bool $tests Whether its tests are to run.
     * @return list<Node> The structs, errors and functions of the parts it uses.
     */
    public static function load(array $tokens, bool $tests): array
    {
        $modules = $tests ? ['test' => true] : [];
        $names = [];
        foreach ($tokens as $token) {
            if ($token->kind === TokenKind::Name && str_contains($token->text, '.')) {
                [$module, $name] = explode('.', $token->text, 2);
                // `math.pi(1)` is a mistake, which the checker says.
                if (!in_array($module, self::ONLY_VALUES, true)) {
                    $modules[$module] = true;
                }
                $names[$module][] = $name;
            }
        }
        foreach (self::SECOND as $module => $second) {
            if (array_intersect($names[$module] ?? [], isset($names[$module]) ? self::namesIn($second, $module) : []) !== []) {
                $modules[$second] = true;
            }
        }
        foreach (array_keys($modules) as $module) {
            $modules += array_fill_keys(self::NEEDS[$module] ?? [], true);
        }
        $statements = [];
        foreach (array_keys($modules) as $module) {
            $file = "{$module}.pep";
            $lexer = new Lexer((string) file_get_contents(__DIR__ . "/std/{$file}"), true, $file);
            $parser = new Parser($lexer->tokens());
            array_push($statements, ...$parser->script()->statements);
            foreach ([...$lexer->problems, ...$parser->problems] as $problem) {
                throw new \LogicException("{$file}:{$problem->position->line}: {$problem->getMessage()}");
            }
        }

        return $statements;
    }
}
