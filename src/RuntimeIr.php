<?php

declare(strict_types=1);

namespace Pep;

use Pep\Ir\Block;
use Pep\Ir\Branch;
use Pep\Ir\BranchCompare;
use Pep\Ir\Calculate;
use Pep\Ir\Call;
use Pep\Ir\Constant;
use Pep\Ir\Jump;
use Pep\Ir\ReturnValue;
use Pep\Ir\Routine;

/**
 * Builds IR directly for mechanical type-specific runtime routines (keep, copy, save, free
 * for structs, maybes, and lists), skipping Pep source generation, lexing, parsing, checking,
 * and lowering.
 */
final class RuntimeIr
{
    private Routine $routine;
    private Block $block;
    private int $nextBlock = 0;

    /** @var list<string> Runtime routines called by the built routine. */
    private array $calls = [];

    private Position $pos;

    private int $program;

    /**
     * Builds a `@keep/@copy/@save/@free` routine directly if supported, returning [Routine, calledNames].
     *
     * @return ?array{Routine, list<string>}
     */
    public static function build(string $name, Type $type, int $checking, Target $target): ?array
    {
        if ($type === Type::string() || !$type->isInMemory() || $type->function !== null) {
            return null;
        }
        $kind = strstr($name, ':', true);
        if (!in_array($kind, ['@keep', '@copy', '@save', '@free'], true)) {
            return null;
        }
        if ($type->inner === null && $type->item === null && !$type->isStruct && !$type->isEnum) {
            return null;
        }

        $builder = new self($name, 1, $target->runtimeConstants()['PROGRAM']);
        if ($type->inner !== null) {
            $builder->maybe($kind, $type->inner);
        } elseif ($type->item !== null) {
            $builder->list($kind, $type->item, $checking);
        } elseif ($type->isEnum) {
            $builder->enum($kind, $type, $checking);
        } else {
            $builder->struct($kind, $type, $checking);
        }

        return [$builder->routine, $builder->calls];
    }

    /**
     * Builds a `@care:*` closure-memory routine directly as IR.
     *
     * @param array<string, Type> $remembered
     * @return array{Routine, list<string>}
     */
    public static function buildCare(string $name, array $remembered, int $checking, bool $compares, Target $target): array
    {
        $builder = new self($name, 3, $target->runtimeConstants()['PROGRAM']);
        $builder->care(array_values($remembered), $checking, $compares);

        return [$builder->routine, $builder->calls];
    }

    private function __construct(string $name, int $parameters, int $program)
    {
        $this->program = $program;
        $this->pos = new Position(1, 1, null, true);
        $this->routine = new Routine($name, $this->pos);
        $this->routine->parameters = $parameters;
        for ($i = 0; $i < $parameters; $i++) {
            $this->routine->add(Type::int());
        }
        $this->block = $this->newBlock();
        $this->routine->blocks[] = $this->block;
    }

    private function newBlock(): Block
    {
        return new Block($this->nextBlock++);
    }

    private function start(Block $block): void
    {
        $this->block = $block;
        $this->routine->blocks[] = $block;
    }

    private function const(int $value): int
    {
        $v = $this->routine->add(Type::int());
        $this->block->steps[] = new Constant($v, $value);

        return $v;
    }

    /** @param list<int> $args */
    private function call(?int $result, string $fn, array $args): void
    {
        $this->block->steps[] = new Call($result, $fn, $args);
        if ($fn[0] === '@' && !isset(Runtime::RAW[$fn])) {
            $this->calls[] = $fn;
        }
    }

    private function callVal(string $fn, array $args): int
    {
        $v = $this->routine->add(Type::int());
        $this->call($v, $fn, $args);

        return $v;
    }

    private function calc(Operator $op, int $left, int $right): int
    {
        $v = $this->routine->add(Type::int());
        $this->block->steps[] = new Calculate($v, $op, $left, $right, $this->pos, true);

        return $v;
    }

    private function loadAt(int $base, int $offset): int
    {
        return $offset === 0
            ? $this->callVal('@load', [$base])
            : $this->callVal('@load', [$base, $this->const($offset)]);
    }

    private function storeAt(int $base, int $value, int $offset): void
    {
        if ($offset === 0) {
            $this->call(null, '@store', [$base, $value]);
        } else {
            $this->call(null, '@store', [$base, $value, $this->const($offset)]);
        }
    }

    private function countCopied(int $bytes): void
    {
        $three = $this->const(3);
        $prev = $this->callVal('@get', [$three]);
        $sum = $this->calc(Operator::Add, $prev, $bytes);
        $this->call(null, '@set', [$three, $sum]);
    }

    private function checkStays(int $value): void
    {
        $stays = $this->callVal('@stays', [$value]);
        $ret = $this->newBlock();
        $cont = $this->newBlock();
        $this->block->ending = new Branch($stays, $ret, $cont);
        $this->start($ret);
        $this->block->ending = new ReturnValue($value);
        $this->start($cont);
    }

    private function checkNull(int $value, ?int $returnVal): void
    {
        $isNull = $this->newBlock();
        $cont = $this->newBlock();
        $this->block->ending = new BranchCompare(Comparison::Equal, $value, $this->const(0), $isNull, $cont);
        $this->start($isNull);
        $this->block->ending = new ReturnValue($returnVal);
        $this->start($cont);
    }

    private function returnSaved(int $new, bool $isSave): void
    {
        if ($isSave) {
            $shift = $this->callVal('@get', [$this->const(5)]);
            $new = $this->calc(Operator::Subtract, $new, $shift);
        }
        $this->block->ending = new ReturnValue($new);
    }

    private function eachFn(string $kind, Type $type): string
    {
        return match ($kind) {
            '@keep' => Runtime::keep($type),
            '@copy' => Runtime::copy($type),
            default => Runtime::save($type),
        };
    }

    private function struct(string $kind, Type $type, int $checking): void
    {
        $size = max(1, count($type->fields)) * 8;
        if ($kind === '@free') {
            $this->checkNull(0, null);
            foreach (array_values($type->fields) as $index => $field) {
                if ($field['type']->isInMemory()) {
                    $this->call(null, Runtime::free($field['type']), [$this->loadAt(0, $index * 8)]);
                }
            }
            $this->call(null, '@disown', [0, $this->const($size)]);
            $this->block->ending = new ReturnValue(null);
            return;
        }
        if ($kind === '@save') {
            $this->checkStays(0);
        }
        $alloc = $kind === '@keep' ? '@own' : '@scratch';
        $new = $this->callVal($alloc, [$this->const($size)]);
        if ($checking !== 0) {
            $this->countCopied($this->const($size));
        }
        foreach (array_values($type->fields) as $index => $field) {
            $offset = $index * 8;
            $val = $this->loadAt(0, $offset);
            if ($field['type']->isInMemory()) {
                $val = $this->callVal($this->eachFn($kind, $field['type']), [$val]);
            }
            $this->storeAt($new, $val, $offset);
        }
        $this->returnSaved($new, $kind === '@save');
    }

    private function maybe(string $kind, Type $inner): void
    {
        if ($kind === '@free') {
            $this->checkNull(0, null);
            if ($inner->isInMemory()) {
                $this->call(null, Runtime::free($inner), [0]);
            } else {
                $this->call(null, '@disown', [0, $this->const(8)]);
            }
            $this->block->ending = new ReturnValue(null);
            return;
        }
        $this->checkNull(0, $this->const(0));
        if ($inner->isInMemory()) {
            $this->block->ending = new ReturnValue($this->callVal($this->eachFn($kind, $inner), [0]));
            return;
        }
        if ($kind === '@save') {
            $this->checkStays(0);
        }
        $new = $this->callVal($kind === '@keep' ? '@own' : '@scratch', [$this->const(8)]);
        $this->storeAt($new, $this->loadAt(0, 0), 0);
        $this->returnSaved($new, $kind === '@save');
    }

    private function list(string $kind, Type $item, int $checking): void
    {
        if ($kind === '@free') {
            $this->checkNull(0, null);
            if ($item->isInMemory()) {
                $length = $this->loadAt(0, 8);
                $i = $this->const(0);
                $test = $this->newBlock();
                $body = $this->newBlock();
                $after = $this->newBlock();
                $this->block->ending = new Jump($test);
                $fromIdx = count($this->routine->blocks);
                $this->start($test);
                $this->block->ending = new BranchCompare(Comparison::Less, $i, $length, $body, $after);
                $this->start($body);
                $elem = $this->callVal('@item', [0, $i]);
                $this->call(null, Runtime::free($item), [$elem]);
                $this->block->steps[] = new Calculate($i, Operator::Add, $i, $this->const(1), $this->pos, true);
                $this->block->ending = new Jump($test);
                $toIdx = count($this->routine->blocks);
                $this->routine->loops[] = [-1, $fromIdx, $toIdx];
                $this->start($after);
            }
            $this->call(null, '@disown', [0, $this->loadAt(0, 0)]);
            $this->block->ending = new ReturnValue(null);
            return;
        }
        if ($kind === '@save') {
            $this->checkStays(0);
        }
        $length = $this->loadAt(0, 8);
        $bytes = $this->calc(Operator::Multiply, $length, $this->const(8));
        $size = $this->calc(Operator::Add, $this->const(16), $bytes);
        $new = $this->callVal($kind === '@keep' ? '@own_growing' : '@scratch', [$size]);
        if ($kind !== '@keep') {
            $this->storeAt($new, $this->const(0), 0);
        }
        $this->storeAt($new, $length, 8);
        if ($item->isInMemory()) {
            $each = $this->eachFn($kind, $item);
            $i = $this->const(0);
            $test = $this->newBlock();
            $body = $this->newBlock();
            $after = $this->newBlock();
            $this->block->ending = new Jump($test);
            $fromIdx = count($this->routine->blocks);
            $this->start($test);
            $this->block->ending = new BranchCompare(Comparison::Less, $i, $length, $body, $after);
            $this->start($body);
            $elem = $this->callVal('@item', [0, $i]);
            $copied = $this->callVal($each, [$elem]);
            $this->call(null, '@set_item', [$new, $i, $copied]);
            $this->block->steps[] = new Calculate($i, Operator::Add, $i, $this->const(1), $this->pos, true);
            $this->block->ending = new Jump($test);
            $toIdx = count($this->routine->blocks);
            $this->routine->loops[] = [-1, $fromIdx, $toIdx];
            $this->start($after);
            if ($checking !== 0) {
                $this->countCopied($bytes);
            }
        } else {
            $dst = $this->calc(Operator::Add, $new, $this->const(16));
            $src = $this->calc(Operator::Add, 0, $this->const(16));
            $this->call(null, $checking !== 0 ? '@copy_bytes' : '@copy', [$dst, $src, $bytes]);
        }
        $this->returnSaved($new, $kind === '@save');
    }

    private function enum(string $kind, Type $type, int $checking): void
    {
        // Static unit variants live below PROGRAM (0x1000_0000_0000) and are never copied or freed.
        $isStatic = $this->newBlock();
        $cont = $this->newBlock();
        $this->block->ending = new BranchCompare(Comparison::Less, 0, $this->const($this->program), $isStatic, $cont);
        $this->start($isStatic);
        $this->block->ending = new ReturnValue($kind === '@free' ? null : 0);
        $this->start($cont);

        if ($kind === '@save') {
            $this->checkStays(0);
        }
        $number = $this->loadAt(0, 0);
        foreach (array_values($type->variants) as $variantIndex => $fields) {
            if ($fields === []) {
                continue;
            }
            $match = $this->newBlock();
            $next = $this->newBlock();
            $this->block->ending = new BranchCompare(Comparison::Equal, $number, $this->const($variantIndex), $match, $next);
            $this->start($match);
            $fieldList = array_values($fields);
            $size = 8 + 8 * count($fieldList);
            if ($kind === '@free') {
                foreach ($fieldList as $index => $field) {
                    if ($field['type']->isInMemory()) {
                        $this->call(null, Runtime::free($field['type']), [$this->loadAt(0, 8 + 8 * $index)]);
                    }
                }
                $this->call(null, '@disown', [0, $this->const($size)]);
                $this->block->ending = new ReturnValue(null);
            } else {
                $new = $this->callVal($kind === '@keep' ? '@own' : '@scratch', [$this->const($size)]);
                if ($checking !== 0) {
                    $this->countCopied($this->const($size));
                }
                $this->storeAt($new, $this->const($variantIndex), 0);
                foreach ($fieldList as $index => $field) {
                    $offset = 8 + 8 * $index;
                    $val = $this->loadAt(0, $offset);
                    if ($field['type']->isInMemory()) {
                        $val = $this->callVal($this->eachFn($kind, $field['type']), [$val]);
                    }
                    $this->storeAt($new, $val, $offset);
                }
                $this->returnSaved($new, $kind === '@save');
            }
            $this->start($next);
        }
        $this->block->ending = new ReturnValue($kind === '@free' ? null : 0);
    }

    /** @param list<Type> $types */
    private function care(array $types, int $checking, bool $compares): void
    {
        // Parameters: 0 = work, 1 = a, 2 = b.
        $size = Runtime::REMEMBERED + 8 * count($types);
        foreach (['@keep', '@copy', '@save'] as $work => $kind) {
            $match = $this->newBlock();
            $next = $this->newBlock();
            $this->block->ending = new BranchCompare(Comparison::Equal, 0, $this->const($work), $match, $next);
            $this->start($match);
            $new = $this->callVal($kind === '@keep' ? '@own' : '@scratch', [$this->const($size)]);
            if ($checking !== 0) {
                $this->countCopied($this->const($size));
            }
            $this->storeAt($new, $this->loadAt(1, 0), 0);
            $this->storeAt($new, $this->loadAt(1, 8), 8);
            foreach ($types as $index => $type) {
                $offset = Runtime::REMEMBERED + 8 * $index;
                $val = $this->loadAt(1, $offset);
                if ($type->isInMemory()) {
                    $val = $this->callVal($this->eachFn($kind, $type), [$val]);
                }
                $this->storeAt($new, $val, $offset);
            }
            $this->returnSaved($new, $kind === '@save');
            $this->start($next);
        }

        // work == 3: free
        $freeBlock = $this->newBlock();
        $afterFree = $this->newBlock();
        $this->block->ending = new BranchCompare(Comparison::Equal, 0, $this->const(3), $freeBlock, $afterFree);
        $this->start($freeBlock);
        foreach ($types as $index => $type) {
            if ($type->isInMemory()) {
                $this->call(null, Runtime::free($type), [$this->loadAt(1, Runtime::REMEMBERED + 8 * $index)]);
            }
        }
        $this->call(null, '@disown', [1, $this->const($size)]);
        $this->block->ending = new ReturnValue($this->const(0));
        $this->start($afterFree);

        if ($compares) {
            foreach ($types as $index => $type) {
                $offset = Runtime::REMEMBERED + 8 * $index;
                $fa = $this->loadAt(1, $offset);
                $fb = $this->loadAt(2, $offset);
                $isPlain = $type === Type::int() || $type === Type::bool() || ($type->function !== null && !$type->isInMemory());
                $diff = $this->newBlock();
                $same = $this->newBlock();
                if ($isPlain) {
                    $this->block->ending = new BranchCompare(Comparison::NotEqual, $fa, $fb, $diff, $same);
                } else {
                    $eq = $this->callVal(Runtime::same($type), [$fa, $fb]);
                    $this->block->ending = new BranchCompare(Comparison::NotEqual, $eq, $this->const(1), $diff, $same);
                }
                $this->start($diff);
                $this->block->ending = new ReturnValue($this->const(0));
                $this->start($same);
            }
        }
        $this->block->ending = new ReturnValue($this->const(1));
    }
}
