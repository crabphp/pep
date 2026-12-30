<?php

declare(strict_types=1);

namespace Pep\X86;

use Pep\Layout;

use Pep\Comparison;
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
use Pep\Operator;
use Pep\Position;
use Pep\Runtime;
use Pep\Type;

/**
 * IR to x86-64 machine code.
 *
 * A value is a fixed number, or in a register that Registers chose, or at a
 * place on the stack. rax, rcx and rdx are free for every step to use. A step
 * reads all it needs before it writes its result, as the two may share a
 * register.
 *
 * A call puts the first six arguments in Registers::PARAMETERS and the others
 * where the called function has its places. The result is in rax. The function
 * may change all registers but Registers::KEPT.
 */
final class Generator
{
    private const int RAX = Registers::RAX;
    private const int RCX = Registers::RCX;
    private const int RDX = Registers::RDX;
    private const int RBP = Registers::RBP;
    private const int RSI = Registers::RSI;
    private const int RDI = Registers::RDI;

    /** The registers where an instruction, or Linux, wants each argument. */
    private const array FIXED = [
        '@copy' => [self::RDI, self::RSI, self::RCX],
        '@equal' => [self::RDI, self::RSI, self::RCX],
        '@find_byte' => [self::RDI, self::RAX, self::RCX],
        '@find_escape' => [self::RDI, self::RCX],
        '@find_control' => [self::RDI, self::RCX],
        '@guarded' => [self::RDI, self::RSI],
        '@guarded_value' => [self::RCX, self::RSI],
        '@switch' => [self::RDI],
        '@flush' => [],
        '@fill' => [self::RDI, self::RAX, self::RCX],
        '@syscall' => [self::RAX, self::RDI, self::RSI, self::RDX, 10, 8, 9],
    ];

    private Assembler $assembler;
    private int $sites = 0;
    private Routine $routine;

    /** @var array<int, int> The values of this routine that are always the same number. */
    private array $constants = [];

    /** @var array<int, int> */
    private array $registers = [];

    /** @var array<int, int> Assigned XMM registers for float values. */
    private array $floats = [];

    /** @var array<int, int> The place on the stack of each value that has one, from 0 on. */
    private array $places = [];
    private int $placeCount = 0;

    /** @var list<int> The registers that this routine has to give back. */
    private array $saved = [];

    private bool $hasFrame = false;

    /** @var list<array{string, string}> */
    private array $stops = [];

    /** @var list<array{string, int, int, string}> For a place that is not in a list: the registers with the list and the place, and where that is in the source. */
    private array $placeStops = [];

    /** @var list<array{string, string, string}> The same in the library: where that is, and what is wrong. */
    private array $libraryStops = [];

    /** @var list<int> The places that may call the runtime to release memory. */
    private array $slowReleases = [];

    public function __construct(
        private readonly string $file,
        private readonly ?string $place = null,
        /** Whether released memory is to be filled with junk, however little it is. */
        private readonly bool $checking = false,
    ) {}

    /** @param list<Routine> $routines The script first. */
    public function generate(array $routines): Assembler
    {
        $names = array_column($routines, 'name');
        $this->assembler = new Assembler();
        // mov [word 9], rsp: where the arguments are, see program.pep
        $this->assembler->absolute('89', Registers::RSP, Layout::WORDS + 9 * 8);
        if ($this->place !== null) {
            $this->remove($this->place);
        }
        $this->assembler->emit('BC');                       // mov esp, top of the stack
        $this->assembler->int32(Layout::STACK_TOP);
        $this->assembler->absolute('C7', 0, Layout::STACK_END); // mov qword [stack end], limit
        $this->assembler->int32(Layout::STACK_LIMIT);
        if (in_array('@start', $names, true)) {
            $this->assembler->jump('E8', self::name('@start'));
        }
        $this->assembler->jump('E8', self::name($routines[0]->name)); // call the script
        $this->assembler->jump('E8', 'flush');              // call flush
        if (in_array('@report', $names, true)) {
            $this->assembler->jump('E8', self::name('@report'));
        }
        $this->assembler->emit('31 FF');                    // xor edi, edi
        $this->assembler->jump('E9', 'exit');               // jmp exit

        foreach ($routines as $routine) {
            $this->routine($routine);
        }
        foreach ($this->stops as [$label, $text]) {
            $this->assembler->label($label);
            $this->assembler->text('48 8D 1D', $text);      // lea rbx, text
            $this->assembler->emit('41 BE');                // mov r14d, length
            $this->assembler->int32(strlen($text));
            $this->assembler->jump('E9', 'stop');           // jmp stop
        }
        // Whoever calls async.attempt gets what a mistake says.
        $hides = in_array('@async_attempt', $names, true);
        $this->stopAtPlaces($hides);
        $this->stopInLibrary();
        if (in_array('@release', $names, true)) {
            $this->slowRelease();
        }
        $used = [];
        foreach ($routines as $routine) {
            foreach ($routine->blocks as $block) {
                foreach ($block->steps as $step) {
                    if ($step instanceof Call && isset(self::FIXED[$step->function])) {
                        $used[$step->function] = true;
                    }
                }
            }
        }
        Routines::write($this->assembler, $hides || in_array('http.mistake', $names, true), $hides, $used, in_array('@http_work', $names, true));
        if (in_array('@stopping_start', $names, true)) {
            Routines::signalEnd($this->assembler);
        }

        return $this->assembler;
    }

    /** The program is in memory by now, and does not need its file. After that signals may end it: see Launcher. */
    private function remove(string $file): void
    {
        $a = $this->assembler;
        $a->text('48 8D 3D', "{$file}\0");                  // lea rdi, file
        $a->emit('B8 57 00 00 00');                         // mov eax, 87 (unlink)
        $a->emit('0F 05');                                  // syscall
        $a->emit('BF 02 00 00 00');                         // mov edi, 2 (set the mask)
        $a->text('48 8D 35', str_repeat("\0", 8));          // lea rsi, no signals
        $a->emit('31 D2');                                  // xor edx, edx
        $a->emit('41 BA 08 00 00 00');                      // mov r10d, 8
        $a->emit('B8 0E 00 00 00');                         // mov eax, 14 (rt_sigprocmask)
        $a->emit('0F 05');                                  // syscall
    }

    private static function name(string $function): string
    {
        return "fn {$function}";
    }

    private function blockName(Block $block): string
    {
        return "{$this->routine->name} {$block->number}";
    }

    private function inRuntime(): bool
    {
        return str_starts_with($this->routine->name, '@');
    }

    // Functions

    private function routine(Routine $routine): void
    {
        $this->routine = $routine;
        $this->constants = self::constants($routine);
        [$this->registers, $this->floats, $this->places, $this->placeCount] = Registers::assign($routine, $this->constants, self::isCall(...));
        $this->saved = array_values(array_intersect(Registers::KEPT, $this->registers));
        $this->hasFrame = $this->placeCount > 0 || $this->saved !== [];

        $this->assembler->label(self::name($routine->name));
        $this->begin();
        foreach ($routine->blocks as $index => $block) {
            $this->assembler->label($this->blockName($block));
            foreach ($block->steps as $step) {
                $this->step($step);
            }
            $ending = $block->ending ?? throw new \LogicException("Block {$block->number} has no ending.");
            $this->ending($ending, $routine->blocks[$index + 1] ?? null);
        }
    }

    /** @return array<int, int> */
    private static function constants(Routine $routine): array
    {
        $constants = $written = [];
        foreach ($routine->blocks as $block) {
            foreach ($block->steps as $step) {
                $result = $step->writes();
                if ($result === null) {
                    continue;
                }
                if ($step instanceof Constant && !isset($written[$result])) {
                    $constants[$result] = $step->value;
                } else {
                    unset($constants[$result]);
                }
                $written[$result] = true;
            }
        }

        return $constants;
    }

    /** Whether the code for a step may change the registers that values are in. */
    private static function isCall(Step $step): bool
    {
        return $step instanceof BuildOwned
            || $step instanceof Duplicate
            || $step instanceof PrintValue
            || $step instanceof CallValue
            || ($step instanceof Call && (!isset(Runtime::RAW[$step->function]) || isset(self::FIXED[$step->function])));
    }

    private function begin(): void
    {
        $a = $this->assembler;
        $size = 0;
        if ($this->hasFrame) {
            $size = intdiv($this->placeCount + count($this->saved) + 1, 2) * 16;
            if ($size > Layout::STACK / 2) {
                throw new \RuntimeException('This program is too large for this version of Pep.');
            }
            $a->emit('55');                                 // push rbp
            $a->emit('48 89 E5');                           // mov rbp, rsp
        }
        // One with very many values takes too much of the reserve, or more than all of it: so it looks before it takes them, as
        // the message needs a stack that is still one.
        $isLarge = $size > 8192;
        $isChecked = !$this->inRuntime() && ($isLarge || $this->callsFunctions());
        $isDeep = !$isChecked && ($isLarge || Runtime::goesDeep($this->routine->name));
        if ($isLarge) {
            // The last 16 KiB are for what one of the runtime calls besides.
            $a->memory('8D', self::RAX, Registers::RSP, ($isDeep ? 49152 : 0) - $size); // lea rax, [rsp - size]
            $a->absolute('3B', self::RAX, Layout::STACK_END); // cmp rax, [stack end]
            $isDeep ? $a->jump('0F 82', $this->stop("{$this->file}  A value is nested too deeply.\n")) : $this->stopIf('0F 82', $this->routine->position, 'Too many calls inside each other.'); // jb
        }
        if ($this->hasFrame) {
            $a->emit('48 81 EC');                           // sub rsp, size
            $a->int32($size);
        }
        if ($isChecked && !$isLarge) {
            // The runtime never goes deep, and has the reserve.
            $a->absolute('3B', Registers::RSP, Layout::STACK_END); // cmp rsp, [stack end]
            $this->stopIf('0F 82', $this->routine->position, 'Too many calls inside each other.'); // jb
        } elseif ($isDeep && !$isLarge) {
            // It calls itself for what is inside a value. The last 16 KiB are for what it calls besides.
            $a->memory('8D', self::RAX, Registers::RSP, 49152); // lea rax, [rsp + 49152]
            $a->absolute('3B', self::RAX, Layout::STACK_END); // cmp rax, [stack end]
            $a->jump('0F 82', $this->stop("{$this->file}  A value is nested too deeply.\n")); // jb
        }
        foreach ($this->saved as $index => $register) {
            $a->memory('89', $register, self::RBP, $this->savedAt($index)); // mov [saved], register
        }

        $moves = [];
        foreach (Registers::PARAMETERS as $index => $register) {
            if ($index >= $this->routine->parameters) {
                break;
            }
            if (isset($this->floats[$index])) {
                $a->registers('66 0F 6E', $this->floats[$index], $register); // movq xmm, register
            } elseif (isset($this->registers[$index])) {
                $moves[$this->registers[$index]] = $register;
            } elseif (isset($this->places[$index])) {
                $a->memory('89', $register, self::RBP, $this->at($index)); // mov [place], register
            }
        }
        $itself = $this->routine->itself;
        if ($itself !== null && isset($this->registers[$itself])) {
            $moves[$this->registers[$itself]] = self::RCX;
        } elseif ($itself !== null) {
            $a->memory('89', self::RCX, self::RBP, $this->at($itself)); // mov [place], rcx
        }
        $this->moveRegisters($moves, self::RAX);
        for ($index = count(Registers::PARAMETERS); $index < $this->routine->parameters; $index++) {
            if (isset($this->floats[$index])) {
                $a->memory('F2 0F 10', $this->floats[$index], self::RBP, $this->at($index), false); // movsd xmm, [place]
            } elseif (isset($this->registers[$index])) {
                $a->memory('8B', $this->registers[$index], self::RBP, $this->at($index)); // mov register, [place]
            }
        }
    }

    private function callsFunctions(): bool
    {
        return array_any($this->routine->blocks, static fn(Block $block): bool => array_any(
            $block->steps,
            static fn(Step $step): bool => $step instanceof CallValue || ($step instanceof Call && ($step->function[0] !== '@' || isset(Runtime::CALL_BACK[$step->function]))),
        ));
    }

    private function end(): void
    {
        foreach ($this->saved as $index => $register) {
            $this->assembler->memory('8B', $register, self::RBP, $this->savedAt($index)); // mov register, [saved]
        }
        if ($this->hasFrame) {
            $this->assembler->emit('C9');                   // leave
        }
        $this->assembler->emit('C3');                       // ret
    }

    private function savedAt(int $index): int
    {
        return -8 * ($this->placeCount + $index + 1);
    }

    /** The place of a value, from rbp. */
    private function at(int $value): int
    {
        return -8 * ($this->places[$value] + 1);
    }

    private function ending(Ending $ending, ?Block $next): void
    {
        if ($ending instanceof ReturnValue) {
            if ($ending->value !== null) {
                $this->move(self::RAX, $ending->value);
            }
            $this->end();
            return;
        }
        if ($ending instanceof Stop) {
            $a = $this->assembler;
            $this->move(self::RCX, $ending->text);
            $a->text('48 8D 1D', $this->placeOf($ending->position)); // lea rbx, where in the source
            $a->emit('41 BE');                              // mov r14d, its length
            $a->int32(strlen($this->placeOf($ending->position)));
            $a->jump('E9', 'stop.with');                    // jmp stop.with
            return;
        }
        if ($ending instanceof Over) {
            return;
        }
        if ($ending instanceof BranchCompare && $this->isFloat($ending->left)) {
            $condition = $this->testFloats($ending->comparison, $ending->left, $ending->right);
            if ($ending->comparison === Comparison::Equal || $ending->comparison === Comparison::NotEqual) {
                // With a nan on either side they are not equal.
                $this->assembler->jump('0F 8A', $this->blockName($ending->comparison === Comparison::Equal ? $ending->else : $ending->then)); // jp
            }
            $ending = $this->branch($condition, $ending->then, $ending->else, $next);
        } elseif ($ending instanceof BranchCompare) {
            $comparison = $this->test($ending->comparison, $ending->left, $ending->right);
            $ending = $this->branch(self::condition($comparison), $ending->then, $ending->else, $next);
        } elseif ($ending instanceof Branch) {
            $comparison = $this->testNumber(Comparison::NotEqual, $ending->condition, 0);
            $ending = $this->branch(self::condition($comparison), $ending->then, $ending->else, $next);
        }
        if (!$ending instanceof Jump) {
            throw new \LogicException('No code for ' . $ending::class);
        }
        if ($ending->target !== $next) {
            $this->assembler->jump('E9', $this->blockName($ending->target)); // jmp
        }
    }

    /** Falls through to the next block when that is one of the two. */
    private function branch(int $condition, Block $then, Block $else, ?Block $next): Jump
    {
        if ($then === $next) {
            // The lowest bit turns a condition around.
            $this->assembler->jump(sprintf('0F 8%X', $condition ^ 1), $this->blockName($else));
            return new Jump($then);
        }
        $this->assembler->jump(sprintf('0F 8%X', $condition), $this->blockName($then));

        return new Jump($else);
    }

    /** The last digit of the instructions that ask for this comparison. */
    private static function condition(Comparison $comparison): int
    {
        return match ($comparison) {
            Comparison::Equal => 0x4,
            Comparison::NotEqual => 0x5,
            Comparison::Less => 0xC,
            Comparison::GreaterOrEqual => 0xD,
            Comparison::LessOrEqual => 0xE,
            Comparison::Greater => 0xF,
        };
    }

    // Values

    /** An instruction with a register and a value that is in another register or on the stack. */
    private function with(string $opcode, int $register, int $value): void
    {
        if (isset($this->registers[$value])) {
            $this->assembler->registers($opcode, $register, $this->registers[$value]);
        } else {
            $this->assembler->memory($opcode, $register, self::RBP, $this->at($value));
        }
    }

    private function move(int $register, int $value): void
    {
        if (isset($this->constants[$value])) {
            $this->number($register, $this->constants[$value]);
        } elseif (isset($this->floats[$value])) {
            $this->assembler->registers('66 0F 7E', $this->floats[$value], $register); // movq register, xmm
        } elseif (($this->registers[$value] ?? null) !== $register) {
            $this->with('8B', $register, $value);           // mov register, value
        }
    }

    private function number(int $register, int $number): void
    {
        $a = $this->assembler;
        $high = $register >> 3;
        $low = $register & 7;
        if ($number === 0) {
            $a->registers('31', $register, $register, false); // xor register, register
        } elseif ($number > 0 && $number <= 0xFFFFFFFF) {
            $a->emit(($high ? '41 ' : '') . sprintf('%02X', 0xB8 + $low)); // mov register, number: clears the upper half
            $a->int32($number);
        } elseif (self::fits($number)) {
            $a->emit(sprintf('%02X C7 %02X', 0x48 + $high, 0xC0 + $low)); // mov register, number
            $a->int32($number);
        } else {
            $a->emit(sprintf('%02X %02X', 0x48 + $high, 0xB8 + $low)); // mov register, number
            $a->int64($number);
        }
    }

    /** Whether an instruction can have the number in it. */
    private static function fits(?int $number): bool
    {
        return $number !== null && $number >= -0x80000000 && $number <= 0x7FFFFFFF;
    }

    /** The register that a value is in, or else $other, after moving it there. */
    private function inRegister(int $value, int $other): int
    {
        if (isset($this->registers[$value])) {
            return $this->registers[$value];
        }
        $this->move($other, $value);

        return $other;
    }

    /** Where to make a result: in its own register, or else in rax. finish() puts it in its place. */
    private function resultIn(int $result): int
    {
        return $this->registers[$result] ?? self::RAX;
    }

    private function finish(int $result, int $register): void
    {
        if (isset($this->floats[$result])) {
            $this->assembler->registers('66 0F 6E', $this->floats[$result], $register); // movq xmm, register
        } elseif (isset($this->registers[$result])) {
            if ($this->registers[$result] !== $register) {
                $this->assembler->registers('8B', $this->registers[$result], $register); // mov result, register
            }
        } elseif (!isset($this->constants[$result]) && isset($this->places[$result])) {
            $this->assembler->memory('89', $register, self::RBP, $this->at($result)); // mov [result], register
        }
    }

    /**
     * Moves values into registers that may hold others of them.
     *
     * @param array<int, int> $values Value by register.
     * @param int $spare A register that is in none of them.
     */
    private function moveAll(array $values, int $spare): void
    {
        $between = $rest = [];
        foreach ($values as $register => $value) {
            if (isset($this->registers[$value])) {
                $between[$register] = $this->registers[$value];
            } else {
                $rest[$register] = $value;
            }
        }
        $this->moveRegisters($between, $spare);
        foreach ($rest as $register => $value) {
            $this->move($register, $value);
        }
    }

    /** @param array<int, int> $moves The register to read, by the register to write. */
    private function moveRegisters(array $moves, int $spare): void
    {
        $moves = array_filter($moves, static fn(int $from, int $to): bool => $from !== $to, ARRAY_FILTER_USE_BOTH);
        while ($moves !== []) {
            $free = array_diff(array_keys($moves), $moves);
            if ($free !== []) {
                $to = reset($free);
                $this->assembler->registers('8B', $to, $moves[$to]); // mov to, from
                unset($moves[$to]);
                continue;
            }
            // All in a circle: one of them steps aside.
            $aside = reset($moves);
            $this->assembler->registers('8B', $spare, $aside); // mov spare, aside
            $moves = array_map(static fn(int $from): int => $from === $aside ? $spare : $from, $moves);
        }
    }

    // Steps

    private function step(Step $step): void
    {
        match (true) {
            $step instanceof Constant => $this->constant($step),
            $step instanceof Copy => $this->copy($step),
            $step instanceof Calculate => $this->isFloat($step->result) ? $this->calculateFloats($step) : $this->calculate($step),
            $step instanceof Compare => $this->isFloat($step->left) ? $this->compareFloats($step) : $this->compare($step),
            $step instanceof ToInt => $this->toInt($step),
            $step instanceof Call => $this->call($step),
            $step instanceof CallValue => $this->callValue($step),
            $step instanceof PrintValue => $this->print($step),
            $step instanceof StaticText => $this->staticText($step),
            $step instanceof StaticWord => $this->staticData($step->result, pack('P', $step->word)),
            $step instanceof PlaceText => $this->staticText(new StaticText($step->result, $this->placeOf($step->position))),
            $step instanceof FunctionAddress => $this->functionAddress($step),
            $step instanceof Build => $this->build($step),
            $step instanceof BuildOwned => $this->buildOwned($step),
            $step instanceof Load => $this->load($step),
            $step instanceof LoadItem => $this->loadItem($step),
            $step instanceof Store => $this->store($step),
            $step instanceof AddressOf => $this->address($step),
            $step instanceof Duplicate => $this->call(new Call($step->value, Runtime::copy($step->type), [$step->value])),
            $step instanceof Release => $this->release($step),
            $step instanceof Mark => $this->mark($step),
            default => throw new \LogicException('No code for ' . $step::class),
        };
    }

    private function constant(Constant $step): void
    {
        if (isset($this->constants[$step->result])) {
            // Part of the instructions that use it.
            return;
        }
        if (isset($this->floats[$step->result])) {
            $xmm = $this->floats[$step->result];
            if ($step->value === 0) {
                $this->assembler->registers('0F 57', $xmm, $xmm, false); // xorps xmm, xmm
            } else {
                $this->assembler->textRegister('F2 0F 10', $xmm, pack('P', $step->value)); // movsd xmm, [rip + data]
            }
            return;
        }
        $register = $this->resultIn($step->result);
        $this->number($register, $step->value);
        $this->finish($step->result, $register);
    }

    private function copy(Copy $step): void
    {
        if (isset($this->floats[$step->result])) {
            $this->moveFloat($this->floats[$step->result], $step->value);
            return;
        }
        if (isset($this->floats[$step->value]) && !isset($this->registers[$step->result]) && isset($this->places[$step->result])) {
            $this->assembler->memory('F2 0F 11', $this->floats[$step->value], self::RBP, $this->at($step->result), false); // movsd [result], xmm
            return;
        }
        $register = $this->registers[$step->result] ?? $this->registers[$step->value] ?? self::RAX;
        $this->move($register, $step->value);
        $this->finish($step->result, $register);
    }

    private function calculate(Calculate $step): void
    {
        $by = $this->constants[$step->right] ?? null;
        if ($step->operator === Operator::Divide || $step->operator === Operator::Remainder) {
            if ($by !== null && $by >= 2 && $by <= 0x7FFFFFFF) {
                $this->divideByConstant($step, $by);
            } else {
                $this->divide($step);
            }
            return;
        }

        if ($step->operator === Operator::ShiftLeft || $step->operator === Operator::ShiftRight) {
            $this->shift($step, $by);
            return;
        }

        $register = $this->resultIn($step->result);
        if ($register === ($this->registers[$step->right] ?? null) && $register !== ($this->registers[$step->left] ?? null)) {
            // The left side would overwrite it.
            $register = self::RAX;
        }
        if ($by !== null && !self::fits($by)) {
            $this->move(self::RCX, $step->right);
            $by = null;
            $right = self::RCX;
        }
        $this->move($register, $step->left);
        if ($by !== null) {
            if ($step->operator === Operator::Multiply && ($this->inRuntime() || $step->unchecked) && $by > 0 && ($by & ($by - 1)) === 0) {
                // 1 is 2 to the power of 0: nothing to shift.
                $shift = $by === 1 ? 0 : strlen(decbin($by - 1));
                if ($shift > 0) {
                    $this->assembler->registers('C1', 4, $register); // shl register, shift
                    $this->assembler->emit(sprintf('%02X', $shift));
                }
            } else {
                match ($step->operator) {
                    Operator::Add => $this->assembler->withNumber(0, $register, $by),
                    Operator::Subtract => $this->assembler->withNumber(5, $register, $by),
                    Operator::And => $this->assembler->withNumber(4, $register, $by),
                    Operator::Or => $this->assembler->withNumber(1, $register, $by),
                    Operator::Xor => $this->assembler->withNumber(6, $register, $by),
                    default => $this->assembler->multiply($register, $register, $by),
                };
            }
        } else {
            $opcode = match ($step->operator) {
                Operator::Add => '03',                      // add register, right
                Operator::Subtract => '2B',                 // sub register, right
                Operator::And => '23',                      // and register, right
                Operator::Or => '0B',                       // or register, right
                Operator::Xor => '33',                      // xor register, right
                default => '0F AF',                         // imul register, right
            };
            isset($right) ? $this->assembler->registers($opcode, $register, $right) : $this->with($opcode, $register, $step->right);
        }
        if (!$this->inRuntime() && !$step->unchecked && !$step->operator->isOfBits()) {
            // The runtime only calculates with addresses and lengths, which are far from too large.
            $this->stopIf('0F 80', $step->position, 'This result does not fit in an int.'); // jo
        }
        $this->finish($step->result, $register);
    }

    /** To the left or, with the sign staying, to the right. The processor would only look at the lowest six bits of how far. */
    private function shift(Calculate $step, ?int $by): void
    {
        $a = $this->assembler;
        $operation = $step->operator === Operator::ShiftLeft ? 4 : 7;
        if ($by !== null && $by >= 0 && $by < 64) {
            $register = $this->resultIn($step->result);
            $this->move($register, $step->left);
            $a->registers('C1', $operation, $register);     // shl or sar register, by
            $a->emit(sprintf('%02X', $by));
            $this->finish($step->result, $register);
            return;
        }
        $this->move(self::RCX, $step->right);
        $this->move(self::RAX, $step->left);
        if (!$this->inRuntime() && !$step->unchecked) {
            $a->withNumber(7, self::RCX, 63);               // cmp rcx, 63
            $this->stopIf('0F 87', $step->position, 'A shift goes from 0 to 63 places.'); // ja
        }
        $a->registers('D3', $operation, self::RAX);         // shl or sar rax, cl
        $this->finish($step->result, self::RAX);
    }

    /**
     * Multiplies by 2^k / $by instead, which is several times faster than dividing.
     * Powers of two use shifts directly.
     * Granlund and Montgomery, "Division by invariant integers using
     * multiplication", figure 5.2.
     */
    private function divideByConstant(Calculate $step, int $by): void
    {
        $a = $this->assembler;
        $bits = strlen(decbin($by - 1));
        if (($by & ($by - 1)) === 0) {
            $this->move(self::RCX, $step->left);            // mov rcx, left
            $a->emit('48 89 C8');                           // mov rax, rcx
            $a->emit('48 89 CA');                           // mov rdx, rcx
            if ($bits === 1) {
                $a->emit('48 C1 EA 3F');                    // shr rdx, 63: 1 if negative
            } else {
                $a->emit('48 C1 FA 3F');                    // sar rdx, 63: -1 if negative
                $a->emit(sprintf('48 C1 EA %02X', 64 - $bits)); // shr rdx, 64 - bits: (by - 1) if negative
            }
            $a->emit('48 01 D0');                           // add rax, rdx
            $a->emit(sprintf('48 C1 F8 %02X', $bits));      // sar rax, bits
            if ($step->operator === Operator::Remainder) {
                $a->emit(sprintf('48 C1 E0 %02X', $bits));  // shl rax, bits
                $a->emit('48 29 C1');                       // sub rcx, rax
                $this->finish($step->result, self::RCX);
                return;
            }
            $this->finish($step->result, self::RAX);
            return;
        }
        $this->move(self::RCX, $step->left);                // mov rcx, left
        $a->emit('48 B8');                                  // mov rax, multiplier - 2^64
        $a->int64(self::multiplier($by, 63 + $bits));
        $a->emit('48 F7 E9');                               // imul rcx: the upper half goes to rdx
        $a->emit('48 01 CA');                               // add rdx, rcx
        $a->emit(sprintf('48 C1 FA %02X', $bits - 1));      // sar rdx, bits - 1
        $a->emit('48 89 C8');                               // mov rax, rcx
        $a->emit('48 C1 E8 3F');                            // shr rax, 63: 1 if negative, to round towards zero
        $a->emit('48 01 D0');                               // add rax, rdx
        if ($step->operator === Operator::Remainder) {
            $a->multiply(self::RAX, self::RAX, $by);        // imul rax, rax, by
            $a->emit('48 29 C1');                           // sub rcx, rax
            $this->finish($step->result, self::RCX);
            return;
        }
        $this->finish($step->result, self::RAX);
    }

    /** 2^$power / $by + 1 without its top bit, 2^64. Divided by hand, as PHP has no int this large. */
    private static function multiplier(int $by, int $power): int
    {
        $rest = 1;
        $result = 0;
        for ($bit = 0; $bit < $power; $bit++) {
            $rest *= 2;
            $result <<= 1;
            if ($rest >= $by) {
                $rest -= $by;
                $result |= 1;
            }
        }

        // The bits above 64 have been shifted out. Read as signed it is negative, or 0 for a power of two, so + 1 fits.
        return $result + 1;
    }

    /** Dividing the smallest int by -1 makes the processor stop the program, so -1 goes its own way. */
    private function divide(Calculate $step): void
    {
        $a = $this->assembler;
        $site = $this->sites++;
        $this->move(self::RCX, $step->right);
        $this->move(self::RAX, $step->left);
        $a->emit('48 85 C9');                               // test rcx, rcx
        $this->stopIf('0F 84', $step->position, 'Division by zero.'); // jz
        $a->emit('48 83 F9 FF');                            // cmp rcx, -1
        $a->jump('0F 85', "divide{$site}");                 // jne
        if ($step->operator === Operator::Divide) {
            $a->emit('48 F7 D8');                           // neg rax
            $this->stopIf('0F 80', $step->position, 'This result does not fit in an int.'); // jo
        } else {
            $a->emit('31 C0');                              // xor eax, eax
        }
        $a->jump('E9', "divided{$site}");                   // jmp
        $a->label("divide{$site}");
        $a->emit('48 99');                                  // cqo
        $a->emit('48 F7 F9');                               // idiv rcx
        if ($step->operator === Operator::Remainder) {
            $a->emit('48 89 D0');                           // mov rax, rdx
        }
        $a->label("divided{$site}");
        $this->finish($step->result, self::RAX);
    }

    /** Compares, and gives what to ask for: the two sides may have changed places. */
    private function test(Comparison $comparison, int $left, int $right): Comparison
    {
        if (isset($this->constants[$left]) && !isset($this->constants[$right])) {
            [$left, $right] = [$right, $left];
            $comparison = match ($comparison) {
                Comparison::Less => Comparison::Greater,
                Comparison::Greater => Comparison::Less,
                Comparison::LessOrEqual => Comparison::GreaterOrEqual,
                Comparison::GreaterOrEqual => Comparison::LessOrEqual,
                default => $comparison,
            };
        }
        if (self::fits($this->constants[$right] ?? null)) {
            return $this->testNumber($comparison, $left, $this->constants[$right]);
        }
        if (isset($this->constants[$right])) {
            $this->move(self::RCX, $right);
            $this->assembler->registers('3B', $this->inRegister($left, self::RAX), self::RCX); // cmp left, rcx
        } else {
            $this->with('3B', $this->inRegister($left, self::RAX), $right); // cmp left, right
        }

        return $comparison;
    }

    private function testNumber(Comparison $comparison, int $value, int $number): Comparison
    {
        $register = $this->inRegister($value, self::RAX);
        if ($number === 0) {
            $this->assembler->registers('85', $register, $register); // test register, register
        } else {
            $this->assembler->withNumber(7, $register, $number); // cmp value, number
        }

        return $comparison;
    }

    private function compare(Compare $step): void
    {
        $comparison = $this->test($step->comparison, $step->left, $step->right);
        $this->assembler->emit(sprintf('0F 9%X C0', self::condition($comparison))); // set al if so
        $this->assembler->emit('0F B6 C0');                 // movzx eax, al
        $this->finish($step->result, self::RAX);
    }

    // Floats. Values not live across calls live in xmm2..xmm15; xmm0 and xmm1 stay scratch.

    private function isFloat(int $value): bool
    {
        return $this->routine->types[$value] === Type::float();
    }

    /** An instruction with an xmm register and a float. */
    private function withFloat(string $opcode, int $register, int $value): void
    {
        $a = $this->assembler;
        if (isset($this->constants[$value])) {
            $a->textRegister($opcode, $register, pack('P', $this->constants[$value]));
        } elseif (isset($this->floats[$value])) {
            $a->registers($opcode, $register, $this->floats[$value], false);
        } elseif (isset($this->registers[$value])) {
            $a->registers('66 0F 6E', 1, $this->registers[$value]); // movq xmm1, value
            $a->registers($opcode, $register, 1, false);
        } else {
            $a->memory($opcode, $register, self::RBP, $this->at($value), false);
        }
    }

    private function moveFloat(int $register, int $value): void
    {
        if (isset($this->constants[$value])) {
            if ($this->constants[$value] === 0) {
                $this->assembler->registers('0F 57', $register, $register, false); // xorps xmm, xmm
            } else {
                $this->assembler->textRegister('F2 0F 10', $register, pack('P', $this->constants[$value]));
            }
        } elseif (isset($this->floats[$value])) {
            if ($this->floats[$value] !== $register) {
                $this->assembler->registers('66 0F 28', $register, $this->floats[$value], false); // movapd xmm, src
            }
        } elseif (isset($this->registers[$value])) {
            $this->assembler->registers('66 0F 6E', $register, $this->registers[$value]); // movq xmm, value
        } else {
            $this->assembler->memory('F2 0F 10', $register, self::RBP, $this->at($value), false); // movsd xmm, [value]
        }
    }

    private function finishFloat(int $result, int $xmm = 0): void
    {
        if (isset($this->floats[$result])) {
            if ($this->floats[$result] !== $xmm) {
                $this->assembler->registers('66 0F 28', $this->floats[$result], $xmm, false); // movapd dst, xmm
            }
        } elseif (isset($this->registers[$result])) {
            $this->assembler->registers('66 0F 7E', $xmm, $this->registers[$result]); // movq result, xmm
        } elseif (isset($this->places[$result])) {
            $this->assembler->memory('F2 0F 11', $xmm, self::RBP, $this->at($result), false); // movsd [result], xmm
        }
    }

    private function calculateFloats(Calculate $step): void
    {
        if ($step->operator === Operator::Divide && (($this->constants[$step->right] ?? 0) & PHP_INT_MAX) === 0) {
            $this->move(self::RCX, $step->right);
            $this->assembler->emit('48 01 C9');             // add rcx, rcx: without its sign
            $this->stopIf('0F 84', $step->position, 'Division by zero.'); // jz
        }
        $left = $step->left;
        $right = $step->right;
        $dst = $this->floats[$step->result] ?? 0;
        if ($dst === ($this->floats[$right] ?? null) && $dst !== ($this->floats[$left] ?? null)) {
            if ($step->operator === Operator::Add || $step->operator === Operator::Multiply) {
                [$left, $right] = [$right, $left];
            } else {
                $dst = 0;
            }
        }
        $this->moveFloat($dst, $left);
        $this->withFloat(match ($step->operator) {
            Operator::Add => 'F2 0F 58',                    // addsd xmm, right
            Operator::Subtract => 'F2 0F 5C',               // subsd xmm, right
            Operator::Multiply => 'F2 0F 59',               // mulsd xmm, right
            Operator::Divide => 'F2 0F 5E',                 // divsd xmm, right
            default => throw new \LogicException("No code for {$step->operator->value} with floats."),
        }, $dst, $right);
        $this->finishFloat($step->result, $dst);
    }

    /**
     * Compares, and gives the last digit of the instructions to ask with. For these a nan is never
     * less or greater; whoever asks whether two are equal has to look at the parity as well.
     */
    private function testFloats(Comparison $comparison, int $left, int $right): int
    {
        if ($comparison === Comparison::Less || $comparison === Comparison::LessOrEqual) {
            [$left, $right] = [$right, $left];
        }
        $lhs = $this->floats[$left] ?? 0;
        if (!isset($this->floats[$left])) {
            $this->moveFloat(0, $left);
        }
        $this->withFloat('66 0F 2E', $lhs, $right);         // ucomisd xmm, right

        return match ($comparison) {
            Comparison::Equal => 0x4,
            Comparison::NotEqual => 0x5,
            Comparison::Less, Comparison::Greater => 0x7,
            Comparison::LessOrEqual, Comparison::GreaterOrEqual => 0x3,
        };
    }

    private function compareFloats(Compare $step): void
    {
        $a = $this->assembler;
        $a->emit(sprintf('0F 9%X C0', $this->testFloats($step->comparison, $step->left, $step->right))); // set al if so
        if ($step->comparison === Comparison::Equal) {
            $a->emit('0F 9B C1');                           // setnp cl
            $a->emit('20 C8');                              // and al, cl
        } elseif ($step->comparison === Comparison::NotEqual) {
            $a->emit('0F 9A C1');                           // setp cl
            $a->emit('08 C8');                              // or al, cl
        }
        $a->emit('0F B6 C0');                               // movzx eax, al
        $this->finish($step->result, self::RAX);
    }

    /** What does not fit becomes the smallest int, which only one float really is. */
    private function toInt(ToInt $step): void
    {
        $a = $this->assembler;
        $site = $this->sites++;
        $src = $this->floats[$step->value] ?? 0;
        if (!isset($this->floats[$step->value])) {
            $this->moveFloat(0, $step->value);
        }
        $a->registers('F2 0F 2C', self::RAX, $src);         // cvttsd2si rax, xmm
        $a->emit('48 83 F8 01');                            // cmp rax, 1
        $a->jump('0F 81', "fits{$site}");                   // jno
        $a->textRegister('66 0F 2E', $src, pack('d', -(2.0 ** 63))); // ucomisd xmm, that one
        $this->stopIf('0F 85', $step->position, 'This float does not fit in an int.'); // jne
        $this->stopIf('0F 8A', $step->position, 'This float does not fit in an int.'); // jp
        $a->label("fits{$site}");
        $this->finish($step->result, self::RAX);
    }

    /** The raw operations on one float, without those that only need its sign. */
    private function changeFloat(Call $step): void
    {
        $a = $this->assembler;
        $result = $step->result ?? throw new \LogicException();
        $value = $step->arguments[0];
        if ($step->function === '@float_of') {
            $dst = $this->floats[$result] ?? 0;
            $a->registers('0F 57', $dst, $dst, false);      // xorps xmm, xmm: breaks false dependency
            $a->registers('F2 0F 2A', $dst, $this->inRegister($value, self::RAX)); // cvtsi2sd xmm, value
            $this->finishFloat($result, $dst);
            return;
        }
        if ($step->function === '@float_sqrt') {
            $dst = $this->floats[$result] ?? 0;
            $this->withFloat('F2 0F 51', $dst, $value);     // sqrtsd xmm, value
            $this->finishFloat($result, $dst);
            return;
        }
        $this->moveFloat(0, $value);
        if ($step->function === '@float_round') {
            // Just below a half away from zero, and then what is behind the point goes.
            $this->move(self::RAX, $value);
            $this->number(self::RCX, PHP_INT_MIN);
            $a->emit('48 21 C8');                           // and rax, rcx: the sign
            $this->number(self::RCX, 0x3FDFFFFFFFFFFFFF);
            $a->emit('48 09 C8');                           // or rax, rcx: 0.49999999999999994
            $a->registers('66 0F 6E', 1, self::RAX);        // movq xmm1, rax
            $a->emit('F2 0F 58 C1');                        // addsd xmm0, xmm1
        }
        $mode = ['@float_floor' => 9, '@float_ceil' => 10, '@float_round' => 11][$step->function];
        $a->emit(sprintf('66 0F 3A 0B C0 %02X', $mode));    // roundsd xmm0, xmm0: down, up or towards zero
        $this->finishFloat($result, 0);
    }

    private function call(Call $step): void
    {
        if (isset(Runtime::RAW[$step->function])) {
            $this->raw($step);
            return;
        }
        $this->arguments($step->arguments);
        $this->assembler->jump('E8', self::name($step->function)); // call
        if ($step->result !== null) {
            $this->finish($step->result, self::RAX);
        }
    }

    /** The arguments may overwrite the register that the function is in, unless a call leaves that alone. */
    private function callValue(CallValue $step): void
    {
        if ($step->isWord) {
            // No parameter is in rcx, and there the function finds what it remembers.
            $this->move(self::RCX, $step->function);
            $this->arguments($step->arguments);
            $this->assembler->memory('FF', 2, self::RCX, 0, false); // call [rcx]
            if ($step->result !== null) {
                $this->finish($step->result, self::RAX);
            }
            return;
        }
        $register = $this->registers[$step->function] ?? self::RCX;
        if (!in_array($register, Registers::KEPT, true)) {
            $register = self::RCX;
            $this->move($register, $step->function);
        }
        $this->arguments($step->arguments);
        $this->assembler->registers('FF', 2, $register, false); // call register
        if ($step->result !== null) {
            $this->finish($step->result, self::RAX);
        }
    }

    /** Nothing on the way to the function changes rcx. */
    private function guardedValue(): void
    {
        $this->assembler->memory('8B', self::RDI, self::RCX, 0); // mov rdi, [rcx]
        $this->assembler->jump('E8', '@guarded');           // call
    }

    /** @param list<int> $arguments */
    private function arguments(array $arguments): void
    {
        $registers = Registers::PARAMETERS;
        foreach (array_slice($arguments, count($registers), null, true) as $index => $argument) {
            // Below the return address and the saved rbp.
            $this->assembler->memory('89', $this->inRegister($argument, self::RAX), Registers::RSP, -24 - 8 * $index);
        }
        $first = array_slice($arguments, 0, count($registers));
        $this->moveAll(array_combine(array_slice($registers, 0, count($first)), $first), self::RAX);
    }

    /** The operations only the runtime has. */
    private function raw(Call $step): void
    {
        $a = $this->assembler;
        $arguments = $step->arguments;
        if (isset(self::FIXED[$step->function])) {
            $spare = $step->function === '@syscall' ? self::RCX : self::RDX;
            $this->moveAll(array_combine(self::FIXED[$step->function], $arguments), $spare);
            match ($step->function) {
                '@fill' => $a->emit('F3 AA'),               // rep stosb
                '@syscall' => $a->emit('0F 05'),            // syscall
                '@guarded_value' => $this->guardedValue(),
                default => $a->jump('E8', $step->function), // call
            };
            if ($step->result !== null) {
                $this->finish($step->result, self::RAX);
            }
            return;
        }

        $withOffset = Runtime::WITH_OFFSET[$step->function] ?? null;
        $offset = $withOffset !== null && isset($arguments[$withOffset]) ? $this->constants[$arguments[$withOffset]] : 0;
        switch ($step->function) {
            case '@no_memory':
                $a->jump('E9', $this->stop("{$this->file}  There is not enough memory.\n")); // jmp
                break;
            case '@stop':
                $this->move(self::RCX, $arguments[1]);
                $this->move(self::RAX, $arguments[0]);
                $a->emit('48 8D 58 10');                    // lea rbx, [rax + 16]
                $a->emit('4C 8B 70 08');                    // mov r14, [rax + 8]
                $a->jump('E9', 'stop.with');                // jmp stop.with
                break;
            case '@leave':
                $a->jump('E8', 'flush');                    // call flush
                $a->jump('E9', 'fail');                     // jmp fail
                break;
            case '@load':
            case '@load_shared':
                $this->fromMemory($step, '8B', $offset);    // mov result, [address]
                break;
            case '@load_byte':
            case '@load_byte_shared':
                $this->fromMemory($step, '0F B6', $offset); // movzx result, byte [address]
                break;
            case '@store':
            case '@store_byte':
            case '@store_shared':
            case '@store_byte_shared':
                $address = $this->inRegister($arguments[0], self::RAX);
                $value = $this->inRegister($arguments[1], self::RCX);
                $a->memory(str_contains($step->function, 'byte') ? '88' : '89', $value, $address, $offset, !str_contains($step->function, 'byte')); // mov [address], value
                break;
            case '@item':
                $list = $this->inRegister($arguments[0], self::RAX);
                $register = $this->resultIn($step->result ?? throw new \LogicException());
                $a->item('8B', $register, $list, $this->inRegister($arguments[1], self::RCX)); // mov result, [list + index * 8 + 16]
                $this->finish($step->result, $register);
                break;
            case '@set_item':
                $list = $this->inRegister($arguments[0], self::RAX);
                $index = $this->inRegister($arguments[1], self::RCX);
                $a->item('89', $this->inRegister($arguments[2], self::RDX), $list, $index); // mov [list + index * 8 + 16], value
                break;
            case '@get':
            case '@set':
                $this->word($step);
                break;
            case '@scratch':
                $this->scratch($arguments[0]);
                if ($step->result !== null) {
                    $this->finish($step->result, self::RAX);
                }
                break;
            case '@and':
            case '@or':
            case '@xor':
                $res = $step->result ?? throw new \LogicException();
                $left = $arguments[0];
                $right = $arguments[1];
                $by = $this->constants[$right] ?? null;
                if ($by === null && isset($this->constants[$left])) {
                    [$left, $right] = [$right, $left];
                    $by = $this->constants[$right];
                }
                $register = $this->resultIn($res);
                if ($register === ($this->registers[$right] ?? null) && $register !== ($this->registers[$left] ?? null)) {
                    $register = self::RAX;
                }
                if ($by !== null && !self::fits($by)) {
                    $this->move(self::RCX, $right);
                    $by = null;
                    $rightReg = self::RCX;
                }
                $this->move($register, $left);
                if ($by !== null) {
                    $a->withNumber(['@and' => 4, '@or' => 1, '@xor' => 6][$step->function], $register, $by);
                } else {
                    $opcode = ['@and' => '23', '@or' => '0B', '@xor' => '33'][$step->function];
                    isset($rightReg) ? $a->registers($opcode, $register, $rightReg) : $this->with($opcode, $register, $right);
                }
                $this->finish($res, $register);
                break;
            case '@fold':
                $this->move(self::RCX, $arguments[1]);
                $this->move(self::RAX, $arguments[0]);
                $a->emit('48 F7 E1');                       // mul rcx
                $a->emit('48 31 D0');                       // xor rax, rdx
                $this->finish($step->result ?? throw new \LogicException(), self::RAX);
                break;
            case '@high':
                $this->move(self::RCX, $arguments[1]);
                $this->move(self::RAX, $arguments[0]);
                $a->emit('48 F7 E1');                       // mul rcx
                $this->finish($step->result ?? throw new \LogicException(), self::RDX);
                break;
            case '@divide':
                $this->move(self::RCX, $arguments[2]);
                $this->move(self::RDX, $arguments[0]);
                $this->move(self::RAX, $arguments[1]);
                $a->emit('48 F7 F1');                       // div rcx
                $this->finish($step->result ?? throw new \LogicException(), self::RAX);
                break;
            case '@swap_if':
                $this->move(self::RDX, $arguments[0]);
                $this->move(self::RAX, $arguments[1]);
                $this->move(self::RCX, $arguments[2]);
                $a->emit('F0 48 0F B1 0A');                 // lock cmpxchg [rdx], rcx
                $this->finish($step->result ?? throw new \LogicException(), self::RAX);
                break;
            case '@float_negate':
            case '@float_abs':
                $this->move(self::RAX, $arguments[0]);
                $a->emit($step->function === '@float_abs' ? '48 0F BA F0 3F' : '48 0F BA F8 3F'); // btr or btc rax, 63: the sign
                $this->finish($step->result ?? throw new \LogicException(), self::RAX);
                break;
            case '@float_of':
            case '@float_sqrt':
            case '@float_round':
            case '@float_floor':
            case '@float_ceil':
                $this->changeFloat($step);
                break;
            case '@shift_right':
                $res = $step->result ?? throw new \LogicException();
                $by = $this->constants[$arguments[1]] ?? null;
                if ($by !== null && $by >= 0 && $by < 64) {
                    $register = $this->resultIn($res);
                    $this->move($register, $arguments[0]);
                    if ($by > 0) {
                        $a->registers('C1', 5, $register);  // shr register, by
                        $a->emit(sprintf('%02X', $by));
                    }
                    $this->finish($res, $register);
                    break;
                }
                $this->move(self::RCX, $arguments[1]);
                $this->move(self::RAX, $arguments[0]);
                $a->emit('48 D3 E8');                       // shr rax, cl
                $this->finish($res, self::RAX);
                break;
            case '@signal_end':
                $a->jump('48 8D 05', 'signal.end');         // lea rax, signal.end
                $this->finish($step->result ?? throw new \LogicException(), self::RAX);
                break;
            case '@log2':
                $res = $step->result ?? throw new \LogicException();
                $register = $this->resultIn($res);
                if (isset($this->constants[$arguments[0]])) {
                    $a->registers('0F BD', $register, $this->inRegister($arguments[0], self::RAX));
                } else {
                    $this->with('0F BD', $register, $arguments[0]); // bsr register, value
                }
                $this->finish($res, $register);
                break;
            case '@double':
                $res = $step->result ?? throw new \LogicException();
                $by = $this->constants[$arguments[1]] ?? null;
                if ($by !== null && $by >= 0 && $by < 64) {
                    $register = $this->resultIn($res);
                    $this->move($register, $arguments[0]);
                    if ($by > 0) {
                        $a->registers('C1', 4, $register);  // shl register, by
                        $a->emit(sprintf('%02X', $by));
                    }
                    $this->finish($res, $register);
                    break;
                }
                $this->move(self::RCX, $arguments[1]);
                $this->move(self::RAX, $arguments[0]);
                $a->emit('48 D3 E0');                       // shl rax, cl
                $this->finish($res, self::RAX);
                break;
            default:
                throw new \LogicException("No code for {$step->function}.");
        }
    }

    private function fromMemory(Call $step, string $opcode, int $offset): void
    {
        $address = $this->inRegister($step->arguments[0], self::RAX);
        $register = $this->resultIn($step->result ?? throw new \LogicException());
        $this->assembler->memory($opcode, $register, $address, $offset);
        $this->finish($step->result, $register);
    }

    /** One of the words that the runtime keeps. Its number is mostly known. */
    private function word(Call $step): void
    {
        $a = $this->assembler;
        $isGet = $step->function === '@get';
        $register = $isGet ? $this->resultIn($step->result ?? throw new \LogicException()) : $this->inRegister($step->arguments[1], self::RCX);
        $opcode = $isGet ? '8B' : '89';                     // mov register, [word] or mov [word], register
        $number = $this->constants[$step->arguments[0]] ?? null;
        if ($number !== null) {
            $a->absolute($opcode, $register, Layout::WORDS + 8 * $number);
        } else {
            $a->word($opcode, $register, $this->inRegister($step->arguments[0], self::RAX), Layout::WORDS);
        }
        if ($isGet) {
            $this->finish($step->result ?? throw new \LogicException(), $register);
        }
    }

    /** Moves the end of scratch memory up by $size bytes, and leaves in rax where it was. */
    private function scratch(int $size): void
    {
        $a = $this->assembler;
        $number = $this->constants[$size] ?? null;
        if ($number === null) {
            $a->memory('8D', self::RDX, $this->inRegister($size, self::RDX), 7); // lea rdx, [size + 7]
            $a->emit('48 83 E2 F8');                        // and rdx, -8
        }
        $this->scratchEnd($number === null ? null : intdiv($number + 7, 8) * 8);
    }

    /** @param ?int $size A multiple of 8; null when it is in rdx. */
    private function scratchEnd(?int $size): void
    {
        $a = $this->assembler;
        $a->absolute('8B', self::RAX, Layout::SCRATCH_END); // mov rax, [end]
        if ($size === null) {
            $a->emit('48 01 C2');                           // add rdx, rax
        } else {
            $a->memory('8D', self::RDX, self::RAX, $size);  // lea rdx, [rax + size]
        }
        $a->absolute('3B', self::RDX, Layout::SCRATCH_LIMIT); // cmp rdx, [limit]
        $a->jump('0F 87', $this->stop("{$this->file}  There is not enough memory.\n")); // ja
        $a->absolute('89', self::RDX, Layout::SCRATCH_END); // mov [end], rdx
    }

    private function mark(Mark $step): void
    {
        $register = $this->resultIn($step->result);
        $this->assembler->absolute('8B', $register, Layout::SCRATCH_END); // mov result, [end]
        $this->finish($step->result, $register);
    }

    /** Mostly that is only setting the end back. When much was used, or when checking, the runtime does it. */
    private function release(Release $step): void
    {
        $a = $this->assembler;
        $site = $this->sites++;
        $this->move(self::RCX, $step->mark);
        $a->absolute('8B', self::RAX, Layout::SCRATCH_END); // mov rax, [end]
        $a->emit('48 29 C8');                               // sub rax, rcx
        $a->emit('48 3D');                                  // cmp rax, limit
        $a->int32($this->checking ? 0 : Layout::QUICK_RELEASE);
        $a->jump('0F 87', "release{$site}");                // ja
        $a->absolute('89', self::RCX, Layout::SCRATCH_END); // mov [end], rcx
        $a->label("released{$site}");
        $this->slowReleases[] = $site;
    }

    private function staticText(StaticText $step): void
    {
        $this->staticData($step->result, pack('PP', 0, strlen($step->text)) . $step->text);
    }

    private function staticData(int $result, string $data): void
    {
        $register = $this->resultIn($result);
        // lea register, data
        $this->assembler->text(sprintf('%02X 8D %02X', $register > 7 ? 0x4C : 0x48, (($register & 7) << 3) + 5), $data);
        $this->finish($result, $register);
    }

    private function functionAddress(FunctionAddress $step): void
    {
        if ($step->isWord) {
            $this->assembler->addressOf('48 8D 05', self::name($step->function)); // lea rax, a word with its address
        } else {
            $this->assembler->jump('48 8D 05', self::name($step->function)); // lea rax, function
        }
        $this->finish($step->result, self::RAX);
    }

    private function build(Build $step): void
    {
        $header = $step->isList ? 16 : 0;
        $this->scratchEnd($header + 8 * max($step->isList ? 0 : 1, count($step->values)));
        if ($step->isList) {
            $this->storeNumber(self::RAX, 0, 0);
            $this->storeNumber(self::RAX, 8, count($step->values));
        }
        foreach ($step->values as $index => $value) {
            $this->storeValue(self::RAX, $header + 8 * $index, $value);
        }
        $this->finish($step->result, self::RAX);
    }

    private function buildOwned(BuildOwned $step): void
    {
        $header = $step->isList ? 16 : 0;
        $this->number(self::RDI, $header + 8 * max($step->isList ? 0 : 1, count($step->values)));
        $this->assembler->jump('E8', self::name($step->isList ? '@own_growing' : '@own')); // call
        if ($step->isList) {
            $this->storeNumber(self::RAX, 8, count($step->values));
        }
        foreach ($step->values as $index => $value) {
            $this->storeValue(self::RAX, $header + 8 * $index, $value);
        }
        $this->finish($step->result, self::RAX);
    }

    /** Uses rcx when it has to. */
    private function storeValue(int $address, int $offset, int $value): void
    {
        if (isset($this->floats[$value])) {
            $this->assembler->memory('F2 0F 11', $this->floats[$value], $address, $offset, false); // movsd [address + offset], xmm
            return;
        }
        $number = $this->constants[$value] ?? null;
        if (self::fits($number)) {
            $this->storeNumber($address, $offset, $number);
        } else {
            $this->assembler->memory('89', $this->inRegister($value, self::RCX), $address, $offset); // mov [address + offset], value
        }
    }

    private function storeNumber(int $address, int $offset, int $number): void
    {
        $this->assembler->memory('C7', 0, $address, $offset); // mov qword [address + offset], number
        $this->assembler->int32($number);
    }

    private function load(Load $step): void
    {
        $address = $this->inRegister($step->address, self::RAX);
        if (isset($this->floats[$step->result])) {
            $this->assembler->memory('F2 0F 10', $this->floats[$step->result], $address, $step->offset, false); // movsd xmm, [address + offset]
            return;
        }
        $register = $this->resultIn($step->result);
        $this->assembler->memory('8B', $register, $address, $step->offset); // mov result, [address + offset]
        $this->finish($step->result, $register);
    }

    private function loadItem(LoadItem $step): void
    {
        $list = $this->inRegister($step->list, self::RAX);
        $index = $this->inRegister($step->index, self::RCX);
        if ($step->position !== null) {
            $this->checkIndex($list, $index, $step->position);
        }
        if (isset($this->floats[$step->result])) {
            $this->assembler->item('F2 0F 10', $this->floats[$step->result], $list, $index, false); // movsd xmm, [list + index * 8 + 16]
            return;
        }
        $register = $this->resultIn($step->result);
        $this->assembler->item('8B', $register, $list, $index); // mov result, [list + index * 8 + 16]
        $this->finish($step->result, $register);
    }

    /** One comparison is enough: read unsigned, an index below 0 is a very large one. */
    private function checkIndex(int $list, int $index, Position $position): void
    {
        $this->assembler->memory('3B', $index, $list, 8);   // cmp index, [list + 8]
        if ($position->isLibrary && $position->file !== null) {
            $this->stopIf('0F 83', $position, 'There is no such place in this list.'); // jae
            return;
        }
        $label = 'placeStop' . count($this->placeStops);
        $this->placeStops[] = [$label, $list, $index, $this->placeOf($position)];
        $this->assembler->jump('0F 83', $label);            // jae
    }

    private function store(Store $step): void
    {
        $this->storeValue($this->inRegister($step->address, self::RAX), $step->offset, $step->value);
    }

    private function address(AddressOf $step): void
    {
        $a = $this->assembler;
        if ($step->path === []) {
            $register = $this->resultIn($step->result);
            $a->memory('8D', $register, self::RBP, $this->at($step->variable)); // lea result, [variable]
            $this->finish($step->result, $register);
            return;
        }
        foreach ($step->path as $index => $part) {
            if ($index === 0) {
                $this->move(self::RAX, $step->variable);
            } else {
                $a->memory('8B', self::RAX, self::RAX, 0);  // mov rax, [rax]
            }
            if (is_int($part)) {
                if ($part !== 0) {
                    $a->withNumber(0, self::RAX, 8 * $part); // add rax, place of the field
                }
                continue;
            }
            $item = $this->inRegister($part[0], self::RCX);
            $this->checkIndex(self::RAX, $item, $part[1]);
            $a->item('8D', self::RAX, self::RAX, $item);    // lea rax, [rax + index * 8 + 16]
        }
        $this->finish($step->result, self::RAX);
    }

    private function print(PrintValue $step): void
    {
        $a = $this->assembler;
        if ($step->type === Type::int()) {
            $this->move(self::RAX, $step->value);
            $a->jump('E8', 'print');                        // call print
            return;
        }
        if ($step->type === Type::string()) {
            $this->move(self::RSI, $step->value);
            $a->emit('48 8B 56 08');                        // mov rdx, [rsi + 8]
            $a->emit('48 83 C6 10');                        // add rsi, 16
            $a->jump('E8', 'print.text');                   // call print.text
            return;
        }
        $site = $this->sites++;
        $this->move(self::RAX, $step->value);
        $a->text('48 8D 35', 'true');                       // lea rsi, text
        $a->emit('BA 04 00 00 00');                         // mov edx, 4
        $a->emit('48 85 C0');                               // test rax, rax
        $a->jump('0F 85', "true{$site}");                   // jnz
        $a->text('48 8D 35', 'false');                      // lea rsi, text
        $a->emit('BA 05 00 00 00');                         // mov edx, 5
        $a->label("true{$site}");
        $a->jump('E8', 'print.text');                       // call print.text
    }

    // Mistakes in the program

    private function stopIf(string $jump, Position $position, string $message): void
    {
        if ($position->isLibrary && $position->file !== null) {
            $label = 'libraryStop' . count($this->libraryStops);
            $this->libraryStops[] = [$label, $this->placeOf($position), $message];
            $this->assembler->jump($jump, $label);
            return;
        }
        $this->assembler->jump($jump, $this->stop("{$this->placeOf($position)}{$message}\n"));
    }

    private function placeOf(Position $position): string
    {
        if ($position->file !== null && $position->isLibrary) {
            return "{$position->file}:{$position->line}  ";
        }
        $file = $position->file ?? $this->file;

        return $this->inRuntime() ? "runtime.pep:{$position->line}  " : "{$file}:{$position->line}:{$position->column}  ";
    }

    /** The label of code that prints this and ends the program. */
    private function stop(string $text): string
    {
        $label = 'stop' . count($this->stops);
        $this->stops[] = [$label, $text];

        return $label;
    }

    /** With the place that was asked for and the length of the list. Nothing of it runs before there is a mistake. */
    private function stopAtPlaces(bool $hides): void
    {
        $a = $this->assembler;
        foreach ($this->placeStops as [$label, $list, $index, $place]) {
            $a->label($label);
            $a->emit(($index > 7 ? '41 ' : '') . dechex(0x50 + ($index & 7))); // push index
            $a->memory('FF', 6, $list, 8);                  // push [list + 8]
            $a->text('48 8D 1D', $place);                   // lea rbx, where in the source
            $a->emit('41 BE');                              // mov r14d, its length
            $a->int32(strlen($place));
            $a->jump('E9', 'stop.place');                   // jmp stop.place
        }
        if ($this->placeStops !== []) {
            Routines::stopPlace($a, $hides);
        }
    }

    /** The line that called the library is what the programmer can change. Only without one it says where in the library. */
    private function stopInLibrary(): void
    {
        $a = $this->assembler;
        foreach ($this->libraryStops as [$label, $place, $message]) {
            $a->label($label);
            $a->text('48 8D 0D', pack('PP', 0, strlen($message)) . $message); // lea rcx, message
            $a->text('48 8D 1D', $place);                   // lea rbx, place
            $a->emit('41 BE');                              // mov r14d, its length
            $a->int32(strlen($place));
            $a->jump('E9', 'stop.library');                 // jmp stop.library
        }
        if ($this->libraryStops === []) {
            return;
        }
        $a->label('stop.library');
        $a->absolute('8B', self::RAX, Layout::CALLER);      // mov rax, [caller]
        $a->emit('48 85 C0');                               // test rax, rax
        $a->jump('0F 84', 'stop.with');                     // jz stop.with
        $a->emit('48 8D 58 10');                            // lea rbx, [rax + 16]
        $a->emit('4C 8B 70 08');                            // mov r14, [rax + 8]
        $a->jump('E9', 'stop.with');                        // jmp stop.with
    }

    private function slowRelease(): void
    {
        $a = $this->assembler;
        foreach ($this->slowReleases as $site) {
            $a->label("release{$site}");
            $a->jump('E8', 'release');                      // call release
            $a->jump('E9', "released{$site}");              // jmp
        }
        // The code around it counts on all registers but rax, rcx and rdx.
        $a->label('release');
        $a->emit('56 57 41 50 41 51 41 52 41 53');          // push rsi, rdi, r8, r9, r10, r11
        $a->emit('48 89 CF');                               // mov rdi, rcx
        $a->jump('E8', self::name('@release'));             // call @release
        $a->emit('41 5B 41 5A 41 59 41 58 5F 5E');          // pop them
        $a->emit('C3');                                     // ret
    }
}
