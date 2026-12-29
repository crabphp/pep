<?php

declare(strict_types=1);

// Gives the compiler programs that are damaged at random, and the library texts that are:
//
//     php tests/broken.php [seed] [how many programs] [compiler|library]
//     php tests/broken.php <seed> <number> show     prints the damaged program with that number
//
// The compiler has to end soon, with a program or with mistakes that have a place. What still compiles
// runs in three modes of memory: it may stop with a mistake, but never crash, leave memory behind or print
// something else in another mode. What the library makes of a text is compared with PHP.

use Pep\Compiler;
use Pep\Problem;

ini_set('memory_limit', '1G');
ini_set('pcre.jit', '0');
require __DIR__ . '/../src/autoload.php';

const SECONDS = 10;
/** What is written down in tests/found already, and only counted here: the name of the file, and what the mistake looks like. */
const KNOWN = [];
const MEGABYTES = 400;

/** Damages the programs of the repository. The same seed and number always give the same program. */
final class Damage
{
    private const array WORDS = [
        'let', 'let mut', 'mut', 'var', 'fn', 'struct', 'enum', 'match', 'assert', 'none', 'fail', 'fails', 'catch', 'return', 'if', 'else', 'while', 'for', 'in', 'break',
        'continue', 'true', 'false', 'error', 'test', '_', 'int', 'bool', 'string', 'list', 'map', 'float', '{', '}', '(', ')', '[', ']', '<', '>', ',', ':',
        '.', '..', '->', '?', '??', '|', '||', '&&', '=', '==', '!=', '+=', '-=', '*=', '/=', '%=', '+', '-', '*', '/', '%', '!', "\n", '"', '"{', '}"',
        '0', '1', '-1', '9223372036854775807', '9223372036854775808', '99999999999999999999999999', '""', '[]', 'print', '.len', '.push', '.pop()', '.get(0)',
        '.keys()', '.values()', '.has', '.remove', '.sorted()', '.join(",")', '.split("")', '.trim()', '.toInt()', '?? return', '?? {', '?? break', '?? continue',
        'json.write', 'json.read', 'json.Invalid', 'http.Request', 'http.text', 'time.now()', 'time.Date', 'file.read', 'mysql.query', 'mysql.run', 'crypto.token()',
        'program.args()', 'list<int>', 'map<string, int>', 'map<int, string>', 'string?', 'int??', 'E.A', 'S { }', '@load', '@', '$', ';', '#', "'", '\\', '//', "\t", "\r",
        'use', 'use "shop/users"', 'pub', 'as', 'users.', '&', '|', '^', '~', '<<', '>>', '<<=', '&=', '0xff', '0b1', '0x', '1_000', '1.5', '1e308', '1e999', '0.0', '1.', 'int.max', 'int.min', 'math.pi', 'inf', 'nan',
        '.toFloat()', '.toString(16)', '.format(2)', '.pow(63)', '.abs()', '.sqrt()', '.round()', '.slice(-1)', '.slice(1, 0)', '.indexOf("")', '.chars()', '.bytes()', '.fromBytes()', '.fromHex()', '.repeat(3)', '.padLeft(5, "")',
        '.byteAt(0)', '.insert(0, 1)', '.remove(0)', '.clear()', '.reversed()', '.unique()', '.merged([])', '.sum()', '.min()', '.first()', '.last()', '.contains(1)', 'http.serve', 'http.Settings { }', 'http.uploads', 'http.static',
        'defer', 'defer {', 'defer { }', 'time.sleep(0.0)', 'program.run("true")', 'program.line()', 'file.open("/dev/null")', 'file.line', 'json.valid("[]")', 'test.run()',
        'type', 'type T =', 'type T = fn(T): int', 'fails NotFound', 'assert f() fails', 'program.exit(1)', '?? program.exit(0)', '{ name }', 'program.warn("")', 'file.isFolder("")', 'http.redirect("")', '"{"a"}"', '{3}', '"""', 'const', 'const n =', 'const n = n + 1', "const s = '{a}'\n", 'pub const', 'static', "'''", "\"\"\"\n", "\n\"\"\"", "'''\n", "\n'''", "\"\"\"\n  a{b}\n  \"\"\"", "''", "'a{b}'", "'\\", "\\'", '\\x41',
    ];

    /** @var array<string, string> */
    private array $sources = [];

    public function __construct(private readonly int $seed)
    {
        foreach (['examples', 'examples/shop', 'examples/shop/*', 'tests', 'tests/found', 'bench', 'bench/*'] as $directory) {
            foreach (glob(__DIR__ . "/../{$directory}/*.pep") ?: [] as $file) {
                $this->sources[substr($file, strlen(__DIR__ . '/../'))] = (string) file_get_contents($file);
            }
        }
        preg_match_all('/^```pep[^\n]*\n(.*?)^```/ms', (string) file_get_contents(__DIR__ . '/../docs/guide.md'), $found);
        foreach ($found[1] as $number => $source) {
            // Twice, as they are small and say much.
            $this->sources["guide {$number}"] = $this->sources["guide again {$number}"] = $source;
        }
        // Nothing here may use a fixed port or a fixed place on the disk.
        $this->sources = str_replace(['127.0.0.1:8080', '/tmp/pep-guide.txt'], ['127.0.0.1:0', 'pep-guide.txt'], $this->sources);
    }

    /** Where the program stands, so that it finds the files that it uses. */
    public static function place(string $what, string $directory): string
    {
        return str_starts_with($what, 'examples/shop/') ? __DIR__ . '/../' . dirname(explode(',', $what)[0]) . '/test.pep' : "{$directory}/test.pep";
    }

    /** @return array{string, string} What was done to which program, and the result. */
    public function make(int $number): array
    {
        mt_srand($this->seed * 1_000_003 + $number);
        $name = array_rand($this->sources);
        $source = $this->sources[$name];
        if (mt_rand(0, 19) === 0) {
            return $this->extreme();
        }
        $done = [$name];
        for ($i = [1, 1, 1, 2, 3, 6][mt_rand(0, 5)]; $i > 0; $i--) {
            [$what, $source] = match (mt_rand(0, 7)) {
                0 => $this->bytes($source),
                1, 2, 3 => $this->tokens($source),
                default => $this->mild($source),
            };
            $done[] = $what;
        }

        return [implode(', ', $done), $source];
    }

    private function bytes(string $source): array
    {
        $at = mt_rand(0, max(0, strlen($source) - 1));

        return match (mt_rand(0, 5)) {
            0 => ["cut at byte {$at}", substr($source, 0, $at)],
            1 => ['bytes away', substr_replace($source, '', $at, mt_rand(1, 40))],
            2 => ['another byte', substr_replace($source, chr(mt_rand(0, 127)), $at, 1)],
            3 => ['a byte more', substr_replace($source, chr(mt_rand(0, 127)), $at, 0)],
            4 => mt_rand(0, 3) === 0 ? ['no UTF-8', substr_replace($source, chr(mt_rand(128, 255)), $at, 0)] : ['a character', substr_replace($source, ["\u{e9}", "\u{1F980}", "\u{feff}", "\u{2028}", "\0", "\u{a0}"][mt_rand(0, 5)], $at, 0)],
            5 => ['bytes twice', substr_replace($source, substr($source, $at, $many = mt_rand(1, 200)), $at + $many, 0)],
        };
    }

    private function tokens(string $source): array
    {
        $tokens = $this->split($source);
        // Blanks do not count, or most damage would do nothing.
        $places = array_keys(array_filter($tokens, static fn(string $token): bool => trim($token, ' ') !== ''));
        if ($places === []) {
            return ['nothing left', $source];
        }
        $pick = static fn(): int => $places[array_rand($places)];
        $at = $pick();
        switch (mt_rand(0, 7)) {
            case 0:
                $what = "without `{$tokens[$at]}`";
                $tokens[$at] = '';
                break;
            case 1:
                $what = "`{$tokens[$at]}` twice";
                $tokens[$at] .= ' ' . $tokens[$at];
                break;
            case 2:
                $other = $pick();
                $what = "`{$tokens[$at]}` and `{$tokens[$other]}` swapped";
                [$tokens[$at], $tokens[$other]] = [$tokens[$other], $tokens[$at]];
                break;
            case 3:
            case 4:
                $word = self::WORDS[array_rand(self::WORDS)];
                $what = "`{$word}` for `{$tokens[$at]}`";
                $tokens[$at] = $word;
                break;
            case 5:
                $word = self::WORDS[array_rand(self::WORDS)];
                $what = "`{$word}` before `{$tokens[$at]}`";
                $tokens[$at] = " {$word} {$tokens[$at]}";
                break;
            case 6:
                // A word of the same program, which has a better chance to mean something.
                $other = $tokens[$pick()];
                $what = "`{$other}` for `{$tokens[$at]}`";
                $tokens[$at] = $other;
                break;
            default:
                // A piece of any program in the middle of this one.
                $more = $this->split($this->sources[array_rand($this->sources)]);
                $from = mt_rand(0, count($more) - 1);
                $piece = implode('', array_slice($more, $from, mt_rand(2, 30)));
                $what = 'a piece of another';
                $tokens[$at] .= $piece;
        }

        return [$what, implode('', $tokens)];
    }

    /** What may well compile again, but means something else: one of a kind for another, or lines moved. */
    private function mild(string $source): array
    {
        if (mt_rand(0, 4) === 0) {
            $lines = explode("\n", $source);
            [$from, $to] = [array_rand($lines), array_rand($lines)];
            $line = $lines[$from];
            if (mt_rand(0, 1)) {
                unset($lines[$from]);
            }
            array_splice($lines, $to, 0, [$line]);
            return ['a line somewhere else', implode("\n", $lines)];
        }
        $tokens = $this->split($source);
        $kinds = [];
        foreach ($tokens as $place => $token) {
            $kind = match (true) {
                preg_match('/^[0-9]/', $token) === 1 => 'number',
                in_array($token, ['+', '-', '*', '/', '%'], true) => 'sum',
                in_array($token, ['==', '!=', '<', '<=', '>', '>=', '&&', '||'], true) => 'question',
                in_array($token, ['+=', '-=', '*=', '/=', '%=', '='], true) => 'change',
                in_array($token, ['break', 'continue', 'return'], true) => 'leave',
                in_array($token, ['true', 'false'], true) => 'bool',
                $token[0] === '"' || $token[0] === "'" => 'text',
                in_array($token, self::WORDS, true) => null,
                preg_match('/^[a-z]/', $token) === 1 => 'name',
                preg_match('/^[A-Z]/', $token) === 1 => 'type',
                default => null,
            };
            if ($kind !== null) {
                $kinds[$kind][] = $place;
            }
        }
        if ($kinds === []) {
            return ['nothing to change', $source];
        }
        $kind = array_rand($kinds);
        $at = $kinds[$kind][array_rand($kinds[$kind])];
        $other = $tokens[$kinds[$kind][array_rand($kinds[$kind])]];
        $new = match (true) {
            $kind === 'number' && mt_rand(0, 1) === 1 => ['0', '1', '2', '-1', '7', '100', '9223372036854775807'][mt_rand(0, 6)],
            $kind === 'sum' => ['+', '-', '*', '/', '%'][mt_rand(0, 4)],
            $kind === 'question' => ['==', '!=', '<', '<=', '>', '>=', '&&', '||'][mt_rand(0, 7)],
            $kind === 'change' => ['+=', '-=', '*=', '/=', '%=', '='][mt_rand(0, 5)],
            $kind === 'leave' => ['break', 'continue', 'return'][mt_rand(0, 2)],
            $kind === 'bool' => $tokens[$at] === 'true' ? 'false' : 'true',
            $kind === 'text' && mt_rand(0, 1) === 1 => ['""', '"a"', "\"\u{e9}\"", '"{(1)}"', "''", "'{a}\\'\\'", "\"\"\"\n  { (1) }\n\n  \"\"\"", "'''\n{a}\n'''"][mt_rand(0, 7)],
            default => $other,
        };
        $what = "`{$new}` for the {$kind} `{$tokens[$at]}`";
        $tokens[$at] = $new;

        return [$what, implode('', $tokens)];
    }

    /** @return list<string> */
    private function split(string $source): array
    {
        preg_match_all('/"""\n(?:[^\\\\{]|\\\\.)*?\n[ \t]*"""|\'\'\'\n.*?\n[ \t]*\'\'\'|[A-Za-z_][A-Za-z0-9_]*|[0-9]+|[ \t]+|"(?:[^"\\\\\n{]|\\\\.)*"|\'(?:[^\'\\\\\n]|\\\\.)*\'|\.\.|->|\?\?|&&|\|\||[=!<>+\-*\/%]=|./s', $source, $found);

        return $found[0];
    }

    /** Very deep, very long or very many. */
    private function extreme(): array
    {
        $n = [50, 150, 199, 201, 1_000, 20_000][mt_rand(0, 5)];
        $many = min($n, 3_000);
        $cases = [
            'open brackets' => 'print(' . str_repeat('(', $n) . '1' . str_repeat(')', $n) . ')',
            'only open brackets' => str_repeat('(', $n),
            'open lists' => 'let x = ' . str_repeat('[', $n) . '1' . str_repeat(']', $n),
            'only open lists' => 'let x = ' . str_repeat('[', $n),
            'minuses' => 'print(' . str_repeat('- ', $n) . '1)',
            'nots' => 'print(' . str_repeat('!', $n) . 'true)',
            'blocks' => str_repeat("if true {\n", $n) . "print(1)\n" . str_repeat("}\n", $n),
            'only open blocks' => str_repeat("while true {\n", $n),
            'only closed blocks' => str_repeat("}\n", $n),
            'types' => 'let x: ' . str_repeat('list<', $n) . 'int' . str_repeat('>', $n) . ' = []',
            'maps' => 'let x: ' . str_repeat('map<string, ', $n) . 'int' . str_repeat('>', $n) . ' = []',
            'missing' => 'let x: int' . str_repeat('?', $n) . ' = none',
            'texts in texts' => 'print(' . str_repeat('"{(', $n) . '1' . str_repeat(')}"', $n) . ')',
            'only open texts' => 'print(' . str_repeat('"{(', $n),
            'a long sum' => 'print(1' . str_repeat(' + 1', $n) . ')',
            'a long sum of texts' => 'print("a"' . str_repeat(' + "b"', $many) . ')',
            'a long line' => 'let x = "' . str_repeat('long ', $n * 10) . '"' . "\nprint(x.len)",
            'a long name' => 'let ' . str_repeat('x', $n * 10) . " = 1\nprint(" . str_repeat('x', $n * 10) . ')',
            'a long number' => 'print(' . str_repeat('9', $n) . ')',
            'a long list' => 'let x = [' . implode(', ', range(1, $n)) . "]\nprint(x[" . ($n - 1) . '])',
            'a long list of texts' => 'let x = [' . implode(', ', array_map(static fn(int $i): string => "\"t{(\"{$i}\")}\"", range(1, $many))) . "]\nprint(x[" . ($many - 1) . '])',
            'a long map' => 'let x = [' . implode(', ', array_map(static fn(int $i): string => "\"k{$i}\": {$i}", range(1, $many))) . "]\nprint(x.len)",
            'many variables' => implode("\n", array_map(static fn(int $i): string => "let mut v{$i} = {$i}", range(1, $many))) . "\nprint(v1" . implode('', array_map(static fn(int $i): string => " + v{$i}", range(2, min(150, $many)))) . ')',
            'many functions' => implode("\n", array_map(static fn(int $i): string => "fn f{$i}(n: int): int { if n == 0 { 0 } else { f" . ($i % $many + 1) . '(n - 1) + 1 } }', range(1, $many))) . "\nprint(f1(500))",
            'many fields' => 'struct S { ' . implode(', ', array_map(static fn(int $i): string => "f{$i}: string = \"d{$i}\"", range(1, $many))) . " }\nlet mut s = S { }\ns.f{$many} = \"new\"\nlet t = s\nprint(t.f{$many} + json.write(t).len.text())",
            'many fields in JSON' => 'struct S { ' . implode(', ', array_map(static fn(int $i): string => "f{$i}: string = \"d{$i}\"", range(1, min(500, $many)))) . " }\nlet s: S = json.read(\"\\{\\}\")?\nprint(json.write(s).len)",
            'many variants' => 'enum E { ' . implode(', ', array_map(static fn(int $i): string => "V{$i}", range(1, $many))) . " }\nlet e = E.V{$many}\nprint(e)\nprint(match e { V1 -> 1, _ -> 2 })",
            'many arms' => "fn f(n: int): string { match n { " . implode(', ', array_map(static fn(int $i): string => "{$i} -> \"a{$i}\"", range(1, $many))) . ", _ -> \"\" } }\nprint(f({$many}))",
            'many parameters' => 'fn f(' . implode(', ', array_map(static fn(int $i): string => "p{$i}: int", range(1, $many))) . "): int { p1 + p{$many} }\nprint(f(" . implode(', ', range(1, $many)) . '))',
            'many else' => 'let n = 7' . "\nif n == 0 { print(0) }" . implode('', array_map(static fn(int $i): string => " else if n == {$i} { print({$i}) }", range(1, $many))),
            'many ors' => 'print(false' . str_repeat(' || false', $n) . ')',
            'many missing' => "let a: int? = none\nprint(a" . str_repeat(' ?? a', $n) . ' ?? 5)',
            'a struct in itself' => "struct A { b: B? = none }\nstruct B { a: A }\nlet mut x = A { }\nfor i in 0..{$many} { x = A { b: B { a: x } } }\nprint(json.write(A { }).len)",
            'calls in calls' => "fn f(n: int): int { n + 1 }\nprint(" . str_repeat('f(', $n) . '0' . str_repeat(')', $n) . ')',
            'fields of fields' => 'print(x' . str_repeat('.y', $n) . ')',
            'calls on calls' => 'print("a"' . str_repeat('.trim()', $n) . ')',
            'items of items' => "let x = [1]\nprint(x" . str_repeat('[0]', $n) . ')',
            'nothing' => '',
            'only new lines' => str_repeat("\n", $n),
            'only quotes' => str_repeat('"', $n),
            'many constants' => implode("\n", array_map(static fn(int $i): string => "const c{$i} = " . ($i === $many ? '1' : 'c' . ($i + 1) . ' + 1'), range(1, $many))) . "\nprint(c1)",
            'constants in a circle' => implode("\n", array_map(static fn(int $i): string => "const c{$i} = c" . ($i % $many + 1), range(1, $many))) . "\nprint(c1)",
            'a constant that doubles' => "const c0 = '{a}'\n" . implode("\n", array_map(static fn(int $i): string => "const c{$i} = \"{c" . ($i - 1) . '}{c' . ($i - 1) . '}"', range(1, $many))) . "\nprint(c{$many}.len)",
            'a constant in many places' => "const c = '" . str_repeat('long ', $many) . "'\nprint(\"" . str_repeat('{c}', $many) . '".len)',
            'only small quotes' => str_repeat("'", $n),
            'a long raw text' => "let x = '" . str_repeat("{\\'\\\\\\d", $n) . "'\nprint(x.len)",
            'a text of many lines' => "let x = \"\"\"\n" . str_repeat("    { (1) } line\n", $n) . "    \"\"\"\nprint(x.len)",
            'a raw text of many lines' => "let x = '''\n" . str_repeat("\t{ }\n", $n) . "\t'''\nprint(x.len)",
            'texts of many lines in texts' => 'print(' . str_repeat("\"\"\"\n{ (", $many) . '1' . str_repeat(")}\n\"\"\"", $many) . ')',
            'only open texts of many lines' => str_repeat("\"\"\"\na{ (", $many),
            'raw texts in texts' => 'print("' . str_repeat("{('{')}", $many) . '")',
            'only a comment' => '//' . str_repeat('/', $n),
        ];
        $name = array_rand($cases);

        return ["{$name}, {$n}", $cases[$name]];
    }
}

/** Runs a program that may do anything, and gives [what it printed, what it said, status or minus signal, or a word]. */
function attempt(string $file, string $directory, string $input = '', ?string $place = null, int $seconds = 1, int $most = 20_000_000): array
{
    $files = ["{$directory}/out", "{$directory}/err", "{$directory}/in"];
    file_put_contents($files[2], $input);
    $process = proc_open([$file], [['file', $files[2], 'r'], ['file', $files[0], 'w'], ['file', $files[1], 'w']], $pipes, $place ?? $directory, []);
    $start = hrtime(true);
    $wait = 200;
    while (($now = proc_get_status($process))['running']) {
        $pages = (int) (explode(' ', (string) @file_get_contents("/proc/{$now['pid']}/statm"))[1] ?? 0);
        clearstatcache();
        // One that never ends, or eats all there is, is no mistake of Pep.
        $end = match (true) {
            hrtime(true) - $start > $seconds * 1_000_000_000 => 'time',
            $pages > MEGABYTES * 256 => 'memory',
            (int) @filesize($files[0]) > $most => 'output',
            default => null,
        };
        if ($end !== null) {
            proc_terminate($process, SIGKILL);
            proc_close($process);
            return ['', '', $end];
        }
        usleep($wait);
        $wait = min(5_000, $wait * 2);
    }
    proc_close($process);

    return [(string) file_get_contents($files[0]), (string) file_get_contents($files[1]), $now['signaled'] ? -$now['termsig'] : $now['exitcode']];
}

/** What is wrong with how the compiler takes this, or null. */
function judge(string $source, string $place, string $directory, array &$counts): ?string
{
    $lines = substr_count($source, "\n") + 1;
    $compiler = new Compiler($source, $place);
    $problems = $compiler->check();
    if ($problems !== []) {
        $counts['refused']++;
        foreach ($problems as $problem) {
            if (!$problem instanceof Problem || $problem->getMessage() === '' || $problem->position->line < 1 || ($problem->position->file === null && $problem->position->line > $lines) || $problem->position->column < 1) {
                return 'a mistake without a right place: ' . $problem->position->line . ':' . $problem->position->column . ' ' . $problem->getMessage();
            }
            json_encode([$problem->getMessage(), $problem->write], JSON_THROW_ON_ERROR);
        }
        return null;
    }
    $counts['compiled']++;
    if (str_contains($source, 'test "') && !is_string((new Compiler($source, $place, tests: true))->compile())) {
        return 'the script is fine, and its tests are not';
    }
    // A server would only wait, and the others need a database.
    $canRun = preg_match('/http\.serve|mysql\.|program\.exit/', $source) !== 1 && !(str_contains($source, 'file.') && preg_match('~"\.?\.?/~', $source) === 1);
    $results = [];
    foreach (['normal' => [0, false], 'junk and reuse' => [2, false], 'junk, copy all' => [2, true]] as $mode => [$checking, $copyAll]) {
        // Copying everything for each item of a long list takes hours; that is for the small ones.
        if ($copyAll && preg_match('/\d{5}/', $source) === 1) {
            continue;
        }
        $program = $compiler->with($checking, $copyAll)->compile();
        if (!is_string($program)) {
            return "check finds nothing, and compile does: {$program[0]->getMessage()}";
        }
        if (!$canRun) {
            return null;
        }
        $file = "{$directory}/program";
        @unlink($file);
        file_put_contents($file, $program);
        chmod($file, 0o700);
        @unlink("{$directory}/pep-guide.txt");
        [$output, $errors, $status] = attempt($file, $directory);
        $counts['run']++;
        if (is_string($status)) {
            $counts["stopped by {$status}"] = ($counts["stopped by {$status}"] ?? 0) + 1;
            return null;
        }
        if ($status < 0) {
            return "{$mode}: ended by signal " . -$status . " after \"" . substr($output, -100) . '"';
        }
        // An example of the guide can end with program.wrongUse, which is 2 and says how to use it.
        if ($status > 1 && !($status === 2 && str_starts_with($errors, 'Usage:'))) {
            return "{$mode}: ended with status {$status}: " . substr($errors, 0, 300);
        }
        if ($status === 1) {
            $counts['ended with a mistake']++;
            if (preg_match('/^(\S+\.pep:\d+:\d+  .+|\S.*)\n/', $errors) !== 1) {
                return "{$mode}: ended with status 1 and says: " . var_export(substr($errors, 0, 300), true);
            }
        } elseif ($status === 2) {
            // It left by program.wrongUse: what it says is for who called it, and it reports no memory.
        } elseif ($checking !== 0) {
            // A program without memory reports nothing.
            if ($errors !== '' && preg_match('/(?:^|\n)0 \d+\n$/', $errors) !== 1) {
                return "{$mode}: left memory behind: " . substr($errors, -200);
            }
            $errors = '';
        }
        $results[$mode] = [$output, $status === 1 ? strtok($errors, "\n") : '', $status];
    }
    // The time and random numbers may differ, all else may not.
    if (preg_match('/time\.|crypto\./', $source) !== 1) {
        foreach ($results as $mode => $result) {
            if ($result !== $results['normal']) {
                return "{$mode} differs from normal: " . substr(var_export($result, true), 0, 400) . ' and ' . substr(var_export($results['normal'], true), 0, 400);
            }
        }
    }

    return null;
}

$seed = (int) ($argv[1] ?? random_int(1, 1_000_000));
$count = (int) ($argv[2] ?? 2_000);
$only = $argv[3] ?? null;
if ($only === 'show') {
    [$what, $source] = (new Damage($seed))->make($count);
    fwrite(STDERR, "// {$what}\n");
    exit($source);
}
if ($only === 'work') {
    // One process of the many: from this number on, saying what it is at, so that the other one knows when it dies.
    set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
        // What was silenced on purpose stays silent.
        if ((error_reporting() & $level) === 0) {
            return false;
        }
        throw new ErrorException($message, 0, $level, $file, $line);
    });
    [, , , , $from, $directory] = $argv;
    $damage = new Damage($seed);
    $counts = ['refused' => 0, 'compiled' => 0, 'run' => 0, 'ended with a mistake' => 0];
    for ($number = (int) $from; $number < $count; $number++) {
        [$what, $source] = $damage->make($number);
        echo json_encode(['at' => $number, 'what' => substr($what, 0, 300)], JSON_INVALID_UTF8_SUBSTITUTE), "\n";
        memory_reset_peak_usage();
        $start = hrtime(true);
        try {
            $wrong = judge($source, Damage::place($what, $directory), $directory, $counts);
        } catch (Throwable $error) {
            $wrong = $error::class . ': ' . substr($error->getMessage(), 0, 300) . ' at ' . basename($error->getFile()) . ":{$error->getLine()}";
        }
        foreach (KNOWN as $known => $pattern) {
            if ($wrong !== null && preg_match($pattern, $wrong) === 1) {
                $counts["with found/{$known}"] = ($counts["with found/{$known}"] ?? 0) + 1;
                $wrong = null;
            }
        }
        $all = ['took' => (hrtime(true) - $start) / 1e9, 'memory' => memory_get_peak_usage() >> 20, 'counts' => $counts];
        echo json_encode($wrong === null ? $all : ['wrong' => $wrong] + $all, JSON_INVALID_UTF8_SUBSTITUTE), "\n";
        gc_collect_cycles();
    }
    exit("\"end\"\n");
}

$directory = '/dev/shm/peptest-stability-broken-' . bin2hex(random_bytes(6));
mkdir("{$directory}/shop", 0o700, true);
// What the examples of the guide use.
preg_match('/^```pep shop\/users\.pep\n(.*?)^```/ms', (string) file_get_contents(__DIR__ . '/../docs/guide.md'), $found);
file_put_contents("{$directory}/shop/users.pep", $found[1]);
register_shutdown_function(static function () use ($directory): void {
    exec('rm -rf ' . escapeshellarg($directory));
});
echo "seed {$seed}\n";
$failed = 0;

if ($only === null || $only === 'compiler') {
    $total = [];
    $slowest = $largest = [0, ''];
    $next = 0;
    // Seconds of a processor that a process has used.
    $worked = static function ($process): float {
        $all = explode(' ', (string) preg_replace('/^.*\) /s', '', (string) @file_get_contents('/proc/' . proc_get_status($process)['pid'] . '/stat')));
        return ((int) ($all[11] ?? 0) + (int) ($all[12] ?? 0)) / 100;
    };
    while ($next < $count) {
        $process = proc_open([PHP_BINARY, '-n', __FILE__, (string) $seed, (string) $count, 'work', (string) $next, $directory], [1 => ['pipe', 'w'], 2 => ['file', "{$directory}/died", 'w']], $pipes);
        stream_set_blocking($pipes[1], false);
        $rest = '';
        $at = ['at' => $next, 'what' => 'the start'];
        $since = microtime(true);
        $before = 0;
        $counts = [];
        $isOver = $isLate = false;
        while (!$isOver && !$isLate) {
            $read = [$pipes[1]];
            $none = [];
            stream_select($read, $none, $none, 1);
            $rest .= $more = (string) stream_get_contents($pipes[1]);
            while (($end = strpos($rest, "\n")) !== false) {
                $line = json_decode(substr($rest, 0, $end), true);
                $rest = substr($rest, $end + 1);
                if ($line === 'end') {
                    $isOver = true;
                    $next = $count;
                } elseif (isset($line['at'])) {
                    $at = $line;
                    $since = microtime(true);
                    $before = $worked($process);
                } elseif (isset($line['took'])) {
                    $next = $at['at'] + 1;
                    $counts = $line['counts'];
                    $slowest = max($slowest, [$line['took'], "{$at['at']}, {$at['what']}"]);
                    $largest = max($largest, [$line['memory'], "{$at['at']}, {$at['what']}"]);
                    if (isset($line['wrong'])) {
                        $failed++;
                        echo "FAILED program {$at['at']} ({$at['what']})\n  {$line['wrong']}\n";
                    }
                }
            }
            $isOver = $isOver || ($more === '' && feof($pipes[1]));
            // What it worked, and not what it waited: this machine may be busy with something else.
            $isLate = !$isOver && ($worked($process) - $before > SECONDS || microtime(true) - $since > 300);
        }
        if ($next < $count) {
            $failed++;
            echo "FAILED program {$at['at']} ({$at['what']})\n  ", $isLate ? 'the compiler does not end' : 'the compiler died: ' . substr((string) file_get_contents("{$directory}/died"), 0, 500), "\n";
            $next = $at['at'] + 1;
            proc_terminate($process, SIGKILL);
        }
        proc_close($process);
        foreach ($counts as $what => $number) {
            $total[$what] = ($total[$what] ?? 0) + $number;
        }
    }
    echo "{$count} damaged programs: ", implode(', ', array_map(static fn(string $what, int $number): string => "{$number} {$what}", array_keys($total), $total)), "\n";
    printf("the slowest took %.1f s (%s), the largest %d MB (%s)\n", $slowest[0], strtr(substr($slowest[1], 0, 100), "\n", ' '), $largest[0], strtr(substr($largest[1], 0, 100), "\n", ' '));
}

if ($only === null || $only === 'library') {
    require __DIR__ . '/broken-library.php';
    $failed += library($seed, $count, $directory);
}
echo $failed === 0 ? 'nothing broke' : "{$failed} times something broke", " (seed {$seed})\n";
exit($failed === 0 ? 0 : 1);
