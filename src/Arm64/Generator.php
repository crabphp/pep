<?php

declare(strict_types=1);

namespace Pep\Arm64;

use Pep\Ir;
use Pep\Layout;
use Pep\Position;
use Pep\Runtime;
use Pep\Type;

/** x0..x8 are free between steps. x28 points to the runtime words even inside signal handlers. */
final class Generator
{
    private Assembler $a;
    private Ir\Routine $routine;
    private array $registers;
    private array $constants;
    private array $places;
    private array $saved;
    private int $size;
    private int $outgoing;
    private array $stops = [];
    private array $used = [];

    /** Raw helpers that emit a link and therefore need the call-preserving frame. */
    private const array RAW_CALLS = [
        '@copy', '@fill', '@equal', '@find_byte', '@find_escape', '@find_control',
        '@flush', '@guarded', '@guarded_value', '@switch', '@divide', '@syscall', '@leave', '@signal_end',
    ];

    /** Raw helpers that stay in the current routine and do not emit a link. */
    private const array RAW_LEAVES = [
        '@scratch', '@item', '@set_item', '@load', '@load_byte', '@store', '@store_byte',
        '@load_shared', '@load_byte_shared', '@store_shared', '@store_byte_shared', '@swap_if',
        '@and', '@or', '@shift_right', '@xor', '@log2', '@fold', '@double', '@get', '@set', '@high',
        '@float_of', '@float_negate', '@float_abs', '@float_sqrt', '@float_round', '@float_floor', '@float_ceil',
        '@no_memory', '@stop',
    ];

    public function __construct(private string $file, private ?string $place, private bool $checking) {}

    public function generate(array $routines): Assembler
    {
        $a = $this->a = new Assembler();
        $names = array_column($routines, 'name');
        $a->number(28, Layout::WORDS);
        $a->add(0, 31, 0);
        $a->memory('str', 0, 28, 72);
        if (in_array('@start', $names, true)) {
            Linux::start($a);
        }
        if ($this->place !== null) {
            $a->number(0, -100);
            $a->text(1, $this->place . "\0");
            $a->number(2, 0);
            if (in_array('@test_run', $names, true) && in_array('@run_child', $names, true)
                && \Pep\Target::host() !== \Pep\Target::Arm64 && getenv('PEP_EMULATOR')) {
                $this->used['emulator'] = getenv('PEP_EMULATOR');
                $a->number(2, 524288);
                $a->syscall(56); // keep the runner available after unlink for test.run
                $a->mov(25, 0);
                $a->number(0, -100);
                $a->number(2, 0);
            }
            $a->syscall(35); // unlinkat
            $a->number(0, 2);
            $a->text(1, pack('P', 0));
            $a->number(2, 0);
            $a->number(3, 8);
            $a->syscall(135); // rt_sigprocmask
        }
        $a->number(0, Layout::STACK_TOP);
        $a->add(31, 0, 0);
        $a->number(0, Layout::STACK_LIMIT);
        $a->memory('str', 0, 28, Layout::STACK_END - Layout::WORDS);
        if (in_array('@start', $names, true)) {
            $a->call('fn @start');
        }
        $a->call('fn ' . $routines[0]->name);
        $a->call('@flush');
        if (in_array('@report', $names, true)) {
            $a->call('fn @report');
        }
        $a->number(0, 0);
        $a->b('exit');
        foreach ($routines as $routine) {
            $this->routine($routine);
        }
        foreach ($this->stops as $label => $text) {
            $a->label($label);
            if (is_array($text)) {
                $a->memory('ldr', 0, 28, Layout::CALLER - Layout::WORDS);
                $a->cmp(0);
                $a->b($caller = $a->unique(), 'ne');
                $a->text(0, self::string($text[0]));
                $a->label($caller);
                $a->text(1, self::string($text[1]));
                $a->b('@stop');
                continue;
            }
            $a->text(1, $text);
            $a->number(2, strlen($text));
            $a->b('stop');
        }
        Routines::write($a, $this->used, $names);
        return $a;
    }

    /** Only hand-written helpers that issue a BL or a BLR disturb the link register. */
    private static function calls(Ir\Step $s): bool
    {
        if ($s instanceof Ir\Call && isset(Runtime::RAW[$s->function])) {
            if (!in_array($s->function, [...self::RAW_CALLS, ...self::RAW_LEAVES], true)) {
                throw new \LogicException("Raw operation {$s->function} has no ARM64 call classification.");
            }
            return in_array($s->function, self::RAW_CALLS, true);
        }
        return $s instanceof Ir\Call || $s instanceof Ir\CallValue || $s instanceof Ir\PrintValue
            || $s instanceof Ir\Release || $s instanceof Ir\BuildOwned || $s instanceof Ir\Duplicate;
    }

    private function routine(Ir\Routine $routine): void
    {
        $this->routine = $routine;
        $a = $this->a;
        $this->constants = $written = [];
        $this->outgoing = 0;
        $calls = false;
        foreach ($routine->blocks as $block) {
            foreach ($block->steps as $step) {
                $calls = $calls || self::calls($step);
                if ($step instanceof Ir\Call || $step instanceof Ir\CallValue) {
                    $this->outgoing = max($this->outgoing, count($step->arguments) - 8);
                }
                if (($id = $step->writes()) !== null) {
                    if ($step instanceof Ir\Constant && !isset($written[$id])) {
                        $this->constants[$id] = $step->value;
                    } else {
                        unset($this->constants[$id]);
                    }
                    $written[$id] = true;
                }
            }
        }
        [$this->registers, , $this->places, $count] = Registers::assign($routine, $this->constants, self::calls(...));
        $this->saved = array_values(array_intersect(Registers::KEPT, $this->registers));
        if ($calls) {
            $this->saved[] = 30;
        }
        $this->size = ($this->outgoing + $count + count($this->saved) + 1 & ~1) * 8;
        $a->label("fn $routine->name");
        if ($routine->name === '@turned') {
            $a->fixed('rbit x0,x0');
            $a->ret();
            return;
        }
        if (in_array($routine->name, ['@aes_blocks', '@times_bits', '@quick_sha256'], true)) {
            Crypto::entry($a, $routine->name, $routine->name === '@quick_sha256' ? $this->stop('There is not enough memory.') : '');
        }
        $runtime = $this->runtime();
        if ((!$runtime && $calls) || Runtime::goesDeep($routine->name) || $this->size > 8192) {
            $a->add(29, 31, -$this->size);
            $a->memory('ldr', 17, 28, Layout::STACK_END - Layout::WORDS);
            if ($runtime) {
                $a->add(17, 17, -49152);
            }
            $a->cmp(29, 17);
            $a->b($this->stop($runtime ? 'A value is nested too deeply.' : 'Too many calls inside each other.', $runtime ? null : $routine->position), 'lo');
            $a->add(31, 29, 0);
        } elseif ($this->size > 0) {
            $a->add(31, 31, -$this->size);
        }
        foreach ($this->saved as $i => $r) {
            $a->memory('str', $r, 31, $this->size - 8 * ($i + 1));
        }
        for ($i = 0; $i < $routine->parameters; $i++) {
            if ($i >= 8) {
                $a->memory('ldr', 0, 31, $this->size + 8 * ($i - 8));
            }
            $this->save($i, $i < 8 ? $i : 0);
        }
        if ($routine->itself !== null) {
            $this->save($routine->itself, 8);
        }
        foreach ($routine->blocks as $i => $block) {
            $a->label($this->block($block));
            foreach ($block->steps as $step) {
                $this->step($step);
            }
            $this->ending($block->ending, $routine->blocks[$i + 1] ?? null);
        }
    }

    private function block(Ir\Block $block): string
    {
        return "{$this->routine->name} $block->number";
    }

    private function at(int $id): int
    {
        return ($this->outgoing + $this->places[$id]) * 8;
    }

    private function read(int $id, int $r = 0): void
    {
        if (isset($this->constants[$id])) {
            $this->a->number($r, $this->constants[$id]);
        } elseif (isset($this->registers[$id])) {
            $this->a->mov($r, $this->registers[$id]);
        } else {
            $this->a->memory('ldr', $r, 31, $this->at($id));
        }
    }

    private function save(int $id, int $r = 0): void
    {
        if (isset($this->registers[$id])) {
            $this->a->mov($this->registers[$id], $r);
        } else {
            $this->a->memory('str', $r, 31, $this->at($id));
        }
    }

    private function ending(Ir\Ending $s, ?Ir\Block $next): void
    {
        $a = $this->a;
        if ($s instanceof Ir\ReturnValue) {
            if ($s->value !== null) {
                $this->read($s->value);
            }
            foreach ($this->saved as $i => $r) {
                $a->memory('ldr', $r, 31, $this->size - 8 * ($i + 1));
            }
            if ($this->size > 0) {
                $a->add(31, 31, $this->size);
            }
            $a->ret();
            return;
        }
        if ($s instanceof Ir\Over) {
            return;
        }
        if ($s instanceof Ir\Stop) {
            $this->read($s->text, 1);
            $a->text(0, self::string($this->where($s->position)));
            $a->b('@stop');
            return;
        }
        if ($s instanceof Ir\Jump) {
            $target = $s->target;
        } else {
            if ($s instanceof Ir\Branch) {
                $this->read($s->condition);
                $a->cmp(0);
                $cc = 'ne';
            } else {
                $cc = $this->compare($s);
            }
            if ($next === $s->then) {
                $a->b($this->block($s->else), Assembler::CONDITIONS[Assembler::condition($cc) ^ 1]);
                return;
            }
            $a->b($this->block($s->then), $cc);
            $target = $s->else;
        }
        if ($target !== $next) {
            $a->b($this->block($target));
        }
    }

    private function step(Ir\Step $s): void
    {
        $a = $this->a;
        $result = 0;
        if ($s instanceof Ir\Constant) {
            if (isset($this->constants[$s->result])) {
                return;
            }
            $a->number(0, $s->value);
        } elseif ($s instanceof Ir\Copy) {
            $result = $this->operand($s->value, $this->registers[$s->result] ?? 0);
        } elseif ($s instanceof Ir\Calculate) {
            $this->calculate($s, $result = $this->registers[$s->result] ?? 0);
        } elseif ($s instanceof Ir\Compare) {
            $a->set(0, $this->compare($s));
        } elseif ($s instanceof Ir\ToInt) {
            $this->read($s->value);
            $a->fixed('fmov d0,x0');
            foreach ([0xc3e0 => 'lt', 0x43e0 => 'ge'] as $bits => $cc) {
                $a->number(1, $bits << 48);
                $a->fixed('fmov d1,x1');
                $a->fixed('fcmp d0,d1'); // Unordered sets V and satisfies lt.
                $a->b($this->stop('This float does not fit in an int.', $s->position), $cc);
            }
            $a->fixed('fcvtzs x0,d0');
        } elseif ($s instanceof Ir\PrintValue) {
            $this->read($s->value);
            $this->used[$label = 'print.' . $s->type->name] = true;
            $a->call($label);
        } elseif ($s instanceof Ir\Call || $s instanceof Ir\CallValue) {
            if ($s instanceof Ir\Call && in_array($s->function, ['@syscall', '@call', '@file_call', '@file_kind'], true)) {
                $number = $s->arguments[0] ?? null;
                if ($number !== null && isset($this->constants[$number]) && !Linux::known($this->constants[$number])) {
                    throw new \LogicException("Linux call {$this->constants[$number]} has no ARM64 translation in {$this->routine->name}.");
                }
                if ($number !== null && Linux::isMessage($this->constants[$number] ?? -1)) {
                    $this->used['messages'] = true;
                }
            }
            foreach ($s->arguments as $i => $id) {
                if ($s instanceof Ir\Call && (Runtime::WITH_OFFSET[$s->function] ?? null) === $i) {
                    continue;
                }
                $this->read($id, min(8, $i));
                if ($i >= 8) {
                    $a->memory('str', 8, 31, ($i - 8) * 8);
                }
            }
            if ($s instanceof Ir\CallValue) {
                $this->read($s->function, 8);
                if ($s->isWord) {
                    $a->memory('ldr', 16, 8);
                }
                $a->fixed($s->isWord ? 'blr x16' : 'blr x8');
            } elseif ($s->function === '@aes_slice' && $this->routine->name === '@aes_keys') {
                Crypto::sliceKey($a);
            } elseif (isset(Runtime::RAW[$s->function])) {
                $this->raw($s);
            } else {
                $a->call("fn $s->function");
            }
        } elseif ($s instanceof Ir\StaticText) {
            $a->text(0, self::string($s->text));
        } elseif ($s instanceof Ir\FunctionAddress) {
            $a->function(0, "fn $s->function", $s->isWord);
        } else {
            $this->memory($s);
        }
        if ($s->writes() !== null) {
            $this->save($s->writes(), $result);
        }
    }

    private function runtime(): bool
    {
        return str_starts_with($this->routine->name, '@');
    }

    /** Read register operands in place. Stack and literal operands use separate temporaries. */
    private function operand(int $id, int $temporary): int
    {
        if (isset($this->registers[$id])) {
            return $this->registers[$id];
        }
        $this->read($id, $temporary);
        return $temporary;
    }

    private function compare(Ir\Compare|Ir\BranchCompare $s): string
    {
        $left = $this->operand($s->left, 0);
        $float = $this->routine->types[$s->left] === Type::float();
        if ($float) {
            $this->floatPair($left, $this->operand($s->right, 1));
            $this->a->fixed('fcmp d0,d1');
        } elseif (isset($this->constants[$s->right])) {
            $this->a->test($left, $this->constants[$s->right]);
        } else {
            $this->a->cmp($left, $this->operand($s->right, 1));
        }
        return match ($s->comparison->value) {
            '==' => 'eq', '!=' => 'ne', '>' => 'gt', '>=' => 'ge',
            '<' => $float ? 'mi' : 'lt', '<=' => $float ? 'ls' : 'le',
        };
    }

    private function floatPair(int $left, int $right): void
    {
        $this->a->special('left', $left);
        $this->a->special('right', $right);
    }

    private function calculate(Ir\Calculate $s, int $to): void
    {
        $left = $this->operand($s->left, 0);
        $by = $this->constants[$s->right] ?? null;
        $op = $s->operator->value;
        $a = $this->a;
        $overflow = 'This result does not fit in an int.';
        if ($this->routine->types[$s->result] === Type::float()) {
            $right = $this->operand($s->right, 1);
            if ($op === '/' && ($by === null || ($by & PHP_INT_MAX) === 0)) {
                $a->op('adds', 31, $right, $right);
                $a->b($this->stop('Division by zero.', $s->position), 'eq');
            }
            $this->floatPair($left, $right);
            $a->op("f$op", 0, 0, 1);
            $a->special('result', $to);
            return;
        }
        $checked = !$s->unchecked && !$this->runtime();
        if ($op === '+' || $op === '-') {
            if ($by !== null && abs($by) <= 4095) {
                $a->add($to, $left, $op === '+' ? $by : -$by, $checked);
            } else {
                $a->op($checked ? ($op === '+' ? 'adds' : 'subs') : $op, $to, $left, $this->operand($s->right, 1));
            }
            if ($checked) {
                $a->b($this->stop($overflow, $s->position), 'vs');
            }
            return;
        }
        $right = $this->operand($s->right, 1);
        if ($op === '/' || $op === '%') {
            if ($by === null || $by === 0) {
                $a->cmp($right);
                $a->b($this->stop('Division by zero.', $s->position), 'eq');
            }
            if ($op === '/') {
                if ($by === null || $by === -1) {
                    $a->test($right, -1);
                    $a->special('ccmp', $left);
                    $a->b($this->stop($overflow, $s->position), 'vs');
                }
                $a->op('/', $to, $left, $right);
            } else {
                $a->op('/', 2, $left, $right);
                $a->special('msub', $to, $right, $left);
            }
        } elseif ($checked && $op === '*') {
            $a->op('smulh', 2, $left, $right);
            $a->op('*', $to, $left, $right);
            $a->special('sign', $to);
            $a->b($this->stop($overflow, $s->position), 'ne');
        } else {
            if ($checked && ($op === '<<' || $op === '>>') && ($by === null || $by < 0 || $by > 63)) {
                $a->test($right, 63);
                $a->b($this->stop('A shift goes from 0 to 63 places.', $s->position), 'hi');
            }
            $a->op($op, $to, $left, $right);
        }
    }

    private function memory(Ir\Step $s): void
    {
        $a = $this->a;
        if ($s instanceof Ir\StaticWord) {
            $a->text(0, pack('P', $s->word));
        } elseif ($s instanceof Ir\PlaceText) {
            $a->text(0, self::string($this->where($s->position)));
        } elseif ($s instanceof Ir\Duplicate) {
            $this->read($s->value);
            $a->call('fn ' . Runtime::copy($s->type));
        } elseif ($s instanceof Ir\Mark) {
            $a->memory('ldr', 0, 28);
        } elseif ($s instanceof Ir\Release) {
            $this->read($s->mark);
            // Most releases just restore the mark. The runtime poisons
            // released memory when checking and discards large regions.
            $a->memory('ldr', 1, 28);
            $a->op('-', 1, 1, 0);
            $a->test(1, $this->checking ? 0 : Layout::QUICK_RELEASE);
            $a->b($slow = $a->unique(), 'hi');
            $a->memory('str', 0, 28);
            $a->b($end = $a->unique());
            $a->label($slow);
            $a->call('fn @release');
            $a->label($end);
        } elseif ($s instanceof Ir\Build || $s instanceof Ir\BuildOwned) {
            $count = count($s->values);
            $header = $s->isList ? 16 : 0;
            $a->number(0, $header + 8 * max($s->isList ? 0 : 1, $count));
            if ($s instanceof Ir\BuildOwned) {
                $a->call($s->isList ? 'fn @own_growing' : 'fn @own');
            } else {
                $this->scratch();
                if ($s->isList) {
                    $a->memory('str', 31, 0);
                }
            }
            if ($s->isList) {
                $a->number(1, $count);
                $a->memory('str', 1, 0, 8);
            }
            foreach ($s->values as $i => $value) {
                $this->read($value, 1);
                $a->memory('str', 1, 0, $header + 8 * $i);
            }
        } elseif ($s instanceof Ir\Load) {
            $this->read($s->address);
            $a->memory('ldr', 0, 0, $s->offset);
        } elseif ($s instanceof Ir\LoadItem) {
            $this->read($s->list);
            $this->item($s->index, $s->position);
            $a->memory('ldr', 0, 0);
        } elseif ($s instanceof Ir\Store) {
            $this->read($s->address);
            $this->read($s->value, 1);
            $a->memory('str', 1, 0, $s->offset);
        } elseif ($s instanceof Ir\AddressOf) {
            if ($s->path === []) {
                $a->add(0, 31, $this->at($s->variable));
                return;
            }
            $this->read($s->variable);
            foreach ($s->path as $i => $part) {
                if ($i > 0) {
                    $a->memory('ldr', 0, 0);
                }
                is_int($part) ? $a->add(0, 0, $part * 8) : $this->item(...$part);
            }
        } else {
            throw new \LogicException($s::class);
        }
    }

    private function scratch(): void
    {
        $a = $this->a;
        $a->add(1, 0, 7);
        $a->fixed('and x1,x1,#-8');
        $a->memory('ldr', 0, 28);
        $a->op('+', 1, 0, 1);
        $a->memory('ldr', 2, 28, Layout::SCRATCH_LIMIT - Layout::WORDS);
        $a->cmp(1, 2);
        $a->b($this->stop('There is not enough memory.'), 'hi');
        $a->memory('str', 1, 28);
    }

    private function item(int $index, ?Position $position): void
    {
        $a = $this->a;
        $this->read($index, 1);
        if ($position !== null) {
            $a->memory('ldr', 2, 0, 8);
            $a->cmp(1, 2);
            if ($position->isLibrary && $position->file !== null) {
                $a->b($this->stop('There is no such place in this list.', $position), 'hs');
            } else {
                $a->b($ok = $a->unique(), 'lo');
                $a->text(0, self::string($this->where($position)));
                $this->used['bounds'] = true;
                $a->b('bounds');
                $a->label($ok);
            }
        }
        $a->fixed('add x0,x0,x1,lsl #3');
        $a->add(0, 0, 16);
    }

    private function raw(Ir\Call $s): void
    {
        $a = $this->a;
        switch ($s->function) {
            case '@swap_if':
                $a->fixed('dmb ish'); // Publish the pending robust-list entry.
                $a->label($loop = $a->unique());
                $a->fixed('ldaxr x3,[x0]');
                $a->cmp(3, 1);
                $a->b($done = $a->unique(), 'ne');
                $a->fixed('stlxr w4,x2,[x0]');
                $a->cmp(4);
                $a->b($loop, 'ne');
                $a->label($done);
                $a->fixed('clrex');
                $a->fixed('dmb ish');
                $a->mov(0, 3);
                return;
            case '@load':
            case '@load_byte':
            case '@store':
            case '@store_byte':
            case '@load_shared':
            case '@load_byte_shared':
            case '@store_shared':
            case '@store_byte_shared':
                $load = str_starts_with($s->function, '@load');
                $shared = str_ends_with($s->function, '_shared');
                $offsetAt = Runtime::WITH_OFFSET[$s->function] ?? null;
                $offset = $offsetAt === null ? null : ($s->arguments[$offsetAt] ?? null);
                $kind = ($load ? 'ldr' : 'str') . (str_contains($s->function, 'byte') ? 'b' : '');
                if ($shared && !$load) {
                    $a->fixed('dmb ish');
                }
                $a->memory($kind, $load ? 0 : 1, 0, $offset === null ? 0 : $this->constants[$offset]);
                if ($shared && $load) {
                    $a->fixed('dmb ishld');
                }
                return;
            case '@item':
            case '@set_item':
                $a->fixed('add x0,x0,x1,lsl #3');
                $s->function === '@item' ? $a->memory('ldr', 0, 0, 16) : $a->memory('str', 2, 0, 16);
                return;
            case '@scratch':
                $this->scratch();
                return;
            case '@no_memory':
                $a->b($this->stop('There is not enough memory.'));
                return;
            case '@and':
            case '@or':
            case '@xor':
            case '@shift_right':
            case '@double':
                $a->op(['@and' => '&', '@or' => '|', '@xor' => '^', '@shift_right' => 'lsr', '@double' => '<<'][$s->function], 0, 0, 1);
                return;
            case '@log2':
                $a->fixed('clz x0,x0');
                $a->number(1, 63);
                $a->op('-', 0, 1, 0);
                return;
            case '@fold':
                $a->op('*', 2, 0, 1);
                $a->op('umulh', 0, 0, 1);
                $a->op('^', 0, 0, 2);
                return;
            case '@high':
                $a->op('umulh', 0, 0, 1);
                return;
            case '@syscall':
                $this->used['@syscall'] = true;
                $a->call('@syscall');
                return;
            case '@leave':
                $a->call('@flush');
                $a->b('fail');
                return;
            case '@stop':
                $a->b('@stop');
                return;
            case '@signal_end':
                $this->used['@signal_end'] = true;
                $a->function(0, 'signal.end', false);
                return;
            case '@guarded':
            case '@guarded_value':
            case '@switch':
            case '@flush':
            case '@divide':
            case '@copy':
            case '@fill':
            case '@equal':
            case '@find_byte':
            case '@find_escape':
            case '@find_control':
                $this->used[$s->function] = true;
                $a->call($s->function);
                return;
            case '@get':
            case '@set':
                $a->fixed('add x2,x28,x0,lsl #3');
                $s->function === '@get' ? $a->memory('ldr', 0, 2) : $a->memory('str', 1, 2);
                return;
            case '@float_of':
                $a->fixed('scvtf d0,x0');
                break;
            case '@float_abs':
            case '@float_negate':
            case '@float_sqrt':
            case '@float_round':
            case '@float_floor':
            case '@float_ceil':
                $a->fixed('fmov d0,x0');
                $a->fixed(match ($s->function) {
                    '@float_abs' => 'fabs d0,d0', '@float_negate' => 'fneg d0,d0', '@float_sqrt' => 'fsqrt d0,d0',
                    '@float_round' => 'frinta d0,d0', '@float_floor' => 'frintm d0,d0', '@float_ceil' => 'frintp d0,d0',
                });
                break;
            default:
                throw new \LogicException($s->function);
        }
        $a->fixed('fmov x0,d0');
    }

    private static function string(string $text): string
    {
        return pack('PP', 0, strlen($text)) . $text;
    }

    private function where(Position $p): string
    {
        if ($p->file !== null && $p->isLibrary) {
            return "$p->file:$p->line  ";
        }
        $file = $p->file ?? $this->file;
        return $this->runtime() ? "runtime.pep:$p->line  " : "$file:$p->line:$p->column  ";
    }

    private function stop(string $message, ?Position $p = null): string
    {
        $label = $this->a->unique();
        $this->stops[$label] = $p?->isLibrary && $p->file !== null ? [$this->where($p), $message] : ($p ? $this->where($p) : "$this->file  ") . "$message\n";
        return $label;
    }
}
