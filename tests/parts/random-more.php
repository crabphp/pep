<?php

declare(strict_types=1);

// Random programs with types of their own, against PHP. random-memory.php goes deep into a few fixed types; here
// every program makes its own structs, enums, errors and functions, and does what an application does: lists of
// structs with lists in them, maps that grow and shrink, JSON there and back, failures that cross several calls
// while something is half built, `match` in loops, and recursion.

require __DIR__ . '/../support.php';

// Off while a value that waits for such a place is left behind: tests/found/06-left-behind-after-a-missing-place.pep.
// `PEP_TEST_ALL=1 php tests/parts/random-more.php <seed> 0 1` has it on.
define('LEAVES_WITHOUT_PLACE', getenv('PEP_TEST_ALL') === '1');

/**
 * Writes the same program twice. In PHP a struct is an array by name, an enum a list that starts with the number
 * of its variant, and a value that may be missing is null. The keys of a map of texts get a `_` before them, or
 * PHP would make numbers of some.
 *
 * Expressions change nothing, so that only statements have an order. What is changed is stored in this order: the
 * keys, the new value, what a missing one starts from, and then the change.
 */
final class RandomMore
{
    private int $names = 0;

    /** @var array<string, array<string, array{string, ?string, ?string}>> The type of each field, and its default in both languages. */
    private array $structs = [];

    /** @var array<string, list<array{string, array<string, string>}>> */
    private array $enums = [];

    /** @var array<string, list<string>> Enums without data, and the text of each variant. */
    private array $plain = [];

    /** @var array<string, array<string, string>> */
    private array $errors = [];

    /** @var list<array{string, list<string>, string, list<string>}> Name, parameters, result and what it fails with. */
    private array $functions = [];

    /** @var array<string, true> The types that have their functions `show` and, in PHP, `json`. */
    private array $shown = [];

    private string $pep = '';
    private string $php = '';

    /** @var list<string> What the function that is being written can fail with. */
    private array $fails = [];

    /** The result of the function that is being written, or null in the script. */
    private ?string $result = null;

    private int $loops = 0;

    /** How many values may still be made of others here. */
    private int $left = 0;

    /** @return array{string, string} */
    public function make(): array
    {
        $this->plain['Q0'] = ['Q0A', 'low', 'Q0C'];
        $this->pep .= "enum Q0 { Q0A, Q0B = \"low\", Q0C }\n";
        for ($i = 0; $i < 4; $i++) {
            $this->declare($i);
        }
        for ($i = 0; $i < 6; $i++) {
            $this->function($i);
        }
        $this->result = null;
        $this->fails = [];
        $this->left = 700;
        [$pep, $php] = $this->block([], 3, 12);

        return [$this->pep . $pep, $this->php . $php];
    }

    // Types

    private function type(int $depth, bool $isJson = false): string
    {
        $structs = array_filter(array_keys($this->structs), fn(string $name): bool => !$isJson || $this->isJson($name));
        $kind = mt_rand(0, $depth > 0 ? 13 : 4);

        return match (true) {
            $kind < 2 => 'string',
            $kind === 2 => 'int',
            $kind === 3 => ['bool', 'Q0'][mt_rand(0, 1)],
            $kind === 4 || $kind === 5 => $structs === [] ? 'string' : $structs[array_rand($structs)],
            $kind === 6 => $isJson || $this->enums === [] ? 'int' : array_rand($this->enums),
            $kind < 10 => 'list<' . $this->type($depth - 1, $isJson) . '>',
            $kind < 12 => 'map<' . ['string', 'string', 'int'][mt_rand(0, 2)] . ', ' . rtrim($this->type($depth - 1, $isJson), '?') . '>',
            default => rtrim($this->type($depth - 1, $isJson), '?') . '?',
        };
    }

    private function isJson(string $type): bool
    {
        if (isset($this->enums[$type])) {
            return false;
        }
        if (isset($this->structs[$type])) {
            foreach ($this->structs[$type] as [$field]) {
                if ($field !== "list<{$type}>" && !$this->isJson($field)) {
                    return false;
                }
            }
            return true;
        }
        $inner = self::inner($type);

        return $inner === null || $this->isJson($inner);
    }

    /** What is in a list or a map, or may be missing. */
    private static function inner(string $type): ?string
    {
        return match (true) {
            str_ends_with($type, '?') => substr($type, 0, -1),
            preg_match('/^(?:list<|map<\w+, )(.+)>$/', $type, $found) === 1 => $found[1],
            default => null,
        };
    }

    private static function isMap(string $type): bool
    {
        return str_starts_with($type, 'map<') && !str_ends_with($type, '?');
    }

    private static function isList(string $type): bool
    {
        return str_starts_with($type, 'list<') && !str_ends_with($type, '?');
    }

    private static function key(string $type): string
    {
        return str_starts_with($type, 'map<int') ? 'int' : 'string';
    }

    private function declare(int $i): void
    {
        $fields = static fn(array $all): string => implode(', ', array_map(static fn(string $name, string $type): string => "{$name}: {$type}", array_keys($all), $all));
        $data = function (int $least, int $most): array {
            $all = [];
            for ($i = mt_rand($least, $most); $i > 0; $i--) {
                $all['f' . $this->names++] = $this->type(2);
            }
            return $all;
        };
        $name = "S{$i}";
        $all = [];
        foreach ($data(1, 5) as $field => $type) {
            [$a, $b] = mt_rand(0, 2) === 0 ? $this->constant($type) : [null, null];
            $all[$field] = [$type, $a, $b];
        }
        if (mt_rand(0, 2) === 0) {
            $all['inside'] = ["list<{$name}>", '[]', '[]'];
        }
        $this->structs[$name] = $all;
        $this->pep .= "struct {$name} { " . implode(', ', array_map(static fn(string $field, array $of): string => "{$field}: {$of[0]}" . ($of[1] === null ? '' : " = {$of[1]}"), array_keys($all), $all)) . " }\n";

        $name = "E{$i}";
        $variants = [];
        for ($j = mt_rand(2, 4); $j > 0; $j--) {
            $variants[] = ["V{$i}{$j}", $j === 1 ? [] : $data(1, 3)];
        }
        if (mt_rand(0, 2) === 0) {
            $variants[] = ["V{$i}M", ['more' => "list<{$name}>", 'f' . $this->names++ => 'string']];
        }
        $this->enums[$name] = $variants;
        $this->pep .= "enum {$name} { " . implode(', ', array_map(static fn(array $variant): string => $variant[0] . ($variant[1] === [] ? '' : ' { ' . $fields($variant[1]) . ' }'), $variants)) . " }\n";

        $name = "B{$i}";
        $this->errors[$name] = $i === 0 ? [] : $data(1, 3);
        $this->pep .= "error {$name}" . ($this->errors[$name] === [] ? '' : ' { ' . $fields($this->errors[$name]) . ' }') . "\n";
        $this->php .= "class {$name} extends \\Exception { public function __construct(public array \$d = []) {} }\n";
    }

    // Functions

    private function function(int $i): void
    {
        $parameters = $scope = [];
        for ($j = mt_rand(1, 4); $j > 0; $j--) {
            $parameters[] = $type = $this->type(2);
            $scope[] = ['p' . $this->names++, $type, false];
        }
        $this->result = $this->type(2);
        $this->fails = mt_rand(0, 2) === 0 ? [] : array_values(array_unique(['B' . mt_rand(0, 3), 'B' . mt_rand(0, 3)]));
        $name = "f{$i}";
        $this->left = 150;
        // Half of them call themselves, less deep each time.
        $isDeep = mt_rand(0, 1) === 1;
        if ($isDeep) {
            array_unshift($parameters, 'depth');
        }
        $self = [$name, $parameters, $this->result, $this->fails];
        [$pep, $php] = $this->block($scope, 2, mt_rand(1, 5));
        if ($isDeep) {
            [$a, $b] = $this->value($this->result, $scope, 1);
            $pep = "if deep <= 0 { return {$a} }\n{$pep}";
            $php = "if (\$deep <= 0) return {$b};\n{$php}";
            $scope[] = [$again = 'v' . $this->names++, $this->result, true];
            [$a, $b] = $this->call($self, $scope, 1, '(deep - 1)', '($deep - 1)', array_slice($scope, 0, -1));
            $pep .= "var {$again}: {$this->result} = {$a}\n";
            $php .= "\${$again} = {$b};\n";
            [$a, $b] = $this->change($scope[array_key_last($scope)], $scope);
            $pep .= $a;
            $php .= $b;
        }
        if ($this->fails !== [] && mt_rand(0, 1)) {
            [$a, $b] = $this->fail($scope);
            [$c, $d] = $this->value('bool', $scope, 1);
            $pep .= "if ({$c}) { {$a} }\n";
            $php .= "if ({$d}) { {$b}; }\n";
        }
        [$a, $b] = $this->value($this->result, $scope, 2);
        $pep .= [$a, "return {$a}"][mt_rand(0, 1)] . "\n";
        $php .= "return {$b};\n";
        $written = [...($isDeep ? ['deep: int'] : []), ...array_map(static fn(array $v): string => "{$v[0]}: {$v[1]}", array_slice($scope, 0, count($parameters) - ($isDeep ? 1 : 0)))];
        $same = [...($isDeep ? ['$deep'] : []), ...array_map(static fn(array $v): string => "\${$v[0]}", array_slice($scope, 0, count($parameters) - ($isDeep ? 1 : 0)))];
        $this->pep .= "//< {$name}\nfn {$name}(" . implode(', ', $written) . "): {$this->result}" . ($this->fails === [] ? '' : ' fails ' . implode(', ', $this->fails)) . " {\n{$pep}}\n//> {$name}\n";
        $this->php .= "//< {$name}\nfunction {$name}(" . implode(', ', $same) . ") {\n{$php}}\n//> {$name}\n";
        $this->functions[] = $self;
    }

    /** `fail` with something in it. */
    private function fail(array $scope): array
    {
        $error = $this->fails[array_rand($this->fails)];
        $pep = $php = [];
        foreach ($this->errors[$error] as $field => $type) {
            [$a, $b] = $this->value($type, $scope, 1);
            $pep[] = "{$field}: {$a}";
            $php[] = "'{$field}' => {$b}";
        }

        return ["fail {$error}" . ($pep === [] ? '' : ' { ' . implode(', ', $pep) . ' }'), "throw new {$error}([" . implode(', ', $php) . '])'];
    }

    /** A call as a value: what it fails with goes on to the caller, or becomes a value here. */
    private function call(array $function, array $scope, int $depth, ?string $deep = null, ?string $same = null, ?array $known = null): array
    {
        [$name, $parameters, $result, $fails] = $function;
        $known ??= $scope;
        $pep = $php = [];
        foreach ($parameters as $type) {
            if ($type === 'depth') {
                $pep[] = $deep ?? (string) ($n = mt_rand(0, 4));
                $php[] = $same ?? (string) $n;
                continue;
            }
            [$pep[], $php[]] = $this->value($type, $known, $depth - 1);
        }
        $call = "{$name}(" . implode(', ', $pep) . ')';
        if ($fails === []) {
            return [$call, "{$name}(" . implode(', ', $php) . ')'];
        }
        $canPass = array_diff($fails, $this->fails) === [];
        if ($canPass && mt_rand(0, 1)) {
            return ["{$call}?", "{$name}(" . implode(', ', $php) . ')'];
        }
        // Handles some and passes on the rest, or handles all.
        $handled = $canPass && count($fails) > 1 && mt_rand(0, 1) ? [$fails[0]] : $fails;
        $arms = $same = [];
        foreach ($handled as $number => $error) {
            if ($number > 0 && mt_rand(0, 2) === 0 && count($handled) === count($fails)) {
                [$a, $b] = $this->value($result, $known, 0);
                $arms[] = "_ -> {$a}";
                $same[] = "true => {$b}";
                break;
            }
            [$pattern, $names, $take] = $this->pattern($error, $this->errors[$error], '$e->d');
            [$a, $b] = $this->value($result, [...$known, ...$names], 1);
            $arms[] = "{$pattern} -> {$a}";
            $same[] = "\$e instanceof {$error} => (({$take}) || true) ? {$b} : null";
        }
        if (count($handled) < count($fails)) {
            $same[] = 'true => throw $e';
        }

        return ["({$call} catch { " . implode(', ', $arms) . ' }' . (count($handled) < count($fails) ? '?' : '') . ')', "c({$name}(...), [" . implode(', ', $php) . '], fn($e) => match (true) { ' . implode(', ', $same) . ' })'];
    }

    /**
     * Some of the fields of a variant or an error, with names of their own, and how PHP takes them.
     *
     * @return array{string, list<array{string, string, bool}>, string}
     */
    private function pattern(string $name, array $fields, string $from): array
    {
        $parts = $names = [];
        $take = ['true'];
        foreach ($fields as $field => $type) {
            if (mt_rand(0, 3) > 0) {
                $id = 'm' . $this->names++;
                $parts[] = "{$field}: {$id}";
                $names[] = [$id, $type, false];
                $take[] = "[\${$id} = {$from}['{$field}']]";
            }
        }

        return [$name . ($parts === [] ? '' : ' { ' . implode(', ', $parts) . ' }'), $names, implode(' && ', $take)];
    }

    // Statements

    private function block(array $scope, int $depth, int $count): array
    {
        $pep = $php = '';
        for (; $count > 0; $count--) {
            [$a, $b] = $this->marked($this->statement($scope, $depth));
            $pep .= $a;
            $php .= $b;
        }
        foreach ($scope as $variable) {
            if (mt_rand(0, 3) === 0) {
                [$a, $b] = $this->marked($this->print($variable));
                $pep .= $a;
                $php .= $b;
            }
        }

        return [$pep, $php];
    }

    /** Says in both where a statement starts and ends, so that shrink.php can leave it out of both. */
    private function marked(array $both): array
    {
        $mark = $this->names++;

        return array_map(static fn(string $text): string => $text === '' ? '' : "//< {$mark}\n{$text}//> {$mark}\n", $both);
    }

    private function print(array $variable): array
    {
        [$a, $b] = $this->show($variable[0], "\${$variable[0]}", $variable[1]);

        return ["print({$a})\n", "p({$b});\n"];
    }

    private function statement(array &$scope, int $depth): array
    {
        $changing = array_values(array_filter($scope, static fn(array $v): bool => $v[2]));
        $id = 'v' . $this->names++;
        $kind = mt_rand(0, $depth > 0 ? 23 : 8);
        if ($kind < 4 || ($changing === [] && $kind < 9)) {
            $type = $this->type(2);
            [$a, $b] = $this->value($type, $scope, 3);
            $changes = mt_rand(0, 2) > 0;
            $scope[] = [$id, $type, $changes];
            return [($changes ? 'var' : 'let') . " {$id}: {$type} = {$a}\n", "\${$id} = {$b};\n"];
        }
        if ($kind < 8) {
            return $this->change($changing[array_rand($changing)], $scope);
        }
        if ($kind === 8) {
            return $this->print($scope[array_rand($scope)]);
        }
        $inner = static fn(): int => mt_rand(1, 4);
        if ($kind === 9) {
            [$c, $d] = $this->value('bool', $scope, 2);
            [$a, $b] = $this->block($scope, $depth - 1, $inner());
            [$e, $f] = $this->block($scope, $depth - 1, $inner());
            return ["if ({$c}) {\n{$a}} else {\n{$e}}\n", "if ({$d}) {\n{$b}} else {\n{$f}}\n"];
        }
        if ($kind === 10) {
            $type = rtrim($this->type(1), '?');
            [$a, $b] = $this->maybe($type, $scope, 2);
            [$c, $d] = $this->block([...$scope, [$id, $type, false]], $depth - 1, $inner());
            [$e, $f] = $this->block($scope, $depth - 1, $inner());
            return ["let o{$id}: {$type}? = {$a}\nif let {$id} = o{$id} {\n{$c}} else {\n{$e}}\n", "\${$id} = {$b};\nif (\${$id} !== null) {\n{$d}} else {\n{$f}}\n"];
        }
        if ($kind < 15) {
            return $this->loop($id, $scope, $depth);
        }
        if ($kind < 18) {
            return $this->matching($id, $scope, $depth);
        }
        if ($kind === 18 || $kind > 21) {
            return $this->leaving($id, $scope);
        }
        if ($kind === 19) {
            return $this->catching($id, $scope);
        }

        return $this->churn($scope);
    }

    /** A loop over a list or a map, also one that changes meanwhile, or over numbers. */
    private function loop(string $id, array $scope, int $depth): array
    {
        $from = array_values(array_filter($scope, static fn(array $v): bool => self::isList($v[1]) || self::isMap($v[1])));
        $count = 'k' . $this->names++;
        $most = mt_rand(2, 5);
        $leave = ['break', 'continue'][mt_rand(0, 1)];
        $this->loops++;
        if ($from === [] || mt_rand(0, 3) === 0) {
            [$a, $b] = $this->block([...$scope, [$id, 'int', false]], $depth - 1, mt_rand(1, 4));
            $this->loops--;
            if (mt_rand(0, 1)) {
                return ["for {$id} in 0..{$most} {\n{$a}}\n", "for (\$i{$id} = 0; \$i{$id} < {$most}; \$i{$id}++) { \${$id} = \$i{$id};\n{$b}}\n"];
            }
            return ["var {$count} = 0\nwhile {$count} < {$most} {\n{$count} += 1\nlet {$id} = {$count} * 2\n{$a}}\n", "\${$count} = 0;\nwhile (\${$count} < {$most}) {\n\${$count}++;\n\${$id} = \${$count} * 2;\n{$b}}\n"];
        }
        [$name, $type] = $from[array_rand($from)];
        $item = self::inner($type);
        $first = self::isMap($type) ? self::key($type) : 'int';
        $hasPlace = self::isMap($type) || mt_rand(0, 1);
        [$a, $b] = $this->block([...$scope, [$id, $item, false], ...($hasPlace ? [["q{$id}", $first, false]] : [])], $depth - 1, mt_rand(1, 4));
        $this->loops--;
        $unmark = self::isMap($type) && $first === 'string' ? "\$q{$id} = substr(\$q{$id}, 1);\n" : '';

        return [
            "var {$count} = 0\nfor " . ($hasPlace ? "q{$id}, " : '') . "{$id} in {$name} {\n{$count} += 1\nif {$count} > {$most} { {$leave} }\n{$a}}\n",
            "\${$count} = 0;\nforeach (\${$name} as \$q{$id} => \${$id}) {\n{$unmark}\${$count}++;\nif (\${$count} > {$most}) {$leave};\n{$b}}\n",
        ];
    }

    private function matching(string $id, array $scope, int $depth): array
    {
        $kind = mt_rand(0, 4);
        if ($kind < 3) {
            $name = array_rand($this->enums);
            [$a, $b] = $this->value($name, $scope, 2);
            $pep = "match {$a} {\n";
            $php = "\${$id} = {$b};\n";
            foreach ($this->enums[$name] as $number => [$variant, $fields]) {
                [$pattern, $names, $take] = $this->pattern($variant, $fields, "\${$id}[1]");
                [$c, $d] = $this->block([...$scope, ...$names], $depth - 1, mt_rand(1, 3));
                $isRest = $number > 0 && mt_rand(0, 6) === 0;
                if ($isRest) {
                    [$c, $d] = $this->block($scope, $depth - 1, 1);
                    $take = 'true';
                }
                $pep .= ($isRest ? '_' : $pattern) . " -> {\n{$c}}\n";
                $php .= ($number === 0 ? '' : 'else') . ($isRest ? " {\n{$d}}\n" : "if (\${$id}[0] === {$number}) {\n{$take};\n{$d}}\n");
                if ($isRest) {
                    break;
                }
            }
            return ["{$pep}}\n", $php];
        }
        if ($kind === 3) {
            [$a, $b] = $this->value('int', $scope, 2);
            [$c, $d] = $this->block($scope, $depth - 1, mt_rand(1, 3));
            [$e, $f] = $this->block($scope, $depth - 1, mt_rand(1, 3));
            return ["match ({$a}) % 5 {\n0 | 1 -> {\n{$c}}\n-1 -> print(\"minus\")\n_ -> {\n{$e}}\n}\n", "\${$id} = ({$b}) % 5;\nif (\${$id} === 0 || \${$id} === 1) {\n{$d}} elseif (\${$id} === -1) p('minus');\nelse {\n{$f}}\n"];
        }
        // A path, as a web application looks at it.
        [$a, $b] = $this->value('string', $scope, 1);
        [$c, $d] = $this->block([...$scope, ["x{$id}", 'string', false]], $depth - 1, mt_rand(1, 3));
        [$e, $f] = $this->block([...$scope, ["y{$id}", 'string', false], ["z{$id}", 'string', false]], $depth - 1, mt_rand(1, 3));

        return [
            "match (\"/todos/\" + {$a}).split(\"/\") {\n[\"\", \"todos\", x{$id}] -> {\n{$c}}\n[_, y{$id}, _, z{$id}] -> {\n{$e}}\n_ -> print(\"other\")\n}\n",
            "\${$id} = explode('/', '/todos/' . {$b});\nif (count(\${$id}) === 3) {\n\$x{$id} = \${$id}[2];\n{$d}} elseif (count(\${$id}) === 4) {\n\$y{$id} = \${$id}[1]; \$z{$id} = \${$id}[3];\n{$f}} else p('other');\n",
        ];
    }

    /** One of the ways to leave from here, if there is any. */
    private function leave(array $scope): ?array
    {
        $ways = [];
        if ($this->loops > 0) {
            $ways = [['break', 'break'], ['continue', 'continue']];
        }
        if ($this->result !== null) {
            [$a, $b] = $this->value($this->result, $scope, 1);
            $ways[] = ["return {$a}", "return {$b}"];
        }
        if ($this->fails !== []) {
            $ways[] = $this->fail($scope);
        }

        return $ways === [] ? null : $ways[array_rand($ways)];
    }

    /** `?? continue` and the like: on its own, and while something is half built. */
    private function leaving(string $id, array &$scope): array
    {
        $from = array_values(array_filter($scope, static fn(array $v): bool => str_ends_with($v[1], '?') || self::isMap($v[1]) || self::isList($v[1]) && !str_ends_with((string) self::inner($v[1]), '?')));
        $way = mt_rand(0, 3) > 0 ? $this->leave($scope) : null;
        if ($from !== [] && $way !== null) {
            [$name, $of] = $from[array_rand($from)];
            $type = (string) self::inner($of);
            [$k, $m] = self::isMap($of) ? $this->mapKey($of, $scope) : [(string) ($n = mt_rand(-1, 2)), (string) $n];
            [$a, $b] = match (true) {
                self::isMap($of) => ["{$name}[{$k}]", "\${$name}[{$m}] ?? null"],
                self::isList($of) => ["{$name}.get({$k})", "\${$name}[{$m}] ?? null"],
                default => [$name, "\${$name}"],
            };
            $php = "\$u{$id} = {$b};\nif (\$u{$id} === null) { {$way[1]}; }\n";
            // What stands beside it does nothing that could be seen, as PHP asks for the missing one first.
            $structs = array_values(array_filter(array_keys($this->structs), fn(string $struct): bool => in_array($type, array_column($this->structs[$struct], 0), true)));
            $changing = array_values(array_filter($scope, static fn(array $v): bool => $v[2] && ($v[1] === $type || $v[1] === "list<{$type}>")));
            $kind = mt_rand(0, 4);
            if ($kind === 0 && $structs !== []) {
                $struct = $structs[array_rand($structs)];
                $pep = $same = [];
                foreach ($this->structs[$struct] as $field => [$is]) {
                    [$c, $d] = $is === $type ? ["{$a} ?? {$way[0]}", "\$u{$id}"] : $this->value($is, $scope, 0);
                    $pep[] = "{$field}: {$c}";
                    $same[] = "'{$field}' => {$d}";
                }
                $scope[] = [$id, $struct, true];
                return ["var {$id} = {$struct} { " . implode(', ', $pep) . " }\n", "{$php}\${$id} = [" . implode(', ', $same) . "];\n"];
            }
            if ($kind === 1) {
                [$c, $d] = $this->value($type, $scope, 0);
                $scope[] = [$id, "list<{$type}>", true];
                return ["var {$id}: list<{$type}> = [{$c}, {$a} ?? {$way[0]}, {$c}]\n", "{$php}\${$id} = [{$d}, \$u{$id}, {$d}];\n"];
            }
            if ($kind === 2 && $changing !== []) {
                [$to, $is] = $changing[array_rand($changing)];
                return $is === $type ? ["{$to} = {$a} ?? {$way[0]}\n", "{$php}\${$to} = \$u{$id};\n"] : ["{$to}.push({$a} ?? {$way[0]})\n", "{$php}\${$to}[] = \$u{$id};\n"];
            }
            $scope[] = [$id, $type, true];
            return ["var {$id} = {$a} ?? {$way[0]}\n", "{$php}\${$id} = \$u{$id};\n"];
        }
        $type = rtrim($this->type(1), '?');
        [$a, $b] = $this->maybe($type, $scope, 2);
        [$x, $y] = $this->constant($type);
        [$c, $d] = $this->leave($scope) ?? [$x, "\${$id} = {$y}"];
        $pep = "let o{$id}: {$type}? = {$a}\nlet {$id} = o{$id} ?? {$c}\n";
        $php = "\${$id} = {$b};\nif (\${$id} === null) { {$d}; }\n";
        $scope[] = [$id, $type, false];

        return [$pep, $php];
    }

    /** A call whose failure may leave. */
    private function catching(string $id, array &$scope): array
    {
        $all = array_values(array_filter($this->functions, static fn(array $function): bool => $function[3] !== []));
        if ($all === []) {
            return ['', ''];
        }
        [$name, $parameters, $result, $fails] = $all[array_rand($all)];
        $pep = $php = [];
        foreach ($parameters as $type) {
            [$pep[], $php[]] = $type === 'depth' ? [$n = (string) mt_rand(0, 3), $n] : $this->value($type, $scope, 1);
        }
        $arms = '';
        $same = '';
        foreach ($fails as $error) {
            [$pattern, $names, $take] = $this->pattern($error, $this->errors[$error], '$e->d');
            [$a, $b] = (mt_rand(0, 1) ? $this->leave([...$scope, ...$names]) : null) ?? [null, null];
            if ($a === null) {
                [$a, $b] = $this->value($result, [...$scope, ...$names], 1);
                $b = "\${$id} = {$b}";
            }
            $say = '';
            $also = '';
            foreach ($names as $variable) {
                [$c, $d] = $this->print($variable);
                $say .= $c;
                $also .= $d;
            }
            $arms .= "{$pattern} -> {\n{$say}{$a}\n}\n";
            $same .= " catch ({$error} \$e) {\n{$take};\n{$also}{$b};\n}";
        }
        $scope[] = [$id, $result, false];

        return ["let {$id}: {$result} = {$name}(" . implode(', ', $pep) . ") catch {\n{$arms}}\n", "\$a{$id} = [" . implode(', ', $php) . "];\ntry { \${$id} = {$name}(...\$a{$id}); }{$same}\n"];
    }

    /** A map and a list that live long, grow and shrink. */
    private function churn(array &$scope): array
    {
        [$map, $list, $i] = ['g' . $this->names++, 'h' . $this->names++, 'i' . $this->names++];
        $type = ['string', 'list<string>', array_rand($this->structs)][mt_rand(0, 2)];
        $key = ['string', 'int'][mt_rand(0, 1)];
        $rounds = mt_rand(20, 150);
        $pep = "var {$map}: map<{$key}, {$type}> = []\nvar {$list}: list<{$type}> = []\nfor {$i} in 0..{$rounds} {\n";
        $php = "\${$map} = [];\n\${$list} = [];\nfor (\${$i} = 0; \${$i} < {$rounds}; \${$i}++) {\n";
        $known = [...array_slice($scope, -3), [$i, 'int', false]];
        for ($n = mt_rand(3, 6); $n > 0; $n--) {
            $by = [3, 7, 13, 40, 97][mt_rand(0, 4)];
            [$k, $m] = $key === 'int' ? ["{$i} * 7 % {$by}", "\${$i} * 7 % {$by}"] : ["\"k{{$i} % {$by}}\"", "'_k' . \${$i} % {$by}"];
            [$a, $b] = $this->value($type, $known, 1);
            [$c, $d] = [
                ["{$map}[{$k}] = {$a}\n", "\${$map}[{$m}] = {$b};\n"],
                ["{$list}.push({$a})\n", "\${$list}[] = {$b};\n"],
                ["if let gone = {$map}.remove({$k}) { {$list}.push(gone) }\n", "\$k = {$m}; if (isset(\${$map}[\$k])) { \${$list}[] = \${$map}[\$k]; unset(\${$map}[\$k]); }\n"],
                ["if let last = {$list}.pop() { {$map}[{$k}] = last }\n", "if (\${$list} !== []) { \$u = array_pop(\${$list}); \${$map}[{$m}] = \$u; }\n"],
                ["if {$list}.len > 30 { {$list} = [{$list}[0], {$list}[{$i} % 30]] }\n", "if (count(\${$list}) > 30) \${$list} = [\${$list}[0], \${$list}[\${$i} % 30]];\n"],
                ["if {$i} % 17 == 16 { {$list} = {$map}.values() }\n", "if (\${$i} % 17 === 16) \${$list} = array_values(\${$map});\n"],
            ][mt_rand(0, 5)];
            $pep .= $c;
            $php .= $d;
        }
        $scope[] = [$map, "map<{$key}, {$type}>", true];
        $scope[] = [$list, "list<{$type}>", true];
        [$a, $b] = $this->print($scope[array_key_last($scope) - 1]);

        return ["{$pep}}\n{$a}", "{$php}}\n{$b}"];
    }

    /** Changes something in a variable, however deep inside. */
    private function change(array $variable, array $scope): array
    {
        [$name, $type] = $variable;
        // Keys come from others, as whether a key is worked out before or after a change is not what this is about.
        $others = array_values(array_filter($scope, static fn(array $v): bool => $v[0] !== $name));
        [$place, $same] = [$name, "\${$name}"];
        $before = $starts = $guard = $also = '';
        $or = function (string $type, string $same) use ($others): array {
            // `(m[k] ?? return).push(x)`: there is no place, and all of it is over.
            $way = LEAVES_WITHOUT_PLACE && mt_rand(0, 2) === 0 ? $this->leave($others) : null;
            $fails = $this->fails;
            // A `?` in it leaves as well.
            $this->fails = LEAVES_WITHOUT_PLACE ? $fails : [];
            [$c, $d] = $way ?? $this->value($type, $others, 1);
            $this->fails = $fails;
            return [$c, $way === null ? "if (!isset({$same})) { {$same} = {$d}; } " : "if (!isset({$same})) { {$d}; } "];
        };
        for ($step = 0; $step < 3 && mt_rand(0, 3) > 0; $step++) {
            if (isset($this->structs[$type])) {
                $field = array_rand($this->structs[$type]);
                [$type] = $this->structs[$type][$field];
                $place .= ".{$field}";
                $same .= "['{$field}']";
            } elseif (self::isList($type) && $guard === '' && $starts === '') {
                // Only where there is something, and only once, as what is asked must be there already.
                $guard = "if {$place}.len > 0 { ";
                $also = "if (count({$same}) > 0) { ";
                [$place, $same] = mt_rand(0, 1) ? ["{$place}[0]", "{$same}[0]"] : ["{$place}[{$place}.len - 1]", "{$same}[count({$same}) - 1]"];
                $type = self::inner($type);
            } elseif (self::isMap($type)) {
                $k = '$k' . $this->names++;
                [$a, $b] = $this->mapKey($type, $others);
                $type = self::inner($type);
                $before .= "{$k} = {$b}; ";
                if (str_ends_with($type, '?')) {
                    return ['', ''];
                }
                $same .= "[{$k}]";
                [$c, $d] = $or($type, $same);
                $place = "({$place}[{$a}] ?? {$c})";
                $starts .= $d;
            } elseif (str_ends_with($type, '?')) {
                $type = substr($type, 0, -1);
                [$c, $d] = $or($type, $same);
                $place = "({$place} ?? {$c})";
                $starts .= $d;
            } else {
                break;
            }
        }
        [$a, $b] = $this->value($type, $scope, 2);
        $isWhole = ["{$place} = {$a}", "{$same} = \$u;", $b];
        $choices = [$isWhole];
        if ($type === 'string') {
            [$a, $b] = $this->value('string', $scope, 1);
            $choices = [["{$place} += {$a}", "{$same} .= \$u;", $b], $isWhole];
        } elseif ($type === 'int') {
            $choices = [["{$place} += {$a} % 1000", "{$same} += \$u % 1000;", $b], ["{$place} %= 1000", "{$same} %= 1000;", '0'], $isWhole];
        } elseif (self::isList($type)) {
            [$a, $b] = $this->value(self::inner($type), $scope, 2);
            $choices = [["{$place}.push({$a})", "{$same}[] = \$u;", $b], ["{$place}.push({$a})", "{$same}[] = \$u;", $b], ["{$place}.pop()", "array_pop({$same});", '0'], $isWhole];
        } elseif (self::isMap($type)) {
            [$k, $m] = $this->mapKey($type, $others);
            [$a, $b] = $this->value(self::inner($type), $scope, 2);
            $key = '$k' . $this->names++;
            $choices = [["{$place}[{$k}] = {$a}", "{$same}[{$key}] = \$u;", $b, "{$key} = {$m}; "], ["{$place}[{$k}] = {$a}", "{$same}[{$key}] = \$u;", $b, "{$key} = {$m}; "], ["{$place}.remove({$k})", "unset({$same}[{$key}]);", '0', "{$key} = {$m}; "], $isWhole];
            if (self::inner($type) !== rtrim(self::inner($type), '?')) {
                $choices = [$isWhole];
            }
        }
        [$pep, $php, $new, $last] = [...$choices[array_rand($choices)], ''];
        $before .= $last;
        if (str_starts_with($place, '(') && str_ends_with($place, ')') && ($pep === $isWhole[0])) {
            // `(a ?? b) = c` would set what was only just made.
            return ['', ''];
        }
        $pep = $guard . $pep . ($guard === '' ? '' : ' }') . "\n";
        $php = $also . $before . "\$u = {$new}; " . $starts . $php . ($guard === '' ? '' : ' }') . "\n";

        // Nothing may grow without end.
        [$a, $b] = $this->cut($name, $variable[1]);

        return [$pep . $a, $php . $b];
    }

    private function cut(string $name, string $type): array
    {
        if ($type === 'string') {
            return ["if {$name}.len > 400 { {$name} = \"cut\" }\n", "if (strlen(\${$name}) > 400) \${$name} = 'cut';\n"];
        }
        if (self::isList($type) || self::isMap($type)) {
            return ["if {$name}.len > 60 { {$name} = [] }\n", "if (count(\${$name}) > 60) \${$name} = [];\n"];
        }
        [$a, $b] = $this->show($name, "\${$name}", $type);
        [$c, $d] = $this->constant($type);

        return mt_rand(0, 3) > 0 ? ['', ''] : ["if {$a}.len > 1500 { {$name} = {$c} }\n", "if (strlen({$b}) > 1500) \${$name} = {$d};\n"];
    }

    private function mapKey(string $type, array $scope): array
    {
        if (self::key($type) === 'int') {
            $n = mt_rand(0, 6);
            [$a, $b] = $this->value('int', $scope, 0);
            return mt_rand(0, 1) ? [(string) $n, (string) $n] : ["({$a} % 9)", "({$b} % 9)"];
        }
        [$a, $b] = mt_rand(0, 1) ? $this->word() : $this->value('string', $scope, 1);

        return [$a, "'_' . {$b}"];
    }

    // Values

    private function word(): array
    {
        $word = ['a', 'key', 't1', '12', ' x ', "\u{e9}t\u{e9}", 'b,c', 'a text that is longer than one block of memory', ''][mt_rand(0, 8)];

        return ["\"{$word}\"", "'{$word}'"];
    }

    /** One that needs nothing else, such as the default of a field. */
    private function constant(string $type): array
    {
        if (isset($this->structs[$type])) {
            $pep = $php = [];
            foreach ($this->structs[$type] as $field => [$of, , $default]) {
                if ($default !== null) {
                    $php[] = "'{$field}' => {$default}";
                    continue;
                }
                [$a, $b] = $this->constant($of);
                $pep[] = "{$field}: {$a}";
                $php[] = "'{$field}' => {$b}";
            }
            return ["{$type} { " . implode(', ', $pep) . ' }', '[' . implode(', ', $php) . ']'];
        }
        if (isset($this->enums[$type])) {
            foreach ($this->enums[$type] as $number => [$variant, $fields]) {
                if ($fields === []) {
                    return ["{$type}.{$variant}", "[{$number}, []]"];
                }
            }
        }
        $n = mt_rand(0, 9);

        return match (true) {
            str_ends_with($type, '?') => ['none', 'null'],
            $type === 'string' => $this->word(),
            $type === 'int' => [(string) $n, (string) $n],
            $type === 'bool' => $n > 4 ? ['true', 'true'] : ['false', 'false'],
            $type === 'Q0' => $this->plainOne($n % 3),
            default => ['[]', '[]'],
        };
    }

    private function plainOne(int $n): array
    {
        return ['Q0.' . ['Q0A', 'Q0B', 'Q0C'][$n], "'{$this->plain['Q0'][$n]}'"];
    }

    private function value(string $type, array $scope, int $depth): array
    {
        if (str_ends_with($type, '?')) {
            return $this->maybe(substr($type, 0, -1), $scope, $depth);
        }
        $same = array_values(array_filter($scope, static fn(array $v): bool => $v[1] === $type));
        if ($same !== [] && mt_rand(0, 2) > 0) {
            $name = $same[array_rand($same)][0];
            return [$name, "\${$name}"];
        }
        // Or a program with many types would have no end.
        if ($depth <= 0 || --$this->left < 0) {
            return $this->constant($type);
        }
        // Out of something else: a field, or an item or a value that may not be there. Only the one that is taken is worked out.
        $else = fn(): array => $this->value($type, $scope, $depth - 1);
        $from = [];
        foreach ($scope as [$name, $of]) {
            foreach ($this->structs[$of] ?? [] as $field => [$is]) {
                if ($is === $type) {
                    $from[] = static fn(): array => ["{$name}.{$field}", "\${$name}['{$field}']"];
                } elseif ($is === "{$type}?") {
                    $from[] = static function () use ($name, $field, $else): array {
                        [$a, $b] = $else();
                        return ["({$name}.{$field} ?? {$a})", "(\${$name}['{$field}'] ?? {$b})"];
                    };
                }
            }
            if ($of === "{$type}?") {
                $from[] = function () use ($name, $else, $type, $scope, $depth): array {
                    [$a, $b] = $else();
                    if (mt_rand(0, 1)) {
                        return ["({$name} ?? {$a})", "(\${$name} ?? {$b})"];
                    }
                    $id = 'u' . $this->names++;
                    [$c, $d] = $this->value($type, [...$scope, [$id, $type, false]], $depth - 1);
                    return ["(if let {$id} = {$name} { {$c} } else { {$a} })", "((\${$id} = \${$name}) !== null ? {$d} : {$b})"];
                };
            } elseif (self::inner($of) === $type && self::isMap($of)) {
                $from[] = function () use ($name, $else, $of, $scope): array {
                    [$a, $b] = $else();
                    [$k, $m] = $this->mapKey($of, $scope);
                    return ["({$name}[{$k}] ?? {$a})", "(\${$name}[{$m}] ?? {$b})"];
                };
            } elseif (self::inner($of) === $type) {
                $from[] = static function () use ($name, $else): array {
                    [$a, $b] = $else();
                    $n = mt_rand(-1, 3);
                    return mt_rand(0, 1)
                        ? ["({$name}.get({$n}) ?? {$a})", "(\${$name}[{$n}] ?? {$b})"]
                        : ["(if {$name}.len > 0 { {$name}[{$name}.len / 2] } else { {$a} })", "(count(\${$name}) > 0 ? \${$name}[intdiv(count(\${$name}), 2)] : {$b})"];
                };
            }
        }
        if ($from !== [] && mt_rand(0, 1)) {
            return $from[array_rand($from)]();
        }
        $calls = array_values(array_filter($this->functions, fn(array $function): bool => $function[2] === $type));
        $kind = mt_rand(0, 11);
        if ($calls !== [] && $kind < 4) {
            return $this->call($calls[array_rand($calls)], $scope, $depth);
        }
        if ($kind === 4) {
            [$a, $b] = $this->value('bool', $scope, $depth - 1);
            [$c, $d] = $this->value($type, $scope, $depth - 1);
            [$e, $f] = $this->value($type, $scope, $depth - 1);
            return ["(if ({$a}) { {$c} } else { {$e} })", "({$b} ? {$d} : {$f})"];
        }
        if ($kind === 5) {
            return $this->matched($type, $scope, $depth);
        }
        if ($kind === 6 && $this->isJson($type)) {
            // To JSON and back.
            [$a, $b] = $this->value($type, $scope, $depth - 1);
            $name = $this->back($type);
            return ["{$name}({$a})", $b];
        }

        return $this->made($type, $scope, $depth);
    }

    /** A value of what is in an enum. */
    private function matched(string $type, array $scope, int $depth): array
    {
        $of = array_values(array_filter($scope, fn(array $v): bool => isset($this->enums[$v[1]])));
        if ($of === []) {
            return $this->made($type, $scope, $depth);
        }
        [$name, $enum] = $of[array_rand($of)];
        $arms = $same = [];
        foreach ($this->enums[$enum] as $number => [$variant, $fields]) {
            [$pattern, $names, $take] = $this->pattern($variant, $fields, "\${$name}[1]");
            [$a, $b] = $this->value($type, [...$scope, ...$names], $depth - 1);
            if ($number > 0 && mt_rand(0, 3) === 0) {
                [$a, $b] = $this->value($type, $scope, $depth - 1);
                $arms[] = "_ -> {$a}";
                $same[] = "default => {$b}";
                break;
            }
            $arms[] = "{$pattern} -> {$a}";
            $same[] = "{$number} => ({$take}) ? {$b} : null";
        }

        return ["(match {$name} { " . implode(', ', $arms) . ' })', "(match (\${$name}[0]) { " . implode(', ', $same) . ' })'];
    }

    /** Built from parts. */
    private function made(string $type, array $scope, int $depth): array
    {
        $part = fn(string $of): array => $this->value($of, $scope, $depth - 1);
        if (isset($this->structs[$type])) {
            $pep = $php = [];
            foreach ($this->structs[$type] as $field => [$of, $default, $same]) {
                if ($default !== null && mt_rand(0, 2) === 0) {
                    $php[] = "'{$field}' => {$same}";
                    continue;
                }
                [$a, $b] = $part($of);
                $pep[] = "{$field}: {$a}";
                $php[] = "'{$field}' => {$b}";
            }
            return ["{$type} { " . implode(', ', $pep) . ' }', '[' . implode(', ', $php) . ']'];
        }
        if (isset($this->enums[$type])) {
            $number = array_rand($this->enums[$type]);
            [$variant, $fields] = $this->enums[$type][$number];
            $pep = $php = [];
            foreach ($fields as $field => $of) {
                [$a, $b] = $part($of);
                $pep[] = "{$field}: {$a}";
                $php[] = "'{$field}' => {$b}";
            }
            return ["{$type}.{$variant}" . ($pep === [] ? '' : ' { ' . implode(', ', $pep) . ' }'), "[{$number}, [" . implode(', ', $php) . ']]'];
        }
        if (self::isMap($type)) {
            $keys = $same = [];
            for ($i = mt_rand(0, 4); $i > 0; $i--) {
                [$a, $b] = $this->mapKey($type, $scope);
                [$c, $d] = $part(self::inner($type));
                $keys[] = "{$a}: {$c}";
                $same[] = "{$b} => {$d}";
            }
            return ['[' . implode(', ', $keys) . ']', '[' . implode(', ', $same) . ']'];
        }
        if (self::isList($type)) {
            $maps = array_values(array_filter($scope, static fn(array $v): bool => self::isMap($v[1])));
            foreach ($maps as [$name, $of]) {
                if (self::inner($of) === self::inner($type) && mt_rand(0, 1)) {
                    return ["{$name}.values()", "array_values(\${$name})"];
                }
                if (self::key($of) === self::inner($type) && mt_rand(0, 1)) {
                    return ["{$name}.keys()", $type === 'list<int>' ? "array_keys(\${$name})" : "array_map(fn(\$q) => substr(\$q, 1), array_keys(\${$name}))"];
                }
            }
            if (in_array($type, ['list<int>', 'list<string>'], true) && mt_rand(0, 3) === 0) {
                [$a, $b] = $part($type);
                return ["sorted" . ($type === 'list<int>' ? 'I' : 'T') . "({$a})", "sorted({$b})"];
            }
            if ($type === 'list<string>' && mt_rand(0, 2) === 0) {
                [$a, $b] = $part('string');
                $by = [',', ' ', 'e', 'xt'][mt_rand(0, 3)];
                return ["(\"\" + {$a}).split(\"{$by}\")", "explode('{$by}', {$b})"];
            }
            $pep = $php = [];
            for ($i = mt_rand(0, 3); $i > 0; $i--) {
                [$pep[], $php[]] = $part(self::inner($type));
            }
            return ['[' . implode(', ', $pep) . ']', '[' . implode(', ', $php) . ']'];
        }

        return match ($type) {
            'string' => $this->text($scope, $depth),
            'int' => $this->number($scope, $depth),
            'bool' => $this->question($scope, $depth),
            'Q0' => $this->plainOne(mt_rand(0, 2)),
        };
    }

    private function text(array $scope, int $depth): array
    {
        $kind = mt_rand(0, 10);
        [$a, $b] = $this->value('string', $scope, $depth - 1);
        [$c, $d] = in_array($kind, [1, 2, 6, 9, 10], true) ? $this->value('string', $scope, $depth - 1) : ['', ''];
        [$i, $j] = $kind === 3 ? $this->value('int', $scope, $depth - 1) : ['', ''];
        [$q, $r] = $kind === 3 ? $this->value('Q0', $scope, $depth - 1) : ['', ''];
        [$l, $m] = $kind === 7 ? $this->value('list<string>', $scope, $depth - 1) : ['', ''];
        $any = $scope === [] ? null : $scope[array_rand($scope)];

        return match ($kind) {
            0 => $this->word(),
            1, 2 => ["({$a} + {$c})", "({$b} . {$d})"],
            3 => ["\"<{{$a}}{{$i}}{{$q}}>\"", "('<' . {$b} . {$j} . {$r} . '>')"],
            4 => ["({$a} + \" \").trim()", "trim({$b}, \" \\t\\n\\r\\x0b\\x0c\")"],
            5 => ["(\"\" + {$a}).upper()", "strtoupper({$b})"],
            6 => ["(\"\" + {$a}).replace(\"t\", {$c})", "replaced({$b}, {$d})"],
            7 => ["joined({$l}, \"-\")", "implode('-', {$m})"],
            8 => ["(\"\" + {$a}).lower()", "strtolower({$b})"],
            default => $any === null ? ["({$a} + {$c})", "({$b} . {$d})"] : $this->show($any[0], "\${$any[0]}", $any[1]),
        };
    }

    private function number(array $scope, int $depth): array
    {
        [$a, $b] = $this->value('int', $scope, $depth - 1);
        [$c, $d] = $this->value('int', $scope, $depth - 1);
        $n = mt_rand(1, 40);
        $lists = array_values(array_filter($scope, static fn(array $v): bool => $v[1] === 'string' || self::isList($v[1]) || self::isMap($v[1])));
        if ($lists !== [] && mt_rand(0, 2) === 0) {
            [$name, $type] = $lists[array_rand($lists)];
            return ["{$name}.len", $type === 'string' ? "strlen(\${$name})" : "count(\${$name})"];
        }
        [$t, $u] = $this->value('string', $scope, $depth - 1);

        // Never large enough not to fit.
        return match (mt_rand(0, 5)) {
            0 => ["({$a} % 1000 + {$c} % 1000)", "({$b} % 1000 + {$d} % 1000)"],
            1 => ["({$a} % 1000 - {$c} % 1000)", "({$b} % 1000 - {$d} % 1000)"],
            2 => ["({$a} % 1000 * {$n})", "({$b} % 1000 * {$n})"],
            3 => ["({$a} / {$n})", "intdiv({$b}, {$n})"],
            4 => ["((\"\" + {$t}).toInt() ?? {$n})", "(toInt({$u}) ?? {$n})"],
            default => ["(-{$n})", "(-{$n})"],
        };
    }

    private function question(array $scope, int $depth): array
    {
        [$a, $b] = $this->value('int', $scope, $depth - 1);
        [$c, $d] = $this->value('int', $scope, $depth - 1);
        [$t, $u] = $this->value('string', $scope, $depth - 1);
        [$v, $w] = $this->value('string', $scope, $depth - 1);
        $which = ['<', '<=', '>', '>=', '==', '!='][mt_rand(0, 5)];
        $same = ['==' => '===', '!=' => '!=='][$which] ?? $which;
        $maybe = array_values(array_filter($scope, static fn(array $v): bool => str_ends_with($v[1], '?')));
        if ($maybe !== [] && mt_rand(0, 2) === 0) {
            $name = $maybe[array_rand($maybe)][0];
            return ["({$name} == none)", "(\${$name} === null)"];
        }

        return match (mt_rand(0, 6)) {
            0, 1 => ["({$a} {$which} {$c})", "({$b} {$same} {$d})"],
            2 => ["(({$t} + \"\") {$which} {$v})", "(strcmp({$u}, {$w}) {$same} 0)"],
            3 => ["(\"\" + {$t}).contains({$v})", "str_contains({$u}, {$w})"],
            4 => ["({$a} > 3 && !({$c} > 5) || {$t} == \"key\")", "({$b} > 3 && !({$d} > 5) || {$u} === 'key')"],
            5 => ["(\"\" + {$t}).startsWith({$v})", "str_starts_with({$u}, {$w})"],
            default => ["(\"\" + {$t}).endsWith({$v})", "str_ends_with({$u}, {$w})"],
        };
    }

    /** One that may be missing. As a whole it says what it is, so it stands only where a type is written. */
    private function maybe(string $type, array $scope, int $depth): array
    {
        $from = [];
        foreach ($scope as [$name, $of]) {
            if ($of === "{$type}?") {
                $from[] = [$name, "\${$name}"];
            } elseif (self::inner($of) === $type && self::isMap($of)) {
                [$k, $m] = $this->mapKey($of, $scope);
                $from[] = ["{$name}[{$k}]", "(\${$name}[{$m}] ?? null)"];
            } elseif (self::inner($of) === $type) {
                $n = mt_rand(-1, 3);
                $from[] = ["{$name}.get({$n})", "(\${$name}[{$n}] ?? null)"];
            }
        }
        if ($from !== [] && mt_rand(0, 2) > 0) {
            return $from[array_rand($from)];
        }

        return mt_rand(0, 2) === 0 ? ['none', 'null'] : $this->value($type, $scope, $depth - 1);
    }

    // Functions for each type

    /** A text with all that is in it. */
    private function show(string $pep, string $php, string $type): array
    {
        if ($type === 'string') {
            return ["(\"'\" + {$pep} + \"'\")", "(\"'\" . {$php} . \"'\")"];
        }
        if ($type === 'int' || $type === 'bool' || $type === 'Q0') {
            return ["\"{{$pep}}\"", $type === 'bool' ? "({$php} ? 'true' : 'false')" : "(string) {$php}"];
        }
        $name = 'show' . self::named($type);
        if (!isset($this->shown[$type])) {
            $this->shown[$type] = true;
            [$body, $same] = $this->shower($type);
            $this->pep .= "fn {$name}(x: {$type}): string {\n{$body}\n}\n";
            $this->php .= "function {$name}(\$x) {\n{$same}\n}\n";
        }

        return ["{$name}({$pep})", "{$name}({$php})"];
    }

    private static function named(string $type): string
    {
        return strtr($type, ['<' => 'Of', '>' => 'E', ', ' => 'To', '?' => 'Maybe', 'string' => 'Text', 'int' => 'Int']);
    }

    private function shower(string $type): array
    {
        if (isset($this->structs[$type])) {
            $pep = $php = [];
            foreach ($this->structs[$type] as $field => [$of]) {
                [$pep[], $php[]] = $this->show("x.{$field}", "\$x['{$field}']", $of);
            }
            return ['"(" + ' . implode(' + " " + ', $pep) . ' + ")"', "return '(' . " . implode(" . ' ' . ", $php) . " . ')';"];
        }
        if (isset($this->enums[$type])) {
            $arms = $same = '';
            foreach ($this->enums[$type] as $number => [$variant, $fields]) {
                $pep = ["\"{$variant}\""];
                $php = ["'{$variant}'"];
                foreach ($fields as $field => $of) {
                    [$pep[], $php[]] = $this->show($field, "\$x[1]['{$field}']", $of);
                }
                $arms .= $variant . ($fields === [] ? '' : ' { ' . implode(', ', array_keys($fields)) . ' }') . ' -> ' . implode(' + ', $pep) . "\n";
                $same .= "{$number} => " . implode(' . ', $php) . ",\n";
            }
            return ["match x {\n{$arms}}", "return match (\$x[0]) {\n{$same}};"];
        }
        $inner = (string) self::inner($type);
        [$a, $b] = $this->show('y', '$y', $inner);
        if (str_ends_with($type, '?')) {
            return ["if let y = x { {$a} } else { \"none\" }", "\$y = \$x; return \$y === null ? 'none' : {$b};"];
        }
        if (self::isMap($type)) {
            $key = self::key($type) === 'int' ? '$k' : 'substr($k, 1)';
            return ["var out = \"\{\"\nfor k, y in x { out += \"{k}:\" + {$a} + \",\" }\nout + \"}\"", "\$out = '{'; foreach (\$x as \$k => \$y) \$out .= {$key} . ':' . {$b} . ','; return ended(\$out . '}');"];
        }

        return ["var out = \"[\"\nfor y in x { out += {$a} + \",\" }\nout + \"]\"", "\$out = '['; foreach (\$x as \$y) \$out .= {$b} . ','; return ended(\$out . ']');"];
    }

    /** The name of a function that makes JSON of a value and reads that again. */
    private function back(string $type): string
    {
        $name = 'back' . self::named($type);
        if (!isset($this->shown[$name])) {
            $this->shown[$name] = true;
            [$a] = $this->constant($type);
            // In between it is the same text when it is written once more.
            $this->pep .= "fn {$name}(x: {$type}): {$type} {\nlet text = json.write(x)\nlet y: {$type} = json.read(text) catch { json.Invalid { field, problem } -> {\nprint(\"{text}: {field} {problem}\")\nreturn {$a}\n} }\nif json.write(y) != text { print(\"not the same: {text}\") }\ny\n}\n";
        }

        return $name;
    }
}

const HELPERS = <<<'PHP'
    class Gone extends \Exception {}
    function c($f, $a, $g) { try { return $f(...$a); } catch (B0 | B1 | B2 | B3 $e) { return $g($e); } }
    function toInt($t) { return preg_match('/^(-?)0*([0-9]+)$/D', $t, $m) === 1 && in_array((string) (int) ($m[1] . $m[2]), [$m[1] . $m[2], '0'], true) ? (int) $t : null; }
    function sorted($l) { is_string($l[0] ?? 0) ? sort($l, SORT_STRING) : sort($l); return $l; }
    function replaced($t, $by) { return str_replace('t', $by, $t); }
    function ended($t) { return strlen($t) > 500_000 ? throw new Gone('long') : $t; }
    function p($t) { echo $t, "\n"; if (ob_get_length() > 500_000) throw new Gone('long'); }

    PHP;
const SAME_HELPERS = "fn sortedI(l: list<int>): list<int> { l.sorted() }\nfn sortedT(l: list<string>): list<string> { l.sorted() }\nfn joined(l: list<string>, by: string): string { l.join(by) }\n";

// They are long, and each is compiled five times, so only a few in the usual run.
for ($i = 0, $many = (int) $shares === 1 ? 6 : 20; $i < $many; $i++) {
    [$pep, $php] = (new RandomMore())->make();
    $pep = SAME_HELPERS . $pep;
    $twin = HELPERS . $php;
    ob_start();
    $isLong = false;
    try {
        eval("namespace More{$i};\n" . $twin);
    } catch (Throwable $gone) {
        if (!str_ends_with($gone::class, '\Gone')) {
            ob_end_clean();
            echo "the PHP of program {$i} is wrong: {$gone->getMessage()} at line {$gone->getLine()}\n";
            file_put_contents(sys_get_temp_dir() . "/pep-failed-{$seed}-{$share}.php", "<?php\nnamespace More{$i};\n{$twin}");
            file_put_contents(sys_get_temp_dir() . "/pep-failed-{$seed}-{$share}.pep", $pep);
            $failed++;
            $checks++;
            break;
        }
        $isLong = $gone->getMessage() === 'long';
    }
    $expected = (string) ob_get_clean();
    if ($isLong) {
        // Too much to compare, and no more likely to find something.
        continue;
    }
    if (!modes("random more {$i}", $pep, $expected)) {
        $place = sys_get_temp_dir() . "/pep-failed-{$seed}-{$share}";
        file_put_contents("{$place}.pep", $pep);
        file_put_contents("{$place}.php", "<?php\nnamespace More{$i};\n{$twin}");
        echo "  the program is {$place}.pep, and {$place}.php does the same\n";
        break;
    }
}
