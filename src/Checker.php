<?php

declare(strict_types=1);

namespace Pep;

use Pep\Ast\Assert;
use Pep\Ast\AssertFails;
use Pep\Ast\Assignment;
use Pep\Ast\Binary;
use Pep\Ast\Block;
use Pep\Ast\Boolean;
use Pep\Ast\Call;
use Pep\Ast\CallValue;
use Pep\Ast\CatchArm;
use Pep\Ast\CatchFailures;
use Pep\Ast\Compare;
use Pep\Ast\Decimal;
use Pep\Ast\Declaration;
use Pep\Ast\Defer;
use Pep\Ast\EnumDeclaration;
use Pep\Ast\Expression;
use Pep\Ast\Fail;
use Pep\Ast\Field;
use Pep\Ast\ForItem;
use Pep\Ast\ForRange;
use Pep\Ast\FunctionDeclaration;
use Pep\Ast\FunctionOf;
use Pep\Ast\IfElse;
use Pep\Ast\IfLet;
use Pep\Ast\Integer;
use Pep\Ast\Invert;
use Pep\Ast\Item;
use Pep\Ast\Leave;
use Pep\Ast\ListOf;
use Pep\Ast\MapOf;
use Pep\Ast\Logic;
use Pep\Ast\MatchArm;
use Pep\Ast\MatchOn;
use Pep\Ast\MethodCall;
use Pep\Ast\Name;
use Pep\Ast\Negate;
use Pep\Ast\Node;
use Pep\Ast\Not;
use Pep\Ast\Nothing;
use Pep\Ast\OrElse;
use Pep\Ast\Parameter;
use Pep\Ast\Pattern;
use Pep\Ast\Propagate;
use Pep\Ast\Range;
use Pep\Ast\ReturnResult;
use Pep\Ast\StructDeclaration;
use Pep\Ast\StructOf;
use Pep\Ast\Test;
use Pep\Ast\Text;
use Pep\Ast\TypeDeclaration;
use Pep\Ast\TypeName;
use Pep\Ast\VariantOf;
use Pep\Ast\WhileLoop;

/** Gives every expression a type, and refuses programs that mean nothing. For one with a `T` there is GenericChecker. */
class Checker
{
    private const int MAX_PARAMETERS = 100;

    /** Who takes what a struct of a type with a `T` has its other fields from. */
    protected const string BEHIND = 'What stands behind `...`';

    /** Of a struct, and the variants of an enum. With more, compiling takes minutes and all memory. */
    private const int MAX_FIELDS = 5000;

    /** The methods that change what they are of. All others only give something. */
    private const array CHANGING = ['push', 'pop', 'remove', 'insert', 'clear'];

    /** @var list<Problem> */
    public array $problems = [];

    /** @var \SplObjectStorage<Expression, Type> */
    protected \SplObjectStorage $types;

    /** @var \SplObjectStorage<Expression, Type> A `string` where a `string?` is wanted becomes one: the wanted types. */
    private \SplObjectStorage $wrapped;

    /** @var \SplObjectStorage<Expression, string> The functions that stand for themselves as a value, and what each is called. */
    protected \SplObjectStorage $names;

    /** @var \SplObjectStorage<Expression, Expression> For a call of a value, the expression that gives the function. */
    protected \SplObjectStorage $callees;

    /** @var array<string, FunctionDeclaration> The functions without a name, by one that no other has. */
    protected array $unnamed = [];

    /** @var array<string, true> The types of functions that cannot fail and are also used where one may. */
    protected array $loose = [];

    /** @var array<string, true> The types, without what they fail with, of functions of the library that are values. */
    protected array $ofLibrary = [];

    /** @var array<string, array{type: ?Type, changes: bool, from: Declaration|Parameter|null}> The variables around a function without a name, of which it remembers those that it uses. */
    private array $around = [];

    /** @var array<string, Type> What this function has used of them so far. */
    private array $remembered = [];

    /** @var array<string, array<string, Type>> What each function without a name remembers, by the name of the function, if it is anything. */
    protected array $remembering = [];

    /** @var ?\Closure(): list<Node> The statements behind the one that is looked at, in the same block. */
    private ?\Closure $after = null;

    /** The variable whose first value this is. */
    private ?string $declaring = null;

    /** @var array<string, true> Those that this function is, or is a part of, the first value of: it cannot see them. */
    private array $unfinished = [];

    /** Whether this function has to live with what the place it is for allows it to fail with. */
    private bool $isGivenAway = false;

    /** @var ?array<string, Type> What this function has failed with so far, where the place it is for takes any failure. */
    private ?array $found = null;

    /** @var list<array{Problem, Signature}> Where a function without a result type has a value to give, and which function that is. */
    private array $withoutResult = [];

    /** @var array<string, Type> For the name of each such function that is given away as a value, the type that is wanted there. */
    private array $wantedOf = [];

    /** Whether this is a copy of something with an `E`, which was looked at with any `E` before. Here that can be nothing, and then a `?` has nothing to do. */
    protected bool $isCopy = false;

    /** @var list<Expression> What `async.start` and `async.map` got to run beside the rest, for what is wrong with it. */
    protected array $pieces = [];

    /** @var list<Expression> Those of which only counts whether they came to their end, so one that gives nothing gives `true`. */
    protected array $mayGiveNothing = [];

    /** Whether the function that is looked at is one of those. */
    private bool $isOnlyDone = false;

    /** @var ?list<array{ReturnResult, ?Type}> Each `return` that was seen, and what it gives if that is clear, in a function whose result is not known yet. */
    private ?array $returned = null;

    /** Whether this is in one of those, and not in a function further inside. */
    private bool $isPiece = false;

    /** Whether this is what a field is when it is left out. */
    protected bool $isDefault = false;

    /** @var ?array{string, int, list<string>, string} In the default of a parameter: the function, the number of that parameter, the names of all, and its type if it may be missing. */
    private ?array $ofParameter = null;

    /** @var array<string, array<string, true>> The defaults that each default needs, as it calls their functions without these values: `f 1` for the second parameter of `f`. */
    private array $leftOut = [];

    /** @var array<FunctionDeclaration> Those at the top level, the only place for them. */
    private array $declarations = [];

    /** @var array<string, Type> The structs, enums and errors. */
    protected array $structs = [];

    /** @var array<string, TypeDeclaration> What `type` gives a name to. */
    protected array $given = [];

    /** @var array<string, ?Type> What those stand for: null after a mistake, or while it is being looked at. */
    private array $meant = [];

    /** @var array<string, array<string, Type>> The errors that the names of sets stand for. */
    private array $sets = [];

    /** @var array<string, true> Those that are being looked at. */
    private array $unfinishedSets = [];

    /** @var array<string, true> The functions and types with a mistake in their first lines. What uses them is not wrong because of that. */
    protected array $broken = [];

    /**
     * What can be seen now, by name. The type is null after a mistake in the
     * variable's own line, so that its uses are not reported as well.
     *
     * @var array<string, array{type: ?Type, changes: bool, from: Declaration|Parameter|null}>
     */
    private array $variables = [];

    /** @var array<string, Declaration> Names in the script, for a better message inside functions. */
    private array $scriptNames = [];

    /** Null in the script itself. */
    private ?Signature $function = null;

    /** How many blocks this place is in; 1 in the script itself. */
    private int $depth = 0;

    private bool $isTest = false;

    /** Whether this is in a `defer`, which cannot leave. */
    private bool $isDeferred = false;

    /** The text that this is a value in, where a `{` may have been meant as it is. */
    private ?Text $inText = null;

    /** The value for a `?` of a statement that is being looked at, where one list for all of them may have been meant. */
    private ?Expression $ofStatement = null;

    /** Whether this is what an assignment changes. */
    private bool $isTarget = false;

    private Constants $constants;

    /** @var \SplObjectStorage<Expression, Expression> What is put into a statement, and into which text or `+`. */
    private \SplObjectStorage $partOf;

    /** @var ?string The function whose statement this is. */
    private ?string $statement = null;

    /** @var ?\SplObjectStorage<Expression, string> For a call of a function with a `T`, which one it is. */
    protected ?\SplObjectStorage $chosen = null;

    /** @var ?\SplObjectStorage<Expression, ?string> The names of other scripts that tests run. */
    private ?\SplObjectStorage $scripts = null;

    /** @var list<bool> The loops around this place, innermost last: has it a `break`? */
    private array $loops = [];

    /** @param array<string, Signature> $functions Those that exist from the start. */
    public function __construct(
        protected array $functions = [],
        protected readonly ?Program $program = null,
    ) {
        $this->types = new \SplObjectStorage();
        $this->wrapped = new \SplObjectStorage();
        $this->names = new \SplObjectStorage();
        $this->callees = new \SplObjectStorage();
        $this->partOf = new \SplObjectStorage();
        Type::$given = Type::$failing = [];
    }

    public function check(Block $script): Checked
    {
        // The constants ask for values and types, and those look at what has a `T`.
        $problems = $this->problems;
        $this->withoutGeneric($script);
        $this->problems = $problems;
        $this->constants = new Constants($script, $this->program, $this->value(...), $this->type(...));
        $script = $this->constants->putIn();
        array_push($this->problems, ...$this->constants->problems);
        $script = $this->withoutGeneric($script);
        $this->declarations = array_filter($script->statements, static fn(Node $node): bool => $node instanceof FunctionDeclaration);
        $this->structs($script);
        if (isset($this->structs['json.Invalid'])) {
            $this->functions['json.write'] = new Signature([Type::anything()], Type::string());
            $this->functions['json.read'] = new Signature([Type::string()], Type::anything(), ['json.Invalid' => $this->structs['json.Invalid']]);
            // What json.readAll is made of, in std/fields.pep.
            $this->functions['@json_read_all'] = $this->functions['json.read'];
            if (isset($this->structs['json.Mode'])) {
                $loose = new VariantOf($script->position, 'json.Mode', 'Loose', []);
                $this->functions['json.read'] = new Signature([Type::string(), $this->structs['json.Mode']], Type::anything(), $this->functions['json.read']->fails, [1 => $loose]);
            }
            // And http.readValues, in std/form.pep.
            $this->functions['@http_read_values'] = new Signature([Type::string()], Type::anything());
            // And program.options and csv.read: what the fields of a struct are, as text, and the struct out of a text for each.
            $this->functions['@fields_of'] = new Signature([Type::anything()], Type::string());
            $this->functions['@read_texts'] = new Signature([Type::int()], Type::anything());
            // The same two for a row of SQLite, in std/sqliteBridge.pep.
            $this->functions['@columns_of'] = $this->functions['@fields_of'];
            $this->functions['@read_columns'] = $this->functions['@read_texts'];
        }
        if (isset($this->structs['mysql.Done'])) {
            // With as many values as the statement has question marks: see mysql().
            $this->functions['mysql.query'] = new Signature([Type::sql()], Type::anything());
            $this->functions['mysql.one'] = new Signature([Type::sql()], Type::anything(), ['mysql.NoRow' => $this->structs['mysql.NoRow']]);
            // And with a function for the rows, which says what they are and what it all fails with: see each().
            $this->functions['mysql.each'] = new Signature([Type::sql()], Type::int());
            $this->functions['mysql.run'] = new Signature([Type::sql()], $this->structs['mysql.Done'], ['mysql.Duplicate' => $this->structs['mysql.Duplicate']]);
        }
        $this->signatures();
        // Only now, as a function can be one.
        $this->defaults($script);
        $this->block($script, false);
        foreach ($script->statements as $statement) {
            if ($statement instanceof Declaration) {
                $this->scriptNames[$statement->name] = $statement;
            }
        }
        foreach ($this->declarations as $declaration) {
            $this->attempt(fn() => $this->function($declaration));
        }
        foreach ($script->statements as $statement) {
            if ($statement instanceof Test) {
                $this->test($statement);
            }
        }
        $script = $this->withCopies($script);
        $this->sayWantedResults();
        usort($this->problems, static fn(Problem $a, Problem $b): int =>
            [$a->position->line, $a->position->column] <=> [$b->position->line, $b->position->column]);
        $this->problems = Problem::told($this->problems);
        if (isset($this->structs['mysql.Done']) && $this->problems === []) {
            $this->forgetSql();
        }

        return new Checked($script, $this->types, $this->functions, array_filter($this->structs, static fn(Type $type): bool => $type->error > 0), $this->wrapped, $this->program, $this->names, $this->callees, array_values($this->unnamed), $this->loose, $this->ofLibrary, $this->remembering, $this->chosen, $this->scripts);
    }

    /** From here on a `mysql.Sql` is the `string` that it is in memory: only the checker keeps them apart. */
    private function forgetSql(): void
    {
        $next = [];
        foreach ([$this->types, $this->wrapped] as $types) {
            foreach ($types as $node) {
                $next[] = $types[$node];
                $types->setInfo($types[$node]->plain());
            }
        }
        foreach ($this->functions as $name => $signature) {
            array_push($next, $signature->result, ...$signature->parameters);
            $this->functions[$name] = $signature->plain();
        }
        foreach ($this->remembering as $name => $types) {
            $this->remembering[$name] = array_map(static fn(Type $type): Type => $type->plain(), $types);
        }
        $seen = new \SplObjectStorage();
        array_push($next, ...array_values($this->structs));
        while ($next !== []) {
            $type = array_pop($next);
            if (isset($seen[$type])) {
                continue;
            }
            $seen[$type] = true;
            array_push($next, ...$type->parts(), ...array_column($type->fields, 'type'));
            foreach ($type->fields as $name => $field) {
                $type->fields[$name]['type'] = $field['type']->plain();
            }
            foreach ($type->variants as $variant => $fields) {
                array_push($next, ...array_column($fields, 'type'));
                foreach ($fields as $name => $field) {
                    $type->variants[$variant][$name]['type'] = $field['type']->plain();
                }
            }
        }
    }

    protected function signatures(): void
    {
        foreach ($this->declarations as $declaration) {
            $this->attempt(fn() => $this->signature($declaration), $declaration->name);
        }
    }

    /** With the copies of what has a `T`. */
    protected function withCopies(Block $script): Block
    {
        return $script;
    }

    /** Without the declarations that have a `T`, which are looked at on their own. */
    protected function withoutGeneric(Block $script): Block
    {
        return $script;
    }

    /** Looks at the types with a `T`, before anything has one of them. */
    protected function genericTypes(): void {}

    private function structs(Block $script): void
    {
        $enums = array_filter($script->statements, static fn(Node $node): bool => $node instanceof EnumDeclaration);
        foreach ($enums as $enum) {
            if (isset($this->structs[$enum->name])) {
                $this->problems[] = new Problem($enum->position, "There is already an enum `{$enum->name}`.");
                continue;
            }
            $this->structs[$enum->name] = Type::enum($enum->name);
        }
        $structs = array_filter($script->statements, static fn(Node $node): bool => $node instanceof StructDeclaration);
        foreach ($structs as $struct) {
            if (isset($this->structs[$struct->name])) {
                $known = $this->structs[$struct->name];
                $kind = $known->error > 0 ? 'an error' : ($known->isEnum ? 'an enum' : 'a struct');
                $this->problems[] = new Problem($struct->position, "There is already {$kind} `{$struct->name}`.");
                continue;
            }
            $this->refuseLarge($struct);
            $this->structs[$struct->name] = Type::struct($struct->name);
            if ($struct->isError) {
                $this->structs[$struct->name]->error = count($this->structs);
            }
        }
        $named = array_filter($script->statements, static fn(Node $node): bool => $node instanceof TypeDeclaration);
        foreach ($named as $type) {
            if (isset($this->structs[$type->name]) || isset($this->given[$type->name])) {
                $this->problems[] = new Problem($type->position, "There is already a type `{$type->name}`.");
                continue;
            }
            $this->given[$type->name] = $type;
        }
        $this->genericTypes();
        foreach ($this->given as $type) {
            $this->attempt(fn() => $this->isSet($type->name) ? $this->errorsOf($type->name) : $this->given($type->name, $type->position));
        }
        // Only now, since a field may have the type of a struct further down.
        foreach ($structs as $struct) {
            $type = $this->structs[$struct->name];
            foreach ($struct->fields as [$position, $name, $typeName, $default]) {
                $this->attempt(function () use ($type, $position, $name, $typeName, $default): void {
                    if (isset($type->fields[$name])) {
                        throw new Problem($position, "`{$type->name}` already has a field `{$name}`.");
                    }
                    // Known from here on, so that a mistake in its default is reported once.
                    $type->fields[$name] = ['type' => $this->type($typeName), 'default' => $default];
                }, $type->name);
            }
        }
        foreach ($enums as $enum) {
            $this->attempt(fn() => $this->variants($enum, $this->structs[$enum->name]), $enum->name);
        }
        foreach ($structs as $struct) {
            $this->attempt(fn() => $this->refuseEndless($struct, $this->structs[$struct->name]));
        }
    }

    protected function refuseLarge(StructDeclaration $struct): void
    {
        if (count($struct->fields) > self::MAX_FIELDS) {
            $this->problems[] = new Problem($struct->position, "`{$struct->name}` has more than " . self::MAX_FIELDS . ' fields. Put them into several structs, or use a map.');
        }
    }

    private function defaults(Block $script): void
    {
        foreach ($script->statements as $node) {
            $all = match (true) {
                $node instanceof StructDeclaration => [[$node->fields, $this->structs[$node->name]->fields]],
                $node instanceof EnumDeclaration => array_map(fn(array $variant): array => [$variant[2], $this->structs[$node->name]->variants[$variant[1]] ?? []], $node->variants),
                default => [],
            };
            foreach ($all as [$declared, $fields]) {
                foreach ($declared as [, $name, , $default]) {
                    if ($default !== null && isset($fields[$name])) {
                        $this->attempt(fn() => $this->defaultOfField($default, $fields[$name]['type'], $name));
                    }
                }
            }
        }
    }

    /** What a field is when it is left out. It is worked out where that happens, so it sees no variables and cannot leave, as that of a parameter. */
    protected function defaultOfField(Expression $default, Type $type, string $name): void
    {
        $outside = [$this->variables, $this->loops, $this->function];
        $this->variables = $this->loops = [];
        $this->function = new Signature([], Type::nothing());
        $this->isDefault = true;
        try {
            $this->expect($default, $type, "`{$name}`");
        } finally {
            [$this->variables, $this->loops, $this->function] = $outside;
            $this->isDefault = false;
        }
    }

    protected function variants(EnumDeclaration $enum, Type $type): void
    {
        if ($enum->variants === []) {
            throw new Problem($enum->position, 'An enum needs at least one variant.');
        }
        if (count($enum->variants) > self::MAX_FIELDS) {
            throw new Problem($enum->position, "`{$enum->name}` has more than " . self::MAX_FIELDS . ' variants. Use a `string` or an `int`.');
        }
        foreach ($enum->variants as [$position, $variant, $declared, $text]) {
            if ($text !== null) {
                if (array_any($enum->variants, static fn(array $other): bool => $other[2] !== [])) {
                    throw new Problem($position, 'Only an enum without data is a text.');
                }
                $type->texts[$variant] = $text;
            }
            if (isset($type->variants[$variant])) {
                throw new Problem($position, "`{$enum->name}` already has a variant `{$variant}`.");
            }
            $type->variants[$variant] = [];
            if (count(array_unique($type->shownAs())) !== count($type->variants)) {
                throw new Problem($position, 'Two variants would be the same text: `' . ($text ?? $variant) . '`.');
            }
            foreach ($declared as [$fieldPosition, $name, $typeName, $default]) {
                if (isset($type->variants[$variant][$name])) {
                    throw new Problem($fieldPosition, "`{$variant}` already has a field `{$name}`.");
                }
                $type->variants[$variant][$name] = ['type' => $this->type($typeName), 'default' => $default];
            }
        }
    }

    /** A struct inside itself would have no end. In a list it can, as a list may be empty, and behind a `?`. */
    protected function refuseEndless(StructDeclaration $struct, Type $type): void
    {
        // All structs that are in it, at any depth, and each of them must not be in itself: `struct A<T> { x: A<int> }` is not
        // in itself as it is written, but what it has is.
        $inside = static function (Type $of): array {
            $seen = [];
            $next = [$of];
            while ($next !== []) {
                foreach (array_pop($next)->fields as $field) {
                    if ($field['type']->isStruct && !in_array($field['type'], $seen, true)) {
                        $seen[] = $next[] = $field['type'];
                    }
                }
            }

            return $seen;
        };
        foreach ([$type, ...$inside($type)] as $one) {
            // Another struct as it is written says so at its own place.
            if (($one === $type || $one->arguments !== []) && in_array($one, $inside($one), true)) {
                throw new Problem($struct->position, "`{$struct->name}` contains itself, without end. Put it in a list, or let it be missing with `?`.", "list<{$type->name}>");
            }
        }
    }

    /** @param ?string $of The function or type that is broken when it goes wrong. */
    protected function attempt(\Closure $check, ?string $of = null): void
    {
        try {
            $check();
        } catch (Problem $problem) {
            $this->problems[] = $problem;
            $this->broken += $of === null ? [] : [$of => true];
        }
    }

    private function signature(FunctionDeclaration $declaration): void
    {
        if ($declaration->name === 'print' || isset($this->functions[$declaration->name])) {
            throw new Problem($declaration->position, "There is already a function `{$declaration->name}`.");
        }
        $this->functions[$declaration->name] = $this->signatureOf($declaration);
    }

    protected function signatureOf(FunctionDeclaration $declaration): Signature
    {
        if (count($declaration->parameters) > self::MAX_PARAMETERS) {
            throw new Problem($declaration->position, 'A function takes at most ' . self::MAX_PARAMETERS . ' parameters.');
        }
        $parameters = [];
        foreach ($declaration->parameters as $parameter) {
            $parameters[] = $this->type($parameter->type);
        }
        return new Signature($parameters, $this->resultOf($declaration->result, $declaration->fails), $this->errors($declaration->fails), array_filter(array_column($declaration->parameters, 'default')) === [] ? [] : self::defaultsOf($declaration));
    }

    /**
     * What a function gives. Only here can a `never` stand.
     *
     * @param list<array{Position, string}> $fails
     */
    private function resultOf(?TypeName $name, array $fails): Type
    {
        if ($name?->name !== 'never' || $name->of !== [] || $name->isMaybe) {
            return $name === null ? Type::nothing() : $this->type($name);
        }
        if ($fails !== []) {
            throw new Problem($fails[0][0], 'A function that is `never` does not come back, also not with a failure. Let it give the error, and write `fail` where it is called.', "): {$fails[0][1]} {");
        }

        return Type::never();
    }

    /** @return array<int, Expression> By the number of the parameter. */
    protected static function defaultsOf(FunctionDeclaration $declaration): array
    {
        return array_filter(array_map(static fn(Parameter $parameter): ?Expression => $parameter->default, $declaration->parameters));
    }

    /** Whether a name from `type` stands for errors: some with a `|` between them, or the name of one, or of such a set. */
    private function isSet(string $name, int $steps = 0): bool
    {
        $given = $this->given[$name] ?? null;
        if ($given === null || $given->errors !== []) {
            return $given !== null;
        }
        $isOnlyName = $given->type->of === [] && !$given->type->isMaybe && $given->type->name !== 'fn';

        // In a circle it is nothing.
        return $isOnlyName && (($this->structs[$given->type->name]->error ?? 0) > 0 || ($steps < count($this->given) && $this->isSet($given->type->name, $steps + 1)));
    }

    /**
     * The errors in such a set.
     *
     * @return array<string, Type>
     */
    private function errorsOf(string $name): array
    {
        if (isset($this->sets[$name])) {
            return $this->sets[$name];
        }
        $given = $this->given[$name];
        if (isset($this->broken[$name])) {
            throw new Problem($given->position, "`{$name}` has a mistake in its own line.", isFollowUp: true);
        }
        if (isset($this->unfinishedSets[$name])) {
            throw new Problem($given->position, "`{$name}` would have itself in it, without end. Name the errors.");
        }
        $this->unfinishedSets[$name] = true;
        try {
            foreach ($given->errors as [$position, $one]) {
                $type = $this->structs[$one] ?? null;
                if ($type === null ? isset($this->given[$one]) && !$this->isSet($one) : $type->error === 0) {
                    throw new Problem($position, "`{$one}` is no error, and a `|` stands only between the names of errors. What can be one of several is an `enum`.", "enum {$name} { ... }");
                }
            }

            return $this->sets[$name] = $this->errors($given->errors === [] ? [[$given->type->position, $given->type->name]] : $given->errors);
        } catch (Problem $problem) {
            $this->broken[$name] = true;
            throw $problem;
        } finally {
            unset($this->unfinishedSets[$name]);
        }
    }

    /**
     * What stands after `fails`, with the errors of a set in the place of its name.
     *
     * @param list<array{Position, string}> $names
     * @return array<string, Type>
     */
    protected function errors(array $names): array
    {
        $fails = $listed = [];
        foreach ($names as [$position, $name]) {
            if (isset($listed[$name])) {
                throw new Problem($position, "`{$name}` is listed twice.");
            }
            $listed[$name] = true;
            if (strlen($name) === 1 && $this->failuresOf($name) === null && !isset($this->structs[$name]) && !isset($this->given[$name]) && $this->program?->elsewhere($name, $position) === null) {
                throw new Problem($position, "There is no error `{$name}`. When it is to stand for whatever another function fails with, it has to be in the `< >` behind the name of this one.", "fn retry<{$name}>(...) fails {$name} {");
            }
            // Two sets may have an error in common.
            $fails += $this->failuresOf($name)?->errors() ?? ($this->isSet($name) ? $this->errorsOf($name) : [$name => $this->error($name, $position)]);
        }

        return $fails;
    }

    /** What an `E` stands for here. Null for any other name. */
    protected function failuresOf(string $name): ?Type
    {
        return null;
    }

    private function error(string $name, Position $position): Type
    {
        $type = $this->structs[$name] ?? null;
        if ($this->failuresOf($name) !== null) {
            throw new Problem($position, "`{$name}` is whatever another function fails with, so there is none to make. A `?` behind the call of that function passes it on.", 'work()?');
        }
        if ($type === null && isset($this->given[$name])) {
            throw $this->isSet($name)
                ? new Problem($position, "`{$name}` is a set of errors, and here stands the name of one.", array_key_first($this->errorsOf($name)))
                : new Problem($position, "`{$name}` is a type, not an error.", "type {$name} = NotFound | ...");
        }
        if ($type === null || $type->error === 0) {
            $module = strstr($name, '.', true);
            if (in_array($module, Lexer::MODULES, true)) {
                throw Library::noType($position, $module, substr($name, strlen($module) + 1), true);
            }
            throw new Problem($position, $type === null ? "There is no error `{$name}`." : "`{$name}` is a struct, not an error.", $this->program?->elsewhere($name, $position) ?? "error {$name}");
        }

        return $type;
    }

    /** What a name from `type` stands for. */
    protected function given(string $name, Position $position): Type
    {
        $given = $this->given[$name];
        if (array_key_exists($name, $this->meant)) {
            return $this->meant[$name] ?? throw new Problem($position, "`{$name}` has a mistake in its own line.", isFollowUp: true);
        }
        if (isset($this->broken[$name])) {
            throw new Problem($given->position, "`{$name}` would have itself in it, without end. Only a `struct` or an `enum` can have that.");
        }
        $this->broken[$name] = true;
        try {
            $type = $this->type($given->type);
        } catch (Problem $problem) {
            $this->meant[$name] = null;
            throw $problem;
        }
        unset($this->broken[$name]);
        if ($type->function !== null) {
            Type::$given += [$type->name => $name];
        }

        return $this->meant[$name] = $type;
    }

    protected function type(TypeName $name): Type
    {
        if ($name->isMaybe) {
            $type = $this->type(new TypeName($name->position, $name->name, $name->of, false, $name->result, $name->fails));

            return $type->inner === null ? Type::maybe($type) : throw new Problem($name->position, "`{$name->name}` is {$type->described()}, which may be missing already. Remove the `?`.", $name->name);
        }
        if ($name->name === 'fn') {
            $type = Type::function(new Signature(array_map($this->type(...), $name->of), $this->resultOf($name->result, $name->fails), $this->errors($name->fails)));
            $fails = array_column($name->fails, 1);
            if (array_any($fails, fn(string $error): bool => $this->isSet($error))) {
                Type::$failing += [$type->name => implode(', ', $fails)];
            }

            return $type;
        }
        if ($name->name === '|') {
            throw new Problem($name->position, 'A `|` stands only between the names of errors, where something says what it fails with. What can be one of several is an `enum`.', 'enum Either { ... }');
        }
        if ($name->name === 'map') {
            if (count($name->of) !== 2) {
                throw new Problem($name->position, 'A map needs the types of its keys and of its values.', 'map<string, ...>');
            }
            $key = $this->type($name->of[0]);
            if ($key !== Type::string() && $key !== Type::int() && !$key->isParameter) {
                throw new Problem($name->of[0]->position, "A key is a `string` or an `int`, and not {$key->described()}.", $key === Type::float() ? "map<string, {$name->of[1]->written()}>" : null);
            }

            return Type::map($key, $this->type($name->of[1]));
        }
        if ($name->of !== []) {
            if ($name->name !== 'list' || count($name->of) !== 1) {
                // What other languages call a list or a map.
                $inside = implode(', ', array_map(static fn(TypeName $one): string => $one->written(), $name->of));
                $write = match (true) {
                    isset($this->structs[$name->name]) || isset($this->given[$name->name]) => null,
                    count($name->of) === 1 && in_array(strtolower($name->name), ['array', 'vec', 'vector', 'arraylist', 'set'], true) => "list<{$inside}>",
                    count($name->of) === 2 && in_array(strtolower($name->name), ['dict', 'hash', 'hashmap', 'record', 'array', 'dictionary'], true) => "map<{$inside}>",
                    default => null,
                };
                throw new Problem($name->position, $name->name === 'list' ? 'A list has one type in `< >`.' : ($write === null ? "`{$name->name}` takes no type in `< >`." : "There is no type `{$name->name}`."), $write);
            }
            return Type::list($this->type($name->of[0]));
        }
        if ($this->isSet($name->name)) {
            throw new Problem($name->position, "`{$name->name}` is a set of errors, and stands only after `fails`.", "fails {$name->name}");
        }
        $type = match ($name->name) {
            'int' => Type::int(),
            'float' => Type::float(),
            'bool' => Type::bool(),
            'string' => Type::string(),
            'mysql.Sql' => Type::sql(),
            default => $this->structs[$name->name] ?? (isset($this->given[$name->name]) ? $this->given($name->name, $name->position) : null),
        };
        if ($type !== null) {
            return $type;

        }
        $module = strstr($name->name, '.', true);
        if (in_array($module, Lexer::MODULES, true)) {
            throw Library::noType($name->position, $module, substr($name->name, strlen($module) + 1), false);
        }
        $write = match (strtolower($name->name)) {
            'int', 'integer', 'i64' => 'int',
            'float', 'double', 'real', 'decimal', 'number', 'f64' => 'float',
            'bool', 'boolean' => 'bool',
            'string', 'str' => 'string',
            'list', 'array', 'vec' => 'list<...>',
            'dict', 'hash', 'object', 'hashmap' => 'map<string, ...>',
            'function', 'func', 'callable', 'closure' => 'fn(int): string',
            'never', 'noreturn' => 'fn usage(): never {',
            default => $this->program?->elsewhere($name->name, $name->position),
        };
        $message = match (strtolower($name->name)) {
            'list' => 'A list needs the type of its items.',
            'void' => 'A function that gives nothing back has no result type.',
            'never', 'noreturn' => 'No value is a `never`. It is only the result of a function that does not come back, as it ends the program.',
            'function', 'func', 'callable', 'closure' => 'The type of a function says what it takes and gives.',
            default => "There is no type `{$name->name}`.",
        };
        throw new Problem($name->position, $message, $write);
    }

    /** Like the script it can pass on any failure, but it sees only functions, as it runs without the script. */
    private function test(Test $test): void
    {
        $this->variables = $this->loops = [];
        $this->function = null;
        $this->isTest = true;
        $this->block($test->body, false);
        $this->isTest = false;
    }

    private function function(FunctionDeclaration $declaration): void
    {
        $signature = $this->functions[$declaration->name] ?? null;
        if ($signature !== null && count($signature->parameters) === count($declaration->parameters)) {
            $this->bodyOf($declaration, $signature, $declaration->name);
        }
    }

    /** @param string $name What it is called in messages. */
    protected function bodyOf(FunctionDeclaration $declaration, Signature $signature, string $name): void
    {
        foreach ($signature->defaults === [] ? [] : self::defaultsOf($declaration) as $index => $default) {
            $this->attempt(fn() => $this->defaultOf($declaration, $index, $default, $signature->parameters[$index], $name));
        }
        $this->variables = [];
        $this->loops = [];
        $this->function = $signature;
        foreach ($declaration->parameters as $index => $parameter) {
            $this->declare($parameter->name, $parameter->position, $signature->parameters[$index], false, $parameter);
        }
        $this->body($declaration->body, $signature->result, "`{$name}`", $declaration->position);
    }

    /** What a parameter is when it is left out. Each call that does works it out where it stands, so it sees no variables and cannot leave. */
    private function defaultOf(FunctionDeclaration $declaration, int $index, Expression $default, Type $type, string $name): void
    {
        $parameter = $declaration->parameters[$index]->name;
        $this->variables = $this->loops = [];
        $this->function = new Signature([], Type::nothing());
        $this->ofParameter = [$name, $index, array_column($declaration->parameters, 'name'), ($type->inner === null ? Type::maybe($type) : $type)->name];
        try {
            $this->expect($default, $type, "`{$parameter}`");
        } finally {
            $this->ofParameter = null;
        }
    }

    /** `fn f(a: int, b: int = a)`. */
    private function refuseParameter(string $name, Position $position): void
    {
        if (in_array($name, $this->ofParameter[2] ?? [], true)) {
            $own = $this->ofParameter[2][$this->ofParameter[1]];
            throw new Problem($position, "A default cannot use another parameter, and `{$name}` is one. Let `{$own}` be missing, and say in the function with `??` what counts then.", "{$own}: {$this->ofParameter[3]} = none");
        }
    }

    /** A default that calls its own function without that value would have no end. */
    private function refuseCircle(string $function, int $from, int $to, Position $position): void
    {
        if ($this->ofParameter === null) {
            return;
        }
        $own = "{$this->ofParameter[0]} {$this->ofParameter[1]}";
        $next = array_map(static fn(int $index): string => "{$function} {$index}", range($from, $to));
        $this->leftOut[$own] = array_fill_keys($next, true) + ($this->leftOut[$own] ?? []);
        $seen = [];
        while ($next !== []) {
            $one = array_pop($next);
            if ($one === $own) {
                throw new Problem($position, "The default of `{$this->ofParameter[2][$this->ofParameter[1]]}` calls `{$function}`, which needs that default again, without end. Give `{$function}` all of its values here.");
            }
            array_push($next, ...array_keys(array_diff_key($this->leftOut[$one] ?? [], $seen)));
            $seen[$one] = true;
        }
    }

    /**
     * A function that could be called with these values, but as a value takes all of its parameters.
     *
     * @param list<Type> $takes What the place it is for gives it.
     */
    private function refuseLeftOut(Expression $node, Type $type, array $takes): void
    {
        $signature = $this->functions[$this->names[$node] ?? ''] ?? null;
        if (!$node instanceof Name || $signature === null || !$signature->takes(count($takes)) || count($takes) === count($signature->parameters) || array_slice($signature->parameters, 0, count($takes)) !== $takes) {
            return;
        }
        $names = implode(', ', array_slice(['a', 'b', 'c', 'd', 'e', 'f'], 0, count($takes)));
        throw new Problem($node->position, "As a value `{$node->name}` takes all of its parameters, also those with a default: it is {$type->described()}. Write a function that calls it.", count($takes) > 6 ? null : "fn({$names}) { {$node->name}({$names}) }");
    }

    /** What a function does, and whether it gives what it says. */
    private function body(Block $body, Type $result, string $who, Position $position): void
    {
        $before = count($this->problems);
        $wants = $result->hasValue();
        $type = $this->block($body, $wants, $result);
        if ($result === Type::never() && $type !== null && $type !== $result && $before === count($this->problems)) {
            throw new Problem($body->statements[count($body->statements) - 1]->position ?? $position, "{$who} is `never`, but it can come to its end here. Its last line has to be one that does not come back either: `program.exit`, another function that is `never`, or a `while true` without a `break`.", 'program.exit(1)');
        }
        if ($wants && $type !== null && $type !== Type::never() && $type !== $result && $before === count($this->problems)) {
            $last = $body->statements[count($body->statements) - 1] ?? null;
            throw new Problem(
                $last->position ?? $position,
                $type === Type::nothing()
                    ? "{$who} must give back {$result->described()}, but it can end here without one."
                    : "{$who} gives back {$result->described()}, not {$type->described()}.",
                $last instanceof Expression ? self::failOr($type, $last, self::convert($result, $type, $last)) : null,
            );
        }
    }

    /**
     * A function without a name. What it leaves out is as the place it is for wants it.
     *
     * @param ?Type $expected With `anything` as its result for one that gives what it likes.
     */
    private function functionOf(FunctionOf $node, ?Type $expected): Type
    {
        $wanted = $expected?->function;
        if ($wanted !== null && count($wanted->parameters) !== count($node->parameters)) {
            $names = Habits::parameters($wanted->parameters, array_column($node->parameters, 'name'));
            throw new Problem($node->position, 'This function takes ' . self::values(count($node->parameters)) . ", and here it gets " . count($wanted->parameters) . '.', count($wanted->parameters) > 6 ? null : 'fn(' . implode(', ', $names) . ') {');
        }
        if (count($node->parameters) > self::MAX_PARAMETERS) {
            throw new Problem($node->position, 'A function takes at most ' . self::MAX_PARAMETERS . ' parameters.');
        }
        $parameters = [];
        foreach ($node->parameters as $index => $parameter) {
            $parameters[] = $parameter->type !== null ? $this->type($parameter->type) : $wanted->parameters[$index] ?? throw Habits::untyped($parameter, $this->guessed($parameter->name, $node->body));
        }
        $result = $node->result !== null ? $this->resultOf($node->result, $node->fails) : $wanted?->result ?? Type::nothing();
        $isFound = $node->fails === [] && $expected?->takesAnyFailure() === true;
        $signature = new Signature($parameters, $result, $node->fails !== [] ? $this->errors($node->fails) : ($isFound ? [] : $wanted?->fails ?? []));
        if ($wanted !== null && $node->result === null && $wanted->result === Type::nothing()) {
            $this->wantNothing[] = $signature;
        }

        $outside = [$this->variables, $this->around, $this->remembered, $this->unfinished, $this->declaring, $this->loops, $this->function, $this->isTest, $this->isDeferred, $this->isTarget, $this->isGivenAway, $this->isDefault, $this->ofParameter, $this->isPiece, $this->isOnlyDone, $this->returned, $this->found];
        $this->around = $this->variables + $this->around;
        $this->unfinished += $this->declaring === null ? [] : [$this->declaring => true];
        $this->declaring = null;
        $this->variables = $this->remembered = $this->loops = [];
        $this->function = $signature;
        $this->isTest = $this->isDeferred = $this->isTarget = $this->isDefault = false;
        $this->isGivenAway = $wanted !== null && $node->fails === [];
        $this->found = $isFound ? [] : null;
        $this->isPiece = in_array($node, $this->pieces, true);
        $this->isOnlyDone = $result === Type::anything() && in_array($node, $this->mayGiveNothing, true);
        // It runs later, so what it calls is no part of the default itself.
        $this->ofParameter = null;
        $before = count($this->problems);
        $body = $node->body;
        try {
            foreach ($node->parameters as $index => $parameter) {
                $this->declare($parameter->name, $parameter->position, $parameters[$index], false, $parameter);
            }
            $this->returned = [];
            $given = $result === Type::anything() ? $this->block($body, true) : null;
            if ($this->returned !== []) {
                // Once more, as if it had been written.
                $result = $this->resultFound($body, $given, $before);
                array_splice($this->problems, $before);
                $this->function = new Signature($parameters, $result, $signature->fails);
                $this->found = $isFound ? [] : null;
                if ($result === Type::nothing()) {
                    // It only does something, and says so with a bare `return`. That gives `true` too: see Lowering.
                    $this->block($body, false);
                    $done = new Boolean($position = $node->body->position, true);
                    $body = new Block($position, [...$body->statements, $done]);
                    $result = $this->types[$done] = Type::bool();
                } else {
                    $this->body($body, $result, 'This function', $node->position);
                }
            } elseif ($result === Type::anything()) {
                // What can only fail gives nothing either.
                if ($before === count($this->problems) && $this->isOnlyDone && ($given === Type::nothing() || $given === Type::never())) {
                    $done = new Boolean($position = $node->body->position, true);
                    $body = new Block($position, [...$body->statements, $done]);
                    $given = $this->types[$done] = Type::bool();
                }
                if ($before === count($this->problems)) {
                    $result = $given?->hasValue() === true ? $given : throw new Problem($node->position, $this->isPiece
                        ? 'A piece of work has to give something, as that is what is waited for, and this one can end without. Give `true` at its end when it only does something.'
                        : ($given === Type::never()
                            ? 'This function has to give a value, and never comes to an end that does.'
                            : 'This function gives nothing, and has to give a value here. Its last line is what it gives: `true` is enough when it only does something.'));
                }
            } else {
                $this->body($node->body, $result, 'This function', $node->position);
            }
        } finally {
            $signature = new Signature($parameters, $result, $this->found ?? $signature->fails);
            $remembered = $this->remembered;
            [$this->variables, $this->around, $this->remembered, $this->unfinished, $this->declaring, $this->loops, $this->function, $this->isTest, $this->isDeferred, $this->isTarget, $this->isGivenAway, $this->isDefault, $this->ofParameter, $this->isPiece, $this->isOnlyDone, $this->returned, $this->found] = $outside;
        }
        if ($before !== count($this->problems)) {
            throw array_pop($this->problems);
        }
        // Looked at twice, it is still one function.
        $name = $this->names[$node] ?? 'fn ' . count($this->unnamed);
        $this->names[$node] = $name;
        $this->functions[$name] = $signature;
        if ($remembered !== []) {
            $this->remembering[$name] = $remembered;
            // What is further out than the function around this one has to come through that one.
            $this->remembered += array_diff_key($remembered, $this->variables);
        }
        $this->unnamed[$name] = new FunctionDeclaration($node->position, $name, $node->parameters, $node->result, $node->fails, $body);

        return Type::function($signature);
    }

    /**
     * What to write as the type of a parameter or a variable, from what is asked of it: the one struct with these fields, and
     * else three dots.
     *
     * @param bool $isOwn Whether only a struct of the program can be meant, and none of the library.
     */
    protected function guessed(string $name, Block $body, bool $isOwn = false): string
    {
        $fields = [];
        $look = static function (mixed $node) use (&$look, &$fields, $name): void {
            if ($node instanceof Field && $node->object instanceof Name && $node->object->name === $name) {
                $fields[$node->name] = true;
            }
            foreach (is_array($node) ? $node : ($node instanceof Node ? get_object_vars($node) : []) as $part) {
                $look($part);
            }
        };
        $look($body);
        if ($fields === []) {
            return '...';
        }
        // Names of the library start with a small letter, as `http.Header`.
        $fitting = array_filter($this->structs, static fn(?Type $type): bool => $type !== null && !($isOwn && $type->name[0] >= 'a') && array_diff_key($fields, $type->fields) === []);

        return count($fitting) === 1 ? array_key_first($fitting) : '...';
    }

    /**
     * What a function with a `return` gives, where nobody says it: what stands at its end, or else in the first `return` that
     * tells. Nothing when it only does something, and may.
     *
     * @param ?Type $given At its end, if that is clear.
     * @param int $before How many problems there were before it.
     */
    private function resultFound(Block $body, ?Type $given, int $before): Type
    {
        $result = array_find([$given, ...array_column($this->returned ?? [], 1)], static fn(?Type $type): bool => $type?->hasValue() === true);
        $values = array_map(static fn(array $one): ?Expression => $one[0]->value, $this->returned ?? []);
        $bare = array_search(null, $values, true);
        if ($bare !== false && array_filter($values) === []) {
            if ($this->isOnlyDone) {
                return Type::nothing();
            }
            if ($this->isPiece) {
                throw new Problem($this->returned[$bare][0]->position, 'A piece of work has to give something, as that is what is waited for. Give `true` when it only does something, here and at its end.', 'return true');
            }
        }
        if ($result === null) {
            throw count($this->problems) > $before ? array_pop($this->problems) : new Problem($this->returned[0][0]->position, 'This function has to give a value, and here it ends without one.', 'return ...');
        }
        $last = $body->statements[count($body->statements) - 1] ?? null;

        return $result->inner === null && array_any([...$values, $last], static fn(?Node $value): bool => $value instanceof Nothing) ? Type::maybe($result) : $result;
    }

    protected static function values(int $count): string
    {
        return $count . ($count === 1 ? ' value' : ' values');
    }

    /**
     * @param bool $wants Whether the last expression is the value of the block.
     * @param ?Type $expected Its type, if known: `[]` alone does not tell.
     * @return ?Type Null after a mistake in the last statement.
     */
    private function block(Block $block, bool $wants, ?Type $expected = null): ?Type
    {
        $outside = $this->variables;
        $this->depth++;
        $type = Type::nothing();
        // After a `program.exit` may stand something, such as a value for who does not know that nothing gets there.
        $isOver = false;
        $last = count($block->statements) - 1;
        foreach ($block->statements as $index => $statement) {
            // A declaration does not run, so it may come after a loop that never ends. Those of the library always do.
            $runs = !$statement instanceof FunctionDeclaration && !$statement instanceof StructDeclaration && !$statement instanceof EnumDeclaration && !$statement instanceof TypeDeclaration && !$statement instanceof Test;
            if ($runs && $type === Type::never() && !$isOver) {
                $this->problems[] = new Problem($statement->position, 'This is never reached.');
                break;
            }
            $this->after = static fn(): array => array_slice($block->statements, $index + 1);
            try {
                $given = $this->statement($statement, $wants && $index === $last, $expected);
                $type = $type !== Type::never() || ($runs && !$isOver) ? $given : $type;
                $isOver = $isOver || ($given === Type::never() && $this->endsProgram($statement));
            } catch (Problem $problem) {
                $this->problems[] = $problem;
                $type = null;
            }
        }
        $this->variables = $outside;
        $this->depth--;

        return $type;
    }

    /** Whether one of the ways through this ends with `program.exit`, or with a function that is `never`. */
    private function endsProgram(?Node $node): bool
    {
        $last = fn(?Block $block): bool => $block !== null && $block->statements !== [] && $this->endsProgram($block->statements[count($block->statements) - 1]);

        return match (true) {
            $node instanceof Call, $node instanceof CallValue, $node instanceof MethodCall => ($this->types[$node] ?? null) === Type::never(),
            $node instanceof IfElse, $node instanceof IfLet => $last($node->then) || $last($node->else),
            $node instanceof MatchOn, $node instanceof CatchFailures => array_any($node->arms, static fn(MatchArm|CatchArm $arm): bool => $last($arm->body)),
            default => false,
        };
    }

    private function statement(Node $node, bool $wants, ?Type $expected): Type
    {
        if ($node instanceof IfElse) {
            return $this->if($node, $wants, $expected);
        }
        if ($node instanceof CatchFailures) {
            return $this->catch($node, $wants, $wants ? $expected : null, $this->isOnlyDone);
        }
        if ($node instanceof IfLet) {
            return $this->ifLet($node, $wants, $wants ? $expected : null);
        }
        if ($node instanceof MatchOn) {
            return $this->match($node, $wants, $wants ? $expected : null);
        }
        if ($node instanceof Fail) {
            return $this->fail($node);
        }
        if ($node instanceof Expression) {
            return $this->expressionStatement($node, $wants, $expected);
        }
        if ($node instanceof Declaration) {
            $this->declaration($node);
        } elseif ($node instanceof Assignment) {
            $this->assignment($node);
        } elseif ($node instanceof WhileLoop) {
            $this->expect($node->condition, Type::bool(), 'The condition of a `while`');
            $broken = $this->loop($node->body);
            if ($node->condition instanceof Boolean && $node->condition->value && !$broken) {
                return Type::never();
            }
        } elseif ($node instanceof ForRange) {
            $this->range($node);
            $outside = $this->variables;
            $this->declare($node->name, $node->position, Type::int(), false);
            $this->loop($node->body);
            $this->variables = $outside;
        } elseif ($node instanceof ForItem) {
            $list = $this->value($node->list);
            if ($list->key !== null && $node->key === null) {
                throw new Problem($node->position, 'A map has a key and a value in each round.', "for key, {$node->name} in ...");
            }
            if ($list->item === null && $list->key === null) {
                throw new Problem($node->list->position, "A `for` goes over a list, a map or a range, and this is {$list->described()}.", $list === Type::int() ? "for {$node->name} in 0..10 {" : null);
            }
            $outside = $this->variables;
            if ($node->key !== null) {
                $this->declare($node->key, $node->position, $list->key ?? Type::int(), false);
            }
            $this->declare($node->name, $node->position, $list->item ?? $list->value, false);
            $this->loop($node->body);
            $this->variables = $outside;
        } elseif ($node instanceof Leave) {
            if ($this->loops === [] && $this->isDeferred) {
                throw self::cannotLeave($node->position, $node->loop ? 'break' : 'continue');
            }
            if ($this->loops === []) {
                throw new Problem($node->position, '`' . ($node->loop ? 'break' : 'continue') . '` works only in a loop.');
            }
            if ($node->loop) {
                $this->loops[count($this->loops) - 1] = true;
            }
            return Type::never();
        } elseif ($node instanceof Defer) {
            $this->defer($node);
        } elseif ($node instanceof ReturnResult) {
            $this->return($node);
            return Type::never();
        } elseif ($node instanceof StructDeclaration) {
            if (($this->structs[$node->name] ?? null) === null || $this->depth > 1 || $this->function !== null || $this->isTest) {
                throw new Problem($node->position, ($node->isError ? 'An error' : 'A struct') . ' cannot be inside another block. Move it to the top level.');
            }
        } elseif ($node instanceof EnumDeclaration) {
            if ($this->depth > 1 || $this->function !== null || $this->isTest) {
                throw new Problem($node->position, 'An enum cannot be inside another block. Move it to the top level.');
            }
        } elseif ($node instanceof Assert) {
            $this->expect($node->value, Type::bool(), 'An `assert`');
        } elseif ($node instanceof AssertFails) {
            $this->assertFails($node);
        } elseif ($node instanceof TypeDeclaration) {
            if ($this->depth > 1 || $this->function !== null || $this->isTest) {
                throw new Problem($node->position, 'A `type` cannot be inside another block. Move it to the top level.');
            }
        } elseif ($node instanceof Test) {
            if ($this->depth > 1 || $this->isTest || $this->function !== null) {
                throw new Problem($node->position, 'A test cannot be inside another block. Move it to the top level.');
            }
        } elseif ($node instanceof FunctionDeclaration) {
            if (!in_array($node, $this->declarations, true)) {
                throw new Problem($node->position, 'A function cannot be inside another block. Move it to the top level.');
            }
        } else {
            throw new \LogicException('Unchecked statement ' . $node::class);
        }

        return Type::nothing();
    }

    private function expressionStatement(Expression $node, bool $wants, ?Type $expected): Type
    {
        // The result of a call may be ignored: it can be made for what it does.
        $isCall = $node instanceof Call || $node instanceof CallValue || $node instanceof MethodCall || $node instanceof Propagate;
        $type = match (true) {
            $node instanceof Call, $node instanceof CallValue, $node instanceof MethodCall => $this->anyCall($node, false, $wants ? $expected : null),
            $node instanceof Propagate => $this->propagate($node, $wants ? $expected : null),
            default => $this->value($node, $wants ? $expected : null),
        };
        if ($type === Type::never() && $isCall) {
            return $this->types[$node] = $type;
        }
        if ($wants) {
            return $isCall ? $this->fit($node, $type, $expected) : $type;
        }
        $this->types[$node] ??= $type;
        if ($isCall) {
            $this->refuseUnheard($node instanceof Propagate ? $node->call : $node, $type, Habits::text($node));
        }
        if ($type->generic === 'async.Task' && $type->arguments[1]->errors() !== []) {
            throw new Problem($node->position, 'Nobody waits for this piece of work, so nobody would hear that it failed with ' . self::names($type->arguments[1]->errors()) . '. Wait for it, or handle the failure in it with `catch`.', 'let task = async.start(...)');
        }
        if ($type->function !== null && !$isCall && $node instanceof Name) {
            throw new Problem($node->position, "`{$node->name}` is a function. Call it with `{$node->name}(...)`.");
        }
        if ($node instanceof FunctionOf) {
            throw new Problem($node->position, 'This function has no name, so nothing can call it.', rtrim(Habits::example($type, 'name')));
        }
        if (!$isCall) {
            throw match (true) {
                $node instanceof StructOf && $type->error > 0
                    => new Problem($node->position, 'An error does nothing by itself. To leave with it, write `fail` before it.', 'fail ' . Habits::text($node)),
                $node instanceof Compare && $node->comparison === Comparison::Equal && $this->canChange($node->left)
                    => new Problem($node->position, 'This only compares, and nothing uses the answer. To give a variable a value write `=`.', Habits::text($node->left) . ' = ...'),
                $this->isDeferred => new Problem($node->position, 'This value is not used, and a `defer` gives none. Put it in a variable, show it with `print`, or remove it.'),
                $this->function !== null && in_array($this->function, $this->wantNothing, true)
                    => new Problem($node->position, 'This value is not used, and who calls this function wants nothing back from it. Put it in a variable, show it with `print`, or remove it.'),
                $this->function !== null && $this->function->result === Type::nothing()
                    => $this->withoutResult(new Problem($node->position, 'This value is not used. To give it back, the function needs a result type.', "): {$type->name} {")),
                $this->function !== null && $this->function->result === $type
                    => new Problem($node->position, 'This value is not used. To give it back from here, write `return`.', 'return ' . Habits::text($node)),
                default => new Problem($node->position, 'This value is not used. Put it in a variable, show it with `print`, or remove it.'),
            };
        }
        if ($node instanceof MethodCall && !isset($this->callees[$node]) && !in_array($node->method, self::CHANGING, true)) {
            $call = Habits::calculated($node);
            if ($node->method === 'map') {
                throw new Problem($node->position, '`map` gives a new list, which is not used. To only do something with each item, write a `for`.', 'for item in ' . Habits::text($node->object) . ' {');
            }
            throw new Problem($node->position, "`{$node->method}` changes nothing, and what it gives is not used.", $type === $this->types[$node->object] && $this->canChange($node->object)
                ? Habits::text($node->object) . " = {$call}"
                : "let other = {$call}");
        }
        if ($node instanceof Call && in_array($node->function, Library::ONLY_GIVE, true)) {
            $call = "{$node->function}(" . implode(', ', array_map(Habits::calculated(...), $node->arguments)) . ')';
            throw new Problem($node->position, "`{$node->function}` changes nothing, and what it gives is not used.", ($this->function?->result === $type && !$this->isDeferred ? 'return ' : 'let other = ') . $call);
        }

        return Type::nothing();
    }

    /** @var list<Signature> Functions without a name at a place that wants nothing back from them. */
    private array $wantNothing = [];

    private function withoutResult(Problem $problem): Problem
    {
        $this->withoutResult[] = [$problem, $this->function];

        return $problem;
    }

    /** Where the function is given away as a value, its result is what that place wants, and not what its last line happens to be. */
    private function sayWantedResults(): void
    {
        foreach ($this->withoutResult as [$problem, $function]) {
            $wanted = $this->wantedOf[array_search($function, $this->functions, true)] ?? null;
            $index = array_search($problem, $this->problems, true);
            if ($wanted !== null && $index !== false) {
                $this->problems[$index] = new Problem($problem->position, $problem->getMessage(), ')' . Habits::behind($wanted) . ' {');
            }
        }
    }

    private function declaration(Declaration $node): void
    {
        $type = null;
        $outside = $this->declaring;
        $this->declaring = $node->name;
        $before = count($this->problems);
        $after = $this->after;
        $guessed = fn(): string => $this->guessed($node->name, new Block($node->position, $after()), true);
        try {
            $given = $node->type === null ? null : $this->type($node->type);
            $type = $given;
            $type = $this->value($node->value, $given);
            if ($given !== null && $given !== $type) {
                throw new Problem($node->value->position, "`{$node->name}` is {$given->described()}, but this is {$type->described()}.", self::convert($given, $type, $node->value));
            }
        } catch (Problem $problem) {
            throw Habits::typeOfVariable($node, $problem, $guessed);
        } finally {
            foreach (array_slice($this->problems, $before, null, true) as $index => $problem) {
                $this->problems[$index] = Habits::typeOfVariable($node, $problem, $guessed);
            }
            $this->declaring = $outside;
            $this->declare($node->name, $node->position, $type, $node->changes, $node);
        }
    }

    /** @param Declaration|Parameter|null $from Where a type can be written for it. */
    private function declare(string $name, Position $position, ?Type $type, bool $changes, Declaration|Parameter|null $from = null): void
    {
        if ($name === '_') {
            return;
        }
        if (isset($this->variables[$name])) {
            throw new Problem($position, "There is already a variable `{$name}` here. Choose another name.");
        }
        if ($this->constants->has($name, $position)) {
            throw new Problem($position, "There is already a constant `{$name}` in this file, which every function sees. Choose another name.");
        }
        if (isset($this->around[$name])) {
            throw new Problem($position, "There is already a variable `{$name}` around this function, which sees it. Choose another name.");
        }
        $this->variables[$name] = ['type' => $type, 'changes' => $changes, 'from' => $from];
    }

    private function assignment(Assignment $node): void
    {
        $this->refuseFixed($node->target);
        $this->isTarget = true;
        try {
            $wanted = $this->changing($node->target);
        } finally {
            $this->isTarget = false;
        }
        $name = Habits::text($node->target);
        if ($node->operator === null) {
            if ($node->target instanceof OrElse) {
                throw new Problem($node->target->position, 'A new value goes in without `??`.', Habits::text($node->target->value) . ' = ...');
            }
            // A new key is as good as one that is there.
            $wanted = $node->target instanceof Item ? $this->types[$node->target->list]->value ?? $wanted : $wanted;
        }
        // Only where the proposal can stand: `(b ?? "") += ...` is nothing for a bool.
        $inner = $wanted->inner;
        if ($inner !== null && $node->operator !== null && ($inner === Type::int() || ($inner === Type::float() && !$node->operator->isOfBits()) || (($inner === Type::string() || $inner->item !== null) && $node->operator === Operator::Add))) {
            throw new Problem($node->position, "`{$name}` may be missing. Say what it starts from.", "({$name} ?? " . match ($wanted->inner) { Type::int() => '0', Type::float() => '0.0', default => $wanted->inner->item !== null ? '[]' : '""' } . ") {$node->operator->value}= ...");
        }
        if ($node->operator !== null && !($wanted === Type::int() || ($wanted === Type::float() && !$node->operator->isOfBits())) && !(($wanted === Type::string() || $wanted === Type::sql() || $wanted->item !== null) && $node->operator === Operator::Add)) {
            throw new Problem($node->position, "`{$node->operator->value}=` works on " . ($node->operator->isOfBits() ? '`int`' : '`int` and `float`') . ", and `{$name}` is {$wanted->described()}.", $wanted->key !== null && $node->operator === Operator::Add ? "{$name} = {$name}.merged(...)" : null);
        }
        if ($node->operator !== null && $wanted === Type::sql()) {
            $this->partOf[$node->value] = $node->value;
        }
        $type = $this->value($node->value, $wanted);
        if ($node->operator !== null && $wanted === Type::sql() && $type !== $wanted) {
            throw $this->isValue($node->value);
        }
        // As in `x + 1` an int next to a float becomes one.
        if ($type !== $wanted && !($node->operator !== null && $wanted === Type::float() && $type === Type::int())) {
            throw new Problem($node->value->position, "`{$name}` is {$wanted->described()}, but this is {$type->described()}.", $node->operator !== null && $wanted->item === $type ? "{$name}.push(" . Habits::text($node->value) . ')' : self::insert($wanted, $type, $node->value));
        }
    }

    /** `assert find(9) fails NotFound`. */
    protected function assertFails(AssertFails $node): void
    {
        $name = self::nameOf($node->call);
        if ($node->call instanceof Call && !isset($this->callees[$node->call]) && ($this->functions[$node->call->function] ?? null)?->result === Type::anything()) {
            throw new Problem($node->call->position, "{$name} has to know what to give, and an `assert` does not say it. Call it in a function that does.", "fn read(text: string): ... fails json.Invalid { json.read(text)? }");
        }
        $this->anyCall($node->call, true, null);
        $fails = $this->failsOf($node->call);
        if ($fails === []) {
            throw new Problem($node->call->position, "{$name} cannot fail, so this would never be so.");
        }
        if ($node->error === null) {
            return;
        }
        $error = $this->error($node->error->name, $node->error->position);
        if (!isset($fails[$error->name])) {
            throw new Problem($node->error->position, "{$name} does not fail with `{$error->name}`, but with " . self::names($fails) . '.');
        }
    }

    /** Whether it is a `let mut`, or a field of one, that can get a new value. */
    private function canChange(Expression $node): bool
    {
        while ($node instanceof Field) {
            $node = $node->object;
        }

        return $node instanceof Name && ($this->variables[$node->name]['changes'] ?? false);
    }

    /** What is changed must be a `let mut`, or inside one. */
    private function refuseFixed(Expression $target): void
    {
        $root = $target;
        while ($root instanceof Field || $root instanceof Item || $root instanceof OrElse) {
            $root = match (true) {
                $root instanceof Field => $root->object,
                $root instanceof Item => $root->list,
                default => $root->value,
            };
        }
        $constant = Constants::nameOf($root);
        if ($constant !== null) {
            throw new Problem($root->position, "`{$constant}` is a constant, and never changes. Only a `let mut` can.", "let mut other = {$constant}");
        }
        if ($root instanceof Name && $this->constants->isBroken($root) && $this->seen($root->name) === null) {
            throw self::follows($root);
        }
        if (!$root instanceof Name) {
            throw new Problem($target->position, 'Only a variable, or something in one, can change.');
        }
        if (isset($this->around[$root->name]) && !isset($this->variables[$root->name])) {
            throw new Problem($root->position, "This function has a copy of `{$root->name}`, so a change would not be seen outside it. Give the new value back, or pass `{$root->name}` as a parameter.");
        }
        if (!isset($this->variables[$root->name])) {
            throw isset($this->scriptNames[$root->name]) && ($this->function !== null || $this->isTest)
                ? $this->outside($root->name, $root->position)
                : new Problem($root->position, "There is no variable `{$root->name}`.", "let mut {$root->name} = ...");
        }
        if (!$this->variables[$root->name]['changes']) {
            throw new Problem($root->position, "`{$root->name}` cannot change. Only a `let mut` can.", "let mut {$root->name} = ...");
        }
    }

    /** The type of what is about to change. All on the way there has to be there, or to say with `??` what comes there. */
    private function changing(Expression $target): Type
    {
        $type = $this->value($target);
        for ($node = $target; !$node instanceof Name;) {
            $of = match (true) {
                $node instanceof Field => $node->object,
                $node instanceof Item => $node->list,
                $node instanceof OrElse => $node->value,
                default => throw new Problem($target->position, 'Only a variable, or something in one, can change.'),
            };
            if ($node instanceof Field && !$node->position->isLibrary && self::isKept($this->types[$of], $node->name)) {
                $owner = $this->types[$of]->generic ?? $this->types[$of]->name;
                throw new Problem($node->position, "Only the library sets `{$node->name}` of `{$owner}`, and the running program trusts what is in it.");
            }
            if ($node instanceof Field && !$this->types[$of]->isStruct) {
                throw new Problem($node->position, "`{$node->name}` cannot change by itself. It says what is there.");
            }
            if ($node instanceof OrElse && $of instanceof Item && ($this->types[$of->list]->value->inner ?? null) !== null) {
                throw new Problem($of->position, 'What may be missing in a map cannot change where it is. Take it out, change it and put it back.');
            }
            if ($node instanceof OrElse && $of instanceof OrElse) {
                throw new Problem($of->position, 'Only one `??` says what comes there.');
            }
            $node = $of;
        }

        return $type;
    }

    /** An error that a function gives back, and is meant to fail with. */
    private static function failOr(Type $type, Expression $node, ?string $write): ?string
    {
        return $type->error > 0 ? 'fail ' . Habits::text($node) : $write;
    }

    /** How to turn a number into text, for who tries to add the two. */
    private static function insert(Type $wanted, Type $actual, Expression $node): ?string
    {
        return $wanted === Type::string() && $actual->isNumber() ? Habits::asText($node) : self::convert($wanted, $actual, $node);
    }

    /** How to make a float of an int, or the other way around. */
    public static function convert(Type $wanted, Type $actual, Expression $node): ?string
    {
        if ($actual->function !== null && $actual->function->result === $wanted) {
            return Habits::text($node) . ($actual->function->parameters === [] ? '()' : '(...)');
        }
        if ($actual->generic === 'async.Task' && $actual->arguments[0] === $wanted) {
            return 'async.wait(' . Habits::text($node) . ')' . ($actual->arguments[1]->errors() === [] ? '' : '?');
        }
        if ($wanted === Type::string() && $actual === Type::sql()) {
            return '"{' . Habits::text($node) . '}"';
        }
        if ($wanted->inner === Type::float() && $actual === Type::int()) {
            $wanted = Type::float();
        }
        if (!$wanted->isNumber() || !$actual->isNumber() || $wanted === $actual) {
            return null;
        }
        if ($node instanceof Integer && $node->name === null) {
            return "{$node->value}.0";
        }
        if ($node instanceof Decimal && $node->name === null) {
            return $node->value === round($node->value) && abs($node->value) < 1e15 ? (string) (int) $node->value : var_export($node->value, true) . '.toInt()';
        }
        if ($node instanceof Binary && $wanted === Type::float()) {
            // Not all of `1 / 3`, which is 0 by then.
            return self::convert($wanted, $actual, $node->left) . " {$node->operator->value} ...";
        }
        $text = Habits::text($node);

        return (str_starts_with($text, '...') ? '(...)' . substr($text, 3) : $text) . ($wanted === Type::float() ? '.toFloat()' : '.toInt()');
    }

    private function loop(Block $body): bool
    {
        $this->loops[] = false;
        $this->block($body, false);

        return array_pop($this->loops);
    }

    /** It runs at every way out of the block around it, so it has none itself. */
    private function defer(Defer $node): void
    {
        if ($this->isDeferred) {
            throw new Problem($node->position, 'A `defer` cannot stand in another one. Put what it does at the end of the one around it, or write the two one after the other.');
        }
        $loops = $this->loops;
        $this->loops = [];
        $this->isDeferred = true;
        $this->block($node->body, false);
        $this->isDeferred = false;
        $this->loops = $loops;
    }

    private static function cannotLeave(Position $position, string $word): Problem
    {
        return new Problem($position, "A `defer` cannot leave with `{$word}`, as it runs when its block is left already. To do something only sometimes, write an `if`.", 'if ... { ... }');
    }

    private function return(ReturnResult $node): void
    {
        if ($this->isDeferred) {
            throw self::cannotLeave($node->position, 'return');
        }
        if ($this->function === null) {
            if ($this->isTest && $node->value === null) {
                return;
            }
            throw $this->isTest
                ? new Problem($node->position, 'A test gives nothing back. `return` alone ends it.', 'return')
                : new Problem($node->position, '`return` works only in a function. The script ends with `program.exit`.', 'program.exit(' . ($node->value instanceof Integer ? $node->value->value : 0) . ')');
        }
        if ($this->isDefault || $this->ofParameter !== null) {
            throw new Problem($node->position, 'A default gives a value, and has nothing to return from.');
        }
        $result = $this->function->result;
        if ($result === Type::never()) {
            throw new Problem($node->position, 'This function is `never`, so it does not come back, and has no `return`. It ends the program.', 'program.exit(' . ($node->value instanceof Integer ? $node->value->value : 0) . ')');
        }
        if ($result === Type::anything()) {
            $index = count($this->returned ?? []);
            $this->returned[] = [$node, null];
            // A `none` alone has no type here: the other values say it, and resultFound() puts the `?` on.
            if ($node->value !== null && !$node->value instanceof Nothing) {
                $this->returned[$index][1] = $this->value($node->value);
            }
            return;
        }
        if ($node->value === null) {
            if ($result !== Type::nothing()) {
                throw new Problem($node->position, "This function must give back {$result->described()}.");
            }
            return;
        }
        $type = $this->value($node->value, $result);
        if ($result === Type::nothing()) {
            throw $this->withoutResult(new Problem($node->value->position, 'This function has no result type.', "): {$type->name} {"));
        }
        if ($type !== $result) {
            throw new Problem($node->value->position, "This function gives back {$result->described()}, not {$type->described()}.", self::failOr($type, $node->value, self::convert($result, $type, $node->value)));
        }
    }

    private function fail(Fail $node): Type
    {
        if ($this->isDeferred) {
            throw new Problem($node->position, 'A `defer` cannot fail, as it runs when its block is left already. Say what is wrong with `program.warn`, or do this at the end of the block, without `defer`.', 'program.warn("...")');
        }
        if ($node->error instanceof StructOf) {
            // It says best what is wrong with the name.
            $this->error($node->error->struct, $node->error->position);
        }
        $call = $node->error instanceof Propagate ? $node->error->call : $node->error;
        $called = $call instanceof Call && $this->seen($call->name ?? $call->function) === null ? $this->functions[$call->function] ?? null : null;
        if ($called !== null && $called->fails !== [] && $called->result->error === 0) {
            throw new Problem($node->error->position, self::nameOf($call) . ' gives no error for `fail`, but can fail by itself. A function that always fails is called without `fail`, with a `?` after it.', Habits::text($call) . '?');
        }
        $error = $this->value($node->error);
        if (($error->inner->error ?? 0) > 0) {
            throw new Problem($node->error->position, "`fail` needs an error, and this may be missing: it is {$error->described()}. Say with `??` which one counts then.", 'fail ' . Habits::text($node->error) . ' ?? ...');
        }
        if ($error->error === 0) {
            throw new Problem($node->error->position, "`fail` needs an error, and this is {$error->described()}.", $error->isStruct || $error->isParameter ? null : "error Wrong { problem: string }");
        }
        $this->needListed([$error->name => $error], $node->position);

        return Type::never();
    }

    /**
     * A function says in its first line what it can fail with. The script itself has none.
     *
     * @param array<string, Type> $errors
     */
    private function needListed(array $errors, Position $position): void
    {
        if ($errors !== [] && $this->isDeferred) {
            throw new Problem($position, 'A `defer` cannot pass on ' . self::names($errors) . ', as it runs when its block is left already. Handle it here with `catch`.', self::armFor($errors) . ' -> ...');
        }
        if ($this->found !== null) {
            $this->found += $errors;

            return;
        }
        $missing = $this->function === null ? [] : array_diff_key($errors, $this->function->fails);
        if ($missing !== [] && ($this->isDefault || $this->ofParameter !== null)) {
            throw new Problem($position, 'A default cannot fail, and this one can with ' . self::names($missing) . '. Handle it here with `catch`.', self::armFor($missing) . ' -> ...');
        }
        if ($missing !== [] && $this->function->result === Type::never()) {
            throw new Problem($position, 'This function is `never`, so it does not come back, also not with ' . self::names($missing) . '. Handle that here with `catch`, or let the function give the error, and write `fail` where it is called.', self::armFor($missing) . ' -> ...');
        }
        if ($missing !== [] && $this->isGivenAway) {
            throw new Problem($position, 'Where this function goes, nothing handles ' . self::names($missing) . '. Handle it here with `catch`.', self::armFor($missing) . ' -> ...');
        }
        if ($missing !== []) {
            throw new Problem($position, 'This function has to say that it can fail with ' . $this->failuresAs($missing) . '.', 'fails ' . $this->failsWritten($this->function->fails + $missing));
        }
    }

    /**
     * What an arm for the first of these starts with. Nobody can name what is in an `E`.
     *
     * @param array<string, Type> $errors
     */
    private static function armFor(array $errors): string
    {
        $first = array_key_first($errors);

        return $errors[$first]->isParameter ? '_' : $first;
    }

    /** @param array<string, mixed> $names */
    protected static function names(array $names): string
    {
        $quoted = array_map(static fn(string $name): string => "`{$name}`", array_keys($names));
        $last = array_pop($quoted);

        return $quoted === [] ? $last : implode(', ', $quoted) . " and {$last}";
    }

    /**
     * The name of a set with just these errors, of which there are several, or null.
     *
     * @param array<string, Type> $errors
     */
    private function setOf(array $errors): ?string
    {
        foreach (count($errors) < 2 ? [] : array_keys($this->given) as $name) {
            if (!isset($this->broken[$name]) && $this->isSet($name) && $this->errorsOf($name) == $errors) {
                return $name;
            }
        }

        return null;
    }

    /**
     * What something fails with, for a message: a name for all of it comes first.
     *
     * @param array<string, Type> $errors
     */
    private function failuresAs(array $errors): string
    {
        $set = $this->setOf($errors);

        return ($set === null ? '' : "`{$set}`, which is ") . self::names($errors);
    }

    /** @param array<string, Type> $errors */
    private function failsWritten(array $errors): string
    {
        return $this->setOf($errors) ?? implode(', ', array_keys($errors));
    }

    private function propagate(Propagate $node, ?Type $expected): Type
    {
        $type = $this->anyCall($node->call, true, $this->wantedOf($node->call, $expected));
        $fails = $this->failsOf($node->call);
        $this->refuseHandled($node->call, $node->position, 'Remove the `?`.');
        if ($fails === [] && !$this->isCopy) {
            throw $type->inner === null
                ? new Problem($node->position, $this->cannotFail($node->call) . ' Remove the `?`.')
                : new Problem($node->position, self::nameOf($node->call) . " gives {$type->described()}, which may be missing. That is no failure: say with `??` what counts then, or leave there.", Habits::text($node->call) . ' ?? ' . $this->wayOut());
        }
        $this->needListed($fails, $node->position);

        return $type;
    }

    protected function cannotFail(Call|CallValue|MethodCall $call): string
    {
        return self::nameOf($call) . ' cannot fail.';
    }

    /** What to write after a `??` to go no further, where this is known. */
    private function wayOut(): string
    {
        $result = $this->function?->result;

        return match (true) {
            $this->isDeferred => '...',
            $result?->inner !== null => 'return none',
            ($this->function->fails ?? []) !== [] => 'fail ' . array_key_first($this->function->fails) . ($this->function->fails[array_key_first($this->function->fails)]->fields === [] ? '' : ' { ... }'),
            default => '...',
        };
    }

    /**
     * A call that can fail, without a word about that.
     *
     * @param array<string, Type> $fails
     */
    protected function unhandled(Call|CallValue|MethodCall $node, array $fails): Problem
    {
        $call = Habits::text($node);
        $who = self::nameOf($node) . ' can fail with ' . $this->failuresAs($fails) . '.';
        if (!$this->isDeferred && ($this->function === null || $this->found !== null || array_diff_key($fails, $this->function->fails) === [])) {
            return new Problem($node->position, "{$who} Pass that on with `?`, or handle it with `catch`.", "{$call}?");
        }
        $write = "{$call} catch { " . implode(', ', array_map(static fn(string $name, Type $error): string => ($error->isParameter ? '_' : $name) . ' -> ...', array_keys($fails), $fails)) . ' }';

        return new Problem($node->position, $who . match (true) {
            $this->isDeferred => ' Handle it with `catch`, as a `defer` cannot pass it on.',
            $this->isDefault, $this->ofParameter !== null => ' Handle it with `catch`, as a default cannot fail.',
            $this->function->result === Type::never() => ' Handle it with `catch`, as a function that is `never` does not come back, also not with a failure.',
            $this->isGivenAway => ' Handle it with `catch`, as nothing does where this function goes.',
            default => ' Handle it with `catch`. To pass it on with `?`, this function has to say `fails ' . $this->failsWritten($this->function->fails + $fails) . '`.',
        }, $write);
    }

    /** What a call has to give where a `string?` is wanted: most give a `string`. */
    protected function wantedOf(Call|CallValue|MethodCall $call, ?Type $wanted): ?Type
    {
        if (!$call instanceof Call) {
            return $wanted?->inner ?? $wanted;
        }
        // A `null` is one of the values that these can read. A whole row is there, or it is `mysql.NoRow`.
        $canBeNone = $call->function === 'json.read' || ($call->function === 'mysql.one' && $wanted?->inner?->isStruct === false);

        return $canBeNone ? $wanted : $wanted?->inner ?? $wanted;
    }

    /** @param bool $isHandled Whether a `?` or a `catch` is there for its failures. */
    private function anyCall(Call|CallValue|MethodCall $node, bool $isHandled, ?Type $expected): Type
    {
        return match (true) {
            $node instanceof Call => $this->call($node, $isHandled, $expected),
            $node instanceof CallValue => $this->callValue($node, $node->function, $node->arguments, $isHandled),
            default => $this->method($node, $isHandled, $expected),
        };
    }

    /** @return array<string, Type> What a call that was looked at can fail with. */
    protected function failsOf(Expression $call): array
    {
        return match (true) {
            isset($this->callees[$call]) => $this->types[$this->callees[$call]]->function->fails ?? [],
            $call instanceof Call && self::isSure($call) !== null => [],
            $call instanceof Call && $call->function === 'mysql.each' => $this->types[$call->arguments[count($call->arguments) - 1]]->function->fails ?? [],
            $call instanceof Call => $this->functions[$call->function]->fails ?? [],
            default => [],
        };
    }

    /** What is called, for messages. */
    protected static function nameOf(Call|CallValue|MethodCall $call): string
    {
        $name = match (true) {
            $call instanceof Call => $call->function,
            $call instanceof MethodCall => $call->method,
            default => Habits::text($call->function),
        };

        return str_contains($name, '...') ? 'This function' : "`{$name}`";
    }

    /**
     * Calls the function that a value is.
     *
     * @param list<Expression> $arguments
     */
    private function callValue(Call|CallValue|MethodCall $node, Expression $function, array $arguments, bool $isHandled): Type
    {
        $type = $this->value($function);
        $who = self::nameOf($node);
        if ($type->inner?->function !== null) {
            throw new Problem($function->position, "This may be missing: it is {$type->described()}. Say with `??` what is called then.", '(' . Habits::text($function) . ' ?? ...)(...)');
        }
        $signature = $type->function ?? throw new Problem($node->position, ($who === 'This function' ? 'This' : $who) . " is {$type->described()}, and only a function can be called.");
        if (count($arguments) !== count($signature->parameters)) {
            $hasDefaults = array_any($this->functions, static fn(Signature $one): bool => $one->defaults !== [] && $one->takes(count($arguments)) && Type::function($one) === $type);
            throw new Problem($node->position, "{$who} takes " . self::values(count($signature->parameters)) . ', and got ' . count($arguments) . '.' . ($hasDefaults ? ' A function that is a value gets all of them, also those with a default.' : ''));
        }
        foreach ($arguments as $index => $argument) {
            $this->expect($argument, $signature->parameters[$index], $who);
        }
        $this->callees[$node] = $function;
        $this->types[$node] = $signature->result;
        if ($signature->fails !== [] && !$isHandled) {
            throw $this->unhandled($node, $signature->fails);
        }

        return $signature->result;
    }

    private function catch(CatchFailures $node, bool $wants, ?Type $expected, bool $mayGiveNothing = false): Type
    {
        $type = $this->anyCall($node->call, true, $this->wantedOf($node->call, $expected));
        // As in `mysql.run(...) catch { mysql.Duplicate -> {} }` at the end.
        $wants = $wants && (!$mayGiveNothing || ($type->hasValue() && !array_any($node->arms, static fn(CatchArm $arm): bool => $arm->body->statements === [])));
        $name = self::nameOf($node->call);
        if ($wants && $expected === null && $type->hasValue() && $type->inner === null && array_any($node->arms, static fn(CatchArm $arm): bool => count($arm->body->statements) === 1 && $arm->body->statements[0] instanceof Nothing)) {
            // Nothing else says so, but then all of it is what may be missing.
            $expected = Type::maybe($type);
        }
        $wants || $this->refuseUnheard($node->call, $type, Habits::text($node->call) . ' catch { ... }');
        // So that an arm can say `none` where the call always gives something.
        $type = $wants ? $this->fit($node->call, $type, $expected) : $type;
        $left = $fails = $this->failsOf($node->call);
        $this->refuseHandled($node->call, $node->position, 'Remove the `catch`.');
        if ($fails === [] && !$this->isCopy) {
            throw new Problem($node->position, $this->cannotFail($node->call) . ' Remove the `catch`.');
        }
        if ($wants && !$type->hasValue()) {
            throw new Problem($node->call->position, "{$name} gives nothing back, so there is no value here when it works. Handle the failure on a line of its own.", Habits::text($node->call) . ' catch { ... }');
        }
        $before = count($this->problems);
        foreach ($node->arms as $arm) {
            if ($left === [] && !$this->isCopy) {
                throw new Problem($arm->position, 'This is never reached: every failure is handled already.');
            }
            $error = null;
            if ($arm->error === null) {
                $left = [];
            } elseif ($this->isSet($arm->error)) {
                throw new Problem($arm->position, "`{$arm->error}` is a set of errors, and an arm is for one. All that are left have the arm `_`.", '_ -> ...');
            } elseif ($this->failuresOf($arm->error) !== null) {
                throw new Problem($arm->position, "`{$arm->error}` stands for any failures, and an arm is for one. All of them have the arm `_`.", '_ -> ...');
            } elseif (!isset($fails[$arm->error]) && array_any($fails, static fn(Type $one): bool => $one->isParameter)) {
                throw new Problem($arm->position, "{$name} can fail with anything here, so nobody knows whether `{$arm->error}` is one of those. All of them have the arm `_`.", '_ -> ...');
            } elseif (!isset($fails[$arm->error])) {
                throw new Problem($arm->position, "{$name} does not fail with `{$arm->error}`, but with " . self::names($fails) . '.');
            } elseif (!isset($left[$arm->error])) {
                throw new Problem($arm->position, "`{$arm->error}` is handled twice.");
            } else {
                $error = $fails[$arm->error];
                unset($left[$arm->error]);
            }
            $outside = $this->variables;
            foreach ($arm->fields as [$position, $field, $given]) {
                $fieldType = $error === null
                    ? throw new Problem($position, '`_` is for any failure, so it has no fields.')
                    : $error->fields[$field]['type'] ?? throw $this->noField($error->name, $error->fields, $field, $position);
                if (isset($this->variables[$given])) {
                    throw new Problem($position, "There is already a variable `{$given}` here. Give the field another name.", "{$field}: other");
                }
                $this->declare($given, $position, $fieldType, false);
            }
            $wants || $this->refuseIdle($arm->body, $arm->error ?? '_');
            $given = $this->block($arm->body, $wants, $type);
            $this->variables = $outside;
            if ($wants && $mayGiveNothing && $given === Type::nothing() && !array_any($node->arms, static fn(CatchArm $one): bool => self::idle($one->body) !== null)) {
                // An arm only does something, so this is not what the function gives. Once more, as in the middle of it.
                array_splice($this->problems, $before);

                return $this->catch($node, false, null);
            }
            if ($wants && $given !== null && $given !== Type::never() && $given !== $type && $before === count($this->problems)) {
                throw new Problem($arm->body->statements[count($arm->body->statements) - 1]->position ?? $arm->position, $given === Type::nothing()
                    ? "This must give {$type->described()} in place of the result, or leave with {$this->waysOut()}."
                    : "{$name} gives {$type->described()}, and this is {$given->described()}.");
            }
        }
        if ($node->passesOn !== null) {
            if ($left === [] && !$this->isCopy) {
                throw new Problem($node->passesOn, 'Every failure is handled, so there is nothing for `?` to pass on. Remove it.');
            }
            $this->needListed($left, $node->passesOn);
        } elseif ($left !== []) {
            throw new Problem($node->position, "{$name} can also fail with " . $this->failuresAs($left) . '. Handle it, or pass it on with `?` after the `}`.', self::armFor($left) . ' -> ...');
        }
        if ($before !== count($this->problems)) {
            // Already reported, inside.
            $type = Type::nothing();
        }
        $this->types[$node] = $wants ? $type : Type::nothing();

        return $this->types[$node];
    }

    /** A mistake that async.attempt has caught may not vanish without a word in the source. */
    private function refuseUnheard(Expression $node, Type $type, string $text): void
    {
        if (self::isOutcome($type)) {
            throw new Problem($node->position, 'Nothing looks at what came of this, so a mistake in there would vanish without a word. Take it, and look at it with `match`.', "let result = {$text}");
        }
    }

    private static function isOutcome(Type $type): bool
    {
        $inside = $type->item ?? $type->value ?? $type->inner ?? ($type->generic === 'async.Task' ? $type->arguments[0] : null);

        return $type->generic === 'async.Outcome' || ($inside !== null && self::isOutcome($inside));
    }

    /** An arm with only a value, where nothing takes it: who wants to do nothing writes `none` in other languages. */
    private function refuseIdle(Block $body, string $before): void
    {
        $only = self::idle($body);
        if ($only !== null) {
            throw new Problem($only->position, 'Nothing takes the value of this arm. One that does nothing is `{}`.', "{$before} -> {}");
        }
    }

    /** The value that is all there is in a block, if it cannot do anything. */
    private static function idle(Block $body): ?Node
    {
        $only = count($body->statements) === 1 ? $body->statements[0] : null;
        if ($only instanceof Nothing || $only instanceof Name || $only instanceof Integer || $only instanceof Decimal || $only instanceof Boolean || $only instanceof Text || $only instanceof ListOf || $only instanceof Range) {
            return $only;
        }

        return null;
    }

    /** What can stand here to go no further. */
    private function waysOut(): string
    {
        $ways = [
            ...(($this->function !== null || $this->isTest) && !$this->isDeferred ? ['`return`'] : []),
            ...($this->loops !== [] ? ['`continue`', '`break`'] : []),
            ...(($this->function === null || $this->function->fails !== []) && !$this->isDeferred ? ['`fail`'] : []),
            ...(($this->function === null && !$this->isTest) || $this->isDeferred ? ['`program.exit(1)`'] : []),
        ];
        $last = array_pop($ways);

        return $ways === [] ? $last : implode(', ', $ways) . " or {$last}";
    }

    /** The type of a value, or what it becomes where a `string?` is wanted. */
    protected function fit(Expression $node, Type $type, ?Type $wanted): Type
    {
        if ($wanted?->takesAnyFailure() === true) {
            // It says itself what it fails with, and is looked at again once that is known.
            return $this->types[$node] = $type;
        }
        if ($wanted !== null && $this->isSqlValue($wanted) && !$this->isSqlValue($type)) {
            return $this->sqlValue($node, $type, $wanted);
        }
        if (self::isSql($wanted) && ($type->inner ?? $type) === Type::string()) {
            // That of mysql.raw is all that becomes one.
            $type = $node->position->isLibrary && $node->position->file === 'mysql.pep' ? Type::sql() : throw $this->noSql($node);
        }
        $function = $wanted?->inner ?? $wanted;
        if ($function !== null && $type !== $function && $type->fitsIn($function)) {
            if ($type->function?->fails === []) {
                $this->loose[$type->plain()->name] = true;
            }
            $type = $function;
        }
        if ($type->function !== null && $function?->function !== null && $type !== $function) {
            $this->refuseLeftOut($node, $type, $function->function->parameters);
        }
        if ($type->function !== null && $function?->function !== null && $type !== $function && $type->function->parameters === $function->function->parameters && $type->function->result === $function->function->result) {
            $more = array_diff_key($type->function->fails, $function->function->fails);
            throw new Problem($node->position, 'This function can fail with ' . self::names($more) . ', and here it may ' . ($function->function->fails === [] ? 'not fail' : 'only fail with ' . self::names($function->function->fails)) . '. Handle it in the function with `catch`.', self::armFor($more) . ' -> ...');
        }
        if ($type->function?->result === Type::nothing() && isset($this->names[$node]) && $function?->function?->result->hasValue() === true && $function->function->result !== Type::anything()) {
            $this->wantedOf[$this->names[$node]] ??= $function;
        }
        $this->types[$node] = $type;
        if ($wanted?->inner === null || $type !== $wanted->inner) {
            return $type;
        }
        $this->wrapped[$node] = $wanted;

        return $wanted;
    }

    private static function isSql(?Type $type): bool
    {
        return $type !== null && ($type->inner ?? $type) === Type::sql();
    }

    /** Where a type that is written makes both a `mysql.Sql`, if the text is written there. */
    private static function areSqlAndText(Type $one, Type $other): bool
    {
        return $one !== $other && array_all([$one, $other], static fn(Type $type): bool => $type === Type::sql() || $type === Type::string());
    }

    /** What stands between a `string` and a statement. Only what the source says is a `mysql.Sql`: this says how it becomes one, or that it is a value. */
    private function noSql(Expression $node): Problem
    {
        $isPart = isset($this->partOf[$node]);
        $start = ($node instanceof Name ? "`{$node->name}`" : 'This') . ' is a `string`, which can be anything, and a statement is only what the source says.';
        // The list that a `join` is of may be what needs the type.
        $of = $node instanceof MethodCall && $node->method === 'join' ? $node->object : $node;
        $from = $of instanceof Name ? $this->seen($of->name)['from'] ?? null : null;
        $wanted = $of === $node ? 'mysql.Sql' : 'list<mysql.Sql>';
        if ($from !== null && ($from instanceof Parameter || $of !== $node || self::isPiece($from->value))) {
            $given = "Give `{$of->name}` the type `{$wanted}` in line {$from->position->line}";
            if ($from instanceof Parameter) {
                return $isPart
                    ? $this->isValue($node, " {$given}, if it is a part of the statement.")
                    : new Problem($node->position, "{$start} {$given}.", "{$of->name}: {$wanted}");
            }
            $first = $from->value instanceof ListOf && $from->value->items === [] ? '[]' : Habits::calculated($from->value);
            $first = strlen($first) > 80 || str_contains($first, "\n") || str_contains($first, '(...)') ? '...' : $first;

            return new Problem($node->position, "{$start} {$given}." . ($of === $node ? ' If it is a value, write `?` and give it after the statement.' : ''), ($from->changes ? 'let mut' : 'let') . " {$of->name}: {$wanted} = {$first}");
        }
        $field = $node instanceof Field ? $this->types[$node->object] ?? null : null;
        if ($field !== null && isset($field->fields[$node->name])) {
            $given = " Give the field `{$node->name}` of `{$field->name}` the type `mysql.Sql`";

            return $isPart ? $this->isValue($node, "{$given}, if it is a part of the statement.") : new Problem($node->position, "{$start}{$given}.", "{$node->name}: mysql.Sql");
        }
        $called = $node instanceof Propagate || $node instanceof CatchFailures ? $node->call : $node;
        $function = $called instanceof Call && !isset($this->callees[$called]) && !in_array(strstr($called->function, '.', true), Lexer::MODULES, true) ? self::nameOf($called) : null;
        if ($function !== null) {
            $given = " Let {$function} give a `mysql.Sql`";

            return $isPart ? $this->isValue($node, "{$given}, if that is a part of the statement.") : new Problem($node->position, "{$start}{$given}.", '): mysql.Sql {');
        }

        return $isPart ? $this->isValue($node, ' A part that is no value, such as what to sort by, is chosen with `match` between texts, as a `mysql.Sql`.') : new Problem($node->position, "{$start} Choose between texts with `if` or `match`. For a statement from a file of your own there is `mysql.raw`, and whoever writes that answers for what is in it.");
    }

    /** The one mistake that lets strangers write statements of their own. */
    private function isValue(Expression $node, string $more = ''): Problem
    {
        $around = $this->partOf[$node] ?? $node;
        $text = Habits::text($node);

        return new Problem(
            $around instanceof Text ? $around->position : $node->position,
            "Values do not go into the text of a statement. Write `?` for each, and give them after it.{$more}",
            $this->statement === null ? '?' : "{$this->statement}(\"... where id = ?\", " . (str_contains($text, '...') ? 'id' : $text) . ')',
        );
    }

    /** Whether it can be a part of a statement, as far as can be seen: a text that is written, or a choice between some. */
    private static function isPiece(Expression $node): bool
    {
        $last = static fn(?Block $block): bool => ($last = $block?->statements[count($block->statements) - 1] ?? null) instanceof Expression && self::isPiece($last);

        return match (true) {
            $node instanceof Text => true,
            $node instanceof Binary => $node->operator === Operator::Add && (self::isPiece($node->left) || self::isPiece($node->right)),
            $node instanceof IfElse, $node instanceof IfLet => $last($node->then) || $last($node->else),
            $node instanceof MatchOn => array_any($node->arms, static fn(MatchArm $arm): bool => $last($arm->body)),
            $node instanceof OrElse => $last($node->other),
            default => false,
        };
    }

    /** A part of a statement, in braces or next to a `+`. */
    private function part(Expression $node, Text|Binary $around): void
    {
        $this->partOf[$node] = $around;
        $type = $this->value($node, Type::sql());
        if ($type->inner === Type::sql()) {
            throw $this->maybeMissing($node, $type);
        }
        if ($type !== Type::sql()) {
            throw $this->isValue($node);
        }
    }

    /** Whether it is the `mysql.Value` that values of several types can become. */
    private function isSqlValue(?Type $type): bool
    {
        return $type !== null && ($type->inner ?? $type) === ($this->structs['mysql.Value'] ?? null);
    }

    /** A number, a text and so on where a `mysql.Value` is wanted, which it becomes: see Lowering::sqlValue(). */
    private function sqlValue(Expression $node, Type $type, Type $wanted): Type
    {
        $list = $type->inner ?? $type;
        if ($list->item !== null && $this->isSqlValue($list->item)) {
            // `ids.map(fn(x): mysql.Value { x })`, where `ids` alone would do.
            $made = $node instanceof MethodCall && $node->method === 'map' ? $node->arguments[0] ?? null : null;
            $only = $made instanceof FunctionOf && count($made->body->statements) === 1 ? $made->body->statements[0] : null;
            throw new Problem($node->position, "One `mysql.Value` can be a list of plain values, such as a `list<int>`, and this is {$type->described()}. For `in (?)` give the plain list as it is. To add each of these for a `?` of its own, join the lists: `values += more`.",
                $only instanceof Name && $only->name === ($made->parameters[0]->name ?? null) ? Habits::text($node->object) : null);
        }
        $simple = $type->inner ?? $type->item ?? $type;
        if (!in_array($simple, [Type::int(), Type::float(), Type::bool(), Type::string()], true) && !$simple->isPlainEnum() && !$simple->isParameter && $type !== Type::never()) {
            $isMissing = $type->inner?->item !== null;
            throw new Problem($node->position, 'A `mysql.Value` is made of an `int`, a `float`, a `bool`, a `string`, an enum without data, one of these that may be missing, or a list of these, and this is ' . $type->described() . '.'
                . ($isMissing ? ' Say with `??` what counts when there is none.' : ''), $isMissing ? Habits::text($node) . ' ?? []' : ($type === Type::sql() ? '"{' . Habits::text($node) . '}"' : ($type->generic === 'json.Field' ? 'json.valueOf(' : 'json.write(') . Habits::text($node) . ')'));
        }
        $this->types[$node] = $type;
        $this->wrapped[$node] = $wanted;

        return $wanted;
    }

    private function ifLet(IfLet $node, bool $wants, ?Type $expected): Type
    {
        $type = $this->value($node->value);
        if ($type->inner === null) {
            throw new Problem($node->value->position, "This is {$type->described()}, and always there. `if let` is for what may be missing.", "let {$node->name} = ...");
        }
        $before = count($this->problems);
        [$then, $else] = $this->bothSides($node, $wants, $expected, function (?Type $expected) use ($node, $wants, $type): ?Type {
            $outside = $this->variables;
            $this->declare($node->name, $node->position, $type->inner, false);
            $then = $this->block($node->then, $wants, $expected);
            $this->variables = $outside;

            return $then;
        });

        return $this->sides($node, $before, $then, $else);
    }

    /**
     * The types of both sides of an `if`. An empty list or map on one of them gets that of the other, which is looked at before it.
     *
     * @param \Closure(?Type): ?Type $then Looks at the first side, for what is expected there.
     * @return array{?Type, ?Type}
     */
    private function bothSides(IfElse|IfLet $node, bool $wants, ?Type $expected, \Closure $then): array
    {
        if ($node->else === null) {
            return [$then($expected), Type::nothing()];
        }
        if (!$wants || $expected !== null) {
            return [$then($expected), $this->block($node->else, $wants, $expected)];
        }
        if (self::isEmpty($node->then) && !self::isEmpty($node->else)) {
            $before = count($this->problems);
            $else = $this->block($node->else, true);

            // With a mistake there, nobody knows what this side is to be.
            return [$before === count($this->problems) ? $then(self::forEmpty($else)) : null, $else];
        }
        $before = count($this->problems);
        $first = $then(null);
        if (!self::isEmpty($node->else)) {
            return [$first, $this->block($node->else, true)];
        }

        return [$first, $before === count($this->problems) ? $this->block($node->else, true, self::forEmpty($first)) : null];
    }

    /** Whether a block gives a `[]` that says nothing of its type, whichever way it goes. */
    private static function isEmpty(Block $block): bool
    {
        $last = $block->statements[count($block->statements) - 1] ?? null;

        return match (true) {
            $last instanceof ListOf => $last->items === [],
            $last instanceof IfElse, $last instanceof IfLet => $last->else !== null && self::isEmpty($last->then) && self::isEmpty($last->else),
            $last instanceof MatchOn => array_all($last->arms, static fn(MatchArm $arm): bool => self::isEmpty($arm->body)),
            default => false,
        };
    }

    /** What an empty list or map can take from the other side: nothing from one that leaves, or that is something else. */
    private static function forEmpty(?Type $other): ?Type
    {
        $type = $other?->inner ?? $other;

        return $type?->item !== null || $type?->key !== null ? $other : null;
    }

    private function orElse(OrElse $node, ?Type $expected): Type
    {
        $type = $this->value($node->value, $this->expectedBefore($node, $expected));
        if ($type->inner === null) {
            $fails = $this->failsOf($node->value);
            throw new Problem($node->position, $fails === [] ? "This is {$type->described()}, and always there. Remove the `??`." : 'A failure is handled with `catch`. `??` is for what may be missing.');
        }
        // With another side that may be missing as well, all of it may.
        $before = count($this->problems);
        $last = $node->other->statements[count($node->other->statements) - 1] ?? null;
        $isNone = $last instanceof Nothing;
        $other = $this->block($node->other, true, $isNone ? $type : $type->inner);
        if ($before !== count($this->problems) || $other === null) {
            throw array_pop($this->problems) ?? new \LogicException();
        }
        if ($other === Type::never() || $other === $type->inner) {
            return $type->inner;
        }
        if ($other === Type::nothing()) {
            throw new Problem($last->position ?? $node->other->position, "This must give {$type->inner->described()} where there is none, or leave with {$this->waysOut()}.");
        }
        if ($other !== $type) {
            throw new Problem($last->position ?? $node->other->position, "On the left of `??` is {$type->described()}, and this is {$other->described()}.", $last instanceof Expression ? self::convert($type->inner, $other, $last) : null);
        }

        return $type;
    }

    /**
     * What is expected on the left of a `??`, where nothing but that can say what is there: what all of it has to be, or else what stands on
     * the right. Null for all others, whose type would only be taken for one that may be missing.
     */
    private function expectedBefore(OrElse $node, ?Type $expected): ?Type
    {
        for ($first = $node->value; $first instanceof OrElse; $first = $first->value);
        $last = $node->other->statements[0] ?? null;
        if (($expected === null || !$expected->hasValue() || $expected === Type::anything()) && $last instanceof Expression && count($node->other->statements) === 1 && $this->isToldByResult($first)) {
            $before = count($this->problems);
            try {
                $expected = $this->value($last);
            } catch (Problem) {
                // It is told when its turn comes.
            }
            array_splice($this->problems, $before);
        }
        if ($node->value instanceof OrElse || $expected === null || !$expected->hasValue() || $expected === Type::anything()) {
            return $node->value instanceof OrElse ? $expected : null;
        }

        return match (true) {
            !$this->isToldByResult($first) => null,
            $expected->inner !== null => $expected,
            default => Type::maybe($expected),
        };
    }

    /** Whether it gives whatever is expected, as `json.read` does, and nothing in the call says what that is. */
    protected function isToldByResult(Expression $node): bool
    {
        return match (true) {
            $node instanceof Propagate, $node instanceof CatchFailures => $this->isToldByResult($node->call),
            default => $node instanceof Call && in_array($node->function, ['json.read', 'mysql.one'], true),
        };
    }

    private function match(MatchOn $node, bool $wants, ?Type $expected): Type
    {
        $subject = $this->value($node->subject);
        if ($subject->inner !== null) {
            throw new Problem($node->subject->position, "This is {$subject->described()}. For what may be missing use `if let` or `??`.", 'if let value = ... {');
        }
        if ($subject === Type::float()) {
            throw new Problem($node->subject->position, '`match` does not look at a `float`, as two that look the same can differ a little. Compare it with an `if`.', 'if ' . Habits::text($node->subject) . ' < 1.5 {');
        }
        if ($subject->isStruct || $subject->function !== null || $subject->key !== null) {
            throw new Problem($node->subject->position, "`match` looks at a value of an enum, a list, an `int`, a `string` or a `bool`, and this is {$subject->described()}.");
        }
        $before = count($this->problems);
        $seen = $sometimes = [];
        $isWhole = false;
        $type = null;
        // An empty list or map gets the type of the other arms, so those come first.
        $later = [];
        foreach ($node->arms as $arm) {
            if ($isWhole) {
                throw new Problem($arm->position, 'This is never reached: everything is handled already.');
            }
            $outside = $this->variables;
            foreach ($arm->patterns as $pattern) {
                if (count($arm->patterns) > 1 && ($pattern->fields !== [] || array_any($pattern->items ?? [], static fn(Pattern $item): bool => $item->name !== null))) {
                    throw new Problem($pattern->position, 'An arm for several patterns cannot take names from one of them.');
                }
                $key = $this->pattern($pattern, $subject);
                if ($arm->condition !== null && ($key === null || !isset($seen[$key]))) {
                    // It may leave the value to the arms below.
                    $sometimes[$key ?? ''] = true;
                    continue;
                }
                if ($key === '_') {
                    $isWhole = true;
                } elseif ($key !== null && isset($seen[$key])) {
                    throw new Problem($pattern->position, 'This is handled already, above.');
                }
                $seen[$key ?? ''] = true;
            }
            $all = $subject->isEnum ? array_keys($subject->variants) : ($subject === Type::bool() ? ['true', 'false'] : null);
            $isWhole = $isWhole || ($all !== null && array_diff($all, array_map(strval(...), array_keys($seen))) === []);
            if ($arm->condition !== null) {
                $this->expect($arm->condition, Type::bool(), 'The condition of an arm');
            }
            $wants || $this->refuseIdle($arm->body, Parser::written($arm->patterns));
            if ($wants && $expected === null && self::isEmpty($arm->body)) {
                $later[] = [$arm, $this->variables];
                $this->variables = $outside;
                continue;
            }
            $given = $this->block($arm->body, $wants, $expected);
            $this->variables = $outside;
            $type = $type === null ? $given : $this->sides($node, $before, $type, $given, $arm->position);
        }
        foreach ($before === count($this->problems) ? $later : [] as [$arm, $variables]) {
            [$outside, $this->variables] = [$this->variables, $variables];
            $given = $this->block($arm->body, true, self::forEmpty($type));
            $this->variables = $outside;
            $type = $type === null ? $given : $this->sides($node, $before, $type, $given, $arm->position);
        }
        if ($node->arms === []) {
            throw new Problem($node->position, 'A `match` needs arms.', '_ -> ...');
        }
        if (!$isWhole) {
            $missing = isset($all) ? array_values(array_diff($all, array_map(strval(...), array_keys($seen)))) : [];
            throw new Problem($node->position, $missing === []
                ? 'A `match` on ' . $subject->described() . ' needs an arm for all others.' . (isset($sometimes['_']) ? ' One with a condition does not count, as that may not be so.' : '')
                : 'This `match` does not handle ' . self::names(array_flip($missing)) . '.' . (array_intersect($missing, array_map(strval(...), array_keys($sometimes))) === [] && !isset($sometimes['_']) ? '' : ' An arm with a condition does not count, as that may not be so.'), ($missing[0] ?? '_') . ' -> ...');
        }
        if ($before !== count($this->problems)) {
            // Already reported, inside.
            $type = Type::nothing();
        }
        $this->types[$node] = $type;

        return $type;
    }

    /** Checks a pattern and gives names to what it takes. Gives a key for what it handles, or null when that is hard to say. */
    private function pattern(Pattern $pattern, Type $subject): ?string
    {
        if ($pattern->value !== null) {
            if ($pattern->value instanceof Text && array_any($pattern->value->parts, static fn(string|Expression $part): bool => !is_string($part))) {
                throw new Problem($pattern->position, 'A pattern is a fixed text, without values in it.');
            }
            if ($pattern->value instanceof Name && !$this->constants->isBroken($pattern->value)) {
                throw Parser::noPattern($pattern->position, $pattern->value->name);
            }
            $type = $this->value($pattern->value, $subject === Type::sql() ? $subject : null);
            if ($subject === Type::float()) {
                throw new Problem($pattern->position, 'A `float` is not compared by a pattern. Give it a name here, and compare that with an `if`.', 'x');
            }
            if ($type !== $subject) {
                throw new Problem($pattern->position, "This looks for {$type->described()}, and the value is {$subject->described()}.");
            }

            return match (true) {
                $pattern->value instanceof Boolean => $pattern->value->value ? 'true' : 'false',
                $pattern->value instanceof Integer => (string) $pattern->value->value,
                $pattern->value instanceof Text => 'text ' . implode($pattern->value->parts),
                default => null,
            };
        }
        if ($pattern->variant !== null) {
            if (!$subject->isEnum) {
                throw new Problem($pattern->position, "`{$pattern->variant}` is a variant, and the value is {$subject->described()}.");
            }
            $fields = $subject->variants[$pattern->variant]
                ?? throw new Problem($pattern->position, "`{$subject->name}` has no variant `{$pattern->variant}`, but " . self::names($subject->variants) . '.');
            foreach ($pattern->fields as [$position, $field, $given]) {
                $type = $fields[$field]['type'] ?? throw new Problem($position, "`{$pattern->variant}` has no field `{$field}`" . ($fields === [] ? '.' : ', but ' . self::names($fields) . '.'));
                $this->bind($given, $position, $type, $field);
            }

            return $pattern->variant;
        }
        if ($pattern->items !== null) {
            if ($subject->item === null) {
                throw new Problem($pattern->position, "This looks for a list, and the value is {$subject->described()}.");
            }
            foreach ($pattern->items as $item) {
                if ($item->name !== null) {
                    $this->bind($item->name, $item->position, $subject->item, null);
                } elseif ($item->value !== null) {
                    $this->pattern($item, $subject->item);
                }
            }

            return null;
        }

        return '_';
    }

    /** Gives a name to a part of what matched. */
    private function bind(string $name, Position $position, Type $type, ?string $field): void
    {
        if ($name === '_') {
            return;
        }
        $isConstant = $this->constants->has($name, $position);
        if (isset($this->variables[$name]) || $isConstant) {
            throw new Problem($position, 'There is already a ' . ($isConstant ? 'constant' : 'variable') . " `{$name}` here. Give " . ($field === null ? 'this' : 'the field') . ' another name.', $field === null ? "{$name}Part" : "{$field}: other");
        }
        $this->declare($name, $position, $type, false);
    }

    private function if(IfElse $node, bool $wants, ?Type $expected = null): Type
    {
        $this->expect($node->condition, Type::bool(), 'The condition of an `if`');
        $before = count($this->problems);
        [$then, $else] = $this->bothSides($node, $wants, $expected, fn(?Type $expected): ?Type => $this->block($node->then, $wants, $expected));

        return $this->sides($node, $before, $then, $else);
    }

    /**
     * What two blocks give of which one runs.
     *
     * @param int $before How many problems there were before them.
     */
    private function sides(IfElse|IfLet|MatchOn $node, int $before, ?Type $then, ?Type $else, ?Position $position = null): Type
    {
        if ($before !== count($this->problems) || $then === null || $else === null) {
            // Already reported, inside.
            $type = Type::nothing();
        } elseif ($then === Type::never()) {
            $type = $else;
        } elseif ($else === Type::never() || $then === $else) {
            $type = $then;
        } elseif ($then === Type::nothing() || $else === Type::nothing()) {
            $type = Type::nothing();
        } else {
            if ($node instanceof MatchOn) {
                throw new Problem($position ?? $node->position, "This arm gives {$else->described()}, and those before it {$then->described()}.", ...self::typeOfBoth($node, $then, $else));
            }
            throw new Problem($node->position, "One side of this `if` is `{$then->name}` and the other `{$else->name}`.", ...self::areSqlAndText($then, $else) ? self::typeOfBoth($node, $then, $else) : [$this->floatOf($then === Type::int() ? $node->then : $node->else, $then, $else)]);
        }
        $this->types[$node] = $type;

        return $type;
    }

    /**
     * The type to write for what gives one of these two, if there is one that takes both.
     *
     * @return array{write?: string, type?: string, of?: Position}
     */
    private static function typeOfBoth(IfElse|IfLet|MatchOn $node, Type $then, Type $else): array
    {
        $type = match (true) {
            $then->isNumber() && $else->isNumber() => 'float',
            self::areSqlAndText($then, $else) => 'mysql.Sql',
            default => null,
        };

        return $type === null ? [] : ['write' => "let value: {$type} = " . ($node instanceof MatchOn ? 'match' : 'if') . ' ... {', 'type' => $type, 'of' => $node->position];
    }

    /** What to write in the side of an `if` that is an int, when the other is a float. */
    private function floatOf(?Block $side, Type $then, Type $else): ?string
    {
        $last = $side->statements[count($side->statements) - 1] ?? null;

        return $last instanceof Expression && $then->isNumber() && $else->isNumber() ? self::convert(Type::float(), Type::int(), $last) : null;
    }

    /** The type of an expression that must have a value. */
    protected function value(Expression $node, ?Type $expected = null): Type
    {
        $before = count($this->problems);
        $type = match (true) {
            // Only a number that is written can be a float by itself.
            $node instanceof Integer => ($expected?->inner ?? $expected) === Type::float() ? Type::float() : Type::int(),
            $node instanceof Decimal => Type::float(),
            $node instanceof Boolean => Type::bool(),
            $node instanceof Name => $this->variable($node, $expected?->inner ?? $expected),
            $node instanceof Negate => $this->number($node->operand, '`-`'),
            $node instanceof Not => $this->expect($node->operand, Type::bool(), '`!`'),
            $node instanceof Invert => $this->expect($node->operand, Type::int(), '`~`'),
            $node instanceof Range => $this->range($node),
            $node instanceof Binary => $this->binary($node, $expected),
            $node instanceof Logic => $this->both($node->left, $node->right, Type::bool(), $node->and ? '`&&`' : '`||`'),
            $node instanceof Compare => $this->compare($node),
            $node instanceof Call, $node instanceof CallValue, $node instanceof MethodCall => $this->anyCall($node, false, $expected),
            $node instanceof FunctionOf => $this->functionOf($node, $expected?->inner ?? $expected),
            $node instanceof IfElse => $this->if($node, true, $expected),
            $node instanceof IfLet => $this->ifLet($node, true, $expected),
            $node instanceof MatchOn => $this->match($node, true, $expected),
            $node instanceof OrElse => $this->orElse($node, $expected),
            $node instanceof Nothing && $this->isSqlValue($expected) => Type::maybe(Type::string()),
            $node instanceof Nothing => $expected?->inner !== null ? $expected : throw ($expected === null || !$expected->hasValue() || $expected === Type::anything()
                ? new Problem($node->position, '`none` alone does not tell what is missing. Write the type.', 'let value: ...? = none', type: '...?')
                : new Problem($node->position, "Here has to be {$expected->described()}, and `none` is only for a type with a `?`.")),
            $node instanceof VariantOf => $this->variantOf($node, $expected),
            $node instanceof Propagate => $this->propagate($node, $expected),
            $node instanceof CatchFailures => $this->catch($node, true, $expected),
            $node instanceof Fail => $this->fail($node),
            $node instanceof Text => $this->textOf($node, self::isSql($expected)),
            $node instanceof ListOf => $this->listOf($node, $expected?->inner ?? $expected),
            $node instanceof MapOf => $this->mapOf($node, $expected?->inner ?? $expected),
            $node instanceof StructOf => $this->structOf($node, $expected),
            $node instanceof Field => $this->field($node, $expected),
            $node instanceof Item => $this->item($node),
            default => throw new \LogicException('Unchecked expression ' . $node::class),
        };
        if (count($this->problems) > $before) {
            // Something inside is wrong and reported; its type means nothing.
            throw array_pop($this->problems);
        }
        if (!$type->hasValue()) {
            throw new Problem($node->position, match (true) {
                $type === Type::never() && $node instanceof Call && $node->function === 'program.exit' => 'The program ends here, so this never gets a value.',
                $type === Type::never() && ($node instanceof Call || $node instanceof CallValue || $node instanceof MethodCall) => self::nameOf($node) . ' does not come back, so this never gets a value. Write the call on a line of its own.',
                $node instanceof Call, $node instanceof CallValue, $node instanceof MethodCall => self::nameOf($node) . ' gives no value back.',
                $node instanceof Propagate, $node instanceof CatchFailures => self::nameOf($node->call) . ' gives no value back.',
                $node instanceof Fail => 'A `fail` leaves here, so this never gets a value.',
                ($node instanceof IfElse || $node instanceof IfLet) && $node->else === null => 'An `if` used as a value needs an `else`.',
                $node instanceof MatchOn => 'This `match` gives no value in every arm.',
                default => 'This `if` gives no value on every side.',
            });
        }

        return $this->fit($node, $type, $expected);
    }

    protected function expect(Expression $node, Type $type, string $who): Type
    {
        $this->need($node, $this->value($node, $type), $type, $who);

        return $type;
    }

    protected function need(Expression $node, Type $actual, Type $type, string $who): void
    {
        if ($who === self::BEHIND && $actual->inner?->generic !== null && $actual->inner->generic === $type->generic) {
            throw self::nothingToSpread($node, $actual, $type->generic);
        }
        if ($actual !== $type) {
            throw new Problem(
                $node->position,
                "{$who} needs {$type->described()}, and this is {$actual->described()}.",
                match (true) {
                    $actual->inner === $type => Habits::text($node) . ' ?? ...',
                    $type->item !== null && $this->isSqlValue($type->item) => $actual->item === null ? '[' . Habits::text($node) . ']' : Habits::text($node) . '.map(fn(x): mysql.Value { x })',
                    $who === '`file.close`' && $actual->name === 'file.Writer' => 'file.finish(' . Habits::text($node) . ')?',
                    // With a `T` in it there is no line to write: what the `T` is, this value would say.
                    $type->function !== null && $type->isOpen() => null,
                    $type->function !== null => Habits::example($type, $node instanceof Name && $actual->function !== null ? $node->name : null),
                    $type === Type::bool() && $actual === Type::int() && $node instanceof Name => "{$node->name} != 0",
                    $type === Type::bool() && $node instanceof Binary && $node->operator->isOfBits() => Habits::calculated($node) . ' != 0',
                    default => self::insert($type, $actual, $node),
                },
            );
        }
    }

    private function both(Expression $left, Expression $right, Type $type, string $who): Type
    {
        $this->expect($left, $type, $who);

        return $this->expect($right, $type, $who);
    }

    /**
     * The types of two values that belong together. A list that is written, such as `[]`, gets that of the other one.
     *
     * @return array{Type, Type}
     */
    private function pair(Expression $left, Expression $right, ?Type $expected, bool $isSame): array
    {
        if ($expected === null && $this->isWritten($left) && (!$this->isWritten($right) || ($left instanceof ListOf && $left->items === []))) {
            $type = $this->value($right);

            return [$this->value($left, $type), $type];
        }
        $type = $this->value($left, $expected);

        // A `string` next to a statement is compared as what it is, which says best what is wrong.
        $isSame = $isSame && $type->function === null && (!self::isSql($type) || self::isPiece($right) || self::isSql($this->value($right)));

        return [$type, $this->value($right, $isSame || $type->item !== null ? $type : null)];
    }

    private function range(Range|ForRange $node): Type
    {
        $this->expect($node->from, Type::int(), 'The start of a range');
        $this->expect($node->to, Type::int(), 'The end of a range');

        return Type::list(Type::int());
    }

    protected function isWritten(Expression $node): bool
    {
        return $node instanceof ListOf || $node instanceof MapOf;
    }

    private function binary(Binary $node, ?Type $expected): Type
    {
        $sign = "`{$node->operator->value}`";
        if ($node->operator->isOfBits()) {
            foreach ([$node->left, $node->right] as $side) {
                $type = $this->value($side);
                if ($type === Type::bool() && ($node->operator === Operator::And || $node->operator === Operator::Or)) {
                    throw new Problem($node->position, "{$sign} works on the bits of an `int`. For a `bool` there is `{$node->operator->value}{$node->operator->value}`.", "{$node->operator->value}{$node->operator->value}");
                }
                $this->need($side, $type, Type::int(), $sign);
            }

            return Type::int();
        }
        if ($node->operator !== Operator::Add) {
            $left = $this->number($node->left, $sign);
            $right = $this->number($node->right, $sign);

            return $left === Type::float() ? $left : $right;
        }
        if (self::isSql($expected)) {
            $this->part($node->left, $node);
            $this->part($node->right, $node);

            return Type::sql();
        }
        $list = ($expected?->inner ?? $expected)?->item !== null ? $expected->inner ?? $expected : null;
        [$left, $right] = $this->pair($node->left, $node->right, $list, false);
        if (($left->inner ?? $left)->item !== null || ($right->inner ?? $right)->item !== null) {
            return $this->joined($node, $left, $right);
        }
        if ($left->key !== null && $left === $right) {
            throw new Problem($node->position, '`+` does not say which value counts when both maps have a key. In `merged` it is that of the second.', Habits::text($node->left) . '.merged(' . Habits::text($node->right) . ')');
        }
        if ($left === Type::sql() || $right === Type::sql()) {
            if ($expected !== Type::string() || $left === $right) {
                // A text next to it is a part of the statement as well, if it is written there.
                $left === Type::sql() || $this->part($node->left, $node);
                $right === Type::sql() || $this->part($node->right, $node);

                return Type::sql();
            }
        }
        if ($left === Type::string() || $right === Type::string()) {
            // Two texts are joined.
            $number = $left === Type::string() ? $node->right : $node->left;
            if ($left !== $right) {
                $other = $left === Type::string() ? $right : $left;
                throw new Problem($number->position, "`+` joins two texts, and this is {$other->described()}.", self::insert(Type::string(), $other, $number));
            }
            return $left;
        }
        foreach ([[$node->left, $left], [$node->right, $right]] as [$side, $type]) {
            if ($type->isParameter) {
                throw self::ofAny($side, $type, '`+` may not work on it', "add: fn({$type->name}, {$type->name}): {$type->name}");
            }
            if (!$type->isNumber()) {
                $this->need($side, $type, Type::int(), $sign);
            }
        }

        return $left === Type::float() ? $left : $right;
    }

    /** Two lists, one after the other. */
    private function joined(Binary $node, Type $left, Type $right): Type
    {
        foreach ([[$node->left, $left], [$node->right, $right]] as [$side, $type]) {
            if ($type->inner !== null) {
                $this->need($side, $type, $type->inner, '`+`');
            }
        }
        if ($left !== $right) {
            throw new Problem($node->position, "`+` joins two lists of the same type, and these are {$left->described()} and {$right->described()}.", match (true) {
                $left->item === $right => Habits::text($node->left) . ' + [' . Habits::text($node->right) . ']',
                $right->item === $left => '[' . Habits::text($node->left) . '] + ' . Habits::text($node->right),
                default => null,
            });
        }

        return $left;
    }

    /** A `T` can only be passed on, stored, compared and written down. */
    private static function ofAny(Expression $node, Type $type, string $what, string $write): Problem
    {
        return new Problem($node->position, "`{$type->name}` can be any type, so {$what}. Take a function for it as a parameter.", $write);
    }

    /** The type of a value to calculate with. An `int` next to a `float` becomes one: see Lowering. */
    private function number(Expression $node, string $who): Type
    {
        $type = $this->value($node);
        if ($type->isParameter) {
            throw self::ofAny($node, $type, "{$who} may not work on it", "calculate: fn({$type->name}, {$type->name}): {$type->name}");
        }
        if (!$type->isNumber()) {
            $this->need($node, $type, $type->inner === Type::float() ? $type->inner : Type::int(), $who);
        }

        return $type;
    }

    /** @param bool $isSql Whether it is to be a statement, or a part of one. */
    private function textOf(Text $node, bool $isSql): Type
    {
        foreach ($node->parts as $part) {
            if (is_string($part)) {
                $node->quote === null || $node->position->isLibrary || $this->refuseDollar($node, $part, $isSql);
                continue;
            }
            $outside = $this->inText;
            $this->inText = $node;
            try {
                $isSql ? $this->part($part, $node) : $this->shown($part, 'A text');
            } finally {
                $this->inText = $outside;
            }
        }

        return $isSql ? Type::sql() : Type::string();
    }

    /** `"Hello $name"` where there is a `name`, as PHP has it. Without such a variable, as in `"$5"`, a `$` is only that. */
    private function refuseDollar(Text $node, string $part, bool $isSql): void
    {
        preg_match_all('/\$([A-Za-z_]\w*)/', $part, $found);
        $name = array_find($found[1], fn(string $name): bool => $this->seen($name) !== null);
        if ($name === null) {
            return;
        }
        if ($isSql) {
            throw new Problem($node->position, "`\${$name}` in a statement is no value, and would be sent as it is. A value is a `?` there, and comes after the statement.", "\"... = ?\", {$name}");
        }
        throw new Problem($node->position, "A value in a text stands in `{ }`, and `\${$name}` would be shown as it is. For a plain `\${$name}` use a text in `'`.", Habits::withBraces($node, fn(string $name): bool => $this->seen($name) !== null));
    }

    private function shown(Expression $node, string $who): void
    {
        $type = $this->value($node);
        if ($type->inner !== null) {
            throw new Problem($node->position, "This may be missing: it is {$type->described()}. Say what to show then.", Habits::text($node) . ' ?? ...');
        }
        if ($type->function !== null) {
            throw new Problem($node->position, "This is a function, and " . lcfirst($who) . " shows what it gives. Call it.", Habits::text($node) . ($type->function->parameters === [] ? '()' : '(...)'));
        }
        if ($type->item !== null || $type->key !== null || $type->isStruct || ($type->isEnum && !$type->isPlainEnum())) {
            throw new Problem($node->position, "{$who} can show `string`, `int`, `float`, `bool` and an enum without data, and this is {$type->described()}.", $type->generic === 'async.Task' ? 'async.wait(' . Habits::text($node) . ')' . ($type->arguments[1]->errors() === [] ? '' : '?') : null);
        }
    }

    private function mapOf(MapOf $node, ?Type $expected): Type
    {
        [$key, $value] = [$expected?->key, $expected?->value];
        $seen = [];
        foreach ($node->entries as [$name, $given]) {
            $type = $this->value($name);
            if ($type !== ($key ?? $type) || ($type !== Type::string() && $type !== Type::int())) {
                throw new Problem($name->position, $key === null ? "A key is a `string` or an `int`, and not {$type->described()}." : "The keys of this map are each {$key->described()}, and this is {$type->described()}.", $type === Type::float() ? self::insert($key ?? Type::string(), $type, $name) : null);
            }
            $key = $type;
            $type = $this->value($given, $value);
            $value ??= $type;
            if ($expected === null && $this->areFloats($seen, $value, $type)) {
                $value = $type;
            }
            $seen[] = $given;
            if ($type !== $value) {
                throw new Problem($given->position, "This map has {$value->described()} for a key, and this is {$type->described()}.", self::convert($value, $type, $given));
            }
        }

        return Type::map($key ?? throw new \LogicException(), $value ?? throw new \LogicException());
    }

    private function listOf(ListOf $node, ?Type $expected): Type
    {
        if ($node->items === [] && $expected?->key !== null) {
            return $expected;
        }
        $item = $expected?->item;
        foreach ($node->items as $index => $value) {
            if ($item !== null && $item->inner === null && $value instanceof Nothing && $node === $this->ofStatement) {
                throw self::severalTypes($node, $item, '`none`');
            }
            $type = $this->value($value, $item);
            $item ??= $type;
            if ($expected === null && $this->areFloats(array_slice($node->items, 0, $index), $item, $type)) {
                $item = $type;
            }
            if ($type !== $item && $type->hasValue() && $node === $this->ofStatement) {
                throw self::severalTypes($node, $item, $type->described());
            }
            if ($type !== $item) {
                throw new Problem($value->position, "This list has {$item->described()} in it, and this is {$type->described()}.", ...$expected === null && self::areSqlAndText($item, $type)
                    ? ['write' => 'let parts: list<mysql.Sql> = [...]', 'type' => 'list<mysql.Sql>', 'of' => $node->position]
                    : [self::convert($item, $type, $value)]);
            }
        }
        if ($item === null) {
            throw new Problem($node->position, 'An empty list or map does not tell what goes in it. Write the type.', 'let value: list<...> = []', type: 'list<...>');
        }

        return Type::list($item);
    }

    /** `[1, "a"]` after a statement, as PHP gives all the values. */
    private static function severalTypes(ListOf $node, Type $item, string $other): Problem
    {
        $values = implode(', ', array_map(static fn(Expression $value): string => $value instanceof Nothing ? 'none' : Habits::calculated($value), $node->items));

        return new Problem($node->position, "This list has {$item->described()} and {$other} in it. The values for several `?` need no list: write them one after the other. A list with several types is a `list<mysql.Value>`, which has to be written: `let values: list<mysql.Value> = [...]`.", strlen($values) > 60 || str_contains($values, '...') ? null : $values);
    }

    /**
     * In `[1, 2.5]` the 1 is a float as well, which only shows at the 2.5.
     *
     * @param list<Expression> $before
     */
    private function areFloats(array $before, Type $so, Type $now): bool
    {
        if ($so !== Type::int() || $now !== Type::float()) {
            return false;
        }
        foreach ($before as $value) {
            if (!$value instanceof Integer) {
                throw new Problem($value->position, 'This is an `int`, and further on is a `float`.', self::convert($now, $so, $value));
            }
            $this->value($value, $now);
        }

        return true;
    }

    /** @param ?Type $expected Only for one with a `T`. */
    protected function structOf(StructOf $node, ?Type $expected): Type
    {
        $type = $this->structs[$node->struct] ?? null;
        if ($this->isSet($node->struct)) {
            throw new Problem($node->position, "`{$node->struct}` is a set of errors, and stands only after `fails`.", "fails {$node->struct}");
        }
        if ($node->isBare && ($type->error ?? 0) === 0) {
            return $this->variable(new Name($node->position, $node->struct), $expected);
        }
        if ($type === null && isset($this->given[$node->struct])) {
            $type = $this->given($node->struct, $node->position);
            if (!$type->isStruct) {
                throw new Problem($node->position, "`{$node->struct}` is {$type->described()}, and no struct.");
            }
        }
        $this->refuseMade($type, $node);
        $type ?? throw new Problem($node->position, "There is no struct `{$node->struct}`.", $this->program?->elsewhere($node->struct, $node->position));
        if ($node->from !== null) {
            $from = $this->value($node->from, $type);
            if ($from->inner === $type) {
                throw self::nothingToSpread($node->from, $from, $type->name);
            }
            if ($from !== $type) {
                throw new Problem($node->from->position, "The other fields of a `{$type->name}` come from another `{$type->name}`, and this is {$from->described()}.");
            }
        }
        $this->fields($node->fields, $type->fields, $type->name, $node->position, $node->from !== null);

        return $type;
    }

    /** @param ?Type $expected Only for one with a `T`. */
    protected function variantOf(VariantOf $node, ?Type $expected): Type
    {
        if ($this->isSet($node->enum)) {
            throw new Problem($node->position, "`{$node->enum}` is a set of errors, and stands only after `fails`.", "fails {$node->enum}");
        }
        $type = $this->structs[$node->enum] ?? (isset($this->given[$node->enum]) ? $this->given($node->enum, $node->position) : null);
        if ($type === null || !$type->isEnum) {
            throw new Problem($node->position, "There is no enum `{$node->enum}`.", $node->enum === 'Math' && in_array($node->variant, ['PI', 'E'], true) ? 'math.' . strtolower($node->variant) : $this->program?->elsewhere($node->enum, $node->position));
        }
        $fields = $type->variants[$node->variant] ?? throw new Problem($node->position, "`{$type->name}` has no variant `{$node->variant}`, but " . self::names($type->variants) . '.');
        $this->fields($node->fields, $fields, "{$type->name}.{$node->variant}", $node->position);

        return $type;
    }

    /**
     * @param list<array{Position, string, Expression}> $written
     * @param array<string, array{type: Type, default: ?Expression}> $fields
     * @param bool $hasOthers Whether those that are not written come from another struct.
     * @param ?list<array{Expression, Type, string}> $open Gets the values that are for a type with a `T`, which are looked at later.
     */
    protected function fields(array $written, array $fields, string $owner, Position $place, bool $hasOthers = false, ?array &$open = null): void
    {
        $given = [];
        foreach ($written as [$position, $name, $value]) {
            if (isset($given[$name])) {
                throw new Problem($position, "`{$name}` is given twice.");
            }
            $given[$name] = true;
            $field = $fields[$name] ?? throw $this->noField($owner, $fields, $name, $position);
            if (!$position->isLibrary && in_array($name, self::KEPT[explode('<', $owner)[0]] ?? [], true)) {
                throw new Problem($position, "Only the library sets `{$name}` of `{$owner}`, and the running program trusts what is in it." . ($hasOthers ? '' : ' Leave it out.'));
            }
            if ($value instanceof Name && $value->position === $position && $value->name === $name && $this->seen($name) === null && !$this->constants->isBroken($value) && !$this->isFunction($value->function ?? $name)) {
                // `Count { word }`
                throw new Problem($position, "There is no variable `{$name}` here to give the field its value.", "{$name}: ...");
            }
            if ($open !== null) {
                $open[] = [$value, $field['type'], "`{$name}`"];
                continue;
            }
            $this->expect($value, $field['type'], "`{$name}`");
        }
        foreach ($hasOthers ? [] : $fields as $name => $field) {
            if (!isset($given[$name]) && $field['default'] === null) {
                throw new Problem($place, "`{$owner}` needs its field `{$name}`." . ($field['type']->inner === null ? '' : " It may be left out when the struct says `{$name}: {$field['type']->name} = none`."), $field['type']->inner === null ? "{$name}: ..." : "{$name}: none");
            }
        }
    }

    protected function isFunction(string $name): bool
    {
        return isset($this->functions[$name]);
    }

    /** @param array<string, mixed> $fields */
    private function noField(string $owner, array $fields, string $name, Position $position): Problem
    {
        $names = implode(', ', array_map(static fn(string $field): string => "`{$field}`", array_keys($fields)));

        return new Problem($position, "`{$owner}` has no field `{$name}`" . ($names === '' ? '.' : ". It has {$names}."), isFollowUp: isset($this->broken[$owner]));
    }

    private function field(Field $node, ?Type $expected): Type
    {
        $this->refuseUnknown($node->object, $node->name, null);
        $type = $this->value($node->object);
        if ($type->inner !== null) {
            $this->refuseHidden($node->object, $node->name);
            throw $this->maybeMissing($node->object, $type);
        }
        if ($type->isStruct) {
            isset($type->fields[$node->name]) || $this->refuseHidden($node->object, $node->name);

            return $type->fields[$node->name]['type'] ?? throw $this->noField($type->name, $type->fields, $node->name, $node->position);
        }
        if (($type->item !== null || $type->key !== null || $type === Type::string()) && $node->name === 'len') {
            return Type::int();
        }
        if ($type === Type::string() && $node->name === 'charLen') {
            return Type::int();
        }
        $this->refuseHidden($node->object, $node->name);
        if ($type->isParameter) {
            throw self::ofAny($node, $type, "nothing is known of its `{$node->name}`", "{$node->name}: fn({$type->name}): string");
        }
        $wanted = ($expected?->inner ?? $expected)?->function;
        if ($wanted !== null) {
            throw new Problem($node->position, 'What a value can do is no function by itself. Write one that calls it.', count($wanted->parameters) === 1 ? "fn(x) { x.{$node->name}() }" : "fn(...) { ....{$node->name}(...) }");
        }
        if (Habits::field($type, $node->name) === "{$node->name}()") {
            throw new Problem($node->position, "`{$node->name}` is called with `( )`. As a value, write a function that calls it: `fn(x) { x.{$node->name}() }`.", "{$node->name}()");
        }
        throw new Problem(
            $node->position,
            ucfirst($type->described()) . " has no `{$node->name}`.",
            $type === Type::sql() ? self::convert(Type::string(), $type, $node->object) . ".{$node->name}" : Habits::field($type, $node->name),
        );
    }

    /**
     * A name that the library does not have. In the braces of a text it is more likely no name at all.
     *
     * @param ?list<Expression> $arguments
     */
    private function refuseUnknown(Expression $object, string $name, ?array $arguments): void
    {
        if ($object instanceof Name && in_array($object->name, Lexer::MODULES, true) && $this->inText === null && $this->seen($object->name) === null && !isset($this->scriptNames[$object->name])) {
            Library::refuseUnknown($object, $name, $arguments);
        }
    }

    /** `users.find(...)` below a `let users` is about that variable, as with the names of the library. */
    private function refuseHidden(Expression $object, string $name): void
    {
        Library::refuseHidden($object, $name);
        $file = $object instanceof Name ? $this->program?->fileWith($object->name, $name, $object->position) : null;
        if ($file !== null) {
            throw new Problem($object->position, "`{$object->name}` is your variable here, so `{$object->name}.{$name}` is not that of {$file}. Give the variable another name, or the file with `as`.", 'let other = ...');
        }
    }

    /** What another file has with this name, if no variable hides that file. Of types it hides none. */
    private function elsewhere(string $name, Position $position): ?string
    {
        $found = $this->program?->elsewhere($name, $position);

        return $found !== null && lcfirst($name) === $name && $this->seen((string) strstr($found, '.', true)) !== null ? null : $found;
    }

    /** `Page { ...pages.get(0) }`. */
    private static function nothingToSpread(Expression $node, Type $type, string $name): Problem
    {
        return new Problem($node->position, "This may be missing: it is {$type->described()}. Say with `??` where the other fields come from then, or use `if let`.", '...' . Habits::text($node) . " ?? {$name} { ... }");
    }

    private function maybeMissing(Expression $node, Type $type): Problem
    {
        if ($this->isTarget) {
            return new Problem($node->position, "This may be missing: it is {$type->described()}. Say what comes there then, or leave.", '(' . Habits::text($node) . ' ?? ...)');
        }

        return new Problem($node->position, "This may be missing: it is {$type->described()}. Use `if let`, or give another value with `??`.", 'if let value = ' . Habits::text($node) . ' {');
    }

    private function item(Item $node): Type
    {
        $list = $this->value($node->list);
        if ($list->inner !== null) {
            throw $this->maybeMissing($node->list, $list);
        }
        if ($list->key !== null) {
            $this->expect($node->index, $list->key, 'The key of this map');

            // Any key may not be there.
            return $this->maybeItem($list->value);
        }
        if ($node->index instanceof Range && ($list === Type::string() || $list->item !== null)) {
            throw Habits::partOf($node->list, $node->index);
        }
        if ($list === Type::string() && $this->value($node->index) === Type::string()) {
            throw Habits::keyOfText($node, $node->list instanceof Field && $this->value($node->list->object) === ($this->structs['http.Request'] ?? null));
        }
        $item = $list->item ?? throw new Problem($node->position, "Only a list has items and a map has keys, and this is {$list->described()}.", $list === Type::string() ? Habits::character($node->list, $node->index) : null);
        $this->expect($node->index, Type::int(), 'The place in a list');

        return $item;
    }

    /** @param bool $isHandled Whether a `?` or a `catch` is there for its failures. */
    private function method(MethodCall $node, bool $isHandled, ?Type $expected): Type
    {
        if ($node->object instanceof Name && $node->object->name === 'math' && $this->seen('math') === null) {
            $habit = Habits::call("math.{$node->method}", $node->arguments, $node->object->position);
            if ($habit !== null) {
                throw $habit;
            }
        }
        $this->refuseUnknown($node->object, $node->method, $node->arguments);
        $object = $this->value($node->object, $node->method === 'join' && self::isSql($expected) ? Type::list(Type::sql()) : null);
        if ($object->inner !== null || ($object->isStruct && !isset($object->fields[$node->method])) || $object->isEnum) {
            $this->refuseHidden($node->object, $node->method);
        }
        if ($object->isParameter) {
            throw self::ofAny($node, $object, "nothing is known of its `{$node->method}`", "{$node->method}: fn({$object->name}): string");
        }
        $changes = in_array($node->method, self::CHANGING, true);
        if ($object->inner !== null && $changes) {
            $text = Habits::text($node->object);
            throw new Problem($node->object->position, "This may be missing: it is {$object->described()}. Say what comes there then.", "({$text} ?? " . ($object->inner->isInMemory() ? '[]' : '...') . ").{$node->method}(...)");
        }
        if ($object->inner !== null) {
            throw $this->maybeMissing($node->object, $object);
        }
        if (isset($object->fields[$node->method])) {
            // `route.handle(request)`: a field with a function in it.
            return $this->callValue($node, new Field($node->position, $node->object, $node->method), $node->arguments, $isHandled);
        }
        if ($object->item !== null && in_array($node->method, ['map', 'filter', 'find', 'any', 'all'], true) || ($object->item !== null && $node->method === 'sorted' && $node->arguments !== [])) {
            return $this->withFunction($node, $object, $expected);
        }
        if ($node->method === 'len' && ($object->item !== null || $object->key !== null || $object === Type::string())) {
            throw new Problem($node->position, '`len` is not called.', 'len');
        }
        $string = Type::string();
        if ($node->method === 'charLen' && $object === $string) {
            throw new Problem($node->position, '`charLen` is not called.', 'charLen');
        }
        if ($node->method === 'sort') {
            throw new Problem($node->position, 'A list is not sorted where it is. `sorted` gives a new one.', $node->arguments === [] && ($object->item?->isNumber() || $object->item === $string) ? Habits::text($node->object) . '.sorted()' : Habits::method($object, $node->object, 'sort', []));
        }
        // `slice(from)` goes up to the end.
        $from = count($node->arguments) === 1 ? [Type::int()] : [Type::int(), Type::int()];
        $isInOrder = $object->item === $string || ($object->item?->isNumber() ?? false);
        [$wanted, $result] = match (true) {
            $object === Type::int() => match ($node->method) {
                'toFloat' => [[], Type::float()],
                'abs' => [[], $object],
                'min', 'max', 'pow' => [[$object], $object],
                'bigEndian' => [[$object], $string],
                'toString' => [$node->arguments === [] ? [] : [$object], $string],
                default => [null, null],
            },
            $object === Type::bool() => $node->method === 'toString' ? [[], $string] : [null, null],
            $object === Type::float() => match ($node->method) {
                'toInt' => [[], Type::int()],
                'round', 'floor', 'ceil', 'abs', 'sqrt', 'exp', 'log', 'log10', 'log2', 'sin', 'cos', 'tan', 'atan' => [[], $object],
                'min', 'max', 'pow', 'atan2' => [[$object], $object],
                'isNan', 'isFinite' => [[], Type::bool()],
                'format' => [[Type::int()], $string],
                'toString' => [[], $string],
                default => [null, null],
            },
            $object === $string => match ($node->method) {
                'split' => [[$string], Type::list($string)],
                'contains', 'startsWith', 'endsWith' => [[$string], Type::bool()],
                'replace' => [[$string, $string], $string],
                'trim', 'lower', 'upper' => [[], $string],
                'toInt' => [$node->arguments === [] ? [] : [Type::int()], Type::maybe(Type::int())],
                'toFloat' => [[], Type::maybe(Type::float())],
                // By bytes, and what is by characters says so in the guide.
                'slice' => [$from, $string],
                'indexOf', 'lastIndexOf' => [[$string], Type::maybe(Type::int())],
                'byteAt' => [[Type::int()], Type::int()],
                'bigEndianAt' => [[Type::int(), Type::int()], Type::int()],
                'xor' => [[$string], $string],
                'bytes' => [[], Type::list(Type::int())],
                'chars', 'lines' => [[], Type::list($string)],
                'isUtf8' => [[], Type::bool()],
                'repeat' => [[Type::int()], $string],
                'padLeft', 'padRight' => [[Type::int(), $string], $string],
                'trimLeft', 'trimRight', 'reversed', 'base64', 'hex', 'urlEncode', 'escapeHtml' => [[], $string],
                'fromBase64', 'fromHex', 'urlDecode' => [[], Type::maybe($string)],
                default => [null, null],
            },
            $object->item !== null => match (true) {
                $node->method === 'push' => [[$object->item], Type::nothing()],
                $node->method === 'pop' => [[], $this->maybeItem($object->item)],
                $node->method === 'get' => [[Type::int()], $this->maybeItem($object->item)],
                $node->method === 'join' && ($object->item === $string || $object->item === Type::sql()) => [[$object->item], $object->item],
                $node->method === 'slice' => [$from, $object],
                $node->method === 'reversed' => [[], $object],
                $node->method === 'contains' => [[$object->item], Type::bool()],
                $node->method === 'indexOf' => [[$object->item], Type::maybe(Type::int())],
                $node->method === 'first' || $node->method === 'last' => [[], $this->maybeItem($object->item)],
                $node->method === 'insert' => [[Type::int(), $object->item], Type::nothing()],
                $node->method === 'remove' => [[Type::int()], $this->maybeItem($object->item)],
                $node->method === 'clear' => [[], Type::nothing()],
                $node->method === 'sum' && $object->item->isNumber() => [[], $object->item],
                ($node->method === 'min' || $node->method === 'max') && $isInOrder => [[], $this->maybeItem($object->item)],
                $node->method === 'unique' && $isInOrder => [[], $object],
                $node->method === 'fromBytes' && $object->item === Type::int() => [[], $string],
                $node->method === 'sorted' && ($object->item === $string || $object->item->isNumber()) => [[], $object],
                default => [null, null],
            },
            $object->key !== null => match ($node->method) {
                'has' => [[$object->key], Type::bool()],
                'remove' => [[$object->key], $this->maybeItem($object->value)],
                'keys' => [[], Type::list($object->key)],
                'values' => [[], Type::list($object->value)],
                'merged' => [[$object], $object],
                'clear' => [[], Type::nothing()],
                default => [null, null],
            },
            default => [null, null],
        };
        if ($wanted === null) {
            $this->refuseHidden($node->object, $node->method);
            if ($object->isStruct || $object->isEnum || $object->function !== null) {
                throw $this->noMethod($node, $object);
            }
            throw new Problem($node->position, ucfirst($object->described()) . " has no `{$node->method}(...)`.", match (true) {
                $object->key !== null && in_array($node->method, ['set', 'put', 'push', 'add', 'insert'], true) => Habits::text($node->object) . '[' . Habits::text($node->arguments[0] ?? null) . '] = ' . Habits::text($node->arguments[1] ?? null),
                $object->key !== null && $node->method === 'get' => Habits::text($node->object) . '[' . Habits::text($node->arguments[0] ?? null) . ']',
                $object->key !== null && in_array($node->method, ['contains', 'exists', 'containsKey'], true) => 'has',
                $object->key !== null && $node->method === 'delete' => 'remove',
                $object === Type::int() && in_array($node->method, ['round', 'floor', 'ceil', 'sqrt', 'exp', 'log', 'log10', 'log2', 'sin', 'cos', 'tan', 'atan', 'atan2', 'format'], true) => self::convert(Type::float(), $object, $node->object) . ".{$node->method}(" . implode(', ', array_map(Habits::calculated(...), $node->arguments)) . ')',
                $object === Type::sql() => self::convert($string, $object, $node->object) . ".{$node->method}(" . implode(', ', array_map(Habits::calculated(...), $node->arguments)) . ')',
                default => Habits::method($object, $node->object, $node->method, $node->arguments),
            });
        }
        if (count($node->arguments) !== count($wanted)) {
            throw new Problem($node->position, "`{$node->method}` takes " . ($node->method === 'slice' ? '1 or ' : '') . count($wanted) . (count($wanted) === 1 ? ' value' : ' values') . ', and got ' . count($node->arguments) . '.', match (true) {
                $node->method === 'round' => '(x * 100).round() / 100',
                in_array($node->method, ['padLeft', 'padRight'], true) && count($node->arguments) === 1 => Habits::owner($node->object) . ".{$node->method}(" . Habits::text($node->arguments[0]) . ', " ")',
                default => null,
            });
        }
        foreach ($node->arguments as $index => $argument) {
            $type = $this->value($argument, $wanted[$index]);
            if ($object === Type::int() && $type === Type::float() && $node->method !== 'toString') {
                // Not `1.5.toInt()`, which would lose what counts.
                throw new Problem($argument->position, "`{$node->method}` of an `int` needs an `int`, and this is a `float`.", self::convert(Type::float(), $object, $node->object) . ".{$node->method}(" . Habits::calculated($argument) . ')');
            }
            $this->need($argument, $type, $wanted[$index], "`{$node->method}`");
        }
        if ($changes) {
            $this->refuseFixed($node->object);
            $this->changing($node->object);
        }

        return $result;
    }

    /** `user.greet()`: only the types of Pep have methods. */
    private function noMethod(MethodCall $node, Type $object): Problem
    {
        foreach ($this->program?->functionsCalled($node->method, $node->position) ?? [$node->method] as $function) {
            if (($this->functions[$function]->parameters[0] ?? null) === $object) {
                return new Problem($node->position, "`{$node->method}` is a function and no method of the value, which goes in first.", "{$function}(" . implode(', ', array_map(Habits::calculated(...), [$node->object, ...$node->arguments])) . ')');
            }
        }

        // A function of the library has the name of its module before it.
        $module = strstr($object->name, '.', true);
        $function = $module !== false && ($this->functions["{$module}.{$node->method}"]->parameters[0] ?? null) === $object ? "{$module}.{$node->method}" : $node->method;
        $takesMore = count($this->functions[$function]->parameters ?? []) > 1;
        return new Problem($node->position, ucfirst($object->described()) . " has no `{$node->method}(...)`." . ($object->function !== null ? '' : " What does something with it is a function that takes it, as in `{$function}(" . Habits::text($node->object) . ($takesMore ? ', ...' : '') . ')`.'), $function === $node->method ? null : "{$function}(" . Habits::text($node->object) . ($takesMore ? ', ...' : '') . ')');
    }

    /** What a list does with a function: `map`, `filter`, `find`, `any`, `all` and `sorted`. */
    private function withFunction(MethodCall $node, Type $list, ?Type $expected): Type
    {
        $item = $list->item ?? throw new \LogicException();
        $isSorted = $node->method === 'sorted';
        $write = $isSorted ? 'sorted(' . Habits::less($item) . ')' : "{$node->method}(fn(x) { " . ($node->method === 'map' ? 'x' : 'x == ...') . ' })';
        if (count($node->arguments) !== 1) {
            $this->refuseHidden($node->object, $node->method);
            throw new Problem($node->position, "`{$node->method}` takes one function, and got " . self::values(count($node->arguments)) . '.', $write);
        }
        $argument = $node->arguments[0];
        $takes = $isSorted ? [$item, $item] : [$item];
        if ($node->method === 'map') {
            // What the function gives is for it to say, unless the place of the list does.
            $isOpen = $this->takesTypes($argument);
            $gives = $isOpen ? ($expected?->inner ?? $expected)?->item : null;
            $wanted = $isOpen ? Type::function(new Signature($takes, $gives ?? Type::anything())) : null;
        } else {
            $wanted = Type::function(new Signature($takes, Type::bool()));
        }
        if ($isSorted && $argument instanceof FunctionOf && $argument->result === null && count($argument->parameters) === 2) {
            // Other languages want a number here.
            $last = $argument->body->statements[count($argument->body->statements) - 1] ?? null;
            if ($last instanceof Binary && $last->operator === Operator::Subtract) {
                throw new Problem($last->position, 'The function for `sorted` says whether its first value comes before the second.', Habits::calculated($last->left) . ' < ' . Habits::calculated($last->right));
            }
        }
        $type = $this->value($argument, $wanted);
        $function = $type->function;
        if ($function === null) {
            $this->refuseHidden($node->object, $node->method);
            throw new Problem($argument->position, "`{$node->method}` needs a function, and this is {$type->described()}.", $node->method === 'find' && $type === $item ? Habits::text($node->object) . '.indexOf(' . Habits::text($argument) . ')' : $write);
        }
        if ($function->parameters !== $takes) {
            $this->refuseLeftOut($argument, $type, $takes);
            throw new Problem($argument->position, "`{$node->method}` gives its function " . ($isSorted ? 'two values, each ' : '') . "{$item->described()}, and this is {$type->described()}.", $write);
        }
        if ($function->fails !== []) {
            throw new Problem($argument->position, "The function for `{$node->method}` cannot fail, and this one can with " . self::names($function->fails) . '. Handle it in the function with `catch`, or write a `for`.', 'for item in ' . Habits::text($node->object) . ' {');
        }
        if ($node->method === 'map') {
            return $function->result->hasValue() ? Type::list($function->result) : throw new Problem($argument->position, 'The function for `map` has to give a value. To only do something with each item, write a `for`.', 'for item in ' . Habits::text($node->object) . ' {');
        }
        if ($function->result !== Type::bool()) {
            throw new Problem($argument->position, "The function for `{$node->method}` gives a `bool`, and this is {$type->described()}.", $write);
        }

        return match ($node->method) {
            'filter', 'sorted' => $list,
            'find' => $this->maybeItem($item),
            default => Type::bool(),
        };
    }

    /** Whether it is a function that gets what it does not say from the place it is for. */
    protected function takesTypes(Expression $node): bool
    {
        return $node instanceof FunctionOf;
    }

    /** A list of what may be missing gives that as it is: there is no `string??`. */
    private function maybeItem(Type $item): Type
    {
        return $item->inner !== null ? $item : Type::maybe($item);
    }

    private function compare(Compare $node): Type
    {
        $sign = "`{$node->comparison->value}`";
        if ($node->comparison !== Comparison::Equal && $node->comparison !== Comparison::NotEqual) {
            // Texts go by their bytes, which is the order of the alphabet for plain letters.
            $left = $this->value($node->left);
            if ($left->isParameter) {
                throw self::ofAny($node->left, $left, 'it may have no order', "less: fn({$left->name}, {$left->name}): bool");
            }
            // The left side was looked at just now: a second look would take twice as long for each one inside another.
            if ($left === Type::string()) {
                $this->expect($node->right, Type::string(), $sign);
            } else {
                if (!$left->isNumber()) {
                    $this->need($node->left, $left, $left->inner === Type::float() ? $left->inner : Type::int(), $sign);
                }
                $this->number($node->right, $sign);
            }
            return Type::bool();
        }
        if ($node->right instanceof Nothing) {
            $left = $this->value($node->left);
            if ($left->inner === null) {
                throw new Problem($node->position, "This is {$left->described()}, and always there.");
            }
            $this->value($node->right, $left);
            return Type::bool();
        }
        [$left, $right] = $this->pair($node->left, $node->right, null, true);
        if ($left !== $right && (($left->inner === null && $right->inner !== null) || $node->left instanceof Integer || (self::isSql($right) && self::isPiece($node->left)))) {
            // The left side can also be what the right one is, as in `1 == count` for an `int?`.
            $left = $this->value($node->left, $right);
        }
        if ($left !== $right && !($left->isNumber() && $right->isNumber()) && !$left->fitsIn($right) && !$right->fitsIn($left)) {
            throw new Problem($node->position, "{$sign} compares two of the same type, not `{$left->name}` and `{$right->name}`.");
        }

        return Type::bool();
    }

    /** @param ?Type $expected Only for a function with a `T`. */
    protected function variable(Name $node, ?Type $expected): Type
    {
        $seen = $this->seen($node->name);
        if ($seen !== null) {
            // Its own line has a mistake. Any type will do, as nothing gets compiled.
            $type = $seen['type'] ?? throw self::follows($node);
            if (!isset($this->variables[$node->name])) {
                $this->remembered[$node->name] = $type;
            }

            return $type;
        }
        $this->refuseParameter($node->name, $node->position);
        if ($this->constants->isBroken($node)) {
            throw self::follows($node);
        }
        if (($this->function !== null || $this->isTest) && isset($this->scriptNames[$node->name])) {
            throw $this->outside($node->name, $node->position);
        }
        $function = $node->function ?? $node->name;
        if (isset($this->functions[$function])) {
            $signature = $this->functions[$function];
            if (in_array(Type::anything(), [$signature->result, ...$signature->parameters], true) || (str_starts_with($function, 'mysql.') && !in_array($function, ['mysql.connections', 'mysql.inTransaction'], true))) {
                throw new Problem($node->position, "`{$node->name}` is no value, as what it takes and gives is not always the same. Write a function that calls it.", $function === 'json.write' ? 'fn(x: int): string { json.write(x) }' : null);
            }
            $this->names[$node] = $function;
            if (in_array(strstr($function, '.', true), Lexer::MODULES, true)) {
                // Whoever calls a function like this has to say where, for a mistake in there.
                $this->ofLibrary[Type::function(new Signature($signature->parameters, $signature->result))->plain()->name] = true;
            }

            return Type::function($signature);
        }
        if ($function === 'print') {
            throw new Problem($node->position, '`print` is no value, as it takes more than one type. Write a function that calls it.', 'fn(x: int) { print(x) }');
        }
        if (isset($this->unfinished[$node->name])) {
            throw self::itself($node->name, $node->position);
        }
        $habit = $this->program?->fileCalled($node->name, $node->position) === null ? Habits::value($node->name) : null;
        if ($habit !== null) {
            throw new Problem($node->position, ...$habit);
        }
        $write = match (strtolower($node->name)) {
            'true' => 'true',
            'false' => 'false',
            'null', 'nil', 'undefined', 'none' => 'none',
            // In the braces of a text it is more likely no name at all.
            default => $this->inText !== null ? null : $this->elsewhere($node->name, $node->position) ?? $this->program?->fileToUse($node->name, $node->position),
        };
        if (isset($this->structs[$node->name]) && $this->structs[$node->name]->isStruct) {
            $write = $this->written($node->name);
        }
        $raw = $this->inText === null ? null : $this->raw($this->inText);
        throw new Problem($node->position, match (true) {
            $this->program?->fileCalled($node->name, $node->position) !== null => "`{$node->name}` is the file `{$this->program->fileCalled($node->name, $node->position)}`. Say what in it, such as `{$node->name}.find(...)`.",
            in_array($node->name, Lexer::MODULES, true) => Library::noSuch($node->name),
            isset($this->structs[$node->name]) && $this->structs[$node->name]->isStruct => self::NO_VALUE,
            strtolower($node->name) === 'none' => 'What is missing is written `none`, in small letters.',
            in_array(strtolower($node->name), ['null', 'nil', 'undefined'], true) => 'Pep has no null. What may be missing has a type like `string?`, and is `none` then.',
            default => "There is nothing called `{$node->name}`.",
        } . ($this->inText === null ? '' : ' If this `{` is meant as it is, write `\{`' . ($raw === null ? '.' : ', or put the text in `\'`.')), $write ?? $raw, isset($this->broken[$function]));
    }

    private const string NO_VALUE = 'This is the name of a struct. A value of it has its fields in `{ }`, each with its name.';

    /** A struct as it is made, with `...` for what only the author knows. */
    private function written(string $struct): string
    {
        $fields = array_map(static fn(string $name): string => "{$name}: ...", array_keys($this->structs[$struct]->fields));

        return $fields === [] ? "{$struct} {}" : "{$struct} { " . implode(', ', $fields) . ' }';
    }

    /** `'/users/{id}'` for `"/users/{id}"`, when nothing in its braces is there. */
    private function raw(Text $text): ?string
    {
        $written = '';
        foreach ($text->parts as $part) {
            if (!is_string($part) && (!$part instanceof Name || $this->seen($part->name) !== null)) {
                return null;
            }
            $written .= is_string($part) ? strtr($part, ['\\' => '\\\\', "'" => "\\'"]) : "{{$part->name}}";
        }

        return strlen($written) > 60 || preg_match('/[\x00-\x1F\x7F]/', $written) === 1 ? null : "'{$written}'";
    }

    /**
     * The variable with this name, here or around the function without a name that this is in.
     *
     * @return ?array{type: ?Type, changes: bool, from: Declaration|Parameter|null}
     */
    protected function seen(string $name): ?array
    {
        return $this->variables[$name] ?? $this->around[$name] ?? null;
    }

    /** Not wrong by itself. */
    private static function follows(Name $node): Problem
    {
        return new Problem($node->position, "`{$node->name}` has a mistake in its own line.", isFollowUp: true);
    }

    /** `let f = fn(n: int): int { f(n - 1) }`. */
    private static function itself(string $name, Position $position): Problem
    {
        return new Problem($position, "There is no `{$name}` yet while its first value is made. A function that calls itself needs a name, at the top level.", "fn {$name}(...) {");
    }

    private function outside(string $name, Position $position): Problem
    {
        $constant = Constants::written($this->scriptNames[$name]);

        return new Problem($position, ($this->isTest
            ? "A test does not see `{$name}`: it runs without the script. Make what it needs in the test"
            : "A function does not see `{$name}`, which is outside it. Pass it as a parameter") . ($constant === null ? '.' : ', or make it a `const`, which every function sees.'), $constant);
    }

    /** `mysql.query("... where id = ?", id)`: the statement, and then a value for each `?` in it. */
    private function statementWith(Call $node, Signature $signature): Signature
    {
        $sql = $node->arguments[0] ?? throw new Problem($node->position, "`{$node->function}` needs a statement.", "{$node->function}(\"select ...\")");
        // Whole when the compiler knows all of it.
        $isWhole = $sql instanceof Text && array_all($sql->parts, static fn(string|Expression $part): bool => is_string($part));
        if (!$isWhole) {
            $outside = $this->statement;
            $this->statement = $node->function;
            try {
                $this->expect($sql, Type::sql(), "`{$node->function}`");
            } finally {
                $this->statement = $outside;
            }
        }
        // Also in a program without any rows, which has no `rows.pep`: `values (?)` with a list is the same mistake there.
        $text = $node->function === 'mysql.run' ? Rows::whole($sql) : null;
        $rows = $text === null || !isset($this->functions['@mysql_rows']) ? null : Rows::place($text);
        $types = array_map(function (Expression $value, int $index) use ($rows): Type {
            if ($index === $rows) {
                // The values of a row that is written there can be of several types.
                $areLists = $value instanceof ListOf && $value->items !== [] && array_all($value->items, static fn(Expression $row): bool => $row instanceof ListOf);

                return $this->value($value, $areLists ? Type::list(Type::list($this->structs['mysql.Value'])) : null);
            }
            $this->ofStatement = $value;

            return $this->value($value);
        }, array_slice($node->arguments, 1), array_keys(array_slice($node->arguments, 1)));
        if (!$isWhole && !isset($this->functions['@mysql_rows'])) {
            // The part of the library that puts rows into a statement comes with a text that has `values ?` in it. Without one, MySQL would get the `?` itself.
            foreach ($types as $index => $type) {
                $item = $type->item;
                if ($item !== null && ($item->item !== null || ($item->isStruct && !$this->isSqlValue($item)))) {
                    throw new Problem($node->arguments[$index + 1]->position, 'These are rows, and no text of this program has `values ?` in one piece, which is where rows go. Write `values ?` together, also in a statement that is put together while the program runs.', 'let sql: mysql.Sql = "insert into ... (...) values ?"');
                }
            }
        }
        // Each of these lists has as many values as it happens to have while running.
        $lists = count(array_filter($types, fn(Type $type, int $index): bool => $index !== $rows && $this->isSqlValue($type->item), ARRAY_FILTER_USE_BOTH));
        $count = count($types) - $lists;
        if ($isWhole) {
            // Not those in quotes or comments.
            $outside = (string) preg_replace('/\'(?:[^\'\\\\]++|\\\\.|\'\')*+\'|"(?:[^"\\\\]++|\\\\.|"")*+"|`[^`]*`|--(?=\s)[^\n]*|#[^\n]*|\/\*.*?\*\//s', '', implode('', $sql->parts));
            $marks = substr_count($outside, '?');
            if ($lists === 0 ? $marks !== $count : $marks < $count) {
                throw new Problem($node->position, "This statement has {$marks} `?`, and gets {$count} " . ($count === 1 ? 'value' : 'values') . ($lists === 0 ? '.' : ' and those of a list.'));
            }
        }
        $parameters = [Type::sql()];
        $areSqlValues = $lists > 0 || array_any($types, $this->isSqlValue(...));
        if ($text !== null && isset($types[$rows ?? 0])) {
            $rows === null ? array_map(static fn(Expression $value, Type $type) => Rows::refuseParentheses($text, $value, $type), array_slice($node->arguments, 1), $types) : Rows::check($node, $text, $node->arguments[$rows + 1], $types[$rows], $this->needColumn(...));
        }
        if ($rows !== null && $areSqlValues) {
            throw new Problem($node->position, 'Next to the rows of `values ?` the other values are plain ones, and no `mysql.Value`.');
        }
        foreach (array_slice($node->arguments, 1) as $index => $value) {
            $type = $types[$index];
            if ($index === $rows) {
                $parameters[] = $type;
                continue;
            }
            if ($areSqlValues) {
                // Next to a `mysql.Value` everything is one.
                $parameters[] = $this->isSqlValue($type->item) ? $type : $this->structs['mysql.Value'];
                continue;
            }
            $this->needColumn($type, $value);
            $parameters[] = $type;
        }

        return new Signature($parameters, $signature->result, self::isSure($node) === null ? $signature->fails : []);
    }

    /** `mysql.each("select ...", id, fn(row: Check) { ... })`: a statement with its values, and last what is done with each row. */
    private function each(Call $node, bool $isHandled): Type
    {
        $given = $node->arguments;
        $work = array_pop($given);
        $statement = new Call($node->position, $node->function, $given, $node->name);
        $write = 'mysql.each("select ...", fn(row: Row) { ... })';
        if ($given === []) {
            throw new Problem($node->position, '`mysql.each` needs a statement, its values, and last a function that gets each row.', $write);
        }
        $wanted = null;
        if ($work instanceof FunctionOf && count($work->parameters) === 1) {
            $row = $work->parameters[0];
            if ($row->type === null) {
                throw new Problem($row->position, "Nothing here says what `{$row->name}` is, and that is what each row becomes.", "fn({$row->name}: Row) {");
            }
            $wanted = Type::function(new Signature([$this->type($row->type)], Type::nothing(), ['?' => Type::anyFailure()]));
        }
        $type = $this->value($work, $wanted);
        $function = $type->function;
        if ($function === null || count($function->parameters) !== 1) {
            throw new Problem($work->position, "The last value of `mysql.each` is a function that gets each row, and this is {$type->described()}.", $function === null ? $write : 'fn(row: Row) { ... }');
        }
        $signature = $this->statementWith($statement, $this->functions[$node->function]);
        foreach ($given as $index => $argument) {
            $this->expect($argument, $signature->parameters[$index], "`{$node->function}`");
        }
        if ($function->result->hasValue()) {
            throw new Problem($work->position, "The function of `mysql.each` gives nothing, and this one gives {$function->result->described()}. To read no more rows, let it fail.");
        }
        $this->needRow($statement, $function->parameters[0]);
        $this->types[$work] = $type;
        $this->types[$node] = $signature->result;
        if ($function->fails !== [] && !$isHandled) {
            throw $this->unhandled($node, $function->fails);
        }

        return $signature->result;
    }

    /** What a column can take: numbers and texts, and any other value goes in as text, an enum as its name, and all else as JSON. */
    private function needColumn(Type $type, Expression $value): void
    {
        if ($type->generic === 'json.Field') {
            throw new Problem($value->position, "This is `{$type->name}`, and a statement can leave nothing out. Ask with `json.isThere` whether it is there, and give its value.", 'json.valueOf(' . Habits::text($value) . ')');
        }
        if (!$this->isSqlValue($type)) {
            $this->needJson($type, $value->position);
        }
    }

    /** The first word of a statement that stores nothing which may be there only once. Null when it may, or when only the running program knows. */
    private static function isSure(Call $call): ?string
    {
        $sql = $call->function === 'mysql.run' ? $call->arguments[0] ?? null : null;
        // What is in braces further on does not change that word, unless it is right behind it.
        $start = $sql instanceof Text && is_string($sql->parts[0] ?? null) ? $sql->parts[0] : '';
        if (preg_match('/^(?:\s++|\/\*(?!!).*?\*\/|--(?=\s)[^\n]*+|#[^\n]*+)*+([a-z]++)' . (count($sql->parts ?? []) > 1 ? '(?=.)' : '') . '/is', $start, $found) !== 1) {
            return null;
        }
        $word = strtolower($found[1]);

        return in_array($word, ['alter', 'analyze', 'begin', 'commit', 'create', 'delete', 'drop', 'lock', 'optimize', 'release', 'rename', 'rollback', 'savepoint', 'select', 'set', 'show', 'start', 'truncate', 'unlock', 'use'], true) ? $word : null;
    }

    /** A `?` or a `catch` for such a statement, which was right before there was a difference. */
    private function refuseHandled(Expression $call, Position $position, string $remove): void
    {
        $word = $call instanceof Call && !isset($this->callees[$call]) ? self::isSure($call) : null;
        if ($word !== null) {
            throw new Problem($position, "`mysql.run` fails only where a statement can store something twice, such as an `insert` or an `update`, and this is a `{$word}`. {$remove}", Habits::text($call));
        }
    }

    /** What a row can be: a struct with a simple value for each column, or one such value. */
    /** Whether a list of this type could take the rows, so that it can be proposed. */
    private function canBeRow(Call $node, Type $type): bool
    {
        try {
            $this->needRow($node, Type::list($type));
        } catch (Problem) {
            return false;
        }

        return !($type->inner ?? $type)->isParameter;
    }

    private function needRow(Call $node, Type $result): void
    {
        $row = $node->function === 'mysql.query' ? $result->item : $result;
        $this->refuseTask($row ?? $result, $node->position);
        if ($row === null) {
            throw new Problem($node->position, "`mysql.query` gives a list, and this is to be {$result->described()}.", $this->canBeRow($node, $result) ? "list<{$result->name}>" : null);
        }
        $this->needColumns($row, $node->position, "A row cannot become {$row->described()}. It can be a struct with a field for each column.");
    }

    /** The same for a row of the SQLite package, where the struct can also have a `?`: then it is there, as whoever finds no row hears of that. */
    private function needSqliteRow(Type $row, Position $position): void
    {
        $this->refuseTask($row, $position);
        $this->needColumns($row->inner?->isStruct === true ? $row->inner : $row, $position, "A row of SQLite becomes a struct with a field for each column, or for its first column an `int`, a `float`, a `string`, a `bool` or an enum without data, also with a `?`, and not {$row->described()}."
            . ($row->item === null ? '' : ' `sqlite.query` gives a list of rows.'));
    }

    /** @param string $other What is wrong with a type that is none of these. */
    private function needColumns(Type $row, Position $position, string $other): void
    {
        $simple = [Type::int(), Type::float(), Type::string(), Type::bool()];
        if (($row->inner ?? $row)->isParameter) {
            // Looked at once it is known.
            return;
        }
        if ($row->name === 'json.Raw') {
            throw new Problem($position, 'A row has a field for each column, so a `json.Raw` is one of them.', 'struct Row { data: json.Raw }');
        }
        if ($row->isStruct && $row->fields !== []) {
            foreach ($row->fields as $name => $field) {
                if ($this->isSqlValue($field['type'])) {
                    throw new Problem($position, "What is in the column `{$name}` always has the same type, so its field does too, such as `int` or `string`, and no `mysql.Value`.", "{$name}: string");
                }
                if ($field['type']->generic === 'json.Field') {
                    throw new Problem($position, "A column is always there, and `{$name}` is a `{$field['type']->name}`. Let it be null with `?`.", "{$name}: " . Type::maybe($field['type']->arguments[0]->inner ?? $field['type']->arguments[0])->name);
                }
                $this->needJson($field['type'], $position);
            }
        } elseif (!in_array($row->inner ?? $row, $simple, true) && !($row->inner ?? $row)->isPlainEnum()) {
            throw new Problem($position, $other);
        }
    }

    /** What a query or a form can become: they have names, and a text for each. */
    private function needForm(Type $type, Position $position): void
    {
        if ($type->isParameter) {
            // Looked at once it is known.
            return;
        }
        $this->refuseTask($type, $position);
        if (!$type->isStruct || $type->fields === [] || $type->name === 'json.Raw') {
            throw new Problem($position, "A query and a form have a name for each value, so they become a struct with a field for each, and not {$type->described()}.", 'struct Filter { search: string?, page: int = 1 }');
        }
        $isSimple = static fn(Type $one): bool => $one->isParameter || $one->isPlainEnum() || in_array($one, [Type::int(), Type::float(), Type::string(), Type::bool()], true);
        foreach ($type->fields as $name => ['type' => $field]) {
            $one = $field->inner ?? $field;
            if ($isSimple($one) || ($one->item !== null && $isSimple($one->item))) {
                continue;
            }
            $inside = $one->item?->inner ?? ($one->generic === 'json.Field' ? $one->arguments[0] : null);
            $write = $inside === null || !$isSimple($inside) ? null : "{$name}: " . ($one->item === null ? Type::maybe($inside)->name : "list<{$inside->name}>");
            throw new Problem($position, "The field `{$name}` is {$field->described()}, and a query or a form has only texts. A field can be a `string`, an `int`, a `float`, a `bool`, an enum without data or a list of one of these, also with a `?`.", $write);
        }
    }

    /** The same for the options of a command and for a line of CSV. Which of the two it is says the file that asks. */
    private function needTexts(Type $type, Position $position): void
    {
        if ($type->isParameter) {
            return;
        }
        $isLine = $position->file === 'csv.pep';
        $this->refuseTask($type, $position);
        if ($type->inner !== null && $type->inner->isStruct && $position->file !== 'options.pep') {
            $what = $isLine ? 'A line of CSV' : 'A row';
            throw new Problem($position, "{$what} becomes a struct, and not {$type->described()}: there is nothing in it that could say `none`. Read {$type->inner->described()}, and give `none` where it fails.", "let value: {$type->inner->name} = ... catch { _ -> return none }");
        }
        if (!$type->isStruct || $type->fields === [] || $type->name === 'json.Raw') {
            throw $isLine
                ? new Problem($position, "A line of CSV becomes a struct with a field for each column that you need, and not {$type->described()}. `csv.fields` gives all of them as texts.", 'struct Order { product: string, price: float }')
                : new Problem($position, "Options have names, so they become a struct with a field for each, and not {$type->described()}.", 'struct Options { json: bool = false, top: int = 10 }');
        }
        $isSimple = static fn(Type $one): bool => $one->isParameter || $one->isPlainEnum() || in_array($one, [Type::int(), Type::float(), Type::string(), Type::bool()], true);
        foreach ($type->fields as $name => ['type' => $field]) {
            $one = $field->inner ?? $field;
            if ($isSimple($one) || (!$isLine && $one->item !== null && $one->item !== Type::bool() && $isSimple($one->item))) {
                continue;
            }
            throw new Problem($position, "The field `{$name}` is {$field->described()}, and " . ($isLine
                ? 'a line of CSV has only texts. A field can be a `string`, an `int`, a `float`, a `bool` or an enum without data, also with a `?`.'
                : 'an option is only a text. A field can be a `string`, an `int`, a `float`, a `bool`, an enum without data or a list of one of these but `bool`, also with a `?`.'));
        }
    }

    /**
     * Fields that only the library sets: numbers that mean an open file, a process or a place in memory to the runtime. A program
     * that wrote one by hand, or changed one, could close what is not its own, read what another request has open, or end
     * a process that it never started.
     */
    protected const array KEPT = [
        'http.Response' => ['file', 'stream', 'ended'],
        'async.Task' => ['id'],
        'json.Raw' => ['text'],
        'test.Process' => ['id', 'files'],
        'program.Process' => ['id', 'command', 'number'],
        'net.Connection' => ['id'],
        'net.Socket' => ['id'],
        'http.Socket' => ['id'],
        'program.Listener' => ['kind', 'address', 'work', 'settings', 'connections', 'seconds'],
    ];

    /** A struct of the library that only the library makes, also under another name: `type Mine = async.Task<int>`. */
    protected function refuseMade(?Type $type, StructOf $node): void
    {
        if ($type === null || $node->position->isLibrary) {
            return;
        }
        $kind = explode('<', $type->generic ?? $type->name)[0];
        if ($kind === 'json.Raw') {
            throw new Problem($node->position, 'Only `json.read` and `json.rawOf` make a `json.Raw`, so what is in it is always JSON.', 'json.rawOf(...)');
        }
        if ($kind === 'async.Task') {
            throw new Problem($node->position, 'Only `async.start` makes an `async.Task`.', 'async.start(fn() { ... })');
        }
        if ($kind === 'test.Process' && $node->from === null) {
            throw new Problem($node->position, 'Only `test.start` makes a `test.Process`.', 'test.start("script.pep")');
        }
        if ($kind === 'program.Process' && $node->from === null) {
            throw new Problem($node->position, 'Only `program.start` makes a `program.Process`.', 'program.start("sort", ["-r"])?');
        }
        if ($kind === 'net.Connection') {
            throw new Problem($node->position, 'Only `net.connect` makes a `net.Connection`, and `net.serve` gives one to its function.', 'net.connect("smtp.example.com", 587)?');
        }
        if ($kind === 'net.Socket') {
            throw new Problem($node->position, 'Only `net.bind` and `net.startDatagrams` make a `net.Socket`, and the function of a datagram gets one.', 'net.bind("0.0.0.0:0")?');
        }
        if ($kind === 'program.Listener') {
            throw new Problem($node->position, 'Only `http.listener`, `net.listener` and `net.datagramListener` make a `program.Listener`.', 'http.listener("127.0.0.1:8080", handle)');
        }
        if ($kind === 'http.Socket') {
            throw new Problem($node->position, 'Only `http.socket` makes an `http.Socket`, and gives it to its function.', 'http.socket(request, fn(socket) { ... })');
        }
        foreach ($node->fields as [$position, $name]) {
            if (in_array($name, self::KEPT[$kind] ?? [], true)) {
                throw new Problem($position, "Only the library sets `{$name}` of `{$kind}`, and the running program trusts what is in it." . ($node->from !== null ? '' : ' Leave it out.'));
            }
        }
    }

    private static function isKept(?Type $type, string $field): bool
    {
        return $type !== null && in_array($field, self::KEPT[$type->generic ?? $type->name] ?? [], true);
    }

    /** What comes from outside can be none of these, as their numbers would be anyone's. */
    private function refuseKept(Type $type, Position $position): void
    {
        $next = [$type];
        $seen = [];
        while ($next !== []) {
            $part = array_pop($next);
            if (in_array($part, $seen, true)) {
                continue;
            }
            $seen[] = $part;
            $name = $part->generic ?? $part->name;
            if (isset(self::KEPT[$name]) && $name !== 'json.Raw' && $name !== 'async.Task' && array_intersect(self::KEPT[$name], array_keys($part->fields)) !== []) {
                throw new Problem($position, ($part === $type ? "This is `{$name}`" : ucfirst($type->described()) . " has `{$name}` in it") . ', which only the library makes: numbers in it mean something to the running program, and those from outside could be anyone\'s. Read into a struct of your own.');
            }
            array_push($next, ...array_filter([$part->item, $part->value, $part->inner, ...array_column($part->fields, 'type'), ...($part->arguments ?? [])]));
        }
    }

    /** Nobody but `async.start` makes one: its number from outside could be that of a piece with a value of another type. */
    private function refuseTask(Type $type, Position $position): void
    {
        $this->refuseKept($type, $position);
        if (($type->inner ?? $type)->generic === 'async.Task' || ($type->item?->inner ?? $type->item)?->generic === 'async.Task') {
            throw new Problem($position, 'This is a piece of work, which means nothing outside of this program. `async.wait` gives its result.');
        }
    }

    private function needJson(Type $type, Position $position): void
    {
        if (!$type->hasValue()) {
            throw new Problem($position, "{$type->described()} cannot be JSON.");
        }
        $next = [$type];
        $seen = [];
        while ($next !== []) {
            $part = array_pop($next);
            if (in_array($part, $seen, true)) {
                continue;
            }
            $seen[] = $part;
            if ($part->function !== null) {
                throw new Problem($position, ($part === $type ? 'This is a function' : ucfirst($type->described()) . ' has a function in it') . ', which is code and nothing to write down. ' . ($part === $type ? 'Call it.' : 'Leave it out, in a struct of its own.'));
            }
            if ($part->generic === 'async.Task') {
                throw new Problem($position, ($part === $type ? 'This is a piece of work' : ucfirst($type->described()) . ' has a piece of work in it') . ', which means nothing outside of this program. `async.wait` gives its result.', $part === $type ? 'async.wait(...)' : null);
            }
            if ($part === Type::sql()) {
                throw new Problem($position, ($part === $type ? 'This is a `mysql.Sql`' : ucfirst($type->described()) . ' has a `mysql.Sql` in it') . ', which is a statement and no data: it never comes from outside, and `"{sql}"` gives its text. ' . ($part === $type ? 'Take a `string`.' : 'Leave it out, in a struct of its own.'));
            }
            if ($part->inner?->generic === 'json.Field') {
                throw new Problem($position, "`{$part->inner->name}` can be missing by itself, and with a `?` nobody could tell a `null` from that. Remove the `?`.", $part->inner->name);
            }
            if ($part->generic === 'json.Field') {
                $next[] = $part->arguments[0];
                continue;
            }
            if ($this->isSqlValue($part)) {
                // It is what is in it.
                continue;
            }
            if ($part->isEnum && !$part->isPlainEnum()) {
                throw new Problem($position, "`{$part->name}` is an enum with data, which has no usual form in JSON. Put it into a struct of your own.");
            }
            array_push($next, ...array_column($part->fields, 'type'), ...array_filter([$part->item, $part->inner, $part->value]));
        }
    }

    protected function needCount(Signature $signature, Call $node): void
    {
        $count = count($node->arguments);
        if ($count === 2 && in_array($node->function, ['json.read', 'json.readAll'], true) && !$signature->takes(2)) {
            // The other one is only there in a program that names it: see json.Mode in std/fields.pep.
            throw new Problem($node->position, "The second value of `{$node->function}` is a `json.Mode`.", "{$node->function}(" . Habits::text($node->arguments[0]) . ', json.Mode.Strict)');
        }
        if (!$signature->takes($count)) {
            throw new Problem($node->position, "`{$node->function}` takes {$signature->count()}, and got {$count}.");
        }
        if ($count < count($signature->parameters)) {
            $this->refuseCircle($node->function, $count, count($signature->parameters) - 1, $node->position);
        }
    }

    /** Which script a test runs. It is compiled along with the test, so its name has to be known by then. */
    private function otherScript(?Expression $script): void
    {
        if ($script === null || ($script instanceof Text && $script->parts === [])) {
            return;
        }
        if (!$script instanceof Text || !array_all($script->parts, static fn(string|Expression $part): bool => is_string($part))) {
            throw new Problem($script->position, 'The script is compiled along with this test, so its name has to stand here as a text, or as a `const`.', '"worker.pep"');
        }
        $this->scripts ??= new \SplObjectStorage();
        $this->scripts[$script] = null;
    }

    /**
     * @param bool $isHandled Whether a `?` or a `catch` is there for its failures.
     * @param ?Type $expected What it is to give, which `json.read` and calls like it ask about.
     */
    /** A file that the program takes along is read now, so its path is known now, and what is wrong with it is said at this line. */
    private function embedded(Call $node): void
    {
        $path = $node->arguments[0] ?? null;
        if (count($node->arguments) !== 1 || !$path instanceof Text || count($path->parts) > 1 || !is_string($path->parts[0] ?? '')) {
            throw new Problem($node->position, 'The path of `file.embedded` is one text that is written out, as the file is read when the program is built. `file.read` reads one whose path is known only when the program runs.', 'file.embedded("page.html")');
        }
        if ($this->program === null) {
            throw new Problem($node->position, '`file.embedded` is for the files of a program.');
        }
        $this->program->embedded($node->position, $path->parts[0] ?? '');
    }

    protected function call(Call $node, bool $isHandled = false, ?Type $expected = null): Type
    {
        $count = count($node->arguments);
        $name = $node->name ?? $node->function;
        $seen = $this->seen($name);
        $type = $seen['type'] ?? null;
        $isKnown = $node->function === 'print' || isset($this->functions[$node->function]);
        if (($type?->inner ?? $type)?->function !== null || ($seen !== null && !$isKnown)) {
            // What is in a variable. One of another type does not hide a function with that name.
            return $this->callValue($node, new Name($node->position, $name), $node->arguments, $isHandled);
        }
        if ($this->isDefault) {
            throw new Problem($node->position, 'What a field is when it is left out cannot come from a call. Give it where the value is made.');
        }
        if (!$isKnown) {
            $this->refuseParameter($name, $node->position);
        }
        if ($isKnown && $node->function === 'file.embedded') {
            $this->embedded($node);
        }
        if (!$isKnown && isset($this->unfinished[$name])) {
            throw self::itself($name, $node->position);
        }
        if ($node->function === 'print') {
            if ($count !== 1) {
                throw new Problem($node->position, "`print` takes one value, and got {$count}.");
            }
            $this->shown($node->arguments[0], '`print`');
            return Type::nothing();
        }
        $signature = $this->functions[$node->function] ?? null;
        if ($signature === null && !$node->position->isLibrary && $this->constants->isOne($node->function)) {
            throw new Problem($node->position, "`{$name}` is a constant, and only a function is called. Remove the `( )`.", $name);
        }
        if ($signature === null) {
            $elsewhere = $this->elsewhere($node->function, $node->position);
            if ($elsewhere === null && isset($this->structs[$node->function]) && $this->structs[$node->function]->isStruct) {
                throw new Problem($node->position, self::NO_VALUE, $this->written($node->function));
            }
            // What the first value is says which way of writing it is right here.
            $first = null;
            if ($elsewhere === null && count($node->arguments) === 1) {
                $problems = $this->problems;
                try {
                    $first = $this->value($node->arguments[0]);
                } catch (Problem) {
                }
                $this->problems = $problems;
            }
            throw ($elsewhere === null ? Habits::call($node->function, $node->arguments, $node->position, $first) : null) ?? new Problem($node->position, "There is no function `{$node->function}`.", $elsewhere, isset($this->broken[$node->function]));
        }
        if ($node->function === 'mysql.each') {
            return $this->each($node, $isHandled);
        }
        $isStatement = in_array($node->function, ['mysql.query', 'mysql.one', 'mysql.run'], true);
        if ($isStatement) {
            $signature = $this->statementWith($node, $signature);
        }
        $this->needCount($signature, $node);
        $result = $signature->result;
        foreach ($node->arguments as $index => $argument) {
            $parameter = $signature->parameters[$index];
            if ($parameter === Type::anything()) {
                $given = $this->value($argument);
                if ($node->function === 'json.write') {
                    $this->needJson($given, $argument->position);
                } elseif ($node->function === '@fields_of') {
                    $this->needTexts($given->inner ?? $given, $node->position);
                } elseif ($node->function === '@columns_of') {
                    $this->needSqliteRow($given->inner ?? $given, $node->position);
                }
            } elseif ($parameter === Type::functionName()) {
                $this->types[$argument] = $parameter;
            } else {
                $this->expect($argument, $parameter, "`{$node->function}`");
            }
        }
        if ($result === Type::anything()) {
            $result = $expected ?? throw new Problem($node->position, "`{$node->function}` has to know what to give. Write the type.", "let value: ... = {$node->function}(...)" . ($signature->fails === [] ? '' : '?'), type: '...');
            if ($node->function === 'json.read' || $node->function === '@json_read_all') {
                $this->needJson($result, $node->position);
                $this->refuseKept($result, $node->position);
            }
            if ($node->function === '@http_read_values') {
                $this->needForm($result->arguments[0], $node->position);
            }
            if ($node->function === '@read_texts') {
                // `@fields_of` saw the struct inside of a `T?`. What is made is the `T` itself, which may be an `Order?`.
                $this->needTexts($result->arguments[0], $node->position);
            }
            if ($node->function === '@read_columns') {
                $this->needSqliteRow($result->arguments[0], $node->position);
            }
            if ($isStatement) {
                $this->needRow($node, $result);
            }
        }
        if (in_array($node->function, ['test.run', 'test.start'], true)) {
            $this->otherScript($node->arguments[$node->function === 'test.run' ? 3 : 0] ?? null);
        }
        $this->types[$node] = $result;

        if ($signature->fails !== [] && !$isHandled) {
            throw $this->unhandled($node, $signature->fails);
        }

        return $result;
    }
}
