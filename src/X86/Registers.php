<?php

declare(strict_types=1);

namespace Pep\X86;

use Pep\Ir\AddressOf;
use Pep\Ir\BuildOwned;
use Pep\Ir\Copy;
use Pep\Ir\Routine;
use Pep\Ir\Step;
use Pep\Type;

/**
 * Decides where every value lives: in a register, by linear scan, or else at a
 * place on the stack. This is the only part of the compiler that does.
 *
 * Every value gets one stretch of the code, from its first use to its last.
 * Blocks lie in the order of the source, so the only way back is a loop: what
 * exists before a loop and is used in it stays until the loop ends.
 *
 * rax, rcx and rdx are never given out: each instruction may use them.
 */
final class Registers
{
    public const int RAX = 0;
    public const int RCX = 1;
    public const int RDX = 2;
    public const int RBX = 3;
    public const int RSP = 4;
    public const int RBP = 5;
    public const int RSI = 6;
    public const int RDI = 7;

    /** The first parameters of a function. A call may change these registers. */
    public const array PARAMETERS = [self::RDI, self::RSI, 8, 9, 10, 11];

    /** Every function gives these back as it found them. */
    public const array KEPT = [self::RBX, 12, 13, 14, 15];

    /** Dedicated XMM registers for float values not live across calls. xmm0 and xmm1 stay scratch. */
    public const array XMM = [2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15];

    /** @var array<int, int> */
    private array $first = [];

    /** @var array<int, int> */
    private array $last = [];

    /** @var array<int, int> How much it would cost to keep each value on the stack. */
    private array $weight = [];

    /** @var array<int, int> The value that would best share a register with each. */
    private array $partner = [];

    /** @var array<int, int> */
    private array $assigned = [];

    /** @var array<int, int> Assigned XMM registers for float values. */
    private array $floats = [];

    /**
     * @param array<int, int> $constants Values that need no place at all.
     * @param \Closure(Step): bool $isCall
     * @return array{array<int, int>, array<int, int>, array<int, int>, int} GPRs, XMMs, stack places, and place count.
     */
    public static function assign(Routine $routine, array $constants, \Closure $isCall): array
    {
        $registers = new self();
        $callsBefore = $registers->measure($routine, $isCall);
        $eligible = array_diff_key($registers->first, $constants, self::onStack($routine));
        $ints = $floats = [];
        foreach ($eligible as $value => $start) {
            if ($routine->types[$value] === Type::float()) {
                $floats[$value] = $start;
            } else {
                $ints[$value] = $start;
            }
        }
        $registers->scan($ints, $callsBefore);
        if ($floats !== []) {
            $registers->scanFloats($floats, $callsBefore);
        }

        return [
            $registers->assigned,
            $registers->floats,
            ...$registers->places(array_diff_key($registers->first, $constants, $registers->assigned, $registers->floats), $routine->parameters),
        ];
    }

    /**
     * Values that are not needed at the same time share a place.
     *
     * @param array<int, int> $first The values that have no register.
     * @return array{array<int, int>, int}
     */
    private function places(array $first, int $parameters): array
    {
        $places = $free = [];
        $count = 0;
        if ($parameters > count(self::PARAMETERS)) {
            // The caller writes the further ones to the place of their number.
            $count = $parameters;
            for ($parameter = count(self::PARAMETERS); $parameter < $parameters; $parameter++) {
                $places[$parameter] = $parameter;
            }
        }
        asort($first);
        /** @var \SplMinHeap<array{int, int}> $taken The last use of what is in each place. */
        $taken = new \SplMinHeap();
        foreach (array_diff_key($first, $places) as $value => $start) {
            while (!$taken->isEmpty() && $taken->top()[0] < $start) {
                $free[] = $taken->extract()[1];
            }
            $places[$value] = $free === [] ? $count++ : array_pop($free);
            $taken->insert([$this->last[$value], $places[$value]]);
        }

        return [$places, $count];
    }

    /** @return array<int, true> The variables whose address is taken. */
    private static function onStack(Routine $routine): array
    {
        $onStack = [];
        foreach ($routine->blocks as $block) {
            foreach ($block->steps as $step) {
                if ($step instanceof AddressOf && $step->path === []) {
                    $onStack[$step->variable] = true;
                }
            }
        }

        return $onStack;
    }

    /**
     * A step has two moments: an even one at which it reads, and the next at
     * which it writes. So its result can take the register of a value that it
     * is the last to read.
     *
     * @param \Closure(Step): bool $isCall
     * @return list<int> How many calls there are before each step.
     */
    private function measure(Routine $routine, \Closure $isCall): array
    {
        $loops = $this->loopMoments($routine);
        $callsBefore = [0];
        $moment = 0;
        foreach (array_keys(array_fill(0, $routine->parameters, true)) as $parameter) {
            $this->touch($parameter, 1, []);
        }
        if ($routine->itself !== null) {
            $this->touch($routine->itself, 1, []);
        }
        foreach ($routine->blocks as $index => $block) {
            $around = $loops[$index];
            foreach ($block->steps as $step) {
                $moment += 2;
                // These call first and read then.
                $reads = $step instanceof BuildOwned ? $moment + 1 : $moment;
                foreach ($step->reads() as $value) {
                    $this->touch($value, $reads, $around);
                }
                foreach ([$step->writes(), $step->changes()] as $result) {
                    if ($result !== null) {
                        $this->touch($result, $moment + 1, $around);
                    }
                }
                if ($step instanceof Copy) {
                    $this->partner[$step->result] ??= $step->value;
                    $this->partner[$step->value] ??= $step->result;
                }
                $callsBefore[] = $callsBefore[count($callsBefore) - 1] + ($isCall($step) ? 1 : 0);
            }
            $moment += 2;
            foreach ($block->ending?->reads() ?? [] as $value) {
                $this->touch($value, $moment, $around);
            }
            $callsBefore[] = $callsBefore[count($callsBefore) - 1];
        }

        return $callsBefore;
    }

    /** @return list<list<array{int, int}>> For each block, the first and last moment of the loops around it. */
    private function loopMoments(Routine $routine): array
    {
        $starts = [];
        $moment = 0;
        foreach ($routine->blocks as $block) {
            $starts[] = $moment + 2;
            $moment += 2 * (count($block->steps) + 1);
        }
        $starts[] = $moment + 2;
        $around = array_fill(0, count($routine->blocks), []);
        foreach ($routine->loops as [, $from, $to]) {
            for ($index = $from; $index < $to; $index++) {
                $around[$index][] = [$starts[$from], $starts[$to] - 1];
            }
        }

        return $around;
    }

    /** @param list<array{int, int}> $around */
    private function touch(int $value, int $moment, array $around): void
    {
        $this->first[$value] ??= $moment;
        $last = max($this->last[$value] ?? 0, $moment);
        foreach ($around as [$start, $end]) {
            if ($this->first[$value] < $start) {
                $last = max($last, $end);
            }
        }
        $this->last[$value] = $last;
        $this->weight[$value] = ($this->weight[$value] ?? 0) + 8 ** min(count($around), 5);
    }

    /**
     * @param array<int, int> $first
     * @param list<int> $callsBefore
     */
    private function scan(array $first, array $callsBefore): void
    {
        asort($first);
        $holders = [];
        foreach ($first as $value => $start) {
            foreach ($holders as $register => $holder) {
                if ($this->last[$holder] < $start) {
                    unset($holders[$register]);
                }
            }
            $register = $this->choose($value, $this->allowed($value, $callsBefore), $holders);
            if ($register === null) {
                continue;
            }
            if (isset($holders[$register])) {
                unset($this->assigned[$holders[$register]]);
            }
            $holders[$register] = $value;
            $this->assigned[$value] = $register;
        }
    }

    /**
     * @param list<int> $callsBefore
     * @return list<int>
     */
    private function allowed(int $value, array $callsBefore): array
    {
        // A call in step n happens between its moments 2n and 2n + 1.
        $from = intdiv($this->first[$value], 2);
        $to = intdiv($this->last[$value] + 1, 2) - 1;
        $calls = $to >= $from ? $callsBefore[$to] - $callsBefore[$from] : 0;
        // Saving a kept register and giving it back costs two uses of memory itself.
        $kept = $this->weight[$value] > 2 ? self::KEPT : [];

        return $calls > 0 ? $kept : [...self::PARAMETERS, ...$kept];
    }

    /**
     * @param list<int> $allowed
     * @param array<int, int> $holders The value in each register that is taken.
     */
    private function choose(int $value, array $allowed, array $holders): ?int
    {
        $wanted = $this->assigned[$this->partner[$value] ?? -1] ?? self::PARAMETERS[$value] ?? null;
        if ($wanted !== null && in_array($wanted, $allowed, true) && !isset($holders[$wanted])) {
            return $wanted;
        }
        $lightest = null;
        foreach ($allowed as $register) {
            if (!isset($holders[$register])) {
                return $register;
            }
            if ($lightest === null || $this->weight[$holders[$register]] < $this->weight[$holders[$lightest]]) {
                $lightest = $register;
            }
        }

        return $lightest !== null && $this->weight[$holders[$lightest]] < $this->weight[$value] ? $lightest : null;
    }

    /**
     * Linear scan over XMM registers for floats that do not cross calls.
     *
     * @param array<int, int> $first
     * @param list<int> $callsBefore
     */
    private function scanFloats(array $first, array $callsBefore): void
    {
        asort($first);
        $holders = [];
        foreach ($first as $value => $start) {
            $from = intdiv($this->first[$value], 2);
            $to = intdiv($this->last[$value] + 1, 2) - 1;
            $calls = $to >= $from ? $callsBefore[$to] - $callsBefore[$from] : 0;
            if ($calls > 0) {
                continue;
            }
            foreach ($holders as $register => $holder) {
                if ($this->last[$holder] < $start) {
                    unset($holders[$register]);
                }
            }
            $register = $this->chooseFloat($value, $holders);
            if ($register === null) {
                continue;
            }
            if (isset($holders[$register])) {
                unset($this->floats[$holders[$register]]);
            }
            $holders[$register] = $value;
            $this->floats[$value] = $register;
        }
    }

    /** @param array<int, int> $holders */
    private function chooseFloat(int $value, array $holders): ?int
    {
        $wanted = $this->floats[$this->partner[$value] ?? -1] ?? null;
        if ($wanted !== null && !isset($holders[$wanted])) {
            return $wanted;
        }
        $lightest = null;
        foreach (self::XMM as $register) {
            if (!isset($holders[$register])) {
                return $register;
            }
            if ($lightest === null || $this->weight[$holders[$register]] < $this->weight[$holders[$lightest]]) {
                $lightest = $register;
            }
        }

        return $lightest !== null && $this->weight[$holders[$lightest]] < $this->weight[$value] ? $lightest : null;
    }
}
