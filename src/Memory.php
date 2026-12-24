<?php

declare(strict_types=1);

namespace Ceb;

use Ceb\Ir\Block;
use Ceb\Ir\Build;
use Ceb\Ir\Call;
use Ceb\Ir\Duplicate;
use Ceb\Ir\Mark;
use Ceb\Ir\Release;
use Ceb\Ir\Routine;
use Ceb\Ir\Step;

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

    /** @param bool $copyAll Copy every value that is read from a variable, to compare with. */
    public static function manage(Routine $routine, bool $copyAll): void
    {
        $pass = new self($routine);
        if ($routine->owners !== []) {
            do {
                $pass->findSources();
                $more = $copyAll ? $pass->sources : $pass->tooOld();
                $pass->copied += array_map(static fn(): bool => true, $more);
            } while ($more !== []);
            $pass->addCopies();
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

    /** A loop or function that makes nothing in scratch memory has nothing to give back. */
    private function removeMarks(): void
    {
        $unused = [];
        foreach ($this->routine->loops as [$mark, $from, $to]) {
            if (!$this->usesScratch(array_slice($this->routine->blocks, $from, $to - $from))) {
                $unused[$mark] = true;
            }
        }
        if ($this->routine->mark !== null && !$this->usesScratch($this->routine->blocks)) {
            $unused[$this->routine->mark] = true;
        }
        foreach ($this->routine->blocks as $block) {
            $block->steps = array_values(array_filter($block->steps, static fn(Step $step): bool => !(
                ($step instanceof Mark && isset($unused[$step->result])) || ($step instanceof Release && isset($unused[$step->mark]))
            )));
        }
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
                    || ($step instanceof Call && $result !== null && $this->routine->types[$result]->isInMemory() && !isset($this->routine->owners[$result]))
                ) {
                    return true;
                }
            }
        }

        return false;
    }
}
