<?php

declare(strict_types=1);

namespace Pep;

use Pep\Ir\Block;
use Pep\Ir\Build;
use Pep\Ir\BuildOwned;
use Pep\Ir\Call;
use Pep\Ir\CallValue;
use Pep\Ir\Copy;
use Pep\Ir\Duplicate;
use Pep\Ir\Jump;
use Pep\Ir\Load;
use Pep\Ir\LoadItem;
use Pep\Ir\Mark;
use Pep\Ir\Release;
use Pep\Ir\ReturnValue;
use Pep\Ir\Routine;
use Pep\Ir\Step;

/**
 * Finds the results that can stay where they are when a function ends: docs/memory.md, "Results".
 *
 * On the way out a function copies its result, gives back all of its scratch memory and puts the copy where that began.
 * None of it is needed when two things are known on every path to that way out:
 *
 * - nothing in the result can be in a variable of the function, so it stays good without a copy. Only a part that is read
 *   from a variable for this result alone may be: that part gets a copy where it is read;
 * - what the function has made in scratch memory is the result itself, but for at most LEFT bytes. Then there is nothing
 *   worth giving back. The caller gives it back with its own.
 *
 * Where the paths meet only at the end, as after the arms of a `catch`, each is looked at by itself.
 */
final class Leaving
{
    /** How many bytes that are not in the result a call may leave behind. */
    private const int LEFT = 128;

    /** Functions of the runtime that make only what they give, and a few bytes. */
    private const array MAKE_ONLY_THAT = ['@join' => true, '@int_text' => true, '@float_text' => true, '@end_json' => true, '@slice' => true, '@trim' => true, '@lower' => true, '@upper' => true, '@repeat' => true, '@map_of' => true];

    /** Those that make nothing, or a number that may be missing. */
    private const array MAKE_NOTHING = ['@get_item' => true, '@get_place' => true, '@map_get' => true, '@map_find' => true, '@map_get_int' => true, '@map_find_int' => true, '@map_get_text' => true, '@map_find_text' => true, '@maybe_place' => true];

    /**
     * The one function for the database whose result can stay. All in its list is new, as what comes is copied out of the memory of the
     * connection. Beside it there are only the shorter lists that it had before, which together are no longer than the list itself.
     */
    private const string ROWS = '@mysql_query';

    /** @var array<int, true> The values that may point into a variable, or that came from where nobody knows. */
    private array $isUnsure = [];

    /** @var array<int, int> How often each value is read. */
    private array $reads = [];

    /** @var array<int, true> The steps that read from a variable for the way out that is looked at, whose results get a copy there, by the id of the object. */
    private array $copied = [];

    /** @var array<int, list<Block>> The blocks before each. */
    private array $before = [];

    /** @param array<int, array<int, true>> $sources The variables that each value may point into. */
    public static function manage(Routine $routine, array $sources): void
    {
        if ($routine->mark === null || $routine->isRaw) {
            return;
        }
        $ways = [];
        foreach ($routine->blocks as $block) {
            foreach ($block->steps as $index => $step) {
                if ($step instanceof Call && $step->function === '@begin_result') {
                    $ways[] = [$block, $index];
                }
            }
        }
        if ($ways !== []) {
            $leaving = new self($routine);
            $leaving->findUnsure($sources);
            foreach ($ways as [$block, $index]) {
                $leaving->way($block, $index);
            }
        }
    }

    private function __construct(
        private readonly Routine $routine,
    ) {
        foreach ($routine->blocks as $block) {
            foreach ($block->ending?->targets() ?? [] as $target) {
                $this->before[$target->number][] = $block;
            }
            foreach ([...$block->steps, $block->ending] as $step) {
                foreach ($step?->reads() ?? [] as $value) {
                    $this->reads[$value] = ($this->reads[$value] ?? 0) + 1;
                }
            }
        }
    }

    /** @param array<int, array<int, true>> $sources */
    private function findUnsure(array $sources): void
    {
        $this->isUnsure = array_map(static fn(array $variables): bool => true, array_filter($sources)) + $this->routine->owners;
        do {
            $changed = false;
            foreach ($this->routine->blocks as $block) {
                foreach ($block->steps as $step) {
                    $result = $step->writes();
                    if ($result !== null && !isset($this->isUnsure[$result]) && $this->isInMemory($result) && $this->isFromUnsure($step)) {
                        $this->isUnsure[$result] = $changed = true;
                    }
                }
            }
        } while ($changed);
    }

    /** Whether what a step gives may point to where it must not. */
    private function isFromUnsure(Step $step): bool
    {
        return match (true) {
            $step instanceof Duplicate, $step instanceof Call && $step->function === self::ROWS => false,
            // A number that became an address.
            $step instanceof Copy => !$this->isInMemory($step->value) || isset($this->isUnsure[$step->value]),
            // What a function remembers is there as long as the function.
            $step instanceof Load => $step->address !== $this->routine->itself && (!$this->isInMemory($step->address) || isset($this->isUnsure[$step->address])),
            $step instanceof Call && self::isOfDatabase($step) => true,
            default => array_any($step->origins(), fn(int $origin): bool => isset($this->isUnsure[$origin])),
        };
    }

    private function isInMemory(int $value): bool
    {
        return $this->routine->types[$value]->isInMemory();
    }

    /**
     * These are written in Pep and still take back nothing of their own. `mysql.one` may have read more rows than the first, and what makes
     * enums, lists and structs of the texts in a column leaves those texts behind.
     */
    private static function isOfDatabase(Call $step): bool
    {
        return str_starts_with($step->function, '@mysql_') && $step->function !== self::ROWS;
    }

    /** One way out, which begins at a step of this block. */
    private function way(Block $block, int $index): void
    {
        $steps = $block->steps;
        $end = $index;
        while (!($steps[$end] instanceof Call && $steps[$end]->function === '@end_result')) {
            $end++;
        }
        $result = $steps[$index + 1]->reads()[0];
        $short = [...array_slice($steps, $index + 2, $end - $index - 2), ...array_slice($steps, $end + 1)];
        $first = array_slice($steps, 0, $index);
        $start = ['in' => [$result => true], 'released' => [], 'left' => 0, 'roots' => [$result => true]];
        if ($this->canStay($block, $index, $start)) {
            $block->steps = [...$first, ...$short];
            $block->ending = new ReturnValue($result);
            $this->addCopies();
            return;
        }
        $this->copied = [];
        $atEnd = $this->back($first, $start);
        if ($atEnd === null || $this->copied !== [] || array_any($first, static fn(Step $step): bool => !$step instanceof Copy)) {
            return;
        }
        $other = null;
        foreach ($this->sides($block) as $side) {
            if (!$this->canStay($side, count($side->steps), $atEnd)) {
                continue;
            }
            if ($other === null) {
                $other = new Block(-1 - $block->number);
                $other->steps = [...$first, ...$short];
                $other->ending = new ReturnValue($result);
                $this->insert($other, $block);
            }
            $side->ending = new Jump($other);
            $this->addCopies();
        }
    }

    /** Right where they are read from their variable. */
    private function addCopies(): void
    {
        foreach ($this->copied === [] ? [] : $this->routine->blocks as $block) {
            $steps = [];
            foreach ($block->steps as $step) {
                $steps[] = $step;
                $result = $step->writes();
                if ($result !== null && isset($this->copied[spl_object_id($step)])) {
                    $steps[] = new Duplicate($result, $this->routine->types[$result]);
                }
            }
            $block->steps = $steps;
        }
        $this->copied = [];
    }

    /** Whether it only gives what is in memory already, and nothing but the result needs that. */
    private function canCopy(Step $step, int $result): bool
    {
        return ($step instanceof Copy || $step instanceof Load || $step instanceof LoadItem || ($step instanceof Call && isset(self::MAKE_NOTHING[$step->function])))
            && ($this->reads[$result] ?? 0) === 1;
    }

    /**
     * The blocks that do nothing after their last step but go to this one.
     *
     * @return list<Block>
     */
    private function sides(Block $block): array
    {
        $sides = [];
        foreach ($this->before[$block->number] ?? [] as $before) {
            if (!$before->ending instanceof Jump) {
                continue;
            }
            array_push($sides, ...$before->steps === [] ? $this->sides($before) : [$before]);
        }

        return $sides;
    }

    /** Right before the other one, so that no way back appears: see Registers. */
    private function insert(Block $new, Block $before): void
    {
        $at = (int) array_search($before, $this->routine->blocks, true);
        array_splice($this->routine->blocks, $at, 0, [$new]);
        foreach ($this->routine->loops as $number => [$mark, $from, $to]) {
            $this->routine->loops[$number] = [$mark, $from >= $at ? $from + 1 : $from, $to > $at ? $to + 1 : $to];
        }
    }

    /**
     * Goes back over all that can have run before, up to the start of the function.
     *
     * @param int $index The step of the block before which to begin.
     * @param array{in: array<int, true|array<int|string, true>>, released: array<int, true>, left: int, roots: array<int, true>} $start What is known there:
     *     `in` the values that are in the result with all their memory, or which parts of them are, `released` the marks that
     *     are given back later, `left` how much is left behind after this, and `roots` what the result is, as far as that is not found.
     */
    private function canStay(Block $block, int $index, array $start): bool
    {
        $this->copied = [];
        $known = $this->back(array_slice($block->steps, 0, $index), $start);
        if ($known === null) {
            return false;
        }
        /** @var array<int, array{in: array<int, true|array<int|string, true>>, released: array<int, true>, left: int, roots: array<int, true>}> $after */
        $after = [];
        $next = [];
        $arrive = static function (Block $block, array $known) use (&$after, &$next): void {
            $old = $after[$block->number] ?? null;
            $new = $old === null ? $known : self::both($old, $known);
            if ($new !== $old) {
                $after[$block->number] = $new;
                $next[$block->number] = $block;
            }
        };
        foreach ($this->before[$block->number] ?? [] as $before) {
            $arrive($before, $known);
        }
        while ($next !== []) {
            $number = array_key_first($next);
            $block = $next[$number];
            unset($next[$number]);
            $known = $this->back($block->steps, $after[$number]);
            if ($known === null) {
                return false;
            }
            foreach ($this->before[$number] ?? [] as $before) {
                $arrive($before, $known);
            }
        }

        return true;
    }

    /** What is true whichever of the two ways is taken. */
    private static function both(array $a, array $b): array
    {
        $in = [];
        foreach ($a['in'] as $value => $parts) {
            $other = $b['in'][$value] ?? null;
            if ($other !== null) {
                $in[$value] = $parts === true ? $other : ($other === true ? $parts : array_intersect_key($parts, $other));
            }
        }

        // The old one first and in its order, so that nothing new is the same as before.
        return ['in' => $in, 'released' => array_intersect_key($a['released'], $b['released']), 'left' => max($a['left'], $b['left']), 'roots' => $a['roots'] + $b['roots']];
    }

    /**
     * What is known before these steps, or null when the result cannot stay.
     *
     * @param list<Step> $steps
     */
    private function back(array $steps, array $known): ?array
    {
        for ($index = count($steps) - 1; $index >= 0; $index--) {
            $step = $steps[$index];
            if ($step instanceof Release) {
                $known['released'][$step->mark] = true;
                continue;
            }
            if ($step instanceof Mark) {
                unset($known['released'][$step->result]);
                continue;
            }
            $result = $step->writes();
            if ($result === null) {
                continue;
            }
            if (isset($known['roots'][$result])) {
                unset($known['roots'][$result]);
                if ($step instanceof Copy && $this->isInMemory($step->value) && !isset($this->routine->owners[$step->value])) {
                    $known['roots'][$step->value] = true;
                } elseif ($this->isFromUnsure($step)) {
                    if ($step instanceof Build) {
                        $known['roots'] += array_fill_keys(array_filter($step->values, $this->isInMemory(...)), true);
                    } elseif ($this->canCopy($step, $result)) {
                        $this->copied[spl_object_id($step)] = true;
                    } else {
                        return null;
                    }
                }
            }
            $left = $this->left($step, $result, $known);
            if ($left > 0 && $known['released'] === []) {
                $known['left'] += $left;
                if ($known['left'] > self::LEFT) {
                    return null;
                }
            }
        }

        return $known;
    }

    /** How many bytes a step leaves behind that are not in the result. Changes what is known to be in that. */
    private function left(Step $step, int $result, array &$known): int
    {
        $parts = $known['in'][$result] ?? null;
        unset($known['in'][$result]);
        $isIn = $parts !== null && $this->isAll($this->routine->types[$result], $parts);
        if ($step instanceof Copy) {
            if (!$this->isInMemory($step->value)) {
                return 0;
            }
            if ($isIn || !$this->isInMemory($result)) {
                // A number that a function gives or fails: what it gave is only that.
                if ($isIn || $this->routine->types[$step->value] === Type::resultOrError()) {
                    $known['in'][$step->value] = true;
                }
            } elseif ($parts !== null && $this->routine->types[$result] === $this->routine->types[$step->value]) {
                self::add($known, $step->value, $parts);
            }

            return 0;
        }
        if ($step instanceof Load) {
            if ($isIn) {
                self::add($known, $step->address, [($step->variant ?? '') . ":{$step->offset}" => true]);
            }

            return 0;
        }
        if ($step instanceof Build) {
            if ($isIn) {
                foreach ($step->values as $value) {
                    if ($this->isInMemory($value)) {
                        $known['in'][$value] = true;
                    }
                }

                return 0;
            }

            // Also when some parts of it are in the result.
            foreach ($parts === null || $parts === true ? [] : $step->values as $index => $value) {
                if ($this->isInMemory($value) && array_any(array_keys($parts), static fn(string $part): bool => str_ends_with($part, ':' . 8 * $index))) {
                    $known['in'][$value] = true;
                }
            }

            return 8 * count($step->values) + ($step->isList ? 16 : 0);
        }
        if ($step instanceof LoadItem || $step instanceof BuildOwned || !$this->isInMemory($result) || isset($this->routine->owners[$result])) {
            return $step instanceof Call && self::isOfDatabase($step) ? self::LEFT + 1 : 0;
        }
        if ($step instanceof Call && $step->function[0] === '@') {
            if (isset(self::MAKE_NOTHING[$step->function]) || str_starts_with($step->function, '@name:')) {
                return 0;
            }
            if ($step->function === self::ROWS && $isIn) {
                return 0;
            }
            if (isset(self::MAKE_ONLY_THAT[$step->function]) && $isIn) {
                if ($step->function === '@map_of') {
                    if (!isset($this->routine->distinctMaps[$result])) {
                        // Of two keys that are the same the first value is replaced, and stays where it was made.
                        return self::LEFT + 1;
                    }
                    // The keys and values are part of the map as they are, and the map is larger than what they stood in.
                    $known['in'][$step->arguments[0]] = true;
                }

                return 0;
            }

            return $step->function === '@int_text' ? 40 : self::LEFT + 1;
        }

        return $step instanceof Call || $step instanceof CallValue || $step instanceof Duplicate ? ($isIn ? 0 : self::LEFT + 1) : 0;
    }

    /** @param array<int|string, true> $parts */
    private static function add(array &$known, int $value, array $parts): void
    {
        $there = $known['in'][$value] ?? [];
        $known['in'][$value] = $there === true ? true : $there + $parts;
    }

    /**
     * Whether these parts are all that a value has in memory, besides its own few words.
     *
     * @param true|array<int|string, true> $parts
     */
    private function isAll(Type $type, true|array $parts): bool
    {
        if ($parts === true) {
            return true;
        }
        $has = static function (array $fields, string $variant, int $offset) use ($parts): bool {
            foreach (array_values($fields) as $index => $field) {
                if ($field['type']->isInMemory() && !isset($parts["{$variant}:" . ($offset + 8 * $index)])) {
                    return false;
                }
            }

            return true;
        };
        if ($type->isEnum) {
            $variant = strstr((string) array_key_first($parts), ':', true);

            return isset($type->variants[$variant]) && $has($type->variants[$variant], $variant, 8);
        }

        return $type->fields !== [] && $has($type->fields, '', 0);
    }
}
