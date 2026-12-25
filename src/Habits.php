<?php

declare(strict_types=1);

namespace Pep;

/** How other languages calculate, and what Pep has for it. An unknown name is looked up here. */
final class Habits
{
    /** Functions of one number that are methods in Pep. */
    private const array METHODS = [
        'abs' => 'abs', 'fabs' => 'abs', 'floor' => 'floor', 'ceil' => 'ceil', 'round' => 'round', 'sqrt' => 'sqrt', 'exp' => 'exp', 'log' => 'log', 'ln' => 'log',
        'log10' => 'log10', 'log2' => 'log2', 'sin' => 'sin', 'cos' => 'cos', 'tan' => 'tan', 'atan' => 'atan', 'arctan' => 'atan',
        'is_nan' => 'isNan', 'isnan' => 'isNan', 'is_finite' => 'isFinite', 'isfinite' => 'isFinite',
        'intval' => 'toInt', 'int' => 'toInt', 'parseint' => 'toInt', 'trunc' => 'toInt', 'number' => 'toFloat', 'floatval' => 'toFloat', 'float' => 'toFloat',
        'doubleval' => 'toFloat', 'parsefloat' => 'toFloat', 'strval' => 'toString', 'str' => 'toString', 'string' => 'toString',
    ];

    /** What the types of other languages, as in `(int) x`, become. */
    public const array CASTS = [
        'int' => 'toInt()', 'integer' => 'toInt()', 'i32' => 'toInt()', 'i64' => 'toInt()', 'usize' => 'toInt()', 'u64' => 'toInt()',
        'float' => 'toFloat()', 'double' => 'toFloat()', 'f64' => 'toFloat()', 'f32' => 'toFloat()', 'number' => 'toFloat()', 'string' => 'toString()',
    ];

    /**
     * @param list<string> $values The arguments, as they can be written.
     * @return ?array{string, string} What is wrong, and what to write.
     */
    public static function call(string $function, array $values): ?array
    {
        $name = strtolower((string) preg_replace('/^math\./i', '', $function));
        [$x, $y, $z] = [...$values, 'x', 'y', 'z'];
        // Without arguments, or with too few, it is only about the form.
        $y = count($values) === 1 ? 'y' : $y;
        $method = self::METHODS[$name] ?? null;
        $isMethod = "Pep has no function `{$function}`. It is a method of the value.";
        if ($name === 'round' && count($values) > 1) {
            return ["Pep has no function `{$function}`. `format` gives a text with so many digits.", "{$x}.format({$y})"];
        }
        if (in_array($name, ['intval', 'int', 'parseint'], true) && count($values) > 1) {
            return [$isMethod, "{$x}.toInt({$y})"];
        }
        if ($name === 'log' && count($values) > 1) {
            return ["Pep has no function `{$function}`. For another base divide two logarithms.", "{$x}.log() / {$y}.log()"];
        }
        if ($method !== null) {
            return [$isMethod, "{$x}.{$method}()"];
        }

        return match ($name) {
            'min', 'max' => [$isMethod, count($values) > 2 ? "{$x}.{$name}({$y}).{$name}({$z})" : "{$x}.{$name}({$y})"],
            'pow', 'atan2' => [$isMethod, "{$x}.{$name}({$y})"],
            'number_format' => [$isMethod, "{$x}.format(" . (count($values) > 1 ? $y : '0') . ')'],
            'fmod' => ["Pep has no function `{$function}`, but `%`.", "{$x} % {$y}"],
            'intdiv' => ["Pep has no function `{$function}`. `/` of two `int`s gives an `int`.", "{$x} / {$y}"],
            'is_infinite', 'isinf' => ["Pep has no function `{$function}`.", "!{$x}.isFinite()"],
            'boolval', 'bool' => ["Pep has no function `{$function}`. A comparison gives a `bool`.", "{$x} != 0"],
            'dechex', 'hex' => [$isMethod, "{$x}.toString(16)"],
            'decbin', 'bin' => [$isMethod, "{$x}.toString(2)"],
            'hexdec' => [$isMethod, "{$x}.toInt(16)"],
            'bindec' => [$isMethod, "{$x}.toInt(2)"],
            'pi' => ['Pi is a value.', 'math.pi'],
            'hypot' => ["Pep has no function `{$function}`.", "({$x} * {$x} + {$y} * {$y}).sqrt()"],
            'deg2rad', 'radians' => ["Pep has no function `{$function}`.", "{$x} * math.pi / 180"],
            'rad2deg', 'degrees' => ["Pep has no function `{$function}`.", "{$x} * 180 / math.pi"],
            'asin' => ["Pep has no function `{$function}`.", "{$x}.atan2((1 - {$x} * {$x}).sqrt())"],
            'acos' => ["Pep has no function `{$function}`.", "(1 - {$x} * {$x}).sqrt().atan2({$x})"],
            'rand', 'mt_rand', 'random_int', 'random', 'randint' => ["Pep has no function `{$function}`.", count($values) === 2 ? "crypto.random({$x}, {$y})" : 'crypto.random(1, 6)'],
            default => null,
        };
    }

    /** @return ?array{string, string} For a value that has a name elsewhere, as `PHP_INT_MAX`. */
    public static function value(string $name): ?array
    {
        $write = match (strtolower($name)) {
            'php_int_max', 'int_max', 'maxint' => 'int.max',
            'php_int_min', 'int_min' => 'int.min',
            'int' => 'int.max',
            'm_pi', 'pi' => 'math.pi',
            'm_e' => 'math.e',
            'php_float_max', 'dbl_max', 'float' => '1.7976931348623157e308',
            default => null,
        };

        return match (true) {
            $write !== null => ["There is nothing called `{$name}`.", $write],
            in_array($name, ['NAN', 'NaN', 'nan', 'INF', 'inf', 'Infinity'], true) => ["There is nothing called `{$name}`. What may be missing is `none`, and `isNan()` and `isFinite()` ask about a `float`.", 'let best: float? = none'],
            in_array($name, ['PHP_FLOAT_EPSILON', 'EPSILON'], true) => ["There is nothing called `{$name}`. Say how close is close enough.", '(a - b).abs() < 0.000001'],
            default => null,
        };
    }

    /** The method that is meant by one of a number that Pep does not have. */
    public static function method(string $name, bool $isFloat, string $values): ?string
    {
        return match (strtolower($name)) {
            'tofixed', 'number_format', 'numberformat' => $isFloat ? 'format(' . ($values === '' ? '2' : $values) . ')' : null,
            'tostr', 'to_string', 'string', 'totext' => 'toString()',
            'toint', 'to_int', 'intval', 'trunc', 'truncate', 'int' => $isFloat ? 'toInt()' : null,
            'tofloat', 'to_float', 'todouble' => $isFloat ? null : 'toFloat()',
            'is_nan', 'isnan' => $isFloat ? 'isNan()' : null,
            'is_finite', 'isfinite', 'isinfinite', 'is_infinite' => $isFloat ? 'isFinite()' : null,
            'power', 'powi', 'powf' => 'pow(' . ($values === '' ? '2' : $values) . ')',
            'ln' => $isFloat ? 'log()' : null,
            'ceiling' => $isFloat ? 'ceil()' : null,
            'tohex' => $isFloat ? null : 'toString(16)',
            default => null,
        };
    }
}
