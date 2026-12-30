<?php

declare(strict_types=1);

namespace Pep\Arm64;

/** Alternate entries for the portable routines in std/cipher.pep. */
final class Crypto
{
    private const int AES = 1 << 3;
    private const int PMULL = 1 << 4;
    private const int SHA2 = 1 << 6;

    /** Fall through to the ordinary Pep body when an extension is missing. */
    public static function entry(Assembler $a, string $name, string $noMemory): void
    {
        $mask = match ($name) {
            '@aes_blocks' => self::AES,
            '@times_bits' => self::PMULL,
            '@quick_sha256' => self::SHA2,
        };
        self::test($a, $mask);
        $a->b($plain = $a->unique(), 'eq');
        if ($mask === self::AES) {
            self::aes($a);
        } elseif ($mask === self::SHA2) {
            self::sha256($a, $noMemory);
        } else {
            $a->word(0x9e670000); // fmov d0,x0
            $a->word(0x9e670021); // fmov d1,x1
            $a->word(0x0ee1e000); // pmull v0.1q,v0.1d,v1.1d
            $a->word(0x9e660000); // fmov x0,d0
        }
        $a->ret();
        $a->label($plain);
    }

    private static function test(Assembler $a, int $mask): void
    {
        $a->number(16, $mask);
        $a->op('&', 16, 27, 16);
        $a->cmp(16);
    }

    /** @aes_keys writes four identical keys for each round. AESE takes
     * the first copy as bytes, so leave them unsliced on that path. */
    public static function sliceKey(Assembler $a): void
    {
        self::test($a, self::AES);
        $a->b($skip = $a->unique(), 'ne');
        $a->call('fn @aes_slice');
        $a->label($skip);
    }

    private static function aes(Assembler $a): void
    {
        $a->memory('ldr', 2, 0);
        $a->add(0, 0, 128);
        for ($i = 0; $i < 4; $i++) {
            $a->memory('ldrq', $i, 1, 16 * $i);
        }
        $a->label('aes.round');
        $a->memory('ldrq', 4, 0);
        $a->add(0, 0, 64);
        for ($i = 0; $i < 4; $i++) {
            $a->word(0x4e284880 | $i); // aese vi.16b,v4.16b
        }
        $a->add(2, 2, -1);
        $a->cmp(2);
        $a->b('aes.last', 'eq');
        for ($i = 0; $i < 4; $i++) {
            $a->word(0x4e286800 | $i << 5 | $i); // aesmc
        }
        $a->b('aes.round');
        $a->label('aes.last');
        $a->memory('ldrq', 4, 0);
        for ($i = 0; $i < 4; $i++) {
            $a->word(0x6e241c00 | $i << 5 | $i); // eor
            $a->memory('strq', $i, 1, 16 * $i);
        }
    }

    /** SHA256H and SHA256H2 consume four rounds at once. v0,v1 hold the
     * working state, v2,v3 its initial value, v4..v7 the rolling schedule. */
    private static function sha256(Assembler $a, string $noMemory): void
    {
        // FIPS 180-4, sections 4.2.2 and 5.3.3, in lane order.
        $a->text(2, pack('V*',
            0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19,
            0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
            0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
            0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
            0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
            0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
            0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
            0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
            0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2
        ));
        $a->memory('ldrq', 0, 2);
        $a->memory('ldrq', 1, 2, 16);
        // Read full blocks in place. Pad only the last one or two on the stack.
        $a->add(31, 31, -128);
        $a->number(3, 63);
        $a->op('&', 3, 1, 3);
        $a->op('-', 5, 1, 3);
        $a->op('+', 5, 0, 5); // first byte of tail
        $a->number(6, 64);
        $a->test(3, 56);
        $a->b('sha.short', 'lo');
        $a->number(6, 128);
        $a->label('sha.short');
        $a->add(7, 31, 0);
        for ($i = 0; $i < 128; $i += 8) {
            $a->memory('str', 31, 31, $i);
        }
        $a->mov(8, 5);
        $a->label('sha.tail');
        $a->cmp(3);
        $a->b('sha.length', 'eq');
        $a->memory('ldrb', 4, 8);
        $a->memory('strb', 4, 7);
        $a->add(8, 8, 1);
        $a->add(7, 7, 1);
        $a->add(3, 3, -1);
        $a->b('sha.tail');
        $a->label('sha.length');
        $a->number(4, 128);
        $a->memory('strb', 4, 7);
        $a->number(4, 3);
        $a->op('<<', 4, 1, 4);
        $a->word(0xdac00c84); // rev x4,x4
        $a->add(7, 31, 0);
        $a->op('+', 7, 7, 6);
        $a->memory('str', 4, 7, -8);
        $a->label('sha.block');
        $a->cmp(0, 5);
        $a->b('sha.read', 'ne');
        $a->add(0, 31, 0);
        $a->label('sha.read');
        $a->word(0x4ea01c02); // mov v2.16b,v0.16b
        $a->word(0x4ea11c23);
        for ($i = 4; $i < 8; $i++) {
            $a->memory('ldrq', $i, 0, ($i - 4) * 16);
            $a->word(0x6e200800 | $i << 5 | $i); // rev32
        }
        for ($i = 0; $i < 16; $i++) {
            $w = 4 + ($i & 3);
            $a->memory('ldrq', 10, 2, 32 + $i * 16);
            $a->word(0x4eaa8409 | $w << 5); // add v9.4s,vw.4s,v10.4s
            $a->word(0x4ea01c08); // preserve abcd for SHA256H2
            $a->word(0x5e094020);
            $a->word(0x5e095101);
            if ($i < 12) {
                $a->word(0x5e282800 | (4 + (($i + 1) & 3)) << 5 | $w); // sha256su0
                $a->word(0x5e006000 | (4 + (($i + 3) & 3)) << 16 | (4 + (($i + 2) & 3)) << 5 | $w); // sha256su1
            }
        }
        $a->word(0x4ea28400);
        $a->word(0x4ea38421);
        $a->add(0, 0, 64);
        $a->cmp(0, 7);
        $a->b('sha.block', 'ne');
        $a->add(31, 31, 128);
        $a->memory('ldr', 0, 28);
        $a->add(1, 0, 32);
        $a->memory('ldr', 2, 28, 48 * 8);
        $a->cmp(1, 2);
        $a->b($noMemory, 'hi');
        $a->memory('str', 1, 28);
        $a->word(0x6e200800);
        $a->word(0x6e200821);
        $a->memory('strq', 0, 0);
        $a->memory('strq', 1, 0, 16);
    }
}
