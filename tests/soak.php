<?php

declare(strict_types=1);

// A server that works for as long as you like, with clients that know every answer:
//
//     PEP_TEST_MYSQL='mysql://root:secret@127.0.0.1:13306/pep' php tests/soak.php [seconds] [seed] [clients] [strict]
//
// 60 seconds without an argument; it is made to run for hours. It makes and drops tables that start with
// pep_soak. The clients mix orders in JSON, rows and transactions, files, cookies and passwords; they keep
// connections, ask several things at once, send slowly, send nonsense, and hang up in the middle. Meanwhile
// it looks at the memory, the files and the connections to the database of every worker: after a warm-up
// they may not grow. At the end the tables have to say what the clients think they say. With `strict` freed
// memory is filled with junk and used again at once, which is slower and says nothing about memory.

use Pep\Compiler;

require __DIR__ . '/../src/autoload.php';
require __DIR__ . '/ports.php';
ini_set('memory_limit', '1G');

/** Asks for things and checks the answers. Each client has rows and accounts of its own, and some are shared. */
final class Client
{
    private const int ACCOUNTS = 20;

    /** @var array<string, int> How many of each kind. */
    public array $counts = [];

    /** @var array<int, array{title: string, note: ?string, size: string, tags: list<string>, amount: int}> */
    public array $rows = [];

    /** @var array<int, int> */
    public array $accounts = [];

    /** @var list<string> */
    public array $wrong = [];

    /** @var list<resource> */
    private array $connections = [];

    private int $nextRow;

    private int $nextBlob = 0;

    public function __construct(private readonly int $number, private readonly string $address, private readonly string $folder)
    {
        $this->nextRow = $number * 1_000_000_000;
        for ($i = 1; $i <= self::ACCOUNTS; $i++) {
            $this->accounts[$number * 1_000 + $i] = 1_000;
        }
    }

    public function run(float $seconds): void
    {
        $until = microtime(true) + $seconds;
        while (microtime(true) < $until && count($this->wrong) < 10) {
            match (mt_rand(0, 19)) {
                0 => $this->slowly(),
                1 => $this->hangUp(),
                2 => $this->nonsense(),
                3, 4, 5, 6 => $this->severalOnOne(),
                7, 8, 9, 10 => $this->severalAtOnce(),
                default => $this->oneByOne(),
            };
            if (mt_rand(0, 300) === 0) {
                // New connections go to any worker, so that all of them get something to do.
                array_map($this->forget(...), array_keys($this->connections));
            }
            // Some time for everyone else on this machine.
            usleep(mt_rand(0, 2_500));
        }
        foreach ($this->connections as $connection) {
            fclose($connection);
        }
    }

    /** @return resource */
    private function connect()
    {
        $connection = @stream_socket_client("tcp://{$this->address}", $code, $message, 10);
        if ($connection === false) {
            throw new RuntimeException("cannot connect: {$message}");
        }
        stream_set_timeout($connection, 25);

        return $connection;
    }

    /** @return resource One of a few that stay open. */
    private function kept(int $i)
    {
        return $this->connections[$i] ??= $this->connect();
    }

    private function forget(int $i): void
    {
        if (isset($this->connections[$i])) {
            fclose($this->connections[$i]);
            unset($this->connections[$i]);
        }
    }

    /** @return ?array{int, array<string, string>, string} */
    private static function response($connection): ?array
    {
        $line = fgets($connection);
        if ($line === false) {
            return null;
        }
        $headers = [];
        while (($header = fgets($connection)) !== false && $header !== "\r\n") {
            [$name, $value] = [...explode(': ', rtrim($header, "\r\n"), 2), ''];
            $headers[strtolower($name)] = $value;
        }
        $length = (int) ($headers['content-length'] ?? 0);

        return [str_starts_with($line, 'HTTP/1.1 ') ? (int) substr($line, 9, 3) : -1, $headers, $length > 0 ? (string) stream_get_contents($connection, $length) : ''];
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

    private function send(int $i, string $bytes): void
    {
        // A connection that did nothing for a minute was closed, and that is right.
        $connection = $this->kept($i);
        $read = [$connection];
        $none = null;
        if (@stream_select($read, $none, $none, 0) > 0) {
            $this->forget($i);
            $connection = $this->kept($i);
        }
        fwrite($connection, $bytes);
    }

    private function oneByOne(): void
    {
        $i = mt_rand(0, 5);
        $request = $this->request();
        $this->send($i, $request[1]);
        if (!$this->check($request, self::response($this->kept($i)), 'alone')) {
            $this->forget($i);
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
        foreach ($requests as $request) {
            if (!$this->check($request, self::response($this->kept($i)), 'one of ' . count($requests) . ' on a connection')) {
                $this->forget($i);
                return;
            }
        }
    }

    /** Several connections that all wait. */
    private function severalAtOnce(): void
    {
        $requests = [];
        for ($i = mt_rand(3, 25); $i > 0; $i--) {
            // Two at once about the same row could come in any order.
            $requests[$i] = $this->request(false, true);
            $this->send($i, $requests[$i][1]);
        }
        foreach ($requests as $i => $request) {
            if (!$this->check($request, self::response($this->kept($i)), count($requests) . ' connections at once')) {
                $this->forget($i);
            }
        }
    }

    private function slowly(): void
    {
        $connection = $this->connect();
        $request = $this->request(true);
        foreach (str_split($request[1], max(1, intdiv(strlen($request[1]), mt_rand(2, 15)))) as $piece) {
            fwrite($connection, $piece);
            usleep(mt_rand(0, 3_000));
        }
        $this->check($request, self::response($connection), 'in pieces');
        fclose($connection);
    }

    /** What is asked here changes nothing that is known, as nobody can say whether it was still done. */
    private function hangUp(): void
    {
        $connection = $this->connect();
        [$a, $b] = [mt_rand(1, 5), mt_rand(6, 10)];
        $bytes = match (mt_rand(0, 6)) {
            0 => substr($this->order()[1], 0, mt_rand(1, 150)),
            1 => self::get('/big?' . mt_rand(0, 40_000)) . self::get('/'),
            2 => self::get('/sleep?20'),
            3 => self::get("/rows?from={$this->nextRow}") . substr($this->order()[1], 0, 90),
            4 => self::post('/move', json_encode(['from' => $a, 'to' => $b, 'amount' => 1, 'how' => 'commit'])),
            5 => self::post('/move', json_encode(['from' => $b, 'to' => $a, 'amount' => 1, 'how' => 'leave'])),
            6 => str_repeat(self::get('/sleep?3') . self::get('/mistake'), 5),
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
        $connection = $this->connect();
        // After something right, now and then, which still gets its answer.
        $request = mt_rand(0, 1) ? $this->request(true) : null;
        fwrite($connection, ($request[1] ?? '') . $bytes);
        if ($request === null || $this->check($request, self::response($connection), 'before nonsense')) {
            $this->check(['nonsense', $bytes, static fn(array $response): bool => $response[0] === $status && ($response[1]['connection'] ?? '') === 'close'], self::response($connection), 'refused');
            if (fgets($connection) !== false) {
                $this->wrong[] = "something comes after a refusal of {$status}";
            }
        }
        fclose($connection);
    }

    private static function get(string $target, string $more = '', string $method = 'GET'): string
    {
        return "{$method} {$target} HTTP/1.1\r\nHost: x\r\n{$more}\r\n";
    }

    private static function post(string $target, string $body, string $more = ''): string
    {
        if (mt_rand(0, 3) === 0) {
            // The same in chunks of any size.
            $text = "POST {$target} HTTP/1.1\r\nHost: x\r\n{$more}Transfer-Encoding: chunked\r\n\r\n";
            for ($at = 0; $at < strlen($body); $at += strlen($part)) {
                $part = substr($body, $at, mt_rand(1, [5, 300, 100_000][mt_rand(0, 2)] + intdiv(strlen($body), 50)));
                $text .= dechex(strlen($part)) . (mt_rand(0, 9) === 0 ? ';a=b' : '') . "\r\n{$part}\r\n";
            }
            return $text . "0\r\n" . (mt_rand(0, 9) === 0 ? "X-After: 1\r\n" : '') . "\r\n";
        }

        return "POST {$target} HTTP/1.1\r\nHost: x\r\n{$more}Content-Length: " . strlen($body) . "\r\n\r\n{$body}";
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

    /**
     * @param bool $isSmall Only with a small answer.
     * @param bool $isAtOnce Together with others on other connections, so in any order.
     * @return array{string, string, array{int, string}|Closure}
     */
    private function request(bool $isSmall = false, bool $isAtOnce = false): array
    {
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

if (($argv[1] ?? '') === 'client') {
    [, , $number, $seed, $address, $seconds, $result] = $argv;
    mt_srand((int) $seed * 100 + (int) $number);
    $client = new Client((int) $number, $address, dirname($result));
    try {
        $client->run((float) $seconds);
    } catch (Throwable $error) {
        $client->wrong[] = "client {$number} stopped: {$error->getMessage()} at line {$error->getLine()}";
    }
    file_put_contents($result, serialize([$client->counts, $client->rows, $client->accounts, $client->wrong]));
    exit;
}

$url = getenv('PEP_TEST_MYSQL') ?: exit("Say which database with PEP_TEST_MYSQL.\n");
$seconds = (int) ($argv[1] ?? 60);
$seed = (int) ($argv[2] ?? random_int(1, 1_000_000));
$clients = (int) ($argv[3] ?? 2);
$isStrict = ($argv[4] ?? '') === 'strict';
echo "seed {$seed}, {$seconds} seconds, {$clients} clients", $isStrict ? ', strict' : '', "\n";
$at = parse_url($url);
$database = trim($at['path'], '/');
$pdo = new PDO("mysql:host={$at['host']};port={$at['port']};dbname={$database};charset=utf8mb4", $at['user'], urldecode($at['pass'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$pdo->exec('drop table if exists pep_soak_rows, pep_soak_accounts, pep_soak_blobs');
$pdo->exec('create table pep_soak_rows (id bigint primary key, title text not null, note text, size varchar(10) not null, tags json not null, amount bigint not null) character set utf8mb4');
$pdo->exec('create table pep_soak_accounts (id int primary key, amount bigint not null)');
$pdo->exec('create table pep_soak_blobs (id bigint primary key, data longblob not null)');
$accounts = array_merge(range(1, 10), ...array_map(static fn(int $number): array => range($number * 1_000 + 1, $number * 1_000 + 20), range(1, $clients)));
$pdo->exec('insert into pep_soak_accounts values ' . implode(', ', array_map(static fn(int $id): string => "({$id}, 1000)", $accounts)));

$directory = '/dev/shm/peptest-stability-soak-' . bin2hex(random_bytes(6));
mkdir("{$directory}/files", 0o700, true);
mkdir("{$directory}/public/static/pictures", 0o700, true);
foreach (['a.css' => 'a { color: red }', 'pictures/b.png' => random_bytes(70_000), 'index.html' => '<h1>Hello</h1>', "pictures/\u{e9} x.bin" => random_bytes(3_000), '.hidden' => 'no', 'pictures/large.bin' => ''] as $name => $content) {
    file_put_contents("{$directory}/public/static/{$name}", $content);
}
symlink('../../server', "{$directory}/public/static/out");
$server = null;
register_shutdown_function(static function () use ($directory, &$server, $pdo): void {
    if ($server !== null && proc_get_status($server)['running']) {
        proc_terminate($server);
        usleep(500_000);
    }
    exec('rm -rf ' . escapeshellarg($directory));
    $pdo->exec('drop table if exists pep_soak_rows, pep_soak_accounts, pep_soak_blobs');
});
$program = (new Compiler((string) file_get_contents(__DIR__ . '/soak.pep'), 'soak.pep', $isStrict ? 2 : 0))->compile();
if (is_array($program)) {
    exit("soak.pep:{$program[0]->position->line}: {$program[0]->getMessage()}\n");
}
file_put_contents("{$directory}/server", $program);
chmod("{$directory}/server", 0o700);
$address = '127.0.0.1:' . free_port();
$server = proc_open(["{$directory}/server", $address, $url, "{$directory}/files"], [1 => ['file', "{$directory}/log", 'a'], 2 => ['file', "{$directory}/log", 'a']], $pipes);
$parent = proc_get_status($server)['pid'];
for ($try = 0; $try < 200 && !($first = @stream_socket_client("tcp://{$address}")); $try++) {
    usleep(20_000);
}
fclose($first ?: exit("The server did not start:\n" . file_get_contents("{$directory}/log")));
$workersNow = static fn(): array => array_map(intval(...), array_filter(explode(' ', trim((string) @file_get_contents("/proc/{$parent}/task/{$parent}/children")))));
// It takes connections while the last workers are still being made.
do {
    $workers = $workersNow();
    usleep(300_000);
} while ($workers !== $workersNow());

$wrong = [];
$running = [];
for ($i = 1; $i <= $clients; $i++) {
    $running[$i] = proc_open([PHP_BINARY, __FILE__, 'client', (string) $i, (string) $seed, $address, (string) $seconds, "{$directory}/client-{$i}"], [], $pipes);
}

/** What a worker uses now: KB of memory, MB of addresses, open files. */
$look = static function (int $worker): ?array {
    $status = (string) @file_get_contents("/proc/{$worker}/status");
    if (preg_match('/VmSize:\s+(\d+).*VmRSS:\s+(\d+)/s', $status, $found) !== 1) {
        return null;
    }

    // With what Linux has written to the disk meanwhile, or a busy machine would hide a climb.
    preg_match('/VmSwap:\s+(\d+)/', $status, $swapped);

    return ['KB' => (int) $found[2] + (int) ($swapped[1] ?? 0), 'MB of addresses' => (int) $found[1] >> 10, 'files' => count(scandir("/proc/{$worker}/fd") ?: []) - 2];
};
$samples = [];
$start = microtime(true);
$lastSaid = 0;
while (true) {
    sleep(1);
    $passed = microtime(true) - $start;
    $sample = ['at' => $passed, 'connections' => (int) $pdo->query("select count(*) from information_schema.processlist where db = '{$database}' and id <> connection_id()")->fetchColumn()];
    foreach ($workers as $worker) {
        $sample[$worker] = $look($worker);
    }
    $isRunning = array_filter($running, static fn($client): bool => proc_get_status($client)['running']) !== [];
    if (!$isRunning) {
        break;
    }
    $samples[] = $sample;
    if ($passed - $lastSaid >= max(10, $seconds / 60)) {
        $lastSaid = $passed;
        printf("%5d s: %d connections, KB %s, files %s\n", $passed, $sample['connections'], implode(' ', array_map(static fn(int $w): string => (string) ($sample[$w]['KB'] ?? '-'), $workers)), implode(' ', array_map(static fn(int $w): string => (string) ($sample[$w]['files'] ?? '-'), $workers)));
    }
    if ($passed > $seconds + 120) {
        $wrong[] = 'the clients do not end: something hangs';
        array_map(static fn($client): bool => proc_terminate($client, SIGKILL), $running);
        break;
    }
}

// When all is quiet, a worker gives back what it does not need: after the clients, and after a peak on top of that.
$quiet = [];
foreach (['the clients' => 0, 'a peak' => 60] as $what => $many) {
    $sockets = [];
    for ($i = 0; $i < $many; $i++) {
        $sockets[] = $socket = stream_socket_client("tcp://{$address}");
        fwrite($socket, "GET /hold?40000 HTTP/1.1\r\nHost: x\r\n\r\n");
    }
    usleep(150_000);
    $peak = array_sum(array_map(static fn(int $worker): int => $look($worker)['KB'] ?? 0, $workers));
    foreach ($sockets as $socket) {
        stream_set_timeout($socket, 20);
        if (!str_starts_with((string) fgets($socket), 'HTTP/1.1 200 ')) {
            $wrong[] = 'a request of the peak has no answer';
        }
    }
    $sockets = [];
    sleep(8);
    foreach ($workers as $worker) {
        $quiet[$what][] = $now = $look($worker)['KB'] ?? -1;
        if (!$isStrict && $now > 2_000) {
            $wrong[] = "worker {$worker} keeps {$now} KB after {$what}, when all is quiet";
        }
    }
    echo "after {$what} ({$peak} KB in all workers) and 8 quiet seconds: ", implode(' ', $quiet[$what]), " KB\n";
}

// Is everything still alive, and did nothing grow?
if ($workers !== $workersNow()) {
    $wrong[] = 'workers were replaced: ' . implode(' ', $workers) . ' and now ' . implode(' ', $workersNow());
}
/** The middle one of what was seen between two parts of the run. */
$middle = static function (int $worker, string $what, float $from, float $to) use ($samples): int {
    $part = array_filter(array_column(array_slice($samples, (int) (count($samples) * $from), max(1, (int) (count($samples) * ($to - $from)))), $worker), static fn(?array $one): bool => $one !== null);
    $all = array_column($part, $what);
    sort($all);

    return $all[intdiv(count($all), 2)] ?? -1;
};
foreach ($workers as $worker) {
    foreach (['KB' => 20_000, 'MB of addresses' => 6_000, 'files' => 12] as $what => $allowed) {
        [$early, $half, $late] = [$middle($worker, $what, 0.2, 0.4), $middle($worker, $what, 0.5, 0.7), $middle($worker, $what, 0.8, 1)];
        if ($what === 'KB') {
            echo "worker {$worker}: {$middle($worker, $what, 0, 0.05)} KB at the start, {$early} after the warm-up, {$half} in the middle, {$late} at the end; ",
                "most ", max(array_map(static fn(array $sample): int => $sample[$worker]['KB'] ?? 0, $samples)), " KB; files {$middle($worker, 'files', 0.2, 0.4)} and {$middle($worker, 'files', 0.8, 1)}; ",
                "addresses {$middle($worker, 'MB of addresses', 0.2, 0.4)} and {$middle($worker, 'MB of addresses', 0.8, 1)} MB\n";
        }
        // Under load it goes up and down with the largest requests. Whether something is lost shows when all is quiet, below.
        if (!$isStrict && ($seconds >= 600 ? $late - $half > max($allowed, 0.6 * ($half - $early)) : $what === 'KB' && $late > 200_000)) {
            $wrong[] = "worker {$worker} grows: {$early}, {$half}, {$late} {$what}";
        }
    }
}
$most = max(array_column($samples, 'connections') ?: [0]);
echo "at most {$most} connections to the database\n";
if ($most > 10 * count($workers)) {
    $wrong[] = "{$most} connections to the database, and each worker may have 10";
}

// What the clients think is in the tables.
$counts = [];
$rows = $amounts = [];
foreach ($running as $i => $client) {
    proc_close($client);
    [$did, $its, $has, $problems] = unserialize((string) @file_get_contents("{$directory}/client-{$i}")) ?: [[], [], [], ["client {$i} left nothing"]];
    array_push($wrong, ...$problems);
    foreach ($did as $what => $count) {
        $counts[$what] = ($counts[$what] ?? 0) + $count;
    }
    $rows += $its;
    $amounts += $has;
}
usleep(500_000);
$found = [];
foreach ($pdo->query('select * from pep_soak_rows order by id') as $row) {
    $found[$row['id']] = ['title' => $row['title'], 'note' => $row['note'], 'size' => $row['size'], 'tags' => json_decode($row['tags'], true), 'amount' => $row['amount']];
}
ksort($rows);
if ($found !== $rows) {
    $wrong[] = 'the rows in the database are not those that the clients made: ' . count($found) . ' and ' . count($rows);
}
$inTable = $pdo->query('select id, amount from pep_soak_accounts order by id')->fetchAll(PDO::FETCH_KEY_PAIR);
foreach ($amounts as $id => $amount) {
    if ($inTable[$id] !== $amount) {
        $wrong[] = "account {$id} has {$inTable[$id]}, and should have {$amount}";
    }
}
if (array_sum($inTable) !== 1_000 * count($accounts)) {
    $wrong[] = 'the sum of all accounts is ' . array_sum($inTable) . ', and was ' . 1_000 * count($accounts);
}
if ((int) $pdo->query('select count(*) from pep_soak_blobs')->fetchColumn() !== 0) {
    $wrong[] = 'blobs were left behind';
}
if (glob("{$directory}/files/*") !== []) {
    $wrong[] = 'files were left behind';
}

// It stops when it is told to, and all of it.
proc_terminate($server);
for ($try = 0; $try < 500 && ($now = proc_get_status($server))['running']; $try++) {
    usleep(20_000);
}
if ($now['running'] || $now['exitcode'] !== 0) {
    $wrong[] = $now['running'] ? 'the server does not stop' : "the server stopped with status {$now['exitcode']}, signal {$now['termsig']}";
}
foreach ($workers as $worker) {
    if (is_dir("/proc/{$worker}")) {
        $wrong[] = "worker {$worker} is still there";
        posix_kill($worker, SIGKILL);
    }
}
$log = [];
$answers = 0;
$file = fopen("{$directory}/log", 'r');
while (($line = fgets($file)) !== false) {
    $line = rtrim($line, "\n");
    if (preg_match('~^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ (?:[A-Z]+ /[^ ]*|- -) [1-5]\d\d \d+ \d+\.\d\d$~', $line) === 1) {
        $answers++;
    } else {
        $log[$line] = ($log[$line] ?? 0) + 1;
    }
}
foreach ($log as $line => $times) {
    if (!in_array($line, ["Listening on http://{$address}", 'stopped'], true) && preg_match('/^soak\.pep:\d+:\d+  There is no place -?\d+ in this list, whose `len` is \d+\.$/', $line) !== 1 && !($isStrict && preg_match('/^0 \d+$/', $line) === 1)) {
        $wrong[] = "{$times} times in the log: " . substr($line, 0, 300);
    }
}
$asked = array_sum($counts) - ($counts['hung up'] ?? 0);
echo "{$answers} answers in the log\n";
if ($answers < $asked) {
    $wrong[] = "{$asked} answers came, and the log has only {$answers}";
}
ksort($counts);
echo array_sum($counts), ' requests (', implode(', ', array_map(static fn(string $what, int $count): string => "{$count} {$what}", array_keys($counts), $counts)), ")\n";
foreach (array_slice($wrong, 0, 30) as $problem) {
    echo "FAILED {$problem}\n";
}
echo $wrong === [] ? 'nothing went wrong' : count($wrong) . ' things went wrong', " (seed {$seed})\n";
exit($wrong === [] ? 0 : 1);
