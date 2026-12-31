<?php

declare(strict_types=1);

namespace Pep;

use Pep\Ast\Binary;
use Pep\Ast\Block;
use Pep\Ast\Boolean;
use Pep\Ast\Call;
use Pep\Ast\CallValue;
use Pep\Ast\CatchFailures;
use Pep\Ast\Decimal;
use Pep\Ast\Declaration;
use Pep\Ast\Expression;
use Pep\Ast\Field;
use Pep\Ast\FunctionOf;
use Pep\Ast\IfElse;
use Pep\Ast\IfLet;
use Pep\Ast\Integer;
use Pep\Ast\Item;
use Pep\Ast\ListOf;
use Pep\Ast\MatchArm;
use Pep\Ast\MatchOn;
use Pep\Ast\MethodCall;
use Pep\Ast\Name;
use Pep\Ast\Negate;
use Pep\Ast\Node;
use Pep\Ast\Nothing;
use Pep\Ast\Parameter;
use Pep\Ast\Propagate;
use Pep\Ast\Range;
use Pep\Ast\StructOf;
use Pep\Ast\Text;
use Pep\Ast\VariantOf;

/** What to write in Pep for functions and methods that other languages have for numbers, text, lists and maps. */
final class Habits
{
    /** For `x => x + 1` and all other ways to write a function without a name. */
    public const array FUNCTION = ['A function without a name is written with `fn` and `{ }`.', 'fn(x) { x + 1 }'];

    /** Functions of PHP and Python: `$1` is the first value they get, and one that starts the text is what the method is of. */
    private const array CALLS = [
        'strlen' => '$1.len', 'count' => '$1.len', 'sizeof' => '$1.len', 'len' => '$1.len', 'mb_strlen' => '$1.charLen', 'iconv_strlen' => '$1.charLen',
        'mb_substr' => '$1.chars().slice($2).join("")',
        'strpos' => '$1.indexOf($2)', 'mb_strpos' => '$1.indexOf($2)', 'stripos' => '$1.lower().indexOf($2)', 'strrpos' => '$1.lastIndexOf($2)',
        'str_contains' => '$1.contains($2)', 'str_starts_with' => '$1.startsWith($2)', 'str_ends_with' => '$1.endsWith($2)',
        'str_replace' => '$3.replace($1, $2)', 'explode' => '$2.split($1)', 'implode' => '$2.join($1)', 'join' => '$2.join($1)', 'str_split' => '$1.chars()', 'mb_str_split' => '$1.chars()',
        'trim' => '$1.trim()', 'ltrim' => '$1.trimLeft()', 'rtrim' => '$1.trimRight()', 'chop' => '$1.trimRight()',
        'strtolower' => '$1.lower()', 'mb_strtolower' => '$1.lower()', 'strtoupper' => '$1.upper()', 'mb_strtoupper' => '$1.upper()',
        'str_repeat' => '$1.repeat($2)', 'str_pad' => '$1.padRight($2, $3)', 'mb_str_pad' => '$1.padRight($2, $3)', 'strrev' => '$1.reversed()', 'reversed' => '$1.reversed()',
        'ord' => '$1.byteAt(0)', 'chr' => '[$1].fromBytes()', 'mb_check_encoding' => '$1.isUtf8()',
        'htmlspecialchars' => '$1.escapeHtml()', 'htmlentities' => '$1.escapeHtml()',
        'rawurlencode' => '$1.urlEncode()', 'urlencode' => '$1.urlEncode()', 'encodeURIComponent' => '$1.urlEncode()',
        'rawurldecode' => '$1.urlDecode()', 'urldecode' => '$1.urlDecode()', 'decodeURIComponent' => '$1.urlDecode()',
        'base64_encode' => '$1.base64()', 'btoa' => '$1.base64()', 'base64_decode' => '$1.fromBase64()', 'atob' => '$1.fromBase64()',
        'bin2hex' => '$1.hex()', 'hex2bin' => '$1.fromHex()',
        'sprintf' => '"Hello {name}"', 'printf' => 'print("Hello {name}")',
        'strcmp' => '$1 == $2', 'empty' => '$1.len == 0', 'is_null' => '$1 == none', 'isset' => '$1 != none',
        'array_push' => '$1.push($2)', 'append' => '$1.push($2)', 'array_pop' => '$1.pop()', 'array_shift' => '$1.remove(0)', 'array_unshift' => '$1.insert(0, $2)',
        'in_array' => '$2.contains($1)', 'array_search' => '$2.indexOf($1)', 'array_keys' => '$1.keys()', 'array_values' => '$1.values()', 'array_key_exists' => '$2.has($1)',
        'array_sum' => '$1.sum()', 'array_unique' => '$1.unique()', 'array_reverse' => '$1.reversed()', 'array_merge' => '$1 + $2', 'array_replace' => '$1.merged($2)',
        'array_key_first' => '$1.keys().first()', 'array_key_last' => '$1.keys().last()', 'array_first' => '$1.first()', 'array_last' => '$1.last()',
        'sort' => '$1 = $1.sorted()', 'rsort' => '$1 = $1.sorted().reversed()', 'sorted' => '$1.sorted()', 'range' => '0..10',
        'array_map' => '$2.map($1)', 'array_filter' => '$1.filter($2)', 'array_any' => '$1.any($2)', 'array_all' => '$1.all($2)', 'array_find' => '$1.find($2)', 'map' => '$2.map($1)', 'filter' => '$2.filter($1)',
        'array_reduce' => 'for item in $1 {', 'array_walk' => 'for item in $1 {', 'reduce' => 'for item in $2 {', 'usort' => '$1 = $1.sorted(fn(a, b) { a < b })', 'uasort' => 'for key in $1.keys().sorted() {', 'uksort' => 'for key in $1.keys().sorted() {',
        'json_encode' => 'json.write($1)', 'json_decode' => 'json.read($1)?', 'json_validate' => 'json.valid($1)', 'sleep' => 'time.sleep($1)',
        'fsockopen' => 'net.connect($1, $2)?', 'file_get_contents' => 'file.read($1)?', 'file_put_contents' => 'file.write($1, $2)?', 'file_exists' => 'file.exists($1)', 'is_file' => 'file.exists($1)', 'unlink' => 'file.delete($1)?',
        'mkdir' => 'file.makeFolder($1)?', 'rename' => 'file.rename($1, $2)?', 'scandir' => 'file.list($1)?',
        'time' => 'time.now()', 'var_dump' => 'print($1)', 'print_r' => 'print($1)', 'println' => 'print($1)', 'await' => 'async.wait($1)', 'die' => 'program.exit(1)', 'exit' => 'program.exit(1)', 'panic' => 'program.mistake($1)', 'getenv' => 'program.env($1)', 'fgetcsv' => 'csv.fields($1)?', 'str_getcsv' => 'csv.fields($1)?', 'fputcsv' => 'print(csv.line($2))', 'parse_url' => 'url.parse($1)?', 'http_build_query' => 'url.query($1)', 'getopt' => 'program.options(program.args(), "show FILE")',
        'eprint' => 'program.warn($1)', 'eprintln' => 'program.warn($1)', 'error_log' => 'program.warn($1)', 'is_dir' => 'file.isFolder($1)', 'is_link' => 'file.isLink($1)', 'filesize' => 'file.size($1)?', 'filemtime' => 'file.changed($1)?', 'fileperms' => 'file.mode($1)?', 'chmod' => 'file.setMode($1, "600")?',
    ];

    /** Of a string: `$0` is what the method is of. */
    private const array OF_STRING = [
        'length' => '$0.len', 'size' => '$0.len', 'count' => '$0.len', 'substring' => '$0.slice($all)', 'sub' => '$0.slice($all)', 'includes' => '$0.contains($1)', 'include' => '$0.contains($1)', 'has' => '$0.contains($1)',
        'find' => '$0.indexOf($1)', 'search' => '$0.indexOf($1)', 'position' => '$0.indexOf($1)', 'rfind' => '$0.lastIndexOf($1)', 'index' => '$0.indexOf($1)',
        'toUpperCase' => '$0.upper()', 'toUpper' => '$0.upper()', 'to_uppercase' => '$0.upper()', 'uppercase' => '$0.upper()', 'toLowerCase' => '$0.lower()', 'toLower' => '$0.lower()', 'to_lowercase' => '$0.lower()', 'lowercase' => '$0.lower()',
        'strip' => '$0.trim()', 'trimStart' => '$0.trimLeft()', 'trim_start' => '$0.trimLeft()', 'ltrim' => '$0.trimLeft()', 'lstrip' => '$0.trimLeft()', 'trimEnd' => '$0.trimRight()', 'trim_end' => '$0.trimRight()', 'rtrim' => '$0.trimRight()', 'rstrip' => '$0.trimRight()',
        'padStart' => '$0.padLeft($1, $2)', 'rjust' => '$0.padLeft($1, $2)', 'padEnd' => '$0.padRight($1, $2)', 'ljust' => '$0.padRight($1, $2)', 'zfill' => '$0.padLeft($1, "0")',
        'replaceAll' => '$0.replace($1, $2)', 'starts_with' => '$0.startsWith($1)', 'startswith' => '$0.startsWith($1)', 'ends_with' => '$0.endsWith($1)', 'endswith' => '$0.endsWith($1)',
        'reverse' => '$0.reversed()', 'rev' => '$0.reversed()', 'charCodeAt' => '$0.byteAt($1)', 'getUint8' => '$0.byteAt($1)', 'getUint16' => '$0.bigEndianAt($1, 2)', 'getUint32' => '$0.bigEndianAt($1, 4)', 'readUInt16BE' => '$0.bigEndianAt($1, 2)', 'readUInt32BE' => '$0.bigEndianAt($1, 4)', 'codePointAt' => '$0.byteAt($1)', 'splitlines' => '$0.lines()', 'toArray' => '$0.chars()', 'characters' => '$0.chars()',
        'concat' => '$0 + $1', 'append' => '$0 += $1', 'push' => '$0 += $1', 'push_str' => '$0 += $1', 'isEmpty' => '$0.len == 0', 'is_empty' => '$0.len == 0', 'empty' => '$0.len == 0', 'equals' => '$0 == $1',
        'parseInt' => '$0.toInt()', 'toFloatOrNull' => '$0.toFloat()', 'toNumber' => '$0.toFloat()', 'parse' => '$0.toInt()', 'toBase64' => '$0.base64()', 'toHex' => '$0.hex()', 'encode' => '$0.urlEncode()', 'decode' => '$0.urlDecode()', 'toBytes' => '$0.bytes()', 'as_bytes' => '$0.bytes()', 'escape' => '$0.escapeHtml()',
        'clear' => '$0 = ""', 'map' => '$0.chars().map($1)', 'filter' => '$0.chars().filter($1)', 'any' => '$0.chars().any($1)', 'all' => '$0.chars().all($1)',
    ];

    private const array OF_LIST = [
        'length' => '$0.len', 'size' => '$0.len', 'count' => '$0.len', 'append' => '$0.push($1)', 'add' => '$0.push($1)', 'push_back' => '$0.push($1)', 'concat' => '$0 + $1', 'extend' => '$0 += $1', 'merge' => '$0 + $1', 'merged' => '$0 + $1', 'addAll' => '$0 += $1',
        'includes' => '$0.contains($1)', 'include' => '$0.contains($1)', 'has' => '$0.contains($1)', 'index' => '$0.indexOf($1)', 'position' => '$0.indexOf($1)', 'reverse' => '$0 = $0.reversed()', 'rev' => '$0.reversed()',
        'shift' => '$0.remove(0)', 'unshift' => '$0.insert(0, $1)', 'prepend' => '$0.insert(0, $1)', 'delete' => '$0.remove($1)', 'removeAt' => '$0.remove($1)', 'remove_at' => '$0.remove($1)', 'del' => '$0.remove($1)', 'splice' => '$0.remove($1)', 'at' => '$0.get($1)',
        'distinct' => '$0.unique()', 'uniq' => '$0.unique()', 'dedup' => '$0.unique()', 'isEmpty' => '$0.len == 0', 'is_empty' => '$0.len == 0', 'empty' => '$0.len == 0', 'subarray' => '$0.slice($all)', 'copy' => 'let other = $0', 'clone' => 'let other = $0',
        'enumerate' => 'for i, item in $0 {', 'entries' => 'for i, item in $0 {', 'iter' => 'for item in $0 {', 'implode' => '$0.join($1)', 'toString' => '$0.join(", ")', 'toText' => '$0.join(", ")', 'set' => '$0[$1] = $2',
        'some' => '$0.any($1)', 'exists' => '$0.any($1)', 'every' => '$0.all($1)', 'where' => '$0.filter($1)', 'select' => '$0.map($1)', 'detect' => '$0.find($1)', 'findLast' => '$0.reversed().find($1)',
        'forEach' => 'for item in $0 {', 'for_each' => 'for item in $0 {', 'each' => 'for item in $0 {', 'reduce' => 'for item in $0 {', 'fold' => 'for item in $0 {', 'flatMap' => 'for item in $0 {', 'flat_map' => 'for item in $0 {',
        'findIndex' => 'for i, item in $0 {', 'find_index' => 'for i, item in $0 {', 'groupBy' => '(groups[item...] ?? []).push(item)', 'group_by' => '(groups[item...] ?? []).push(item)',
    ];

    /** All of these are `sorted` with a function. */
    private const array SORTS = ['sort', 'sorted', 'sortBy', 'sort_by', 'sortedBy', 'sorted_by', 'sortWith', 'usort', 'orderBy', 'order_by'];

    private const string OVER_MAP = 'for key, value in $0 {';

    private const array OF_MAP = [
        'length' => '$0.len', 'size' => '$0.len', 'count' => '$0.len', 'merge' => '$0.merged($1)', 'update' => '$0 = $0.merged($1)', 'extend' => '$0 = $0.merged($1)', 'putAll' => '$0 = $0.merged($1)',
        'items' => 'for key, value in $0 {', 'entries' => 'for key, value in $0 {', 'iter' => 'for key, value in $0 {', 'isEmpty' => '$0.len == 0', 'is_empty' => '$0.len == 0', 'empty' => '$0.len == 0', 'copy' => 'let other = $0', 'clone' => 'let other = $0',
        'pop' => '$0.remove($1)', 'contains_key' => '$0.has($1)', 'hasKey' => '$0.has($1)', 'sorted' => '$0.keys().sorted()', 'first' => '$0.values().first()', 'last' => '$0.values().last()', 'sum' => '$0.values().sum()',
        'map' => self::OVER_MAP, 'filter' => self::OVER_MAP, 'find' => self::OVER_MAP, 'any' => self::OVER_MAP, 'all' => self::OVER_MAP, 'reduce' => self::OVER_MAP, 'forEach' => self::OVER_MAP, 'each' => self::OVER_MAP,
    ];

    /** Numbers: functions of one of them that are methods in Pep. In small letters, as the languages differ in that. */
    private const array CALLS_OF_NUMBERS = [
        'abs' => 'abs', 'fabs' => 'abs', 'floor' => 'floor', 'ceil' => 'ceil', 'round' => 'round', 'sqrt' => 'sqrt', 'exp' => 'exp', 'log' => 'log', 'ln' => 'log',
        'log10' => 'log10', 'log2' => 'log2', 'sin' => 'sin', 'cos' => 'cos', 'tan' => 'tan', 'atan' => 'atan', 'arctan' => 'atan',
        'is_nan' => 'isNan', 'isnan' => 'isNan', 'is_finite' => 'isFinite', 'isfinite' => 'isFinite',
        'intval' => 'toInt', 'int' => 'toInt', 'parseint' => 'toInt', 'trunc' => 'toInt', 'number' => 'toFloat', 'floatval' => 'toFloat', 'float' => 'toFloat',
        'doubleval' => 'toFloat', 'parsefloat' => 'toFloat', 'strval' => 'toString', 'str' => 'toString', 'string' => 'toString',
    ];

    /** Numbers: what the types of other languages, as in `(int) x`, become. */
    public const array CASTS = [
        'int' => 'toInt()', 'integer' => 'toInt()', 'i32' => 'toInt()', 'i64' => 'toInt()', 'usize' => 'toInt()', 'u64' => 'toInt()',
        'float' => 'toFloat()', 'double' => 'toFloat()', 'f64' => 'toFloat()', 'f32' => 'toFloat()', 'number' => 'toFloat()', 'string' => 'toString()',
    ];

    /** What is called and has no value after it, for who leaves out the brackets. */
    private const array WITHOUT_VALUES = [
        'string' => ['trim', 'trimLeft', 'trimRight', 'lower', 'upper', 'toInt', 'toFloat', 'chars', 'bytes', 'lines', 'reversed', 'base64', 'fromBase64', 'hex', 'fromHex', 'urlEncode', 'urlDecode', 'escapeHtml', 'isUtf8'],
        'list' => ['first', 'last', 'pop', 'sorted', 'reversed', 'unique', 'sum', 'min', 'max', 'clear', 'fromBytes'],
        'map' => ['keys', 'values', 'clear'],
    ];

    /**
     * For a function that Pep does not have.
     *
     * @param list<Expression> $arguments
     */
    public static function call(string $name, array $arguments, Position $position, ?Type $first = null): ?Problem
    {
        // A text may be no number, and then there is nothing: other languages give 0.
        $method = self::CALLS_OF_NUMBERS[strtolower($name)] ?? null;
        if ($first === Type::string() && ($method === 'toInt' || $method === 'toFloat') && strtolower($name) !== 'trunc') {
            return new Problem($position, "Pep has no function `{$name}`. It is a method of the value, and gives nothing for a text that is no number.", self::calculated($arguments[0]) . ".{$method}() ?? " . ($method === 'toInt' ? '0' : '0.0'));
        }
        if ($first !== null && in_array($name, ['var_dump', 'print_r'], true) && $first->function === null && !$first->isNumber() && $first !== Type::string() && $first !== Type::bool()) {
            return new Problem($position, "There is no function `{$name}`. `print` takes a text, a number or a bool, and `json.write` makes a text of all else.", 'print(json.write(' . self::text($arguments[0]) . '))');
        }
        // Of one value they are about a list: `max(l)`. With more, and for all else that calculates, about numbers.
        $ofList = count($arguments) === 1 && preg_match('/^(?:math\.)?(min|max)$/i', $name, $found) === 1 ? strtolower($found[1]) : null;
        $habit = $ofList === null ? self::ofNumbers($name, array_map(self::calculated(...), $arguments)) : null;
        if ($habit !== null) {
            return new Problem($position, ...$habit);
        }
        $given = array_map(self::text(...), $arguments);
        $write = match (true) {
            $name === 'substr' || $name === 'array_slice' => self::filled('$1.slice(' . self::fromAndLength($arguments, 1) . ')', '', $given),
            $ofList !== null => self::filled("\$1.{$ofList}()", '', $given),
            default => isset(self::CALLS[$name]) ? self::filled(self::CALLS[$name], '', $given) : null,
        };

        return $write === null ? null : new Problem($position, "There is no function `{$name}`.", $write);
    }

    /**
     * For a method that this type does not have: what to write instead.
     *
     * @param list<Expression> $arguments
     */
    public static function method(Type $type, Expression $object, string $name, array $arguments): ?string
    {
        if ($type->isNumber()) {
            return self::methodOfNumber($name, $type === Type::float(), implode(', ', array_map(self::calculated(...), $arguments)));
        }
        if ($type === Type::bool()) {
            return $name === 'toInt' ? 'if ' . self::calculated($object) . ' { 1 } else { 0 }' : null;
        }
        $self = $object instanceof Range ? self::owner($object) : self::text($object);
        $given = array_map(self::text(...), $arguments);
        if ($name === 'substr' && $type === Type::string()) {
            return self::filled('$0.slice(' . self::fromAndLength($arguments, 0) . ')', $self, $given);
        }
        if ($type === Type::string() && in_array($name, ['charAt', 'char_at', 'at', 'get'], true)) {
            return self::character($object, $arguments[0] ?? null);
        }
        if ($type->item !== null && in_array($name, self::SORTS, true)) {
            return self::filled('$0.sorted(' . self::less($type->item) . ')', $self, []);
        }
        if ($type->item !== null && $name === 'count' && $arguments !== []) {
            return self::filled('$0.filter($1).len', $self, $given);
        }
        // Not what this list or map cannot do either: only texts are joined, and only numbers and texts have an order or a sum.
        $isPlain = $type->item !== null && ($type->item->isNumber() || $type->item === Type::string());
        if (($type->item !== null && $type->key === null && ((in_array($name, ['implode', 'toString', 'toText'], true) && $type->item !== Type::string()) || (in_array($name, ['distinct', 'uniq', 'dedup'], true) && !$isPlain)))
            || ($type->key !== null && $name === 'sum' && $type->value?->isNumber() !== true)) {
            return null;
        }
        $write = (match (true) {
            $type === Type::string() => self::OF_STRING,
            $type->item !== null => self::OF_LIST,
            $type->key !== null => self::OF_MAP,
            default => [],
        })[$name] ?? null;

        return $write === null ? null : self::filled($write, $self, $given);
    }

    /**
     * A function of this type: without a name, or as the declaration of one with this name.
     */
    public static function example(Type $function, ?string $name): string
    {
        $parameters = [];
        foreach ($function->function->parameters ?? [] as $index => $type) {
            // `request: http.Request`, and else a, b, c.
            $of = $type->isStruct ? lcfirst((string) preg_replace('/^.*\./', '', $type->name)) : '';
            $of = $of === '' || isset($parameters[$of]) ? chr(ord('a') + $index % 26) : $of;
            $parameters[$of] = "{$of}: {$type->name}";
        }
        if ($name === null) {
            return 'fn(' . implode(', ', array_keys($parameters)) . ') { ... }';
        }

        return "fn {$name}(" . implode(', ', $parameters) . ')' . self::behind($function) . ' {';
    }

    /** What stands behind the `)` of a function of this type: `: int fails Problems`. */
    public static function behind(Type $function): string
    {
        $rest = substr($function->name, strlen('fn(' . implode(', ', array_map(static fn(Type $type): string => $type->name, $function->function->parameters ?? [])) . ')'));
        if (isset(Type::$failing[$function->name])) {
            // `fails Problems`, and not all that are in it.
            $rest = substr($rest, 0, -strlen(implode(', ', array_keys($function->function->fails ?? [])))) . Type::$failing[$function->name];
        }

        return $rest;
    }

    /**
     * Names for the parameters of a function without a name. The type that is wanted has none, so they are those that it has
     * already, then `request` for the only `http.Request`, and else a, b, c.
     *
     * @param list<Type> $types
     * @param list<string> $names
     * @return list<string>
     */
    public static function parameters(array $types, array $names): array
    {
        $names = array_slice($names, 0, count($types));
        for ($index = count($names); $index < count($types); $index++) {
            $type = $types[$index];
            $of = $type->isStruct && count(array_keys($types, $type, true)) === 1 ? lcfirst((string) preg_replace('/^.*\.|<.*$/', '', $type->name)) : '';
            $free = array_diff(array_slice(range('a', 'z'), $index), $names);
            $names[] = $of === '' || in_array($of, $names, true) ? reset($free) : $of;
        }

        return $names;
    }

    /** What `sorted` can get for a list of these, by the first field that has an order. */
    public static function less(Type $item): string
    {
        $field = array_find_key($item->fields, static fn(array $field): bool => $field['type']->isNumber() || $field['type'] === Type::string());
        $of = $field === null ? '' : ".{$field}";

        return $field === null && !$item->isNumber() && $item !== Type::string() ? 'fn(a, b) { ... }' : "fn(a, b) { a{$of} < b{$of} }";
    }

    /** `s.trim` for `s.trim()`, and `s.length`. */
    public static function field(Type $type, string $name): ?string
    {
        $kind = $type === Type::string() ? 'string' : ($type->item !== null ? 'list' : ($type->key !== null ? 'map' : ''));

        return match (true) {
            $kind === '' => null,
            in_array($name, ['length', 'size', 'count'], true) => 'len',
            in_array($name, self::WITHOUT_VALUES[$kind], true) => "{$name}()",
            default => null,
        };
    }

    /**
     * `"Hello $name"` as it is written here, or only the value where the text is long.
     *
     * @param \Closure(string): bool $isThere Whether there is a variable with this name.
     */
    public static function withBraces(Text $text, \Closure $isThere): string
    {
        $value = '';
        $all = '';
        foreach ($text->parts as $part) {
            if (!is_string($part)) {
                $all .= '{' . self::calculated($part) . '}';
                continue;
            }
            $part = strtr($part, ['\\' => '\\\\', '"' => '\"', '{' => '\{', "\n" => '\n', "\t" => '\t', "\r" => '\r']);
            $all .= preg_replace_callback('/\$([A-Za-z_]\w*)((?:->[A-Za-z_]\w*)*)/', static function (array $found) use ($isThere, &$value): string {
                if (!$isThere($found[1])) {
                    return $found[0];
                }
                $one = '{' . $found[1] . str_replace('->', '.', $found[2]) . '}';
                $value = $value === '' ? $one : $value;

                return $one;
            }, $part);
        }

        return match (true) {
            strlen((string) $text->quote) > 1 => $value,
            strlen($all) > 60 || str_contains($all, '...') => "\"{$value}\"",
            default => "\"{$all}\"",
        };
    }

    /**
     * `head["Accept"]`: a text has no keys. What a request has as one text is read by a function.
     *
     * @param bool $isOfRequest Whether it is a field of an `http.Request`.
     */
    public static function keyOfText(Item $node, bool $isOfRequest): Problem
    {
        $of = $node->list;
        $name = ($isOfRequest && $of instanceof Field) || ($of instanceof Name && $of->name === 'head') ? $of->name : '';
        $request = $of instanceof Field ? self::owner($of->object) : 'request';
        $key = self::text($node->index);
        $write = match ($name) {
            'head' => "http.header({$request}, {$key})",
            'query' => 'http.values(' . self::text($of) . ")[{$key}]",
            'body' => "http.fields({$request})[{$key}]",
            default => null,
        };

        return new Problem($node->position, 'Only a map has keys, and this is a `string`. ' . match ($name) {
            'head' => '`http.header` reads one header of a request.',
            'query' => '`http.values` makes a map of a query.',
            'body' => '`http.fields` makes a map of the form that a request has sent.',
            default => 'A text has `slice(from, to)` for a part of it, by numbers, and `indexOf(part)` for where something starts.',
        }, $write);
    }

    /** `names[0..2]`, as in Rust. */
    public static function partOf(Expression $list, Range $part): Problem
    {
        return new Problem($part->position, 'Between `[ ]` stands one place. A part comes from `slice(from, to)`, also without the item at `to`.', self::owner($list) . '.slice(' . self::calculatedAlone($part->from) . ', ' . self::calculatedAlone($part->to) . ')');
    }

    /** `s[0]`: a character has no type of its own, so it is a short string. */
    public static function character(Expression $string, ?Expression $at): string
    {
        $from = $at === null ? '...' : self::text($at);
        $to = match (true) {
            // The last one goes up to the end.
            $from === '-1' => null,
            $at instanceof Integer => (string) ($at->value + 1),
            $from === '...' => '...',
            default => "{$from} + 1",
        };

        return self::filled('$0.slice(' . $from . ($to === null ? ')' : ", {$to})"), self::text($string), []);
    }

    /**
     * PHP says how long a part is, and Pep where it ends.
     *
     * @param list<Expression> $arguments
     */
    private static function fromAndLength(array $arguments, int $first): string
    {
        $from = $arguments[$first] ?? null;
        $length = $arguments[$first + 1] ?? null;
        if ($from === null || $length === null) {
            return $from === null ? '...' : self::text($from);
        }
        [$a, $b] = [self::text($from), self::text($length)];

        return match (true) {
            // One below 0 counts from the end in both.
            $a === '0', $b[0] === '-' => "{$a}, {$b}",
            // One that ends at the end.
            $from instanceof Integer && $length instanceof Integer && $from->value < 0 && $from->value + $length->value >= 0 => $a,
            $from instanceof Integer && $length instanceof Integer => "{$a}, " . ($from->value + $length->value),
            default => "{$a}, {$a} + {$b}",
        };
    }

    /** @param list<string> $given */
    private static function filled(string $write, string $self, array $given): string
    {
        $values = [$self, ...$given];

        return (string) preg_replace_callback('/\$(\d|all)(\.?)/', static function (array $found) use ($values, $given): string {
            $value = $found[1] === 'all' ? implode(', ', $given) : $values[(int) $found[1]] ?? '...';

            // Before a dot, three more would be hard to read.
            return ($found[2] !== '' && str_starts_with($value, '...') ? '(...)' . substr($value, 3) : $value) . $found[2];
        }, $write);
    }

    /** An expression as it was written, if it is a short one. */
    public static function text(?Expression $node): string
    {
        return ($node === null ? null : Constants::nameOf($node)) ?? match (true) {
            $node instanceof Name => $node->name,
            $node instanceof Integer => (string) $node->value,
            $node instanceof Field => self::owner($node->object) . ".{$node->name}",
            $node instanceof Item => self::owner($node->list) . '[' . self::text($node->index) . ']',
            $node instanceof Call => ($node->name ?? $node->function) . ($node->arguments === [] ? '()' : '(...)'),
            $node instanceof MethodCall => self::owner($node->object) . ".{$node->method}" . ($node->arguments === [] ? '()' : '(...)'),
            $node instanceof StructOf => $node->struct . ($node->isBare ? '' : ($node->fields === [] && $node->from === null ? ' { }' : ' { ... }')),
            $node instanceof VariantOf => "{$node->enum}.{$node->variant}" . ($node->fields === [] ? '' : ' { ... }'),
            $node instanceof Propagate => self::text($node->call) . '?',
            $node instanceof Range => self::calculatedAlone($node->from) . '..' . self::calculatedAlone($node->to),
            $node instanceof FunctionOf => 'fn(' . implode(', ', array_map(static fn(Parameter $parameter): string => $parameter->name, $node->parameters)) . ') { ... }',
            $node instanceof Text && count($node->parts) < 2 && is_string($node->parts[0] ?? '') && strlen($node->parts[0] ?? '') < 30
                => '"' . strtr($node->parts[0] ?? '', ['\\' => '\\\\', '"' => '\"', '{' => '\{', "\n" => '\n', "\t" => '\t', "\r" => '\r']) . '"',
            default => '...',
        };
    }

    /** The same before a point or a bracket, where three more points would be hard to read. */
    public static function owner(Expression $node): string
    {
        $text = self::text($node);
        if ($node instanceof Range) {
            return "({$text})";
        }

        return str_starts_with($text, '...') ? '(...)' . substr($text, 3) : $text;
    }

    /** A value as a text, in a text or by itself. */
    public static function asText(Expression $node): string
    {
        $text = self::calculated($node);
        $text = $node instanceof Binary ? substr($text, 1, -1) : $text;

        return match (true) {
            Constants::nameOf($node) !== null => "\"{{$text}}\"",
            $node instanceof Integer, $node instanceof Decimal => "\"{$text}\"",
            // Nothing in a text starts with one.
            str_contains($text, '"') => self::calculated($node) . '.toString()',
            str_contains($text, '...') => '"{...}"',
            default => "\"{{$text}}\"",
        };
    }

    /** Like text(), but with what is calculated: `(a - 1)` in place of three dots. */
    public static function calculated(Expression $node): string
    {
        return Constants::nameOf($node) ?? match (true) {
            $node instanceof Decimal => var_export($node->value, true),
            $node instanceof Boolean => $node->value ? 'true' : 'false',
            $node instanceof Binary => '(' . self::calculated($node->left) . " {$node->operator->value} " . self::calculated($node->right) . ')',
            $node instanceof Negate => '(-' . self::calculated($node->operand) . ')',
            $node instanceof MethodCall => self::calculated($node->object) . ".{$node->method}(" . implode(', ', array_map(self::calculated(...), $node->arguments)) . ')',
            default => ($text = self::text($node)) === '...' ? '(...)' : $text,
        };
    }

    /** The same without parentheses around all of it. */
    private static function calculatedAlone(Expression $node): string
    {
        $text = self::calculated($node);

        return $node instanceof Binary ? substr($text, 1, -1) : $text;
    }

    // Numbers

    /**
     * A function that calculates.
     *
     * @param list<string> $values The arguments, as they can be written.
     * @return ?array{string, string} What is wrong, and what to write.
     */
    private static function ofNumbers(string $function, array $values): ?array
    {
        $name = strtolower((string) preg_replace('/^math\./i', '', $function));
        [$x, $y, $z] = [...$values, 'x', 'y', 'z'];
        // Without arguments, or with too few, it is only about the form.
        $y = count($values) === 1 ? 'y' : $y;
        $method = self::CALLS_OF_NUMBERS[$name] ?? null;
        if ($name === 'define') {
            return ['What never changes, and every function sees, is a `const` at the top level of a file.', 'const limit = 100'];
        }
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
            'e' => $name === $function ? null : ["`{$function}` is a value.", 'math.e'],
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
    private static function methodOfNumber(string $name, bool $isFloat, string $values): ?string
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

    /** @return list<Position> Where the values stand that this one can be: what is written as its type is that of each. */
    private static function givers(?Node $value): array
    {
        $last = static fn(?Block $block): ?Node => $block?->statements[count($block->statements) - 1] ?? null;

        return $value === null ? [] : [$value->position, ...match (true) {
            $value instanceof Propagate, $value instanceof CatchFailures => self::givers($value->call),
            $value instanceof IfElse, $value instanceof IfLet => [...self::givers($last($value->then)), ...self::givers($last($value->else))],
            $value instanceof MatchOn => array_merge(...array_map(static fn(MatchArm $arm): array => self::givers($last($arm->body)), $value->arms)),
            default => [],
        }];
    }

    /** All of a value, with what a call gets, unless that is long. */
    private static function whole(Expression $node): string
    {
        $values = static function (array $values): string {
            $all = implode(', ', array_map(static fn(Expression $one): string => $one instanceof Call || $one instanceof MethodCall || $one instanceof ListOf ? self::whole($one) : (str_contains($text = self::calculatedAlone($one), '(...)') ? '...' : $text), $values));

            return strlen($all) > 60 ? '...' : $all;
        };

        return match (true) {
            $node instanceof Propagate => self::whole($node->call) . '?',
            $node instanceof CatchFailures => self::whole($node->call) . ' catch { ... }' . ($node->passesOn === null ? '' : '?'),
            $node instanceof Call => ($node->name ?? $node->function) . "({$values($node->arguments)})",
            $node instanceof MethodCall => self::owner($node->object) . ".{$node->method}({$values($node->arguments)})",
            $node instanceof IfElse, $node instanceof IfLet => 'if ... {',
            $node instanceof MatchOn => 'match ... {',
            $node instanceof Nothing => 'none',
            $node instanceof ListOf => "[{$values($node->items)}]",
            default => self::calculatedAlone($node),
        };
    }

    private const string UNTYPED = ' is, so it needs a type, or what this is a part of does.';

    /** A parameter of a function without a name, where nothing around that says what it gets. */
    public static function untyped(Parameter $parameter, string $type = '...', bool $isPart = false): Problem
    {
        return new Problem($parameter->position, "Nothing here says what `{$parameter->name}`" . ($isPart ? self::UNTYPED : ' is, so it needs a type.'), "{$parameter->name}: {$type}");
    }

    /**
     * The same in a part of what a variable gets: when the type of that is written, all in it follows. And where its own type
     * has to be written, what to write is this line, with the name and the value that it has.
     *
     * @param \Closure(): string $guessed Its type, if what is asked of it later tells, or three dots.
     */
    public static function typeOfVariable(Declaration $node, Problem $problem, \Closure $guessed): Problem
    {
        if ($node->type === null && $problem->type !== null && in_array($problem->of ?? $problem->position, self::givers($node->value), true)) {
            $value = self::whole($node->value);
            $value .= str_ends_with((string) $problem->write, '?') && ($node->value instanceof Call || $node->value instanceof MethodCall) ? '?' : '';
            $type = $problem->type === '...' ? $guessed() : $problem->type;
            return new Problem($problem->position, $problem->getMessage(), ($node->changes ? 'let mut ' : 'let ') . "{$node->name}: {$type} = {$value}");
        }
        if ($node->type !== null || !str_ends_with($problem->getMessage(), self::UNTYPED)) {
            return $problem;
        }

        return new Problem($problem->position, substr($problem->getMessage(), 0, -strlen(self::UNTYPED)) . " is. Write the type of `{$node->name}`, and it follows from that.", ($node->changes ? 'let mut ' : 'let ') . "{$node->name}: ... =");
    }
}
