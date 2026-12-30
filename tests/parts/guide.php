<?php

declare(strict_types=1);

// `pep guide` with a word, and the reference that it makes of the library.

use Pep\Compiler;
use Pep\Guide;
use Pep\Lexer;
use Pep\Library;

require __DIR__ . '/../support.php';

$pep = (string) realpath(__DIR__ . '/../../bin/pep');
$text = (string) file_get_contents(__DIR__ . '/../../docs/guide.md');
$guide = new Guide($text);
/** @return list<string> The headings in what is printed for a word. */
$headings = static function (string $word) use ($guide): array {
    preg_match_all('/^#{2,3} (.*)$/m', (string) preg_replace('/^```.*?^```$/ms', '', (string) $guide->about($word)), $found);

    return $found[1];
};

// All of it, with three lines that say how to get less.
[$output, $errors, $status] = execute([$pep, 'guide']);
same('all of the guide', [true, '', 0], [str_ends_with($output, "\n\n{$text}"), $errors, $status]);
same('starts with three lines', [3, true], [substr_count(substr($output, 0, -strlen($text)), "\n") - 1, str_starts_with($output, '`pep guide WORD` prints only')]);

foreach ([
    'mysql' => ['MySQL', 'A database that is not there', 'Connections', 'Many rows', 'Large results', 'Transactions', 'Statements in parts', 'Values that are chosen'],
    'http.readValues' => ['Forms and uploads'],
    'HTTP.readvalues()' => ['Forms and uploads'],
    'defer' => ['Cleaning up'],
    'cleaning-up' => ['Cleaning up'],
    'running it for real' => ['Running it for real'],
    'test.run' => ['Testing a command'],
    'http.Response' => ['A web server'],
    'mysql.Value' => ['Values that are chosen'],
    'upload' => ['Forms and uploads'],
    'systemd' => ['Running it for real'],
    '??' => ['Operators'],
] as $word => $expected) {
    same("the guide about {$word}", $expected, $headings($word));
}
same('a name comes with its signature', 'http.header(request: http.Request, name: string): string?', strtok((string) $guide->about('http.header'), "\n"));
same('and only with its own', false, str_contains((string) $guide->about('http.header'), 'http.headerOf('));
same('a word of many sections names them', true, str_contains((string) $guide->about('http'), "`http` is in these sections:\npep guide a web server\n") && str_contains((string) $guide->about('http'), 'http.text(body: string): http.Response'));

// Every heading and every name of the index leads somewhere, and so does all that it tells to type.
preg_match_all('/^#{2,3} (.*)$/m', (string) preg_replace('/^```.*?^```$/ms', '', $text), $found);
same('headings that lead nowhere', [], array_values(array_filter($found[1], static fn(string $title): bool => !in_array($title, $headings($title), true))));
$index = explode("\n## ", $text, 3)[1];
preg_match_all('/`([^`]+)`/', $index, $found);
same('names in the index that lead nowhere', [], array_values(array_filter($found[1], static fn(string $name): bool => ($about = $guide->about($name)) === null || stripos($about, $name) === false)));
preg_match_all('/^pep guide (.*)$/m', $guide->nothing('xyzzy') . $guide->about('http'), $found);
same('commands that lead nowhere', [], array_values(array_filter($found[1], static fn(string $word): bool => $guide->about($word) === null)));

[$output, $errors, $status] = execute([$pep, 'guide', 'http.redValues']);
same('nothing about it', ['', 'The guide has nothing about `http.redValues`. There is `http.readValues`. It has these sections:', 1], [$output, strtok($errors, "\n"), $status]);
same('and what there is', true, str_contains($errors, "pep guide forms and uploads\n") && str_ends_with($errors, "pep guide reference\n"));

// The reference: every name of the library, and each as it is to be written.
[$output, , $status] = execute([$pep, 'guide', 'reference']);
same('the reference', [$guide->about('reference'), 0], [$output, $status]);
// Which Pep it is: by the command, and at the head of the whole reference, so that a copy of it says what it is about.
[$version, , $versionStatus] = execute([$pep, '--version']);
same('the version', [1, 0], [preg_match('/^pep \d+\.\d+\.\d+(-dev)?\n$/D', $version), $versionStatus]);
same('the version, as a word', $version, execute([$pep, 'version'])[0]);
same('the reference says its version', true, str_starts_with($output, '# Pep ' . substr(trim($version), 4) . ": every name of the library\n\n# "));
same('the reference of one part has no such head', false, str_contains((string) $guide->about('reference mysql'), '# Pep '));
same('the reference of one part', true, str_contains($output, (string) $guide->about('reference mysql')) && str_starts_with((string) $guide->about('reference mysql'), "# mysql, made by the compiler\nmysql.query("));
same('what does not come back says so', ["program.exit(status: int): never", "program.wrongUse(problem: string, usage: string): never"], array_values(preg_grep('/^program\.(?:exit|wrongUse)\(/', explode("\n", $output))));
same('of no part', null, $guide->about('reference nothing'));
$lines = array_values(array_filter(explode("\n", $output), static fn(string $line): bool => $line !== '' && $line[0] !== '#'));
preg_match_all('/^(?:(?:struct|enum|error) )?(\w+\.\w+)/m', implode("\n", $lines), $found);
$names = array_merge(...array_map(static fn(string $module): array => array_map(static fn(string $name): string => "{$module}.{$name}", Library::names($module)), Lexer::MODULES));
// With seconds it gives another type, so it has a line for each form.
$names[] = 'async.wait';
sort($names);
sort($found[1]);
same('every name is in the reference once', $names, $found[1]);
same('nothing raw is in it', [], preg_grep('/@|\/\/ |FILES/', $lines));

/** Splits at the commas outside of all brackets. @return list<string> */
$split = static function (string $list): array {
    $parts = [''];
    $depth = 0;
    foreach (str_split($list) as $i => $byte) {
        $depth += str_contains('(<{[', $byte) ? 1 : (str_contains(')}]', $byte) || ($byte === '>' && ($list[$i - 1] ?? '') !== '-') ? -1 : 0);
        $byte === ',' && $depth === 0 ? $parts[] = '' : $parts[count($parts) - 1] .= $byte;
    }

    return array_values(array_filter(array_map(trim(...), $parts), static fn(string $part): bool => $part !== ''));
};
// Each function fits into a variable of the type that its line says, and each field into one of its type.
$source = '';
$count = 0;
foreach ($lines as $number => $line) {
    if (preg_match('/^(?:json\.(?:read|write)|mysql\.(?:query|one|run|each|Sql|use|raw)|\S+<T>|(?:struct|enum) \S+<T>)\b/', $line) === 1 || str_contains(strtok($line, '('), '<')) {
        // Made by the compiler for each type, no value for another reason, or with a `T`.
        continue;
    }
    if (preg_match('/^(\w+\.\w+)\((.*?)\)((?:: .*?)?)( fails .*)?$/', $line, $found) === 1) {
        // The last `)` of the parameters, as a type may have some too.
        $depth = 0;
        for ($end = strpos($line, '('); ; $end++) {
            $depth += $line[$end] === '(' ? 1 : ($line[$end] === ')' ? -1 : 0);
            if ($depth === 0) {
                break;
            }
        }
        $start = strpos($line, '(') + 1;
        $types = array_map(static fn(string $parameter): string => (string) preg_replace('/^\w+: (.*?)(?: = .*)?$/', '$1', $parameter), $split(substr($line, $start, $end - $start)));
        $source .= "let f{$number}: fn(" . implode(', ', $types) . ')' . substr($line, $end + 1) . " = {$found[1]}\n";
        $count++;
    } elseif (preg_match('/^struct (\S+) \{ (.*) \}$/', $line, $found) === 1) {
        foreach ($split($found[2]) as $i => $field) {
            [$name, $type] = explode(': ', (string) preg_replace('/ = .*$/', '', $field), 2);
            $source .= "fn g{$number}x{$i}(v: {$found[1]}) { let field: {$type} = v.{$name} }\n";
            $count++;
        }
    } elseif (preg_match('/^error (\S+)(?: \{ (.*) \})?$/', $line, $found) === 1) {
        $source .= "fn g{$number}() fails {$found[1]} { fail {$found[1]}" . (isset($found[2]) ? ' { ' . implode(', ', array_map(static fn(string $field): string => explode(':', $field)[0] . ': v' . $number . explode(':', $field)[0] . '()', $split($found[2]))) . ' }' : '') . " }\n";
        foreach (isset($found[2]) ? $split($found[2]) : [] as $field) {
            [$name, $type] = explode(': ', (string) preg_replace('/ = .*$/', '', $field), 2);
            $source .= "fn v{$number}{$name}(): {$type} { v{$number}{$name}() }\n";
        }
        $count++;
    }
}
same('the reference is how it is written', [[], true], [array_map(static fn(Pep\Problem $problem): string => explode("\n", $source)[$problem->position->line - 1] . "\n{$problem->getMessage()}", (new Compiler($source, 'test.pep'))->check()), $count > 90 ?: $count]);

// The first JSON in an example is in single quotes, as nobody who copies it gets a `{` wrong there.
preg_match_all('/^```pep.*?^```$/ms', $text, $found);
$first = array_find($found[0], static fn(string $example): bool => preg_match('/[\'"]\\\\?\{[^\n]*:[^\n]*\}/', $example) === 1);
same('JSON in single quotes', 1, preg_match('/^[^\n]*\'\{"\w+": [^\n]*\}\'/m', (string) $first));
