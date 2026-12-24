<?php

declare(strict_types=1);

namespace Ceb\X86;

use Ceb\Comparison;
use Ceb\Ir\AddressOf;
use Ceb\Ir\Block;
use Ceb\Ir\Branch;
use Ceb\Ir\BranchCompare;
use Ceb\Ir\Build;
use Ceb\Ir\BuildOwned;
use Ceb\Ir\Calculate;
use Ceb\Ir\Call;
use Ceb\Ir\Compare;
use Ceb\Ir\Constant;
use Ceb\Ir\Copy;
use Ceb\Ir\Duplicate;
use Ceb\Ir\Ending;
use Ceb\Ir\Jump;
use Ceb\Ir\Load;
use Ceb\Ir\LoadItem;
use Ceb\Ir\Mark;
use Ceb\Ir\PrintValue;
use Ceb\Ir\Release;
use Ceb\Ir\ReturnValue;
use Ceb\Ir\Routine;
use Ceb\Ir\StaticText;
use Ceb\Ir\Step;
use Ceb\Ir\Store;
use Ceb\Operator;
use Ceb\Position;
use Ceb\Runtime;
use Ceb\Type;

/**
 * IR to x86-64 machine code. Every value has its own place on the stack.
 *
 * For the whole program r13 holds the address of the output buffer, r12 the
 * bytes in it, and r15 how far down the stack may go.
 */
final class Generator
{
    private const int BUFFER = 4096;

    /** Room after the buffer in which a number is written, last digit first. */
    private const int DIGITS = 32;

    /** Ceb brings its own stack, so that how deep calls can go does not depend on the shell. */
    private const int STACK = 64 * 1024 * 1024;

    /** The part of the stack that only arguments and the runtime use. */
    private const int STACK_RESERVE = 64 * 1024;

    /** The words that the runtime keeps with @get and @set. */
    private const int WORDS = self::BUFFER + self::DIGITS;
    private const int WORDS_SIZE = 512;

    public const int MEMORY = self::WORDS + self::WORDS_SIZE + self::STACK;

    /** Raw operations that are a few instructions too long to repeat at each use. */
    private const array COPYING = ['@copy', '@equal', '@find_byte'];

    private Assembler $assembler;
    private int $sites = 0;
    private Routine $routine;

    /** @var array<int, int> The values of this routine that are always the same number. */
    private array $constants = [];

    /** @var list<array{string, string}> */
    private array $stops = [];

    public function __construct(
        private readonly string $file,
        private readonly ?string $place = null,
    ) {}

    /** @param list<Routine> $routines The script first. */
    public function generate(array $routines, int $memoryAddress): Assembler
    {
        $stack = $memoryAddress + self::WORDS + self::WORDS_SIZE;
        $names = array_column($routines, 'name');
        $this->assembler = new Assembler();
        if ($this->place !== null) {
            $this->remove($this->place);
        }
        $this->assembler->emit('49 BD');                    // mov r13, buffer
        $this->assembler->int64($memoryAddress);
        $this->assembler->emit('49 BF');                    // mov r15, stack limit
        $this->assembler->int64($stack + self::STACK_RESERVE);
        $this->assembler->emit('48 BC');                    // mov rsp, top of the stack
        $this->assembler->int64($stack + self::STACK);
        $this->assembler->emit('45 31 E4');                 // xor r12d, r12d
        if (in_array('@start', $names, true)) {
            $this->assembler->jump('E8', self::name('@start'));
        }
        $this->assembler->jump('E8', self::name($routines[0]->name)); // call the script
        $this->assembler->jump('E8', 'flush');              // call flush
        if (in_array('@report', $names, true)) {
            $this->assembler->jump('E8', self::name('@report'));
        }
        $this->assembler->emit('31 FF');                    // xor edi, edi
        $this->exit();

        foreach ($routines as $routine) {
            $this->routine($routine);
        }
        $this->stops();
        $this->printInteger();
        $this->append();
        $this->printText();
        if (in_array('@start', $names, true)) {
            $this->copying();
        }
        $this->flush();
        $this->write();

        return $this->assembler;
    }

    /** The program is in memory by now, and does not need its file. */
    private function remove(string $file): void
    {
        foreach (['B8 57 00 00 00' => $file, 'B8 54 00 00 00' => dirname($file)] as $call => $path) {
            $this->assembler->text('48 8D 3D', "{$path}\0"); // lea rdi, path
            $this->assembler->emit($call);                  // mov eax, 87 (unlink) or 84 (rmdir)
            $this->assembler->emit('0F 05');                // syscall
        }
    }

    private static function name(string $function): string
    {
        return "fn {$function}";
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

    private function blockName(Block $block): string
    {
        return "{$this->routine->name} {$block->number}";
    }

    private function routine(Routine $routine): void
    {
        $this->routine = $routine;
        $this->constants = self::constants($routine);
        $size = intdiv($routine->size + 1, 2) * 16;
        if ($size > self::STACK / 2) {
            throw new \RuntimeException('This program is too large for this version of Ceb.');
        }
        $this->assembler->label(self::name($routine->name));
        $this->assembler->emit('55');                       // push rbp
        $this->assembler->emit('48 89 E5');                 // mov rbp, rsp
        $this->assembler->emit('48 81 EC');                 // sub rsp, size
        $this->assembler->int32($size);
        if (!$this->inRuntime()) {
            // The runtime never goes deep, and has the reserve.
            $this->assembler->emit('4C 39 FC');             // cmp rsp, r15
            $this->stopIf('0F 82', $routine->position, 'Too many calls inside each other.'); // jb
        }

        foreach ($routine->blocks as $index => $block) {
            $this->assembler->label($this->blockName($block));
            $ending = $block->ending ?? throw new \LogicException("Block {$block->number} has no ending.");
            foreach ($block->steps as $step) {
                $this->step($step);
            }
            $this->ending($ending, $routine->blocks[$index + 1] ?? null);
        }
    }

    private function inRuntime(): bool
    {
        return str_starts_with($this->routine->name, '@');
    }

    private function step(Step $step): void
    {
        match (true) {
            $step instanceof Constant => $this->constant($step),
            $step instanceof Copy => $this->copy($step),
            $step instanceof Calculate => $this->calculate($step),
            $step instanceof Compare => $this->compare($step),
            $step instanceof Call => $this->call($step),
            $step instanceof PrintValue => $this->print($step),
            $step instanceof StaticText => $this->staticText($step),
            $step instanceof Build => $this->build($step, '@scratch'),
            $step instanceof BuildOwned => $this->build($step, $step->isList ? '@own_growing' : '@own'),
            $step instanceof Load => $this->loadWord($step),
            $step instanceof LoadItem => $this->loadItem($step),
            $step instanceof Store => $this->storeWord($step),
            $step instanceof AddressOf => $this->address($step),
            $step instanceof Duplicate => $this->call(new Call($step->value, Runtime::copy($step->type), [$step->value])),
            $step instanceof Release => $this->call(new Call(null, '@release', [$step->mark])),
            $step instanceof Mark => $this->raw(new Call($step->result, '@get', []), 0),
            default => throw new \LogicException('No code for ' . $step::class),
        };
    }

    private function ending(Ending $ending, ?Block $next): void
    {
        if ($ending instanceof ReturnValue) {
            if ($ending->value !== null) {
                $this->load('48 8B 85', $ending->value);    // mov rax, value
            }
            $this->assembler->emit('C9');                   // leave
            $this->assembler->emit('C3');                   // ret
            return;
        }
        if ($ending instanceof BranchCompare) {
            $this->load('48 8B 85', $ending->left);         // mov rax, left
            $this->load('48 3B 85', $ending->right);        // cmp rax, right
            $jump = sprintf('0F 8%X', self::condition($ending->comparison)); // jump if so
            $this->assembler->jump($jump, $this->blockName($ending->then));
            $ending = new Jump($ending->else);
        } elseif ($ending instanceof Branch) {
            $this->load('48 83 BD', $ending->condition);    // cmp [condition], 0
            $this->assembler->emit('00');
            $this->assembler->jump('0F 85', $this->blockName($ending->then)); // jne
            $ending = new Jump($ending->else);
        }
        if (!$ending instanceof Jump) {
            throw new \LogicException('No code for ' . $ending::class);
        }
        if ($ending->target !== $next) {
            $this->assembler->jump('E9', $this->blockName($ending->target)); // jmp
        }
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

    private function compare(Compare $step): void
    {
        $this->load('48 8B 85', $step->left);               // mov rax, left
        $this->load('48 3B 85', $step->right);              // cmp rax, right
        $this->assembler->emit(sprintf('0F 9%X C0', self::condition($step->comparison))); // set al if so
        $this->assembler->emit('0F B6 C0');                 // movzx eax, al
        $this->store($step->result);
    }

    private function copy(Copy $step): void
    {
        $this->load('48 8B 85', $step->value);              // mov rax, value
        $this->store($step->result);
    }

    /**
     * Arguments go straight to where the called function keeps its first
     * values: below the return address and the saved rbp.
     */
    private function call(Call $step): void
    {
        if (isset(Runtime::RAW[$step->function])) {
            $this->raw($step);
            return;
        }
        foreach ($step->arguments as $index => $argument) {
            $this->load('48 8B 85', $argument);             // mov rax, argument
            $this->assembler->emit('48 89 84 24');          // mov [rsp - place], rax
            $this->assembler->int32(-24 - 8 * $index);
        }
        $this->assembler->jump('E8', self::name($step->function)); // call
        if ($step->result !== null) {
            $this->store($step->result);
        }
    }

    /** The operations only the runtime has. */
    private function raw(Call $step, ?int $word = null): void
    {
        $a = $this->assembler;
        if ($word !== null) {
            $a->emit('49 8B 85');                           // mov rax, [r13 + word]
            $a->int32(self::WORDS + 8 * $word);
            $this->store($step->result ?? throw new \LogicException());
            return;
        }
        // Into the registers where the instruction, or Linux, wants each one.
        $registers = match ($step->function) {
            '@copy', '@equal' => ['48 8B BD', '48 8B B5', '48 8B 8D'],                   // rdi, rsi, rcx
            '@fill', '@find_byte' => ['48 8B BD', '48 8B 85', '48 8B 8D'],                             // rdi, rax, rcx
            '@syscall' => ['48 8B 85', '48 8B BD', '48 8B B5', '48 8B 95', '4C 8B 95', '4C 8B 85', '4C 8B 8D'], // rax, rdi, rsi, rdx, r10, r8, r9
            default => ['48 8B 85', '48 8B 8D'],                                         // rax, rcx
        };
        foreach ($step->arguments as $index => $argument) {
            $this->load($registers[$index], $argument);
        }
        if ($step->function === '@no_memory') {
            $this->stopNoMemory();
            return;
        }
        if (in_array($step->function, self::COPYING, true)) {
            $a->jump('E8', $step->function);                // call
            if ($step->result !== null) {
                $this->store($step->result);
            }
            return;
        }
        $a->emit(match ($step->function) {
            '@load_byte' => '0F B6 00',                     // movzx eax, byte [rax]
            '@log2' => '48 0F BD C0',                       // bsr rax, rax
            '@double' => '48 D3 E0',                        // shl rax, cl
            '@load' => '48 8B 00',                          // mov rax, [rax]
            '@store' => '48 89 08',                         // mov [rax], rcx
            '@store_byte' => '88 08',                       // mov [rax], cl
            '@fill' => 'F3 AA',                             // rep stosb
            '@syscall' => '0F 05',                          // syscall
            '@get' => '49 8B 84 C5',                        // mov rax, [r13 + rax * 8 + words]
            '@set' => '49 89 8C C5',                        // mov [r13 + rax * 8 + words], rcx
        });
        if ($step->function === '@get' || $step->function === '@set') {
            $a->int32(self::WORDS);
        }
        if ($step->result !== null) {
            $this->store($step->result);
        }
    }

    private function stopNoMemory(): void
    {
        $label = 'stop' . count($this->stops);
        $this->stops[] = [$label, "{$this->file}  There is not enough memory.\n"];
        $this->assembler->jump('E9', $label);               // jmp
    }

    private function staticText(StaticText $step): void
    {
        $this->assembler->text('48 8D 05', pack('PP', 0, strlen($step->text)) . $step->text); // lea rax, text
        $this->store($step->result);
    }

    private function build(Build|BuildOwned $step, string $memory): void
    {
        $a = $this->assembler;
        $header = $step->isList ? 16 : 0;
        $a->emit('48 B8');                                  // mov rax, size
        $a->int64($header + 8 * max($step->isList ? 0 : 1, count($step->values)));
        $a->emit('48 89 84 24');                            // mov [rsp - 24], rax: the argument
        $a->int32(-24);
        $a->jump('E8', self::name($memory));                // call
        if ($step->isList) {
            if ($step instanceof Build) {
                $a->emit('48 C7 00 00 00 00 00');           // mov qword [rax], 0
            }
            $a->emit('48 C7 40 08');                        // mov qword [rax + 8], length
            $a->int32(count($step->values));
        }
        foreach ($step->values as $index => $value) {
            $this->load('48 8B 8D', $value);                // mov rcx, value
            $a->emit('48 89 88');                           // mov [rax + place], rcx
            $a->int32($header + 8 * $index);
        }
        $this->store($step->result);
    }

    private function loadWord(Load $step): void
    {
        $this->load('48 8B 85', $step->address);            // mov rax, address
        $this->assembler->emit('48 8B 80');                 // mov rax, [rax + offset]
        $this->assembler->int32($step->offset);
        $this->store($step->result);
    }

    private function loadItem(LoadItem $step): void
    {
        $this->load('48 8B 85', $step->list);               // mov rax, list
        $this->load('48 8B 8D', $step->index);              // mov rcx, index
        if ($step->position !== null) {
            $this->checkIndex($step->position);
        }
        $this->assembler->emit('48 8B 44 C8 10');           // mov rax, [rax + rcx * 8 + 16]
        $this->store($step->result);
    }

    /** One comparison is enough: read unsigned, an index below 0 is a very large one. */
    private function checkIndex(Position $position): void
    {
        $this->assembler->emit('48 3B 48 08');              // cmp rcx, [rax + 8]
        $this->stopIf('0F 83', $position, 'There is no such place in this list.'); // jae
    }

    private function storeWord(Store $step): void
    {
        $this->load('48 8B 85', $step->address);            // mov rax, address
        $this->load('48 8B 8D', $step->value);              // mov rcx, value
        $this->assembler->emit('48 89 08');                 // mov [rax], rcx
    }

    private function address(AddressOf $step): void
    {
        $this->load('48 8D 85', $step->variable);           // lea rax, [variable]
        foreach ($step->path as $part) {
            $this->assembler->emit('48 8B 00');             // mov rax, [rax]
            if (is_int($part)) {
                $this->assembler->emit('48 05');            // add rax, place of the field
                $this->assembler->int32(8 * $part);
                continue;
            }
            $this->load('48 8B 8D', $part[0]);              // mov rcx, index
            $this->checkIndex($part[1]);
            $this->assembler->emit('48 8D 44 C8 10');       // lea rax, [rax + rcx * 8 + 16]
        }
        $this->store($step->result);
    }

    private function constant(Constant $step): void
    {
        $this->assembler->emit('48 B8');                    // mov rax, value
        $this->assembler->int64($step->value);
        $this->store($step->result);
    }

    private function calculate(Calculate $step): void
    {
        $by = $this->constants[$step->right] ?? 0;
        if (($step->operator === Operator::Divide || $step->operator === Operator::Remainder) && $by >= 2 && $by <= 0x7FFFFFFF) {
            $this->divideByConstant($step, $by);
            return;
        }
        $this->load('48 8B 85', $step->left);               // mov rax, left
        $this->load('48 8B 8D', $step->right);              // mov rcx, right
        if ($step->operator === Operator::Divide || $step->operator === Operator::Remainder) {
            $this->divide($step);
        } else {
            $this->assembler->emit(match ($step->operator) {
                Operator::Add => '48 01 C8',                // add rax, rcx
                Operator::Subtract => '48 29 C8',           // sub rax, rcx
                Operator::Multiply => '48 0F AF C1',        // imul rax, rcx
            });
            $this->stopIf('0F 80', $step->position, 'This result does not fit in an int.'); // jo
        }
        $this->store($step->result);
    }

    /**
     * Multiplies by 2^k / $by instead, which is several times faster than dividing.
     * Granlund and Montgomery, "Division by invariant integers using
     * multiplication", figure 5.2.
     */
    private function divideByConstant(Calculate $step, int $by): void
    {
        $a = $this->assembler;
        $bits = strlen(decbin($by - 1));
        $this->load('48 8B 8D', $step->left);               // mov rcx, left
        $a->emit('48 B8');                                  // mov rax, multiplier - 2^64
        $a->int64(self::multiplier($by, 63 + $bits));
        $a->emit('48 F7 E9');                               // imul rcx: the upper half goes to rdx
        $a->emit('48 01 CA');                               // add rdx, rcx
        $a->emit(sprintf('48 C1 FA %02X', $bits - 1));      // sar rdx, bits - 1
        $a->emit('48 89 C8');                               // mov rax, rcx
        $a->emit('48 C1 E8 3F');                            // shr rax, 63: 1 if negative, to round towards zero
        $a->emit('48 01 D0');                               // add rax, rdx
        if ($step->operator === Operator::Remainder) {
            $a->emit('48 69 C0');                           // imul rax, rax, by
            $a->int32($by);
            $a->emit('48 29 C1');                           // sub rcx, rax
            $a->emit('48 89 C8');                           // mov rax, rcx
        }
        $this->store($step->result);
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
        $site = $this->sites++;
        $this->assembler->emit('48 85 C9');                 // test rcx, rcx
        $this->stopIf('0F 84', $step->position, 'Division by zero.'); // jz
        $this->assembler->emit('48 83 F9 FF');              // cmp rcx, -1
        $this->assembler->jump('0F 85', "divide{$site}");   // jne
        if ($step->operator === Operator::Divide) {
            $this->assembler->emit('48 F7 D8');             // neg rax
            $this->stopIf('0F 80', $step->position, 'This result does not fit in an int.'); // jo
        } else {
            $this->assembler->emit('31 C0');                // xor eax, eax
        }
        $this->assembler->jump('E9', "divided{$site}");     // jmp
        $this->assembler->label("divide{$site}");
        $this->assembler->emit('48 99');                    // cqo
        $this->assembler->emit('48 F7 F9');                 // idiv rcx
        if ($step->operator === Operator::Remainder) {
            $this->assembler->emit('48 89 D0');             // mov rax, rdx
        }
        $this->assembler->label("divided{$site}");
    }

    private function print(PrintValue $step): void
    {
        if ($step->type === Type::int()) {
            $this->load('48 8B 85', $step->value);          // mov rax, value
            $this->assembler->jump('E8', 'print');          // call print
            return;
        }
        if ($step->type === Type::string()) {
            $this->load('48 8B B5', $step->value);          // mov rsi, value
            $this->assembler->emit('48 8B 56 08');          // mov rdx, [rsi + 8]
            $this->assembler->emit('48 83 C6 10');          // add rsi, 16
            $this->assembler->jump('E8', 'print.text');     // call print.text
            return;
        }
        $site = $this->sites++;
        $this->load('48 83 BD', $step->value);              // cmp [value], 0
        $this->assembler->emit('00');
        $this->assembler->text('48 8D 35', "true\n");       // lea rsi, text
        $this->assembler->emit('B9 05 00 00 00');           // mov ecx, 5
        $this->assembler->jump('0F 85', "true{$site}");     // jne
        $this->assembler->text('48 8D 35', "false\n");      // lea rsi, text
        $this->assembler->emit('B9 06 00 00 00');           // mov ecx, 6
        $this->assembler->label("true{$site}");
        $this->assembler->jump('E8', 'append');             // call append
    }

    private function load(string $hex, int $value): void
    {
        $this->assembler->emit($hex);
        $this->assembler->int32(-8 * ($this->routine->places[$value] + 1));
    }

    private function store(int $value): void
    {
        $this->load('48 89 85', $value);                    // mov [value], rax
    }

    private function stopIf(string $jump, Position $position, string $message): void
    {
        $label = 'stop' . count($this->stops);
        $place = $this->inRuntime() ? "runtime.ceb:{$position->line}" : "{$this->file}:{$position->line}:{$position->column}";
        $this->stops[] = [$label, "{$place}  {$message}\n"];
        $this->assembler->jump($jump, $label);
    }

    /** What was printed before the mistake comes out first. */
    private function stops(): void
    {
        foreach ($this->stops as [$label, $text]) {
            $this->assembler->label($label);
            $this->assembler->text('48 8D 1D', $text);      // lea rbx, text
            $this->assembler->emit('41 BE');                // mov r14d, length
            $this->assembler->int32(strlen($text));
            $this->assembler->jump('E9', 'stop');           // jmp stop
        }
        if ($this->stops === []) {
            return;
        }
        $this->assembler->label('stop');
        $this->assembler->jump('E8', 'flush');              // call flush
        $this->assembler->emit('48 89 DE');                 // mov rsi, rbx
        $this->assembler->emit('4C 89 F2');                 // mov rdx, r14
        $this->assembler->emit('BF 02 00 00 00');           // mov edi, 2
        $this->assembler->jump('E8', 'write');              // call write
        $this->assembler->emit('BF 01 00 00 00');           // mov edi, 1
        $this->exit();
    }

    /** Adds rax and a new line to the buffer. */
    private function printInteger(): void
    {
        $a = $this->assembler;
        $a->label('print');
        $a->emit('49 89 C0');                               // mov r8, rax
        $a->emit('48 85 C0');                               // test rax, rax
        $a->jump('0F 89', 'print.positive');                // jns
        $a->emit('48 F7 D8');                               // neg rax: right for the smallest int too, read unsigned
        $a->label('print.positive');
        $a->emit('49 8D B5');                               // lea rsi, [r13 + end]
        $a->int32(self::BUFFER + self::DIGITS);
        $a->emit('48 FF CE');                               // dec rsi
        $a->emit('C6 06 0A');                               // mov byte [rsi], newline
        $a->emit('B9 0A 00 00 00');                         // mov ecx, 10
        $a->label('print.digit');
        $a->emit('31 D2');                                  // xor edx, edx
        $a->emit('48 F7 F1');                               // div rcx
        $a->emit('80 C2 30');                               // add dl, '0'
        $a->emit('48 FF CE');                               // dec rsi
        $a->emit('88 16');                                  // mov [rsi], dl
        $a->emit('48 85 C0');                               // test rax, rax
        $a->jump('0F 85', 'print.digit');                   // jnz
        $a->emit('4D 85 C0');                               // test r8, r8
        $a->jump('0F 89', 'print.copy');                    // jns
        $a->emit('48 FF CE');                               // dec rsi
        $a->emit('C6 06 2D');                               // mov byte [rsi], '-'
        $a->label('print.copy');
        $a->emit('49 8D 8D');                               // lea rcx, [r13 + end]
        $a->int32(self::BUFFER + self::DIGITS);
        $a->emit('48 29 F1');                               // sub rcx, rsi, and on into append
    }

    /** Adds rcx bytes from rsi to the buffer: at most DIGITS of them. */
    private function append(): void
    {
        $a = $this->assembler;
        $a->label('append');
        $a->emit('49 81 FC');                               // cmp r12, last safe start
        $a->int32(self::BUFFER - self::DIGITS);
        $a->jump('0F 86', 'append.room');                   // jbe
        $a->emit('56 51');                                  // push rsi, push rcx
        $a->jump('E8', 'flush');                            // call flush
        $a->emit('59 5E');                                  // pop rcx, pop rsi
        $a->label('append.room');
        $a->emit('4B 8D 7C 25 00');                         // lea rdi, [r13 + r12]
        $a->emit('49 01 CC');                               // add r12, rcx
        $a->emit('F3 A4');                                  // rep movsb
        $a->emit('C3');                                     // ret
    }

    private function copying(): void
    {
        $a = $this->assembler;

        // rcx bytes from rsi to rdi. Most texts are short, and rep movsb takes long to get going.
        // Front to back, so moving something down over itself works.
        $a->label('@copy');
        $a->emit('48 83 F9 40');                            // cmp rcx, 64
        $a->jump('0F 87', 'copy.long');                     // ja
        $a->label('copy.word');
        $a->emit('48 83 E9 08');                            // sub rcx, 8
        $a->jump('0F 82', 'copy.rest');                     // jb
        $a->emit('48 8B 06');                               // mov rax, [rsi]
        $a->emit('48 89 07');                               // mov [rdi], rax
        $a->emit('48 83 C6 08');                            // add rsi, 8
        $a->emit('48 83 C7 08');                            // add rdi, 8
        $a->jump('E9', 'copy.word');                        // jmp
        $a->label('copy.rest');
        $a->emit('48 83 C1 08');                            // add rcx, 8
        $a->jump('0F 84', 'copy.done');                     // jz
        $a->label('copy.byte');
        $a->emit('8A 06');                                  // mov al, [rsi]
        $a->emit('88 07');                                  // mov [rdi], al
        $a->emit('48 FF C6');                               // inc rsi
        $a->emit('48 FF C7');                               // inc rdi
        $a->emit('48 FF C9');                               // dec rcx
        $a->jump('0F 85', 'copy.byte');                     // jnz
        $a->label('copy.done');
        $a->emit('C3');                                     // ret
        $a->label('copy.long');
        $a->emit('F3 A4');                                  // rep movsb
        $a->emit('C3');                                     // ret

        // Whether rcx bytes at rsi and rdi are the same: rax is 1 or 0.
        $a->label('@equal');
        $a->emit('48 83 F9 08');                            // cmp rcx, 8
        $a->jump('0F 82', 'equal.rest');                    // jb
        $a->emit('48 8B 06');                               // mov rax, [rsi]
        $a->emit('48 3B 07');                               // cmp rax, [rdi]
        $a->jump('0F 85', 'equal.no');                      // jne
        $a->emit('48 83 C6 08');                            // add rsi, 8
        $a->emit('48 83 C7 08');                            // add rdi, 8
        $a->emit('48 83 E9 08');                            // sub rcx, 8
        $a->jump('E9', '@equal');                           // jmp
        $a->label('equal.rest');
        $a->emit('48 85 C9');                               // test rcx, rcx
        $a->jump('0F 84', 'equal.yes');                     // jz
        $a->emit('8A 06');                                  // mov al, [rsi]
        $a->emit('3A 07');                                  // cmp al, [rdi]
        $a->jump('0F 85', 'equal.no');                      // jne
        $a->emit('48 FF C6');                               // inc rsi
        $a->emit('48 FF C7');                               // inc rdi
        $a->emit('48 FF C9');                               // dec rcx
        $a->jump('E9', 'equal.rest');                       // jmp
        $a->label('equal.yes');
        $a->emit('B8 01 00 00 00');                         // mov eax, 1
        $a->emit('C3');                                     // ret
        $a->label('equal.no');
        $a->emit('31 C0');                                  // xor eax, eax
        $a->emit('C3');                                     // ret

        // How far the byte al is from rdi, or rcx if it is not in those rcx bytes.
        $a->label('@find_byte');
        $a->emit('31 D2');                                  // xor edx, edx
        $a->label('find.next');
        $a->emit('48 39 CA');                               // cmp rdx, rcx
        $a->jump('0F 83', 'find.done');                     // jae
        $a->emit('38 04 17');                               // cmp [rdi + rdx], al
        $a->jump('0F 84', 'find.done');                     // je
        $a->emit('48 FF C2');                               // inc rdx
        $a->jump('E9', 'find.next');                        // jmp
        $a->label('find.done');
        $a->emit('48 89 D0');                               // mov rax, rdx
        $a->emit('C3');                                     // ret
    }

    /** Adds rdx bytes from rsi and a new line. What is too long for the buffer is written at once. */
    private function printText(): void
    {
        $a = $this->assembler;
        $a->label('print.text');
        $a->emit('49 8D 04 14');                            // lea rax, [r12 + rdx]
        $a->emit('48 3D');                                  // cmp rax, last safe end
        $a->int32(self::BUFFER - 1);
        $a->jump('0F 86', 'print.text.room');               // jbe
        $a->emit('56 52');                                  // push rsi, push rdx
        $a->jump('E8', 'flush');                            // call flush
        $a->emit('5A 5E');                                  // pop rdx, pop rsi
        $a->emit('48 81 FA');                               // cmp rdx, buffer - 1
        $a->int32(self::BUFFER - 1);
        $a->jump('0F 86', 'print.text.room');               // jbe
        $a->emit('BF 01 00 00 00');                         // mov edi, 1
        $a->jump('E8', 'write');                            // call write
        $a->emit('31 D2');                                  // xor edx, edx
        $a->label('print.text.room');
        $a->emit('4B 8D 7C 25 00');                         // lea rdi, [r13 + r12]
        $a->emit('48 89 D1');                               // mov rcx, rdx
        $a->emit('F3 A4');                                  // rep movsb
        $a->emit('C6 07 0A');                               // mov byte [rdi], newline
        $a->emit('4D 8D 64 14 01');                         // lea r12, [r12 + rdx + 1]
        $a->emit('C3');                                     // ret
    }

    private function flush(): void
    {
        $this->assembler->label('flush');
        $this->assembler->emit('4C 89 EE');                 // mov rsi, r13
        $this->assembler->emit('4C 89 E2');                 // mov rdx, r12
        $this->assembler->emit('45 31 E4');                 // xor r12d, r12d
        $this->assembler->emit('BF 01 00 00 00');           // mov edi, 1, and on into write
    }

    /** Writes rdx bytes from rsi to edi, however many calls that takes. */
    private function write(): void
    {
        $a = $this->assembler;
        $a->label('write');
        $a->emit('48 85 D2');                               // test rdx, rdx
        $a->jump('0F 84', 'write.done');                    // jz
        $a->emit('B8 01 00 00 00');                         // mov eax, 1 (write)
        $a->emit('0F 05');                                  // syscall
        $a->emit('48 83 F8 FC');                            // cmp rax, -4 (interrupted)
        $a->jump('0F 84', 'write');                         // je
        $a->emit('48 85 C0');                               // test rax, rax
        $a->jump('0F 8E', 'write.failed');                  // jle
        $a->emit('48 01 C6');                               // add rsi, rax
        $a->emit('48 29 C2');                               // sub rdx, rax
        $a->jump('E9', 'write');                            // jmp
        $a->label('write.done');
        $a->emit('C3');                                     // ret
        $a->label('write.failed');
        $a->emit('BF 01 00 00 00');                         // mov edi, 1
        $this->exit();
    }

    private function exit(): void
    {
        $this->assembler->emit('B8 E7 00 00 00');           // mov eax, 231 (exit_group)
        $this->assembler->emit('0F 05');                    // syscall
    }
}
