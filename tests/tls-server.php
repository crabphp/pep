<?php

declare(strict_types=1);

/**
 * The server side of TLS 1.3, as small as it can be, to say what no right server would say: OpenSSL cannot be talked into that.
 * `$how` is what is wrong this time, and each place that knows the word does something else then.
 */
final class TlsServer
{
    private string $said = '';

    /** @var array{key: string, iv: string, count: int} */
    private array $out;

    /** @var array{key: string, iv: string, count: int} */
    private array $in;

    private bool $isLocked = false;

    /**
     * @param resource $socket
     * @param list<string> $chain The certificates as bytes.
     */
    public function __construct(private $socket, private readonly array $chain, private readonly string $key, private readonly string $how) {}

    /** Shakes hands, reads a request and sends this answer. */
    public function run(string $answer): void
    {
        $hello = $this->hello($this->message());
        if ($this->how === 'again' || $this->how === 'again twice' || $this->how === 'again with a cookie' || $this->how === 'again for the same key') {
            $this->said = "\xfe\0\0\x20" . hash('sha256', $this->said, true);
            $random = hex2bin('cf21ad74e59a6111be1d8c021e65b891c2a211167abb8c5e079e09e2c8a8339c');
            $cookie = $this->how === 'again with a cookie' ? self::extension(44, self::long(random_bytes(100))) : '';
            $group = match ($this->how) {
                'again with a cookie' => '',
                'again for the same key' => self::extension(51, pack('n', 29)),
                default => self::extension(51, pack('n', 23)),
            };
            for ($i = 0; $i < ($this->how === 'again twice' ? 2 : 1); $i++) {
                $this->say(self::packed(2, "\3\3{$random}" . self::short($hello['session']) . "\x13\1\0" . self::long(self::extension(43, "\3\4") . $group . $cookie)));
                $this->record(20, "\1");
                $first = $hello;
                $hello = $this->hello($this->message());
            }
            if ($hello['random'] !== $first['random'] || $hello['session'] !== $first['session'] || ($cookie !== '' && ($hello['extensions'][44] ?? '') !== substr($cookie, 4)) || ($group !== '' && $hello['group'] !== 23)) {
                throw new RuntimeException('The second hello is not right.');
            }
        }
        if ($hello['group'] === 23) {
            $mine = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            $ec = openssl_pkey_get_details($mine)['ec'];
            $public = "\4" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
            $theirs = "-----BEGIN PUBLIC KEY-----\n" . base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $hello['key']) . "\n-----END PUBLIC KEY-----\n";
            $shared = openssl_pkey_derive($theirs, $mine);
        } else {
            $secret = random_bytes(32);
            $public = sodium_crypto_scalarmult_base($secret);
            $shared = sodium_crypto_scalarmult($secret, $hello['key']);
        }
        if ($this->how === 'a key of zeros') {
            $public = str_repeat("\0", 32);
        }
        $share = self::extension(51, pack('n', $this->how === 'another group' ? 24 : $hello['group']) . self::long($public));
        $extensions = match ($this->how) {
            'TLS 1.2' => self::extension(23, ''),
            'no version' => $share,
            'TLS 1.4' => self::extension(43, "\3\5") . $share,
            'no key' => self::extension(43, "\3\4"),
            'an extension twice' => self::extension(43, "\3\4") . $share . $share,
            'an extension nobody asked for' => self::extension(43, "\3\4") . $share . self::extension(41, "\0\0"),
            default => self::extension(43, "\3\4") . $share,
        };
        $session = $this->how === 'another session' ? random_bytes(32) : $hello['session'];
        $suite = $this->how === 'a cipher nobody asked for' ? "\x13\4" : "\x13\1";
        $body = "\3\3" . random_bytes(32) . self::short($session) . $suite . ($this->how === 'compression' ? "\1" : "\0") . self::long($extensions);
        if ($this->how === 'a hello that lies about its length') {
            $body = substr($body, 0, -40) . "\xff\xff" . substr($body, -38);
        }
        $this->say(self::packed(2, $body));
        $this->record(20, "\1");
        $empty = hash('sha256', '', true);
        $early = hash_hmac('sha256', str_repeat("\0", 32), str_repeat("\0", 32), true);
        $middle = hash_hmac('sha256', $shared, self::derive($early, 'derived', $empty), true);
        $client = self::derive($middle, 'c hs traffic', hash('sha256', $this->said, true));
        $server = self::derive($middle, 's hs traffic', hash('sha256', $this->said, true));
        $master = hash_hmac('sha256', str_repeat("\0", 32), self::derive($middle, 'derived', $empty), true);
        $this->out = self::keys($server);
        $this->in = self::keys($client);
        $this->isLocked = true;
        if ($this->how === 'an alert') {
            $this->record(21, "\2\x50");
            return;
        }
        $protocol = match ($this->how) {
            'another protocol' => self::extension(16, "\0\3\2h2"),
            'more than was asked for' => self::extension(42, ''),
            default => self::extension(16, "\0\x09\x08http/1.1"),
        };
        $messages = [self::packed(8, self::long($protocol))];
        if ($this->how === 'wants a certificate') {
            $messages[] = self::packed(13, "\0" . self::long(self::extension(13, "\0\2\4\3")));
        }
        $list = implode('', array_map(static fn(string $one): string => substr(pack('N', strlen($one)), 1) . $one . "\0\0", $this->chain));
        $list = match ($this->how) {
            'no certificate' => '',
            'a certificate that lies about its length' => "\0\xff\xff" . substr($list, 3),
            'a certificate of nothing' => "\0\0\0\0\0",
            default => $list,
        };
        $messages[] = self::packed(11, "\0" . substr(pack('N', strlen($list)), 1) . $list);
        if ($this->how === 'no proof') {
            $messages[] = self::packed(20, random_bytes(32));
        }
        $all = $this->said . implode('', $messages);
        $text = str_repeat(' ', 64) . ($this->how === 'the proof of a client' ? 'TLS 1.3, client CertificateVerify' : 'TLS 1.3, server CertificateVerify') . "\0" . hash('sha256', $this->how === 'the proof of another connection' ? random_bytes(9) : $all, true);
        $key = $this->how === 'the proof of another key' ? openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']) : openssl_pkey_get_private($this->key);
        openssl_sign($text, $signature, $key, OPENSSL_ALGO_SHA256);
        $kind = match ($this->how) {
            'a proof of a kind that is not allowed' => "\4\1",
            'a proof of another kind than the key' => "\5\3",
            default => "\4\3",
        };
        $messages[] = self::packed(15, $kind . self::long($signature));
        if ($this->how === 'no certificate at all') {
            array_splice($messages, -2);
        }
        $all = $this->said . implode('', $messages);
        $finished = hash_hmac('sha256', hash('sha256', $all, true), self::label($server, 'finished', '', 32), true);
        if ($this->how === 'a wrong end') {
            $finished[5] = chr(ord($finished[5]) ^ 1);
        }
        $messages[] = self::packed(20, $finished);
        $this->said .= implode('', $messages);
        if ($this->how === 'something after the end') {
            $messages = [implode('', $messages) . self::packed(4, random_bytes(50))];
        } elseif ($this->how === 'something locked with the old key') {
            $messages[] = self::packed(4, random_bytes(50));
        } elseif ($this->how === 'a message without end') {
            $messages = array_fill(0, 100, "\4\xff\xff\xff" . str_repeat('x', 16000));
        } elseif ($this->how === 'many small messages') {
            $messages = array_fill(0, 100, str_repeat(self::packed(8, "\0\0"), 1000));
        }
        // Several messages in one record, or one in many.
        foreach (match ($this->how) {
            'small records' => str_split(implode('', $messages), 7),
            'one record' => [implode('', $messages)],
            'an empty record' => ['', ...$messages],
            default => $messages,
        } as $part) {
            $this->record(22, $part);
        }
        $applicationIn = self::derive($master, 'c ap traffic', hash('sha256', $this->said, true));
        $applicationOut = self::derive($master, 's ap traffic', hash('sha256', $this->said, true));
        if ($this->how === 'wants a certificate') {
            $empty = $this->message();
            if ($empty !== "\x0b\0\0\4\0\0\0\0") {
                throw new RuntimeException('Not an empty certificate.');
            }
        }
        $before = $this->said;
        $end = $this->message();
        if ($end !== self::packed(20, hash_hmac('sha256', hash('sha256', $before, true), self::label($client, 'finished', '', 32), true))) {
            throw new RuntimeException('The end of the client is not right.');
        }
        $this->in = self::keys($applicationIn);
        $this->out = self::keys($applicationOut);
        $request = $this->read()[1];
        if ($this->how === 'new keys' || $this->how === 'new keys for both') {
            for ($i = 0; $i < 3; $i++) {
                $this->record(22, self::packed(4, random_bytes(300)));
                $this->record(22, self::packed(24, $this->how === 'new keys' ? "\0" : "\1"));
                $applicationOut = self::label($applicationOut, 'traffic upd', '', 32);
                $this->out = self::keys($applicationOut);
                $this->record(23, substr($answer, $i * 10, 10));
            }
            $this->record(23, substr($answer, 30));
            if ($this->how === 'new keys for both') {
                // The answers of the client: each still with the key before it.
                for ($i = 0; $i < 3; $i++) {
                    if ($this->read() !== [22, "\x18\0\0\1\0"]) {
                        throw new RuntimeException('The client has no new key.');
                    }
                    $applicationIn = self::label($applicationIn, 'traffic upd', '', 32);
                    $this->in = self::keys($applicationIn);
                }
            }
            $this->record(21, "\1\0");
            $this->read();

            return;
        }
        match ($this->how) {
            'an alert in the middle' => $this->record(23, substr($answer, 0, 20)) . $this->record(21, "\2\x14"),
            'a new kind of message' => $this->record(22, self::packed(13, "\0\0\0")),
            'a new key and more' => $this->record(22, self::packed(24, "\0") . self::packed(4, 'x')),
            'a new key that is wrong' => $this->record(22, self::packed(24, "\2")),
            'a mark after the end' => fwrite($this->socket, "\x14\3\3\0\1\1"),
            'something open' => fwrite($this->socket, "\x17\3\3\0\5HTTP/"),
            'an open alert' => fwrite($this->socket, "\x15\3\3\0\2\1\0"),
            'nothing but filling' => $this->record(0, ''),
            'an unknown kind' => $this->record(99, 'abc'),
            'too much in a record' => $this->record(23, str_repeat('x', 16385)),
            'data in the middle of a message' => $this->record(22, "\4\0\1\0abc") . $this->record(23, $answer),
            'the same record twice' => $this->twice($answer),
            default => null,
        };
        if ($this->how === 'filling and nothing') {
            for ($i = 0; $i < 50; $i++) {
                $this->record(23, '');
                $this->record(23, $answer[$i] ?? '', $i * 100);
            }
            $answer = substr($answer, 50);
        }
        foreach (str_split($answer, 16384) as $part) {
            $this->record(23, $part);
        }
        if ($this->how !== 'no goodbye') {
            $this->record(21, "\1\0");
        }
        if ($this->how === 'as it should be') {
            [$kind, $text] = $this->read();
            if ($kind !== 21 || $text !== "\1\0") {
                throw new RuntimeException('The client did not say goodbye.');
            }
        }
    }

    private function twice(string $answer): void
    {
        $this->record(23, substr($answer, 0, 20));
        $this->out['count']--;
        $this->record(23, substr($answer, 0, 20));
    }

    private function say(string $message): void
    {
        $this->said .= $message;
        $this->record(22, $message);
    }

    private function record(int $kind, string $text, int $filling = 0): void
    {
        if ($this->isLocked && $kind !== 20) {
            $text .= chr($kind) . str_repeat("\0", $filling);
            $head = "\x17\3\3" . pack('n', strlen($text) + 16);
            $text = openssl_encrypt($text, 'aes-128-gcm', $this->out['key'], OPENSSL_RAW_DATA, self::nonce($this->out), $tag, $head) . $tag;
        } else {
            $head = chr($kind) . "\3\3" . pack('n', strlen($text));
        }
        fwrite($this->socket, $head . $text);
    }

    /** @return array{int, string} */
    private function read(): array
    {
        $head = stream_get_contents($this->socket, 5);
        if (strlen($head) < 5) {
            return [0, ''];
        }
        $text = stream_get_contents($this->socket, unpack('n', $head, 3)[1]);
        if ($head[0] === "\x14") {
            return $this->read();
        }
        if ($this->isLocked && $head[0] === "\x17") {
            $text = openssl_decrypt(substr($text, 0, -16), 'aes-128-gcm', $this->in['key'], OPENSSL_RAW_DATA, self::nonce($this->in), substr($text, -16), $head);
            if ($text === false) {
                throw new RuntimeException('The client has locked something wrong.');
            }

            return [ord($text[-1]), substr($text, 0, -1)];
        }

        return [ord($head[0]), $text];
    }

    /** The client puts each message into a record of its own. */
    private function message(): string
    {
        [$kind, $text] = $this->read();
        if ($kind !== 22) {
            throw new RuntimeException("Not a message but {$kind}: " . bin2hex($text));
        }
        $this->said .= $text;

        return $text;
    }

    /** @return array{random: string, session: string, group: int, key: string, extensions: array<int, string>} */
    private function hello(string $message): array
    {
        $at = 39 + ord($message[38]);
        $session = substr($message, 39, $at - 39);
        $at += 2 + unpack('n', $message, $at)[1];
        $at += 1 + ord($message[$at]) + 2;
        $extensions = [];
        while ($at < strlen($message)) {
            [, $kind, $length] = unpack('n2', $message, $at);
            $extensions[$kind] = substr($message, $at + 4, $length);
            $at += 4 + $length;
        }
        [, , $group] = unpack('n2', $extensions[51]);

        return ['random' => substr($message, 6, 32), 'session' => $session, 'group' => $group, 'key' => substr($extensions[51], 6), 'extensions' => $extensions];
    }

    private static function packed(int $kind, string $body): string
    {
        return chr($kind) . substr(pack('N', strlen($body)), 1) . $body;
    }

    private static function extension(int $kind, string $text): string
    {
        return pack('n', $kind) . self::long($text);
    }

    private static function short(string $text): string
    {
        return chr(strlen($text)) . $text;
    }

    private static function long(string $text): string
    {
        return pack('n', strlen($text)) . $text;
    }

    private static function label(string $secret, string $label, string $about, int $count): string
    {
        $info = pack('n', $count) . self::short("tls13 {$label}") . self::short($about);
        $result = $part = '';
        for ($i = 1; strlen($result) < $count; $i++) {
            $result .= $part = hash_hmac('sha256', $part . $info . chr($i), $secret, true);
        }

        return substr($result, 0, $count);
    }

    private static function derive(string $secret, string $label, string $hash): string
    {
        return self::label($secret, $label, $hash, 32);
    }

    /** @return array{key: string, iv: string, count: int} */
    private static function keys(string $secret): array
    {
        return ['key' => self::label($secret, 'key', '', 16), 'iv' => self::label($secret, 'iv', '', 12), 'count' => 0];
    }

    /** @param array{key: string, iv: string, count: int} $keys */
    private static function nonce(array &$keys): string
    {
        return $keys['iv'] ^ str_pad(pack('J', $keys['count']++), 12, "\0", STR_PAD_LEFT);
    }
}
