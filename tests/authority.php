<?php

declare(strict_types=1);

/** Makes certificates with the openssl program, right and wrong ones, for the tests of the client. */
final class Authority
{
    /** @var array<string, string> The keys, by kind, as making those of RSA takes long. */
    private array $keys = [];

    private int $count = 0;

    public function __construct(private readonly string $folder) {}

    /**
     * A certificate, as the path of its file and that of its key.
     *
     * @param ?array{string, string} $by Who signs it, or null for itself.
     * @param list<string> $rules Lines such as `subjectAltName=DNS:localhost`.
     * @param list<string> $more Other arguments, such as `-sha384`.
     * @return array{string, string}
     */
    public function make(string $name, ?array $by, array $rules, string $kind = 'ec256', array $more = [], string $from = '20200101000000Z', string $until = '20990101000000Z', ?string $key = null): array
    {
        $file = $this->folder . '/' . ++$this->count;
        $key ??= $this->key($kind);
        self::run(['openssl', 'req', '-new', '-key', $key, '-subj', $name, '-out', "{$file}.csr"]);
        $supportsUnderscoredDates = str_contains((string) shell_exec('openssl x509 -help 2>&1'), '-not_before');
        if ($supportsUnderscoredDates) {
            file_put_contents("{$file}.rules", implode("\n", $rules) . "\n[company]\nO=Pep\n");
            self::run([
                'openssl', 'x509', '-req', '-in', "{$file}.csr", '-out', "{$file}.pem", '-not_before', $from, '-not_after', $until,
                ...($by === null ? ['-key', $key] : ['-CA', $by[0], '-CAkey', $by[1]]), '-set_serial', (string) ($this->count + 1000),
                ...($rules === [] ? [] : ['-extfile', "{$file}.rules"]), ...$more,
            ]);
        } else {
            // OpenSSL versions without the x509 date options use the portable ca command.
            file_put_contents("{$file}.rules", "[extensions]\n" . implode("\n", $rules) . "\n[company]\nO=Pep\n");
            $database = "{$file}.index";
            $serial = "{$file}.serial";
            $new = "{$file}.newcerts";
            file_put_contents($database, '');
            $serialNumber = dechex($this->count + 1000);
            file_put_contents($serial, str_pad($serialNumber, strlen($serialNumber) + strlen($serialNumber) % 2, '0', STR_PAD_LEFT) . "\n");
            mkdir($new);
            file_put_contents("{$file}.cnf", "[ ca ]\ndefault_ca = CA_default\n[ CA_default ]\ndatabase = {$database}\nserial = {$serial}\nnew_certs_dir = {$new}\ncertificate = {$file}.pem\nprivate_key = {$key}\npreserve = yes\ndefault_md = sha256\ndefault_days = 3650\npolicy = policy_any\n[ policy_any ]\norganizationName = optional\ncommonName = optional\ncountryName = optional\nstateOrProvinceName = optional\nlocalityName = optional\norganizationalUnitName = optional\nemailAddress = optional\n");
            $caMore = [];
            foreach ($more as $argument) {
                $caMore[] = str_starts_with($argument, '-sha') ? '-md' : $argument;
                if (str_starts_with($argument, '-sha')) $caMore[] = substr($argument, 1);
            }
            self::run([
                'openssl', 'ca', '-batch', '-config', "{$file}.cnf", '-in', "{$file}.csr", '-out', "{$file}.pem", '-startdate', $from, '-enddate', $until,
                ...($by === null ? ['-selfsign', '-keyfile', $key] : ['-cert', $by[0], '-keyfile', $by[1]]),
                ...($rules === [] ? [] : ['-extfile', "{$file}.rules", '-extensions', 'extensions']), ...$caMore,
            ]);
        }

        return ["{$file}.pem", $key];
    }

    /** A root of version 1, from the time before certificates had rules. @return array{string, string} */
    public function old(string $name): array
    {
        $file = $this->folder . '/' . ++$this->count . '.pem';
        $key = $this->key('rsa2048');
        $command = ['openssl', 'req', '-x509'];
        self::run([...$command, '-key', $key, '-subj', $name, '-days', '1000', '-out', $file]);

        return [$file, $key];
    }

    /** A key of its own for each certificate that asks, but one for all of RSA with the same size. */
    private function key(string $kind): string
    {
        if (str_starts_with($kind, 'rsa') && isset($this->keys[$kind])) {
            return $this->keys[$kind];
        }
        $file = $this->folder . '/' . ++$this->count . '.key';
        $kinds = ['ec256' => 'ec_paramgen_curve:P-256', 'ec384' => 'ec_paramgen_curve:P-384', 'ec521' => 'ec_paramgen_curve:P-521'];
        self::run(['openssl', 'genpkey', ...match (true) {
            $kind === 'ed25519' => ['-algorithm', 'ED25519'],
            isset($kinds[$kind]) => ['-algorithm', 'EC', '-pkeyopt', $kinds[$kind]],
            default => ['-algorithm', 'RSA', '-pkeyopt', 'rsa_keygen_bits:' . substr($kind, 3)],
        }, '-out', $file]);

        return $this->keys[$kind] = $file;
    }

    /** One file of several, in this order. @param array{string, string} ...$certificates */
    public function chain(array ...$certificates): string
    {
        $file = $this->folder . '/' . ++$this->count . '.chain';
        file_put_contents($file, implode('', array_map(static fn(array $one): string => (string) file_get_contents($one[0]), $certificates)));

        return $file;
    }

    /** The same certificate with one bit of its signature turned around. @param array{string, string} $certificate @return array{string, string} */
    public function damaged(array $certificate): array
    {
        $bytes = self::bytes($certificate[0]);
        $bytes[-3] = chr(ord($bytes[-3]) ^ 4);
        $file = $this->folder . '/' . ++$this->count . '.pem';
        file_put_contents($file, "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($bytes), 64, "\n") . "-----END CERTIFICATE-----\n");

        return [$file, $certificate[1]];
    }

    public static function bytes(string $file): string
    {
        preg_match('/BEGIN CERTIFICATE-+(.*?)-/s', (string) file_get_contents($file), $found);

        return (string) base64_decode($found[1]);
    }

    /** @param list<string> $command */
    private static function run(array $command): void
    {
        // Fedora only signs with SHA-1 when somebody says so.
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['OPENSSL_ENABLE_SHA1_SIGNATURES' => '1'] + getenv());
        stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException(implode(' ', $command) . "\n{$errors}");
        }
    }
}
