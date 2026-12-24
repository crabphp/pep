<?php

declare(strict_types=1);

namespace Ceb\X86;

use Ceb\Ir\Calculate;
use Ceb\Ir\Constant;
use Ceb\Ir\PrintInteger;
use Ceb\Ir\Program;
use Ceb\Operator;
use Ceb\Position;

/**
 * IR to x86-64 machine code. Every value has its own place on the stack.
 *
 * r13 holds the address of the output buffer and r12 the bytes in it, for the
 * whole program.
 */
final class Generator
{
    private const int BUFFER = 4096;

    /** Room after the buffer in which a number is written, last digit first. */
    private const int DIGITS = 32;

    public const int MEMORY = self::BUFFER + self::DIGITS;

    private Assembler $assembler;
    private int $sites = 0;

    /** @var list<array{string, string}> */
    private array $stops = [];

    public function __construct(
        private readonly string $file,
    ) {}

    public function generate(Program $program, int $memoryAddress): Assembler
    {
        $this->assembler = new Assembler();
        $this->assembler->emit('49 BD');                    // mov r13, buffer
        $this->assembler->int64($memoryAddress);
        $this->assembler->emit('45 31 E4');                 // xor r12d, r12d
        $this->assembler->emit('48 89 E5');                 // mov rbp, rsp
        $this->assembler->emit('48 81 EC');                 // sub rsp, size
        $this->assembler->int32(intdiv($program->values + 1, 2) * 16);

        foreach ($program->steps as $step) {
            match (true) {
                $step instanceof Constant => $this->constant($step),
                $step instanceof Calculate => $this->calculate($step),
                $step instanceof PrintInteger => $this->print($step),
                default => throw new \LogicException('No code for ' . $step::class),
            };
        }

        $this->assembler->jump('E8', 'flush');              // call flush
        $this->assembler->emit('31 FF');                    // xor edi, edi
        $this->exit();
        $this->stops();
        $this->printInteger();
        $this->flush();
        $this->write();

        return $this->assembler;
    }

    private function constant(Constant $step): void
    {
        $this->assembler->emit('48 B8');                    // mov rax, value
        $this->assembler->int64($step->value);
        $this->store($step->result);
    }

    private function calculate(Calculate $step): void
    {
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

    private function print(PrintInteger $step): void
    {
        $this->load('48 8B 85', $step->value);              // mov rax, value
        $this->assembler->jump('E8', 'print');              // call print
    }

    private function load(string $hex, int $value): void
    {
        $this->assembler->emit($hex);
        $this->assembler->int32(-8 * ($value + 1));
    }

    private function store(int $value): void
    {
        $this->load('48 89 85', $value);                    // mov [value], rax
    }

    private function stopIf(string $jump, Position $position, string $message): void
    {
        $label = 'stop' . count($this->stops);
        $this->stops[] = [$label, "{$this->file}:{$position->line}:{$position->column}  {$message}\n"];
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
        $a->emit('49 81 FC');                               // cmp r12, last safe start
        $a->int32(self::BUFFER - self::DIGITS);
        $a->jump('0F 86', 'print.room');                    // jbe
        $a->emit('50');                                     // push rax
        $a->jump('E8', 'flush');                            // call flush
        $a->emit('58');                                     // pop rax
        $a->label('print.room');
        $a->emit('49 89 C0');                               // mov r8, rax
        $a->emit('48 85 C0');                               // test rax, rax
        $a->jump('0F 89', 'print.positive');                // jns
        $a->emit('48 F7 D8');                               // neg rax: right for the smallest int too, read unsigned
        $a->label('print.positive');
        $a->emit('49 8D B5');                               // lea rsi, [r13 + end]
        $a->int32(self::MEMORY);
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
        $a->int32(self::MEMORY);
        $a->emit('48 29 F1');                               // sub rcx, rsi
        $a->emit('4B 8D 7C 25 00');                         // lea rdi, [r13 + r12]
        $a->emit('49 01 CC');                               // add r12, rcx
        $a->emit('F3 A4');                                  // rep movsb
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
