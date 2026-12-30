<?php

declare(strict_types=1);

namespace Pep\Arm64;

/** All offsets in bytes. x16 and x17 are private to expansions. */
final class Assembler
{
    public const array CONDITIONS = ['eq', 'ne', 'hs', 'lo', 'mi', 'pl', 'vs', 'vc', 'hi', 'ls', 'ge', 'lt', 'gt', 'le'];
    public const array BINARY = [
        '+' => 0x8b000000, '-' => 0xcb000000, 'adds' => 0xab000000, 'subs' => 0xeb000000,
        '*' => 0x9b007c00, 'smulh' => 0x9b407c00, 'umulh' => 0x9bc07c00,
        '/' => 0x9ac00c00, 'udiv' => 0x9ac00800, 'adc' => 0x9a000000,
        '&' => 0x8a000000, '|' => 0xaa000000, '^' => 0xca000000,
        '<<' => 0x9ac02000, '>>' => 0x9ac02800, 'lsr' => 0x9ac02400,
        'f+' => 0x1e602800, 'f-' => 0x1e603800, 'f*' => 0x1e600800, 'f/' => 0x1e601800,
    ];

    /** Single-purpose instructions used by the runtime. The oracle assembles
     * each spelling independently, including the optional extensions. */
    public const array FIXED = [
        'add x2,x28,x0,lsl #3' => 0x8b000f82,
        'add x0,x0,x1,lsl #3' => 0x8b010c00,
        'and x1,x1,#255' => 0x92401c21,
        'and x1,x1,#-8' => 0x927df021,
        'ldrh w7,[x6,x8,lsl #1]' => 0x786878c7,
        'msub x6,x5,x4,x0' => 0x9b0480a6,
        'adcs x0,x0,x0' => 0xba000000,
        'clz x0,x0' => 0xdac01000,
        'svc #0' => 0xd4000001,
        'brk #0' => 0xd4200000,
        'blr x2' => 0xd63f0040,
        'blr x16' => 0xd63f0200,
        'br x16' => 0xd61f0200,
        'dmb ishld' => 0xd50339bf,
        'dmb ish' => 0xd5033bbf,
        'clrex' => 0xd5033f5f,
        'ldaxr x3,[x0]' => 0xc85ffc03,
        'stlxr w4,x2,[x0]' => 0xc804fc02,
        'scvtf d0,x0' => 0x9e620000,
        'fcvtzs x0,d0' => 0x9e780000,
        'fmov d0,x0' => 0x9e670000,
        'fmov d1,x1' => 0x9e670021,
        'fmov x0,d0' => 0x9e660000,
        'fcmp d0,d1' => 0x1e612000,
        'fabs d0,d0' => 0x1e60c000,
        'fneg d0,d0' => 0x1e614000,
        'fsqrt d0,d0' => 0x1e61c000,
        'frinta d0,d0' => 0x1e664000,
        'frintm d0,d0' => 0x1e654000,
        'frintp d0,d0' => 0x1e64c000,
        'pmull v0.1q,v0.1d,v1.1d' => 0x0ee1e000,
        'rbit x0,x0' => 0xdac00000,
        'rev x4,x4' => 0xdac00c84,
        'sha256h q0,q1,v9.4s' => 0x5e094020,
        'sha256h2 q1,q8,v9.4s' => 0x5e095101,
        'mov v2.16b,v0.16b' => 0x4ea01c02,
        'mov v3.16b,v1.16b' => 0x4ea11c23,
        'mov v8.16b,v0.16b' => 0x4ea01c08,
        'add v0.4s,v0.4s,v2.4s' => 0x4ea28400,
        'add v1.4s,v1.4s,v3.4s' => 0x4ea38421,
        'dup v1.16b,w1' => 0x4e010c21,
        'cmeq v2.16b,v0.16b,v1.16b' => 0x6e218c02,
        'umaxv b2,v2.16b' => 0x6e30a842,
        'umov w4,v2.b[0]' => 0x0e013c44,
        'movi v1.16b,#32' => 0x4f01e401,
        'movi v3.16b,#34' => 0x4f01e443,
        'movi v3.16b,#127' => 0x4f03e7e3,
        'movi v4.16b,#92' => 0x4f02e784,
        'cmhi v2.16b,v1.16b,v0.16b' => 0x6e203422,
        'cmeq v5.16b,v0.16b,v3.16b' => 0x6e238c05,
        'cmeq v6.16b,v0.16b,v4.16b' => 0x6e248c06,
        'orr v2.16b,v2.16b,v5.16b' => 0x4ea51c42,
        'orr v2.16b,v2.16b,v6.16b' => 0x4ea61c42,
        'cmeq v0.16b,v0.16b,v1.16b' => 0x6e218c00,
        'uminv b0,v0.16b' => 0x6e31a800,
        'umov w4,v0.b[0]' => 0x0e013c04,
        'rev32 v0.16b,v0.16b' => 0x6e200800,
        'rev32 v1.16b,v1.16b' => 0x6e200821,
        'blr x8' => 0xd63f0100,
    ];

    public function fixed(string $instruction): void
    {
        $this->word(self::FIXED[$instruction]);
    }

    /** Base word followed by the bit position of each varying register. */
    public const array SPECIAL = [
        'aese' => [0x4e284880, 0],
        'aesmc' => [0x4e286800, 0, 5],
        'eor' => [0x6e241c00, 0, 5],
        'rev32' => [0x6e200800, 0, 5],
        'add4s' => [0x4eaa8409, 5],
        'sha256su0' => [0x5e282800, 0, 5],
        'sha256su1' => [0x5e006000, 0, 5, 16],
        'left' => [0x9e670000, 5],
        'right' => [0x9e670001, 5],
        'result' => [0x9e660000, 0],
        'ccmp' => [0xfa4003e0, 16],
        'msub' => [0x9b008040, 0, 16, 10],
        'sign' => [0xeb80fc5f, 16],
    ];

    public function special(string $op, int ...$registers): void
    {
        $fields = self::SPECIAL[$op];
        $word = $fields[0];
        foreach ($registers as $index => $register) {
            $word |= $register << $fields[$index + 1];
        }
        $this->word($word);
    }

    private string $code = '';
    private string $data = '';
    private array $labels = [];
    private array $texts = [];
    private array $words = [];
    private array $addresses = [];
    private array $branches = [];
    private int $next = 0;

    public function word(int $instruction): void
    {
        $this->code .= pack('V', $instruction);
    }

    public function op(string $op, int $to, int $left, int $right): void
    {
        $this->word(self::BINARY[$op] | $right << 16 | $left << 5 | $to);
    }

    public function mov(int $to, int $from): void
    {
        if ($to !== $from) {
            $this->op('|', $to, 31, $from);
        }
    }

    public function number(int $to, int $n): void
    {
        $negative = $n < 0;
        $first = true;
        for ($shift = 0; $shift < 64; $shift += 16) {
            $part = ($n >> $shift) & 65535;
            if ($part === ($negative ? 65535 : 0) && (!$first || $shift < 48)) {
                continue;
            }
            // movn or movz, then movk for the remaining halfwords.
            $base = $first ? ($negative ? 0x92800000 : 0xd2800000) : 0xf2800000;
            $this->word($base | $shift << 17 | ($first && $negative ? 65535 - $part : $part) << 5 | $to);
            $first = false;
        }
    }

    /** Register 31 means sp here and as an address base. */
    public function add(int $to, int $base, int $offset, bool $flags = false): void
    {
        if (abs($offset) <= 4095) {
            $this->word(($offset < 0 ? 0xd1000000 : 0x91000000) | ($flags ? 0x20000000 : 0) | abs($offset) << 10 | $base << 5 | $to);
        } else {
            $this->number(16, $offset);
            $this->word(0x8b306000 | ($flags ? 0x20000000 : 0) | $base << 5 | $to); // add ..., x16, uxtx
        }
    }

    public function memory(string $kind, int $r, int $base, int $offset = 0): void
    {
        [$opcode, $scale] = match ($kind) {
            'ldr' => [0xf9400000, 3], 'str' => [0xf9000000, 3],
            'ldrb' => [0x39400000, 0], 'strb' => [0x39000000, 0],
            'ldrw' => [0xb9400000, 2], 'strw' => [0xb9000000, 2],
            'ldrq' => [0x3dc00000, 4], 'strq' => [0x3d800000, 4],
        };
        $units = $offset >> $scale;
        if ($units < 0 || $units > 4095 || $units << $scale !== $offset) {
            if ($offset >= -256 && $offset <= 255) {
                $this->word(($opcode ^ 0x01000000) | ($offset & 511) << 12 | $base << 5 | $r);
                return;
            }
            $this->add(17, $base, $offset);
            $base = 17;
            $units = 0;
        }
        $this->word($opcode | $units << 10 | $base << 5 | $r);
    }

    public function cmp(int $left, int $right = 31): void
    {
        $this->op('subs', 31, $left, $right);
    }

    public function test(int $left, int $n): void
    {
        if (abs($n) <= 4095) {
            $this->word(($n < 0 ? 0xb100001f : 0xf100001f) | abs($n) << 10 | $left << 5);
        } else {
            $this->number(16, $n);
            $this->cmp($left, 16);
        }
    }

    public static function condition(string $name): int
    {
        $code = array_search($name, self::CONDITIONS, true);
        return $code === false ? throw new \LogicException($name) : $code;
    }

    public function set(int $to, string $condition): void
    {
        $this->word(0x9a9f07e0 | (self::condition($condition) ^ 1) << 12 | $to);
    }

    public function unique(): string
    {
        return '.' . $this->next++;
    }

    public function label(string $name): void
    {
        if (isset($this->labels[$name])) {
            throw new \LogicException("Duplicate label $name");
        }
        $this->labels[$name] = strlen($this->code);
    }

    public function b(string $name, string $condition = ''): void
    {
        $this->branches[strlen($this->code)] = [$name, $condition];
        $this->word(0);
    }

    public function call(string $name): void
    {
        $this->b($name, 'link');
    }

    public function ret(): void
    {
        $this->word(0xd65f03c0);
    }

    public function syscall(int $number): void
    {
        $this->number(8, $number);
        $this->word(0xd4000001);
    }

    public function text(int $to, string $text): void
    {
        if (!isset($this->texts[$text])) {
            $this->data .= str_repeat("\0", -strlen($this->data) & 7);
            $this->texts[$text] = strlen($this->data);
            $this->data .= $text;
        }
        $this->address($to, $this->texts[$text]);
    }

    public function function(int $to, string $name, bool $indirect): void
    {
        if ($indirect && !isset($this->words[$name])) {
            $this->data .= str_repeat("\0", -strlen($this->data) & 7);
            $this->words[$name] = strlen($this->data);
            $this->data .= pack('P', 0);
        }
        $this->address($to, $indirect ? $this->words[$name] : $name);
    }

    /** Code and read-only data lie below Layout::MEMORY. Two moves reach either. */
    private function address(int $to, int|string $target): void
    {
        $this->addresses[strlen($this->code)] = [$to, $target];
        $this->word(0);
        $this->word(0);
    }

    private static function absolute(int $r, int $address): string
    {
        return pack('VV', 0xd2800000 | ($address & 65535) << 5 | $r, 0xf2a00000 | ($address >> 16) << 5 | $r);
    }

    /** Widen only branches that need it. Inserting one can move another out of range. */
    public function link(int $base, int $gap): array
    {
        $extra = [];
        do {
            $changed = false;
            $shift = [0 => 0];
            foreach ($extra as $at => $bytes) {
                $shift[$at + 4] = end($shift) + $bytes;
            }
            $positions = array_keys($shift);
            $offset = static function (int $pc) use ($shift, $positions): int {
                // A generated reader with thousands of fields may have as
                // many long branches. Find the last insertion before pc.
                $lo = 0;
                $hi = count($positions);
                while ($lo + 1 < $hi) {
                    $mid = ($lo + $hi) >> 1;
                    if ($positions[$mid] <= $pc) {
                        $lo = $mid;
                    } else {
                        $hi = $mid;
                    }
                }
                return $pc + $shift[$positions[$lo]];
            };
            foreach ($this->branches as $at => [$label, $kind]) {
                $dest = $this->labels[$label] ?? throw new \LogicException("Missing label $label");
                $d = $offset($dest) - $offset($at);
                $skip = $kind !== '' && $kind !== 'link' && ($d < -1048576 || $d >= 1048576) ? 4 : 0;
                $size = $skip + ($d - $skip < -134217728 || $d - $skip >= 134217728 ? 8 : 0);
                if ($size > ($extra[$at] ?? 0)) {
                    $extra[$at] = $size;
                    $changed = true;
                }
            }
            ksort($extra);
        } while ($changed);

        $patches = [];
        foreach ($this->branches as $at => [$label, $kind]) {
            $target = $offset($this->labels[$label]);
            $d = ($target - $offset($at)) >> 2;
            $bytes = $extra[$at] ?? 0;
            $prefix = '';
            if ($kind !== '' && $kind !== 'link') {
                $cc = self::condition($kind);
                if (!$bytes) {
                    $patches[$at] = pack('V', 0x54000000 | ($d & 0x7ffff) << 5 | $cc);
                    continue;
                }
                $prefix = pack('V', 0x54000000 | (1 + ($bytes >> 2)) << 5 | ($cc ^ 1));
                $d--;
            }
            $call = $kind === 'link';
            $patches[$at] = $prefix . ($bytes >= 8
                ? self::absolute(16, $base + $target) . pack('V', $call ? 0xd63f0200 : 0xd61f0200)
                : pack('V', ($call ? 0x94000000 : 0x14000000) | ($d & 0x3ffffff)));
        }
        $data = $this->data;
        foreach ($this->words as $label => $at) {
            $data = substr_replace($data, pack('P', $base + $offset($this->labels[$label])), $at, 8);
        }
        $start = $base + $offset(strlen($this->code)) + $gap;
        foreach ($this->addresses as $at => [$r, $target]) {
            $patches[$at] = self::absolute($r, is_int($target) ? $start + $target : $base + $offset($this->labels[$target]));
        }
        ksort($patches);
        $code = '';
        $from = 0;
        foreach ($patches as $at => $patch) {
            $code .= substr($this->code, $from, $at - $from) . $patch;
            $from = $at + (isset($this->addresses[$at]) ? 8 : 4);
        }
        return [$code . substr($this->code, $from), $data];
    }
}
