<?php

declare(strict_types=1);

// Random programs with numbers and control flow, against PHP.

require __DIR__ . '/../support.php';

// Random programs, written in Pep and in PHP at once. Every number stays small enough not to overflow.
final class RandomProgram
{
    private int $names = 0;

    /** @return array{string, string} */
    public function make(): array
    {
        $functions = ['', ''];
        foreach ([0, 1, 2] as $f) {
            $scope = ['int' => ['a', 'b'], 'bool' => ['c'], 'mut' => []];
            [$first, $same] = $this->number($scope, 1, $f);
            $scope['int'][] = $scope['mut'][] = 'r';
            // It changes what may be on its way out.
            [$last, $after] = $this->block($scope, 1, $f);
            [$pep, $php] = $this->block($scope, 2, $f);
            [$x, $y] = $this->number($scope, 2, $f);
            $functions[0] .= "fn f{$f}(a: int, b: int, c: bool): int {\nlet mut r = {$first}\ndefer {\n{$last}r += 1\n}\n{$pep}if a > b { return b }\nif c { return r }\n{$x}\n}\n";
            $functions[1] .= "function f{$f}(\$a, \$b, \$c) {\n\$r = {$same};\ntry {\n{$php}if (\$a > \$b) return \$b;\nif (\$c) return \$r;\nreturn {$y};\n} finally {\n{$after}\$r += 1;\n}\n}\n";
        }
        [$pep, $php] = $this->block(['int' => [], 'bool' => [], 'mut' => []], 4, 3);

        return [$pep . $functions[0], $functions[1] . $php];
    }

    private function block(array $scope, int $depth, int $functions): array
    {
        $pep = $php = '';
        for ($i = mt_rand(1, 5); $i > 0; $i--) {
            $kind = mt_rand(0, $depth > 0 ? 9 : 5);
            [$n, $m] = $this->number($scope, 2, $functions);
            [$t, $u] = $this->truth($scope, 2, $functions);
            $id = 'v' . $this->names++;
            if ($kind <= 1) {
                $pep .= "let mut {$id} = {$n}\n";
                $php .= "\${$id} = {$m};\n";
                $scope['int'][] = $scope['mut'][] = $id;
            } elseif ($kind === 2) {
                $pep .= "let {$id} = {$t}\n";
                $php .= "\${$id} = {$u};\n";
                $scope['bool'][] = $id;
            } elseif ($kind === 3 || ($kind <= 5 && $scope['mut'] === [])) {
                $pep .= "print({$n})\nprint({$t})\n";
                $php .= "p({$m});\np({$u});\n";
            } elseif ($kind <= 5) {
                $v = $scope['mut'][array_rand($scope['mut'])];
                $pep .= $kind === 4 ? "{$v} = {$n}\n" : "{$v} += {$n}\n{$v} %= 1009\n";
                $php .= $kind === 4 ? "\${$v} = {$m};\n" : "\${$v} = (\${$v} + {$m}) % 1009;\n";
            } elseif ($kind <= 7) {
                [$a, $b] = $this->block($scope, $depth - 1, $functions);
                [$c, $d] = $this->block($scope, $depth - 1, $functions);
                $pep .= "if {$t} {\n{$a}} else {\n{$c}}\n";
                $php .= "if ({$u}) {\n{$b}} else {\n{$d}}\n";
            } else {
                $to = mt_rand(0, 4);
                $inner = $scope;
                $inner['int'][] = $id;
                [$a, $b] = $this->block($inner, $depth - 1, $functions);
                $leave = mt_rand(0, 1) ? 'break' : 'continue';
                [$c, $d] = $this->truth($inner, 1, $functions);
                if ($kind === 8) {
                    $pep .= "for {$id} in 0..{$to} {\nif {$c} { {$leave} }\n{$a}}\n";
                    $php .= "for (\${$id} = 0; \${$id} < {$to}; \${$id}++) {\nif ({$d}) {$leave};\n{$b}}\n";
                } else {
                    $pep .= "let mut {$id} = {$to}\nwhile {$id} > 0 {\n{$id} -= 1\nif {$c} { {$leave} }\n{$a}}\n";
                    $php .= "\${$id} = {$to};\nwhile (\${$id} > 0) {\n\${$id}--;\nif ({$d}) {$leave};\n{$b}}\n";
                    $scope['int'][] = $id;
                }
            }
        }

        return [$pep, $php];
    }

    /** Between -1009 and 1009. */
    private function number(array $scope, int $depth, int $functions): array
    {
        if ($depth === 0 || mt_rand(0, 3) === 0) {
            if ($scope['int'] !== [] && mt_rand(0, 2) > 0) {
                $name = $scope['int'][array_rand($scope['int'])];
                return [$name, "\${$name}"];
            }
            $value = mt_rand(-20, 20);
            return ["{$value}", "({$value})"];
        }
        [$a, $b] = $this->number($scope, $depth - 1, $functions);
        [$c, $d] = $this->number($scope, $depth - 1, $functions);
        [$t, $u] = $this->truth($scope, $depth - 1, $functions);
        $by = mt_rand(2, 9);
        switch (mt_rand(0, $functions > 0 ? 6 : 5)) {
            case 0: return ["(({$a} + {$c}) % 1009)", "(({$b} + {$d}) % 1009)"];
            case 1: return ["(({$a} - {$c}) % 1009)", "(({$b} - {$d}) % 1009)"];
            case 2: return ["(({$a} * {$c}) % 1009)", "(({$b} * {$d}) % 1009)"];
            case 3: return ["({$a} / {$by})", "intdiv({$b}, {$by})"];
            case 4: return ["-{$this->wrap($a)}", "-({$b})"];
            case 5: return ["(if {$t} { {$a} } else { {$c} })", "(({$u}) ? ({$b}) : ({$d}))"];
        }
        $f = mt_rand(0, $functions - 1);

        return ["f{$f}({$a}, {$c}, {$t})", "f{$f}({$b}, {$d}, {$u})"];
    }

    private function wrap(string $text): string
    {
        return "({$text})";
    }

    private function truth(array $scope, int $depth, int $functions): array
    {
        if ($depth === 0) {
            if ($scope['bool'] !== [] && mt_rand(0, 1)) {
                $name = $scope['bool'][array_rand($scope['bool'])];
                return [$name, "\${$name}"];
            }
            return mt_rand(0, 1) ? ['true', 'true'] : ['false', 'false'];
        }
        if (mt_rand(0, 2) > 0) {
            [$a, $b] = $this->number($scope, $depth - 1, $functions);
            [$c, $d] = $this->number($scope, $depth - 1, $functions);
            $sign = ['==', '!=', '<', '<=', '>', '>='][mt_rand(0, 5)];
            return ["({$a} {$sign} {$c})", "({$b} {$sign} {$d})"];
        }
        [$a, $b] = $this->truth($scope, $depth - 1, $functions);
        [$c, $d] = $this->truth($scope, $depth - 1, $functions);
        $sign = ['&&', '||', '==', '!='][mt_rand(0, 3)];

        return mt_rand(0, 4) === 0 ? ["!{$a}", "!{$b}"] : ["({$a} {$sign} {$c})", "({$b} {$sign} {$d})"];
    }
}

function p(int|bool|string $value): void
{
    echo is_bool($value) ? ($value ? 'true' : 'false') : $value, "\n";
}

for ($i = 0; $i < 300; $i++) {
    [$pep, $php] = (new RandomProgram())->make();
    // Functions of the same name in every program, so each gets a namespace of its own.
    ob_start();
    eval("namespace Random{$i};\nfunction p(\$v) { \\p(\$v); }\n{$php}");
    $expected = ob_get_clean();
    $actual = program($pep);
    same("random program {$i}", [$expected, '', 0], $actual);
    if ($actual !== [$expected, '', 0]) {
        echo $pep, "\n";
        break;
    }
}
