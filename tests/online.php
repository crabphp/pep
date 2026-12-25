<?php

declare(strict_types=1);

// The HTTP client against servers of others, next to curl: php tests/online.php
// It needs the internet, so it is no part of the other tests. It asks each host once for `/`, and says nothing about whoever runs it.

use Pep\Compiler;

require __DIR__ . '/../src/autoload.php';

$hosts = [
    // Large sites and those that deliver for others.
    'example.com', 'www.google.com', 'www.wikipedia.org', 'www.amazon.com', 'www.microsoft.com', 'www.apple.com', 'www.facebook.com', 'www.bbc.co.uk', 'www.cloudflare.com', 'www.fastly.com', 'www.akamai.com',
    // Services that programs call.
    'api.github.com', 'api.stripe.com', 'api-m.paypal.com', 'api.openai.com', 'api.anthropic.com', 'api.telegram.org', 'hooks.slack.com', 'discord.com', 'api.twilio.com', 'api.sendgrid.com', 'api.mailgun.net',
    'oauth2.googleapis.com', 'login.microsoftonline.com', 'graph.facebook.com', 's3.amazonaws.com', 'registry.npmjs.org', 'repo.packagist.org', 'pypi.org',
    // Smaller ones.
    'www.php.net', 'www.debian.org', 'www.kernel.org', 'letsencrypt.org', 'www.vietcombank.com.vn', 'vnexpress.net',
    // Those that are there to be refused.
    'valid.x1.test-certs.letsencrypt.org', 'expired.x1.test-certs.letsencrypt.org', 'revoked.x1.test-certs.letsencrypt.org', 'valid.x2.test-certs.letsencrypt.org',
    'digicert-tls-ecc-p384-root-g5.chain-demos.digicert.com', 'digicert-tls-ecc-p384-root-g5-expired.chain-demos.digicert.com',
    // These speak only TLS 1.2.
    'expired.badssl.com', 'wrong.host.badssl.com', 'self-signed.badssl.com', 'untrusted-root.badssl.com', 'tls-v1-2.badssl.com:1012',
];
$program = (new Compiler(<<<'PEP'
    let answer = http.send(http.Call { url: program.args()[0], seconds: 20 }) catch {
        http.Failed { reason, problem } -> {
            print("{reason}: {problem}")
            program.exit(0)
            http.Response {}
        }
    }
    print(answer.status)
    PEP, 'online.pep'))->compile();
$file = '/dev/shm/peptest-https-' . bin2hex(random_bytes(6));
file_put_contents($file, $program);
chmod($file, 0o700);
register_shutdown_function(static fn() => unlink($file));

$differ = 0;
foreach ($hosts as $host) {
    $url = "https://{$host}/";
    $pep = trim((string) shell_exec(escapeshellarg($file) . ' ' . escapeshellarg($url) . ' 2>&1'));
    $curl = static function (string $more) use ($url): array {
        exec("curl -s -o /dev/null -m 20 --http1.1 -A Pep -H 'Accept:' {$more} -w '%{http_code}' " . escapeshellarg($url), $lines, $status);

        return [$status, $lines[0] ?? ''];
    };
    [$status, $code] = $curl('');
    // 35: no handshake, 60: the certificate.
    $other = match ($status) {
        0 => $code,
        6 => 'Host',
        60 => 'Certificate',
        default => "curl {$status}",
    };
    $isOld = !ctype_digit($pep) && str_starts_with($pep, 'Connection') && $curl('--tlsv1.3')[0] !== 0;
    $isSame = $pep === $other || str_starts_with($pep, "{$other}:");
    $differ += $isSame ? 0 : 1;
    printf("%-5s %-38s curl %-12s Pep %s%s\n", $isSame ? '' : 'OTHER', $host, $other, $pep, $isOld ? ' (curl cannot reach it with TLS 1.3 either)' : '');
}
echo count($hosts) - $differ, ' of ', count($hosts), " as with curl\n";
