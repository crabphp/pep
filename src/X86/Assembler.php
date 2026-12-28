<?php

declare(strict_types=1);

namespace Pep\X86;

/** Collects machine code, and fills in the distances to labels and data at the end. */
final class Assembler
{
    /** @var array<string, string> Cached hex-to-bytes encodings for emit(). */
    private static array $hexBytes = [];

    private string $code = '';
    private string $data = '';

    /** @var array<string, int> */
    private array $labels = [];

    /** @var array<string, int> */
    private array $texts = [];

    /** @var list<array{int, string}> */
    private array $jumps = [];

    /** @var list<array{int, int}> */
    private array $reads = [];

    /** @var array<string, int> Where the address of a label is in the data. */
    private array $addresses = [];

    /** Instruction bytes, in hexadecimal. */
    public function emit(string $hex): void
    {
        $this->code .= self::$hexBytes[$hex] ??= pack('H*', str_replace(' ', '', $hex));
    }

    public function int32(int $value): void
    {
        $this->code .= pack('V', $value);
    }

    public function int64(int $value): void
    {
        $this->code .= pack('P', $value);
    }

    /** An instruction with two registers. $first is the one that the opcode calls a register. */
    public function registers(string $opcode, int $first, int $second, bool $wide = true): void
    {
        $this->prefix($opcode, $first, 0, $second, $wide);
        $this->code .= chr(0xC0 + (($first & 7) << 3) + ($second & 7));
    }

    /** An instruction with a register and what is in memory at another register and an offset. */
    public function memory(string $opcode, int $register, int $base, int $offset, bool $wide = true): void
    {
        $forceRex = !$wide && $opcode === '88' && $register > 3;
        $this->prefix($opcode, $register, 0, $base, $wide, $forceRex);
        $baseLow = $base & 7;
        $regBits = ($register & 7) << 3;
        if ($offset === 0 && $baseLow !== Registers::RBP) {
            $this->code .= chr($regBits + $baseLow);
            if ($baseLow === Registers::RSP) {
                $this->code .= "\x24";
            }
            return;
        }
        $short = $offset >= -128 && $offset <= 127;
        $this->code .= chr(($short ? 0x40 : 0x80) + $regBits + $baseLow);
        if ($baseLow === Registers::RSP) {
            $this->code .= "\x24";
        }
        $this->code .= $short ? pack('c', $offset) : pack('V', $offset);
    }

    /** The same with an item of a list: [list + index * 8 + 16]. */
    public function item(string $opcode, int $register, int $list, int $index, bool $wide = true): void
    {
        $this->prefix($opcode, $register, $index, $list, $wide);
        $this->code .= chr(0x44 + (($register & 7) << 3)) . chr(0xC0 + (($index & 7) << 3) + ($list & 7)) . "\x10";
    }

    /** The same with a fixed address. */
    public function absolute(string $opcode, int $register, int $address): void
    {
        $this->prefix($opcode, $register, 0, 0, true);
        $this->code .= chr(0x04 + (($register & 7) << 3)) . "\x25" . pack('V', $address);
    }

    /** The same with a word in a row of them that starts at a fixed address. */
    public function word(string $opcode, int $register, int $index, int $address): void
    {
        $this->prefix($opcode, $register, $index, 0, true);
        $this->code .= chr(0x04 + (($register & 7) << 3)) . chr(0xC5 + (($index & 7) << 3)) . pack('V', $address);
    }

    /** add (0), and (4), sub (5) or cmp (7) with a register and a number of at most 32 bits. */
    public function withNumber(int $operation, int $register, int $number): void
    {
        $short = $number >= -128 && $number <= 127;
        $this->registers($short ? '83' : '81', $operation, $register);
        $this->code .= $short ? pack('c', $number) : pack('V', $number);
    }

    public function multiply(int $result, int $value, int $by): void
    {
        $this->registers('69', $result, $value);
        $this->int32($by);
    }

    /** The prefix that says which registers are among the upper eight, and that the operation has 64 bits. */
    private function prefix(string $opcode, int $register, int $index, int $base, bool $wide, bool $forceRex = false): void
    {
        if (isset($opcode[2]) && $opcode[2] === ' ') {
            $lead = $opcode[0] . $opcode[1];
            if ($lead === '66' || $lead === 'F2' || $lead === 'F3') {
                // In front of the other prefix, or the processor reads another instruction.
                $this->code .= match ($lead) { '66' => "\x66", 'F2' => "\xF2", default => "\xF3" };
                $opcode = substr($opcode, 3);
            }
        }
        $prefix = 0x40 + ($wide ? 8 : 0) + ($register > 7 ? 4 : 0) + ($index > 7 ? 2 : 0) + ($base > 7 ? 1 : 0);
        if ($prefix !== 0x40 || $forceRex) {
            $this->code .= chr($prefix);
        }
        $this->code .= self::$hexBytes[$opcode] ??= pack('H*', str_replace(' ', '', $opcode));
    }

    public function label(string $name): void
    {
        if (isset($this->labels[$name])) {
            throw new \LogicException("Label {$name} is defined twice.");
        }
        $this->labels[$name] = strlen($this->code);
    }

    /** An instruction that ends in the 32-bit distance to a label. */
    public function jump(string $hex, string $label): void
    {
        $this->emit($hex);
        $this->jumps[] = [strlen($this->code), $label];
        $this->int32(0);
    }

    /** An instruction that ends in the 32-bit distance to a text in the data. */
    public function text(string $hex, string $text): void
    {
        if (!isset($this->texts[$text])) {
            $this->texts[$text] = strlen($this->data);
            $this->data .= $text;
        }
        $this->emit($hex);
        $this->reads[] = [strlen($this->code), $this->texts[$text]];
        $this->int32(0);
    }

    /** An SSE/register instruction reading RIP-relative data into $register (0..15). */
    public function textRegister(string $opcode, int $register, string $text): void
    {
        if (!isset($this->texts[$text])) {
            $this->texts[$text] = strlen($this->data);
            $this->data .= $text;
        }
        $this->prefix($opcode, $register, 0, 0, false);
        $this->code .= chr(0x05 + (($register & 7) << 3));
        $this->reads[] = [strlen($this->code), $this->texts[$text]];
        $this->int32(0);
    }

    /** An instruction that ends in the 32-bit distance to a word in the data, which has the address of a label in it. */
    public function addressOf(string $hex, string $label): void
    {
        if (!isset($this->addresses[$label])) {
            $this->data .= str_repeat("\0", -strlen($this->data) & 7);
            $this->addresses[$label] = strlen($this->data);
            $this->data .= pack('P', 0);
        }
        $this->emit($hex);
        $this->reads[] = [strlen($this->code), $this->addresses[$label]];
        $this->int32(0);
    }

    /** @return array{code: string, data: string} */
    public function link(int $codeAddress, int $dataAddress): array
    {
        $code = $this->code;
        foreach ($this->jumps as [$at, $label]) {
            $target = $this->labels[$label] ?? throw new \LogicException("No label {$label}.");
            self::patch($code, $at, $target - $at - 4);
        }
        foreach ($this->reads as [$at, $offset]) {
            self::patch($code, $at, $dataAddress + $offset - ($codeAddress + $at + 4));
        }
        $data = $this->data;
        foreach ($this->addresses as $label => $at) {
            $data = substr_replace($data, pack('P', $codeAddress + ($this->labels[$label] ?? throw new \LogicException("No label {$label}."))), $at, 8);
        }

        return ['code' => $code, 'data' => $data];
    }

    public function codeSize(): int
    {
        return strlen($this->code);
    }

    /** Byte by byte, since replacing part of a string copies all of it. */
    private static function patch(string &$code, int $at, int $distance): void
    {
        $bytes = pack('V', $distance);
        $code[$at] = $bytes[0];
        $code[$at + 1] = $bytes[1];
        $code[$at + 2] = $bytes[2];
        $code[$at + 3] = $bytes[3];
    }
}
