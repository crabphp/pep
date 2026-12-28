<?php

declare(strict_types=1);

namespace Pep;

use Pep\Ir\AddressOf;
use Pep\Ir\Block;
use Pep\Ir\Build;
use Pep\Ir\BuildOwned;
use Pep\Ir\Call;
use Pep\Ir\CallValue;
use Pep\Ir\Constant;
use Pep\Ir\Copy;
use Pep\Ir\Duplicate;
use Pep\Ir\Load;
use Pep\Ir\Mark;
use Pep\Ir\Release;
use Pep\Ir\Routine;
use Pep\Ir\Step;
use Pep\Ir\Store;

/**
 * Decides where a value must be copied: docs/memory.md, "When a value is copied".
 *
 * Storing in a `var` and leaving a function always copy, and are in the IR
 * already. What is left is reading from a `var`, which gives an address inside
 * it. That address is good until the `var` changes or is freed. If the value,
 * or anything built from it, is still needed after such a step, it gets a copy
 * of its own right where it is read.
 */
final class Memory
{
    /** @var array<int, array<int, true>> For each value, the variables it may point into. */
    private array $sources = [];

    /** @var array<int, true> The values that get a copy of their own. */
    private array $copied = [];

    /** @var array<int, int> How often each value is written. */
    private array $writes = [];

    /** @var array<int, int> The last step so far, in this block, that wrote each value. */
    private array $written = [];

    /** @var array<int, int> The step that made each struct and list. */
    private array $builtAt = [];

    /** @var array<int, true> The structs and lists made in owned memory instead. */
    private array $replaced = [];

    /** @var array<int, array{int, int, int}> Fields that a new struct has taken out of a variable: its address, the number of the field and the variable. */
    private array $taken = [];

    /** @param bool $copyAll Copy every value that is read from a variable, to compare with. */
    public static function manage(Routine $routine, bool $copyAll): void
    {
        $pass = new self($routine);
        if ($routine->owners !== []) {
            do {
                $pass->findSources();
                // What may be a result or an error is only on its way to the variable for one of them.
                $more = array_filter(
                    $copyAll ? $pass->sources : $pass->tooOld(),
                    static fn(int $value): bool => $routine->types[$value] !== Type::resultOrError(),
                    ARRAY_FILTER_USE_KEY,
                );
                $pass->copied += array_map(static fn(): bool => true, $more);
            } while ($more !== []);
            $pass->addCopies();
        }
        if (!$copyAll) {
            $pass->findSources();
            $pass->avoidCopies();
            Leaving::manage($routine, $pass->sources);
        }
        $pass->removeMarks();
    }

    private function __construct(
        private readonly Routine $routine,
    ) {}

    private function findSources(): void
    {
        $this->sources = [];
        do {
            $changed = false;
            foreach ($this->routine->blocks as $block) {
                foreach ($block->steps as $step) {
                    $result = $step->writes();
                    if ($result === null || !$this->tracks($result)) {
                        continue;
                    }
                    foreach ($step->origins() as $origin) {
                        $found = isset($this->routine->owners[$origin]) ? [$origin => true] : $this->sources[$origin] ?? [];
                        if (array_diff_key($found, $this->sources[$result] ?? []) !== []) {
                            $this->sources[$result] = ($this->sources[$result] ?? []) + $found;
                            $changed = true;
                        }
                    }
                }
            }
        } while ($changed);
    }

    private function tracks(int $value): bool
    {
        return $this->routine->types[$value]->isInMemory() && !isset($this->routine->owners[$value]) && !isset($this->copied[$value]);
    }

    /** @return array<int, array<int, true>> The values needed after something they point into has changed. */
    private function tooOld(): array
    {
        $needed = $this->neededAfterBlocks();
        $tooOld = [];
        foreach ($this->routine->blocks as $block) {
            $this->backwards($block, $needed[$block->number], function (Step $step, array $needed) use (&$tooOld): void {
                $variable = $step->changes();
                if ($variable === null) {
                    return;
                }
                foreach ($needed as $value => $_) {
                    if (isset($this->sources[$value][$variable])) {
                        $tooOld[$value] = $this->sources[$value];
                    }
                }
            });
        }

        return $tooOld;
    }

    /** @return array<int, array<int, true>> For each block, the values that point into a variable and are used after it. */
    private function neededAfterBlocks(): array
    {
        $before = $after = [];
        foreach ($this->routine->blocks as $block) {
            $before[$block->number] = $after[$block->number] = [];
        }
        $blocks = array_reverse($this->routine->blocks);
        do {
            $changed = false;
            foreach ($blocks as $block) {
                foreach ($block->ending?->targets() ?? [] as $target) {
                    $after[$block->number] += $before[$target->number];
                }
                $needed = $this->backwards($block, $after[$block->number]);
                if (count($needed) !== count($before[$block->number])) {
                    $before[$block->number] = $needed;
                    $changed = true;
                }
            }
        } while ($changed);

        return $after;
    }

    /**
     * @param array<int, true> $needed After the block.
     * @param ?\Closure(Step, array<int, true>): void $visit Gets each step and what is needed after it.
     * @return array<int, true> Before the block.
     */
    private function backwards(Block $block, array $needed, ?\Closure $visit = null): array
    {
        foreach ($block->ending?->reads() ?? [] as $value) {
            if (isset($this->sources[$value])) {
                $needed[$value] = true;
            }
        }
        for ($index = count($block->steps) - 1; $index >= 0; $index--) {
            $step = $block->steps[$index];
            if ($visit !== null) {
                $visit($step, $needed);
            }
            $result = $step->writes();
            if ($result !== null) {
                unset($needed[$result]);
            }
            foreach ($step->reads() as $value) {
                if (isset($this->sources[$value])) {
                    $needed[$value] = true;
                }
            }
        }

        return $needed;
    }

    private function addCopies(): void
    {
        foreach ($this->routine->blocks as $block) {
            $steps = [];
            foreach ($block->steps as $step) {
                $steps[] = $step;
                $result = $step->writes();
                if ($result !== null && isset($this->copied[$result])) {
                    $steps[] = new Duplicate($result, $this->routine->types[$result]);
                }
            }
            $block->steps = $steps;
        }
    }

    /**
     * Storing in a variable copies the value into owned memory. Three cases need no copy:
     *
     * - a variable that is not used again gives its memory away, and holds 0 from then on;
     * - a struct or list made only to be stored is made in owned memory to begin with. What
     *   goes in it is stored in turn, so the same may apply to that;
     * - a struct made from another with `...` takes the fields out of a variable that is not used
     *   again. They hold 0 from then on, so freeing the variable frees only what is left in it.
     */
    private function avoidCopies(): void
    {
        $uses = $this->countUses();
        $needed = $this->variablesNeededAfterBlocks();
        foreach ($this->routine->blocks as $block) {
            // From the back, as what is needed later decides.
            $later = $needed[$block->number];
            $after = [];
            for ($index = count($block->steps) - 1; $index >= 0; $index--) {
                $step = $block->steps[$index];
                $after[$index] = $later;
                $later = $this->variablesNeededBefore($step, $later);
            }
            $made = $this->written = [];
            $steps = [];
            foreach ($block->steps as $index => $step) {
                if ($step instanceof Call && Runtime::isKeep($step->function) && $step->result !== null) {
                    array_push($steps, ...$this->store($step->result, $step->arguments[0], $step->function, $made, $uses, $after[$index]));
                    // Only now, as another part of the new value may have been copied from the same variable.
                    array_push($steps, ...$this->leaveNothing());
                    continue;
                }
                $result = $step->writes();
                if ($result !== null) {
                    // Written twice, by the memory pass itself or on two sides of an `if`, it is not simply that step's result.
                    $made[$result] = isset($made[$result]) ? null : $step;
                    $this->written[$result] = $index;
                    if ($step instanceof Build) {
                        $this->builtAt[$result] = $index;
                    }
                }
                $steps[] = $step;
            }
            $block->steps = $this->withoutUnused($steps);
        }
    }

    /**
     * The steps that put a value into owned memory.
     *
     * @param array<int, ?Step> $made The step that made each value, in this block.
     * @param array<int, int> $uses
     * @param array<int, true> $needed The variables that are used later, or whose memory is.
     * @return list<Step>
     */
    private function store(int $result, int $value, string $keep, array $made, array $uses, array &$needed): array
    {
        $step = $made[$value] ?? null;
        $isOnlyForThis = ($uses[$value] ?? 0) === 1 && ($this->writes[$value] ?? 0) === 1;
        if ($isOnlyForThis && $step instanceof Copy && isset($this->routine->owners[$step->value]) && !isset($needed[$step->value])) {
            // Not twice, as in [s, s].
            $needed[$step->value] = true;

            return [new Copy($result, $value), new Constant($step->value, 0)];
        }
        // It is made here and no longer where it was written, so its parts must still be what they were there.
        $isChanged = $step instanceof Build
            && array_any($step->values, fn(int $part): bool => ($this->written[$part] ?? -1) > $this->builtAt[$value]);
        if (!$isOnlyForThis || !$step instanceof Build || $isChanged) {
            return [new Call($result, $keep, [$value])];
        }

        $variable = $step->from === null ? null : $this->givenUp($step->from, $made, $needed);
        $isTaken = false;
        $type = $this->routine->types[$value];
        $type = $type->inner ?? $type;
        $types = $step->types ?? ($type->item !== null ? array_fill(0, count($step->values), $type->item) : array_column($type->fields, 'type'));
        $steps = $values = [];
        foreach ($step->values as $index => $part) {
            $load = $made[$part] ?? null;
            if (
                $variable !== null && ($isTaken || !isset($needed[$variable]))
                && $types[$index]->isInMemory() && $load instanceof Load && $load->address === $step->from && ($uses[$part] ?? 0) === 1
            ) {
                // Not twice, and not if another part of the new value has the whole variable.
                $needed[$variable] = $isTaken = true;
                $this->taken[] = [$load->address, $index, $variable];
            } elseif ($types[$index]->isInMemory()) {
                $stored = $this->routine->add(Type::int());
                array_push($steps, ...$this->store($stored, $part, Runtime::keep($types[$index]), $made, $uses, $needed));
                $part = $stored;
            }
            $values[] = $part;
        }
        $steps[] = new BuildOwned($result, $step->isList, $values);
        $this->replaced[$value] = true;

        return $steps;
    }

    /**
     * The variable that this is all of, if nothing needs it any more.
     *
     * @param array<int, ?Step> $made
     * @param array<int, true> $needed
     */
    private function givenUp(int $value, array $made, array $needed): ?int
    {
        $step = $made[$value] ?? null;

        return $step instanceof Copy && isset($this->routine->owners[$step->value]) && !isset($needed[$step->value]) ? $step->value : null;
    }

    /** @return list<Step> */
    private function leaveNothing(): array
    {
        $steps = [];
        foreach ($this->taken as [$struct, $field, $variable]) {
            $steps[] = new Constant($nothing = $this->routine->add(Type::int()), 0);
            $steps[] = new AddressOf($place = $this->routine->add(Type::int()), $struct, [$field]);
            $steps[] = new Store($place, $nothing, $variable, isAddress: true);
        }
        $this->taken = [];

        return $steps;
    }

    /**
     * Without the structs and lists that were made in owned memory after all.
     *
     * @param list<Step> $steps
     * @return list<Step>
     */
    private function withoutUnused(array $steps): array
    {
        return array_values(array_filter(
            $steps,
            fn(Step $step): bool => !$step instanceof Build || !isset($this->replaced[$step->result]),
        ));
    }

    /** @return array<int, int> How often each value is read. Also fills $writes. */
    private function countUses(): array
    {
        $uses = [];
        foreach ($this->routine->blocks as $block) {
            foreach ([...$block->steps, $block->ending] as $step) {
                foreach ($step?->reads() ?? [] as $value) {
                    $uses[$value] = ($uses[$value] ?? 0) + 1;
                }
                $result = $step instanceof Step ? $step->writes() : null;
                if ($result !== null) {
                    $this->writes[$result] = ($this->writes[$result] ?? 0) + 1;
                }
            }
        }

        return $uses;
    }

    /**
     * Which variables are read before they get a new value, themselves or
     * through a value that points into them.
     *
     * @return array<int, array<int, true>>
     */
    private function variablesNeededAfterBlocks(): array
    {
        $before = $after = [];
        foreach ($this->routine->blocks as $block) {
            $before[$block->number] = $after[$block->number] = [];
        }
        do {
            $changed = false;
            foreach (array_reverse($this->routine->blocks) as $block) {
                foreach ($block->ending?->targets() ?? [] as $target) {
                    $after[$block->number] += $before[$target->number];
                }
                $needed = $after[$block->number];
                foreach ($block->ending?->reads() ?? [] as $value) {
                    $needed += $this->ownersOf($value);
                }
                foreach (array_reverse($block->steps) as $step) {
                    $needed = $this->variablesNeededBefore($step, $needed);
                }
                if (count($needed) !== count($before[$block->number])) {
                    $before[$block->number] = $needed;
                    $changed = true;
                }
            }
        } while ($changed);

        return $after;
    }

    /**
     * @param array<int, true> $needed
     * @return array<int, true>
     */
    private function variablesNeededBefore(Step $step, array $needed): array
    {
        $result = $step->writes();
        if ($result !== null) {
            unset($needed[$result]);
        }
        if ($step instanceof Call && $step->changes !== null && $step->arguments === [$step->changes]) {
            // Freeing a variable at the end of its scope is no use of it.
            return $needed;
        }
        if ($step instanceof Copy && isset($this->routine->owners[$step->value]) && !$this->routine->types[$step->result]->isInMemory()) {
            // Nor is keeping its address, to free it once it has another value.
            return $needed;
        }
        foreach ($step->reads() as $value) {
            $needed += $this->ownersOf($value);
        }

        return $needed;
    }

    /** @return array<int, true> */
    private function ownersOf(int $value): array
    {
        return isset($this->routine->owners[$value]) ? [$value => true] : $this->sources[$value] ?? [];
    }

    /** A loop or function that makes nothing in scratch memory has nothing to give back. */
    private function removeMarks(): void
    {
        $unused = [];
        foreach ($this->routine->loops as [$mark, $from, $to]) {
            if (!$this->usesScratch(array_slice($this->routine->blocks, $from, $to - $from))) {
                $unused[$mark] = true;
            }
        }
        if ($this->routine->mark !== null && (!$this->usesScratch($this->routine->blocks) || !$this->isRead($this->routine->mark))) {
            $unused[$this->routine->mark] = true;
        }
        foreach ($this->routine->blocks as $block) {
            $block->steps = array_values(array_filter($block->steps, static fn(Step $step): bool => !(
                ($step instanceof Mark && isset($unused[$step->result])) || ($step instanceof Release && isset($unused[$step->mark]))
            )));
        }
    }

    private function isRead(int $value): bool
    {
        return array_any($this->routine->blocks, static fn(Block $block): bool => array_any($block->steps, static fn(Step $step): bool => in_array($value, $step->reads(), true)));
    }

    /** @param list<Block> $blocks */
    private function usesScratch(array $blocks): bool
    {
        foreach ($blocks as $block) {
            foreach ($block->steps as $step) {
                $result = $step->writes();
                if (
                    $step instanceof Build
                    || $step instanceof Duplicate
                    || (($step instanceof Call || $step instanceof CallValue) && $result !== null && $this->routine->types[$result]->isInMemory() && !isset($this->routine->owners[$result]))
                    // A call whose value nobody takes can still leave it in the scratch memory of this function.
                    || ($result === null && ($step instanceof CallValue || ($step instanceof Call && $step->function[0] !== '@')))
                ) {
                    return true;
                }
            }
        }

        return false;
    }
}
