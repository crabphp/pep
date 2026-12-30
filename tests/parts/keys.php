<?php

declare(strict_types=1);

// The arithmetic of src/std/keys.pep: with the examples of the documents that define it, and against PHP.

require __DIR__ . '/../support.php';

/** Small hexadecimal arithmetic keeps this vector test independent of PHP's GMP extension. */
function hexNorm(string $hex): string { $hex = ltrim(strtolower($hex), '0'); return $hex === '' ? '0' : $hex; }
function hexAdd(string $a, string $b): string {
    $a = strrev(hexNorm($a)); $b = strrev(hexNorm($b)); $carry = 0; $out = '';
    for ($i = 0, $n = max(strlen($a), strlen($b)); $i < $n; $i++) { $v = hexdec($a[$i] ?? '0') + hexdec($b[$i] ?? '0') + $carry; $out .= dechex($v & 15); $carry = $v >> 4; }
    if ($carry) $out .= dechex($carry); return strrev($out);
}
function hexSub(string $a, string $b): string {
    $a = strrev(hexNorm($a)); $b = strrev(hexNorm($b)); $borrow = 0; $out = '';
    for ($i = 0; $i < strlen($a); $i++) { $v = hexdec($a[$i]) - hexdec($b[$i] ?? '0') - $borrow; if ($v < 0) { $v += 16; $borrow = 1; } else $borrow = 0; $out .= dechex($v); }
    return hexNorm(strrev($out));
}
function hexEven(string $hex): string { $hex = hexNorm($hex); return strlen($hex) % 2 ? '0' . $hex : $hex; }
function hexLE(string $hex, int $bytes): string { $hex = str_pad(hexNorm($hex), $bytes * 2, '0', STR_PAD_LEFT); return strrev(hex2bin($hex)); }


$questions = $answers = $names = [];
$ask = static function (string $name, string $answer, string|int ...$words) use (&$questions, &$answers, &$names): void {
    $questions[] = strtolower(implode(' ', array_map(static fn(string|int $word): string => $word === '' ? '-' : (string) $word, $words)));
    $answers[] = strtolower($answer);
    $names[] = $name;
};
$fill = static fn(string $bytes, int $size): string => str_pad($bytes, $size, "\0", STR_PAD_LEFT);

// X25519: RFC 7748, 5.2 and 6.1.
$ask('X25519, first', 'c3da55379de9c6908e94ea4df28d084f32eccf03491c71f754b4075577a28552', 'x25519', 'a546e36bf0527c9d3b16154b82465edd62144c0ac1fc5a18506a2244ba449ac4', 'e6db6867583030db3594c1a424b15f7c726624ec26b3353b10a903a6d0ab1c4c');
$ask('X25519, second', '95cbde9476e8907d7aade45cb4b873f88b595a68799fa152e6f8f7647aac7957', 'x25519', '4b66e9d4d1b4673c5ad22691957d6af5c11b6421e0ea01d42ca4169e7918ba0d', 'e5210f12786811d3f4b7959d0538ae2c31dbe7106fc03c3efc4cd549c715a493');
$ask('X25519, once', '422c8e7a6227d7bca1350b3e2bb7279f7897b87bb6854b783c60e80311ae3079', 'again', 1);
$ask('X25519, a thousand times', '684cf59ba83309552800ef566f2f4d3c1c3887c49360e3875f2eb94d99532c51', 'again', 1000);
$ask('X25519, a public key', '8520f0098930a754748b7ddcb43ef75a0dbf3a0d26381af4eba4a98eaa9b4e6a', 'x25519', '77076d0a7318a57d3c16c17251b26645df4c2f87ebc0992ab177fba51db92c2a', '09' . str_repeat('0', 62));
$ask('X25519, what both share', '4a5d9d5ba4ce2de1728e3bf480350f25e07e21c947d19e3376f09b3c1e161742', 'x25519', '77076d0a7318a57d3c16c17251b26645df4c2f87ebc0992ab177fba51db92c2a', 'de9edb7d7b7dc1b4d35b61c2ece435373f8343c85b78674dadfc7e146f882b4f');
$prime = '7fffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffed';
$points = ['zero' => 0, 'one' => 1, 'the prime' => $prime, 'the prime and 1' => hexAdd($prime, '1'), 'less than the prime' => hexSub($prime, '1'), 'the largest' => 'ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff'];
for ($i = 0; $i < 100; $i++) {
    $points["random {$i}"] = null;
}
foreach ($points as $name => $point) {
    $secret = random_bytes(32);
    $point = $point === null ? random_bytes(32) : hexLE(is_int($point) ? dechex($point) : $point, 32);
    try {
        $shared = sodium_crypto_scalarmult($secret, $point);
    } catch (SodiumException) {
        // Points that make every secret the same: nobody may use what comes out.
        $shared = str_repeat("\0", 32);
    }
    $ask("X25519, {$name}", bin2hex($shared), 'x25519', bin2hex($secret), bin2hex($point));
}

// P-256 as a way to share a secret: RFC 5903, 8.1.
$first = 'DAD0B65394221CF9B051E1FECA5787D098DFE637FC90B9EF945D0C37725811805271A0461CDB8252D61F1C456FA3E59AB1F45B33ACCF5F58389E0577B8990BB3';
$second = 'D12DFB5289C8D4F81208B70270398C342296970A0BCCB74C736FC7554494BF6356FBF3CA366CC23E8157854C13C58D6AAC23F046ADA30F8353E74F33039872AB';
$ask('P-256, a public key', "04{$first}", 'start', 32, 'C88F01F510D9AC3F70A292DAA2316DE544E9AAB8AFE84049C62A9C57862D1433');
$ask('P-256, the other', "04{$second}", 'start', 32, 'C6EF9C5D78AE012A011164ACB397CE2088685D8F06BF9BE0B283AB46476BEE53');
$ask('P-256, what both share', '04D6840F6B42F6EDAFD13116E0E12565202FEF8E9ECE7DCE03812464D04B9442DE522BDE0AF0D8585B8DEF9C183B5AE38F50235206A8674ECB5D98EDB20EB153A2', 'times', 32, 'C88F01F510D9AC3F70A292DAA2316DE544E9AAB8AFE84049C62A9C57862D1433', "04{$second}");
$orders = [32 => 'ffffffff00000000ffffffffffffffffbce6faada7179e84f3b9cac2fc632551', 48 => 'ffffffffffffffffffffffffffffffffffffffffffffffffc7634d81f4372ddf581a0db248b0a77aecec196accc52973'];
$curves = [32 => 'prime256v1', 48 => 'secp384r1'];
$point = static fn(OpenSSLAsymmetricKey $key, int $size): string => bin2hex("\x04" . $fill(openssl_pkey_get_details($key)['ec']['x'], $size) . $fill(openssl_pkey_get_details($key)['ec']['y'], $size));
foreach ($orders as $size => $order) {
    // The edges: nothing, once, and once less than all the way around, which is the start upside down.
    $ask("{$size}: zero times", 'none', 'start', $size, str_repeat('0', $size * 2));
    $ask("{$size}: all the way around", 'none', 'start', $size, $order);
    foreach (['1', '2', hexSub($order, '1')] as $times) {
        $times = str_pad(hexNorm($times), $size * 2, '0', STR_PAD_LEFT);
        $ask("{$size}: {$times} times", 'as openssl', 'compare', $size, $times);
    }
    for ($i = 0; $i < 10; $i++) {
        $mine = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => $curves[$size]]);
        $other = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => $curves[$size]]);
        $secret = bin2hex($fill(openssl_pkey_get_details($mine)['ec']['d'], $size));
        $ask("{$size}: a public key {$i}", $point($mine, $size), 'start', $size, $secret);
        $shared = openssl_pkey_derive(openssl_pkey_get_details($other)['key'], $mine);
        $ask("{$size}: a shared secret {$i}", bin2hex($shared), 'share', $size, $secret, $point($other, $size));
        $wrong = $point($other, $size);
        $at = mt_rand(2, strlen($wrong) - 1);
        $wrong[$at] = dechex(hexdec($wrong[$at]) ^ 1);
        $ask("{$size}: not on the curve {$i}", 'no point', 'share', $size, $secret, $wrong);
    }
    $ask("{$size}: a point that is packed", 'no point', 'share', $size, $order, '02' . substr($point($other, $size), 2, $size * 2));
    $ask("{$size}: numbers that are too large", 'no point', 'share', $size, $order, '04' . str_repeat('f', $size * 4));
    $ask("{$size}: zeros", 'no point', 'share', $size, $order, '04' . str_repeat('0', $size * 4));
    $ask("{$size}: nothing", 'no point', 'share', $size, $order, '');
}

// ECDSA: RFC 6979, A.2.5 and A.2.6.
$key = '0460FED4BA255A9D31C961EB74C6356D68C049B8923B61FA6CE669622E60F29FB67903FE1008B8BC99A41AE9E95628BC64F2F1B20C2D7E9F5177A3C294D4462299';
$ask('ECDSA, P-256 and SHA-256', 'yes', 'ecdsa', 32, $key, hash('sha256', 'sample'), 'EFD48B2AACB6A8FD1140DD9CD45E81D69D2C877B56AAF991C34D0EA84EAF3716', 'F7CB1C942D657C41D436C7A1B6E29F65F3E900DBB9AFF4064DC4AB2F843ACDA8');
$ask('ECDSA, P-256 and SHA-384', 'yes', 'ecdsa', 32, $key, hash('sha384', 'sample'), '0EAFEA039B20E9B42309FB1D89E213057CBF973DC0CFC8F129EDDDC800EF7719', '4861F0491E6998B9455193E34E7B0D284DDD7149A74B95B9261F13ABDE940954');
$ask('ECDSA, another text', 'no', 'ecdsa', 32, $key, hash('sha256', 'Sample'), 'EFD48B2AACB6A8FD1140DD9CD45E81D69D2C877B56AAF991C34D0EA84EAF3716', 'F7CB1C942D657C41D436C7A1B6E29F65F3E900DBB9AFF4064DC4AB2F843ACDA8');
$key = '04EC3A4E415B4E19A4568618029F427FA5DA9A8BC4AE92E02E06AAE5286B300C64DEF8F0EA9055866064A254515480BC138015D9B72D7D57244EA8EF9AC0C621896708A59367F9DFB9F54CA84B3F1C9DB1288B231C3AE0D4FE7344FD2533264720';
$ask('ECDSA, P-384 and SHA-256', 'yes', 'ecdsa', 48, $key, hash('sha256', 'sample'), '21B13D1E013C7FA1392D03C5F99AF8B30C570C6F98D4EA8E354B63A21D3DAA33BDE1E888E63355D92FA2B3C36D8FB2CD', 'F3AA443FB107745BF4BD77CB3891674632068A10CA67E3D45DB2266FA7D1FEEBEFDC63ECCD1AC42EC0CB8668A4FA0AB0');
$ask('ECDSA, P-384 and SHA-384', 'yes', 'ecdsa', 48, $key, hash('sha384', 'sample'), '94EDBB92A5ECB8AAD4736E56C691916B3F88140666CE9FA73D64C4EA95AD133C81A648152E44ACF96E36DD1E80FABE46', '99EF4AEB15F178CEA1FE40DB2603138F130E740A19624526203B6351D0A3A94FA329C145786E679E7B82C71A38628AC8');

/** Both numbers of a signature, as OpenSSL writes them. */
$parts = static function (string $signature): array {
    $at = 2 + (ord($signature[1]) > 127 ? 1 : 0);
    $r = substr($signature, $at + 2, ord($signature[$at + 1]));
    $at += 2 + strlen($r);

    return [bin2hex($r), bin2hex(substr($signature, $at + 2, ord($signature[$at + 1])))];
};
$kinds = ['sha256' => OPENSSL_ALGO_SHA256, 'sha384' => OPENSSL_ALGO_SHA384, 'sha512' => OPENSSL_ALGO_SHA512];
foreach ($curves as $size => $curve) {
    for ($i = 0; $i < 24; $i++) {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => $curve]);
        $kind = array_keys($kinds)[$i % 3];
        $text = random_bytes(mt_rand(1, 50));
        openssl_sign($text, $signature, $key, $kinds[$kind]);
        [$r, $s] = $parts($signature);
        $with = ['ecdsa', $size, $point($key, $size), hash($kind, $text)];
        $ask("{$curve} with {$kind} {$i}", 'yes', ...[...$with, $r, $s]);
        // The same with s upside down is right as well; that is how ECDSA is.
        $ask("{$curve} with the other s {$i}", 'yes', ...[...$with, $r, hexEven(hexSub($orders[$size], $s))]);
        $change = static function (string $hex): string {
            $at = mt_rand(2, strlen($hex) - 1);
            $hex[$at] = dechex(hexdec($hex[$at]) ^ (1 << mt_rand(0, 3)));

            return $hex;
        };
        $ask("{$curve} with a wrong r {$i}", 'no', ...[...$with, $change($r), $s]);
        $ask("{$curve} with a wrong s {$i}", 'no', ...[...$with, $r, $change($s)]);
        $ask("{$curve} with a wrong hash {$i}", 'no', 'ecdsa', $size, $with[2], $change(substr($with[3], 0, $size * 2)), $r, $s);
    }
    $order = $orders[$size];
    $more = static fn(string $hex): string => hexAdd($hex, $order);
    foreach (['r is 0' => ['00', $s], 's is 0' => [$r, '00'], 'both are 0' => ['00', '00'], 'r is the order' => [$orders[$size], $s], 's is the order' => [$r, $orders[$size]], 'r is more than the order' => [$more($r), $s], 's is more than the order' => [$r, $more($s)], 'r is empty' => ['', $s], 'both are 1' => ['01', '01'], 'r is long' => [str_repeat('ff', 200), $s]] as $name => [$wrongR, $wrongS]) {
        $ask("{$curve}: {$name}", 'no', ...[...$with, $wrongR, $wrongS]);
    }
}

// RSA with keys of all usual sizes, and one of an odd number of bits.
foreach ([2048, 2049, 2055, 3072, 4096, 8192] as $bits) {
    if ($bits === 8192) {
        // Making one takes long. This one is for nothing else.
        $file = __DIR__ . '/../keys/rsa-8192.pem';
        $key = openssl_pkey_get_private((string) file_get_contents($file));
    } else {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => $bits]);
    }
    $rsa = openssl_pkey_get_details($key)['rsa'];
    $public = [bin2hex($rsa['n']), bin2hex($rsa['e'])];
    openssl_pkey_export($key, $pem);
    foreach (['sha256' => 32, 'sha384' => 48, 'sha512' => 64] as $kind => $size) {
        $text = random_bytes(20);
        file_put_contents("{$directory}/key", $pem);
        file_put_contents("{$directory}/text", $text);
        openssl_sign($text, $signature, $key, $kinds[$kind]);
        $sign = static fn(int|string $salt): string => (string) shell_exec("openssl dgst -{$kind} -sign {$directory}/key -sigopt rsa_padding_mode:pss -sigopt rsa_pss_saltlen:{$salt} {$directory}/text");
        $hash = hash($kind, $text);
        $pss = $sign($size);
        $ask("RSA {$bits} with {$kind}", 'yes', 'plain', ...[...$public, $hash, bin2hex($signature)]);
        $ask("RSA {$bits} with {$kind} and PSS", 'yes', 'pss', ...[...$public, $hash, bin2hex($pss)]);
        $ask("RSA {$bits}, another way than said", 'no', 'plain', ...[...$public, $hash, bin2hex($pss)]);
        $ask("RSA {$bits}, the other way around", 'no', 'pss', ...[...$public, $hash, bin2hex($signature)]);
        $ask("RSA {$bits} with too little salt", 'no', 'pss', ...[...$public, $hash, bin2hex($sign(20))]);
        $ask("RSA {$bits} without salt", 'no', 'pss', ...[...$public, $hash, bin2hex($sign(0))]);
        $ask("RSA {$bits}, another hash", 'no', 'plain', ...[...$public, hash($kind, 'other'), bin2hex($signature)]);
        $ask("RSA {$bits}, another hash with PSS", 'no', 'pss', ...[...$public, hash($kind, 'other'), bin2hex($pss)]);
        $ask("RSA {$bits}, too short", 'no', 'plain', ...[...$public, $hash, substr(bin2hex($signature), 2)]);
        // The same number modulo the key.
        $ask("RSA {$bits}, larger than the key", 'no', 'plain', ...[...$public, $hash, str_pad(substr(hexAdd(bin2hex($signature), $public[0]), -2 * strlen($rsa['n'])), 2 * strlen($rsa['n']), '0', STR_PAD_LEFT)]);
        foreach ([['plain', $signature], ['pss', $pss]] as [$way, $right]) {
            $at = mt_rand(0, strlen($right) - 1);
            $right[$at] = chr(ord($right[$at]) ^ (1 << mt_rand(0, 7)));
            $ask("RSA {$bits}, {$way}, damaged", 'no', $way, ...[...$public, $hash, bin2hex($right)]);
        }
    }
    // Blocks that are almost right, signed by the owner of the key: what is lax about them is how such signatures were forged.
    $length = strlen($rsa['n']);
    $hash = hash('sha256', 'x', true);
    $named = hex2bin('3031300d060960864801650304020105000420') . $hash;
    foreach ([
        'as it should be' => ["\0\1" . str_repeat("\xff", $length - 54) . "\0{$named}", 'yes'],
        'something after the hash' => ["\0\1" . str_repeat("\xff", 8) . "\0{$named}" . str_repeat("\0", $length - 62), 'no'],
        'without the NULL' => ["\0\1" . str_repeat("\xff", $length - 52) . "\0" . hex2bin('302f300b0609608648016503040201' . '0420') . $hash, 'no'],
        'the name of another hash' => ["\0\1" . str_repeat("\xff", $length - 54) . "\0" . hex2bin('3031300d060960864801650304020305000420') . $hash, 'no'],
        'block type 2' => ["\0\2" . str_repeat("\xff", $length - 54) . "\0{$named}", 'no'],
        'other bytes in between' => ["\0\1" . str_repeat("\xff", $length - 55) . "\xfe\0{$named}", 'no'],
        'only the hash' => ["\0\1" . str_repeat("\xff", $length - 35) . "\0{$hash}", 'no'],
    ] as $name => [$block, $answer]) {
        openssl_private_encrypt($block, $signature, $key, OPENSSL_NO_PADDING);
        $ask("RSA {$bits}, {$name}", $answer, 'plain', ...[...$public, bin2hex($hash), bin2hex($signature)]);
    }
}

[$output, $errors, $status] = raw(<<<'PEP'
    fn @given(word: string): int { @word(if word == "-" { "" } else { word.fromHex() ?? "" }) }
    fn show(from: int, length: int) {
        let shown: string = @value(@hex_text(from, length))
        print(if from == 0 { "none" } else { shown })
    }
    for line in program.input().lines() {
        let words = line.split(" ")
        let what = words[0]
        let size = if words.len > 1 { words[1].toInt() ?? 0 } else { 0 }
        if what == "x25519" {
            show(@x25519(@given(words[1]) + 16, @given(words[2]) + 16), 32)
        } else if what == "again" {
            let mut secret = @scratch(32)
            @fill(secret, 0, 32)
            @store_byte(secret, 9)
            let mut point = secret
            for i in 0..size {
                let next = @x25519(secret, point)
                point = secret
                secret = next
            }
            show(secret, 32)
        } else if what == "start" || what == "times" || what == "share" {
            let c = @curve(size)
            let given = if what == "start" { 0 } else { @given(words[3]) }
            let point = if what == "start" { @load(c + 32) } else { @curve_point(c, given + 16, @load(given + 8)) }
            if point == 0 {
                print("no point")
                continue
            }
            let result = @curve_bytes(c, @curve_times(c, @given(words[2]) + 16, point), what != "share")
            if result == 0 { print("none") } else { show(result, if what == "share" { size } else { size * 2 + 1 }) }
        } else if what == "compare" {
            // Once more than the last is nothing, so this is right when both add up to nothing or to what doubling gives.
            let c = @curve(size)
            let start = @load(c + 32)
            let point = @curve_times(c, @given(words[2]) + 16, start)
            let bytes = @curve_bytes(c, point, true)
            let first = @curve_bytes(c, start, true)
            let sum = @scratch(400)
            @curve_add(c, sum, point, start)
            let twice = @scratch(400)
            @curve_double(c, twice, start)
            let third = @scratch(400)
            @curve_add(c, third, twice, start)
            let isSameX = @same_bytes(bytes, first, size + 1)
            let isRight = if words[2].endsWith("01") {
                @same_bytes(bytes, first, size * 2 + 1) && @same_bytes(@curve_bytes(c, sum, true), @curve_bytes(c, twice, true), size * 2 + 1)
            } else if words[2].endsWith("02") {
                @same_bytes(bytes, @curve_bytes(c, twice, true), size * 2 + 1) && @same_bytes(@curve_bytes(c, sum, true), @curve_bytes(c, third, true), size * 2 + 1)
            } else {
                isSameX && !@same_bytes(bytes, first, size * 2 + 1) && @curve_bytes(c, sum, true) == 0
            }
            print(if isRight { "as openssl" } else { "wrong" })
        } else if what == "ecdsa" {
            let key = @given(words[2])
            let hash = @given(words[3])
            let r = @given(words[4])
            let s = @given(words[5])
            print(if @ecdsa(size, key + 16, @load(key + 8), hash + 16, @load(hash + 8), r + 16, @load(r + 8), s + 16, @load(s + 8)) { "yes" } else { "no" })
        } else {
            let key = @given(words[1])
            let power = @given(words[2])
            let hash = @given(words[3])
            let from = @given(words[4])
            let isRight = if what == "plain" {
                @rsa_plain(key + 16, @load(key + 8), power + 16, @load(power + 8), hash + 16, @load(hash + 8), from + 16, @load(from + 8))
            } else {
                @rsa_pss(key + 16, @load(key + 8), power + 16, @load(power + 8), hash + 16, @load(hash + 8), from + 16, @load(from + 8))
            }
            print(if isRight { "yes" } else { "no" })
        }
    }
    PEP, ['hash', 'cipher', 'keys', 'program'], implode("\n", $questions) . "\n");
same('the program ends well', ['', 0], [$errors, $status]);
foreach (explode("\n", rtrim($output, "\n")) as $index => $line) {
    same($names[$index] ?? 'too much', $answers[$index] ?? null, $line);
}
same('an answer to each question', count($questions), $index + 1);
