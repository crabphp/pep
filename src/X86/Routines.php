<?php

declare(strict_types=1);

namespace Pep\X86;

/** The few routines that are written as machine code by hand: printing, stopping, and copying bytes. */
final class Routines
{
    /**
     * @param bool $keeps Whether the program asks for what a mistake said.
     * @param bool $hides Whether it has async.attempt, whose caller gets that in place of standard error.
     */
    public static function write(Assembler $a, bool $keeps, bool $hides): void
    {
        self::stop($a, $keeps, $hides);
        self::print($a);
        self::flush($a);
        self::copy($a);
        self::equal($a);
        self::findByte($a);
        self::find($a, '@find_escape', [0x22, 0x5C]);
        self::find($a, '@find_control', [0x7F]);
        self::guarded($a);
        self::switch($a);
    }

    /** Ends the program with the message at rbx, of r14 bytes. What was printed before the mistake comes out first. */
    private static function stop(Assembler $a, bool $keeps, bool $hides): void
    {
        $a->label('stop');
        $a->jump('E8', 'flush');                            // call flush
        self::unlessHidden($a, $hides, 'stop.hidden');
        $a->emit('48 89 DE');                               // mov rsi, rbx
        $a->emit('4C 89 F2');                               // mov rdx, r14
        $a->emit('BF 02 00 00 00');                         // mov edi, 2
        $a->jump('E8', 'write');                            // call write
        $a->label('stop.hidden');
        if ($keeps) {
            $a->emit('41 56 53');                           // push r14, rbx: one piece
            $a->emit('48 89 E6');                           // mov rsi, rsp
            $a->emit('BA 01 00 00 00');                     // mov edx, 1
            $a->jump('E8', 'stop.keep');                    // call stop.keep
        }
        $a->jump('E9', 'fail');                             // jmp fail

        // The same, and then the text at rcx and a new line. In one piece, as other processes write there too.
        $a->label('stop.with');
        $a->emit('51');                                     // push rcx
        $a->jump('E8', 'flush');                            // call flush
        $a->emit('59');                                     // pop rcx
        $a->emit('6A 01');                                  // push 1: the new line and its length
        $a->text('48 8D 05', "\n");                         // lea rax, new line
        $a->emit('50');                                     // push rax
        $a->emit('FF 71 08');                               // push [rcx + 8]: the text
        $a->emit('48 83 C1 10');                            // add rcx, 16
        $a->emit('51');                                     // push rcx
        $a->emit('41 56');                                  // push r14: the place
        $a->emit('53');                                     // push rbx
        $a->emit('BF 02 00 00 00');                         // mov edi, 2
        $a->emit('48 89 E6');                               // mov rsi, rsp
        $a->emit('BA 03 00 00 00');                         // mov edx, 3
        self::unlessHidden($a, $hides, 'stop.said');
        $a->emit('B8 14 00 00 00');                         // mov eax, 20 (writev)
        $a->emit('0F 05');                                  // syscall
        $a->label('stop.said');
        if ($keeps) {
            $a->jump('E8', 'stop.keep');                    // call stop.keep
        }
        $a->label('fail');
        $a->absolute('83', 7, Layout::GUARD);               // cmp qword [guard], 0
        $a->emit('00');
        $a->jump('0F 85', 'guard.stopped');                 // jne
        $a->emit('BF 01 00 00 00');                         // mov edi, 1
        $a->label('exit');
        $a->emit('B8 E7 00 00 00');                         // mov eax, 231 (exit_group)
        $a->emit('0F 05');                                  // syscall
        if ($keeps) {
            self::keep($a);
        }
    }

    /** Goes on at the label when the task that runs is in an async.attempt: see async.pep. Changes only rax. */
    private static function unlessHidden(Assembler $a, bool $hides, string $label): void
    {
        if ($hides) {
            $a->absolute('8B', Registers::RAX, Layout::TASK); // mov rax, [task]
            $a->emit('48 83 B8 60 01 00 00 00');            // cmp qword [rax + 352], 0
            $a->jump('0F 85', $label);                      // jne
        }
    }

    /** Copies the message, which is rdx pieces at rsi as for writev, to where the program finds it. */
    private static function keep(Assembler $a): void
    {
        $a->label('stop.keep');
        $a->absolute('8B', Registers::RDI, Layout::MISTAKE); // mov rdi, [mistake]
        $a->emit('48 85 FF');                               // test rdi, rdi
        $a->jump('0F 84', 'keep.done');                     // jz
        $a->emit('49 89 F0');                               // mov r8, rsi
        $a->emit('49 89 D1');                               // mov r9, rdx
        $a->emit('45 31 D2');                               // xor r10d, r10d: how much it is so far
        $a->label('keep.next');
        $a->emit('49 8B 30');                               // mov rsi, [r8]
        $a->emit('49 8B 48 08');                            // mov rcx, [r8 + 8]
        $a->emit('B8');                                     // mov eax, size
        $a->int32(Layout::MISTAKE_SIZE);
        $a->emit('4C 29 D0');                               // sub rax, r10: the room that is left
        $a->emit('48 39 C1');                               // cmp rcx, rax
        $a->emit('48 0F 47 C8');                            // cmova rcx, rax
        $a->emit('49 01 CA');                               // add r10, rcx
        $a->emit('F3 A4');                                  // rep movsb
        $a->emit('49 83 C0 10');                            // add r8, 16
        $a->emit('49 FF C9');                               // dec r9
        $a->jump('0F 85', 'keep.next');                     // jnz
        $a->absolute('89', 10, Layout::MISTAKE_LENGTH);     // mov [length], r10
        $a->label('keep.done');
        $a->emit('C3');                                     // ret
    }

    /** The same for a place that is not in a list, which is on the stack below the length of that. */
    public static function stopPlace(Assembler $a, bool $hides): void
    {
        $push = static function (string $text) use ($a): void {
            $a->emit('6A ' . bin2hex(chr(strlen($text))));  // push length
            $a->text('48 8D 05', $text);                    // lea rax, text
            $a->emit('50');                                 // push rax
        };
        $a->label('stop.place');
        $a->jump('E8', 'flush');                            // call flush
        $a->emit('41 5C');                                  // pop r12: the length
        $a->emit('41 5D');                                  // pop r13: the place
        $a->emit('48 89 E5');                               // mov rbp, rsp
        $a->emit('48 83 EC 40');                            // sub rsp, 64: room for two numbers
        // The pieces of the message, the last one first.
        $push(".\n");
        $a->emit('4C 89 E0');                               // mov rax, r12
        $a->emit('48 89 EF');                               // mov rdi, rbp
        $a->jump('E8', 'stop.digits');                      // call stop.digits
        $a->emit('52 56');                                  // push rdx, push rsi
        $push(' in this list, whose `len` is ');
        $a->emit('4C 89 E8');                               // mov rax, r13
        $a->emit('48 8D 7D E0');                            // lea rdi, [rbp - 32]
        $a->jump('E8', 'stop.digits');                      // call stop.digits
        $a->emit('52 56');                                  // push rdx, push rsi
        $push('There is no place ');
        $a->emit('41 56');                                  // push r14: where in the source
        $a->emit('53');                                     // push rbx
        $a->emit('BF 02 00 00 00');                         // mov edi, 2
        $a->emit('48 89 E6');                               // mov rsi, rsp
        $a->emit('BA 06 00 00 00');                         // mov edx, 6
        self::unlessHidden($a, $hides, 'stop.said');
        $a->emit('B8 14 00 00 00');                         // mov eax, 20 (writev)
        $a->emit('0F 05');                                  // syscall
        $a->jump('E9', 'stop.said');                        // jmp stop.said

        // The digits of rax end at rdi. Gives where they start in rsi, and how many there are in rdx.
        $a->label('stop.digits');
        $a->emit('49 89 C0');                               // mov r8, rax
        $a->emit('48 89 FE');                               // mov rsi, rdi
        $a->emit('48 85 C0');                               // test rax, rax
        $a->jump('0F 89', 'stop.positive');                 // jns
        $a->emit('48 F7 D8');                               // neg rax
        $a->label('stop.positive');
        $a->emit('B9 0A 00 00 00');                         // mov ecx, 10
        $a->label('stop.digit');
        $a->emit('31 D2');                                  // xor edx, edx
        $a->emit('48 F7 F1');                               // div rcx
        $a->emit('80 C2 30');                               // add dl, '0'
        $a->emit('48 FF CE');                               // dec rsi
        $a->emit('88 16');                                  // mov [rsi], dl
        $a->emit('48 85 C0');                               // test rax, rax
        $a->jump('0F 85', 'stop.digit');                    // jnz
        $a->emit('4D 85 C0');                               // test r8, r8
        $a->jump('0F 89', 'stop.number');                   // jns
        $a->emit('48 FF CE');                               // dec rsi
        $a->emit('C6 06 2D');                               // mov byte [rsi], '-'
        $a->label('stop.number');
        $a->emit('48 89 FA');                               // mov rdx, rdi
        $a->emit('48 29 F2');                               // sub rdx, rsi
        $a->emit('C3');                                     // ret
    }

    /** Prints the number in rax, or the rdx bytes at rsi, and a new line. */
    private static function print(Assembler $a): void
    {
        $a->label('print');
        $a->emit('49 89 C0');                               // mov r8, rax
        $a->emit('48 85 C0');                               // test rax, rax
        $a->jump('0F 89', 'print.positive');                // jns
        $a->emit('48 F7 D8');                               // neg rax: right for the smallest int too, read unsigned
        $a->label('print.positive');
        $a->emit('BE');                                     // mov esi, end
        $a->int32(Layout::DIGITS_END);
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
        $a->jump('0F 89', 'print.number');                  // jns
        $a->emit('48 FF CE');                               // dec rsi
        $a->emit('C6 06 2D');                               // mov byte [rsi], '-'
        $a->label('print.number');
        $a->emit('BA');                                     // mov edx, end
        $a->int32(Layout::DIGITS_END);
        $a->emit('48 29 F2');                               // sub rdx, rsi, and on into print.text

        $a->label('print.text');
        $a->absolute('8B', Registers::RAX, Layout::BUFFERED); // mov rax, [buffered]
        $a->emit('48 8D 0C 10');                            // lea rcx, [rax + rdx]
        $a->emit('48 81 F9');                               // cmp rcx, last safe end
        $a->int32(Layout::BUFFER_SIZE - 1);
        $a->jump('0F 86', 'print.room');                    // jbe
        $a->emit('56 52');                                  // push rsi, push rdx
        $a->jump('E8', 'flush');                            // call flush
        $a->emit('5A 5E');                                  // pop rdx, pop rsi
        $a->emit('31 C0');                                  // xor eax, eax
        $a->emit('48 81 FA');                               // cmp rdx, last safe end
        $a->int32(Layout::BUFFER_SIZE - 1);
        $a->jump('0F 86', 'print.room');                    // jbe
        // Too long for the buffer, so it is written at once and only the new line is left.
        $a->emit('BF 01 00 00 00');                         // mov edi, 1
        $a->jump('E8', 'write');                            // call write
        $a->emit('31 C0');                                  // xor eax, eax
        $a->emit('31 D2');                                  // xor edx, edx
        $a->label('print.room');
        $a->emit('48 8D B8');                               // lea rdi, [rax + buffer]
        $a->int32(Layout::BUFFER);
        $a->emit('48 8D 44 10 01');                         // lea rax, [rax + rdx + 1]
        $a->absolute('89', Registers::RAX, Layout::BUFFERED); // mov [buffered], rax
        $a->emit('C6 04 17 0A');                            // mov byte [rdi + rdx], newline
        $a->emit('48 89 D1');                               // mov rcx, rdx
        $a->jump('E9', '@copy');                            // jmp @copy
    }

    private static function flush(Assembler $a): void
    {
        $a->label('@flush');
        $a->label('flush');
        $a->emit('BE');                                     // mov esi, buffer
        $a->int32(Layout::BUFFER);
        $a->absolute('8B', Registers::RDX, Layout::BUFFERED); // mov rdx, [buffered]
        $a->absolute('C7', 0, Layout::BUFFERED);            // mov qword [buffered], 0
        $a->int32(0);
        $a->emit('BF 01 00 00 00');                         // mov edi, 1, and on into write

        // Writes rdx bytes from rsi to edi, however many calls that takes.
        $a->label('write');
        $a->emit('48 85 D2');                               // test rdx, rdx
        $a->jump('0F 84', 'write.done');                    // jz
        $a->emit('B8 01 00 00 00');                         // mov eax, 1 (write)
        $a->emit('0F 05');                                  // syscall
        $a->emit('48 83 F8 FC');                            // cmp rax, -4 (interrupted)
        $a->jump('0F 84', 'write');                         // je
        $a->emit('48 85 C0');                               // test rax, rax
        $a->jump('0F 8E', 'fail');                          // jle
        $a->emit('48 01 C6');                               // add rsi, rax
        $a->emit('48 29 C2');                               // sub rdx, rax
        $a->jump('E9', 'write');                            // jmp
        $a->label('write.done');
        $a->emit('C3');                                     // ret
    }

    /** Copies rcx bytes from rsi to rdi. Front to back, so moving something down over itself works, by any distance. */
    private static function copy(Assembler $a): void
    {
        // Most texts are short, and rep movsb takes long to get going.
        $a->label('@copy');
        $a->emit('48 83 F9 08');                            // cmp rcx, 8
        $a->jump('0F 82', 'copy.short');                    // jb
        $a->emit('48 83 F9 40');                            // cmp rcx, 64
        $a->jump('0F 87', 'copy.long');                     // ja
        // The last 8 bytes come last, and some of them again. Read now, as moving down may write over them.
        $a->emit('48 8B 54 0E F8');                         // mov rdx, [rsi + rcx - 8]
        $a->label('copy.word');
        $a->emit('48 8B 06');                               // mov rax, [rsi]
        $a->emit('48 89 07');                               // mov [rdi], rax
        $a->emit('48 83 C6 08');                            // add rsi, 8
        $a->emit('48 83 C7 08');                            // add rdi, 8
        $a->emit('48 83 E9 08');                            // sub rcx, 8
        $a->emit('48 83 F9 08');                            // cmp rcx, 8
        $a->jump('0F 83', 'copy.word');                     // jae
        $a->emit('48 89 54 0F F8');                         // mov [rdi + rcx - 8], rdx
        $a->emit('C3');                                     // ret
        $a->label('copy.short');
        $a->emit('48 85 C9');                               // test rcx, rcx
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
    }

    /** Whether rcx bytes at rsi and rdi are the same: rax is 1 or 0. */
    private static function equal(Assembler $a): void
    {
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
    }

    /** How far the byte al is from rdi, or rcx if it is not in those rcx bytes. 0 when rcx is below 0: a wrong length must not look through all memory. */
    private static function findByte(Assembler $a): void
    {
        $a->label('@find_byte');
        $a->emit('31 D2');                                  // xor edx, edx
        $a->label('find.next');
        $a->emit('48 39 CA');                               // cmp rdx, rcx
        $a->jump('0F 8D', 'find.done');                     // jge
        $a->emit('38 04 17');                               // cmp [rdi + rdx], al
        $a->jump('0F 84', 'find.done');                     // je
        $a->emit('48 FF C2');                               // inc rdx
        $a->jump('E9', 'find.next');                        // jmp
        $a->label('find.done');
        $a->emit('48 89 D0');                               // mov rax, rdx
        $a->emit('C3');                                     // ret
    }

    /**
     * How far the first of these bytes, or of those below 32, is from rdi; rcx if there is none in rcx bytes, and 0 when that is below 0.
     * Sixteen at a time, with SSE2, which every x86-64 processor has.
     *
     * @param list<int> $bytes
     */
    private static function find(Assembler $a, string $name, array $bytes): void
    {
        $a->label($name);
        $a->emit('31 D2');                                  // xor edx, edx
        foreach ([0x1F, ...$bytes] as $index => $byte) {
            $a->emit('B8' . str_repeat(sprintf('%02X', $byte), 4)); // mov eax, the byte four times
            $a->emit(sprintf('66 0F 6E %02X', 0xD0 + 8 * $index)); // movd xmm2 + index, eax
            $a->emit(sprintf('66 0F 70 %02X 00', 0xD2 + 9 * $index)); // pshufd: everywhere in it
        }
        $a->label("{$name}.many");
        $a->emit('48 8D 42 10');                            // lea rax, [rdx + 16]
        $a->emit('48 39 C8');                               // cmp rax, rcx
        $a->jump('0F 8F', "{$name}.one");                   // jg
        $a->emit('F3 0F 6F 04 17');                         // movdqu xmm0, [rdi + rdx]
        $a->emit('66 0F 6F C8');                            // movdqa xmm1, xmm0
        $a->emit('66 0F DA CA');                            // pminub xmm1, xmm2
        $a->emit('66 0F 74 C8');                            // pcmpeqb xmm1, xmm0: where the byte is at most 31
        foreach ($bytes as $index => $byte) {
            $a->emit('66 0F 6F E8');                        // movdqa xmm5, xmm0
            $a->emit(sprintf('66 0F 74 %02X', 0xEB + $index)); // pcmpeqb xmm5, xmm3 + index
            $a->emit('66 0F EB CD');                        // por xmm1, xmm5
        }
        $a->emit('66 0F D7 C1');                            // pmovmskb eax, xmm1
        $a->emit('85 C0');                                  // test eax, eax
        $a->jump('0F 85', "{$name}.found");                 // jnz
        $a->emit('48 83 C2 10');                            // add rdx, 16
        $a->jump('E9', "{$name}.many");                     // jmp
        $a->label("{$name}.found");
        $a->emit('0F BC C0');                               // bsf eax, eax
        $a->emit('48 01 D0');                               // add rax, rdx
        $a->emit('C3');                                     // ret
        $a->label("{$name}.one");
        $a->emit('48 39 CA');                               // cmp rdx, rcx
        $a->jump('0F 8D', "{$name}.done");                  // jge
        $a->emit('0F B6 04 17');                            // movzx eax, byte [rdi + rdx]
        $a->emit('3C 1F');                                  // cmp al, 31
        $a->jump('0F 86', "{$name}.done");                  // jbe
        foreach ($bytes as $byte) {
            $a->emit(sprintf('3C %02X', $byte));            // cmp al, byte
            $a->jump('0F 84', "{$name}.done");              // je
        }
        $a->emit('48 FF C2');                               // inc rdx
        $a->jump('E9', "{$name}.one");                      // jmp
        $a->label("{$name}.done");
        $a->emit('48 89 D0');                               // mov rax, rdx
        $a->emit('C3');                                     // ret
    }

    /** Calls the function at rdi with rsi. A mistake in it ends that call and gives 0, not the program. */
    private static function guarded(Assembler $a): void
    {
        $a->label('@guarded');
        $a->emit('53 55 41 54 41 55 41 56 41 57');          // push rbx, rbp, r12, r13, r14, r15
        $a->emit('FF 34 25');                               // push qword [guard]: there may be one around it
        $a->int32(Layout::GUARD);
        $a->absolute('89', Registers::RSP, Layout::GUARD);  // mov [guard], rsp
        $a->emit('48 89 F8');                               // mov rax, rdi
        $a->emit('48 89 F7');                               // mov rdi, rsi
        $a->emit('FF D0');                                  // call rax
        $a->label('guard.end');
        $a->emit('8F 04 25');                               // pop qword [guard]
        $a->int32(Layout::GUARD);
        $a->emit('41 5F 41 5E 41 5D 41 5C 5D 5B');          // pop the others
        $a->emit('C3');                                     // ret
        $a->label('guard.stopped');
        $a->absolute('8B', Registers::RSP, Layout::GUARD);  // mov rsp, [guard]
        // What it had in owned memory stays until the task is over, and that is no mistake of the compiler.
        $a->absolute('8B', Registers::RAX, Layout::TASK);   // mov rax, [task]
        $a->emit('48 C7 40 50 01 00 00 00');                // mov qword [rax + 80], 1
        // Calls without end have used all of the stack. madvise gives the part below back to Linux.
        $a->absolute('8B', Registers::RDI, Layout::STACK_END); // mov rdi, [stack end]
        $a->emit('48 81 C7 FF 0F 00 00');                   // add rdi, 4095
        $a->emit('48 81 E7 00 F0 FF FF');                   // and rdi, -4096
        $a->emit('48 8D 74 24 80');                         // lea rsi, [rsp - 128]
        $a->emit('48 29 FE');                               // sub rsi, rdi
        $a->emit('48 81 E6 00 F0 FF FF');                   // and rsi, -4096
        $a->emit('BA 04 00 00 00');                         // mov edx, 4 (do not need)
        $a->emit('B8 1C 00 00 00');                         // mov eax, 28 (madvise)
        $a->emit('0F 05');                                  // syscall
        $a->emit('31 C0');                                  // xor eax, eax
        $a->jump('E9', 'guard.end');                        // jmp
    }

    /** Linux put all registers on the stack before it called the function for a signal, and takes them from there. */
    public static function signalEnd(Assembler $a): void
    {
        $a->label('signal.end');
        $a->emit('B8 0F 00 00 00');                         // mov eax, 15 (rt_sigreturn)
        $a->emit('0F 05');                                  // syscall
    }

    /** Leaves this task where it is and goes on with the one at rdi, where that was. A new one gets itself as argument. */
    private static function switch(Assembler $a): void
    {
        $a->label('@switch');
        $a->emit('53 55 41 54 41 55 41 56 41 57');          // push rbx, rbp, r12, r13, r14, r15
        $a->absolute('8B', Registers::RCX, Layout::TASK);   // mov rcx, [task]
        $a->memory('89', Registers::RSP, Registers::RCX, 0); // mov [rcx], rsp
        foreach (Layout::OF_TASK as $place => $word) {
            $a->absolute('8B', Registers::RAX, $word);      // mov rax, [word]
            $a->memory('89', Registers::RAX, Registers::RCX, 8 * $place); // mov [rcx + place], rax
        }
        $a->absolute('89', Registers::RDI, Layout::TASK);   // mov [task], rdi
        foreach (Layout::OF_TASK as $place => $word) {
            $a->memory('8B', Registers::RAX, Registers::RDI, 8 * $place); // mov rax, [rdi + place]
            $a->absolute('89', Registers::RAX, $word);      // mov [word], rax
        }
        $a->memory('8B', Registers::RSP, Registers::RDI, 0); // mov rsp, [rdi]
        $a->emit('41 5F 41 5E 41 5D 41 5C 5D 5B');          // pop them
        $a->emit('C3');                                     // ret
    }
}
