<?php

declare(strict_types=1);

// Pep once wrote `var x = 1` for what is now `let mut x = 1`. This turns the one into the other,
// in .pep files and in the Pep examples of Markdown, those that start with ```pep.
//
// php -n tools/let-mut.php <file or folder>...
//
// It reads the tokens of a program, so a `var` in a text, in a comment or in another word stays, and so does every
// other byte. It prints the files that it changed. Running it again changes nothing. In a folder it leaves out what
// is hidden and the packages of a project, which `pep update` replaces.

use Pep\Lexer;
use Pep\Project;
use Pep\TokenKind;

require __DIR__ . '/../src/autoload.php';

/**
 * @param int $before How many lines of the file are above it.
 * @return array{string, int, list<string>} The program, how many it had, and what was not read: a line and why.
 */
function converted(string $source, int $before = 0): array
{
    // As the runtime, whose names may start with `@`. All that any program can have is read the same way.
    $lexer = new Lexer($source, true);
    $tokens = $lexer->tokens();
    $places = [];
    foreach ($tokens as $index => $token) {
        // Not that of `{ var: 1 }`, which never was a variable.
        if ($token->kind === TokenKind::Keyword && $token->text === 'var' && in_array($tokens[$index + 1]->kind, [TokenKind::Name, TokenKind::Keyword], true)) {
            $places[] = [$token->position->line, $token->position->column];
        }
    }
    $lines = explode("\n", $source);
    // From the end, so that the columns before stay right.
    foreach (array_reverse($places) as [$line, $column]) {
        // The mark that some editors put before the first byte is not counted, and a column is a character: one byte and
        // those that go on with it.
        $at = $line === 1 && str_starts_with($source, "\xEF\xBB\xBF") ? 3 : 0;
        while ($column > 1) {
            $at++;
            $column -= (int) ((ord($lines[$line - 1][$at]) & 0xC0) !== 0x80);
        }
        $lines[$line - 1] = substr_replace($lines[$line - 1], 'let mut', $at, strlen('var'));
    }
    // Only told about when there is still one, which may stand in what was not read.
    $unread = preg_match('/\bvar\b/', implode("\n", $lines)) !== 1 ? [] : array_map(static fn($problem): string => $before + $problem->position->line . ": {$problem->getMessage()}", $lexer->problems);

    return [implode("\n", $lines), count($places), $unread];
}

/** @return array{string, int, list<string>} */
function convertedMarkdown(string $text): array
{
    $result = $block = [];
    $count = 0;
    $unread = [];
    // The line that a block of code started with: its marks, and whether Pep is in it.
    $marks = null;
    $isPep = false;
    $finish = static function (int $before) use (&$result, &$block, &$count, &$unread): void {
        [$source, $some, $not] = converted(implode("\n", $block), $before);
        array_push($result, ...($block === [] ? [] : explode("\n", $source)));
        [$block, $count, $unread] = [[], $count + $some, [...$unread, ...$not]];
    };
    $lines = explode("\n", $text);
    foreach ($lines as $number => $line) {
        if ($marks === null) {
            // Some editors put a mark before the first byte of a file.
            if (preg_match('/^\s*(`{3,}|~{3,})\s*([^\s`]*)/', $number === 0 && str_starts_with($line, "\xEF\xBB\xBF") ? substr($line, 3) : $line, $found) === 1) {
                [$marks, $isPep] = [$found[1], $found[2] === 'pep'];
            }
        } elseif (preg_match('/^\s*(' . $marks[0] . '{' . strlen($marks) . ',})\s*$/', $line) === 1) {
            $finish($number - count($block));
            $marks = null;
        } elseif ($isPep) {
            $block[] = $line;
            continue;
        }
        $result[] = $line;
    }
    // One that is never closed goes on to the end.
    $finish(count($lines) - count($block));

    return [implode("\n", $result), $count, $unread];
}

/** @return list<string> */
function filesIn(string $folder): array
{
    $files = [];
    foreach (scandir($folder) ?: [] as $name) {
        $path = rtrim($folder, '/') . "/{$name}";
        if ($name[0] === '.' || is_link($path) || ($name === Project::PACKAGES && is_file(dirname($path) . '/pep.json'))) {
            continue;
        }
        if (is_dir($path)) {
            array_push($files, ...filesIn($path));
        } elseif (preg_match('/\.(?:pep|md)$/D', $name) === 1) {
            $files[] = $path;
        }
    }

    return $files;
}

$paths = array_slice($argv, 1);
if ($paths === []) {
    fwrite(STDERR, "php -n tools/let-mut.php <file or folder>...\n");
    exit(2);
}
$status = 0;
foreach ($paths as $path) {
    foreach (is_dir($path) ? filesIn($path) : [$path] as $file) {
        $isOurs = preg_match('/\.(?:pep|md)$/D', $file) === 1;
        $text = $isOurs ? @file_get_contents($file) : false;
        if ($text === false) {
            fwrite(STDERR, $isOurs ? "Cannot read {$file}.\n" : "{$file} is neither a .pep nor a .md file.\n");
            $status = 1;
            continue;
        }
        [$new, $count, $unread] = str_ends_with($file, '.md') ? convertedMarkdown($text) : converted($text);
        foreach ($unread as $why) {
            // The compiler does not read on after such a mistake either.
            fwrite(STDERR, "{$file}:{$why} What comes after it was not read, so look there yourself.\n");
        }
        if ($new === $text) {
            continue;
        }
        if (@file_put_contents($file, $new) !== strlen($new)) {
            fwrite(STDERR, "Cannot write {$file}.\n");
            $status = 1;
            continue;
        }
        echo "{$file}: {$count}\n";
    }
}
exit($status);
