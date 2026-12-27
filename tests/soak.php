<?php

declare(strict_types=1);

// Two servers and two workers that run for as long as you like, with clients that know every answer:
//
//     PEP_TEST_MYSQL='mysql://root:secret@127.0.0.1:13306/pep' taskset -c 0-1 php tests/soak.php [seconds] [seed] [clients] [strict]
//
// 60 seconds without an argument; it is made to run for hours. It makes and drops tables that start with pep_soak.
//
// The clients, 1 or 2 processes, mix orders in JSON, rows and transactions, files, cookies and passwords, work at once, calls to
// another service, mistakes in `async.attempt`, deadlocks, downloads and jobs, answers that are made piece by piece or passed on from the other
// service, and bodies and forms that go to files. They keep connections, ask several things at once, send
// slowly, send nonsense, and hang up in the middle. One server and one worker, the steady ones, run from the start to the end.
// Another server is replaced by a new version again and again, another worker is stopped or killed, and the other service goes away.
//
// Every minute (or half a minute, in a run of less than ten) the clients pause, the workers finish what there is, and all has
// to be right: the tables say what the clients think, no job is lost, no transaction is open, each process can use all of its 10
// connections, and memory, files and connections of the steady ones are what they were after the first of these pauses. Then
// it prints one line. It ends at the first thing that is wrong. With `strict` freed memory is filled with junk and used again at once, which is
// slower and says nothing about memory, with one client, fewer requests at once and smaller ones.
// Such a run ends after about a minute, as that memory never goes back to Linux.
//
// It uses at most 600 MB for all of its processes and files, and ends when that is not enough.

use Pep\Compiler;

require __DIR__ . '/../src/autoload.php';
require __DIR__ . '/ports.php';
ini_set('memory_limit', '1G');

/** Asks for things and checks the answers. Each client has rows and accounts of its own, and some are shared. */
final class Client
{
    private const int ACCOUNTS = 20;

    /** What is there again and again: a connection with an even number goes to the steady server, and others to the one that is replaced. */
    private const int REPLACED = 1;

    /** @var array<string, int> How many of each kind. */
    public array $counts = [];

    /** @var array<int, array{title: string, note: ?string, size: string, tags: list<string>, amount: int}> */
    public array $rows = [];

    /** @var array<int, int> */
    public array $accounts = [];

    /** @var array<int, int> What this client has added to each of those that all use, also with jobs. */
    public array $shared = [];

    /** @var array<string, int> How often it has counted in each of the files. */
    public array $counted = [];

    /** How many jobs it has sent, with the numbers from the first on. */
    public int $jobs = 0;

    /** How often one of its transfers had to begin again, as MySQL had ended it. */
    public int $deadlocks = 0;

    /** @var list<string> */
    public array $wrong = [];

    /** @var list<string> The numbers of requests that were never begun, since the last pause. */
    public array $again = [];

    /** The slowest answer to something small, in milliseconds. */
    public float $slowest = 0.0;

    /** @var array<int, string> What has come on a connection while something was written there. */
    private static array $early = [];

    /** @var array<int, array{socket: resource, asked: int, at: float, sent: string}> With when something was sent last, and how that went. */
    private array $connections = [];

    private int $nextRow;

    private int $nextBlob = 0;

    private int $nextName = 0;

    /** @var array<string, array{int, string}> The size and the hash of each file to download. */
    private readonly array $large;

    /** @param array{string, string} $addresses Of the steady server, and of the one that is replaced. */
    public function __construct(private readonly int $number, private readonly array $addresses, private readonly string $folder, private readonly bool $isStrict)
    {
        $this->nextRow = $number * 1_000_000_000;
        for ($i = 1; $i <= self::ACCOUNTS; $i++) {
            $this->accounts[$number * 1_000 + $i] = 1_000;
        }
        $this->large = json_decode((string) file_get_contents("{$folder}/large.json"), true);
    }

    public function run(): void
    {
        $parent = posix_getppid();
        while ($this->wrong === [] && posix_getppid() === $parent) {
            clearstatcache();
            if (file_exists("{$this->folder}/pause")) {
                $pause = (string) file_get_contents("{$this->folder}/pause");
                array_map($this->forget(...), array_keys($this->connections));
                $this->tell($pause);
                if ($pause === 'over') {
                    return;
                }
                while (@file_get_contents("{$this->folder}/pause") === $pause && posix_getppid() === $parent) {
                    usleep(20_000);
                    clearstatcache();
                }
                $this->slowest = 0.0;
                $this->again = [];
                continue;
            }
            match (mt_rand(0, 25)) {
                0 => $this->slowly(),
                1 => $this->hangUp(),
                2 => $this->nonsense(),
                3, 4, 5, 6 => $this->severalOnOne(),
                7, 8, 9, 10 => $this->severalAtOnce(),
                11 => mt_rand(0, 2) === 0 ? $this->brokenOff() : $this->download(),
                12, 13 => $this->severalAtOnce($this->transfer(...)),
                14, 15, 16 => $this->severalAtOnce(),
                default => $this->oneByOne(),
            };
            if (mt_rand(0, 300) === 0) {
                // New connections go to any worker, so that all of them get something to do.
                array_map($this->forget(...), array_keys($this->connections));
            }
            // Some time for everyone else on this machine.
            usleep(mt_rand(0, 2_500));
        }
        $this->tell('wrong');
    }

    /** Writes down all that it knows, for the soak to compare. */
    public function tell(string $when): void
    {
        $file = "{$this->folder}/client-{$this->number}";
        file_put_contents("{$file}.new", serialize([
            'when' => $when, 'counts' => $this->counts, 'rows' => $this->rows, 'accounts' => $this->accounts, 'shared' => $this->shared, 'counted' => $this->counted, 'jobs' => $this->jobs, 'deadlocks' => $this->deadlocks,
            'wrong' => $this->wrong, 'slowest' => $this->slowest, 'again' => $this->again,
        ]));
        rename("{$file}.new", $file);
    }

    /** @return resource */
    private function connect(int $i)
    {
        $connection = @stream_socket_client("tcp://{$this->addresses[$i % 2]}", $code, $message, 10);
        if ($connection === false) {
            throw new RuntimeException(($i % 2 === self::REPLACED ? 'the replaced' : 'the steady') . " server refuses a connection: {$message}");
        }
        stream_set_timeout($connection, 25);

        return $connection;
    }

    /** @return resource One of a few that stay open. */
    private function kept(int $i)
    {
        $this->connections[$i] ??= ['socket' => $this->connect($i), 'asked' => 0, 'at' => 0.0, 'sent' => 'nothing'];

        return $this->connections[$i]['socket'];
    }

    private function forget(int $i): void
    {
        if (isset($this->connections[$i])) {
            unset(self::$early[(int) $this->connections[$i]['socket']]);
            fclose($this->connections[$i]['socket']);
            unset($this->connections[$i]);
        }
    }

    /** @return ?array{int, array<string, string>, string} Null when not a byte came. */
    private static function response($connection): ?array
    {
        $line = self::line($connection);
        if ($line === false) {
            return null;
        }
        $headers = [];
        while (($header = self::line($connection)) !== false && $header !== "\r\n") {
            [$name, $value] = [...explode(': ', rtrim($header, "\r\n"), 2), ''];
            $headers[strtolower($name)] = $value;
        }
        if (($headers['transfer-encoding'] ?? '') === 'chunked') {
            $body = '';
            while (($size = self::line($connection)) !== false && ($size = (int) hexdec(rtrim($size))) > 0) {
                $body .= self::some($connection, $size);
                self::line($connection);
            }
            // Without the last chunk it was broken off, which is another answer.
            $headers['is-whole'] = $size === 0 && self::line($connection) === "\r\n" ? 'yes' : 'no';

            return [(int) substr($line, 9, 3), $headers, $body . ($headers['is-whole'] === 'yes' ? '' : ' and no end')];
        }
        $length = (int) ($headers['content-length'] ?? 0);

        return [str_starts_with($line, 'HTTP/1.1 ') ? (int) substr($line, 9, 3) : -1, $headers, $length > 0 ? self::some($connection, $length) : ''];
    }

    private function check(array $request, ?array $response, string $how): bool
    {
        [$what, $bytes, $isRight] = $request;
        $this->counts[$what] = ($this->counts[$what] ?? 0) + 1;
        if ($response !== null && ($isRight instanceof Closure ? $isRight($response) : [$response[0], $response[2]] === $isRight)) {
            return true;
        }
        $this->wrong[] = "{$what}, {$how}, client {$this->number}\n  asked    " . substr(json_encode($bytes, JSON_INVALID_UTF8_SUBSTITUTE), 0, 700)
            . "\n  got      " . substr(json_encode($response, JSON_INVALID_UTF8_SUBSTITUTE), 0, 700)
            . ($isRight instanceof Closure ? '' : "\n  expected " . substr(json_encode($isRight, JSON_INVALID_UTF8_SUBSTITUTE), 0, 700));

        return false;
    }

    /**
     * Writes all of it, and says how that went, for when no answer comes. When there is no room it reads what has come: a server reads no more while
     * its answers find no room, so a client that first writes all of a large body behind other requests would wait for the server, and that for it.
     */
    private static function write($connection, string $bytes): string
    {
        error_clear_last();
        $from = $last = microtime(true);
        $early = '';
        stream_set_blocking($connection, false);
        for ($at = 0; $at < strlen($bytes) && microtime(true) - $last < 25;) {
            $count = (int) @fwrite($connection, substr($bytes, $at, 262_144));
            $at += $count;
            if ($count === 0) {
                [$read, $write, $none] = [[$connection], [$connection], null];
                if (self::error() !== '' || @stream_select($read, $write, $none, 1) === false) {
                    break;
                }
                $more = $read === [] ? '' : (string) @fread($connection, 262_144);
                if ($read !== [] && $more === '' && feof($connection)) {
                    break;
                }
                $early .= $more;
            }
            $last = $count > 0 || $more !== '' ? microtime(true) : $last;
        }
        stream_set_blocking($connection, true);
        if ($early !== '') {
            self::$early[(int) $connection] = (self::$early[(int) $connection] ?? '') . $early;
        }

        return sprintf('%d of %d bytes in %.1f ms, and read %d meanwhile', $at, strlen($bytes), (microtime(true) - $from) * 1000, strlen($early)) . self::error();
    }

    /** A line of an answer, first of what came while something was written. */
    private static function line($connection): string|false
    {
        $early = self::$early[(int) $connection] ?? '';
        if ($early === '') {
            return @fgets($connection);
        }
        $end = strpos($early, "\n");
        self::$early[(int) $connection] = $end === false ? '' : substr($early, $end + 1);

        return $end === false ? $early . @fgets($connection) : substr($early, 0, $end + 1);
    }

    /** The same for so many bytes, or less when no more come. */
    private static function some($connection, int $length): string
    {
        $early = self::$early[(int) $connection] ?? '';
        if ($early === '') {
            return (string) @stream_get_contents($connection, $length);
        }
        self::$early[(int) $connection] = substr($early, $length);

        return strlen($early) >= $length ? substr($early, 0, $length) : $early . @stream_get_contents($connection, $length - strlen($early));
    }

    private static function error(): string
    {
        $error = error_get_last()['message'] ?? '';

        return str_contains($error, 'errno=') ? ', ' . substr($error, strpos($error, 'errno=')) : '';
    }

    /** Adds to the last problem how the connection ended, and what its server says about it. */
    private function explain($connection, int $server, float $from, string $sent, string $before = ''): void
    {
        $how = match (true) {
            stream_get_meta_data($connection)['timed_out'] => 'no byte came in time',
            feof($connection) => 'the connection has ended',
            default => 'the connection is open',
        } . self::error();
        $now = microtime(true);
        clearstatcache();
        $text = sprintf('%s server at %s UTC, %.1f ms after asking: %s%s', $server === self::REPLACED ? 'the replaced' : 'the steady',
            gmdate('H:i:s', (int) $now) . substr(sprintf('%.3f', $now - (int) $now), 1), ($now - $from) * 1000, $how, $server === self::REPLACED ? sprintf('; its last new version came %.3f s before', $now - filemtime("{$this->folder}/changing")) : '');
        // It writes its lines when it is through with what it does now.
        usleep(100_000);
        $log = "{$this->folder}/" . ($server === self::REPLACED ? 'replaced' : 'steady') . '.log';
        $lines = explode("\n", (string) @file_get_contents($log, false, null, max(0, (int) @filesize($log) - 100_000)));
        $seconds = [gmdate('Y-m-d\TH:i:s\Z', (int) $now - 1), gmdate('Y-m-d\TH:i:s\Z', (int) $now)];
        // Of what is no answer, `begun` says nothing here, and all else does.
        $lines = array_filter($lines, static fn(string $line): bool => $line !== '' && !str_starts_with($line, 'begun ') && (in_array(substr($line, 0, 20), $seconds, true) || preg_match('/^\d{4}-/', $line) !== 1));
        $this->wrong[array_key_last($this->wrong)] .= "\n  {$text}\n  sent     {$sent}" . ($before === '' ? '' : "\n  before   {$before}") . "\n  its log  " . implode("\n           ", array_map(static fn(string $line): string => substr($line, 0, 200), array_slice($lines, -60)));
    }

    private function send(int $i, string $bytes): void
    {
        // A connection that did nothing for a minute was closed, and that is right. So it is when its server was replaced.
        $connection = $this->kept($i);
        $read = [$connection];
        $none = null;
        if (@stream_select($read, $none, $none, 0) > 0) {
            $this->forget($i);
            $connection = $this->kept($i);
        }
        $this->connections[$i]['at'] = microtime(true);
        $this->connections[$i]['sent'] = self::write($connection, $bytes);
    }

    /**
     * The answers to what was sent on a connection, in the same order. A version that goes closes a connection that has had an
     * answer before, and has then not begun what came after it. So that is asked again.
     *
     * @param list<array{string, string, array{int, string}|Closure}> $requests
     */
    private function answers(int $i, array $requests, string $how): bool
    {
        while ($requests !== []) {
            $response = self::response($this->kept($i));
            $isReplaced = $i % 2 === self::REPLACED;
            if ($response !== null || !$isReplaced || $this->connections[$i]['asked'] === 0) {
                if (!$this->check(array_shift($requests), $response, $how . ($isReplaced ? ', of the replaced server' : ', of the steady server'))) {
                    $one = $this->connections[$i];
                    $this->explain($one['socket'], $i % 2, $one['at'], "{$one['sent']}, and {$one['asked']} answers came on this connection before");
                    $this->forget($i);
                    return false;
                }
                $this->connections[$i]['asked']++;
                if (!$isReplaced || ($response[1]['connection'] ?? '') !== 'close') {
                    continue;
                }
            }
            $this->forget($i);
            if ($requests !== []) {
                $this->counts['asked again'] = ($this->counts['asked again'] ?? 0) + 1;
                foreach ($requests as &$request) {
                    preg_match('/^X-Id: (.*)\r$/m', $request[1], $found);
                    $this->again[] = $found[1];
                    $request[1] = str_replace($found[0], 'X-Id: ' . self::next() . "\r", $request[1]);
                }
                unset($request);
                $this->send($i, implode('', array_column($requests, 1)));
            }
        }

        return true;
    }

    private function oneByOne(): void
    {
        $i = mt_rand(0, 5);
        $request = $this->request();
        $from = microtime(true);
        $this->send($i, $request[1]);
        $this->answers($i, [$request], 'alone');
        if (in_array($request[0], ['hello', 'not there', 'sign', 'time', 'cookie', 'values'], true)) {
            $this->slowest = max($this->slowest, (microtime(true) - $from) * 1000);
        }
    }

    /** Several requests in one go, answered in the same order. */
    private function severalOnOne(): void
    {
        // Now and then with large answers and a client that takes its time, so that they do not fit into the connection.
        $isLarge = mt_rand(0, 5) === 0;
        $requests = array_map(fn(): array => $this->request(!$isLarge), range(1, mt_rand(2, $isLarge ? 20 : 8)));
        $i = mt_rand(0, 5);
        $this->send($i, implode('', array_column($requests, 1)));
        usleep($isLarge ? mt_rand(0, 300_000) : 0);
        $this->answers($i, $requests, 'one of ' . count($requests) . ' on a connection');
    }

    /** Several connections that all wait, also for each other when they want the same. */
    private function severalAtOnce(?Closure $request = null): void
    {
        $requests = [];
        for ($i = $this->isStrict ? mt_rand(2, 3) : mt_rand(3, 40); $i > 0; $i--) {
            // Two at once about the same row could come in any order.
            $requests[$i] = $request === null ? $this->request(false, true) : $request();
            $this->send($i, $requests[$i][1]);
        }
        foreach ($requests as $i => $request) {
            $this->answers($i, [$request], count($requests) . ' connections at once');
        }
    }

    private function slowly(): void
    {
        $connection = $this->connect(mt_rand(0, 1));
        $request = $this->request(true);
        foreach (str_split($request[1], max(1, intdiv(strlen($request[1]), mt_rand(2, 15)))) as $piece) {
            fwrite($connection, $piece);
            usleep(mt_rand(0, 3_000));
        }
        $this->check($request, self::response($connection), 'in pieces');
        fclose($connection);
    }

    /** A file, by the handler or from the folder: all of it at once, or slowly, or only a part. */
    private function download(): void
    {
        // The largest one costs the most, and comes less often.
        $name = array_rand($this->large);
        if ($this->large[$name][0] > 5_000_000 && mt_rand(0, 2) > 0) {
            $name = array_rand($this->large);
        }
        [$size, $hash] = $this->large[$name];
        $how = ['all', 'all', 'all', 'slowly', 'slowly', 'hung up'][mt_rand(0, 5)];
        $connection = $this->connect(mt_rand(0, 1));
        $target = (mt_rand(0, 1) ? '/files/' : '/static/large/') . $name;
        fwrite($connection, "GET {$target} HTTP/1.1\r\nHost: x\r\n" . (mt_rand(0, 1) ? "Connection: close\r\n" : '') . "\r\n");
        $line = @fgets($connection);
        $length = -1;
        while (($header = @fgets($connection)) !== false && $header !== "\r\n") {
            if (str_starts_with($header, 'Content-Length: ')) {
                $length = (int) substr($header, 16);
            }
        }
        $end = $how === 'hung up' ? mt_rand(0, $size) : $size;
        $context = hash_init('xxh128');
        for ($at = 0; $at < $end && ($part = @fread($connection, min(65_536, $end - $at))) !== false && $part !== ''; $at += strlen($part)) {
            hash_update($context, $part);
            if ($how === 'slowly' && mt_rand(0, 7) === 0) {
                usleep(mt_rand(0, 10_000));
            }
        }
        if ($how === 'hung up' && mt_rand(0, 1)) {
            socket_set_option(@socket_import_stream($connection), SOL_SOCKET, SO_LINGER, ['l_onoff' => 1, 'l_linger' => 0]);
        }
        fclose($connection);
        $this->counts["download {$how}"] = ($this->counts["download {$how}"] ?? 0) + 1;
        $isRight = $line === "HTTP/1.1 200 OK\r\n" && $length === $size && $at === $end;
        if (!$isRight || ($how !== 'hung up' && hash_final($context) !== $hash)) {
            $this->wrong[] = "download {$target}, {$how}: " . json_encode([$line, $length, $at]) . " of {$size}" . ($isRight ? ', with other bytes' : '');
        }
    }

    /** An answer that ends in the middle by a mistake: for HTTP/1.1 without its last chunk, and for HTTP/1.0 with an error of the connection. */
    private function brokenOff(): void
    {
        $count = mt_rand(1, 4) * 100;
        $connection = $this->connect(mt_rand(0, 1));
        fwrite($connection, self::get("/lines?count={$count}&how=mistake&name={$this->name()}"));
        $right = implode('', array_map(static fn(int $i): string => "line {$i}\n", range(0, intdiv($count, 2) - 1)));
        $this->check(['broken off', "/lines of {$count}", static fn(array $r): bool => $r[0] === 200 && $r[2] === "{$right} and no end"], self::response($connection), 'by a mistake');
        fclose($connection);
    }

    /** What is asked here changes nothing that is known, as nobody can say whether it was still done. */
    private function hangUp(): void
    {
        $connection = $this->connect(mt_rand(0, 1));
        [$a, $b] = [mt_rand(1, 5), mt_rand(6, 10)];
        $form = $this->form(false)[1];
        $bytes = match (mt_rand(0, 13)) {
            10 => self::get('/lines?count=' . mt_rand(1, 60_000)),
            11 => self::get('/passed?' . ['large', 'lines', 'slow', 'late', 'cut'][mt_rand(0, 4)]),
            12 => substr($form, 0, mt_rand(0, 1) ? mt_rand(1, strlen($form)) : max(1, strlen($form) - mt_rand(1, 60))),
            13 => substr(self::post('/echo', random_bytes(mt_rand(100_000, 1_000_000))), 0, mt_rand(100, 300_000)),
            0 => substr($this->order()[1], 0, mt_rand(1, 150)),
            1 => self::get('/big?' . mt_rand(0, 40_000)) . self::get('/'),
            2 => self::get('/sleep?20'),
            3 => self::get("/rows?from={$this->nextRow}") . substr($this->order()[1], 0, 90),
            4 => self::post('/move', json_encode(['from' => $a, 'to' => $b, 'amount' => 1, 'how' => 'commit'])),
            5 => self::post('/move', json_encode(['from' => $b, 'to' => $a, 'amount' => 1, 'how' => 'leave'])),
            6 => str_repeat(self::get('/sleep?3') . self::get('/mistake'), 5),
            7 => self::get('/together?n=' . mt_rand(0, 99)) . self::get('/lanes?count=30&limit=4'),
            8 => self::get('/services?kinds=slow,say,late'),
            9 => self::get('/attempt?kind=' . ['place', 'piece', 'fail'][mt_rand(0, 2)] . "&name={$this->name()}"),
        };
        stream_set_read_buffer($connection, 0);
        fwrite($connection, $bytes);
        usleep([0, 500, 5_000][mt_rand(0, 2)]);
        if (mt_rand(0, 1) === 0) {
            stream_set_blocking($connection, false);
            fread($connection, 500);
        }
        if (mt_rand(0, 1) === 0) {
            // Not a friendly end, but a reset.
            socket_set_option(socket_import_stream($connection), SOL_SOCKET, SO_LINGER, ['l_onoff' => 1, 'l_linger' => 0]);
        }
        fclose($connection);
        $this->counts['hung up'] = ($this->counts['hung up'] ?? 0) + 1;
    }

    private function nonsense(): void
    {
        [$status, $bytes] = [
            [400, "GET / HTTP/1.1\r\n\r\n"],
            [400, "GET / HTTP/1.1\r\nHost: x\r\nContent-Length: x\r\n\r\n"],
            [400, "nonsense\r\n\r\n"],
            [400, "\x16\x03\x01\x02\x00\x01\x00\x01\xfc\x03\x03"],
            [400, "GET /\xff HTTP/1.1\r\nHost: x\r\n\r\n"],
            [413, "POST /echo HTTP/1.1\r\nHost: x\r\nContent-Length: 99999999\r\n\r\n"],
            [431, "GET / HTTP/1.1\r\nHost: x\r\nA: " . str_repeat('a', 70_000) . "\r\n\r\n"],
            [501, "POST /echo HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: gzip, chunked\r\n\r\n0\r\n\r\n"],
            [400, "POST /echo HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\nContent-Length: 5\r\n\r\n0\r\n\r\n"],
            [400, "POST /echo HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabcd\r\n0\r\n\r\n"],
            [413, "POST /echo HTTP/1.1\r\nHost: x\r\nTransfer-Encoding: chunked\r\n\r\n300001\r\n"],
            [505, "GET / HTTP/3.0\r\nHost: x\r\n\r\n"],
        ][mt_rand(0, 11)];
        $connection = $this->connect($server = mt_rand(0, 1));
        // After something right, now and then, which still gets its answer.
        $request = mt_rand(0, 1) ? $this->request(true) : null;
        $from = microtime(true);
        $sent = self::write($connection, ($request[1] ?? '') . $bytes);
        $response = $request === null ? null : self::response($connection);
        $between = microtime(true);
        $isRight = $request === null || $this->check($request, $response, 'before nonsense');
        // A version that goes does not look at what comes after an answer that says so.
        if (!$isRight) {
            $this->explain($connection, $server, $from, $sent);
        } elseif ($server !== self::REPLACED || ($response[1]['connection'] ?? '') !== 'close') {
            $isRefused = $this->check(['nonsense', $bytes, static fn(array $response): bool => $response[0] === $status && ($response[1]['connection'] ?? '') === 'close'], self::response($connection), 'refused' . ($server === self::REPLACED ? ', of the replaced server' : ', of the steady server'));
            if (!$isRefused) {
                $this->explain($connection, $server, $from, $sent, $request === null ? 'nothing' : sprintf('%s, answered after %.1f ms: %s', substr(json_encode($request[1], JSON_INVALID_UTF8_SUBSTITUTE), 0, 300), ($between - $from) * 1000, json_encode([$response[0], $response[1]])));
            } elseif (self::line($connection) !== false) {
                $this->wrong[] = "something comes after a refusal of {$status}";
            }
        }
        fclose($connection);
    }

    private static function get(string $target, string $more = '', string $method = 'GET'): string
    {
        return "{$method} {$target} HTTP/1.1\r\nHost: x\r\nX-Id: " . self::next() . "\r\n{$more}\r\n";
    }

    private static function post(string $target, string $body, string $more = ''): string
    {
        if (mt_rand(0, 3) === 0) {
            // The same in chunks of any size.
            $text = "POST {$target} HTTP/1.1\r\nHost: x\r\nX-Id: " . self::next() . "\r\n{$more}Transfer-Encoding: chunked\r\n\r\n";
            for ($at = 0; $at < strlen($body); $at += strlen($part)) {
                $part = substr($body, $at, mt_rand(1, [5, 300, 100_000][mt_rand(0, 2)] + intdiv(strlen($body), 50)));
                $text .= dechex(strlen($part)) . (mt_rand(0, 9) === 0 ? ';a=b' : '') . "\r\n{$part}\r\n";
            }
            return $text . "0\r\n" . (mt_rand(0, 9) === 0 ? "X-After: 1\r\n" : '') . "\r\n";
        }

        return "POST {$target} HTTP/1.1\r\nHost: x\r\nX-Id: " . self::next() . "\r\n{$more}Content-Length: " . strlen($body) . "\r\n\r\n{$body}";
    }

    /** Each request has a number of its own, by which the server that is replaced says that it has begun it. */
    private static function next(): string
    {
        static $next = 0;

        return getmypid() . '-' . ++$next;
    }

    private static function text(int $most = 6): string
    {
        $text = '';
        for ($i = mt_rand(0, $most); $i > 0; $i--) {
            $text .= ['crab', 'Milk ', "\u{e9}", "\u{1F980}", '"', '\\', "\n", "\t", '{', '}', "'", ' ', '0', 'a long piece of text that needs a block of its own', "\x01", '/'][mt_rand(0, 15)];
        }

        return $text;
    }

    private static function json(mixed $value): string
    {
        // Sometimes with everything escaped, and with blanks.
        return json_encode($value, JSON_THROW_ON_ERROR | (mt_rand(0, 1) ? JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES : 0) | (mt_rand(0, 3) === 0 ? JSON_PRETTY_PRINT : 0));
    }

    private function name(): string
    {
        return $this->number . '-' . ++$this->nextName;
    }

    /** What waits, goes wrong on purpose, or is done later. @return array{string, string, array{int, string}|Closure} */
    private function newer(): array
    {
        return match (true) {
            ($n = mt_rand(0, 99)) < 18 => $this->together(),
            $n < 34 => $this->lanes(),
            $n < 44 => $this->services(),
            $n < 64 => $this->attempt(),
            $n < 68 => $this->counted(),
            $n < 74 => $this->passed(),
            $n < 80 => $this->lines(),
            $n < 88 => $this->transfer(),
            default => $this->job(),
        };
    }

    private function together(): array
    {
        $n = mt_rand(0, 200);
        $how = ['', '', '', 'mistake', 'leave', 'pass'][mt_rand(0, 5)];
        $isPicky = $n % 3 === 0;
        $page = json_encode(['twice' => 2 * $n, 'text' => str_repeat("text {$n}", $n % 50), 'picky' => $isPicky ? "picky about {$n}" : 'fine with ' . 2 * $n, 'below' => ($n % 5) * ($n % 5 - 1)]);

        return ["together: {$how}", self::get("/together?n={$n}&how={$how}"), match (true) {
            // A failure of a piece that nobody has waited for is a mistake too.
            $how === 'mistake', $how === 'leave' && $isPicky => [500, "Something went wrong here.\n"],
            $how === 'leave' => [409, "{\"problem\":\"left {$n}\"}"],
            $how === 'pass' && $isPicky => [422, "{\"problem\":\"picky about {$n}\"}"],
            default => [200, $page],
        }];
    }

    private function lanes(): array
    {
        [$count, $limit, $bad, $how] = [mt_rand(0, 40), mt_rand(1, $this->isStrict ? 3 : 12), mt_rand(0, 160), ['fail', 'mistake'][mt_rand(0, 1)]];

        return ['lanes', self::get("/lanes?count={$count}&limit={$limit}&bad={$bad}&how={$how}"), match (true) {
            $bad >= $count => [200, (string) intdiv(($count - 1) * $count * (2 * $count - 1), 6)],
            $how === 'fail' => [422, "{\"problem\":\"piece {$bad}\"}"],
            default => [500, "Something went wrong here.\n"],
        }];
    }

    private function services(): array
    {
        $answers = ['say' => '200 4', 'slow' => '200 6', 'broken' => '503 6', 'large' => '200 200000', 'late' => 'Time'];
        $kinds = [];
        for ($i = mt_rand(1, 4); $i > 0; $i--) {
            $kinds[] = mt_rand(0, 40) === 0 ? 'late' : ['say', 'slow', 'broken', 'large'][mt_rand(0, 3)];
        }
        $before = @file_get_contents("{$this->folder}/service-state");

        return ['services', self::get('/services?kinds=' . implode(',', $kinds)), function (array $r) use ($kinds, $answers, $before): bool {
            $all = json_decode($r[2], true);
            if ($r[0] !== 200 || !is_array($all) || count($all) !== count($kinds)) {
                return false;
            }
            // The same before and after means that it was there, or was not there, all of the time.
            $isUp = str_ends_with((string) $before, 'up') && @file_get_contents("{$this->folder}/service-state") === $before;
            foreach ($kinds as $i => $kind) {
                if ($all[$i] !== $answers[$kind] && ($isUp || !in_array($all[$i], ['Connection', 'Answer', 'Time'], true))) {
                    return false;
                }
            }
            return true;
        }];
    }

    /** An answer of the other service that is passed on, or read by the server piece by piece. */
    private function passed(): array
    {
        $kind = ['say', 'slow', 'broken', 'large', 'lines', 'cut'][mt_rand(0, 5)];
        $right = ['say' => 'said', 'slow' => 'slowly', 'broken' => 'broken', 'large' => str_repeat('x', 200_000), 'lines' => implode('', array_map(static fn(int $i): string => "line {$i}\n", range(0, 999)))];
        $before = @file_get_contents("{$this->folder}/service-state");
        $isUp = fn(): bool => str_ends_with((string) $before, 'up') && @file_get_contents("{$this->folder}/service-state") === $before;
        // One that breaks off would take the connection with it, and with that all other answers.
        $how = $kind === 'cut' ? ['', 'file'][mt_rand(0, 1)] : ['pass', 'pass', 'pass', '', 'file', 'first', 'mistake'][mt_rand(0, 6)];
        if ($how === 'pass' && in_array($kind, ['large', 'lines'], true)) {
            $how = '';
        }
        if ($how === 'pass') {
            return ['passed on', self::get("/passed?{$kind}"), static fn(array $r): bool => [$r[0], $r[2]] === [$kind === 'broken' ? 503 : 200, $right[$kind]] || (!$isUp() && $r[0] === 502)];
        }
        $status = $kind === 'broken' ? 503 : 200;
        $expected = match (true) {
            $how === 'mistake' => "Something went wrong here.\n",
            $how === 'first' => "{$status} first",
            $kind === 'cut' => 'Answer',
            default => "{$status} " . strlen($right[$kind]),
        };

        return ["fetched: {$how}", self::get("/fetched?kind={$kind}&how={$how}"), static fn(array $r): bool => $r[2] === $expected || (!$isUp() && $r[0] === 200 && in_array($r[2], ['Connection', 'Answer', 'Time'], true))];
    }

    private function lines(): array
    {
        $count = mt_rand(0, 9) === 0 ? mt_rand(0, 20_000) : mt_rand(0, 300);

        return ['lines', self::get("/lines?count={$count}"), static fn(array $r): bool => $r[0] === 200 && ($r[1]['is-whole'] ?? '') === 'yes' && $r[2] === ($count === 0 ? '' : implode('', array_map(static fn(int $i): string => "line {$i}\n", range(0, $count - 1))))];
    }

    private function attempt(): array
    {
        $right = [
            'right' => 'done: first', 'fail' => 'failed: first', 'division' => 'mistake: Division by zero.', 'piece' => 'mistake: Division by zero.', 'memory' => 'mistake: There is not enough memory.',
            'place' => 'mistake: There is no place 2 in this list, whose `len` is 1.', 'taken' => 'mistake: There is no place 2 in this list, whose `len` is 1.',
            'sql' => 'mistake: MySQL: Table ', 'exit' => 'mistake: `program.exit` ',
        ];
        $kind = array_rand($right);

        return ["attempt: {$kind}", self::get("/attempt?kind={$kind}&name={$this->name()}"), static fn(array $r): bool => $r[0] === 200 && (in_array($kind, ['sql', 'exit'], true) ? str_starts_with($r[2], $right[$kind]) : $r[2] === $right[$kind])];
    }

    private function counted(): array
    {
        $name = 'c' . mt_rand(1, 5);
        if (mt_rand(0, 2) === 0) {
            return ['no count', self::get("/count?name={$name}&how=mistake"), [200, 'Division by zero.']];
        }
        $this->counted[$name] = ($this->counted[$name] ?? 0) + 1;

        return ['count', self::get("/count?name={$name}"), [200, 'counted']];
    }

    /** @return array{int, int, int} From, to and how much, between a few that all want at once. */
    private static function between(): array
    {
        $from = mt_rand(1, 6);

        return [$from, ($from + mt_rand(0, 4)) % 6 + 1, mt_rand(1, 50)];
    }

    private function add(int $from, int $to, int $amount): void
    {
        $this->shared[$from] = ($this->shared[$from] ?? 0) - $amount;
        $this->shared[$to] = ($this->shared[$to] ?? 0) + $amount;
    }

    private function transfer(): array
    {
        [$from, $to, $amount] = self::between();
        $how = ['', '', '', '', 'fail', 'mistake'][mt_rand(0, 5)];
        if ($how === '') {
            $this->add($from, $to, $amount);
        }

        return ["transfer: {$how}", self::post('/transfer', json_encode(['from' => $from, 'to' => $to, 'amount' => $amount, 'how' => $how])), match ($how) {
            'fail' => [409, '{"problem":"not wanted"}'],
            'mistake' => [500, "Something went wrong here.\n"],
            default => function (array $r) use ($amount): bool {
                if ($r[0] !== 200 || preg_match('/^moved (\d+), begun (\d+)$/D', $r[2], $found) !== 1 || (int) $found[1] !== $amount || $found[2] === '0') {
                    return false;
                }
                $this->deadlocks += (int) $found[2] - 1;
                return true;
            },
        }];
    }

    private function job(): array
    {
        [$from, $to, $amount] = self::between();
        $kind = ['whole', 'leased'][mt_rand(0, 1)];
        if ($kind === 'whole') {
            $this->add($from, $to, $amount);
        }
        $id = $this->number * 1_000_000_000 + ++$this->jobs;

        return ["job: {$kind}", self::post('/jobs', json_encode(['id' => $id, 'kind' => $kind, 'from' => $from, 'to' => $to, 'amount' => $amount])), [202, (string) $id]];
    }

    /**
     * @param bool $isSmall Only with a small answer.
     * @param bool $isAtOnce Together with others on other connections, so in any order.
     * @return array{string, string, array{int, string}|Closure}
     */
    private function request(bool $isSmall = false, bool $isAtOnce = false): array
    {
        // With junk in it, freed memory is never given back to Linux, and all of it would be too much.
        $isSmall = $isSmall || $this->isStrict;
        if (mt_rand(0, 9) < 4) {
            return $this->newer();
        }
        $n = mt_rand(0, 99);
        // One password in about 10 seconds, as each takes 0.4 seconds.
        if ($n === 0 && mt_rand(0, 25) === 0) {
            $password = 'p' . mt_rand();
            return ['hash', self::get("/hash?{$password}"), static fn(array $r): bool => $r[0] === 200 && password_verify($password, $r[2])];
        }
        if (!$isSmall && $n < 3) {
            $lines = mt_rand(1, 25) === 1 ? 60_000 : mt_rand(0, 3_000);
            $right = '';
            for ($i = 0; $i < $lines; $i++) {
                $right .= "line {$i} of a long answer\n";
            }
            return ['big', self::get("/big?{$lines}"), [200, $right]];
        }

        return match (true) {
            $n < 8 => ['hello', self::get('/'), [200, 'Hello']],
            $n < 20 => $this->order(),
            $n < 23 => $this->form($isSmall),
            $n < 25 => $this->static(),
            $n < 27 => $this->numbers(),
            $n < 28 => $this->blob($isSmall),
            $n < 32 => $this->echo($isSmall),
            $n < 36 => $this->values(),
            $n < 40 => $this->cookie(),
            $n < 62 => $isAtOnce ? $this->rowsAtOnce() : $this->row(),
            $n < 74 => $isAtOnce ? $this->sharedMove() : $this->move(),
            $n < 75 => ['patient', self::get('/patient'), [200, 'patient']],
            $n < 78 => ['sleep', self::get('/sleep?' . mt_rand(0, 15)), [200, '0']],
            $n < 83 => $this->file(),
            $n < 88 => $this->churn(),
            $n < 91 => ['mistake', self::get('/mistake'), [500, "Something went wrong here.\n"]],
            $n < 94 => ['time', self::get('/time?at=' . gmdate('Y-m-d\TH:i:s', $at = mt_rand(0, 4_000_000_000)) . '%2B01:00'), [200, gmdate('Y-m-d\TH:i:s\Z', $at - 3600)]],
            $n < 97 => ['sign', self::get('/sign?' . ($text = str_repeat('x', mt_rand(0, 200)))), [200, hash_hmac('sha256', $text, 'key')]],
            default => ['not there', self::get('/nothing/' . $n), [404, "{\"problem\":\"there is no /nothing/{$n}\"}"]],
        };
    }

    private function order(): array
    {
        $order = ['customer' => self::text(), 'items' => []];
        if (mt_rand(0, 1)) {
            $order['note'] = mt_rand(0, 1) ? self::text() : null;
        }
        $bill = ['customer' => strtoupper($order['customer']), 'note' => $order['note'] ?? null, 'total' => 0, 'lines' => [], 'byTag' => [], 'tagNames' => [], 'bySize' => [], 'most' => null, 'extra' => []];
        $most = null;
        for ($i = 0, $many = mt_rand(0, 9); $i < $many; $i++) {
            $item = ['name' => self::text(), 'price' => mt_rand(-5, 1_000_000)];
            if (mt_rand(0, 1)) {
                $item['count'] = mt_rand(0, 60) === 0 ? 0 : mt_rand(1, 9);
            }
            if (mt_rand(0, 1)) {
                $item['size'] = ['small', 'middle', 'large'][mt_rand(0, 2)];
            }
            for ($j = mt_rand(0, 3); $j > 0; $j--) {
                $item['tags'][] = 'Tag' . mt_rand(0, 5);
            }
            $order['items'][] = $item;
            $count = $item['count'] ?? 1;
            $all = $item['price'] * $count;
            if ($count < 1) {
                return ['bill', self::post('/bill', self::json($order)), [422, json_encode(['problem' => "{$item['name']} has the count 0"], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]];
            }
            $line = ['name' => trim($item['name'], " \t\n\r\x0b\x0c"), 'total' => $all, 'note' => $count > 1 ? "{$count} of {$item['price']}" : null];
            $bill['total'] += $all;
            foreach ($item['tags'] ?? [] as $tag) {
                $bill['byTag'][strtolower($tag)] = ($bill['byTag'][strtolower($tag)] ?? 0) + $all;
            }
            $bill['bySize'][$item['size'] ?? 'middle'][] = "{$i}:{$item['name']}";
            if ($most === null || $all > $most['total']) {
                $most = $line;
            }
            $bill['lines'][] = $line;
        }
        for ($i = mt_rand(0, 3); $i > 0; $i--) {
            $order['extra']['e' . mt_rand(0, 9)] = mt_rand();
        }
        $bill['extra'] = $order['extra'] ?? [];
        $bill['tagNames'] = array_keys($bill['byTag']);
        sort($bill['tagNames'], SORT_STRING);
        $bill['most'] = $most['name'] ?? null;
        if (mt_rand(0, 30) === 0) {
            unset($order['customer']);
            return ['bill', self::post('/bill', self::json($order)), [422, '{"problem":"customer is missing"}']];
        }

        return ['bill', self::post('/bill', self::json($order)), static fn(array $r): bool => $r[0] === 200 && json_decode($r[2], true) === $bill];
    }

    private function echo(bool $isSmall): array
    {
        $body = mt_rand(0, 1) ? self::bytes(20_000) : str_repeat(self::text() . 'x', mt_rand(1, mt_rand(0, 40) === 0 && !$isSmall ? 5_000 : 60));

        return ['echo', self::post('/echo', $body), static fn(array $r): bool => $r[0] === 200 && $r[2] === $body && $r[1]['x-length'] === (string) strlen($body)];
    }

    /** Any bytes, which is what a picture is. */
    private static function bytes(int $most): string
    {
        return random_bytes(mt_rand(1, $most)) . ["\r\n--B", "\0", '', "\r\n"][mt_rand(0, 3)];
    }

    /** A form as a browser sends it, with files. */
    private function form(bool $isSmall): array
    {
        $body = '';
        $fields = $files = [];
        for ($i = mt_rand(0, 6); $i > 0; $i--) {
            $name = 'f' . mt_rand(0, 9);
            if (mt_rand(0, 1)) {
                $value = self::text();
                $fields[$name] = $value;
                $body .= "--B\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
                continue;
            }
            $large = !$isSmall && mt_rand(0, 9) === 0;
            // The end of a file could look like the start of the next part.
            $bytes = str_replace("\r\n--B", "\r\n--C", self::bytes($large ? 1_000_000 : 3_000));
            $files[] = ['name' => $name, 'file' => "{$name}.png", 'type' => 'image/png', 'length' => strlen($bytes), 'hash' => hash('sha256', $bytes)];
            $body .= "--B\r\nContent-Disposition: form-data; name=\"{$name}\"; filename=\"C:\\old\\{$name}.png\"\r\nContent-Type: image/png\r\n\r\n{$bytes}\r\n";
        }
        $right = ['fields' => $fields, 'files' => $files, 'same' => true];

        return ['form', self::post('/form', "{$body}--B--\r\n", "Content-Type: multipart/form-data; boundary=B\r\n"), static fn(array $r): bool => $r[0] === 200 && json_decode($r[2], true) == $right];
    }

    private function static(): array
    {
        [$name, $type] = [['a.css', 'text/css; charset=utf-8'], ['pictures/b.png', 'image/png'], ['', 'text/html; charset=utf-8'], ['pictures/%C3%A9%20x.bin', 'application/octet-stream']][mt_rand(0, 3)];
        $right = (string) file_get_contents("{$this->folder}/public/static/" . ($name === '' ? 'index.html' : rawurldecode($name)));
        $changed = gmdate('D, d M Y H:i:s', filemtime("{$this->folder}/public/static/a.css")) . ' GMT';

        return match (mt_rand(0, 4)) {
            0 => ['no file', self::get('/static/' . ['nothing', '.hidden', '../server', '%2e%2e/server', 'a.css/', 'pictures', 'out'][mt_rand(0, 6)]), [404, 'no file']],
            1 => ['file as before', self::get('/static/a.css', "If-Modified-Since: {$changed}\r\n"), static fn(array $r): bool => $r[0] === 304 && $r[1]['last-modified'] === $changed && !isset($r[1]['content-length'])],
            default => ['static file', self::get("/static/{$name}"), static fn(array $r): bool => $r[0] === 200 && $r[2] === $right && $r[1]['content-type'] === $type],
        };
    }

    private function numbers(): array
    {
        $values = [];
        for ($i = mt_rand(0, 20); $i > 0; $i--) {
            $values[] = [mt_rand(-1_000_000, 1_000_000) / 100, (float) mt_rand(-9, 9), mt_rand() / 7e9, mt_rand(1, 9) * 1e20][mt_rand(0, 60) === 0 ? 3 : mt_rand(0, 2)];
        }
        [$by, $places] = [(float) mt_rand(1, 40) / 4, mt_rand(0, 6)];
        // From the left, one after the other.
        $sum = 0.0;
        foreach ($values as $value) {
            $sum += $value;
        }
        if (abs(round($sum)) >= 9e18) {
            return $this->numbers();
        }
        $sorted = $values;
        sort($sorted);
        $right = [
            'sum' => $sum, 'least' => $sorted[0] ?? null, 'most' => end($sorted) === false ? null : end($sorted), 'sorted' => $sorted,
            // Without a zero that is below zero.
            'shares' => array_map(static fn(float $value): string => preg_replace('/^-(0(?:\.0+)?)$/', '$1', number_format($value / $by, $places, '.', '')), $values), 'whole' => (int) round($sum),
        ];

        return ['numbers', self::post('/numbers', json_encode(['values' => $values, 'by' => $by, 'places' => $places])), static fn(array $r): bool => $r[0] === 200 && json_decode($r[2], true) == $right];
    }

    /** Any bytes, through the database. */
    private function blob(bool $isSmall): array
    {
        $body = self::bytes(!$isSmall && mt_rand(0, 9) === 0 ? 2_000_000 : 5_000);
        $id = $this->number * 1_000_000_000 + ++$this->nextBlob;

        return ['blob', self::post("/blob?id={$id}", $body), [200, $body]];
    }

    private function values(): array
    {
        $values = [];
        for ($i = mt_rand(0, 8); $i > 0; $i--) {
            $values['k' . mt_rand(0, 12) . self::text(1)] = self::text();
        }

        return ['values', self::get('/values?' . http_build_query($values)), static fn(array $r): bool => $r[0] === 200 && json_decode($r[2], true) === $values];
    }

    private function cookie(): array
    {
        // Any text, as the server sends it: what a cookie cannot have is encoded.
        $text = trim(self::text() . 'x' . (mt_rand(0, 1) ? '; Domain=evil' : ''));
        $value = rawurlencode($text);
        if (mt_rand(0, 4) === 0) {
            return ['cookie', self::get('/cookie?name=other', "Cookie: session={$value}\r\n"), [401, '{"problem":"no other"}']];
        }

        return ['cookie', self::get('/cookie', "Accept: */*\r\ncookie: a=b; session={$value}; c=d\r\n"), static fn(array $r): bool => $r[0] === 204 && preg_match('/^session=([^;, ]*); Max-Age=60; Path=/', $r[1]['set-cookie'] ?? '', $sent) === 1 && rawurldecode($sent[1]) === $text . '!'];
    }

    private static function shown(int $id, array $row): array
    {
        return ['id' => $id] + $row;
    }

    /** Makes, reads, changes and deletes rows that only this client has. */
    private function row(): array
    {
        $ids = array_keys($this->rows);
        $id = $ids === [] ? 0 : $ids[array_rand($ids)];
        $kind = count($ids) > 300 ? 9 : mt_rand(0, 9);
        if ($ids === [] || $kind < 3) {
            if ($kind === 0 && $ids !== []) {
                return ['row that is there', self::post('/rows', self::json(['id' => $id, 'title' => 'x', 'size' => 'small', 'amount' => 0])), [409, 'there already']];
            }
            $id = ++$this->nextRow;
            $this->rows[$id] = $row = ['title' => self::text(), 'note' => mt_rand(0, 1) ? self::text() : null, 'size' => ['small', 'middle', 'large'][mt_rand(0, 2)], 'tags' => array_map(static fn(): string => self::text(2), array_fill(0, mt_rand(0, 3), 0)), 'amount' => mt_rand(-1000, PHP_INT_MAX - 1_000_000)];
            return ['row made', self::post('/rows', self::json(self::shown($id, $row))), [201, '1']];
        }
        if ($kind < 6) {
            $right = self::shown($id, $this->rows[$id]);
            return ['row read', self::get("/row?id={$id}"), static fn(array $r): bool => $r[0] === 200 && json_decode($r[2], true) === $right];
        }
        if ($kind === 6) {
            $right = [];
            foreach ($this->rows as $other => $row) {
                if ($other >= $id && $other <= $id + 9) {
                    $right[] = self::shown($other, $row);
                }
            }
            return ['rows read', self::get("/rows?from={$id}"), static fn(array $r): bool => $r[0] === 200 && json_decode($r[2], true) === $right];
        }
        if ($kind < 9) {
            $row = &$this->rows[$id];
            $row['note'] = mt_rand(0, 2) === 0 ? null : self::text();
            $row['tags'][] = $row['title'];
            $row['amount']++;
            $right = self::shown($id, $row);
            return ['row changed', self::get("/row?id={$id}" . ($row['note'] === null ? '' : '&note=' . urlencode($row['note'])), '', 'PATCH'), static fn(array $r): bool => $r[0] === 200 && json_decode($r[2], true) === $right];
        }
        unset($this->rows[$id]);

        return ['row deleted', self::get("/row?id={$id}", '', 'DELETE'), [200, '1']];
    }

    private function rowsAtOnce(): array
    {
        $id = mt_rand(1, 1_000);

        return ['no row', self::get("/row?id={$id}"), [404, "{\"problem\":\"no row {$id}\"}"]];
    }

    /** Between two accounts of this client, so that every amount is known. */
    private function move(): array
    {
        $ids = array_rand($this->accounts, 2);
        shuffle($ids);
        [$from, $to] = $ids;
        $amount = mt_rand(1, 700);
        $how = ['commit', 'commit', 'commit', 'rollback', 'leave', 'mistake'][mt_rand(0, 5)];
        $right = match (true) {
            $this->accounts[$from] < $amount => [409, "{\"problem\":\"only {$this->accounts[$from]}\"}"],
            $how === 'rollback' => [200, 'rolled back'],
            $how === 'leave' => [200, 'left'],
            $how === 'mistake' => [500, "Something went wrong here.\n"],
            default => null,
        };
        if ($right === null) {
            $this->accounts[$from] -= $amount;
            $this->accounts[$to] += $amount;
            $right = [200, json_encode(['from' => $this->accounts[$from], 'to' => $this->accounts[$to]])];
        }

        return ["move: {$how}", self::post('/move', json_encode(['from' => $from, 'to' => $to, 'amount' => $amount, 'how' => $how])), $right];
    }

    /** Between accounts that all use at the same time. The sum of all has to stay. */
    private function sharedMove(): array
    {
        [$from, $to] = array_rand(array_flip(range(1, 10)), 2);
        if (mt_rand(0, 1)) {
            [$from, $to] = [$to, $from];
        }
        $how = ['commit', 'commit', 'rollback', 'leave', 'mistake'][mt_rand(0, 4)];

        return ['shared move', self::post('/move', json_encode(['from' => $from, 'to' => $to, 'amount' => mt_rand(1, 50), 'how' => $how])), static fn(array $r): bool => $r[0] === 409 || match ($how) {
            'commit' => $r[0] === 200 && isset(json_decode($r[2], true)['from']),
            'mistake' => $r[0] === 500,
            default => $r === [200, $r[1], $how === 'leave' ? 'left' : 'rolled back'],
        }];
    }

    private function file(): array
    {
        $name = 'f' . bin2hex(random_bytes(6));
        $text = mt_rand(0, 1) ? self::bytes(5_000) : str_repeat(self::text(), mt_rand(1, 50));

        return ['file', self::post("/file?{$name}", $text), [200, "true false {$text}\n" . strlen($text)]];
    }

    private function churn(): array
    {
        $rounds = mt_rand(0, 2_000);
        $kept = [];
        $sum = 0;
        for ($i = 0; $i < $rounds; $i++) {
            $kept['k' . $i % 37][] = "value {$i}";
            if ($i % 5 === 0 && isset($kept['k' . $i % 23])) {
                $sum += count($kept['k' . $i % 23]);
                unset($kept['k' . $i % 23]);
            }
            if ($i % 11 === 0) {
                $kept['k' . $i % 7] = $kept['k' . $i % 13] ?? ['new'];
            }
            if ($i % 3 === 0 && isset($kept['k' . $i % 19])) {
                $sum += strlen(array_pop($kept['k' . $i % 19]) ?? '');
            }
        }
        foreach ($kept as $name => $values) {
            $sum += strlen($name) * count($values);
        }

        return ['churn', self::get("/churn?{$rounds}"), [200, count($kept) . " {$sum}"]];
    }
}

/** The programs that the soak has started, and what they have started: only these it looks at, tells something and kills. */
final class Programs
{
    /** Each request or piece at once has 512 MB of addresses, which stay for the next one. So they say nothing, and what is above a multiple of that does. */
    private const int TASK = 512 * 1024;

    /** @var array<string, resource> */
    private array $running = [];

    /** @var array<int, string> Every process there ever was, by its number, with the moment when it began, as numbers come again. */
    private array $known = [];

    /** @param list<string> $command */
    public function start(string $name, array $command, ?string $log): int
    {
        $files = [0 => ['file', '/dev/null', 'r']] + ($log === null ? [] : [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']]);
        $this->running[$name] = proc_open($command, $files, $pipes) ?: throw new RuntimeException("cannot start {$name}");
        $id = $this->id($name);
        $this->known[$id] = self::began($id);

        return $id;
    }

    public function id(string $name): int
    {
        return proc_get_status($this->running[$name])['pid'];
    }

    /** Null while it runs, and then its status, or less than 0 for the signal that ended it. */
    public function status(string $name): ?int
    {
        // PHP tells the status only once before 8.3, and always since then.
        $now = proc_get_status($this->running[$name]);

        return match (true) {
            $now['running'] => null,
            $now['signaled'] => -$now['termsig'],
            default => $now['exitcode'],
        };
    }

    public function tell(string $name, int $signal): void
    {
        if ($this->status($name) === null) {
            proc_terminate($this->running[$name], $signal);
        }
    }

    public function wait(string $name, float $seconds): ?int
    {
        $until = microtime(true) + $seconds;
        while (($status = $this->status($name)) === null && microtime(true) < $until) {
            usleep(10_000);
        }

        return $status;
    }

    public function forget(string $name): void
    {
        unset($this->running[$name]);
    }

    /** Of a program and all below it, the one that was started first. @return list<int> */
    public function family(string $name): array
    {
        return $this->status($name) === null ? $this->below($this->id($name)) : [];
    }

    /** @return list<int> */
    private function below(int $id): array
    {
        $this->known[$id] = self::began($id);
        $all = [$id];
        foreach (self::children($id) as $child) {
            array_push($all, ...$this->below($child));
        }

        return $all;
    }

    /** @return list<int> */
    public static function children(int $id): array
    {
        return array_map(intval(...), array_values(array_filter(explode(' ', trim((string) @file_get_contents("/proc/{$id}/task/{$id}/children"))))));
    }

    private static function began(int $id): string
    {
        $line = (string) @file_get_contents("/proc/{$id}/stat");

        return explode(' ', substr($line, (int) strrpos($line, ')') + 2))[19] ?? '';
    }

    /** KB of memory of all that run now. What several share counts once. */
    public function memory(): int
    {
        $sum = 0;
        foreach ([getmypid(), ...array_merge(...array_map($this->family(...), array_keys($this->running)))] as $id) {
            preg_match_all('/^(?:Pss|SwapPss):\s+(\d+)/m', (string) @file_get_contents("/proc/{$id}/smaps_rollup"), $found);
            $sum += array_sum($found[1]);
        }

        return $sum;
    }

    /** Those that are still there. @return list<int> */
    public function left(): array
    {
        return array_values(array_filter(array_keys($this->known), fn(int $id): bool => $this->known[$id] !== '' && self::began($id) === $this->known[$id] && !str_contains((string) @file_get_contents("/proc/{$id}/stat"), ') Z ')));
    }

    /** Whatever happened: nothing goes on without the soak. */
    public function stopAll(): void
    {
        foreach (array_keys($this->running) as $name) {
            $this->family($name);
            $this->tell($name, SIGTERM);
        }
        for ($try = 0; $try < 100 && $this->left() !== []; $try++) {
            usleep(20_000);
            array_map(proc_get_status(...), $this->running);
        }
        foreach ($this->left() as $id) {
            posix_kill($id, SIGKILL);
        }
    }

    /** What a process uses: KB of memory and of addresses, connections to the database, and other open files. */
    public static function look(int $id, int $databasePort): ?array
    {
        $status = (string) @file_get_contents("/proc/{$id}/status");
        if (preg_match('/VmSize:\s+(\d+).*VmRSS:\s+(\d+)/s', $status, $found) !== 1) {
            return null;
        }
        // With what Linux has written to the disk meanwhile, or a busy machine would hide a climb.
        preg_match('/VmSwap:\s+(\d+)/', $status, $swapped);
        // PHP gives the connection of the soak to all that it starts, which says nothing about them.
        $files = array_diff(self::files($id), preg_grep('/^socket:/', self::files((int) getmypid())));
        $toDatabase = [];
        foreach (file('/proc/net/tcp') ?: [] as $line) {
            $parts = preg_split('/\s+/', trim($line));
            if (str_ends_with($parts[2] ?? '', sprintf(':%04X', $databasePort))) {
                $toDatabase["socket:[{$parts[9]}]"] = true;
            }
        }
        $others = array_values(array_filter($files, static fn(string $file): bool => !isset($toDatabase[$file])));

        // What all workers of a server share is no memory of one of them, and has a limit of its own.
        preg_match('/RssShmem:\s+(\d+)/', $status, $shared);

        return ['KB' => (int) $found[2] - (int) ($shared[1] ?? 0) + (int) ($swapped[1] ?? 0), 'KB of shared' => (int) ($shared[1] ?? 0), 'KB of addresses' => (int) $found[1] % self::TASK, 'tasks' => intdiv((int) $found[1], self::TASK), 'files' => count($others), 'connections' => count($files) - count($others), 'names' => $others];
    }

    /** @return list<string> */
    private static function files(int $id): array
    {
        return array_values(array_filter(array_map(static fn(string $file): string => (string) @readlink($file), glob("/proc/{$id}/fd/*") ?: []), static fn(string $name): bool => $name !== ''));
    }

    /** Microseconds of a processor that it has used. */
    public static function worked(int $id): float
    {
        return (int) @file_get_contents("/proc/{$id}/schedstat") / 1_000;
    }
}

/** A log that a program writes for hours. What was read goes back to Linux, as `/dev/shm` is memory. */
final class Log
{
    public int $answers = 0;

    /** @var array<string, int> All other lines, and how often each came. */
    public array $lines = [];

    /** @var array<string, true> The requests that a server has begun since the last pause. */
    public array $begun = [];

    private int $at = 0;

    private int $given = 0;

    public function __construct(public readonly string $path)
    {
        touch($path);
    }

    public function read(): void
    {
        $file = fopen($this->path, 'r');
        fseek($file, $this->at);
        while (($line = fgets($file)) !== false && str_ends_with($line, "\n")) {
            $this->at += strlen($line);
            $line = rtrim($line, "\n");
            if (preg_match('~^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ (?:[A-Z]+ /[^ ]*|- -) [1-5]\d\d \d+ \d+\.\d\d$~', $line) === 1) {
                $this->answers++;
            } elseif (str_starts_with($line, 'begun ')) {
                $this->begun[substr($line, 6)] = true;
            } elseif (count($this->lines) < 1_000 || isset($this->lines[$line])) {
                $this->lines[$line] = ($this->lines[$line] ?? 0) + 1;
            }
        }
        fclose($file);
        if ($this->at - $this->given > 4 * 1_048_576) {
            $whole = $this->at - $this->at % 4096;
            exec('fallocate --punch-hole --offset 0 --length ' . $whole . ' ' . escapeshellarg($this->path));
            $this->given = $this->at;
        }
    }
}

if (($argv[1] ?? '') === 'client') {
    [, , $number, $seed, $steady, $replaced, $directory, $strict] = $argv;
    mt_srand((int) $seed * 100 + (int) $number);
    $client = new Client((int) $number, [$steady, $replaced], $directory, $strict === 'strict');
    try {
        $client->run();
    } catch (Throwable $error) {
        $client->wrong[] = "client {$number} stopped: {$error->getMessage()} at line {$error->getLine()}";
        $client->tell('wrong');
    }
    exit;
}

// In a process of its own, as the compiler needs much memory, and only for a moment.
if (($argv[1] ?? '') === 'build') {
    [, , $source, $file, $version, $isStrict] = $argv;
    $program = (new Compiler(str_replace('const version = "one"', "const version = \"{$version}\"", (string) file_get_contents($source)), basename($source), $isStrict === 'strict' ? 2 : 0))->compile();
    if (is_array($program)) {
        exit(basename($source) . ":{$program[0]->position->line}: {$program[0]->getMessage()}\n");
    }
    file_put_contents($file, $program);
    chmod($file, 0o700);
    exit;
}

const SERVICE = <<<'PEP'
    fn handle(request: http.Request): http.Response {
        match request.path {
            "/say" -> http.text("said")
            "/slow" -> {
                time.sleep(0.03)
                http.text("slowly")
            }
            "/late" -> {
                time.sleep(1.5)
                http.text("too late")
            }
            "/large" -> http.text("x".repeat(200000))
            "/lines" -> http.stream([], fn(send) { for i in 0..1000 { send("line {i}\n") } })
            // It breaks off in the middle, by a mistake.
            "/cut" -> http.stream([], fn(send) { for i in 0..1000 { send("line {i}{[1][i / 500]}\n") } })
            _ -> http.Response { status: 503, body: "broken" }
        }
    }
    http.serve(program.args()[0], handle)?
    PEP;

/** What the servers, their versions that still finish something, and the workers can have at once. */
const CONNECTIONS = 110;

$url = getenv('PEP_TEST_MYSQL') ?: exit("Say which database with PEP_TEST_MYSQL.\n");
$seconds = (int) ($argv[1] ?? 60);
$seed = (int) ($argv[2] ?? random_int(1, 1_000_000));
$clients = min(2, max(1, (int) ($argv[3] ?? 2)));
$isStrict = ($argv[4] ?? '') === 'strict';
if ($isStrict) {
    $clients = 1;
}
mt_srand($seed);
echo "seed {$seed}, {$seconds} seconds, {$clients} clients", $isStrict ? ', strict' : '', "\n";

$at = parse_url($url);
$database = trim($at['path'], '/');
$databasePort = $at['port'] ?? 3306;
$pdo = new PDO("mysql:host={$at['host']};port={$databasePort};dbname={$database};charset=utf8mb4", $at['user'], urldecode($at['pass'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$tables = 'pep_soak_rows, pep_soak_accounts, pep_soak_blobs, pep_soak_shared, pep_soak_jobs, pep_soak_done';
$pdo->exec("drop table if exists {$tables}");
$pdo->exec('create table pep_soak_rows (id bigint primary key, title text not null, note text, size varchar(10) not null, tags json not null, amount bigint not null) character set utf8mb4');
$pdo->exec('create table pep_soak_accounts (id int primary key, amount bigint not null)');
$pdo->exec('create table pep_soak_blobs (id bigint primary key, data longblob not null)');
$pdo->exec('create table pep_soak_shared (id int primary key, amount bigint not null)');
$pdo->exec("create table pep_soak_jobs (id bigint primary key, kind varchar(10) not null, source int not null, target int not null, amount int not null, note text not null, due bigint not null default 0, worker varchar(20) not null default '', key (due))");
$pdo->exec('create table pep_soak_done (id bigint primary key, times int not null)');
$accounts = array_merge(range(1, 10), ...array_map(static fn(int $number): array => range($number * 1_000 + 1, $number * 1_000 + 20), range(1, $clients)));
$pdo->exec('insert into pep_soak_accounts values ' . implode(', ', array_map(static fn(int $id): string => "({$id}, 1000)", $accounts)));
$pdo->exec('insert into pep_soak_shared values ' . implode(', ', array_map(static fn(int $id): string => "({$id}, 1000)", range(1, 7))));

$directory = '/dev/shm/peptest-soak-' . bin2hex(random_bytes(6));
$others = $pdo->query('select @@max_connections - count(*) from information_schema.processlist')->fetchColumn();
if ($others < CONNECTIONS) {
    exit("Only {$others} more connections to this MySQL are free, and the soak needs up to " . CONNECTIONS . ". Others have the rest: see `show processlist`.\n");
}
$programs = new Programs();
register_shutdown_function(static function () use ($directory, $programs, $pdo, $tables): void {
    $programs->stopAll();
    exec('rm -rf ' . escapeshellarg($directory));
    $pdo->exec("drop table if exists {$tables}");
});
pcntl_async_signals(true);
foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
    pcntl_signal($signal, static function () use ($signal): never {
        echo "stopped by a signal\n";
        exit(128 + $signal);
    });
}
foreach (['files', 'bodies', 'counts', 'jobs', 'public/static/pictures', 'public/static/large'] as $folder) {
    mkdir("{$directory}/{$folder}", 0o700, true);
}
foreach (['a.css' => 'a { color: red }', 'pictures/b.png' => random_bytes(70_000), 'index.html' => '<h1>Hello</h1>', "pictures/\u{e9} x.bin" => random_bytes(3_000), '.hidden' => 'no', 'pictures/large.bin' => ''] as $name => $content) {
    file_put_contents("{$directory}/public/static/{$name}", $content);
}
foreach (range(1, 5) as $i) {
    file_put_contents("{$directory}/counts/c{$i}", '0');
}
symlink('../../server', "{$directory}/public/static/out");
// Around the 64 KB from which on a file is sent on its own, and up to some tens of MB.
$large = [];
foreach ([0, 5, 60_000, 65_536, 65_537, 700_000, 3_000_000, 30_000_000] as $size) {
    $file = "{$directory}/public/static/large/{$size}.bin";
    for ($left = $size, touch($file); $left > 0; $left -= 1_000_000) {
        file_put_contents($file, random_bytes(min($left, 1_000_000)), FILE_APPEND);
    }
    $large["{$size}.bin"] = [$size, hash_file('xxh128', $file)];
}
file_put_contents("{$directory}/large.json", json_encode($large));

file_put_contents("{$directory}/service.pep", SERVICE);
$strict = $isStrict ? 'strict' : '';
foreach ([[__DIR__ . '/soak.pep', 'server', 'one'], [__DIR__ . '/soak.pep', 'server-one', 'one'], [__DIR__ . '/soak.pep', 'server-two', 'two'], [__DIR__ . '/soak-worker.pep', 'worker', ''], ["{$directory}/service.pep", 'service', '']] as [$source, $name, $version]) {
    $said = [];
    exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, __FILE__, 'build', $source, "{$directory}/{$name}", $version, $strict])), $said);
    if ($said !== []) {
        exit(implode("\n", $said) . "\n");
    }
}
copy("{$directory}/server", "{$directory}/changing");
chmod("{$directory}/changing", 0o700);

$ports = [];
while (count($ports) < 3) {
    $ports[free_port()] = true;
}
[$steady, $replaced, $service] = array_map(static fn(int $port): string => "127.0.0.1:{$port}", array_keys($ports));
$logs = [];
foreach (['steady', 'replaced', 'workers', 'service'] as $name) {
    $logs[$name] = new Log("{$directory}/{$name}.log");
}
/** What one request to a server gives, or null without an answer. */
$ask = static function (string $address, string $target, float $limit = 20): ?string {
    $socket = @stream_socket_client("tcp://{$address}", $code, $message, 5);
    if ($socket === false) {
        return null;
    }
    fwrite($socket, "GET {$target} HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
    stream_set_timeout($socket, (int) $limit);
    $all = (string) @stream_get_contents($socket);
    fclose($socket);

    return str_starts_with($all, 'HTTP/1.1 200 ') ? substr($all, strpos($all, "\r\n\r\n") + 4) : null;
};
/** @param Closure(): bool $isThere */
$wait = static function (Closure $isThere, float $seconds): bool {
    for ($until = microtime(true) + $seconds; !($is = $isThere()) && microtime(true) < $until;) {
        usleep(20_000);
    }

    return $is;
};
$startService = static function (int $time) use ($programs, $directory, $service, $logs, $ask, $wait): void {
    $programs->start('service', ["{$directory}/service", $service], $logs['service']->path);
    if (!$wait(static fn(): bool => $ask($service, '/say') === 'said', 10)) {
        throw new RuntimeException('the second server does not start');
    }
    file_put_contents("{$directory}/service.new", "{$time} up");
    rename("{$directory}/service.new", "{$directory}/service-state");
};
$startWorker = static function (string $name) use ($programs, $directory, $url, $service, $logs): void {
    $programs->start("worker {$name}", ["{$directory}/worker", $name, $url, "{$directory}/jobs", $service], $logs['workers']->path);
};
$startService(0);
foreach (['steady' => [$steady, 'server'], 'replaced' => [$replaced, 'changing']] as $name => [$address, $file]) {
    $programs->start($name, ["{$directory}/{$file}", $address, $url, "{$directory}/files", $service, ...($name === 'replaced' ? ['says'] : [])], $logs[$name]->path);
    if (!$wait(static fn(): bool => $ask($address, '/version') === 'one', 10)) {
        exit("The server did not start:\n" . file_get_contents($logs[$name]->path));
    }
}
$startWorker('steady');
$startWorker('changed-0');
// It takes connections while the last workers are still being made.
do {
    $workers = Programs::children($programs->id('steady'));
    usleep(300_000);
} while ($workers !== Programs::children($programs->id('steady')));
for ($i = 1; $i <= $clients; $i++) {
    $programs->start("client {$i}", [PHP_BINARY, __FILE__, 'client', (string) $i, (string) $seed, $steady, $replaced, $directory, $strict], null);
}

$wrong = [];
$start = microtime(true);
$passed = static fn(): float => microtime(true) - $start;
$say = static function (string $problem) use (&$wrong, $passed): void {
    $wrong[] = sprintf('after %d s: %s', $passed(), $problem);
};
$versions = $restarted = $killed = $orphans = $downs = 0;
$version = 'one';
$changed = 'changed-0';
/** @var array<string, float> Workers that were told to stop, and when. */
$stopping = [];
$most = $mostConnections = 0;
$pauses = 0;
$requests = 0;
$costs = [];
/** @var array<string, array<string, int>> What the steady ones used in the first pause. */
$first = [];

/** Whether all that was told to stop has done so in the right way. */
$checkStopped = static function () use (&$stopping, $programs, $say, $pdo, $logs, $directory): void {
    foreach ($stopping as $name => $since) {
        $status = $programs->status("worker {$name}");
        if ($status === null) {
            if (microtime(true) - $since > 15) {
                $say("worker {$name} does not stop within 15 seconds");
                unset($stopping[$name]);
            }
            continue;
        }
        unset($stopping[$name]);
        $programs->forget("worker {$name}");
        array_map(unlink(...), glob("{$directory}/jobs/{$name}-*") ?: []);
        $logs['workers']->read();
        if ($status !== 0 || !isset($logs['workers']->lines["{$name} says bye"])) {
            $say("worker {$name} was told to stop, and ended with status {$status} in the middle");
        }
        // It has finished what it began, or somebody else would have to do that once more.
        $left = $pdo->query("select group_concat(id) from pep_soak_jobs where worker = '{$name}'")->fetchColumn();
        if ($left !== null) {
            $say("worker {$name} was told to stop, and left these jobs unfinished: {$left}");
        }
    }
};
/** Puts the other version in the place of the one that runs. */
$replace = static function () use (&$version, &$versions, $directory, $programs, $ask, $wait, $replaced, $say): void {
    $version = $version === 'one' ? 'two' : 'one';
    copy("{$directory}/server-{$version}", "{$directory}/changing.new");
    chmod("{$directory}/changing.new", 0o700);
    rename("{$directory}/changing.new", "{$directory}/changing");
    $programs->tell('replaced', SIGUSR2);
    $versions++;
    if (!$wait(static fn(): bool => $ask($replaced, '/version') === $version, 10)) {
        $say("version {$versions} does not take over within 10 seconds");
    }
};
/** Whether every worker of a server can still use all of its connections to the database at once, and all memory of a piece. */
$probe = static function (string $address, array $workers) use ($ask, $say, $isStrict): void {
    $found = [];
    for ($try = 0; $try < 60 && array_diff($workers, array_keys($found)) !== []; $try++) {
        [$id, $count, $memory] = explode(' ', $ask($address, $isStrict ? '/probe' : '/probe?full') ?? '0 0 -', 3);
        $found[(int) $id] = true;
        if ([$count, $memory] !== ['10', 'full']) {
            $say("process {$id} can use {$count} of its 10 connections to the database at once, and of the memory for a piece: {$memory}");
            return;
        }
    }
    if (array_diff($workers, array_keys($found)) !== []) {
        $say('these workers do not answer: ' . implode(' ', array_diff($workers, array_keys($found))));
    }
};
/** What may be in a log. */
$isWanted = static fn(string $line): bool => preg_match('~^(Listening on http://127\.0\.0\.1:\d+|(steady|changed-\d+) says bye|)$~', $line) === 1
    || preg_match('/^(?:soak|service)\.pep:\d+:\d+  (There is no place -?\d+ in this list, whose `len` is \d+\.|This work has failed, and nobody has waited for it: .*|The answer that is passed on here broke off: .*)$/', $line) === 1
    || ($isStrict && preg_match('/^0 \d+$/', $line) === 1);

/**
 * Microseconds of a processor that the steady server needs for an answer, always to the same requests, as what the clients ask is by chance.
 *
 * The workers wait for the database again and again, and a processor that has nothing to do in between is up to six times slower. So on each one
 * that this may use a loop runs meanwhile, which gives way to all others. It counts the fastest of some rounds, after one that does not count.
 */
$costOf = static function () use ($programs, $say, $steady, $workers): float {
    $requests = implode('', array_map(static fn(string $target): string => "GET {$target} HTTP/1.1\r\nHost: x\r\n\r\n", ['/', '/churn?500', '/big?1000', '/together?n=7', '/sleep?0']));
    preg_match('/^Cpus_allowed_list:\s+(\S+)$/m', (string) file_get_contents('/proc/self/status'), $found);
    $loops = [];
    foreach (explode(',', $found[1]) as $part) {
        [$from, $to] = [...explode('-', $part), $part];
        foreach (range((int) $from, (int) $to) as $processor) {
            // It ends by itself, whatever happens to the soak.
            $programs->start($loops[] = "loop {$processor}", ['taskset', '-c', (string) $processor, 'nice', '-n', '19', PHP_BINARY, '-n', '-r', 'for ($until = time() + 60; time() < $until;) { }'], null);
        }
    }
    usleep(200_000);
    $costs = [];
    for ($round = 0; $round < 6; $round++) {
        $before = array_sum(array_map(Programs::worked(...), $workers));
        $answers = 0;
        // On some connections, so that both workers have some.
        for ($i = 0; $i < 10; $i++) {
            $socket = stream_socket_client("tcp://{$steady}");
            stream_set_timeout($socket, 20);
            fwrite($socket, str_repeat($requests, 10));
            stream_socket_shutdown($socket, STREAM_SHUT_WR);
            $answers += substr_count((string) stream_get_contents($socket), "HTTP/1.1 200 OK\r\n");
        }
        if ($answers !== 500) {
            $say("the steady server has answered {$answers} of 500 requests that came on 10 connections");
        }
        $costs[] = (array_sum(array_map(Programs::worked(...), $workers)) - $before) / 500;
    }
    foreach ($loops as $loop) {
        $programs->tell($loop, SIGKILL);
        $programs->wait($loop, 5);
        $programs->forget($loop);
    }

    return min(array_slice($costs, 1));
};
/** All is quiet: is everything as it should be? */
$pause = static function (bool $isLast) use (
    &$wrong, &$first, &$pauses, &$requests, &$costs, &$stopping, &$most, &$mostConnections, &$changed, &$versions, &$restarted, &$killed, &$orphans, &$downs, &$state,
    $programs, $directory, $clients, $wait, $say, $pdo, $probe, $steady, $replaced, $workers, $costOf, $logs, $isWanted, $isStrict, $passed, $databasePort, $accounts, $checkStopped,
): void {
    $number = $isLast ? 'over' : (string) ++$pauses;
    file_put_contents("{$directory}/pause.new", $number);
    rename("{$directory}/pause.new", "{$directory}/pause");
    $all = [];
    $isThere = $wait(static function () use (&$all, $clients, $directory, $number): bool {
        for ($i = 1; $i <= $clients; $i++) {
            $all[$i] = unserialize((string) @file_get_contents("{$directory}/client-{$i}")) ?: ['when' => ''];
        }
        return array_filter($all, static fn(array $one): bool => !in_array($one['when'], [$number, 'wrong'], true)) === [];
    }, 120);
    if (!$isThere) {
        $say('the clients do not come to an end: something hangs');
        return;
    }
    foreach ($all as $one) {
        foreach ($one['wrong'] as $problem) {
            $say($problem);
        }
    }
    if ($wrong !== []) {
        return;
    }
    $wait(static function () use (&$stopping, $checkStopped): bool {
        $checkStopped();
        return $stopping === [];
    }, 20);
    if (!$wait(static fn(): bool => (int) $pdo->query('select count(*) from pep_soak_jobs')->fetchColumn() === 0, 60)) {
        $say('the workers do not finish: ' . json_encode($pdo->query('select id, kind, due, worker from pep_soak_jobs limit 3')->fetchAll(PDO::FETCH_ASSOC)) . ' and maybe more are left after 60 seconds');
    }

    // Each worker opens and uses all of its connections, so from now on all have as many.
    $probe($steady, $workers);
    $family = $programs->family('replaced');
    if (!$wait(static function () use ($programs, &$family, $versions): bool {
        $family = $programs->family('replaced');
        return count($family) === ($versions === 0 ? 1 : 2) + count($programs->family('steady')) - 1;
    }, 40)) {
        $say('old versions of the replaced server are still there: ' . count($family) . ' processes');
    }
    $probe($replaced, array_slice($family, $versions === 0 ? 1 : 2));
    foreach (['steady', $changed] as $name) {
        file_put_contents("{$directory}/jobs/probe.new", $isStrict ? '' : 'full');
        rename("{$directory}/jobs/probe.new", "{$directory}/jobs/probe-{$name}");
        $answer = "{$directory}/jobs/probe-{$name}.answer";
        if (!$wait(static fn(): bool => file_exists($answer), 20)) {
            $say("worker {$name} does not look for work any more");
            continue;
        }
        if (($found = file_get_contents($answer)) !== '10 full') {
            $say("worker {$name} can use this many of its 10 connections to the database at once, and of the memory for a piece: {$found}");
        }
        unlink($answer);
    }
    $costs[] = $cost = $costOf();
    // What nobody has used for three seconds goes back to Linux.
    sleep(6);

    // The tables, and the files.
    $rows = $amounts = $shared = $counted = $counts = [];
    $slowest = 0.0;
    $jobs = $deadlocks = 0;
    foreach ($all as $i => $one) {
        $rows += $one['rows'];
        $amounts += $one['accounts'];
        $slowest = max($slowest, $one['slowest']);
        $jobs += $one['jobs'];
        $deadlocks += $one['deadlocks'];
        foreach (['shared', 'counted', 'counts'] as $what) {
            foreach ($one[$what] as $name => $count) {
                ${$what}[$name] = (${$what}[$name] ?? 0) + $count;
            }
        }
        $done = (int) $pdo->query("select count(*) from pep_soak_done where id between {$i}000000001 and {$i}999999999")->fetchColumn();
        if ($done !== $one['jobs']) {
            $say("client {$i} has sent {$one['jobs']} jobs, and {$done} were done");
        }
    }
    if ($deadlocks === 0) {
        $say('there was no deadlock, so nothing is known about them');
    }
    $twice = (int) $pdo->query('select count(*) from pep_soak_done where times > 1')->fetchColumn();
    $found = [];
    foreach ($pdo->query('select * from pep_soak_rows order by id') as $row) {
        $found[$row['id']] = ['title' => $row['title'], 'note' => $row['note'], 'size' => $row['size'], 'tags' => json_decode($row['tags'], true), 'amount' => $row['amount']];
    }
    ksort($rows);
    if ($found !== $rows) {
        $say('the rows in the database are not those that the clients made: ' . count($found) . ' and ' . count($rows));
    }
    $inTable = $pdo->query('select id, amount from pep_soak_accounts order by id')->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($amounts as $id => $amount) {
        if ($inTable[$id] !== $amount) {
            $say("account {$id} has {$inTable[$id]}, and should have {$amount}");
        }
    }
    if (array_sum($inTable) !== 1_000 * count($accounts)) {
        $say('the sum of all accounts is ' . array_sum($inTable) . ', and was ' . 1_000 * count($accounts));
    }
    foreach ($pdo->query('select id, amount from pep_soak_shared order by id')->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $amount) {
        if ($amount !== 1_000 + ($shared[$id] ?? 0)) {
            $say("the shared account {$id} has {$amount}, and should have " . 1_000 + ($shared[$id] ?? 0));
        }
    }
    foreach ($counted as $name => $count) {
        if ((int) ($has = @file_get_contents("{$directory}/counts/{$name}")) !== $count) {
            $say("the file {$name} says {$has}, and the clients have counted {$count}");
        }
    }
    if ((int) $pdo->query('select count(*) from pep_soak_blobs')->fetchColumn() !== 0) {
        $say('blobs were left behind');
    }
    if (($left = array_diff(scandir("{$directory}/bodies"), ['.', '..'])) !== []) {
        $say('bodies of requests are left: ' . implode(' ', $left));
    }
    if (($left = glob("{$directory}/files/*")) !== []) {
        $say(count($left) . ' files were left behind: ' . implode(' ', array_map(basename(...), array_slice($left, 0, 5))));
    }
    // Those that look for work begin one again and again, and none of them is old.
    $inTransaction = $pdo->query("select count(*) from information_schema.innodb_trx join information_schema.processlist on id = trx_mysql_thread_id where db = database() and id <> connection_id() and trx_started < now() - interval 3 second")->fetchColumn();
    if ((int) $inTransaction !== 0) {
        $say("{$inTransaction} transactions are still open");
    }

    // The processes.
    $shown = [];
    if ($workers !== Programs::children($programs->id('steady'))) {
        $say('workers of the steady server were replaced: ' . implode(' ', $workers) . ' and now ' . implode(' ', Programs::children($programs->id('steady'))));
    }
    $looked = ['server' => $programs->id('steady'), 'its worker 1' => $workers[0] ?? 0, 'its worker 2' => $workers[1] ?? 0, 'worker' => $programs->id('worker steady'), 'replaced server' => $programs->id('replaced')];
    foreach (array_slice($family, 1) as $i => $id) {
        $looked["newest version {$i}"] = $id;
    }
    $looked["worker {$changed}"] = $programs->id("worker {$changed}");
    foreach (array_filter($looked) as $name => $id) {
        $isSteady = !str_starts_with($name, 'newest') && !str_starts_with($name, 'worker changed');
        $before = $isSteady ? $first[$name] ?? null : null;
        $allowed = 0;
        // It looks once a second what it can give back. A page or two stay for each request or piece that there ever was at once.
        $wait(static function () use (&$now, &$allowed, $id, $databasePort, $before): bool {
            $now = Programs::look($id, $databasePort);
            $allowed = $before === null ? 700 + 4 * ($now['tasks'] ?? 0) : $before['KB'] + 400 + 8 * max(0, ($now['tasks'] ?? 0) - $before['tasks']);
            return $now === null || $now['KB'] <= $allowed;
        }, $isStrict ? 0 : 10);
        if ($now === null) {
            $say("{$name} is gone");
            continue;
        }
        $before = $first[$name] ??= $now;
        if ($isSteady) {
            $shown[] = sprintf('%s %d KB %+d, %d files %+d, %d connections %+d', $name, $now['KB'], $now['KB'] - $before['KB'], $now['files'], $now['files'] - $before['files'], $now['connections'], $now['connections'] - $before['connections']);
        }
        if (!$isStrict && $now['KB'] > $allowed) {
            $say("{$name} (process {$id}) keeps {$now['KB']} KB when all is quiet" . ($isSteady ? ", and had {$before['KB']} after the warm-up" : ''));
        }
        // The number of files of a new version is that of another new version, whatever it has done.
        if ($now['files'] > $before['files'] || $now['connections'] > max(10, $before['connections'])) {
            $say("{$name} (process {$id}) has {$now['files']} files and {$now['connections']} connections open when all is quiet, and had {$before['files']} and {$before['connections']} after the warm-up: " . implode(' ', array_diff($now['names'], $before['names'])));
        }
        // The keys of `shared` are over after a minute, and so is their memory, so this is what one busy minute needs.
        if ($now['KB of shared'] > 20_000) {
            $say("{$name} (process {$id}) has {$now['KB of shared']} KB of what the workers share");
        }
        $open = array_filter($now['names'], static fn(string $file): bool => str_starts_with($file, "{$directory}/") && !str_ends_with($file, '.log'));
        if ($open !== []) {
            $say("{$name} (process {$id}) has " . count($open) . ' files of its requests or jobs open when all is quiet: ' . implode(' ', array_slice($open, 0, 3)));
        }
        // A little is the stack, and with fewer connections there is less. Some tables are made when they are first needed, so this
        // counts from the second pause on, and not for those that are new.
        if ($pauses <= 2) {
            $first[$name]['KB of addresses'] = $now['KB of addresses'];
        }
        $more = $now['KB of addresses'] - $first[$name]['KB of addresses'];
        if ($isSteady && $now['connections'] === $before['connections'] && $more > 200) {
            $say("{$name} (process {$id}) has {$more} KB of addresses more than after the warm-up, which something has not given back");
        }
    }

    // The logs.
    $answers = 0;
    foreach ($logs as $log) {
        $log->read();
        $answers += $log->answers;
        foreach ($log->lines as $line => $times) {
            if (!$isWanted($line)) {
                $say("{$times} times in the log " . basename($log->path) . ': ' . substr($line, 0, 300));
            }
        }
        $log->lines = [];
    }
    foreach ($all as $one) {
        foreach ($one['again'] as $id) {
            if (isset($logs['replaced']->begun[$id])) {
                $say("a version that was replaced has begun the request {$id}, and closed the connection without an answer");
            }
        }
    }
    if ($logs['replaced']->begun === []) {
        $say('the replaced server does not say what it has begun');
    }
    $logs['replaced']->begun = [];
    $sum = array_sum($counts) - ($counts['asked again'] ?? 0);
    if ($answers < $sum - ($counts['hung up'] ?? 0) - ($counts['download hung up'] ?? 0)) {
        $say("{$sum} requests were asked, and the logs have only {$answers}");
    }
    printf("%5d s: %d requests (+%d), %d jobs done (%d of them twice), %d wrong; %s; one of the same answers takes %d us of a processor, the slowest small one %.1f ms; %d deadlocks, %d versions replaced, %d workers restarted and %d killed with %d jobs begun, the other service %d times away; %d MB and %d connections to the database at most\n",
        $passed(), $sum, $sum - $requests, $jobs, $twice, count($wrong), implode('; ', $shown), $cost, $slowest, $deadlocks, $versions, $restarted, $killed, $orphans, $downs, $most >> 10, $mostConnections);
    $requests = $sum;
    $state = $counts;
};

$state = [];
$every = $seconds < 600 ? 30 : 60;
$next = ['pause' => $every, 'replace' => 5.0, 'restart' => 4.0, 'service' => 7.0, 'memory' => 0.0, 'log' => 1.0];
$isDown = false;
while ($wrong === [] && $passed() < $seconds) {
    usleep(50_000);
    $now = $passed();
    foreach (range(1, $clients) as $i) {
        if ($programs->status("client {$i}") !== null) {
            // It says why, below.
            break 2;
        }
    }
    foreach (['steady', 'replaced', 'worker steady', "worker {$changed}"] as $name) {
        if (($status = $programs->status($name)) !== null) {
            $say("{$name} has ended by itself with status {$status}");
        }
    }
    if ($now >= $next['log']) {
        foreach ($logs as $log) {
            $log->read();
        }
        $next['log'] = $now + 1;
    }
    if ($now >= $next['memory']) {
        $files = (int) exec('du -sk ' . escapeshellarg($directory));
        $most = max($most, $memory = $programs->memory() + $files);
        if ($isStrict && $memory > 480 * 1024) {
            printf("%5d s: the memory with junk in it has come to %d MB, so a strict run ends here\n", $now, $memory >> 10);
            break;
        }
        if ($files > 200 * 1024 || $memory > 600 * 1024) {
            $say(sprintf('the soak stops itself, as it uses %d MB of memory, %d MB of them for files, and may have 600 and 200', $memory >> 10, $files >> 10));
        }
        $connections = (int) $pdo->query('select count(*) from information_schema.processlist where db = database() and id <> connection_id()')->fetchColumn();
        $mostConnections = max($mostConnections, $connections);
        $next['memory'] = $now + 3;
    }
    $checkStopped();
    if ($now >= $next['replace']) {
        $replace();
        $next['replace'] = $now + mt_rand(3_000, 15_000) / 1000;
    }
    if ($now >= $next['restart']) {
        // Mostly told to stop, and sometimes killed. The next one is there before the last has gone.
        if (mt_rand(0, 3) === 0) {
            // Best in the middle of a job, which another worker then has to take.
            $its = $pdo->prepare('select count(*) from pep_soak_jobs where worker = ?');
            $isBusy = static fn(): bool => $its->execute([$changed]) && (int) $its->fetchColumn() > 0;
            $wait($isBusy, 2);
            $programs->tell("worker {$changed}", SIGKILL);
            $programs->wait("worker {$changed}", 5);
            $programs->forget("worker {$changed}");
            $its->execute([$changed]);
            $orphans += (int) $its->fetchColumn();
            $killed++;
            array_map(unlink(...), glob("{$directory}/jobs/{$changed}-*") ?: []);
        } else {
            // Best while there is something to do.
            $wait(static fn(): bool => (int) $pdo->query('select count(*) from pep_soak_jobs')->fetchColumn() > 1, 1);
            $programs->tell("worker {$changed}", SIGTERM);
            $stopping[$changed] = microtime(true);
            $restarted++;
        }
        $changed = 'changed-' . ($restarted + $killed);
        $startWorker($changed);
        $next['restart'] = $now + mt_rand(2_000, 10_000) / 1000;
    }
    if ($now >= $next['service'] || ($isDown && $now >= $next['pause'])) {
        if ($isDown) {
            $programs->wait('service', 10);
            $startService(++$downs);
        } else {
            file_put_contents("{$directory}/service.new", 'down');
            rename("{$directory}/service.new", "{$directory}/service-state");
            $programs->tell('service', SIGTERM);
        }
        $isDown = !$isDown;
        $next['service'] = $now + ($isDown ? mt_rand(500, 2_500) : mt_rand(5_000, 20_000)) / 1000;
    }
    if (!$isDown && $now >= $next['pause'] && $now < $seconds - 10) {
        $pause(false);
        unlink("{$directory}/pause");
        // Nothing of this belongs to the first moments after it.
        $next = ['pause' => $passed() + $every] + array_map(static fn(float|int $at): float => $at + $passed() - $now, $next);
    }
}
if ($isDown) {
    $programs->wait('service', 10);
    $startService(++$downs);
}
if ($wrong === []) {
    $pause(true);
}
if ($wrong !== []) {
    // Others can take what the soak needs.
    foreach ($pdo->query('select db, count(*), @@max_connections from information_schema.processlist group by db', PDO::FETCH_NUM) as [$name, $count, $limit]) {
        echo "{$count} of {$limit} connections to MySQL are from ", $name === null ? 'nowhere' : "the database {$name}", "\n";
    }
    // What the programs say about it.
    foreach ($logs as $log) {
        $log->read();
        foreach ($log->lines as $line => $times) {
            if (!$isWanted($line)) {
                $say("{$times} times in the log " . basename($log->path) . ': ' . substr($line, 0, 300));
            }
        }
    }
}

// Does an answer take longer at the end than after the warm-up? Not less than 12 pauses can say that.
$part = intdiv(count($costs), 4);
if ($part >= 3) {
    $middle = static function (array $all): float {
        sort($all);
        return $all[intdiv(count($all), 2)];
    };
    [$early, $late] = [$middle(array_slice($costs, 1, $part)), $middle(array_slice($costs, -$part))];
    printf("one of the same answers took %d us of a processor after the warm-up, and %d at the end\n", $early, $late);
    if ($late > 1.5 * $early) {
        $say('the steady server has become slower');
    }
}

if ($wrong === [] && !$isStrict) {
    // After a peak a worker gives back what it does not need.
    $sockets = [];
    for ($i = 0; $i < 60; $i++) {
        $sockets[] = $socket = stream_socket_client("tcp://{$steady}");
        fwrite($socket, "GET /hold?40000 HTTP/1.1\r\nHost: x\r\n\r\n");
    }
    usleep(150_000);
    $kb = static fn(): array => array_map(static fn(int $worker): int => Programs::look($worker, $databasePort)['KB'] ?? 0, $workers);
    $peak = array_sum($kb());
    foreach ($sockets as $socket) {
        stream_set_timeout($socket, 20);
        if (!str_starts_with((string) fgets($socket), 'HTTP/1.1 200 ')) {
            $say('a request of the peak has no answer');
        }
    }
    $sockets = [];
    sleep(8);
    echo "after a peak of {$peak} KB in the workers of the steady server, and 8 quiet seconds: ", implode(' ', $kb()), " KB\n";
    if (max($kb()) > 2_000) {
        $say('a worker keeps ' . max($kb()) . ' KB after the peak');
    }
}
if ($wrong === []) {
    // All of them stop when they are told to.
    foreach (['steady', 'replaced', 'worker steady', "worker {$changed}", 'service'] as $name) {
        $programs->family($name);
        $programs->tell($name, SIGTERM);
    }
    foreach (['steady', 'replaced', 'worker steady', "worker {$changed}", 'service'] as $name) {
        if (($status = $programs->wait($name, 20)) !== 0) {
            $say("{$name} " . ($status === null ? 'does not stop' : "stopped with status {$status}"));
        }
    }
    if (!$wait(static fn(): bool => $programs->left() === [], 5)) {
        $say('these processes are still there: ' . implode(' ', $programs->left()));
    }
}
ksort($state);
echo implode(', ', array_map(static fn(string $what, int $count): string => "{$count} {$what}", array_keys($state), $state)), "\n";
foreach (array_slice($wrong, 0, 30) as $problem) {
    echo "FAILED {$problem}\n";
}
echo $wrong === [] ? 'nothing went wrong' : count($wrong) . ' things went wrong', " (seed {$seed})\n";
exit($wrong === [] ? 0 : 1);
