<?php

declare(strict_types=1);

namespace Pep;

use Pep\Ast\Node;

/** The standard library: Pep files in src/std that come with the compiler. A program gets those that it names. */
final class Library
{
    /** What a part needs from others. `hash` is only for them. */
    private const array NEEDS = ['mysql' => ['json', 'hash'], 'crypto' => ['hash']];

    /** What the compiler makes itself: see Checker and Runtime. */
    private const array MADE = ['json' => ['read', 'write'], 'math' => ['pi', 'e'], 'mysql' => ['query', 'one', 'run']];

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
