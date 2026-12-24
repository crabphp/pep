<?php

declare(strict_types=1);

namespace Ceb;

use Ceb\Ast\Node;

/** The standard library: Ceb files in src/std that come with the compiler. A program gets those that it names. */
final class Library
{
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
        $statements = [];
        foreach (array_keys($modules) as $module) {
            $file = "{$module}.ceb";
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
