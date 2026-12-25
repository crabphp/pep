<?php

declare(strict_types=1);

// The hashes and ciphers of src/std/cipher.pep: with the examples of the documents that define them, and against PHP.

require __DIR__ . '/../support.php';

/** A question to the program below: what to do and what with, all but the first and plain numbers in hexadecimal. */
$questions = $answers = $names = [];
$ask = static function (string $name, string $answer, string|int ...$words) use (&$questions, &$answers, &$names): void {
    // A dash stands for nothing.
    $questions[] = implode(' ', array_map(static fn(string|int $word): string => $word === '' ? '-' : (string) $word, $words));
    $answers[] = $answer;
    $names[] = $name;
};
$random = static fn(int $length): string => $length === 0 ? '' : random_bytes($length);
$hex = static fn(string $text): string => str_replace([' ', "\n"], '', $text);

// FIPS 180-4.
foreach (['', 'abc', 'abcdbcdecdefdefgefghfghighijhijkijkljklmklmnlmnomnopnopq', 'abcdefghbcdefghicdefghijdefghijkefghijklfghijklmghijklmnhijklmnoijklmnopjklmnopqklmnopqrlmnopqrsmnopqrstnopqrstu', str_repeat('a', 100_000)] as $text) {
    foreach (['sha256' => 32, 'sha384' => 48, 'sha512' => 64] as $kind => $size) {
        $ask("{$kind} of an example", hash($kind, $text), 'hash', $size, bin2hex($text));
    }
}
$ask('SHA-384 of abc, as the document says it', 'cb00753f45a35e8bb5a03d699ac65007272c32ab0eded1631a8b605a43ff5bed8086072ba1e7cc2358baeca134c825a7', 'hash', 48, bin2hex('abc'));
$ask('SHA-512 of abc, as the document says it', 'ddaf35a193617abacc417349ae20413112e6fa4e89a97ea20a9eeee64b55d39a2192992a274fc1a836ba3c23a3feebbd454d4423643ce80e2a9ac94fa54ca49f', 'hash', 64, bin2hex('abc'));
for ($length = 0; $length < 300; $length++) {
    $text = $random($length);
    $key = $random(mt_rand(0, 200));
    foreach (['sha256' => 32, 'sha384' => 48, 'sha512' => 64] as $kind => $size) {
        $ask("{$kind} of {$length} bytes", hash($kind, $text), 'hash', $size, bin2hex($text));
        $ask("HMAC with {$kind} of {$length} bytes", hash_hmac($kind, $text, $key), 'hmac', $size, bin2hex($key), bin2hex($text));
    }
}

// HKDF: RFC 5869, A.1 to A.3.
$okm = '3cb25f25faacd57a90434f64d0362f2a2d2d0a90cf1a5a4c5db02d56ecc4c5bf34007208d5b887185865';
$prk = '077709362c2e32df0ddc3f0dc47bba6390b6c73bb50f9c3122ec844ad7c2b3e5';
$ask('HKDF A.1, the first step', $prk, 'hmac', 32, '000102030405060708090a0b0c', str_repeat('0b', 22));
$ask('HKDF A.1', $okm, 'hkdf', 32, $prk, 'f0f1f2f3f4f5f6f7f8f9', 42);
$ask('HKDF A.3', '8da4e775a563c18f715f802a063c5a31b8a11f5c5ee1879ec3454e5f3c738d2d9d201395faa4b61a96c8', 'hkdf', 32, '19ef24a32c717b167f33a91d6f648bdf96596776afdb6377ac434c1c293ccb04', '', 42);
for ($i = 0; $i < 40; $i++) {
    [$secret, $salt, $info, $size, $kind, $count] = [$random(32), $random(mt_rand(1, 40)), $random(mt_rand(0, 60)), ...[[32, 'sha256'], [48, 'sha384']][$i % 2], mt_rand(1, 100)];
    $ask("HKDF {$i}", bin2hex(hash_hkdf($kind, $secret, $count, $info, $salt)), 'hkdf', $size, hash_hmac($kind, $secret, $salt), bin2hex($info), $count);
}

// AES: FIPS 197, C.1 and C.3.
$ask('AES-128', '69c4e0d86a7b0430d8cdb78070b4c55a', 'block', '000102030405060708090a0b0c0d0e0f', '00112233445566778899aabbccddeeff');
$ask('AES-256', '8ea2b7ca516745bfeafc49904b496089', 'block', '000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f', '00112233445566778899aabbccddeeff');

// GCM: the examples of McGrew and Viega that NIST took over, 1 to 4 and 13 to 16.
$key = 'feffe9928665731c6d6a8f9467308308';
$plain = 'd9313225f88406e5a55909c5aff5269a86a7a9531534f7da2e4c303d8a318a721c3c0c95956809532fcf0e2449a6b525b16aedf5aa0de657ba637b391aafd255';
$about = 'feedfacedeadbeeffeedfacedeadbeefabaddad2';
foreach ([
    1 => [str_repeat('0', 32), str_repeat('0', 24), '', '', '58e2fccefa7e3061367f1d57a4e7455a'],
    2 => [str_repeat('0', 32), str_repeat('0', 24), '', str_repeat('0', 32), '0388dace60b6a392f328c2b971b2fe78ab6e47d42cec13bdf53a67b21257bddf'],
    3 => [$key, 'cafebabefacedbaddecaf888', '', $plain, '42831ec2217774244b7221b784d0d49ce3aa212f2c02a4e035c17e2329aca12e21d514b25466931c7d8f6a5aac84aa051ba30b396a0aac973d58e091473f59854d5c2af327cd64a62cf35abd2ba6fab4'],
    4 => [$key, 'cafebabefacedbaddecaf888', $about, substr($plain, 0, 120), '42831ec2217774244b7221b784d0d49ce3aa212f2c02a4e035c17e2329aca12e21d514b25466931c7d8f6a5aac84aa051ba30b396a0aac973d58e0915bc94fbc3221a5db94fae95ae7121a47'],
    13 => [str_repeat('0', 64), str_repeat('0', 24), '', '', '530f8afbc74536b9a963b4f1c4cb738b'],
    14 => [str_repeat('0', 64), str_repeat('0', 24), '', str_repeat('0', 32), 'cea7403d4d606b6e074ec5d3baf39d18d0d1c8a799996bf0265b98b5d48ab919'],
    15 => [$key . $key, 'cafebabefacedbaddecaf888', '', $plain, '522dc1f099567d07f47f37a32a84427d643a8cdcbfe5c0c97598a2bd2555d1aa8cb08e48590dbb3da7b08b1056828838c5f61e6393ba7a0abcc9f662898015adb094dac5d93471bdec1a502270e3cc6c'],
    16 => [$key . $key, 'cafebabefacedbaddecaf888', $about, substr($plain, 0, 120), '522dc1f099567d07f47f37a32a84427d643a8cdcbfe5c0c97598a2bd2555d1aa8cb08e48590dbb3da7b08b1056828838c5f61e6393ba7a0abcc9f66276fc6ece0f4e1768cddf8853bb2d551b'],
] as $number => [$with, $nonce, $more, $text, $answer]) {
    $ask("GCM {$number}", $answer, 'lock', 1, $with, $nonce, $more, $text);
    $ask("GCM {$number}, opened", 'yes ' . $text, 'open', 1, $with, $nonce, $more, $answer);
}

// RFC 8439, 2.3.2 and 2.8.2.
$ask('ChaCha20, one block', '10f1e7e4d13b5915500fdd1fa32071c4c7d1f4c733c068030422aa9ac3d46c4ed2826446079faa0914c2d705d98b02a2b5129cd1de164eb9cbd083e8a2503c4e', 'chacha', '000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f', '000000090000004a00000000');
$sunscreen = bin2hex("Ladies and Gentlemen of the class of '99: If I could offer you only one tip for the future, sunscreen would be it.");
$answer = $hex('d31a8d34648e60db7b86afbc53ef7ec2 a4aded51296e08fea9e2b5a736ee62d6 3dbea45e8ca9671282fafb69da92728b 1a71de0a9e060b2905d6a5b67ecd3b36 92ddbd7f2d778b8c9803aee328091b58 fab324e4fad675945585808b4831d7bc 3ff4def08e4b7a9de576d26586cec64b 6116 1ae10b594f09e26a7e902ecbd0600691');
$ask('ChaCha20-Poly1305', $answer, 'lock', 0, '808182838485868788898a8b8c8d8e8f909192939495969798999a9b9c9d9e9f', '070000004041424344454647', '50515253c0c1c2c3c4c5c6c7', $sunscreen);

// All lengths around whole blocks, and longer ones, against OpenSSL and libsodium; and each with one bit that is wrong.
$ciphers = [['aes-128-gcm', 16, 1], ['aes-256-gcm', 32, 1], ['chacha20-poly1305', 32, 0]];
for ($i = 0; $i < 900; $i++) {
    [$cipher, $size, $isAes] = $ciphers[$i % 3];
    $length = $i < 700 ? intdiv($i, 3) : mt_rand(0, 20_000);
    // Bytes that are all 255 or 0 make the largest and smallest sums in Poly1305 and GHASH.
    $make = static fn(int $length): string => match (mt_rand(0, 5)) {
        0 => str_repeat("\xff", $length),
        1 => str_repeat("\0", $length),
        default => $length === 0 ? '' : random_bytes($length),
    };
    [$with, $nonce, $more, $text] = [$make($size), $make(12), $make(mt_rand(0, 40)), $make($length)];
    if ($isAes === 0) {
        $locked = sodium_crypto_aead_chacha20poly1305_ietf_encrypt($text, $more, $nonce, $with);
    } else {
        $locked = openssl_encrypt($text, $cipher, $with, OPENSSL_RAW_DATA, $nonce, $tag, $more) . $tag;
    }
    $words = [$isAes, bin2hex($with), bin2hex($nonce), bin2hex($more)];
    $ask("{$cipher} of {$length} bytes", bin2hex($locked), 'lock', ...[...$words, bin2hex($text)]);
    $ask("{$cipher} of {$length} bytes, opened", 'yes ' . bin2hex($text), 'open', ...[...$words, bin2hex($locked)]);
    $at = mt_rand(0, strlen($locked) - 1);
    $locked[$at] = chr(ord($locked[$at]) ^ (1 << mt_rand(0, 7)));
    $ask("{$cipher} of {$length} bytes, damaged", 'no', 'open', ...[...$words, bin2hex($locked)]);
}
// Sums that end just below and just above 2^130 - 5.
for ($i = 0; $i < 300; $i++) {
    $text = random_bytes(16 * mt_rand(1, 3));
    $with = random_bytes(32);
    $more = str_repeat("\xff", 16 * mt_rand(0, 2));
    $ask("Poly1305 {$i}", bin2hex(sodium_crypto_aead_chacha20poly1305_ietf_encrypt($text, $more, str_repeat("\0", 12), $with)), 'lock', 0, bin2hex($with), str_repeat('0', 24), bin2hex($more), bin2hex($text));
}

[$output, $errors, $status] = raw(<<<'PEP'
    // The bytes that a word of a question stands for, as a text.
    fn @given(word: string): int { @word(if word == "-" { "" } else { word.fromHex() ?? "" }) }
    for line in program.input().lines() {
        let words = line.split(" ")
        let what = words[0]
        if what == "hash" {
            let size = words[1].toInt() ?? 0
            let text = @given(words[2])
            let shown: string = @value(@hex_text(@digest(size, text + 16, @load(text + 8)), size))
            print(shown)
        } else if what == "hmac" {
            let size = words[1].toInt() ?? 0
            let key = @given(words[2])
            let text = @given(words[3])
            let shown: string = @value(@hex_text(@hmac(size, key + 16, @load(key + 8), text + 16, @load(text + 8)), size))
            print(shown)
        } else if what == "hkdf" {
            let about = @given(words[3])
            let count = words[4].toInt() ?? 0
            let shown: string = @value(@hex_text(@hkdf_expand(words[1].toInt() ?? 0, @given(words[2]) + 16, about + 16, @load(about + 8), count), count))
            print(shown)
        } else if what == "block" {
            let key = @given(words[1])
            let k = @cipher(true, key + 16, @load(key + 8))
            let block = @scratch(64)
            // The same in all four places, of which the last is shown.
            for i in 0..4 { @copy(block + i * 16, @given(words[2]) + 16, 16) }
            @aes_blocks(k, block)
            let shown: string = @value(@hex_text(block + 48, 16))
            print(shown)
        } else if what == "chacha" {
            let k = @cipher(false, @given(words[1]) + 16, 32)
            let block = @scratch(64)
            @chacha_block(k + 64, 1, @given(words[2]) + 16, block)
            let shown: string = @value(@hex_text(block, 64))
            print(shown)
        } else {
            let key = @given(words[2])
            let k = @cipher(words[1] == "1", key + 16, @load(key + 8))
            let nonce = @given(words[3]) + 16
            let about = @given(words[4])
            let text = @given(words[5])
            let length = @load(text + 8)
            let tag = @scratch(16)
            if what == "lock" {
                let to = @scratch(length)
                @crypt(k, true, nonce, about + 16, @load(about + 8), text + 16, length, to, tag)
                let shown: string = @value(@hex_text(to, length))
                let proof: string = @value(@hex_text(tag, 16))
                print(shown + proof)
            } else {
                // Right where it is.
                @crypt(k, false, nonce, about + 16, @load(about + 8), text + 16, length - 16, text + 16, tag)
                let shown: string = @value(@hex_text(text + 16, length - 16))
                print(if @same_bytes(tag, text + 16 + length - 16, 16) { "yes " + shown } else { "no" })
            }
        }
    }
    PEP, ['hash', 'cipher', 'program'], implode("\n", $questions) . "\n");
same('the program ends well', ['', 0], [$errors, $status]);
foreach (explode("\n", rtrim($output, "\n")) as $index => $line) {
    same($names[$index] ?? 'too much', $answers[$index] ?? null, $line);
}
same('an answer to each question', count($questions), $index + 1);
