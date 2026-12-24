<?php

declare(strict_types=1);

namespace Ceb\X86;

/** Collects machine code, and fills in the distances to labels and data at the end. */
final class Assembler
{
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

    /** Instruction bytes, in hexadecimal. */
    public function emit(string $hex): void
    {
        $this->code .= pack('H*', str_replace(' ', '', $hex));
    }

    public function int32(int $value): void
    {
        $this->code .= pack('V', $value);
    }

    public function int64(int $value): void
    {
        $this->code .= pack('P', $value);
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

        return ['code' => $code, 'data' => $this->data];
    }

    public function codeSize(): int
    {
        return strlen($this->code);
    }

    /** Byte by byte, since replacing part of a string copies all of it. */
    private static function patch(string &$code, int $at, int $distance): void
    {
        foreach (str_split(pack('V', $distance)) as $index => $byte) {
            $code[$at + $index] = $byte;
        }
    }
}
