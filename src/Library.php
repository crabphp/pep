<?php

declare(strict_types=1);

namespace Pep;

use Pep\Ast\Expression;
use Pep\Ast\Name;
use Pep\Ast\Node;

/** The standard library: Pep files in src/std that come with the compiler. A program gets those that it names. */
final class Library
{
    /** What a part needs from others. Those that are not in Lexer::MODULES are only for them. */
    private const array NEEDS = ['mysql' => ['json', 'hash'], 'crypto' => ['hash'], 'http' => ['watch', 'said'], 'async' => ['said'], 'rows' => ['values'], 'transaction' => ['async', 'said', 'time'], 'mistake' => ['async'], 'client' => ['tls', 'certificate', 'keys', 'cipher', 'hash', 'time'], 'lines' => ['file'], 'writing' => ['file'], 'files' => ['http', 'file'], 'streams' => ['http'], 'ended' => ['http', 'streams'], 'open' => ['client', 'streams', 'file'], 'bodies' => ['http', 'file'], 'form' => ['http', 'json', 'fields'], 'run' => ['file', 'program', 'test'], 'processes' => ['run'], 'options' => ['program', 'json', 'fields'], 'csv' => ['json', 'fields'], 'clock' => ['time', 'test'], 'waiting' => ['shared'], 'join' => ['waiting', 'shared'], 'posts' => ['shared'], 'events' => ['http'], 'frames' => ['http', 'hash', 'waiting', 'shared'], 'sockets' => ['frames', 'streams', 'stopping'], 'socketClient' => ['frames', 'net'], 'zones' => ['time'], 'net' => ['http', 'client'], 'served' => ['http'], 'talks' => ['net', 'served', 'stopping'], 'datagrams' => ['net'], 'relays' => ['datagrams', 'served', 'stopping']];

    /** Other files of a part, as most programs with a server ask nobody else anything: the names in one bring it along. */
    private const array MORE = ['file' => ['lines', 'writing'], 'http' => ['files', 'streams', 'ended', 'bodies', 'client', 'open', 'beside', 'form', 'events', 'frames', 'sockets', 'socketClient', 'served'], 'json' => ['fields'], 'mysql' => ['values', 'transaction'], 'net' => ['talks', 'datagrams', 'relays'], 'program' => ['lines', 'run', 'processes', 'options', 'stopping', 'mistake', 'served'], 'shared' => ['waiting', 'join', 'posts'], 'test' => ['run', 'clock'], 'time' => ['zones']];

    /** What the compiler makes itself: see Checker and Runtime. */
    private const array MADE = ['json' => ['read', 'write'], 'math' => ['pi', 'e'], 'mysql' => ['query', 'one', 'run', 'each', 'Sql']];

    /** Parts without a file: all in them is a value that the lexer knows. */
    private const array ONLY_VALUES = ['math'];

    /**
     * What only gives something, so that a line with nothing but a call of it is a mistake. The two about
     * passwords are not here: a login takes as long for a name that is not there when it calls one for nothing.
     */
    public const array ONLY_GIVE = [
        'crypto.code', 'crypto.random', 'crypto.same', 'crypto.sha256', 'crypto.sign', 'crypto.token', 'csv.asText', 'csv.line', 'file.exists', 'file.isFolder', 'file.isLink',
        'http.allValues', 'http.asked', 'http.askedAt', 'http.client', 'http.cookie', 'http.cookiesOf', 'http.ended', 'http.event', 'http.eventComment', 'http.eventRetry', 'http.fields', 'http.file', 'http.header', 'http.headerOf', 'http.headers', 'http.isOk', 'http.isStream', 'http.json', 'http.listener', 'http.makeHead', 'http.makeRequest', 'http.mistake', 'http.passOn', 'http.pieces', 'http.readValues', 'http.redirect', 'http.setCookie', 'http.socket', 'http.static', 'http.stream', 'http.text', 'http.uploads', 'http.values',
        'json.changed', 'json.isThere', 'json.rawOf', 'json.valid', 'json.valueOf', 'json.write', 'mysql.connections', 'mysql.inTransaction', 'mysql.raw', 'net.addressBytes', 'net.addressText', 'net.datagramListener', 'net.listener', 'net.local', 'net.named', 'net.names', 'net.peer', 'program.args', 'program.env', 'program.kept', 'program.processId', 'program.readOptions', 'program.stopping', 'shared.count', 'shared.left', 'shared.posted', 'shared.posts', 'shared.text', 'test.output', 'time.date', 'time.from', 'time.iso', 'time.microseconds', 'time.milliseconds', 'time.now', 'time.read', 'time.text', 'url.origin', 'url.query', 'url.sameOrigin', 'url.text',
    ];

    /** What had a name of its own before parameters had defaults, and takes the same values under the other one. */
    private const array GONE = [
        'crypto.hashPasswordWith' => 'crypto.hashPassword', 'http.redirectWith' => 'http.redirect', 'http.serveWith' => 'http.serve', 'http.startWith' => 'http.start',
    ];

    /** @var array<string, list<string>> */
    private static array $names = [];

    /** @var array<string, array<string, true>> */
    private static array $nameSets = [];

    /** @var array<string, list<string>> */
    private static array $namesInCache = [];

    /** @var array<string, string> */
    private static array $sources = [];

    /** @var array<string, list<Node>> What stands in each file that was read. */
    private static array $statements = [];

    /** @return list<string> What can stand after `file.` and so on. */
    public static function names(string $module): array
    {
        if (!isset(self::$names[$module])) {
            $names = in_array($module, self::ONLY_VALUES, true) ? [] : self::namesIn($module, $module);
            $more = array_map(static fn(string $file): array => self::namesIn($file, $module), self::MORE[$module] ?? []);
            self::$names[$module] = [...self::MADE[$module] ?? [], ...$names, ...array_merge(...$more)];
        }

        return self::$names[$module];
    }

    /** @return array<string, true> */
    public static function nameSet(string $module): array
    {
        return self::$nameSets[$module] ??= array_fill_keys(self::names($module), true);
    }

    /** @return list<string> The files in src/std with what a program can name of a part. */
    public static function files(string $module): array
    {
        return in_array($module, self::ONLY_VALUES, true) ? [] : [$module, ...self::MORE[$module] ?? []];
    }

    /** @return list<string> */
    private static function namesIn(string $file, string $module, string $kinds = 'fn|struct|error|enum'): array
    {
        return self::$namesInCache["{$file}:{$module}:{$kinds}"] ??= (static function () use ($file, $module, $kinds): array {
            preg_match_all("/^(?:{$kinds}) {$module}\.(\w+)/m", self::source($file), $found);

            return $found[1];
        })();
    }

    private static function source(string $file): string
    {
        return self::$sources[$file] ??= (string) file_get_contents(__DIR__ . "/std/{$file}.pep");
    }

    /** `file.read(...)` below a `let file` is about that variable. Who meant the library has to hear why it is not. */
    public static function refuseHidden(Expression $object, string $name): void
    {
        if (!$object instanceof Name || !in_array($object->name, [...Lexer::MODULES, 'int'], true)) {
            return;
        }
        if (in_array($name, $object->name === 'int' ? ['max', 'min'] : self::names($object->name), true)) {
            throw new Problem($object->position, "`{$object->name}` is your variable here, so `{$object->name}.{$name}` is not that of Pep. Give the variable another name.", 'let other = ...');
        }
    }

    /**
     * `http.serveWith` or `file.raed`, which are not there, when one that is there was likely meant.
     *
     * @param ?list<Expression> $arguments Of a call.
     */
    public static function refuseUnknown(Name $module, string $name, ?array $arguments): void
    {
        $names = self::names($module->name);
        $instead = self::GONE["{$module->name}.{$name}"] ?? null;
        if ($instead !== null) {
            $values = $arguments === null ? '' : '(' . implode(', ', array_map(Habits::text(...), $arguments)) . ')';
            throw new Problem($module->position, "`{$module->name}.{$name}` is gone: `{$instead}` takes the same values.", $instead . $values);
        }
        $near = in_array($name, $names, true) ? null : Program::nearest($name, $names);
        if ($near !== null) {
            throw new Problem($module->position, self::noSuch($module->name), "{$module->name}.{$near}");
        }
    }

    public static function noSuch(string $module): string
    {
        return "There is no such thing in `{$module}`. It has " . self::listed(self::names($module)) . '.';
    }

    /** @param non-empty-list<string> $names */
    private static function listed(array $names): string
    {
        $names = array_map(static fn(string $name): string => "`{$name}`", $names);
        $last = array_pop($names);

        return ($names === [] ? '' : implode(', ', $names) . ' and ') . $last;
    }

    /** `http.Nothing` where a type stands, or the name of an error. */
    public static function noType(Position $position, string $module, string $name, bool $isError): Problem
    {
        [$types, $what] = [self::types($module, $isError), $isError ? 'error' : 'type'];
        if ($types === []) {
            return new Problem($position, "There is no {$what} `{$name}` in `{$module}`, which has " . ($isError ? 'no errors.' : 'no types.'));
        }
        if ($name === '') {
            return new Problem($position, "After `{$module}.` comes the name of one of its {$what}s. It has " . self::listed($types) . '.');
        }
        $near = Program::nearest($name, $types) ?? (count($types) === 1 ? $types[0] : null);

        return new Problem($position, "There is no {$what} `{$name}` in `{$module}`. It has " . self::listed($types) . '.', $near === null ? null : "{$module}.{$near}");
    }

    /** @return list<string> The names in a part that are types, or only its errors. */
    public static function types(string $module, bool $isError = false): array
    {
        $kinds = $isError ? 'error' : 'struct|error|enum';

        return [...!$isError && $module === 'mysql' ? ['Sql'] : [], ...array_merge(...array_map(static fn(string $file): array => self::namesIn($file, $module, $kinds), self::files($module)))];
    }

    /**
     * @param list<Token> $tokens Of the program.
     * @param bool $tests Whether its tests are to run.
     * @param bool $isBeside Whether that ends with the process that starts it.
     * @param bool $isTested Whether the program is a script that a test runs, for which hashes are as cheap as in the test.
     * @param bool $sqlite Whether the SQLite package requested the experimental adapter.
     * @return list<Node> The structs, errors and functions of the parts it uses.
     */
    public static function load(array $tokens, bool $tests, bool $isBeside = false, bool $isTested = false, ?Target $target = null, bool $sqlite = false): array
    {
        // Also for a script that a test runs, which may have to know what time that has.
        $modules = $tests || $isTested ? ['test' => true] : [];
        if ($sqlite) {
            $modules += ['sqliteBridge' => true, 'mysql' => true, 'values' => true, 'fields' => true, 'async' => true];
        }
        $names = [];
        foreach ($tokens as $token) {
            if ($token->kind === TokenKind::Name && str_contains($token->text, '.')) {
                [$module, $name] = explode('.', $token->text, 2);
                // `math.pi(1)` is a mistake, which the checker says.
                if (!in_array($module, self::ONLY_VALUES, true)) {
                    $modules[$module] = true;
                }
                $names[$module][] = $name;
            }
        }
        foreach (self::MORE as $module => $files) {
            foreach (isset($names[$module]) ? $files : [] as $file) {
                if (array_intersect($names[$module], self::namesIn($file, $module)) !== []) {
                    $modules[$file] = true;
                }
            }
        }
        // `http.Upload { path: ... }` and `http.Call { file: ... }`, when none of the functions with such a file is named.
        $modules += self::isSet($tokens, 'http.Upload', 'path') ? ['bodies' => true] : [];
        $modules += self::isSet($tokens, 'http.Call', 'file') ? ['open' => true] : [];
        if (isset($modules['bodies'], $modules['client'])) {
            $modules['parts'] = true;
        }
        // A name says nothing about these: see Rows.
        if (isset($modules['mysql']) && array_any($tokens, static fn(Token $token): bool => $token->kind === TokenKind::Chunk && Rows::isIn($token->text))) {
            $modules['rows'] = true;
        }
        if (in_array('each', $names['mysql'] ?? [], true)) {
            $modules['each'] = true;
        }
        // Until nothing new comes: what one needs may need others.
        do {
            $before = count($modules);
            foreach (array_keys($modules) as $module) {
                $modules += array_fill_keys(self::NEEDS[$module] ?? [], true);
            }
        } while (count($modules) > $before);

        $marks = [...$target === Target::Arm64 ? ['// ARM: '] : [], ...$tests || $isTested ? ['// TEST: '] : [], ...$tests && $isBeside ? ['// BESIDE: '] : [], ...isset($modules['lines']) ? ['// LINES: '] : [], ...in_array('askedAt', $names['http'] ?? [], true) ? ['// SINCE: '] : [], ...in_array('mistake', $names['http'] ?? [], true) ? ['// MISTAKE: '] : [], ...isset($modules['files']) ? ['// FILES: '] : [], ...array_any($tokens, static fn(Token $token): bool => $token->text === 'ready') ? ['// READY: '] : [],
            ...isset($modules['async']) ? ['// ASYNC: ', ...isset($modules['mysql']) ? ['// ASYNC MYSQL: '] : []] : [], ...self::marksOfCauses($modules), ...self::marksOfStreams($modules), ...isset($modules['ended']) ? ['// ENDED: '] : [], ...isset($modules['parts']) ? ['// UPLOADS: '] : [], ...isset($modules['bodies']) ? ['// BODIES: ', ...isset($modules['async']) ? ['// BODIES ASYNC: '] : []] : [], ...isset($modules['open']) ? ['// OPEN: ', ...isset($modules['async']) ? ['// ASYNC OPEN: '] : [], ...in_array('attempt', $names['async'] ?? [], true) ? ['// ATTEMPT OPEN: '] : []] : [], ...isset($modules['client']) && (isset($modules['open']) || in_array('passOn', $names['http'] ?? [], true)) ? ['// PASSING: '] : [], ...self::marksOfAttempts($modules, $names), ...self::marksOfHeld($modules, $names), ...isset($modules['net']) ? ['// NET: '] : [], ...isset($modules['served']) ? ['// SERVED: '] : [], ...isset($modules['talks']) ? ['// TALKS: '] : [], ...isset($modules['datagrams']) ? ['// DATAGRAMS: '] : [], ...isset($modules['relays']) ? ['// RELAYS: '] : [], ...isset($modules['sockets']) ? ['// SOCKETS: '] : [], ...isset($modules['socketClient']) ? ['// CLIENTS: '] : [], ...isset($modules['stopping']) ? ['// STOPPING: '] : [], ...isset($modules['waiting']) ? ['// WAIT: ', ...isset($modules['async']) ? ['// ASYNC WAIT: '] : []] : [], ...isset($modules['join']) ? ['// JOIN: '] : [], ...isset($modules['mysql']) ? ['// MYSQL: '] : [], ...$sqlite ? ['// SQLITE: '] : [], ...isset($modules['rows']) ? ['// ROWS: '] : [], ...isset($modules['each']) ? ['// EACH: '] : [], ...isset($modules['writing']) ? ['// WRITES: '] : [], ...isset($modules['processes']) ? ['// PROCESSES: ', ...isset($modules['async']) ? ['// ASYNC PROCESSES: '] : []] : [], ...in_array('Mode', $names['json'] ?? [], true) ? ['// STRICT: '] : []];

        return array_merge(...array_map(static fn(string $module): array => self::statements($module, $marks, $target), array_keys($modules)));
    }

    /**
     * Whether a struct such as `http.Upload { ... }` is made somewhere with this field.
     *
     * @param list<Token> $tokens
     */
    private static function isSet(array $tokens, string $struct, string $field): bool
    {
        foreach ($tokens as $start => $token) {
            if ($token->text !== $struct || ($tokens[$start + 1] ?? null)?->kind !== TokenKind::OpenBlock) {
                continue;
            }
            $depth = 0;
            for ($i = $start + 1; isset($tokens[$i]); $i++) {
                $depth += match ($tokens[$i]->kind) {
                    TokenKind::OpenBlock => 1,
                    TokenKind::CloseBlock => -1,
                    default => 0,
                };
                if ($depth === 0) {
                    break;
                }
                if ($depth === 1 && $tokens[$i]->text === $field && ($tokens[$i + 1] ?? null)?->kind === TokenKind::Colon) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * What is only for a program whose mistakes can have a cause: see mysql.pep.
     *
     * @param array<string, true> $modules
     * @return list<string>
     */
    private static function marksOfCauses(array $modules): array
    {
        if (!isset($modules['mysql']) && !isset($modules['mistake'])) {
            return [];
        }

        return ['// CAUSE: ', ...isset($modules['async']) ? ['// ASYNC CAUSE: '] : [], ...isset($modules['streams']) ? ['// STREAM CAUSE: '] : []];
    }

    /**
     * What is only for a program with `http.stream`.
     *
     * @param array<string, true> $modules
     * @return list<string>
     */
    private static function marksOfStreams(array $modules): array
    {
        $parts = array_filter(['async', 'mysql', 'writing', 'processes'], static fn(string $part): bool => isset($modules[$part]));

        return isset($modules['streams']) ? ['// STREAM: ', ...array_map(static fn(string $part): string => '// STREAM ' . strtoupper($part) . ': ', array_values($parts))] : [];
    }

    /**
     * What is only for a program with `async.attempt` or `mysql.transaction`.
     *
     * @param array<string, true> $modules
     * @param array<string, list<string>> $names
     * @return list<string>
     */
    private static function marksOfAttempts(array $modules, array $names): array
    {
        $isAgain = isset($modules['transaction']);
        if (!in_array('attempt', $names['async'] ?? [], true)) {
            return $isAgain ? ['// ALONE: ', '// AGAIN: '] : [];
        }

        return ['// ALONE: ', '// ATTEMPT: ', ...$isAgain ? ['// AGAIN: ', '// ATTEMPT AGAIN: '] : [], ...isset($modules['file']) ? ['// ATTEMPT FILE: '] : [], ...isset($modules['lines']) ? ['// ATTEMPT LINES: '] : [], ...isset($modules['writing']) ? ['// ATTEMPT WRITES: '] : [], ...isset($modules['processes']) ? ['// ATTEMPT PROCESSES: '] : []];
    }

    /**
     * What is only for a program with something open that belongs to a request or to an `async.attempt`.
     *
     * @param array<string, true> $modules
     * @param array<string, list<string>> $names
     * @return list<string>
     */
    private static function marksOfHeld(array $modules, array $names): array
    {
        $isHeld = isset($modules['http']) && (isset($modules['file']) || isset($modules['client']));

        return [...$isHeld || in_array('attempt', $names['async'] ?? [], true) ? ['// MOMENT: '] : [], ...$isHeld ? ['// HOLDS: ', ...isset($modules['file']) ? ['// HOLDS FILE: '] : [], ...isset($modules['lines']) ? ['// HOLDS LINES: '] : [], ...isset($modules['processes']) ? ['// HOLDS PROCESSES: '] : []] : []];
    }

    /**
     * What stands in one file of the library. Every other program of this process gets the same tree.
     *
     * @param list<string> $marks What follows one of these in a line is only for a program that runs tests, that reads lines, that asks when a request came in or what a mistake was, that answers with files or that has work that runs at once. In any other it is a comment.
     * @return list<Node>
     */
    private static function statements(string $module, array $marks, ?Target $target = null): array
    {
        return self::$statements[$module . implode($marks) . ':' . ($target?->value ?? '')] ??= (static function () use ($module, $marks, $target): array {
            $file = "{$module}.pep";
            $source = self::source($module);
            if ($target !== null) {
                $source = str_replace(
                    ['PAGE_SIZE', 'PROGRAM_END', 'SCRATCH_END', 'PROGRAM', 'SCRATCH', 'ARENA_SIZE'],
                    [$target->pageSize(), (string) $target->runtimeConstants()['PROGRAM_END'], (string) $target->runtimeConstants()['SCRATCH_END'], (string) $target->runtimeConstants()['PROGRAM'], (string) $target->runtimeConstants()['SCRATCH'], (string) $target->runtimeConstants()['ARENA_SIZE']],
                    $source
                );
            }
            $lexer = new Lexer(str_replace($marks, "\n", $source), true, $file);
            $parser = new Parser($lexer->tokens());
            $statements = $parser->script()->statements;
            foreach ([...$lexer->problems, ...$parser->problems] as $problem) {
                throw new \LogicException("{$file}:{$problem->position->line}: {$problem->getMessage()}");
            }

            return $statements;
        })();
    }
}
