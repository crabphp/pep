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
    public function add(int $to, int $base, int $offset): void
    {
        if (abs($offset) <= 4095) {
            $this->word(($offset < 0 ? 0xd1000000 : 0x91000000) | abs($offset) << 10 | $base << 5 | $to);
        } else {
            $this->number(16, $offset);
            $this->word(0x8b306000 | $base << 5 | $to); // add ..., x16, uxtx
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
            $offset = static function (int $pc) use ($shift): int {
                foreach ($shift as $at => $bytes) {
                    if ($at > $pc) {
                        break;
                    }
                    $delta = $bytes;
                }
                return $pc + $delta;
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
