<?php

declare(strict_types=1);

namespace Pep;

use Pep\Ast\Expression;
use Pep\Ast\Name;
use Pep\Ast\Node;

/** The standard library: Pep files in src/std that come with the compiler. A program gets those that it names. */
final class Library
{
    /** What a part needs from others. `hash` is only for them. */
    private const array NEEDS = ['mysql' => ['json', 'hash'], 'crypto' => ['hash']];

    /** What the compiler makes itself: see Checker and Runtime. */
    private const array MADE = ['json' => ['read', 'write'], 'math' => ['pi', 'e'], 'mysql' => ['query', 'one', 'run']];

    /**
     * What only gives something, so that a line with nothing but a call of it is a mistake. The two about
     * passwords are not here: a login takes as long for a name that is not there when it calls one for nothing.
     */
    public const array ONLY_GIVE = [
        'crypto.random', 'crypto.same', 'crypto.sha256', 'crypto.sign', 'crypto.token', 'file.exists', 'file.isFolder', 'file.isLink',
        'http.cookie', 'http.fields', 'http.header', 'http.json', 'http.makeHead', 'http.redirect', 'http.redirectWith', 'http.setCookie', 'http.static', 'http.text', 'http.uploads', 'http.values',
        'json.write', 'program.args', 'program.env', 'time.date', 'time.from', 'time.iso', 'time.milliseconds', 'time.now', 'time.read', 'time.text',
    ];

    /** @var array<string, list<string>> */
    private static array $names = [];

    /** @return list<string> What can stand after `file.` and so on. */
    public static function names(string $module): array
    {
        if (!isset(self::$names[$module])) {
            // `math` has only values, which the lexer knows.
            $source = $module === 'math' ? '' : (string) file_get_contents(__DIR__ . "/std/{$module}.pep");
            preg_match_all("/^(?:fn|struct|error|enum) {$module}\.(\w+)/m", $source, $found);
            self::$names[$module] = [...self::MADE[$module] ?? [], ...$found[1]];
        }

        return self::$names[$module];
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
        foreach ($tokens as $token) {
            if ($token->kind === TokenKind::Name && str_contains($token->text, '.')) {
                $modules[strstr($token->text, '.', true)] = true;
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
