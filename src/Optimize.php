<?php

declare(strict_types=1);

namespace Pep;

use Pep\Ir\AddressOf;
use Pep\Ir\Block;
use Pep\Ir\Branch;
use Pep\Ir\BranchCompare;
use Pep\Ir\Build;
use Pep\Ir\BuildOwned;
use Pep\Ir\Calculate;
use Pep\Ir\Call;
use Pep\Ir\CallValue;
use Pep\Ir\Compare;
use Pep\Ir\Constant;
use Pep\Ir\Copy;
use Pep\Ir\Duplicate;
use Pep\Ir\Ending;
use Pep\Ir\FunctionAddress;
use Pep\Ir\Jump;
use Pep\Ir\Load;
use Pep\Ir\LoadItem;
use Pep\Ir\Mark;
use Pep\Ir\Over;
use Pep\Ir\PlaceText;
use Pep\Ir\PrintValue;
use Pep\Ir\Release;
use Pep\Ir\ReturnValue;
use Pep\Ir\Routine;
use Pep\Ir\StaticText;
use Pep\Ir\StaticWord;
use Pep\Ir\Step;
use Pep\Ir\Stop;
use Pep\Ir\Store;
use Pep\Ir\ToInt;

/**
 * CPU-independent IR optimization pass: constant folding, dead branch and unreachable block
 * elimination, copy propagation, offset folding, dead code elimination, and small-function inlining.
 *
 * What every pass has to respect, as a value here is no name for one number but a place that can be written again:
 *
 * - A step reads first and writes then, and the two can be the same value: `x += y` is Calculate(x, x, y). What it has worked
 *   out is then no longer what its operands say, so nothing may be remembered about them.
 * - A value is written by the steps whose writes() it is, and a parameter also by the call, before the first step: see writtenAtStart().
 *   Duplicate writes the value that it reads.
 * - A value whose address is taken, AddressOf without a path, is on the stack, and any Store or call can write it.
 * - What is in memory changes with a Store and with every call but the pure ones, and scratch memory with a Release.
 * - A value that is written once is written before it is read, on every path: the lowering never reads one that has nothing yet.
 */
final class Optimize
{
    /** Runtime routines that are never inlined into callers. */
    private const array NEVER_INLINE = [
        '@start' => true, '@report' => true, '@release' => true, '@guarded' => true, '@guarded_value' => true,
        '@switch' => true, '@flush' => true, '@stop' => true, '@leave' => true, '@no_memory' => true,
        '@signal_end' => true, '@async_attempt' => true, '@stopping_start' => true,
    ];

    /** Maximum IR steps in an inlined runtime helper / user leaf function. */
    private const int MAX_RUNTIME_STEPS = 12;
    private const int MAX_USER_STEPS = 10;
    private const int MAX_CALLER_STEPS = 400;

    /**
     * Optimizes all routines in place and drops runtime helpers that were completely inlined away.
     *
     * @param list<Routine> $routines
     */
    public static function all(array &$routines): void
    {
        $simplified = [];
        // Only simplify small routines before inlining (only they can shrink into inline candidates).
        foreach ($routines as $idx => $routine) {
            if (self::isSmallCandidate($routine)) {
                self::simplify($routine);
                $simplified[$idx] = true;
            }
        }

        // Two rounds of inlining let nested helpers (e.g. @own_growing -> @size_class/@class_size) collapse.
        for ($round = 0; $round < 2; $round++) {
            $inlineable = self::findInlineable($routines);
            if ($inlineable === []) {
                break;
            }
            $anyInlined = false;
            foreach ($routines as $idx => $routine) {
                if (self::inlineInto($routine, $inlineable)) {
                    $anyInlined = true;
                    unset($simplified[$idx]);
                    if ($round === 0 && self::isSmallCandidate($routine)) {
                        self::simplify($routine);
                        $simplified[$idx] = true;
                    }
                }
            }
            if (!$anyInlined) {
                break;
            }
        }

        // Run the full intra-procedural pass once per remaining routine, then drop dead runtime helpers.
        foreach ($routines as $idx => $routine) {
            if (!isset($simplified[$idx])) {
                self::simplify($routine);
            }
            self::optimizeRoutine($routine);
        }

        $used = self::referenced($routines);
        $routines = array_values(array_filter(
            $routines,
            static fn(Routine $routine): bool => $routine->name === '' || $routine->name[0] !== '@' || isset($used[$routine->name]) || isset(self::NEVER_INLINE[$routine->name]),
        ));
    }

    /** Whether a routine is small enough to potentially fold into an inlineable helper. */
    private static function isSmallCandidate(Routine $routine): bool
    {
        if (count($routine->blocks) > 6 || $routine->loops !== [] || $routine->owners !== [] || $routine->mark !== null) {
            return false;
        }
        $steps = 0;
        foreach ($routine->blocks as $block) {
            $steps += count($block->steps);
            if ($steps > 48) {
                return false;
            }
        }

        return true;
    }

    /** Runs post-inlining optimizations: bounds-check elision, CSE/address folding, and LICM. */
    private static function optimizeRoutine(Routine $routine): void
    {
        $isRuntime = ($routine->name[0] ?? '') === '@';
        $provenInBounds = !$isRuntime && $routine->loops !== [] ? self::eliminateBoundsChecks($routine) : [];
        if (self::cseAndFoldAddresses($routine, $isRuntime)) {
            self::propagateCopies($routine);
            self::removeDead($routine, $isRuntime);
        }
        if ($routine->loops !== [] && self::hoistLoopInvariants($routine, $isRuntime, $provenInBounds)) {
            self::propagateCopies($routine);
            self::removeDead($routine, $isRuntime);
        }
    }

    /** Runs intra-procedural optimizations on a single routine. */
    public static function simplify(Routine $routine): void
    {
        $isRuntime = ($routine->name[0] ?? '') === '@';

        // 1. Constant folding, algebraic simplification, and constant branch folding.
        $branched = self::foldConstants($routine, $isRuntime);
        if ($branched) {
            self::removeUnreachable($routine);
        }

        $hasCopy = false;
        foreach ($routine->blocks as $block) {
            foreach ($block->steps as $step) {
                if ($step instanceof Copy && !$step->replaces) {
                    $hasCopy = true;
                    break 2;
                }
            }
        }
        if ($hasCopy) {
            self::propagateCopies($routine);
        }

        // 3. Fold base + constant offsets into raw memory operations.
        if ($isRuntime) {
            Runtime::foldOffsets($routine);
        }

        // 4. Dead pure step elimination.
        if ($branched || $hasCopy || $isRuntime) {
            self::removeDead($routine, $isRuntime);
        }
    }

    /**
     * How often each value is written before the first step: once for a parameter. One that is written again in the function is
     * therefore not "written once", and its first value is known to nobody here.
     *
     * @return array<int, int>
     */
    private static function writtenAtStart(Routine $routine): array
    {
        return array_fill(0, $routine->parameters, 1);
    }

    /**
     * Works out what has only constants in it, and turns a branch on one into a jump.
     *
     * Assumes that a value which only one Constant writes is that number wherever it is read. That holds as it is written before it
     * is read. It does not for a parameter, one with its address taken, or one that anything else writes, also a Duplicate: those
     * are left out. A calculation that would stop the program stays, to do so. Floats are left to run.
     *
     * Returns whether any conditional branch was folded into an unconditional jump.
     */
    private static function foldConstants(Routine $routine, bool $isRuntime): bool
    {
        $writes = self::writtenAtStart($routine);
        $constants = [];
        $onStack = [];
        $hasFoldable = false;
        foreach ($routine->blocks as $block) {
            foreach ($block->steps as $step) {
                $result = $step->writes();
                if ($result !== null) {
                    $writes[$result] = ($writes[$result] ?? 0) + 1;
                    if ($step instanceof Constant && $writes[$result] === 1 && $routine->types[$result] !== Type::float()) {
                        $constants[$result] = $step->value;
                    } else {
                        unset($constants[$result]);
                    }
                }
                if ($step instanceof AddressOf && $step->path === []) {
                    $onStack[$step->variable] = true;
                } elseif (!$hasFoldable && ($step instanceof Calculate || $step instanceof Compare || ($step instanceof Call && $step->result !== null && isset(self::FOLDABLE_CALLS[$step->function])))) {
                    $hasFoldable = true;
                }
            }
            if (!$hasFoldable && ($block->ending instanceof Branch || $block->ending instanceof BranchCompare)) {
                $hasFoldable = true;
            }
        }
        foreach ($onStack as $var => $_) {
            unset($constants[$var]);
        }
        if (!$hasFoldable || $constants === []) {
            $foldedBranch = false;
            foreach ($routine->blocks as $block) {
                $ending = $block->ending;
                if (($ending instanceof Branch || $ending instanceof BranchCompare) && $ending->then === $ending->else) {
                    $block->ending = new Jump($ending->then);
                    $foldedBranch = true;
                }
            }

            return $foldedBranch;
        }

        $foldedBranch = false;
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($routine->blocks as $block) {
                foreach ($block->steps as $index => $step) {
                    if (!$step instanceof Calculate && !$step instanceof Compare && !($step instanceof Call && $step->result !== null && isset(self::FOLDABLE_CALLS[$step->function]))) {
                        continue;
                    }
                    $replacement = self::foldStep($step, $constants, $routine, $isRuntime);
                    if ($replacement === null) {
                        continue;
                    }
                    $block->steps[$index] = $replacement;
                    if ($replacement instanceof Constant && ($writes[$replacement->result] ?? 0) === 1 && !isset($onStack[$replacement->result]) && $routine->types[$replacement->result] !== Type::float()) {
                        $constants[$replacement->result] = $replacement->value;
                        $changed = true;
                    }
                }
                $ending = $block->ending;
                if ($ending instanceof Branch) {
                    if ($ending->then === $ending->else) {
                        $block->ending = new Jump($ending->then);
                        $foldedBranch = true;
                    } elseif (isset($constants[$ending->condition])) {
                        $block->ending = new Jump($constants[$ending->condition] !== 0 ? $ending->then : $ending->else);
                        $foldedBranch = true;
                    }
                } elseif ($ending instanceof BranchCompare) {
                    if ($ending->then === $ending->else) {
                        $block->ending = new Jump($ending->then);
                        $foldedBranch = true;
                    } elseif (isset($constants[$ending->left], $constants[$ending->right]) && $routine->types[$ending->left] !== Type::float()) {
                        $taken = self::evalCompare($ending->comparison, $constants[$ending->left], $constants[$ending->right]);
                        $block->ending = new Jump($taken ? $ending->then : $ending->else);
                        $foldedBranch = true;
                    }
                }
            }
        }

        return $foldedBranch;
    }

    private const array FOLDABLE_CALLS = [
        '@log2' => true, '@and' => true, '@or' => true, '@xor' => true, '@double' => true, '@shift_right' => true,
    ];

    /** @param array<int, int> $constants */
    private static function foldStep(Step $step, array $constants, Routine $routine, bool $isRuntime): ?Step
    {
        if ($step instanceof Calculate) {
            if ($routine->types[$step->result] === Type::float()) {
                return null;
            }
            $a = $constants[$step->left] ?? null;
            $b = $constants[$step->right] ?? null;
            if ($a !== null && $b !== null) {
                $value = self::evalInt($step->operator, $a, $b);
                if ($value !== null) {
                    return new Constant($step->result, $value);
                }
                return null;
            }
            if ($b !== null) {
                return match ($step->operator) {
                    Operator::Add, Operator::Subtract, Operator::Or, Operator::Xor, Operator::ShiftLeft, Operator::ShiftRight => $b === 0 ? new Copy($step->result, $step->left) : null,
                    Operator::Multiply => match ($b) {
                        0 => new Constant($step->result, 0),
                        1 => new Copy($step->result, $step->left),
                        default => null,
                    },
                    Operator::Divide => $b === 1 ? new Copy($step->result, $step->left) : null,
                    Operator::And => $b === 0 ? new Constant($step->result, 0) : null,
                    default => null,
                };
            }
            if ($a !== null) {
                return match ($step->operator) {
                    Operator::Add, Operator::Or, Operator::Xor => $a === 0 ? new Copy($step->result, $step->right) : null,
                    Operator::Multiply => match ($a) {
                        0 => new Constant($step->result, 0),
                        1 => new Copy($step->result, $step->right),
                        default => null,
                    },
                    Operator::And => $a === 0 ? new Constant($step->result, 0) : null,
                    default => null,
                };
            }
            return null;
        }

        if ($step instanceof Compare && $routine->types[$step->left] !== Type::float()) {
            $a = $constants[$step->left] ?? null;
            $b = $constants[$step->right] ?? null;
            if ($a !== null && $b !== null) {
                return new Constant($step->result, self::evalCompare($step->comparison, $a, $b) ? 1 : 0);
            }
            return null;
        }

        if ($step instanceof Call && $step->result !== null) {
            $args = $step->arguments;
            if ($step->function === '@log2' && isset($constants[$args[0]]) && $constants[$args[0]] > 0) {
                return new Constant($step->result, strlen(decbin($constants[$args[0]])) - 1);
            }
            if (count($args) === 2 && isset($constants[$args[0]], $constants[$args[1]])) {
                [$a, $b] = [$constants[$args[0]], $constants[$args[1]]];
                $value = match ($step->function) {
                    '@and' => $a & $b,
                    '@or' => $a | $b,
                    '@xor' => $a ^ $b,
                    '@double' => $b >= 0 && $b < 64 ? ($a << $b) : null,
                    '@shift_right' => $b >= 0 && $b < 64 ? ($b === 0 ? $a : (($a >> $b) & (PHP_INT_MAX >> ($b - 1)))) : null,
                    default => null,
                };
                if ($value !== null) {
                    return new Constant($step->result, $value);
                }
            }
        }

        return null;
    }

    private static function evalInt(Operator $op, int $a, int $b): ?int
    {
        return match ($op) {
            Operator::Add => is_int($r = $a + $b) ? $r : null,
            Operator::Subtract => is_int($r = $a - $b) ? $r : null,
            Operator::Multiply => is_int($r = $a * $b) ? $r : null,
            Operator::Divide => $b !== 0 && !($a === PHP_INT_MIN && $b === -1) ? intdiv($a, $b) : null,
            Operator::Remainder => $b !== 0 && !($a === PHP_INT_MIN && $b === -1) ? ($a % $b) : null,
            Operator::And => $a & $b,
            Operator::Or => $a | $b,
            Operator::Xor => $a ^ $b,
            Operator::ShiftLeft => $b >= 0 && $b < 64 ? ($a << $b) : null,
            Operator::ShiftRight => $b >= 0 && $b < 64 ? ($a >> $b) : null,
        };
    }

    private static function evalCompare(Comparison $cmp, int $a, int $b): bool
    {
        return match ($cmp) {
            Comparison::Equal => $a === $b,
            Comparison::NotEqual => $a !== $b,
            Comparison::Less => $a < $b,
            Comparison::LessOrEqual => $a <= $b,
            Comparison::Greater => $a > $b,
            Comparison::GreaterOrEqual => $a >= $b,
        };
    }

    /** Drops blocks that cannot be reached from entry block 0, keeping loop ranges exact. */
    private static function removeUnreachable(Routine $routine): void
    {
        if ($routine->blocks === []) {
            return;
        }
        $reachable = [];
        $queue = [$routine->blocks[0]];
        $reachable[$routine->blocks[0]->number] = true;
        while ($queue !== []) {
            $block = array_pop($queue);
            foreach ($block->ending?->targets() ?? [] as $target) {
                if (!isset($reachable[$target->number])) {
                    $reachable[$target->number] = true;
                    $queue[] = $target;
                }
            }
        }
        if (count($reachable) === count($routine->blocks)) {
            return;
        }
        $prefix = [0];
        $kept = [];
        foreach ($routine->blocks as $block) {
            if (isset($reachable[$block->number])) {
                $kept[] = $block;
            }
            $prefix[] = count($kept);
        }
        $routine->blocks = $kept;
        $loops = [];
        foreach ($routine->loops as [$mark, $from, $to]) {
            $newFrom = $prefix[$from];
            $newTo = $prefix[$to];
            if ($newTo > $newFrom) {
                $loops[] = [$mark, $newFrom, $newTo];
            }
        }
        $routine->loops = $loops;
    }

    /**
     * Propagates single-def copies:
     * - Globally when copying a parameter or single-def constant;
     * - Locally within each basic block when neither side is address-taken and types match floatness.
     *
     * Reads the source in place of the copy. Assumes that both are the same from the copy on: for good when nothing writes or
     * changes the source after it and the copy is written once, and within a block until a step writes or changes either of them,
     * which forgets the pair after the reads of that step were replaced. An owned variable is never taken for a copy, as the memory
     * pass frees by its name, and a changed one never for its source.
     */
    private static function propagateCopies(Routine $routine): void
    {
        $writes = self::writtenAtStart($routine);
        $changedVars = [];
        $onStack = [];
        $constants = [];
        foreach ($routine->blocks as $block) {
            foreach ($block->steps as $step) {
                $w = $step->writes();
                if ($w !== null) {
                    $writes[$w] = ($writes[$w] ?? 0) + 1;
                    if ($step instanceof Constant && $writes[$w] === 1) {
                        $constants[$w] = true;
                    } else {
                        unset($constants[$w]);
                    }
                }
                $c = $step->changes();
                if ($c !== null) {
                    $changedVars[$c] = true;
                }
                if ($step instanceof AddressOf && $step->path === []) {
                    $onStack[$step->variable] = true;
                }
                if ($step instanceof Duplicate) {
                    $changedVars[$step->value] = true;
                }
            }
        }

        $floatType = Type::float();
        $global = [];
        foreach ($routine->blocks as $block) {
            foreach ($block->steps as $step) {
                if (
                    $step instanceof Copy && !$step->replaces
                    && ($writes[$step->result] ?? 0) === 1
                    && !isset($onStack[$step->result])
                    && !isset($onStack[$step->value])
                    && !isset($changedVars[$step->result])
                    && !isset($changedVars[$step->value])
                    && !isset($routine->owners[$step->result])
                    && (($writes[$step->value] ?? 0) === ($step->value < $routine->parameters ? 1 : 0) || isset($constants[$step->value]))
                    && ($routine->types[$step->result] === $floatType) === ($routine->types[$step->value] === $floatType)
                ) {
                    $global[$step->result] = $step->value;
                }
            }
        }
        // Flatten chains in $global so every lookup is a single O(1) array read.
        $globalBySrc = [];
        foreach ($global as $dst => $src) {
            while (isset($global[$src])) {
                $src = $global[$src];
            }
            $global[$dst] = $src;
            $globalBySrc[$src][$dst] = true;
        }

        foreach ($routine->blocks as $block) {
            $local = $global;
            $bySrc = $globalBySrc;
            foreach ($block->steps as $index => $step) {
                if ($local !== []) {
                    $block->steps[$index] = $step = self::remapStepReads($step, $local);
                }

                $w = $step->writes();
                if ($w !== null) {
                    if (isset($local[$w])) {
                        $oldSrc = $local[$w];
                        unset($local[$w], $bySrc[$oldSrc][$w]);
                    }
                    if (isset($bySrc[$w])) {
                        foreach ($bySrc[$w] as $dst => $_) {
                            unset($local[$dst]);
                        }
                        unset($bySrc[$w]);
                    }
                }
                $c = $step->changes();
                if ($c !== null && $c !== $w) {
                    if (isset($local[$c])) {
                        $oldSrc = $local[$c];
                        unset($local[$c], $bySrc[$oldSrc][$c]);
                    }
                    if (isset($bySrc[$c])) {
                        foreach ($bySrc[$c] as $dst => $_) {
                            unset($local[$dst]);
                        }
                        unset($bySrc[$c]);
                    }
                }

                if (
                    $step instanceof Copy && !$step->replaces
                    && $step->result !== $step->value
                    && !isset($onStack[$step->result])
                    && !isset($onStack[$step->value])
                    && !isset($routine->owners[$step->result])
                    && !isset($changedVars[$step->result])
                    && ($routine->types[$step->result] === $floatType) === ($routine->types[$step->value] === $floatType)
                ) {
                    $src = $local[$step->value] ?? $step->value;
                    if ($src !== $step->result) {
                        $local[$step->result] = $src;
                        $bySrc[$src][$step->result] = true;
                    }
                }
            }
            if ($block->ending !== null && $local !== []) {
                $block->ending = self::remapEndingReads($block->ending, $local);
            }
        }
    }

    /**
     * Eliminates pure steps whose result is never read, in linear time via use counts + worklist.
     *
     * Assumes that a value nobody reads anywhere in the function is not needed, whatever the order, which holds unless its address
     * is taken. And that the step does nothing else, such as stopping the program: isPure() says which those are.
     */
    private static function removeDead(Routine $routine, bool $isRuntime): void
    {
        $onStack = [];
        $uses = [];
        $writeCount = [];
        /** @var array<int, array{int, int, Step}> Single-def pure step location per variable. */
        $singleDef = [];
        /** @var list<array{int, int, Step}> All pure steps (for multi-def checks). */
        $pureDefs = [];

        foreach ($routine->blocks as $bi => $block) {
            foreach ($block->steps as $si => $step) {
                if ($step instanceof AddressOf && $step->path === []) {
                    $onStack[$step->variable] = true;
                }
                foreach ($step->reads() as $v) {
                    $uses[$v] = ($uses[$v] ?? 0) + 1;
                }
                $w = $step->writes();
                if ($w !== null) {
                    $writeCount[$w] = ($writeCount[$w] ?? 0) + 1;
                    if (self::isPure($step, $isRuntime)) {
                        $pureDefs[] = [$bi, $si, $step];
                        if ($writeCount[$w] === 1) {
                            $singleDef[$w] = [$bi, $si, $step];
                        } else {
                            unset($singleDef[$w]);
                        }
                    } else {
                        unset($singleDef[$w]);
                    }
                }
            }
            foreach ($block->ending?->reads() ?? [] as $v) {
                $uses[$v] = ($uses[$v] ?? 0) + 1;
            }
        }

        $removed = [];
        $worklist = [];
        foreach ($pureDefs as [$bi, $si, $step]) {
            $w = $step->writes();
            if ($w !== null && !isset($uses[$w]) && !isset($onStack[$w])) {
                $removed[$bi][$si] = true;
                $worklist[] = $step;
            }
        }
        if ($worklist === []) {
            return;
        }

        // If multi-def pure steps exist, group them so cascading dead multi-defs are caught too.
        $multiDef = null;
        while ($worklist !== []) {
            $dead = array_pop($worklist);
            foreach ($dead->reads() as $v) {
                if (!isset($uses[$v])) {
                    continue;
                }
                $left = --$uses[$v];
                if ($left > 0 || isset($onStack[$v])) {
                    continue;
                }
                unset($uses[$v]);
                if (isset($singleDef[$v])) {
                    [$bi, $si, $def] = $singleDef[$v];
                    if (!isset($removed[$bi][$si])) {
                        $removed[$bi][$si] = true;
                        $worklist[] = $def;
                    }
                } elseif (($writeCount[$v] ?? 0) > 1) {
                    if ($multiDef === null) {
                        $multiDef = [];
                        foreach ($pureDefs as [$bi, $si, $def]) {
                            $dw = $def->writes();
                            if ($dw !== null && ($writeCount[$dw] ?? 0) > 1) {
                                $multiDef[$dw][] = [$bi, $si, $def];
                            }
                        }
                    }
                    foreach ($multiDef[$v] ?? [] as [$bi, $si, $def]) {
                        if (!isset($removed[$bi][$si])) {
                            $removed[$bi][$si] = true;
                            $worklist[] = $def;
                        }
                    }
                }
            }
        }

        foreach ($removed as $bi => $deadSteps) {
            $block = $routine->blocks[$bi];
            $kept = [];
            foreach ($block->steps as $si => $step) {
                if (!isset($deadSteps[$si])) {
                    $kept[] = $step;
                }
            }
            $block->steps = $kept;
        }
    }

    private static function isPure(Step $step, bool $isRuntime): bool
    {
        return match (true) {
            $step instanceof Constant,
            $step instanceof StaticText,
            $step instanceof StaticWord,
            $step instanceof PlaceText,
            $step instanceof FunctionAddress,
            $step instanceof Compare,
            $step instanceof Load => true,
            $step instanceof Copy => !$step->replaces,
            $step instanceof AddressOf => !array_any($step->path, static fn(int|array $p): bool => is_array($p)),
            $step instanceof Calculate => self::neverStops($step, $isRuntime),
            $step instanceof Call => in_array($step->function, ['@and', '@or', '@xor', '@log2', '@double', '@shift_right', '@float_abs', '@float_negate', '@float_of', '@load', '@load_byte', '@item'], true),
            default => false,
        };
    }

    /**
     * Whether a calculation, not of floats, gives something for all numbers. Elsewhere it stops the program when the result does not
     * fit; the runtime does not look at that, but a division by zero stops there too.
     */
    private static function neverStops(Calculate $step, bool $isRuntime): bool
    {
        return match ($step->operator) {
            Operator::And, Operator::Or, Operator::Xor => true,
            Operator::Divide, Operator::Remainder => false,
            default => $isRuntime || $step->unchecked,
        };
    }

    // Inlining

    /**
     * Finds small routines that can safely be inlined at direct Call sites.
     *
     * @param list<Routine> $routines
     * @return array<string, Routine>
     */
    private static function findInlineable(array $routines): array
    {
        $inlineable = [];
        foreach ($routines as $routine) {
            if (self::canInline($routine)) {
                $inlineable[$routine->name] = $routine;
            }
        }

        return $inlineable;
    }

    private static function canInline(Routine $routine): bool
    {
        $name = $routine->name;
        if ($name === '' || str_starts_with($name, 'test ') || isset(self::NEVER_INLINE[$name])) {
            return false;
        }
        $isRuntime = $name[0] === '@';
        if ($isRuntime && (isset(Runtime::RAW[$name]) || isset(Runtime::CALL_BACK[$name]) || Runtime::goesDeep($name))) {
            return false;
        }
        if ($routine->parameters > 6 || $routine->itself !== null || $routine->owners !== [] || $routine->mark !== null || $routine->loops !== []) {
            return false;
        }
        if (!$isRuntime && $routine->isRaw) {
            return false;
        }
        $maxBlocks = $isRuntime ? 3 : 2;
        $maxSteps = $isRuntime ? self::MAX_RUNTIME_STEPS : self::MAX_USER_STEPS;
        if ($routine->blocks === [] || count($routine->blocks) > $maxBlocks) {
            return false;
        }

        $steps = 0;
        $nonRawCalls = 0;
        foreach ($routine->blocks as $block) {
            $ending = $block->ending;
            if (!$ending instanceof Jump && !$ending instanceof Branch && !$ending instanceof BranchCompare && !$ending instanceof ReturnValue) {
                return false;
            }
            foreach ($block->steps as $step) {
                $steps++;
                if ($steps > $maxSteps) {
                    return false;
                }
                // Never inline recursive routines or functions taking stack addresses.
                if ($step instanceof Call && $step->function === $name) {
                    return false;
                }
                if ($step instanceof AddressOf && $step->path === []) {
                    return false;
                }
                if ($isRuntime) {
                    if ($step instanceof CallValue || $step instanceof PrintValue || $step instanceof Duplicate || $step instanceof BuildOwned) {
                        return false;
                    }
                    if ($step instanceof Call && !isset(Runtime::RAW[$step->function])) {
                        $nonRawCalls++;
                        // Keep multi-block runtime helpers with nested calls out-of-line to avoid bloat.
                        if (count($routine->blocks) > 1 || $nonRawCalls > 1) {
                            return false;
                        }
                    }
                } else {
                    // User leaf functions only: no calls (except pure raw ops), no failure-word writes, no guarded/alloc calls.
                    if ($step instanceof CallValue || $step instanceof PrintValue || $step instanceof Duplicate || $step instanceof BuildOwned) {
                        return false;
                    }
                    if ($step instanceof Call) {
                        if (!isset(Runtime::RAW[$step->function])) {
                            return false;
                        }
                        if ($step->function === '@set' || $step->function === '@syscall' || $step->function === '@stop' || $step->function === '@leave' || $step->function === '@no_memory' || $step->function === '@guarded' || $step->function === '@guarded_value' || $step->function === '@switch') {
                            return false;
                        }
                    }
                }
            }
        }

        return true;
    }

    /**
     * Inlines eligible direct calls into $caller. Returns whether any call was inlined.
     *
     * Assumes that the steps of the callee mean the same in the caller. Each of its values gets a new one, so nothing of the caller is
     * written but the result, last. A parameter becomes the argument itself when the callee does not write it, which holds as nothing
     * else of the caller runs meanwhile. It does not when the argument has its address taken and the callee writes to memory, as that
     * may be there: then it gets a copy. Whether sums are checked goes by the name of the function, so what is inlined from the
     * runtime is marked as unchecked, and a function of the program never goes into one of the runtime.
     *
     * @param array<string, Routine> $inlineable
     */
    private static function inlineInto(Routine $caller, array $inlineable): bool
    {
        $callerSteps = 0;
        $maxBlockNumber = 0;
        foreach ($caller->blocks as $block) {
            $callerSteps += count($block->steps);
            $maxBlockNumber = max($maxBlockNumber, abs($block->number));
        }
        if ($callerSteps > self::MAX_CALLER_STEPS) {
            return false;
        }
        $nextBlock = $maxBlockNumber + 1;
        $callerIsRuntime = ($caller->name[0] ?? '') === '@';
        $onStack = null;
        $inlined = false;

        for ($bIdx = 0; $bIdx < count($caller->blocks); $bIdx++) {
            $block = $caller->blocks[$bIdx];
            for ($sIdx = 0; $sIdx < count($block->steps); $sIdx++) {
                $step = $block->steps[$sIdx];
                if (!$step instanceof Call || $step->function === $caller->name || !isset($inlineable[$step->function])) {
                    continue;
                }
                $callee = $inlineable[$step->function];
                if (count($step->arguments) !== $callee->parameters) {
                    continue;
                }
                // Preserve unchecked math semantics when inlining a runtime helper into a user function.
                $markUnchecked = !$callerIsRuntime && $callee->name[0] === '@';
                if (($markUnchecked && self::hasRuntimeStop($callee)) || ($callerIsRuntime && $callee->name[0] !== '@')) {
                    continue;
                }

                $calleeSteps = 0;
                foreach ($callee->blocks as $cb) {
                    $calleeSteps += count($cb->steps);
                }
                if ($callerSteps + $calleeSteps > self::MAX_CALLER_STEPS) {
                    return $inlined;
                }

                $wasSingle = count($callee->blocks) === 1 && $callee->blocks[0]->ending instanceof ReturnValue;
                $beforeCount = count($block->steps);
                $onStack ??= self::onStack($caller);
                self::splice($caller, $bIdx, $sIdx, $step, $callee, $markUnchecked, $nextBlock, self::writesMemory($callee) ? $onStack : []);
                $callerSteps += $calleeSteps;
                $inlined = true;
                if (!$wasSingle) {
                    // Remaining steps of this block moved to the $after block, which the outer loop will visit.
                    break;
                }
                $sIdx += count($block->steps) - $beforeCount;
            }
        }

        return $inlined;
    }

    private static function hasRuntimeStop(Routine $callee): bool
    {
        foreach ($callee->blocks as $block) {
            foreach ($block->steps as $step) {
                if ($step instanceof Call && ($step->function === '@stop' || $step->function === '@no_memory' || $step->function === '@leave')) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return array<int, true> The values whose address is taken. */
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

    /** Whether it may write to memory, itself or in what it calls. */
    private static function writesMemory(Routine $routine): bool
    {
        return array_any($routine->blocks, static fn(Block $block): bool => array_any(
            $block->steps,
            static fn(Step $step): bool => $step instanceof Store || $step instanceof CallValue || ($step instanceof Call && !isset(self::PURE_RAW_CSE[$step->function]) && $step->function !== '@load' && $step->function !== '@load_byte'),
        ));
    }

    /** @param array<int, true> $moving The values of the caller that the callee may write by their address. */
    private static function splice(Routine $caller, int $bIdx, int $sIdx, Call $call, Routine $callee, bool $markUnchecked, int &$nextBlock, array $moving): void
    {
        $block = $caller->blocks[$bIdx];

        // Map callee values to fresh caller values.
        $valMap = [];
        $paramWrites = [];
        foreach ($callee->blocks as $cb) {
            foreach ($cb->steps as $cs) {
                $w = $cs->writes();
                if ($w !== null && $w < $callee->parameters) {
                    $paramWrites[$w] = true;
                }
            }
        }

        $prefix = [];
        for ($p = 0; $p < $callee->parameters; $p++) {
            $arg = $call->arguments[$p];
            // Copy parameter into fresh value if callee writes it or if floatness differs (e.g. @word/@value raw call).
            $sameKind = ($caller->types[$arg] === Type::float()) === ($callee->types[$p] === Type::float());
            if (!isset($paramWrites[$p]) && $sameKind && !isset($moving[$arg])) {
                $valMap[$p] = $arg;
            } else {
                $fresh = $caller->add($callee->types[$p]);
                $prefix[] = new Copy($fresh, $arg);
                $valMap[$p] = $fresh;
            }
        }
        for ($v = $callee->parameters; $v < count($callee->types); $v++) {
            $valMap[$v] = $caller->add($callee->types[$v]);
        }

        $identity = static fn(int $v, array $m): int => $m[$v];

        // Fast path: single-block callee ending in ReturnValue.
        if (count($callee->blocks) === 1 && $callee->blocks[0]->ending instanceof ReturnValue) {
            $spliced = $prefix;
            foreach ($callee->blocks[0]->steps as $cs) {
                $spliced[] = self::cloneStep($cs, $valMap, $markUnchecked);
            }
            $ret = $callee->blocks[0]->ending->value;
            if ($call->result !== null && $ret !== null) {
                $spliced[] = new Copy($call->result, $valMap[$ret]);
            }
            array_splice($block->steps, $sIdx, 1, $spliced);
            return;
        }

        // Multi-block callee: split $block around $sIdx.
        $after = new Block($nextBlock++);
        $after->steps = array_slice($block->steps, $sIdx + 1);
        $after->ending = $block->ending;

        $blockMap = [];
        foreach ($callee->blocks as $i => $cb) {
            $blockMap[$cb->number] = $i === 0 ? $block : new Block($nextBlock++);
        }

        $beforeSteps = [...array_slice($block->steps, 0, $sIdx), ...$prefix];
        $newBlocks = [];
        foreach ($callee->blocks as $i => $cb) {
            $target = $blockMap[$cb->number];
            $steps = $i === 0 ? $beforeSteps : [];
            foreach ($cb->steps as $cs) {
                $steps[] = self::cloneStep($cs, $valMap, $markUnchecked);
            }
            $ending = $cb->ending;
            if ($ending instanceof ReturnValue) {
                if ($call->result !== null && $ending->value !== null) {
                    $steps[] = new Copy($call->result, $valMap[$ending->value]);
                }
                $target->ending = new Jump($after);
            } elseif ($ending instanceof Jump) {
                $target->ending = new Jump($blockMap[$ending->target->number]);
            } elseif ($ending instanceof Branch) {
                $target->ending = new Branch($valMap[$ending->condition], $blockMap[$ending->then->number], $blockMap[$ending->else->number]);
            } elseif ($ending instanceof BranchCompare) {
                $target->ending = new BranchCompare($ending->comparison, $valMap[$ending->left], $valMap[$ending->right], $blockMap[$ending->then->number], $blockMap[$ending->else->number]);
            } else {
                throw new \LogicException('Cannot inline ending ' . ($ending ? $ending::class : 'null'));
            }
            $target->steps = $steps;
            if ($i > 0) {
                $newBlocks[] = $target;
            }
        }
        $newBlocks[] = $after;

        $added = count($newBlocks);
        array_splice($caller->blocks, $bIdx + 1, 0, $newBlocks);
        foreach ($caller->loops as $idx => [$mark, $from, $to]) {
            $caller->loops[$idx] = [
                $mark,
                $from > $bIdx ? $from + $added : $from,
                $to > $bIdx ? $to + $added : $to,
            ];
        }
    }

    /** @param array<int, int> $map */
    private static function cloneStep(Step $step, array $map, bool $markUnchecked): Step
    {
        return match (true) {
            $step instanceof Constant => new Constant($map[$step->result], $step->value),
            $step instanceof Copy => new Copy($map[$step->result], $map[$step->value], $step->replaces),
            $step instanceof Calculate => new Calculate($map[$step->result], $step->operator, $map[$step->left], $map[$step->right], $step->position, $step->unchecked || $markUnchecked),
            $step instanceof Compare => new Compare($map[$step->result], $step->comparison, $map[$step->left], $map[$step->right]),
            $step instanceof ToInt => new ToInt($map[$step->result], $map[$step->value], $step->position),
            $step instanceof Call => new Call(
                $step->result === null ? null : $map[$step->result],
                $step->function,
                array_map(static fn(int $a): int => $map[$a], $step->arguments),
                $step->changes === null ? null : $map[$step->changes],
                is_int($step->partOf) ? $map[$step->partOf] : (is_array($step->partOf) ? array_map(static fn(int $a): int => $map[$a], $step->partOf) : null),
            ),
            $step instanceof CallValue => new CallValue(
                $step->result === null ? null : $map[$step->result],
                $map[$step->function],
                array_map(static fn(int $a): int => $map[$a], $step->arguments),
                $step->isWord,
            ),
            $step instanceof StaticText => new StaticText($map[$step->result], $step->text),
            $step instanceof StaticWord => new StaticWord($map[$step->result], $step->word),
            $step instanceof PlaceText => new PlaceText($map[$step->result], $step->position),
            $step instanceof FunctionAddress => new FunctionAddress($map[$step->result], $step->function, $step->isWord),
            $step instanceof Build => new Build(
                $map[$step->result],
                $step->isList,
                array_map(static fn(int $v): int => $map[$v], $step->values),
                $step->types,
                $step->from === null ? null : $map[$step->from],
            ),
            $step instanceof BuildOwned => new BuildOwned(
                $map[$step->result],
                $step->isList,
                array_map(static fn(int $v): int => $map[$v], $step->values),
            ),
            $step instanceof Load => new Load($map[$step->result], $map[$step->address], $step->offset, $step->variant),
            $step instanceof LoadItem => new LoadItem($map[$step->result], $map[$step->list], $map[$step->index], $step->position),
            $step instanceof Store => new Store($map[$step->address], $map[$step->value], $map[$step->variable], $step->offset, $step->isAddress),
            $step instanceof AddressOf => new AddressOf(
                $map[$step->result],
                $map[$step->variable],
                array_map(static fn(int|array $p): int|array => is_array($p) ? [$map[$p[0]], $p[1]] : $p, $step->path),
            ),
            $step instanceof Duplicate => new Duplicate($map[$step->value], $step->type),
            $step instanceof PrintValue => new PrintValue($map[$step->value], $step->type),
            $step instanceof Mark => new Mark($map[$step->result]),
            $step instanceof Release => new Release($map[$step->mark]),
            default => throw new \LogicException('Cannot clone step ' . $step::class),
        };
    }

    /** @param array<int, int> $map */
    private static function remapStepReads(Step $step, array $map): Step
    {
        if ($map === []) {
            return $step;
        }

        return match (true) {
            $step instanceof Copy => ($v = $map[$step->value] ?? $step->value) === $step->value ? $step : new Copy($step->result, $v, $step->replaces),
            $step instanceof Calculate => self::remapBinary($step, $map[$step->left] ?? $step->left, $map[$step->right] ?? $step->right),
            $step instanceof Compare => self::remapCompare($step, $map[$step->left] ?? $step->left, $map[$step->right] ?? $step->right),
            $step instanceof ToInt => ($v = $map[$step->value] ?? $step->value) === $step->value ? $step : new ToInt($step->result, $v, $step->position),
            $step instanceof Call => self::remapCall($step, $map),
            $step instanceof CallValue => self::remapCallValue($step, $map),
            $step instanceof Build => self::remapBuild($step, $map),
            $step instanceof BuildOwned => self::remapBuildOwned($step, $map),
            $step instanceof Load => ($a = $map[$step->address] ?? $step->address) === $step->address ? $step : new Load($step->result, $a, $step->offset, $step->variant),
            $step instanceof LoadItem => self::remapLoadItem($step, $map[$step->list] ?? $step->list, $map[$step->index] ?? $step->index),
            $step instanceof Store => self::remapStore($step, $map[$step->address] ?? $step->address, $map[$step->value] ?? $step->value),
            $step instanceof AddressOf => self::remapAddressOf($step, $map),
            $step instanceof PrintValue => ($v = $map[$step->value] ?? $step->value) === $step->value ? $step : new PrintValue($v, $step->type),
            $step instanceof Release => ($m = $map[$step->mark] ?? $step->mark) === $step->mark ? $step : new Release($m),
            default => $step,
        };
    }

    private static function remapBinary(Calculate $step, int $left, int $right): Calculate
    {
        return $left === $step->left && $right === $step->right ? $step : new Calculate($step->result, $step->operator, $left, $right, $step->position, $step->unchecked);
    }

    private static function remapCompare(Compare $step, int $left, int $right): Compare
    {
        return $left === $step->left && $right === $step->right ? $step : new Compare($step->result, $step->comparison, $left, $right);
    }

    private static function remapLoadItem(LoadItem $step, int $list, int $index): LoadItem
    {
        return $list === $step->list && $index === $step->index ? $step : new LoadItem($step->result, $list, $index, $step->position);
    }

    private static function remapStore(Store $step, int $address, int $value): Store
    {
        return $address === $step->address && $value === $step->value ? $step : new Store($address, $value, $step->variable, $step->offset, $step->isAddress);
    }

    /** @param array<int, int> $map */
    private static function remapCall(Call $step, array $map): Call
    {
        $changed = false;
        $args = [];
        foreach ($step->arguments as $a) {
            $na = $map[$a] ?? $a;
            $changed = $changed || $na !== $a;
            $args[] = $na;
        }

        return $changed ? new Call($step->result, $step->function, $args, $step->changes, $step->partOf) : $step;
    }

    /** @param array<int, int> $map */
    private static function remapCallValue(CallValue $step, array $map): CallValue
    {
        $fn = $map[$step->function] ?? $step->function;
        $changed = $fn !== $step->function;
        $args = [];
        foreach ($step->arguments as $a) {
            $na = $map[$a] ?? $a;
            $changed = $changed || $na !== $a;
            $args[] = $na;
        }

        return $changed ? new CallValue($step->result, $fn, $args, $step->isWord) : $step;
    }

    /** @param array<int, int> $map */
    private static function remapBuild(Build $step, array $map): Build
    {
        $changed = false;
        $values = [];
        foreach ($step->values as $v) {
            $nv = $map[$v] ?? $v;
            $changed = $changed || $nv !== $v;
            $values[] = $nv;
        }

        return $changed ? new Build($step->result, $step->isList, $values, $step->types, $step->from) : $step;
    }

    /** @param array<int, int> $map */
    private static function remapBuildOwned(BuildOwned $step, array $map): BuildOwned
    {
        $changed = false;
        $values = [];
        foreach ($step->values as $v) {
            $nv = $map[$v] ?? $v;
            $changed = $changed || $nv !== $v;
            $values[] = $nv;
        }

        return $changed ? new BuildOwned($step->result, $step->isList, $values) : $step;
    }

    /** @param array<int, int> $map */
    private static function remapAddressOf(AddressOf $step, array $map): AddressOf
    {
        if ($step->path === []) {
            return $step;
        }
        $var = $map[$step->variable] ?? $step->variable;
        $changed = $var !== $step->variable;
        $path = [];
        foreach ($step->path as $p) {
            if (is_array($p)) {
                $ni = $map[$p[0]] ?? $p[0];
                $changed = $changed || $ni !== $p[0];
                $path[] = [$ni, $p[1]];
            } else {
                $path[] = $p;
            }
        }

        return $changed ? new AddressOf($step->result, $var, $path) : $step;
    }

    /** @param array<int, int> $map */
    private static function remapEndingReads(Ending $ending, array $map): Ending
    {
        if ($map === []) {
            return $ending;
        }

        return match (true) {
            $ending instanceof Branch => ($c = $map[$ending->condition] ?? $ending->condition) === $ending->condition ? $ending : new Branch($c, $ending->then, $ending->else),
            $ending instanceof BranchCompare => self::remapBranchCompare($ending, $map[$ending->left] ?? $ending->left, $map[$ending->right] ?? $ending->right),
            $ending instanceof ReturnValue => ($ending->value === null || ($v = $map[$ending->value] ?? $ending->value) === $ending->value) ? $ending : new ReturnValue($v),
            $ending instanceof Stop => ($t = $map[$ending->text] ?? $ending->text) === $ending->text ? $ending : new Stop($t, $ending->position),
            default => $ending,
        };
    }

    private static function remapBranchCompare(BranchCompare $ending, int $left, int $right): BranchCompare
    {
        return $left === $ending->left && $right === $ending->right ? $ending : new BranchCompare($ending->comparison, $left, $right, $ending->then, $ending->else);
    }

    /**
     * All routine names still referenced by calls, addresses, copies, releases, or owned builds.
     *
     * @param list<Routine> $routines
     * @return array<string, true>
     */
    private static function referenced(array $routines): array
    {
        $used = [];
        foreach ($routines as $routine) {
            foreach ($routine->blocks as $block) {
                foreach ($block->steps as $step) {
                    if ($step instanceof Call) {
                        $used[$step->function] = true;
                    } elseif ($step instanceof FunctionAddress) {
                        $used[$step->function] = true;
                    } elseif ($step instanceof Duplicate) {
                        $used[Runtime::copy($step->type)] = true;
                    } elseif ($step instanceof Release) {
                        $used['@release'] = true;
                    } elseif ($step instanceof BuildOwned) {
                        $used[$step->isList ? '@own_growing' : '@own'] = true;
                    }
                }
            }
        }

        return $used;
    }

    // Post-inlining passes: bounds-check elision, CSE + address folding, LICM + register promotion.

    /** Pure raw calls safe to CSE (and subset safe to hoist speculatively). */
    private const array PURE_RAW_CSE = [
        '@and' => true, '@or' => true, '@xor' => true, '@log2' => true, '@double' => true, '@shift_right' => true,
        '@float_abs' => true, '@float_negate' => true, '@float_of' => true, '@float_sqrt' => true,
        '@float_round' => true, '@float_floor' => true, '@float_ceil' => true,
    ];

    private const array PURE_RAW_HOIST = [
        '@and' => true, '@or' => true, '@xor' => true,
        '@float_abs' => true, '@float_negate' => true, '@float_of' => true, '@float_sqrt' => true,
        '@float_round' => true, '@float_floor' => true, '@float_ceil' => true,
    ];

    /**
     * Proves 0 <= index < len(list) for ascending induction-variable loops and drops redundant bounds checks.
     *
     * Assumes, for an item read at the counter of a loop `counter < end`:
     * - The counter is never below 0: it is written twice in all, before the loop with something that is not, and in the loop where a
     *   fixed number above 0 is added, which stops the program before it could go round.
     * - It is below the end where the item is read. That holds from the test on until the step that adds to it, so nothing after that
     *   step in the same round counts, whichever way leads there.
     * - The end is at most the length of the list, all the time. So nothing in the loop writes the end, and nothing writes, copies
     *   or changes the list or takes its address, between the reading of its length and the last round. A Store into the list
     *   changes an item, not the length.
     * What is any other way keeps its check.
     *
     * @return array<int, LoadItem> Those proven in-bounds by an enclosing loop header, by spl_object_id. The step is in it, as the number
     *     of one that is gone is given to another.
     */
    private static function eliminateBoundsChecks(Routine $routine): array
    {
        $blocks = $routine->blocks;
        $blockIndex = [];
        foreach ($blocks as $i => $block) {
            $blockIndex[$block->number] = $i;
        }

        // Collect global def/use/mutation summaries.
        $writes = self::writtenAtStart($routine);
        $onStack = [];
        $resizedLists = [];
        $constants = [];
        $fixedLists = [];
        $lengthLoads = [];
        foreach ($blocks as $bIdx => $block) {
            foreach ($block->steps as $step) {
                $w = $step->writes();
                if ($w !== null) {
                    $writes[$w] = ($writes[$w] ?? 0) + 1;
                    if ($step instanceof Constant && $writes[$w] === 1 && $routine->types[$w] !== Type::float()) {
                        $constants[$w] = $step->value;
                    } else {
                        unset($constants[$w]);
                    }
                    if (($step instanceof Build || $step instanceof BuildOwned) && $step->isList && $writes[$w] === 1) {
                        $fixedLists[$w] = count($step->values);
                    } else {
                        unset($fixedLists[$w]);
                    }
                    if ($step instanceof Load && $step->offset === 8 && $step->variant === null && $writes[$w] === 1) {
                        $lengthLoads[$w] = [$step->address, $bIdx];
                    } else {
                        unset($lengthLoads[$w]);
                    }
                }
                if ($step instanceof AddressOf && $step->path === []) {
                    $onStack[$step->variable] = true;
                    $resizedLists[$step->variable] = true;
                } elseif ($step instanceof Duplicate) {
                    $resizedLists[$step->value] = true;
                } elseif ($step instanceof Call && $step->changes !== null && !str_starts_with($step->function, '@free:')) {
                    $resizedLists[$step->changes] = true;
                }
            }
        }
        foreach ($onStack as $v => $_) {
            unset($constants[$v], $fixedLists[$v], $lengthLoads[$v]);
        }

        // Process loops outermost-to-innermost so inner loops inherit outer induction variables' non-negativity.
        $loops = $routine->loops;
        usort($loops, static fn(array $a, array $b): int => ($b[2] - $b[1]) <=> ($a[2] - $a[1]));

        /** @var array<int, array<int, true>> blockIdx => [var => true] known >= 0 */
        $nonNegAt = [];
        /** @var array<int, LoadItem> */
        $proven = [];

        foreach ($loops as [, $from, $to]) {
            if ($from >= $to || !isset($blocks[$from])) {
                continue;
            }
            $pre = self::findPreheader($blocks, $blockIndex, $from, $to);
            if ($pre === null) {
                continue;
            }
            $header = $blocks[$from];
            $ending = $header->ending;
            if (!$ending instanceof BranchCompare || $ending->comparison !== Comparison::Less) {
                continue;
            }
            $thenIdx = $blockIndex[$ending->then->number] ?? -1;
            $elseIdx = $blockIndex[$ending->else->number] ?? -1;
            if ($thenIdx < $from || $thenIdx >= $to || ($elseIdx >= $from && $elseIdx < $to)) {
                continue;
            }
            $iv = $ending->left;
            $bound = $ending->right;
            if (isset($onStack[$iv]) || isset($onStack[$bound]) || ($writes[$iv] ?? 0) !== 2) {
                continue;
            }
            // Header must not modify $iv or $bound before the comparison.
            foreach ($header->steps as $step) {
                $w = $step->writes();
                if ($w === $iv || $w === $bound) {
                    continue 2;
                }
            }

            // Verify $bound is invariant in the loop and $iv has exactly one write inside the loop: $iv = $iv + posConst.
            $incBlock = null;
            $incStepIdx = null;
            $loopWritten = [];
            $loopResized = [];
            for ($bi = $from; $bi < $to; $bi++) {
                foreach ($blocks[$bi]->steps as $si => $step) {
                    $w = $step->writes();
                    if ($w !== null) {
                        $loopWritten[$w] = true;
                        if ($w === $iv) {
                            if (
                                $incBlock !== null
                                || !$step instanceof Calculate
                                || $step->operator !== Operator::Add
                                || $step->unchecked
                                || $step->left !== $iv
                                || !isset($constants[$step->right])
                                || $constants[$step->right] <= 0
                            ) {
                                continue 3;
                            }
                            $incBlock = $bi;
                            $incStepIdx = $si;
                        }
                    }
                    if ($step instanceof AddressOf && $step->path === []) {
                        $loopResized[$step->variable] = true;
                    } elseif ($step instanceof Duplicate) {
                        $loopResized[$step->value] = true;
                    } elseif ($step instanceof Call && $step->changes !== null) {
                        $loopResized[$step->changes] = true;
                    }
                }
            }
            if ($incBlock === null || isset($loopWritten[$bound])) {
                continue;
            }

            // Check $iv's initial write in $pre: must prove $iv >= 0.
            $initOk = false;
            foreach ($blocks[$pre]->steps as $step) {
                if ($step->writes() !== $iv) {
                    continue;
                }
                if ($step instanceof Constant && $step->value >= 0) {
                    $initOk = true;
                } elseif (
                    $step instanceof Calculate
                    && $step->operator === Operator::Add
                    && !$step->unchecked
                    && (
                        (isset($nonNegAt[$pre][$step->left]) && isset($constants[$step->right]) && $constants[$step->right] >= 0)
                        || (isset($nonNegAt[$pre][$step->right]) && isset($constants[$step->left]) && $constants[$step->left] >= 0)
                    )
                ) {
                    $initOk = true;
                }
            }
            if (!$initOk) {
                continue;
            }

            // Find all blocks in [$from + 1, $to) that execute strictly before $incBlock (not reachable from $incBlock inside loop).
            $afterInc = [];
            $queue = [];
            foreach ($blocks[$incBlock]->ending?->targets() ?? [] as $t) {
                $ti = $blockIndex[$t->number] ?? -1;
                if ($ti > $from && $ti < $to && !isset($afterInc[$ti])) {
                    $afterInc[$ti] = true;
                    $queue[] = $ti;
                }
            }
            while ($queue !== []) {
                $cur = array_pop($queue);
                foreach ($blocks[$cur]->ending?->targets() ?? [] as $t) {
                    $ti = $blockIndex[$t->number] ?? -1;
                    if ($ti > $from && $ti < $to && !isset($afterInc[$ti])) {
                        $afterInc[$ti] = true;
                        $queue[] = $ti;
                    }
                }
            }

            // Determine which lists have len(list) >= $bound throughout this loop.
            $boundConst = $constants[$bound] ?? null;
            $boundList = null;
            if (isset($lengthLoads[$bound])) {
                [$listVar, $loadBlock] = $lengthLoads[$bound];
                if (!isset($loopWritten[$listVar]) && !isset($loopResized[$listVar])) {
                    if ($loadBlock === $pre) {
                        // Ensure $listVar is not resized after the Load in $pre.
                        $seenLoad = false;
                        $safeInPre = true;
                        foreach ($blocks[$pre]->steps as $step) {
                            if ($step instanceof Load && $step->result === $bound) {
                                $seenLoad = true;
                                continue;
                            }
                            if ($seenLoad && (
                                $step->writes() === $listVar
                                || ($step instanceof AddressOf && $step->path === [] && $step->variable === $listVar)
                                || ($step instanceof Duplicate && $step->value === $listVar)
                                || ($step instanceof Call && $step->changes === $listVar)
                            )) {
                                $safeInPre = false;
                                break;
                            }
                        }
                        if ($safeInPre) {
                            $boundList = $listVar;
                        }
                    } elseif (!isset($resizedLists[$listVar]) && ($writes[$listVar] ?? 0) <= 1) {
                        $boundList = $listVar;
                    }
                }
            }

            for ($bi = $from + 1; $bi < $to; $bi++) {
                if (isset($afterInc[$bi])) {
                    continue;
                }
                if ($bi !== $incBlock) {
                    $nonNegAt[$bi][$iv] = true;
                }
                $limit = $bi === $incBlock ? $incStepIdx : count($blocks[$bi]->steps);
                for ($si = 0; $si < $limit; $si++) {
                    $step = $blocks[$bi]->steps[$si];
                    if (!$step instanceof LoadItem || $step->position === null || $step->index !== $iv) {
                        continue;
                    }
                    $list = $step->list;
                    if (isset($loopWritten[$list]) || isset($loopResized[$list])) {
                        continue;
                    }
                    $inBounds = $list === $boundList
                        || ($boundConst !== null && isset($fixedLists[$list]) && !isset($resizedLists[$list]) && $boundConst <= $fixedLists[$list]);
                    if ($inBounds) {
                        $newStep = new LoadItem($step->result, $step->list, $step->index, null);
                        $blocks[$bi]->steps[$si] = $newStep;
                        $proven[spl_object_id($newStep)] = $newStep;
                    }
                }
            }
        }

        return $proven;
    }

    /**
     * Local CSE (inheriting from a unique strictly-preceding predecessor), AddressOf prefix reuse
     * from available LoadItems, and folding single-field AddressOf into Load/Store offsets.
     *
     * Remembers which value has the result of a calculation ($pure), a word of memory ($mem) or an address ($addrOff), by the numbers of the
     * values that it was worked out from. That says something only as long as all of them still are what they were then, so:
     * - A step that writes a value forgets all that has it as a result or an operand, and is remembered itself only when it does not write
     *   one of its own operands, as `x += y` and `i = xs[i]` do.
     * - Values with their address taken are never in it.
     * - A word of memory is also forgotten at every step that may write there: any call that is not pure, a Release, and a Store
     *   unless it can be shown to go elsewhere, see mayBeSameWord().
     * A block begins with what the one before it had at its end when that is the only way there; else it begins with nothing.
     */
    private static function cseAndFoldAddresses(Routine $routine, bool $isRuntime): bool
    {
        $blocks = $routine->blocks;
        $count = count($blocks);
        if ($count === 0) {
            return false;
        }
        // Skip trivial routines where no CSE or AddressOf folding can happen.
        $hasCandidate = false;
        $totalSteps = 0;
        $onStack = [];
        foreach ($blocks as $block) {
            $totalSteps += count($block->steps);
            foreach ($block->steps as $step) {
                if ($step instanceof AddressOf) {
                    if ($step->path === []) {
                        $onStack[$step->variable] = true;
                    } else {
                        $hasCandidate = true;
                    }
                } elseif (!$hasCandidate && ($step instanceof Calculate || $step instanceof Compare || $step instanceof LoadItem || $step instanceof Load || ($step instanceof Call && isset(self::PURE_RAW_CSE[$step->function])))) {
                    $hasCandidate = true;
                }
            }
        }
        if (!$hasCandidate || $totalSteps < 3) {
            return false;
        }

        $blockIndex = [];
        $predCount = [];
        $uniquePred = [];
        if ($count > 1) {
            foreach ($blocks as $i => $block) {
                $blockIndex[$block->number] = $i;
            }
            $predCount = array_fill(0, $count, 0);
            $predCount[0] = 1;
            foreach ($blocks as $i => $block) {
                foreach ($block->ending?->targets() ?? [] as $target) {
                    $ti = $blockIndex[$target->number] ?? -1;
                    if ($ti >= 0) {
                        $predCount[$ti]++;
                        $uniquePred[$ti] = $i;
                    }
                }
            }
        }

        $outPure = [];
        $outPureByVar = [];
        $outMem = [];
        $outMemByVar = [];
        $outAddr = [];
        $outAddrByBase = [];
        $changed = false;
        $floatType = Type::float();

        foreach ($blocks as $i => $block) {
            if (($predCount[$i] ?? 0) === 1 && isset($uniquePred[$i]) && $uniquePred[$i] < $i) {
                $p = $uniquePred[$i];
                $pure = $outPure[$p] ?? [];
                $pureByVar = $outPureByVar[$p] ?? [];
                $mem = $outMem[$p] ?? [];
                $memByVar = $outMemByVar[$p] ?? [];
                $addrOff = $outAddr[$p] ?? [];
                $addrByBase = $outAddrByBase[$p] ?? [];
            } else {
                $pure = $pureByVar = $mem = $memByVar = $addrOff = $addrByBase = [];
            }

            foreach ($block->steps as $si => $step) {
                // 1. Fold single-field AddressOf into Load / Store offsets.
                if ($step instanceof Load && isset($addrOff[$step->address])) {
                    [$base, $off] = $addrOff[$step->address];
                    $newOff = $step->offset + $off;
                    if ($newOff >= -0x80000000 && $newOff <= 0x7FFFFFFF) {
                        $step = new Load($step->result, $base, $newOff, $step->variant);
                        $block->steps[$si] = $step;
                        $changed = true;
                    }
                } elseif ($step instanceof Store && isset($addrOff[$step->address])) {
                    [$base, $off] = $addrOff[$step->address];
                    $newOff = $step->offset + $off;
                    if ($newOff >= -0x80000000 && $newOff <= 0x7FFFFFFF) {
                        $step = new Store($base, $step->value, $step->variable, $newOff, $step->isAddress);
                        $block->steps[$si] = $step;
                        $changed = true;
                    }
                } elseif (
                    $step instanceof AddressOf
                    && count($step->path) >= 2
                    && is_array($step->path[0])
                ) {
                    $itemKey = "I:{$step->variable}:{$step->path[0][0]}";
                    if (isset($mem[$itemKey])) {
                        $step = new AddressOf($step->result, $mem[$itemKey][0], array_slice($step->path, 1));
                        $block->steps[$si] = $step;
                        $changed = true;
                    }
                }

                // 2. Check CSE hit before invalidating written value.
                $w = $step->writes();
                $canReplace = $w !== null && !isset($onStack[$w]) && !isset($routine->owners[$w]);
                $pureKey = null;
                if ($canReplace) {
                    if ($step instanceof Calculate || $step instanceof Compare || ($step instanceof Call && isset(self::PURE_RAW_CSE[$step->function]))) {
                        $pureKey = self::pureKey($step, $routine);
                        if ($pureKey !== null && isset($pure[$pureKey])) {
                            $cached = $pure[$pureKey];
                            if ($cached !== $w && ($routine->types[$cached] === $floatType) === ($routine->types[$w] === $floatType)) {
                                $block->steps[$si] = $step = new Copy($w, $cached);
                                $changed = true;
                            }
                        }
                    } elseif ($step instanceof LoadItem) {
                        $memKey = "I:{$step->list}:{$step->index}";
                        if (isset($mem[$memKey])) {
                            $cached = $mem[$memKey][0];
                            if ($cached !== $w && ($routine->types[$cached] === $floatType) === ($routine->types[$w] === $floatType)) {
                                $block->steps[$si] = $step = new Copy($w, $cached);
                                $changed = true;
                            }
                        }
                    } elseif ($step instanceof Load && $step->variant === null) {
                        $memKey = "L:{$step->address}:{$step->offset}";
                        if (isset($mem[$memKey])) {
                            $cached = $mem[$memKey][0];
                            if ($cached !== $w && ($routine->types[$cached] === $floatType) === ($routine->types[$w] === $floatType)) {
                                $block->steps[$si] = $step = new Copy($w, $cached);
                                $changed = true;
                            }
                        }
                    }
                }

                // 3. O(1)-amortized invalidation via reverse maps.
                $c = $step instanceof Duplicate ? $step->value : ($step instanceof Store ? null : $step->changes());
                if ($w !== null) {
                    if (isset($pureByVar[$w])) {
                        foreach ($pureByVar[$w] as $k => $_) {
                            unset($pure[$k]);
                        }
                        unset($pureByVar[$w]);
                    }
                    if (isset($memByVar[$w])) {
                        foreach ($memByVar[$w] as $k => $_) {
                            unset($mem[$k]);
                        }
                        unset($memByVar[$w]);
                    }
                    unset($addrOff[$w]);
                    if (isset($addrByBase[$w])) {
                        foreach ($addrByBase[$w] as $a => $_) {
                            unset($addrOff[$a]);
                        }
                        unset($addrByBase[$w]);
                    }
                }
                if ($c !== null && $c !== $w) {
                    if (isset($pureByVar[$c])) {
                        foreach ($pureByVar[$c] as $k => $_) {
                            unset($pure[$k]);
                        }
                        unset($pureByVar[$c]);
                    }
                    if (isset($memByVar[$c])) {
                        foreach ($memByVar[$c] as $k => $_) {
                            unset($mem[$k]);
                        }
                        unset($memByVar[$c]);
                    }
                    unset($addrOff[$c]);
                    if (isset($addrByBase[$c])) {
                        foreach ($addrByBase[$c] as $a => $_) {
                            unset($addrOff[$a]);
                        }
                        unset($addrByBase[$c]);
                    }
                }
                if (isset($onStack[$w ?? -1]) || isset($onStack[$c ?? -1])) {
                    // It is in memory, and somebody may have its address.
                    $mem = $memByVar = [];
                }
                if ($step instanceof Store) {
                    if ($isRuntime) {
                        $mem = $memByVar = [];
                    } elseif ($mem !== []) {
                        $stored = self::storedKind($step, $routine);
                        $struct = $routine->types[$step->address];
                        foreach ($mem as $k => [, $kind, $isItem, $from, $offset]) {
                            // A field of a struct is never an item of a list, nor another field of the same struct.
                            $isElsewhere = $struct->isStruct && ($isItem || ($from === $struct && $offset !== $step->offset));
                            if (!$isElsewhere && self::mayBeSameWord($kind, $stored)) {
                                unset($mem[$k]);
                            }
                        }
                    }
                } elseif (
                    $step instanceof CallValue
                    || $step instanceof Duplicate
                    || $step instanceof Release
                    || $step instanceof PrintValue
                    || ($step instanceof Call && !isset(self::PURE_RAW_CSE[$step->function]))
                ) {
                    $mem = $memByVar = [];
                }

                // 4. Record newly available expressions / loads / address offsets.
                // Not when it has written what it was worked out from: these are then no longer the operands of what is in it.
                if ($canReplace && !in_array($w, $step->reads(), true)) {
                    if ($pureKey !== null && !$step instanceof Copy) {
                        $ops = $step->reads();
                        $ok = true;
                        foreach ($ops as $op) {
                            if (isset($onStack[$op])) {
                                $ok = false;
                                break;
                            }
                        }
                        if ($ok) {
                            $pure[$pureKey] = $w;
                            $pureByVar[$w][$pureKey] = true;
                            foreach ($ops as $op) {
                                $pureByVar[$op][$pureKey] = true;
                            }
                        }
                    } elseif ($step instanceof LoadItem && !isset($onStack[$step->list]) && !isset($onStack[$step->index])) {
                        $mk = "I:{$step->list}:{$step->index}";
                        $mem[$mk] = [$w, self::kind($routine->types[$w]), true, null, 0];
                        $memByVar[$w][$mk] = $memByVar[$step->list][$mk] = $memByVar[$step->index][$mk] = true;
                    } elseif ($step instanceof Load && $step->variant === null && !isset($onStack[$step->address])) {
                        $mk = "L:{$step->address}:{$step->offset}";
                        $mem[$mk] = [$w, self::kind($routine->types[$w]), false, $routine->types[$step->address], $step->offset];
                        $memByVar[$w][$mk] = $memByVar[$step->address][$mk] = true;
                    } elseif (
                        $step instanceof AddressOf
                        && count($step->path) === 1
                        && is_int($step->path[0])
                        && !isset($onStack[$step->variable])
                    ) {
                        $addrOff[$w] = [$step->variable, 8 * $step->path[0]];
                        $addrByBase[$step->variable][$w] = true;
                    }
                }
            }

            // Only save outgoing tables if some successor has this block as its unique predecessor.
            if ($count > 1) {
                $save = false;
                foreach ($block->ending?->targets() ?? [] as $target) {
                    $ti = $blockIndex[$target->number] ?? -1;
                    if ($ti > $i && $predCount[$ti] === 1) {
                        $save = true;
                        break;
                    }
                }
                if ($save) {
                    $outPure[$i] = $pure;
                    $outPureByVar[$i] = $pureByVar;
                    $outMem[$i] = $mem;
                    $outMemByVar[$i] = $memByVar;
                    $outAddr[$i] = $addrOff;
                    $outAddrByBase[$i] = $addrByBase;
                }
            }
        }

        return $changed;
    }

    /**
     * What a word in memory is, as far as a Store tells two of them apart: a float, a number (also a bool), or an address. Not finer, as
     * one place can hold two types of functions, or a text that is there and one that may be missing.
     */
    private static function kind(Type $type): string
    {
        return match ($type) {
            Type::float() => 'float',
            Type::int(), Type::bool() => 'number',
            default => 'address',
        };
    }

    private static function storedKind(Store $step, Routine $routine): string
    {
        return $step->isAddress ? 'address' : self::kind($routine->types[$step->value]);
    }

    /** Whether a word that was read as one kind can be one that is written as another: an address is also read as a number, to free it. */
    private static function mayBeSameWord(string $read, string $stored): bool
    {
        return $read === $stored || ($stored === 'address' && $read === 'number');
    }

    private static function pureKey(Step $step, Routine $routine): ?string
    {
        if ($step instanceof Calculate) {
            $isFloat = $routine->types[$step->result] === Type::float() ? 1 : 0;
            $unchecked = $step->unchecked ? 1 : 0;
            $l = $step->left;
            $r = $step->right;
            if (
                $step->operator === Operator::Add
                || $step->operator === Operator::Multiply
                || $step->operator === Operator::And
                || $step->operator === Operator::Or
                || $step->operator === Operator::Xor
            ) {
                if ($l > $r) {
                    [$l, $r] = [$r, $l];
                }
            }

            return "C:{$isFloat}:{$unchecked}:{$step->operator->value}:{$l}:{$r}";
        }
        if ($step instanceof Compare) {
            $isFloat = $routine->types[$step->left] === Type::float() ? 1 : 0;

            return "M:{$isFloat}:{$step->comparison->value}:{$step->left}:{$step->right}";
        }
        if ($step instanceof Call && $step->result !== null && isset(self::PURE_RAW_CSE[$step->function])) {
            return "F:{$step->function}:" . implode(',', $step->arguments);
        }

        return null;
    }

    /**
     * Promotes loop-invariant address-taken variables into registers and hoists invariant
     * non-trapping computations, proven-in-bounds LoadItems, and invariant struct field Loads.
     *
     * A step moves to before the loop when it gives the same there as in every round. Assumes that
     * - no step of the loop writes or changes what it reads, or takes the address of that;
     * - its result is written nowhere else, and is no parameter, so nobody can see that it is there sooner;
     * - it may run although the loop has no round, or never comes to it: it cannot stop the program (see canHoistStep), and an address that it
     *   reads from is that of a struct which was there before the loop, as a value with the type of a struct is never "none";
     * - what it reads from memory is written nowhere in the loop: there is no call that is not pure, and no Store of the same kind
     *   but into another field of that struct.
     * A variable with its address taken gets a copy in a register when nothing in the loop writes it or takes its address.
     *
     * @param array<int, LoadItem> $provenInBounds
     */
    private static function hoistLoopInvariants(Routine $routine, bool $isRuntime, array $provenInBounds): bool
    {
        $blocks = $routine->blocks;
        $blockIndex = [];
        $writes = self::writtenAtStart($routine);
        $onStack = [];
        foreach ($blocks as $i => $block) {
            $blockIndex[$block->number] = $i;
            foreach ($block->steps as $step) {
                $w = $step->writes();
                if ($w !== null) {
                    $writes[$w] = ($writes[$w] ?? 0) + 1;
                }
                if ($step instanceof AddressOf && $step->path === []) {
                    $onStack[$step->variable] = true;
                }
            }
        }

        // Innermost to outermost so values hoisted out of an inner loop can hoist out of outer loops too.
        $loops = $routine->loops;
        usort($loops, static fn(array $a, array $b): int => ($a[2] - $a[1]) <=> ($b[2] - $b[1]));

        $changed = false;

        foreach ($loops as [, $from, $to]) {
            if ($from >= $to || !isset($blocks[$from])) {
                continue;
            }
            $pre = self::findPreheader($blocks, $blockIndex, $from, $to);
            if ($pre === null) {
                continue;
            }

            // Collect loop mutations and reads.
            $writtenInLoop = [];
            $stackMutatedInLoop = [];
            $readInLoop = [];
            $hasNonPureCall = false;
            $storedKinds = [];
            $structStoreOffsets = [];

            for ($bi = $from; $bi < $to; $bi++) {
                foreach ($blocks[$bi]->steps as $step) {
                    foreach ($step->reads() as $r) {
                        $readInLoop[$r] = true;
                    }
                    $w = $step->writes();
                    if ($w !== null) {
                        $writtenInLoop[$w] = true;
                        $stackMutatedInLoop[$w] = true;
                    }
                    if ($step instanceof AddressOf && $step->path === []) {
                        $writtenInLoop[$step->variable] = true;
                        $stackMutatedInLoop[$step->variable] = true;
                    } elseif ($step instanceof Duplicate) {
                        $writtenInLoop[$step->value] = true;
                        $stackMutatedInLoop[$step->value] = true;
                        $hasNonPureCall = true;
                    } elseif ($step instanceof Store) {
                        if ($isRuntime) {
                            $hasNonPureCall = true;
                        } else {
                            $addrType = $routine->types[$step->address];
                            if ($addrType->isStruct) {
                                $structStoreOffsets[spl_object_id($addrType) . ':' . $step->offset] = true;
                            } else {
                                $storedKinds[self::storedKind($step, $routine)] = true;
                            }
                        }
                    } elseif ($step instanceof Call) {
                        if ($step->changes !== null) {
                            $writtenInLoop[$step->changes] = true;
                            $stackMutatedInLoop[$step->changes] = true;
                        }
                        if (!isset(self::PURE_RAW_CSE[$step->function])) {
                            $hasNonPureCall = true;
                        }
                    } elseif ($step instanceof CallValue || $step instanceof PrintValue) {
                        $hasNonPureCall = true;
                    }
                }
                foreach ($blocks[$bi]->ending?->reads() ?? [] as $r) {
                    $readInLoop[$r] = true;
                }
            }

            // 1. Register-promote loop-invariant onStack variables into a register copy in $pre.
            $promoteMap = [];
            foreach ($onStack as $var => $_) {
                if (isset($readInLoop[$var]) && !isset($stackMutatedInLoop[$var])) {
                    $reg = $routine->add($routine->types[$var]);
                    $blocks[$pre]->steps[] = new Copy($reg, $var);
                    $writes[$reg] = 1;
                    $promoteMap[$var] = $reg;
                    $changed = true;
                }
            }
            if ($promoteMap !== []) {
                for ($bi = $from; $bi < $to; $bi++) {
                    foreach ($blocks[$bi]->steps as $si => $step) {
                        $blocks[$bi]->steps[$si] = self::remapStepReads($step, $promoteMap);
                    }
                    if ($blocks[$bi]->ending !== null) {
                        $blocks[$bi]->ending = self::remapEndingReads($blocks[$bi]->ending, $promoteMap);
                    }
                }
            }

            // Direct loop body block (if header ends in BranchCompare to body/exit).
            $directBody = null;
            $hdrEnd = $blocks[$from]->ending;
            if ($hdrEnd instanceof BranchCompare) {
                $tIdx = $blockIndex[$hdrEnd->then->number] ?? -1;
                $eIdx = $blockIndex[$hdrEnd->else->number] ?? -1;
                if ($tIdx > $from && $tIdx < $to && ($eIdx < $from || $eIdx >= $to)) {
                    $directBody = $tIdx;
                } elseif ($eIdx > $from && $eIdx < $to && ($tIdx < $from || $tIdx >= $to)) {
                    $directBody = $eIdx;
                }
            }

            // 2. Iteratively hoist loop-invariant non-trapping steps to $blocks[$pre].
            $hoistedAny = true;
            while ($hoistedAny) {
                $hoistedAny = false;
                for ($bi = $from; $bi < $to; $bi++) {
                    $kept = [];
                    foreach ($blocks[$bi]->steps as $step) {
                        $w = $step->writes();
                        if (
                            $w === null
                            || ($writes[$w] ?? 0) !== 1
                            || isset($onStack[$w])
                            || isset($routine->owners[$w])
                            || !self::canHoistStep($step, $routine, $isRuntime, $hasNonPureCall, $storedKinds, $structStoreOffsets, $provenInBounds, $bi === $from || $bi === $directBody)
                        ) {
                            $kept[] = $step;
                            continue;
                        }
                        $invariant = true;
                        foreach ($step->reads() as $op) {
                            if (isset($writtenInLoop[$op]) || isset($onStack[$op])) {
                                $invariant = false;
                                break;
                            }
                        }
                        if (!$invariant) {
                            $kept[] = $step;
                            continue;
                        }
                        $blocks[$pre]->steps[] = $step;
                        unset($writtenInLoop[$w]);
                        $hoistedAny = true;
                        $changed = true;
                    }
                    if (count($kept) !== count($blocks[$bi]->steps)) {
                        $blocks[$bi]->steps = $kept;
                    }
                }
            }
        }

        return $changed;
    }

    /**
     * @param array<string, true> $storedKinds What is stored in the loop but into a field of a known struct.
     * @param array<string, true> $structStoreOffsets
     * @param array<int, LoadItem> $provenInBounds
     */
    private static function canHoistStep(
        Step $step,
        Routine $routine,
        bool $isRuntime,
        bool $hasNonPureCall,
        array $storedKinds,
        array $structStoreOffsets,
        array $provenInBounds,
        bool $inDirectBody,
    ): bool {
        if ($step instanceof Compare) {
            return true;
        }
        if ($step instanceof Calculate) {
            if ($routine->types[$step->result] === Type::float()) {
                return $step->operator !== Operator::Divide;
            }

            return self::neverStops($step, $isRuntime);
        }
        if ($step instanceof Call && $step->result !== null && isset(self::PURE_RAW_HOIST[$step->function])) {
            return true;
        }
        if ($step instanceof LoadItem && $step->position === null && !$isRuntime && !$hasNonPureCall && $inDirectBody && isset($provenInBounds[spl_object_id($step)])) {
            return !self::isStored($step->result, $routine, $storedKinds);
        }
        if ($step instanceof Load && $step->variant === null && !$isRuntime && !$hasNonPureCall) {
            $addrType = $routine->types[$step->address];
            if (!$addrType->isStruct) {
                return false;
            }
            if (self::isStored($step->result, $routine, $storedKinds)) {
                return false;
            }

            return !isset($structStoreOffsets[spl_object_id($addrType) . ':' . $step->offset]);
        }

        return false;
    }

    /** @param array<string, true> $storedKinds */
    private static function isStored(int $result, Routine $routine, array $storedKinds): bool
    {
        $kind = self::kind($routine->types[$result]);

        return array_any(array_keys($storedKinds), static fn(string $stored): bool => self::mayBeSameWord($kind, $stored));
    }

    /**
     * Finds the unique preheader block jumping unconditionally into loop [$from, $to),
     * ensuring $from is the sole loop entry.
     *
     * @param list<Block> $blocks
     * @param array<int, int> $blockIndex
     */
    private static function findPreheader(array $blocks, array $blockIndex, int $from, int $to): ?int
    {
        $pre = null;
        foreach ($blocks as $i => $block) {
            if ($i >= $from && $i < $to) {
                continue;
            }
            foreach ($block->ending?->targets() ?? [] as $target) {
                $ti = $blockIndex[$target->number] ?? -1;
                if ($ti === $from) {
                    if ($pre !== null) {
                        return null;
                    }
                    $pre = $i;
                } elseif ($ti > $from && $ti < $to) {
                    // Secondary entry into the middle of the loop.
                    return null;
                }
            }
        }
        if ($pre === null || $pre >= $from || !$blocks[$pre]->ending instanceof Jump) {
            return null;
        }

        return $pre;
    }
}
