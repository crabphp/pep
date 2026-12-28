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
        foreach ($routines as $routine) {
            self::simplify($routine);
        }

        // Two rounds of inlining let nested helpers (e.g. @own_growing -> @size_class/@class_size) collapse.
        for ($round = 0; $round < 2; $round++) {
            $inlineable = self::findInlineable($routines);
            if ($inlineable === []) {
                break;
            }
            $anyInlined = false;
            foreach ($routines as $routine) {
                if (self::inlineInto($routine, $inlineable)) {
                    self::simplify($routine);
                    $anyInlined = true;
                }
            }
            if (!$anyInlined) {
                break;
            }
        }

        // Drop runtime helpers that are no longer referenced anywhere.
        $used = self::referenced($routines);
        $routines = array_values(array_filter(
            $routines,
            static fn(Routine $routine): bool => $routine->name === '' || $routine->name[0] !== '@' || isset($used[$routine->name]) || isset(self::NEVER_INLINE[$routine->name]),
        ));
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

    /** Returns whether any conditional branch was folded into an unconditional jump. */
    private static function foldConstants(Routine $routine, bool $isRuntime): bool
    {
        $writes = [];
        $constants = [];
        $onStack = [];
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
                }
            }
        }
        foreach ($onStack as $var => $_) {
            unset($constants[$var]);
        }

        $foldedBranch = false;
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($routine->blocks as $block) {
                foreach ($block->steps as $index => $step) {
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
                    '@shift_right' => $b >= 0 && $b < 64 ? ($b === 0 ? $a : (($a >> $b) & ((1 << (64 - $b)) - 1))) : null,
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
     */
    private static function propagateCopies(Routine $routine): void
    {
        $writes = [];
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

        $isFloat = static fn(int $v): bool => $routine->types[$v] === Type::float();
        $global = [];
        foreach ($routine->blocks as $block) {
            foreach ($block->steps as $step) {
                if (
                    $step instanceof Copy && !$step->replaces
                    && ($writes[$step->result] ?? 0) === 1
                    && !isset($onStack[$step->result], $onStack[$step->value], $changedVars[$step->result], $changedVars[$step->value], $routine->owners[$step->result])
                    && (($writes[$step->value] ?? 0) === 0 || isset($constants[$step->value]))
                    && $isFloat($step->result) === $isFloat($step->value)
                ) {
                    $global[$step->result] = $step->value;
                }
            }
        }

        $resolve = static function (int $v, array $map): int {
            while (isset($map[$v])) {
                $v = $map[$v];
            }
            return $v;
        };

        foreach ($routine->blocks as $block) {
            $local = $global;
            foreach ($block->steps as $index => $step) {
                $block->steps[$index] = $step = self::remapStepReads($step, $local, $resolve);

                $w = $step->writes();
                $c = $step->changes();
                if ($w !== null || $c !== null) {
                    foreach ($local as $dst => $src) {
                        if ($dst === $w || $src === $w || $dst === $c || $src === $c) {
                            unset($local[$dst]);
                        }
                    }
                }

                if (
                    $step instanceof Copy && !$step->replaces
                    && $step->result !== $step->value
                    && !isset($onStack[$step->result], $onStack[$step->value], $routine->owners[$step->result])
                    && !isset($changedVars[$step->result])
                    && $isFloat($step->result) === $isFloat($step->value)
                ) {
                    $local[$step->result] = $resolve($step->value, $local);
                }
            }
            if ($block->ending !== null) {
                $block->ending = self::remapEndingReads($block->ending, $local, $resolve);
            }
        }
    }

    /** Eliminates pure steps whose result is never read. */
    private static function removeDead(Routine $routine, bool $isRuntime): void
    {
        $onStack = [];
        foreach ($routine->blocks as $block) {
            foreach ($block->steps as $step) {
                if ($step instanceof AddressOf && $step->path === []) {
                    $onStack[$step->variable] = true;
                }
            }
        }

        do {
            $used = $onStack;
            foreach ($routine->blocks as $block) {
                foreach ($block->steps as $step) {
                    foreach ($step->reads() as $v) {
                        $used[$v] = true;
                    }
                }
                foreach ($block->ending?->reads() ?? [] as $v) {
                    $used[$v] = true;
                }
            }

            $removed = false;
            foreach ($routine->blocks as $block) {
                $kept = [];
                foreach ($block->steps as $step) {
                    $w = $step->writes();
                    if ($w !== null && !isset($used[$w]) && self::isPure($step, $isRuntime)) {
                        $removed = true;
                        continue;
                    }
                    $kept[] = $step;
                }
                if (count($kept) !== count($block->steps)) {
                    $block->steps = $kept;
                }
            }
        } while ($removed);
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
            $step instanceof AddressOf => !array_any($step->path, is_array(...)),
            $step instanceof Calculate => $isRuntime || $step->unchecked || $step->operator === Operator::And || $step->operator === Operator::Or || $step->operator === Operator::Xor,
            $step instanceof Call => in_array($step->function, ['@and', '@or', '@xor', '@log2', '@double', '@shift_right', '@float_abs', '@float_negate', '@float_of', '@load', '@load_byte', '@item'], true),
            default => false,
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
                if ($markUnchecked && self::hasRuntimeStop($callee)) {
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
                self::splice($caller, $bIdx, $sIdx, $step, $callee, $markUnchecked, $nextBlock);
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

    private static function splice(Routine $caller, int $bIdx, int $sIdx, Call $call, Routine $callee, bool $markUnchecked, int &$nextBlock): void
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
            if (!isset($paramWrites[$p]) && $sameKind) {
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
            $step instanceof Store => new Store($map[$step->address], $map[$step->value], $map[$step->variable]),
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

    /**
     * @param array<int, int> $map
     * @param \Closure(int, array<int, int>): int $r
     */
    private static function remapStepReads(Step $step, array $map, \Closure $r): Step
    {
        if ($map === []) {
            return $step;
        }

        return match (true) {
            $step instanceof Copy => ($v = $r($step->value, $map)) === $step->value ? $step : new Copy($step->result, $v, $step->replaces),
            $step instanceof Calculate => self::remapBinary($step, $r($step->left, $map), $r($step->right, $map)),
            $step instanceof Compare => self::remapCompare($step, $r($step->left, $map), $r($step->right, $map)),
            $step instanceof ToInt => ($v = $r($step->value, $map)) === $step->value ? $step : new ToInt($step->result, $v, $step->position),
            $step instanceof Call => self::remapCall($step, $map, $r),
            $step instanceof CallValue => self::remapCallValue($step, $map, $r),
            $step instanceof Build => self::remapBuild($step, $map, $r),
            $step instanceof BuildOwned => self::remapBuildOwned($step, $map, $r),
            $step instanceof Load => ($a = $r($step->address, $map)) === $step->address ? $step : new Load($step->result, $a, $step->offset, $step->variant),
            $step instanceof LoadItem => self::remapLoadItem($step, $r($step->list, $map), $r($step->index, $map)),
            $step instanceof Store => self::remapStore($step, $r($step->address, $map), $r($step->value, $map)),
            $step instanceof AddressOf => self::remapAddressOf($step, $map, $r),
            $step instanceof PrintValue => ($v = $r($step->value, $map)) === $step->value ? $step : new PrintValue($v, $step->type),
            $step instanceof Release => ($m = $r($step->mark, $map)) === $step->mark ? $step : new Release($m),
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
        return $address === $step->address && $value === $step->value ? $step : new Store($address, $value, $step->variable);
    }

    /** @param array<int, int> $map */
    private static function remapCall(Call $step, array $map, \Closure $r): Call
    {
        $changed = false;
        $args = [];
        foreach ($step->arguments as $a) {
            $na = $r($a, $map);
            $changed = $changed || $na !== $a;
            $args[] = $na;
        }

        return $changed ? new Call($step->result, $step->function, $args, $step->changes, $step->partOf) : $step;
    }

    /** @param array<int, int> $map */
    private static function remapCallValue(CallValue $step, array $map, \Closure $r): CallValue
    {
        $fn = $r($step->function, $map);
        $changed = $fn !== $step->function;
        $args = [];
        foreach ($step->arguments as $a) {
            $na = $r($a, $map);
            $changed = $changed || $na !== $a;
            $args[] = $na;
        }

        return $changed ? new CallValue($step->result, $fn, $args, $step->isWord) : $step;
    }

    /** @param array<int, int> $map */
    private static function remapBuild(Build $step, array $map, \Closure $r): Build
    {
        $changed = false;
        $values = [];
        foreach ($step->values as $v) {
            $nv = $r($v, $map);
            $changed = $changed || $nv !== $v;
            $values[] = $nv;
        }

        return $changed ? new Build($step->result, $step->isList, $values, $step->types, $step->from) : $step;
    }

    /** @param array<int, int> $map */
    private static function remapBuildOwned(BuildOwned $step, array $map, \Closure $r): BuildOwned
    {
        $changed = false;
        $values = [];
        foreach ($step->values as $v) {
            $nv = $r($v, $map);
            $changed = $changed || $nv !== $v;
            $values[] = $nv;
        }

        return $changed ? new BuildOwned($step->result, $step->isList, $values) : $step;
    }

    /** @param array<int, int> $map */
    private static function remapAddressOf(AddressOf $step, array $map, \Closure $r): AddressOf
    {
        if ($step->path === []) {
            return $step;
        }
        $var = $r($step->variable, $map);
        $changed = $var !== $step->variable;
        $path = [];
        foreach ($step->path as $p) {
            if (is_array($p)) {
                $ni = $r($p[0], $map);
                $changed = $changed || $ni !== $p[0];
                $path[] = [$ni, $p[1]];
            } else {
                $path[] = $p;
            }
        }

        return $changed ? new AddressOf($step->result, $var, $path) : $step;
    }

    /**
     * @param array<int, int> $map
     * @param \Closure(int, array<int, int>): int $r
     */
    private static function remapEndingReads(Ending $ending, array $map, \Closure $r): Ending
    {
        if ($map === []) {
            return $ending;
        }

        return match (true) {
            $ending instanceof Branch => ($c = $r($ending->condition, $map)) === $ending->condition ? $ending : new Branch($c, $ending->then, $ending->else),
            $ending instanceof BranchCompare => self::remapBranchCompare($ending, $r($ending->left, $map), $r($ending->right, $map)),
            $ending instanceof ReturnValue => ($ending->value === null || ($v = $r($ending->value, $map)) === $ending->value) ? $ending : new ReturnValue($v),
            $ending instanceof Stop => ($t = $r($ending->text, $map)) === $ending->text ? $ending : new Stop($t, $ending->position),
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
}
